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
