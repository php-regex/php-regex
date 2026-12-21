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
use PHPRegex\Symfony\Analyzer\RoutesAnalyzer;
use PHPRegex\Symfony\Command\AnalyzeCommand;
use PHPRegex\Symfony\Command\ExplainCommand;
use PHPRegex\Symfony\Command\LintCommand;
use PHPRegex\Symfony\Command\RoutesCommand;
use PHPRegex\Symfony\Command\SecurityCommand;
use PHPRegex\Symfony\Command\ValidatorCommand;
use PHPRegex\Symfony\Routing\RouteConflictAnalyzer;
use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Symfony\Security\SecurityFirewallAnalyzer;
use PHPRegex\Symfony\Validator\ValidatedClassLocator;
use PHPRegex\Tests\Fixtures\Symfony\ValidatorAudit\src\Entity\Signup;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\ConsoleReportFormatter;
use PHPRegex\Toolkit\Report\JsonReportFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\Validation;

/**
 * The commands that print a report of their own, not through the shared
 * console runner, say a failure under -q as the others do: one "Error: "
 * line on the error output, the report silenced, the exit code kept. A
 * command line they refuse is said the same way.
 */
final class QuietReportFailureTest extends TestCase
{
    use TemporaryProject;

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideFailingRuns')]
    public function test_a_quiet_run_that_fails_says_why_on_the_error_output(string $command, array $arguments, int $status, string $error): void
    {
        $project = $this->enterProject([
            'src/a.php' => "<?php\n\npreg_match('/(a/', \$s);\n",
            'security.yaml' => "security:\n    access_control:\n        - { path: ^/admin, roles: ROLE_ADMIN }\n        - { path: ^/admin/public, roles: PUBLIC_ACCESS }\n",
            'broken.yaml' => "security: [\n",
        ]);
        $tester = new CommandTester($this->command($command, $project));

        $this->assertSame($status, $tester->execute($arguments, ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_QUIET, 'decorated' => false]));
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringStartsWith('Error: ', $tester->getErrorOutput());
        $this->assertStringContainsString($error, $tester->getErrorOutput());
        $this->assertSame(1, substr_count($tester->getErrorOutput(), 'Error: '));
    }

    /**
     * @return iterable<string, array{command: string, arguments: array<string, mixed>, status: int, error: string}>
     */
    public static function provideFailingRuns(): iterable
    {
        yield 'analyze, a finding that fails the run' => ['command' => 'analyze', 'arguments' => ['--only' => ['routes']], 'status' => Command::FAILURE, 'error' => 'issues --fail-on names'];
        yield 'analyze, an analyzer it does not know' => ['command' => 'analyze', 'arguments' => ['--only' => ['cache']], 'status' => Command::INVALID, 'error' => 'Unknown analyzer ids: cache.'];
        yield 'analyze, a format it does not know' => ['command' => 'analyze', 'arguments' => ['--format' => 'xml'], 'status' => Command::INVALID, 'error' => 'The --format value must be one of: console, json.'];
        yield 'routes, a shadowed route' => ['command' => 'routes', 'arguments' => [], 'status' => Command::FAILURE, 'error' => 'issues found.'];
        yield 'routes, no router' => ['command' => 'routes without a router', 'arguments' => [], 'status' => Command::INVALID, 'error' => 'Router service is not available.'];
        yield 'security, a rule another shadows' => ['command' => 'security', 'arguments' => ['--config' => ['security.yaml']], 'status' => Command::FAILURE, 'error' => 'issues found.'];
        yield 'security, a configuration it cannot read' => ['command' => 'security', 'arguments' => ['--config' => ['broken.yaml']], 'status' => Command::INVALID, 'error' => 'broken.yaml'];
        yield 'security, a threshold it does not know' => ['command' => 'security', 'arguments' => ['--config' => ['security.yaml'], '--redos-threshold' => 'loud'], 'status' => Command::INVALID, 'error' => 'Invalid value for --redos-threshold'];
        yield 'security, no configuration' => ['command' => 'security', 'arguments' => [], 'status' => Command::INVALID, 'error' => 'No security configuration found'];
        yield 'validator, a constraint that fails' => ['command' => 'validator with a validator', 'arguments' => ['classes' => [Signup::class]], 'status' => Command::FAILURE, 'error' => 'issues found.'];
        yield 'validator, no validator' => ['command' => 'validator', 'arguments' => [], 'status' => Command::INVALID, 'error' => 'Validator service is not available.'];
        yield 'validator, a format it does not know' => ['command' => 'validator', 'arguments' => ['--format' => 'xml'], 'status' => Command::INVALID, 'error' => 'The --format value must be one of: console, json.'];
        // A command whose runner gives the failure: the same line.
        yield 'explain, an invalid pattern' => ['command' => 'explain', 'arguments' => ['pattern' => '/(?<=a+)b/'], 'status' => Command::FAILURE, 'error' => 'Lookbehind is unbounded.'];
        yield 'lint, an invalid pattern' => ['command' => 'lint', 'arguments' => ['paths' => ['src'], '--no-routes' => true, '--no-validators' => true, '--jobs' => '1'], 'status' => Command::FAILURE, 'error' => '1 invalid patterns.'];
        yield 'lint, a format it does not know' => ['command' => 'lint', 'arguments' => ['paths' => ['src'], '--format' => 'xml', '--no-routes' => true, '--no-validators' => true], 'status' => Command::INVALID, 'error' => "Invalid format 'xml'"];
    }

    /**
     * A quiet run that passes writes nothing at all.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('providePassingRuns')]
    public function test_a_quiet_run_that_passes_writes_nothing(string $command, array $arguments): void
    {
        $project = $this->enterProject(['security.yaml' => "security:\n    access_control:\n        - { path: ^/admin, roles: ROLE_ADMIN }\n"]);
        $tester = new CommandTester($this->command($command, $project));

        $this->assertSame(Command::SUCCESS, $tester->execute($arguments, ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_QUIET, 'decorated' => false]));
        $this->assertSame('', $tester->getDisplay());
        $this->assertSame('', $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{command: string, arguments: array<string, mixed>}>
     */
    public static function providePassingRuns(): iterable
    {
        yield 'analyze, routes none shadows' => ['command' => 'analyze over distinct routes', 'arguments' => []];
        yield 'routes, none shadowed' => ['command' => 'routes over distinct routes', 'arguments' => []];
        yield 'security, a rule nothing shadows' => ['command' => 'security', 'arguments' => ['--config' => ['security.yaml']]];
        yield 'validator, a class without constraints' => ['command' => 'validator with a validator', 'arguments' => ['classes' => [self::class]]];
    }

    /**
     * Not quiet, the error is the report's or the error block's: no error
     * line besides.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideRunsThatAreNotQuiet')]
    public function test_a_run_that_is_not_quiet_says_its_failure_once(string $command, array $arguments, int $status, string $error): void
    {
        $project = $this->enterProject([
            'src/a.php' => "<?php\n\npreg_match('/(a/', \$s);\n",
            'security.yaml' => "security:\n    access_control:\n        - { path: ^/admin, roles: ROLE_ADMIN }\n        - { path: ^/admin/public, roles: PUBLIC_ACCESS }\n",
            'broken.yaml' => "security: [\n",
        ]);
        $tester = new CommandTester($this->command($command, $project));

        $this->assertSame($status, $tester->execute($arguments, ['capture_stderr_separately' => true, 'decorated' => false]));
        $this->assertNotSame('', $tester->getDisplay().$tester->getErrorOutput());
        $this->assertStringNotContainsString('Error: ', $tester->getErrorOutput().$tester->getDisplay());
        $this->assertSame(1, substr_count($tester->getDisplay().$tester->getErrorOutput(), $error), $tester->getDisplay().$tester->getErrorOutput());
    }

    /**
     * The failing runs whose console says the failure in no "Error: " line
     * of its own: the lint says a format it does not know in one, quiet or
     * not. The error is the failure as the report words it, where a quiet
     * run counts it instead ("2 issues found.").
     *
     * @return iterable<string, array{command: string, arguments: array<string, mixed>, status: int, error: string}>
     */
    public static function provideRunsThatAreNotQuiet(): iterable
    {
        $reported = [
            'analyze, a finding that fails the run' => '1 shadowed routes detected.',
            'routes, a shadowed route' => '1 shadowed routes detected.',
            'security, a rule another shadows' => '1 shadowed rules detected.',
            'validator, a constraint that fails' => '6 findings on 9 Regex constraints.',
            'lint, an invalid pattern' => '1 invalid patterns, 0 warnings',
        ];
        foreach (self::provideFailingRuns() as $name => $row) {
            if ('lint, a format it does not know' !== $name) {
                yield $name => array_replace($row, ['error' => $reported[$name] ?? $row['error']]);
            }
        }
    }

    private function command(string $name, string $project): Command
    {
        return match ($name) {
            'analyze' => new AnalyzeCommand([new RoutesAnalyzer(new RouteConflictAnalyzer(Regex::create()), router: $this->router())], new ConsoleReportFormatter(), new JsonReportFormatter()),
            'routes' => new RoutesCommand(new RouteConflictAnalyzer(Regex::create()), router: $this->router()),
            'analyze over distinct routes' => new AnalyzeCommand([new RoutesAnalyzer(new RouteConflictAnalyzer(Regex::create()), router: $this->router(shadowed: false))], new ConsoleReportFormatter(), new JsonReportFormatter()),
            'routes over distinct routes' => new RoutesCommand(new RouteConflictAnalyzer(Regex::create()), router: $this->router(shadowed: false)),
            'explain' => new ExplainCommand(),
            'routes without a router' => new RoutesCommand(new RouteConflictAnalyzer(Regex::create())),
            'security' => new SecurityCommand(new SecurityConfigExtractor(), new SecurityAccessControlAnalyzer(Regex::create()), new SecurityFirewallAnalyzer(Regex::create())),
            'validator' => new ValidatorCommand(new ValidatedClassLocator(null)),
            'validator with a validator' => new ValidatorCommand(new ValidatedClassLocator(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator())),
            default => new LintCommand(
                lint: new LintService($analysis = new AnalysisService(RegexParser::create()), new PatternSourceCollection([new PhpFilePatternSource(new PatternExtractor(new TokenBasedExtractionStrategy()))])),
                analysis: $analysis,
                defaultPaths: ['src'],
                projectDir: $project,
            ),
        };
    }

    /**
     * Shadowed, a route the one before it shadows: /users/list never runs.
     */
    private function router(bool $shadowed = true): RouterInterface
    {
        $collection = new RouteCollection();
        $collection->add('api_user_show', new Route('/users/{id}', [], $shadowed ? [] : ['id' => '\d+']));
        $collection->add('api_user_list', new Route('/users/list'));

        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($collection);

        return $router;
    }
}
