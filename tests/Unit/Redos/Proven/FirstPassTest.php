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
use PHPRegex\Redos\Backtrack\FirstPass;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the first way of an attempt through a text takes and keeps, read from
 * the pattern, beside what the engine does on texts it goes through once.
 */
final class FirstPassTest extends TestCase
{
    /**
     * Each text is matched on the first way. Its steps are the ones of the
     * attempt then: no more than the pattern tells, and as many times more as
     * the text is longer, unless a round goes over a run again.
     */
    #[Test]
    #[DataProvider('provideFirstWays')]
    public function test_the_first_way_takes_no_more_steps_than_the_pattern_tells(string $pattern, string $unit, bool $goesOverRuns): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        [$few, $many] = [PcreAttemptSteps::steps($counted, str_repeat($unit, 200)), PcreAttemptSteps::steps($counted, str_repeat($unit, 400))];
        $this->assertSame([1, 1], [preg_match($pattern, str_repeat($unit, 200)), preg_match($pattern, str_repeat($unit, 400))], 'Oracle: the attempt matches.');
        $this->assertSame($goesOverRuns, $many > 3 * $few, \sprintf('Oracle: %d steps on 200 repetitions, %d on 400.', $few, $many));

        $pass = FirstPass::of(RegexParser::create()->parse($pattern));

        $this->assertSame($goesOverRuns, $pass->goesOverRuns());
        $this->assertGreaterThanOrEqual($many, $pass->steps(400 * \strlen($unit)));
        $this->assertSame($goesOverRuns, \INF === $pass->steps(1));
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string, goesOverRuns: bool}>
     */
    public static function provideFirstWays(): iterable
    {
        yield 'a run' => ['pattern' => '/^a+$/', 'unit' => 'a', 'goesOverRuns' => false];
        yield 'a lazy run' => ['pattern' => '/^a+?$/', 'unit' => 'a', 'goesOverRuns' => false];
        yield 'a round for each character' => ['pattern' => '/^(?:a|b)+$/', 'unit' => 'b', 'goesOverRuns' => false];
        yield 'six groups in a round' => ['pattern' => '/^((((((a|b))))))+$/', 'unit' => 'b', 'goesOverRuns' => false];
        yield 'a round for each three characters' => ['pattern' => '/^(?:a{2}b?)+$/', 'unit' => 'aab', 'goesOverRuns' => false];
        yield 'a run in each round' => ['pattern' => '/^(?:a+b)+$/', 'unit' => 'aab', 'goesOverRuns' => false];
        yield 'a loop in each round' => ['pattern' => '/^(?:(?:a|c)+b)+$/', 'unit' => 'aab', 'goesOverRuns' => false];
        yield 'a run read whole that ends the round' => ['pattern' => '/^(?:a++|b)+$/', 'unit' => 'ab', 'goesOverRuns' => false];
        yield 'an atomic loop in each round' => ['pattern' => '/^(?:(?>(?:a|c)+)b)+$/', 'unit' => 'aab', 'goesOverRuns' => false];
        yield 'a run a branch gives back whole' => ['pattern' => '/^(?:a+x|a)+$/', 'unit' => 'a', 'goesOverRuns' => true];
        yield 'a lazy run a branch reads whole' => ['pattern' => '/^(?:a+?x|a)+$/', 'unit' => 'a', 'goesOverRuns' => true];
        yield 'a lookahead that reads the rest' => ['pattern' => '/^(?:(?=(?:a)*)a)+$/', 'unit' => 'a', 'goesOverRuns' => true];
    }

    /**
     * A call may go round any group, and its steps are not told.
     */
    #[Test]
    public function test_the_steps_of_a_call_are_not_told(): void
    {
        $pattern = '/^(a|b(?1))+$/';
        $this->assertSame(1, preg_match($pattern, str_repeat('ba', 200)), 'Oracle.');

        $pass = FirstPass::of(RegexParser::create()->parse($pattern));

        $this->assertSame([true, true, \INF], [$pass->keepsRounds, $pass->goesOverRuns(), $pass->steps(1)]);
    }

    /**
     * What the engine keeps to come back to grows with the rounds of a loop
     * that goes round a group: the recursion limit an attempt goes through
     * its text under is too low for one twice as long. It is the same for
     * both where nothing is kept for a round.
     */
    #[Test]
    #[DataProvider('provideLoops')]
    public function test_a_loop_round_a_group_keeps_something_for_each_round(string $pattern, bool $keeps): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $least = 1;
        while (!self::fits($counted, 200, $least)) {
            $least++;
        }

        $this->assertSame($keeps, !self::fits($counted, 400, $least), \sprintf('Oracle: a recursion limit of %d is enough for 200 characters.', $least));

        $pass = FirstPass::of(RegexParser::create()->parse($pattern));

        $this->assertSame($keeps, $pass->keepsRounds);
        $this->assertSame($keeps, $pass->kept(400) > $pass->kept(200));
        $this->assertGreaterThanOrEqual($least, 2 * $pass->kept(200), 'A step takes two frames at most.');
    }

    /**
     * @return iterable<string, array{pattern: string, keeps: bool}>
     */
    public static function provideLoops(): iterable
    {
        yield 'a run of characters' => ['pattern' => '/^a+$/', 'keeps' => false];
        yield 'two runs of characters' => ['pattern' => '/^a+a*$/', 'keeps' => false];
        yield 'a round for each character' => ['pattern' => '/^(?:a|b)+$/', 'keeps' => true];
        yield 'a round for each character, four groups in it' => ['pattern' => '/^((((a|b))))+$/', 'keeps' => true];
        yield 'a round for each two characters' => ['pattern' => '/^(?:a[ab])+$/', 'keeps' => true];
    }

    /**
     * The first way goes a few rounds, or none, where a run before the loop,
     * or in it, reads the text whole: each way after it gives a character
     * back to more rounds, which holds more than the first one did.
     */
    #[Test]
    #[DataProvider('provideLaterWays')]
    public function test_a_loop_after_a_run_given_back_goes_deeper_on_the_later_ways(string $pattern, bool $deepens): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        // The ";" every match needs is there, and PCRE2 makes the attempt.
        $text = str_repeat('a', 60).'!;';
        $least = 1;
        while (\PREG_RECURSION_LIMIT_ERROR === self::endsAs($counted, $text, 1_000, $least)) {
            $least++;
        }

        $this->assertSame($deepens, \PREG_RECURSION_LIMIT_ERROR === self::endsAs($counted, $text, 20_000, $least), \sprintf('Oracle: a recursion limit of %d is enough for the first thousand steps.', $least));

        $this->assertSame($deepens, FirstPass::of(RegexParser::create()->parse($pattern))->deepens(false));
    }

    /**
     * @return iterable<string, array{pattern: string, deepens: bool}>
     */
    public static function provideLaterWays(): iterable
    {
        yield 'a loop after a run' => ['pattern' => '/^a*(?:a|b)*;/', 'deepens' => true];
        yield 'a run in each round of a loop' => ['pattern' => '/^(?:a+b?)+;/', 'deepens' => true];
        yield 'a loop alone' => ['pattern' => '/^(?:a|a)*;/', 'deepens' => false];
        yield 'two runs' => ['pattern' => '/^a*a*;/', 'deepens' => false];
    }

    /**
     * Whether the attempt goes through so many characters under the
     * recursion limit.
     */
    private static function fits(string $pattern, int $characters, int $limit): bool
    {
        return \PREG_NO_ERROR === self::endsAs($pattern, str_repeat('a', $characters), 1_000_000, $limit);
    }

    /**
     * The error an attempt ends as under the limits, PREG_NO_ERROR where it
     * ends.
     */
    private static function endsAs(string $pattern, string $text, int $backtrackLimit, int $recursionLimit): int
    {
        $previous = [ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit')];

        try {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.recursion_limit', (string) $recursionLimit);
            @preg_match($pattern, $text);

            return preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous[0] ? '1000000' : $previous[0]);
            ini_set('pcre.recursion_limit', false === $previous[1] ? '100000' : $previous[1]);
        }
    }
}
