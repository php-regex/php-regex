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
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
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
 * already. It remembers where the run of a repeat ended or started
 * (detect_early_fail(), in pcre2_jit_compile.c), and a later try that
 * reaches the repeat there:
 *
 * - up to 10.42, after a choice of several lengths: in "/(?:19|1)\d+99/" on
 *   "1999" the try after "19" runs over "99" and fails, and the one after
 *   "1" is refused, where the interpreter finds "1999";
 * - up to 10.42, in an atomic group or a group counted possessively, once
 *   included, which is left once it matched: "/(?>9+?)1/" finds nothing in
 *   "991"; but in one that goes one way and that nothing takes a character
 *   before, as in "/(?>9+)1/" (see RunInAtomicGroup::goesOneWay());
 * - up to 10.37, after any item of several lengths: "/-?\w+a/" finds nothing
 *   in "b ba";
 * - up to 10.49, where "(*PRUNE)", "(*SKIP)" or "(*THEN)" gives up what was
 *   read before it: "/b+?(*PRUNE)ab/" finds nothing in "bbab".
 *
 * It also looks for the first characters of a match before it tries one, and
 * may ask for more of them than the pattern does: from 10.45, whose
 * scan_prefix() keeps one count for all the alternatives it goes through, to
 * 10.49, under UTF and beside the types of MISCOUNTED, the count of another
 * item, so that "/(?:ab|b)\w{2}/u" finds nothing in "baa"; up to 10.50 in
 * bytes, a class that holds a property and may be skipped,
 * "/aaaa[\p{L}\d]?/" finding nothing in "aaaa".
 *
 * Going straight to those characters, it starts a match between "\r" and
 * "\n" too where the two end a line, which the interpreter passes over:
 * "/(*ANYCRLF)[^a]b?c/" finds "\nc" in "a\r\nc" up to 10.50.
 *
 * How the JIT reads such a pattern turns on much more: what is captured,
 * how deep the groups stand, in which order the alternatives come, and
 * whether a repeat has brackets, "(?:\d)+", past which it remembers nothing.
 * None of that is read here. Every pattern that holds one of these shapes is
 * told, most of which the JIT reads right, and a repeat in brackets counts
 * as one without: so a pattern that is not told has no edit that takes
 * brackets, an item or an alternative out and leaves one that is.
 *
 * @internal
 */
final class JitMisreading
{
    /**
     * What a part of the pattern holds, together: a choice of several
     * lengths, an item of several lengths or that an edit may write as one,
     * a repeat without bound, one of those that takes a character at least,
     * a repeat the JIT may misread, an item that may take a character, and a
     * repeat the JIT may misread after such an item alone.
     */
    private const CHOICE = 1;
    private const LENGTHS = 2;
    private const REPEAT = 4;
    private const RUN = 8;
    private const MISREAD = 16;
    private const TAKES = 32;
    private const READ_RIGHT_FIRST = 64;

    /**
     * The verbs that give up what was read before them.
     */
    private const CUTS = ['PRUNE', 'SKIP', 'THEN'];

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
     * The groups that take no character.
     */
    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * The groups the JIT reads a repeat of in place; it remembers nothing
     * past any other.
     */
    private const READ_IN_PLACE = [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named, GroupType::InlineFlags, GroupType::BranchReset, GroupType::Atomic];

    /**
     * Whether the pattern starts with an option that turns the JIT or its
     * start optimizations off.
     */
    private bool $turnedOff = false;

    /**
     * What the pattern holds, wherever it stands: UTF, a newline of
     * NEWLINES_OF_TWO, a type of MISCOUNTED, a property of Unicode or
     * "(*UCP)", a verb of CUTS, a repeat without bound, a count from two or
     * more, and a choice or an item the match may skip, as "a?", or skip a
     * part of, as "a{2,3}".
     */
    private bool $unicode;

    private bool $endsLinesOnTwo = false;

    private bool $miscounts = false;

    private bool $properties = false;

    private bool $cuts = false;

    private bool $repeats = false;

    private bool $counts = false;

    private bool $chooses = false;

    /**
     * Whether "U" may make a repeat lazy.
     */
    private bool $lazy;

    private readonly LengthRangeCalculator $lengths;

    /**
     * @param bool $stopsShort whether the JIT refuses a run after an item of several lengths, as up to 10.37
     */
    private function __construct(
        NodeInterface $pattern,
        string $flags,
        private readonly bool $stopsShort
    ) {
        $this->unicode = str_contains($flags, 'u');
        $this->lazy = str_contains($flags, 'U');
        $nodes = [$pattern];
        while (null !== $node = array_pop($nodes)) {
            $this->note($node);
            foreach ($node->getChildren() as $child) {
                // The members of a class are written as alternatives too.
                if ($node instanceof CharClassNode && $child instanceof AlternationNode) {
                    array_push($nodes, ...$child->getChildren());
                } else {
                    $nodes[] = $child;
                }
            }
        }
        $this->lengths = new LengthRangeCalculator($this->unicode);
    }

    /**
     * Whether the JIT of the target may misread the pattern, or one an edit
     * makes of it.
     *
     * @param string|null $source the body the pattern was read from, which tells "(?i)" from "(?i:)"; without it an option set before "^" is read as a group there
     */
    public static function mayMisread(NodeInterface $pattern, string $flags, ?string $source, ?PcreTarget $target): bool
    {
        $read = new self($pattern, $flags, true !== $target?->supports(PcreFeature::JitTriesARepeatPastAShortRun));
        if ($read->turnedOff || str_contains($flags, 'A') || self::isAnchored($pattern, str_contains($flags, 'm'), $source ?? '')) {
            return false;
        }

        if ($read->endsLinesOnTwo || (!$read->unicode && $read->properties && $read->chooses)) {
            return true;
        }

        if (true === $target?->supports(PcreFeature::JitTriesARepeatAVerbGaveUp)) {
            return false;
        }

        return ($read->cuts && $read->repeats)
            || (false !== $target?->supports(PcreFeature::JitKeepsACountPastItsAlternative) && ($read->unicode || $read->miscounts) && $read->counts && $read->chooses)
            || (true !== $target?->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace) && 0 !== ($read->holds($pattern) & self::MISREAD));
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
     * Whether the text alone tells that the JIT of the target reads the
     * pattern right, and any rewrite of it.
     */
    private static function isReadRight(string $source, string $flags, ?PcreTarget $target): bool
    {
        $inBytes = !str_contains($flags, 'u');
        if (($inBytes && (str_contains($source, '\\p') || str_contains($source, '\\P') || str_contains($source, '(*UCP)')))
            || \in_array(StartOptions::newline($source), self::NEWLINES_OF_TWO, true)) {
            return false;
        }

        return true === $target?->supports(PcreFeature::JitTriesARepeatAVerbGaveUp)
            || (true === $target?->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace) && !str_contains($source, '(*')
                && (!$target->supports(PcreFeature::JitKeepsACountPastItsAlternative)
                    || ($inBytes && 0 === LibraryPcre::match('/\\\\['.implode('', self::MISCOUNTED).']/', $source))));
    }

    private function note(NodeInterface $node): void
    {
        if ($node instanceof PcreVerbNode) {
            $this->cuts = $this->cuts || \in_array($node->name, self::CUTS, true);
            $this->unicode = $this->unicode || \in_array($node->verb, ['UTF', 'UTF8'], true);
            $this->endsLinesOnTwo = $this->endsLinesOnTwo || \in_array($node->verb, self::NEWLINES_OF_TWO, true);
            $this->properties = $this->properties || 'UCP' === $node->verb;
            $this->turnedOff = $this->turnedOff || \in_array($node->verb, ['NO_JIT', 'NO_START_OPT'], true);
        } elseif ($node instanceof AlternationNode) {
            $this->chooses = true;
        } elseif ($node instanceof UnicodePropNode) {
            $this->properties = true;
        } elseif ($node instanceof CharTypeNode) {
            $this->miscounts = $this->miscounts || \in_array($node->value, self::MISCOUNTED, true);
        } elseif ($node instanceof GroupNode) {
            $this->lazy = $this->lazy || (GroupType::InlineFlags === $node->type && str_contains((string) $node->flags, 'U'));
        } elseif ($node instanceof QuantifierNode) {
            $min = $node->bounds->min ?? 0;
            $max = $node->bounds?->max;
            $this->repeats = $this->repeats || null === $max;
            $this->counts = $this->counts || $min > 1;
            $this->chooses = $this->chooses || ($min !== $max && (0 === $min || null !== $max));
        }
    }

    private function holds(NodeInterface $node): int
    {
        if ($node instanceof SequenceNode) {
            $holds = 0;
            foreach ($node->children as $child) {
                $holds = $this->followedBy($holds, $this->holds($child));
            }

            return $holds;
        }

        if ($node instanceof QuantifierNode) {
            return $this->repeatHolds($node);
        }

        if ($node instanceof GroupNode) {
            if (!\in_array($node->type, self::READ_IN_PLACE, true)) {
                return self::LENGTHS | (\in_array($node->type, self::LOOKAROUNDS, true) ? 0 : self::TAKES);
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

        // Spaces in a row may be written as a count.
        return (0 === $max ? 0 : self::TAKES)
            | ($min === $max && !($node instanceof LiteralNode && str_contains($node->value, '  ')) ? 0 : self::LENGTHS);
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

        // "a{3}" is one item too, which up to 10.42 counts as one of several
        // lengths.
        $holds = self::LENGTHS | self::TAKES;
        if (null === $max) {
            $holds |= self::REPEAT | (1 === $min || $node->node instanceof GroupNode ? self::RUN : 0);
        }

        // PCRE2 writes the first copies of a counted group in place, and the
        // JIT remembers nothing in the one it repeats or may skip.
        if (!$node->node instanceof GroupNode || $min <= (null === $max ? 1 : 0)) {
            return $holds;
        }

        // What a copy ends with stands before the next one.
        $copy = $this->holds($node->node);
        $holds = $this->followedBy($this->followedBy($copy, $copy), $holds);

        return QuantifierType::Possessive === $node->type && 0 !== ($holds & self::REPEAT) ? $holds | self::MISREAD : $holds;
    }

    private function followedBy(int $before, int $after): int
    {
        $misread = (0 !== ($before & self::CHOICE) && 0 !== ($after & self::REPEAT))
            || (0 !== ($before & self::TAKES) && 0 !== ($after & self::READ_RIGHT_FIRST))
            || ($this->stopsShort && 0 !== ($before & self::LENGTHS) && 0 !== ($after & self::RUN));

        return $before | $after | ($misread ? self::MISREAD : 0);
    }

    /**
     * What the group holds, left once it matched.
     */
    private function leftOnceItMatched(GroupNode $group): int
    {
        $holds = $this->holds($group->child);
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

        return $holds | ($goesOneWay && RunInAtomicGroup::goesOneWay($group, true) ? self::READ_RIGHT_FIRST : self::MISREAD);
    }

    /**
     * Whether every match starts at the start of the subject, as PCRE2 reads
     * it: each alternative opens with "^" without "m", "\A" or "\G". An
     * alternative leaves the options it sets to the next one.
     */
    private static function isAnchored(NodeInterface $node, bool $multiline, string $source): bool
    {
        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (!self::isAnchored($alternative, $multiline, $source)) {
                    return false;
                }

                foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $child) {
                    if ($child instanceof GroupNode && self::setsOptions($child, $source)) {
                        $multiline = self::multiline($child, $multiline);
                    }
                }
            }

            return true;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if ($child instanceof GroupNode && self::setsOptions($child, $source)) {
                    $multiline = self::multiline($child, $multiline);
                } elseif (!$child instanceof CommentNode && !$child instanceof PcreVerbNode && !$child instanceof LimitMatchNode) {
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
        return GroupType::InlineFlags === $group->type && $group->child instanceof LiteralNode && '' === $group->child->value
            && InlineFlags::setOptionsOnly($source, $group->getStartPosition());
    }

    private static function multiline(GroupNode $group, bool $multiline): bool
    {
        if (GroupType::InlineFlags !== $group->type) {
            return $multiline;
        }

        return InlineFlags::read(InlineFlags::withoutAsciiOptions($group->flags ?? ''))?->inForce('m', $multiline) ?? $multiline;
    }
}
