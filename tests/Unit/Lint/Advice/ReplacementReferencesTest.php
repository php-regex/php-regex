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

namespace PHPRegex\Tests\Unit\Lint\Advice;

use PHPRegex\Linter\Advice\ReplacementReferences;
use PHPRegex\Parser\Analysis\GroupNumbering;
use PHPRegex\Parser\Analysis\GroupNumberingCollector;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a replacement refers to, read as preg_replace() reads it: each row
 * says what the engine writes for the subject, in the method that asserts
 * the finding.
 */
final class ReplacementReferencesTest extends TestCase
{
    /**
     * @return iterable<string, array{pattern: string, subject: string, replacement: string, result: string, expected: list<array{string, string|null}>}>
     */
    public static function provideReplacements(): iterable
    {
        yield 'a group the pattern has' => ['pattern' => '/(a)(b)/', 'subject' => 'ab', 'replacement' => '$2-\1-${0}', 'result' => 'b-a-ab', 'expected' => []];
        yield 'one digit past the groups' => ['pattern' => '/(a)/', 'subject' => 'a', 'replacement' => '[$2]', 'result' => '[]', 'expected' => [
            ['Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.', null],
        ]];
        yield 'two digits past the groups' => ['pattern' => '/(a)(b)/', 'subject' => 'ab', 'replacement' => '[$10]', 'result' => '[]', 'expected' => [
            ['Replacement reference $10 names group 10, but /(a)(b)/ has 2 capturing groups: preg_replace() substitutes an empty string.', 'Two digits are read after "$": write ${1}0 for group 1 followed by "0".'],
        ]];
        yield 'two digits after a backslash' => ['pattern' => '/(a)/', 'subject' => 'a', 'replacement' => '[\10]', 'result' => '[]', 'expected' => [
            ['Replacement reference \10 names group 10, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.', 'Two digits are read after "\": write ${1}0 for group 1 followed by "0".'],
        ]];
        yield 'one group, then a digit' => ['pattern' => '/(a)/', 'subject' => 'a', 'replacement' => '[${1}0]', 'result' => '[a0]', 'expected' => []];
        yield 'group 10 where it exists' => ['pattern' => '/(a)(b)(c)(d)(e)(f)(g)(h)(i)(j)/', 'subject' => 'abcdefghij', 'replacement' => '[$10]', 'result' => '[j]', 'expected' => []];
        yield 'a third digit is text' => ['pattern' => '/(a)(b)(c)(d)(e)(f)(g)(h)(i)(j)/', 'subject' => 'abcdefghij', 'replacement' => '[$100]', 'result' => '[j0]', 'expected' => []];
        yield 'an escaped reference is text' => ['pattern' => '/(a)/', 'subject' => 'a', 'replacement' => '[\$2 \\\\2]', 'result' => '[$2 \2]', 'expected' => []];
        yield 'a name in braces' => ['pattern' => '/(?<year>\d+)/', 'subject' => '2026', 'replacement' => '[${year}]', 'result' => '[${year}]', 'expected' => [
            ['Replacement text ${year} is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${1}, the number of the group "year".'],
        ]];
        yield 'a name in braces no group has' => ['pattern' => '/(\d+)/', 'subject' => '2026', 'replacement' => '[${year}]', 'result' => '[${year}]', 'expected' => [
            ['Replacement text ${year} is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', '/(\d+)/ has no group named "year" either; refer to a group by its number, as in ${1}.'],
        ]];
        yield 'a name after a dollar' => ['pattern' => '/(?<year>\d+)-(?<month>\d+)/', 'subject' => '2026-12', 'replacement' => '$month/$year', 'result' => '$month/$year', 'expected' => [
            ['Replacement text $month is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${2}, the number of the group "month".'],
            ['Replacement text $year is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${1}, the number of the group "year".'],
        ]];
        yield 'text after a dollar no group is named' => ['pattern' => '/(?<year>\d+)/', 'subject' => '2026', 'replacement' => '$years $this $', 'result' => '$years $this $', 'expected' => []];
        yield 'an escaped name' => ['pattern' => '/(?<year>\d+)/', 'subject' => '2026', 'replacement' => '\${year} \$year', 'result' => '${year} $year', 'expected' => []];
        yield 'one mistake twice' => ['pattern' => '/(a)/', 'subject' => 'a', 'replacement' => '$2$2', 'result' => '', 'expected' => [
            ['Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.', null],
        ]];
    }

    /**
     * @param list<array{string, string|null}> $expected
     */
    #[Test]
    #[DataProvider('provideReplacements')]
    public function test_the_references_are_those_the_engine_reads(string $pattern, string $subject, string $replacement, string $result, array $expected): void
    {
        $this->assertSame($result, preg_replace($pattern, $replacement, $subject));

        $this->assertSame($expected, ReplacementReferences::mistakes($replacement, [[$pattern, self::numbering($pattern)]], false, 'preg_replace()'));
    }

    /**
     * One replacement meets every pattern; one that varies with the
     * pattern is wrong only where no pattern defines its group.
     */
    #[Test]
    public function test_a_replacement_that_varies_with_the_pattern_is_wrong_for_all_of_them_or_not_at_all(): void
    {
        $one = ['/(a)/', self::numbering('/(a)/')];
        $two = ['/(a)(b)/', self::numbering('/(a)(b)/')];

        $this->assertSame(
            ['Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.'],
            array_column(ReplacementReferences::mistakes('$2', [$one, $two], false, 'preg_replace()'), 0),
        );
        $this->assertSame([], ReplacementReferences::mistakes('$2', [$one, $two], true, 'preg_replace()'));
        $this->assertCount(2, ReplacementReferences::mistakes('$3', [$one, $two], true, 'preg_replace()'));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRefusedPatterns(): iterable
    {
        yield 'a group left open' => ['pattern' => '/(a/'];
        yield 'no delimiter' => ['pattern' => 'a'];
    }

    /**
     * A pattern nobody can read may define any group.
     */
    #[Test]
    #[DataProvider('provideRefusedPatterns')]
    public function test_a_pattern_that_cannot_be_read_gives_no_mistake(string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, ''));

        $this->assertSame([], ReplacementReferences::mistakes('$2', [[$pattern, null]], false, 'preg_replace()'));
        $this->assertSame([], ReplacementReferences::mistakes('$2', [[$pattern, null], ['/a/', self::numbering('/a/')]], true, 'preg_replace()'));
    }

    /**
     * @throws ExceptionInterface
     */
    private static function numbering(string $pattern): GroupNumbering
    {
        return (new GroupNumberingCollector())->collect(RegexParser::create()->parse($pattern));
    }
}
