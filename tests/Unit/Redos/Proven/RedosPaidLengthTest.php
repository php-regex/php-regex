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
 * The repetitions a witness costs from are those PHP pays from at its
 * default limits: none is said where it stops at its recursion limit, or
 * its JIT at the end of its stack, before the cost shows.
 */
final class RedosPaidLengthTest extends TestCase
{
    use PcreGates;

    /**
     * PCRE2 looks for the last character a match needs on 5,000 bytes, and
     * its JIT on 500,000. A loop that reads each character in a round of its
     * own holds a frame for each: the interpreter gives up on 5,000 bytes
     * still, and the JIT has no room for 500,001.
     */
    #[Test]
    #[DataProvider('provideExponentialTexts')]
    public function test_an_exponential_text_says_the_length_php_gives_up_from(string $pattern, string $pump, string $suffix, ?int $minRepetitions, ?int $minRepetitionsUnderJit): void
    {
        $answer = static function (string $asked, int $repetitions) use ($pump, $suffix): int {
            @preg_match($asked, str_repeat($pump, $repetitions).$suffix);

            return preg_last_error();
        };
        $interpreted = PcreInterpreter::pattern($pattern);
        if (null !== $minRepetitions) {
            $this->assertSame([\PREG_NO_ERROR, \PREG_BACKTRACK_LIMIT_ERROR], [$answer($interpreted, $minRepetitions - 1), $answer($interpreted, $minRepetitions)], 'Oracle: PHP gives up on '.$pattern.' from there on.');
        } else {
            $this->assertSame([\PREG_NO_ERROR, \PREG_NO_ERROR, \PREG_RECURSION_LIMIT_ERROR], [$answer($interpreted, 5_000), $answer($interpreted, 400_000), $answer($interpreted, intdiv(5_000_000, \strlen($pump)))], 'Oracle: it stops at its recursion limit first.');
        }

        if (self::runsTheJit()) {
            if (null !== $minRepetitionsUnderJit) {
                $this->assertSame([\PREG_NO_ERROR, \PREG_BACKTRACK_LIMIT_ERROR], [$answer($pattern, $minRepetitionsUnderJit - 1), $answer($pattern, $minRepetitionsUnderJit)], 'Oracle: so does the JIT.');
            } else {
                foreach ([5_000, 30_000, 499_998, 500_004] as $bytes) {
                    $this->assertNotSame(\PREG_BACKTRACK_LIMIT_ERROR, $answer($pattern, intdiv($bytes, \strlen($pump))), 'Oracle: the JIT gives up on '.$pattern.' on no length.');
                }
            }
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);
        $this->assertSame(['', $pump, $suffix], [$witness->prefix, $witness->pump, $witness->suffix]);
        $this->assertSame([$minRepetitions, $minRepetitionsUnderJit], [$witness->minRepetitions, $witness->minRepetitionsUnderJit], $witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string, minRepetitions: int|null, minRepetitionsUnderJit: int|null}>
     */
    public static function provideExponentialTexts(): iterable
    {
        yield 'a round for each character' => ['pattern' => '/^(?:a|[^b])+b/', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => null];
        yield 'the same, on twenty thousand characters at most' => ['pattern' => '/^(?=.{0,20000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => null];
        yield 'the same, on more than six thousand characters or a few' => ['pattern' => '/^(?!.{200,6000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 3_001, 'minRepetitionsUnderJit' => null];
        yield 'a round that reads them all' => ['pattern' => '/^(?:[^b]+)+b/', 'pump' => '!', 'suffix' => '', 'minRepetitions' => 5_000, 'minRepetitionsUnderJit' => 500_001];
        yield 'one that reads them all, from any start' => ['pattern' => '/(?:.|\s)*?;/s', 'pump' => '  ', 'suffix' => '', 'minRepetitions' => null, 'minRepetitionsUnderJit' => null];
        yield 'a pattern that turns the JIT off' => ['pattern' => '/(*NO_JIT)^(?:a|[^b])+b/', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => 2_500];
        yield 'the length of the shortest match' => ['pattern' => '/^(\s+)+;([a-z]{300})\2{7}/', 'pump' => ' ', 'suffix' => '!;', 'minRepetitions' => 2_400, 'minRepetitionsUnderJit' => 2_400];
        yield 'that length, within two thousand bytes' => ['pattern' => '/^(\s+)+;([a-z]{300})\2/', 'pump' => ' ', 'suffix' => '!;', 'minRepetitions' => 600, 'minRepetitionsUnderJit' => 600];
        yield 'that length, past five thousand' => ['pattern' => '/^(\s+)+;([a-z]{300})\2{29}/', 'pump' => ' ', 'suffix' => '!;', 'minRepetitions' => 9_000, 'minRepetitionsUnderJit' => 9_000];
    }

    /**
     * The interpreter and the JIT reject a text shorter than the shortest
     * match alike, whatever it holds.
     */
    #[Test]
    public function test_a_polynomial_text_says_the_length_of_the_shortest_match(): void
    {
        $pattern = '/^\w*\w*!(x{300})\1{7}/';
        $counted = PcreAttemptSteps::counted($pattern);
        $text = static fn (int $repetitions): string => str_repeat('0', $repetitions).'!x';
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $text(2_398), 1_000), 'Oracle: '.$pattern.' stops at once on 2,400 bytes.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $text(2_399), 1_000_000), 'Oracle: it takes a million steps on one more.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertSame('"0" x n . "!x", n >= 2399', $analysis->witness?->render());
        $this->assertSame([2_399, 2_399], [$analysis->witness->minRepetitions, $analysis->witness->minRepetitionsUnderJit]);
    }

    /**
     * Each step may read the rest of the text whole, which makes a run dear:
     * the lengths of both engines are told all the same.
     */
    #[Test]
    public function test_a_polynomial_text_of_long_reads_says_the_length_each_engine_pays_from(): void
    {
        $pattern = '/<meta\s[^>]*charset\s*=\s*(["\']?)\s*(?<charset>[a-z0-9\-]+)\s*\g1[^>]*>/is';
        $answers = static fn (string $asked, int $repetitions): array => array_map(static fn (int $repeated): int|false => PcreAttemptSteps::searchUnderLimit($asked, '<META '.str_repeat('!CHARSET=-', $repeated).'!charset', 1_000), [$repetitions - 1, $repetitions]);
        $this->assertSame([0, false], $answers(PcreInterpreter::pattern($pattern), 499_999), 'Oracle: '.$pattern.' takes a thousand steps from there on.');
        if (self::runsTheJit()) {
            $this->assertSame([0, false], $answers($pattern, 49_999), 'Oracle: so it does under the JIT, on a text ten times as short.');
        }

        $witness = (new RedosAnalyzer())->analyze($pattern)->witness;

        $this->assertSame('"<META " . "!CHARSET=-" x n . "!charset", n >= 499999 (49999 under the JIT)', $witness?->render());
        $this->assertSame([499_999, 49_999], [$witness->minRepetitions, $witness->minRepetitionsUnderJit]);
    }

    /**
     * A check of the length tries its two repeats in every way before it
     * fails: thousands of steps, on any text past the lengths it counts.
     */
    #[Test]
    #[DataProvider('provideChecksThatStopTheAttempt')]
    public function test_an_attempt_a_check_of_the_length_stops_is_no_attack(string $pattern, int $steps, string $text): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        foreach ([1, 2, 4] as $times) {
            $this->assertEqualsWithDelta($steps, PcreAttemptSteps::steps($counted, str_repeat($text, $times * 5_000)), 1, 'Oracle: '.$pattern.' takes as many steps on '.$times * 5_000 .' bytes.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $analysis->headline().' on '.($analysis->witness?->render() ?? 'no witness'));
    }

    /**
     * @return iterable<string, array{pattern: string, steps: int, text: string}>
     */
    public static function provideChecksThatStopTheAttempt(): iterable
    {
        yield 'before an exponential loop' => ['pattern' => '/^(?=.{1,64}.{1,255}$)(?:a|[^b])+b/s', 'steps' => 16_322, 'text' => 'a'];
        yield 'before a polynomial one' => ['pattern' => '/^(?=.{1,100}.{1,400}$)\w*\w*;$/s', 'steps' => 40_002, 'text' => '0'];
        yield 'of three repeats' => ['pattern' => '/^(?=.{1,30}.{1,30}.{1,30}$)\w*\w*;$/s', 'steps' => 27_002, 'text' => '0'];
        yield 'on fewer bytes than the last character is looked for on' => ['pattern' => '/^(?=.{1,4000}$)(?:a|[^b])+b/s', 'steps' => 4_001, 'text' => 'a'];
    }
}
