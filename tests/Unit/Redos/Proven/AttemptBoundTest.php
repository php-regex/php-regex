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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the pattern alone says of the steps of an attempt, against those the
 * engine counts.
 */
final class AttemptBoundTest extends TestCase
{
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
     * Loops that multiply one another take more steps than the bound for
     * fewer of them, on a text long enough.
     */
    #[Test]
    #[DataProvider('provideLoopsInARow')]
    public function test_loops_that_multiply_pass_the_bound_for_fewer(string $pattern, int $loops, int $length): void
    {
        $bound = AttemptBound::of([RegexParser::create()->parse($pattern)->pattern]);
        $steps = PcreAttemptSteps::steps(self::pinned($pattern), str_repeat('a', $length));

        $this->assertGreaterThan($bound->steps($length, $loops - 1), $steps);
        $this->assertLessThanOrEqual($bound->steps($length, $loops), $steps);
    }

    /**
     * @return iterable<string, array{pattern: string, loops: int, length: int}>
     */
    public static function provideLoopsInARow(): iterable
    {
        yield 'two' => ['pattern' => '/^\w*\w*!/', 'loops' => 2, 'length' => 200];
        yield 'three' => ['pattern' => '/^\w*\w*\w*!/', 'loops' => 3, 'length' => 100];
        yield 'two, past a check of the length' => ['pattern' => '/^(?=.{1,99}-|)\w*\w*!/', 'loops' => 2, 'length' => 600];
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
