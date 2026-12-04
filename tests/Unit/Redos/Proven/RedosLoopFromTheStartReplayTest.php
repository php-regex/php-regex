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
 * makes reach the attempts the replays pin 64 and 128 run words into the
 * run, each a call of its own, and every match before the second ends
 * within 64 run words of where its call started. The pinned attempts alone
 * may be ones the loop never makes: the first call of "(?<!a)a+|a*b|a"
 * matches the whole run, where each pinned attempt reads the rest of the run
 * before it matches one character.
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
     * @param array{backtrackLimit?: int} $options
     */
    #[Test]
    #[DataProvider('provideLoops')]
    public function test_replay_from_the_start_follows_the_loop_of_every_match(string $pattern, string $prefix, string $run, string $breaker, bool $retries, ?bool $reaches, array $options = []): void
    {
        $subject = $prefix.str_repeat($run, self::WORDS).$breaker;
        if (isset($options['backtrackLimit'])) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $subject, $options['backtrackLimit']), 'Oracle: the first call of '.$pattern.' finishes under the limit.');
        } else {
            $this->assertSame($reaches, $retries ? self::phpLoopReaches($pattern, $prefix, $run, $subject) : self::matchLoopReaches($pattern, $prefix, $run, $subject), 'Oracle: '.$pattern);
        }

        $this->assertSame($reaches, (new SearchCostReplayer())->reachesFromTheStart($pattern, $prefix, $run, $breaker, new ConfirmationOptions(...$options), $retries), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, run: string, breaker: string, retries: bool, reaches: bool|null, options?: array{backtrackLimit: int}}>
     */
    public static function provideLoops(): iterable
    {
        yield 'calls on each character' => ['pattern' => '/a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'calls every four run words' => ['pattern' => '/a{4}(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'calls every five run words' => ['pattern' => '/a{5}(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => false];
        yield 'calls on each run word of two characters' => ['pattern' => '/ab(?:(?:ab)+\d)?/', 'prefix' => '', 'run' => 'ab', 'breaker' => '', 'retries' => true, 'reaches' => true];
        // Each call after the first starts on the "d" and searches on to the
        // next "bc": the calls start on the last character of each run word,
        // never where one starts.
        yield 'calls that search past their start' => ['pattern' => '/bc(?:(?:dabc)+\d)?/', 'prefix' => '', 'run' => 'abcd', 'breaker' => '', 'retries' => true, 'reaches' => false];
        // The first call searches from the subject's start, past the prefix.
        yield 'run after a prefix' => ['pattern' => '/ab(?:(?:ab)+\d)?/', 'prefix' => 'a', 'run' => 'ab', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'first call that goes on past a lookbehind' => ['pattern' => '/(?<=a)a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'first call that matches the run behind a lookbehind' => ['pattern' => '/(?<!a)a+|a*b|a/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'reaches' => false];
        yield 'first call that matches the run before empty matches' => ['pattern' => '/(?<!a)a+|(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'reaches' => false];
        // Auto-possession, which PHP leaves on, changes the match: the first
        // call matches the run whole, where "(*NO_AUTO_POSSESS)" matches one
        // "a" at each call, from PCRE2 10.39 to 10.49.
        yield 'first call that matches the run where auto-possession changes the match' => ['pattern' => '/(?=a+(?:b)?+a)a(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'reaches' => false];
        yield 'first call that reads the run behind a lookbehind' => ['pattern' => '/(?<=a{5})a(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => true, 'reaches' => false];
        yield 'calls that match only a quarter and half-way through the run' => ['pattern' => '/(?<=^a{128}|^a{64})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => false];
        yield 'loop that stops before the run' => ['pattern' => '/(?<!a{5})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => false];
        // The bound counts from where the call starts, the subject's start
        // for the first one.
        yield 'first match that ends 64 run words in' => ['pattern' => '/(?<=a{63})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'first match that ends 65 run words in' => ['pattern' => '/(?<=a{64})a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => false];
        // The calls start every three run words, from the fifth or from the
        // third: they pass over one pinned attempt.
        yield 'calls that pass over the attempt half-way through' => ['pattern' => '/(?<=a)aaa(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => false];
        yield 'calls that pass over the attempt a quarter through' => ['pattern' => '/^aa|(?<=a)aaa(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => false];
        // Each call ends on an empty match: the retry there fails, and the
        // loop goes on one character on, two bytes under u.
        yield 'empty matches, each retried' => ['pattern' => '/(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'empty match, then one character on' => ['pattern' => '/(?:(?<=a)a(?:a+\d)?)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'empty match, then one character of two bytes on' => ['pattern' => '/(?:(?<=é)é(?:é+\d)?)?/u', 'prefix' => '', 'run' => 'é', 'breaker' => '', 'retries' => true, 'reaches' => true];
        yield 'empty matches, then one byte past ASCII on without u' => ['pattern' => '/(?:\xa9+\d)?/', 'prefix' => '', 'run' => "\xa9", 'breaker' => '', 'retries' => true, 'reaches' => true];
        // The retry after the first empty match matches the "a", and the
        // loop goes on from its end.
        yield 'empty match, then a retry that matches' => ['pattern' => '/(?<=a)a(?:a+\d)?|^(?=a)|^a/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => true];
        // Each retry matches three characters: the calls start every three
        // run words.
        yield 'retries that match three characters' => ['pattern' => '/(?:aaa)??/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => false];
        // "a+" before "a" is not made possessive: it backtracks.
        yield 'limits too low for the first call' => ['pattern' => '/(?<=a)a(?:a+a\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => true, 'reaches' => null, 'options' => ['backtrackLimit' => 50]];
        // A loop of preg_match() calls makes no retry: one byte on after
        // each empty match, it calls the engine at every offset.
        yield 'loop of preg_match() calls on empty matches' => ['pattern' => '/(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'reaches' => true];
        yield 'loop of preg_match() calls, where PHP would retry' => ['pattern' => '/(?:aaa)??/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'reaches' => true];
        yield 'loop of preg_match() calls, where PHP would retry two characters' => ['pattern' => '/(?:aa)??/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'reaches' => true];
        yield 'loop of preg_match() calls every five run words' => ['pattern' => '/a{5}(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'reaches' => false];
        yield 'loop of preg_match() calls whose first call matches the run' => ['pattern' => '/(?<!a)a+|a(?:a+\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => false, 'reaches' => false];
        yield 'loop of preg_match() calls whose first call matches the run where auto-possession changes the match' => ['pattern' => '/(?=a+(?:b)?+a)a(?:a+\d)?|a+/', 'prefix' => '', 'run' => 'a', 'breaker' => '!', 'retries' => false, 'reaches' => false];
        yield 'loop of preg_match() calls under limits too low' => ['pattern' => '/(?:a+a\d)?/', 'prefix' => '', 'run' => 'a', 'breaker' => '', 'retries' => false, 'reaches' => null, 'options' => ['backtrackLimit' => 50]];
    }

    /**
     * A pattern that leaves no delimiter for the counting verbs cannot be
     * replayed from the start either.
     */
    #[Test]
    public function test_replay_from_the_start_needs_a_place_for_its_verbs(): void
    {
        $this->assertFalse((new SearchCostReplayer())->reachesFromTheStart("_(?=a)a(?:a+\\d)?|[\x01#~%!@;,)}>[]_", '', 'a', ''));
    }

    /**
     * What preg_match_all() shows of PHP's loop up to the attempt pinned
     * half-way through the run: every match ends within 64 run words of
     * where the call that found it started, and calls start at both pinned
     * attempts. A call starts where the last match ended; after an empty
     * one, the retry there finds the next match where it starts, or the
     * loop calls the engine again one character on.
     */
    private static function phpLoopReaches(string $pattern, string $prefix, string $run, string $subject): bool
    {
        [$first, $second, $bound] = self::offsets($prefix, $run);
        preg_match_all(PcreInterpreter::pattern($pattern), $subject, $all, \PREG_OFFSET_CAPTURE);
        $calls = [0 => true];
        $offset = 0;
        $retrying = false;
        foreach ($all[0] as [$text, $at]) {
            if ($offset >= $second) {
                break;
            }

            if ($retrying && $at !== $offset) {
                $unit = 1;
                if (str_ends_with($pattern, 'u') && 1 === preg_match('/\G./su', $subject, $character, 0, $offset)) {
                    $unit = \strlen($character[0]);
                }

                $offset += $unit;
                $calls[$offset] = true;
            }

            $end = $at + \strlen($text);
            if ($end > $offset + $bound) {
                return false;
            }

            $offset = $end;
            $retrying = '' === $text;
            $calls[$offset] = true;
        }

        return isset($calls[$first], $calls[$second]);
    }

    /**
     * What preg_match() shows of a loop of its own calls, each from where
     * the last match ended, one byte on after an empty one.
     */
    private static function matchLoopReaches(string $pattern, string $prefix, string $run, string $subject): bool
    {
        [$first, $second, $bound] = self::offsets($prefix, $run);
        $calls = [];
        $offset = 0;
        while ($offset < $second) {
            $calls[$offset] = true;
            if (1 !== preg_match(PcreInterpreter::pattern($pattern), $subject, $match, \PREG_OFFSET_CAPTURE, $offset)) {
                return false;
            }

            $end = $match[0][1] + \strlen($match[0][0]);
            if ($end > $offset + $bound) {
                return false;
            }

            $offset = '' === $match[0][0] ? $end + 1 : $end;
        }

        return $offset === $second && isset($calls[$first]);
    }

    /**
     * @return array{int, int, int} the offsets of the attempts pinned a quarter and half-way through
     *                              the run, and the most bytes a match may read past where its call
     *                              started
     */
    private static function offsets(string $prefix, string $run): array
    {
        $quarter = self::QUARTER * \strlen($run);

        return [\strlen($prefix) + $quarter, \strlen($prefix) + 2 * $quarter, self::MAX_MATCH_WORDS * \strlen($run)];
    }
}
