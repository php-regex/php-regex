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
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\ConsoleReportFormatter;
use PHPRegex\Toolkit\Report\JsonReportFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An option or an argument given from code, through an ArrayInput, is read
 * as the command line would give it: a number as the digits written, a
 * single value where several go as a list of one, a flag as true or false.
 * A value no command line can give, a list where one value goes, a boolean
 * for an option that takes a value, a string for a flag, is a usage error
 * naming the option or the argument, never a value silently left out.
 */
final class OptionsFromCodeTest extends TestCase
{
    use TemporaryProject;

    #[Test]
    public function test_a_number_is_read_as_the_digits_the_command_line_writes(): void
    {
        $project = $this->makeProject(['src/Pattern.php' => "<?php\n\npreg_match('/a/', 'a');\n", 'vendor/Skipped.php' => "<?php\n\npreg_match('/(/', 'a');\n"]);
        $tester = new CommandTester($this->lint($project));

        $status = $tester->execute(['paths' => [$project], '--jobs' => 1, '--min-savings' => 0, '--exclude' => 'vendor', '--format' => 'json', '--no-routes' => true, '--no-validators' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(0, $status, $tester->getDisplay().$tester->getErrorOutput());
        $document = JsonContract::decodeDocument($tester->getDisplay());
        $this->assertArrayNotHasKey('error', $document);
        // Oracle: the excluded file holds the one pattern PCRE refuses.
        $this->assertSame(1, preg_match("~preg_match\\('([^']+)'~", (string) file_get_contents($project.'/vendor/Skipped.php'), $skipped));
        $this->assertFalse(@preg_match($skipped[1], 'a'));
        $this->assertSame(1, preg_match('/a/', 'a'));
    }

    /**
     * One path given where several go is a list of one, as one path on the
     * command line is: the run lints it, not the configured paths.
     */
    #[Test]
    public function test_a_single_path_is_read_as_a_list_of_one(): void
    {
        $project = $this->makeProject(['src/Pattern.php' => "<?php\n\npreg_match('/a/', 'a');\n", 'lib/Broken.php' => "<?php\n\npreg_match('/(/', 'a');\n"]);
        $tester = new CommandTester($this->lint($project));

        $status = $tester->execute(['paths' => $project.'/lib', '--format' => 'json', '--no-routes' => true, '--no-validators' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(1, $status, $tester->getDisplay().$tester->getErrorOutput());
        $this->assertStringContainsString('Broken.php', $tester->getDisplay());
        $this->assertStringNotContainsString('Pattern.php', $tester->getDisplay());
        // Oracle: the given path holds the one pattern PCRE refuses.
        $this->assertSame(1, preg_match("~preg_match\\('([^']+)'~", (string) file_get_contents($project.'/lib/Broken.php'), $broken));
        $this->assertFalse(@preg_match($broken[1], 'a'));
        $this->assertSame(1, preg_match('/a/', 'a'));
    }

    /**
     * A number given for an argument is the digits the command line writes:
     * the run is the one the string makes.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $written
     */
    #[Test]
    #[DataProvider('provideNumberArguments')]
    public function test_a_number_in_an_argument_is_read_as_the_digits_written(\Closure $command, array $parameters, array $written): void
    {
        $subject = $command($this);
        $this->assertInstanceOf(Command::class, $subject);
        $given = new CommandTester($subject);
        $status = $given->execute($parameters, ['capture_stderr_separately' => true]);
        $string = new CommandTester($subject);

        $this->assertSame($string->execute($written, ['capture_stderr_separately' => true]), $status);
        $this->assertSame($string->getDisplay(), $given->getDisplay());
        $this->assertSame($string->getErrorOutput(), $given->getErrorOutput());
        $this->assertStringNotContainsString('must be a string', $given->getErrorOutput());
        // Oracle: a number is no pattern PCRE compiles, its delimiter
        // alphanumeric.
        foreach (array_filter($written, is_numeric(...)) as $number) {
            $this->assertFalse(@preg_match((string) $number, ''));
        }
    }

    /**
     * @return iterable<string, array{command: \Closure(self): Command, parameters: array<string, mixed>, written: array<string, mixed>}>
     */
    public static function provideNumberArguments(): iterable
    {
        yield 'explain, its pattern' => ['command' => static fn (): Command => new ExplainCommand(), 'parameters' => ['pattern' => 5], 'written' => ['pattern' => '5']];
        yield 'compare, its second pattern' => ['command' => static fn (): Command => new CompareCommand(), 'parameters' => ['pattern1' => '/a/', 'pattern2' => 5.5], 'written' => ['pattern1' => '/a/', 'pattern2' => '5.5']];
        yield 'transpile, its pattern' => ['command' => static fn (): Command => new TranspileCommand(), 'parameters' => ['pattern' => 5, '--format' => 'json'], 'written' => ['pattern' => '5', '--format' => 'json']];
        yield 'lint, one of its paths' => ['command' => static fn (self $test): Command => $test->lint(), 'parameters' => ['paths' => [5], '--format' => 'json', '--no-routes' => true, '--no-validators' => true], 'written' => ['paths' => ['5'], '--format' => 'json', '--no-routes' => true, '--no-validators' => true]];
    }

    /**
     * A flag is set or not: true or false, as the command line gives it.
     */
    #[Test]
    public function test_a_flag_reads_a_boolean_as_given_or_not(): void
    {
        $project = $this->makeProject(['src/Pattern.php' => "<?php\n\npreg_match('/a/', 'a');\n"]);
        $tester = new CommandTester($this->lint($project));

        $this->assertSame(0, $tester->execute(['paths' => [$project.'/src'], '--format' => 'json', '--no-routes' => false, '--no-validators' => true, '--no-twig' => true], ['capture_stderr_separately' => true]), $tester->getDisplay().$tester->getErrorOutput());
        $this->assertArrayNotHasKey('error', JsonContract::decodeDocument($tester->getDisplay()));
        $this->assertSame(1, preg_match('/a/', 'a'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('provideUnusableValues')]
    public function test_a_value_no_command_line_gives_is_a_usage_error(\Closure $command, array $parameters, string $message): void
    {
        $subject = $command($this);
        $this->assertInstanceOf(Command::class, $subject);
        $tester = new CommandTester($subject);

        $this->assertSame(Command::INVALID, $tester->execute($parameters));
        $this->assertSame('Error: '.$message."\n", $tester->getDisplay());

        // Asked for JSON, the error is the envelope; a --format that is
        // itself unusable asks for nothing, and regex:security has none.
        if (!\array_key_exists('--format', $parameters) && $subject->getDefinition()->hasOption('format')) {
            $this->assertSame(Command::INVALID, $tester->execute($parameters + ['--format' => 'json']));
            $this->assertSame(['error' => $message, 'stage' => 'usage'], JsonContract::decodeDocument($tester->getDisplay()));
        }
    }

    /**
     * @return iterable<string, array{command: \Closure(self): Command, parameters: array<string, mixed>, message: string}>
     */
    public static function provideUnusableValues(): iterable
    {
        yield 'explain, a list for its format' => ['command' => static fn (): Command => new ExplainCommand(), 'parameters' => ['pattern' => '/a/', '--format' => ['json']], 'message' => 'The "--format" option takes a string, array given.'];
        yield 'compare, a list for its method' => ['command' => static fn (): Command => new CompareCommand(), 'parameters' => ['pattern1' => '/a/', 'pattern2' => '/b/', '--method' => ['subset']], 'message' => 'The "--method" option takes a string, array given.'];
        yield 'transpile, a boolean for its dialect' => ['command' => static fn (): Command => new TranspileCommand(), 'parameters' => ['pattern' => '/a/', '--dialect' => true], 'message' => 'The "--dialect" option takes a string, bool given.'];
        yield 'lint, a list for its jobs' => ['command' => static fn (self $test): Command => $test->lint(), 'parameters' => ['paths' => ['.'], '--jobs' => [2], '--no-routes' => true, '--no-validators' => true], 'message' => 'The "--jobs" option takes a string, array given.'];
        yield 'lint, a list in its excludes' => ['command' => static fn (self $test): Command => $test->lint(), 'parameters' => ['paths' => ['.'], '--exclude' => [['vendor']], '--no-routes' => true, '--no-validators' => true], 'message' => 'The "--exclude" option takes strings, array given.'];
        yield 'analyze, a list for its threshold' => ['command' => static fn (): Command => new AnalyzeCommand([], new ConsoleReportFormatter(), new JsonReportFormatter()), 'parameters' => ['--redos-threshold' => ['high']], 'message' => 'The "--redos-threshold" option takes a string, array given.'];
        yield 'analyze, a list in its analyzers' => ['command' => static fn (): Command => new AnalyzeCommand([], new ConsoleReportFormatter(), new JsonReportFormatter()), 'parameters' => ['--only' => [['routes']]], 'message' => 'The "--only" option takes strings, array given.'];
        yield 'security, a boolean for its threshold' => ['command' => static fn (): Command => new SecurityCommand(new SecurityConfigExtractor(), new SecurityAccessControlAnalyzer(Regex::create()), new SecurityFirewallAnalyzer(Regex::create())), 'parameters' => ['--redos-threshold' => false], 'message' => 'The "--redos-threshold" option takes a string, bool given.'];
        yield 'validator, a list for its format' => ['command' => static fn (): Command => new ValidatorCommand(new ValidatedClassLocator(null)), 'parameters' => ['--format' => ['json']], 'message' => 'The "--format" option takes a string, array given.'];
        yield 'lint, a list in its paths' => ['command' => static fn (self $test): Command => $test->lint(), 'parameters' => ['paths' => [['.']], '--no-routes' => true, '--no-validators' => true], 'message' => 'The "paths" argument takes strings, array given.'];
        yield 'validator, a boolean in its classes' => ['command' => static fn (): Command => new ValidatorCommand(new ValidatedClassLocator(null)), 'parameters' => ['classes' => [true]], 'message' => 'The "classes" argument takes strings, bool given.'];
        yield 'lint, a string for a flag' => ['command' => static fn (self $test): Command => $test->lint(), 'parameters' => ['paths' => ['.'], '--no-routes' => 'false', '--no-validators' => true], 'message' => 'The "--no-routes" option takes a boolean, string given.'];
        yield 'analyze, a number for a flag' => ['command' => static fn (): Command => new AnalyzeCommand([], new ConsoleReportFormatter(), new JsonReportFormatter()), 'parameters' => ['--debug' => 1], 'message' => 'The "--debug" option takes a boolean, int given.'];
        yield 'security, a list for a flag' => ['command' => static fn (): Command => new SecurityCommand(new SecurityConfigExtractor(), new SecurityAccessControlAnalyzer(Regex::create()), new SecurityFirewallAnalyzer(Regex::create())), 'parameters' => ['--skip-firewalls' => ['yes']], 'message' => 'The "--skip-firewalls" option takes a boolean, array given.'];
        yield 'routes, a string for a flag' => ['command' => static fn (): Command => new RoutesCommand(new RouteConflictAnalyzer(Regex::create())), 'parameters' => ['--show-overlaps' => 'no'], 'message' => 'The "--show-overlaps" option takes a boolean, string given.'];
    }

    /**
     * The flags of the application, --verbose among them, are its own: a
     * level given from code there is read as Symfony reads it.
     */
    #[Test]
    public function test_the_flags_of_the_application_are_left_to_it(): void
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader(new FactoryCommandLoader(['regex:explain' => static fn (): Command => new ExplainCommand()]));
        $tester = new ApplicationTester($application);

        $this->assertSame(0, $tester->run(['command' => 'regex:explain', 'pattern' => '/a/', '--verbose' => 3]), $tester->getDisplay());
        $this->assertStringNotContainsString('option takes', $tester->getDisplay());
        $this->assertSame(1, preg_match('/a/', 'a'));
    }

    public function lint(?string $projectDir = null): LintCommand
    {
        $analysis = new AnalysisService(RegexParser::create());

        return new LintCommand(
            lint: new LintService($analysis, new PatternSourceCollection([new PhpFilePatternSource(new PatternExtractor(new TokenBasedExtractionStrategy()))])),
            analysis: $analysis,
            defaultPaths: ['src'],
            projectDir: $projectDir,
        );
    }
}
