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
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosConfidence;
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
 * The search of the functions that look for every match.
 *
 * preg_match_all(), preg_replace(), preg_filter(), preg_replace_callback(),
 * preg_replace_callback_array() and preg_split() go on after each match;
 * after an empty one PHP tries the same offset again with
 * PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED, then moves one character on
 * (ext/pcre/php_pcre.c, since PHP 5.6.13; PHP 4.0.1 with PCRE_NOTEMPTY). A
 * pattern that matches the empty string at each position of a run, and
 * whose retry there reads to the end of the run, costs those functions a
 * number of steps quadratic in the run, where preg_match() stops at the
 * first empty match. PCRE2's JIT takes no PCRE2_ANCHORED at match time, so
 * the retry always runs in the interpreter.
 *
 * PHP 8.4.28, PCRE2 10.49, "(?:a+\d)?" on 2 000, 4 000, 8 000 and 16 000
 * "a": preg_match_all() 2.27, 8.61, 34.08 and 130.96 ms with pcre.jit=0,
 * 1.75, 6.75, 26.74 and 105.54 ms with pcre.jit=1, preg_match() 0.01 ms; the
 * retry pinned at the run's start then half-way takes 2 002 then 1 002
 * steps on 2 000 "a" (auto-possession off, PcreAttemptSteps).
 *
 * A short match that is not empty costs the loop the same way when the
 * attempt that finds it first tries a branch that reads to the end of the
 * run: each call of the loop starts where the last match ended, inside the
 * run. "a(?:a+\d)?", "a*b|a" and "a\K(?:a+\d)?" on the same runs:
 * preg_match_all() 1.08, 4.09, 15.82 and 62.77 ms, 1.15, 4.34, 17.02 and
 * 63.81 ms, 1.12, 4.28, 16.60 and 64.42 ms with pcre.jit=0, 0.72, 2.75,
 * 10.72 and 43.35 ms, 0.73, 2.77, 10.83 and 42.73 ms, 1.11, 4.19, 16.15 and
 * 64.81 ms with pcre.jit=1, preg_match() 0.01 ms.
 */
final class RedosEveryMatchSearchCostTest extends TestCase
{
    private const QUARTER = 250;

    /**
     * Each first attempt inside the run ends on an empty match, and each
     * retry, which refuses it, reads the rest of the run then fails: the
     * cost is reported for the functions that look for every match, and
     * the search of preg_match() keeps its verdict.
     */
    #[Test]
    #[DataProvider('provideEveryMatchSearches')]
    public function test_every_match_search_cost_is_reported_when_each_retry_reads_the_run(string $pattern, string $run, bool $exact, ?string $counting = null): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        foreach ([1, 2, 3, 100] as $words) {
            $subject = str_repeat($run, $words).'!';
            $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: %s finds no match in %d run words.', $pattern, $words));
            $this->assertSame('', $matches[0][0], \sprintf('Oracle: preg_match() does not stop at an empty match with %s on %d run words.', $pattern, $words));
            $this->assertLessThanOrEqual(\strlen($run), $matches[0][1], \sprintf('Oracle: preg_match() stops past the first run word with %s on %d run words.', $pattern, $words));
        }

        // Every position, or every other one where the pattern itself
        // refuses an empty match at the start of each call of the loop.
        $this->assertGreaterThanOrEqual(50, preg_match_all($interpreted, str_repeat($run, 100).'!'), 'Oracle: preg_match_all() skips most positions of 100 run words with '.$pattern.'.');

        $this->assertRetriesGrowWithTheRestOfTheRun($pattern, $run, null === $counting);
        if (null !== $counting) {
            // The replay counts the run where each character it reads stands
            // in a group of its own, which the counter sees.
            $this->assertRetriesGrowWithTheRestOfTheRun($counting, $run, true);
        }

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first empty match.');

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertSame(RedosProof::Proven, $replayed->proof, $pattern.' in confirmed mode');
        $confirmed = $replayed->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $confirmed, $pattern.' in confirmed mode');
        $this->assertTrue($confirmed->replayed, $pattern);
        $this->assertSame(SearchCostCause::EmptyMatchRetry, $confirmed->cause, $pattern.': the retry after an empty match pays the run.');

        $cost = $analysis->everyMatchSearchCost;
        if (!$exact) {
            // Without the replay, the search of every match goes unread.
            $this->assertSearchOfEveryMatchUnread($analysis, $pattern);
            $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::High)), $pattern.' above the threshold of the replay');

            return;
        }

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertTrue($analysis->hasQuadraticSearch(), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertSame(2, $cost->degree, $pattern);
        $this->assertSame(['', $run], [$cost->prefix, $cost->run], $pattern);
        $this->assertNull($cost->replayed, $pattern);
        $this->assertSame(SearchCostCause::EmptyMatchRetry, $cost->cause, $pattern.': the retry after an empty match pays the run.');
        $this->assertGreaterThanOrEqual(50, preg_match_all($interpreted, $cost->build(100)), $pattern.' skips most positions of the witness on 100 run words.');
    }

    /**
     * Each call of the loop starts inside the run, where the last match
     * ended, and its first attempt tries a branch that reads to the end of
     * the run and fails there before it settles on a short match that is
     * not empty: preg_match() pays the run once, the loop at each match.
     * The cost is reported for the functions that look for every match, as
     * a cost of short matches.
     */
    #[Test]
    #[DataProvider('provideShortMatches')]
    public function test_every_match_search_cost_is_reported_when_each_short_match_reads_the_run(string $pattern, string $run, bool $exact, ?string $counting = null): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat($run, 100).'!';
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $end = $matches[0][1] + \strlen($matches[0][0]);
        $this->assertGreaterThan(0, $end, 'Oracle: the first match of '.$pattern.' reads nothing.');
        $this->assertLessThanOrEqual(4 * \strlen($run), $end, 'Oracle: the first match of '.$pattern.' reads past four run words.');
        $this->assertGreaterThanOrEqual(25, preg_match_all($interpreted, $subject), 'Oracle: preg_match_all() skips most of the run with '.$pattern.'.');

        // The attempt that ends each match reads the rest of the run; the
        // replay counts it with each character a repeat reads in a group of
        // its own, which the counter sees.
        $this->assertAttemptsGrowWithTheRestOfTheRun($counting ?? $pattern, $run);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first short match.');

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertSame(RedosProof::Proven, $replayed->proof, $pattern.' in confirmed mode');
        $confirmed = $replayed->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $confirmed, $pattern.' in confirmed mode');
        $this->assertTrue($confirmed->replayed, $pattern);
        $this->assertSame(SearchCostCause::ShortMatch, $confirmed->cause, $pattern);

        $cost = $analysis->everyMatchSearchCost;
        if (!$exact) {
            // Without the replay, the search of every match goes unread.
            $this->assertSearchOfEveryMatchUnread($analysis, $pattern);
            $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::High)), $pattern.' above the threshold of the replay');

            return;
        }

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertTrue($analysis->hasQuadraticSearch(), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertSame(2, $cost->degree, $pattern);
        $this->assertSame(['', $run], [$cost->prefix, $cost->run], $pattern);
        $this->assertNull($cost->replayed, $pattern);
        $this->assertSame(SearchCostCause::ShortMatch, $cost->cause, $pattern);
        $witness = $cost->build(100);
        $this->assertGreaterThanOrEqual(25, preg_match_all($interpreted, $witness), $pattern.' skips most of the witness on 100 run words.');
        $this->assertSame(1, preg_match($interpreted, $witness, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match in its witness.');
        $this->assertLessThanOrEqual(4 * \strlen($run), $matches[0][1] + \strlen($matches[0][0]), $pattern.': the first match of the witness reads past four run words.');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, exact: bool, counting?: string}>
     */
    public static function provideShortMatches(): iterable
    {
        yield 'optional group after a character' => ['pattern' => '/a(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'first branch reads the run' => ['pattern' => '/a*b|a/', 'run' => 'a', 'exact' => true];
        yield '\K before an optional group' => ['pattern' => '/a\K(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'lazy loop before a literal' => ['pattern' => '/a*?b|a/', 'run' => 'a', 'exact' => true];
        yield 'optional group before a character' => ['pattern' => '/(?:a+\d)?a/', 'run' => 'a', 'exact' => true];
        yield 'two characters before the optional group' => ['pattern' => '/aa(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'class before the optional group' => ['pattern' => '/[ab](?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'dollar after the run' => ['pattern' => '/a(?:a+$)?/', 'run' => 'a', 'exact' => true];
        yield 'empty match refused everywhere' => ['pattern' => '/(*NOTEMPTY)a(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'A modifier' => ['pattern' => '/a(?:a+\d)?/A', 'run' => 'a', 'exact' => true];
        yield '\G' => ['pattern' => '/\Ga(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'optional group under u' => ['pattern' => '/é(?:é+\d)?/u', 'run' => 'é', 'exact' => true];
        yield 'run word of two characters' => ['pattern' => '/ab(?:(?:ab)+\d)?/', 'run' => 'ab', 'exact' => true];
        // Each match reads "a0" into the loop of its group, which reads the
        // rest of the run: no word of that loop alone makes the run, as only
        // "a" starts an attempt.
        yield 'run word read into the loop of the group' => ['pattern' => '/a0(?:[^x]+y)?/', 'run' => 'a0', 'exact' => true];
        yield 'run word of three characters read into the loop of the group' => ['pattern' => '/foo(?:\w+y)?/', 'run' => 'foo', 'exact' => true];
        // The step counter sees nothing inside a possessive repeat of one
        // set, though the attempt reads the run: 1.17, 4.37, 17.12 and
        // 64.65 ms through preg_match_all() on 2 000 to 16 000 "a" with
        // pcre.jit=0.
        yield 'possessive run' => ['pattern' => '/a(?:a*+\d)?/', 'run' => 'a', 'exact' => true, 'counting' => '/a(?:(?:a)*+\d)?/'];
        yield 'lookahead after the run' => ['pattern' => '/a(?:[a-z]+(?=\d))?/', 'run' => 'a', 'exact' => false];
        // The second branch comes after the match of the first one: the
        // attempt never tries it, though it would match sixty-five "a".
        yield 'longer branch after the one that matches' => ['pattern' => '/a(?:a+\d)?|a{65}/', 'run' => 'a', 'exact' => true];
        // A bounded repeat read as unbounded may take a round the engine
        // does not: the match is read exactly only when no path met before
        // it went back into one.
        yield 'bounded repeat entered after the match' => ['pattern' => '/a(?:a+\d|aa{1,20}x)?/', 'run' => 'a', 'exact' => true];
        yield 'bounded repeat entered before the match' => ['pattern' => '/a(?:a+\d|a{1,20}x)?/', 'run' => 'a', 'exact' => false];
        // The model keeps an atomic body with every way through it: 1.14,
        // 4.32, 25.13 and 106.70 ms, 1.20, 4.38, 16.60 and 85.22 ms with
        // pcre.jit=0.
        yield 'atomic optional group' => ['pattern' => '/a(?>a+\d)?/', 'run' => 'a', 'exact' => false];
        yield 'possessive optional group' => ['pattern' => '/a(?:a+\d)?+/', 'run' => 'a', 'exact' => false];
    }

    /**
     * The match each attempt settles on may read several run words, up to
     * 64: the attempt reads the rest of the run first all the same, and the
     * loop starts a call every so many run words. The match is the last
     * success the attempt meets in the order PCRE2 tries its paths, as the
     * twenty-one characters of "a(?:a+\d|a{20})?", whose "a{20}" is tried
     * after "a+\d" and before the group is left out. A bounded repeat past
     * the cutoff ends the match at its bound, as written out: the
     * twenty-one characters of "a(?:a+\d|a{1,20})?" too.
     *
     * PHP 8.4.28, PCRE2 10.49, pcre.jit=0, preg_match_all() on 2,000, 4,000,
     * 8,000 and 16,000 "a": "a{5}(?:a+\d)?" 0.22, 0.82, 3.17 and 12.40 ms,
     * "a(?:a+\d|a{20})?" 0.05, 0.20, 0.76 and 2.98 ms, "a(?:a+\d|a{1,20})?"
     * 0.06, 0.21, 0.80 and 3.13 ms, "a(?>a+\d|a{1,20})?" 0.06, 0.21, 0.80
     * and 3.11 ms.
     */
    #[Test]
    #[DataProvider('provideShortMatchesOfSeveralRunWords')]
    public function test_every_match_search_cost_is_reported_when_each_match_of_several_run_words_reads_the_run(string $pattern, string $run, int $words, bool $exact = true): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertSame([0, $words * \strlen($run)], [$matches[0][1], \strlen($matches[0][0])], 'Oracle: the first match of '.$pattern.'.');
        $this->assertGreaterThanOrEqual(intdiv(4 * self::QUARTER, $words), preg_match_all($interpreted, $subject), 'Oracle: preg_match_all() skips most of the run with '.$pattern.'.');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, $run);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first short match.');

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertSame([RedosProof::Proven, RedosConfidence::High], [$replayed->proof, $replayed->confidence], $pattern.' in confirmed mode');
        $this->assertNotContains(SearchCostProver::UNREAD, $replayed->abstractions, $pattern.' in confirmed mode');
        $confirmed = $replayed->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $confirmed, $pattern.' in confirmed mode');
        $this->assertSame(SearchCostCause::ShortMatch, $confirmed->cause, $pattern);
        $this->assertSame(['', $run, true], [$confirmed->prefix, $confirmed->run, $confirmed->replayed], $pattern);

        $cost = $analysis->everyMatchSearchCost;
        if (!$exact) {
            // Without the replay, the search of every match goes unread.
            $this->assertSearchOfEveryMatchUnread($analysis, $pattern);
            $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::High)), $pattern.' above the threshold of the replay');

            return;
        }

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame(SearchCostCause::ShortMatch, $cost->cause, $pattern);
        $this->assertSame(['', $run, null], [$cost->prefix, $cost->run, $cost->replayed], $pattern);
        $this->assertGreaterThanOrEqual(intdiv(4 * self::QUARTER, $words), preg_match_all($interpreted, $cost->build(4 * self::QUARTER)), $pattern.' skips most of its witness.');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, words: int, exact?: bool}>
     */
    public static function provideShortMatchesOfSeveralRunWords(): iterable
    {
        yield 'five characters before the optional group' => ['pattern' => '/a{5}(?:a+\d)?/', 'run' => 'a', 'words' => 5];
        yield 'a branch of twenty characters tried after the run' => ['pattern' => '/a(?:a+\d|a{20})?/', 'run' => 'a', 'words' => 21];
        yield 'a branch of two characters tried after the run' => ['pattern' => '/a(?:a+\d|aa)?/', 'run' => 'a', 'words' => 3];
        yield 'five run words of two characters' => ['pattern' => '/(?:ab){5}(?:(?:ab)+\d)?/', 'run' => 'ab', 'words' => 5];
        yield 'sixty-four characters, the most' => ['pattern' => '/a{64}(?:a+\d)?/', 'run' => 'a', 'words' => 64];
        yield 'a bounded repeat past the cutoff tried after the run' => ['pattern' => '/a(?:a+\d|a{1,20})?/', 'run' => 'a', 'words' => 21];
        yield 'a bounded repeat past the cutoff that ends a match of sixty-four characters' => ['pattern' => '/a(?:a+\d|a{1,63})?/', 'run' => 'a', 'words' => 64];
        // A repeat past 64 stays read as unbounded, and no path of the
        // witness goes through it.
        yield 'a bounded repeat past 64 in another branch' => ['pattern' => '/a(?:a+\d|a{1,20})?|b{1,65}/', 'run' => 'a', 'words' => 21];
        // The model keeps an atomic body with every way through it, and no
        // lookaround's condition: the witness stands on its replay, which
        // follows the loop from the subject's start and pins two of its
        // calls, every 32 run words or every 21.
        yield 'a bounded repeat past the cutoff in an atomic group' => ['pattern' => '/a(?>a+\d|a{1,31})?/', 'run' => 'a', 'words' => 32, 'exact' => false];
        yield 'a bounded repeat past the cutoff in an atomic group, its calls apart from the offsets a quarter and half-way through' => ['pattern' => '/a(?>a+\d|a{1,20})?/', 'run' => 'a', 'words' => 21, 'exact' => false];
        yield 'a lookahead in another branch' => ['pattern' => '/a(?:a+\d|a{1,31})?|(?=b)c/', 'run' => 'a', 'words' => 32, 'exact' => false];
    }

    /**
     * The sixty-five characters each match of "a{65}(?:a+\d)?" reads before
     * the loop of its group make one run word, and each match reads one:
     * 0.17 then 2.59 ms through preg_match_all() on 100 then 400 of them, in
     * the interpreter (PHP 8.4.28, PCRE2 10.49). The replay counts the
     * attempt pinned a quarter through 256 such words some 12,500 groups
     * deep, past the default recursion limit of 10,000: replayed under a
     * deeper one, it confirms the witness, and under the default one it
     * neither confirms nor refutes it.
     */
    #[Test]
    public function test_every_match_search_cost_run_is_the_word_each_match_reads_into_the_loop(): void
    {
        $pattern = '/a{65}(?:a+\d)?/';
        $run = str_repeat('a', 65);
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat($run, 100).'!';
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertSame([$run, 0], $matches[0], 'Oracle: the first match of '.$pattern.'.');
        $this->assertSame(100, preg_match_all($interpreted, $subject), 'Oracle: preg_match_all() skips some of the run with '.$pattern.'.');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, $run);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear, null], [$analysis->proof, $analysis->complexity, $analysis->searchCost], $pattern);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::ShortMatch, '', $run, null], [$cost->cause, $cost->prefix, $cost->run, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertSame(100, preg_match_all($interpreted, $cost->build(100)), $pattern.' skips some of its witness.');

        $deeper = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low, new ConfirmationOptions(recursionLimit: 100_000)))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $deeper, $pattern.' replayed under a deeper recursion limit');
        $this->assertSame([$run, true], [$deeper->run, $deeper->replayed], $pattern.' replayed under a deeper recursion limit');
        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertSame([$run, null], [$replayed->run, $replayed->replayed], $pattern.' in confirmed mode');
    }

    /**
     * Past 64, a bounded repeat stays read as unbounded, and the model does
     * not see the engine end the match at its bound. Up to 64 its copies
     * are written out, and the loop is read whatever its matches read: the
     * replay, on 256 run words, would not see where a match of sixty-five
     * ends, and refutes the witness without a say on it. Each attempt reads
     * the rest of the run with "a+\d" before it settles on its match: the
     * search of every match is reported, or goes unread, replayed or not.
     * PHP 8.4.28, PCRE2 10.49, pcre.jit=0, preg_match_all() on 8,000,
     * 16,000 then 32,000 "a" and "!": 0.29, 1.09 then 3.97 ms for
     * "a(?:a+\d|a{1,64})?", 0.17, 0.64 then 2.50 ms for
     * "a(?:a+\d|a{1,100})?".
     */
    #[Test]
    #[DataProvider('provideMatchesOfMoreThan64RunWords')]
    public function test_search_of_every_match_is_never_proven_when_each_match_reads_more_than_64_run_words(string $pattern, int $length, bool $read): void
    {
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 4 * self::QUARTER).'!', $matches));
        $this->assertSame($length, \strlen($matches[0]), 'Oracle: the first match of '.$pattern.'.');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, 'a');

        $analyzer = new RedosAnalyzer();
        $theoretical = $analyzer->analyze($pattern);
        $confirmed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        if (!$read) {
            $this->assertSearchOfEveryMatchUnread($theoretical, $pattern);
            $this->assertSearchOfEveryMatchUnread($confirmed, $pattern.' in confirmed mode');

            return;
        }

        foreach ([[$theoretical, null], [$confirmed, false]] as [$analysis, $replayed]) {
            $cost = $analysis->everyMatchSearchCost;
            $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertSame([SearchCostCause::ShortMatch, '', 'a', $replayed], [$cost->cause, $cost->prefix, $cost->run, $cost->replayed], $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertFalse($analysis->isProvenSafe(), $pattern.' in '.$analysis->mode->value.' mode');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, read: bool}>
     */
    public static function provideMatchesOfMoreThan64RunWords(): iterable
    {
        yield 'a bounded repeat written out that ends a match of sixty-five characters' => ['pattern' => '/a(?:a+\d|a{1,64})?/', 'length' => 65, 'read' => true];
        yield 'a bounded repeat past 64 that ends a match of 101 characters' => ['pattern' => '/a(?:a+\d|a{1,100})?/', 'length' => 101, 'read' => false];
    }

    /**
     * A repeat above 64 leaves the search of every match unread only where
     * an attempt on a run word goes round it, as one that reads the rest
     * of the run before it settles on a match at the bound. Where the
     * repeat bounds each attempt, no path reads a run past a match another
     * ends, the model tries no run word, and the search stays proven. On
     * 1,000 run words and a tail that holds the characters each pattern
     * requires, so that the engine runs every attempt, one pinned 750 then
     * 500 run words before the end takes as many steps, at least its bound
     * where it backtracks through it; "\d{1,100}" ends each of its 10
     * matches at the bound, which costs no step. PHP 8.4.28, PCRE2 10.49,
     * pcre.jit=0, preg_match_all() on 8,000, 16,000 then 32,000 run words
     * and the tail: 7.98, 16.40 then 32.73 ms for "\w{1,100}x", 0.58, 1.16
     * then 2.33 ms for the address.
     */
    #[Test]
    #[DataProvider('provideRepeatsAbove64ThatBoundEachAttempt')]
    public function test_search_of_every_match_stays_proven_where_a_repeat_above_64_bounds_each_attempt(string $pattern, string $run, string $tail, int $matches, int $least): void
    {
        $subject = str_repeat($run, 4 * self::QUARTER).$tail;
        $this->assertSame($matches, preg_match_all(PcreInterpreter::pattern($pattern), $subject), 'Oracle: the matches of '.$pattern.'.');
        $pinned = PcreAttemptSteps::pinned($pattern);
        $far = PcreAttemptSteps::steps($pinned, $subject, self::QUARTER * \strlen($run));
        $near = PcreAttemptSteps::steps($pinned, $subject, 2 * self::QUARTER * \strlen($run));
        $this->assertSame($far, $near, 'Oracle: the attempts of '.$pattern.' take as many steps wherever they start.');
        $this->assertGreaterThanOrEqual($least, $far, 'Oracle: the steps of an attempt of '.$pattern.'.');

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertNull($analysis->everyMatchSearchCost, $pattern);
            $this->assertNotContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
            $this->assertTrue($analysis->isProvenSafe(), $pattern.' keeps its proof.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, tail: string, matches: int, least: int}>
     */
    public static function provideRepeatsAbove64ThatBoundEachAttempt(): iterable
    {
        yield 'matches that end at the bound' => ['pattern' => '/\d{1,100}/', 'run' => '0', 'tail' => '!', 'matches' => 10, 'least' => 1];
        yield 'attempts that fail past the bound' => ['pattern' => '/\w{1,100}x/', 'run' => 'a', 'tail' => 'x', 'matches' => 1, 'least' => 100];
        yield 'an address of bounded parts' => ['pattern' => '/[a-z0-9._%+-]{1,100}@[a-z0-9.-]{1,100}\.[a-z]{2,10}/', 'run' => 'a', 'tail' => '@a.aa', 'matches' => 1, 'least' => 100];
    }

    /**
     * An atomic body the model does not read as a run is kept with every
     * way through it, where the engine keeps the first: a path through it
     * may not be one the engine takes, and what the model reads past it
     * proves nothing. "(?>[^b]++\w)?" reads the rest of a run of "ac" and
     * fails at its end, with no character left for "\w": each match is one
     * "a", found once the rest of the run is read. PHP 8.4.28, PCRE2 10.49,
     * pcre.jit=0, preg_match_all() on 2,000 then 8,000 "ac": 2.1 then 32 ms
     * for both patterns. The engine's step counter sees nothing inside an
     * atomic group or a possessive repeat: the oracle is the time, some 220
     * times as long on sixteen times the run, of which 64 are asked. The
     * witness found there is not read exactly: the search of every match
     * goes unread in theoretical mode, and confirmed mode, whose replay
     * reads each character of the body in a group of its own, reports it.
     */
    #[Test]
    #[DataProvider('provideShortMatchesPastAnAtomicBodyKeptWhole')]
    public function test_search_of_every_match_goes_unread_past_an_atomic_body_kept_whole(string $pattern, string $run): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $short = str_repeat($run, 4 * self::QUARTER);
        $long = str_repeat($run, 64 * self::QUARTER);
        $this->assertSame(4 * self::QUARTER, preg_match_all($engine, $short, $matches), 'Oracle: one match of '.$pattern.' at each run word.');
        $this->assertSame(['a'], array_values(array_unique($matches[0])), 'Oracle: each match of '.$pattern.' is one character.');
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine, $short): void {
                preg_match_all($engine, $short);
            },
            'long' => static function () use ($engine, $long): void {
                preg_match_all($engine, $long);
            },
        ], 0.0004);
        $this->assertGreaterThanOrEqual(64 * $seconds['short'], $seconds['long'], \sprintf('Oracle: the search of every match of %s is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $seconds['short'], 1e3 * $seconds['long']));

        $analyzer = new RedosAnalyzer();
        $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern), $pattern);
        $confirmed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertFalse($confirmed->isProvenSafe(), $pattern.' in confirmed mode');
        $this->assertSame([SearchCostCause::ShortMatch, true], [$confirmed->everyMatchSearchCost?->cause, $confirmed->everyMatchSearchCost?->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideShortMatchesPastAnAtomicBodyKeptWhole(): iterable
    {
        yield 'an optional atomic body' => ['pattern' => '/a++(?>[^b]++\w)?/', 'run' => 'ac'];
        yield 'a repeated atomic body' => ['pattern' => '/(?:a)++(?>[^b]++(?:\w))*/m', 'run' => 'ac'];
    }

    /**
     * An atomic body read as its run, one that no call enters, and one the
     * only call of the loop matches through cost the search of every match
     * nothing, and it stays proven: "(?>b+)" is the run "b++", which ends
     * each match before the next "a"; behind "^" no call after the first
     * finds a match, and "a(?>[^b]+)?" reads the whole run as its one
     * match. PHP 8.4.28, PCRE2 10.49, pcre.jit=0, preg_match_all() on 2,000
     * then 8,000 "ab": 0.12 then 0.47 ms; on as many "ac", 0.002 then
     * 0.008 ms for each of the two others.
     */
    #[Test]
    #[DataProvider('provideAtomicBodiesThatCostTheSearchNothing')]
    public function test_search_of_every_match_stays_proven_where_no_short_match_goes_through_an_atomic_body_kept_whole(string $pattern, string $run, int $matches, string $first): void
    {
        $this->assertSame($matches, preg_match_all(PcreInterpreter::pattern($pattern), str_repeat($run, 4 * self::QUARTER), $found), 'Oracle: the matches of '.$pattern.'.');
        $this->assertSame($first, $found[0][0], 'Oracle: the first match of '.$pattern.'.');

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertNull($analysis->everyMatchSearchCost, $pattern);
            $this->assertNotContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
            $this->assertTrue($analysis->isProvenSafe(), $pattern.' keeps its proof.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, matches: int, first: string}>
     */
    public static function provideAtomicBodiesThatCostTheSearchNothing(): iterable
    {
        yield 'an atomic body read as its run' => ['pattern' => '/a++(?>b+)?/', 'run' => 'ab', 'matches' => 4 * self::QUARTER, 'first' => 'ab'];
        yield 'an atomic body behind the start of the subject' => ['pattern' => '/^a++(?>[^b]++\w)?/', 'run' => 'ac', 'matches' => 1, 'first' => 'a'];
        yield 'an atomic run that reads the whole subject' => ['pattern' => '/a(?>[^b]+)?/', 'run' => 'ac', 'matches' => 1, 'first' => str_repeat('ac', 4 * self::QUARTER)];
    }

    /**
     * The search of every match is charged to the budget the proof of one
     * attempt shares with the search of preg_match(): one step short of
     * what finding the witness of "a(?:a+\d)?" takes, the model meets its
     * limits, and the search of every match goes unread rather than
     * proven.
     */
    #[Test]
    public function test_search_of_every_match_goes_unread_when_its_proof_runs_out_of_budget(): void
    {
        $pattern = '/a(?:a+\d)?/';
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, 'a');

        $below = (new RedosAnalyzer(options: new RedosOptions(maxSteps: 178)))->analyze($pattern);
        $this->assertNull($below->searchCost, $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD_SEARCH, $below->abstractions, $pattern.': the search of preg_match() is read.');
        $this->assertSearchOfEveryMatchUnread($below, $pattern.' one step short of the budget');

        $at = (new RedosAnalyzer(options: new RedosOptions(maxSteps: 179)))->analyze($pattern);
        $this->assertInstanceOf(RedosSearchCost::class, $at->everyMatchSearchCost, $pattern);
    }

    /**
     * The run words tried stop at forty-eight: past them, a witness may lie
     * where no word tried reaches, and is read over what the calls of the
     * loop leave alive. Read for every match, "b{1,64}" is written out, and
     * the cycles through its sixty-four steps give their forty-eight words
     * before the loop of "d[^y]*z" gives its own; each match "a" reads the
     * rest of a run of "ad" in that loop: 40 then 650 ms through
     * preg_match_all() on 2,000 then 8,000 "ad" in the interpreter (PHP
     * 8.4.28, PCRE2 10.49).
     */
    #[Test]
    public function test_every_match_search_cost_is_reported_past_the_run_words_tried(): void
    {
        $pattern = '/a(?:b{1,64}c)*(?:d[^y]*z)?/';
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat('ad', 100).'!';
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertSame(['a', 0], $matches[0], 'Oracle: the first match of '.$pattern.'.');
        $this->assertSame(100, preg_match_all($interpreted, $subject), 'Oracle: preg_match_all() skips some of the run with '.$pattern.'.');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, 'ad');

        $analyzer = new RedosAnalyzer();
        foreach ([[$analyzer->analyze($pattern), null], [$analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)), true]] as [$analysis, $replayed]) {
            $cost = $analysis->everyMatchSearchCost;
            $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertSame([SearchCostCause::ShortMatch, '', 'da', $replayed], [$cost->cause, $cost->prefix, $cost->run, $cost->replayed], $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertFalse($analysis->isProvenSafe(), $pattern.' in '.$analysis->mode->value.' mode');
        }
    }

    /**
     * A path the attempt tries before its match may go round a bounded
     * repeat past 64, which stays read as unbounded: the model may take a
     * round the engine does not, and the replay vouches for nothing counted
     * past its reach. The cost is left unreported, though the attempts grow
     * on the engine, "a+\d" reading the rest of the run, and the search of
     * every match goes unread, replayed or not.
     */
    #[Test]
    public function test_every_match_search_cost_is_not_reported_when_a_path_before_the_match_counts_past_64(): void
    {
        $pattern = '/a(?:a+\d|a{1,100}x|a{1,20})?/';
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 4 * self::QUARTER).'!', $matches));
        $this->assertSame(21, \strlen($matches[0]), 'Oracle: the first match of '.$pattern.'.');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, 'a');

        $analyzer = new RedosAnalyzer();
        $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern), $pattern);
        $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)), $pattern.' in confirmed mode');
    }

    /**
     * Behind a lookaround the model counts no success: it does not keep the
     * lookaround's condition. The short matches are then read with each
     * lookaround taken to hold, and the witness stands on its replay alone,
     * which follows PHP's own loop from the subject's start up to the
     * attempts it pins: "(?<=a)a(?:a+\d)?" fails where the subject starts,
     * and its first call goes on to the next character. Without the
     * replay, in theoretical mode or above its threshold, the search of
     * every match goes unread: one attempt stays proven linear, and the
     * pattern is no longer proven safe. The loop of a lazy nette Strings::matchAll() is not replayed
     * so: its short matches behind a lookaround are not read.
     *
     * PHP 8.4.28, PCRE2 10.49, pcre.jit=0, preg_match_all() on 2,000, 4,000,
     * 8,000 and 16,000 "a": "(?<=a)a(?:a+\d)?" 1.16, 4.21, 16.56 and
     * 65.34 ms, "(?<!b)a(?:a+\d)?" 1.18, 4.36, 16.83 and 66.09 ms,
     * "(?=a)a(?:a+\d)?" 1.15, 4.29, 16.55 and 65.26 ms,
     * "(?=a)a(?:a+\d|a{1,31})?" 0.04, 0.15, 0.53 and 2.05 ms,
     * "(?<=a)aaa(?:a+\d)?" 0.39, 1.45, 5.54 and 21.67 ms.
     */
    #[Test]
    #[DataProvider('provideShortMatchesBehindALookaround')]
    public function test_every_match_search_cost_is_replayed_from_the_start_behind_a_lookaround(string $pattern, string $run, int $words): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertLessThanOrEqual(($words + 1) * \strlen($run), $matches[0][1] + \strlen($matches[0][0]), 'Oracle: the first match of '.$pattern.' ends past the run word after its own.');
        $this->assertGreaterThanOrEqual(intdiv(4 * self::QUARTER, $words) - 1, preg_match_all($interpreted, $subject), 'Oracle: preg_match_all() skips most of the run with '.$pattern.'.');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, $run);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern.': preg_match() stops at the first short match.');
        // Without the replay, the search of every match goes unread.
        $this->assertSearchOfEveryMatchUnread($analysis, $pattern);
        $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::High)), $pattern.' above the threshold of the replay');

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertSame([RedosProof::Proven, RedosConfidence::High], [$replayed->proof, $replayed->confidence], $pattern.' in confirmed mode');
        $this->assertNull($replayed->searchCost, $pattern.': preg_match() stops at the first short match, replayed or not.');
        $confirmed = $replayed->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $confirmed, $pattern.' in confirmed mode');
        $this->assertSame(SearchCostCause::ShortMatch, $confirmed->cause, $pattern);
        $this->assertSame(['', $run, true], [$confirmed->prefix, $confirmed->run, $confirmed->replayed], $pattern);
        $this->assertGreaterThanOrEqual(intdiv(4 * self::QUARTER, $words) - 1, preg_match_all($interpreted, $confirmed->build(4 * self::QUARTER)), $pattern.' skips most of its witness.');

        $this->assertNull($analyzer->analyzeMatchLoop($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost, $pattern.' through the loop of preg_match() calls');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, words: int}>
     */
    public static function provideShortMatchesBehindALookaround(): iterable
    {
        yield 'lookbehind before the first character' => ['pattern' => '/(?<=a)a(?:a+\d)?/', 'run' => 'a', 'words' => 1];
        yield 'negative lookbehind before the first character' => ['pattern' => '/(?<!b)a(?:a+\d)?/', 'run' => 'a', 'words' => 1];
        yield 'lookahead before the first character' => ['pattern' => '/(?=a)a(?:a+\d)?/', 'run' => 'a', 'words' => 1];
        yield 'lookahead after the first character' => ['pattern' => '/a(?=a)(?:a+\d)?/', 'run' => 'a', 'words' => 1];
        yield 'bounded repeat past the cutoff behind a lookahead' => ['pattern' => '/(?=a)a(?:a+\d|a{1,31})?/', 'run' => 'a', 'words' => 32];
        // The calls start every three run words from the second: the replay
        // pins two of them, 64 and 130 run words in.
        yield 'lookbehind before three characters' => ['pattern' => '/(?<=a)aaa(?:a+\d)?/', 'run' => 'a', 'words' => 3];
    }

    /**
     * The first call starts the subject, where its first attempt may fail
     * though every later one matches: "\B" holds between two letters, not
     * before the first one. The search of that call goes on at the next
     * character, and the loop is the one of short matches from there:
     * 1.09, 4.01, 15.82 and 61.77 ms through preg_match_all() with
     * "\Ba(?:a+\d)?" on 2,000 to 16,000 "a" with pcre.jit=0. The run word
     * is one whose calls start where it starts, as the attempts the replay
     * pins do: "ba", not "ab", for the matches that start with a "b".
     */
    #[Test]
    #[DataProvider('provideFirstCallsThatGoOn')]
    public function test_every_match_search_cost_is_reported_when_the_first_attempt_of_the_first_call_fails(string $pattern, string $run): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $this->assertSame(0, preg_match(PcreAttemptSteps::pinned($pattern), $subject), 'Oracle: the attempt at the start of the subject matches.');
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertSame([$run, \strlen($run)], $matches[0], 'Oracle: the first match of '.$pattern.'.');
        $this->assertSame(4 * self::QUARTER - 1, preg_match_all($interpreted, $subject), 'Oracle: preg_match_all() skips a part of the run.');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, $run);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame(SearchCostCause::ShortMatch, $cost->cause, $pattern);
        $this->assertSame(['', $run, null], [$cost->prefix, $cost->run, $cost->replayed], $pattern);
        $this->assertSame(4 * self::QUARTER - 1, preg_match_all($interpreted, $cost->build(4 * self::QUARTER)), $pattern.' skips a part of its witness.');

        $confirmed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertSame([$run, true], [$confirmed?->run, $confirmed?->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideFirstCallsThatGoOn(): iterable
    {
        yield 'run word of one character' => ['pattern' => '/\Ba(?:a+\d)?/', 'run' => 'a'];
        yield 'run word of two characters' => ['pattern' => '/\Bba(?:(?:ba)+\d)?/', 'run' => 'ba'];
        // The loop reads "ab": on a run of it every call would start on the
        // "b", where no run word starts.
        yield 'run word that starts where the calls start' => ['pattern' => '/\Bb(?:(?:ab)+\d)?a/', 'run' => 'ba'];
    }

    /**
     * Where the first attempt of the first call fails, the call goes on at
     * the next character only as a search does: the A modifier and "\G"
     * tie it to its start, and the loop ends at once.
     *
     * Behind a lookbehind the model does not keep, the short matches read
     * with it taken to hold stand on the replay, which refutes them: the
     * search of every match goes unread, and these linear patterns are no
     * longer proven safe all the same, the price of the floor.
     */
    #[Test]
    #[DataProvider('provideFirstCallsThatFindNoShortMatch')]
    public function test_every_match_search_cost_is_not_reported_when_the_first_call_finds_no_short_match(string $pattern, int $matches, bool $proven): void
    {
        $this->assertSame($matches, preg_match_all(PcreInterpreter::pattern($pattern), str_repeat('a', 4 * self::QUARTER)), 'Oracle: '.$pattern);

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertNull($analysis->everyMatchSearchCost, $pattern.' in '.$analysis->mode->value.' mode');
            if ($proven) {
                $this->assertTrue($analysis->isProvenSafe(), $pattern.' in '.$analysis->mode->value.' mode');
            } else {
                $this->assertSearchOfEveryMatchUnread($analysis, $pattern.' in '.$analysis->mode->value.' mode');
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matches: int, proven: bool}>
     */
    public static function provideFirstCallsThatFindNoShortMatch(): iterable
    {
        yield 'A modifier' => ['pattern' => '/\Ba(?:a+\d)?/A', 'matches' => 0, 'proven' => true];
        yield '\G' => ['pattern' => '/\G\Ba(?:a+\d)?/', 'matches' => 0, 'proven' => true];
        // Each attempt pinned inside the run matches short and reads the
        // rest of it, but the first call fails behind the lookbehind and its
        // search matches the whole run with "a+": 0.01 ms through
        // preg_match_all() on 16,000 "a" with pcre.jit=0.
        yield 'a first call that matches the whole run behind a lookbehind' => ['pattern' => '/(?<=a{5})a(?:a+\d)?|a+/', 'matches' => 1, 'proven' => false];
        yield 'a lookbehind that never holds on the run' => ['pattern' => '/(?<=b)a(?:a+\d)?/', 'matches' => 0, 'proven' => false];
        // Five calls, then the loop ends.
        yield 'a lookbehind that holds at the first five characters alone' => ['pattern' => '/(?<!a{5})a(?:a+\d)?/', 'matches' => 5, 'proven' => false];
    }

    /**
     * The first attempt reads to the end of the run and matches it there,
     * "^a+$" on a run of "a" alone; before a "!" it fails at that end, and
     * its call goes on to a short match at the next character, as every
     * later one does: 4.2 then 63 ms through preg_match_all() on 4,000 then
     * 16,000 "a" and a "!" in the interpreter, 0.01 ms without it.
     */
    #[Test]
    public function test_every_match_search_cost_is_reported_when_the_first_attempt_fails_at_the_end_of_the_run(): void
    {
        $pattern = '/^a+$|\Ba(?:a+\d)?/';
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match_all($interpreted, str_repeat('a', 4 * self::QUARTER)), 'Oracle: '.$pattern.' matches the run at once.');
        $this->assertSame(4 * self::QUARTER - 1, preg_match_all($interpreted, str_repeat('a', 4 * self::QUARTER).'!'), 'Oracle: '.$pattern.' matches at each character past the first, before a "!".');
        $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, 'a');

        $analyzer = new RedosAnalyzer();
        foreach ([[$analyzer->analyze($pattern), null], [$analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)), true]] as [$analysis, $replayed]) {
            $cost = $analysis->everyMatchSearchCost;
            $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertSame([SearchCostCause::ShortMatch, '', 'a', '!', $replayed], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertFalse($analysis->isProvenSafe(), $pattern.' in '.$analysis->mode->value.' mode');
        }
    }

    /**
     * A lookbehind the model does not keep may let the first call match the
     * whole run, though every attempt inside the run reads the rest of it
     * before a short or empty match: the loop of every match makes no call
     * there, and is linear. A witness the model does not read exactly is
     * replayed through PHP's own loop from the subject's start first, and
     * is not reported; the search of every match goes unread, and the
     * pattern is no longer proven safe.
     */
    #[Test]
    #[DataProvider('provideFirstCallsThatMatchTheRun')]
    public function test_every_match_search_cost_is_not_reported_when_the_first_call_matches_the_run(string $pattern, bool $retried): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat('a', 4 * self::QUARTER).'!';
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match.');
        $this->assertSame([str_repeat('a', 4 * self::QUARTER), 0], $matches[0], 'Oracle: the first match of '.$pattern.'.');
        $this->assertLessThanOrEqual(3, preg_match_all($interpreted, $subject), 'Oracle: preg_match_all() calls the engine inside the run with '.$pattern.'.');
        // Each attempt inside the run reads the rest of it all the same.
        if ($retried) {
            $this->assertRetriesGrowWithTheRestOfTheRun($pattern, 'a', true);
        } else {
            $this->assertAttemptsGrowWithTheRestOfTheRun($pattern, 'a');
        }

        $analyzer = new RedosAnalyzer();
        $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern), $pattern);
        $this->assertSearchOfEveryMatchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)), $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, retried: bool}>
     */
    public static function provideFirstCallsThatMatchTheRun(): iterable
    {
        yield 'a branch tried before the one that reads the run' => ['pattern' => '/(?<!a)a+|a*b|a/', 'retried' => false];
        yield 'an optional group after the short match' => ['pattern' => '/(?<!a)a+|a(?:a+\d)?/', 'retried' => false];
        yield 'empty matches after the run' => ['pattern' => '/(?<!a)a+|(?:a+\d)?/', 'retried' => true];
    }

    /**
     * The attempt reads no run before its match, or its match reads the
     * run, or no attempt inside the run matches: the loop of every match is
     * linear, and nothing is reported.
     */
    #[Test]
    #[DataProvider('provideShortMatchesReadingNoRun')]
    public function test_every_match_search_cost_is_not_reported_when_no_short_match_reads_the_run(string $pattern, string $run): void
    {
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $found = preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE);
        $pinned = PcreAttemptSteps::pinned($pattern);
        $far = PcreAttemptSteps::steps($pinned, $subject, self::QUARTER * \strlen($run));
        $near = PcreAttemptSteps::steps($pinned, $subject, 2 * self::QUARTER * \strlen($run));
        $covers = 1 === $found && $matches[0][1] + \strlen($matches[0][0]) >= 2 * self::QUARTER * \strlen($run);
        $this->assertTrue($far - $near < self::QUARTER || $covers, \sprintf('Oracle: the attempt of %s grows with the rest of the run (%d then %d steps), and its match stops inside it.', $pattern, $far, $near));

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertNull($analysis->everyMatchSearchCost, $pattern.' in '.$analysis->mode->value.' mode');
            // A linear attempt keeps its proof, where the search of
            // preg_match() is read exactly.
            $this->assertSame(RedosComplexity::Linear === $analysis->complexity && !\in_array(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, true), $analysis->isProvenSafe(), $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertNotContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideShortMatchesReadingNoRun(): iterable
    {
        yield 'optional group of a fixed length' => ['pattern' => '/a(?:a\d)?/', 'run' => 'a'];
        yield 'optional group of another character' => ['pattern' => '/a(?:b+\d)?/', 'run' => 'a'];
        yield 'bounded repeat in the optional group' => ['pattern' => '/a(?:a{1,3}\d)?/', 'run' => 'a'];
        yield 'lazy optional group' => ['pattern' => '/a(?:a+\d)??/', 'run' => 'a'];
        yield 'short branch first' => ['pattern' => '/a|a*b/', 'run' => 'a'];
        yield 'match that reads the run' => ['pattern' => '/a+(?:a+\d)?/', 'run' => 'a'];
        yield 'possessive repeat of every character' => ['pattern' => '/a(?:.*+\d)?/s', 'run' => 'a'];
        yield 'word boundary inside the run' => ['pattern' => '/\b\w(?:\w+\d)?/', 'run' => 'a'];
        yield 'caret' => ['pattern' => '/^a(?:a+\d)?/', 'run' => 'a'];
        // The paths tried before the match succeed later, through the
        // possessive dot: the match reads the run.
        yield 'possessive repeat of every character in a later branch' => ['pattern' => '/a(?:a+\d|.*+)?/s', 'run' => 'a'];
        // The paths tried before the match fail on the next character.
        yield 'run word of two characters the paths tried before fail inside' => ['pattern' => '/ab(?:ac)?|(?:ab)+\d/', 'run' => 'ab'];
        // Read with the lookbehind taken to hold, no short match reads the
        // run either: the loop of every match is read. The search of
        // preg_match() through the lookahead is not, and the second pattern
        // loses its proof of safety.
        yield 'lookbehind before an optional group of a fixed length' => ['pattern' => '/(?<=a)a(?:a\d)?/', 'run' => 'a'];
        yield 'lookahead after a match that reads the run' => ['pattern' => '/a+(?=a|$)/', 'run' => 'a'];
    }

    /**
     * The replay of a short match pins the attempt a quarter and half-way
     * through the run: it must match within 64 run words, and take one
     * more step at least per run word left; the limits may leave it unable
     * to count.
     *
     * @param array{backtrackLimit?: int} $options
     */
    #[Test]
    #[DataProvider('provideShortMatchReplays')]
    public function test_replay_of_short_matches_says_what_the_engine_shows(string $pattern, array $options, ?bool $replays): void
    {
        $subject = str_repeat('a', 256);
        $pinned = PcreAttemptSteps::pinned($pattern);
        $far = PcreAttemptSteps::steps($pinned, $subject, 64);
        $near = PcreAttemptSteps::steps($pinned, $subject, 128);
        $found = preg_match($pinned, $subject, $matches, \PREG_OFFSET_CAPTURE, 64);
        $short = 1 === $found && $matches[0][1] + \strlen($matches[0][0]) > 64 && $matches[0][1] + \strlen($matches[0][0]) <= 128;
        if ('/a+\d/' === $pattern) {
            $this->assertSame(0, $found, 'Oracle: the attempt of '.$pattern.' matches.');
        }
        // The oracle of each outcome, as the engine gives it.
        if (true === $replays) {
            $this->assertTrue($short && $far - $near >= 64, \sprintf('Oracle: the attempt of %s at a quarter of the run matches past 64 characters, or does not read the run (%d then %d steps).', $pattern, $far, $near));
        } elseif (false === $replays) {
            $this->assertTrue(!$short || $far - $near < 64, \sprintf('Oracle: the attempt of %s reads the run before a short match (%d then %d steps).', $pattern, $far, $near));
        } else {
            $this->assertGreaterThan($options['backtrackLimit'] ?? 0, $far, 'Oracle: the attempt of '.$pattern.' fits the limit.');
        }

        $this->assertSame($replays, (new SearchCostReplayer())->replaysShortMatches($pattern, '', 'a', '', new ConfirmationOptions(...$options)), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, options: array{backtrackLimit?: int}, replays: bool|null}>
     */
    public static function provideShortMatchReplays(): iterable
    {
        yield 'each attempt reads the rest of the run' => ['pattern' => '/a(?:a+\d)?/', 'options' => [], 'replays' => true];
        yield 'each attempt reads the rest of the run past a \K' => ['pattern' => '/a\K(?:a+\d)?/', 'options' => [], 'replays' => true];
        yield 'the attempt reads no run' => ['pattern' => '/a(?:a+\d)??/', 'options' => [], 'replays' => false];
        yield 'the match reads the run' => ['pattern' => '/a+(?:a+\d)?/', 'options' => [], 'replays' => false];
        yield 'the match reads 64 characters' => ['pattern' => '/a{64}(?:a+\d)?/', 'options' => [], 'replays' => true];
        yield 'the match reads 65 characters' => ['pattern' => '/a{65}(?:a+\d)?/', 'options' => [], 'replays' => false];
        yield 'the match is empty' => ['pattern' => '/(?:a+\d)?/', 'options' => [], 'replays' => false];
        yield 'the attempt fails' => ['pattern' => '/a+\d/', 'options' => [], 'replays' => false];
        yield 'limits too low for the attempt' => ['pattern' => '/a(?:a+\d)?/', 'options' => ['backtrackLimit' => 50], 'replays' => null];
    }

    /**
     * After a match "\K" leaves empty PHP retries where it ends, refusing
     * an empty match at its start: a retry that then reads the run moves
     * the loop past it, and one the limits stop cannot be counted. On a
     * run of "ab", "(?<=b)a\K" leaves an empty match after each "a", where
     * "(?=b)" would match empty and "b(?:ab)+" reads the rest of the run.
     *
     * @param array{backtrackLimit?: int} $options
     */
    #[Test]
    #[DataProvider('provideRetriesAfterAKeptEmptyMatch')]
    public function test_replay_of_short_matches_follows_the_retry_after_a_kept_empty_match(array $options, ?bool $replays): void
    {
        $pattern = '/(?<=b)a\K|(?=b)|b(?:ab)+/';
        $subject = str_repeat('ab', 256);
        $this->assertSame(1, preg_match(PcreAttemptSteps::pinned($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE, 128), 'Oracle: the attempt a quarter through the run fails.');
        $this->assertSame(['', 129], $matches[0], 'Oracle: the attempt does not stop on an empty match after one character.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)'.substr($pattern, 1));
        $this->assertSame(1, preg_match($retry, $subject, $retried, \PREG_OFFSET_CAPTURE, 129), 'Oracle: the retry fails.');
        $this->assertSame(512, $retried[0][1] + \strlen($retried[0][0]), 'Oracle: the retry stops before the end of the run.');
        if (isset($options['backtrackLimit'])) {
            $this->assertGreaterThan($options['backtrackLimit'], PcreAttemptSteps::steps($retry, $subject, 129), 'Oracle: the retry fits the limit.');
            $this->assertLessThan($options['backtrackLimit'], PcreAttemptSteps::steps(PcreAttemptSteps::pinned($pattern), $subject, 128), 'Oracle: the attempt needs more than the limit.');
        }

        $this->assertSame($replays, (new SearchCostReplayer())->replaysShortMatches($pattern, '', 'ab', '', new ConfirmationOptions(...$options)));
    }

    /**
     * @return iterable<string, array{options: array{backtrackLimit?: int}, replays: bool|null}>
     */
    public static function provideRetriesAfterAKeptEmptyMatch(): iterable
    {
        yield 'the retry reads the run' => ['options' => [], 'replays' => false];
        yield 'limits too low for the retry' => ['options' => ['backtrackLimit' => 50], 'replays' => null];
    }

    /**
     * A pattern that leaves no delimiter for the counting verbs cannot be
     * replayed.
     */
    #[Test]
    public function test_replay_of_short_matches_needs_a_place_for_its_verbs(): void
    {
        $this->assertFalse((new SearchCostReplayer())->replaysShortMatches("_a(?:a+\\d)?|[\x01#~%!@;,)}>[]_", '', 'a', ''));
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, exact: bool, counting?: string}>
     */
    public static function provideEveryMatchSearches(): iterable
    {
        yield 'optional group' => ['pattern' => '/(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'optional group ending with a literal' => ['pattern' => '/(?:a+b)?/', 'run' => 'a', 'exact' => true];
        yield 'lazy optional group' => ['pattern' => '/(?:a+\d)??/', 'run' => 'a', 'exact' => true];
        yield 'empty branch first' => ['pattern' => '/(?:|a+\d)/', 'run' => 'a', 'exact' => true];
        yield 'empty branch last' => ['pattern' => '/(?:a+\d|)/', 'run' => 'a', 'exact' => true];
        yield 'capturing group' => ['pattern' => '/((?:a+\d)?)/', 'run' => 'a', 'exact' => true];
        yield 'optional group under u' => ['pattern' => '/(?:é+\d)?/u', 'run' => 'é', 'exact' => true];
        yield 'A modifier' => ['pattern' => '/(?:a+\d)?/A', 'run' => 'a', 'exact' => true];
        yield '\G' => ['pattern' => '/\G(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield 'caret under m on a run of newlines' => ['pattern' => '/^(?:\n+\d)?/m', 'run' => "\n", 'exact' => true];
        yield 'empty match refused at the search start' => ['pattern' => '/(*NOTEMPTY_ATSTART)(?:a+\d)?/', 'run' => 'a', 'exact' => true];
        yield '\K before an item that fails' => ['pattern' => '/(?:a+\K\d)?/', 'run' => 'a', 'exact' => true];
        // The step counter sees nothing inside a possessive repeat of one
        // set, though the retry reads the run: 2.22, 8.42, 32.72 and
        // 129.50 ms through preg_match_all() on 2 000 to 16 000 "a" with
        // pcre.jit=0.
        yield 'possessive run' => ['pattern' => '/(?:a++\d)?/', 'run' => 'a', 'exact' => true, 'counting' => '/(?:(?:a)++\d)?/'];
        yield 'bounded repeat past the cutoff in another branch' => ['pattern' => '/(?:a+\d|b{1,20})?/', 'run' => 'a', 'exact' => true];
        yield 'lookahead after the run' => ['pattern' => '/(?:[a-z]+(?=\d))?/', 'run' => 'a', 'exact' => false];
        // The replay follows PHP's loop from the subject's start: one whole
        // character on after each retry, two bytes.
        yield 'lookahead after a run of characters of two bytes' => ['pattern' => '/(?:é+(?=\d))?/u', 'run' => 'é', 'exact' => false];
        // Behind the lookbehind the model counts no empty match: read with
        // it taken to hold, the retry pays the run. 2.32, 8.67, 33.89 and
        // 132.93 ms through preg_match_all() on 2,000 to 16,000 "a", 1.88,
        // 7.13, 27.55 and 107.63 ms with pcre.jit=1.
        yield 'lookbehind before the optional group' => ['pattern' => '/(?<=a)(?:a+\d)?/', 'run' => 'a', 'exact' => false];
    }

    /**
     * A class run: the witness holds any character the class reads, which
     * the engine replays through every function that looks for every
     * match.
     */
    #[Test]
    #[DataProvider('provideClassRuns')]
    public function test_every_match_search_cost_reads_a_run_of_a_class(string $pattern, string $run): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat($run, 100).'!';
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern);
        $this->assertSame(['', 0], $matches[0], 'Oracle: '.$pattern.' does not stop at an empty match at 0.');
        $this->assertRetriesGrowWithTheRestOfTheRun($pattern, $run, true);

        $cost = (new RedosAnalyzer())->analyze($pattern)->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame('', $cost->prefix, $pattern);
        $this->assertSame(1, preg_match('/^.$/su', $cost->run), $pattern.': the run word is not one character.');
        $this->assertRetriesGrowWithTheRestOfTheRun($pattern, $cost->run, true);
        $this->assertGreaterThanOrEqual(100, preg_match_all($interpreted, $cost->build(100)), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideClassRuns(): iterable
    {
        yield 'negated class before its own character' => ['pattern' => '/(?:[^,]*,)?/', 'run' => 'a'];
        yield 'white space before a letter' => ['pattern' => '/(?:\s+x)?/', 'run' => ' '];
    }

    /**
     * The retry swallows the run, reads nothing or one character, reads a
     * bounded number of them, or holds at the subject's start alone: the
     * search of every match is linear, and nothing is reported.
     */
    #[Test]
    #[DataProvider('provideShortRetries')]
    public function test_every_match_search_cost_is_not_reported_when_the_retry_is_short(string $pattern, string $run): void
    {
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $retry = PcreAttemptSteps::pinned(self::retried($pattern));
        $far = PcreAttemptSteps::steps($retry, $subject, self::QUARTER * \strlen($run));
        $near = PcreAttemptSteps::steps($retry, $subject, 2 * self::QUARTER * \strlen($run));
        $this->assertLessThan(self::QUARTER, $far - $near, \sprintf('Oracle: the retry of %s grows with the rest of the run (%d then %d steps).', $pattern, $far, $near));

        $analyzer = new RedosAnalyzer();
        $this->assertNull($analyzer->analyze($pattern)->everyMatchSearchCost, $pattern);
        $this->assertNull($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost, $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideShortRetries(): iterable
    {
        yield 'star loop' => ['pattern' => '/a*/', 'run' => 'a'];
        yield 'star loop of another class' => ['pattern' => '/\d*/', 'run' => 'a'];
        yield 'optional literal' => ['pattern' => '/x?/', 'run' => 'a'];
        yield 'lazy star loop' => ['pattern' => '/(?:a|b)*?/', 'run' => 'a'];
        yield 'lookahead alone' => ['pattern' => '/(?=a)/', 'run' => 'a'];
        yield 'word boundary' => ['pattern' => '/\b/', 'run' => 'a'];
        yield 'caret under m' => ['pattern' => '/^/m', 'run' => 'a'];
        yield 'dollar' => ['pattern' => '/$/', 'run' => 'a'];
        yield 'caret' => ['pattern' => '/^(?:a+\d)?/', 'run' => 'a'];
        yield '\A' => ['pattern' => '/\A(?:a+\d)?/', 'run' => 'a'];
        yield 'caret under m on a run without newline' => ['pattern' => '/^(?:a+\d)?/m', 'run' => 'a'];
        yield 'bounded repeat at the unrolling cutoff' => ['pattern' => '/(?:a{1,16}\d)?/', 'run' => 'a'];
        yield 'bounded repeat above the unrolling cutoff' => ['pattern' => '/(?:a{1,17}\d)?/', 'run' => 'a'];
        yield '\K after the run' => ['pattern' => '/a*\K/', 'run' => 'a'];
    }

    /**
     * Where preg_match() itself pays for the run, the cost is the search
     * cost of every call, or none the proof finds; never one of the
     * functions that look for every match alone.
     */
    #[Test]
    #[DataProvider('provideSearchesPaidByPregMatch')]
    public function test_every_match_search_cost_is_not_reported_when_preg_match_pays_the_run(string $pattern, string $run, bool $searchCost): void
    {
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $found = preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE);
        $this->assertTrue(1 !== $found || $matches[0][1] >= 4 * self::QUARTER * \strlen($run), 'Oracle: '.$pattern.' matches inside the run.');
        $pinned = PcreAttemptSteps::pinned($pattern);
        $far = PcreAttemptSteps::steps($pinned, $subject, self::QUARTER * \strlen($run));
        $near = PcreAttemptSteps::steps($pinned, $subject, 2 * self::QUARTER * \strlen($run));
        $this->assertGreaterThanOrEqual(self::QUARTER, $far - $near, \sprintf('Oracle: the attempt of %s does not grow with the rest of the run (%d then %d steps).', $pattern, $far, $near));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertSame($searchCost, null !== $analysis->searchCost, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, searchCost: bool}>
     */
    public static function provideSearchesPaidByPregMatch(): iterable
    {
        yield 'empty match refused everywhere' => ['pattern' => '/(*NOTEMPTY)(?:a+\d)?/', 'run' => 'a', 'searchCost' => true];
        yield 'trailing white space' => ['pattern' => '/\s+$/', 'run' => ' ', 'searchCost' => true];
        // The empty match holds at the subject's end alone, after every
        // attempt inside the run failed: preg_match() is quadratic, and the
        // search proof finds its witness.
        yield 'optional group before the dollar' => ['pattern' => '/(?:a+\d)?$/', 'run' => 'a', 'searchCost' => true];
    }

    /**
     * Under the A modifier, and behind "\G", a call of the loop tries the
     * offset it is given alone: where the first one fails, at the
     * subject's start, the loop ends before it reaches the run, whatever
     * comes before the run. "\B" fails before a letter that starts the
     * subject, and after a character that is none: preg_match_all() finds
     * one match at most, in no time.
     */
    #[Test]
    #[DataProvider('provideLoopsTheFirstCallEnds')]
    public function test_every_match_search_cost_is_not_reported_when_the_first_call_ends_the_loop(string $pattern): void
    {
        foreach (['', '0', '!'] as $prefix) {
            $this->assertLessThanOrEqual(1, preg_match_all(PcreInterpreter::pattern($pattern), $prefix.str_repeat('a', 4 * self::QUARTER)), \sprintf('Oracle: the loop of %s goes on after "%s".', $pattern, $prefix));
        }

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
            $this->assertNull($analysis->searchCost, $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertNull($analysis->everyMatchSearchCost, $pattern.' in '.$analysis->mode->value.' mode');
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLoopsTheFirstCallEnds(): iterable
    {
        yield 'A modifier' => ['pattern' => '/\B(?:a+\d)?/A'];
        yield '\G' => ['pattern' => '/\G\B(?:a+\d)?/'];
        yield 'A modifier, through an atomic group' => ['pattern' => '/\B(?:(?>a+\d))*(?:a+\d)?/A'];
        // No call ends on an empty match inside the run either.
        yield '\G before a pattern that matches no empty string' => ['pattern' => '/\Ga+\d/'];
    }

    /**
     * The same patterns keep their cost where the loop reaches the run: a
     * search that goes on after the first attempt, or a first call that
     * ends on an empty match where the subject starts.
     */
    #[Test]
    #[DataProvider('provideLoopsThatReachTheRun')]
    public function test_every_match_search_cost_is_reported_when_the_loop_reaches_the_run_past_a_prefix(string $pattern, string $prefix): void
    {
        $this->assertGreaterThanOrEqual(4 * self::QUARTER - 1, preg_match_all(PcreInterpreter::pattern($pattern), $prefix.str_repeat('a', 4 * self::QUARTER)), 'Oracle: the loop of '.$pattern.' ends before the run.');
        $retry = PcreAttemptSteps::pinned(self::retried($pattern));
        $subject = $prefix.str_repeat('a', 4 * self::QUARTER).'!';
        $far = PcreAttemptSteps::steps($retry, $subject, \strlen($prefix) + self::QUARTER);
        $near = PcreAttemptSteps::steps($retry, $subject, \strlen($prefix) + 2 * self::QUARTER);
        $this->assertGreaterThanOrEqual(self::QUARTER, $far - $near, \sprintf('Oracle: the retries of %s take %d then %d steps.', $pattern, $far, $near));

        $cost = (new RedosAnalyzer())->analyze($pattern)->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::EmptyMatchRetry, $prefix, 'a'], [$cost->cause, $cost->prefix, $cost->run], $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string}>
     */
    public static function provideLoopsThatReachTheRun(): iterable
    {
        yield 'a search that goes on' => ['pattern' => '/\B(?:a+\d)?/', 'prefix' => '0'];
        yield 'A modifier, an empty match where the subject starts' => ['pattern' => '/(?:\Ba+\d)?/A', 'prefix' => '0'];
        yield '\G, an empty match where the subject starts' => ['pattern' => '/\G(?:\Ba+\d)?/', 'prefix' => '0'];
    }

    /**
     * Under (*NOTEMPTY) no match is empty, so PHP never retries: the
     * search of every match is the search of preg_match(). Tied to the
     * search start by \G, neither costs a run here.
     */
    #[Test]
    public function test_every_match_search_cost_is_not_reported_when_no_match_is_empty(): void
    {
        $pattern = '/(*NOTEMPTY)\G(?:a+\d)?/';
        $this->assertSame(0, preg_match_all(PcreInterpreter::pattern($pattern), str_repeat('a', 100).'!'), 'Oracle: '.$pattern.' matches.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
    }

    /**
     * The replay says what the engine shows: the search from a quarter of
     * the run must stop on an empty match within a run word, the retry
     * there must fail, and the limits may leave it unable to count.
     *
     * @param array{backtrackLimit?: int} $options
     */
    #[Test]
    #[DataProvider('provideReplays')]
    public function test_replay_of_every_match_says_what_the_engine_shows(string $pattern, string $run, array $options, ?bool $replays): void
    {
        $subject = str_repeat($run, 256).'!';
        $quarter = 64 * \strlen($run);
        $found = preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE, $quarter);
        $retried = preg_match(PcreInterpreter::pattern(self::retried($pattern)).'A', $subject, $retriedMatches, 0, $quarter);
        // The oracle of each outcome, as the engine gives it.
        if (true === $replays) {
            $this->assertSame([1, ['', $quarter], 0], [$found, $matches[0], $retried], 'Oracle: '.$pattern);
        } elseif (false === $replays) {
            $this->assertTrue(1 !== $found || '' !== $matches[0][0] || 1 === $retried, 'Oracle: the search stops on an empty match the retry cannot leave with '.$pattern);
        } else {
            $this->assertSame([1, ''], [$found, $matches[0][0]], 'Oracle: '.$pattern);
        }

        $this->assertSame($replays, (new SearchCostReplayer())->replaysEveryMatch($pattern, '', $run, '!', new ConfirmationOptions(...$options)), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, options: array{backtrackLimit?: int}, replays: bool|null}>
     */
    public static function provideReplays(): iterable
    {
        yield 'each retry reads the rest of the run' => ['pattern' => '/(?:a+\d)?/', 'run' => 'a', 'options' => [], 'replays' => true];
        yield 'the search matches the run' => ['pattern' => '/a*/', 'run' => 'a', 'options' => [], 'replays' => false];
        yield 'the retry matches a character' => ['pattern' => '/(?:a|b)*?/', 'run' => 'a', 'options' => [], 'replays' => false];
        // The search stops at once on its first, empty, choice; the retry
        // reads the rest of the run, more steps than the limit.
        yield 'limits too low for the retry' => ['pattern' => '/(?:a+\d)??/', 'run' => 'a', 'options' => ['backtrackLimit' => 50], 'replays' => null];
        yield 'limits too low for the search' => ['pattern' => '/(?:a+\d)?/', 'run' => 'a', 'options' => ['backtrackLimit' => 50], 'replays' => null];
    }

    /**
     * A pattern that leaves no delimiter for the counting verbs cannot be
     * replayed.
     */
    #[Test]
    public function test_replay_of_every_match_needs_a_place_for_its_verbs(): void
    {
        $this->assertFalse((new SearchCostReplayer())->replaysEveryMatch("_(?:a+\\d)?|[\x01#~%!@;,)}>[]_", '', 'a', '!'));
    }

    /**
     * The analysis keeps both costs apart: "search_cost" stays the one of
     * every call, "every_match_search_cost" holds the other.
     */
    #[Test]
    public function test_every_match_search_cost_is_serialized_under_its_own_key(): void
    {
        $analyzer = new RedosAnalyzer();

        $json = $analyzer->analyze('/(?:a+\d)?/')->jsonSerialize();
        $this->assertNull($json['search_cost']);
        $this->assertIsArray($json['every_match_search_cost']);
        $this->assertSame(2, $json['every_match_search_cost']['degree']);
        $this->assertSame('empty_match_retry', $json['every_match_search_cost']['cause']);
        $this->assertSame('a', $json['every_match_search_cost']['witness']['run']);

        $json = $analyzer->analyze('/a*b|a/')->jsonSerialize();
        $this->assertIsArray($json['every_match_search_cost']);
        $this->assertSame('short_match', $json['every_match_search_cost']['cause']);

        $json = $analyzer->analyze('/\s+$/')->jsonSerialize();
        $this->assertIsArray($json['search_cost']);
        $this->assertNull($json['every_match_search_cost']);
    }

    /**
     * Confirmation keeps the cost of every match, as it keeps the other.
     */
    #[Test]
    public function test_every_match_search_cost_survives_the_confirmation_of_the_attempt(): void
    {
        $analysis = (new RedosAnalyzer())->analyze('/(?:a+\d)?/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $copy = $analysis->withConfirmation(null, $analysis->confidence, $analysis->witness, $analysis->replayed);

        $this->assertSame($analysis->everyMatchSearchCost, $copy->everyMatchSearchCost);
    }

    /**
     * A library failure inside the proof of every match gives no cost, as
     * the other proof does; anything else surfaces. One inside the replay
     * of a witness the model does not read exactly leaves the search of
     * every match unread: nothing confirmed the witness.
     */
    #[Test]
    public function test_every_match_search_cost_is_null_when_its_replay_throws_a_library_exception(): void
    {
        $this->assertInstanceOf(RedosSearchCost::class, self::findEveryMatch('/(?:a+\d)?/', new SearchCostReplayer()), 'control: the witness is found and replayed');

        $failing = new class implements SearchCostReplayerInterface {
            public bool $called = false;

            public bool $reached = false;

            public function replays(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): bool
            {
                throw new \LogicException('The plain replay is not asked.');
            }

            public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                $this->called = true;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }

            public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                $this->called = true;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }

            public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                $this->called = true;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }

            public function replaysLaterCall(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, ?int $offset = null): bool
            {
                $this->called = true;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }

            public function callsFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, int $offset = 0): array
            {
                $this->called = true;
                $this->reached = true;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }
        };

        $this->assertNull(self::findEveryMatch('/(?:a+\d)?/', $failing));
        $this->assertTrue($failing->called, 'The failure was met inside the proof.');

        // The replay of short matches fails the same way.
        $failing->called = false;
        $this->assertInstanceOf(RedosSearchCost::class, self::findEveryMatch('/a(?:a+\d)?/', new SearchCostReplayer()), 'control: the witness of short matches is found and replayed');
        $this->assertNull(self::findEveryMatch('/a(?:a+\d)?/', $failing));
        $this->assertTrue($failing->called, 'The failure was met inside the proof of short matches.');
        $this->assertFalse($failing->reached, 'A witness the model reads exactly is not replayed from the start.');

        // So does the replay from the subject's start, of a witness the
        // model does not read exactly, which leaves the search unread.
        $this->assertInstanceOf(RedosSearchCost::class, self::findEveryMatch('/a(?>a+\d)?/', new SearchCostReplayer()), 'control: the witness through an atomic body is found and replayed');
        $this->assertFalse(self::findEveryMatch('/a(?>a+\d)?/', $failing));
        $this->assertTrue($failing->reached, 'The failure was met inside the replay from the start.');

        // So does the replay of a loop that calls preg_match() itself.
        $failing->called = false;
        $ast = RegexParser::create()->parse('/(?:a+\d)?/');
        $options = new RedosOptions();
        $outcome = (new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff))->prove($ast);
        $this->assertInstanceOf(RedosSearchCost::class, (new SearchCostProver(new SearchCostReplayer()))->findMatchLoop('/(?:a+\d)?/', $ast, $outcome, true), 'control: the witness of the loop is found and replayed');
        $this->assertNull((new SearchCostProver($failing))->findMatchLoop('/(?:a+\d)?/', $ast, $outcome, true));
        $this->assertTrue($failing->called, 'The failure was met inside the proof of the loop.');
    }

    /**
     * The search of every match went through a shape the model does not
     * read exactly, and no replay confirmed the witness found there: one
     * attempt stays proven linear and safe, its verdict and headline those
     * of the attempt, with no heuristics, but the pattern is no longer
     * proven safe, the unread search listed in the abstractions.
     */
    private function assertSearchOfEveryMatchUnread(RedosAnalysis $analysis, string $pattern): void
    {
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.': one attempt stays proven.');
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern.': one attempt stays proven linear.');
        $this->assertSame(RedosSeverity::Safe, $analysis->severity, $pattern);
        $this->assertSame(RedosConfidence::High, $analysis->confidence, $pattern);
        $this->assertSame('safe (proven)', $analysis->headline(), $pattern.': the headline speaks of one attempt.');
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertFalse($analysis->hasQuadraticSearch(), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.': the proof of safety goes.');
        $this->assertSame([[], []], [$analysis->findings, $analysis->hotspots], $pattern.': the heuristics do not run.');
        $this->assertContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
    }

    /**
     * The attempt pinned 750, 500 and 250 run words before the end matches,
     * and takes at least one more step per run word than the next.
     */
    private function assertAttemptsGrowWithTheRestOfTheRun(string $pattern, string $run): void
    {
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $pinned = PcreAttemptSteps::pinned($pattern);
        $steps = [];
        foreach ([3, 2, 1] as $quarters) {
            $offset = (4 - $quarters) * self::QUARTER * \strlen($run);
            $this->assertSame(1, preg_match($pinned, $subject, $matches, 0, $offset), \sprintf('Oracle: the attempt of %s %d run words before the end fails.', $pattern, $quarters * self::QUARTER));
            $steps[] = PcreAttemptSteps::steps($pinned, $subject, $offset);
        }

        $this->assertGreaterThanOrEqual(self::QUARTER, $steps[0] - $steps[1], \sprintf('Oracle: the attempts of %s take %s steps.', $pattern, implode(', ', $steps)));
        $this->assertGreaterThanOrEqual(self::QUARTER, $steps[1] - $steps[2], \sprintf('Oracle: the attempts of %s take %s steps.', $pattern, implode(', ', $steps)));
    }

    /**
     * The retry of each first attempt, pinned 750, 500 and 250 run words
     * before the end, fails and takes at least one more step per run word
     * than the next; a possessive run hides its steps from the counter.
     */
    private function assertRetriesGrowWithTheRestOfTheRun(string $pattern, string $run, bool $counted): void
    {
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $retry = PcreAttemptSteps::pinned(self::retried($pattern));
        $steps = [];
        foreach ([3, 2, 1] as $quarters) {
            $offset = (4 - $quarters) * self::QUARTER * \strlen($run);
            $this->assertSame(0, preg_match($retry, $subject, $matches, 0, $offset), \sprintf('Oracle: the retry of %s %d run words before the end matches.', $pattern, $quarters * self::QUARTER));
            $steps[] = PcreAttemptSteps::steps($retry, $subject, $offset);
        }

        if (!$counted) {
            $this->assertSame($steps[0], $steps[2], 'Oracle: the counter sees the possessive run of '.$pattern.'.');

            return;
        }

        $this->assertGreaterThanOrEqual(self::QUARTER, $steps[0] - $steps[1], \sprintf('Oracle: the retries of %s take %s steps.', $pattern, implode(', ', $steps)));
        $this->assertGreaterThanOrEqual(self::QUARTER, $steps[1] - $steps[2], \sprintf('Oracle: the retries of %s take %s steps.', $pattern, implode(', ', $steps)));
    }

    /**
     * The pattern as PHP retries it after an empty match: the attempt
     * refuses an empty match at its start (PCRE2_NOTEMPTY_ATSTART); the
     * caller pins it (PCRE2_ANCHORED).
     */
    private static function retried(string $pattern): string
    {
        return $pattern[0].'(*NOTEMPTY_ATSTART)'.substr($pattern, 1);
    }

    /**
     * What the proof of every match finds after a fresh per-attempt proof,
     * replayed by the replayer given.
     */
    private static function findEveryMatch(string $pattern, SearchCostReplayerInterface $replayer): RedosSearchCost|false|null
    {
        $ast = RegexParser::create()->parse($pattern);
        $options = new RedosOptions();
        $outcome = (new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff))->prove($ast);
        self::assertSame(RedosComplexity::Linear, $outcome->result?->complexity, $pattern);

        return (new SearchCostProver($replayer))->findEveryMatch($pattern, $ast, $outcome, true);
    }
}
