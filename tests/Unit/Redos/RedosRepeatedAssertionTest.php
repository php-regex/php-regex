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

use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A repeated assertion reads no character: a loop whose body holds only
 * assertions, "(?:\b(?<=\w){2,3})+?", ends after its first iteration and
 * splits no input, and an exact count of a lookahead, "(?=\w){2}", tests
 * the same place twice. "[[:<:]]" and "[[:>:]]" are PCRE2's "\b(?=\w)" and
 * "\b(?<=\w)", read so.
 *
 * Engine, PHP 8.4 with PCRE2 10.49 (and 10.44), the JIT and the start optimizations
 * off, the most steps an attempt takes on 8, 1,000 then 2,000 units then
 * "!": 7, 7 then 7 for "(?:\b(?<=\w){2,3})+?" and "(?:[[:>:]]{2,3})+?" on
 * "x", 6, 6 then 6 for "(\b(?=\w){2} +)*a" and "([[:<:]]{2} +)*a" on
 * "x ": the lookahead wants a word character where " +" reads a space, and
 * no iteration of the loop matches. Each finds nothing in 16,000 spaces in
 * under a millisecond.
 */
final class RedosRepeatedAssertionTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * An exact count of assertions is read by the proof: its copies stand
     * one after the other, "(?:(?=a){2}a)*b" as "(?:(?=a)(?=a)a)*b", 16,
     * 22 then 28 steps on 4, 6 then 8 "a" and "!". A variable count is
     * not, and is left to the heuristics.
     *
     * @return iterable<string, array{pattern: string, unit: string, proven: bool}>
     */
    public static function provideRepeatsOfAssertions(): iterable
    {
        yield 'a variable count of a lookbehind in a lazy loop' => ['pattern' => '/(?:\b(?<=\w){2,3})+?/', 'unit' => 'x', 'proven' => false];
        yield 'an exact count of a lookahead before a run of spaces in a loop' => ['pattern' => '/(\b(?=\w){2} +)*a/', 'unit' => 'x ', 'proven' => true];
        yield 'a variable count of an end of word in a lazy loop' => ['pattern' => '/(?:[[:>:]]{2,3})+?/', 'unit' => 'x', 'proven' => false];
        yield 'an exact count of a start of word before a run of spaces in a loop' => ['pattern' => '/([[:<:]]{2} +)*a/', 'unit' => 'x ', 'proven' => true];
        yield 'an exact count of a lookahead before the letter it tests in a loop' => ['pattern' => '/(?:(?=a){2}a)*b/', 'unit' => 'a', 'proven' => true];
    }

    #[Test]
    #[DataProvider('provideRepeatsOfAssertions')]
    public function test_a_repeat_of_assertions_is_not_critical(string $pattern, string $unit, bool $proven): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $short = PcreAttemptSteps::steps($counted, str_repeat($unit, 1000).'!');
        $long = PcreAttemptSteps::steps($counted, str_repeat($unit, 2000).'!');
        $this->assertLessThan(3 * $short, $long, 'Oracle: no attempt grows faster than the text.');
        $this->assertLinearTime(static function (int $bytes) use ($pattern): void {
            self::assertSame(0, preg_match($pattern, str_repeat(' ', $bytes)), 'Oracle: PCRE finds nothing in the spaces.');
        }, 16000, $pattern.' on spaces');

        $analysis = Regex::create(['cache' => null])->redos($pattern);

        $this->assertNotSame(RedosSeverity::Critical, $analysis->severity);
        $this->assertNotSame(RedosSeverity::High, $analysis->severity);
        $this->assertSame($proven ? RedosProof::Proven : RedosProof::Heuristic, $analysis->proof);
    }

    /**
     * A loop around a run that reads input stays critical, a lookahead
     * that the run's characters satisfy included: 640 then 10,240 steps on
     * 8 then 12 "a" and "!" for "(a+)+$", 641 then 10,241 for
     * "(\w+\s?)*$", 1,025 then 16,385 on spaces for "((?= ){2} +)*a".
     *
     * @return iterable<string, array{pattern: string, unit: string}>
     */
    public static function provideLoopsAroundARun(): iterable
    {
        yield 'a run in a loop' => ['pattern' => '/(a+)+$/', 'unit' => 'a'];
        yield 'a run and an optional space in a loop' => ['pattern' => '/(\w+\s?)*$/', 'unit' => 'a'];
        yield 'an exact count of a lookahead the run satisfies' => ['pattern' => '/((?= ){2} +)*a/', 'unit' => ' '];
    }

    #[Test]
    #[DataProvider('provideLoopsAroundARun')]
    public function test_a_loop_around_a_run_stays_critical(string $pattern, string $unit): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $short = PcreAttemptSteps::steps($counted, str_repeat($unit, 8).'!');
        $long = PcreAttemptSteps::steps($counted, str_repeat($unit, 12).'!');
        $this->assertGreaterThan(8 * $short, $long, 'Oracle: the engine goes exponential.');

        $this->assertSame(RedosSeverity::Critical, Regex::create(['cache' => null])->redos($pattern)->severity);
    }

    /**
     * An exact count of a loop of lookaheads is no chain of tests: each
     * copy may run its loop once or not at all, two ways to read every "a"
     * of the outer loop, 1,364 then 21,844 steps on 4 then 6 "a" and "!".
     * It is left to the heuristics, which call it critical.
     */
    #[Test]
    public function test_an_exact_count_of_a_loop_of_lookaheads_stays_critical(): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)(?:(?:(?=a)+){2}a)*b/');
        $short = PcreAttemptSteps::steps($counted, 'aaaa!');
        $long = PcreAttemptSteps::steps($counted, 'aaaaaa!');
        $this->assertGreaterThan(8 * $short, $long, 'Oracle: the engine goes exponential.');

        $analysis = Regex::create(['cache' => null])->redos('/(?:(?:(?=a)+){2}a)*b/');

        $this->assertFalse($analysis->isProvenSafe());
        $this->assertSame(RedosSeverity::Critical, $analysis->severity);
    }

    /**
     * "[[:<:]]" is "\b(?=\w)": its lookahead reads a word character, under
     * the options in force, as the one written out does. Read as no
     * character at all, it never held, and the proof found no witness past
     * a loop of spaces before it. The engine, 64, 1,024 then 16,384 steps
     * on 4, 8 then 12 spaces and "!", gives up on the witness.
     */
    #[Test]
    public function test_the_start_of_a_word_looks_at_a_word_character(): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)(?: | )*[[:<:]]/');
        $this->assertGreaterThan(8 * PcreAttemptSteps::steps($counted, '    !'), PcreAttemptSteps::steps($counted, '        !'), 'Oracle: the engine goes exponential.');
        $this->assertFalse(@preg_match('/(?: | )*[[:<:]]/', str_repeat(' ', 40).'!'), 'Oracle: the engine gives up.');

        $analysis = Regex::create(['cache' => null])->redos('/(?: | )*[[:<:]]/', new RedosOptions(RedosMode::Confirmed));

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity);
        $this->assertTrue($analysis->replayed);
    }
}
