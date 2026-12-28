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

namespace PHPRegex\Tests\Unit\Hir;

use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\Properties;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The properties of a pattern's Hir, and that they hold for every match PHP
 * reports on a few subjects.
 */
final class HirPropertiesTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * @param array{0: int, 1: int|null} $lengths
     */
    #[Test]
    #[DataProvider('provideLengths')]
    public function test_lengths_and_nullability(string $pattern, array $lengths, ?bool $nullable): void
    {
        $found = preg_match($pattern, '');
        $this->assertNotFalse($found, 'Oracle: PHP compiles '.$pattern);
        if (null !== $nullable) {
            $this->assertSame($nullable, 1 === $found, 'Oracle: what '.$pattern.' finds in an empty text.');
        }

        $properties = $this->properties($pattern);

        $this->assertSame($lengths, [$properties->minLength, $properties->maxLength], $pattern);
        $this->assertSame($nullable, $properties->nullable, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, lengths: array{0: int, 1: int|null}, nullable: bool|null}>
     */
    public static function provideLengths(): iterable
    {
        yield 'literal' => ['pattern' => '/abc/', 'lengths' => [3, 3], 'nullable' => false];
        yield 'code points under u' => ['pattern' => '/é+/u', 'lengths' => [1, null], 'nullable' => false];
        yield 'bytes without u' => ['pattern' => '/é/', 'lengths' => [2, 2], 'nullable' => false];
        yield 'optional' => ['pattern' => '/ab?c{2,3}/', 'lengths' => [3, 5], 'nullable' => false];
        yield 'star' => ['pattern' => '/(?:ab)*/', 'lengths' => [0, null], 'nullable' => true];
        yield 'alternation' => ['pattern' => '/a|bcd|/', 'lengths' => [0, 3], 'nullable' => true];
        yield 'zero repeats' => ['pattern' => '/a{0}b/', 'lengths' => [1, 1], 'nullable' => false];
        yield 'anchors read nothing' => ['pattern' => '/^\bab$/', 'lengths' => [2, 2], 'nullable' => false];
        yield 'lookarounds read nothing' => ['pattern' => '/(?=abc)a(?<!x)/', 'lengths' => [1, 1], 'nullable' => false];
        yield 'newline sequence' => ['pattern' => '/a\Rb/', 'lengths' => [3, 4], 'nullable' => false];
        yield 'grapheme cluster' => ['pattern' => '/\X/u', 'lengths' => [1, null], 'nullable' => false];
        yield 'backreference' => ['pattern' => '/(a)\1/', 'lengths' => [1, null], 'nullable' => false];
        yield 'only a backreference' => ['pattern' => '/\1(a)?/', 'lengths' => [0, null], 'nullable' => null];
        yield 'conditional' => ['pattern' => '/^(\()?blah(?(1)(\)))$/', 'lengths' => [4, 6], 'nullable' => false];
        yield 'accept ends the match' => ['pattern' => '/a(*ACCEPT)bc/', 'lengths' => [1, 3], 'nullable' => false];
        yield 'accept in a lookahead' => ['pattern' => '/(?=a(*ACCEPT))ab/', 'lengths' => [2, 2], 'nullable' => false];
        yield 'accept first' => ['pattern' => '/(*ACCEPT)a/', 'lengths' => [0, 1], 'nullable' => null];
        yield 'accept in a repeat' => ['pattern' => '/(?:a(*ACCEPT)b){2}/', 'lengths' => [1, 4], 'nullable' => false];
        yield 'accept in an optional repeat' => ['pattern' => '/c(?:a(*ACCEPT)b){0,2}/', 'lengths' => [1, 5], 'nullable' => false];
    }

    /**
     * @param list<int> $prefix
     * @param list<int> $suffix
     */
    #[Test]
    #[DataProvider('provideLiterals')]
    public function test_literal_prefix_and_suffix(string $pattern, array $prefix, array $suffix, ?string $literal): void
    {
        $properties = $this->properties($pattern);

        $this->assertSame($prefix, $properties->prefix, $pattern);
        $this->assertSame($suffix, $properties->suffix, $pattern);
        $this->assertSame(null === $literal ? null : self::codePoints($literal), $properties->literal, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: list<int>, suffix: list<int>, literal: string|null}>
     */
    public static function provideLiterals(): iterable
    {
        yield 'literal' => ['pattern' => '/abc/', 'prefix' => self::codePoints('abc'), 'suffix' => self::codePoints('abc'), 'literal' => 'abc'];
        yield 'common start of branches' => ['pattern' => '/foo(?:bar|baz)/', 'prefix' => self::codePoints('fooba'), 'suffix' => [], 'literal' => null];
        yield 'common end of branches' => ['pattern' => '/(?:xa|ya)\d/', 'prefix' => [], 'suffix' => [], 'literal' => null];
        yield 'shared end' => ['pattern' => '/(?:xa|ya)z/', 'prefix' => [], 'suffix' => self::codePoints('az'), 'literal' => null];
        yield 'anchors do not stop a literal' => ['pattern' => '/^ab$/', 'prefix' => self::codePoints('ab'), 'suffix' => self::codePoints('ab'), 'literal' => 'ab'];
        yield 'fixed repeat' => ['pattern' => '/(?:ab){3}/', 'prefix' => self::codePoints('ababab'), 'suffix' => self::codePoints('ababab'), 'literal' => 'ababab'];
        yield 'open repeat' => ['pattern' => '/x(?:ab){2,}y/', 'prefix' => self::codePoints('xabab'), 'suffix' => self::codePoints('aby'), 'literal' => null];
        yield 'optional start' => ['pattern' => '/a?bc/', 'prefix' => [], 'suffix' => self::codePoints('bc'), 'literal' => null];
        yield 'caseless has no literal' => ['pattern' => '/ab/i', 'prefix' => [], 'suffix' => [], 'literal' => null];
        yield 'single character class' => ['pattern' => '/[a]b/', 'prefix' => self::codePoints('ab'), 'suffix' => self::codePoints('ab'), 'literal' => 'ab'];
        yield 'accept' => ['pattern' => '/ab(*ACCEPT)cd/', 'prefix' => self::codePoints('ab'), 'suffix' => [], 'literal' => null];
        yield 'unicode' => ['pattern' => '/éa/u', 'prefix' => [0xE9, 0x61], 'suffix' => [0xE9, 0x61], 'literal' => 'éa'];
    }

    #[Test]
    public function test_first_and_last_sets(): void
    {
        $properties = $this->properties('/(?:a|b?c)\d*[xy]/');

        $this->assertSame([[0x61, 0x63]], $properties->first?->ranges);
        $this->assertSame([[0x78, 0x79]], $properties->last?->ranges);
    }

    /**
     * The first characters of thousands of branches are read once for all of
     * them, and not again for each branch after it.
     */
    #[Test]
    public function test_the_first_set_of_thousands_of_branches(): void
    {
        $branches = static fn (int $size): string => implode('|', array_map(static fn (int $at): string => \sprintf('\x{%X}', 0x4E00 + 2 * $at), range(0, $size - 1)));
        $this->assertSame(1, preg_match('/'.$branches(64).'/u', "\u{4E7E}"));
        $this->assertSame(0, preg_match('/'.$branches(64).'/u', "\u{4E7D}"));

        $first = $this->properties('/'.$branches(64).'/u')->first;
        $this->assertInstanceOf(CharSet::class, $first);
        $this->assertCount(64, $first->ranges);

        $tree = Regex::create(['cache' => null])->parse('/'.$branches(8192).'/u');
        $this->assertLinearTime(static function () use ($tree): void {
            (new HirTranslator())->translate($tree);
        }, 2048, 'First characters of branches');
    }

    /**
     * Nor are the first characters of items that may be missing read again
     * for each item after them.
     */
    #[Test]
    public function test_the_first_set_of_thousands_of_items_that_may_be_missing(): void
    {
        $items = static fn (int $size): string => '/'.implode('', array_map(static fn (int $at): string => \sprintf('\x{%X}?', 0x20000 + 2 * $at), range(0, $size - 1))).'b/u';
        $this->assertSame([1, 0], [preg_match($items(64), "\u{2007E}b"), preg_match($items(64), "\u{2007E}")]);

        $first = $this->properties($items(64))->first;
        $this->assertInstanceOf(CharSet::class, $first);
        $this->assertCount(65, $first->ranges);

        $tree = Regex::create(['cache' => null, 'max_pattern_length' => 1_000_000])->parse($items(4 * 5000));
        $this->assertLinearTime(static function () use ($tree): void {
            (new HirTranslator())->translate($tree);
        }, 5000, 'First characters of items that may be missing');
    }

    /**
     * Nor are the characters of all the branches kept side by side: under
     * "u" each "\w" holds hundreds of ranges, the same ones.
     */
    #[Test]
    public function test_the_first_set_of_branches_that_share_most_characters(): void
    {
        $branches = static fn (int $size): string => implode('|', array_map(static fn (int $at): string => \sprintf('[\w\x{%X}]', 0x2190 + 2 * $at), range(0, $size - 1)));
        $this->assertSame([1, 1, 0], [preg_match('/^(?:'.$branches(3).')$/u', 'é'), preg_match('/^(?:'.$branches(3).')$/u', "\u{2194}"), preg_match('/^(?:'.$branches(3).')$/u', "\u{2193}")]);

        $peaks = [];
        foreach ([64, 256] as $size) {
            $tree = Regex::create(['cache' => null])->parse('/'.$branches($size).'/u');
            $read = static fn () => (new HirTranslator())->translate($tree);
            $first = $read()->properties->first;
            $this->assertInstanceOf(CharSet::class, $first);
            $this->assertCount(\count($this->properties('/\w/u')->first->ranges ?? []) + $size, $first->ranges);

            gc_collect_cycles();
            PeakMemory::reset();
            $before = memory_get_usage();
            $hir = $read();
            $peaks[$size] = memory_get_peak_usage() - max($before, memory_get_usage());
            unset($hir);
        }

        $this->requiresPhp('8.2', 'The peak memory of a read', 'has no memory_reset_peak_usage()');
        // The sets of the branches themselves are in what the tree takes.
        $this->assertLessThan(1024 * 1024, $peaks[256], \sprintf('%d bytes for 64 branches, %d for 256.', $peaks[64], $peaks[256]));
    }

    #[Test]
    public function test_caseless_sets_hold_what_pcre_folds(): void
    {
        $properties = $this->properties('/(?:k|s)+/iu');

        // The Kelvin sign and the long s match too.
        $this->assertSame([[0x4B, 0x4B], [0x53, 0x53], [0x6B, 0x6B], [0x73, 0x73], [0x17F, 0x17F], [0x212A, 0x212A]], $properties->first?->ranges);
    }

    #[Test]
    public function test_an_unknown_part_makes_the_first_set_unknown(): void
    {
        $this->assertNull($this->properties('/(a)?\1b/')->first);
        $this->assertInstanceOf(CharSet::class, $this->properties('/(a)\1b/')->first);
    }

    #[Test]
    public function test_capture_count_and_regularity(): void
    {
        $this->assertSame(3, $this->properties('/(a)(?:(b)|(c))/')->captureCount);
        $this->assertSame(2, $this->properties('/(a)(?=(b))/')->captureCount);

        $this->assertTrue($this->properties('/(a|b)*?c+/')->regular);
        $this->assertFalse($this->properties('/a++/')->regular);
        $this->assertFalse($this->properties('/(?>a)/')->regular);
        $this->assertFalse($this->properties('/^a/')->regular);
        $this->assertFalse($this->properties('/(a)\1/')->regular);
    }

    #[Test]
    public function test_a_long_literal_is_cut(): void
    {
        $properties = $this->properties('/'.str_repeat('a', Properties::MAX_LITERAL + 10).'/');

        $this->assertSame(Properties::MAX_LITERAL + 10, $properties->minLength);
        $this->assertNull($properties->literal);
        $this->assertCount(Properties::MAX_LITERAL, $properties->prefix);
    }

    #[Test]
    public function test_concatenated_literals_respect_the_limit(): void
    {
        $this->assertSame(1, preg_match('/^a{128}b{128}$/', str_repeat('a', 128).str_repeat('b', 128)));
        $this->assertSame(1, preg_match('/^a{128}b{128}c(d)$/', str_repeat('a', 128).str_repeat('b', 128).'cd'));

        $atLimit = $this->properties('/a{128}b{128}/');
        $expected = [...array_fill(0, 128, 0x61), ...array_fill(0, 128, 0x62)];

        $this->assertSame($expected, $atLimit->literal);
        $this->assertSame($expected, $atLimit->prefix);
        $this->assertSame($expected, $atLimit->suffix);

        $overLimit = $this->properties('/a{128}b{128}c(d)/');

        $this->assertNull($overLimit->literal);
        $this->assertSame(258, $overLimit->minLength);
        $this->assertSame(258, $overLimit->maxLength);
        $this->assertFalse($overLimit->nullable);
        $this->assertSame($expected, $overLimit->prefix);
        $this->assertSame([...array_fill(0, 126, 0x61), ...array_fill(0, 128, 0x62), 0x63, 0x64], $overLimit->suffix);
        $this->assertSame(1, $overLimit->captureCount);
        $this->assertTrue($overLimit->regular);
        $this->assertSame([[0x61, 0x61]], $overLimit->first?->ranges);
        $this->assertSame([[0x64, 0x64]], $overLimit->last?->ranges);
    }

    #[Test]
    public function test_concatenation_stops_accumulating_once_the_literal_is_cut(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a concatenation', 'has no memory_reset_peak_usage()');

        $parts = array_fill(0, 500, Properties::literal(array_fill(0, Properties::MAX_LITERAL, 0x61)));

        PeakMemory::reset();
        $before = memory_get_peak_usage();
        $properties = Properties::concat($parts);
        $grown = memory_get_peak_usage() - $before;

        $this->assertNull($properties->literal);
        $this->assertSame(500 * Properties::MAX_LITERAL, $properties->minLength);
        // Gluing every part would hold 128,000 code points, about 2 MiB.
        $this->assertLessThan(512 * 1024, $grown, 'The concatenation grew the memory by '.$grown.' bytes.');
    }

    #[Test]
    public function test_huge_repeats_do_not_overflow(): void
    {
        $properties = $this->properties('/(?:(?:(?:(?:a{65535}){65535}){65535}){65535}){65535}/');

        $this->assertSame(\PHP_INT_MAX, $properties->minLength);
        $this->assertNull($properties->maxLength);
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideMatches')]
    public function test_the_properties_hold_every_match_php_reports(string $pattern, array $subjects): void
    {
        $properties = $this->properties($pattern);
        $unicode = str_contains(substr($pattern, (int) strrpos($pattern, '/')), 'u');
        $matched = 0;

        foreach ($subjects as $subject) {
            $this->assertNotFalse(preg_match_all($pattern, $subject, $matches));
            foreach ($matches[0] as $text) {
                $characters = Utf8::decode($text, $unicode);
                $this->assertNotNull($characters);
                $length = \count($characters);
                $context = \sprintf('%s on %s, match %s', $pattern, json_encode($subject), json_encode($text));
                $matched++;

                $this->assertGreaterThanOrEqual($properties->minLength, $length, $context);
                if (null !== $properties->maxLength) {
                    $this->assertLessThanOrEqual($properties->maxLength, $length, $context);
                }

                if (false === $properties->nullable) {
                    $this->assertGreaterThan(0, $length, $context);
                }

                if ($length > 0 && null !== $properties->first) {
                    $this->assertTrue($properties->first->contains($characters[0]), $context);
                }

                if ($length > 0 && null !== $properties->last) {
                    $this->assertTrue($properties->last->contains($characters[$length - 1]), $context);
                }

                $this->assertSame($properties->prefix, \array_slice($characters, 0, \count($properties->prefix)), $context);
                if ([] !== $properties->suffix) {
                    $this->assertSame($properties->suffix, \array_slice($characters, -\count($properties->suffix)), $context);
                }

                if (null !== $properties->literal) {
                    $this->assertSame($properties->literal, $characters, $context);
                }
            }
        }

        $this->assertGreaterThan(0, $matched, $pattern);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideMatches(): iterable
    {
        yield 'kelvin sign' => ['/k+/iu', ["\u{212A}k", 'K', 'xk']];
        yield 'long s' => ['/(?:s|t)+$/iu', ["a\u{17F}T", 'ss']];
        yield 'letters' => ['/\p{L}+\d/u', ['héllo9', '中文1']];
        yield 'word under u' => ['/\w+/u', ['été', 'naïve_1']];
        yield 'option in a branch' => ['/(?:x(?i)b|a)c/', ['Ac', 'xBc', 'ac']];
        yield 'newline sequence' => ['/a\Rb/', ["a\r\nb", "a\nb"]];
        yield 'accept' => ['/a(*ACCEPT)bc/', ['abc', 'a']];
        yield 'accept in a branch' => ['/(A(A|B(*ACCEPT)|C)D)(E)/', ['AB', 'AADE']];
        yield 'accept in a repeat' => ['/(?:a(*ACCEPT)b){2}/', ['abab', 'a']];
        yield 'accept in an optional repeat' => ['/c(?:a(*ACCEPT)b){0,2}/', ['c', 'cab']];
        yield 'conditional' => ['/^(\()?blah(?(1)(\)))$/', ['blah', '(blah)']];
        yield 'backreference' => ['/(a|bc)\1/', ['aa', 'bcbc']];
        yield 'lazy' => ['/<.+?>/', ['<a><b>']];
        yield 'possessive' => ['/\d++[a-f]/', ['123a', '9f']];
        yield 'lookbehind' => ['/(?<=@)\w+/', ['me@host']];
        yield 'multiline' => ['/^\w+$/m', ["ab\ncd"]];
        yield 'dot under s' => ['/a.b/s', ["a\nb"]];
        yield 'caseless class' => ['/[a-c]+/i', ['xABCx']];
        yield 'ascii only fold without u' => ['/k/i', ['K']];
    }

    private function properties(string $regex): Properties
    {
        return (new HirTranslator())->translate(Regex::create(['cache' => null])->parse($regex))->properties;
    }

    /**
     * @return list<int>
     */
    private static function codePoints(string $text): array
    {
        return Utf8::decode($text, true) ?? [];
    }
}
