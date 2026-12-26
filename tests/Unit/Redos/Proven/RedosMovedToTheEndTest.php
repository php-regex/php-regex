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

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of any character possessive before "\z", where no
 * character may follow it, and then moves it to the end of the subject in
 * one step, as it moves the possessive repeat a pattern writes: the loops
 * before it cost nothing more. A class of every character is read so from
 * 10.45 only, and the release judged says it, not the one that runs.
 */
final class RedosMovedToTheEndTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideRunsMovedToTheEnd')]
    public function test_a_run_the_engine_moves_to_the_end_costs_the_loops_before_it_nothing(string $pattern, string $suffix, ?PcreFeature $from, int $degree): void
    {
        $moved = null === $from || PcreTarget::runtime()->supports($from);
        $degree = $moved ? $degree : $degree + 1;
        // A run moved at once is timed on more characters: it takes a few
        // microseconds on fewer.
        $length = 1 === $degree ? 8_000 : (2 === $degree ? 1_000 : 150);
        [$short, $long] = self::seconds($pattern, $suffix, $length);
        $this->assertGreaterThan(4 ** ($degree - 0.6), $long / $short, \sprintf('Oracle: at least n^%d, %.3f then %.3f ms.', $degree, 1e3 * $short, 1e3 * $long));
        $this->assertLessThan(4 ** ($degree + 0.6), $long / $short, \sprintf('Oracle: at most n^%d, %.3f then %.3f ms.', $degree, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(1 === $degree ? null : $degree, RedosProof::Proven === $analysis->proof ? $analysis->degree : null, $analysis->headline());
        $this->assertNotSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertSame(1 === $degree, $analysis->isProvenSafe(), $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, suffix: string, from: PcreFeature|null, degree: int}>
     */
    public static function provideRunsMovedToTheEnd(): iterable
    {
        yield 'a dot-star before a lookbehind' => ['pattern' => '/^\w*.*\z(?<!a)/s', 'suffix' => '!a', 'from' => null, 'degree' => 1];
        yield 'a dot-star before a character' => ['pattern' => '/^\w*.*\zx/s', 'suffix' => '!x', 'from' => null, 'degree' => 1];
        yield 'a dot-star after spaces' => ['pattern' => '/^\w+\s*.*\z(?<!;)/s', 'suffix' => ' ;', 'from' => null, 'degree' => 1];
        yield 'a dot-star before a boundary' => ['pattern' => '/^\w+.*\z\b/s', 'suffix' => '!', 'from' => null, 'degree' => 1];
        yield 'a dot-star the pattern writes lazy' => ['pattern' => '/^\w*.*?\z(?<!a)/s', 'suffix' => '!a', 'from' => null, 'degree' => 1];
        yield 'a dot-star spaced out' => ['pattern' => '/^\w* .  * \z(?<!a)/sx', 'suffix' => '!a', 'from' => null, 'degree' => 1];
        yield 'a dot-plus at the end of a group' => ['pattern' => '/^\w*(?:.+)\z(?<!a)/s', 'suffix' => '!a', 'from' => null, 'degree' => 1];
        yield 'any character by its property' => ['pattern' => '/^\w*\p{Any}*\z(?<!a)/u', 'suffix' => '!a', 'from' => null, 'degree' => 1];
        yield 'a dot-star read ahead' => ['pattern' => '/^\w*(?=.*\zx)/s', 'suffix' => '!x', 'from' => null, 'degree' => 1];
        yield 'a dot-star between plus signs' => ['pattern' => '+^\w*.*\zx+s', 'suffix' => '!x', 'from' => null, 'degree' => 1];
        yield 'two loops before a dot-star' => ['pattern' => '/^\w*\w*.*\zx/s', 'suffix' => '!x', 'from' => null, 'degree' => 2];
        yield 'a class of every character' => ['pattern' => '/^\w*[\s\S]*\z(?<!\.php)/', 'suffix' => '!.php', 'from' => PcreFeature::ClassesCompiledFromMergedRanges, 'degree' => 1];
    }

    /**
     * A run PCRE2 reads one character at a time, though it makes it
     * possessive, or gives back one at a time, keeps its cost.
     */
    #[Test]
    #[DataProvider('provideRunsReadOneAtATime')]
    public function test_a_run_read_one_character_at_a_time_keeps_its_cost(string $pattern, string $suffix): void
    {
        [$short, $long] = self::seconds($pattern, $suffix, 1_000);
        $this->assertGreaterThan(4 ** 1.4, $long / $short, \sprintf('Oracle: %.3f then %.3f ms.', 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2], [$analysis->proof, $analysis->complexity, $analysis->degree], $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, suffix: string}>
     */
    public static function provideRunsReadOneAtATime(): iterable
    {
        yield 'a dot that stops at a newline' => ['pattern' => '/^\w*.*\z(?<!a)/', 'suffix' => '!a'];
        yield 'a class with a character left out' => ['pattern' => '/^\w*[^;]*\z(?<!a)/', 'suffix' => '!a'];
        yield 'a dot-star before the last newline' => ['pattern' => '/^\w*.*\Z(?<!a)/s', 'suffix' => '!a'];
        yield 'a dot-star before a character it gives back' => ['pattern' => '/^\w*.*x$/s', 'suffix' => 'x!'];
    }

    /**
     * The release judged says whether a class of every character is moved,
     * whatever engine runs: linear from 10.45, quadratic before, as each
     * reads the pattern.
     */
    #[Test]
    #[DataProvider('provideReleases')]
    public function test_the_release_judged_says_which_runs_are_moved(string $pcre2, bool $isSafe): void
    {
        $pattern = '/^\w*[\s\S]*\z(?<!\.php)/';
        [$short, $long] = self::seconds($pattern, '!.php', 2_000);
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::ClassesCompiledFromMergedRanges), $long < 8 * $short, \sprintf('Oracle: PCRE2 %s takes %.3f then %.3f ms.', \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $analysis = Regex::create(['cache' => null, 'pcre_version' => $pcre2])->redos($pattern);

        $this->assertSame($isSafe, $analysis->isProvenSafe(), $analysis->headline());
        $this->assertSame($isSafe ? null : 2, $analysis->degree, $analysis->headline());
    }

    /**
     * @return iterable<string, array{pcre2: string, isSafe: bool}>
     */
    public static function provideReleases(): iterable
    {
        yield 'PCRE2 10.44' => ['pcre2' => '10.44', 'isSafe' => false];
        yield 'PCRE2 10.46' => ['pcre2' => '10.46', 'isSafe' => true];
        yield 'PCRE2 10.50' => ['pcre2' => '10.50', 'isSafe' => true];
    }

    /**
     * The search of every start is counted the same way: a run moved to the
     * end from each start costs nothing more.
     */
    #[Test]
    #[DataProvider('provideSearchesFromEachStart')]
    public function test_the_search_from_each_start_counts_a_run_moved_to_the_end_once(string $pattern, string $suffix): void
    {
        [$short, $long] = self::seconds($pattern, $suffix, 4_000);
        $this->assertLessThan(8, $long / $short, \sprintf('Oracle: %.3f then %.3f ms.', 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNull($analysis->searchCost, $analysis->headline());
        $this->assertTrue($analysis->isProvenSafe(), $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, suffix: string}>
     */
    public static function provideSearchesFromEachStart(): iterable
    {
        yield 'before a character' => ['pattern' => '/\w.*\zx/s', 'suffix' => 'x'];
        yield 'before a lookbehind' => ['pattern' => '/a.*\z(?<!a)/s', 'suffix' => ''];
    }

    /**
     * The least time the pattern takes, in the interpreter, on so many
     * letters and the suffix, then on four times as many.
     *
     * @return array{float, float}
     */
    private static function seconds(string $pattern, string $suffix, int $length): array
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $works = [];
        $answers = [];
        // Past the limit PHP sets, an attempt would end before its time.
        $limit = ini_set('pcre.backtrack_limit', '100000000');
        self::assertIsString($limit);

        try {
            foreach ([$length, 4 * $length] as $letters) {
                $subject = str_repeat('a', $letters).$suffix;
                $answers[] = [preg_match($interpreted, $subject), preg_last_error_msg()];
                $works[] = static function () use ($interpreted, $subject): void {
                    preg_match($interpreted, $subject);
                };
            }

            [$short, $long] = CpuClock::leastInTurn($works);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        self::assertSame([[0, 'No error'], [0, 'No error']], $answers, 'Oracle: each attempt is made to its end, and fails.');

        return [$short, $long];
    }
}
