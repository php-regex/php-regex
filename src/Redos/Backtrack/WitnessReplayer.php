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

use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Redos\Confirmation;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\ConfirmationSample;
use PHPRegex\Redos\RedosWitness;

/**
 * Replays witnesses on the running engine: each candidate built with one
 * pump, then two, and so on up to 64, until preg_match() gives up at the
 * backtrack limit, or at the recursion limit where one pump does not reach
 * it; then each once more, at 5,000 bytes or just past, where
 * PCRE2 stops looking for the code unit an anchored pattern requires before
 * it backtracks. Every call, of every candidate, draws on one budget of
 * work, counted as the subject's length times the backtrack limit: the
 * replay ends on the same call on every machine, and within seconds.
 *
 * Where ini_set() is disabled the engine can neither set the limits nor
 * turn the JIT off, and where it refuses a limit the engine runs nothing:
 * the confirmation says why.
 *
 * @internal
 */
final class WitnessReplayer
{
    /**
     * The JIT setting every replay runs under: the engine turns it off.
     */
    public const JIT_SETTING = '0';

    /**
     * The note a replay made without $matches carries: PHP retries an empty
     * match there, and the witness needs that call.
     */
    public const WITHOUT_MATCHES = Confirmation::WITHOUT_MATCHES;

    private const MAX_PUMPS = 64;

    /**
     * The work every call of one replay may take together, in subject
     * bytes times the backtrack limit.
     */
    private const MAX_WORK = 4_000_000_000;

    /**
     * The backtrack limit an attempt that costs is asked under, for the
     * least repetitions PHP makes it on.
     */
    private const FEW_STEPS = 128;

    /**
     * The attempts asked for all the steps PHP allows by default, for that
     * length: each may take them.
     */
    private const MAX_STARTS = 64;

    /**
     * @param int $recursionLimit the one the least length is asked under: PHP's default, or less where a
     *                            deep run has not the memory for the captures (AttemptWeight::recursionLimit())
     */
    public function __construct(private readonly PcreEngine $engine = new PcreEngine(), private readonly int $recursionLimit = WitnessCheck::RECURSION_LIMIT) {}

    /**
     * The confirmation of the first candidate the engine gives up on, with
     * that candidate, and the least length it costs from where none was
     * known; or the confirmation of the first one when none does.
     *
     * @param non-empty-list<RedosWitness> $candidates
     * @param bool                         $pastTheCap whether each candidate is tried once more past the
     *                                                 cap; not where each holds the code unit already,
     *                                                 and a longer subject could only show a cost that
     *                                                 grows as a power of its length
     *
     * @return array{Confirmation, RedosWitness|null}
     */
    public function replay(string $regex, array $candidates, ConfirmationOptions $options, bool $withoutMatches, bool $pastTheCap = true): array
    {
        $skipped = self::skipped($options);
        if (null !== $skipped) {
            // Reached only where ini_set() is disabled; the tests run that case in a child PHP process.
            return [$skipped, null];
        }

        $limits = new PcreLimits($options->backtrackLimit, $options->recursionLimit);
        $work = 0;
        $first = null;
        // A run the recursion limit stops tells nothing of the cost: a
        // linear loop goes as deep. It is what the replay says of itself
        // when no candidate reaches the backtrack limit.
        $stopped = null;

        foreach ($candidates as $candidate) {
            $last = null;
            // Between the first ones and the cap, the least that costs is
            // asked alone: more may pass the recursion limit before.
            $least = $candidate->minRepetitions ?? 0;
            $isBetween = $least > self::MAX_PUMPS && $least < LastCodeUnit::repetitionsFor(LastCodeUnit::ANCHORED_CAP, $candidate->prefix, $candidate->pump, $candidate->suffix);
            foreach ([...range(1, self::MAX_PUMPS), ...($isBetween ? [$least] : [])] as $repetitions) {
                $input = $candidate->build($repetitions);
                $work += \strlen($input) * $options->backtrackLimit;
                if ($work > self::MAX_WORK) {
                    break 2;
                }

                $sample = $this->sample($regex, $input, $limits, $options, $withoutMatches);
                if (null === $sample) {
                    return [self::unavailable($options), null];
                }
                if (\PREG_BACKTRACK_LIMIT_ERROR === $sample->pregErrorCode) {
                    return [$this->confirmation(true, [$sample], $options, $withoutMatches), $this->withItsLength($regex, $candidate, $repetitions, $options, $withoutMatches, $work)];
                }

                if (\PREG_RECURSION_LIMIT_ERROR === $sample->pregErrorCode) {
                    $stopped ??= $this->confirmation(false, [$sample], $options, $withoutMatches);
                }

                $last = $sample;
            }

            $first ??= $this->confirmation(false, [$last], $options, $withoutMatches);
        }

        // Below the cap, PCRE2 rejects a subject without the code unit an
        // anchored pattern requires before it backtracks: each candidate
        // once more, past it.
        foreach ($pastTheCap ? $candidates : [] as $candidate) {
            $repetitions = LastCodeUnit::repetitionsFor(LastCodeUnit::ANCHORED_CAP, $candidate->prefix, $candidate->pump, $candidate->suffix);
            $input = $candidate->build($repetitions);
            $work += \strlen($input) * $options->backtrackLimit;
            if ($work > self::MAX_WORK) {
                break;
            }

            $sample = $this->sample($regex, $input, $limits, $options, $withoutMatches);
            if (null === $sample) {
                return [self::unavailable($options), null];
            }
            if (\PREG_BACKTRACK_LIMIT_ERROR === $sample->pregErrorCode) {
                return [$this->confirmation(true, [$sample], $options, $withoutMatches), $this->withItsLength($regex, $candidate, $repetitions, $options, $withoutMatches, $work)];
            }

            if (\PREG_RECURSION_LIMIT_ERROR === $sample->pregErrorCode) {
                $stopped ??= $this->confirmation(false, [$sample], $options, $withoutMatches);
            }
        }

        return [$stopped ?? $first ?? $this->confirmation(false, [], $options, $withoutMatches), null];
    }

    /**
     * The confirmation of a run the engine cannot make under the limits of
     * the options, with nothing run; null when it can.
     */
    public static function skipped(ConfirmationOptions $options): ?Confirmation
    {
        if (\function_exists('ini_set')) {
            return null;
        }

        // Reached only where ini_set() is disabled; the tests run that case in a child PHP process.
        return self::unavailable($options);
    }

    /**
     * The confirmation of a run the engine did not make, the limits of the
     * options not set: ini_set() disabled, or refusing one of them.
     */
    public static function unavailable(ConfirmationOptions $options): Confirmation
    {
        return new Confirmation(false, [], null, null, null, 0, $options->timeoutMs, false, Confirmation::LIMITS_UNAVAILABLE);
    }

    /**
     * The witness with the least repetitions PHP pays from in the
     * interpreter, where no number was known and the replay fails on so many:
     * PHP ends at once on one less, and gives up on them under the limits it
     * sets by default, whatever the replay ran under. It is left as it is
     * where PHP does not, and so is the number of the JIT, which a replay
     * never asks.
     *
     * @param int $work what the calls of the replay took before
     */
    private function withItsLength(string $regex, RedosWitness $witness, int $failed, ConfirmationOptions $options, bool $withoutMatches, int $work): RedosWitness
    {
        if (null !== $witness->minRepetitions) {
            return $witness;
        }

        $failsUnder = fn (int $limit, int $repetitions): bool => \PREG_BACKTRACK_LIMIT_ERROR === $this->sample($regex, $witness->build($repetitions), new PcreLimits($limit, $this->recursionLimit), $options, $withoutMatches)?->pregErrorCode;
        $least = 0;
        if ($failed > PaidLength::FIRST && !$failsUnder(self::FEW_STEPS, PaidLength::FIRST)) {
            $least = WitnessCost::least(PaidLength::FIRST, $failed, static fn (int $repetitions): bool => $failsUnder(self::FEW_STEPS, $repetitions));
        }

        // The first ones show the cost of a text that fails within 64.
        $asked = 0 === $least ? self::MAX_PUMPS : $least;
        // Every start may take the steps PHP allows by default, and end: the
        // whole search is asked for what is left of the work of a replay.
        $work += \strlen($witness->build($asked)) * WitnessCheck::BACKTRACK_LIMIT;
        $isGivenUp = $withoutMatches || str_contains($regex, '\G')
            ? $work <= self::MAX_WORK && $failsUnder(WitnessCheck::BACKTRACK_LIMIT, $asked)
            : $this->failsFromTheText($regex, $witness, $asked);
        if (!$isGivenUp) {
            return $witness;
        }

        return new RedosWitness(
            $witness->prefix,
            $witness->pump,
            $witness->suffix,
            $witness->unicode,
            $witness->call,
            $least,
            $witness->minRepetitionsUnderJit ?? $witness->noRepetitionsUnderJit,
        );
    }

    /**
     * Whether PHP gives up, at the limits it sets by default, on one of the
     * attempts the witness is an attack from: those that start before its
     * first repetition ends. The search makes them first, so it gives up
     * there too.
     */
    private function failsFromTheText(string $regex, RedosWitness $witness, int $repetitions): bool
    {
        $subject = $witness->build($repetitions);
        $limits = new PcreLimits(WitnessCheck::BACKTRACK_LIMIT, $this->recursionLimit);
        $starts = min(\strlen($witness->prefix) + \strlen($witness->pump), self::MAX_STARTS);
        for ($start = 0; $start < $starts; $start++) {
            $match = $this->engine->match($regex.'A', $subject, 0, $start, $limits);
            if (true === $match->matched || \in_array($match->pcreError, [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR], true)) {
                return \PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError;
            }
        }

        return false;
    }

    /**
     * One call of the engine on the input, timed; null when the engine ran
     * nothing, the limits not set.
     */
    private function sample(string $regex, string $input, PcreLimits $limits, ConfirmationOptions $options, bool $withoutMatches): ?ConfirmationSample
    {
        $start = hrtime(true);
        $match = $withoutMatches
            ? $this->engine->test($regex, $input, $limits)
            : $this->engine->match($regex, $input, limits: $limits);
        $durationMs = (hrtime(true) - $start) / 1_000_000;
        if (PcreEngine::limitsWereNotSet($match)) {
            return null;
        }
        $preview = $options->previewLength > 0 ? substr($input, 0, $options->previewLength) : null;
        $code = \PREG_NO_ERROR === $match->pcreError ? null : $match->pcreError;

        return new ConfirmationSample(\strlen($input), $durationMs, $preview, $code, $match->error);
    }

    /**
     * @param list<ConfirmationSample> $samples
     */
    private function confirmation(bool $reproduced, array $samples, ConfirmationOptions $options, bool $withoutMatches): Confirmation
    {
        return new Confirmation(
            $reproduced,
            $samples,
            self::JIT_SETTING,
            $options->backtrackLimit,
            $options->recursionLimit,
            1,
            $options->timeoutMs,
            false,
            $reproduced ? 'backtrack_limit' : null,
            $withoutMatches ? self::WITHOUT_MATCHES : null,
            null,
        );
    }
}
