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
use PHPRegex\Linter\Rule\RedundantCharClassRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\SuspiciousCharClassRangeRule;
use PHPRegex\Linter\Rule\UselessCharClassRangeRule;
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
        yield 'one ten' => ['class' => '[10-19]', 'number' => '15', 'range' => '10-19', 'offset' => 2, 'from' => '10', 'to' => '19'];
        yield 'beside other members' => ['class' => '[a-z0-12]', 'number' => '10', 'range' => '0-12', 'offset' => 5, 'from' => '0', 'to' => '12'];
        yield 'up to a last digit past the next' => ['class' => '[1-15]', 'number' => '4', 'range' => '1-15', 'offset' => 2, 'from' => '1', 'to' => '15'];
        yield 'from two, the same digit twice' => ['class' => '[2-25]', 'number' => '7', 'range' => '2-25', 'offset' => 2, 'from' => '2', 'to' => '25'];
        yield 'a byte of seven bits' => ['class' => '[0-127]', 'number' => '4', 'range' => '0-127', 'offset' => 2, 'from' => '0', 'to' => '127'];
        yield 'the minutes' => ['class' => '[0-59]', 'number' => '7', 'range' => '0-59', 'offset' => 2, 'from' => '0', 'to' => '59'];
        yield 'the hours to midnight' => ['class' => '[1-24]', 'number' => '3', 'range' => '1-24', 'offset' => 2, 'from' => '1', 'to' => '24'];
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
    }

    #[Test]
    public function test_a_range_of_numbers_in_a_negated_class_has_its_own_message(): void
    {
        $this->assertSame([0, 1], [preg_match('/^[^1-12]$/', '1'), preg_match('/^[^1-12]$/', '7')], 'Oracle: the class refuses two digits.');
        $this->assertSame([0, 0, 1], array_map(
            static fn (string $number): int|false => preg_match('/^(?!(?:[1-9]|1[0-2])\b)\d+$/', $number),
            ['7', '12', '13'],
        ), 'Oracle: the lookahead the hint writes refuses the numbers.');

        $violations = $this->lint('/^[^1-12]$/');

        $this->assertCount(1, $violations);
        $this->assertSame('Suspicious range "1-12" at offset 3 refuses one digit, not a number from 1 to 12.', $violations[0]->message);
        $this->assertSame('A class reads one character: refuse the numbers with a lookahead, as "(?!(?:[1-9]|1[0-2])\b)" for 1 to 12.', $violations[0]->hint);
    }

    #[Test]
    public function test_a_range_of_numbers_does_not_hide_another_range(): void
    {
        $this->assertSame(1, preg_match('/^[A-z1-12]$/', '^'), 'Oracle: "A-z" takes in the punctuation.');

        $this->assertEqualsCanonicalizing([1, 4], array_column($this->lint('/[A-z1-12]/'), 'offset'));
        $this->assertSame([1, 6], array_column($this->lint('/[1-12,1-31]/'), 'offset'));
    }

    #[Test]
    public function test_a_range_of_numbers_is_not_covered_by_a_shorthand(): void
    {
        $this->assertSame([SuspiciousCharClassRangeRule::ID], array_column($this->lint('/[1-12\d]/'), 'id'));
        $this->assertSame(
            [DuplicateCharClassElementsRule::ID, DuplicateCharClassElementsRule::ID],
            array_column($this->lint('/[1-12\d]/', [SuspiciousCharClassRangeRule::ID => false, UselessCharClassRangeRule::ID => false]), 'id'),
        );
    }

    #[Test]
    public function test_the_other_class_rules_speak_when_the_range_rule_is_off(): void
    {
        $off = [SuspiciousCharClassRangeRule::ID => false];

        $this->assertSame([UselessCharClassRangeRule::ID], array_column($this->lint('/[1-12]/', $off), 'id'));
        $this->assertSame([RedundantCharClassRule::ID], array_column($this->lint('/[1-31]/', $off), 'id'));
    }

    #[Test]
    public function test_a_repeated_character_beside_a_range_of_numbers_is_still_reported(): void
    {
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
