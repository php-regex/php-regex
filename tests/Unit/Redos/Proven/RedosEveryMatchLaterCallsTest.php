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

use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ResourceLimitException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\SearchCostProver;
use PHPRegex\Redos\Backtrack\SearchCostReplayer;
use PHPRegex\Redos\Backtrack\SearchCostReplayerInterface;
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
 * Oracle: PHP 8.4, PCRE2 10.49 and 10.50, in the interpreter. The steps of
 * the loop are counted on a run, then on four times that run: a loop whose
 * calls each read the rest of the run takes twelve to fifteen times as
 * many, a linear one four; eight times is asked, of a count that is the same
 * at each run. A loop the counter does not see through, and one that is to
 * be linear, is timed on sixteen times its run: a linear one takes sixteen
 * times as long, a quadratic one 256; sixty-four times is asked.
 */
final class RedosEveryMatchLaterCallsTest extends TestCase
{
    /**
     * The run words the steps of a loop are counted on.
     */
    private const SHORT = 32;

    private const LONG = 4 * self::SHORT;

    /**
     * The seconds one reading of a short run lasts at least, where the loop
     * is to be quadratic: the reading of the long run lasts 256 times that.
     */
    private const READING = 0.0004;

    /**
     * The same where the loop is to be linear.
     */
    private const LINEAR_READING = 0.001;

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
        $this->assertLoopIsQuadratic($pattern, $pattern.' on its witness', $cost->build(self::SHORT), $cost->build(self::LONG));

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
     * its retry does, by an order of branches or a lazy repeat the model
     * does not read: it does not read that the second starts right after
     * it, and the witness stands on the replay, which follows the loop from
     * the subject's start. "^.??|\s+$" under s on "!", 2,000 then 8,000
     * spaces and "!": 21 then 338 ms through preg_replace(); "^(?:.|..)|\s+$"
     * under s, whose first call may match one character or two, 21 then 337
     * ms through preg_match_all().
     */
    #[Test]
    #[DataProvider('provideLaterCallsAfterAMatch')]
    public function test_every_match_search_cost_of_a_later_call_stands_on_the_replay_where_the_first_call_matches_before_it(string $pattern): void
    {
        $this->assertLoopIsQuadratic($pattern, $pattern, '!'.str_repeat(' ', self::SHORT).'!', '!'.str_repeat(' ', self::LONG).'!');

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
        $this->assertLoopIsQuadratic($pattern, $pattern.' on its witness', $replayed->build(self::SHORT), $replayed->build(self::LONG));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLaterCallsAfterAMatch(): iterable
    {
        yield 'a retry that matches the character' => ['pattern' => '/^.??|\s+$/s'];
        yield 'a first call whose branches match one character or two' => ['pattern' => '/^(?:.|..)|\s+$/s'];
    }

    /**
     * The first call ends on a match of a fixed length, all its ways to
     * succeed ending there: the next call starts right after it, past the
     * subject's start, and searches the run. "^.|\s+$" under s on "!",
     * 2,000 then 8,000 spaces and "!": 21 then 334 ms through
     * preg_match_all(); "^.." 21 then 332 ms on "!!" and the run; under u
     * on "é", 23 then 372 ms. preg_match() stops at the first match.
     */
    #[Test]
    #[DataProvider('provideLaterCallsAfterAFirstMatchOfFixedLength')]
    public function test_every_match_search_cost_is_reported_where_a_later_call_follows_a_first_match_of_fixed_length(string $pattern, string $first): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first match.');
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, ' ', null], [$cost->cause, $cost->run, $cost->replayed], $pattern);
        $this->assertSame($first, substr($cost->prefix, 0, \strlen($first)), $pattern.': the witness leads with the first match.');
        $this->assertFalse($analysis->isProvenSafe(), $pattern);

        // Oracle: the first call matches the head of the prefix, and the
        // loop of every match is quadratic on the witness.
        $this->assertSame(1, preg_match($engine, $cost->build(2000), $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match in its witness.');
        $this->assertSame([$first, 0], $matches[0], 'Oracle: the first call of '.$pattern.' matches something else.');
        $this->assertLoopIsQuadratic($pattern, $pattern.' on its witness', $cost->build(self::SHORT), $cost->build(self::LONG));

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([SearchCostCause::UnanchoredSearch, true], [$replayed->cause, $replayed->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, first: string}>
     */
    public static function provideLaterCallsAfterAFirstMatchOfFixedLength(): iterable
    {
        yield 'a caret before a character' => ['pattern' => '/^.|\s+$/s', 'first' => '!'];
        yield 'a subject start before a character' => ['pattern' => '/\A.|\s+$/s', 'first' => '!'];
        yield 'a caret under m before a character' => ['pattern' => '/^.|\s+$/sm', 'first' => '!'];
        yield 'a caret before two characters' => ['pattern' => '/^..|\s+$/s', 'first' => '!!'];
        yield 'a caret before a character of two bytes under u' => ['pattern' => '/^.|\s+$/su', 'first' => '!'];
        yield 'a caret before a pair or a character' => ['pattern' => '/^(?:\r\n|.)|\s+$/s', 'first' => '!'];
    }

    /**
     * The first call of "^.\s?|\s+$" under s matches the character and a
     * space: the second starts inside the run, past the place the replay
     * looks for it, and the replay refutes the witness. Quadratic all the
     * same, 21 then 335 ms through preg_replace() on "!", 2,000 then 8,000
     * spaces and "!"; "^.{2,3}|\s+$" under s, whose first call matches
     * two characters and a space, 21 then 421 ms on "!!" and the run: the
     * search of every match goes unread in both modes, and nothing is
     * proven of it.
     */
    #[Test]
    #[DataProvider('provideFirstMatchesIntoTheRun')]
    public function test_search_of_every_match_goes_unread_where_the_replay_finds_no_later_call_before_the_run(string $pattern, string $first): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, $first.'  !', $matches));
        $this->assertSame($first.' ', $matches[0], 'Oracle: the first call matches past the character.');
        $this->assertLoopIsQuadratic($pattern, $pattern, $first.str_repeat(' ', self::SHORT).'!', $first.str_repeat(' ', self::LONG).'!');

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertNull($analysis->everyMatchSearchCost);
            $this->assertFalse($analysis->isEveryMatchSearchRead());
            $this->assertFalse($analysis->isProvenSafe());
        }
    }

    /**
     * @return iterable<string, array{pattern: string, first: string}>
     */
    public static function provideFirstMatchesIntoTheRun(): iterable
    {
        yield 'an optional space after the character' => ['pattern' => '/^.\s?|\s+$/s', 'first' => '!'];
        // Two characters or three: the first call takes a space as the
        // third, and its length is not fixed.
        yield 'a bounded repeat of the character' => ['pattern' => '/^.{2,3}|\s+$/s', 'first' => '!!'];
    }

    /**
     * "\K" moves the start of the match the first call ends on: that of
     * "^.\K|\s+$" under s is empty, after the character, and PHP retries
     * there before the next call. Where the pattern holds "\K", a first
     * call that matches a word is not read: the search of every match goes
     * unread, though quadratic, 68 then 1,061 ms through preg_match_all() on
     * "!", 2,000 then 8,000 spaces and "!".
     */
    #[Test]
    public function test_search_of_every_match_goes_unread_where_the_first_call_may_report_an_empty_match_after_a_word(): void
    {
        $pattern = '/^.\K|\s+$/s';
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, '!  !', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['', 1], $matches[0], 'Oracle: the first call reports a match of the character.');
        $this->assertLoopIsQuadratic($pattern, $pattern, '!'.str_repeat(' ', self::SHORT).'!', '!'.str_repeat(' ', self::LONG).'!');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->everyMatchSearchCost);
        $this->assertContains(SearchCostProver::UNREAD, $analysis->abstractions);
        $this->assertFalse($analysis->isProvenSafe());
    }

    /**
     * A loop of preg_match() calls, as the lazy Strings::matchAll() of
     * nette/utils makes, goes one byte on after the empty match at the
     * subject's start, with no retry: its next call searches the run as
     * PHP's does.
     */
    #[Test]
    public function test_match_loop_search_cost_is_reported_where_a_later_call_searches_the_run(): void
    {
        $pattern = '/^\s*|\s+$/';
        $long = '!'.str_repeat(' ', self::LONG).'!';
        [$shortSteps] = self::loopSteps($pattern, '!'.str_repeat(' ', self::SHORT).'!', retries: false);
        [$longSteps, $matches] = self::loopSteps($pattern, $long, retries: false);
        $this->assertSame(self::matchLoop(PcreInterpreter::pattern($pattern), $long), $matches, 'Oracle: the loop counted is not the one that runs.');
        $this->assertGreaterThanOrEqual(8 * $shortSteps, $longSteps, \sprintf('Oracle: the loop of preg_match() calls is not quadratic: %d then %d steps.', $shortSteps, $longSteps));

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
        $this->assertLoopIsLinear($engine, $pattern, str_replace('*', str_repeat(' ', 2000), $subject), str_replace('*', str_repeat(' ', 32000), $subject));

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
        yield 'a caret before a character, a literal in the other branch' => ['pattern' => '/^.|x/s', 'subject' => 'x*x'];
        yield 'a caret before two characters, a literal in the other branch' => ['pattern' => '/^..|x/s', 'subject' => 'x*x'];
        // The first call matches a word character, and "\b" holds after it
        // at the run's start alone.
        yield 'a caret before a character, a word edge before the run' => ['pattern' => '/^.|\b\s+$/s', 'subject' => 'a*!'];
    }

    /**
     * After an empty match PHP calls the engine again at the same offset,
     * refusing an empty match there (PCRE2_NOTEMPTY_ATSTART |
     * PCRE2_ANCHORED). Where that retry reads the rest of the run before it
     * settles on a short match, each call of the loop pays the run:
     * "a+b|a??" ends each first attempt on an empty match once "a+b" has
     * read the rest of the run, and its retry reads it again before "a??"
     * takes one "a" (3 then 161 ms through preg_match_all() on 2,000 then
     * 16,000 "a"); the first attempt of "|a+b|a" matches empty at once, and
     * its retry reads the run before "a" matches (1.5 then 81 ms); that of
     * "a+b|(?:)|aa" settles on two characters (1.4 then 81 ms).
     * preg_match() stops at the empty match at the subject's start.
     *
     * On a short run the thousands of matches weigh as much as what each one
     * reads: eight times the run is asked for sixteen times the cost, twice
     * what a loop that reads the run once would take.
     */
    #[Test]
    #[DataProvider('provideRetriesThatReadTheRunThenMatchShort')]
    public function test_every_match_search_cost_is_reported_when_the_retry_reads_the_run_then_matches_short(string $pattern, string $run, int $short): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, str_repeat($run, $short).'!', $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertSame(['', 0], $matches[0], 'Oracle: preg_match() does not stop at an empty match where the subject starts with '.$pattern.'.');
        $this->assertLoopTakesTimes(16, $engine, $pattern, str_repeat($run, $short).'!', str_repeat($run, 8 * $short).'!');

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first empty match.');
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::ShortMatch, '', $run, null], [$cost->cause, $cost->prefix, $cost->run, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertLoopTakesTimes(16, $engine, $pattern.' on its witness', $cost->build($short), $cost->build(8 * $short));

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([SearchCostCause::ShortMatch, true], [$replayed->cause, $replayed->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, short: int}>
     */
    public static function provideRetriesThatReadTheRunThenMatchShort(): iterable
    {
        yield 'a lazy optional character after the branch that reads the run' => ['pattern' => '/a+b|a??/', 'run' => 'a', 'short' => 2000];
        yield 'an empty branch first' => ['pattern' => '/|a+b|a/', 'run' => 'a', 'short' => 2000];
        yield 'a retry that settles on two characters' => ['pattern' => '/a+b|(?:)|aa/', 'run' => 'a', 'short' => 2000];
        yield 'characters of two bytes under u' => ['pattern' => '/é+b|é??/u', 'run' => 'é', 'short' => 500];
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
        $this->assertLoopIsLinear($engine, $pattern, str_repeat($run, 1000).'!', str_repeat($run, 16000).'!');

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
     *
     * A lookahead that holds gives nothing back: the step counter does not
     * see what "(?=a+)" reads, and its loop is timed.
     */
    #[Test]
    #[DataProvider('provideLookaroundBodiesThatReadTheRun')]
    public function test_search_of_every_match_reads_the_body_of_a_lookaround_at_each_call(string $pattern, string $run, SearchCostCause $cause, bool $counted): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, str_repeat($run, 2000).'!', $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertLessThanOrEqual(\strlen($run), $matches[0][1] + \strlen($matches[0][0]), 'Oracle: preg_match() reads past the first run word with '.$pattern.'.');
        if ($counted) {
            $this->assertLoopIsQuadratic($pattern, $pattern, str_repeat($run, self::SHORT).'!', str_repeat($run, self::LONG).'!');
        } else {
            $this->assertLoopTakesTimes(64, $engine, $pattern, str_repeat($run, 2000).'!', str_repeat($run, 32000).'!');
        }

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
        if ($counted) {
            $this->assertLoopIsQuadratic($pattern, $pattern.' on its witness', $replayed->build(self::SHORT), $replayed->build(self::LONG));
        } else {
            $this->assertLoopTakesTimes(64, $engine, $pattern.' on its witness', $replayed->build(2000), $replayed->build(32000));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, cause: SearchCostCause, counted: bool}>
     */
    public static function provideLookaroundBodiesThatReadTheRun(): iterable
    {
        yield 'a negative lookahead behind \G' => ['pattern' => '/\G(?!a+b)a/', 'run' => 'a', 'cause' => SearchCostCause::ShortMatch, 'counted' => true];
        yield 'a lookahead under A' => ['pattern' => '/(?=a+)a/A', 'run' => 'a', 'cause' => SearchCostCause::ShortMatch, 'counted' => false];
        yield 'a negative lookahead the retry reads' => ['pattern' => '/|(?!a*b)/', 'run' => 'a', 'cause' => SearchCostCause::EmptyMatchRetry, 'counted' => true];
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
        $this->assertLoopIsLinear($engine, $pattern, str_repeat($run, 2000).'!', str_repeat($run, 32000).'!');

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

    /**
     * preg_match() given an offset past the subject's start searches from
     * there, after a character: "^" without m and "\A" fail at the offset,
     * "^" under m holds there after a newline alone, "\b" at the edge of a
     * word, "\G" holds. The search from the subject's start stops at an
     * empty match; the one from the offset reads the run with what is left
     * of the pattern at each of its attempts: "^\s*|\s+$" on "!", 2,000
     * then 8,000 spaces and "!", from offset 1, 21 then 332 ms; "a*\A" 20
     * then 309 ms, "b*\b" 26 then 404 ms, "\s*^" under m 21 then 341 ms.
     */
    #[Test]
    #[DataProvider('provideCallsGivenAnOffset')]
    public function test_offset_search_cost_is_reported_where_a_call_given_an_offset_searches_the_run(string $pattern, string $run): void
    {
        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyzeFromOffset($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': the search from the subject\'s start stops at its first match.');
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, $run, null], [$cost->cause, $cost->run, $cost->replayed], $pattern);
        $this->assertTrue($analysis->isEveryMatchSearchRead(), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertSame([], array_values(array_filter([$analyzer->analyze($pattern)->searchCost])), $pattern.': preg_match() from the start costs nothing.');

        // Oracle: the call given the offset past the first character of the
        // witness is quadratic in what follows.
        $offset = \strlen(mb_substr($cost->prefix, 0, 1));
        $this->assertOffsetCallIsQuadratic($pattern, $pattern.' on its witness', $cost->build(self::SHORT), $cost->build(self::LONG), $offset);

        $replayed = $analyzer->analyzeFromOffset($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([SearchCostCause::UnanchoredSearch, true], [$replayed->cause, $replayed->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideCallsGivenAnOffset(): iterable
    {
        yield 'a caret before one branch, a dollar after the other' => ['pattern' => '/^\s*|\s+$/', 'run' => ' '];
        yield 'a subject start after a loop' => ['pattern' => '/a*\A/', 'run' => 'a'];
        yield 'a word edge after a loop' => ['pattern' => '/b*\b/', 'run' => 'b'];
        yield 'a line start after a loop' => ['pattern' => '/\s*^/m', 'run' => ' '];
        // The first call from the start matches the character: a call given
        // the offset past it reads the run all the same.
        yield 'a caret before a character' => ['pattern' => '/^.|\s+$/s', 'run' => ' '];
    }

    /**
     * Where the search from an offset finds what to match, ties every
     * attempt to the offset with "\G", or fails at once where "^" fails,
     * a call given an offset costs nothing more than one from the start.
     */
    #[Test]
    #[DataProvider('provideCallsGivenAnOffsetThatCostNothing')]
    public function test_offset_search_cost_is_not_reported_where_a_call_given_an_offset_costs_nothing(string $pattern): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $seconds = self::offsetCallSeconds($engine, '!'.str_repeat(' ', 2000).'!', '!'.str_repeat(' ', 32000).'!', 1, self::LINEAR_READING);
        $this->assertLessThan(64 * max($seconds['short'], 1e-5), $seconds['long'], \sprintf('Oracle: %s from an offset is quadratic: %.3f then %.3f ms.', $pattern, 1e3 * $seconds['short'], 1e3 * $seconds['long']));

        $analysis = (new RedosAnalyzer())->analyzeFromOffset($pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideCallsGivenAnOffsetThatCostNothing(): iterable
    {
        yield 'a literal in the other branch' => ['pattern' => '/^\s*|x/'];
        yield 'a run tied to the offset' => ['pattern' => '/\G\s+$/'];
        yield 'a caret before every branch' => ['pattern' => '/^\s+$/'];
        yield 'a lookahead and no assertion on what comes before' => ['pattern' => '/x(?=\s)/'];
    }

    /**
     * A lookahead whose body reads the rest of the run, read in place, gives
     * a witness the model does not read exactly; the replay counts the
     * backtracks of the engine, and that body reads the run in one go, with
     * none: unconfirmed, the search from the offset goes unread, never
     * proven safe. "(?!\s+!)\s" from offset 1 of "!", 1,500 then 24,000
     * spaces and "!": 0.65 then 146 ms.
     */
    #[Test]
    public function test_offset_search_cost_is_unread_where_the_replay_cannot_count_a_lookahead_body(): void
    {
        $pattern = '/^\s*|(?!\s+!)\s/';
        $engine = PcreInterpreter::pattern($pattern);
        $short = '!'.str_repeat(' ', 1500).'!';
        $long = '!'.str_repeat(' ', 24000).'!';
        $this->assertSame([0, 0], [preg_match($engine, $short, $matches, 0, 1), preg_match($engine, $long, $matches, 0, 1)], 'Oracle: the call finds a match in the run.');
        $seconds = self::offsetCallSeconds($engine, $short, $long, 1, self::READING);
        $this->assertGreaterThanOrEqual(64 * $seconds['short'], $seconds['long'], \sprintf('Oracle: %s from offset 1 is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $seconds['short'], 1e3 * $seconds['long']));

        foreach ([null, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)] as $options) {
            $analysis = (new RedosAnalyzer())->analyzeFromOffset($pattern, $options);
            $this->assertNull($analysis->everyMatchSearchCost);
            $this->assertFalse($analysis->isEveryMatchSearchRead());
            $this->assertFalse($analysis->isProvenSafe());
        }
    }

    /**
     * A library exception in the replay of the call given an offset says
     * nothing of the search: it goes unread, for preg_match() and for the
     * loop of preg_match_all().
     */
    #[Test]
    public function test_offset_search_goes_unread_when_its_replay_throws_a_library_exception(): void
    {
        $pattern = '/^\s*|\s+$/';
        $ast = RegexParser::create()->parse($pattern);
        $options = new RedosOptions();
        $outcome = (new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff))->prove($ast);
        $this->assertInstanceOf(RedosSearchCost::class, (new SearchCostProver(new SearchCostReplayer()))->findFromOffset($pattern, $ast, $outcome, true), 'control: the witness is found and replayed');

        $failing = new class implements SearchCostReplayerInterface {
            public ?int $offset = null;

            public function replays(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): bool
            {
                throw new \LogicException('The replay of the search from the start is not asked.');
            }

            public bool $retried = false;

            public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                $this->retried = true;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }

            public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of short matches is not asked.');
            }

            public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of a loop of preg_match() calls is not asked.');
            }

            public function replaysLaterCall(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, ?int $offset = null): bool
            {
                $this->offset = $offset;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }

            public function callsFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, int $offset = 0): array
            {
                throw new \LogicException('The replay from the start is not asked.');
            }
        };

        $this->assertFalse((new SearchCostProver($failing))->findFromOffset($pattern, $ast, $outcome, true));
        $this->assertSame(1, $failing->offset, 'The replay was asked for the call from offset 1.');

        $loop = '/\G\B(?:a+\d)?/';
        $ast = RegexParser::create()->parse($loop);
        $outcome = (new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff))->prove($ast);
        $this->assertInstanceOf(RedosSearchCost::class, (new SearchCostProver(new SearchCostReplayer()))->findEveryMatchFromOffset($loop, $ast, $outcome, true), 'control: the witness of the loop is found and replayed');
        $this->assertFalse((new SearchCostProver($failing))->findEveryMatchFromOffset($loop, $ast, $outcome, true));
        $this->assertTrue($failing->retried, 'The replay of the retry was asked.');
    }

    /**
     * preg_match_all() given an offset past the subject's start runs its
     * loop from there: its first call starts after a character, where "\A"
     * fails and "\G" holds, and PHP retries after each empty match as from
     * the start. "\G(?!\A)(?:a+\d)?" fails at once from the start; from
     * offset 1 of "b" and a run of "a" each call reads the rest of the run
     * before its empty match, and the retry after it: 2.3 then 34 ms on
     * 2,000 then 8,000 "a", where from the start it takes 0.02 ms. The first
     * call alone may read the run at each of its attempts too, as "\s+$"
     * does in "^.|\s+$" with s.
     */
    #[Test]
    #[DataProvider('provideLoopsGivenAnOffset')]
    public function test_offset_loop_search_cost_is_reported_where_the_loop_from_an_offset_reads_the_run(string $pattern, SearchCostCause $cause, string $run, bool $exact): void
    {
        $analyzer = new RedosAnalyzer();
        $this->assertNull($analyzer->analyze($pattern)->searchCost, $pattern);

        // Read through a lookaround, the witness stands on the replay alone:
        // unread without it.
        $theoretical = $analyzer->analyzeFromOffset($pattern, null, true);
        $this->assertSame($exact, $theoretical->isEveryMatchSearchRead(), $pattern);
        $this->assertSame($exact ? [$cause, $run, null] : null, null === $theoretical->everyMatchSearchCost ? null : [$theoretical->everyMatchSearchCost->cause, $theoretical->everyMatchSearchCost->run, $theoretical->everyMatchSearchCost->replayed], $pattern);

        $cost = $analyzer->analyzeFromOffset($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low), true)->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern.' in confirmed mode');
        $this->assertSame([$cause, $run, true], [$cost->cause, $cost->run, $cost->replayed], $pattern.' in confirmed mode');

        // Oracle: the loop from the offset past the witness' first character
        // is quadratic in what follows.
        $offset = \strlen(mb_substr($cost->prefix, 0, 1));
        $this->assertLoopIsQuadratic($pattern, \sprintf('%s from offset %d', $pattern, $offset), $cost->build(self::SHORT), $cost->build(self::LONG), $offset);
    }

    /**
     * @return iterable<string, array{pattern: string, cause: SearchCostCause, run: string, exact: bool}>
     */
    public static function provideLoopsGivenAnOffset(): iterable
    {
        yield 'a retry past a word inside' => ['pattern' => '/\G\B(?:a+\d)?/', 'cause' => SearchCostCause::EmptyMatchRetry, 'run' => 'a', 'exact' => true];
        yield 'a first call that searches the run' => ['pattern' => '/^.|\s+$/s', 'cause' => SearchCostCause::UnanchoredSearch, 'run' => ' ', 'exact' => true];
        yield 'a retry past a negative subject start' => ['pattern' => '/\G(?!\A)(?:a+\d)?/', 'cause' => SearchCostCause::EmptyMatchRetry, 'run' => 'a', 'exact' => false];
        yield 'a retry past a negative lookbehind of the start' => ['pattern' => '/\G(?<!^)(?:a+\d)?/', 'cause' => SearchCostCause::EmptyMatchRetry, 'run' => 'a', 'exact' => false];
        yield 'short matches past a negative subject start' => ['pattern' => '/\G(?!\A)a(?:a+\d)?/', 'cause' => SearchCostCause::ShortMatch, 'run' => 'a', 'exact' => false];
        yield 'short matches after a run read' => ['pattern' => '/\G(?!\A)a+b|\Ga/', 'cause' => SearchCostCause::ShortMatch, 'run' => 'a', 'exact' => false];
        // The body of the lookahead reads the rest of the run at each call:
        // 1.1 then 16 ms.
        yield 'a lookahead body read at each call past a negative subject start' => ['pattern' => '/\G(?!\A)(?!a+b)a/', 'cause' => SearchCostCause::ShortMatch, 'run' => 'a', 'exact' => false];
    }

    /**
     * Where the loop from an offset ends at once, or reads what the loop
     * from the start does, a call given an offset adds nothing.
     */
    #[Test]
    #[DataProvider('provideLoopsGivenAnOffsetThatCostNothing')]
    public function test_offset_loop_search_cost_is_not_reported_where_the_loop_from_an_offset_adds_nothing(string $pattern): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertLoopIsLinear($engine, $pattern.' from an offset', 'b'.str_repeat('a', 2000), 'b'.str_repeat('a', 32000), 1);

        foreach ([null, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)] as $options) {
            $this->assertNull((new RedosAnalyzer())->analyzeFromOffset($pattern, $options, true)->everyMatchSearchCost, $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLoopsGivenAnOffsetThatCostNothing(): iterable
    {
        yield 'a lookbehind the second call fails' => ['pattern' => '/\G(?<=b)(?:a+\d)?/'];
        yield 'a literal past a negative subject start' => ['pattern' => '/\G(?!\A)x/'];
    }

    /**
     * A pattern that reads nothing before the offset runs the same loop
     * from there as from the start, on what follows the offset: the cost of
     * the loop from the start is the cost of the loop from the offset, and
     * the analysis from the offset reports it. "(?:a+\d)?" from offset 1 of
     * "!" and a run of "a" makes one call per character, and the retry
     * after the empty match of each reads the rest of the run.
     */
    #[Test]
    #[DataProvider('provideLoopsThatReadNothingBeforeTheOffset')]
    public function test_offset_loop_search_cost_is_reported_where_the_loop_reads_the_same_from_any_offset(string $pattern, SearchCostCause $cause, string $run): void
    {
        // Oracle: from offset 1, one call per run character, and the retry
        // pinned at the offset reads the rest of the run.
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)'.substr($pattern, 1));
        $calls = [];
        $steps = [];
        foreach ([256, 1024] as $length) {
            $subject = '!'.str_repeat($run, $length).'!';
            $calls[$length] = preg_match_all(PcreInterpreter::pattern($pattern), $subject, $matches, 0, 1);
            $steps[$length] = PcreAttemptSteps::steps($retry, $subject, 1);
        }
        $this->assertGreaterThan(256, $calls[256], 'Oracle: '.$pattern.' makes a call per run character.');
        $this->assertGreaterThan(1024, $calls[1024], 'Oracle: '.$pattern.' makes a call per run character.');
        $this->assertGreaterThan(3 * $steps[256], $steps[1024], 'Oracle: the retry of '.$pattern.' at the offset reads the rest of the run.');

        $analyzer = new RedosAnalyzer();
        $this->assertInstanceOf(RedosSearchCost::class, $analyzer->analyze($pattern)->everyMatchSearchCost, $pattern.': the loop from the start has the same cost.');

        $theoretical = $analyzer->analyzeFromOffset($pattern, null, true);
        $cost = $theoretical->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([$cause, $run, null], [$cost->cause, $cost->run, $cost->replayed], $pattern);
        $this->assertFalse($theoretical->isProvenSafe(), $pattern);
        // The witness leads with a character the offset is past.
        $this->assertSame(1, \strlen(mb_substr($cost->prefix, 0, 1)), $pattern);

        $replayed = $analyzer->analyzeFromOffset($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low), true)->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([$cause, true], [$replayed->cause, $replayed->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, cause: SearchCostCause, run: string}>
     */
    public static function provideLoopsThatReadNothingBeforeTheOffset(): iterable
    {
        yield 'a retry after an empty match' => ['pattern' => '/(?:a+\d)?/', 'cause' => SearchCostCause::EmptyMatchRetry, 'run' => 'a'];
        yield 'a retry tied to the call' => ['pattern' => '/\G(?:a+\d)?/', 'cause' => SearchCostCause::EmptyMatchRetry, 'run' => 'a'];
    }

    /**
     * The replay of a call given an offset searches from there alone: no
     * match before the breaker, and the attempt a quarter through the run
     * takes one more step per run word than the one half-way.
     */
    #[Test]
    #[DataProvider('provideOffsetCallReplays')]
    public function test_replay_of_a_call_given_an_offset_searches_from_there(string $pattern, int $found, bool $replays): void
    {
        $subject = '!'.str_repeat(' ', 256).'!';
        $this->assertSame($found, preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, 0, 1), 'Oracle: '.$pattern);

        $this->assertSame($replays, (new SearchCostReplayer())->replaysLaterCall($pattern, '!', ' ', '!', new ConfirmationOptions(), true, 1), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, found: int, replays: bool}>
     */
    public static function provideOffsetCallReplays(): iterable
    {
        yield 'a search that reads the run' => ['pattern' => '/^\s*|\s+$/', 'found' => 0, 'replays' => true];
        // From the subject's start the call matches the character, as the
        // loop of every match would; given the offset, it searches past it.
        yield 'a search past a match of the character' => ['pattern' => '/^.\s?|\s+$/s', 'found' => 0, 'replays' => true];
        yield 'a search that matches at the offset' => ['pattern' => '/^\s*| /', 'found' => 1, 'replays' => false];
        yield 'a search whose attempts read a bounded run' => ['pattern' => '/^\s*|\s{1,3}$/', 'found' => 0, 'replays' => false];
    }

    /**
     * preg_match() from the offset takes eight times the steps at least on
     * the long subject, four times the run words of the short one.
     */
    private function assertOffsetCallIsQuadratic(string $pattern, string $what, string $short, string $long, int $offset): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(preg_match($engine, $short, $matches, 0, $offset), preg_match($engine, $long, $matches, 0, $offset), 'Oracle: '.$what.' does not end the same way on both runs.');
        [$shortSteps] = self::loopSteps($pattern, $short, $offset, once: true);
        [$longSteps, $found] = self::loopSteps($pattern, $long, $offset, once: true);
        $this->assertSame(preg_match($engine, $long, $matches, 0, $offset), $found, 'Oracle: the call of '.$what.' counted is not the one preg_match() makes.');
        $this->assertGreaterThanOrEqual(8 * $shortSteps, $longSteps, \sprintf('Oracle: %s from offset %d is not quadratic: %d then %d steps.', $what, $offset, $shortSteps, $longSteps));
    }

    /**
     * The CPU time of preg_match() from the offset on the short subject,
     * then on the long one, read as loopSeconds() reads a loop.
     *
     * @return array{short: float, long: float}
     */
    private static function offsetCallSeconds(string $engine, string $short, string $long, int $offset, float $atLeast): array
    {
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine, $short, $offset): void {
                preg_match($engine, $short, $matches, 0, $offset);
            },
            'long' => static function () use ($engine, $long, $offset): void {
                preg_match($engine, $long, $matches, 0, $offset);
            },
        ], $atLeast);

        return ['short' => $seconds['short'], 'long' => $seconds['long']];
    }

    /**
     * The loop of preg_match_all() takes eight times the steps at least on
     * the long subject, four times the run words of the short one, where a
     * linear loop takes four times as many.
     */
    private function assertLoopIsQuadratic(string $pattern, string $what, string $short, string $long, int $offset = 0): void
    {
        [$shortSteps] = self::loopSteps($pattern, $short, $offset);
        [$longSteps, $matches] = self::loopSteps($pattern, $long, $offset);
        $this->assertSame(preg_match_all(PcreInterpreter::pattern($pattern), $long, $found, 0, $offset), $matches, 'Oracle: the loop of '.$what.' counted is not the one preg_match_all() runs.');
        $this->assertGreaterThanOrEqual(8 * $shortSteps, $longSteps, \sprintf('Oracle: the loop of every match of %s is not quadratic: %d then %d steps.', $what, $shortSteps, $longSteps));
    }

    /**
     * @param int $times how many times the time of the short run the long one takes at least: 16 asks it of a run eight times as long, 64 of one sixteen times as long
     */
    private function assertLoopTakesTimes(int $times, string $engine, string $what, string $short, string $long): void
    {
        [$shortSeconds, $longSeconds] = self::loopSeconds($engine, $short, $long, 0, self::READING);
        $this->assertGreaterThanOrEqual($times * $shortSeconds, $longSeconds, \sprintf('Oracle: the loop of every match of %s is not quadratic: %.2f then %.2f ms.', $what, 1e3 * $shortSeconds, 1e3 * $longSeconds));
    }

    /**
     * The long subject holds sixteen times the run of the short one.
     */
    private function assertLoopIsLinear(string $engine, string $what, string $short, string $long, int $offset = 0): void
    {
        [$shortSeconds, $longSeconds] = self::loopSeconds($engine, $short, $long, $offset, self::LINEAR_READING);
        $this->assertLessThan(64 * max($shortSeconds, 1e-5), $longSeconds, \sprintf('Oracle: the loop of every match of %s is quadratic: %.3f then %.3f ms.', $what, 1e3 * $shortSeconds, 1e3 * $longSeconds));
    }

    /**
     * The steps preg_match_all() takes on the subject from the offset, and
     * the matches it finds: those of each attempt its calls make, pinned to
     * where it starts, and of the retry after an empty match. Without
     * $retries, those of a loop of preg_match() calls, one byte on after an
     * empty match; with $once, those of the first call alone. "\G" holds at
     * each attempt so pinned, where in the engine it holds at the first of a
     * call: a loop it ties to its calls is counted right while they match.
     *
     * @return array{int, int}
     */
    private static function loopSteps(string $pattern, string $subject, int $offset = 0, bool $retries = true, bool $once = false): array
    {
        $attempt = PcreAttemptSteps::pinned($pattern);
        $retry = PcreAttemptSteps::pinned($pattern[0].'(*NOTEMPTY_ATSTART)'.substr($pattern, 1));
        $call = $attempt;
        $steps = 0;
        $matches = 0;
        while ($offset <= \strlen($subject)) {
            $steps += PcreAttemptSteps::steps($call, $subject, $offset);
            $found = preg_match($call, $subject, $match, \PREG_OFFSET_CAPTURE, $offset);
            $call = $attempt;
            if (1 !== $found) {
                $offset++;

                continue;
            }

            $matches++;
            if ($once) {
                break;
            }

            $offset = $match[0][1] + \strlen($match[0][0]);
            if ('' !== $match[0][0]) {
                continue;
            }

            if ($retries) {
                $call = $retry;
            } else {
                $offset++;
            }
        }

        return [$steps, $matches];
    }

    /**
     * The CPU time of preg_match_all() from the offset on the short
     * subject, then on the long one, each the least of three readings timed
     * in turn, each reading as many loops in a row as last $atLeast seconds
     * on the short subject.
     *
     * @return array{float, float}
     */
    private static function loopSeconds(string $engine, string $short, string $long, int $offset, float $atLeast): array
    {
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine, $short, $offset): void {
                preg_match_all($engine, $short, $matches, 0, $offset);
            },
            'long' => static function () use ($engine, $long, $offset): void {
                preg_match_all($engine, $long, $matches, 0, $offset);
            },
        ], $atLeast);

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
