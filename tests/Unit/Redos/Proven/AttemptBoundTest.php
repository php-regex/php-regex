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
use PHPRegex\Redos\Backtrack\AttemptBound;
use PHPRegex\Redos\Backtrack\AttemptWeight;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the pattern alone says of the steps of an attempt, against those the
 * engine counts.
 */
final class AttemptBoundTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideAttemptsNoLoopSlowsDown')]
    public function test_an_attempt_takes_no_more_steps_than_its_bound(string $pattern): void
    {
        $bound = AttemptBound::of([RegexParser::create()->parse($pattern)->pattern]);
        foreach ([20, 80, 160] as $length) {
            $steps = PcreAttemptSteps::steps(self::pinned($pattern), str_repeat('a', $length));

            $this->assertGreaterThanOrEqual($steps, $bound->steps($length), $pattern.' on '.$length.' letters.');
            $this->assertLessThan(100 * $steps, $bound->steps($length), 'The bound of '.$pattern.' says nothing on '.$length.' letters.');
        }
    }

    /**
     * Past so many characters, repeats alone never take four times as many
     * steps on some characters more, and then nearly as many times again:
     * the ones that read "a" here are each full from there on. A lookaround
     * is told apart, with the fewest it holds on.
     *
     * @param list<array{int, int, int}> $lengths
     */
    #[Test]
    #[DataProvider('provideTextsEveryRepeatIsFullOn')]
    public function test_the_texts_every_repeat_is_full_on_hold_what_they_read_at_least(string $pattern, array $lengths): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), 'PHP compiles '.$pattern.'.');

        $this->assertSame($lengths, AttemptBound::lengthsForEveryRepeat(RegexParser::create()->parse($pattern)->pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, lengths: list<array{int, int, int}>}>
     */
    public static function provideTextsEveryRepeatIsFullOn(): iterable
    {
        yield 'no repeat' => ['pattern' => '/^[a*]{3}b/', 'lengths' => [[4, 4, 0]]];
        yield 'one of each kind' => ['pattern' => '/^a*b+?c?d{2,5}+/', 'lengths' => [[3, 7, 4]]];
        yield 'a repeat of repeats' => ['pattern' => '/^(?:a*b)*c/', 'lengths' => [[1, 3, 2]]];
        yield 'a repeat of four characters, which reads three rounds at least' => ['pattern' => '/^(?:abcd){3,}/', 'lengths' => [[12, 16, 1]]];
        yield 'three copies of two' => ['pattern' => '/^(?:a*bc?){3}d/', 'lengths' => [[4, 10, 6]]];
        yield 'four copies of one at most' => ['pattern' => '/^(?:a*){0,4}c/', 'lengths' => [[1, 6, 5]]];
        yield 'the longest branch, the repeats of all' => ['pattern' => '/^(?:a*|b+c{5,}|defg)/', 'lengths' => [[6, 9, 3]]];
        yield 'loops that each read a least length' => ['pattern' => '/^a*a{8,}?a{8,}?a{4,}[ab]{5,}c/', 'lengths' => [[26, 31, 5]]];
        yield 'lookarounds, and one in another' => ['pattern' => '/^a*(?=b+(?!c{5,9}))(?<!d{7})e/', 'lengths' => [[1, 2, 1], [5, 6, 1], [1, 2, 1], [7, 7, 0]]];
        yield 'a call, which may read as much again' => ['pattern' => '/^(a|b(?1))d/', 'lengths' => [[2, 1_000, 1_000]]];
        yield 'more than are told apart' => ['pattern' => '/^(?:(?:a?){50}){50}d/', 'lengths' => [[1, 1_000, 1_000]]];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideAttemptsNoLoopSlowsDown(): iterable
    {
        yield 'one loop' => ['pattern' => '/^(?:a|b)*c/'];
        yield 'two loops in a row' => ['pattern' => '/^\w*\w*!/'];
        yield 'three loops in a row, each its group' => ['pattern' => '/^(\w)*(\w)*(\w)*!/'];
        yield 'two counts in a row' => ['pattern' => '/^(?:.){1,16}(?:.){1,20}!/'];
        yield 'a count at each character' => ['pattern' => '/^(?:.)*(?:.){10}!/'];
        yield 'two branches, each a loop' => ['pattern' => '/^(?:a*!|(?:a|b)*;)/'];
        yield 'groups in one another' => ['pattern' => '/^((((\w))))*!/'];
        yield 'a loop looked at, then another' => ['pattern' => '/^(?=(?:.)*!|)(?:.)*!/'];
    }

    /**
     * Loops that multiply one another take more steps than the bound of the
     * same attempt with one loop less, on a text long enough.
     */
    #[Test]
    #[DataProvider('provideLoopsInARow')]
    public function test_loops_that_multiply_pass_the_bound_for_fewer(string $pattern, string $fewer, int $length): void
    {
        $steps = PcreAttemptSteps::steps(self::pinned($pattern), str_repeat('a', $length));

        $this->assertGreaterThan(AttemptBound::of([RegexParser::create()->parse($fewer)->pattern])->steps($length), $steps);
        $this->assertLessThanOrEqual(AttemptBound::of([RegexParser::create()->parse($pattern)->pattern])->steps($length), $steps);
    }

    /**
     * @return iterable<string, array{pattern: string, fewer: string, length: int}>
     */
    public static function provideLoopsInARow(): iterable
    {
        yield 'two' => ['pattern' => '/^\w*\w*!/', 'fewer' => '/^\w*!/', 'length' => 200];
        yield 'three' => ['pattern' => '/^\w*\w*\w*!/', 'fewer' => '/^\w*\w*!/', 'length' => 100];
        yield 'two, past a check of the length' => ['pattern' => '/^(?=.{1,99}-|)\w*\w*!/', 'fewer' => '/^(?=.{1,99}-|)\w*!/', 'length' => 600];
    }

    /**
     * A lookbehind of several lengths is tried from each of them, and reads
     * the text again from there.
     */
    #[Test]
    #[DataProvider('provideLookbehindsOfSeveralLengths')]
    public function test_a_lookbehind_is_tried_from_each_of_its_lengths(string $pattern): void
    {
        $this->requiresPcre2('10.43', 'a lookbehind of several lengths');
        $steps = PcreAttemptSteps::steps(self::pinned($pattern), str_repeat('a', 300));
        $this->assertGreaterThan(5_000, $steps, 'Oracle: more than a step for each length.');

        $this->assertGreaterThanOrEqual($steps, AttemptBound::of([RegexParser::create()->parse($pattern)->pattern])->steps(300));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookbehindsOfSeveralLengths(): iterable
    {
        yield 'a count' => ['pattern' => '/^.{120}(?<=[^b]{1,120}!)a/s'];
        yield 'a count of counts' => ['pattern' => '/^.{120}(?<=(?:[^b]{1,60}){1,2}!)a/s'];
        yield 'one that must not be there' => ['pattern' => '/^.{120}(?<![^b]{1,120}!)b/s'];
    }

    /**
     * A lookaround, a verb, a condition and a call stop the attempt on the
     * character after the last one they count, or let it go on from there;
     * a count the attempt only goes through does not.
     */
    #[Test]
    #[DataProvider('provideChecksOfTheLength')]
    public function test_what_a_check_of_the_length_counts_is_told_apart(string $pattern, int $length, int $most): void
    {
        $ends = static fn (int $letters): bool => false !== PcreAttemptSteps::searchUnderLimit(self::pinned($pattern), str_repeat('a', $letters), 100_000);
        $this->assertSame($length > 0, $ends(max(40, $length)) !== $ends(80), 'Oracle: '.$pattern.' is told to stop, or to go on, past '.$length.' letters.');

        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern);

        $this->assertGreaterThanOrEqual($length, $weight->checked);
        $this->assertLessThanOrEqual($most, $weight->checked);
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, most: int}>
     */
    public static function provideChecksOfTheLength(): iterable
    {
        yield 'none' => ['pattern' => '/^(?:a|a)+b/', 'length' => 0, 'most' => 0];
        yield 'a count on the way' => ['pattern' => '/^a{1,63}(?:a|a)+b/', 'length' => 0, 'most' => 0];
        yield 'a count after the last loop' => ['pattern' => '/^(?:a|a)+b(?!.{300})/', 'length' => 0, 'most' => 0];
        yield 'a lookahead' => ['pattern' => '/^(?!.{60})(?:a|a)+b/', 'length' => 59, 'most' => 60];
        yield 'in a group a loop repeats' => ['pattern' => '/^(?:(?=.{1,60}$)(?:a|a)|(?=.{1,60}$)a)+b/', 'length' => 60, 'most' => 61];
        yield 'a verb' => ['pattern' => '/^(?:a{60}(*COMMIT)(*F)|(?:a|a)+b)/', 'length' => 59, 'most' => 62];
        yield 'a verb after a count' => ['pattern' => '/^(?:a{60}(?:(*COMMIT)(*F))|(?:a|a)+b)/', 'length' => 59, 'most' => 62];
        yield 'a condition' => ['pattern' => '/^(?=(a{60})?)(?(1)b|(?:a|a)+b)/', 'length' => 59, 'most' => 124];
        yield 'a verb past the last loop' => ['pattern' => '/^(?:a|a)+(?:(?<=.{60})(*COMMIT))?b/', 'length' => 59, 'most' => 64];
        yield 'a call' => ['pattern' => '/^(?&short)(?:a|a)+b|(?<short>(?!.{60}))x/', 'length' => 59, 'most' => 60];
    }

    /**
     * The attempt PHP makes where the text starts, for a text it rejects
     * without a look too: none of these holds the character a match ends on.
     */
    private static function pinned(string $pattern): string
    {
        return PcreAttemptSteps::pinned('/(*NO_START_OPT)'.substr($pattern, 1));
    }
}
