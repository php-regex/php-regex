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

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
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
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\NodeWalker;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\InlineFlags;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\TraversalAction;

/**
 * The matches the JIT of PCRE2 10.35 to 10.49 loses at a repeat of one
 * character, and the rewrites that would make it lose another.
 *
 * The JIT remembers where the last run of a repeat ended, and refuses a
 * later try that reaches the repeat at that place or before it: the run of
 * the first one went over every end the later one could give. Past the first
 * item of more than one length it remembers where the run started too, and
 * refuses a try from there on only (detect_early_fail(), in
 * pcre2_jit_compile.c). That is wrong where a try starts the repeat earlier
 * than the one before it did, or gave up a run it had not gone over:
 *
 * - up to 10.42, alternatives before the first repeat end in another order
 *   than the one they are tried in, "19|1", or two characters apart or more,
 *   where the next start of the match may reach the repeat earlier: "b|abac".
 *   PCRE2 took them for an item of one length. In "/(?:19|1)\d+99/" on
 *   "1999", the try after "19" runs over "99" and fails, and the one after
 *   "1" is refused, where the interpreter finds "1999". The same
 *   alternatives as "1|19" lose nothing;
 * - up to 10.42, an atomic group holds the repeat in an alternative before
 *   its last, or after an item of more than one length: what is refused
 *   there is read another way, which the group would have left alone.
 *   "/(?>a+|a)a/" finds "aa" in "aaa", where nothing matches, and from 10.38
 *   on "/(?>.??b*)aa/" finds "xaa" in "bxaa", where "aa" is the match;
 * - up to 10.42, an atomic group holds the first repeat, lazy: "/(?>9+?)1/"
 *   finds nothing in "991";
 * - up to 10.49, "(*PRUNE)", "(*SKIP)" or "(*THEN)" gives up what was read
 *   before it, as the end of an atomic group around the pattern would:
 *   "/b+?(*PRUNE)ab/" finds nothing in "bbab";
 * - up to 10.37, a repeat after an item of more than one length, "\w+" in
 *   "/-?\w+a/", stops after one character where the character written after
 *   it does not follow: "b ba" matches nothing.
 *
 * PCRE2 remembers nothing past a repeated or optional group, "(?:\d)+", a
 * group repeated no time, "(?:x){0}", a lookaround, a condition, a call, a
 * reference, the group it refers to, a verb or a callout, nor in groups
 * nested five deep; nor where every match starts at the start of the
 * subject, nor under "(*NO_JIT)" and "(*NO_START_OPT)". What a rewrite
 * takes out may be the one item of the pattern that kept the match.
 *
 * The walk is the one of PCRE2, read wider in a few places, where a repeat
 * the JIT reads right counts as misread: alternatives no subject matches at
 * one start, "(?:https|ftp)", count as two lengths; an item of one reading,
 * ".?+", counts as one with several; a verb reaches the whole pattern, and U
 * holds from its start; a repeat before a character is taken to match that
 * character, as PCRE2 makes no other possessive. The releases walk in four
 * ways, each known here by the last one that has it. A target before 10.37
 * is read as PHP 7.4 and 8.0 bundle 10.35, with the corrections of 10.36.
 *
 * @phpstan-type State array{count: int, min: int, max: int, ordered: bool, open: bool, past: int|null}
 *
 * @internal
 */
final class JitEarlyFail
{
    private const UP_TO_10_36 = '10.36';
    private const UP_TO_10_37 = '10.37';
    private const UP_TO_10_42 = '10.42';
    private const UP_TO_10_49 = '10.49';

    /**
     * The groups PCRE2 walks into; it stops at any other.
     */
    private const WALKED = [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named, GroupType::InlineFlags, GroupType::BranchReset, GroupType::Atomic];

    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * The count of repeats the walk stops at, and the depth of groups.
     */
    private const STOPPED = 4;
    private const DEEPEST = 4;

    /**
     * The verbs that give up what was read before them.
     */
    private const CUTS = ['PRUNE', 'SKIP', 'THEN'];

    /**
     * The items a pattern may start with that leave the walk alone.
     */
    private const SETTINGS = [
        'UTF', 'UTF8', 'UCP', 'CR', 'LF', 'CRLF', 'ANY', 'ANYCRLF', 'NUL', 'BSR_ANYCRLF', 'BSR_UNICODE',
        'NO_AUTO_POSSESS', 'NO_DOTSTAR_ANCHOR', 'NOTEMPTY', 'NOTEMPTY_ATSTART',
    ];

    /**
     * A length no pattern PCRE2 compiles has, which bounds a product.
     */
    private const TOO_LONG = 1 << 28;

    /**
     * The repeats the JIT misreads, by node.
     *
     * @var array<int, true>
     */
    private array $misread = [];

    /**
     * The repeats that stop after one character up to 10.37, by node, with
     * the character written after each.
     *
     * @var array<int, string>
     */
    private array $stoppedShort = [];

    /**
     * What follows each item of a sequence, by node: the literal the JIT
     * looks for as it runs a repeat, or the item an edit may leave one in
     * the place of. Up to 10.37 alone.
     *
     * @var array<int, NodeInterface>
     */
    private array $next = [];

    /**
     * The offsets of the items a repeat is misread without.
     *
     * @var array<int, true>
     */
    private array $needed = [];

    /**
     * The offset up to which every item stays: that of the last one that
     * follows a repeat an edit before it may make stop after one character.
     */
    private int $keptUpTo = -1;

    /**
     * The offsets of the runs of one character a repeat in their place is
     * misread without.
     *
     * @var array<int, true>
     */
    private array $neededRuns = [];

    /**
     * The groups a reference or a condition reads, by node: the offset of
     * the last reference where an edit may take each of them out, else null.
     *
     * @var array<int, int|null>
     */
    private array $referredTo = [];

    /**
     * The references an edit may take out, by node.
     *
     * @var array<int, true>
     */
    private array $emptyReferences = [];

    /**
     * The nodes read as if they were not there.
     *
     * @var array<int, true>
     */
    private array $gone = [];

    private bool $callouts = false;

    /**
     * Whether a verb gives up what was read before it.
     */
    private bool $cuts = false;

    /**
     * Whether an edit may write an item of one length as a count, which
     * PCRE2 takes for one of several: "(?:a){3}" as "a{3}".
     */
    private bool $mayCount = false;

    private bool $unicode;

    private bool $ungreedy;

    /**
     * @param self::UP_TO_*       $upTo      the last release that walks as the one read does
     * @param bool                $withEdits whether the walk goes past what an edit may take out
     * @param list<NodeInterface> $gone      nodes read as if they were not there
     */
    private function __construct(
        NodeInterface $pattern,
        string $flags,
        private readonly string $upTo,
        private readonly bool $withEdits,
        array $gone = [],
    ) {
        foreach ($gone as $node) {
            $this->gone[spl_object_id($node)] = true;
        }

        $this->unicode = str_contains($flags, 'u');
        $this->ungreedy = str_contains($flags, 'U');
        $this->readSettings($pattern);
        if ($withEdits && $this->stopsRunsShort()) {
            $this->stoppedShort = (new self($pattern, $flags, $upTo, false, $gone))->stoppedShort;
        }

        if ((self::UP_TO_10_49 !== $upTo || $this->cuts) && !str_contains($flags, 'A') && !self::isAnchored($pattern, str_contains($flags, 'm'))) {
            $this->node($pattern, ['count' => 0, 'min' => 0, 'max' => 0, 'ordered' => true, 'open' => false, 'past' => null], 0, $this->cuts, false);
        }
    }

    /**
     * How many repeats of the pattern the JIT of the target misreads.
     */
    public static function misreadRepeats(RegexNode $regex, PcreTarget $target): int
    {
        $misread = [];
        foreach (self::readings($target, $regex->source) as $upTo) {
            $misread += (new self($regex->pattern, $regex->flags, $upTo, false))->misreadPlaces();
        }

        return \count($misread);
    }

    /**
     * The ways the JIT of the target may read the pattern, each to give to
     * ofEdits(): none for a release that misreads no repeat of it. Before
     * 10.38 a rewrite has to hold for the two ways there are, and an
     * unknown target may have any.
     *
     * @param string|null $source the pattern as written, or null where it is not known
     *
     * @return list<self::UP_TO_*>
     */
    public static function readings(?PcreTarget $target, ?string $source): array
    {
        $readings = [];
        if (true !== $target?->supports(PcreFeature::JitTriesARepeatPastAShortRun)) {
            $readings = [self::UP_TO_10_36, self::UP_TO_10_37];
        }

        if (false !== $target?->supports(PcreFeature::JitTriesARepeatPastAShortRun) && true !== $target?->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace)) {
            $readings[] = self::UP_TO_10_42;
        }

        // From 10.43 on a pattern with no verb loses nothing.
        if (false !== $target?->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace) && true !== $target?->supports(PcreFeature::JitTriesARepeatAVerbGaveUp)
            && str_contains($source ?? '(*', '(*')) {
            $readings[] = self::UP_TO_10_49;
        }

        return $readings;
    }

    /**
     * Whether the JIT of the target misreads a repeat of the rewrite it does
     * not misread in the pattern as written: a pattern that loses a match
     * already is made no worse. A repeat is the same in both where all that
     * is read before it, and the repeat, are written alike (RepeatPlaces);
     * one that cannot be found again counts as misread in the rewrite alone.
     */
    public static function misreadsMoreIn(RegexNode $rewrite, RegexNode $written, ?PcreTarget $target): bool
    {
        $startOptions = StartOptions::of($written->source ?? '');
        foreach (self::readings($target, $written->source) as $upTo) {
            $after = (new self($rewrite->pattern, $rewrite->flags, $upTo, false))->misreadPlaces();
            if ([] === $after) {
                continue;
            }

            $before = (new self($written->pattern, $written->flags, $upTo, false))->misreadPlaces();
            if ([] === $before || [] !== array_diff_key(RepeatPlaces::of($rewrite, $after, $startOptions), RepeatPlaces::of($written, $before, $startOptions))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The pattern read for the edits that take an item out of it: the
     * brackets around one character or one repeat, a choice of single
     * characters written as a class, a group repeated no time, an optional
     * lookaround, a reference to an empty group. The walk goes past each as
     * if it were gone, so one item is judged with the others out: the advice
     * about several may be followed at once.
     *
     * @param self::UP_TO_*       $upTo one of readings()
     * @param list<NodeInterface> $gone what else an edit takes out, read as if it were not there
     */
    public static function ofEdits(NodeInterface $pattern, string $flags, string $upTo, array $gone = []): self
    {
        return new self($pattern, $flags, $upTo, true, $gone);
    }

    /**
     * Whether a repeat is misread here, or would be without an item to keep,
     * that is not in the other reading of the same tree, where a repeat is
     * the same node.
     */
    public function misreadsMoreThan(self $other): bool
    {
        return [] !== array_diff_key($this->misread, $other->misread)
            || [] !== array_diff_assoc($this->stoppedShort, $other->stoppedShort)
            || [] !== array_diff_key($this->needed, $other->needed)
            || $this->keptUpTo > $other->keptUpTo;
    }

    /**
     * Whether a repeat the JIT reads right is misread once the item that
     * starts at the offset, a group or its quantifier, is taken out. Of
     * several items that each keep the match, the one the walk meets last is
     * needed, and the others are not.
     */
    public function needsTheItemAt(int $offset): bool
    {
        return isset($this->needed[$offset]) || $offset <= $this->keptUpTo;
    }

    /**
     * Whether a repeat without bound is misread in the place of the run that
     * starts at the offset, one character or a group of one repeated, or
     * after the fewest characters that run takes: "\d?" in
     * "/(?:19|1)\d?\d*99/", which finds "199" where "/(?:19|1)\d*99/" does
     * not.
     */
    public function needsTheRunAt(int $offset): bool
    {
        return isset($this->neededRuns[$offset]) || $offset <= $this->keptUpTo;
    }

    /**
     * The repeats misread, by node, each with what tells how.
     *
     * @return array<int, string>
     */
    private function misreadPlaces(): array
    {
        $places = [];
        foreach ($this->misread + $this->stoppedShort as $id => $how) {
            $places[$id] = (isset($this->misread[$id]) ? 'misread' : '').($this->stoppedShort[$id] ?? '');
        }

        return $places;
    }

    /**
     * Whether a repeat before a literal may stop after one character.
     */
    private function stopsRunsShort(): bool
    {
        return self::UP_TO_10_36 === $this->upTo || self::UP_TO_10_37 === $this->upTo;
    }

    /**
     * What the whole pattern says before the walk: its settings, and the
     * groups read again.
     */
    private function readSettings(NodeInterface $pattern): void
    {
        /** @var list<BackrefNode> $references */
        $references = [];
        $conditions = [];
        NodeWalker::walk($pattern, function (NodeInterface $node) use (&$references, &$conditions): ?TraversalAction {
            if ($node instanceof ConditionalNode) {
                $conditions[spl_object_id($node->condition)] = true;
            } elseif ($node instanceof BackrefNode) {
                $references[] = $node;
            } elseif ($node instanceof CalloutNode) {
                $this->callouts = true;
            } elseif ($node instanceof PcreVerbNode) {
                $this->unicode = $this->unicode || \in_array($node->verb, ['UTF', 'UTF8'], true);
                $this->cuts = $this->cuts || \in_array($node->name, self::CUTS, true);
            } elseif ($node instanceof GroupNode && GroupType::InlineFlags === $node->type) {
                $this->ungreedy = $this->ungreedy || str_contains($node->flags ?? '', 'U');
            }

            return null;
        });

        if ([] === $references) {
            return;
        }

        // The references to one name or number read the same groups, which
        // may be many: they are looked up once.
        $index = GroupIndex::of($pattern);
        $sameGroups = [];
        foreach ($references as $reference) {
            $read = isset($conditions[spl_object_id($reference)]) ? 'condition' : 'reference';
            $sameGroups[$read.' '.self::name($reference, $index)][] = $reference;
        }

        // One calculator measures the groups, which may hold each other.
        $lengths = new LengthRangeCalculator();
        foreach ($sameGroups as $references) {
            $groups = $index->groupsReferencedBy($references[0]);
            $mayGo = $this->withEdits && [] !== $groups && !isset($conditions[spl_object_id($references[0])]);
            foreach ($groups as $group) {
                $mayGo = $mayGo && [0, 0] === $group->accept($lengths);
            }

            $offset = null;
            if ($mayGo) {
                foreach ($references as $reference) {
                    $this->emptyReferences[spl_object_id($reference)] = true;
                    $offset = $reference->getStartPosition();
                }
            }

            foreach ($groups as $group) {
                $id = spl_object_id($group);
                $this->referredTo[$id] = null === $offset || (\array_key_exists($id, $this->referredTo) && null === $this->referredTo[$id])
                    ? null
                    : max($offset, $this->referredTo[$id] ?? 0);
            }
        }
    }

    /**
     * What the reference names, a number written one way: "\g{01}" as "\1",
     * and a relative one, "\g{-1}", as the number it stands for where it is
     * written.
     */
    private static function name(BackrefNode $reference, GroupIndex $index): string
    {
        $next = $index->nextNumberAt($reference);
        $signed = strpbrk($reference->ref, '+-');
        if (false === $signed || null === $next) {
            $number = trim($reference->ref, '\\g{} ');

            return Ascii::isDigit($number) ? '#'.(int) $number : $reference->ref;
        }

        $offset = (int) $signed;

        return '#'.($offset < 0 ? $next + $offset : $next + $offset - 1);
    }

    /**
     * Whether an edit may take the reference out: every group it reads is
     * empty, "()" or "(\b)".
     */
    private function mayGo(NodeInterface $node): bool
    {
        return isset($this->emptyReferences[spl_object_id($node)]);
    }

    /**
     * Whether every match starts at the start of the subject, as PCRE2 reads
     * it before the walk: each alternative opens with "^" without "m", "\A"
     * or "\G". An alternative leaves the options it sets to the next one.
     */
    private static function isAnchored(NodeInterface $node, bool $multiline): bool
    {
        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (!self::isAnchored($alternative, $multiline)) {
                    return false;
                }

                foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $child) {
                    if ($child instanceof GroupNode && self::setsOptions($child)) {
                        $multiline = self::multiline($child, $multiline);
                    }
                }
            }

            return true;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if ($child instanceof GroupNode && self::setsOptions($child)) {
                    $multiline = self::multiline($child, $multiline);
                } elseif (!$child instanceof CommentNode && !$child instanceof PcreVerbNode && !$child instanceof LimitMatchNode) {
                    return self::isAnchored($child, $multiline);
                }
            }

            return false;
        }

        if ($node instanceof GroupNode) {
            return \in_array($node->type, self::WALKED, true) && self::isAnchored($node->child, self::multiline($node, $multiline));
        }

        return ($node instanceof AnchorNode && '^' === $node->value && !$multiline)
            || ($node instanceof AssertionNode && \in_array($node->value, ['A', 'G'], true));
    }

    private static function multiline(GroupNode $group, bool $multiline): bool
    {
        if (GroupType::InlineFlags !== $group->type) {
            return $multiline;
        }

        return InlineFlags::read(InlineFlags::withoutAsciiOptions($group->flags ?? ''))?->inForce('m', $multiline) ?? $multiline;
    }

    /**
     * The state after the node: how many repeats the walk met, the fewest
     * and the most characters read so far, whether the ways to read them are
     * tried from the shortest to the longest, whether what is atomic around
     * the node may read them another way, and the offset of the item an edit
     * takes out that the walk went past last.
     *
     * @param State $state
     * @param bool  $atomic  whether an atomic group holds the node, or a verb gives it up
     * @param bool  $retried whether what is atomic holds an alternative after the node's
     *
     * @return State
     */
    private function node(NodeInterface $node, array $state, int $depth, bool $atomic, bool $retried): array
    {
        if (isset($this->gone[spl_object_id($node)])) {
            return $state;
        }

        if ($this->mayGo($node)) {
            return self::past($state, $node);
        }

        if ($node instanceof SequenceNode) {
            if ($this->stopsRunsShort()) {
                $this->readNext($node);
            }

            foreach ($node->children as $child) {
                $state = $this->node($child, $state, $depth, $atomic, $retried);
                if ($state['count'] >= self::STOPPED) {
                    break;
                }
            }

            return $state;
        }

        if ($node instanceof AlternationNode) {
            return $this->alternatives($node, $state, $depth, $atomic, $retried);
        }

        if ($node instanceof GroupNode) {
            return $this->group($node, $state, $depth, $atomic, $retried, 1);
        }

        if ($node instanceof QuantifierNode) {
            return $node->node instanceof GroupNode
                ? $this->repeatedGroup($node, $node->node, $state, $depth, $atomic, $retried)
                : $this->repeatedItem($node, $state, $atomic, $retried);
        }

        if (self::isOfAnyLength($node)) {
            return self::counted($state);
        }

        $width = $this->width($node);
        if (null !== $width) {
            return self::longer($state, $width);
        }

        $reads = $node instanceof AnchorNode || $node instanceof AssertionNode || $node instanceof KeepNode
            || $node instanceof CommentNode || $node instanceof LimitMatchNode
            || ($node instanceof PcreVerbNode && \in_array($node->verb, self::SETTINGS, true));

        return $reads ? $state : self::stopped($state);
    }

    /**
     * What the JIT may find after each item of the sequence. An item PCRE2
     * compiles to nothing is gone past; the brackets, the reference and the
     * repeat an edit may take out may leave a character there.
     */
    private function readNext(SequenceNode $sequence): void
    {
        $next = null;
        foreach (array_reverse($sequence->children) as $item) {
            if (null !== $next) {
                $this->next[spl_object_id($item)] = $next;
            }

            $nothing = $item instanceof CommentNode || $item instanceof LimitMatchNode || isset($this->gone[spl_object_id($item)])
                || ($item instanceof LiteralNode && '' === $item->value) || ($item instanceof GroupNode && self::setsOptions($item))
                || ($item instanceof QuantifierNode && 0 === $item->bounds?->max && !$item->node instanceof GroupNode);
            if (!$nothing) {
                $mayGo = $this->withEdits && ($item instanceof GroupNode || $item instanceof QuantifierNode || $this->mayGo($item));
                $next = $mayGo || null !== self::character($item) ? $item : null;
            }
        }
    }

    /**
     * @param State $state
     *
     * @return State
     */
    private function alternatives(AlternationNode $node, array $state, int $depth, bool $atomic, bool $retried): array
    {
        $after = null;
        $left = \count($node->alternatives);
        foreach ($node->alternatives as $alternative) {
            $read = $this->node($alternative, $state, $depth, $atomic, $retried || ($atomic && --$left > 0));
            if (null === $after) {
                $after = $read;

                continue;
            }

            $after = [
                'count' => max($after['count'], $read['count']),
                'min' => min($after['min'], $read['min']),
                'max' => max($after['max'], $read['max']),
                'ordered' => $after['ordered'] && $read['ordered'] && $after['max'] <= $read['min'],
                'open' => $after['open'] || $read['open'] || $after['min'] !== $read['max'] || $after['max'] !== $read['min'],
                'past' => $read['past'] === $state['past'] ? $after['past'] : $read['past'],
            ];
        }

        $after ??= $state;

        // From 10.43 on they are an item of more than one length.
        return self::UP_TO_10_49 === $this->upTo ? self::counted($after) : $after;
    }

    /**
     * @param State $state
     * @param int   $copies how many times in a row PCRE2 compiles the group
     *
     * @return State
     */
    private function group(GroupNode $group, array $state, int $depth, bool $atomic, bool $retried, int $copies): array
    {
        if (self::setsOptions($group)) {
            return $state;
        }

        // Up to 10.36 PCRE2 goes into a group of one alternative however deep
        // it is, and makes a loop of three copies or more.
        $choice = $group->child instanceof AlternationNode;
        $inPlace = self::UP_TO_10_36 === $this->upTo && !$choice && 1 === $copies;
        $stops = (!$inPlace && $depth >= self::DEEPEST) || (self::UP_TO_10_36 === $this->upTo && !$choice && $copies > 2) || !$this->isWalked($group);
        if (($stops || (self::UP_TO_10_49 === $this->upTo && $choice)) && $this->withEdits && $this->mayLoseItsBrackets($group)) {
            $state = self::past($state, $group);

            return $choice ? self::longer($state, 1) : $this->node($group->child, $state, $depth, $atomic, $retried);
        }

        $id = spl_object_id($group);
        $lastReference = $this->referredTo[$id] ?? null;
        if ($stops || (\in_array($group->type, [GroupType::Capturing, GroupType::Named], true) && ($this->callouts || (null === $lastReference && \array_key_exists($id, $this->referredTo))))) {
            return self::stopped($state);
        }

        if (null !== $lastReference) {
            // Without its references the group is walked into.
            $state['past'] = $lastReference;
        }

        // An atomic group in no other reads what is before it for good.
        $open = $state['open'];
        if (GroupType::Atomic === $group->type) {
            $state['open'] = $atomic && $open;
            $atomic = true;
        }

        for ($left = $copies - 1; $left >= 0 && $state['count'] < self::STOPPED; $left--) {
            $before = $state;
            $state = $this->node($group->child, $state, $inPlace ? $depth : $depth + 1, $atomic, $retried);
            $min = $state['min'] - $before['min'];
            $max = $state['max'] - $before['max'];
            if (GroupType::Atomic === $group->type) {
                // One end for each try: what follows never sees the others.
                $state['ordered'] = $before['ordered'] && ($before['min'] === $before['max'] || $min === $max);
            }

            // A copy that repeats nothing leaves the ones after it to add
            // their lengths, however many they are.
            if ($left > 0 && $state['count'] === $before['count']) {
                $state['min'] += (int) min($left * $min, self::TOO_LONG);
                $state['max'] += (int) min($left * $max, self::TOO_LONG);
                $state['ordered'] = $state['ordered'] && $min === $max;

                break;
            }
        }

        if (GroupType::Atomic === $group->type) {
            $state['open'] = $open;
        }

        return $state;
    }

    /**
     * @param State $state
     *
     * @return State
     */
    private function repeatedGroup(QuantifierNode $node, GroupNode $group, array $state, int $depth, bool $atomic, bool $retried): array
    {
        $bounds = $node->bounds;
        if (null === $bounds) {
            return self::stopped($state); // Unreachable from a parsed pattern: only a node built by hand has no bounds.
        }

        if ($this->withEdits) {
            if (0 === $bounds->max || (0 === $bounds->min && \in_array($group->type, self::LOOKAROUNDS, true))) {
                return self::past($state, $node);
            }

            if ($this->readsAsOneItem($group)) {
                if ($bounds->min !== $bounds->max) {
                    return $this->repeatedGroupOfOneItem($node, $group, $state, $depth, $atomic, $retried);
                }

                $this->mayCount = $this->mayCount || $bounds->min > 1;
                if ((self::UP_TO_10_36 === $this->upTo && $bounds->min > 2) || (self::UP_TO_10_49 === $this->upTo && QuantifierType::Possessive === $node->type)) {
                    return self::past($this->longerByCount($state, $bounds->min), $node);
                }
            }
        }

        $state = $this->copies($node, $group, $state, $depth, $atomic, $retried);

        return $bounds->min === $bounds->max ? $state : self::stopped($state);
    }

    /**
     * The copies of the group PCRE2 compiles before the one it repeats or
     * may skip, "(?:...){2,3}" being "(?:...)(?:...)(?:...)?": none for a
     * group it may skip, or repeats from one.
     *
     * @param State $state
     *
     * @return State
     */
    private function copies(QuantifierNode $node, GroupNode $group, array $state, int $depth, bool $atomic, bool $retried): array
    {
        $possessive = QuantifierType::Possessive === $node->type;
        $copies = ($node->bounds->min ?? 0) - (null === $node->bounds?->max ? 1 : 0);
        if ($copies < 1 || ($possessive && self::UP_TO_10_49 === $this->upTo)) {
            return self::stopped($state);
        }

        if (!$possessive) {
            return $this->group($group, $state, $depth, $atomic, $retried, $copies);
        }

        // "(?:...){2}+" is an atomic group around the copies.
        $open = $state['open'];
        $state['open'] = $atomic && $open;
        $state = $this->group($group, $state, self::UP_TO_10_36 === $this->upTo ? $depth : $depth + 1, true, $retried, $copies);
        $state['open'] = $open;

        return $state;
    }

    /**
     * A group an edit may write as the one item it holds, or take out beside
     * that item.
     *
     * @param State $state
     *
     * @return State
     */
    private function repeatedGroupOfOneItem(QuantifierNode $node, GroupNode $group, array $state, int $depth, bool $atomic, bool $retried): array
    {
        $this->noteRun($node, $state, $atomic, $retried);

        $min = $node->bounds->min ?? 0;
        $unbounded = null === $node->bounds?->max;
        $repeat = $group->child instanceof QuantifierNode ? $group->child : null;

        // The first copy of "(?:x+){1,2}" is the repeat it holds, with the
        // group in place or not.
        if (null !== $repeat && null === $repeat->bounds?->max && $min > ($unbounded ? 1 : 0) && $depth < self::DEEPEST) {
            return self::past($this->copies($node, $group, $state, $depth, $atomic, $retried), $node);
        }

        // "(?:x?){2,}" is written "x*" too.
        $state = self::past($state, $node);

        return $unbounded
            ? $this->remembered($node, $repeat->node ?? $group->child, $min * ($repeat?->bounds->min ?? 1), $state, $atomic, $retried)
            : self::counted($state);
    }

    /**
     * @param State $state
     *
     * @return State
     */
    private function repeatedItem(QuantifierNode $node, array $state, bool $atomic, bool $retried): array
    {
        $bounds = $node->bounds;
        $anyLength = self::isOfAnyLength($node->node);
        $width = $anyLength ? 1 : $this->width($node->node);
        if (0 === $bounds?->max) {
            return $state;
        }

        if ($this->mayGo($node->node)) {
            return self::past($state, $node);
        }

        if (null === $bounds || null === $width) {
            return self::stopped($state);
        }

        // Without "u" a letter of several bytes repeats its last one.
        $state = self::longer($state, $width - 1);
        if (1 === $bounds->min && 1 === $bounds->max) {
            return $anyLength ? self::counted($state) : self::longer($state, 1);
        }

        if (!$anyLength && null === $bounds->max) {
            return $this->remembered($node, $node->node, $bounds->min, $state, $atomic, $retried);
        }

        // "\d{2,3}" cut to "\d{2}" is still an item PCRE2 counts.
        if ($bounds->min <= 1) {
            $this->noteRun($node, $state, $atomic, $retried);
        }

        return $anyLength || $bounds->min !== $bounds->max ? self::counted($state) : $this->longerByCount($state, $bounds->min);
    }

    /**
     * @param State $state
     */
    private function noteRun(QuantifierNode $run, array $state, bool $atomic, bool $retried): void
    {
        // Up to 10.37 what an alternative follows is misread first, or from
        // one: "\d*" written "\d+" where the run before it took one.
        if ($this->withEdits && (($retried && $this->stopsRunsShort()) || $this->mayStartEarlier($run, $state, $atomic, true))) {
            $this->neededRuns[$run->getStartPosition()] = true;
        }
    }

    /**
     * A repeat without bound, whose last run the JIT remembers.
     *
     * @param NodeInterface $item  what it repeats, or what an edit may write it to repeat
     * @param int           $min   the fewest it takes
     * @param State         $state
     *
     * @return State
     */
    private function remembered(QuantifierNode $node, NodeInterface $item, int $min, array $state, bool $atomic, bool $retried): array
    {
        if ($min > 1) {
            // "a{2,}" is "a{2}", then "a*"; a class stays one item.
            $state = $this->longerByCount($state, $min);
            if (self::isClass($item)) {
                return self::counted($state);
            }
        }

        $first = 0 === $state['count'];
        $again = ($retried || ($atomic && $state['open'])) && ($first || 1 === $min || !$this->stopsRunsShort());
        if ($again || $this->mayStartEarlier($node, $state, $atomic, 1 === $min)) {
            // The item an edit would take out stays, and stops the walk.
            if (null !== $state['past']) {
                $this->needed[$state['past']] = true;

                return self::stopped($state);
            }

            $this->misread[spl_object_id($node)] = true;
        } elseif (0 === $min) {
            // In an atomic group "9*?9+?" keeps "9+?" from being the first.
            $this->noteRun($node, $state, $atomic, $retried);
        }

        if (1 === $min && (!$first || $this->mayCount)) {
            $this->noteStop($node, $item);
        }

        $state['count'] += $first ? 2 : 1;
        $state['open'] = $state['open'] || QuantifierType::Possessive !== $node->type;

        return $state;
    }

    /**
     * A repeat after an item of more than one length, which up to 10.37 may
     * stop after one character where a literal follows it. An edit before it
     * may make it one, and an edit after it may write the literal there:
     * they all stay, but where the pattern as written loses the match.
     */
    private function noteStop(QuantifierNode $node, NodeInterface $item): void
    {
        $id = spl_object_id($node);
        $next = $this->next[$id] ?? null;
        if (null === $next || null !== self::character($item) || (QuantifierType::Greedy !== $node->type && !$this->ungreedy)) {
            return;
        }

        if (!$this->withEdits) {
            $this->stoppedShort[$id] = self::character($next) ?? '';
        } elseif (!isset($this->stoppedShort[$id])) {
            $this->keptUpTo = max($this->keptUpTo, $next->getStartPosition());
        }
    }

    /**
     * Whether a later try may start the first repeat of the pattern, written
     * where the node stands, earlier than the one before it did.
     *
     * @param State $state
     * @param bool  $fromOne whether the repeat takes one character at least
     */
    private function mayStartEarlier(QuantifierNode $node, array $state, bool $atomic, bool $fromOne): bool
    {
        if (0 !== $state['count']) {
            return false;
        }

        if ($atomic && $fromOne && ($this->ungreedy || QuantifierType::Lazy === $node->type)) {
            return true;
        }

        return self::UP_TO_10_49 !== $this->upTo && (!$state['ordered'] || $state['max'] - $state['min'] > 1);
    }

    /**
     * Whether an edit may write the group as the one item it holds, or take
     * it out beside that item: a character, with what it looks at, a choice
     * of characters, a class, or a repeat of one, "(?:x*)+" being "x*".
     */
    private function readsAsOneItem(GroupNode $group): bool
    {
        $repeat = $group->child instanceof QuantifierNode && 0 !== $group->child->bounds?->max ? $group->child : null;

        return \in_array($group->type, [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named], true)
            && $this->readsOneCharacter($repeat->node ?? $group->child);
    }

    private function readsOneCharacter(NodeInterface $node): bool
    {
        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (!$this->readsOneCharacter($alternative)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof SequenceNode) {
            $read = 0;
            foreach ($node->children as $child) {
                $looks = $child instanceof AnchorNode || $child instanceof AssertionNode || $child instanceof CommentNode
                    || ($child instanceof GroupNode && (self::setsOptions($child) || \in_array($child->type, self::LOOKAROUNDS, true)));
                if (!$looks && (++$read > 1 || !$this->readsOneCharacter($child))) {
                    return false;
                }
            }

            return 1 === $read;
        }

        if ($node instanceof GroupNode) {
            return \in_array($node->type, [GroupType::NonCapturing, GroupType::InlineFlags], true) && $this->readsOneCharacter($node->child);
        }

        return 1 === $this->width($node);
    }

    /**
     * Whether the group holds one item, or nothing, that reads alike without
     * the brackets, or a choice of characters a class reads.
     */
    private function mayLoseItsBrackets(GroupNode $group): bool
    {
        if ($group->child instanceof AlternationNode) {
            foreach ($group->child->alternatives as $alternative) {
                if (1 !== $this->width($alternative)) {
                    return false;
                }
            }

            return \in_array($group->type, [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named], true);
        }

        return \in_array($group->type, [GroupType::NonCapturing, GroupType::Atomic], true)
            && !$group->child instanceof GroupNode && !$group->child instanceof QuantifierNode
            && (!$group->child instanceof SequenceNode || [] === $group->child->children);
    }

    /**
     * Whether PCRE2 goes into the group: into no atomic one from 10.43 on.
     */
    private function isWalked(GroupNode $group): bool
    {
        return \in_array($group->type, self::WALKED, true) && (self::UP_TO_10_49 !== $this->upTo || GroupType::Atomic !== $group->type);
    }

    /**
     * The character PCRE2 compiles the item to, or its start, a class of one
     * included, or null for another item.
     */
    private static function character(NodeInterface $item): ?string
    {
        if ($item instanceof QuantifierNode) {
            // "a{1,3}" is "a", then "a{0,2}".
            return 1 === $item->bounds?->min && null !== $item->bounds->max ? self::character($item->node) : null;
        }

        if ($item instanceof CharClassNode) {
            return $item->isNegated ? null : self::character($item->expression);
        }

        if ($item instanceof LiteralNode) {
            return '' === $item->value ? null : $item->value[0];
        }

        return $item instanceof CharLiteralNode || $item instanceof ControlCharNode ? '#'.$item->codePoint : null;
    }

    /**
     * Whether PCRE2 compiles the item to a class: of several characters, or
     * of none, "[^a]" being one item too.
     */
    private static function isClass(NodeInterface $item): bool
    {
        return $item instanceof AlternationNode || ($item instanceof CharClassNode && null === self::character($item->expression));
    }

    /**
     * "(?i)", which PCRE2 compiles to nothing.
     */
    private static function setsOptions(GroupNode $group): bool
    {
        return GroupType::InlineFlags === $group->type && $group->child instanceof LiteralNode && '' === $group->child->value;
    }

    private static function isOfAnyLength(NodeInterface $node): bool
    {
        return $node instanceof CharTypeNode && \in_array($node->value, ['R', 'X'], true);
    }

    /**
     * How many characters the item reads, null for one that is no text.
     */
    private function width(NodeInterface $node): ?int
    {
        if ($node instanceof LiteralNode) {
            return $this->unicode ? mb_strlen($node->value, 'UTF-8') : \strlen($node->value);
        }

        return ($node instanceof CharTypeNode && !self::isOfAnyLength($node)) || $node instanceof CharLiteralNode || $node instanceof ControlCharNode
            || $node instanceof DotNode || $node instanceof CharClassNode || $node instanceof UnicodePropNode ? 1 : null;
    }

    /**
     * @param State $state
     *
     * @return State
     */
    private static function longer(array $state, int $width): array
    {
        $state['min'] += $width;
        $state['max'] += $width;

        return $state;
    }

    /**
     * "a{3}", an item of more than one length up to 10.42, and of one from
     * 10.43 on.
     *
     * @param State $state
     *
     * @return State
     */
    private function longerByCount(array $state, int $count): array
    {
        if (self::UP_TO_10_49 !== $this->upTo) {
            $state['count'] = max($state['count'], 1);
        }

        return self::longer($state, $count);
    }

    /**
     * After an item of more than one length, the JIT remembers where a run
     * started too, and what is atomic may read the item another way.
     *
     * @param State $state
     *
     * @return State
     */
    private static function counted(array $state): array
    {
        $state['count'] = max($state['count'], 1);
        $state['open'] = true;

        return $state;
    }

    /**
     * @param State $state
     *
     * @return State
     */
    private static function stopped(array $state): array
    {
        $state['count'] = self::STOPPED;

        return $state;
    }

    /**
     * @param State $state
     *
     * @return State
     */
    private static function past(array $state, NodeInterface $item): array
    {
        $state['past'] = $item->getStartPosition();

        return $state;
    }
}
