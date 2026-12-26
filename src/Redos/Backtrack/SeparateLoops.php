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

use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * The pairs of loops the engine never reads for two ways out of the first at
 * once: in "^.*'.*'" the first ".*" is left again at a quote only, where the
 * run after the quote before it matches. A character of the second loop is
 * then read once for each way into the first, and the two loops cost n, not
 * n^2.
 *
 * The model must count no success the engine may refuse: the caller checks
 * it.
 *
 * @internal
 */
final class SeparateLoops
{
    /**
     * The most sets of items one reading goes through: past it, the loops
     * are not known to be apart.
     */
    private const MAX_SETS = 64;

    /**
     * @param array<int, int> $loops the items that go round, by the loop each is in
     */
    public function __construct(
        private readonly ItemAutomaton $automaton,
        private readonly Budget $budget,
        private readonly array $loops,
    ) {}

    /**
     * Whether the engine never reads the loop of the second item for two ways
     * out of the loop of the first.
     *
     * A run the engine abandons holds no success: the sets of items it
     * stands at after each character are read from every item after the
     * first loop, as long as some continuation rejects them, beside the
     * items of that loop that read the same characters. The two loops are
     * apart when no later way out of the first leads to a loop while the run
     * stands in the second one, or on the stretch into it, and one
     * continuation rejects both.
     *
     * @throws ModelLimitException
     */
    public function areApart(int $item, int $other): bool
    {
        $first = $this->loops[$item] ?? null;
        $second = $this->loops[$other] ?? null;
        if (null === $first || null === $second || $first === $second) {
            return false;
        }

        $inside = array_fill_keys(array_keys($this->loops, $first, true), true);
        $further = array_diff_key($this->loops, $inside);
        $target = array_fill_keys(array_keys($this->loops, $second, true), true);
        $before = $this->leadingTo($target, []);
        $into = $this->leadingTo($target, $this->loops);
        $queue = [];
        foreach ($inside as $member => $_) {
            foreach ($this->automaton->successors[$member] as $after) {
                if (!isset($inside[$after])) {
                    $queue[$after] ??= [[$after => true], $inside];
                }
            }
        }

        $queue = array_values($queue);
        $seen = [];
        for ($head = 0; $head < \count($queue); $head++) {
            [$run, $loop] = $queue[$head];
            for ($class = 0; $class < $this->automaton->classCount(); $class++) {
                $still = $this->automaton->stepSet($loop, $class) ?? [];
                $next = [] === $still ? null : $this->automaton->stepSet($run, $class);
                if (null === $next || [] === array_intersect_key($next, $before) || null === $this->automaton->rejectingSuffix($next)) {
                    continue;
                }

                if ([] !== array_intersect_key($next, $into)) {
                    foreach (array_diff_key($still, $inside) as $after => $_) {
                        if ($this->runTogether($next, [$after => true], $further)) {
                            return false;
                        }
                    }
                }

                $still = array_intersect_key($still, $inside);
                $key = ItemAutomaton::key($next).'|'.ItemAutomaton::key($still);
                if ([] === $still || isset($seen[$key])) {
                    continue;
                }

                if (\count($seen) >= self::MAX_SETS) {
                    return false;
                }

                $seen[$key] = true;
                $queue[] = [$next, $still];
            }
        }

        return true;
    }

    /**
     * Whether some input leads the later run to a loop while the older one
     * stands, with a continuation that rejects both; true too when more sets
     * than the reading allows would tell.
     *
     * @param array<int, true> $older
     * @param array<int, true> $later
     * @param array<int, int>  $loops the items the later run may loop at
     *
     * @throws ModelLimitException
     */
    private function runTogether(array $older, array $later, array $loops): bool
    {
        $queue = [[$older, $later]];
        $seen = [];
        for ($head = 0; $head < \count($queue); $head++) {
            [$older, $later] = $queue[$head];
            if ([] !== array_intersect_key($later, $loops)) {
                return true;
            }

            for ($class = 0; $class < $this->automaton->classCount(); $class++) {
                $on = $this->automaton->stepSet($later, $class) ?? [];
                $next = [] === $on ? [] : $this->automaton->stepSet($older, $class) ?? [];
                $both = $next + $on;
                ksort($both);
                $key = ItemAutomaton::key($next).'|'.ItemAutomaton::key($on);
                if ([] === $next || isset($seen[$key]) || null === $this->automaton->rejectingSuffix($both)) {
                    continue;
                }

                if (\count($seen) >= self::MAX_SETS) {
                    return true;
                }

                $seen[$key] = true;
                $queue[] = [$next, $on];
            }
        }

        return false;
    }

    /**
     * The items, with those that lead to them through items that are not
     * among the barred ones.
     *
     * @param array<int, true> $items
     * @param array<int, int>  $barred
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>
     */
    private function leadingTo(array $items, array $barred): array
    {
        do {
            $size = \count($items);
            foreach ($this->automaton->successors as $item => $successors) {
                $this->budget->step();
                if (!isset($items[$item]) && !isset($barred[$item]) && [] !== array_intersect_key(array_fill_keys($successors, true), $items)) {
                    $items[$item] = true;
                }
            }
        } while ($size !== \count($items));

        return $items;
    }
}
