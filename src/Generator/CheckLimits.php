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
 * The limits a generated string is checked under, where the caller's bound
 * too little; those of the searches of a pattern that runs "(*SKIP:NAME)"
 * are counted for one sample, or for the cases of one pattern.
 *
 * @internal
 */
final class CheckLimits
{
    /**
     * How many searches may be given LONG_SEARCH_STEPS.
     */
    private const LONG_SEARCHES = 8;

    /**
     * The most steps one of the first searches may take, all its attempts
     * together: a long string may match only where the skip is ignored,
     * once its start is read again.
     */
    private const LONG_SEARCH_STEPS = 134217728;

    /**
     * The most steps each search after them may take.
     */
    private const SEARCH_STEPS = 1048576;

    private int $searches = 0;

    /**
     * The caller's recursion limit, and the backtrack limit a start of the
     * string may take. The budget is one of steps, shared between the
     * starts of the string, or one of the bytes one start reads, each step
     * reading the whole string: either is divided by as many as the string
     * holds. Null as ofSteps() says.
     */
    public static function within(int $budget, string $subject): ?PcreLimits
    {
        return self::ofSteps(intdiv($budget, \strlen($subject) + 1));
    }

    /**
     * The limits that let one start take so many steps, under the caller's
     * recursion limit. Null, the caller's limits, where that is no less
     * than the caller's backtrack limit, or where the settings cannot be
     * read or changed.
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
     * The limits one more search of a pattern that runs "(*SKIP:NAME)" is
     * made under, those given where they are lower: the interpreter starts
     * an attempt again for each such skip whose mark it does not find, and
     * the backtrack limit counts each start alone. An attempt may then take
     * the square of its limit: the squares of all of them stay under the
     * steps of the search.
     */
    public function ofASearch(string $subject, ?PcreLimits $limits = null): ?PcreLimits
    {
        $squares = ++$this->searches > self::LONG_SEARCHES ? self::SEARCH_STEPS : self::LONG_SEARCH_STEPS;
        $most = self::ofSteps((int) sqrt(intdiv($squares, \strlen($subject) + 1)));

        return null === $most || (null !== $limits && $limits->backtrackLimit <= $most->backtrackLimit) ? $limits : $most;
    }
}
