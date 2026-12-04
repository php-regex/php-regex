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
     */
    public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): ?bool;

    /**
     * Whether the attempts of the loop of the functions that look for every
     * match, started inside the run, each read what is left of it before
     * they end on a short match past their start; null when the limits of
     * the options leave the replay unable to finish its count.
     */
    public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): ?bool;

    /**
     * Whether the attempts of a loop that calls preg_match() again where
     * each match ends, started inside the run, each read what is left of it
     * before they end on a short match, or on an empty one; null when the
     * limits of the options leave the replay unable to finish its count.
     */
    public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): ?bool;

    /**
     * Whether the loop of every match, followed from the subject's start,
     * makes a call of its own at each attempt the replays of that loop pin,
     * every match before the second ending within a short match of where
     * its call started; null when the limits of the options leave the replay
     * unable to finish its count.
     *
     * @param bool $retries whether the loop is PHP's own, which retries after an empty match, or
     *                      one of preg_match() calls, which goes one byte on
     */
    public function reachesFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true): ?bool;
}
