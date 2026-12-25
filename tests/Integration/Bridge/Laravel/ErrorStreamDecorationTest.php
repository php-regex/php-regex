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

namespace PHPRegex\Tests\Integration\Bridge\Laravel;

use Illuminate\Support\Facades\Artisan;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Tests\Support\SplitConsoleOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * An error line takes the colours of the stream it is written to, as the
 * Symfony commands take them: a terminal's standard output beside an error
 * output redirected to a file leaves the file free of escape sequences,
 * and the reverse colours the error line alone.
 */
final class ErrorStreamDecorationTest extends LaravelTestCase
{
    /**
     * @param array<string, string> $parameters
     */
    #[Test]
    #[DataProvider('provideUsageErrors')]
    public function test_an_error_line_takes_the_colours_of_the_error_output(string $command, array $parameters, string $line): void
    {
        $output = new SplitConsoleOutput(decorated: true, errorsDecorated: false);
        $this->assertSame(2, Artisan::call($command, $parameters, $output));
        $this->assertSame($line."\n", $output->errors());
        $this->assertSame('', $output->display());

        $output = new SplitConsoleOutput(decorated: false, errorsDecorated: true);
        $this->assertSame(2, Artisan::call($command, $parameters, $output));
        $this->assertStringContainsString("\e[", $output->errors());
        $this->assertSame($line."\n", preg_replace('/\e\[[0-9;]*m/', '', $output->errors()));
    }

    /**
     * @return iterable<string, array{command: string, parameters: array<string, string>, line: string}>
     */
    public static function provideUsageErrors(): iterable
    {
        yield 'explain' => ['command' => 'regex:explain', 'parameters' => ['pattern' => '/a/', '--format' => 'xml'], 'line' => "Error: Invalid value for --format: 'xml'. Use console, html or json."];
        yield 'compare' => ['command' => 'regex:compare', 'parameters' => ['pattern1' => '/a/', 'pattern2' => '/b/', '--method' => 'union'], 'line' => "Error: Invalid value for --method: 'union'. Use intersection, subset or equivalence."];
        yield 'transpile' => ['command' => 'regex:transpile', 'parameters' => ['pattern' => '/a/', '--dialect' => 'perl'], 'line' => "Error: Invalid value for --dialect: 'perl'. Use javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust or rs."];
    }

    /**
     * regex:lint and regex:routes write their errors through the error
     * output's own styles, the "Error: " line of a quiet run too: they take
     * its colours. Some end the line as the system does, "\r\n" on Windows.
     *
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('provideErrors')]
    public function test_every_command_colours_its_error_as_the_error_output(string $command, array $parameters, string $line): void
    {
        foreach ([OutputInterface::VERBOSITY_NORMAL, OutputInterface::VERBOSITY_QUIET] as $verbosity) {
            $output = new SplitConsoleOutput(decorated: true, errorsDecorated: false);
            $output->setVerbosity($verbosity);
            $output->getErrorOutput()->setVerbosity($verbosity);
            $this->assertSame(2, Artisan::call($command, $parameters, $output));
            $this->assertSame($line."\n", str_replace(\PHP_EOL, "\n", $output->errors()));

            $output = new SplitConsoleOutput(decorated: false, errorsDecorated: true);
            $output->setVerbosity($verbosity);
            $output->getErrorOutput()->setVerbosity($verbosity);
            $this->assertSame(2, Artisan::call($command, $parameters, $output));
            $this->assertStringContainsString("\e[", $output->errors());
            $this->assertSame($line."\n", preg_replace(['/\e\[[0-9;]*m/', '/\R/'], ['', "\n"], $output->errors()));
        }
    }

    /**
     * @return iterable<string, array{command: string, parameters: array<string, mixed>, line: string}>
     */
    public static function provideErrors(): iterable
    {
        yield 'lint, an unknown format' => ['command' => 'regex:lint', 'parameters' => ['paths' => ['.'], '--format' => 'xml', '--no-routes' => true, '--no-validators' => true], 'line' => "Error: Invalid format 'xml'. Supported formats: console, json, github, checkstyle, junit, sarif, gitlab"];
        yield 'lint, a list for its jobs' => ['command' => 'regex:lint', 'parameters' => ['paths' => ['.'], '--jobs' => [2], '--no-routes' => true, '--no-validators' => true], 'line' => 'Error: The "--jobs" option takes a string, array given.'];
        yield 'routes, an unknown format' => ['command' => 'regex:routes', 'parameters' => ['--format' => 'xml'], 'line' => "Error: Invalid value for --format: 'xml'. Use console or json."];
        yield 'routes, a number for a flag' => ['command' => 'regex:routes', 'parameters' => ['--validate' => 1], 'line' => 'Error: The "--validate" option takes a boolean, int given.'];
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }
}
