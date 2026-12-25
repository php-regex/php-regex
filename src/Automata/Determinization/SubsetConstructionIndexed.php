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

namespace PHPRegex\Automata\Determinization;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\Model\Alphabet;
use PHPRegex\Automata\Model\Dfa;
use PHPRegex\Automata\Model\DfaState;
use PHPRegex\Automata\Model\Nfa;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Support\WorkBudget;

/**
 * Subset construction with indexed transition ranges for faster moves. The
 * ranges whose characters every set of the NFA holds alike form a class,
 * and the moves are read once for each class: a Unicode class cuts the
 * alphabet into some two thousand ranges and a handful of classes.
 *
 * @phpstan-import-type AlphabetRange from Dfa
 *
 * @internal
 */
final class SubsetConstructionIndexed implements DeterminizationAlgorithmInterface, WorkBudgetAwareDeterminizationAlgorithmInterface
{
    private ?WorkBudget $budget = null;

    public function setWorkBudget(?WorkBudget $budget): void
    {
        $this->budget = $budget;
    }

    /**
     * @param array<int, AlphabetRange> $alphabetRanges
     *
     * @throws ComplexityException
     */
    public function determinize(Nfa $nfa, SolverOptions $options, array $alphabetRanges): Dfa
    {
        $statesRead = $options->statesRead();
        $startSet = $this->epsilonClosure([$nfa->startState], $nfa);
        $nfaTransitions = $this->countTransitions($nfa);
        $alphabetSize = \count($alphabetRanges);

        $rangeStarts = $this->rangeStarts($alphabetRanges);
        [$classOf, $indexedTransitions] = $this->indexTransitions($nfa, $rangeStarts);
        $alphabet = Alphabet::fromRanges(\array_values($alphabetRanges), \array_values($classOf));
        /** @var list<int> $classOrder the classes, in the order of their first range */
        $classOrder = \array_keys(\array_flip($classOf));

        /** @var array<string, int> $stateMap */
        $stateMap = [];
        /** @var array<int, array<int>> $stateSets */
        $stateSets = [];

        /** @var \SplQueue<int> $queue */
        $queue = new \SplQueue();

        $startKey = $this->setKey($startSet);
        $stateMap[$startKey] = 0;
        $stateSets[0] = $startSet;
        $queue->enqueue(0);
        if (null !== $this->budget) {
            $this->budget->updateStats(\count($stateMap), $nfaTransitions, $alphabetSize);
        }

        /** @var array<int, array{transitions: array<int, int>, classes: list<int>}> $transitions */
        $transitions = [];
        /** @var array<int, bool> $accepting */
        $accepting = [];

        while (!$queue->isEmpty()) {
            /** @var int $dfaId */
            $dfaId = $queue->dequeue();
            $currentSet = $stateSets[$dfaId];
            $accepting[$dfaId] = $this->isAccepting($currentSet, $nfa);

            /** @var array<int, int> $stateTransitions */
            $stateTransitions = [];
            /** @var array<int, array<int, true>> $targetsByClass */
            $targetsByClass = [];
            foreach ($currentSet as $stateId) {
                foreach ($indexedTransitions[$stateId] ?? [] as $class => $targets) {
                    foreach ($targets as $target => $_) {
                        if (null !== $this->budget) {
                            $this->budget->consume();
                        }
                        $targetsByClass[$class][$target] = true;
                    }
                }
            }

            // The characters of a class move the NFA alike: one target is
            // read for each class, in the order of its first range, where a
            // new state is numbered as a range by range reading numbers it.
            // The ranges are written once, by the alphabet, not by each
            // state: a Unicode class splits the alphabet into hundreds of
            // ranges and a handful of classes.
            /** @var list<int> $classTargets */
            $classTargets = [];
            foreach ($classOrder as $class) {
                if (null !== $this->budget) {
                    $this->budget->consume();
                }

                $targets = $targetsByClass[$class] ?? [];
                /** @var array<int> $moveSet */
                $moveSet = [] === $targets ? [] : \array_keys($targets);
                if ([] !== $moveSet) {
                    \sort($moveSet, \SORT_NUMERIC);
                }

                $targetSet = $this->epsilonClosure($moveSet, $nfa);
                $statesRead?->consume(\count($targetSet));
                $targetKey = $this->setKey($targetSet);

                if (!isset($stateMap[$targetKey])) {
                    $newId = \count($stateMap);
                    if ($newId >= $options->maxDfaStates) {
                        throw new ComplexityException(
                            \sprintf('DFA state limit exceeded (%d).', $options->maxDfaStates),
                            diagnostic: ['phase' => 'determinization', 'limit' => $options->maxDfaStates],
                        );
                    }
                    $stateMap[$targetKey] = $newId;
                    $stateSets[$newId] = $targetSet;
                    $queue->enqueue($newId);
                    if (null !== $this->budget) {
                        $this->budget->updateStats(\count($stateMap), $nfaTransitions, $alphabetSize);
                    }
                }

                $classTargets[$class] = $stateMap[$targetKey];
            }

            // Over bytes, a table entry per byte makes any byte one lookup.
            if ($nfa->maxCodePoint <= 255) {
                foreach ($alphabetRanges as $rangeIndex => [$start, $end]) {
                    $targetId = $classTargets[$classOf[$rangeIndex]];
                    for ($char = $start; $char <= $end; $char++) {
                        $stateTransitions[$char] = $targetId;
                    }
                }
            }

            \ksort($classTargets, \SORT_NUMERIC);

            $transitions[$dfaId] = [
                'transitions' => $stateTransitions,
                'classes' => \array_values($classTargets),
            ];
        }

        /** @var array<int, DfaState> $states */
        $states = [];
        foreach ($transitions as $stateId => $stateTransitions) {
            $states[$stateId] = new DfaState(
                $stateId,
                $stateTransitions['transitions'],
                $accepting[$stateId] ?? false,
                [],
                $alphabet,
                $stateTransitions['classes'],
            );
        }

        return new Dfa(0, $states, $alphabetRanges, $nfa->minCodePoint, $nfa->maxCodePoint, $alphabet);
    }

    /**
     * @param array<int> $stateIds
     *
     * @return array<int>
     */
    private function epsilonClosure(array $stateIds, Nfa $nfa): array
    {
        if ([] === $stateIds) {
            return [];
        }

        /** @var \SplQueue<int> $queue */
        $queue = new \SplQueue();
        /** @var array<int, bool> $seen */
        $seen = [];

        foreach ($stateIds as $stateId) {
            $queue->enqueue($stateId);
            $seen[$stateId] = true;
        }

        while (!$queue->isEmpty()) {
            /** @var int $stateId */
            $stateId = $queue->dequeue();
            $state = $nfa->getState($stateId);
            foreach ($state->epsilonTransitions as $target) {
                if (!isset($seen[$target])) {
                    $seen[$target] = true;
                    $queue->enqueue($target);
                }
            }
        }

        /** @var array<int> $result */
        $result = \array_keys($seen);
        \sort($result, \SORT_NUMERIC);

        return $result;
    }

    /**
     * @param array<int> $stateIds
     */
    private function isAccepting(array $stateIds, Nfa $nfa): bool
    {
        foreach ($stateIds as $stateId) {
            /** @var int $stateId */
            if ($nfa->getState($stateId)->isAccepting) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, AlphabetRange> $alphabetRanges
     *
     * @return list<int>
     */
    private function rangeStarts(array $alphabetRanges): array
    {
        $starts = [];
        foreach ($alphabetRanges as [$start]) {
            $starts[] = $start;
        }

        return $starts;
    }

    /**
     * The class of each range, and the targets of each state's moves by
     * class. A set is read once, however many states move on it: the dot
     * each lookahead repeats covers the alphabet once. The ranges held by
     * the same sets form a class, numbered in the order of its first range;
     * the ranges no set holds form one too, which moves nowhere.
     *
     * @param list<int> $rangeStarts
     *
     * @return array{array<int, int>, array<int, array<int, array<int, true>>>}
     */
    private function indexTransitions(Nfa $nfa, array $rangeStarts): array
    {
        /** @var array<string, int> $numbers */
        $numbers = [];
        /** @var array<int, list<int>> $holders the sets holding each range, by range */
        $holders = [];
        /** @var array<int, list<array{int, int}>> $moves */
        $moves = [];
        foreach ($nfa->states as $stateId => $state) {
            foreach ($state->transitions as $transition) {
                $key = $transition->charSet->key();
                if (!isset($numbers[$key])) {
                    $number = $numbers[$key] = \count($numbers);
                    foreach ($transition->charSet->ranges as [$start, $end]) {
                        $endIndex = $this->rangeIndexForCodePoint($end, $rangeStarts);
                        for ($index = $this->rangeIndexForCodePoint($start, $rangeStarts); $index <= $endIndex; $index++) {
                            if (null !== $this->budget) {
                                $this->budget->consume();
                            }
                            $holders[$index][] = $number;
                        }
                    }
                }

                $moves[$stateId][] = [$transition->target, $numbers[$key]];
            }
        }

        /** @var array<string, int> $classes */
        $classes = [];
        /** @var array<int, list<int>> $held the classes each set holds, by set */
        $held = [];
        $classOf = [];
        foreach ($rangeStarts as $index => $_) {
            $signature = \implode(',', $holders[$index] ?? []);
            if (!isset($classes[$signature])) {
                $classes[$signature] = \count($classes);
                foreach ($holders[$index] ?? [] as $number) {
                    $held[$number][] = $classes[$signature];
                }
            }
            $classOf[$index] = $classes[$signature];
        }

        $indexed = [];
        foreach ($moves as $stateId => $stateMoves) {
            foreach ($stateMoves as [$target, $number]) {
                foreach ($held[$number] ?? [] as $class) {
                    if (null !== $this->budget) {
                        $this->budget->consume();
                    }
                    $indexed[$stateId][$class][$target] = true;
                }
            }
        }

        return [$classOf, $indexed];
    }

    /**
     * @param array<int> $rangeStarts
     */
    private function rangeIndexForCodePoint(int $codePoint, array $rangeStarts): int
    {
        $low = 0;
        $high = \count($rangeStarts) - 1;
        $result = 0;

        while ($low <= $high) {
            $mid = ($low + $high) >> 1;
            $value = $rangeStarts[$mid];

            if ($value <= $codePoint) {
                $result = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $result;
    }

    /**
     * @param array<int> $stateIds
     */
    private function setKey(array $stateIds): string
    {
        if ([] === $stateIds) {
            return 'empty';
        }

        return \implode(',', $stateIds);
    }

    private function countTransitions(Nfa $nfa): int
    {
        $count = 0;
        foreach ($nfa->states as $state) {
            $count += \count($state->transitions);
        }

        return $count;
    }
}
