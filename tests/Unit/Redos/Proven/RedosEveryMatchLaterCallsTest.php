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

use PHPRegex\Redos\Backtrack\SearchCostProver;
use PHPRegex\Redos\Backtrack\SearchCostReplayer;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\SearchCostCause;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The calls of the loop of every match past the first: what
 * preg_match_all(), preg_replace(), preg_split() and their kin run after
 * the match preg_match() stops at.
 *
 * Oracle: PHP 8.4, PCRE2 10.49 and 10.50, in the interpreter. The loop is
 * timed on a run, then on four times that run: a loop whose calls each read
 * the rest of the run takes sixteen times as long, a linear one four; eight
 * times is asked.
 */
final class RedosEveryMatchLaterCallsTest extends TestCase
{
    /**
     * Each call of the loop past the first starts where the last match
     * ended, past the subject's start: "^" without m and "\A" fail there,
     * "^" under m holds only after a newline, "\b" only at the edge of a
     * word. The first call ends on an empty match where such an assertion
     * holds, and the next one searches the run with what is left of the
     * pattern, each of its attempts reading the rest of the run:
     * "^\s*|\s+$" on "x" and 2,000 then 8,000 spaces and "x", 23 then
     * 383 ms through preg_match_all(); "^\s*|\s*$" 22 then 376 ms, "a*\A"
     * on "b" and a run of "a" 20 then 346 ms, "\s*^" under m 23 then 382
     * ms, "b*\b" on a run of "b" 27 then 447 ms. The JIT may avoid it.
     * preg_match() stops at the first empty match.
     */
    #[Test]
    #[DataProvider('provideCallsPastTheStart')]
    public function test_every_match_search_cost_is_reported_where_a_later_call_searches_the_run(string $pattern, string $run): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first empty match.');
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, $run, null], [$cost->cause, $cost->run, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);

        // Oracle: preg_match() stops at an empty match before the run, and
        // the loop of every match is quadratic on the witness.
        $this->assertSame(1, preg_match($engine, $cost->build(2000), $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match in its witness.');
        $this->assertSame('', $matches[0][0], 'Oracle: preg_match() does not stop at an empty match with '.$pattern.'.');
        $this->assertLessThanOrEqual(\strlen($cost->prefix), $matches[0][1], 'Oracle: preg_match() reads into the run with '.$pattern.'.');
        $this->assertLoopIsQuadratic($engine, $pattern.' on its witness', $cost->build(2000), $cost->build(8000));

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([SearchCostCause::UnanchoredSearch, true], [$replayed->cause, $replayed->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideCallsPastTheStart(): iterable
    {
        yield 'a caret before one branch, a dollar after the other' => ['pattern' => '/^\s*|\s+$/', 'run' => ' '];
        yield 'two branches that match empty' => ['pattern' => '/^\s*|\s*$/', 'run' => ' '];
        yield 'a subject start after a loop' => ['pattern' => '/a*\A/', 'run' => 'a'];
        yield 'a line start after a loop' => ['pattern' => '/\s*^/m', 'run' => ' '];
        yield 'a word edge after a loop' => ['pattern' => '/b*\b/', 'run' => 'b'];
        // The retry after the empty match at the subject's start reads the
        // newline and the run with "\s+", then fails.
        yield 'a caret before a dot loop' => ['pattern' => '/^.*|\s+$/', 'run' => ' '];
        // The retry reads the character and the run with "^.\s+!", and
        // fails on a breaker other than "!".
        yield 'a retry that fails on the breaker' => ['pattern' => '/^\s*|\s+$|^.\s+!/', 'run' => ' '];
        // The retry reads the character and the run with "^.\s*\z", and
        // fails on a breaker, not at the subject's end.
        yield 'a retry that fails before the subject\'s end' => ['pattern' => '/\s*^|^.\s*\z/m', 'run' => ' '];
    }

    /**
     * The first call matches the character the second starts after, or
     * its retry does: the model does not read that the second starts right
     * after it, and the witness stands on the replay, which follows the
     * loop from the subject's start. "^.??|\s+$" and "^.|\s+$" under s on
     * "!", 2,000 then 8,000 spaces and "!": 21 then 338 and 21 then 334 ms
     * through preg_replace().
     */
    #[Test]
    #[DataProvider('provideLaterCallsAfterAMatch')]
    public function test_every_match_search_cost_of_a_later_call_stands_on_the_replay_where_the_first_call_matches_before_it(string $pattern): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertLoopIsQuadratic($engine, $pattern, '!'.str_repeat(' ', 2000).'!', '!'.str_repeat(' ', 8000).'!');

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
        $this->assertFalse($analysis->isEveryMatchSearchRead(), $pattern);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([SearchCostCause::UnanchoredSearch, ' ', true], [$replayed->cause, $replayed->run, $replayed->replayed], $pattern.' in confirmed mode');
        $this->assertLoopIsQuadratic($engine, $pattern.' on its witness', $replayed->build(2000), $replayed->build(8000));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLaterCallsAfterAMatch(): iterable
    {
        yield 'a retry that matches the character' => ['pattern' => '/^.??|\s+$/s'];
        yield 'a first call that matches the character' => ['pattern' => '/^.|\s+$/s'];
    }

    /**
     * The first call of "^.\s?|\s+$" under s matches the character and a
     * space: the second starts inside the run, past the place the replay
     * looks for it, and the replay refutes the witness. Quadratic all the
     * same, 21 then 335 ms through preg_replace() on "!", 2,000 then 8,000
     * spaces and "!": the search of every match goes unread in both modes,
     * and nothing is proven of it.
     */
    #[Test]
    public function test_search_of_every_match_goes_unread_where_the_replay_finds_no_later_call_before_the_run(): void
    {
        $pattern = '/^.\s?|\s+$/s';
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, '!  !', $matches));
        $this->assertSame('! ', $matches[0], 'Oracle: the first call matches past the character.');
        $this->assertLoopIsQuadratic($engine, $pattern, '!'.str_repeat(' ', 2000).'!', '!'.str_repeat(' ', 8000).'!');

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertNull($analysis->everyMatchSearchCost);
            $this->assertFalse($analysis->isEveryMatchSearchRead());
            $this->assertFalse($analysis->isProvenSafe());
        }
    }

    /**
     * A loop of preg_match() calls, as the lazy Strings::matchAll() of
     * nette/utils makes, goes one byte on after the empty match at the
     * subject's start, with no retry: its next call searches the run as
     * PHP's does. 2,000 then 8,000 spaces between two "!".
     */
    #[Test]
    public function test_match_loop_search_cost_is_reported_where_a_later_call_searches_the_run(): void
    {
        $pattern = '/^\s*|\s+$/';
        $engine = PcreInterpreter::pattern($pattern);
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine): void {
                self::matchLoop($engine, '!'.str_repeat(' ', 2000).'!');
            },
            'long' => static function () use ($engine): void {
                self::matchLoop($engine, '!'.str_repeat(' ', 8000).'!');
            },
        ]);
        $this->assertGreaterThanOrEqual(8 * $seconds['short'], $seconds['long'], \sprintf('Oracle: the loop of preg_match() calls is not quadratic: %.2f then %.2f ms.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));

        $analyzer = new RedosAnalyzer();
        $cost = $analyzer->analyzeMatchLoop($pattern)->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame([SearchCostCause::UnanchoredSearch, ' ', null], [$cost->cause, $cost->run, $cost->replayed]);
        $replayed = $analyzer->analyzeMatchLoop($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed);
        $this->assertTrue($replayed->replayed);
    }

    /**
     * The replay follows the loop from the subject's start to the first
     * call at or before the run's start that finds no match before the
     * breaker, and compares the steps of its attempts a quarter and
     * half-way through the run. It does not replay a pattern holding "\K",
     * which moves where the loop goes on, and cannot count a loop the
     * limits stop.
     *
     * @param array{backtrackLimit?: int} $options
     */
    #[Test]
    #[DataProvider('provideLaterCallReplays')]
    public function test_replay_of_a_later_call_follows_the_loop_of_every_match(string $pattern, string $prefix, string $breaker, string $first, ?bool $replays, array $options = []): void
    {
        $subject = $prefix.str_repeat(' ', 256).$breaker;
        if (isset($options['backtrackLimit'])) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $subject, $options['backtrackLimit']), 'Oracle: the first call of '.$pattern.' finishes under the limit.');
        }

        // Oracle: the loop makes one match, at the subject's start; each
        // call after it finds nothing before the breaker.
        $this->assertSame(1, preg_match_all(PcreInterpreter::pattern($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern);
        $this->assertSame([$first, 0], $matches[0][0], 'Oracle: '.$pattern);

        $this->assertSame($replays, (new SearchCostReplayer())->replaysLaterCall($pattern, $prefix, ' ', $breaker, new ConfirmationOptions(...$options)), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, breaker: string, first: string, replays: bool|null, options?: array{backtrackLimit: int}}>
     */
    public static function provideLaterCallReplays(): iterable
    {
        yield 'a call after the empty match at the start' => ['pattern' => '/^\s*|\s+$/', 'prefix' => '!', 'breaker' => '!', 'first' => '', 'replays' => true];
        yield 'a call after the match of the character' => ['pattern' => '/^.|\s+$/s', 'prefix' => '!', 'breaker' => '!', 'first' => '!', 'replays' => true];
        yield 'a first call that matches into the run' => ['pattern' => '/^.\s?|\s+$/s', 'prefix' => '!', 'breaker' => '!', 'first' => '! ', 'replays' => false];
        yield 'a call whose attempts read a bounded run' => ['pattern' => '/^\s*|\s{1,3}$/', 'prefix' => '!', 'breaker' => '!', 'first' => '', 'replays' => false];
        yield 'a pattern holding \K' => ['pattern' => '/^\s*|\s+\K$/', 'prefix' => '!', 'breaker' => '!', 'first' => '', 'replays' => false];
        yield 'a loop the limits stop' => ['pattern' => '/^\s*|\s+$/', 'prefix' => '!', 'breaker' => '!', 'first' => '', 'replays' => null, 'options' => ['backtrackLimit' => 1]];
    }

    /**
     * Where the attempt pinned inside the run ends on an empty match, the
     * replay of short matches runs PHP's retry there too, and counts its
     * steps: a limit the attempt stays under and the retry exceeds leaves
     * it unable to count. The retry of "a+b|(?:)|a+c|a" reads the rest of
     * the run twice, the attempt once.
     */
    #[Test]
    public function test_replay_of_short_matches_cannot_count_a_retry_the_limits_stop(): void
    {
        $pattern = '/a+b|(?:)|a+c|a/';
        $subject = str_repeat('a', 256);
        $attempt = PcreAttemptSteps::steps(PcreAttemptSteps::pinned($pattern), $subject, 64);
        $retry = PcreAttemptSteps::steps(PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)'.substr($pattern, 1)), $subject, 64);
        $this->assertLessThan(300, $attempt, 'Oracle: the attempt a quarter through the run takes 300 steps or more.');
        $this->assertGreaterThan(300, $retry, 'Oracle: the retry a quarter through the run takes 300 steps at most.');
        $this->assertSame(['', 64], self::matchAt($pattern, $subject, 64), 'Oracle: the attempt a quarter through the run does not end on an empty match.');

        $this->assertNull((new SearchCostReplayer())->replaysShortMatches($pattern, '', 'a', '', new ConfirmationOptions(backtrackLimit: 300)));
        $this->assertTrue((new SearchCostReplayer())->replaysShortMatches($pattern, '', 'a', ''));
    }

    /**
     * Where the later calls find nothing that reads the run, or every
     * alternative is tied to the subject's start, the search of every
     * match stays proven.
     */
    #[Test]
    #[DataProvider('provideCallsPastTheStartThatCostNothing')]
    public function test_search_of_every_match_stays_proven_safe_where_later_calls_cost_nothing(string $pattern, string $subject): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertLoopIsLinear($engine, $pattern, str_replace('*', str_repeat(' ', 2000), $subject), str_replace('*', str_repeat(' ', 8000), $subject));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideCallsPastTheStartThatCostNothing(): iterable
    {
        yield 'a literal in the other branch' => ['pattern' => '/^\s*|x/', 'subject' => 'x*x'];
        yield 'a caret before every branch' => ['pattern' => '/^\s*$|^\s+x/', 'subject' => 'x*x'];
        yield 'words between word edges' => ['pattern' => '/\b\S+\b/', 'subject' => 'x*x'];
    }

    /**
     * After an empty match PHP calls the engine again at the same offset,
     * refusing an empty match there (PCRE2_NOTEMPTY_ATSTART |
     * PCRE2_ANCHORED). Where that retry reads the rest of the run before it
     * settles on a short match, each call of the loop pays the run:
     * "a+b|a??" ends each first attempt on an empty match once "a+b" has
     * read the rest of the run, and its retry reads it again before "a??"
     * takes one "a" (0.66 then 8.7 ms through preg_match_all() on 1,000 then
     * 4,000 "a"); the first attempt of "|a+b|a" matches empty at once, and
     * its retry reads the run before "a" matches (0.36 then 5.5 ms); that of
     * "a+b|(?:)|aa" settles on two characters (0.33 then 4.4 ms).
     * preg_match() stops at the empty match at the subject's start.
     */
    #[Test]
    #[DataProvider('provideRetriesThatReadTheRunThenMatchShort')]
    public function test_every_match_search_cost_is_reported_when_the_retry_reads_the_run_then_matches_short(string $pattern, string $run): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, str_repeat($run, 1000).'!', $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertSame(['', 0], $matches[0], 'Oracle: preg_match() does not stop at an empty match where the subject starts with '.$pattern.'.');
        $this->assertLoopIsQuadratic($engine, $pattern, str_repeat($run, 1000).'!', str_repeat($run, 4000).'!');

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first empty match.');
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::ShortMatch, '', $run, null], [$cost->cause, $cost->prefix, $cost->run, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertLoopIsQuadratic($engine, $pattern.' on its witness', $cost->build(1000), $cost->build(4000));

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([SearchCostCause::ShortMatch, true], [$replayed->cause, $replayed->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideRetriesThatReadTheRunThenMatchShort(): iterable
    {
        yield 'a lazy optional character after the branch that reads the run' => ['pattern' => '/a+b|a??/', 'run' => 'a'];
        yield 'an empty branch first' => ['pattern' => '/|a+b|a/', 'run' => 'a'];
        yield 'a retry that settles on two characters' => ['pattern' => '/a+b|(?:)|aa/', 'run' => 'a'];
        yield 'characters of two bytes under u' => ['pattern' => '/é+b|é??/u', 'run' => 'é'];
    }

    /**
     * A retry that matches before it reads the run, or that reads the whole
     * run, costs the loop nothing: "a??|a+b" takes one "a" before it tries
     * "a+b", and the retry of "a+b|(?=a)|a+" matches the whole run with
     * "a+", where the loop stops.
     */
    #[Test]
    #[DataProvider('provideRetriesThatCostNothing')]
    public function test_search_of_every_match_stays_proven_safe_where_the_retry_costs_nothing(string $pattern, string $run): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertLoopIsLinear($engine, $pattern, str_repeat($run, 1000).'!', str_repeat($run, 4000).'!');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideRetriesThatCostNothing(): iterable
    {
        yield 'a retry that matches before the branch that reads the run' => ['pattern' => '/a??|a+b/', 'run' => 'a'];
        yield 'a retry that reads the whole run' => ['pattern' => '/a+b|(?=a)|a+/', 'run' => 'a'];
    }

    /**
     * The body of a lookaround runs at every call that reaches it: one that
     * reads the rest of the run before a short or an empty match makes
     * each call pay the run. "\G(?!a+b)a" reads the run with "a+b" before
     * it takes one "a" (1.1 then 17 ms through preg_match_all() on 2,000
     * then 8,000 "a"), "(?=a+)a" under A the same way, and the retry of
     * "|(?!a*b)" reads it with "a*b" before it fails. The model reads the
     * body in place, a branch tried first that ends nowhere, with the
     * lookaround taken to hold after it: not the way the engine goes, so
     * the witness stands on the replay, which follows the loop from the
     * subject's start, and leaves the search of every match unread
     * without it.
     */
    #[Test]
    #[DataProvider('provideLookaroundBodiesThatReadTheRun')]
    public function test_search_of_every_match_reads_the_body_of_a_lookaround_at_each_call(string $pattern, string $run, SearchCostCause $cause): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, str_repeat($run, 2000).'!', $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertLessThanOrEqual(\strlen($run), $matches[0][1] + \strlen($matches[0][0]), 'Oracle: preg_match() reads past the first run word with '.$pattern.'.');
        $this->assertLoopIsQuadratic($engine, $pattern, str_repeat($run, 2000).'!', str_repeat($run, 8000).'!');

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first match.');
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertFalse($analysis->isEveryMatchSearchRead(), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([$cause, '', $run, true], [$replayed->cause, $replayed->prefix, $replayed->run, $replayed->replayed], $pattern.' in confirmed mode');
        $this->assertLoopIsQuadratic($engine, $pattern.' on its witness', $replayed->build(2000), $replayed->build(8000));
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, cause: SearchCostCause}>
     */
    public static function provideLookaroundBodiesThatReadTheRun(): iterable
    {
        yield 'a negative lookahead behind \G' => ['pattern' => '/\G(?!a+b)a/', 'run' => 'a', 'cause' => SearchCostCause::ShortMatch];
        yield 'a lookahead under A' => ['pattern' => '/(?=a+)a/A', 'run' => 'a', 'cause' => SearchCostCause::ShortMatch];
        yield 'a negative lookahead the retry reads' => ['pattern' => '/|(?!a*b)/', 'run' => 'a', 'cause' => SearchCostCause::EmptyMatchRetry];
    }

    /**
     * A body that reads a few characters costs the loop nothing, and the
     * search of every match stays proven: "\G(?!ab)a" and "(?<=a)a".
     */
    #[Test]
    #[DataProvider('provideLookaroundBodiesThatCostNothing')]
    public function test_search_of_every_match_stays_proven_safe_where_a_lookaround_body_reads_a_few_characters(string $pattern, string $run): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertLoopIsLinear($engine, $pattern, str_repeat($run, 2000).'!', str_repeat($run, 8000).'!');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideLookaroundBodiesThatCostNothing(): iterable
    {
        yield 'a negative lookahead of two characters behind \G' => ['pattern' => '/\G(?!ab)a/', 'run' => 'a'];
        yield 'a lookbehind of one character' => ['pattern' => '/(?<=a)a/', 'run' => 'a'];
    }

    private function assertLoopIsQuadratic(string $engine, string $what, string $short, string $long): void
    {
        [$shortSeconds, $longSeconds] = self::loopSeconds($engine, $short, $long);
        $this->assertGreaterThanOrEqual(8 * $shortSeconds, $longSeconds, \sprintf('Oracle: the loop of every match of %s is not quadratic: %.2f then %.2f ms.', $what, 1e3 * $shortSeconds, 1e3 * $longSeconds));
    }

    private function assertLoopIsLinear(string $engine, string $what, string $short, string $long): void
    {
        [$shortSeconds, $longSeconds] = self::loopSeconds($engine, $short, $long);
        $this->assertLessThan(8 * max($shortSeconds, 1e-5), $longSeconds, \sprintf('Oracle: the loop of every match of %s is quadratic: %.2f then %.2f ms.', $what, 1e3 * $shortSeconds, 1e3 * $longSeconds));
    }

    /**
     * The CPU time of preg_match_all() on the short subject, then on the
     * long one, each the least of three readings timed in turn, each
     * reading as many loops in a row as last two milliseconds on the short
     * subject.
     *
     * @return array{float, float}
     */
    private static function loopSeconds(string $engine, string $short, string $long): array
    {
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine, $short): void {
                preg_match_all($engine, $short);
            },
            'long' => static function () use ($engine, $long): void {
                preg_match_all($engine, $long);
            },
        ]);

        return [$seconds['short'], $seconds['long']];
    }

    /**
     * The lazy Strings::matchAll() loop: preg_match() again where each
     * match ended, one byte on after an empty one.
     */
    private static function matchLoop(string $pattern, string $subject): int
    {
        $offset = 0;
        $counter = 0;
        $m = [];
        while ($offset <= \strlen($subject) && 1 === preg_match($pattern, $subject, $m, \PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $m[0][1] + max(1, \strlen($m[0][0]));
            $counter++;
        }

        return $counter;
    }

    /**
     * The match of the attempt pinned at the offset, as PHP runs it.
     *
     * @return array{string, int}|null
     */
    private static function matchAt(string $pattern, string $subject, int $offset): ?array
    {
        if (1 !== preg_match(PcreInterpreter::pattern($pattern).'A', $subject, $m, \PREG_OFFSET_CAPTURE, $offset)) {
            return null;
        }

        return [$m[0][0], $m[0][1]];
    }
}
