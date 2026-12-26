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

namespace PHPRegex\Automata\Ordered;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\Model\Nfa;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Support\WorkBudget;

/**
 * Whether two NFAs share a string, asked of many pairs under one budget:
 * all the answers of one instance make as many moves, at most, as one
 * comparison may keep pairs of states. A move reaches one pair, so a pair
 * that would spend a comparison spends the instance, and the questions left
 * are refused at once.
 *
 * The product of the two is read from their states, breadth first, and
 * nothing is prepared ahead: two patterns that part on their first letters
 * cost what those hold, however long the patterns are. What is read to make
 * a move counts against the transitions one comparison may process: the
 * states of a closure, the pairs of states two patterns start from, two
 * transitions held side by side, and the ranges of their characters the
 * first time.
 *
 * @internal
 */
final class SharedStringSearch
{
    private readonly WorkBudget $moves;

    private readonly WorkBudget $read;

    private ?ComplexityException $refusal = null;

    public function __construct(private readonly SolverOptions $options)
    {
        $this->moves = new WorkBudget(min($options->maxDfaStates, $options->maxTransitionsProcessed ?? \PHP_INT_MAX), 'comparison', 0, 0, 0);
        $this->read = new WorkBudget($options->maxTransitionsProcessed, 'comparison', 0, 0, 0);
    }

    /**
     * Whether a question spent the budget, which refuses every one after it.
     * Two patterns that start from too many pairs are refused alone.
     */
    public function isSpent(): bool
    {
        return null !== $this->refusal;
    }

    /**
     * @throws ComplexityException When the budget is spent, or when the two start from more pairs than one comparison keeps
     */
    public function shares(Nfa $left, Nfa $right): bool
    {
        if (null !== $this->refusal) {
            throw $this->refusal;
        }

        try {
            $leftStarts = $this->closure($left, $left->startState);
            $rightStarts = $this->closure($right, $right->startState);
            if (\count($leftStarts) * \count($rightStarts) <= $this->options->maxDfaStates) {
                return $this->shareFrom($left, $right, $leftStarts, $rightStarts);
            }
        } catch (ComplexityException $refusal) {
            throw $this->refusal = $refusal;
        }

        throw new ComplexityException(\sprintf('The comparison explored more than %d pairs of DFA states.', $this->options->maxDfaStates), diagnostic: ['phase' => 'comparison', 'limit' => $this->options->maxDfaStates]);
    }

    /**
     * @param list<int> $leftStarts
     * @param list<int> $rightStarts
     *
     * @throws ComplexityException When the budget is spent
     */
    private function shareFrom(Nfa $left, Nfa $right, array $leftStarts, array $rightStarts): bool
    {
        // Counted before they are built: the answer may be one of the last.
        $this->read->consume(\count($leftStarts) * \count($rightStarts));

        /** @var array<int, array<int, true>> $seen */
        $seen = [];
        /** @var list<array{int, int}> $pairs */
        $pairs = [];
        foreach ($leftStarts as $l) {
            foreach ($rightStarts as $r) {
                if ($left->states[$l]->isAccepting && $right->states[$r]->isAccepting) {
                    return true;
                }

                $seen[$l][$r] = true;
                $pairs[] = [$l, $r];
            }
        }

        $leftClosures = [$left->startState => $leftStarts];
        $rightClosures = [$right->startState => $rightStarts];
        /** @var array<int, array<int, bool>> $meetings whether two character sets share one, by the object of each */
        $meetings = [];
        for ($at = 0; $at < \count($pairs); $at++) {
            foreach ($left->states[$pairs[$at][0]]->transitions as $leftMove) {
                foreach ($right->states[$pairs[$at][1]]->transitions as $rightMove) {
                    $meets = $meetings[spl_object_id($leftMove->charSet)][spl_object_id($rightMove->charSet)] ?? null;
                    // Two lists of ranges are read as one is merged into the
                    // other: in one step less than they hold.
                    $this->read->consume(null === $meets ? max(1, \count($leftMove->charSet->ranges) + \count($rightMove->charSet->ranges) - 1) : 1);
                    $meets ??= $meetings[spl_object_id($leftMove->charSet)][spl_object_id($rightMove->charSet)] = !$leftMove->charSet->intersect($rightMove->charSet)->isEmpty();
                    if (!$meets) {
                        continue;
                    }

                    foreach ($leftClosures[$leftMove->target] ??= $this->closure($left, $leftMove->target) as $l) {
                        foreach ($rightClosures[$rightMove->target] ??= $this->closure($right, $rightMove->target) as $r) {
                            $this->moves->consume();
                            if (isset($seen[$l][$r])) {
                                continue;
                            }

                            if ($left->states[$l]->isAccepting && $right->states[$r]->isAccepting) {
                                return true;
                            }

                            $seen[$l][$r] = true;
                            $pairs[] = [$l, $r];
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * The states of the epsilon closure that move on a character or accept:
     * the others only lead to them.
     *
     * @throws ComplexityException When the budget is spent
     *
     * @return list<int>
     */
    private function closure(Nfa $nfa, int $state): array
    {
        $seen = [$state => true];
        $pending = [$state];
        $kept = [];
        while ([] !== $pending) {
            $this->read->consume();
            $current = $nfa->states[array_pop($pending)];
            if ($current->isAccepting || [] !== $current->transitions) {
                $kept[] = $current->id;
            }

            foreach ($current->epsilonTransitions as $target) {
                if (!isset($seen[$target])) {
                    $seen[$target] = true;
                    $pending[] = $target;
                }
            }
        }

        return $kept;
    }
}
