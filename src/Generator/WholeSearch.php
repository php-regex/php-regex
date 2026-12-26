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

use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Engine\PcreMatch;

/**
 * The search of a string at every start, as preg_match() makes it, and what
 * the verbs of a pattern do to it: "(*COMMIT)" and "(*SKIP)" may end it or
 * move it past a start, and "(*SKIP:NAME)" makes it start an attempt again.
 *
 * One is built for the strings of one sample, of one near miss or of the
 * cases of one pattern: the searches that start attempts again are counted.
 *
 * @internal
 */
final class WholeSearch
{
    /**
     * What preg_match() warns of when it is given $matches and "\K" moved
     * the start of the match past its end: the call fails, and the same
     * call without $matches answers 1.
     */
    public const START_PAST_END = 'Get subpatterns list failed';

    /**
     * How many searches that may start an attempt again are given the more
     * steps: a long sample may match only where the skip is ignored, once
     * its start is read again.
     */
    private const LONG_SEARCHES = 8;

    /**
     * How many such searches were made.
     */
    private int $restarted = 0;

    /**
     * @param PreparedPattern|null $pattern the pattern samples are drawn from, whose verbs are those the parser read; of
     *                                      any other pattern they are those its text spells
     */
    public function __construct(private readonly PcreEngine $engine, private readonly ?PreparedPattern $pattern) {}

    /**
     * What the engine answers for the pattern and the subject, as
     * preg_match($pattern, $subject) answers it. Where "\K" moves the start
     * of the match past its end, the call that passes $matches fails and
     * the call that does not answers 1: that answer is the one given, with
     * no group.
     *
     * @param int-mask<0, \PREG_UNMATCHED_AS_NULL> $flags
     * @param PcreLimits|null                      $limits the limits it runs under; those of the caller when null
     */
    public function match(string $pattern, string $subject, int $flags = 0, ?PcreLimits $limits = null): PcreMatch
    {
        $limits = $this->limits($pattern, $subject, $limits);
        $match = $this->engine->match($pattern, $subject, $flags, 0, $limits);

        return null === $match->matched && self::START_PAST_END === $match->error
            ? $this->engine->test($pattern, $subject, $limits)
            : $match;
    }

    /**
     * Whether the pattern runs "(*COMMIT)" or "(*SKIP)": a start may end
     * the search, or move it past the next ones.
     */
    public function mayEndEarly(string $pattern): bool
    {
        return $pattern === $this->pattern?->checked?->regex
            ? $this->pattern->mayEndTheSearch()
            : str_contains($pattern, '(*COMMIT') || str_contains($pattern, '(*SKIP');
    }

    /**
     * Whether the pattern runs "(*SKIP:NAME)": an attempt that meets one
     * and has passed no such mark is made again.
     */
    public function startsAgain(string $pattern): bool
    {
        return $pattern === $this->pattern?->checked?->regex
            ? $this->pattern->skipsToAName()
            : str_contains($pattern, '(*SKIP:');
    }

    /**
     * Whether the pattern may hold what is read otherwise at the start of
     * the search than at the others: "\G", or "(*NOTEMPTY_ATSTART)", which
     * refuses an empty match there alone.
     */
    public static function readsWhereItBegins(string $pattern): bool
    {
        return str_contains($pattern, '\G') || str_contains($pattern, '(*NOTEMPTY_ATSTART)');
    }

    /**
     * The limits one more search of the pattern is made under: those given
     * or, where the pattern starts attempts again and they let a start take
     * more steps, fewer. The interpreter starts an attempt again for each
     * "(*SKIP:NAME)" whose mark it does not find, and the backtrack limit
     * counts each start alone. An attempt may then take the square of its
     * limit: the squares of all of them stay under SampleCheck::MAX_STEPS,
     * or under SampleCheck::MAX_START_BYTES for the first searches.
     */
    public function limits(string $pattern, string $subject, ?PcreLimits $limits = null): ?PcreLimits
    {
        if (!$this->startsAgain($pattern)) {
            return $limits;
        }

        $squares = ++$this->restarted > self::LONG_SEARCHES ? SampleCheck::MAX_STEPS : SampleCheck::MAX_START_BYTES;
        $most = CheckLimits::ofSteps((int) sqrt(intdiv($squares, \strlen($subject) + 1)));

        return null === $most || (null !== $limits && $limits->backtrackLimit <= $most->backtrackLimit) ? $limits : $most;
    }
}
