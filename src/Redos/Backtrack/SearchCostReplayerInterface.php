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

use PHPRegex\Redos\ConfirmationOptions;

/**
 * The replay of a search-cost witness on an engine, which the search-cost
 * proof asks before it reports the witness as replayed. A replay may throw
 * the library's exceptions, as any engine failure does: the proof then
 * reports no witness.
 *
 * @internal
 */
interface SearchCostReplayerInterface
{
    /**
     * Whether the engine starts attempts inside the run that each read what
     * is left of it, and matches nowhere before the breaker; null when
     * the limits of the options leave the replay unable to finish its count.
     */
    public function replays(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): ?bool;

    /**
     * Whether the loop of the functions that look for every match stops on
     * an empty match inside the run, then retries there an attempt that
     * refuses it, reads what is left of the run and fails; null when the
     * limits of the options leave the replay unable to finish its count.
     *
     * @param array{int, int}|null $calls the offsets of the two calls of the loop pinned, as
     *                                    callsFromTheStart() gives them; a quarter and half-way
     *                                    through the run when null
     */
    public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool;

    /**
     * Whether the attempts of the loop of the functions that look for every
     * match, started inside the run, each read what is left of it before
     * they end on a short match past their start; null when the limits of
     * the options leave the replay unable to finish its count.
     *
     * @param array{int, int}|null $calls the offsets of the two calls of the loop pinned, as
     *                                    callsFromTheStart() gives them; a quarter and half-way
     *                                    through the run when null
     */
    public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool;

    /**
     * Whether the attempts of a loop that calls preg_match() again where
     * each match ends, started inside the run, each read what is left of it
     * before they end on a short match, or on an empty one; null when the
     * limits of the options leave the replay unable to finish its count.
     *
     * @param array{int, int}|null $calls the offsets of the two calls of the loop pinned, as
     *                                    callsFromTheStart() gives them; a quarter and half-way
     *                                    through the run when null
     */
    public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool;

    /**
     * Whether the loop of the functions that look for every match,
     * followed from the subject's start, makes a call at or before the
     * run's start that searches the whole run without a match before the
     * breaker, its attempts inside the run each reading what is left of
     * it; null when the limits of the options leave the replay unable to
     * finish its count.
     *
     * Given an offset, the one call of preg_match() from there searches
     * the whole run without a match before the breaker.
     *
     * @param bool     $retries whether the loop is PHP's own, which retries after an empty match, or
     *                          one of preg_match() calls, which goes one byte on
     * @param int|null $offset  the offset preg_match() is given, in place of the loop
     */
    public function replaysLaterCall(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, ?int $offset = null): ?bool;

    /**
     * The two calls of the loop of every match, followed from the subject's
     * start, that the replays of that loop pin: the first it makes a quarter
     * through the run or past it, and the first it makes a quarter of the
     * run past that or more, starting at the same place in a run word, by
     * three quarters of the run at most; every match before the second ends
     * within a short match of where its call started. False when the loop
     * makes no such calls, null when the limits of the options leave the
     * replay unable to follow it. Given an offset, the loop starts there, as
     * preg_match_all() given it does.
     *
     * @param bool $retries whether the loop is PHP's own, which retries after an empty match, or
     *                      one of preg_match() calls, which goes one byte on
     * @param int  $offset  where the loop starts
     *
     * @return array{int, int}|false|null
     */
    public function callsFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, int $offset = 0): array|false|null;
}
