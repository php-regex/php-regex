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

use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\NoRepetitions;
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
 * default limits: the number is not known where it stops at its recursion
 * limit, or its JIT at the end of its stack, or was not asked at them.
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
                foreach ([64, 1_944, 5_000, 30_000, 499_998, 500_004] as $bytes) {
                    $this->assertNotSame(\PREG_BACKTRACK_LIMIT_ERROR, $answer($pattern, intdiv($bytes, \strlen($pump))), 'Oracle: the JIT gives up on '.$pattern.' on no length.');
                }
            }
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);
        $this->assertSame(['', $pump, $suffix], [$witness->prefix, $witness->pump, $witness->suffix]);
        $this->assertSame([$minRepetitions, self::runsTheJit() || str_contains($pattern, '(*NO_JIT)') ? $minRepetitionsUnderJit : null], [$witness->minRepetitions, $witness->minRepetitionsUnderJit], $witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string, minRepetitions: int|null, minRepetitionsUnderJit: int|null}>
     */
    public static function provideExponentialTexts(): iterable
    {
        yield 'a round for each character' => ['pattern' => '/^(?:a|[^b])+b/', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => null];
        yield 'the same, on twenty thousand characters at most' => ['pattern' => '/^(?=.{0,20000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => null];
        yield 'the same, on more than six thousand characters or a few' => ['pattern' => '/^(?!.{200,6000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 3_001, 'minRepetitionsUnderJit' => null];
        // Each step may read 500,000 characters: too many to ask as many
        // steps as PHP allows, and as many as are asked give up.
        yield 'a round that reads them all' => ['pattern' => '/^(?:[^b]+)+b/', 'pump' => '!', 'suffix' => '', 'minRepetitions' => 5_000, 'minRepetitionsUnderJit' => 500_001];
        yield 'a run before the rounds that read them all' => ['pattern' => '/^[^>]*(\w+\s?)*>/', 'pump' => '0', 'suffix' => '', 'minRepetitions' => 5_000, 'minRepetitionsUnderJit' => 500_001];
        yield 'a run before the rounds, and one in them' => ['pattern' => '/^[^>]*(\w+)*>/', 'pump' => '0', 'suffix' => '', 'minRepetitions' => 5_000, 'minRepetitionsUnderJit' => 500_001];
        yield 'one that reads them all, from any start' => ['pattern' => '/(?:.|\s)*?;/s', 'pump' => '  ', 'suffix' => '', 'minRepetitions' => null, 'minRepetitionsUnderJit' => null];
        yield 'a pattern that turns the JIT off' => ['pattern' => '/(*NO_JIT)^(?:a|[^b])+b/', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => 2_500];
        yield 'the length of the shortest match' => ['pattern' => '/^(\s+)+;([a-z]{300})\2{7}/', 'pump' => ' ', 'suffix' => '!;', 'minRepetitions' => 2_400, 'minRepetitionsUnderJit' => 2_400];
        yield 'that length, within two thousand bytes' => ['pattern' => '/^(\s+)+;([a-z]{300})\2/', 'pump' => ' ', 'suffix' => '!;', 'minRepetitions' => 600, 'minRepetitionsUnderJit' => 600];
        yield 'that length, of a round for each character' => ['pattern' => '/^(?:\s|\s)+;([a-z]{300})\1{9}/', 'pump' => '  ', 'suffix' => '!;', 'minRepetitions' => 1_500, 'minRepetitionsUnderJit' => 1_500];
        yield 'that length, near five thousand' => ['pattern' => '/^(\s+)+;([a-z]{833})\2{5}/', 'pump' => ' ', 'suffix' => '!;', 'minRepetitions' => 4_998, 'minRepetitionsUnderJit' => 4_998];
        yield 'that length, beside a possessive run' => ['pattern' => '/^(?:1++|\d)+(x{300})\1(y{200})\2/', 'pump' => '101', 'suffix' => '!y', 'minRepetitions' => 333, 'minRepetitionsUnderJit' => 333];
        yield 'that length, in six groups the JIT keeps for each round' => ['pattern' => '/^((((((\s|\s))))))+;([a-z]{324})\7{5}/', 'pump' => '  ', 'suffix' => '!;', 'minRepetitions' => 972, 'minRepetitionsUnderJit' => null];
        yield 'dead branches, which the JIT has no room for' => ['pattern' => '/^(?:'.str_repeat('\Az|', 120).'a|[^;])+;/', 'pump' => 'aa', 'suffix' => '', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => null];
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
        $jit = self::runsTheJit();
        $this->assertSame('"0" x n . "!x", n >= 2399'.($jit ? '' : ' (the JIT was not asked)'), $analysis->witness?->render());
        $this->assertSame([2_399, $jit ? 2_399 : null], [$analysis->witness->minRepetitions, $analysis->witness->minRepetitionsUnderJit]);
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

        $jit = self::runsTheJit();
        $this->assertSame('"<META " . "!CHARSET=-" x n . "!charset", n >= 499999 '.($jit ? '(49999 under the JIT)' : '(the JIT was not asked)'), $witness?->render());
        $this->assertSame([499_999, $jit ? 49_999 : null], [$witness->minRepetitions, $witness->minRepetitionsUnderJit]);
    }

    /**
     * The interpreter keeps a frame for each group of each round. PHP stops
     * at its recursion limit on any text without the character a match ends
     * on: PCRE2 rejects those of fewer than 5,000 bytes. No question shows
     * that it does on every length, and no length is said.
     */
    #[Test]
    public function test_a_round_through_many_groups_costs_on_no_length(): void
    {
        $pattern = '/^'.str_repeat('(', 21).'a|[^b]'.str_repeat(')', 21).'+b/';
        $answers = static fn (string $asked): array => array_map(static function (int $repetitions) use ($asked): int {
            @preg_match($asked, str_repeat('aa', $repetitions));

            return preg_last_error();
        }, [64, 2_499, 2_500, 250_001]);
        $this->assertSame([\PREG_NO_ERROR, \PREG_NO_ERROR, \PREG_RECURSION_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR], $answers(PcreInterpreter::pattern($pattern)), 'Oracle: '.$pattern.' never gets to the backtrack limit.');
        if (self::runsTheJit()) {
            $this->assertSame([\PREG_NO_ERROR, \PREG_NO_ERROR, \PREG_NO_ERROR, \PREG_JIT_STACKLIMIT_ERROR], $answers($pattern), 'Oracle: nor does it under the JIT.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);
        $this->assertSame([null, null], [$witness->minRepetitions, $witness->minRepetitionsUnderJit], $witness->render());
        $this->assertSame([NoRepetitions::NotKnown, self::runsTheJit() ? NoRepetitions::NotKnown : NoRepetitions::NotAsked], [$witness->noRepetitions, $witness->noRepetitionsUnderJit]);
        $this->assertSame('"aa" x n, n not known'.(self::runsTheJit() ? '' : ' without the JIT, which was not asked'), $witness->render());
    }

    /**
     * What the JIT keeps for a round is not what the interpreter does, and
     * it looks for the character a match ends on up to the 500,001st byte of
     * the text, whatever the attempt read before.
     */
    #[Test]
    #[DataProvider('providePolynomialTexts')]
    public function test_a_polynomial_text_says_the_length_each_engine_pays_from(string $pattern, string $text, int $minRepetitions, int $paidUnderJit, bool $isKnownUnderJit): void
    {
        [$prefix, $pump] = explode('|', $text);
        $answers = static fn (string $asked, int ...$repetitions): array => array_map(static fn (int $repeated): int|false => PcreAttemptSteps::searchUnderLimit($asked, $prefix.str_repeat($pump, $repeated), 64), $repetitions);
        if (0 === $minRepetitions) {
            $this->assertSame([false, false], $answers(PcreInterpreter::pattern($pattern), 64, 2_000), 'Oracle: '.$pattern.' takes more than 64 steps on as many pumps, and on more.');
        } else {
            $this->assertSame([0, false], $answers(PcreInterpreter::pattern($pattern), $minRepetitions - 1, $minRepetitions), 'Oracle: '.$pattern.' takes more than 64 steps from there on.');
        }

        if (self::runsTheJit()) {
            $this->assertSame([0, false], $answers($pattern, $paidUnderJit - 1, $paidUnderJit), 'Oracle: and under the JIT from there on.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertSame($text, implode('', [$analysis->witness?->prefix, '|', $analysis->witness?->pump, $analysis->witness?->suffix]));
        $this->assertSame([$minRepetitions, self::runsTheJit() && $isKnownUnderJit ? $paidUnderJit : null], [$analysis->witness?->minRepetitions, $analysis->witness?->minRepetitionsUnderJit], (string) $analysis->witness?->render());
        if (null === $analysis->witness?->minRepetitionsUnderJit) {
            $this->assertSame(self::runsTheJit() ? NoRepetitions::NotKnown : NoRepetitions::NotAsked, $analysis->witness?->noRepetitionsUnderJit);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, text: string, minRepetitions: int, paidUnderJit: int, isKnownUnderJit: bool}>
     */
    public static function providePolynomialTexts(): iterable
    {
        // Twelve thousand rounds, of steps that may each read 500,000
        // characters: too many to ask whether the stack holds them all.
        yield 'a round for each forty characters' => ['pattern' => '/^(?:[^;]{40})+[^;]+;/', 'text' => '|'.str_repeat('!', 40), 'minRepetitions' => 125, 'paidUnderJit' => 12_501, 'isKnownUnderJit' => false];
        // Its degree shows on fewer steps than on three hundred characters a
        // repetition.
        yield 'after a run of three hundred characters' => ['pattern' => '/^\w*\w{300}[^<>]+.*>/s', 'text' => str_repeat('0', 301).'|0', 'minRepetitions' => 4_699, 'paidUnderJit' => 499_700, 'isKnownUnderJit' => true];
        yield 'after a prefix of 3,200 bytes' => ['pattern' => '/^\x{1F600}{800}[^b]*[^b]*b/u', 'text' => str_repeat("\u{1F600}", 800).'|!', 'minRepetitions' => 1_800, 'paidUnderJit' => 496_801, 'isKnownUnderJit' => true];
        yield 'after a prefix of 5,000 bytes' => ['pattern' => '/^\x{1F600}{1250}[^b]*[^b]*b/u', 'text' => str_repeat("\u{1F600}", 1_250).'|!', 'minRepetitions' => 0, 'paidUnderJit' => 495_001, 'isKnownUnderJit' => true];
    }

    /**
     * "\R" is an atomic group to PCRE2, and "\R*" a loop round it: some
     * releases of its JIT are out of their stack on 500,001 bytes, others
     * pay. The number is what the running one answers.
     */
    #[Test]
    public function test_the_number_of_the_jit_is_the_one_of_the_running_release(): void
    {
        $pattern = '/^\R*[^;]*;/';
        $answers = array_map(static fn (int $repetitions): int|false => PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), str_repeat("\r\n", $repetitions), 1_000), [2_499, 2_500]);
        $this->assertSame([0, false], $answers, 'Oracle: '.$pattern.' takes a thousand steps from 5,000 bytes on.');
        $underJit = NoRepetitions::NotAsked;
        if (self::runsTheJit()) {
            $answers = array_map(static function (int $repetitions) use ($pattern): int {
                PcreAttemptSteps::searchUnderLimit($pattern, str_repeat("\r\n", $repetitions), 1_000);

                return preg_last_error();
            }, [250_000, 250_001]);
            $this->assertSame(\PREG_NO_ERROR, $answers[0], 'Oracle: the JIT looks for the ";" on 500,000 bytes.');
            $this->assertContains($answers[1], [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR], 'Oracle: and not on two more.');
            $underJit = \PREG_BACKTRACK_LIMIT_ERROR === $answers[1] ? 250_001 : NoRepetitions::NotKnown;
        }

        $witness = (new RedosAnalyzer())->analyze($pattern)->witness;

        $this->assertInstanceOf(RedosWitness::class, $witness);
        $this->assertSame(['', "\r\n", '', 2_500], [$witness->prefix, $witness->pump, $witness->suffix, $witness->minRepetitions]);
        $this->assertSame($underJit, $witness->minRepetitionsUnderJit ?? $witness->noRepetitionsUnderJit);
    }

    /**
     * The JIT of another release than the running one, and one that is
     * turned off, is not asked: the number is not said, and the sentence
     * says why.
     */
    #[Test]
    #[DataProvider('provideEnginesNotAsked')]
    public function test_a_jit_that_is_not_asked_has_no_number(string $setting, string $release): void
    {
        $pattern = '/^<[\w-]+[^>]*>/';
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertSame([0, false], [PcreAttemptSteps::searchUnderLimit($interpreted, '<'.str_repeat('-', 4_998), 1_000), PcreAttemptSteps::searchUnderLimit($interpreted, '<'.str_repeat('-', 4_999), 1_000)], 'Oracle: the interpreter pays from 5,000 bytes on.');
        $previous = \ini_get('pcre.jit');

        try {
            ini_set('pcre.jit', $setting);
            $witness = (new RedosAnalyzer(RegexParser::create(['pcre_version' => $release, 'cache' => null])))->analyze($pattern)->witness;
        } finally {
            ini_set('pcre.jit', false === $previous ? '1' : $previous);
        }

        $this->assertSame('"<" . "-" x n, n >= 4999 (the JIT was not asked)', $witness?->render());
        $this->assertSame([4_999, null, NoRepetitions::NotAsked], [$witness->minRepetitions, $witness->minRepetitionsUnderJit, $witness->noRepetitionsUnderJit]);
    }

    /**
     * @return iterable<string, array{setting: string, release: string}>
     */
    public static function provideEnginesNotAsked(): iterable
    {
        yield 'turned off' => ['setting' => '0', 'release' => \PCRE_VERSION];
        yield 'of an older release' => ['setting' => '1', 'release' => '10.38'];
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
