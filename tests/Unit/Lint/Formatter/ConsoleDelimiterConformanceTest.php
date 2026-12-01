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

namespace PHPRegex\Tests\Unit\Lint\Formatter;

use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\Formatter\ConsoleFormatter;
use PHPRegex\Linter\Formatter\OutputConfiguration;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\ColourEnvironment;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The console report reads the delimiter and the flags as PHP does: PHP
 * skips the leading bytes C's isspace() accepts (space, \t, \n, \v, \f, \r)
 * and refuses a NUL delimiter ("Delimiter must not be alphanumeric,
 * backslash, or NUL byte").
 *
 * Under /x a rewrite is shown line by line, its change block marked "---";
 * any other rewrite is shown on one line, its newlines escaped.
 */
final class ConsoleDelimiterConformanceTest extends TestCase
{
    use ColourEnvironment;

    use PcreGates;

    private const LINE_DIFF_MARKER = "\n         ---\n";

    protected function setUp(): void
    {
        $this->clearColourEnvironment(['COLORTERM' => 'truecolor']);
    }

    protected function tearDown(): void
    {
        $this->restoreColourEnvironment();
    }

    /**
     * @return iterable<string, array{lead: string}>
     */
    public static function provideLeadingWhitespace(): iterable
    {
        yield 'space' => ['lead' => ' '];
        yield 'tab' => ['lead' => "\t"];
        yield 'newline' => ['lead' => "\n"];
        yield 'carriage return' => ['lead' => "\r"];
        yield 'vertical tab' => ['lead' => "\x0B"];
        yield 'form feed' => ['lead' => "\x0C"];
    }

    #[Test]
    #[DataProvider('provideLeadingWhitespace')]
    public function test_extended_mode_is_read_after_the_whitespace_php_skips(string $lead): void
    {
        $original = $lead."/a{1}\n b/x";
        $optimized = $lead."/a\n b/x";

        // Oracle: the delimiter is found after the whitespace, and /x drops
        // the newline and the space of the body, so "ab" matches.
        $this->assertSame(1, preg_match($original, 'ab'));

        $output = self::formatter()->format(self::reportWithRewrite($original, $optimized));

        $this->assertStringContainsString(self::LINE_DIFF_MARKER, $output);
    }

    #[Test]
    public function test_a_pattern_behind_a_nul_byte_has_no_flags(): void
    {
        $this->requiresPhp('8.2', 'A pattern behind a NUL byte', 'refuses a NUL byte in a pattern before it reads the delimiter');

        $original = self::nulByte()."/a{1}\n b/x";
        $optimized = self::nulByte()."/a\n b/x";

        // Oracle: PHP refuses NUL as a delimiter, whatever follows it.
        $warning = '';
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            $this->assertFalse(preg_match($original, 'ab'));
        } finally {
            restore_error_handler();
        }
        $this->assertStringContainsString('Delimiter must not be alphanumeric, backslash, or NUL', $warning);

        $output = self::formatter()->format(self::reportWithRewrite($original, $optimized));

        $this->assertStringNotContainsString(self::LINE_DIFF_MARKER, $output);
        $this->assertStringContainsString("         - \\x00/a{1}\\n b/x\n", $output);
    }

    #[Test]
    #[DataProvider('provideLeadingWhitespace')]
    public function test_is_extended_mode_pattern_skips_what_php_skips(string $lead): void
    {
        $this->assertSame(1, preg_match($lead.'/a b/x', 'ab'));

        $this->assertTrue(self::invoke(self::formatter(), 'isExtendedModePattern', $lead.'/a b/x'));
    }

    #[Test]
    public function test_is_extended_mode_pattern_refuses_a_nul_byte(): void
    {
        $pattern = self::nulByte().'/a b/x';
        $this->assertFalse(@preg_match($pattern, 'ab'));

        $this->assertFalse(self::invoke(self::formatter(), 'isExtendedModePattern', $pattern));
    }

    /**
     * A text PHP refuses as a delimited pattern: no byte in it is read as a
     * delimiter or a modifier.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideNoDelimiter(): iterable
    {
        yield 'NUL delimiter' => ['pattern' => "\0a\0"];
        yield 'NUL delimiter with flags' => ['pattern' => "\0a\0i"];
        yield 'backslash' => ['pattern' => '\\a\\'];
        yield 'letter' => ['pattern' => 'aba'];
    }

    /**
     * Shown as written, on one line, and marked whole as where it fails:
     * one run of colour, which reads as no delimiter.
     */
    #[Test]
    #[DataProvider('provideNoDelimiter')]
    public function test_a_text_php_refuses_is_marked_whole(string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, ''), 'Oracle: PHP refuses it.');

        $shown = self::invoke(new ConsoleFormatter(null, new OutputConfiguration(ansi: true)), 'formatPatternForDisplay', $pattern);

        $this->assertIsString($shown);
        $this->assertSame(DisplayEscaper::escape($pattern), preg_replace('/\e\[[0-9;]*m/', '', $shown));
        $this->assertSame(2, substr_count($shown, "\e["), 'One run of colour and its reset.');
        $this->assertStringStartsWith("\e[4;", $shown, 'Underlined, as where it fails.');
    }

    /**
     * PHP skips the white space before the delimiter: the delimiter after it
     * is coloured, the white space is not.
     */
    #[Test]
    public function test_the_delimiter_is_read_after_the_white_space_php_skips(): void
    {
        $this->assertSame(1, preg_match(' /a/', 'a'));

        $shown = self::invoke(new ConsoleFormatter(null, new OutputConfiguration(ansi: true)), 'formatPatternForDisplay', ' /a/');

        $this->assertIsString($shown);
        $this->assertSame(' /a/', preg_replace('/\e\[[0-9;]*m/', '', $shown));
        $this->assertStringStartsWith(" \e[", $shown);
        $this->assertStringContainsString("/\e[0ma\e[", (string) $shown);
    }

    #[Test]
    public function test_a_nul_delimited_pattern_is_marked_whole(): void
    {
        $this->assertFalse(@preg_match(self::nulByte().'a+'.self::nulByte(), 'a'));

        $formatter = new ConsoleFormatter(new AnalysisService(RegexParser::create(['cache' => null])), new OutputConfiguration(ansi: true));
        $output = $formatter->format(self::reportWithIssue("\0a+\0"));

        // The text after the arrow is printed as written, marked whole as
        // where it fails: the NUL bytes shown escaped, as four characters
        // each.
        $shown = '\x00a+\x00';
        $this->assertSame(10, \strlen($shown));
        $this->assertMatchesRegularExpression('/\e\[4;[0-9;]*m'.preg_quote($shown, '/').'\e\[0m\n/', $output);

        // Control: the same body between "#" gets its delimiters coloured.
        $coloured = $formatter->format(self::reportWithIssue('#a+#'));
        $this->assertMatchesRegularExpression('/\e\[[0-9;]+m#\e\[0ma\e\[/', $coloured);
    }

    /**
     * Through a call, so that static analysis does not compile the patterns
     * PHP refuses.
     */
    private static function nulByte(): string
    {
        return "\0";
    }

    private static function formatter(): ConsoleFormatter
    {
        return new ConsoleFormatter(null, new OutputConfiguration(ansi: false));
    }

    private static function reportWithRewrite(string $original, string $optimized): LintReport
    {
        return new LintReport([[
            'file' => 'f.php',
            'line' => 1,
            'pattern' => $original,
            'issues' => [],
            'optimizations' => [[
                'file' => 'f.php',
                'line' => 1,
                'optimization' => new OptimizationResult($original, $optimized, ['Optimized pattern.']),
                'savings' => 3,
            ]],
        ]], ['errors' => 0, 'warnings' => 0, 'optimizations' => 1]);
    }

    private static function reportWithIssue(string $pattern): LintReport
    {
        return new LintReport([[
            'file' => 'f.php',
            'line' => 1,
            'pattern' => $pattern,
            'issues' => [new LintIssue(LintSeverity::Warning, 'm', 'f.php', 1)],
            'optimizations' => [],
        ]], ['errors' => 0, 'warnings' => 1, 'optimizations' => 0]);
    }

    private static function invoke(ConsoleFormatter $formatter, string $method, mixed ...$arguments): mixed
    {
        $reflection = new \ReflectionMethod($formatter, $method);

        return $reflection->invoke($reflection->isStatic() ? null : $formatter, ...$arguments);
    }
}
