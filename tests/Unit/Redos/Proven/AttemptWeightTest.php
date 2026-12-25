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

use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\AttemptWeight;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a step of the engine costs, and how many characters the counts of a
 * pattern name, are read from the pattern as the engine runs it.
 */
final class AttemptWeightTest extends TestCase
{
    /**
     * What the table does not hold is compared item by item: a property, a
     * character past U+00FF, and the other case past it of a letter below.
     */
    #[Test]
    #[DataProvider('provideItemsOfAClass')]
    public function test_a_class_is_priced_for_what_the_engine_compares_apart(string $item, string $flags, bool $isApart): void
    {
        $pattern = '/['.str_repeat($item, 1_000).']/'.$flags;
        $past = '';
        for ($codePoint = 0x100; $codePoint < 0x3000; $codePoint++) {
            $past .= Utf8::encode([$codePoint], true);
        }

        $this->assertSame($isApart ? 1 : 0, preg_match($pattern, $past), 'Oracle: whether '.$item.' reads a character past U+00FF.');

        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern);

        $this->assertSame($isApart, $weight->times(0) > 1, \sprintf('%s: a step counts for %d.', $item, $weight->times(0)));
    }

    /**
     * @return iterable<string, array{item: string, flags: string, isApart: bool}>
     */
    public static function provideItemsOfAClass(): iterable
    {
        yield 'a letter' => ['item' => 'a', 'flags' => 'u', 'isApart' => false];
        yield 'an accented letter' => ['item' => '\x{E9}', 'flags' => 'u', 'isApart' => false];
        yield 'an accented letter in either case' => ['item' => '\x{E9}', 'flags' => 'iu', 'isApart' => false];
        yield 'an accented letter, written' => ['item' => "\u{E9}", 'flags' => 'iu', 'isApart' => false];
        yield 'a range within the table' => ['item' => '\x{A0}-\x{FF}', 'flags' => 'u', 'isApart' => false];
        yield 'a letter past the table' => ['item' => '\x{117}', 'flags' => 'u', 'isApart' => true];
        yield 'a range that ends past the table' => ['item' => 'a-\x{117}', 'flags' => 'u', 'isApart' => true];
        yield 'the k, and the Kelvin sign' => ['item' => 'k', 'flags' => 'iu', 'isApart' => true];
        yield 'the k alone' => ['item' => 'k', 'flags' => 'u', 'isApart' => false];
        yield 'a letter of two cases' => ['item' => 'j', 'flags' => 'iu', 'isApart' => false];
        yield 'the letters, and the long s' => ['item' => 'a-z', 'flags' => 'iu', 'isApart' => true];
        yield 'letters without one' => ['item' => 'a-j', 'flags' => 'iu', 'isApart' => false];
        yield 'the last letter of the table' => ['item' => '\x{FF}', 'flags' => 'iu', 'isApart' => true];
        yield 'the micro sign' => ['item' => '\x{B5}', 'flags' => 'iu', 'isApart' => true];
        yield 'digits' => ['item' => '\d', 'flags' => 'u', 'isApart' => true];
        yield 'a POSIX class' => ['item' => '[:lower:]', 'flags' => 'u', 'isApart' => true];
    }

    /**
     * A repeat reads no more characters than the text holds, however many it
     * asks for: a step on a short text lasts no longer for a count of four
     * thousand than for one of a thousand.
     */
    #[Test]
    #[DataProvider('provideCharactersRepeated')]
    public function test_a_step_reads_no_more_than_the_text_holds(string $character): void
    {
        $steps = static fn (int $count, int $length): int => PcreAttemptSteps::steps(PcreAttemptSteps::pinned('/^(\w+)+(?='.$character.'{'.$count.'})!/'), str_repeat('0', $length));
        $this->assertSame($steps(1_000, 8), $steps(4_000, 8), 'Oracle: both read eight characters, and fail.');

        $times = static function (int $count, int $bytes) use ($character): int {
            $pattern = '/^(\w+)+(?='.$character.'{'.$count.'})!/';

            return AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern)->times($bytes);
        };

        $this->assertSame($times(1_000, 24), $times(4_000, 24));
        $this->assertLessThan($times(1_000, 5_000), $times(1_000, 24));
        $this->assertLessThan($times(4_000, 20_000), $times(1_000, 20_000));
    }

    /**
     * @return iterable<string, array{character: string}>
     */
    public static function provideCharactersRepeated(): iterable
    {
        yield 'any' => ['character' => '.'];
        yield 'a class' => ['character' => '[^;]'];
        yield 'one in a group, whose reads are counted' => ['character' => '(?:\w)'];
    }

    /**
     * A group that may read nothing goes round as many times as it is asked
     * to, whatever the text holds.
     */
    #[Test]
    #[DataProvider('provideGroupsThatReadNothing')]
    public function test_a_round_that_reads_nothing_is_not_held_by_the_text(string $group): void
    {
        $times = static function (int $count) use ($group): int {
            $pattern = '/^(\w+)+(?='.$group.'{'.$count.'})!/';
            self::assertSame(1, preg_match('/^(?='.$group.'{'.$count.'})0/', '0'), 'Oracle: a single character holds '.$count.' rounds.');

            return AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern)->times(24);
        };

        $this->assertLessThan($times(5_000), $times(500));
    }

    /**
     * @return iterable<string, array{group: string}>
     */
    public static function provideGroupsThatReadNothing(): iterable
    {
        yield 'an assertion' => ['group' => '(?:\b)'];
        yield 'nothing' => ['group' => '(?:)'];
    }

    /**
     * What an attempt gets to once makes the call last longer, whatever it
     * reads, and none of its steps: nothing before it is tried another way.
     */
    #[Test]
    #[DataProvider('provideCharactersRepeated')]
    public function test_a_run_read_once_weighs_on_the_call_alone(string $character): void
    {
        $written = static fn (int $count): string => '/^(?:b|(?='.$character.'{'.$count.'}))(\w+)+!/';
        $steps = static fn (int $count): int => PcreAttemptSteps::steps(PcreAttemptSteps::pinned($written($count)), str_repeat('0', 8).str_repeat('!', 4_000));
        $this->assertEqualsWithDelta($steps(1_000), $steps(4_000), 4_000, 'Oracle: it reads them once, and a loop takes the other steps.');

        $weight = static fn (int $count): AttemptWeight => AttemptWeight::of(RegexParser::create()->parse($written($count)), $written($count));

        $this->assertSame($weight(1)->times(5_000), $weight(4_000)->times(5_000));
        $this->assertGreaterThan($weight(1)->call(5_000), $weight(4_000)->call(5_000));
        $this->assertGreaterThan($weight(4_000)->call(5_000), $weight(4_000)->call(5_000, 100), 'A search that makes a hundred attempts reads them a hundred times.');
    }

    /**
     * One it gets to again for each character a loop before it gives back is
     * read as many times as the text is long, whatever the steps are.
     */
    #[Test]
    #[DataProvider('provideCharactersRepeated')]
    public function test_a_run_read_once_a_character_weighs_on_as_many_steps(string $character): void
    {
        $written = static fn (int $count): string => '/^\d*(?='.$character.'{'.$count.'})(\d+)+!/';
        $steps = static fn (int $count): int => PcreAttemptSteps::steps(PcreAttemptSteps::pinned($written($count)), str_repeat('0', 12).str_repeat('a', 4_000).'!');
        $this->assertGreaterThan(8 * $steps(4_500), $steps(1_000), 'Oracle: the loop takes the steps past the check.');
        $this->assertLessThan(200, $steps(4_500), 'Oracle: it gets to the check a dozen times.');

        $weight = static fn (int $count): AttemptWeight => AttemptWeight::of(RegexParser::create()->parse($written($count)), $written($count));

        $this->assertSame($weight(1)->times(5_000), $weight(4_000)->times(5_000));
        $asked = static fn (int $bytes): float => $weight(4_000)->affordable(1_000_000, $bytes) / $weight(1)->affordable(1_000_000, $bytes);
        $this->assertGreaterThan(0.8, $asked(1_000), 'Few of the steps get to it.');
        $this->assertLessThan(0.8, $asked(100_000), 'A longer text gets there more often.');
        $this->assertGreaterThan($weight(1)->call(5_000, 1, 1_000), $weight(4_000)->call(5_000, 1, 1_000));
        $this->assertGreaterThan($weight(4_000)->call(5_000, 1, 1_000), $weight(4_000)->call(5_000, 1, 5_000), 'No more often than the steps it is asked for.');
    }

    /**
     * A group called from elsewhere is read as often as the call is.
     */
    #[Test]
    public function test_a_run_a_call_reads_weighs_on_each_step(): void
    {
        $times = static function (int $count): int {
            $pattern = '/^(?:b|(?=(?<run>.{'.$count.'})))(?:\w+(?=(?&run)|))+!/';
            self::assertSame(1, preg_match($pattern, str_repeat('0', $count).'!'), 'Oracle: '.$pattern);

            return AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern)->times(5_000);
        };

        $this->assertLessThan($times(4_000), $times(1_000));
    }

    /**
     * Most patterns have no attack, and nobody asks them for it: it is read
     * from the pattern when a cost is compared with it.
     */
    #[Test]
    public function test_the_bound_of_a_pattern_is_read_when_asked_for(): void
    {
        $pattern = '/^(?:a|b)*c/';
        $steps = PcreAttemptSteps::steps('/(*NO_START_OPT)^(?:a|b)*c/', str_repeat('a', 80));

        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern);

        $this->assertGreaterThanOrEqual($steps, $weight->bound()->steps(80), 'No attempt of the pattern takes more.');
        $this->assertLessThan(100 * $steps, $weight->bound()->steps(80));
        $this->assertSame($weight->bound(), $weight->bound(), 'It is read once.');
    }

    /**
     * A round that leaves a run to the next one takes as many times more
     * steps as the text is longer, twice over: the JIT counts none for the
     * characters a loop gives back, and a call may then last long.
     */
    #[Test]
    #[DataProvider('provideRounds')]
    public function test_a_round_may_leave_its_run_to_the_next_one(string $pattern, string $unit, bool $goesOver, ?bool $isLong = null): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        [$few, $many] = [PcreAttemptSteps::steps($counted, str_repeat($unit, 200)), PcreAttemptSteps::steps($counted, str_repeat($unit, 400))];
        $this->assertSame([1, 1], [preg_match($pattern, str_repeat($unit, 200)), preg_match($pattern, str_repeat($unit, 400))], 'Oracle: the attempt matches.');
        $this->assertSame($goesOver, $many > 3 * $few, \sprintf('Oracle: %d steps on 200 repetitions, %d on 400.', $few, $many));

        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern);

        $this->assertSame($goesOver, $weight->goesOverRuns);
        $this->assertSame($isLong ?? $goesOver, $weight->underJit(100_000) > 1_000);
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string, goesOver: bool, isLong?: bool}>
     */
    public static function provideRounds(): iterable
    {
        yield 'a run' => ['pattern' => '/^a+$/', 'unit' => 'a', 'goesOver' => false];
        yield 'a lazy run' => ['pattern' => '/^a+?$/', 'unit' => 'a', 'goesOver' => false];
        yield 'a round for each character' => ['pattern' => '/^(?:a|b)+$/', 'unit' => 'b', 'goesOver' => false];
        yield 'a run in each round' => ['pattern' => '/^(?:a+b)+$/', 'unit' => 'aab', 'goesOver' => false];
        yield 'a loop in each round' => ['pattern' => '/^(?:(?:a|c)+b)+$/', 'unit' => 'aab', 'goesOver' => false];
        yield 'a run read whole that ends the round' => ['pattern' => '/^(?:a++|b)+$/', 'unit' => 'ab', 'goesOver' => false];
        yield 'an atomic loop in each round' => ['pattern' => '/^(?:(?>(?:a|c)+)b)+$/', 'unit' => 'aab', 'goesOver' => false];
        yield 'a run a branch gives back whole' => ['pattern' => '/^(?:a+x|a)+$/', 'unit' => 'a', 'goesOver' => true];
        yield 'a lazy run a branch reads whole' => ['pattern' => '/^(?:a+?x|a)+$/', 'unit' => 'a', 'goesOver' => true];
        yield 'a lookahead that gives a run back whole' => ['pattern' => '/^(?:(?=a*b|a)a)+$/', 'unit' => 'a', 'goesOver' => true];
        yield 'a lookahead that goes round a group, each round a step' => ['pattern' => '/^(?:(?=(?:a)*)a)+$/', 'unit' => 'a', 'goesOver' => true, 'isLong' => false];
    }

    /**
     * A name and a number may stand for lists of groups that start and end
     * alike: each reference reaches what its own groups do.
     */
    #[Test]
    #[DataProvider('provideReferencesToANumber')]
    public function test_a_reference_reaches_what_its_own_groups_read(string $before, int $length): void
    {
        $pattern = '/^(?J)(?=(?|(?<n>x)(?<n>y)|(a{1,4000})|(?<n>z))'.$before.'$)a/';
        $this->assertSame([1, 0], [preg_match($pattern, str_repeat('a', $length)), preg_match($pattern, str_repeat('a', $length + 1))], 'Oracle: '.$length.' letters, and no more.');

        $this->assertGreaterThanOrEqual($length, AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern)->reach);
    }

    /**
     * @return iterable<string, array{before: string, length: int}>
     */
    public static function provideReferencesToANumber(): iterable
    {
        yield 'the number alone' => ['before' => '\1', 'length' => 8_000];
        // The first group that bears the name is number 1, which another
        // branch sets under no name.
        yield 'the name alone' => ['before' => '\k<n>', 'length' => 8_000];
        yield 'the name first' => ['before' => '(?:\k<n>)?\1', 'length' => 12_000];
        yield 'the name after' => ['before' => '\1(?:\k<n>)?', 'length' => 12_000];
        yield 'a relative number after the name' => ['before' => '(?:\k<n>)?\g{-2}', 'length' => 12_000];
    }
}
