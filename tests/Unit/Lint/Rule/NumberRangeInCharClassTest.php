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
use PHPRegex\Linter\Rule\DuplicateCharClassElementsRule;
use PHPRegex\Linter\Rule\LintRuleInterface;
use PHPRegex\Linter\Rule\LintRuleRegistry;
use PHPRegex\Linter\Rule\RedundantCharClassRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\Support\CharClassSets;
use PHPRegex\Linter\Rule\SuspiciousCharClassRangeRule;
use PHPRegex\Linter\Rule\UselessCharClassRangeRule;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A range of numbers written in a class, "[1-12]": a class reads one
 * character, so it matches one digit.
 */
final class NumberRangeInCharClassTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * @param string $number a number of the range the class does not match whole
     */
    #[Test]
    #[DataProvider('provideNumberRanges')]
    public function test_a_range_of_numbers_is_reported_once(string $class, string $number, string $range, int $offset, string $from, string $to): void
    {
        $this->assertSame(0, preg_match('/^'.$class.'$/', $number), 'Oracle: the class does not match the number.');

        $this->assertSame([1, 0], [preg_match('/^(?:[1-9]|1[0-2])$/', '12'), preg_match('/^(?:[1-9]|1[0-2])$/', '13')], 'Oracle: the alternation the hint writes.');

        $violations = $this->lint('/^'.$class.'$/');

        $this->assertCount(1, $violations, $class);
        $this->assertSame(SuspiciousCharClassRangeRule::ID, $violations[0]->id);
        $this->assertSame(\sprintf('Suspicious range "%s" at offset %d matches one digit, not a number from %s to %s.', $range, $offset, $from, $to), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + \strlen($range), $violations[0]->end);
        $this->assertSame('A class matches one character: write the numbers as an alternation, as "(?:[1-9]|1[0-2])" for 1 to 12.', $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{class: string, number: string, range: string, offset: int, from: string, to: string}>
     */
    public static function provideNumberRanges(): iterable
    {
        yield 'the months' => ['class' => '[1-12]', 'number' => '12', 'range' => '1-12', 'offset' => 2, 'from' => '1', 'to' => '12'];
        yield 'the days' => ['class' => '[1-31]', 'number' => '4', 'range' => '1-31', 'offset' => 2, 'from' => '1', 'to' => '31'];
        yield 'the hours' => ['class' => '[0-23]', 'number' => '4', 'range' => '0-23', 'offset' => 2, 'from' => '0', 'to' => '23'];
        yield 'a byte' => ['class' => '[0-255]', 'number' => '3', 'range' => '0-255', 'offset' => 2, 'from' => '0', 'to' => '255'];
        yield 'a percentage' => ['class' => '[1-100]', 'number' => '5', 'range' => '1-100', 'offset' => 2, 'from' => '1', 'to' => '100'];
        yield 'two digits at most' => ['class' => '[0-99]', 'number' => '42', 'range' => '0-99', 'offset' => 2, 'from' => '0', 'to' => '99'];
        yield 'up to fifty' => ['class' => '[1-50]', 'number' => '7', 'range' => '1-50', 'offset' => 2, 'from' => '1', 'to' => '50'];
        yield 'two digits on both sides' => ['class' => '[10-20]', 'number' => '15', 'range' => '10-20', 'offset' => 2, 'from' => '10', 'to' => '20'];
        yield 'four digits on both sides' => ['class' => '[1234-4567]', 'number' => '2000', 'range' => '1234-4567', 'offset' => 2, 'from' => '1234', 'to' => '4567'];
        yield 'one ten' => ['class' => '[10-19]', 'number' => '15', 'range' => '10-19', 'offset' => 2, 'from' => '10', 'to' => '19'];
        yield 'beside other members' => ['class' => '[a-z0-12]', 'number' => '10', 'range' => '0-12', 'offset' => 5, 'from' => '0', 'to' => '12'];
        yield 'up to a last digit past the next' => ['class' => '[1-15]', 'number' => '4', 'range' => '1-15', 'offset' => 2, 'from' => '1', 'to' => '15'];
        yield 'from two, the same digit twice' => ['class' => '[2-25]', 'number' => '7', 'range' => '2-25', 'offset' => 2, 'from' => '2', 'to' => '25'];
        yield 'a byte of seven bits' => ['class' => '[0-127]', 'number' => '4', 'range' => '0-127', 'offset' => 2, 'from' => '0', 'to' => '127'];
        yield 'the minutes' => ['class' => '[0-59]', 'number' => '7', 'range' => '0-59', 'offset' => 2, 'from' => '0', 'to' => '59'];
        yield 'the hours to midnight' => ['class' => '[1-24]', 'number' => '3', 'range' => '1-24', 'offset' => 2, 'from' => '1', 'to' => '24'];
        yield 'numbers no integer holds' => ['class' => '[10000000000000000000-20000000000000000000]', 'number' => '15000000000000000000', 'range' => '10000000000000000000-20000000000000000000', 'offset' => 2, 'from' => '10000000000000000000', 'to' => '20000000000000000000'];
        yield 'two digits, a zero before the first' => ['class' => '[01-12]', 'number' => '10', 'range' => '01-12', 'offset' => 2, 'from' => '01', 'to' => '12'];
    }

    /**
     * @param string $matched the digits the class lists
     */
    #[Test]
    #[DataProvider('provideListsOfDigits')]
    public function test_a_list_of_digits_is_not_reported_as_a_range_of_numbers(string $class, string $matched): void
    {
        $this->assertSame(\strlen($matched), preg_match_all('/'.$class.'/', '0123456789'), 'Oracle: the digits the class matches.');

        $this->assertSame([], $this->lint('/'.$class.'/'));
    }

    /**
     * @return iterable<string, array{class: string, matched: string}>
     */
    public static function provideListsOfDigits(): iterable
    {
        yield 'every digit' => ['class' => '[0-9]', 'matched' => '0123456789'];
        yield 'every digit, the zero last' => ['class' => '[1-90]', 'matched' => '1234567890'];
        yield 'a digit apart' => ['class' => '[1-35]', 'matched' => '1235'];
        yield 'a digit apart, beside others' => ['class' => '[0-59,]', 'matched' => '0123459'];
        yield 'two ranges' => ['class' => '[2-57-9]', 'matched' => '2345789'];
        yield 'two ranges and a digit between' => ['class' => '[0-235-9]', 'matched' => '012356789'];
        yield 'a range that goes down once read as numbers' => ['class' => '[90-12]', 'matched' => '0129'];
        yield 'the digits that follow the range' => ['class' => '[1-5678]', 'matched' => '12345678'];
        yield 'digits before the range only' => ['class' => '[13-5]', 'matched' => '1345'];
    }

    #[Test]
    #[DataProvider('provideDigitsOfALongerNumber')]
    public function test_the_digits_a_longer_number_goes_on_with_are_not_reported(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: the class reads one digit of the number.');

        $this->assertNotContains(SuspiciousCharClassRangeRule::ID, $this->ids($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideDigitsOfALongerNumber(): iterable
    {
        yield 'a digit before and after' => ['pattern' => '/^1[0-59]\d{8}$/', 'subject' => '1912345678'];
        yield 'the digits out of the group' => ['pattern' => '/^1([0-59])\d{8}$/', 'subject' => '1912345678'];
        yield 'a version' => ['pattern' => '/^8\.[0-24]$/', 'subject' => '8.4'];
        yield 'a version read by a lookbehind' => ['pattern' => '/(?<=^8\.)[0-24]$/', 'subject' => '8.4'];
        yield 'a version, a comment before its last part' => ['pattern' => '/^8\.(?#minor)[0-24]$/', 'subject' => '8.4'];
        yield 'a version, an option set before its last part' => ['pattern' => '/^8\.(?i)[0-24]$/', 'subject' => '8.4'];
        yield 'a version, an optional space before its last part' => ['pattern' => '/^8\. ?[0-24]$/', 'subject' => '8.4'];
        yield 'a version, a part that reads nothing before its last one' => ['pattern' => '/^8\.x{0}[0-24]$/', 'subject' => '8.4'];
        yield 'after the digit of a script run' => ['pattern' => '/^(*sr:\d)[0-59]$/', 'subject' => '42'];
        yield 'before the digit a lookahead asks for' => ['pattern' => '/^[0-59](?=\d)/', 'subject' => '59'];
        yield 'the same digits twice' => ['pattern' => '/^[0-59]{2}$/', 'subject' => '59'];
        yield 'the same digits in a loop' => ['pattern' => '/^(?:[0-59]:?)+$/', 'subject' => '12:34'];
        yield 'after a loop, or at its start' => ['pattern' => '/^\d(?:[0-59]:)*$/', 'subject' => '12:3:'];
        yield 'a digit a reference reads' => ['pattern' => '/^(\d)\1[0-59]$/', 'subject' => '775'];
        yield 'a phone number' => ['pattern' => '/^1[3-568]\d{9}$/', 'subject' => '16123456789'];
        yield 'a phone number whose class a call runs' => ['pattern' => '/^(?<d>[3-568])-1(?&d)\d{8}$/', 'subject' => '3-1612345678'];
        yield 'the hours a call runs after a dot' => ['pattern' => '/^8\.(?1)$|^([0-24]) *$/', 'subject' => '8.4'];
        yield 'another phone number' => ['pattern' => '/^09[1-346]\d{7}$/', 'subject' => '0961234567'];
    }

    /**
     * What stands beside the class is no part of its number.
     */
    #[Test]
    #[DataProvider('provideNumbersBesideOtherCharacters')]
    public function test_a_number_beside_other_characters_is_reported(string $pattern, string $matched, string $refused, int $findings): void
    {
        $this->assertSame([1, 0], [preg_match($pattern, $matched), preg_match($pattern, $refused)], 'Oracle: the class matches one digit, not a number.');

        $this->assertSame(array_fill(0, $findings, SuspiciousCharClassRangeRule::ID), $this->ids($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string, refused: string, findings: int}>
     */
    public static function provideNumbersBesideOtherCharacters(): iterable
    {
        yield 'a dash after a digit' => ['pattern' => '/^\d-[0-59]$/', 'matched' => '1-5', 'refused' => '1-42', 'findings' => 1];
        yield 'two numbers' => ['pattern' => '/^[0-24]:[0-59]$/', 'matched' => '2:5', 'refused' => '12:30', 'findings' => 2];
        yield 'numbers in a loop' => ['pattern' => '/^(?:[0-59]:)+$/', 'matched' => '1:2:', 'refused' => '12:', 'findings' => 1];
        yield 'no digit around it' => ['pattern' => '/^(?<!\d)[0-59](?!\d)/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'read again by what follows a lookahead' => ['pattern' => '/^(?=[0-59]$)\d+$/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'a month beside a day' => ['pattern' => '/^[1-12]\d{2}$/', 'matched' => '112', 'refused' => '1212', 'findings' => 1];
        yield 'numbers that stand as words' => ['pattern' => '/\b[0-23]:[0-59]\b/', 'matched' => '1:5', 'refused' => '12:30', 'findings' => 2];
        yield 'before an anchor in a branch' => ['pattern' => '/^[0-23](?:,|$)/', 'matched' => '2', 'refused' => '12', 'findings' => 1];
        yield 'after an anchor in a branch' => ['pattern' => '/(?:^|\s)[0-23]:/', 'matched' => '1:', 'refused' => '12:', 'findings' => 1];
        yield 'after an anchor in a lookbehind' => ['pattern' => '/(?<=^)[0-59]$/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'after the start of the match' => ['pattern' => '/^x\K[0-59]$/', 'matched' => 'x5', 'refused' => 'x42', 'findings' => 1];
        yield 'where the search starts' => ['pattern' => '/\G[0-59]$/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'after a callout' => ['pattern' => '/^(?C1)[0-59]$/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'after a verb' => ['pattern' => '/^(*COMMIT)[0-59]$/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'after an option setting' => ['pattern' => '/^(?i)[0-59]$/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'after a refused character' => ['pattern' => '/^(?!7)[0-59]$/', 'matched' => '5', 'refused' => '42', 'findings' => 1];
        yield 'after a letter of any script' => ['pattern' => '/^\p{L}[0-59]$/u', 'matched' => 'a5', 'refused' => 'a42', 'findings' => 1];
        yield 'after a class that refuses the digits under u' => ['pattern' => '/^[^\d.][0-59]$/u', 'matched' => 'a5', 'refused' => 'a42', 'findings' => 1];
        yield 'after a class that holds a slash, between other delimiters' => ['pattern' => '~^[^/\d.][0-59]$~u', 'matched' => 'a5', 'refused' => 'a42', 'findings' => 1];
        yield 'after a letter above ASCII' => ['pattern' => '/^é[0-59]$/', 'matched' => 'é5', 'refused' => 'é42', 'findings' => 1];
        yield 'after a condition that asks for a group' => ['pattern' => '/^(x)?(?(1)[0-59]|y)$/', 'matched' => 'x5', 'refused' => 'x42', 'findings' => 1];
        yield 'after a class whose text holds another delimiter' => ['pattern' => '#^[^\#\d.][0-59]$#u', 'matched' => 'a5', 'refused' => 'a42', 'findings' => 1];
        yield 'in a condition' => ['pattern' => '/^(?(?=0)[0-59]|x)$/', 'matched' => '0', 'refused' => '07', 'findings' => 1];
    }

    /**
     * What stands beside each class is read once, however many classes it
     * stands beside.
     */
    #[Test]
    #[DataProvider('provideClassesInALongPattern')]
    public function test_the_classes_of_a_long_pattern_are_read_in_a_time_that_grows_with_it(string $around, string $class, string $end): void
    {
        $pattern = static fn (int $size): string => '/'.str_replace('*', str_repeat('#?', $size), $around).str_repeat($class, $size).$end.'/';
        $this->assertTrue(EngineProbe::compiles($pattern(8)), 'Oracle: PCRE2 compiles the shape.');
        $tree = Regex::create(['cache' => null])->parse($pattern(4_096));

        $this->assertLinearTime(static function () use ($tree): void {
            (new PatternLinter())->analyze($tree);
        }, 1_024, $pattern(1));
    }

    /**
     * @return iterable<string, array{around: string, class: string, end: string}>
     */
    public static function provideClassesInALongPattern(): iterable
    {
        yield 'one after the other' => ['around' => '(?:*)(?:', 'class' => '[0-59]x', 'end' => ')'];
        yield 'one or the other' => ['around' => '(?:*)(?:', 'class' => '[0-59]x|', 'end' => 'y)'];
        yield 'each optional' => ['around' => '(?:*)', 'class' => '(?:[0-59]y)?', 'end' => ''];
    }

    /**
     * PCRE2 is asked whether each class it alone can tell reads a digit: with
     * the options that change what a class reads, not all the pattern opens
     * with.
     */
    #[Test]
    public function test_the_options_a_long_pattern_opens_with_are_not_read_again_for_each_class(): void
    {
        $classes = static fn (int $size): string => implode('', array_map(static fn (int $class): string => \sprintf('[\x{%x}\p{Lu}]?', 0x4E00 + $class), range(1, $size)));
        $pattern = static fn (int $size): string => '/'.str_repeat('(*UCP)', $size).$classes($size).'[0-59]/u';
        $this->assertTrue(EngineProbe::compiles($pattern(8)), 'Oracle: PCRE2 compiles the shape.');
        $ids = array_merge(...array_map(static fn (LintRuleInterface $rule): array => $rule->getRuleIds(), (new LintRuleRegistry())->all()));
        $rules = array_fill_keys(array_diff($ids, [SuspiciousCharClassRangeRule::ID]), false);
        $tree = Regex::create(['cache' => null])->parse($pattern(4_096));

        $this->assertLinearTime(static function () use ($tree, $rules): void {
            (new PatternLinter(rules: $rules))->analyze($tree);
        }, 1_024, $pattern(1));
    }

    /**
     * The digits before a range are read once: put one by one before those
     * read already, they were copied at each turn.
     */
    #[Test]
    public function test_the_digits_before_a_range_are_read_in_a_time_that_grows_with_them(): void
    {
        [$one, $two] = [new LiteralNode('1', 0, 1), new LiteralNode('2', 0, 1)];
        $read = static function (int $digits) use ($one, $two): \Closure {
            $parts = [...array_fill(0, $digits, $one), new RangeNode($one, $one, 0, 3), $two];

            return static function () use ($parts): void {
                CharClassSets::numberRanges($parts);
            };
        };

        // Sixteen times the digits: some 16 times as long, or some 200.
        [$small, $large] = CpuClock::leastInTurn([$read(10_000), $read(160_000)]);

        $this->assertLessThan(64 * $small, $large, \sprintf('%.5f s for 10,000 digits, %.5f s for 160,000.', $small, $large));
    }

    /**
     * What a group reads at its two ends is worked out once, however many
     * loops stand around it.
     */
    #[Test]
    public function test_a_class_deep_in_loops_is_read_in_a_time_that_grows_with_them(): void
    {
        $pattern = static fn (int $depth): string => '/'.str_repeat('(?>', $depth).'[0-59]'.str_repeat('x)+', $depth).'/';
        $this->assertSame([1, 0], [preg_match('/^(?>(?>[0-59]x)+x)+$/', '5xx'), preg_match('/^(?>(?>[0-59]x)+x)+$/', '42xx')], 'Oracle: the class matches one digit, not a number.');
        $this->assertTrue(EngineProbe::compiles($pattern(240)), 'Oracle: PCRE2 compiles the shape.');
        $this->assertSame([SuspiciousCharClassRangeRule::ID], array_values(array_intersect($this->ids($pattern(8)), [SuspiciousCharClassRangeRule::ID])));
        $ids = array_merge(...array_map(static fn (LintRuleInterface $rule): array => $rule->getRuleIds(), (new LintRuleRegistry())->all()));
        $rules = array_fill_keys(array_diff($ids, [SuspiciousCharClassRangeRule::ID]), false);
        $tree = Regex::create(['cache' => null, 'max_nesting_depth' => 1_000])->parse($pattern(240));

        $this->assertLinearTime(static function () use ($tree, $rules): void {
            (new PatternLinter(rules: $rules))->analyze($tree);
        }, 60, $pattern(1));
    }

    #[Test]
    public function test_a_range_of_numbers_in_a_negated_class_has_its_own_message(): void
    {
        $this->assertSame([0, 1], [preg_match('/^[^1-12]$/', '1'), preg_match('/^[^1-12]$/', '7')], 'Oracle: the class refuses two digits.');
        $this->assertSame([0, 0, 1], array_map(
            static fn (string $size): int|false => preg_match('/^(?!(?:[1-9]|1[0-2])(?!\d))\d+px$/', $size),
            ['7px', '12px', '13px'],
        ), 'Oracle: what the hint writes reads every number but those.');

        $violations = $this->lint('/^[^1-12]$/');

        $this->assertCount(1, $violations);
        $this->assertSame('Suspicious range "1-12" at offset 3 refuses one digit, not a number from 1 to 12.', $violations[0]->message);
        $this->assertSame('A class reads one character: refuse the numbers with a lookahead before what reads one, as "(?!(?:[1-9]|1[0-2])(?!\d))\d+" for 1 to 12.', $violations[0]->hint);
    }

    #[Test]
    public function test_a_range_of_numbers_does_not_hide_another_range(): void
    {
        $this->assertSame(1, preg_match('/^[A-z1-12]$/', '^'), 'Oracle: "A-z" takes in the punctuation.');

        $this->assertSame([4, 1], array_column($this->lint('/[A-z1-12]/'), 'offset'));
        $this->assertSame([1, 6], array_column($this->lint('/[1-12,1-31]/'), 'offset'));
    }

    #[Test]
    public function test_a_range_of_numbers_is_not_covered_by_a_shorthand(): void
    {
        $this->assertSame(10, preg_match_all('/[1-12\d]/', '0123456789'), 'Oracle: "\d" reads the digits of "1-12" and all the others.');

        $this->assertSame([SuspiciousCharClassRangeRule::ID], array_column($this->lint('/[1-12\d]/'), 'id'));
        $this->assertSame(
            [DuplicateCharClassElementsRule::ID, DuplicateCharClassElementsRule::ID],
            array_column($this->lint('/[1-12\d]/', [SuspiciousCharClassRangeRule::ID => false, UselessCharClassRangeRule::ID => false]), 'id'),
        );
    }

    #[Test]
    public function test_the_other_class_rules_speak_when_the_range_rule_is_off(): void
    {
        $this->assertSame([2, 3], [preg_match_all('/[1-12]/', '0123456789'), preg_match_all('/[1-31]/', '0123456789')], 'Oracle: "1-1" is "1", and "1-3" holds the last "1".');
        $off = [SuspiciousCharClassRangeRule::ID => false];

        $this->assertSame([UselessCharClassRangeRule::ID], array_column($this->lint('/[1-12]/', $off), 'id'));
        $this->assertSame([RedundantCharClassRule::ID], array_column($this->lint('/[1-31]/', $off), 'id'));
    }

    #[Test]
    public function test_a_repeated_character_beside_a_range_of_numbers_is_still_reported(): void
    {
        $this->assertSame([1, 1, 0], [preg_match('/^[xx1-12]$/', 'x'), preg_match('/^[xx1-12]$/', '2'), preg_match('/^[xx1-12]$/', '12')], 'Oracle: one "x" is enough.');

        $this->assertSame([SuspiciousCharClassRangeRule::ID, RedundantCharClassRule::ID], $this->ids('/[xx1-12]/'));
    }

    /**
     * @return list<string>
     */
    private function ids(string $pattern): array
    {
        $ids = array_column($this->lint($pattern), 'id');
        rsort($ids);

        return $ids;
    }

    /**
     * @param array<string, bool> $rules
     *
     * @return list<RuleViolation>
     */
    private function lint(string $pattern, array $rules = []): array
    {
        return (new PatternLinter(rules: $rules))->analyze(Regex::create()->parse($pattern));
    }
}
