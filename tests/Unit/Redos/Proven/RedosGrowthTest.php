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

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An attack is told by how its steps grow, on texts past every length the
 * pattern counts: a check that reads the text once may take tens of
 * thousands of them, and a check of the length then stops the attempt.
 */
final class RedosGrowthTest extends TestCase
{
    use PcreGates;

    /**
     * The first lookahead reads the whole text once, in two steps or more
     * for each character, and the check of the length then stops the attempt
     * before its loop.
     */
    #[Test]
    #[DataProvider('provideAttemptsThatReadTheTextOnce')]
    public function test_an_attempt_that_reads_the_text_once_is_no_attack(string $pattern, string $pump, string $suffix): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $text = static fn (int $repetitions): string => str_repeat($pump, $repetitions).$suffix;
        $steps = PcreAttemptSteps::steps($counted, $text(2_500));
        $this->assertGreaterThan(10_000, $steps, 'Oracle: '.$pattern.' takes more than ten thousand steps.');
        $this->assertLessThan(2.1 * $steps, PcreAttemptSteps::steps($counted, $text(5_000)), 'Oracle: twice as many on twice the text, or as many.');
        foreach ([30, 600, 2_500] as $repetitions) {
            $this->assertSame(0, @preg_match(PcreInterpreter::pattern($pattern), $text($repetitions)), 'Oracle: PHP answers on '.$repetitions.' repetitions of '.$pattern);
        }
        if (self::runsTheJit()) {
            foreach ([30, 600, 2_500] as $repetitions) {
                $this->assertSame(0, @preg_match($pattern, $text($repetitions)), 'Oracle: so does the JIT on '.$repetitions.' repetitions of '.$pattern);
            }
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $analysis->headline().' on '.($analysis->witness?->render() ?? 'no witness'));
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string}>
     */
    public static function provideAttemptsThatReadTheTextOnce(): iterable
    {
        yield 'before an exponential loop' => ['pattern' => '/^(?=(?:(.))*+)(?=.{1,1000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => ''];
        yield 'a negative one' => ['pattern' => '/^(?!(?:a|b|\w)*+-)(?=.{1,255}$)(?:\w|[^;])+;/s', 'pump' => '00', 'suffix' => ''];
        yield 'before a polynomial one' => ['pattern' => '/^(?=((((((((((((\w))))))))))))*+)(?!.{400})\w*\w*\W/', 'pump' => '0', 'suffix' => ''];
        yield 'fifty characters looked at from each' => ['pattern' => '/^(?=(?:(?=.{50}).)*+)(?=.{1,1000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => ''];
        yield 'twenty tried from each, on the way to an exponential loop' => ['pattern' => '/^(?:.*(?:.){1,20}-|)(?=.{1,1000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => ''];
        yield 'on the way to a polynomial one' => ['pattern' => '/^(?:.*(?:.){1,20}-|)(?!.{400})\w*\w*\W/s', 'pump' => '0', 'suffix' => ''];
        yield 'sixty tried from each, fewer at the end of the text' => ['pattern' => '/^(?=.*(?:((((.))))){1,60}-|)(?!.{61})\w*\w*\W/s', 'pump' => '0', 'suffix' => ''];
        yield 'one that tries fifty lengths at each character' => ['pattern' => '/^(?=(?:.{1,50}+)*+)(?=(?:(?:.){1,50}?)*+)(?=.{1,1000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => ''];
    }

    /**
     * Two loops in a row are read again and again before a check of the
     * length stops the attempt at an exponential loop: past the characters
     * it counts, the attempt takes four times as many steps on twice the
     * text, and no more.
     */
    #[Test]
    #[DataProvider('provideQuadraticAttemptsAtAnExponentialLoop')]
    public function test_a_check_past_a_quadratic_read_leaves_no_exponential_attack(string $pattern): void
    {
        $this->assertSame(0, preg_match($pattern, str_repeat('a', 100)), 'Oracle: PHP does not try 100 characters, for they hold no "b".');
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, str_repeat('a', 100), 10_000_000), 'Oracle: where it does, the loop of '.$pattern.' is exponential on them.');
        $steps = PcreAttemptSteps::steps($counted, str_repeat('a', 1_100));
        $this->assertEqualsWithDelta(4.0, PcreAttemptSteps::steps($counted, str_repeat('a', 2_200)) / $steps, 0.5, 'Oracle: past the check, the attempt takes four times as many steps on twice the text.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline().' on '.($analysis->witness?->render() ?? 'no witness'));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideQuadraticAttemptsAtAnExponentialLoop(): iterable
    {
        yield 'on the way' => ['pattern' => '/^(?:\w*\w*!)?(?=.{1,1000}$)(?:a|[^b])+b/s'];
        yield 'in a lookahead' => ['pattern' => '/^(?=(?:\w*\w*!)?)(?=.{1,1000}$)(?:a|[^b])+b/s'];
    }

    /**
     * A check of the length stands before the loop, or lets it be read
     * another way: PHP gives up on 64 repetitions or fewer all the same,
     * past every character the check counts.
     */
    #[Test]
    #[DataProvider('provideExponentialLoopsPastACheck')]
    public function test_an_exponential_loop_past_a_check_of_the_length_keeps_its_proof(string $pattern, string $prefix, string $pump, string $suffix): void
    {
        $text = static fn (int $repetitions): string => $prefix.str_repeat($pump, $repetitions).$suffix;
        $counted = PcreAttemptSteps::counted($pattern);
        $steps = PcreAttemptSteps::steps($counted, $text(8));
        $this->assertGreaterThan(3 * $steps, PcreAttemptSteps::steps($counted, $text(10)), 'Oracle: two repetitions more take more than three times as many steps.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $text(64), 1_000_000), 'Oracle: PHP gives up on 64 repetitions.');
        if (self::runsTheJit()) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit($pattern, $text(64), 1_000_000), 'Oracle: so it does under the JIT.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), (string) $analysis->witness?->build(64), 1_000_000), 'PHP gives up on the witness.');
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string}>
     */
    public static function provideExponentialLoopsPastACheck(): iterable
    {
        yield 'a branch besides the check' => ['pattern' => '/^(?:b|(?=.{40}))(?:a*b*c*)*!/', 'prefix' => 'b', 'pump' => 'a', 'suffix' => '"!'];
        yield 'the check first' => ['pattern' => '/^(?:(?=.{20})|b)(?:a*b*c*)*!/s', 'prefix' => 'b', 'pump' => 'a', 'suffix' => '"!'];
        yield 'an empty branch in the check' => ['pattern' => '/^(?=\w{50}|)(?:a*b*c*)*;/', 'prefix' => '', 'pump' => 'a', 'suffix' => '!;'];
        yield 'an empty branch besides the check' => ['pattern' => '/^(?:(?=\w{50})|)(?:a*b*c*)*!/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '"!'];
        yield 'a check after the loop' => ['pattern' => '/^(?:a*b*c*)*(?=.{30,})!/', 'prefix' => '', 'pump' => 'a', 'suffix' => '!!'];
    }

    /**
     * The text has to hold what the check counts, and its witness ends with
     * that many characters: a text twice as long is one whose whole length
     * is, these included.
     */
    #[Test]
    #[DataProvider('provideQuadraticLoopsPastACheck')]
    public function test_a_quadratic_loop_past_a_check_of_the_length_keeps_its_proof(string $pattern, string $prefix, string $pump): void
    {
        $text = static fn (int $repetitions): string => $prefix.str_repeat($pump, $repetitions);
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1)).'A';
        $steps = PcreAttemptSteps::steps($counted, $text(400));
        $this->assertEqualsWithDelta(4.0, PcreAttemptSteps::steps($counted, $text(800)) / $steps, 0.1, 'Oracle: the attempt takes four times as many steps on twice the text.');
        $this->assertEqualsWithDelta(16.0, PcreAttemptSteps::steps($counted, $text(1_600)) / $steps, 0.5, 'Oracle: sixteen times on four times the text.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2], [$analysis->proof, $analysis->complexity, $analysis->degree], $analysis->headline());
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertStringEndsWith(str_repeat('!', 30), $analysis->witness->build(1), 'The witness holds what the check counts.');
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string}>
     */
    public static function provideQuadraticLoopsPastACheck(): iterable
    {
        yield 'thirty characters at least' => ['pattern' => '/^(?=.{30,})[^<>]+.*>/s', 'prefix' => '', 'pump' => '!'];
        yield 'fifty characters' => ['pattern' => '/^(?=.{50})[^b;]+.*;/s', 'prefix' => '', 'pump' => '!'];
        yield 'after a literal' => ['pattern' => '/x(?=.{50})[^b;]*[^b;]*;/', 'prefix' => 'x', 'pump' => '!'];
        yield 'anywhere' => ['pattern' => '/(?=.{30})[^<>]+.*>/s', 'prefix' => '', 'pump' => '!'];
    }

    /**
     * The counts of the pattern read a text in a million ways, which the
     * attempt never takes: it stops at the first character that is no blank.
     */
    #[Test]
    #[DataProvider('provideQuadraticTrims')]
    public function test_a_quadratic_trim_before_many_counts_is_proven(string $pattern): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $text = static fn (int $repetitions): string => str_repeat(' ', $repetitions).'!@.';
        $steps = PcreAttemptSteps::steps($counted, $text(400));
        $this->assertGreaterThan(3 * $steps, PcreAttemptSteps::steps($counted, $text(800)), 'Oracle: '.$pattern.' takes about four times as many steps on twice the text.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $text(1_500), 1_000_000), 'Oracle: PHP gives up on 1,500 blanks.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2], [$analysis->proof, $analysis->complexity, $analysis->degree], $analysis->headline());
        $this->assertSame(' ', $analysis->witness?->pump);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideQuadraticTrims(): iterable
    {
        yield 'two counts' => ['pattern' => '/^\s*\s*(?=\S*$)\w{1,64}@\w{1,64}$/'];
        yield 'three counts' => ['pattern' => '/^\s*\s*(?=\S*$)\w{1,64}@\w{1,255}\.\w{1,63}$/'];
        yield 'a count of counts' => ['pattern' => '/^\s*\s*(?=\S*$)[a-z\d-]{1,63}(?:\.[a-z\d-]{1,63}){1,3}$/i'];
    }

    /**
     * Two loops within a few characters, and counts that take hundreds of
     * thousands of steps past three hundred, the same on any longer text:
     * they are more than two loops would take on it, and no loop takes them.
     */
    #[Test]
    #[DataProvider('provideCountsReadPastAShortText')]
    public function test_steps_that_stay_the_same_on_a_longer_text_are_no_attack(string $pattern, string $suffix): void
    {
        $steps = array_map(static fn (int $length): int => PcreAttemptSteps::steps(PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1)), str_repeat('0', $length).$suffix), [600, 2_000, 8_000]);
        $this->assertSame([$steps[0], $steps[0]], [$steps[1], $steps[2]], 'Oracle: the attempt takes as many steps on a longer text.');
        $this->assertGreaterThan(100_000, $steps[0], 'Oracle: and it takes many.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $analysis->headline().' on '.($analysis->witness?->render() ?? 'no witness'));
    }

    /**
     * @return iterable<string, array{pattern: string, suffix: string}>
     */
    public static function provideCountsReadPastAShortText(): iterable
    {
        yield 'two loops' => ['pattern' => '/^(?=.{300}[^b]{0,60}[^b]{0,60}[^b]{0,60}!|)(?=.{1,40}$)\w*\w*!/s', 'suffix' => '"!'];
        yield 'three loops' => ['pattern' => '/^(?=.{300}[^b]{0,60}[^b]{0,60}[^b]{0,60}!|)(?=.{1,60}$)\d*\d*\d*!/s', 'suffix' => '"!'];
        yield 'two loops before a letter the text ends on' => ['pattern' => '/^(?=.{300}[^b]{0,60}[^b]{0,60}[^b]{0,60}!|)(?=.{1,40}$)\w*\w*b/s', 'suffix' => '!b'];
    }

    /**
     * Three loops in a row take more steps on forty characters than PHP
     * allows by default. The loop past them doubles the steps on top of
     * these: PHP gives up on it within the forty characters.
     */
    #[Test]
    public function test_an_exponential_loop_past_three_in_a_row_is_proven(): void
    {
        $pattern = '/^(?=.{40}|b)(\w)*(\w)*(\w)*(?:a|[^b])+!/s';
        $text = static fn (int $repetitions): string => 'b'.str_repeat('aa', $repetitions).'b!';
        $interpreted = PcreInterpreter::pattern($pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $steps = PcreAttemptSteps::steps($counted, 'b'.str_repeat('0', 40).'b!');
        $this->assertGreaterThan(4 * $steps, PcreAttemptSteps::steps($counted, 'b'.str_repeat('0', 80).'b!'), 'Oracle: the three loops alone take more than four times as many steps on twice the text.');
        foreach ([30, 64, 2_500] as $repetitions) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit($interpreted, $text($repetitions), 1_000_000), 'Oracle: PHP gives up on '.$repetitions.' repetitions.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertSame($text(400), $analysis->witness?->build(400));
    }
}
