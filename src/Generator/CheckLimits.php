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

namespace PHPRegex\Generator;

use PHPRegex\Parser\Engine\PcreLimits;

/**
 * The limits a string is checked under past what the caller's allow each:
 * the backtracking steps one start of it may take, under the caller's
 * recursion limit. Steps, not a clock: a seed answers the same on a slow
 * machine.
 *
 * Null stands for the caller's own limits, where the steps are no fewer
 * than the caller's backtrack limit, or where the settings cannot be read
 * or changed.
 *
 * @internal
 */
final class CheckLimits
{
    private function __construct() {}

    /**
     * The limits that let one start take so many steps.
     */
    public static function ofSteps(int $steps): ?PcreLimits
    {
        $backtrack = \function_exists('ini_get') && \function_exists('ini_set') ? ini_get('pcre.backtrack_limit') : false;
        $recursion = \function_exists('ini_get') ? ini_get('pcre.recursion_limit') : false;
        if (false === $backtrack || false === $recursion || $steps >= (int) $backtrack) {
            return null;
        }

        return new PcreLimits(max(1, $steps), max(1, (int) $recursion));
    }

    /**
     * The limits that share a budget over a string: one of steps, shared
     * between the starts of the string, or one of the bytes one start
     * reads, each step reading the whole string. Either is divided by as
     * many as the string holds.
     */
    public static function within(int $budget, string $subject): ?PcreLimits
    {
        return self::ofSteps(intdiv($budget, \strlen($subject) + 1));
    }
}
