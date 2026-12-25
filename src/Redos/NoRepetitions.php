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

namespace PHPRegex\Redos;

/**
 * Why a witness holds no least number of repetitions PHP pays from
 * (RedosWitness::$minRepetitions).
 *
 * @api
 */
enum NoRepetitions: string
{
    /**
     * PHP was asked, and its default limits stop the attempt before it costs
     * anything, on any length.
     */
    case StoppedByLimits = 'stopped_by_limits';

    /**
     * PHP was asked, and what it answered within what an analysis may ask
     * of it does not tell.
     */
    case NotKnown = 'not_known';

    /**
     * PHP was not asked: the limits of a run cannot be set, or the JIT is
     * off, or is not the one of the target.
     */
    case NotAsked = 'not_asked';
}
