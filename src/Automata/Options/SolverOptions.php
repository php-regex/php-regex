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

namespace PHPRegex\Automata\Options;

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Minimization\MinimizationAlgorithm;
use PHPRegex\Automata\Support\WorkBudget;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;

/**
 * Configuration for automata-based regex comparisons.
 */
final class SolverOptions
{
    /**
     * How intersection(), subsetOf() and equivalent() search: on the product
     * of the NFAs as it is reached, or of the minimized DFAs. Never changed
     * once the options are built: withStrategy() returns a copy, as
     * withStatesRead() does.
     */
    private SolverStrategy $strategy = SolverStrategy::Lazy;

    /**
     * The NFA states the searches read so far, and the most they may read:
     * null, by default, counts none. One count for every question asked
     * with these options.
     */
    private ?WorkBudget $statesRead = null;

    /**
     * @param MatchMode                $matchMode                How to interpret matching semantics
     * @param int                      $maxNfaStates             Maximum allowed NFA states
     * @param int                      $maxDfaStates             Maximum allowed DFA states or retained state pairs per comparison search
     * @param bool                     $minimizeDfa              Whether to minimize DFAs after determinization
     * @param MinimizationAlgorithm    $minimizationAlgorithm    Strategy used for DFA minimization
     * @param int|null                 $maxTransitionsProcessed  Hard limit on transition work (determinize/minimize/compare); null disables the guard
     * @param DeterminizationAlgorithm $determinizationAlgorithm Strategy used for NFA determinization
     *
     * @throws InvalidRegexOptionException when a state cap is below 1, or the transition budget below 0
     */
    public function __construct(
        public readonly MatchMode $matchMode = MatchMode::Full,
        public readonly int $maxNfaStates = 5000,
        public readonly int $maxDfaStates = 10000,
        public readonly bool $minimizeDfa = true,
        public readonly MinimizationAlgorithm $minimizationAlgorithm = MinimizationAlgorithm::Hopcroft,
        // A finite default: with no cap, pathological real-world patterns can
        // spin the determinization loop for tens of minutes.
        public readonly ?int $maxTransitionsProcessed = 1_000_000,
        public readonly DeterminizationAlgorithm $determinizationAlgorithm = DeterminizationAlgorithm::SubsetIndexed,
    ) {
        // A transition budget of 0 is a budget: the first transition spends it.
        foreach (['maxNfaStates' => [$maxNfaStates, 1], 'maxDfaStates' => [$maxDfaStates, 1], 'maxTransitionsProcessed' => [$maxTransitionsProcessed ?? 0, 0]] as $name => [$value, $floor]) {
            if ($value < $floor) {
                throw new InvalidRegexOptionException(\sprintf('"%s" must be at least %d, %d given.', $name, $floor, $value));
            }
        }
    }

    /**
     * These options, searching with the strategy given.
     *
     * @internal the solver chooses its search; the tests compare the two
     */
    public function withStrategy(SolverStrategy $strategy): self
    {
        $options = clone $this;
        $options->strategy = $strategy;

        return $options;
    }

    /**
     * How intersection(), subsetOf() and equivalent() search.
     *
     * @internal read by the solver
     */
    public function strategy(): SolverStrategy
    {
        return $this->strategy;
    }

    /**
     * These options, giving up once the sets of NFA states built or read
     * hold so many states, over all the questions asked with them. The
     * transition budget counts the moves between two sets and not what they
     * hold, which grows with the pattern, and so do the time and the memory
     * of a search.
     *
     * @internal for a caller that has to answer in time, as the MCP server
     */
    public function withStatesRead(int $limit): self
    {
        $options = clone $this;
        $options->statesRead = new WorkBudget($limit, 'determinization', 0, 0, 0);

        return $options;
    }

    /**
     * The count of the NFA states read, or null where they are not counted.
     *
     * @internal charged by the searches
     */
    public function statesRead(): ?WorkBudget
    {
        return $this->statesRead;
    }
}
