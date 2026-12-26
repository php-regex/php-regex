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
use PHPRegex\Tests\Support\LinearTimeAssertions;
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
    use LinearTimeAssertions;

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
        yield 'a name in braces no group has' => ['pattern' => '/^DB_HOST=.*$/m', 'subject' => 'DB_HOST=a', 'replacement' => 'DB_HOST=${DB_HOST}', 'result' => 'DB_HOST=${DB_HOST}', 'expected' => []];
        yield 'a name in braces, the group under another name' => ['pattern' => '/(?<year>\d+)/', 'subject' => '2026', 'replacement' => '[${Year}]', 'result' => '[${Year}]', 'expected' => []];
        yield 'a name after a dollar' => ['pattern' => '/(?<year>\d+)-(?<month>\d+)/', 'subject' => '2026-12', 'replacement' => '$month/$year', 'result' => '$month/$year', 'expected' => [
            ['Replacement text $month is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${2}, the number of the group "month".'],
            ['Replacement text $year is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${1}, the number of the group "year".'],
        ]];
        yield 'a name two groups of the pattern have' => ['pattern' => '/(?J)(?<n>n)|(?<n>o)/', 'subject' => 'o', 'replacement' => '$n', 'result' => '$n', 'expected' => [
            ['Replacement text $n is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', null],
        ]];
        yield 'a name two branches give one number' => ['pattern' => '/(?|(?<n>n)|(?<n>o))/', 'subject' => 'o', 'replacement' => '$n', 'result' => '$n', 'expected' => [
            ['Replacement text $n is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${1}, the number of the group "n".'],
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

        $this->assertSame($expected, self::flat(ReplacementReferences::mistakes($replacement, [[$pattern, self::numbering($pattern)]], false, 'preg_replace()')));
    }

    /**
     * One replacement meets every pattern; one that varies with the
     * pattern is wrong only where no pattern defines its group. Each
     * reference comes with what is wrong of it for each pattern.
     */
    #[Test]
    public function test_a_replacement_that_varies_with_the_pattern_is_wrong_for_all_of_them_or_not_at_all(): void
    {
        foreach (['$2' => ['', 'b'], '$3$3' => ['', '']] as $replacement => $results) {
            $this->assertSame($results, [self::replaced('/(a)/', $replacement, 'a'), self::replaced('/(a)(b)/', $replacement, 'ab')]);
        }

        $one = ['/(a)/', self::numbering('/(a)/')];
        $two = ['/(a)(b)/', self::numbering('/(a)(b)/')];

        $this->assertSame(
            ['Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.'],
            array_column(self::flat(ReplacementReferences::mistakes('$2', [$one, $two], false, 'preg_replace()')), 0),
        );
        $this->assertSame([], ReplacementReferences::mistakes('$2', [$one, $two], true, 'preg_replace()'));
        $mistakes = ReplacementReferences::mistakes('$3$3', [$one, $two], true, 'preg_replace()');
        $this->assertSame(['$3'], array_keys($mistakes));
        $this->assertCount(2, $mistakes['$3']);
    }

    /**
     * PHP leaves a name in the result whatever the pattern: that one of
     * them names no group so does not make it right for the others. The
     * number to write is told when it is the same for all that have it.
     */
    #[Test]
    #[DataProvider('provideNamesOfSomePatterns')]
    public function test_a_name_is_wrong_as_soon_as_one_pattern_names_a_group_so(string $other, ?string $hint): void
    {
        foreach (['${y}', '$y'] as $reference) {
            $this->assertSame([$reference.'b', $reference], [self::replaced('/(?<y>a)/', $reference, 'ab'), self::replaced($other, $reference, 'ab')]);
        }

        $patterns = [[$other, self::numbering($other)], ['/(?<y>a)/', self::numbering('/(?<y>a)/')]];
        foreach ([false, true] as $together) {
            foreach (['${y}', '$y'] as $reference) {
                $this->assertSame(
                    [$reference => [['Replacement text '.$reference.' is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', $hint]]],
                    ReplacementReferences::mistakes($reference, $patterns, $together, 'preg_replace()'),
                );
            }
        }
    }

    /**
     * @return iterable<string, array{other: string, hint: string|null}>
     */
    public static function provideNamesOfSomePatterns(): iterable
    {
        yield 'the other names none' => ['other' => '/(a)(b)/', 'hint' => 'Write ${1}, the number of the group "y".'];
        yield 'the other gives the name the same number' => ['other' => '/(?<y>a)(b)/', 'hint' => 'Write ${1}, the number of the group "y".'];
        yield 'the other gives the name another number' => ['other' => '/(a)(?<y>b)/', 'hint' => null];
    }

    /**
     * PHP reads two digits at most, in braces or not: "${100}" is text, as
     * "${n}" is, and is never the number to write.
     */
    #[Test]
    #[DataProvider('provideNumbersOfANamedGroup')]
    public function test_the_number_to_write_is_told_where_php_reads_it(int $number, string $result, ?string $hint): void
    {
        $pattern = '/'.str_repeat('()', $number - 1).'(?<n>b)/';
        $this->assertSame([$result, '${n}', '$n'], array_map(static fn (string $reference): ?string => self::replaced($pattern, $reference, 'b'), ['${'.$number.'}', '${n}', '$n']));

        foreach (['${n}', '$n'] as $reference) {
            $this->assertSame(
                [$reference => [['Replacement text '.$reference.' is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', $hint]]],
                ReplacementReferences::mistakes($reference, [[$pattern, self::numbering($pattern)]], false, 'preg_replace()'),
            );
        }
    }

    /**
     * @return iterable<string, array{number: int, result: string, hint: string|null}>
     */
    public static function provideNumbersOfANamedGroup(): iterable
    {
        yield 'the last number PHP reads' => ['number' => 99, 'result' => 'b', 'hint' => 'Write ${99}, the number of the group "n".'];
        yield 'the first number PHP leaves as text' => ['number' => 100, 'result' => '${100}', 'hint' => null];
        yield 'a number far past it' => ['number' => 250, 'result' => '${250}', 'hint' => null];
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
     * One reference written many times beside a long pattern is judged once,
     * and the pattern shown once.
     */
    #[Test]
    public function test_a_reference_repeated_beside_a_long_pattern_is_judged_in_linear_time(): void
    {
        $this->assertSame('', self::replaced('/abab/', '$9$9', 'abab'));

        $this->assertLinearTime(function (int $size): void {
            $pattern = '/'.str_repeat('ab', $size).'/';
            $mistakes = ReplacementReferences::mistakes(str_repeat('$9', $size), [[$pattern, self::numbering('/a/')]], false, 'preg_replace()');

            $this->assertSame(['$9'], array_keys($mistakes));
        }, 1024, 'A reference to a missing group and "ab"');
    }

    private static function replaced(string $pattern, string $replacement, string $subject): ?string
    {
        return preg_replace($pattern, $replacement, $subject);
    }

    /**
     * @param array<string, non-empty-list<array{string, string|null}>> $mistakes
     *
     * @return list<array{string, string|null}>
     */
    private static function flat(array $mistakes): array
    {
        return array_merge(...array_values($mistakes));
    }

    /**
     * @throws ExceptionInterface
     */
    private static function numbering(string $pattern): GroupNumbering
    {
        return (new GroupNumberingCollector())->collect(RegexParser::create()->parse($pattern));
    }
}
