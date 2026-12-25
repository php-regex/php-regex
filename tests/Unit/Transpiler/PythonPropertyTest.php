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

use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\PropertyNameTables;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Python's re names no property of Unicode: one of few ranges is written by
 * them, as the running PCRE2 reads it.
 */
final class PythonPropertyTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * The sets here are the same in every version of Unicode.
     */
    #[Test]
    #[DataProvider('provideProperties')]
    public function test_a_property_is_written_by_its_ranges(string $pattern, string $flags, string $alike, string $printed): void
    {
        $caseless = str_contains($flags, 'i') ? 'i' : '';
        $this->assertSame(
            ClassSetProvider::query($alike, str_contains($flags, 'u'), '')?->ranges,
            ClassSetProvider::query($pattern, str_contains($flags, 'u'), $caseless)?->ranges,
            $pattern.' is '.$alike.' to PCRE',
        );

        $this->assertSame($printed, Regex::create()->transpile('/'.$pattern.'/'.$flags, 'python')->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, flags: string, alike: string, printed: string}>
     */
    public static function provideProperties(): iterable
    {
        yield 'the controls' => ['pattern' => '\p{Cc}', 'flags' => 'u', 'alike' => '[\x{0}-\x{1F}\x{7F}-\x{9F}]', 'printed' => '[\x00-\x1F\x7F-\x9F]'];
        yield 'all but the controls' => ['pattern' => '\P{Cc}', 'flags' => 'u', 'alike' => '[^\x{0}-\x{1F}\x{7F}-\x{9F}]', 'printed' => '[^\x00-\x1F\x7F-\x9F]'];
        yield 'a caret' => ['pattern' => '\p{^Cc}', 'flags' => 'u', 'alike' => '[^\x{0}-\x{1F}\x{7F}-\x{9F}]', 'printed' => '[^\x00-\x1F\x7F-\x9F]'];
        yield 'the spaces, past the first plane none' => ['pattern' => '\pZ', 'flags' => 'u', 'alike' => '[ \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]', 'printed' => '[\x20\xA0\u1680\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]'];
        yield 'the private use, past it' => ['pattern' => '\p{Co}', 'flags' => 'u', 'alike' => '[\x{E000}-\x{F8FF}\x{F0000}-\x{FFFFD}\x{100000}-\x{10FFFD}]', 'printed' => '[\uE000-\uF8FF\U000F0000-\U000FFFFD\U00100000-\U0010FFFD]'];
        yield 'in a class' => ['pattern' => '[\p{Zl}_a\p{Cc}]', 'flags' => 'u', 'alike' => '[\x{0}-\x{1F}_a\x{7F}-\x{9F}\x{2028}]', 'printed' => '[\x00-\x1F_a\x7F-\x9F\u2028]'];
        yield 'in a negated class' => ['pattern' => '[^\p{Cc}a-z]', 'flags' => 'u', 'alike' => '[^\x{0}-\x{1F}a-z\x{7F}-\x{9F}]', 'printed' => '[^\x00-\x1Fa-z\x7F-\x9F]'];
        yield 'beside its complement' => ['pattern' => '[\p{Cc}\P{Cc}]', 'flags' => 'u', 'alike' => '[\x{0}-\x{10FFFF}]', 'printed' => '[\s\S]'];
        // The case of what a property takes is folded by Python alone.
        yield 'under i' => ['pattern' => '[\p{Cc}k]', 'flags' => 'iu', 'alike' => '[\x{0}-\x{1F}Kk\x{7F}-\x{9F}\x{212A}]', 'printed' => '(?-i:[\x00-\x1FKk\x7F-\x9F\u212A])'];
        yield 'without u, in ASCII' => ['pattern' => '[\p{Nd}_]', 'flags' => '', 'alike' => '[0-9_]', 'printed' => '[0-9_]'];
        yield 'any character' => ['pattern' => '\p{Any}', 'flags' => 'u', 'alike' => '[\x{0}-\x{10FFFF}]', 'printed' => '[\s\S]'];
    }

    /**
     * What a script holds moves with Unicode: the ranges are those of the
     * running PCRE2, and the note names its version.
     */
    #[Test]
    public function test_the_note_names_the_unicode_the_ranges_come_from(): void
    {
        $release = explode(' ', \PCRE_VERSION)[0];
        $unicode = PropertyNameTables::RELEASES[$release] ?? null;
        $this->assertSame([1, 1, 0], [preg_match('/^[\p{Hiragana}_]$/u', "\u{3042}"), preg_match('/^[\p{Hiragana}_]$/u', '_'), preg_match('/^[\p{Hiragana}_]$/u', 'a')]);
        $result = Regex::create()->transpile('/[\p{Hiragana}_]/u', 'python');

        $this->assertSame(1, preg_match('/^\[(?:[\w-]|\\\\x\w{2}|\\\\u\w{4}|\\\\U\w{8})+\]$/D', $result->pattern), $result->pattern);
        $this->assertSame(
            ClassSetProvider::query('[\p{Hiragana}_]', true, '')?->ranges,
            ClassSetProvider::query((string) preg_replace(['/\\\\u(\w{4})/', '/\\\\U(\w{8})/'], '\\x{$1}', $result->pattern), true, '')?->ranges,
        );
        $this->assertSame(
            ['Wrote "[\p{Hiragana}_]" as the characters PCRE2 '.$release.' takes for it'.(null === $unicode ? '' : ', by Unicode '.$unicode).': Python re names no property.'],
            $result->notes,
        );
    }

    #[Test]
    #[DataProvider('provideLongProperties')]
    public function test_a_property_of_many_ranges_is_refused(string $atom, string $held, string $left): void
    {
        $this->assertSame([1, 0], [preg_match('/^'.$atom.'$/u', $held), preg_match('/^'.$atom.'$/u', $left)]);
        $set = ClassSetProvider::query($atom, true, '');
        $this->assertInstanceOf(CharSet::class, $set);
        $ranges = min(\count($set->ranges), \count(CharSet::universe(true)->subtract($set)->ranges));
        $this->assertGreaterThan(100, $ranges);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Python re names no property, and "'.$atom.'" is '.$ranges.' ranges of characters, where 100 at most are written out: write the characters to match.');

        Regex::create()->transpile('/a'.$atom.'/u', 'python');
    }

    /**
     * @return iterable<string, array{atom: string, held: string, left: string}>
     */
    public static function provideLongProperties(): iterable
    {
        yield 'the letters' => ['atom' => '\p{L}', 'held' => 'é', 'left' => '1'];
        yield 'all but the letters' => ['atom' => '\P{L}', 'held' => '1', 'left' => 'é'];
        yield 'the letters in a class' => ['atom' => '[^\pL\d_]', 'held' => '!', 'left' => 'é'];
        yield 'the numbers' => ['atom' => '\p{N}', 'held' => '7', 'left' => 'a'];
    }

    /**
     * Without u PCRE reads a byte as the character of its value: the first
     * byte of "ж", D0, is a letter to it.
     */
    #[Test]
    public function test_a_property_that_takes_bytes_past_ascii_is_refused(): void
    {
        $this->assertSame(1, preg_match('/^\p{Lu}/', 'ж'));
        $this->assertSame(0, preg_match('/^\p{Lu}/u', 'ж'));

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Without u PCRE takes bytes above 0x7F for "\p{Lu}", where Python re reads characters. Adding u does not carry the pattern either: Python re names no property, and');

        Regex::create()->transpile('/a\p{Lu}/', 'python');
    }

    #[Test]
    public function test_a_case_property_under_i_is_refused(): void
    {
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, preg_match('/^[\p{Lu}\d]$/i', 'a'));
        $this->assertSame([1, 1], [preg_match('/^[\p{Lu}\d]$/i', 'A'), preg_match('/^[\p{Lu}\d]$/i', '7')]);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('A case property under /i cannot be carried into Python re: PCRE2 reads \p{Lu}, \p{Ll} and \p{Lt} as any cased letter from 10.45 and as themselves before.');

        Regex::create()->transpile('/[\p{Lu}\d]/i', 'python');
    }

    /**
     * A bare script name is the script alone before 10.40, and takes the
     * characters it is used with from there: an engine lists its own.
     */
    #[Test]
    public function test_a_script_another_release_reads_otherwise_is_refused(): void
    {
        $this->requiresPcre2('10.40', 'an engine that takes the script extensions');
        // U+0342 is of no script of its own, and used with Greek.
        $this->assertSame([1, 0], [preg_match('/^\p{Greek}$/u', "\u{342}"), preg_match('/^\p{sc:Greek}$/u', "\u{342}")]);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Python re names no property, and PCRE2 '.explode(' ', \PCRE_VERSION)[0].', which lists the characters here, reads "\p{Greek}" otherwise than the release the pattern is read for: write the characters to match.');

        Regex::create(['pcre_version' => '10.39'])->transpile('/\p{Greek}/u', 'python');
    }

    #[Test]
    public function test_a_category_every_release_reads_alike_is_written(): void
    {
        $controls = [];
        for ($codePoint = 0; $codePoint <= 0xFF; $codePoint++) {
            if (1 === preg_match('/^\p{Cc}$/Du', (string) mb_chr($codePoint, 'UTF-8'))) {
                $controls[] = $codePoint;
            }
        }
        $this->assertSame([...range(0, 0x1F), ...range(0x7F, 0x9F)], $controls);

        $this->assertSame('[\x00-\x1F\x7F-\x9F]', Regex::create(['pcre_version' => '10.39'])->transpile('/\p{Cc}/u', 'python')->pattern);
    }
}
