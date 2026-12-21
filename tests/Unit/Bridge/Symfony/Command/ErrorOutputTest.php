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

use PHPRegex\Symfony\Analyzer\AnalysisContext;
use PHPRegex\Symfony\Analyzer\AnalyzerInterface;
use PHPRegex\Symfony\Command\AnalyzeCommand;
use PHPRegex\Symfony\Command\RoutesCommand;
use PHPRegex\Symfony\Command\SecurityCommand;
use PHPRegex\Symfony\Command\ValidatorCommand;
use PHPRegex\Symfony\Exception\SecurityConfigException;
use PHPRegex\Symfony\Routing\RouteConflictAnalyzer;
use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Symfony\Security\SecurityFirewallAnalyzer;
use PHPRegex\Symfony\Validator\ValidatedClassLocator;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\SplitConsoleOutput;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\AnalysisNotice;
use PHPRegex\Toolkit\Report\CheckOutcome;
use PHPRegex\Toolkit\Report\ConsoleReportFormatter;
use PHPRegex\Toolkit\Report\JsonReportFormatter;
use PHPRegex\Toolkit\Report\ReportSection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;

/**
 * regex:analyze, regex:security, regex:validator and regex:routes write an
 * error to the error output, as regex:explain, regex:compare and
 * regex:transpile do: the standard output holds the report alone, or the
 * JSON envelope when the command line asked for JSON. The exit code is the
 * usage one, 2.
 */
final class ErrorOutputTest extends TestCase
{
    /**
     * @param array<string, mixed> $parameters
     * @param bool                 $started    whether the run printed its banner before it stopped
     */
    #[Test]
    #[DataProvider('provideErrors')]
    public function test_an_error_is_written_to_the_error_output(\Closure $command, array $parameters, string $message, bool $started): void
    {
        $subject = $command($this);
        $this->assertInstanceOf(Command::class, $subject);
        $output = new SplitConsoleOutput(decorated: false, errorsDecorated: false);

        $this->assertSame(Command::INVALID, $subject->run(new ArrayInput($parameters), $output));
        // A run that started prints its banner; the error stays apart.
        if (!$started) {
            $this->assertSame('', $output->display());
        }
        $this->assertStringNotContainsString('[ERROR]', $output->display());
        $this->assertStringContainsString('[ERROR] '.$message, (string) preg_replace('/\s+/', ' ', $output->errors()));
    }

    /**
     * @return iterable<string, array{command: \Closure(self): Command, parameters: array<string, mixed>, message: string, started: bool}>
     */
    public static function provideErrors(): iterable
    {
        yield 'analyze, an unknown format' => ['command' => static fn (): Command => self::analyze(), 'parameters' => ['--format' => 'xml'], 'message' => 'The --format value must be one of: console, json.', 'started' => false];
        yield 'analyze, no analyzer' => ['command' => static fn (): Command => self::analyze(), 'parameters' => [], 'message' => 'No matching analyzers found.', 'started' => false];
        yield 'analyze, an unknown analyzer' => ['command' => static fn (): Command => self::analyze(self::analyzer()), 'parameters' => ['--only' => ['firewalls']], 'message' => 'Unknown analyzer ids: firewalls.', 'started' => false];
        yield 'analyze, an unknown kind to fail on' => ['command' => static fn (): Command => self::analyze(self::analyzer()), 'parameters' => ['--fail-on' => ['never']], 'message' => 'The --fail-on values must be one of: shadowed, overlap, redos, validator, critical, any, none.', 'started' => false];
        yield 'analyze, a security configuration it cannot read' => ['command' => static fn (): Command => self::analyze(self::analyzer(new SecurityConfigException('The security file "security.yaml" cannot be read.'))), 'parameters' => [], 'message' => 'The security file "security.yaml" cannot be read.', 'started' => true];
        yield 'security, an unknown threshold' => ['command' => static fn (): Command => self::security(), 'parameters' => ['--redos-threshold' => 'extreme'], 'message' => 'Invalid value for --redos-threshold:', 'started' => false];
        yield 'security, no configuration' => ['command' => static fn (): Command => self::security(), 'parameters' => [], 'message' => 'No security configuration found: configure the SecurityBundle, or name a security file with --config.', 'started' => false];
        yield 'security, a configuration it cannot find' => ['command' => static fn (): Command => self::security(), 'parameters' => ['--config' => [__DIR__.'/missing-security.yaml']], 'message' => 'None of the provided --config files could be found.', 'started' => false];
        yield 'validator, an unknown format' => ['command' => static fn (): Command => new ValidatorCommand(new ValidatedClassLocator(null)), 'parameters' => ['--format' => 'xml'], 'message' => 'The --format value must be one of: console, json.', 'started' => false];
        yield 'validator, no validator' => ['command' => static fn (): Command => new ValidatorCommand(new ValidatedClassLocator(null)), 'parameters' => [], 'message' => 'Validator service is not available. Install Symfony Validator or enable the validator service.', 'started' => false];
        yield 'routes, no router' => ['command' => static fn (): Command => new RoutesCommand(new RouteConflictAnalyzer(Regex::create())), 'parameters' => [], 'message' => 'Router service is not available. Install Symfony Routing or enable the router service.', 'started' => false];
    }

    /**
     * Asked for JSON, the error is the envelope, alone on the standard
     * output, and nothing reaches the error output.
     *
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('provideJsonErrors')]
    public function test_a_json_error_is_the_envelope_alone(\Closure $command, array $parameters, string $message, string $stage): void
    {
        $subject = $command();
        $this->assertInstanceOf(Command::class, $subject);
        $output = new SplitConsoleOutput(decorated: false, errorsDecorated: false);

        $this->assertSame(Command::INVALID, $subject->run(new ArrayInput($parameters + ['--format' => 'json']), $output));
        $this->assertSame(['error' => $message, 'stage' => $stage], JsonContract::decodeDocument($output->display()));
        $this->assertSame('', $output->errors());
    }

    /**
     * @return iterable<string, array{command: \Closure(): Command, parameters: array<string, mixed>, message: string, stage: string}>
     */
    public static function provideJsonErrors(): iterable
    {
        yield 'analyze, no analyzer' => ['command' => static fn (): Command => self::analyze(), 'parameters' => [], 'message' => 'No matching analyzers found.', 'stage' => 'usage'];
        yield 'analyze, a security configuration it cannot read' => ['command' => static fn (): Command => self::analyze(self::analyzer(new SecurityConfigException('The security file "security.yaml" cannot be read.'))), 'parameters' => [], 'message' => 'The security file "security.yaml" cannot be read.', 'stage' => 'config'];
        yield 'validator, no validator' => ['command' => static fn (): Command => new ValidatorCommand(new ValidatedClassLocator(null)), 'parameters' => [], 'message' => 'Validator service is not available. Install Symfony Validator or enable the validator service.', 'stage' => 'config'];
    }

    private static function analyze(AnalyzerInterface ...$analyzers): AnalyzeCommand
    {
        return new AnalyzeCommand(array_values($analyzers), new ConsoleReportFormatter(), new JsonReportFormatter());
    }

    /**
     * An analyzer of the routes that finds nothing, or stops on the
     * failure given.
     */
    private static function analyzer(?SecurityConfigException $failure = null): AnalyzerInterface
    {
        return new class($failure) implements AnalyzerInterface {
            public function __construct(private readonly ?SecurityConfigException $failure) {}

            public function getId(): string
            {
                return 'routes';
            }

            public function getLabel(): string
            {
                return 'Routes';
            }

            public function analyze(AnalysisContext $context): array
            {
                if (null !== $this->failure) {
                    throw $this->failure;
                }

                return [new ReportSection('routes', 'Routes', summary: [new AnalysisNotice(CheckOutcome::Pass, 'Nothing found.')])];
            }
        };
    }

    private static function security(): SecurityCommand
    {
        return new SecurityCommand(new SecurityConfigExtractor(), new SecurityAccessControlAnalyzer(Regex::create()), new SecurityFirewallAnalyzer(Regex::create()));
    }
}
