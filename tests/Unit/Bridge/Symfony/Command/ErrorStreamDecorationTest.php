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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Command;

use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\Source\PatternSourceCollection;
use PHPRegex\Linter\Source\PhpFilePatternSource;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Symfony\Command\AnalyzeCommand;
use PHPRegex\Symfony\Command\CompareCommand;
use PHPRegex\Symfony\Command\ExplainCommand;
use PHPRegex\Symfony\Command\LintCommand;
use PHPRegex\Symfony\Command\RoutesCommand;
use PHPRegex\Symfony\Command\SecurityCommand;
use PHPRegex\Symfony\Command\TranspileCommand;
use PHPRegex\Symfony\Command\ValidatorCommand;
use PHPRegex\Symfony\Routing\RouteConflictAnalyzer;
use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Symfony\Security\SecurityFirewallAnalyzer;
use PHPRegex\Symfony\Validator\ValidatedClassLocator;
use PHPRegex\Tests\Support\SplitConsoleOutput;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\ConsoleReportFormatter;
use PHPRegex\Toolkit\Report\JsonReportFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * An error line takes the colours of the stream it is written to: a
 * terminal's standard output beside an error output redirected to a file
 * leaves the file free of escape sequences, and the reverse colours the
 * error line alone.
 */
final class ErrorStreamDecorationTest extends TestCase
{
    /**
     * @param array<string, string> $parameters
     */
    #[Test]
    #[DataProvider('provideUsageErrors')]
    public function test_an_error_line_takes_the_colours_of_the_error_output(Command $command, array $parameters, string $line): void
    {
        $output = new SplitConsoleOutput(decorated: true, errorsDecorated: false);
        $this->assertSame(Command::INVALID, $command->run(new ArrayInput($parameters), $output));
        $this->assertSame($line."\n", $output->errors());
        $this->assertSame('', $output->display());

        $output = new SplitConsoleOutput(decorated: false, errorsDecorated: true);
        $this->assertSame(Command::INVALID, $command->run(new ArrayInput($parameters), $output));
        $this->assertStringContainsString("\e[", $output->errors());
        $this->assertSame($line."\n", preg_replace('/\e\[[0-9;]*m/', '', $output->errors()));
    }

    /**
     * @return iterable<string, array{command: Command, parameters: array<string, string>, line: string}>
     */
    public static function provideUsageErrors(): iterable
    {
        yield 'explain' => ['command' => new ExplainCommand(), 'parameters' => ['pattern' => '/a/', '--format' => 'xml'], 'line' => "Error: Invalid value for --format: 'xml'. Use console, html or json."];
        yield 'compare' => ['command' => new CompareCommand(), 'parameters' => ['pattern1' => '/a/', 'pattern2' => '/b/', '--method' => 'union'], 'line' => "Error: Invalid value for --method: 'union'. Use intersection, subset or equivalence."];
        yield 'transpile' => ['command' => new TranspileCommand(), 'parameters' => ['pattern' => '/a/', '--dialect' => 'perl'], 'line' => "Error: Invalid value for --dialect: 'perl'. Use javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust or rs."];
    }

    /**
     * The other commands write their errors through the error output's own
     * styles, the console's error block and the "Error: " line of a quiet
     * run alike: they take its colours too.
     *
     * @param \Closure(): Command  $command
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('provideErrors')]
    public function test_every_command_colours_its_error_as_the_error_output(\Closure $command, array $parameters, string $message): void
    {
        foreach ([OutputInterface::VERBOSITY_NORMAL, OutputInterface::VERBOSITY_QUIET] as $verbosity) {
            $output = new SplitConsoleOutput(decorated: true, errorsDecorated: false);
            $output->setVerbosity($verbosity);
            $output->getErrorOutput()->setVerbosity($verbosity);
            $this->assertSame(Command::INVALID, $command()->run(new ArrayInput($parameters), $output));
            $this->assertStringNotContainsString("\e[", $output->errors());
            $this->assertStringContainsString($message, (string) preg_replace('/\s+/', ' ', $output->errors()));

            $output = new SplitConsoleOutput(decorated: false, errorsDecorated: true);
            $output->setVerbosity($verbosity);
            $output->getErrorOutput()->setVerbosity($verbosity);
            $this->assertSame(Command::INVALID, $command()->run(new ArrayInput($parameters), $output));
            $this->assertStringContainsString("\e[", $output->errors());
            $this->assertStringContainsString($message, (string) preg_replace(['/\e\[[0-9;]*[mXC]/', '/\s+/'], ['', ' '], $output->errors()));
        }
    }

    /**
     * @return iterable<string, array{command: \Closure(): Command, parameters: array<string, mixed>, message: string}>
     */
    public static function provideErrors(): iterable
    {
        yield 'lint, an unknown format' => ['command' => static fn (): Command => self::lint(), 'parameters' => ['--format' => 'xml'], 'message' => "Error: Invalid format 'xml'."];
        yield 'lint, a list for its jobs' => ['command' => static fn (): Command => self::lint(), 'parameters' => ['--jobs' => [2]], 'message' => 'Error: The "--jobs" option takes a string, array given.'];
        yield 'routes, no router' => ['command' => static fn (): Command => new RoutesCommand(new RouteConflictAnalyzer(Regex::create())), 'parameters' => [], 'message' => 'Router service is not available.'];
        yield 'analyze, an unknown format' => ['command' => static fn (): Command => new AnalyzeCommand([], new ConsoleReportFormatter(), new JsonReportFormatter()), 'parameters' => ['--format' => 'xml'], 'message' => 'The --format value must be one of: console, json.'];
        yield 'security, an unknown threshold' => ['command' => static fn (): Command => new SecurityCommand(new SecurityConfigExtractor(), new SecurityAccessControlAnalyzer(Regex::create()), new SecurityFirewallAnalyzer(Regex::create())), 'parameters' => ['--redos-threshold' => 'extreme'], 'message' => 'Invalid value for --redos-threshold:'];
        yield 'validator, no validator' => ['command' => static fn (): Command => new ValidatorCommand(new ValidatedClassLocator(null)), 'parameters' => [], 'message' => 'Validator service is not available.'];
    }

    private static function lint(): LintCommand
    {
        $analysis = new AnalysisService(RegexParser::create());

        return new LintCommand(new LintService($analysis, new PatternSourceCollection([new PhpFilePatternSource(new PatternExtractor(new TokenBasedExtractionStrategy()))])), $analysis);
    }
}
