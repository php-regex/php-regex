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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * From PCRE2 10.43 a lookbehind may read several lengths, and the JIT then
 * ends the subject where the lookbehind is asked: "$", "\b" and a lookahead
 * at the end of it do not see what follows, and "^" under m, which holds
 * after no newline that ends the subject, fails there. The interpreter
 * reads on, and so does every target.
 *
 * The rows were measured on PCRE2 10.44 and 10.50, with the JIT and without;
 * before 10.43 PCRE2 refuses such a lookbehind.
 */
final class LookbehindUnderTheJitWarningTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    #[Test]
    #[DataProvider('provideLookbehindsTheJitCuts')]
    public function test_an_item_the_jit_reads_as_at_the_end_of_the_subject_is_warned_of(string $pattern, string $subject, bool $interpreted, string $lookbehind, int $at, string $item, int $itemAt): void
    {
        $this->assertSame($lookbehind, substr($pattern, 1 + $at, \strlen($lookbehind)));
        $this->assertSame($item, substr($pattern, 1 + $itemAt, \strlen($item)));
        if (PcreTarget::runtime()->supports(PcreFeature::VariableLengthLookbehind)) {
            if (self::runsTheJit()) {
                $this->assertSame($interpreted ? 0 : 1, preg_match($pattern, $subject), 'the JIT');
            }

            $this->assertSame($interpreted ? 1 : 0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'the interpreter');
        }

        $warning = \sprintf('In the lookbehind "%s" at offset %d the JIT of PCRE2 10.43 and later reads "%s" at offset %d as if the subject ended with the text behind, and this target reads on: the two may differ. PCRE2 reads on too in a pattern that opens with "(*NO_JIT)".', $lookbehind, $at, $item, $itemAt);
        foreach (['javascript', 'html_pattern'] as $dialect) {
            foreach (['10.43', '10.44', '10.50'] as $release) {
                $this->assertSame([$warning], array_values(preg_grep('/the JIT/', self::warningsFor($pattern, $dialect, $release)) ?: []), $dialect.' for '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, interpreted: bool, lookbehind: string, at: int, item: string, itemAt: int}>
     */
    public static function provideLookbehindsTheJitCuts(): iterable
    {
        yield 'a lookahead' => ['pattern' => '/(?<=[a-z]{1,3}(?=[A-Z]))[A-Z]/', 'subject' => 'abC', 'interpreted' => true, 'lookbehind' => '(?<=[a-z]{1,3}(?=[A-Z]))', 'at' => 0, 'item' => '(?=[A-Z])', 'itemAt' => 14];
        yield 'a negative lookahead' => ['pattern' => '/(?<=a{1,2}(?!b))b/', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}(?!b))', 'at' => 0, 'item' => '(?!b)', 'itemAt' => 10];
        yield 'a boundary' => ['pattern' => '/(?<=\w{1,3}\b)b/', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=\w{1,3}\b)', 'at' => 0, 'item' => '\b', 'itemAt' => 11];
        yield 'no boundary' => ['pattern' => '/(?<=\w{1,3}\B)b/', 'subject' => 'ab', 'interpreted' => true, 'lookbehind' => '(?<=\w{1,3}\B)', 'at' => 0, 'item' => '\B', 'itemAt' => 11];
        yield 'a dollar' => ['pattern' => '/(?<=a{1,2}$)b/', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}$)', 'at' => 0, 'item' => '$', 'itemAt' => 10];
        yield 'a dollar under m' => ['pattern' => '/(?<=a{1,2}$)b/m', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}$)', 'at' => 0, 'item' => '$', 'itemAt' => 10];
        yield 'a start of line, before what may read nothing' => ['pattern' => '/(?<=^ {0,8})b/m', 'subject' => "a\nb", 'interpreted' => true, 'lookbehind' => '(?<=^ {0,8})', 'at' => 0, 'item' => '^', 'itemAt' => 4];
        yield 'the end of the subject' => ['pattern' => '/(?<=a{1,2}\z)b/', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}\z)', 'at' => 0, 'item' => '\z', 'itemAt' => 10];
        yield 'the end of the subject, or its last newline' => ['pattern' => '/(?<=a{1,2}\Z)b/', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}\Z)', 'at' => 0, 'item' => '\Z', 'itemAt' => 10];
        yield 'a dollar before the newline behind' => ['pattern' => '/(?<=a{1,2}$\n)b/', 'subject' => "a\nb", 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}$\n)', 'at' => 0, 'item' => '$', 'itemAt' => 10];
        yield 'in a negative lookbehind' => ['pattern' => '/(?<!a{1,2}(?!b))b/', 'subject' => 'ab', 'interpreted' => true, 'lookbehind' => '(?<!a{1,2}(?!b))', 'at' => 0, 'item' => '(?!b)', 'itemAt' => 10];
        yield 'a lookahead longer than the text after it' => ['pattern' => '/(?<=a{1,2}(?=ab)a)b/', 'subject' => 'aab', 'interpreted' => true, 'lookbehind' => '(?<=a{1,2}(?=ab)a)', 'at' => 0, 'item' => '(?=ab)', 'itemAt' => 10];
        yield 'a lookahead of any length' => ['pattern' => '/(?<=a{1,2}(?=a+b)a)b/', 'subject' => 'aab', 'interpreted' => true, 'lookbehind' => '(?<=a{1,2}(?=a+b)a)', 'at' => 0, 'item' => '(?=a+b)', 'itemAt' => 10];
        yield 'a lookahead that ends with a boundary' => ['pattern' => '/(?<=a{1,2}(?=a\b)a)b/', 'subject' => 'aab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}(?=a\b)a)', 'at' => 0, 'item' => '(?=a\b)', 'itemAt' => 10];
        yield 'in one alternative, another of several lengths' => ['pattern' => '/(?<=a(?=b)|cc?)b/', 'subject' => 'ab', 'interpreted' => true, 'lookbehind' => '(?<=a(?=b)|cc?)', 'at' => 0, 'item' => '(?=b)', 'itemAt' => 5];
        yield 'behind a group of two lengths' => ['pattern' => '/(?<=(?:a|bb)(?=b))b/', 'subject' => 'ab', 'interpreted' => true, 'lookbehind' => '(?<=(?:a|bb)(?=b))', 'at' => 0, 'item' => '(?=b)', 'itemAt' => 12];
        yield 'in the group of two lengths, alone' => ['pattern' => '/(?<=(?:a(?=b)|cc))b/', 'subject' => 'ab', 'interpreted' => true, 'lookbehind' => '(?<=(?:a(?=b)|cc))', 'at' => 0, 'item' => '(?=b)', 'itemAt' => 8];
        yield 'in a lookbehind of one length inside it' => ['pattern' => '/(?<=a{1,2}(?<=a\b))b/', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}(?<=a\b))', 'at' => 0, 'item' => '\b', 'itemAt' => 15];
        yield 'in the lookbehind inside one of one length' => ['pattern' => '/(?<=a(?<=a{1,2}(?=b)))b/', 'subject' => 'ab', 'interpreted' => true, 'lookbehind' => '(?<=a{1,2}(?=b))', 'at' => 5, 'item' => '(?=b)', 'itemAt' => 15];
        yield 'behind another lookbehind' => ['pattern' => '/(?<=a)(?<=a{1,2}\b)b/', 'subject' => 'ab', 'interpreted' => false, 'lookbehind' => '(?<=a{1,2}\b)', 'at' => 6, 'item' => '\b', 'itemAt' => 16];
        yield 'under u' => ['pattern' => '/(?<=é{1,2}(?!b))b/u', 'subject' => 'éb', 'interpreted' => false, 'lookbehind' => '(?<=é{1,2}(?!b))', 'at' => 0, 'item' => '(?!b)', 'itemAt' => 11];
        yield 'of characters of two and three bytes, without u' => ['pattern' => '/(?<=(?:é|漢)(?!b))b/', 'subject' => 'éb', 'interpreted' => false, 'lookbehind' => '(?<=(?:é|漢)(?!b))', 'at' => 0, 'item' => '(?!b)', 'itemAt' => 14];
    }

    /**
     * Python takes a lookbehind of one length in characters, which PCRE
     * counts in bytes without u.
     */
    #[Test]
    public function test_python_is_warned_of_a_lookbehind_of_one_length_in_characters_and_several_in_bytes(): void
    {
        if (PcreTarget::runtime()->supports(PcreFeature::VariableLengthLookbehind)) {
            if (self::runsTheJit()) {
                $this->assertSame(1, preg_match('/(?<=(?:é|漢)(?!b))b/', 'éb'));
            }

            $this->assertSame(0, preg_match(PcreInterpreter::pattern('/(?<=(?:é|漢)(?!b))b/'), 'éb'));
        }

        $this->assertCount(1, preg_grep('/^In the lookbehind .* the JIT of PCRE2 10\.43 and later reads "\(\?!b\)" at offset 14 /', self::warningsFor('/(?<=(?:é|漢)(?!b))b/', 'python', '10.44')) ?: []);
        $this->assertSame([], self::warningsFor('/(?<=(?:é|漢)(?!b))b/u', 'python', '10.44'));
    }

    /**
     * What an item reads stops where the lookbehind does, or no alternative
     * of the lookbehind has several lengths.
     */
    #[Test]
    #[DataProvider('provideLookbehindsReadWhole')]
    public function test_a_lookbehind_the_jit_reads_whole_is_not_warned_of(string $pattern): void
    {
        if (false !== @preg_match($pattern, '')) {
            foreach (self::words() as $subject) {
                $this->assertSame(preg_match(PcreInterpreter::pattern($pattern), $subject, $interpreted, \PREG_OFFSET_CAPTURE), preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), $subject);
                $this->assertSame($interpreted, $matches, $subject);
            }
        } else {
            $this->assertFalse(PcreTarget::runtime()->supports(PcreFeature::VariableLengthLookbehind));
        }

        foreach (['10.44', '10.50'] as $release) {
            $this->assertSame([], preg_grep('/the JIT/', self::warningsFor($pattern, 'javascript', $release)), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookbehindsReadWhole(): iterable
    {
        yield 'of one length' => ['pattern' => '/(?<=a(?=b))b/'];
        yield 'of one length, a lookahead of several' => ['pattern' => '/(?<=a(?=(?:b|cc)))b/'];
        yield 'of an alternative of each length' => ['pattern' => '/(?<=a(?=b)|bb(?=c))b/'];
        yield 'of an alternative of each length, with spaces' => ['pattern' => '/(?<= a (?=b) | bb (?=c) )b/x'];
        yield 'of several lengths, and nothing that looks on' => ['pattern' => '/(?<=a{1,2})b/'];
        yield 'a boundary at its start' => ['pattern' => '/(?<=\ba{1,2})b/'];
        yield 'a boundary before a letter' => ['pattern' => '/(?<=a{1,2}\b-)b/'];
        yield 'a lookahead no longer than the text after it' => ['pattern' => '/(?<=a{1,2}(?=a)a)b/'];
        yield 'a dollar two characters from the end' => ['pattern' => '/(?<=a{1,2}$\nb)b/'];
        yield 'a dollar under m before the newline behind' => ['pattern' => '/(?<=a{1,2}$\n)b/m'];
        yield 'a boundary outside it' => ['pattern' => '/(?<=\w{1,2})\bb/'];
        yield 'the start of the subject at the end of it' => ['pattern' => '/(?<=\w{0,2}^)b/'];
        yield 'a start of line before a letter' => ['pattern' => '/(?<=^a{1,2})b/m'];
        yield 'a lookahead that refuses everything' => ['pattern' => '/(?<=a{1,2}|b(?!))b/'];
    }

    /**
     * Before 10.43 PCRE2 compiles no lookbehind of several lengths.
     */
    #[Test]
    public function test_a_lookahead_in_an_alternative_of_one_length_is_read_whole_before_10_43(): void
    {
        $this->assertSame([1, 1], [preg_match('/(?<=a(?=b)|bb(?=c))b/', 'ab'), preg_match(PcreInterpreter::pattern('/(?<=a(?=b)|bb(?=c))b/'), 'ab')]);
        $this->assertSame([], self::warningsFor('/(?<=a(?=b)|bb(?=c))b/', 'javascript', '10.42'));
    }

    #[Test]
    public function test_nested_lookbehinds_are_read_in_linear_time(): void
    {
        $nested = static fn (int $depth): string => '/'.str_repeat('(?<=a{1,2}', $depth).str_repeat('b)', $depth).'b/';
        $this->assertSame([], self::warningsFor($nested(3), 'javascript', '10.44'));

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.44']);
        $this->assertLinearTime(static function (int $depth) use ($nested, $parser): void {
            (new Transpiler($parser))->transpile($nested($depth), 'javascript');
        }, 100, 'lookbehinds of several lengths in one another');
    }

    /**
     * @return array<int, string>
     */
    private static function warningsFor(string $pattern, string $dialect, string $release): array
    {
        return (new Transpiler(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->transpile($pattern, $dialect)->warnings;
    }

    /**
     * Each word of up to four characters.
     *
     * @return list<string>
     */
    private static function words(): array
    {
        $words = $last = [''];
        for ($length = 1; $length <= 4; $length++) {
            $longer = [];
            foreach ($last as $word) {
                foreach (['a', 'b', 'c', '-', "\n"] as $character) {
                    $longer[] = $word.$character;
                }
            }

            $last = $longer;
            $words = [...$words, ...$longer];
        }

        return $words;
    }
}
