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
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a step of the engine costs, and how many characters the counts of a
 * pattern name, are read from the pattern as the engine runs it.
 */
final class AttemptWeightTest extends TestCase
{
    use PcreGates;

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
     * PCRE2 compares a character of several bytes byte by byte each time a
     * repeat asks for it, and "\X" looks for where each one ends: a step
     * that reads a thousand of them lasts longer than one of a thousand
     * letters.
     */
    #[Test]
    #[DataProvider('provideCharactersDearerThanALetter')]
    public function test_a_repeat_is_priced_for_the_characters_it_reads(string $read, string $repeat, string $character, float $measured, float $priced): void
    {
        $written = static fn (string $read, string $character): string => '/(*NO_JIT)(*NO_START_OPT)(*NO_AUTO_POSSESS)^(?:'.$read.$repeat.'!|'.$character.')*+;/u';
        $call = static fn (string $read, string $character): \Closure => static function () use ($written, $read, $character): void {
            preg_match($written($read, $character), str_repeat($character, 4_000));
        };
        [$letter, $dearer] = CpuClock::leastInTurn([$call('a', 'a'), $call($read, $character)]);
        $this->assertGreaterThan($measured * $letter, $dearer, 'Oracle: the engine reads as many of them slower than letters.');

        $weight = static fn (string $read, string $character): int => AttemptWeight::of(RegexParser::create()->parse($written($read, $character)), $written($read, $character))->times(20_000);

        $this->assertGreaterThan($priced * $weight('a', 'a'), $weight($read, $character));
    }

    /**
     * @return iterable<string, array{read: string, repeat: string, character: string, measured: float, priced: float}>
     */
    public static function provideCharactersDearerThanALetter(): iterable
    {
        // Three times a letter was read on x86-64, five to nine on arm64; any
        // character, one and a half times on x86-64.
        yield 'a run of one of two bytes' => ['read' => "\u{E9}", 'repeat' => '*+', 'character' => "\u{E9}", 'measured' => 2.0, 'priced' => 2.0];
        yield 'one of two bytes' => ['read' => "\u{E9}", 'repeat' => '{1000}', 'character' => "\u{E9}", 'measured' => 2.0, 'priced' => 2.0];
        yield 'the same, by its number' => ['read' => '\x{E9}', 'repeat' => '{1000}', 'character' => "\u{E9}", 'measured' => 2.0, 'priced' => 2.0];
        yield 'an extended character' => ['read' => '\X', 'repeat' => '{1000}', 'character' => 'a', 'measured' => 2.0, 'priced' => 2.0];
        yield 'any character' => ['read' => '.', 'repeat' => '{1000}', 'character' => 'a', 'measured' => 1.2, 'priced' => 2.0];
    }

    /**
     * PCRE2 writes a repeat of a group with a bound as so many groups one in
     * the other: a step that leaves the last one leaves them all, and lasts
     * the longer the more rounds it stands in.
     */
    #[Test]
    #[DataProvider('provideBoundedRepeatsOfAGroup')]
    public function test_a_step_that_leaves_a_bounded_repeat_leaves_every_round(string $repeated, string $written, bool $isCounted): void
    {
        $attempt = static fn (string $repeat): string => '^(?:(?='.$repeat.'!|)a)*+;';
        $call = fn (string $repeat): \Closure => function () use ($attempt, $repeat): void {
            $previous = ini_set('pcre.backtrack_limit', '50000');
            $answer = @preg_match('/(*NO_JIT)(*NO_START_OPT)(*NO_AUTO_POSSESS)'.$attempt($repeat).'/', str_repeat('a', 2_000));
            ini_set('pcre.backtrack_limit', false === $previous ? '1000000' : $previous);
            $this->assertFalse($answer, 'Oracle: as many steps for both.');
        };
        [$loop, $nested] = CpuClock::leastInTurn([$call($repeated.'*'), $call($repeated.'{1,300}')]);
        $this->assertGreaterThan(5 * $loop, $nested, 'Oracle: each lasts longer.');

        $times = static fn (string $repeat): int => AttemptWeight::of(RegexParser::create()->parse('/'.$attempt($repeat).'/'), '/'.$attempt($repeat).'/')->times(2_000, !$isCounted, !$isCounted);

        $this->assertGreaterThan(5 * $times($written.'*'), $times($written.'{1,300}'));
    }

    /**
     * @return iterable<string, array{repeated: string, written: string, isCounted: bool}>
     */
    public static function provideBoundedRepeatsOfAGroup(): iterable
    {
        yield 'two branches' => ['repeated' => '(?:a|a)', 'written' => '(?:a|a)', 'isCounted' => false];
        yield 'a character, in a group where its steps are counted' => ['repeated' => '(?:a)', 'written' => 'a', 'isCounted' => true];
    }

    /**
     * Where its reads are counted, each character of a repeat stands in a
     * group of its own, one of a fixed count too.
     */
    #[Test]
    public function test_a_counted_character_is_priced_for_the_group_it_stands_in(): void
    {
        $call = fn (string $read): \Closure => function () use ($read): void {
            $this->assertSame(0, preg_match('/(*NO_JIT)(*NO_START_OPT)(*NO_AUTO_POSSESS)^(?:'.$read.'!|a)*+;/', str_repeat('a', 4_000)), 'Oracle: the attempt fails.');
        };
        [$atOnce, $counted] = CpuClock::leastInTurn([$call('a{200}'), $call('(?:a){200}')]);
        $this->assertGreaterThan(5 * $atOnce, $counted, 'Oracle: each takes longer to read.');

        $weight = AttemptWeight::of(RegexParser::create()->parse('/^(?:a{200}!|a)*+;/'), '/^(?:a{200}!|a)*+;/');

        $this->assertGreaterThan(5 * $weight->times(4_000), $weight->times(4_000, false, false));
    }

    /**
     * A lookbehind of several lengths starts again from each of them, and
     * leaves the rounds of its repeat as many times.
     */
    #[Test]
    public function test_a_lookbehind_of_several_lengths_leaves_its_rounds_from_each_start(): void
    {
        $this->requiresPcre2('10.43', 'a lookbehind of several lengths');
        $call = fn (string $attempt): \Closure => function () use ($attempt): void {
            $previous = ini_set('pcre.backtrack_limit', '20000');
            $answer = @preg_match('/(*NO_JIT)(*NO_START_OPT)(*NO_AUTO_POSSESS)'.$attempt.'/', str_repeat('a', 300));
            ini_set('pcre.backtrack_limit', false === $previous ? '1000000' : $previous);
            $this->assertFalse($answer, 'Oracle: as many steps for both.');
        };
        [$loop, $behind] = CpuClock::leastInTurn([$call('^(?:a|a)*;'), $call('^a{250}(?<=(?:[^b]){1,250}!)')]);
        $this->assertGreaterThan(5 * $loop, $behind, 'Oracle: each lasts longer.');

        $pattern = '/^a{250}(?<=[^b]{1,250}!)/';

        // The lookbehind takes these steps once, whatever the attempt takes.
        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern);
        $this->assertGreaterThan(5 * 20_000, $weight->call(300, 1, 20_000, false) * Budget::ENGINE_STEPS);
        $this->assertSame($weight->call(300, 1, 200_000, false), $weight->call(300, 1, 400_000, false));
    }

    /**
     * Under the JIT one step of a loop reads them all, from each of their
     * starts: a million on a hundred characters behind take two seconds.
     */
    #[Test]
    public function test_a_lookbehind_of_several_lengths_in_a_loop_is_priced_under_the_jit(): void
    {
        $this->requiresPcre2('10.43', 'a lookbehind of several lengths');
        [$loop, $behind] = ['/^(?:a|a)+b/', '/^(?:a|a)+(?:(?<=[^b]{1,100}c)x|)b/'];
        if (self::runsTheJit()) {
            $call = fn (string $pattern): \Closure => function () use ($pattern): void {
                $previous = ini_set('pcre.backtrack_limit', '20000');
                $answer = @preg_match($pattern, str_repeat('a', 300).'!b');
                ini_set('pcre.backtrack_limit', false === $previous ? '1000000' : $previous);
                $this->assertFalse($answer, 'Oracle: as many steps for both.');
            };
            [$plain, $long] = CpuClock::leastInTurn([$call($loop), $call($behind)]);
            $this->assertGreaterThan(20 * $plain, $long, 'Oracle: each lasts longer.');
        }

        $times = static fn (string $pattern): int => AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern)->times(302, underJit: true);

        $this->assertGreaterThan(20 * $times($loop), $times($behind));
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
     * What a lookahead reads of the text counts for one step, however long
     * the text is: each of them is charged with the bytes it reads.
     */
    #[Test]
    #[DataProvider('provideRunsReadToTheEnd')]
    public function test_a_run_read_once_weighs_as_much_as_the_text_is_long(string $read, string $flags): void
    {
        $written = static fn (int $count): string => '/^(?=([^;]*))'.str_repeat('(?='.$read.')', $count).'(?:a|b)+;/'.$flags;
        $steps = static fn (int $count, int $length): int => PcreAttemptSteps::steps(substr_replace(PcreAttemptSteps::pinned($written($count)), '(*NO_START_OPT)', 1, 0), str_repeat('!', $length));
        $this->assertSame($steps(100, 500), $steps(100, 4_000), 'Oracle: as many steps, whatever the length.');
        $this->assertGreaterThan(90 + $steps(1, 500), $steps(100, 500), 'Oracle: and one at least for each lookahead.');

        $call = static fn (int $count, int $bytes, int $steps = 1_000_000): int => AttemptWeight::of(RegexParser::create()->parse($written($count)), $written($count))->call($bytes, 1, $steps);

        $this->assertGreaterThan(20 * $call(1, 5_000_000), $call(100, 5_000_000));
        $this->assertGreaterThan(20 * $call(100, 5_000), $call(100, 5_000_000));
        $this->assertLessThan($call(100, 5_000_000), 20 * $call(100, 5_000_000, 1), 'No more of them than the steps it is asked for.');
        // An analysis asks of the engine what lasts 250,000 of these.
        $this->assertLessThan(1_000, $call(100, 5_000));
    }

    /**
     * @return iterable<string, array{read: string, flags: string}>
     */
    public static function provideRunsReadToTheEnd(): iterable
    {
        yield 'a class' => ['read' => '[^;]*', 'flags' => ''];
        yield 'a class, or nothing' => ['read' => '[^;]*+;|', 'flags' => ''];
        yield 'any character' => ['read' => '.*+', 'flags' => ''];
        yield 'an extended character' => ['read' => '\X*', 'flags' => ''];
        yield 'an extended character under u' => ['read' => '\X*', 'flags' => 'u'];
        yield 'a reference in either case' => ['read' => '\1', 'flags' => 'i'];
    }

    /**
     * "\X" reads two regional indicators as one where an even number stands
     * before them, and counts those: a step that reads a run of them takes
     * the square of their number.
     */
    #[Test]
    #[DataProvider('provideFlags')]
    public function test_a_run_of_regional_indicators_weighs_as_their_square(string $pattern): void
    {
        $flag = "\u{1F1E6}";
        $steps = static fn (int $length): int => PcreAttemptSteps::steps(substr_replace(PcreAttemptSteps::pinned($pattern), '(*NO_START_OPT)', 1, 0), str_repeat($flag, $length));
        $this->assertSame($steps(400), $steps(800), 'Oracle: as many steps on twice as many of them.');

        $written = substr_replace($pattern, '(*NO_JIT)(*NO_START_OPT)', 1, 0);
        [$short, $long, $letters] = CpuClock::leastInTurn(array_map(static fn (string $text): \Closure => static function () use ($written, $text): void {
            preg_match($written, $text);
        }, [str_repeat($flag, 2_000), str_repeat($flag, 8_000), str_repeat("\u{1F600}", 8_000)]));
        $this->assertGreaterThan(8 * $short, $long, 'Oracle: four times as many of them take sixteen times as long.');
        $this->assertGreaterThan(8 * $letters, $long, 'Oracle: and other characters do not.');

        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern);
        $charged = static fn (string $text, int $bytes): float => $weight->on($text)->times($bytes) + Budget::ENGINE_STEPS * $weight->on($text)->call($bytes, 1, 1);

        $this->assertGreaterThan(8 * $charged($flag, 8_000), $charged($flag, 32_000));
        $this->assertGreaterThan(8 * $charged("\u{1F600}", 32_000), $charged($flag, 32_000));
        $this->assertSame($weight, $weight->on("\u{1F600}"));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideFlags(): iterable
    {
        yield 'read once' => ['pattern' => '/^(?=\X*+)[ab]+;/u'];
        yield 'read once, under the verb' => ['pattern' => '/(*UTF)^(?=\X*+)[ab]+;/'];
        yield 'read by a loop' => ['pattern' => '/^(?:(?>\X*)a|b)*;/u'];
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
