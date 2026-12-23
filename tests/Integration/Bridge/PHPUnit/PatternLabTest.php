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

namespace PHPRegex\Tests\Integration\Bridge\PHPUnit;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\PHPUnit\PatternLab;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The machinery behind the assertions: one parser for the process, so the
 * trees and the verdicts it keeps serve every assertion that reads the same
 * pattern again.
 */
final class PatternLabTest extends TestCase
{
    #[Test]
    public function test_the_parser_is_created_once_and_held_for_the_process(): void
    {
        $this->assertSame(PatternLab::parser(), PatternLab::parser());
    }

    /**
     * The assertions judge for the PHP running them, as the engine they
     * run each attempt on does.
     */
    #[Test]
    public function test_the_parser_judges_for_the_running_php(): void
    {
        $this->assertEquals(PcreTarget::runtime(), PatternLab::parser()->target());
    }

    /**
     * A pattern that does not parse fails the attempt with the library's
     * message, then the line at fault with a caret under it.
     */
    #[Test]
    public function test_a_pattern_that_does_not_parse_fails_with_its_message_and_snippet(): void
    {
        $attempt = PatternLab::run('/a(/', 'a', []);

        $this->assertNull($attempt->matched);
        $this->assertSame("Expected ) at end of input (found eof).\nLine 1: a(\n".str_repeat(' ', 10).'^', $attempt->failure);
    }

    #[Test]
    public function test_export_preserves_ordinary_values(): void
    {
        $this->assertSame("[true, false, null, 42, 1.5, 'a\\\\b\\'c']", PatternLab::export([true, false, null, 42, 1.5, "a\\b'c"]));
        $this->assertSame("['name' => ['value', 2]]", PatternLab::export(['name' => ['value', 2]]));
        $this->assertSame('[…]', PatternLab::export(['deep'], 8));
    }

    #[Test]
    public function test_export_bounds_shared_children_and_resets_its_budget(): void
    {
        $value = ['leaf'];
        for ($depth = 0; $depth < 5; $depth++) {
            $value = array_fill(0, 10, $value);
        }

        $rendered = PatternLab::export($value);

        $this->assertLessThanOrEqual(8192, \strlen($rendered));
        $this->assertStringContainsString('…', $rendered);
        $this->assertLessThanOrEqual(256, substr_count($rendered, 'leaf'));
        $this->assertSame("['leaf']", PatternLab::export(['leaf']));
    }

    /**
     * The budget is 256 values, the array itself counted: 255 items fit,
     * the 256th is cut.
     */
    #[Test]
    public function test_export_spends_a_budget_of_256_values(): void
    {
        $this->assertSame('['.implode(', ', range(1, 255)).']', PatternLab::export(range(1, 255)));
        $this->assertStringEndsWith(', 255, …', PatternLab::export(range(1, 256)));
    }

    /**
     * Arrays nest to depth 8: the ninth is shown as "[…]".
     */
    #[Test]
    public function test_export_shows_the_ninth_nested_array_as_an_ellipsis(): void
    {
        $nested = [1];
        for ($level = 0; $level < 8; $level++) {
            $nested = [$nested];
        }

        $this->assertSame('[[[[[[[[[…]]]]]]]]]', PatternLab::export($nested));
    }

    /**
     * 8,189 bytes fit whole, three left for the ellipsis; one more is cut,
     * and a part that finds no room left is cut to nothing.
     */
    #[Test]
    public function test_export_fills_the_ceiling_exactly(): void
    {
        $this->assertSame("'".str_repeat('x', 8187)."'", PatternLab::export(str_repeat('x', 8187)));
        $this->assertSame("'".str_repeat('x', 8188).'…', PatternLab::export(str_repeat('x', 8188)));
        $this->assertSame("['".str_repeat('x', 8186)."'…", PatternLab::export([str_repeat('x', 8186)]));
    }

    /**
     * Once cut, nothing more is written: the "]" that would fit in the bytes
     * a split character leaves is not appended.
     */
    #[Test]
    public function test_export_writes_nothing_after_the_cut(): void
    {
        $export = PatternLab::export([str_repeat('€', 4000), 1]);

        $this->assertTrue(mb_check_encoding($export, 'UTF-8'));
        $this->assertStringEndsWith('€…', $export);
    }

    /**
     * A cut on a lead byte keeps it out: "é" is C3 A9, and with the quote in
     * front a lead byte stands at the ceiling, so the message holds 4,094
     * whole characters, and no lead byte is taken for a continuation one.
     */
    #[Test]
    public function test_export_cuts_before_a_lead_byte_at_the_ceiling(): void
    {
        $this->assertSame("'".str_repeat('é', 4094).'…', PatternLab::export(str_repeat('é', 5000)));
    }

    /**
     * A run of bytes 0x80 to 0xBF is no UTF-8: each byte is written as
     * "\x80", and the cut never falls inside one.
     */
    #[Test]
    public function test_export_escapes_a_long_run_of_continuation_bytes(): void
    {
        $export = PatternLab::export(str_repeat("\x80", 10000));

        $this->assertSame("'".str_repeat('\x80', 2047).'…', $export);
    }

    /**
     * What a reader cannot see is written as an escape: the C0 controls, DEL
     * and every byte that is no UTF-8. Valid UTF-8 stays as it is, and a
     * backslash is doubled, so "\\n" written out is no newline.
     */
    #[Test]
    #[DataProvider('provideInvisibleBytes')]
    public function test_export_escapes_what_a_reader_cannot_see(string $value, string $expected): void
    {
        $this->assertSame($expected, PatternLab::export($value));
    }

    /**
     * @return iterable<string, array{value: string, expected: string}>
     */
    public static function provideInvisibleBytes(): iterable
    {
        yield 'NUL' => ['value' => "x\0z", 'expected' => "'x\\0z'"];
        yield 'tab' => ['value' => "a\tb", 'expected' => "'a\\tb'"];
        yield 'newline and carriage return' => ['value' => "a\r\nb", 'expected' => "'a\\r\\nb'"];
        yield 'other C0 controls and DEL' => ['value' => "\x01\x1B\x7F", 'expected' => "'\\x01\\x1B\\x7F'"];
        yield 'a byte that is no UTF-8' => ['value' => "a\xFF", 'expected' => "'a\\xFF'"];
        yield 'a cut UTF-8 sequence' => ['value' => "\xE2\x82", 'expected' => "'\\xE2\\x82'"];
        yield 'an overlong form' => ['value' => "\xC0\x80\xE0\x80\x80", 'expected' => "'\\xC0\\x80\\xE0\\x80\\x80'"];
        yield 'a surrogate' => ['value' => "\xED\xA0\x80", 'expected' => "'\\xED\\xA0\\x80'"];
        yield 'past the last code point' => ['value' => "\xF4\x90\x80\x80", 'expected' => "'\\xF4\\x90\\x80\\x80'"];
        yield 'a four-byte sequence cut short' => ['value' => "\xF0\x9F\x98a", 'expected' => "'\\xF0\\x9F\\x98a'"];
        yield 'valid UTF-8 stays' => ['value' => "é€\u{1F600}\u{85}", 'expected' => "'é€\u{1F600}\u{85}'"];
        yield 'a written backslash is no escape' => ['value' => 'a\nb', 'expected' => "'a\\\\nb'"];
    }

    /**
     * The cut keeps a doubled backslash and an escaped quote whole: the two
     * bytes left after the NUL escapes take the "x" only, never "x\" alone.
     */
    #[Test]
    #[DataProvider('provideEscapesAtTheCut')]
    public function test_export_keeps_a_backslash_or_quote_escape_whole_at_the_cut(string $value, string $expected): void
    {
        $this->assertSame($expected, PatternLab::export($value));
    }

    /**
     * @return iterable<string, array{value: string, expected: string}>
     */
    public static function provideEscapesAtTheCut(): iterable
    {
        yield 'a backslash' => ['value' => str_repeat("\0", 4093).'x\\', 'expected' => "'".str_repeat('\0', 4093).'x…'];
        yield 'a quote' => ['value' => str_repeat("\0", 4093)."x'", 'expected' => "'".str_repeat('\0', 4093).'x…'];
        yield 'a backslash that fits' => ['value' => str_repeat("\0", 4092).'\\', 'expected' => "'".str_repeat('\0', 4092)."\\\\'"];
    }

    /**
     * Visible text is told from bytes a reader cannot see without changing
     * any setting: with ini_set() disabled, "abé" is still written as it is.
     */
    #[Test]
    public function test_export_reads_visible_text_where_ini_set_is_disabled(): void
    {
        $script = 'require '.var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true).';'
            .'echo json_encode([function_exists("ini_set"), \PHPRegex\PHPUnit\PatternLab::export("ab\u{e9}\0")]);';
        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'disable_functions=ini_set', '-r', $script],
            ProcessPipes::descriptors(),
            $pipes,
        );
        $this->assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors.$output);

        $this->assertSame([false, "'abé\\0'"], json_decode($output, true), $errors.$output);
    }

    /**
     * The visible runs are read under PHP's default limits: a suite that
     * runs with a small backtrack limit still reads "abc" as written, not as
     * escapes.
     */
    #[Test]
    public function test_export_reads_a_visible_run_under_a_small_backtrack_limit(): void
    {
        $jit = (string) \ini_get('pcre.jit');
        $backtrackLimit = (string) \ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            // The oracle: the run is no answer under that limit.
            $run = preg_match('/\G(?:[\x20-\x7E])++/', 'abc');
            $error = preg_last_error();

            $export = PatternLab::export('abc');
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }

        // Read with the limits back: an assertion may run a regex of its own.
        $this->assertFalse($run);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);
        $this->assertSame("'abc'", $export);
    }

    /**
     * Two subjects the engine tells apart are never printed alike, nor with
     * a byte the reader cannot see.
     */
    #[Test]
    public function test_export_tells_apart_subjects_differing_by_an_invisible_byte(): void
    {
        $this->assertSame(1, preg_match('/^x\0z$/', "x\0z"));
        $this->assertSame(0, preg_match('/^x\0z$/', 'x z'));
        $this->assertSame(0, preg_match('/^x\0z$/', 'x\0z'));

        $exports = array_map(PatternLab::export(...), ["x\0z", 'x z', 'x\0z', "a\tb", 'a b', "a\xA0b"]);

        $this->assertSame($exports, array_values(array_unique($exports)));
        foreach ($exports as $export) {
            $this->assertTrue(mb_check_encoding($export, 'UTF-8'));
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $export);
        }
    }

    /**
     * The cut falls on a character boundary: "€" takes three bytes, and the
     * message keeps whole ones before the ellipsis.
     */
    #[Test]
    public function test_export_cuts_a_long_string_between_characters(): void
    {
        $export = PatternLab::export(str_repeat('€', 10000));

        $this->assertTrue(mb_check_encoding($export, 'UTF-8'));
        $this->assertStringStartsWith("'€€€", $export);
        $this->assertStringEndsWith('€…', $export);
        $this->assertLessThanOrEqual(8192, \strlen($export));
    }

    #[Test]
    public function test_export_bounds_large_strings_and_keys_before_escaping(): void
    {
        $value = str_repeat("'\\", 100_000);
        foreach ([$value, [$value => $value], array_fill(0, 1000, $value)] as $input) {
            $rendered = PatternLab::export($input);
            $this->assertLessThanOrEqual(8192, \strlen($rendered));
            $this->assertStringContainsString('…', $rendered);
        }
    }
}
