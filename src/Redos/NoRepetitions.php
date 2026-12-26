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
     * No run showed one: PHP ran out of room on the text, or was not asked
     * for as many steps as would tell, or the cost was seen without the JIT
     * alone.
     */
    case NotKnown = 'not_known';

    /**
     * PHP was not asked: the limits of a run cannot be set, or the JIT is
     * off, or is not the one of the target, or would not answer as PHP runs
     * the pattern: one that JIT may write out of bounds on, or that holds a
     * lookaround that is not atomic.
     */
    case NotAsked = 'not_asked';
}
