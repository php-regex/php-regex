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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\PreparedPattern;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The first draws of a sample are checked where they start under the
 * caller's limits, as preg_match() runs them. Refused there, they are
 * searched at their other starts, and what those starts read is counted:
 * a pattern whose every step reads a long run again cost the cube of the
 * length asked for.
 */
final class OwedDrawsSearchTest extends TestCase
{
    /**
     * Each start of "a+[a-z]*+xz" takes a step for each letter "a+" gives
     * back, and "[a-z]*+" reads the rest again: the engine never gives up,
     * and the starts of 6,000 letters read thirty-six billion characters.
     * Four times the length took fifty times as long.
     */
    #[Test]
    public function test_a_refusal_does_not_cost_the_cube_of_its_length(): void
    {
        $pattern = '/a+[a-z]*+xz/';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 500).'xz'));
        $this->assertSame(\PREG_NO_ERROR, preg_last_error());

        $refusal = static function (int $length) use ($pattern): string {
            try {
                return 'A sample was given: '.(new SampleGenerator(seed: 1))->generate($pattern, $length, $length);
            } catch (SampleGenerationException $exception) {
                return $exception->getMessage();
            }
        };
        $this->assertStringStartsWith('No sample matching '.$pattern, $refusal(1500));

        $seconds = CpuClock::leastInTurn([
            1500 => static function () use ($refusal): void {
                $refusal(1500);
            },
            6000 => static function () use ($refusal): void {
                $refusal(6000);
            },
        ], 1);

        $this->assertLessThan(16 * $seconds[1500], $seconds[6000], \sprintf('%.3f s to refuse 1,500 bytes, %.3f s to refuse 6,000', $seconds[1500], $seconds[6000]));
    }

    /**
     * Each start asked about alone reads the pattern again before it is
     * run: sixty thousand bytes of a comment made a refusal of 0.1 s take
     * eleven.
     */
    #[Test]
    public function test_a_refusal_does_not_cost_the_length_of_the_pattern_at_each_start(): void
    {
        $pattern = static fn (int $length): string => '/a+[a-z]*+xz(?#'.str_repeat('w', $length).')/';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern(16000)), str_repeat('a', 500).'xz'));
        $this->assertSame(\PREG_NO_ERROR, preg_last_error());

        $refuse = static function (string $pattern): void {
            try {
                (new SampleGenerator(seed: 1))->generate($pattern, 2000, 2000);
                self::fail('A sample was given.');
            } catch (SampleGenerationException) {
            }
        };
        $seconds = CpuClock::leastInTurn([
            1 => static function () use ($refuse, $pattern): void {
                $refuse($pattern(1));
            },
            16000 => static function () use ($refuse, $pattern): void {
                $refuse($pattern(16000));
            },
        ], 1);

        $this->assertLessThan(8 * $seconds[1], $seconds[16000], \sprintf('%.3f s with a comment of one byte, %.3f s with one of 16,000', $seconds[1], $seconds[16000]));
    }

    /**
     * A match with no text around it is checked as the draw it is part of:
     * a pattern that ends with a boundary costs what it does without one.
     */
    #[Test]
    public function test_a_match_without_its_boundary_is_checked_under_the_steps_of_the_draw(): void
    {
        $pattern = static fn (string $boundary): string => '/^(?!.*xa)b{2000}(?:a|a){18}x'.$boundary.'(*F)/';
        foreach (['\B', ''] as $boundary) {
            $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern($boundary)), str_repeat('b', 2000).str_repeat('a', 18).'x'));
            $this->assertSame(\PREG_NO_ERROR, preg_last_error());
        }

        $refuse = static function (string $pattern): void {
            try {
                (new SampleGenerator(seed: 1))->generate($pattern, 2019, 2023);
                self::fail('A sample was given.');
            } catch (SampleGenerationException) {
            }
        };
        $seconds = CpuClock::leastInTurn([
            '' => static function () use ($refuse, $pattern): void {
                $refuse($pattern(''));
            },
            '\B' => static function () use ($refuse, $pattern): void {
                $refuse($pattern('\B'));
            },
        ], 1);

        $this->assertLessThan(5 * $seconds[''], $seconds['\B'], \sprintf('%.3f s with no boundary, %.3f s with one', $seconds[''], $seconds['\B']));
    }

    /**
     * What the other starts read is counted, and no sample is lost for it:
     * each row matches from a start past the first alone, on the draw it
     * is owed, whatever that start or those before it cost.
     */
    #[Test]
    #[DataProvider('provideSamplesThatMatchPastTheirStart')]
    public function test_a_sample_that_matches_past_its_start_is_still_given(string $pattern, int $length, string $sample): void
    {
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $sample));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern).'A', $sample));

        for ($seed = 1; $seed <= 2; $seed++) {
            $drawn = (new SampleGenerator(seed: $seed))->generate($pattern, $length, $length);

            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $drawn), 'Seed '.$seed);
            $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern).'A', $drawn), 'Seed '.$seed);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, sample: string}>
     */
    public static function provideSamplesThatMatchPastTheirStart(): iterable
    {
        yield 'a start that takes two steps for each of its bytes' => [
            'pattern' => '/(?<=x)(?:a|b)+$/',
            'length' => 30001,
            'sample' => 'x'.str_repeat('a', 30000),
        ];
        yield 'the same in characters of two bytes' => [
            'pattern' => '/(?<=é)(?:à|è)+$/u',
            'length' => 6001,
            'sample' => 'é'.str_repeat('à', 6000),
        ];
        yield 'after two hundred starts refused at once' => [
            'pattern' => '/(?<=x{200}(?=[ab]))(?:a|b)+$/',
            'length' => 20200,
            'sample' => str_repeat('x', 200).str_repeat('b', 20000),
        ];
        yield 'after starts that take thirty steps each' => [
            'pattern' => '/(?<=(?:c|d){60})(?:(?:c|d){15}z|(?:a|b)+$)/',
            'length' => 3060,
            'sample' => str_repeat('cd', 30).str_repeat('b', 3000),
        ];
        yield 'a verb that ends the search past it, not met before the sample' => [
            'pattern' => '/(?<=x)(?:a|b)+(?:y(*COMMIT)z)?$/',
            'length' => 9001,
            'sample' => 'x'.str_repeat('a', 9000),
        ];
        yield 'a verb that moves the search, not met before the sample' => [
            'pattern' => '/y(*SKIP)(*FAIL)|(?<=x)(?:a|b)+$/',
            'length' => 9001,
            'sample' => 'x'.str_repeat('a', 9000),
        ];
    }

    /**
     * A match that starts past letters which each read the square of their
     * run is given too: the starts that take few steps are tried first,
     * wherever they stand, and the one the match was drawn at before the
     * string is refused. Seed 1 draws the second branch.
     */
    #[Test]
    #[DataProvider('provideSamplesPastStartsThatReadALongRun')]
    public function test_a_sample_past_starts_that_read_a_long_run_is_still_given(string $pattern, string $match): void
    {
        $sample = (new SampleGenerator(seed: 1))->generate($pattern);

        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $sample, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame([1200, str_repeat('a', 1200)], [$matches[0][1] ?? null, substr($sample, 0, 1200)]);
        $this->assertMatchesRegularExpression($match, substr($sample, 1200));
    }

    /**
     * @return iterable<string, array{pattern: string, match: string}>
     */
    public static function provideSamplesPastStartsThatReadALongRun(): iterable
    {
        yield 'a match of two steps' => ['pattern' => '/a+[a-z]*+Q|(?<=a{1200})xz/', 'match' => '/^xz$/D'];
        yield 'a match of two steps, and a verb that ends the search' => ['pattern' => '/(?:a+[a-z]*+Q|(?<=a{1200})xz)(*COMMIT)/', 'match' => '/^xz$/D'];
        yield 'a match that takes steps for each byte' => ['pattern' => '/a+[a-z]*+Q|(?<=a{1200})(?:b|c){1500}d/', 'match' => '/^[bc]{1500}d$/D'];
        yield 'the same in a group' => ['pattern' => '/a+[a-z]*+Q|((?<=a{1200})(?:b|c){1500}d)/', 'match' => '/^[bc]{1500}d$/D'];
    }

    /**
     * The starts are asked about one at a time once one of them needs more
     * steps than all may be given: the answer is that of preg_match(),
     * which a "(*COMMIT)" or a "(*SKIP)" met before the start that would
     * match, a "\G" or the newline the pattern sets change.
     *
     * @param array{0: int|false, 1: int} $answer
     */
    #[Test]
    #[DataProvider('provideStringsSearchedAtEveryStart')]
    public function test_a_long_string_is_answered_as_preg_match_answers_it(string $pattern, string $subject, array $answer): void
    {
        $this->assertSame($answer, [@preg_match(PcreInterpreter::pattern($pattern), $subject), preg_last_error()]);

        $generator = new SampleGenerator(seed: 1);
        $prepared = (new \ReflectionMethod(SampleGenerator::class, 'prepared'))->invoke($generator, $pattern);
        $this->assertInstanceOf(PreparedPattern::class, $prepared);
        $match = (new \ReflectionMethod(SampleGenerator::class, 'checked'))->invoke($generator, (string) $prepared->checked, $subject, 0, 0, null);

        $this->assertInstanceOf(PcreMatch::class, $match);
        $this->assertSame([false === $answer[0] ? null : 1 === $answer[0], $answer[1]], [$match->matched, $match->pcreError]);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, answer: array{0: int|false, 1: int}}>
     */
    public static function provideStringsSearchedAtEveryStart(): iterable
    {
        $long = str_repeat('a', 5000);

        yield 'a match past the first start' => [
            'pattern' => '/(?<=x)(?:a|b)+$/', 'subject' => 'x'.$long, 'answer' => [1, \PREG_NO_ERROR],
        ];
        yield 'no match at any start' => [
            'pattern' => '/(?<=x)(?:a|b)+c/', 'subject' => 'x'.$long.'bdc', 'answer' => [0, \PREG_NO_ERROR],
        ];
        // PHP 8.6 deprecates ord('') and the like, which fails the suite: the
        // last start is at the end of the string, where no character is.
        yield 'no match at any start, the last at the end, in characters of two bytes' => [
            'pattern' => '/(?<=x)(?:é|b)+c/u', 'subject' => 'x'.str_repeat('é', 2500).'bdc', 'answer' => [0, \PREG_NO_ERROR],
        ];
        yield 'a commit met before the start that would match' => [
            'pattern' => '/y(*COMMIT)z|(?<=x)(?:a|b)+$/', 'subject' => 'yx'.$long, 'answer' => [0, \PREG_NO_ERROR],
        ];
        yield 'a skip past the start that would match' => [
            'pattern' => '/yxa(*SKIP)z|(?<=x)(?:a|b)+$/', 'subject' => 'yx'.$long, 'answer' => [0, \PREG_NO_ERROR],
        ];
        yield 'a skip up to the start that matches' => [
            'pattern' => '/yx(*SKIP)z|(?<=x)(?:a|b)+$/', 'subject' => 'yx'.$long, 'answer' => [1, \PREG_NO_ERROR],
        ];
        yield 'where the search starts, which is no other start' => [
            'pattern' => '/(?<=x)\G(?:a|b)+$|(?<=x)(?:a|b)+c/', 'subject' => 'x'.$long, 'answer' => [0, \PREG_NO_ERROR],
        ];
        yield 'a newline of two characters, no start between them' => [
            'pattern' => '/(*CRLF)(?!^)(?:\s|b)(?:a|b)+$/', 'subject' => "\r\n".$long, 'answer' => [0, \PREG_NO_ERROR],
        ];
        yield 'a start the engine gives up on' => [
            'pattern' => '/(?<=x)(?:a|a)+b/', 'subject' => 'x'.str_repeat('a', 40).'cb', 'answer' => [false, \PREG_BACKTRACK_LIMIT_ERROR],
        ];
        yield 'a start the engine gives up on, before one that matches' => [
            'pattern' => '/(?<=x)(?:a|a)+b|c/', 'subject' => 'x'.str_repeat('a', 40).'c', 'answer' => [false, \PREG_BACKTRACK_LIMIT_ERROR],
        ];
        yield 'a start refused after many steps, before one that matches' => [
            'pattern' => '/(?<=x)a+[a-z]*+Q|(?<=c)d/', 'subject' => 'x'.$long.'cd', 'answer' => [1, \PREG_NO_ERROR],
        ];
        // "(*NOTEMPTY_ATSTART)" refuses the empty match where the search
        // starts, and at no other start.
        yield 'an empty match past the start of the search' => [
            'pattern' => '/(*NOTEMPTY_ATSTART)(?<=\w)$/', 'subject' => 'Z', 'answer' => [1, \PREG_NO_ERROR],
        ];
        yield 'an empty match past starts that read a long run' => [
            'pattern' => '/(*NOTEMPTY_ATSTART)a+[a-z]*+Q|(?<=^a{3000})$/', 'subject' => str_repeat('a', 3000), 'answer' => [1, \PREG_NO_ERROR],
        ];
    }
}
