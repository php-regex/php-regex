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
 * the same place twice. A loop that reads past a variable count of them is
 * another matter (see below). "[[:<:]]" and "[[:>:]]" are PCRE2's "\b(?=\w)" and
 * "\b(?<=\w)", read so.
 *
 * Engine, PHP 8.4 with PCRE2 10.49 (and 10.44), the JIT and the start
 * optimizations off, the most steps an attempt takes on 8, 1,000 then
 * 2,000 units then "!": 7, 7 then 7 for "(?:\b(?<=\w){2,3})+?" and "(?:[[:>:]]{2,3})+?" on
 * "x", 6, 6 then 6 for "(\b(?=\w){2} +)*a" and "([[:<:]]{2} +)*a" on
 * "x ": the lookahead wants a word character where " +" reads a space, and
 * no iteration of the loop matches. Each finds nothing in 16,000 spaces in
 * under a millisecond.
 */
final class RedosRepeatedAssertionTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * A count of assertions is read by the proof: its copies stand one
     * after the other, "(?:(?=a){2}a)*b" as "(?:(?=a)(?=a)a)*b", 16, 22
     * then 28 steps on 4, 6 then 8 "a" and "!", and each optional copy is
     * one more way on at the same place.
     *
     * @return iterable<string, array{pattern: string, unit: string}>
     */
    public static function provideRepeatsOfAssertions(): iterable
    {
        yield 'a variable count of a lookbehind in a lazy loop' => ['pattern' => '/(?:\b(?<=\w){2,3})+?/', 'unit' => 'x'];
        yield 'an exact count of a lookahead before a run of spaces in a loop' => ['pattern' => '/(\b(?=\w){2} +)*a/', 'unit' => 'x '];
        yield 'a variable count of an end of word in a lazy loop' => ['pattern' => '/(?:[[:>:]]{2,3})+?/', 'unit' => 'x'];
        yield 'an exact count of a start of word before a run of spaces in a loop' => ['pattern' => '/([[:<:]]{2} +)*a/', 'unit' => 'x '];
        // 10, 10 then 10 steps: one iteration, after the word.
        yield 'an exact count of a lookahead of any character before a run of spaces in a loop' => ['pattern' => '/(\b(?=.){2} +)*a/', 'unit' => 'x '];
        yield 'an exact count of a lookahead before the letter it tests in a loop' => ['pattern' => '/(?:(?=a){2}a)*b/', 'unit' => 'a'];
        yield 'a group of a lookahead repeated once or more in a loop' => ['pattern' => '/(?:(?:(?=a))+a)*b/', 'unit' => 'a'];
        yield 'a group of a lookahead repeated twice or more in a loop' => ['pattern' => '/(?:(?:(?=a)){2,}a)*b/', 'unit' => 'a'];
    }

    #[Test]
    #[DataProvider('provideRepeatsOfAssertions')]
    public function test_a_repeat_of_assertions_is_not_critical(string $pattern, string $unit): void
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
        $this->assertSame(RedosProof::Proven, $analysis->proof);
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
     * A variable count of assertions in a loop that reads past them gives
     * each iteration as many ways through as the count has copies to try
     * or leave, all at one place: the loop splits its run in that many
     * ways. PCRE2 reads a lookaround repeated without bound as repeated
     * once more than its minimum, "(?=a)+" as "(?=a){1,2}": the most steps
     * an attempt takes on 4 then 8 "a" and "!" are 94 then 1,534 for
     * "(?:(?=a)+a)*b" as for "(?:(?=a){1,2}a)*b", 109 then 1,789 for
     * "(?:(?=a){2,}a)*b" as for "(?:(?=a){2,3}a)*b", 95 then 1,535 for
     * "(?:(?=a)?a)*b", 445 then 36,085 for "(?:(?=a){0,2}a)*b", three
     * ways, 126 then 2,046 for "(?:(?:(?=a))*a)*b"; PCRE2 10.40, 10.44 and
     * 10.49 alike. Two branches that read nothing and hold at one place
     * are two ways through too.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideCountsOfAssertionsInALoopThatReads(): iterable
    {
        yield 'a lookahead repeated twice or more' => ['pattern' => '/(?:(?=a){2,}a)*b/'];
        yield 'a lookahead repeated once or more' => ['pattern' => '/(?:(?=a)+a)*b/'];
        yield 'an optional lookahead' => ['pattern' => '/(?:(?=a)?a)*b/'];
        yield 'a lookahead repeated once or twice' => ['pattern' => '/(?:(?=a){1,2}a)*b/'];
        yield 'a lookahead repeated up to twice' => ['pattern' => '/(?:(?=a){0,2}a)*b/'];
        yield 'a group of a lookahead repeated any number of times' => ['pattern' => '/(?:(?:(?=a))*a)*b/'];
        yield 'two lookaheads that hold at one place' => ['pattern' => '/(?:(?:(?=a)|(?=\w))a)*b/'];
    }

    #[Test]
    #[DataProvider('provideCountsOfAssertionsInALoopThatReads')]
    public function test_a_count_of_assertions_in_a_loop_that_reads_is_critical(string $pattern): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $short = PcreAttemptSteps::steps($counted, 'aaaa!');
        $long = PcreAttemptSteps::steps($counted, 'aaaaaaaa!');
        $this->assertGreaterThan(8 * $short, $long, 'Oracle: the engine goes exponential.');

        $analysis = Regex::create(['cache' => null])->redos($pattern, new RedosOptions(RedosMode::Confirmed));

        $this->assertFalse($analysis->isProvenSafe());
        $this->assertSame(RedosSeverity::Critical, $analysis->severity);
        if (null !== $analysis->witness) {
            $this->assertTrue($analysis->replayed, 'The witness makes the engine give up.');
        }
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
