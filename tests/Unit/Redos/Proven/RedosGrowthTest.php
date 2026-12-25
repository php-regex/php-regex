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
     * Three loops in a row may take more steps on forty characters than PHP
     * allows by default. No such number is asked, which would spend what the
     * proof has left: the loop past them is not known to be exponential, and
     * the three keep the attack they are.
     */
    #[Test]
    public function test_an_attempt_that_may_take_more_than_php_allows_keeps_its_polynomial_proof(): void
    {
        $pattern = '/^(?=.{40}|b)(\w)*(\w)*(\w)*(?:a|[^b])+!/s';
        $text = static fn (int $repetitions): string => 'b'.str_repeat('0', $repetitions).'b!';
        $counted = PcreAttemptSteps::counted($pattern);
        $steps = PcreAttemptSteps::steps($counted, $text(40));
        $this->assertGreaterThan(4 * $steps, PcreAttemptSteps::steps($counted, $text(80)), 'Oracle: more than four times as many steps on twice the text.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $text(400), 1_000_000), 'Oracle: PHP gives up on 400 digits.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertSame($text(400), $analysis->witness?->build(400));
    }
}
