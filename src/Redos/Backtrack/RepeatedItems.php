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
 * The items a run may go round: those on a cycle that a word leads back to
 * themselves while an attempt started in that word reaches them. Every
 * success is left out, and an attempt may start after any character, so
 * that every item a run goes round is one of them, whatever the search that
 * makes the attempts: LiveRuns reads the one of preg_match(), MatchLoopRuns
 * the loop of every match.
 *
 * @internal
 */
final class RepeatedItems
{
    /**
     * Null when the walks stop short.
     *
     * @param array<int, list<int>>        $graph   the reading items a run may go on to after each reading item
     * @param array<int, array<int, true>> $entered where an attempt may stand after its first character, by the
     *                                              class of that character: at an item, or not started, -1
     * @param int                          $most    the most states the walks go through
     * @param int                          $walked  the states gone through so far
     *
     * @param-out int $walked
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>|null
     */
    public static function of(ItemAutomaton $automaton, array $graph, array $entered, Budget $budget, int $most, int &$walked): ?array
    {
        $loops = [];
        foreach (StronglyConnectedComponents::of($graph, $budget)->components as $members) {
            if (\count($members) > 1 || \in_array($members[0], $graph[$members[0]], true)) {
                $loops += array_fill_keys($members, true);
            }
        }

        // A state is an item on a cycle, and where the attempt stands.
        $width = $automaton->count() + 1;
        $ids = [];
        $states = [];
        foreach ($loops as $item => $_) {
            $ids[$item * $width] = \count($states);
            $states[] = [$item, -1];
        }

        $edges = [];
        for ($state = 0; $state < \count($states); $state++) {
            $budget->step();
            [$item, $attempt] = $states[$state];
            $next = [];
            foreach ($automaton->classesOf($item) as $class => $_) {
                $attempts = match (true) {
                    -1 === $attempt => $entered[$class],
                    isset($automaton->classesOf($attempt)[$class]) => array_fill_keys($graph[$attempt], true),
                    default => [],
                };
                foreach ($graph[$item] as $successor) {
                    if (!isset($loops[$successor])) {
                        continue;
                    }

                    foreach ($attempts as $to => $_) {
                        $key = $successor * $width + $to + 1;
                        if (!isset($ids[$key])) {
                            if (++$walked > $most) {
                                return null;
                            }

                            $ids[$key] = \count($states);
                            $states[] = [$successor, $to];
                        }

                        $next[$ids[$key]] = true;
                    }
                }
            }

            if ($attempt === $item) {
                $next[$ids[$item * $width]] = true;
            }

            $edges[$state] = array_keys($next);
        }

        $componentOf = StronglyConnectedComponents::of($edges, $budget)->componentOf;
        $repeated = [];
        foreach ($loops as $item => $_) {
            $reached = $ids[$item * $width + $item + 1] ?? null;
            if (null !== $reached && $componentOf[$ids[$item * $width]] === $componentOf[$reached]) {
                $repeated[$item] = true;
            }
        }

        return $repeated;
    }
}
