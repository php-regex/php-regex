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
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\Source\PatternSourceCollection;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Symfony\Command\AnalyzeCommand;
use PHPRegex\Symfony\Command\CompareCommand;
use PHPRegex\Symfony\Command\ExplainCommand;
use PHPRegex\Symfony\Command\LintCommand;
use PHPRegex\Symfony\Command\SecurityCommand;
use PHPRegex\Symfony\Command\TranspileCommand;
use PHPRegex\Symfony\Command\ValidatorCommand;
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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An option given from code, through an ArrayInput, is read as the command
 * line would give it: a number as the digits written, a single value of an
 * option that takes several as a list of one. A value no command line can
 * give, a list where one value goes, a boolean, is a usage error naming the
 * option, never a value silently left out.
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
    }

    public function lint(?string $projectDir = null): LintCommand
    {
        $analysis = new AnalysisService(RegexParser::create());

        return new LintCommand(
            lint: new LintService($analysis, new PatternSourceCollection([])),
            analysis: $analysis,
            defaultPaths: ['src'],
            projectDir: $projectDir,
        );
    }
}
