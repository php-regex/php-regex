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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\InlineFlagsRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An option of "a" is redundant where every part it sets is set already, or
 * where none of the parts it takes off is: "(?aW)" after "(?a)", not after
 * "(?aD)". The finding names the option as it is written.
 */
final class InlineFlagAsciiOptionsTest extends TestCase
{
    use PcreGates;

    /**
     * An atom for each part of the options, with a character past ASCII it
     * matches under /u unless the part is set.
     */
    private const PROBES = ['\d' => "\u{663}", '\s' => "\u{A0}", '\w' => 'é', '[[:alpha:]]' => 'é', '[[:digit:]]' => "\u{663}"];

    /**
     * @param string $without the pattern without the options reported
     */
    #[Test]
    #[DataProvider('provideRedundantOptions')]
    public function test_an_option_whose_parts_are_as_it_leaves_them_is_redundant(string $pattern, string $without, string $written, string $group, int $offset, string $reason, ?string $hint): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        $this->assertSame(self::readings($without), self::readings($pattern), 'Oracle: the option changes nothing.');

        $violations = self::violations($pattern);

        $this->assertSame([InlineFlagsRule::ID_REDUNDANT], array_column($violations, 'id'));
        $this->assertSame(\sprintf('Inline flag \'%s\' in "%s" at offset %d is redundant; %s.', $written, $group, $offset, $reason), $violations[0]->message);
        $this->assertSame($hint, $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, written: string, group: string, offset: int, reason: string, hint: string|null}>
     */
    public static function provideRedundantOptions(): iterable
    {
        $set = ['reason' => 'it is already set by an earlier inline flag group', 'hint' => null];
        $unset = static fn (string $option): array => ['reason' => 'the flag is not set at this position', 'hint' => \sprintf("Remove '%s' from the inline flag group; it has no effect unless the flag is enabled first.", $option)];

        yield '(?aW) after itself' => ['pattern' => '/(?aW)(?aW)%s/u', 'without' => '/(?aW)%s/u', 'written' => 'aW', 'group' => '(?aW)', 'offset' => 5] + $set;
        yield '(?aW) after (?a)' => ['pattern' => '/(?a)(?aW)%s/u', 'without' => '/(?a)%s/u', 'written' => 'aW', 'group' => '(?aW)', 'offset' => 4] + $set;
        yield '(?a) after itself' => ['pattern' => '/(?a)(?a)%s/u', 'without' => '/(?a)%s/u', 'written' => 'a', 'group' => '(?a)', 'offset' => 4] + $set;
        yield '(?a) after each of its parts' => ['pattern' => '/(?aDaSaWaP)(?a)%s/u', 'without' => '/(?aDaSaWaP)%s/u', 'written' => 'a', 'group' => '(?a)', 'offset' => 11] + $set;
        yield '(?aT) after (?aP)' => ['pattern' => '/(?aP)(?aT)%s/u', 'without' => '/(?aP)%s/u', 'written' => 'aT', 'group' => '(?aT)', 'offset' => 5] + $set;
        yield '(?aD) after a reset, which leaves it' => ['pattern' => '/(?aD)(?^aD)%s/u', 'without' => '/(?aD)(?^)%s/u', 'written' => 'aD', 'group' => '(?^aD)', 'offset' => 5] + $set;
        yield 'one option of a group' => ['pattern' => '/(?aD)(?aDaW)%s/u', 'without' => '/(?aD)(?aW)%s/u', 'written' => 'aD', 'group' => '(?aDaW)', 'offset' => 5] + $set;
        yield 'a scoped group' => ['pattern' => '/(?a)(?aS:%s)/u', 'without' => '/(?a)(?:%s)/u', 'written' => 'aS', 'group' => '(?aS:%s)', 'offset' => 4] + $set;
        yield 'beside the D modifier' => ['pattern' => '/(?aD)(?aD)%s/uD', 'without' => '/(?aD)%s/uD', 'written' => 'aD', 'group' => '(?aD)', 'offset' => 5] + $set;
        yield '(?-aW) where nothing is set' => ['pattern' => '/(?-aW)%s/u', 'without' => '/%s/u', 'written' => '-aW', 'group' => '(?-aW)', 'offset' => 0] + $unset('-aW');
        yield '(?-a) where nothing is set' => ['pattern' => '/(?-a)%s/u', 'without' => '/%s/u', 'written' => '-a', 'group' => '(?-a)', 'offset' => 0] + $unset('-a');
        yield '(?-aW) under (?aD)' => ['pattern' => '/(?aD)(?-aW)%s/u', 'without' => '/(?aD)%s/u', 'written' => '-aW', 'group' => '(?-aW)', 'offset' => 5] + $unset('-aW');
        yield '-aW beside an option of its own group' => ['pattern' => '/(?aD-aW)%s/u', 'without' => '/(?aD)%s/u', 'written' => '-aW', 'group' => '(?aD-aW)', 'offset' => 0] + $unset('-aW');
        yield '(?-aD) under the D modifier' => ['pattern' => '/(?-aD)%s/uD', 'without' => '/%s/uD', 'written' => '-aD', 'group' => '(?-aD)', 'offset' => 0] + $unset('-aD');
        yield '(?-aS) under the S modifier' => ['pattern' => '/(?-aS)%s/uS', 'without' => '/%s/uS', 'written' => '-aS', 'group' => '(?-aS)', 'offset' => 0] + $unset('-aS');
    }

    /**
     * @param string $without the pattern without one of its options
     */
    #[Test]
    #[DataProvider('provideOptionsThatChangeAReading')]
    public function test_an_option_that_changes_a_reading_is_not_reported(string $pattern, string $without): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        $this->assertNotSame(self::readings($without), self::readings($pattern), 'Oracle: the option changes a reading.');

        $this->assertSame([], array_column(self::violations($pattern), 'message'));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideOptionsThatChangeAReading(): iterable
    {
        yield '(?aW) after (?aD)' => ['pattern' => '/(?aD)(?aW)%s/u', 'without' => '/(?aD)%s/u'];
        yield '(?a) after (?aD)' => ['pattern' => '/(?aD)(?a)%s/u', 'without' => '/(?aD)%s/u'];
        yield '(?aP) after (?aT)' => ['pattern' => '/(?aT)(?aP)%s/u', 'without' => '/(?aT)%s/u'];
        yield '(?-a) after (?aD)' => ['pattern' => '/(?aD)(?-a)%s/u', 'without' => '/(?aD)%s/u'];
        yield '(?-aP) after (?aT)' => ['pattern' => '/(?aT)(?-aP)%s/u', 'without' => '/(?aT)%s/u'];
        yield '(?-aW) after (?a)' => ['pattern' => '/(?a)(?-aW)%s/u', 'without' => '/(?a)%s/u'];
        yield '-aW after the "a" of its group' => ['pattern' => '/(?a-aW)%s/u', 'without' => '/(?a)%s/u'];
        yield '"a" before the -aW of its group' => ['pattern' => '/(?a-aW)%s/u', 'without' => '/(?-aW)%s/u'];
        yield '-aW after the aW of its group' => ['pattern' => '/(?aDaW-aW)%s/u', 'without' => '/(?aDaW)%s/u'];
        yield '(?aS) under the S modifier' => ['pattern' => '/(?aS)%s/uS', 'without' => '/%s/uS'];
        yield '(?aD) under the D modifier' => ['pattern' => '/(?aD)%s/uD', 'without' => '/%s/uD'];
        // The option an inline group turned on, not the modifier.
        yield '(?-aD) after (?aD), under the D modifier' => ['pattern' => '/(?aD)(?-aD)%s/uD', 'without' => '/(?aD)%s/uD'];
        yield '(?aW) after the group that held it' => ['pattern' => '/(?:(?aW)z)?(?aW)%s/u', 'without' => '/(?:(?aW)z)?%s/u'];
    }

    /**
     * Every option set or taken off after every pair of options before it:
     * reported exactly where the pattern reads as it does without it, but
     * for "(?-aT)" under "(?aP)", which keeps the digit classes to ASCII by
     * itself and is said to be set there.
     */
    #[Test]
    public function test_an_option_is_reported_where_the_engine_reads_the_same_without_it(): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        $options = ['a', 'aD', 'aS', 'aW', 'aP', 'aT', '-a', '-aD', '-aW', '-aP', '-aT'];
        $apart = [];
        $reported = 0;
        foreach ($options as $first) {
            foreach ($options as $second) {
                $before = '/(?'.$first.')(?'.$second.')';
                $readings = self::readings($before.'%s/u');
                foreach ($options as $option) {
                    $pattern = $before.'(?'.$option.')%s/u';
                    $same = self::readings($pattern) === $readings;
                    $offset = \strlen($before) - 1;
                    $found = [] !== array_filter(self::violations($pattern), static fn (RuleViolation $violation): bool => $offset === $violation->offset);
                    $reported += $found ? 1 : 0;
                    $keptByItself = '-aT' === $option && 0 === preg_match($before.'[[:alpha:]]/u', 'é');
                    if ($found !== ($same && !$keptByItself)) {
                        $apart[] = $pattern;
                    }
                }
            }
        }

        $this->assertSame([], $apart);
        $this->assertGreaterThan(300, $reported);
    }

    /**
     * A group is read in time linear in the options it writes: sixteen
     * times the letters take about sixteen times as long, where copying
     * the options read so far for each letter took 256. The limit stands
     * between the two, a factor of four from each.
     */
    #[Test]
    public function test_a_long_group_is_read_in_time_linear_in_its_options(): void
    {
        $short = '/(?'.str_repeat('i', 2000).')a/';
        $long = '/(?'.str_repeat('i', 32000).')a/';
        // Oracle, PHP 8.4.29 / PCRE2 10.50: an option may be written again.
        $this->assertSame(1, preg_match($short, 'A'));
        $this->assertSame(1, preg_match($long, 'A'));

        $linter = new PatternLinter();
        $regex = Regex::create(['cache' => null]);
        [$short, $long] = [$regex->parse($short), $regex->parse($long)];
        $seconds = CpuClock::leastInTurn([
            'short' => static function () use ($linter, $short): void {
                $linter->analyze($short);
            },
            'long' => static function () use ($linter, $long): void {
                $linter->analyze($long);
            },
        ]);

        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.1f ms for 2,000 options, %.1f ms for 32,000.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
    }

    /**
     * What each probe reads in place of the "%s" of the pattern, on the JIT
     * and on the interpreter.
     *
     * @return list<int|false>
     */
    private static function readings(string $pattern): array
    {
        $readings = [];
        foreach (self::PROBES as $atom => $character) {
            foreach (['', '(*NO_JIT)'] as $engine) {
                $readings[] = preg_match('/'.$engine.substr(\sprintf($pattern, $atom), 1), $character);
            }
        }

        return $readings;
    }

    /**
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(Regex::create(['cache' => null])->parse($pattern)),
            static fn (RuleViolation $violation): bool => \in_array($violation->id, [InlineFlagsRule::ID_REDUNDANT, InlineFlagsRule::ID_OVERRIDE], true),
        ));
    }
}
