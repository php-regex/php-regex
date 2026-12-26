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

namespace PHPRegex\Transpiler\Target\JavaScript;

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Transpiler\Exception\TranspileException;

/**
 * Where JavaScript keeps captures and repeats otherwise than PCRE, found
 * once a pattern is printed for it:
 *
 * - a reference to a group that has not matched matches the empty string
 *   in JavaScript, and fails in PCRE: "(a)|b\1" matches "b" in JavaScript
 *   alone, and a reference inside its own group always matches empty;
 * - each repetition of a group starts with the groups it holds unset in
 *   JavaScript, where PCRE keeps what an earlier repetition captured:
 *   "(?:(a)|b)+" on "ab" captures "a" in PCRE, nothing in JavaScript;
 * - JavaScript never takes a repetition that matches empty past the
 *   minimum, where PCRE takes one and stops: "(a?)+" on "a" captures the
 *   empty string in PCRE, "a" in JavaScript, and "(?:a|(?=b)|.)*" matches
 *   "" in "b" in PCRE, where JavaScript backtracks into the repetition for
 *   the dot. The two agree where the empty repetition sets no group and
 *   is tried after every longer one: PCRE then goes on from where
 *   JavaScript does, in the same state, once more;
 * - JavaScript matches a lookbehind right to left, where PCRE matches it
 *   left to right: a branch of more than one length may be split
 *   otherwise, "(?<=(ab|a)b?)c" on "abc" captures "ab" in PCRE, "a" in
 *   JavaScript; of a group repeated in it, JavaScript keeps the leftmost
 *   capture, "(?<=(.){2})" on "ab" captures "a"; and a reference to a group
 *   of the same lookbehind is read before its group, where PCRE reads it
 *   after, or after where PCRE reads it before. A branch of one length
 *   with no group repeated in it is split the same way.
 *
 * Each case is refused; a pattern that holds none prints as it reads.
 *
 * @internal
 */
final class CaptureSemantics
{
    private const MAX_EMPTINESS_STEPS = 100_000;

    private int $emptinessSteps = 0;

    /**
     * @var list<int> the groups whose reading met a reference inside them, once per meeting
     */
    private array $cycles = [];

    /**
     * @var array<int, bool> whether each node read so far may match empty, keyed by its object id; an answer that met a reference inside a group being read is not kept
     */
    private array $emptyNodes = [];

    /**
     * @var array<int, bool> whether each node asked so far may try an empty match before a longer one, keyed by its object id
     */
    private array $emptyFirst = [];

    /**
     * @var array<int, bool> whether each node asked so far may match empty with a group set, keyed by its object id
     */
    private array $settingWhenEmpty = [];

    /**
     * @var array<int, bool> whether each node asked so far may match a character, keyed by its object id
     */
    private array $consuming = [];

    /**
     * @var array<int, int> each capturing group's number, keyed by the node's object id
     */
    private array $numbers = [];

    /**
     * @var array<int, GroupNode> each capturing group by its number
     */
    private array $groups = [];

    /**
     * @var array<int, true> the groups whose emptiness is being read, so a reference inside its own group ends the reading
     */
    private array $reading = [];

    /**
     * @var array<string, int>
     */
    private array $names = [];

    /**
     * The groups as PCRE numbers them, which a relative reference counts.
     */
    private GroupIndex $index;

    private ?NodeInterface $divergent = null;

    /**
     * Whether /U or "(?U)" may swap greedy and lazy somewhere in the pattern.
     */
    private bool $ungreedy = false;

    private string $reason = '';

    /**
     * Whether the pattern is read in UTF-8 characters, as its lookbehinds
     * are measured.
     */
    private bool $unicode = false;

    /**
     * The first construct whose captures JavaScript reads otherwise, with
     * the reason, or null when there is none.
     *
     * @return array{string, NodeInterface}|null
     */
    public static function firstDivergence(RegexNode $ast): ?array
    {
        $check = new self();
        $check->unicode = $ast->isUnicode();
        $check->ungreedy = str_contains($ast->flags, 'U') || 1 === LibraryPcre::match('/\\(\\?[\\^a-zA-Z]*U/', (string) $ast->source);
        $check->index = GroupIndex::of($ast->pattern);
        $check->number($ast->pattern);
        $check->walk($ast->pattern, []);

        return null === $check->divergent ? null : [$check->reason, $check->divergent];
    }

    private function number(NodeInterface $node): void
    {
        if ($node instanceof GroupNode && (GroupType::Capturing === $node->type || GroupType::Named === $node->type)) {
            $this->numbers[spl_object_id($node)] = $number = \count($this->numbers) + 1;
            $this->groups[$number] = $node;
            if (null !== $node->name) {
                // Two groups share a name only under (?J), which is refused.
                $this->names[$node->name] = $number;
            }
        }

        foreach ($node->getChildren() as $child) {
            $this->number($child);
        }
    }

    /**
     * The groups certain to have matched once the node has, given those
     * certain before it. A reference inside its own group finds it not yet
     * matched, as JavaScript does.
     *
     * @param array<int, bool> $set the groups certain to have matched before the node
     *
     * @return array<int, bool>
     */
    private function walk(NodeInterface $node, array $set): array
    {
        if (null !== $this->divergent) {
            return $set;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $set = $this->walk($child, $set);
            }

            return $set;
        }

        if ($node instanceof AlternationNode) {
            $common = null;
            foreach ($node->alternatives as $alternative) {
                $after = $this->walk($alternative, $set);
                $common = null === $common ? $after : array_intersect_key($common, $after);
            }

            return $common ?? $set;
        }

        if ($node instanceof GroupNode) {
            return $this->walkGroup($node, $set);
        }

        if ($node instanceof QuantifierNode) {
            return $this->walkQuantifier($node, $set);
        }

        if ($node instanceof BackrefNode) {
            $number = $this->referenced($node);
            if (null === $number || true !== ($set[$number] ?? false)) {
                $this->diverge('A backreference to a group that may not have matched cannot be carried into JavaScript: there it matches the empty string, where PCRE fails.', $node);
            }
        }

        return $set;
    }

    /**
     * @param array<int, bool> $set
     *
     * @return array<int, bool>
     */
    private function walkGroup(GroupNode $node, array $set): array
    {
        if (GroupType::LookbehindPositive === $node->type || GroupType::LookbehindNegative === $node->type) {
            $this->checkLookbehind($node);
        }

        $after = $this->walk($node->child, $set);
        $number = $this->numbers[spl_object_id($node)] ?? null;
        if (null !== $number) {
            return [$number => true] + $after;
        }

        // A negative assertion holds when its groups have not matched.
        return GroupType::LookaheadNegative === $node->type || GroupType::LookbehindNegative === $node->type ? $set : $after;
    }

    /**
     * @param array<int, bool> $set
     *
     * @return array<int, bool>
     */
    private function walkQuantifier(QuantifierNode $node, array $set): array
    {
        $after = $this->walk($node->node, $set);
        $bounds = $node->bounds;
        if (null === $bounds) {
            return $set;
        }

        $held = $this->capturesIn($node->node);
        $optional = null === $bounds->max || $bounds->max > $bounds->min;
        if ([] !== $held && $optional && $this->setsGroupWhenEmpty($node->node)) {
            $this->diverge('A capturing group in a repetition that may match empty cannot be carried into JavaScript: PCRE takes an empty repetition and the groups it sets, JavaScript never does.', $node);
        }

        if ($optional && $this->matchesEmpty($node->node) && $this->prefersEmpty($node->node)) {
            $this->diverge('A repetition that may match empty before it tries a longer match cannot be carried into JavaScript: PCRE takes the empty repetition and stops, JavaScript backtracks into it for a longer one.', $node);
        }

        if ([] !== array_diff_key($held, $after) && (null === $bounds->max || $bounds->max > 1)) {
            $this->diverge('A capturing group a repetition may leave unset cannot be carried into JavaScript: there each repetition unsets it, where PCRE keeps what it last matched.', $node);
        }

        return $bounds->min > 0 ? $after : $set;
    }

    /**
     * JavaScript matches a lookbehind right to left. A negative one keeps no
     * group, but a reference to one of its own groups is read in the other
     * order all the same.
     */
    private function checkLookbehind(GroupNode $node): void
    {
        $reference = $this->referenceTo($node->child, $this->capturesIn($node->child));
        if (null !== $reference) {
            $this->diverge('A backreference to a group of the same lookbehind cannot be carried into JavaScript: JavaScript matches a lookbehind right to left, and reads the reference and its group in the other order.', $reference);
        }

        if (GroupType::LookbehindPositive !== $node->type) {
            return;
        }

        $branches = $node->child instanceof AlternationNode ? $node->child->alternatives : [$node->child];
        foreach ($branches as $branch) {
            if ([] !== $this->capturesIn($branch) && !$this->hasOneLength($branch)) {
                $this->diverge('A capturing group in a lookbehind of more than one length cannot be carried into JavaScript: JavaScript matches a lookbehind right to left, and may split it otherwise than PCRE.', $node);
            }
        }

        $repeated = $this->repeatedCapture($node->child);
        if (null !== $repeated) {
            $this->diverge('A capturing group repeated in a lookbehind cannot be carried into JavaScript: matching it right to left, JavaScript keeps the leftmost capture, where PCRE keeps the rightmost.', $repeated);
        }
    }

    private function hasOneLength(NodeInterface $node): bool
    {
        [$min, $max] = $node->accept(new LengthRangeCalculator($this->unicode));

        return $min === $max;
    }

    /**
     * The first reference under the node to one of the groups given, or null.
     *
     * @param array<int, true> $groups
     */
    private function referenceTo(NodeInterface $node, array $groups): ?BackrefNode
    {
        if ($node instanceof BackrefNode) {
            $number = $this->referenced($node);

            return null !== $number && isset($groups[$number]) ? $node : null;
        }

        foreach ($node->getChildren() as $child) {
            $reference = $this->referenceTo($child, $groups);
            if (null !== $reference) {
                return $reference;
            }
        }

        return null;
    }

    /**
     * The first repetition under the node that may repeat a capturing group
     * it holds, or null.
     */
    private function repeatedCapture(NodeInterface $node): ?QuantifierNode
    {
        if ($node instanceof QuantifierNode && [] !== $this->capturesIn($node->node)) {
            $max = $node->bounds?->max;
            if (null === $max || $max > 1) {
                return $node;
            }
        }

        foreach ($node->getChildren() as $child) {
            $repeated = $this->repeatedCapture($child);
            if (null !== $repeated) {
                return $repeated;
            }
        }

        return null;
    }

    /**
     * Whether the node may try an empty match before a longer one where it
     * stands: a lazy repetition that may be left out, an alternative that
     * may match empty ahead of one that may not, or an item of a sequence
     * that does either while every other item may match empty. /U makes
     * every greedy repetition lazy. An assertion matches empty whatever it
     * holds, and is tried once. It is asked of each node once: a repetition
     * asks it of all it holds.
     */
    private function prefersEmpty(NodeInterface $node): bool
    {
        return $this->emptyFirst[spl_object_id($node)] ??= $this->readsEmptyFirst($node);
    }

    private function readsEmptyFirst(NodeInterface $node): bool
    {
        if ($node instanceof QuantifierNode) {
            $lazy = QuantifierType::Lazy === $node->type || ($this->ungreedy && QuantifierType::Greedy === $node->type);

            return ($lazy && self::mayBeLeftOut($node)) || $this->prefersEmpty($node->node);
        }

        if ($node instanceof AlternationNode) {
            $consumingAfter = false;
            foreach (array_reverse($node->alternatives) as $alternative) {
                if ($this->prefersEmpty($alternative) || ($consumingAfter && $this->matchesEmpty($alternative))) {
                    return true;
                }

                $consumingAfter = $consumingAfter || $this->consumes($alternative);
            }

            return false;
        }

        if ($node instanceof SequenceNode) {
            return $this->oneAsTheOthersMatchEmpty($node, $this->prefersEmpty(...));
        }

        if ($node instanceof GroupNode && self::isLookaround($node)) {
            return false;
        }

        foreach ($node->getChildren() as $child) {
            if ($this->prefersEmpty($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an item of the sequence answers yes while every other one may
     * match empty.
     *
     * @param \Closure(NodeInterface): bool $asked
     */
    private function oneAsTheOthersMatchEmpty(SequenceNode $sequence, \Closure $asked): bool
    {
        $reading = null;
        foreach ($sequence->children as $index => $child) {
            if (!$asked($child)) {
                continue;
            }

            $reading ??= $this->itemsThatRead($sequence, 2);
            if ([] === $reading || [$index] === $reading) {
                return true;
            }

            if (\count($reading) > 1) {
                return false;
            }
        }

        return false;
    }

    /**
     * The first items of the sequence that never match empty, no more than
     * asked for.
     *
     * @return list<int>
     */
    private function itemsThatRead(SequenceNode $sequence, int $most): array
    {
        $reading = [];
        foreach ($sequence->children as $index => $child) {
            if (!$this->matchesEmpty($child)) {
                $reading[] = $index;
                if ($most === \count($reading)) {
                    break;
                }
            }
        }

        return $reading;
    }

    /**
     * Whether the node may match empty with a capturing group set: a group
     * that may match empty, or one in a lookahead or a lookbehind that
     * holds. A negative assertion sets none.
     */
    private function setsGroupWhenEmpty(NodeInterface $node): bool
    {
        return $this->settingWhenEmpty[spl_object_id($node)] ??= $this->readsGroupSetWhenEmpty($node);
    }

    private function readsGroupSetWhenEmpty(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode) {
            if (GroupType::LookaheadNegative === $node->type || GroupType::LookbehindNegative === $node->type) {
                return false;
            }

            if (isset($this->numbers[spl_object_id($node)]) && $this->matchesEmpty($node->child)) {
                return true;
            }

            return self::isLookaround($node) ? [] !== $this->capturesIn($node->child) : $this->setsGroupWhenEmpty($node->child);
        }

        if ($node instanceof SequenceNode) {
            return $this->oneAsTheOthersMatchEmpty($node, $this->setsGroupWhenEmpty(...));
        }

        if ($node instanceof QuantifierNode && 0 === $node->bounds?->max) {
            return false;
        }

        foreach ($node->getChildren() as $child) {
            if ($this->setsGroupWhenEmpty($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the repetition may be taken no time at all: "?", "*", "{0,n}".
     */
    private static function mayBeLeftOut(QuantifierNode $node): bool
    {
        return 0 === $node->bounds?->min;
    }

    /**
     * @return array<int, true>
     */
    private function capturesIn(NodeInterface $node): array
    {
        $held = [];
        $number = $this->numbers[spl_object_id($node)] ?? null;
        if (null !== $number) {
            $held[$number] = true;
        }

        foreach ($node->getChildren() as $child) {
            $held += $this->capturesIn($child);
        }

        return $held;
    }

    /**
     * Whether the node may match the empty string; anything not read as a
     * character, an assertion among them, is taken to. A reference matches
     * what its group matched, and PCRE fails one to a group not set: it
     * may match empty where its group may. One inside its own group, which
     * JavaScript reads as empty, is refused on its own.
     */
    private function matchesEmpty(NodeInterface $node): bool
    {
        $id = spl_object_id($node);
        if (isset($this->emptyNodes[$id])) {
            return $this->emptyNodes[$id];
        }

        if (++$this->emptinessSteps > self::MAX_EMPTINESS_STEPS) {
            throw new TranspileException('Capture emptiness analysis exceeded its work limit.', $node->getStartPosition());
        }

        $cycles = \count($this->cycles);
        $empty = $this->readsEmpty($node);
        // An answer that met a reference inside a group being read holds
        // only while that group is read.
        if ($cycles === \count($this->cycles)) {
            $this->emptyNodes[$id] = $empty;
        }

        return $empty;
    }

    private function readsEmpty(NodeInterface $node): bool
    {
        return match (true) {
            $node instanceof LiteralNode => '' === $node->value,
            $node instanceof SequenceNode => [] === $this->itemsThatRead($node, 1),
            $node instanceof AlternationNode => [] !== array_filter($node->alternatives, $this->matchesEmpty(...)),
            $node instanceof QuantifierNode => self::mayBeLeftOut($node) || $this->matchesEmpty($node->node),
            $node instanceof GroupNode => self::isLookaround($node) || $this->matchesEmpty($node->child),
            $node instanceof BackrefNode => $this->referenceMatchesEmpty($node),
            $node instanceof CharClassNode, $node instanceof CharTypeNode, $node instanceof DotNode, $node instanceof CharLiteralNode,
            $node instanceof UnicodePropNode, $node instanceof ControlCharNode => false,
            default => true,
        };
    }

    private function referenceMatchesEmpty(BackrefNode $node): bool
    {
        $number = $this->referenced($node);
        $group = null === $number ? null : $this->groups[$number] ?? null;
        if (null === $number || null === $group) {
            return true;
        }

        if (isset($this->reading[$number])) {
            $this->cycles[] = $number;

            return true;
        }

        $this->reading[$number] = true;

        try {
            return $this->matchesEmpty($group->child);
        } finally {
            unset($this->reading[$number]);
        }
    }

    /**
     * Whether the node may match a character: anything not read as an
     * assertion or the empty string is taken to.
     */
    private function consumes(NodeInterface $node): bool
    {
        return $this->consuming[spl_object_id($node)] ??= match (true) {
            $node instanceof LiteralNode => '' !== $node->value,
            $node instanceof SequenceNode => [] !== array_filter($node->children, $this->consumes(...)),
            $node instanceof AlternationNode => [] !== array_filter($node->alternatives, $this->consumes(...)),
            $node instanceof QuantifierNode => 0 !== $node->bounds?->max && $this->consumes($node->node),
            $node instanceof GroupNode => !self::isLookaround($node) && $this->consumes($node->child),
            $node instanceof AnchorNode, $node instanceof AssertionNode, $node instanceof CommentNode => false,
            default => true,
        };
    }

    private static function isLookaround(GroupNode $node): bool
    {
        return \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }

    /**
     * The number of the group a reference names, or null when unresolved.
     * Relative references are refused by the printer.
     */
    private function referenced(BackrefNode $node): ?int
    {
        $ref = $node->ref;

        // "\g{-1}" is the group opened last before it, "\g{+1}" the next.
        if (1 === LibraryPcre::match('/^\\\\g\{?[+-]\d+\}?$/', $ref)) {
            $groups = $this->index->groupsReferencedBy($node);

            return 1 === \count($groups) ? $this->numbers[spl_object_id($groups[0])] ?? null : null;
        }

        if (1 === LibraryPcre::match('/^\\\\g?\{?(\d+)\}?$/', $ref, $matches)) {
            return (int) $matches[1];
        }

        // The parser has checked the name; resolve every name it accepts.
        if (1 === LibraryPcre::match('/^\\\\k<([^>]++)>$/', $ref, $matches)
            || 1 === LibraryPcre::match('/^\\\\k\{([^}]++)\}$/', $ref, $matches)
            || 1 === LibraryPcre::match("/^\\\\k'([^']++)'$/", $ref, $matches)
        ) {
            return $this->names[$matches[1]] ?? null;
        }

        return null;
    }

    private function diverge(string $reason, NodeInterface $node): void
    {
        $this->divergent ??= $node;
        if ('' === $this->reason) {
            $this->reason = $reason;
        }
    }
}
