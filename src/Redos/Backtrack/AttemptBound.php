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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;

/**
 * The most steps a failing attempt takes where its loops multiply one
 * another in no more than so many at a time, read from the pattern alone: an
 * attempt that takes more is slower than that.
 *
 * An item is tried once for each way there is to get to it. A loop without a
 * bound ends at each character of the text at most, two loops in a row at
 * each pair of characters in order, and a bounded repeat after each number
 * of rounds: "(?=.{1,64}.{1,255}$)" is left after sixteen thousand steps
 * whatever the text, "(?=.*.{200})" after two hundred for each character of
 * it. What an atomic group or a lookaround read is not read again another
 * way. A loop that reads a text in two ways takes more, exponentially more
 * as a rule, and no bound stands for it.
 *
 * What follows the last loop of the pattern is left out: an attempt that
 * stops before its loops never gets there.
 *
 * @internal
 */
final class AttemptBound
{
    /**
     * The steps PCRE2 takes at an item, at most: one for a round of a loop,
     * for a group, for the way out of it and for the next branch.
     */
    private const STEPS_AN_ITEM = 2;

    /**
     * The most loops in a row told apart: that many end in more ways, on any
     * text worth asking, than PHP takes steps.
     */
    private const MOST_LOOPS = 8;

    /**
     * Past these a bound says "too many" as well as it could.
     */
    private const MOST = 1.0e12;

    /**
     * The same for the characters every repeat is full on.
     */
    private const LONGEST = 1_000;

    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * One way out of a loop for each character of the text.
     */
    private const A_CHARACTER_EACH = [0.0, 1.0];

    /**
     * @param list<float> $items how many items are tried once, then once for each character, then once
     *                           for each two characters in order, and so on
     */
    public function __construct(private readonly array $items = [1.0]) {}

    /**
     * The most steps on a text of so many characters.
     */
    public function steps(int $characters): float
    {
        $steps = 0.0;
        $ways = 1.0;
        foreach ($this->items as $before => $items) {
            $steps += $items * $ways;
            $ways *= ($characters + $before + 1) / ($before + 1);
        }

        return self::STEPS_AN_ITEM * $steps;
    }

    /**
     * Whether no more loops stand in a row than are told apart: the bound of
     * more is that of eight, which they pass on a short text.
     */
    public function countsEveryLoop(): bool
    {
        return \count($this->items) <= self::MOST_LOOPS;
    }

    /**
     * @param list<NodeInterface> $before what the attempt reads of the pattern (readBy())
     */
    public static function of(array $before): self
    {
        return new self(self::inOrder($before)[0]);
    }

    /**
     * What an attempt that costs reads of the pattern: what stands before
     * its last loop, and that loop, or all of it where a verb or a condition
     * stands past them alone, and may stop the attempt from there:
     * "(?:a|a)+(?:(?<=.{255})(*COMMIT))?b".
     *
     * @return list<NodeInterface>
     */
    public static function readBy(NodeInterface $pattern): array
    {
        $before = self::beforeTheLastLoop($pattern);
        $checks = [];

        return self::findChecks($pattern, $checks) && !self::findChecks(new SequenceNode($before, 0, 0), $checks) ? [$pattern] : $before;
    }

    /**
     * What may stop an attempt for the length of the text, or let it go on:
     * a lookaround, "(?!.{400})", and what is read once and not again; a
     * verb and a condition with all that is read before them, for that is
     * what they go by. An attempt that fails tries every way through
     * anything else, and has as many on a longer text.
     *
     * @param list<NodeInterface> $nodes read one after the other
     *
     * @return list<NodeInterface>
     */
    public static function checksOf(array $nodes): array
    {
        $checks = [];
        $goesByMore = false;
        foreach ($nodes as $node) {
            $goesByMore = self::findChecks($node, $checks) || $goesByMore;
        }

        return $goesByMore && \count($nodes) > 1 ? $nodes : $checks;
    }

    /**
     * The fewest characters the node reads, on its longest branch, those on
     * which every repeat in it goes round once more than it must, and how
     * many repeats an attempt may leave in more than one place, the copies
     * of a bounded one counted apart. Each of these adds one to the degree
     * of what the attempt costs, at most, but only once those before it have
     * what they read at least: on a shorter text the degree still grows with
     * it. First without the lookarounds, then of each of them.
     *
     * @return non-empty-list<array{int, int, int}>
     */
    public static function lengthsForEveryRepeat(NodeInterface $node): array
    {
        $lookarounds = [];
        $lengths = self::repeatsOf($node, $lookarounds);

        return [$lengths, ...$lookarounds];
    }

    /**
     * What stands in the node before its last loop, and that loop: the whole
     * node where it holds none, or where what follows the loop inside it is
     * read again by a repeat, or by the next branch.
     *
     * @return list<NodeInterface>
     */
    private static function beforeTheLastLoop(NodeInterface $node): array
    {
        if ($node instanceof GroupNode && !self::isReadOnce($node)) {
            return self::beforeTheLastLoop($node->child);
        }

        $children = $node instanceof SequenceNode ? $node->getChildren() : [];
        for ($last = \count($children) - 1; $last >= 0; $last--) {
            if (self::holdsALoop($children[$last])) {
                return [...\array_slice($children, 0, $last), ...self::beforeTheLastLoop($children[$last])];
            }
        }

        return [$node];
    }

    /**
     * @param list<NodeInterface> $checks
     *
     * @param-out list<NodeInterface> $checks
     *
     * @return bool whether a verb or a condition stands in the node, which goes by what is read
     *              before it too
     */
    private static function findChecks(NodeInterface $node, array &$checks): bool
    {
        if ($node instanceof PcreVerbNode) {
            return true;
        }

        if (($node instanceof GroupNode && (self::isReadOnce($node) || '*' === $node->flags))
            || ($node instanceof QuantifierNode && QuantifierType::Possessive === $node->type)
        ) {
            $checks[] = $node;

            return false;
        }

        $goesByMore = $node instanceof ConditionalNode;
        foreach ($node instanceof DefineNode ? $node->getChildren() : self::partsOf($node) as $part) {
            $goesByMore = self::findChecks($part, $checks) || $goesByMore;
        }

        if ($goesByMore && ($node instanceof SequenceNode || $node instanceof ConditionalNode)) {
            $checks[] = $node;
        }

        return $goesByMore;
    }

    private static function holdsALoop(NodeInterface $node): bool
    {
        if ($node instanceof SubroutineNode || ($node instanceof QuantifierNode && null !== $node->bounds && null === $node->bounds->max)) {
            return true;
        }

        foreach (self::partsOf($node) as $part) {
            if (self::holdsALoop($part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<NodeInterface>
     */
    private static function partsOf(NodeInterface $node): array
    {
        // A class reads one character whatever it holds, and what "(?(DEFINE)"
        // holds is read where it is called.
        return $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode || $node instanceof DefineNode ? [] : $node->getChildren();
    }

    /**
     * What lengthsForEveryRepeat() says of the node without its lookarounds:
     * the repeats of every branch, and what the longest one reads.
     *
     * @param list<array{int, int, int}> $lookarounds what it says of these, added to
     *
     * @return array{int, int, int}
     */
    private static function repeatsOf(NodeInterface $node, array &$lookarounds): array
    {
        if ($node instanceof SubroutineNode) {
            // What it calls may call it again.
            return [0, self::LONGEST, self::LONGEST];
        }

        $parts = [];
        foreach (self::partsOf($node) as $part) {
            $parts[] = self::repeatsOf($part, $lookarounds);
        }

        if ([] === $parts) {
            $least = min(self::LONGEST, $node->accept(new LengthRangeCalculator())[0]);

            return [$least, $least, 0];
        }

        $lengths = array_column($parts, 0);
        $more = array_sum(array_column($parts, 1)) - array_sum($lengths);
        $least = $node instanceof AlternationNode ? max($lengths) : array_sum($lengths);
        $repeats = array_sum(array_column($parts, 2));
        if ($node instanceof QuantifierNode && null !== $node->bounds) {
            $copies = $node->bounds->max ?? 1;
            $isLeft = $node->bounds->min !== $node->bounds->max;
            $more = $more * $copies + ($isLeft ? max(1, $least) : 0);
            $repeats = $repeats * $copies + ($isLeft ? 1 : 0);
            $least *= $node->bounds->min;
        }

        $lengths = [min(self::LONGEST, $least), min(self::LONGEST, $least + $more), min(self::LONGEST, $repeats)];
        if (!$node instanceof GroupNode || !\in_array($node->type, self::LOOKAROUNDS, true)) {
            return $lengths;
        }

        $lookarounds[] = $lengths;

        return [0, 0, 0];
    }

    private static function isReadOnce(GroupNode $group): bool
    {
        return '*' !== $group->flags && \in_array($group->type, [GroupType::Atomic, GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }

    /**
     * The items of the node, each for how many loops stand before it in a
     * row, and in how many ways the node is left, counted alike.
     *
     * @return array{list<float>, list<float>}
     */
    private static function read(NodeInterface $node): array
    {
        if ($node instanceof SubroutineNode) {
            // What it calls may call it again.
            return [[self::MOST], [self::MOST]];
        }

        if ($node instanceof QuantifierNode && null !== $node->bounds) {
            [$items, $ways] = self::read($node->node);
            [$items, $ways] = null === $node->bounds->max
                ? [self::sum([1.0], self::product(self::A_CHARACTER_EACH, self::sum([1.0], $items))), self::A_CHARACTER_EACH]
                : self::repeated($items, $ways, $node->bounds->min, $node->bounds->max);

            return [$items, QuantifierType::Possessive === $node->type ? [1.0] : $ways];
        }

        $parts = self::partsOf($node);
        if ($node instanceof AlternationNode || $node instanceof ConditionalNode) {
            $items = [(float) \count($parts)];
            $ways = [0.0];
            foreach ($parts as $part) {
                [$inside, $out] = self::read($part);
                $items = self::sum($items, $inside);
                $ways = self::sum($ways, $out);
            }

            return [$items, $ways];
        }

        [$items, $ways] = self::inOrder($parts);
        if ($node instanceof GroupNode && \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)) {
            // Tried from each of the lengths it may read.
            [$least, $most] = $node->child->accept(new LengthRangeCalculator());
            $items = self::product([null === $most ? self::MOST : (float) ($most - $least + 1)], $items);
        }

        return [self::sum([1.0], $items), $node instanceof GroupNode && self::isReadOnce($node) ? [1.0] : $ways];
    }

    /**
     * The same for the nodes one after the other.
     *
     * @param array<NodeInterface> $nodes
     *
     * @return array{list<float>, list<float>}
     */
    private static function inOrder(array $nodes): array
    {
        $items = [0.0];
        $ways = [1.0];
        foreach ($nodes as $node) {
            [$inside, $out] = self::read($node);
            $items = self::sum($items, self::product($ways, $inside));
            $ways = self::product($ways, $out);
        }

        return [$items, $ways];
    }

    /**
     * The same for a node read so many times in a row.
     *
     * @param list<float> $items
     * @param list<float> $ways
     *
     * @return array{list<float>, list<float>}
     */
    private static function repeated(array $items, array $ways, int $min, int $max): array
    {
        if ([1.0] === $ways) {
            return [self::product([(float) $max], self::sum([1.0], $items)), [(float) ($max - $min + 1)]];
        }

        $tried = [1.0];
        $out = [0.0];
        $before = [1.0];
        for ($round = 0; $round <= $max; $round++) {
            if ($round >= $min) {
                $out = self::sum($out, $before);
            }

            if ($round < $max) {
                $tried = self::sum($tried, self::product($before, self::sum([1.0], $items)));
                $before = self::product($before, $ways);
            }

            if (max(0.0, ...$before) >= self::MOST || \count($before) > self::MOST_LOOPS) {
                return [self::sum($tried, $before), self::sum($out, $before)];
            }
        }

        return [$tried, $out];
    }

    /**
     * @param list<float> $some
     * @param list<float> $others
     *
     * @return list<float>
     */
    private static function sum(array $some, array $others): array
    {
        $sum = [];
        for ($at = 0; $at < max(\count($some), \count($others)); $at++) {
            $sum[] = min(self::MOST, ($some[$at] ?? 0.0) + ($others[$at] ?? 0.0));
        }

        return $sum;
    }

    /**
     * @param list<float> $some
     * @param list<float> $others
     *
     * @return list<float>
     */
    private static function product(array $some, array $others): array
    {
        $product = array_fill(0, min(\count($some) + \count($others) - 1, self::MOST_LOOPS + 1), 0.0);
        foreach ($some as $before => $times) {
            foreach ($others as $after => $items) {
                $at = min($before + $after, self::MOST_LOOPS);
                $product[$at] = min(self::MOST, $product[$at] + $times * $items);
            }
        }

        return array_values($product);
    }
}
