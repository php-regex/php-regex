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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Redos\Backtrack\SearchCostReplayer;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The replay of a short match on the subject the prefix, 256 run words and
 * the breaker make: the attempts pinned 64 and 128 run words into the run
 * each match past their start within 64 run words, or fail there and leave
 * the match to the next attempts of their call, a retry after a match
 * "\K" leaves empty reads no further, and the attempt pinned at 64 takes one
 * more step at least per run word than the one pinned at 128.
 */
final class RedosShortMatchReplayTest extends TestCase
{
    private const WORDS = 256;

    private const QUARTER = 64;

    private const MAX_MATCH_WORDS = 64;

    #[Test]
    #[DataProvider('provideShortMatchWitnesses')]
    public function test_replay_of_short_matches_follows_the_engine_on_the_witness(string $pattern, string $prefix, string $run, string $breaker, bool $replays): void
    {
        $this->assertSame($replays, self::engineShows($pattern, $prefix, $run, $breaker), 'Oracle: '.$pattern);
        $this->assertSame($replays, (new SearchCostReplayer())->replaysShortMatches($pattern, $prefix, $run, $breaker), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, run: string, breaker: string, replays: bool}>
     */
    public static function provideShortMatchWitnesses(): iterable
    {
        // The run starts after the prefix: on "ab" alone the attempts would
        // start on a "b".
        yield 'run after a prefix' => ['pattern' => '/ab(?:(?:ab)+\d)?/', 'prefix' => 'a', 'run' => 'ab', 'breaker' => '', 'replays' => true];
        // The call started on the "a" goes on to the "b", whose attempt
        // reads the run.
        yield 'run word the pattern does not start' => ['pattern' => '/b(?:(?:ab)+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => true];
        yield 'attempt that reads the run and fails before a match on the next character' => ['pattern' => '/ab[ab]*c|b/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => true];
        yield 'attempts that fail before a match 64 run words further' => ['pattern' => '/a(?:.*c)|(?<=^a{128}|^a{192})a/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'replays' => false];
        yield 'call that matches nowhere' => ['pattern' => '/a[ab]*c/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => false];
        yield 'call tied to its start that matches nowhere' => ['pattern' => '/\Gab[ab]*c|\Gb/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => false];
        yield 'call that goes on past a cheap failure' => ['pattern' => '/ab[ab]c|b/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => false];
        yield 'same run started where the pattern starts' => ['pattern' => '/b(?:(?:ab)+\d)?/', 'prefix' => 'a', 'run' => 'ba', 'breaker' => '', 'replays' => true];
        // The bound counts run words, not characters.
        yield 'match of four run words' => ['pattern' => '/abababab(?:(?:ab)+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => true];
        yield 'match of 64 run words' => ['pattern' => '/(?:ab){64}(?:(?:ab)+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => true];
        yield 'match past 64 run words' => ['pattern' => '/(?:ab){65}(?:(?:ab)+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => false];
        yield 'attempt that reads the run before a match that reads it too' => ['pattern' => '/a(?:a+\d)?a*/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'replays' => false];
        // Each attempt takes the same 42 steps: they add up past a quarter
        // of the run, but do not grow with it.
        yield 'attempts of the same cost' => ['pattern' => '/a(?:a{1,40}\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'replays' => false];
        yield 'attempts that match only a quarter and half-way through the run' => ['pattern' => '/(?<=^a{128}|^a{64})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'replays' => true];
        yield 'retry after a kept empty match that reads the run' => ['pattern' => '/a\K(?:(?:ba)+\d)?|b(?:ab)+/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => false];
        yield 'retry after a kept empty match that reads four run words' => ['pattern' => '/a\K(?:(?:ba)+\d)?|babababa/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => true];
        yield 'retry after a kept empty match that reads 64 run words' => ['pattern' => '/a\K(?:(?:ba)+\d)?|b(?:ab){63}a/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => true];
        yield 'retry after a kept empty match that reads 65 run words' => ['pattern' => '/a\K(?:(?:ba)+\d)?|b(?:ab){64}a/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'replays' => false];
        // Pinned, the retry fails where the kept empty match ends; a search
        // from there would match the breaker.
        // PCRE2's auto-possession makes "a+" possessive before "(?:b)?+a",
        // PHP leaves it on: each pinned attempt then fails its lookahead and
        // matches the rest of the run, where "(*NO_AUTO_POSSESS)" matches
        // one "a" (PCRE2 10.39 to 10.49).
        yield 'attempts auto-possession leaves on a long match' => ['pattern' => '/(?=a+(?:b)?+a)a(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'replays' => false];
        yield 'attempts auto-possession leaves on a long match after a character' => ['pattern' => '/a(?=a+(?:b)?+a)(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'replays' => false];
        yield 'retry after a kept empty match that fails where it is pinned' => ['pattern' => '/\Ga\K(?:(?:ba)+\d)?|!/', 'prefix' => '', 'run' => 'ab', 'breaker' => '!', 'replays' => true];
    }

    /**
     * The attempts at other offsets of the run fail: the replay pins them a
     * quarter and half-way through it.
     */
    #[Test]
    public function test_replay_of_short_matches_pins_its_attempts_a_quarter_and_half_way_through_the_run(): void
    {
        $pattern = '/(?<=^a{128}|^a{64})a(?:a+\d)?/';
        $pinned = PcreAttemptSteps::pinned($pattern);
        $subject = str_repeat('a', self::WORDS);
        foreach ([51, 85, 102, 170, 192] as $offset) {
            $this->assertSame(0, preg_match($pinned, $subject, $matches, 0, $offset), \sprintf('Oracle: the attempt at %d matches.', $offset));
        }

        $this->assertTrue((new SearchCostReplayer())->replaysShortMatches($pattern, '', 'a', ''));
    }

    /**
     * The attempt pinned at a "d" ends without a match within 50 steps, and
     * the call goes on to the "a" after it, whose attempt takes one more for
     * each run word left: where the limit stops that one, the replay
     * neither confirms nor refutes the witness.
     */
    #[Test]
    public function test_replay_of_short_matches_says_nothing_where_the_limit_stops_the_call_past_its_first_attempt(): void
    {
        $pattern = '/a(?:b{1,64}c)*(?:d[^y]*z)?/';
        $subject = str_repeat('da', self::WORDS);
        $start = 2 * self::QUARTER;
        $limit = ini_get('pcre.backtrack_limit');
        $engine = [];

        try {
            foreach ([50, 10_000] as $steps) {
                ini_set('pcre.backtrack_limit', (string) $steps);
                $engine[$steps] = [
                    @preg_match(PcreInterpreter::pattern($pattern).'A', $subject, $matches, 0, $start),
                    @preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, 0, $start),
                    preg_last_error(),
                ];
            }
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        $this->assertSame([50 => [0, false, \PREG_BACKTRACK_LIMIT_ERROR], 10_000 => [0, 1, \PREG_NO_ERROR]], $engine, 'Oracle: the attempt fails under both limits, the call finishes under the second.');

        $replayer = new SearchCostReplayer();
        $this->assertNull($replayer->replaysShortMatches($pattern, '', 'da', '', new ConfirmationOptions(backtrackLimit: 50)));
        $this->assertTrue($replayer->replaysShortMatches($pattern, '', 'da', '', new ConfirmationOptions(backtrackLimit: 10_000)));
    }

    /**
     * What the engine shows of the witness: each pinned attempt, or the
     * call started there when it fails, matches past its start within 64
     * run words, the retry after a kept empty match reads no further, and
     * the first takes a step at least per run word more than the second.
     */
    private static function engineShows(string $pattern, string $prefix, string $run, string $breaker): bool
    {
        $subject = $prefix.str_repeat($run, self::WORDS).$breaker;
        $counted = PcreAttemptSteps::pinned($pattern);
        $pinned = PcreInterpreter::pattern($pattern).'A';
        $retry = PcreInterpreter::pattern($pattern[0].'(*NOTEMPTY_ATSTART)'.substr($pattern, 1)).'A';
        $bound = self::MAX_MATCH_WORDS * \strlen($run);
        $short = true;
        $steps = [];
        foreach ([1, 2] as $quarters) {
            $start = \strlen($prefix) + $quarters * self::QUARTER * \strlen($run);
            $fails = 0 === preg_match($pinned, $subject, $matches, 0, $start);
            $steps[] = PcreAttemptSteps::steps($fails ? substr($counted, 0, -1) : $counted, $subject, $start);
            if (1 !== preg_match($fails ? substr($pinned, 0, -1) : $pinned, $subject, $matches, \PREG_OFFSET_CAPTURE, $start)) {
                $short = false;

                continue;
            }

            $end = $matches[0][1] + \strlen($matches[0][0]);
            $short = $short && $end > $start && $end <= $start + $bound;
            if ('' === $matches[0][0] && 1 === preg_match($retry, $subject, $retried, \PREG_OFFSET_CAPTURE, $end)) {
                $short = $short && $retried[0][1] + \strlen($retried[0][0]) <= $end + $bound;
            }
        }

        return $short && $steps[0] - $steps[1] >= self::QUARTER;
    }
}
