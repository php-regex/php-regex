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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Cli\Output;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Toolkit\HighlightTheme;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `regex highlight` writes the pattern as it is written on stdout, coloured
 * on a terminal: the delimiters and the modifiers, a comment under x, a
 * pattern that does not parse, whose error goes to stderr with exit code 1,
 * and one the target refuses, marked with exit code 0.
 */
final class HighlightCommandTest extends TestCase
{
    private const ENVIRONMENT = ['NO_COLOR', 'COLORFGBG', 'TERM', 'COLORTERM'];

    /**
     * @var array<string, string|false>
     */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        putenv('COLORTERM=truecolor');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv(false === $value ? $name : $name.'='.$value);
        }
    }

    #[Test]
    public function test_the_pattern_is_written_as_it_is_written(): void
    {
        $pattern = "/a # c\n b/x";

        [$code, $stdout] = $this->runRegex(['highlight', $pattern], false);
        $this->assertSame(0, $code);
        $this->assertSame($pattern."\n", $stdout);

        [$code, $stdout] = $this->runRegex(['highlight', $pattern], true);
        $this->assertSame(0, $code);
        $this->assertSame(Regex::create()->highlight($pattern)."\n", $stdout);
    }

    #[Test]
    public function test_the_theme_is_chosen_on_the_command_line(): void
    {
        [$code, $stdout] = $this->runRegex(['highlight', '/a\.b/', '--theme=light'], true);

        $this->assertSame(0, $code);
        $this->assertSame(Regex::create()->highlight('/a\.b/', 'console', HighlightTheme::Light)."\n", $stdout);
        $this->assertStringContainsString("\e[38;2;67;56;202m\\.", $stdout);
    }

    #[Test]
    public function test_an_unknown_theme_is_a_usage_error(): void
    {
        [$code, , $stderr] = $this->runRegex(['highlight', '/a/', '--theme=sepia'], false);

        $this->assertSame(2, $code);
        $this->assertStringContainsString("Unsupported theme 'sepia'. Use --theme=auto, --theme=dark or --theme=light.", $stderr);
    }

    /**
     * The pattern is the product on stdout, its error the diagnostic on
     * stderr: a pipe gets the pattern whatever it holds.
     */
    #[Test]
    public function test_an_invalid_pattern_is_written_and_its_error_goes_to_stderr(): void
    {
        $this->assertFalse(EngineProbe::compiles('/a(b/'), 'Oracle: PCRE2 refuses /a(b/.');

        [$code, $stdout, $stderr] = $this->runRegex(['highlight', '/a(b/'], false);
        $this->assertSame(1, $code);
        $this->assertSame("/a(b/\n", $stdout);
        $this->assertSame("Error: Expected ) at end of input (found eof).\n", $stderr);

        [$code, $stdout] = $this->runRegex(['highlight', '/a(b/'], true);
        $this->assertSame(1, $code);
        $this->assertSame(Regex::create()->highlight('/a(b/')."\n", $stdout);
    }

    /**
     * A pattern that parses but the target refuses is marked, never an
     * error: stderr stays empty, the exit code 0, and the marked token
     * carries the message in its title under HTML.
     */
    #[Test]
    public function test_a_pattern_the_target_refuses_is_marked_with_exit_code_zero(): void
    {
        $pattern = '/x(?<=a*)b/';
        $this->assertFalse(EngineProbe::compiles($pattern), 'Oracle: PCRE2 refuses a lookbehind of no bounded length.');

        [$code, $stdout, $stderr] = $this->runRegex(['highlight', $pattern], true);
        $this->assertSame(0, $code);
        $this->assertSame(Regex::create()->highlight($pattern)."\n", $stdout);
        $this->assertStringContainsString("\e[4;", $stdout);
        $this->assertSame('', $stderr);

        [$code, $stdout, $stderr] = $this->runRegex(['highlight', $pattern, '--format=html'], false);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('<span class="rx-error" title="Lookbehind is unbounded. PCRE requires a bounded maximum length.">(?</span>', $stdout);
        $this->assertSame('', $stderr);
    }

    /**
     * Without the banner, what the target says of itself goes to stderr:
     * stdout holds the markup alone.
     */
    #[Test]
    public function test_the_notes_of_the_target_go_to_stderr_beside_html(): void
    {
        [$code, $stdout, $stderr] = $this->runRegex(['highlight', '/a+/', '--format=html', '--pcre-version=10.30'], false, true);

        $this->assertSame(0, $code);
        $this->assertSame(Regex::create()->highlight('/a+/', 'html')."\n", $stdout);
        $this->assertStringContainsString('Note: PCRE2 10.30 is judged with the PCRE2 10.39 rules', $stderr);
    }

    /**
     * With the visuals on, the console format gets its banner and its
     * section; HTML stays the markup alone.
     */
    #[Test]
    public function test_the_visuals_frame_the_console_format_only(): void
    {
        [$code, $stdout] = $this->runRegex(['highlight', '/a+/', '--format=console'], false, true);

        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^Format\s+: console$/m', $stdout);
        $this->assertStringContainsString('[1/1] Highlighting pattern', $stdout);
        $this->assertStringContainsString('/a+/', $stdout);

        [$code, $stdout] = $this->runRegex(['highlight', '/a+/', '--format=html'], false, true);

        $this->assertSame(0, $code);
        $this->assertSame(Regex::create()->highlight('/a+/', 'html')."\n", $stdout);
    }

    #[Test]
    public function test_html_is_the_markup_of_the_facade(): void
    {
        [$code, $stdout] = $this->runRegex(['highlight', '/a\.b/i', '--format=html'], false);

        $this->assertSame(0, $code);
        $this->assertSame(Regex::create()->highlight('/a\.b/i', 'html')."\n", $stdout);
    }

    /**
     * The format and the theme are read in any case, as the other commands
     * read their format.
     */
    #[Test]
    public function test_the_format_and_the_theme_are_read_in_any_case(): void
    {
        [$code, $stdout, $stderr] = $this->runRegex(['highlight', '/a\.b/i', '--format=HTML', '--theme=Light'], false);

        $this->assertSame(0, $code, $stderr);
        $this->assertSame(Regex::create()->highlight('/a\.b/i', 'html')."\n", $stdout);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} the exit code, stdout and stderr
     */
    private function runRegex(array $arguments, bool $terminal, bool $visuals = false): array
    {
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);

        $application = ApplicationFactory::create(new Output($terminal, false, '#', '-', $errors));

        $level = ob_get_level();
        ob_start();

        try {
            $exitCode = $application->run(['regex', $terminal ? '--ansi' : '--no-ansi', ...($visuals ? [] : ['--no-visuals']), ...$arguments]);
            $written = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        rewind($errors);
        $stderr = (string) stream_get_contents($errors);
        fclose($errors);

        return [$exitCode, $written, $stderr];
    }
}
