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

    public function __construct(
        private readonly int $maxSteps,
        private readonly int $maxStates,
        private readonly ?self $pool = null
    ) {}

    /**
     * @throws ModelLimitException
     */
    public function step(int $count = 1): void
    {
        $this->steps += $count;
        if ($this->steps > $this->maxSteps) {
            throw ModelLimitException::budget('Steps');
        }

        $this->pool?->step($count);
    }

    /**
     * Takes the most a run of the engine may last under a match limit, whose
     * steps may each last so many times as long as one that reads a
     * character (AttemptWeight::times()), and what the call takes besides
     * them, in steps of the analysis (AttemptWeight::call()). What passes
     * the budget is all the same, however much does.
     *
     * @throws ModelLimitException
     */
    public function engineRun(int $limit, int $times = 1, int $call = 0): void
    {
        $this->step((int) min(self::ENGINE_CALL + $call + floor($limit * (float) $times / self::ENGINE_STEPS), $this->maxSteps + 1));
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
}
