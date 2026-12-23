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

namespace PHPRegex\Tests\Unit\Cli;

use PHPRegex\Cli\Command\CommandInterface;
use PHPRegex\Cli\Command\CompareCommand;
use PHPRegex\Cli\Command\DebugCommand;
use PHPRegex\Cli\Command\DiagramCommand;
use PHPRegex\Cli\Command\ExplainCommand;
use PHPRegex\Cli\Command\FormatCommand;
use PHPRegex\Cli\Command\GenerateCommand;
use PHPRegex\Cli\Command\GraphCommand;
use PHPRegex\Cli\Command\HelpCommand;
use PHPRegex\Cli\Command\HighlightCommand;
use PHPRegex\Cli\Command\LintConsoleProgress;
use PHPRegex\Cli\Command\RedosCommand;
use PHPRegex\Cli\Command\TranspileCommand;
use PHPRegex\Cli\Command\ValidateCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Output;
use PHPRegex\Linter\Config\LintConfigLoader;
use PHPRegex\Linter\Config\LintDefaultsBuilder;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\LintProgress;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An error line takes the colours of the error stream, not those of the
 * standard output: `regex explain … 2>errors.log` on a terminal leaves the
 * file free of escape sequences, and a piped standard output beside a
 * terminal's error stream colours the error line alone, as the Symfony and
 * the Laravel commands do.
 */
final class ErrorStreamColourTest extends TestCase
{
    use PcreGates;
    use TemporaryProject;

    /**
     * @param list<string>                $arguments
     * @param array{php_version?: string} $regexOptions
     * @param non-empty-string            $line
     */
    #[Test]
    #[DataProvider('provideErrors')]
    public function test_an_error_line_takes_the_colours_of_the_error_stream(CommandInterface $command, string $name, array $arguments, array $regexOptions, int $status, string $line): void
    {
        foreach ([[true, false], [false, true]] as [$ansi, $errorAnsi]) {
            $errors = $this->errorsOf($command, $name, $arguments, $regexOptions, $status, $ansi, $errorAnsi);

            $this->assertSame($errorAnsi, str_contains($errors, "\e["), $errors);
            $this->assertStringStartsWith($line, (string) preg_replace('/\e\[[0-9;]*m/', '', $errors));
        }
    }

    /**
     * @return iterable<string, array{command: CommandInterface, name: string, arguments: list<string>, regexOptions: array{php_version?: string}, status: int, line: non-empty-string}>
     */
    public static function provideErrors(): iterable
    {
        yield 'explain, a usage error' => ['command' => new ExplainCommand(), 'name' => 'explain', 'arguments' => ['/a/', '--format=xml'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Invalid value for --format: 'xml'. Use console, html or json.\n"];
        yield 'compare, a usage error' => ['command' => new CompareCommand(), 'name' => 'compare', 'arguments' => ['/a/', '/b/', '--method=union'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Invalid value for --method: 'union'. Use intersection, subset or equivalence.\n"];
        yield 'transpile, a usage error' => ['command' => new TranspileCommand(), 'name' => 'transpile', 'arguments' => ['/a/', '--dialect=perl'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Invalid value for --dialect: 'perl'. Use javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust or rs.\n"];
        yield 'graph, a file it cannot write' => ['command' => new GraphCommand(), 'name' => 'graph', 'arguments' => ['/a/', '--output=/nonexistent/dir/out.dot'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Unable to write the graph to '/nonexistent/dir/out.dot'.\n"];
        yield 'diagram, a file it cannot write' => ['command' => new DiagramCommand(), 'name' => 'diagram', 'arguments' => ['/a/', '--format=svg', '--output=/nonexistent/dir/out.svg'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Unable to write SVG to '/nonexistent/dir/out.svg'.\n"];
        yield 'format, a pattern it cannot read' => ['command' => new FormatCommand(), 'name' => 'format', 'arguments' => ['/(/'], 'regexOptions' => [], 'status' => 1, 'line' => "Error: Expected ) at end of input (found eof).\n"];
        yield 'highlight, a pattern it cannot read' => ['command' => new HighlightCommand(), 'name' => 'highlight', 'arguments' => ['/(/'], 'regexOptions' => [], 'status' => 1, 'line' => "Error: Expected ) at end of input (found eof).\n"];
        yield 'generate, a pattern no sample matches' => ['command' => new GenerateCommand(), 'name' => 'generate', 'arguments' => ['/a(?!)/'], 'regexOptions' => [], 'status' => 1, 'line' => "Error: No sample matching /a(?!)/ was found: the pattern may match nothing, or its assertions ask for more than the samples give.\n"];
        yield 'redos, an unknown option' => ['command' => new RedosCommand(), 'name' => 'redos', 'arguments' => ['/a/', '--bogus'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Unknown option: --bogus\n"];
        yield 'diagram, a text file it cannot write' => ['command' => new DiagramCommand(), 'name' => 'diagram', 'arguments' => ['/a/', '--output=/nonexistent/dir/out.txt'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Unable to write output to '/nonexistent/dir/out.txt'.\n"];
        yield 'redos, an input it cannot read' => ['command' => new RedosCommand(), 'name' => 'redos', 'arguments' => ['/a/', '--input-file=/nonexistent/x.txt'], 'regexOptions' => [], 'status' => 2, 'line' => "Error: Input file not readable: /nonexistent/x.txt\n"];
        yield 'help, an unknown command' => ['command' => new HelpCommand(), 'name' => 'help', 'arguments' => ['bogus'], 'regexOptions' => [], 'status' => 2, 'line' => "Unknown command: bogus\n"];
        yield 'validate, a target it cannot read' => ['command' => new ValidateCommand(), 'name' => 'validate', 'arguments' => ['/a/'], 'regexOptions' => ['php_version' => 'abc'], 'status' => 2, 'line' => 'Invalid option: --php-version must be a version string like "8.2", a PHP_VERSION_ID integer, "runtime", or a Composer constraint like ">=8.1" that names a lowest version.'];
        yield 'validate, a target it does not judge' => ['command' => new ValidateCommand(), 'name' => 'validate', 'arguments' => ['/a/'], 'regexOptions' => ['php_version' => '5.6'], 'status' => 2, 'line' => "Error: --php-version names PHP 5.6: PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.\n"];
    }

    /**
     * A warning about a later version of the range takes the colours of
     * the error stream too.
     */
    #[Test]
    public function test_a_warning_about_the_range_takes_the_colours_of_the_error_stream(): void
    {
        // Oracle: PCRE2 10.43 and later read "{,2}" as a repeat, where PHP
        // 8.2's PCRE2 10.40 reads it as text.
        if (PcreTarget::runtime()->pcreAtLeast('10.43')) {
            $this->assertSame(1, preg_match('/^a{,2}$/', 'aa'));
            $this->assertSame(0, preg_match('/^a{,2}$/', 'a{,2}'));
        }

        // The first version of the range whose engine reads the repeat: the
        // running PHP's minor is judged with the running PCRE2, so a PHP 8.3
        // linked to PCRE2 10.49 warns from 8.3, a bundled one from 8.4.
        $from = null;
        foreach (ProjectTarget::fromSources(['php_version' => '^8.2'], [], null, [])->range() as $target) {
            if ($target->pcreAtLeast('10.43')) {
                $from = $target;

                break;
            }
        }
        $this->assertInstanceOf(PcreTarget::class, $from, 'Every PHP from 8.4 bundles PCRE2 10.44.');

        foreach ([[true, false], [false, true]] as [$ansi, $errorAnsi]) {
            $errors = $this->errorsOf(new ValidateCommand(), 'validate', ['/a{,2}/'], ['php_version' => '^8.2'], 0, $ansi, $errorAnsi);

            $this->assertSame($errorAnsi, str_contains($errors, "\e["), $errors);
            $this->assertStringStartsWith(\sprintf('Warning: From PHP %s (PCRE2 %s)', ProjectTarget::phpLabel($from->phpVersionId), $from->pcreVersion), (string) preg_replace('/\e\[[0-9;]*m/', '', $errors));
        }

        // On an older engine, everything above but the oracle has run.
        $this->requiresPcre2('10.43', 'The repeat "{,2}"');
    }

    #[Test]
    public function test_a_configuration_it_cannot_read_takes_the_colours_of_the_error_stream(): void
    {
        $this->enterProject(['regex.json' => '{bad']);

        foreach ([[true, false], [false, true]] as [$ansi, $errorAnsi]) {
            $errors = $this->errorsOf(new DebugCommand(new LintConfigLoader(), new LintDefaultsBuilder()), 'debug', ['/a/'], [], 2, $ansi, $errorAnsi);

            $this->assertSame($errorAnsi, str_contains($errors, "\e["), $errors);
            $this->assertStringStartsWith('Error: Invalid JSON in ', (string) preg_replace('/\e\[[0-9;]*m/', '', $errors));
        }
    }

    #[Test]
    public function test_a_layout_left_as_written_takes_the_colours_of_the_error_stream(): void
    {
        // Oracle: PCRE2 10.43 and later read the spaced braces as a
        // quantifier.
        if (PcreTarget::runtime()->pcreAtLeast('10.43')) {
            $this->assertSame(1, preg_match('/^a{ 1,2 }b$/', 'aab'));
            $this->assertSame(0, preg_match('/^a{ 1,2 }b$/', 'a{ 1,2 }b'));
        }

        foreach ([[true, false], [false, true]] as [$ansi, $errorAnsi]) {
            $errors = $this->errorsOf(new FormatCommand(), 'format', ['/a{ 1,2 }b/', '--width=10'], [], 0, $ansi, $errorAnsi);

            $this->assertSame($errorAnsi, str_contains($errors, "\e["), $errors);
            $this->assertStringStartsWith('Note: left as written: a quantifier written with spaces', (string) preg_replace('/\e\[[0-9;]*m/', '', $errors));
        }

        // On an older engine, everything above but the oracle has run.
        $this->requiresPcre2('10.43', 'The quantifier "{ 1,2 }"');
    }

    #[Test]
    public function test_a_refusal_by_the_range_takes_the_colours_of_the_error_stream(): void
    {
        // Oracle: PHP 8.5 compiles without the flag that lets \K stand in a
        // lookbehind; the versions before it take the pattern.
        $this->assertSame(\PHP_VERSION_ID < 80500 ? 1 : false, @preg_match('/(?<=a\Kb)c/', 'abc'));

        foreach ([[true, false], [false, true]] as [$ansi, $errorAnsi]) {
            $errors = $this->errorsOf(new ValidateCommand(), 'validate', ['/(?<=a\Kb)c/'], ['php_version' => '>=8.1'], 1, $ansi, $errorAnsi);

            $this->assertSame($errorAnsi, str_contains($errors, "\e["), $errors);
            $this->assertStringStartsWith('Error: On PHP 8.5 and later: \K is not allowed in a lookaround', (string) preg_replace('/\e\[[0-9;]*m/', '', $errors));
        }
    }

    /**
     * The colours come off without the engine: an error line still reaches
     * the error stream where PCRE cannot run, under a backtrack limit of 0
     * that a disabled ini_set() leaves in place.
     */
    #[Test]
    public function test_an_error_line_loses_its_colours_where_the_engine_cannot_run(): void
    {
        $output = OutputFactory::create(true);
        $output->setErrorAnsi(false);

        $limit = (string) ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '0');
        LibraryPcre::useIniSetter(static fn (): bool => false);

        try {
            // Oracle: under that limit the engine gives up on the line.
            $stripped = @preg_replace('/\e\[[0-9;]*m/', '', "\e[31mError: y\e[0m");
            $output->writeError("\e[31mError: y\e[0m \e[1;33mz\e[m \e[ q\n");
        } finally {
            LibraryPcre::useIniSetter(null);
            ini_set('pcre.backtrack_limit', $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertNull($stripped);
        $this->assertSame("Error: y z \e[ q\n", OutputFactory::errors($output));
    }

    /**
     * The steps of a lint run, their status lines and their bar, are
     * written to the error stream, and drawn as that stream takes colour:
     * on a terminal, a dimmed status line and a bar redrawn in place; on
     * a file, plain lines, whatever the standard output is.
     */
    #[Test]
    public function test_the_lint_progress_takes_the_colours_of_the_error_stream(): void
    {
        foreach ([[true, false], [false, true]] as [$ansi, $errorAnsi]) {
            $stream = fopen('php://memory', 'w+');
            $this->assertIsResource($stream);
            $output = new Output($ansi, false, '#', '-', $stream);
            $output->setErrorAnsi($errorAnsi);

            $progress = new LintConsoleProgress($output, true, false);
            $progress->step(LintProgress::STEP_ANALYSIS, 4);
            $progress->advance(2);
            $progress->finish();

            rewind($stream);
            $errors = (string) stream_get_contents($stream);
            fclose($stream);

            $this->assertSame($errorAnsi, str_contains($errors, "\e["), $errors);
            $this->assertSame($errorAnsi, str_contains($errors, "\r"), $errors);
            $this->assertStringStartsWith("  [2/2] Analyzing patterns\n", (string) preg_replace('/\e\[[0-9;]*m/', '', $errors));
            $this->assertSame($errorAnsi, str_contains($errors, '[##############--------------]'), $errors);
        }
    }

    /**
     * @param list<string>                $arguments
     * @param array{php_version?: string} $regexOptions
     */
    private function errorsOf(CommandInterface $command, string $name, array $arguments, array $regexOptions, int $status, bool $ansi, bool $errorAnsi): string
    {
        $output = OutputFactory::create($ansi);
        $output->setErrorAnsi($errorAnsi);

        ob_start();
        $exitCode = $command->run(new Input($name, $arguments, new GlobalOptions(false, $ansi, false, true, null, null), $regexOptions), $output);
        $stdout = (string) ob_get_clean();
        $errors = OutputFactory::errors($output);

        $this->assertSame($status, $exitCode, $stdout.$errors);

        return $errors;
    }
}
