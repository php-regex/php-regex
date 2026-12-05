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
 * The replay of a loop of every match from the subject's start, on the
 * subject the prefix, 256 run words and the breaker make: the calls the loop
 * makes, up to the two the replays pin. The first is the first call 64 run
 * words into the run or past it; the second the first call 64 run words past
 * the first or more that starts at the same place in a run word, 192 run
 * words into the run at most. Every match before the second ends within 64
 * run words of where its call started. The attempts pinned at fixed offsets
 * alone may be ones the loop never makes: the first call of "(?<!a)a+|a*b|a"
 * matches the whole run, where each pinned attempt reads the rest of the run
 * before it matches one character; and the calls of "(?<=a)aaa(?:a+\d)?",
 * three characters apart from the second, pass over the attempt pinned
 * half-way through the run.
 */
final class RedosLoopFromTheStartReplayTest extends TestCase
{
    private const WORDS = 256;

    private const QUARTER = 64;

    private const MAX_MATCH_WORDS = 64;

    /**
     * PHP's own loop starts each call where the last match ended. After an
     * empty match it calls the engine again there, refusing an empty match
     * at that start and pinned to it, then goes one character on when that
     * fails. A loop of preg_match() calls, as the lazy Strings::matchAll() of
     * nette/utils makes, goes one byte on after an empty match, with no
     * retry.
     *
     * @param array{int, int}|false|null  $calls
     * @param array{backtrackLimit?: int} $options
     */
    #[Test]
    #[DataProvider('provideLoops')]
    public function test_replay_from_the_start_follows_the_loop_of_every_match(string $pattern, string $prefix, string $run, string $breaker, bool $retries, array|false|null $calls, array $options = []): void
    {
        $subject = $prefix.str_repeat($run, self::WORDS).$breaker;
        if (isset($options['backtrackLimit'])) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $subject, $options['backtrackLimit']), 'Oracle: the first call of '.$pattern.' finishes under the limit.');
        } else {
            $this->assertSame($calls, $retries ? self::phpLoopCalls($pattern, $prefix, $run, $subject) : self::matchLoopCalls($pattern, $prefix, $run, $subject), 'Oracle: '.$pattern);
        }

        $this->assertSame($calls, (new SearchCostReplayer())->callsFromTheStart($pattern, $prefix, $run, $breaker, new ConfirmationOptions(...$options), $retries), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, run: string, breaker: string, retries: bool, calls: array{int, int}|false|null, options?: array{backtrackLimit: int}}>
     */
    public static function provideLoops(): iterable
    {
        yield 'calls on each character' => ['pattern' => '/a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        yield 'calls every four run words' => ['pattern' => '/a{4}(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        yield 'calls every five run words' => ['pattern' => '/a{5}(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [65, 130]];
        yield 'calls on each run word of two characters' => ['pattern' => '/ab(?:(?:ab)+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'retries' => true, 'calls' => [128, 256]];
        // The calls start every three characters, on either character of a
        // run word in turn: the second pinned is one that starts on the
        // same character as the first.
        yield 'calls that start on either character of a run word' => ['pattern' => '/[ab]{3}(?:[ab]+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'retries' => true, 'calls' => [129, 261]];
        // The calls start every 127 characters, on either character of a
        // run word in turn: the next one on the same character as the first
        // starts past the three quarters of the run.
        yield 'calls that start on the same character too far apart' => ['pattern' => '/[ab]{127}(?:[ab]+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'retries' => true, 'calls' => false];
        // Each call after the first starts on the "d" and searches on to the
        // next "bc".
        yield 'calls that search past their start' => ['pattern' => '/bc(?:(?:dabc)+\d)?/', 'prefix' => '', 'run' => 'abcd', 'breaker' => '', 'retries' => true, 'calls' => [259, 515]];
        // The first call searches from the subject's start, past the prefix.
        yield 'run after a prefix' => ['pattern' => '/ab(?:(?:ab)+\d)?/', 'prefix' => 'a', 'run' => 'ab', 'breaker' => '', 'retries' => true, 'calls' => [129, 257]];
        yield 'first call that goes on past a lookbehind' => ['pattern' => '/(?<=a)a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        yield 'first call that matches the run behind a lookbehind' => ['pattern' => '/(?<!a)a+|a*b|a/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'calls' => false];
        yield 'first call that matches the run before empty matches' => ['pattern' => '/(?<!a)a+|(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'calls' => false];
        // Auto-possession, which PHP leaves on, changes the match: the first
        // call matches the run whole, where "(*NO_AUTO_POSSESS)" matches one
        // "a" at each call, from PCRE2 10.39 to 10.49.
        yield 'first call that matches the run where auto-possession changes the match' => ['pattern' => '/(?=a+(?:b)?+a)a(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'calls' => false];
        yield 'first call that reads the run behind a lookbehind' => ['pattern' => '/(?<=a{5})a(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'calls' => false];
        yield 'calls that match only a quarter and half-way through the run' => ['pattern' => '/(?<=^a{128}|^a{64})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => false];
        yield 'loop that stops before the run' => ['pattern' => '/(?<!a{5})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => false];
        // The bound counts from where the call starts, the subject's start
        // for the first one.
        yield 'first match that ends 64 run words in' => ['pattern' => '/(?<=a{63})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        yield 'first match that ends 65 run words in' => ['pattern' => '/(?<=a{64})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => false];
        // The calls start every three run words, from the second or from the
        // third: they pass over the offsets a quarter or half-way through.
        yield 'calls that pass over the offset half-way through' => ['pattern' => '/(?<=a)aaa(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 130]];
        yield 'calls that pass over the offset a quarter through' => ['pattern' => '/^aa|(?<=a)aaa(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [65, 131]];
        // Each call ends on an empty match: the retry there fails, and the
        // loop goes on one character on, two bytes under u.
        yield 'empty matches, each retried' => ['pattern' => '/(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        yield 'empty match, then one character on' => ['pattern' => '/(?:(?<=a)a(?:a+\d)?)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        yield 'empty match, then one character of two bytes on' => ['pattern' => '/(?:(?<=é)é(?:é+\d)?)?/u', 'prefix' => '', 'run' => 'é', 'breaker' => '', 'retries' => true, 'calls' => [128, 256]];
        yield 'empty matches, then one byte past ASCII on without u' => ['pattern' => '/(?:\xa9+\d)?/', 'prefix' => '', 'run' => "\xa9", 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        // The retry after the first empty match matches the "a", and the
        // loop goes on from its end.
        yield 'empty match, then a retry that matches' => ['pattern' => '/(?<=a)a(?:a+\d)?|^(?=a)|^a/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        // Each retry matches three characters, and the call after it starts
        // where it ends: the calls start every three run words, each on an
        // empty match the retry goes past.
        yield 'retries that match three characters' => ['pattern' => '/(?:aaa)??/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [66, 132]];
        // Each match that "\K" leaves empty past its start makes PHP retry
        // where it ends, and the retry matches the same way: after the
        // first, every call is a retry.
        yield 'retries after each match \K leaves empty' => ['pattern' => '/a\K(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => [64, 128]];
        // "a+" before "a" is not made possessive: it backtracks.
        yield 'limits too low for the first call' => ['pattern' => '/(?<=a)a(?:a+a\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'calls' => null, 'options' => ['backtrackLimit' => 50]];
        // A loop of preg_match() calls makes no retry: one byte on after
        // each empty match, it calls the engine at every offset.
        yield 'loop of preg_match() calls on empty matches' => ['pattern' => '/(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'calls' => [64, 128]];
        yield 'loop of preg_match() calls, where PHP would retry' => ['pattern' => '/(?:aaa)??/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'calls' => [64, 128]];
        yield 'loop of preg_match() calls, where PHP would retry two characters' => ['pattern' => '/(?:aa)??/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'calls' => [64, 128]];
        yield 'loop of preg_match() calls every five run words' => ['pattern' => '/a{5}(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'calls' => [65, 130]];
        yield 'loop of preg_match() calls on either character of a run word' => ['pattern' => '/[ab]{3}(?:[ab]+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'retries' => false, 'calls' => [129, 261]];
        yield 'loop of preg_match() calls on the same character too far apart' => ['pattern' => '/[ab]{127}(?:[ab]+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'retries' => false, 'calls' => false];
        yield 'loop of preg_match() calls whose first call matches the run' => ['pattern' => '/(?<!a)a+|a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => false, 'calls' => false];
        yield 'loop of preg_match() calls whose first call matches the run where auto-possession changes the match' => ['pattern' => '/(?=a+(?:b)?+a)a(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => false, 'calls' => false];
        yield 'loop of preg_match() calls that stops before the run' => ['pattern' => '/(?<!a{5})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'calls' => false];
        yield 'loop of preg_match() calls under limits too low' => ['pattern' => '/(?:a+a\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'calls' => null, 'options' => ['backtrackLimit' => 50]];
    }

    /**
     * A pattern that leaves no delimiter for the counting verbs cannot be
     * replayed from the start either.
     */
    #[Test]
    public function test_replay_from_the_start_needs_a_place_for_its_verbs(): void
    {
        $this->assertFalse((new SearchCostReplayer())->callsFromTheStart("_(?=a)a(?:a+\\d)?|[\x01#~%!@;,)}>[]_", '', 'a', ''));
    }

    /**
     * What preg_match_all() shows of PHP's loop, up to the two calls pinned:
     * every match ends within 64 run words of where the call that found it
     * started. A call starts where the last match ended; after an empty one,
     * the retry there finds the next match where it starts, or the loop
     * calls the engine again one character on.
     *
     * @return array{int, int}|false
     */
    private static function phpLoopCalls(string $pattern, string $prefix, string $run, string $subject): array|false
    {
        $bound = self::MAX_MATCH_WORDS * \strlen($run);
        preg_match_all(PcreInterpreter::pattern($pattern), $subject, $all, \PREG_OFFSET_CAPTURE);
        $matches = $all[0];
        $first = null;
        $offset = 0;
        $retrying = false;
        while (true) {
            $pinned = self::pinned($first, $offset, $prefix, $run);
            if (null !== $pinned) {
                return $pinned;
            }

            $next = $matches[0] ?? null;
            if ($retrying && (null === $next || $next[1] !== $offset)) {
                $unit = 1;
                if (str_ends_with($pattern, 'u') && 1 === preg_match('/\G./su', $subject, $character, 0, $offset)) {
                    $unit = \strlen($character[0]);
                }

                $offset += $unit;
                $retrying = false;

                continue;
            }

            if (null === $next) {
                return false;
            }

            array_shift($matches);
            [$text, $at] = $next;
            $end = $at + \strlen($text);
            if ($end > $offset + $bound) {
                return false;
            }

            $offset = $end;
            $retrying = '' === $text;
        }
    }

    /**
     * What preg_match() shows of a loop of its own calls, each from where
     * the last match ended, one byte on after an empty one.
     *
     * @return array{int, int}|false
     */
    private static function matchLoopCalls(string $pattern, string $prefix, string $run, string $subject): array|false
    {
        $bound = self::MAX_MATCH_WORDS * \strlen($run);
        $first = null;
        $offset = 0;
        while (true) {
            $pinned = self::pinned($first, $offset, $prefix, $run);
            if (null !== $pinned) {
                return $pinned;
            }

            if (1 !== preg_match(PcreInterpreter::pattern($pattern), $subject, $match, \PREG_OFFSET_CAPTURE, $offset)) {
                return false;
            }

            $end = $match[0][1] + \strlen($match[0][0]);
            if ($end > $offset + $bound) {
                return false;
            }

            $offset = '' === $match[0][0] ? $end + 1 : $end;
        }
    }

    /**
     * The two calls pinned once the call at the offset settles them, false
     * once the loop is past the three quarters of the run without them, and
     * null before: the first call a quarter through the run or past it, then
     * the first a quarter past that or more that starts at the same place in
     * a run word.
     *
     * @return array{int, int}|false|null
     */
    private static function pinned(?int &$first, int $offset, string $prefix, string $run): array|false|null
    {
        $quarter = self::QUARTER * \strlen($run);
        if ($offset > \strlen($prefix) + 3 * $quarter) {
            return false;
        }

        if ($offset < \strlen($prefix) + $quarter) {
            return null;
        }

        if (null === $first) {
            $first = $offset;

            return null;
        }

        return $offset - $first >= $quarter && 0 === ($offset - $first) % \strlen($run) ? [$first, $offset] : null;
    }
}
