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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An analysis says whether it read the two searches a proof of one attempt
 * leaves open: the search of preg_match(), which retries the attempt at
 * each offset, and what the functions that look for every match add to it.
 * A search it did not read is no search proven safe, and a null cost then
 * says nothing.
 *
 * Oracle: PHP 8.4.28, PCRE2 10.49, in the interpreter.
 */
final class RedosAnalysisSearchReadTest extends TestCase
{
    private const UNREAD_SEARCH = 'unanchored search not read exactly';

    private const UNREAD_EVERY_MATCH = 'search of every match not read exactly';

    /**
     * "(?! +)" reads the rest of a run of spaces at each offset before it
     * fails, and the search starts an attempt at each: 1.1 then 16 ms on
     * 2,000 then 8,000 spaces. The oracle asks for eight times as long on
     * four times the run. The model counts no success behind a lookaround
     * and finds no witness: the search goes unread.
     */
    #[Test]
    public function test_the_search_is_unread_behind_a_lookahead_that_reads_the_run(): void
    {
        $pattern = '/(?! +)[^x]/';
        $engine = PcreInterpreter::pattern($pattern);
        $short = str_repeat(' ', 2000);
        $long = str_repeat(' ', 8000);
        $this->assertSame(0, preg_match($engine, $long), 'Oracle: no attempt matches inside a run of spaces.');
        $seconds = CpuClock::leastInTurn([
            'short' => static function () use ($engine, $short): void {
                preg_match($engine, $short);
            },
            'long' => static function () use ($engine, $long): void {
                preg_match($engine, $long);
            },
        ]);
        $this->assertGreaterThanOrEqual(8 * $seconds['short'], $seconds['long'], \sprintf('Oracle: the search of %s is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $seconds['short'], 1e3 * $seconds['long']));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], 'One attempt stays proven linear.');
        $this->assertNull($analysis->searchCost);
        $this->assertContains(self::UNREAD_SEARCH, $analysis->abstractions);
        $this->assertFalse($analysis->isSearchRead());
        $this->assertNotContains(self::UNREAD_EVERY_MATCH, $analysis->abstractions);
        $this->assertTrue($analysis->isEveryMatchSearchRead(), 'What the functions that look for every match add was read.');
        $this->assertFalse($analysis->isProvenSafe());
    }

    /**
     * A search read is not a search found linear: each attempt of "a+b"
     * started inside a run of "a" reads the rest of the run, 250 steps more
     * when it starts 250 characters earlier, and fails on the "!". The
     * analysis read that search, and holds its witness.
     */
    #[Test]
    public function test_a_search_read_and_found_quadratic_is_read(): void
    {
        $pattern = '/a+b/';
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame(['', 'a', '!b'], [$cost->prefix, $cost->run, $cost->breaker]);

        $subject = $cost->build(1000);
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: the search of the witness finds nothing.');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 250) - PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt does not read the rest of the run.');

        $this->assertTrue($analysis->isSearchRead());
        $this->assertTrue($analysis->isEveryMatchSearchRead());
        $this->assertSame([], $analysis->abstractions);
        $this->assertFalse($analysis->isProvenSafe(), 'A quadratic search is no pattern proven safe.');
    }

    /**
     * Each match of "a(?:a+\d|a{1,100})?" in a run of "a" holds 101
     * characters, found once "a+" has read the rest of the run: 250 steps
     * more for an attempt started 250 characters earlier. preg_match()
     * stops at the first, and the functions that look for every match pay
     * the run again at each. The model reads "{1,100}" as "{1,}", which
     * the engine does not: that search goes unread, the one of preg_match()
     * is read.
     */
    #[Test]
    public function test_the_search_of_every_match_is_unread_past_a_bounded_repeat(): void
    {
        $pattern = '/a(?:a+\d|a{1,100})?/';
        $subject = str_repeat('a', 1000);
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame([str_repeat('a', 101), 0], $matches[0], 'Oracle: the first match is short, at the start of the run.');
        $this->assertSame(10, preg_match_all(PcreInterpreter::pattern($pattern), $subject), 'Oracle: the run holds ten matches.');
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 250) - PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt does not read the rest of the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity]);
        $this->assertFalse($analysis->hasQuadraticSearch());
        $this->assertTrue($analysis->isSearchRead());
        $this->assertContains(self::UNREAD_EVERY_MATCH, $analysis->abstractions);
        $this->assertFalse($analysis->isEveryMatchSearchRead());
        $this->assertFalse($analysis->isProvenSafe());
    }

    /**
     * Both searches read and nothing found: the pattern is proven safe.
     * The A modifier ties the one attempt to the offset given, so there
     * is no search to leave unread, whatever the pattern does behind a
     * lookahead; D changes what "$" matches, not what is retried.
     */
    #[Test]
    #[DataProvider('provideSearchesRead')]
    public function test_both_searches_are_read_where_nothing_is_left_open(string $pattern, string $subject, int $found): void
    {
        $this->assertSame($found, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: '.$pattern.' on '.json_encode($subject).'.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertTrue($analysis->isSearchRead(), $pattern);
        $this->assertTrue($analysis->isEveryMatchSearchRead(), $pattern);
        $this->assertFalse($analysis->hasQuadraticSearch(), $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, found: int}>
     */
    public static function provideSearchesRead(): iterable
    {
        yield 'a literal' => ['pattern' => '/abc/', 'subject' => 'xxabcxx', 'found' => 1];
        yield 'anchored at both ends' => ['pattern' => '/^a+$/', 'subject' => "aaa\n", 'found' => 1];
        yield 'anchored at both ends, under D' => ['pattern' => '/^a+$/D', 'subject' => "aaa\n", 'found' => 0];
        // Without A the search goes on to the "!" (1); with it the one
        // attempt fails on the first space.
        yield 'tied to its start by A, behind a lookahead' => ['pattern' => '/(?! +)[^x]/A', 'subject' => '  !', 'found' => 0];
        yield 'tied to its start by A and under D' => ['pattern' => '/(?! +)[^x]/AD', 'subject' => '  !', 'found' => 0];
        yield 'a loop tied to its start by A' => ['pattern' => '/a+b/A', 'subject' => '!ab', 'found' => 0];
    }

    /**
     * The search is looked at once one attempt is proven linear. A pattern
     * that was not analysed, an analysis that failed, an attempt proven
     * exponential, a pattern outside the model and a budget that ran out
     * leave both unread: their null costs say nothing of the search.
     */
    #[Test]
    #[DataProvider('provideAnalysesWithoutALinearAttempt')]
    public function test_neither_search_is_read_without_an_attempt_proven_linear(string $pattern, string $analyzed, bool $compiles, RedosProof $proof, RedosComplexity $complexity): void
    {
        $this->assertSame($compiles, false !== @preg_match($pattern, ''), 'Oracle: whether PCRE2 compiles '.$pattern.'.');

        $analysis = match ($analyzed) {
            'off' => (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Off)),
            'ignored' => (new RedosAnalyzer(ignoredPatterns: [$pattern]))->analyze($pattern),
            default => (new RedosAnalyzer())->analyze($pattern),
        };

        $this->assertSame([$proof, $complexity], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertFalse($analysis->isSearchRead(), $pattern);
        $this->assertFalse($analysis->isEveryMatchSearchRead(), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, analyzed: string, compiles: bool, proof: RedosProof, complexity: RedosComplexity}>
     */
    public static function provideAnalysesWithoutALinearAttempt(): iterable
    {
        yield 'the analysis is off' => ['pattern' => '/abc/', 'analyzed' => 'off', 'compiles' => true, 'proof' => RedosProof::NotAnalyzed, 'complexity' => RedosComplexity::Unknown];
        yield 'the pattern is ignored' => ['pattern' => '/abc/', 'analyzed' => 'ignored', 'compiles' => true, 'proof' => RedosProof::NotAnalyzed, 'complexity' => RedosComplexity::Unknown];
        yield 'the pattern does not parse' => ['pattern' => '/(a/', 'analyzed' => 'yes', 'compiles' => false, 'proof' => RedosProof::NotAnalyzed, 'complexity' => RedosComplexity::Unknown];
        yield 'an attempt proven exponential' => ['pattern' => '/(a+)+b/', 'analyzed' => 'yes', 'compiles' => true, 'proof' => RedosProof::Proven, 'complexity' => RedosComplexity::Exponential];
        yield 'a backreference, outside the model' => ['pattern' => '/(a+)\1/', 'analyzed' => 'yes', 'compiles' => true, 'proof' => RedosProof::Heuristic, 'complexity' => RedosComplexity::Unknown];
        yield 'a proof past its budget' => ['pattern' => '/^(?:(?:a{16}){16}){16}$/', 'analyzed' => 'yes', 'compiles' => true, 'proof' => RedosProof::BudgetExceeded, 'complexity' => RedosComplexity::Unknown];
    }

    /**
     * The runs the search is read over are charged to the budget of the
     * proof: one step short of what finding the witness of
     * "aa|bcbc|(?:a|bc)+d" takes, the model meets its limits and both
     * searches go unread; with that step, the search is read and its
     * witness held. Each attempt started inside a run of "abc" reads the
     * rest of the run: a thousand steps more when it starts 250 words
     * earlier.
     */
    #[Test]
    public function test_a_search_the_model_met_its_limits_on_is_unread(): void
    {
        $pattern = '/aa|bcbc|(?:a|bc)+d/';
        $subject = str_repeat('abc', 1000);
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: the search of the run finds nothing.');
        $this->assertGreaterThanOrEqual(1000, PcreAttemptSteps::steps($attempt, $subject, 750) - PcreAttemptSteps::steps($attempt, $subject, 1500), 'Oracle: the attempt does not read the rest of the run.');

        $short = (new RedosAnalyzer(options: new RedosOptions(maxSteps: 642)))->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$short->proof, $short->complexity], 'One attempt stays proven linear.');
        $this->assertNull($short->searchCost);
        $this->assertFalse($short->isSearchRead());
        $this->assertFalse($short->isEveryMatchSearchRead());
        $this->assertFalse($short->isProvenSafe());

        $enough = (new RedosAnalyzer(options: new RedosOptions(maxSteps: 643)))->analyze($pattern);
        $this->assertInstanceOf(RedosSearchCost::class, $enough->searchCost);
        $this->assertTrue($enough->isSearchRead());
        $this->assertTrue($enough->isEveryMatchSearchRead());
    }

    /**
     * isProvenSafe() is what the two say together, with the attempt and the
     * costs found: a proven linear attempt, both searches read, and no
     * quadratic search.
     */
    #[Test]
    #[DataProvider('providePatternsOfEveryVerdict')]
    public function test_proven_safe_is_a_linear_attempt_with_both_searches_read_and_no_cost(string $pattern, bool $provenSafe): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame($provenSafe, $analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(
            RedosProof::Proven === $analysis->proof && RedosComplexity::Linear === $analysis->complexity && !$analysis->hasQuadraticSearch() && $analysis->isSearchRead() && $analysis->isEveryMatchSearchRead(),
            $analysis->isProvenSafe(),
            $pattern,
        );
    }

    /**
     * @return iterable<string, array{pattern: string, provenSafe: bool}>
     */
    public static function providePatternsOfEveryVerdict(): iterable
    {
        yield 'proven safe' => ['pattern' => '/^[a-z0-9-]{3,}$/', 'provenSafe' => true];
        yield 'a quadratic search' => ['pattern' => '/\s+$/', 'provenSafe' => false];
        yield 'a search of every match that is quadratic' => ['pattern' => '/(?:a+\d)?/', 'provenSafe' => false];
        yield 'a search left unread' => ['pattern' => '/(?! +)[^x]/', 'provenSafe' => false];
        yield 'a search of every match left unread' => ['pattern' => '/a++(?>[^b]++\w)?/', 'provenSafe' => false];
        yield 'an exponential attempt' => ['pattern' => '/(a+)+b/', 'provenSafe' => false];
        yield 'a pattern outside the model' => ['pattern' => '/(a+)\1/', 'provenSafe' => false];
    }
}
