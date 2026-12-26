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
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An error says why a run failed in one line, whatever the argument it
 * quotes holds: a line feed starts no second line, and a carriage return, a
 * backspace or an escape sequence never reaches the terminal. Each is
 * spelled "\xHH", as lint spells it.
 */
final class ControlCharacterArgumentTest extends TestCase
{
    use RunsRegexCli;
    use TemporaryProject;

    /**
     * A second line, then what erases the first and an OSC sequence, which
     * sets the title of the terminal.
     */
    private const TYPED = "x\nFAIL: y\r\x08\e]0;t\x07";

    private const SPELLED = 'x\x0AFAIL: y\x0D\x08\x1B]0;t\x07';

    /**
     * @return iterable<string, array{arguments: list<string>, line: string}>
     */
    public static function provideErrorsQuotingAnArgument(): iterable
    {
        yield 'an unknown command' => ['arguments' => [self::TYPED], 'line' => 'Unknown command: '.self::SPELLED];
        yield 'a mistyped command' => ['arguments' => ["lint\n"], 'line' => 'Unknown command: lint\x0A. Did you mean "lint"?'];
        yield 'help of an unknown command' => ['arguments' => ['help', self::TYPED], 'line' => 'Unknown command: '.self::SPELLED];
        yield 'help of a mistyped command' => ['arguments' => ['help', "lint\n"], 'line' => 'Unknown command: lint\x0A. Did you mean "lint"?'];
        yield 'an unknown option' => ['arguments' => ['validate', '--fo'.self::TYPED], 'line' => 'Error: Unknown option: --fo'.self::SPELLED];
        yield 'an unknown option of redos' => ['arguments' => ['redos', '/a/', '--fo'.self::TYPED], 'line' => 'Error: Unknown option: --fo'.self::SPELLED];
        yield 'an unknown option of lint' => ['arguments' => ['lint', '--fo'.self::TYPED], 'line' => 'Error: Unknown option: --fo'.self::SPELLED];
        yield 'an argument past the last' => ['arguments' => ['version', self::TYPED], 'line' => 'Error: Unexpected argument: '.self::SPELLED];
        yield 'a theme' => ['arguments' => ['highlight', '/a/', '--theme='.self::TYPED], 'line' => "Error: Unsupported theme '".self::SPELLED."'. Use --theme=auto, --theme=dark or --theme=light."];
        yield 'a method of compare' => ['arguments' => ['compare', '/a/', '/b/', '--method='.self::TYPED], 'line' => "Error: Invalid value for --method: '".self::SPELLED."'. Use intersection, subset or equivalence."];
        yield 'a PCRE2 release' => ['arguments' => ['validate', '/a/', '--pcre-version='.self::TYPED], 'line' => 'Invalid option: --pcre-version must be a PCRE2 release like "10.44", not "'.self::SPELLED.'".'];
        yield 'an SVG file' => ['arguments' => ['diagram', '/a/', '--format=svg', '--output=/nonexistent/'.self::TYPED], 'line' => "Error: Unable to write SVG to '/nonexistent/".self::SPELLED."'."];
        yield 'a text file' => ['arguments' => ['diagram', '/a/', '--output=/nonexistent/'.self::TYPED], 'line' => "Error: Unable to write output to '/nonexistent/".self::SPELLED."'."];
        yield 'a graph file' => ['arguments' => ['graph', '/a/', '--output=/nonexistent/'.self::TYPED], 'line' => "Error: Unable to write the graph to '/nonexistent/".self::SPELLED."'."];
        yield 'an input file' => ['arguments' => ['redos', '/a/', '--input-file=/nonexistent/'.self::TYPED], 'line' => 'Error: Input file not readable: /nonexistent/'.self::SPELLED];
        // What prints as it is typed stays so.
        yield 'a backslash and a letter past ASCII' => ['arguments' => ['App\Été'], 'line' => 'Unknown command: App\Été'];
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideErrorsQuotingAnArgument')]
    public function test_an_error_spells_the_controls_of_the_argument_it_quotes_on_one_line(array $arguments, string $line): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex([...$arguments, '-q']);

        $this->assertSame([2, ''], [$exitCode, $stdout]);
        $lines = explode("\n", $stderr);
        $this->assertSame($line, $lines[0]);
        // The usage alone follows.
        foreach (\array_slice($lines, 1) as $next) {
            $this->assertMatchesRegularExpression('/\A(?:Usage: [ -~]+)?\z/', $next);
        }
    }

    /**
     * The same line where no regex runs: under a backtrack limit of 1 that a
     * disabled ini_set() leaves in place, the error is the user's own, not
     * the one of the regex that would have spelled it.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideErrorsOfACommandLine')]
    public function test_an_error_spells_its_argument_where_no_regex_runs(array $arguments, string $line): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegexProcess([...$arguments, '-q'], ['pcre.jit=0', 'pcre.backtrack_limit=1', 'disable_functions=ini_set']);

        $this->assertSame([2, '', $line], [$exitCode, $stdout, explode("\n", str_replace("\r\n", "\n", $stderr))[0]]);
    }

    /**
     * The help an unknown command prints under its error is whole there too,
     * and in colours.
     */
    #[Test]
    public function test_an_unknown_command_prints_the_help_where_no_regex_runs(): void
    {
        $settings = ['pcre.jit=0', 'pcre.backtrack_limit=1', 'disable_functions=ini_set'];
        foreach ([[], ['--ansi']] as $colours) {
            [$exitCode, $help] = $this->runRegexProcess(['help', ...$colours]);
            $this->assertSame(0, $exitCode);

            [$exitCode, $stdout, $stderr] = $this->runRegexProcess([self::TYPED, ...$colours], $settings);

            $this->assertSame(2, $exitCode, $stderr);
            $this->assertStringContainsString('Unknown command: '.self::SPELLED, $stderr);
            $this->assertStringNotContainsString('gave up', $stderr);
            $lines = static fn (string $screen): array => explode("\n", (string) preg_replace('/\e\[[0-9;]*m/', '', $screen));
            $this->assertSame($lines($help), $lines($stdout));
        }
    }

    /**
     * @return iterable<string, array{arguments: list<string>, line: string}>
     */
    public static function provideErrorsOfACommandLine(): iterable
    {
        foreach (self::provideErrorsQuotingAnArgument() as $name => $row) {
            // The others read a pattern, a PHP version or a locale first,
            // which takes a regex.
            if (\in_array($name, ['an unknown command', 'a mistyped command', 'help of an unknown command', 'help of a mistyped command', 'an unknown option', 'an unknown option of redos', 'an unknown option of lint', 'an argument past the last', 'a theme', 'a method of compare', 'an input file', 'a PCRE2 release'], true)) {
                yield $name => $row;
            }

            // Only a regex tells the letters past ASCII that print from the
            // others: all of them are spelled there, after the backslash.
            if ('a backslash and a letter past ASCII' === $name) {
                yield $name => array_replace($row, ['line' => 'Unknown command: App\\\x{C9}t\x{E9}']);
            }
        }
    }

    /**
     * The message about a pattern quotes it: a pattern typed over lines
     * stays on the line of the error.
     */
    #[Test]
    #[DataProvider('provideCommandsQuotingAPattern')]
    public function test_an_error_quotes_a_pattern_typed_over_lines_on_one_line(string $command, string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, ''));

        [$exitCode, $stdout, $stderr] = $this->runRegex([$command, $pattern, '-q']);

        $this->assertSame([1, ''], [$exitCode, $stdout]);
        $this->assertStringStartsWith('Error: ', $stderr);
        $this->assertStringEndsWith("Invalid delimiter \"x\". Delimiters must not be alphanumeric, backslash, or NUL byte. Try #x\\x0AFAIL: y\\r#.\n", $stderr);
        $this->assertSame(1, substr_count($stderr, "\n"));
    }

    /**
     * @return iterable<string, array{command: string, pattern: string}>
     */
    public static function provideCommandsQuotingAPattern(): iterable
    {
        foreach (['parse', 'analyze', 'explain', 'debug', 'diagram', 'graph', 'highlight', 'validate', 'transpile', 'format', 'generate'] as $command) {
            yield $command => ['command' => $command, 'pattern' => "x\nFAIL: y\r"];
        }
    }

    /**
     * The report a run writes unless -q says why it failed on one line too.
     *
     * @param list<string> $arguments what follows the pattern
     */
    #[Test]
    #[DataProvider('provideReportsOfAFailure')]
    public function test_a_report_quotes_a_pattern_typed_over_lines_on_one_line(string $command, string $pattern, array $arguments, string $line): void
    {
        $this->assertFalse(@preg_match($pattern, ''));

        [$exitCode, $stdout, $stderr] = $this->runRegex([$command, $pattern, ...$arguments]);

        $this->assertSame([1, ''], [$exitCode, $stderr]);
        $this->assertContains($line, array_map(trim(...), explode("\n", $stdout)));
    }

    /**
     * @return iterable<string, array{command: string, pattern: string, arguments: list<string>, line: string}>
     */
    public static function provideReportsOfAFailure(): iterable
    {
        $delimiter = "x\nFAIL: y\r";
        $refused = 'Invalid delimiter "x". Delimiters must not be alphanumeric, backslash, or NUL byte. Try #x\x0AFAIL: y\r#.';
        $class = "/[[:a\nFAIL: y:]]/";
        $unknown = 'Invalid POSIX class: "a\x0AFAIL: y".';

        yield 'parse' => ['command' => 'parse', 'pattern' => $delimiter, 'arguments' => [], 'line' => 'FAIL Parse failed: '.$refused];
        yield 'analyze' => ['command' => 'analyze', 'pattern' => $delimiter, 'arguments' => [], 'line' => 'FAIL Analyze failed: '.$refused];
        yield 'debug' => ['command' => 'debug', 'pattern' => $delimiter, 'arguments' => [], 'line' => 'FAIL Debug failed: '.$refused];
        yield 'debug of a pattern with delimiters' => ['command' => 'debug', 'pattern' => $class, 'arguments' => [], 'line' => 'Error:      '.$unknown];
        yield 'diagram' => ['command' => 'diagram', 'pattern' => $delimiter, 'arguments' => [], 'line' => 'FAIL Diagram failed: '.$refused];
        yield 'explain' => ['command' => 'explain', 'pattern' => $delimiter, 'arguments' => [], 'line' => 'FAIL Invalid pattern: '.$refused];
        yield 'transpile' => ['command' => 'transpile', 'pattern' => $class, 'arguments' => [], 'line' => 'FAIL Invalid pattern: '.$unknown];
        yield 'compare' => ['command' => 'compare', 'pattern' => $class, 'arguments' => ['/a/'], 'line' => 'FAIL Invalid pattern 1: '.$unknown];
    }

    /**
     * The help names the target the global options ask for, whatever they
     * hold: help reads none of them. So does the help an unknown command
     * is answered with.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideHelpNamingATarget')]
    public function test_the_help_spells_the_controls_of_the_target_it_names(array $arguments, int $expected, string $row): void
    {
        // With the visuals, which hold the banner.
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);
        ob_start();

        try {
            $exitCode = ApplicationFactory::create(new Output(false, false, '#', '-', $errors))->run(['regex', '--no-ansi', ...$arguments]);
        } finally {
            $stdout = (string) ob_get_clean();
        }
        $stderr = (string) stream_get_contents($errors, null, 0);

        $this->assertSame($expected, $exitCode, $stdout.$stderr);
        $this->assertMatchesRegularExpression('/^ *'.$row.' *: .*'.preg_quote(self::SPELLED, '/').'$/m', $stdout);
        $this->assertDoesNotMatchRegularExpression('/^FAIL: y|[^\n -~\x80-\xFF]/m', $stdout.$stderr);
    }

    /**
     * @return iterable<string, array{arguments: list<string>, expected: int, row: string}>
     */
    public static function provideHelpNamingATarget(): iterable
    {
        foreach (['--php-version' => 'Target PHP', '--pcre-version' => 'Target PCRE2', '--locale' => 'Target locale'] as $option => $row) {
            yield 'help '.$option => ['arguments' => ['help', $option.'='.self::TYPED], 'expected' => 0, 'row' => $row];
            yield 'help of a command '.$option => ['arguments' => ['help', 'lint', $option.'='.self::TYPED], 'expected' => 0, 'row' => $row];
            yield 'an unknown command '.$option => ['arguments' => ['nosuch', $option.'='.self::TYPED], 'expected' => 2, 'row' => $row];
        }
    }

    /**
     * A file written is named the same way, in the report and beside it: a
     * right-to-left override shows the end of a name backwards.
     */
    #[Test]
    public function test_a_file_written_is_named_with_its_hidden_characters_spelled(): void
    {
        $this->enterProject(['src/a.php' => "<?php\n"]);
        $name = "a\u{202E}gvs.txt";
        $spelled = 'a\x{202E}gvs.txt';

        [$exitCode, $stdout, $stderr] = $this->runRegex(['graph', '/a/', '--output=graph-'.$name]);
        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $this->assertFileExists('graph-'.$name);
        $this->assertStringContainsString('Graph written to graph-'.$spelled."\n", $stdout);

        [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', 'src', '--jobs=1', '--output=report-'.$name, '--generate-baseline=baseline-'.$name]);
        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $this->assertFileExists('report-'.$name);
        $this->assertFileExists('baseline-'.$name);
        $this->assertStringContainsString('Baseline generated at baseline-'.$spelled."\n", $stdout);
        $this->assertStringContainsString('Output also written to: report-'.$spelled."\n", $stdout);
    }

    /**
     * The binary of the MCP server reads its options itself, and spells a
     * control as its tools do.
     */
    #[Test]
    public function test_the_mcp_server_spells_the_controls_of_an_unknown_option(): void
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__, 3).'/src/Mcp/bin/regex-mcp', '--fo'.self::TYPED], ProcessPipes::descriptors(), $pipes);
        $this->assertIsResource($process);
        [$stdout, $stderr] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame([2, ''], [proc_close($process), $stdout]);
        $this->assertSame("Unknown option: --fox\\nFAIL: y\\r\\x08\\x1B]0;t\\x07\nRun regex-mcp --help for the options.\n", $stderr);
    }
}
