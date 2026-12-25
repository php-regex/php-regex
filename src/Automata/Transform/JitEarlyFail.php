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
use PHPRegex\Parser\TraversalAction;

/**
 * The matches the JIT of PCRE2 10.35 to 10.42 loses at a repeat of one
 * character, and the rewrites that would make it lose one more.
 *
 * The JIT remembers where the last run of a repeat ended, and refuses a
 * later try that reaches the repeat at that place or before it: the run of
 * the first one went over every end the later one could give. That holds
 * where no try starts the repeat earlier than the one before it did. Past
 * the first item of more than one length PCRE2 remembers where the run
 * started too, and refuses no other; but it took alternatives of two lengths
 * for an item of one (detect_early_fail(), in pcre2_jit_compile.c). In
 * "/(?:19|1)\d+99/" on "1999", the try after "19" runs over "99" and fails,
 * and the one after "1" is refused, where the interpreter finds "1999".
 * Three ways lead there:
 *
 * - alternatives before the repeat end in another order than the one they
 *   are tried in, "19|1", or two characters apart or more, where the next
 *   start of the match may reach the repeat earlier: "b|abac". So the same
 *   alternatives as "1|19" lose nothing;
 * - an atomic group holds the repeat in an alternative before its last:
 *   "/(?>9*+..+|1)9/" finds "19" in "119", where nothing matches;
 * - an atomic group holds the repeat, lazy: "/(?>9+?)1/" finds nothing in
 *   "991".
 *
 * PCRE2 remembers nothing past a repeated or optional group, "(?:\d)+", a
 * group repeated no time, "(?:x){0}", a lookaround, a condition, a call, a
 * reference, the group it refers to, a verb or a callout, nor in groups
 * nested five deep; nor where every match starts at the start of the
 * subject, nor under "(*NO_JIT)" and "(*NO_START_OPT)". What a rewrite
 * takes out may be the one item of the pattern that kept the match.
 *
 * The walk is the one of PCRE2 10.39 to 10.42, read wider in one place:
 * alternatives no subject matches at one start, "(?:https|ftp)", count as
 * two lengths. 10.43 corrected it, and a target older than that release is
 * read as 10.42 is.
 *
 * @phpstan-type State array{count: int, min: int, max: int, ordered: bool, past: int|null}
 *
 * @internal
 */
final class JitEarlyFail
{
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
     * The offsets of the items a repeat is misread without.
     *
     * @var array<int, true>
     */
    private array $needed = [];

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

    private bool $unicode;

    private bool $ungreedy;

    /**
     * @param bool                $withEdits whether the walk goes past what an edit may take out
     * @param list<NodeInterface> $gone      nodes read as if they were not there
     */
    private function __construct(
        NodeInterface $pattern,
        string $flags,
        private readonly bool $withEdits,
        array $gone = [],
    ) {
        foreach ($gone as $node) {
            $this->gone[spl_object_id($node)] = true;
        }

        $this->unicode = str_contains($flags, 'u');
        $this->ungreedy = str_contains($flags, 'U');
        $this->readSettings($pattern);

        if (!str_contains($flags, 'A') && !self::isAnchored($pattern, str_contains($flags, 'm'))) {
            $this->node($pattern, ['count' => 0, 'min' => 0, 'max' => 0, 'ordered' => true, 'past' => null], 0, false, false);
        }
    }

    /**
     * How many repeats of the pattern the JIT before 10.43 misreads.
     */
    public static function misreadRepeats(RegexNode $regex): int
    {
        return \count((new self($regex->pattern, $regex->flags, false))->misread);
    }

    /**
     * Whether the JIT of the target misreads a repeat of any pattern. One of
     * an unknown release may.
     */
    public static function mayMisread(?PcreTarget $target): bool
    {
        return true !== $target?->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace);
    }

    /**
     * Whether the JIT before 10.43 misreads more repeats in the rewrite than
     * in the pattern as written: a pattern that loses a match already is
     * made no worse.
     */
    public static function misreadsMoreIn(RegexNode $rewrite, RegexNode $written): bool
    {
        $misread = self::misreadRepeats($rewrite);

        return $misread > 0 && $misread > self::misreadRepeats($written);
    }

    /**
     * The pattern read for the edits that take an item out of it: the
     * brackets around one character or one repeat, a choice of single
     * characters written as a class, a group repeated no time, an optional
     * lookaround, a reference to an empty group. The walk goes past each as
     * if it were gone, so one item is judged with the others out: the advice
     * about several may be followed at once.
     *
     * @param list<NodeInterface> $gone what else an edit takes out, read as if it were not there
     */
    public static function ofEdits(NodeInterface $pattern, string $flags, array $gone = []): self
    {
        return new self($pattern, $flags, true, $gone);
    }

    /**
     * Whether a repeat is misread here, or would be without an item to keep,
     * that is not in the other reading of the same pattern. A repeat misread
     * in the place of another counts for none: the pattern lost a match
     * already.
     */
    public function misreadsMoreThan(self $other): bool
    {
        return \count($this->misread) > \count($other->misread) || [] !== array_diff_key($this->needed, $other->needed);
    }

    /**
     * Whether a repeat the JIT reads right is misread once the item that
     * starts at the offset, a group or its quantifier, is taken out. Of
     * several items that each keep the match, the one the walk meets last is
     * needed, and the others are not.
     */
    public function needsTheItemAt(int $offset): bool
    {
        return isset($this->needed[$offset]);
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
        return isset($this->neededRuns[$offset]);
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

        $empty = [];
        foreach ($sameGroups as $references) {
            $groups = $index->groupsReferencedBy($references[0]);
            $mayGo = $this->withEdits && [] !== $groups && !isset($conditions[spl_object_id($references[0])]);
            foreach ($groups as $group) {
                $mayGo = $mayGo && ($empty[spl_object_id($group)] ??= [0, 0] === $group->child->accept(new LengthRangeCalculator()));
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
     * What the reference names: a relative number, "\g{-1}", as the number
     * it stands for where it is written.
     */
    private static function name(BackrefNode $reference, GroupIndex $index): string
    {
        $next = $index->nextNumberAt($reference);
        $signed = strpbrk($reference->ref, '+-');
        if (false === $signed || null === $next) {
            return $reference->ref;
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
     * or "\G".
     */
    private static function isAnchored(NodeInterface $node, bool $multiline): bool
    {
        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (!self::isAnchored($alternative, $multiline)) {
                    return false;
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
     * tried from the shortest to the longest, and the offset of the item an
     * edit takes out that the walk went past last.
     *
     * @param State $state
     * @param bool  $atomic  whether an atomic group holds the node
     * @param bool  $retried whether that group holds an alternative after the node's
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
                'past' => $read['past'] === $state['past'] ? $after['past'] : $read['past'],
            ];
        }

        return $after ?? $state;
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

        if ($depth >= self::DEEPEST && $this->withEdits && $this->mayLoseItsBrackets($group)) {
            return $this->node($group->child, self::past($state, $group), $depth, $atomic, $retried);
        }

        $id = spl_object_id($group);
        $lastReference = $this->referredTo[$id] ?? null;
        if ($depth >= self::DEEPEST || !\in_array($group->type, self::WALKED, true)
            || (\in_array($group->type, [GroupType::Capturing, GroupType::Named], true) && ($this->callouts || (null === $lastReference && \array_key_exists($id, $this->referredTo))))) {
            return self::stopped($state);
        }

        if (null !== $lastReference) {
            // Without its references the group is walked into.
            $state['past'] = $lastReference;
        }

        if (GroupType::Atomic === $group->type) {
            $atomic = true;
            $retried = false;
        }

        for ($left = $copies - 1; $left >= 0 && $state['count'] < self::STOPPED; $left--) {
            $before = $state;
            $state = $this->node($group->child, $state, $depth + 1, $atomic, $retried);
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

            if ($bounds->min !== $bounds->max && $this->readsAsOneItem($group)) {
                return $this->repeatedGroupOfOneItem($node, $group, $state, $depth, $atomic, $retried);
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
        $min = $node->bounds->min ?? 0;
        $unbounded = null === $node->bounds?->max;
        if (0 === $min || ($unbounded && ($possessive || 1 === $min))) {
            return self::stopped($state);
        }

        // "(?:...){2}+" is an atomic group around the two copies.
        return $possessive
            ? $this->group($group, $state, $depth + 1, true, false, $min)
            : $this->group($group, $state, $depth, $atomic, $retried, $unbounded ? $min - 1 : $min);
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
        $this->noteRun($node, $state, $atomic);

        $min = $node->bounds->min ?? 0;
        $unbounded = null === $node->bounds?->max;
        $inner = $group->child instanceof QuantifierNode ? $group->child->bounds : null;

        // The first copy of "(?:x+){1,2}" is the repeat it holds, with the
        // group in place or not.
        if (null !== $inner && null === $inner->max && $inner->min <= 1 && $min > ($unbounded ? 1 : 0) && $depth < self::DEEPEST) {
            return self::past($this->copies($node, $group, $state, $depth, $atomic, $retried), $node);
        }

        // "(?:x?){2,}" is written "x*" too.
        $state = self::past($state, $node);

        return $unbounded && ($min <= 1 || 0 === $inner?->min) ? $this->remembered($node, $state, $atomic, $retried) : self::counted($state);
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

        if (!$anyLength && null === $bounds->max && $bounds->min <= 1) {
            return $this->remembered($node, $state, $atomic, $retried);
        }

        // "\d{2,3}" cut to "\d{2}" is still an item PCRE2 counts.
        if ($bounds->min <= 1) {
            $this->noteRun($node, $state, $atomic);
        }

        return self::counted($state);
    }

    /**
     * @param State $state
     */
    private function noteRun(QuantifierNode $run, array $state, bool $atomic): void
    {
        if ($this->withEdits && $this->mayStartEarlier($run, $state, $atomic, true)) {
            $this->neededRuns[$run->getStartPosition()] = true;
        }
    }

    /**
     * A repeat whose last run the JIT remembers.
     *
     * @param State $state
     *
     * @return State
     */
    private function remembered(QuantifierNode $node, array $state, bool $atomic, bool $retried): array
    {
        if ($retried || $this->mayStartEarlier($node, $state, $atomic, 1 === $node->bounds?->min)) {
            // The item an edit would take out stays, and stops the walk.
            if (null !== $state['past']) {
                $this->needed[$state['past']] = true;

                return self::stopped($state);
            }

            $this->misread[spl_object_id($node)] = true;
        } elseif (0 === $node->bounds?->min) {
            // In an atomic group "9*?9+?" keeps "9+?" from being the first.
            $this->noteRun($node, $state, $atomic);
        }

        $state['count'] += 0 === $state['count'] ? 2 : 1;

        return $state;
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
        return 0 === $state['count'] && (
            !$state['ordered']
            || $state['max'] - $state['min'] > 1
            || ($atomic && $fromOne && ($this->ungreedy || QuantifierType::Lazy === $node->type))
        );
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
     * After an item of more than one length, the JIT remembers where a run
     * started too, and refuses no other.
     *
     * @param State $state
     *
     * @return State
     */
    private static function counted(array $state): array
    {
        $state['count'] = max($state['count'], 1);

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
