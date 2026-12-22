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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The modern spelling the Modernizer would write, "\g{1}" for "\1" or
 * "\b(?=\w)" for "[[:<:]]", is left out where the delimiter would end the
 * pattern inside it: the item stays as written, or takes a name without it
 * where the target reads one.
 */
final class ModernizerUnderDelimiterTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'aa', 'ab', ' a', 'a b', 'ba', 'aab'];

    #[Test]
    #[DataProvider('provideItemsKeptAsWritten')]
    public function test_an_item_whose_modern_spelling_holds_the_delimiter_stays_as_written(string $pattern, string $modern, string $expected): void
    {
        // Oracle: the pattern compiles, its modern spelling under the same
        // delimiter does not.
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        $this->assertFalse(@preg_match($modern, ''), $modern);

        $printed = RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer())->accept(PatternPrinter::normalized());

        $this->assertSame($expected, $printed);
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match_all($pattern, $subject, $before, \PREG_OFFSET_CAPTURE), preg_match_all($printed, $subject, $after, \PREG_OFFSET_CAPTURE), $subject);
            $this->assertSame($before, $after, $subject);
        }
    }

    #[Test]
    public function test_the_modern_spelling_stays_under_another_delimiter(): void
    {
        $this->assertSame(1, preg_match('/(a)\g{1}/', 'aa'));

        $this->assertSame('/(a)\g{1}/', RegexParser::create(['cache' => null])->parse('/(a)\1/')->accept(new Modernizer())->accept(PatternPrinter::normalized()));
        $this->assertSame('{(a)\g{1}}', RegexParser::create(['cache' => null])->parse('{(a)\1}')->accept(new Modernizer())->accept(PatternPrinter::normalized()));
    }

    /**
     * "(*pla:" and "(*plb:" hold neither "=" nor "?", and PCRE2 reads them
     * from 10.33: a target before it, or none, keeps the word edge.
     */
    #[Test]
    public function test_a_word_edge_is_named_under_its_delimiter_from_the_release_that_reads_the_name(): void
    {
        foreach (['=[[:<:]]a=' => '=\b(*pla:\w)a=', '?a[[:>:]]?' => '?a\b(*plb:\w)?', '=[[:<:]]*a=' => '=\b(*pla:\w)*a='] as $pattern => $named) {
            foreach (['10.32' => $pattern, '10.33' => $named] as $release => $expected) {
                $parser = RegexParser::create(['cache' => null, 'pcre_version' => $release, 'runtime_pcre_validation' => false]);
                $this->assertSame($expected, $parser->parse($pattern)->accept(new Modernizer($parser->target()))->accept(PatternPrinter::normalized()), $release);
            }

            foreach (self::SUBJECTS as $subject) {
                $this->assertSame(preg_match_all($pattern, $subject, $before, \PREG_OFFSET_CAPTURE), preg_match_all($named, $subject, $after, \PREG_OFFSET_CAPTURE), $subject);
                $this->assertSame($before, $after, $subject);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, modern: string, expected: string}>
     */
    public static function provideItemsKeptAsWritten(): iterable
    {
        yield 'a reference under "}"' => ['pattern' => '}(a)\1}', 'modern' => '}(a)\g{1}}', 'expected' => '}(a)\1}'];
        yield 'a start of word under ")"' => ['pattern' => ')[[:<:]]a)', 'modern' => ')\b(?=\w)a)', 'expected' => ')[[:<:]]a)'];
        yield 'an end of word under ")"' => ['pattern' => ')a[[:>:]])', 'modern' => ')a\b(?<=\w))', 'expected' => ')a[[:>:]])'];
        yield 'a start of word under "="' => ['pattern' => '=[[:<:]]a=', 'modern' => '=\b(?=\w)a=', 'expected' => '=[[:<:]]a='];
        yield 'an end of word under "?"' => ['pattern' => '?a[[:>:]]?', 'modern' => '?a\b(?<=\w)?', 'expected' => '?a[[:>:]]?'];
    }
}
