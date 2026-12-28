<?php

declare(strict_types=1);

/*
 * This file is part of the PHPRegex package.
 *
 * (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PHPRegex\Automata\Transform;

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\InlineFlags;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Whether the JIT of a target may lose a match of a pattern, or find
 * another, where the interpreter reads it right: what a rewrite of that
 * pattern must not bring about.
 *
 * Before PCRE2 10.50 the JIT refuses a try it takes for one that failed
 * already. From 10.35 on it remembers where the run of a repeat ended or
 * started (detect_early_fail(), in pcre2_jit_compile.c), and refuses a later
 * try that reaches the repeat there:
 *
 * - from 10.35 to 10.42, after a choice of several lengths: in
 *   "/(?:19|1)\d+99/" on "1999" the try after "19" runs over "99" and fails,
 *   and the one after "1" is refused, where the interpreter finds "1999";
 * - from 10.35 to 10.42, in an atomic group or a group counted possessively,
 *   once included, which is left once it matched: "/(?>a+|a)a/" finds "aa"
 *   in "aaa"; but in one that goes one way, as in "/(?>9+)1/" (see
 *   RunInAtomicGroup::goesOneWay()). 10.43, which no PHP bundles, is judged
 *   as 10.42 there;
 * - from 10.35 to 10.40, after another repeated character: "/-?\w+a/" finds
 *   nothing in "b ba". PHP's own 10.39 and 10.40 hold the correction in later
 *   releases, and are judged by their number;
 * - up to 10.49, and before 10.35 too, where "(*PRUNE)", "(*SKIP)" or
 *   "(*THEN)" gives up what was read before it: "/\w*a(*PRUNE)a|./" finds "1"
 *   in "a1a".
 *
 * Up to 10.49 it does not go back either into the first copies of a capture
 * counted possessively from two or more without an upper bound:
 * "/(aa|a){2,}+/" finds nothing in "aa", nor does "/^(^19$|\d){2,}+$/" in
 * "19", though it is tried once. That of 10.50 still does not where the
 * capture sets more than itself: another capture, "/(aa|(a)){2,}+/", the
 * start of the match, "/(aa|a\K){2,}+/", or a mark, "/(aa|a(*:m)){2,}+/".
 *
 * It also looks for the first characters of a match before it tries one, and
 * may ask for more of them than the pattern does: from 10.45, whose
 * scan_prefix() keeps one count for all the alternatives it goes through, to
 * 10.49, under UTF and beside the types of MISCOUNTED, the count of another
 * item, so that "/(?:ab|b)\w{2}/u" finds nothing in "baa"; from 10.45 to
 * 10.47, the count of a class it may skip, "/abcd[ef]{0,2}|wxyz/" finding
 * nothing in "wxyz"; up to 10.50 in bytes, a class that holds a property and
 * may be skipped, "/aaaa[\p{L}\d]?/" finding nothing in "aaaa".
 *
 * Going straight to those characters, it starts a match between "\r" and
 * "\n" too where the two end a line, which the interpreter passes over:
 * "/(*ANYCRLF)[^a]b?c/" finds "\nc" in "a\r\nc" up to 10.50.
 *
 * How the JIT reads such a pattern turns on much more, as on how deep the
 * groups stand, and little of it is read here: what is captured, where the
 * capture is counted possessively, and which alternatives come after a
 * repeat, in an atomic group. A pattern is told by its shape, and the JIT
 * reads most of those told right. Where an edit is judged, what it may bring
 * about is counted too: a repeat in brackets, "(?:\d)+", past which the JIT remembers
 * nothing, as one without; a type or a choice of characters as a class; and
 * up to 10.40 a repeated group as "a+", and a count, a lookaround or an
 * atomic group as an item of several lengths. A
 * release before 10.35, which remembers no repeat but one a verb gave up,
 * is told what 10.35 is.
 *
 * "(*NO_JIT)" saves a pattern from all of it. One start to try, as in
 * "/^(?:19|1)\d+99/" or under the modifier "A", and "(*NO_START_OPT)" save it
 * from all but the counted capture. An alternative that opens with a verb
 * leaves the pattern more than one start: "/^(?:19|1)\d+99|(*COMMIT)^b/"
 * loses "1999".
 *
 * Four more are known, and not told, as no rewrite was seen to bring them
 * about: "(*THEN)" after a lookaround that chooses, "/a?(?=[ab])(*THEN)a/"
 * finding nothing in "ab" with the JIT and "a" with the interpreter, or in a
 * repeated group that chooses, "/^((*THEN)(b|))+./" finding nothing in "b"
 * with the JIT and "b" with the interpreter; "(*SKIP)" under "A",
 * "/.(*SKIP)b/A" finding "ab" in "aab" with the JIT and nothing with the
 * interpreter; "(*SKIP:m)" that finds no mark "m", with one start to try,
 * "/^(?:a(*SKIP:m)c|ab)/" finding "ab" in "ab" with the JIT and nothing with
 * the interpreter; and "(*SKIP)" between "\r" and "\n" under "(*NO_START_OPT)",
 * "/(*NO_START_OPT)(*ANYCRLF)\v(*SKIP)a/" finding "\na" in "\r\na" with the
 * JIT and nothing with the interpreter.
 *
 * @internal
 */
final class JitMisreading
{
    /**
     * What a part of the pattern holds, together: a choice of several
     * lengths, an item of several lengths or that an edit may write as one,
     * a repeat without bound, one from exactly one, "a+", or of a group,
     * "(?:ab)*", and a repeat the JIT may misread.
     */
    private const CHOICE = 1;
    private const LENGTHS = 2;
    private const REPEAT = 4;
    private const RUN = 8;
    private const MISREAD = 16;

    /**
     * The verbs that give up what was read before them.
     */
    private const CUTS = ['PRUNE', 'SKIP', 'THEN'];

    /**
     * The verbs that set a mark where they are given a name.
     */
    private const MARKS = ['MARK', 'PRUNE', 'THEN', 'COMMIT', 'FAIL', 'ACCEPT'];

    /**
     * The newlines that take "\r\n" for one.
     */
    private const NEWLINES_OF_TWO = ['CRLF', 'ANYCRLF', 'ANY'];

    /**
     * The types whose count the JIT of 10.45 to 10.49 misreads in bytes, as
     * that of any other under UTF.
     */
    private const MISCOUNTED = ['h', 'H', 'v', 'V', 'R', 'X'];

    /**
     * The groups the JIT reads a repeat of in place; it remembers nothing
     * past any other.
     */
    private const READ_IN_PLACE = [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named, GroupType::InlineFlags, GroupType::BranchReset, GroupType::Atomic];

    /**
     * Whether the pattern starts with "(*NO_JIT)", or with "(*NO_START_OPT)".
     */
    private bool $withoutTheJit = false;

    private bool $withoutAStart = false;

    /**
     * What the pattern holds, wherever it stands: UTF, a newline of
     * NEWLINES_OF_TWO, a type of MISCOUNTED, a property of Unicode in a
     * class, or anywhere where an edit may put it in one, or "(*UCP)", a
     * verb of CUTS, a repeat without bound, a count from two or more, how
     * many choices or items the match may skip, as "a?", or skip a part of,
     * as "a{2,3}", and how many of these are a class counted from none, as
     * "[ef]{0,2}", or an item an edit may write as one.
     */
    private bool $unicode;

    private bool $endsLinesOnTwo = false;

    private bool $miscounts = false;

    private bool $properties = false;

    private bool $cuts = false;

    private bool $repeats = false;

    private bool $counts = false;

    private int $choices = 0;

    private int $skippedClasses = 0;

    /**
     * Whether a capture is counted possessively from two or more, without
     * an upper bound, and whether one so counted sets more than itself: it
     * holds another capture, or an item sets() names, or it holds a call and
     * the pattern such an item, wherever it stands.
     */
    private bool $countsACapture = false;

    private bool $countsACaptureThatSets = false;

    /**
     * Whether "U" may make a repeat lazy.
     */
    private bool $lazy;

    private readonly LengthRangeCalculator $lengths;

    /**
     * @param bool $stopsShort whether the JIT refuses a run after an item of several lengths, as from 10.35 to 10.40
     * @param bool $stopsLate  whether it refuses one after a choice of several lengths, as from 10.35 to 10.42
     * @param bool $asWritten  whether the pattern is read as it stands, not as an edit may leave it
     */
    private function __construct(
        NodeInterface $pattern,
        string $flags,
        private readonly bool $stopsShort,
        private readonly bool $stopsLate,
        private readonly bool $asWritten
    ) {
        $this->unicode = str_contains($flags, 'u');
        $this->lazy = str_contains($flags, 'U');
        // Each node with whether a capture so counted holds it, and whether
        // a class does.
        $nodes = [[$pattern, false, false]];
        $counted = null;
        $fromNone = [];
        $calls = $resets = false;
        while (null !== $next = array_pop($nodes)) {
            [$node, $held, $inAClass] = $next;
            $this->note($node, $inAClass);
            $this->countsACaptureThatSets = $this->countsACaptureThatSets || ($held && (self::captures($node) || self::sets($node)));
            // A call sets no group but those it returns, and the start or
            // the mark as what it runs does.
            $calls = $calls || ($held && $node instanceof SubroutineNode);
            $resets = $resets || self::sets($node);
            // The one child of a repeat is read right after it.
            $holds = $held || $node === $counted;
            $counted = $node instanceof QuantifierNode && self::countsACapture($node) ? $node->node : null;
            if ($node instanceof QuantifierNode && 0 === ($node->bounds->min ?? 0) && ($node->bounds->max ?? 0) > 1) {
                $fromNone[] = $node->node;
            }
            $inAClass = $inAClass || self::isAClass($node);
            foreach ($node->getChildren() as $child) {
                // The members of a class are written as alternatives too.
                foreach ($node instanceof CharClassNode && $child instanceof AlternationNode ? $child->getChildren() : [$child] as $item) {
                    $nodes[] = [$item, $holds, $inAClass];
                }
            }
        }
        $this->countsACaptureThatSets = $this->countsACaptureThatSets || ($calls && $resets);
        $this->lengths = new LengthRangeCalculator($this->unicode);
        foreach ($fromNone as $item) {
            if (self::isAClass($item) || (!$asWritten && !$item instanceof LiteralNode && [1, 1] === $item->accept($this->lengths))) {
                $this->skippedClasses++;
            }
        }
    }

    /**
     * Whether the JIT of the target may misread the pattern, or one an edit
     * makes of it.
     *
     * @param string|null $source the body the pattern was read from, which tells "(?i)" from "(?i:)"; without it an option set before "^" is read as a group there, and one set after it as holding in the next alternative
     */
    public static function mayMisread(NodeInterface $pattern, string $flags, ?string $source, ?PcreTarget $target): bool
    {
        return self::misreads($pattern, $flags, $source, $target, false);
    }

    /**
     * Whether the JIT of the target may read apart two patterns the match
     * solver proves alike, each as it is written: it may misread one of
     * them, and the engine compiles them otherwise, or under other options.
     *
     * What the solver refuses itself is not asked: a match that may start
     * between "\r" and "\n", and a run the JIT misreads in an atomic group
     * (see RunInAtomicGroup).
     */
    public static function mayReadApart(RegexNode $left, RegexNode $right, PcreTarget $target): bool
    {
        return (self::misreads($left->pattern, $left->flags, $left->source, $target, true) || self::misreads($right->pattern, $right->flags, $right->source, $target, true))
            && CompiledForm::withItsOptions($left) !== CompiledForm::withItsOptions($right);
    }

    /**
     * Whether the JIT of the target may misread the rewrite where it reads
     * the pattern right. Another spelling, which it compiles as the pattern,
     * it reads alike, right or wrong.
     *
     * @param \Closure(): RegexNode $rewrite asked where some rewrite of the pattern may be misread
     */
    public static function mayLoseAMatch(RegexNode $written, \Closure $rewrite, ?PcreTarget $target): bool
    {
        if (null !== $written->source && self::isReadRight($written->source, $written->flags, $target)) {
            return false;
        }

        // A tree built again keeps the places of the pattern as written.
        $rewritten = $rewrite();

        return self::mayMisread($rewritten->pattern, $rewritten->flags, $rewritten->source ?? $written->source, $target)
            && CompiledForm::of($rewritten) !== CompiledForm::of($written);
    }

    /**
     * @param bool $asWritten whether the pattern is read as it stands, and what the match solver refuses itself left out, not as an edit may leave it
     */
    private static function misreads(NodeInterface $pattern, string $flags, ?string $source, ?PcreTarget $target, bool $asWritten): bool
    {
        $read = new self(
            $pattern,
            $flags,
            true !== $target?->supports(PcreFeature::JitTriesARepeatPastAShortRun),
            true !== $target?->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
            $asWritten,
        );
        if ($read->withoutTheJit) {
            return false;
        }

        $chooses = $read->choices > 0;
        if ($chooses && ($read->countsACaptureThatSets || ($read->countsACapture && true !== $target?->supports(PcreFeature::JitGoesBackIntoACountedCapture)))) {
            return true;
        }

        if ($read->withoutAStart || str_contains($flags, 'A') || self::isAnchored($pattern, str_contains($flags, 'm'), $source ?? '')) {
            return false;
        }

        if ((!$asWritten && $read->endsLinesOnTwo) || (!$read->unicode && $read->properties && $chooses)) {
            return true;
        }

        if (true === $target?->supports(PcreFeature::JitTriesARepeatAVerbGaveUp)) {
            return false;
        }

        return ($read->cuts && $read->repeats)
            || (false !== $target?->supports(PcreFeature::JitKeepsACountPastItsAlternative)
                && ((($read->unicode || $read->miscounts) && $read->counts && $chooses)
                    // The count goes to what stands past another choice.
                    || (true !== $target?->supports(PcreFeature::JitForgetsTheCountOfASkippedClass) && $read->skippedClasses > 0 && $read->choices > $read->skippedClasses)))
            || (true !== $target?->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched) && 0 !== ($read->holds($pattern) & self::MISREAD));
    }

    /**
     * Whether the text alone tells that the pattern holds none of the
     * shapes the JIT of the target may misread, nor any rewrite of it.
     */
    private static function isReadRight(string $source, string $flags, ?PcreTarget $target): bool
    {
        $inBytes = !str_contains($flags, 'u');
        if (($inBytes && (str_contains($source, '\\p') || str_contains($source, '\\P') || str_contains($source, '(*UCP)')))
            || \in_array(StartOptions::newline($source), self::NEWLINES_OF_TWO, true)) {
            return false;
        }

        // A capture may be counted wherever a count has no upper bound.
        return true === $target?->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched) && 0 === LibraryPcre::match('/,\s*\}/', $source)
            && ($target->supports(PcreFeature::JitTriesARepeatAVerbGaveUp)
                || (!str_contains($source, '(*')
                    && (!$target->supports(PcreFeature::JitKeepsACountPastItsAlternative)
                        || ($inBytes && 0 === LibraryPcre::match('/\\\\['.implode('', self::MISCOUNTED).']/', $source)
                            && ($target->supports(PcreFeature::JitForgetsTheCountOfASkippedClass) || 0 === LibraryPcre::match('/\{[\s0]*,/', $source))))));
    }

    private static function isAClass(NodeInterface $node): bool
    {
        return $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode;
    }

    private function note(NodeInterface $node, bool $inAClass): void
    {
        if ($node instanceof PcreVerbNode) {
            $this->cuts = $this->cuts || \in_array($node->name, self::CUTS, true);
            $this->unicode = $this->unicode || \in_array($node->verb, ['UTF', 'UTF8'], true);
            $this->endsLinesOnTwo = $this->endsLinesOnTwo || \in_array($node->verb, self::NEWLINES_OF_TWO, true);
            $this->properties = $this->properties || 'UCP' === $node->verb;
            $this->withoutTheJit = $this->withoutTheJit || 'NO_JIT' === $node->verb;
            $this->withoutAStart = $this->withoutAStart || 'NO_START_OPT' === $node->verb;
        } elseif ($node instanceof AlternationNode) {
            $this->choices++;
        } elseif ($node instanceof UnicodePropNode) {
            $this->properties = $this->properties || $inAClass || !$this->asWritten;
        } elseif ($node instanceof CharTypeNode) {
            $this->miscounts = $this->miscounts || \in_array($node->value, self::MISCOUNTED, true);
        } elseif ($node instanceof GroupNode) {
            $this->lazy = $this->lazy || (GroupType::InlineFlags === $node->type && str_contains((string) $node->flags, 'U'));
        } elseif ($node instanceof QuantifierNode) {
            $min = $node->bounds->min ?? 0;
            $max = $node->bounds?->max;
            $this->repeats = $this->repeats || null === $max;
            $this->counts = $this->counts || $min > 1;
            $this->countsACapture = $this->countsACapture || self::countsACapture($node);
            $this->choices += $min !== $max && (0 === $min || null !== $max) ? 1 : 0;
        }
    }

    private static function captures(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::Named], true);
    }

    /**
     * Whether the item sets the start of the match, a mark, or the groups a
     * call returns. "(*SKIP:m)" looks for a mark, and sets none.
     */
    private static function sets(NodeInterface $node): bool
    {
        return $node instanceof KeepNode
            || ($node instanceof PcreVerbNode && \in_array($node->name, self::MARKS, true) && !\in_array($node->argument, [null, ''], true))
            || ($node instanceof SubroutineNode && [] !== $node->returnedGroups);
    }

    /**
     * Whether the repeat is a capture counted possessively from two or more,
     * without an upper bound.
     */
    private static function countsACapture(QuantifierNode $node): bool
    {
        return QuantifierType::Possessive === $node->type && ($node->bounds->min ?? 0) > 1 && null === $node->bounds?->max && self::captures($node->node);
    }

    private function holds(NodeInterface $node): int
    {
        if ($node instanceof SequenceNode) {
            $holds = 0;
            $before = null;
            foreach ($node->children as $child) {
                $item = !$this->asWritten && self::isASpace($before) && self::isASpace($child) ? self::LENGTHS : $this->holds($child);
                $holds = $this->followedBy($holds, $item);
                $before = $child;
            }

            return $holds;
        }

        if ($node instanceof QuantifierNode) {
            return $this->repeatHolds($node);
        }

        if ($node instanceof GroupNode) {
            if (!\in_array($node->type, self::READ_IN_PLACE, true)) {
                return self::LENGTHS;
            }

            return GroupType::Atomic === $node->type ? self::LENGTHS | $this->leftOnceItMatched($node) : $this->holds($node->child);
        }

        [$min, $max] = $node->accept($this->lengths);
        if ($node instanceof AlternationNode) {
            $holds = $min === $max ? 0 : self::CHOICE | self::LENGTHS;
            foreach ($node->alternatives as $alternative) {
                $holds |= $this->holds($alternative);
            }

            return $holds;
        }

        return $min === $max ? 0 : self::LENGTHS;
    }

    /**
     * Spaces in a row, "  ", may be written as a count, " {2}".
     */
    private static function isASpace(?NodeInterface $node): bool
    {
        return $node instanceof LiteralNode && ' ' === $node->value;
    }

    private function repeatHolds(QuantifierNode $node): int
    {
        $min = $node->bounds->min ?? 0;
        $max = $node->bounds?->max;
        if (0 === $max) {
            return 0;
        }

        if (1 === $min && 1 === $max) {
            return QuantifierType::Possessive === $node->type && $node->node instanceof GroupNode
                ? self::LENGTHS | $this->leftOnceItMatched($node->node)
                : $this->holds($node->node);
        }

        // "a{3}" is one item too, which up to 10.40 counts as one of several
        // lengths.
        $holds = self::LENGTHS;
        if (null === $max && !($this->asWritten && $node->node instanceof GroupNode)) {
            $holds |= self::REPEAT | (1 === $min || $node->node instanceof GroupNode ? self::RUN : 0);
        }

        // PCRE2 writes the first copies of a counted group in place, and the
        // JIT remembers nothing in the one it repeats or may skip. A group
        // repeated lazily from one may be written once.
        if (!$node->node instanceof GroupNode || $min <= (null === $max ? 1 : 0)) {
            $once = 1 === $min && null === $max && ($this->lazy || QuantifierType::Lazy === $node->type);

            return $once && $node->node instanceof GroupNode ? $holds | $this->holds($node->node) : $holds;
        }

        // What a copy ends with stands before the next one.
        $copy = $this->holds($node->node);
        $holds = $this->followedBy($this->followedBy($copy, $copy), $holds);

        return QuantifierType::Possessive === $node->type && 0 !== ($holds & self::REPEAT) ? $holds | self::MISREAD : $holds;
    }

    private function followedBy(int $before, int $after): int
    {
        $misread = ($this->stopsLate && 0 !== ($before & self::CHOICE) && 0 !== ($after & self::REPEAT))
            || ($this->stopsShort && 0 !== ($before & self::LENGTHS) && 0 !== ($after & self::RUN));

        return $before | $after | ($misread ? self::MISREAD : 0);
    }

    /**
     * What the group holds, left once it matched.
     */
    private function leftOnceItMatched(GroupNode $group): int
    {
        $holds = $this->holds($group->child);
        if ($this->asWritten) {
            // No try comes back to a choice it made in the group, and one a
            // character further on reaches what follows no earlier than the
            // one before it, unless the lengths are two characters apart.
            [$min, $max] = $group->child->accept($this->lengths);

            return null !== $max && $max - $min < 2 ? $holds & ~self::CHOICE : $holds;
        }

        if (0 === ($holds & self::REPEAT)) {
            return $holds;
        }

        // An alternative before the last that repeats a choice of
        // characters may be written with one repeated.
        $goesOneWay = !$this->lazy;
        if ($group->child instanceof AlternationNode) {
            foreach (\array_slice($group->child->alternatives, 0, -1) as $alternative) {
                foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $item) {
                    $goesOneWay = $goesOneWay && ([] === $item->getChildren() || AutoPossession::oneCharacter($item));
                }
            }
        }

        return $holds | ($goesOneWay && RunInAtomicGroup::goesOneWay($group, true) ? 0 : self::MISREAD);
    }

    /**
     * Whether every match starts at the start of the subject, as PCRE2 reads
     * it: each alternative opens with "^" without "m", "\A" or "\G", past
     * the options at the start of the pattern alone, no verb. An alternative
     * leaves the options it sets to the next one.
     */
    private static function isAnchored(NodeInterface $node, bool $multiline, string $source): bool
    {
        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (!self::isAnchored($alternative, $multiline, $source)) {
                    return false;
                }

                foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $child) {
                    if ($child instanceof GroupNode && self::holdsNothing($child) && ('' === $source || self::setsOptions($child, $source))) {
                        // Without the source it may be "(?m:)": an "m" it
                        // gives is taken, and none it takes away.
                        $multiline = ('' === $source && $multiline) || self::multiline($child, $multiline);
                    }
                }
            }

            return true;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if ($child instanceof GroupNode && self::setsOptions($child, $source)) {
                    $multiline = self::multiline($child, $multiline);
                } elseif (!$child instanceof CommentNode && !$child instanceof LimitMatchNode && !($child instanceof PcreVerbNode && isset(StartOptions::NAMES[$child->name]))) {
                    return self::isAnchored($child, $multiline, $source);
                }
            }

            return false;
        }

        if ($node instanceof GroupNode) {
            return \in_array($node->type, self::READ_IN_PLACE, true) && self::isAnchored($node->child, self::multiline($node, $multiline), $source);
        }

        return ($node instanceof AnchorNode && '^' === $node->value && !$multiline)
            || ($node instanceof AssertionNode && \in_array($node->value, ['A', 'G'], true));
    }

    /**
     * "(?i)", which PCRE2 compiles to nothing. "(?i:)" is a group that holds
     * nothing.
     */
    private static function setsOptions(GroupNode $group, string $source): bool
    {
        return self::holdsNothing($group) && InlineFlags::setOptionsOnly($source, $group->getStartPosition());
    }

    private static function holdsNothing(GroupNode $group): bool
    {
        return GroupType::InlineFlags === $group->type && $group->child instanceof LiteralNode && '' === $group->child->value;
    }

    private static function multiline(GroupNode $group, bool $multiline): bool
    {
        if (GroupType::InlineFlags !== $group->type) {
            return $multiline;
        }

        return InlineFlags::read(InlineFlags::withoutAsciiOptions($group->flags ?? ''), InlineFlags::LETTERS.'r')?->inForce('m', $multiline) ?? $multiline;
    }
}
