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
use PHPRegex\Automata\Model\PackedNfa;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\ProductSearch;
use PHPRegex\Automata\Support\WorkBudget;

/**
 * Whether two NFAs share a string, asked of many pairs under one budget:
 * all the answers of one instance make as many moves, at most, as one
 * comparison may keep pairs of states. A move reaches one pair, so a pair
 * that would spend a comparison spends the instance, and the questions left
 * are refused at once.
 *
 * @internal
 */
final class SharedStringSearch
{
    private readonly ProductSearch $search;

    /**
     * What comes before the first move of each search: the packing of the
     * two NFAs, and the pairs it starts from.
     */
    private readonly WorkBudget $setUp;

    public function __construct(SolverOptions $options)
    {
        $this->search = new ProductSearch(new SolverOptions(
            maxDfaStates: $options->maxDfaStates,
            maxTransitionsProcessed: min($options->maxDfaStates, $options->maxTransitionsProcessed ?? \PHP_INT_MAX),
        ));
        $this->setUp = new WorkBudget($options->maxTransitionsProcessed, 'comparison', 0, 0, 0);
    }

    /**
     * @throws ComplexityException When the budget is spent
     */
    public function shares(Nfa $left, Nfa $right): bool
    {
        [$packedLeft, $packedRight] = PackedNfa::packPair($left, $right, $this->setUp);
        $this->setUp->consume(\count($packedLeft->closure($packedLeft->start)) * \count($packedRight->closure($packedRight->start)));

        return null !== $this->search->intersection($packedLeft, $packedRight);
    }
}
