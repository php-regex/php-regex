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

namespace PHPRegex\Generator;

use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;

/**
 * Splits the length asked of a sample across the tree it is drawn from:
 * what each node of a sequence may hold so that the whole holds the length,
 * how many turns a repeat takes, which turn holds what.
 *
 * It reads the fewest and most characters each node adds, a reference
 * counted as the group it repeats and a call as what it runs, where the
 * length calculator reads both as unbounded from zero. A sample drawn from
 * its shares holds the length where the lengths of the parts do not depend
 * on one another; where they do, the generator draws again.
 *
 * @internal
 */
final class LengthPlan
{
    /**
     * The groups whose text is part of the match where they stand: the
     * others are assertions, which add none.
     */
    private const GROUPS_OF_TEXT = [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::Atomic, GroupType::BranchReset, GroupType::InlineFlags];

    /**
     * @var \WeakMap<NodeInterface, array{0: int, 1: int|null}> the fewest and most characters each node adds
     */
    private \WeakMap $ranges;

    /**
     * @var array<int, true> the nodes being measured, by object id: a call that runs what holds it is unbounded
     */
    private array $measuring = [];

    /**
     * @var \WeakMap<NodeInterface, bool> whether each node holds an "(*ACCEPT)" that ends the match
     */
    private \WeakMap $accepting;

    public function __construct(private readonly PreparedPattern $pattern)
    {
        $this->ranges = new \WeakMap();
        $this->accepting = new \WeakMap();
    }

    /**
     * The fewest and most characters a node adds to a sample, null for no
     * most.
     *
     * @return array{0: int, 1: int|null}
     */
    public function range(NodeInterface $node): array
    {
        return $this->ranges[$node] ??= $this->measured($node);
    }

    /**
     * What the parts of a sequence after each one add together, the
     * references aside, and those references: what one adds is known once
     * its group was drawn. The references that repeat the same groups add
     * the same, and are given as the last of them and how many there are.
     *
     * @param list<NodeInterface> $parts
     *
     * @return array{0: array<int, array{0: int, 1: int|null}>, 1: array<string, array{0: BackrefNode, 1: int}>}
     */
    public function after(array $parts): array
    {
        $after = [];
        $references = [];
        $rest = [0, 0];
        for ($index = \count($parts) - 1; $index >= 0; $index--) {
            $after[$index] = $rest;
            $part = $parts[$index];
            if ($part instanceof BackrefNode) {
                $repeated = $this->repeated($part);
                $references[$repeated] ??= [$part, 0];
                $references[$repeated][1]++;
            } else {
                $rest = self::sum($rest, $this->range($part));
            }
        }

        return [$after, $references];
    }

    /**
     * The groups a reference repeats, as what after() gives it under.
     */
    public function repeated(BackrefNode $reference): string
    {
        return implode(' ', $this->pattern->numbersReferenced($reference));
    }

    /**
     * What one part may hold so that the whole holds the length asked for:
     * no less than what the parts after it cannot make up for, no more than
     * what they leave it.
     *
     * @param array{0: int, 1: int|null} $wanted  the fewest and most characters the whole holds
     * @param int                        $done    the characters the parts before it hold
     * @param array{0: int, 1: int|null} $own     the fewest and most characters the part can hold
     * @param int                        $restMin the fewest characters the parts after it hold
     * @param int|null                   $restMax the most they hold, null for no most
     * @param int                        $times   how many times the part's text counts: once, and once for each
     *                                            reference after it that repeats it
     *
     * @return array{0: int, 1: int|null}
     */
    public static function share(array $wanted, int $done, array $own, int $restMin, ?int $restMax, int $times = 1): array
    {
        // Counted in integers alone, the divisions included. What the
        // parts after it hold past the length asked for changes nothing:
        // it is counted up to that length, so that no difference leaves
        // the integers.
        $lacking = $wanted[0] - $done - min($restMax ?? 0, max(0, $wanted[0]));
        $fewest = null === $restMax ? $own[0] : max($own[0], intdiv($lacking, $times) + ($lacking % $times > 0 ? 1 : 0));
        if (null === $wanted[1]) {
            return [min($fewest, $own[1] ?? \PHP_INT_MAX), $own[1]];
        }

        // A length the parts cannot hold together is no length to share:
        // the part holds what it can, the nearest to it.
        $room = $wanted[1] - $done - min($restMin, max(0, $wanted[1]));
        $most = max($own[0], min($own[1] ?? \PHP_INT_MAX, intdiv($room, $times) - ($room % $times < 0 ? 1 : 0)));

        return [min($fewest, $most), $most];
    }

    /**
     * Whether a node that holds a range of lengths can hold one asked for.
     *
     * @param array{0: int, 1: int|null} $range  the fewest and most characters the node holds
     * @param array{0: int, 1: int|null} $wanted the fewest and most characters asked of it
     */
    public static function meets(array $range, array $wanted): bool
    {
        return $range[0] <= ($wanted[1] ?? \PHP_INT_MAX) && (null === $range[1] || $range[1] >= $wanted[0]);
    }

    /**
     * How many turns a repeat may take: the fewest that reach the length
     * asked for, the most that stay within it. Where the length asks for
     * more turns than a repeat nothing is asked of takes, it takes them,
     * and up to $more beyond.
     *
     * @param array{0: int, 1: int|null} $wanted the fewest and most characters the repeat holds
     * @param array{0: int, 1: int|null} $each   the fewest and most characters one turn holds
     * @param int                        $fewest the fewest turns the repeat takes
     * @param int|null                   $most   the most turns it takes, null for no most
     * @param int                        $usual  the most turns it takes where nothing is asked of it
     * @param int                        $more   the turns an open repeat takes beyond its fewest
     *
     * @return array{0: int, 1: int}
     */
    public static function turns(array $wanted, array $each, int $fewest, ?int $most, int $usual, int $more): array
    {
        $needed = match (true) {
            $wanted[0] <= 0, 0 === $each[1] => 0,
            null === $each[1] => 1,
            default => intdiv($wanted[0], $each[1]) + ($wanted[0] % $each[1] > 0 ? 1 : 0),
        };
        $from = min(max($fewest, $needed), $most ?? \PHP_INT_MAX);
        $to = min($from > $usual ? $from + $more : $usual, $most ?? \PHP_INT_MAX);
        if (null !== $wanted[1] && $each[0] > 0) {
            // No more turns than the length has room for, where the repeat
            // may take that few: a length too short for one turn of an
            // optional part is held by none.
            $room = max($fewest, intdiv(max(0, $wanted[1]), $each[0]));
            $from = min($from, $room);
            $to = min($to, $room);
        }

        return [$from, max($from, $to)];
    }

    /**
     * @return array{0: int, 1: int|null}
     */
    private function measured(NodeInterface $node): array
    {
        // A node met again while it is measured runs itself: no most.
        $id = spl_object_id($node);
        if (isset($this->measuring[$id])) {
            return [0, null];
        }

        $this->measuring[$id] = true;

        try {
            return $this->measuredOnce($node);
        } finally {
            unset($this->measuring[$id]);
        }
    }

    /**
     * @return array{0: int, 1: int|null}
     */
    private function measuredOnce(NodeInterface $node): array
    {
        if ($node instanceof SequenceNode) {
            $range = [0, 0];
            foreach ($node->children as $child) {
                $range = self::sum($range, $this->range($child));
                if ($this->accepts($child)) {
                    // "(*ACCEPT)" ends the match where it is met: what
                    // follows it may add nothing, and what it holds is
                    // known by its fewest alone.
                    return [$range[0], null];
                }
            }

            return $range;
        }

        if ($node instanceof AlternationNode && [] !== $node->alternatives) {
            return self::either(...array_map($this->range(...), array_values($node->alternatives)));
        }

        if ($node instanceof QuantifierNode && null !== $node->bounds) {
            $each = $this->range($node->node);
            if ($this->accepts($node->node)) {
                // The first turn may end the match.
                return [min(1, $node->bounds->min) * $each[0], null];
            }

            return [
                $node->bounds->min * $each[0],
                0 === $each[1] ? 0 : (null === $each[1] || null === $node->bounds->max ? null : $node->bounds->max * $each[1]),
            ];
        }

        if ($node instanceof GroupNode) {
            return \in_array($node->type, self::GROUPS_OF_TEXT, true)
                ? $this->range($node->child)
                : $this->pattern->lengthRange($node);
        }

        if ($node instanceof ConditionalNode) {
            return self::either($this->range($node->yes), $this->range($node->no));
        }

        if ($node instanceof BackrefNode) {
            $groups = $this->pattern->groupsReferenced($node);

            return [] === $groups ? [0, null] : self::either(...array_map($this->range(...), $groups));
        }

        if ($node instanceof SubroutineNode) {
            $called = $this->pattern->called($node);

            return null === $called ? [0, null] : $this->range($called);
        }

        // "(?(DEFINE)...)" adds nothing, whatever it holds; every other
        // node is counted as the calculator counts it.
        return $node instanceof DefineNode ? [0, 0] : $this->pattern->lengthRange($node);
    }

    /**
     * Whether a node holds an "(*ACCEPT)" that ends the match where it
     * stands: one in a group that adds its text, not one in an assertion,
     * which it ends alone, nor one in a group a call runs, which ends the
     * call.
     */
    private function accepts(NodeInterface $node): bool
    {
        if (isset($this->accepting[$node])) {
            return $this->accepting[$node];
        }

        $accepts = false;
        if ($node instanceof PcreVerbNode) {
            $accepts = 'ACCEPT' === $node->verb || str_starts_with($node->verb, 'ACCEPT:');
        } elseif (!$node instanceof GroupNode || \in_array($node->type, self::GROUPS_OF_TEXT, true)) {
            foreach ($node->getChildren() as $child) {
                if ($this->accepts($child)) {
                    $accepts = true;

                    break;
                }
            }
        }

        return $this->accepting[$node] = $accepts;
    }

    /**
     * @param array{0: int, 1: int|null} $first
     * @param array{0: int, 1: int|null} $second
     *
     * @return array{0: int, 1: int|null}
     */
    private static function sum(array $first, array $second): array
    {
        return [$first[0] + $second[0], null === $first[1] || null === $second[1] ? null : $first[1] + $second[1]];
    }

    /**
     * @param array{0: int, 1: int|null} ...$ranges
     *
     * @return array{0: int, 1: int|null}
     */
    private static function either(array ...$ranges): array
    {
        $fewest = \PHP_INT_MAX;
        $most = 0;
        foreach ($ranges as $range) {
            $fewest = min($fewest, $range[0]);
            $most = null === $most || null === $range[1] ? null : max($most, $range[1]);
        }

        return [$fewest, $most];
    }
}
