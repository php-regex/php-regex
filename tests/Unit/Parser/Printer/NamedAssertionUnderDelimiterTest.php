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

namespace PHPRegex\Tests\Unit\Parser\Printer;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\Printer\PatternFormatter;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under a delimiter its symbol holds, "!" for "(?!", "=" for "(?=", "?"
 * for any of them, ">" for "(?>", a lookaround or an atomic group can only
 * be written by its name, "(*nla:", "(*pla:", "(*atomic:": PHP ends the
 * pattern at the delimiter, and escaped it is a literal. Every printer
 * writes it by a name there.
 */
final class NamedAssertionUnderDelimiterTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'b', 'ab', 'ba', 'aa', 'bb', 'aab', 'abb', 'bab'];

    #[Test]
    #[DataProvider('provideNamedAssertions')]
    public function test_every_printer_writes_the_assertion_by_a_name_the_delimiter_does_not_end(string $pattern, string $symbolic, string $normalized): void
    {
        // Oracle: the pattern compiles under its delimiter, its symbolic
        // spelling does not.
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        $this->assertFalse(@preg_match($symbolic, ''), $symbolic);

        $tree = RegexParser::create(['cache' => null])->parse($pattern);

        $this->assertSame($pattern, $tree->accept(PatternPrinter::asWritten()));
        $this->assertSame($normalized, $tree->accept(PatternPrinter::normalized()));
        $this->assertSame($normalized, $tree->accept(PatternPrinter::pretty()));

        $formatter = new PatternFormatter(8);
        foreach ([$normalized, $formatter->format($tree)->pattern, $formatter->compact($tree)->pattern] as $printed) {
            foreach (self::SUBJECTS as $subject) {
                $this->assertSame(self::allMatches($pattern, $subject), self::allMatches($printed, $subject), \sprintf('%s and %s differ on "%s".', $pattern, $printed, $subject));
            }
        }
    }

    #[Test]
    public function test_the_optimizer_drops_a_flag_nothing_reads_beside_a_named_assertion(): void
    {
        $this->assertSame(1, preg_match('!a(*nla:b)!s', 'ac'));
        $this->assertSame(1, preg_match('!a(*nla:b)!', 'ac'));

        $this->assertSame('!a(*nla:b)!', (new Optimizer(RegexParser::create(['cache' => null])))->optimize('!a(*nla:b)!s')->optimized);
    }

    /**
     * A string callout is quoted with the first of its delimiters that is
     * not the pattern's.
     */
    #[Test]
    #[DataProvider('provideStringCallouts')]
    public function test_a_string_callout_is_not_quoted_with_the_delimiter(string $pattern, string $symbolic, string $normalized): void
    {
        // Oracle: the pattern compiles, quoted with "\"" it would not.
        $this->assertSame(1, preg_match($pattern, 'a'));
        $this->assertFalse(@preg_match($symbolic, 'a'));

        $tree = RegexParser::create(['cache' => null])->parse($pattern);

        $this->assertSame($pattern, $tree->accept(PatternPrinter::asWritten()));
        $this->assertSame($normalized, $tree->accept(PatternPrinter::normalized()));
        $this->assertSame('/(?C"x")a/', RegexParser::create(['cache' => null])->parse("/(?C'x')a/")->accept(PatternPrinter::normalized()));
    }

    /**
     * @return iterable<string, array{pattern: string, symbolic: string, normalized: string}>
     */
    public static function provideStringCallouts(): iterable
    {
        yield 'a callout quoted with "\'" under "\""' => ['pattern' => "\"(?C'x')a\"", 'symbolic' => '"(?C"x")a"', 'normalized' => "\"(?C'x')a\""];
        yield 'a callout quoted with braces under "\""' => ['pattern' => '"(?C{x})a"', 'symbolic' => '"(?C"x")a"', 'normalized' => "\"(?C'x')a\""];
    }

    /**
     * @return iterable<string, array{pattern: string, symbolic: string, normalized: string}>
     */
    public static function provideNamedAssertions(): iterable
    {
        yield 'a negative lookahead under "!"' => ['pattern' => '!a(*nla:b)!', 'symbolic' => '!a(?!b)!', 'normalized' => '!a(*nla:b)!'];
        yield 'a negative lookahead by its long name under "!"' => ['pattern' => '!a(*negative_lookahead:b)!', 'symbolic' => '!a(?!b)!', 'normalized' => '!a(*nla:b)!'];
        yield 'a negative lookbehind under "!"' => ['pattern' => '!(*nlb:b)a!', 'symbolic' => '!(?<!b)a!', 'normalized' => '!(*nlb:b)a!'];
        yield 'a positive lookahead under "="' => ['pattern' => '=a(*pla:b)=', 'symbolic' => '=a(?=b)=', 'normalized' => '=a(*pla:b)='];
        yield 'a positive lookbehind under "="' => ['pattern' => '=(*positive_lookbehind:a)b=', 'symbolic' => '=(?<=a)b=', 'normalized' => '=(*plb:a)b='];
        yield 'a lookahead condition under "="' => ['pattern' => '=(?(*pla:a)ab|b)=', 'symbolic' => '=(?(?=a)ab|b)=', 'normalized' => '=(?(*pla:a)ab|b)='];
        yield 'a non-atomic lookahead under "?"' => ['pattern' => '?(*napla:a)a?', 'symbolic' => '?(?*a)a?', 'normalized' => '?(*napla:a)a?'];
        yield 'a non-atomic lookbehind under "?"' => ['pattern' => '?a(*non_atomic_positive_lookbehind:a)?', 'symbolic' => '?a(?<*a)?', 'normalized' => '?a(*naplb:a)?'];
        yield 'an atomic group under ">"' => ['pattern' => '>(*atomic:a|ab)b>', 'symbolic' => '>(?>a|ab)b>', 'normalized' => '>(*atomic:a|ab)b>'];
    }

    /**
     * @return array<mixed>|false
     */
    private static function allMatches(string $pattern, string $subject): array|false
    {
        if (false === @preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE)) {
            return false;
        }

        return $matches;
    }
}
