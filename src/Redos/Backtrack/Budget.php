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
 * The analysis budget, counted in steps and states, never in time: the same
 * pattern stops at the same point on every machine. A budget may draw its
 * steps from a pool too, which several proofs share: a step past the pool
 * stops the proof as a step past its own does.
 *
 * @internal
 */
final class Budget
{
    /**
     * How many of the engine's own steps last about as long as one of the
     * analysis.
     */
    public const ENGINE_STEPS = 128;

    /**
     * What a call to the engine lasts, in steps of the analysis.
     */
    private const ENGINE_CALL = 4;

    private int $steps = 0;

    private int $states = 0;

    /**
     * The steps that may be taken in all, fewer within a search inPart().
     */
    private int $most;

    public function __construct(
        private readonly int $maxSteps,
        private readonly int $maxStates,
        private readonly ?self $pool = null
    ) {
        $this->most = $maxSteps;
    }

    /**
     * @throws ModelLimitException
     */
    public function step(int $count = 1): void
    {
        $this->steps += $count;
        if ($this->steps > $this->most) {
            throw ModelLimitException::budget('Steps');
        }

        $this->pool?->step($count);
    }

    /**
     * Takes the most a run of the engine may last under a match limit, whose
     * steps may each last so many times as long as one that reads a
     * character (AttemptWeight::times()), and what the call takes besides
     * them, in steps of the analysis (AttemptWeight::call()). A run that
     * passes the budget is not made, and takes nothing of it: another text
     * may be asked about for less.
     *
     * @throws ModelLimitException
     */
    public function engineRun(int $limit, int $times = 1, int $call = 0): void
    {
        $steps = self::ENGINE_CALL + $call + floor($limit * (float) $times / self::ENGINE_STEPS);
        if (!$this->holds($steps)) {
            throw ModelLimitException::budget('Steps');
        }

        $this->step((int) $steps);
    }

    /**
     * Runs the search on one of so many parts of the steps at most, whatever
     * is left: for one made where the proof has stopped, which adds to it at
     * best, or before another that must be left something.
     *
     * @param \Closure(): void $search
     *
     * @throws ModelLimitException when the search takes more
     */
    public function inPart(int $parts, \Closure $search): void
    {
        $most = $this->most;
        $this->most = min($most, $this->steps + intdiv($this->maxSteps, $parts));

        try {
            $search();
        } finally {
            $this->most = $most;
        }
    }

    /**
     * @throws ModelLimitException
     */
    public function state(): void
    {
        $this->states++;
        if ($this->states > $this->maxStates) {
            throw ModelLimitException::budget('States');
        }

        $this->step();
    }

    private function holds(float $steps): bool
    {
        return $this->steps + $steps <= $this->most && (null === $this->pool || $this->pool->holds($steps));
    }
}
