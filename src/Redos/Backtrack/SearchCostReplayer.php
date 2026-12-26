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

use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Redos\ConfirmationOptions;

/**
 * Replays a search-cost witness on the running engine, in steps rather than
 * time. pcre.backtrack_limit is PCRE2's match limit, counted afresh at each
 * start position of a search: the smallest limit under which one attempt
 * finishes is that attempt's step count. The attempt is pinned to an offset
 * with the "A" modifier and run in the interpreter, "(*NO_JIT)", with
 * "(*NO_AUTO_POSSESS)": PCRE2 makes most single loops possessive, which reads
 * the same characters but counts none of them. Only the steps are counted
 * so: where a search or an attempt matches is read of the pattern as PHP
 * runs it, auto-possession on, which may match otherwise: "/a+(?:b)?+a/"
 * finds nothing in "aa" on PCRE2 10.39 to 10.50, with the verb it finds
 * "aa".
 *
 * The witness replays when the search on it matches nowhere before the
 * breaker, and an attempt started further from the breaker takes at least
 * one more step per run word; the one of short matches, when each such
 * attempt, or a later one of the call it starts, matches a little past its
 * start instead. Where the model does not read a witness exactly, the loop
 * of every match is also followed from the subject's start, as the attempts
 * pinned a quarter and half-way through the run alone may be ones it never
 * makes: the replay pins two of its own calls instead. The counter sees nothing
 * inside an atomic or possessive repeat of a single character set ("a++",
 * "(?>a+)"), and counts a repeat of a group, "(?:a)++" or "(?>a+b)+", at
 * each pass: the search proof hands over the pattern with each such
 * character in a group of its own, which changes no match. A pattern that
 * leaves no delimiter for the counting verbs does not replay, whatever it
 * costs. The subject holds 256 run words: a bounded repeat above that would
 * look unbounded to it, so the prover never brings a run read through a
 * bounded repeat it reads as unbounded.
 *
 * The JIT is not measured: under it some pattern and subject pairs crash PHP
 * (PCRE2 10.40 to 10.50), so every run goes through the engine, which turns
 * it off.
 *
 * @internal
 */
final class SearchCostReplayer implements SearchCostReplayerInterface
{
    /**
     * The run words of the subject the steps are counted on.
     */
    private const WORDS = 256;

    private const MAX_STEPS = 10_000_000;

    /**
     * The most run words a short match reads, as the search-cost proof
     * bounds it: a quarter of the run, so that the match of the attempt
     * pinned half-way through ends inside it.
     */
    private const MAX_MATCH_WORDS = 64;

    private const NO_AUTO_POSSESS = '(*NO_AUTO_POSSESS)';

    private const NOTEMPTY_AT_START = '(*NOTEMPTY_ATSTART)';

    /**
     * Whether the engine, without its JIT, starts attempts inside the run
     * that each read what is left of it, and matches nowhere before the
     * breaker; null when the engine cannot count: the limits of the
     * options stop the search or a pinned attempt before it ends, or
     * ini_set() cannot set them.
     */
    #[\Override]
    public function replays(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): ?bool
    {
        $options ??= new ConfirmationOptions();
        $interpreted = self::interpreted($pattern);
        if (null === $interpreted) {
            return false;
        }

        // A search that matches the witness ends there, before the attempts
        // the run starts after that match. A match that starts in the
        // breaker or at the subject's end comes after every one of them,
        // when an attempt started there made it: "\K" may report there one
        // an earlier attempt made, so a pattern holding it matches nowhere.
        $subject = $prefix.str_repeat($run, self::WORDS).$breaker;
        $search = self::counts($interpreted, $subject, 0, self::MAX_STEPS, $options, \PREG_OFFSET_CAPTURE);
        if (null === $search->matched) {
            return null;
        }
        $found = $search->groups[0] ?? null;
        if ($search->matched && (str_contains($pattern, '\K') || !\is_array($found) || $found[1] < \strlen($subject) - \strlen($breaker))) {
            return false;
        }

        return self::readsTheRestOfTheRun($interpreted, $subject, \strlen($prefix), \strlen($run), $options);
    }

    /**
     * Whether the engine, without its JIT, stops the search started a
     * quarter and half-way through the run on an empty match within one run
     * word, as each search of the loop of preg_match_all() and its kin then
     * does, and whether the retry PHP makes there, pinned and refusing an
     * empty match at its start (PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED),
     * fails and takes one more step at least per run word left; null when
     * the engine cannot count. The loop calls the engine afresh at each
     * offset, so "\G" holds where the replay pins an attempt, as it does
     * there. The searches start at the calls given instead, when given.
     */
    #[\Override]
    public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool
    {
        $options ??= new ConfirmationOptions();
        $interpreted = self::interpreted($pattern);
        if (null === $interpreted) {
            return false;
        }

        $subject = $prefix.str_repeat($run, self::WORDS).$breaker;
        $pins = self::pins($calls, $prefix, $run);
        $retry = self::retry($interpreted);
        $countedRetry = self::retry(self::counted($interpreted));
        $steps = [];
        foreach ($pins as $start) {
            $search = self::counts($interpreted, $subject, $start, self::MAX_STEPS, $options, \PREG_OFFSET_CAPTURE);
            if (null === $search->matched) {
                return null;
            }

            // The loop moves on past a match that reads the run; the empty
            // match may stand one character on, where a pattern refusing it
            // at the start of each call puts it.
            $found = $search->groups[0] ?? null;
            if (!$search->matched || !\is_array($found) || '' !== $found[0] || $found[1] > $start + \strlen($run)) {
                return false;
            }

            // A retry that matches moves the loop on; one the limits stop
            // cannot be counted either.
            if (true === self::counts($retry, $subject, $found[1], self::MAX_STEPS, $options)->matched) {
                return false;
            }

            $step = self::steps($countedRetry, $subject, $found[1], $options);
            if (null === $step) {
                return null;
            }

            $steps[] = $step;
        }

        return self::grows($steps, $pins, $run);
    }

    /**
     * Whether the engine, without its JIT, ends the attempt pinned a quarter
     * and half-way through the run on a match past its start within
     * MAX_MATCH_WORDS run words, as the call of the loop of
     * preg_match_all() and its kin started there does, and whether the
     * attempt takes one more step at least per run word left; null when the
     * engine cannot count. Where the attempt fails, the call goes on to a
     * match further on, held to the same bound, and the steps are those of
     * the longest of its attempts. A match that "\K" leaves empty makes PHP
     * retry where it ends, refusing an empty match there: that retry must
     * not read past the same bound, so that the loop goes on inside the
     * run. The attempts are pinned at the calls given instead, when given.
     */
    #[\Override]
    public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool
    {
        return self::endsOnShortMatches($pattern, $prefix, $run, $breaker, $options ?? new ConfirmationOptions(), true, $calls);
    }

    /**
     * Whether the engine, without its JIT, ends the attempt pinned a quarter
     * and half-way through the run on a match within MAX_MATCH_WORDS run
     * words, an empty one too, as the call started there by a loop that
     * calls preg_match() again where each match ends does, and whether the
     * attempt takes one more step at least per run word left; null when
     * the engine cannot count. Such a loop makes no retry after an empty
     * match: it goes one byte on. The attempts are pinned at the calls
     * given instead, when given.
     */
    #[\Override]
    public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool
    {
        return self::endsOnShortMatches($pattern, $prefix, $run, $breaker, $options ?? new ConfirmationOptions(), false, $calls);
    }

    /**
     * Whether the engine, without its JIT, runs the loop of every match
     * from the subject's start to a call at or before the run's start that
     * finds no match before the breaker, and whether the attempt pinned a
     * quarter through the run takes one more step at least per run word
     * than the one half-way: the search of that call reads the rest of the
     * run at each of its attempts. A call starts where the last match
     * ended; after an empty match PHP's loop retries there, refusing it,
     * and goes one character on when the retry finds nothing, a loop of
     * preg_match() calls one byte on. A match that reads into the run ends
     * the replay: the call after it starts inside the run. Null when the
     * engine cannot count. A pattern holding "\K" does not replay: the
     * match reported may start before the attempt that made it. Given an
     * offset, the replay is the one call preg_match() makes from there.
     */
    #[\Override]
    public function replaysLaterCall(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, ?int $offset = null): ?bool
    {
        $options ??= new ConfirmationOptions();
        $given = null !== $offset;
        $interpreted = self::interpreted($pattern);
        if (null === $interpreted || str_contains($pattern, '\K')) {
            return false;
        }

        $subject = $prefix.str_repeat($run, self::WORDS).$breaker;
        $breakerAt = \strlen($subject) - \strlen($breaker);
        $retry = self::retry($interpreted);
        $unicode = str_contains(NoJit::split($interpreted)[3] ?? '', 'u');
        $offset ??= 0;
        $call = $interpreted;
        while ($offset <= \strlen($prefix)) {
            $search = self::counts($call, $subject, $offset, self::MAX_STEPS, $options, \PREG_OFFSET_CAPTURE);
            if (null === $search->matched) {
                return null;
            }

            $found = $search->matched ? $search->groups[0] ?? null : null;
            if (!\is_array($found) || $found[1] >= $breakerAt) {
                // A retry that finds nothing moves the loop one character
                // on; a call of its own has searched the whole run.
                if ($call === $retry) {
                    $offset += self::unitAt($subject, $offset, $unicode);
                    $call = $interpreted;

                    continue;
                }

                return self::readsTheRestOfTheRun($interpreted, $subject, \strlen($prefix), \strlen($run), $options);
            }

            // The call given an offset ends on its match.
            if ($given) {
                return false;
            }

            $text = (string) $found[0];
            $offset = $found[1] + \strlen($text) + ('' === $text && !$retries ? 1 : 0);
            $call = '' === $text && $retries ? $retry : $interpreted;
        }

        return false;
    }

    /**
     * The two calls of the loop of every match, followed from the subject's
     * start, that the replays of that loop pin: the first it makes a quarter
     * through the run or past it, then the first it makes a quarter of the
     * run past that or more, starting at the same place in a run word, by
     * three quarters of the run at most, so that a bound's worth of the run
     * is left after it. Every match before the second must end within
     * MAX_MATCH_WORDS run words of where its call started. False when the
     * loop makes no such calls, null when the engine cannot follow it. The
     * attempts pinned a quarter and half-way through the run alone may be
     * ones the loop never makes: the first call of "(?<!a)a+|a*b|a" matches
     * the whole run behind its lookbehind, where each pinned attempt reads
     * the rest of the run before it matches one character, and the calls of
     * "(?<=a)aaa(?:a+\d)?", three characters apart from the second, pass
     * over the one half-way through.
     */
    #[\Override]
    public function callsFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, int $offset = 0): array|false|null
    {
        $interpreted = self::interpreted($pattern);
        if (null === $interpreted) {
            return false;
        }

        return self::loopCalls(
            $interpreted,
            $prefix.str_repeat($run, self::WORDS).$breaker,
            \strlen($prefix),
            \strlen($run),
            $options ?? new ConfirmationOptions(),
            $retries,
            $offset,
        );
    }

    /**
     * Whether the attempt pinned a quarter through the run takes one more
     * step at least per run word than the one pinned half-way; null when
     * the engine cannot count.
     *
     * @param int $prefix the bytes before the run
     * @param int $length the bytes of a run word
     */
    private static function readsTheRestOfTheRun(string $interpreted, string $subject, int $prefix, int $length, ConfirmationOptions $options): ?bool
    {
        $counted = self::counted($interpreted);
        $quarter = intdiv(self::WORDS, 4);
        $far = self::steps($counted.'A', $subject, $prefix + $quarter * $length, $options);
        $near = self::steps($counted.'A', $subject, $prefix + 2 * $quarter * $length, $options);

        return null === $far || null === $near ? null : $far - $near >= $quarter;
    }

    /**
     * @param bool                 $retries whether the loop is PHP's own, which goes on from a match that
     *                                      reads a character and retries after one "\K" leaves empty
     * @param array{int, int}|null $calls   the offsets of the two calls pinned; a quarter and half-way
     *                                      through the run when null
     */
    private static function endsOnShortMatches(string $pattern, string $prefix, string $run, string $breaker, ConfirmationOptions $options, bool $retries, ?array $calls): ?bool
    {
        $interpreted = self::interpreted($pattern);
        if (null === $interpreted) {
            return false;
        }

        $subject = $prefix.str_repeat($run, self::WORDS).$breaker;
        $pins = self::pins($calls, $prefix, $run);
        $counted = self::counted($interpreted).'A';
        $pinned = $interpreted.'A';
        $retry = self::retry($interpreted);
        $countedRetry = self::retry(self::counted($interpreted));
        $bound = self::MAX_MATCH_WORDS * \strlen($run);
        $steps = [];
        foreach ($pins as $start) {
            $step = self::steps($counted, $subject, $start, $options);
            if (null === $step) {
                return null;
            }

            // As PHP runs it, the attempt may match otherwise, or not
            // finish under the limits: it does not replay then.
            $match = self::matchFrom($pinned, $subject, $start, $options);
            // Where the attempt fails, the call goes on with the next ones
            // to its match. The limit is counted afresh for each: the steps
            // of the call are those of its longest attempt.
            $goesOn = false === $match;
            if ($goesOn) {
                $match = self::matchFrom($interpreted, $subject, $start, $options);
                if (null === $match) {
                    return null;
                }
            }

            if (!\is_array($match) || $match[0] > $start + $bound) {
                return false;
            }

            if ($goesOn) {
                $step = self::steps(self::counted($interpreted), $subject, $start, $options);
                if (null === $step) {
                    return null;
                }
            }

            // After an empty match where the call starts, PHP retries there,
            // refusing it: the call ends on the retry's match, and pays its
            // steps too.
            if ($retries && $match[0] === $start) {
                $match = self::matchFrom($retry, $subject, $start, $options);
                $again = self::steps($countedRetry, $subject, $start, $options);
                if (null === $match || null === $again) {
                    return null;
                }

                if (false === $match || $match[0] > $start + $bound) {
                    return false;
                }

                $step += $again;
            }

            // The loop retries after a match "\K" leaves empty; one the
            // limits stop cannot be counted either.
            if ($retries && $match[1]) {
                $retried = self::matchFrom($retry, $subject, $match[0], $options);
                if (null === $retried) {
                    return null;
                }

                if (false !== $retried && $retried[0] > $match[0] + $bound) {
                    return false;
                }
            }

            // The calls a loop of preg_match() makes next must go on inside
            // the run, past a run word: after an empty match the next one
            // starts one byte on, inside the run word.
            if (!$retries) {
                $reaches = self::goesOn($interpreted, $subject, $match, $start + \strlen($run), $bound, $options);
                if (true !== $reaches) {
                    return $reaches;
                }
            }

            $steps[] = $step;
        }

        return self::grows($steps, $pins, $run);
    }

    /**
     * The offsets of the two calls pinned: those given, or a quarter and
     * half-way through the run.
     *
     * @param array{int, int}|null $calls
     *
     * @return array{int, int}
     */
    private static function pins(?array $calls, string $prefix, string $run): array
    {
        $quarter = intdiv(self::WORDS, 4) * \strlen($run);

        return $calls ?? [\strlen($prefix) + $quarter, \strlen($prefix) + 2 * $quarter];
    }

    /**
     * Whether the attempt pinned at the first call takes one more step at
     * least than the one at the second per run word between them.
     *
     * @param list<int>       $steps
     * @param array{int, int} $pins
     */
    private static function grows(array $steps, array $pins, string $run): bool
    {
        return $steps[0] - $steps[1] >= intdiv($pins[1] - $pins[0], \strlen($run));
    }

    /**
     * The calls of the loop of every match from the subject's start that the
     * replays pin, each a call of its own, every match before the second
     * ending within the bound of where its call started; false when the loop
     * makes none, null when the limits of the options stop the engine. A
     * call starts where the last match ended (ext/pcre/php_pcre.c). After an
     * empty match PHP calls the engine again there, refusing an empty match
     * at that start and pinned to it (PCRE2_NOTEMPTY_ATSTART |
     * PCRE2_ANCHORED): what it finds is a match as any other, and when it
     * finds nothing the loop goes one character on, a code unit, or a whole
     * character under u. A pinned attempt that matches past its start, or
     * the search that ends on an empty match, runs there as the retry does:
     * the replays pin a retry as any other call. A loop of preg_match() calls
     * makes no retry: it goes one byte on. A call that finds nothing ends the
     * loop.
     *
     * @param int  $prefix  the bytes before the run
     * @param int  $length  the bytes of a run word
     * @param bool $retries whether the loop is PHP's own
     * @param int  $from    where the loop starts: the offset preg_match_all() is given
     *
     * @return array{int, int}|false|null
     */
    private static function loopCalls(string $interpreted, string $subject, int $prefix, int $length, ConfirmationOptions $options, bool $retries, int $from = 0): array|false|null
    {
        $quarter = intdiv(self::WORDS, 4) * $length;
        $bound = self::MAX_MATCH_WORDS * $length;
        $retry = self::retry($interpreted);
        $unicode = str_contains(NoJit::split($interpreted)[3] ?? '', 'u');
        $first = null;
        $offset = $from;
        $call = $interpreted;
        while ($offset <= $prefix + 3 * $quarter) {
            if ($offset >= $prefix + $quarter) {
                if (null !== $first && $offset - $first >= $quarter && 0 === ($offset - $first) % $length) {
                    return [$first, $offset];
                }

                $first ??= $offset;
            }

            $match = self::matchFrom($call, $subject, $offset, $options);
            if (null === $match) {
                return null;
            }

            if (false === $match) {
                if ($call === $interpreted) {
                    return false;
                }

                $offset += self::unitAt($subject, $offset, $unicode);
                $call = $interpreted;

                continue;
            }

            if ($match[0] > $offset + $bound) {
                return false;
            }

            $offset = $match[1] && !$retries ? $match[0] + 1 : $match[0];
            $call = $match[1] && $retries ? $retry : $interpreted;
        }

        return false;
    }

    /**
     * The bytes PHP's loop moves past at the offset after a retry that finds
     * nothing: one, or under u those of the character there, its first and
     * the continuation bytes after it (calculate_unit_length()).
     */
    private static function unitAt(string $subject, int $offset, bool $unicode): int
    {
        $unit = 1;
        while ($unicode && 0x80 === (\ord($subject[$offset + $unit] ?? "\0") & 0xC0)) {
            $unit++;
        }

        return $unit;
    }

    /**
     * Whether the calls a loop of preg_match() makes after a match, each
     * searching from where the last match ended, one byte on after an empty
     * one, reach the offset, each on a match that ends within the bound of
     * where it starts; null when the limits of the options stop the engine.
     *
     * @param array{int, bool} $match where the match ends, and whether it is empty
     */
    private static function goesOn(string $interpreted, string $subject, array $match, int $until, int $bound, ConfirmationOptions $options): ?bool
    {
        $offset = $match[1] ? $match[0] + 1 : $match[0];
        while ($offset < $until) {
            $next = self::matchFrom($interpreted, $subject, $offset, $options);
            if (!\is_array($next)) {
                return $next;
            }

            if ($next[0] > $offset + $bound) {
                return false;
            }

            $offset = $next[1] ? $next[0] + 1 : $next[0];
        }

        return true;
    }

    /**
     * Where the match of the pattern from the offset ends, and whether it
     * is empty, as "\K" may leave one that reads a character; false when
     * there is none, null when the limits of the options stop the engine.
     *
     * @return array{int, bool}|false|null
     */
    private static function matchFrom(string $pattern, string $subject, int $offset, ConfirmationOptions $options): array|false|null
    {
        $found = self::counts($pattern, $subject, $offset, self::MAX_STEPS, $options, \PREG_OFFSET_CAPTURE);
        if (null === $found->matched) {
            return null;
        }

        $whole = $found->groups[0] ?? null;
        if (!\is_array($whole)) {
            return false;
        }

        $text = (string) $whole[0];

        return [$whole[1] + \strlen($text), '' === $text];
    }

    /**
     * The steps of the attempt pinned at the offset, one of the attempts of
     * the search that finished; null when it does not finish under the
     * limits of the options, which PCRE2 counts per attempt.
     */
    private static function steps(string $pinned, string $subject, int $offset, ConfirmationOptions $options): ?int
    {
        $low = 1;
        $high = min(self::MAX_STEPS, $options->backtrackLimit);
        if (null === self::counts($pinned, $subject, $offset, $high, $options)->matched) {
            return null;
        }

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if (null === self::counts($pinned, $subject, $offset, $middle, $options)->matched) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * The pattern as PHP runs it, in the interpreter: "(*NO_JIT)" after the
     * opening delimiter, where the engine puts it; null when no delimiter is
     * left for it.
     */
    private static function interpreted(string $pattern): ?string
    {
        $prepared = (new PcreEngine())->prepare($pattern);

        return NoJit::VERB === substr($prepared, 1, \strlen(NoJit::VERB)) ? $prepared : null;
    }

    /**
     * The interpreted pattern counted: "(*NO_AUTO_POSSESS)" after its
     * "(*NO_JIT)".
     */
    private static function counted(string $interpreted): string
    {
        return substr_replace($interpreted, NoJit::VERB.self::NO_AUTO_POSSESS, 1, \strlen(NoJit::VERB));
    }

    /**
     * The call PHP makes again after an empty match, pinned where it ends
     * and refusing an empty match there.
     */
    private static function retry(string $pattern): string
    {
        return substr_replace($pattern, self::NOTEMPTY_AT_START, 1, 0).'A';
    }

    /**
     * The engine's answer for the attempts from the offset, under the step
     * limit capped by the caller's policy and its recursion limit. The engine
     * leaves the ini as it found it and keeps a warning from the output.
     *
     * @param 0|256|512|768 $flags the preg_match() flags: PREG_OFFSET_CAPTURE for where a match stands
     */
    private static function counts(string $pattern, string $subject, int $offset, int $limit, ConfirmationOptions $options, int $flags = 0): PcreMatch
    {
        $limits = new PcreLimits(min($limit, $options->backtrackLimit), $options->recursionLimit);

        return (new PcreEngine())->match($pattern, $subject, $flags, $offset, $limits);
    }
}
