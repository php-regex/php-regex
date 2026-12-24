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

        $violations = $this->lint('/^'.$class.'$/');

        $this->assertCount(1, $violations, $class);
        $this->assertSame(SuspiciousCharClassRangeRule::ID, $violations[0]->id);
        $this->assertSame(\sprintf('Suspicious range "%s" at offset %d matches one digit, not a number from %s to %s.', $range, $offset, $from, $to), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + \strlen($range), $violations[0]->end);
        $this->assertSame('A class matches one character: write the numbers as an alternation, as "(?:[1-9]|1[0-2])" for 1 to 12.', $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{string, string, string, int, string, string}>
     */
    public static function provideNumberRanges(): iterable
    {
        yield 'the months' => ['[1-12]', '12', '1-12', 2, '1', '12'];
        yield 'the days' => ['[1-31]', '4', '1-31', 2, '1', '31'];
        yield 'the hours' => ['[0-23]', '4', '0-23', 2, '0', '23'];
        yield 'a byte' => ['[0-255]', '3', '0-255', 2, '0', '255'];
        yield 'a percentage' => ['[1-100]', '5', '1-100', 2, '1', '100'];
        yield 'two digits at most' => ['[0-99]', '42', '0-99', 2, '0', '99'];
        yield 'up to fifty' => ['[1-50]', '7', '1-50', 2, '1', '50'];
        yield 'two digits on both sides' => ['[10-20]', '15', '10-20', 2, '10', '20'];
        yield 'one ten' => ['[10-19]', '15', '10-19', 2, '10', '19'];
        yield 'beside other members' => ['[a-z0-12]', '10', '0-12', 5, '0', '12'];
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
     * @return iterable<string, array{string, string}>
     */
    public static function provideListsOfDigits(): iterable
    {
        yield 'every digit' => ['[0-9]', '0123456789'];
        yield 'every digit, the zero last' => ['[1-90]', '1234567890'];
        yield 'a digit apart' => ['[1-35]', '1235'];
        yield 'a digit apart, the largest' => ['[0-59]', '0123459'];
        yield 'two ranges' => ['[2-57-9]', '2345789'];
        yield 'two ranges and a digit between' => ['[0-235-9]', '012356789'];
        yield 'a range that goes down once read as numbers' => ['[90-12]', '0129'];
        yield 'digits before the range only' => ['[13-5]', '1345'];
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
