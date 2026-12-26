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

namespace PHPRegex\Tests\Integration\Bridge;

use Illuminate\Support\Facades\Artisan;
use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Cli\Output;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Tests\Integration\Bridge\Laravel\LaravelTestCase;
use PHPRegex\Tests\Support\FrameworkKernel;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\Newlines;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * explain, compare and transpile are one command in three front ends: the
 * regex binary, a Symfony application and a Laravel application print the
 * same screen, colours included, the same document and the same exit code
 * for the same target. Where the target came from (an option, the bundle,
 * the configuration file) and how long the solver took are the only words
 * that differ.
 */
final class CommandParityTest extends LaravelTestCase
{
    use TemporaryProject;

    /**
     * @var array{string, string}|null
     */
    private ?array $symfonyDirectories = null;

    /**
     * @param list<string>                           $arguments
     * @param array<string, string>                  $options
     * @param list<array{string, string, int|false}> $oracle    patterns, a subject, and what preg_match() returns
     * @param bool                                   $usage     whether the command line's parser refuses the arguments, and adds its usage line
     */
    #[Test]
    #[DataProvider('provideInvocations')]
    public function test_console_is_the_same_in_every_front_end(string $command, array $arguments, array $options, int $exitCode, array $oracle = [], bool $usage = false): void
    {
        // The engine first: the strings that ground the verdict, and the
        // patterns it refuses.
        foreach ($oracle as [$pattern, $subject, $matches]) {
            $this->assertSame($matches, @preg_match($pattern, $subject), \sprintf('preg_match(%s, "%s")', $pattern, $subject));
        }

        foreach ([true, false] as $decorated) {
            $cli = $this->runCli($command, $arguments, $options, $decorated);
            $symfony = $this->runSymfony($command, $arguments, $options, $decorated);
            $laravel = $this->runLaravel($command, $arguments, $options, $decorated);
            $context = ($decorated ? 'decorated' : 'plain')."\n--- cli\n".$cli[1].$cli[2]."\n--- symfony\n".$symfony[1].$symfony[2]."\n--- laravel\n".$laravel[1].$laravel[2];

            $this->assertSame($exitCode, $cli[0], $context);
            $this->assertSame($exitCode, $symfony[0], $context);
            $this->assertSame($exitCode, $laravel[0], $context);
            $this->assertSame(self::normalized($cli[1]), self::normalized($symfony[1]), $context);
            $this->assertSame(self::normalized($cli[1]), self::normalized($laravel[1]), $context);
            if ($usage) {
                // The command line reads its arguments itself, as for every
                // command, and its usage line follows the same error.
                $plain = static fn (string $text): string => (string) preg_replace('/\e\[[0-9;]*m/', '', $text);
                $this->assertSame($plain($symfony[2]), $plain($laravel[2]), $context);
                $this->assertStringStartsWith($plain($symfony[2]).'Usage: regex '.$command.' <pattern>', $plain($cli[2]), $context);
            } else {
                $this->assertSame(self::normalized($cli[2]), self::normalized($symfony[2]), $context);
                $this->assertSame(self::normalized($cli[2]), self::normalized($laravel[2]), $context);
            }
            // Colours on a decorated console; an HTML fragment never has any,
            // and a refused command line prints nothing on stdout.
            $this->assertSame(2 === $exitCode, '' === $cli[1], $context);
            $this->assertSame($decorated && 2 !== $exitCode && 'html' !== strtolower($options['--format'] ?? ''), str_contains($cli[1], "\e["), $context);
        }
    }

    /**
     * @return iterable<string, array{command: string, arguments: list<string>, options: array<string, string>, exitCode: int, oracle?: list<array{string, string, int|false}>, usage?: bool}>
     */
    public static function provideInvocations(): iterable
    {
        yield 'explain' => ['command' => 'explain', 'arguments' => ['/^[a-z0-9]+(?:-[a-z0-9]+)*$/'], 'options' => [], 'exitCode' => 0];
        yield 'explain, unicode' => ['command' => 'explain', 'arguments' => ['/é+/u'], 'options' => [], 'exitCode' => 0];
        yield 'explain, another delimiter and a flag' => ['command' => 'explain', 'arguments' => ['#a+#i'], 'options' => [], 'exitCode' => 0];
        // Console markup and a trailing backslash are text to show, never markup to read.
        yield 'explain, console markup in the pattern' => ['command' => 'explain', 'arguments' => ['/<fg=red>a<\/>\\\\/'], 'options' => [], 'exitCode' => 0];
        yield 'explain, a syntax error' => ['command' => 'explain', 'arguments' => ['/^(unclosed$/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/^(unclosed$/', '', false]]];
        yield 'explain, a semantic error' => ['command' => 'explain', 'arguments' => ['/(?<=a+)b/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/(?<=a+)b/', 'ab', false]]];
        yield 'explain, past a limit' => ['command' => 'explain', 'arguments' => ['/a(?#'.str_repeat('x', 100_000).')/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/a(?#'.str_repeat('x', 100_000).')/', 'a', 1]]];
        yield 'explain, an empty pattern' => ['command' => 'explain', 'arguments' => [''], 'options' => [], 'exitCode' => 2, 'oracle' => [], 'usage' => true];
        yield 'explain, html' => ['command' => 'explain', 'arguments' => ['/^a+$/'], 'options' => ['--format' => 'html'], 'exitCode' => 0];

        yield 'compare, disjoint' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^b+$/'], 'options' => [], 'exitCode' => 0, 'oracle' => [['/^a+$/', 'a', 1], ['/^b+$/', 'a', 0], ['/^a+$/', 'b', 0], ['/^b+$/', 'b', 1]]];
        yield 'compare, a conflict' => ['command' => 'compare', 'arguments' => ['/[a-z0-9-]+/', '/new/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/[a-z0-9-]+/', 'new', 1], ['/new/', 'new', 1]]];
        yield 'compare, a strict subset' => ['command' => 'compare', 'arguments' => ['/^ab$/', '/^a+b$/'], 'options' => ['--method' => 'subset'], 'exitCode' => 0, 'oracle' => [['/^ab$/', 'ab', 1], ['/^a+b$/', 'ab', 1], ['/^ab$/', 'aab', 0], ['/^a+b$/', 'aab', 1]]];
        yield 'compare, a subset of the same strings' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^aa*$/'], 'options' => ['--method' => 'subset'], 'exitCode' => 0, 'oracle' => [['/^a+$/', 'aaa', 1], ['/^aa*$/', 'aaa', 1], ['/^a+$/', '', 0], ['/^aa*$/', '', 0]]];
        yield 'compare, not a subset' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^ab$/'], 'options' => ['--method' => 'subset'], 'exitCode' => 1, 'oracle' => [['/^a+$/', 'a', 1], ['/^ab$/', 'a', 0]]];
        yield 'compare, equivalent' => ['command' => 'compare', 'arguments' => ['/[0-9]+/', '/\d+/'], 'options' => ['--method' => 'equivalence'], 'exitCode' => 0, 'oracle' => [['/[0-9]+/', '7', 1], ['/\\d+/', '7', 1], ['/[0-9]+/', 'a', 0], ['/\\d+/', 'a', 0]]];
        yield 'compare, different' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^a*$/'], 'options' => ['--method' => 'equivalence'], 'exitCode' => 1, 'oracle' => [['/^a+$/', '', 0], ['/^a*$/', '', 1]]];
        yield 'compare, the other algorithms' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^b+$/'], 'options' => ['--minimizer' => 'moore', '--determinizer' => 'subset'], 'exitCode' => 0, 'oracle' => [['/^a+$/', 'b', 0], ['/^b+$/', 'b', 1]]];
        yield 'compare, the names spelled loosely' => ['command' => 'compare', 'arguments' => ['/foo|bar/', '/bar|foo/'], 'options' => ['--method' => ' Equivalence ', '--minimizer' => ' Moore ', '--determinizer' => 'Subset-Indexed'], 'exitCode' => 0, 'oracle' => [['/foo|bar/', 'bar', 1], ['/bar|foo/', 'foo', 1], ['/foo|bar/', 'baz', 0], ['/bar|foo/', 'baz', 0]]];
        yield 'compare, first pattern invalid' => ['command' => 'compare', 'arguments' => ['/^(a$/', '/b/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/^(a$/', 'a', false]]];
        yield 'compare, second pattern invalid' => ['command' => 'compare', 'arguments' => ['/a/', '/(b/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/(b/', 'b', false]]];
        yield 'compare, a backreference' => ['command' => 'compare', 'arguments' => ['/(a)\1/', '/aa/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/(a)\\1/', 'aa', 1], ['/aa/', 'aa', 1]]];
        yield 'compare, past a limit' => ['command' => 'compare', 'arguments' => ['/a(?#'.str_repeat('x', 100_000).')/', '/a/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/a(?#'.str_repeat('x', 100_000).')/', 'a', 1]]];
        yield 'compare, unicode' => ['command' => 'compare', 'arguments' => ['/^é+$/u', '/^e+$/u'], 'options' => [], 'exitCode' => 0, 'oracle' => [['/^é+$/u', 'é', 1], ['/^e+$/u', 'é', 0], ['/^é+$/u', 'e', 0], ['/^e+$/u', 'e', 1]]];

        yield 'transpile, javascript' => ['command' => 'transpile', 'arguments' => ['/(?<year>\d{4})-(?<month>\d{2})/'], 'options' => [], 'exitCode' => 0];
        yield 'transpile, a flag' => ['command' => 'transpile', 'arguments' => ['/a+b/i'], 'options' => ['--dialect' => 'js'], 'exitCode' => 0];
        yield 'transpile, a note' => ['command' => 'transpile', 'arguments' => ['/a++b/'], 'options' => ['--dialect' => 'js'], 'exitCode' => 0];
        yield 'transpile, python' => ['command' => 'transpile', 'arguments' => ['/(?<year>\d{4})/'], 'options' => ['--dialect' => 'python'], 'exitCode' => 0];
        yield 'transpile, a warning' => ['command' => 'transpile', 'arguments' => ['/a+/U'], 'options' => ['--dialect' => 'python'], 'exitCode' => 0];
        yield 'transpile, go' => ['command' => 'transpile', 'arguments' => ['/^\d+$/'], 'options' => ['--dialect' => 'go'], 'exitCode' => 0];
        yield 'transpile, rust' => ['command' => 'transpile', 'arguments' => ['/^\d+$/'], 'options' => ['--dialect' => 'rust'], 'exitCode' => 0];
        yield 'transpile, html' => ['command' => 'transpile', 'arguments' => ['/^[a-z]+$/'], 'options' => ['--dialect' => 'html'], 'exitCode' => 0];
        yield 'transpile, unicode' => ['command' => 'transpile', 'arguments' => ['/^é+$/u'], 'options' => [], 'exitCode' => 0];
        yield 'transpile, a construct the dialect lacks' => ['command' => 'transpile', 'arguments' => ['/a\Kb/'], 'options' => ['--dialect' => 'js'], 'exitCode' => 1, 'oracle' => [['/a\Kb/', 'ab', 1], ['/a\Kb/', 'a', 0]]];
        // --format is read without its case, as every command reads it, and
        // spaces around it are refused, as regex lint and analyze refuse them.
        yield 'explain, the format in capitals' => ['command' => 'explain', 'arguments' => ['/a+/'], 'options' => ['--format' => 'HTML'], 'exitCode' => 0];
        yield 'compare, the format in capitals' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^b+$/'], 'options' => ['--format' => 'Console'], 'exitCode' => 0];
        yield 'transpile, the format between spaces' => ['command' => 'transpile', 'arguments' => ['/a+b/i'], 'options' => ['--format' => ' console '], 'exitCode' => 2];
        yield 'transpile, an empty pattern' => ['command' => 'transpile', 'arguments' => [''], 'options' => [], 'exitCode' => 2, 'oracle' => [], 'usage' => true];
        yield 'transpile, an invalid pattern' => ['command' => 'transpile', 'arguments' => ['/^(a$/'], 'options' => [], 'exitCode' => 1, 'oracle' => [['/^(a$/', 'a', false]]];
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $options
     */
    #[Test]
    #[DataProvider('provideDocuments')]
    public function test_json_is_the_same_in_every_front_end(string $command, array $arguments, array $options, int $exitCode, string $address): void
    {
        $options['--format'] = 'json';
        $cli = $this->runCli($command, $arguments, $options, false);
        $symfony = $this->runSymfony($command, $arguments, $options, false);
        $laravel = $this->runLaravel($command, $arguments, $options, false);
        $context = "--- cli\n".$cli[1].$cli[2]."\n--- symfony\n".$symfony[1].$symfony[2]."\n--- laravel\n".$laravel[1].$laravel[2];

        $this->assertSame($exitCode, $cli[0], $context);
        $this->assertSame($exitCode, $symfony[0], $context);
        $this->assertSame($exitCode, $laravel[0], $context);
        $document = JsonContract::decodeDocument($cli[1]);
        JsonContract::assertShape($address, $document);
        $this->assertSame(self::comparable($document), self::comparable(JsonContract::decodeDocument($symfony[1])), $context);
        $this->assertSame(self::comparable($document), self::comparable(JsonContract::decodeDocument($laravel[1])), $context);
    }

    /**
     * @return iterable<string, array{command: string, arguments: list<string>, options: array<string, string>, exitCode: int, address: string}>
     */
    public static function provideDocuments(): iterable
    {
        yield 'explain' => ['command' => 'explain', 'arguments' => ['/^a+$/'], 'options' => [], 'exitCode' => 0, 'address' => 'explain'];
        yield 'explain, an invalid pattern' => ['command' => 'explain', 'arguments' => ['/^(a$/'], 'options' => [], 'exitCode' => 1, 'address' => 'error'];
        yield 'compare, disjoint' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^b+$/'], 'options' => [], 'exitCode' => 0, 'address' => 'compare'];
        yield 'compare, a conflict' => ['command' => 'compare', 'arguments' => ['/[a-z0-9-]+/', '/new/'], 'options' => [], 'exitCode' => 1, 'address' => 'compare'];
        yield 'compare, a strict subset' => ['command' => 'compare', 'arguments' => ['/^ab$/', '/^a+b$/'], 'options' => ['--method' => 'subset'], 'exitCode' => 0, 'address' => 'compare'];
        yield 'compare, not a subset' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^ab$/'], 'options' => ['--method' => 'subset'], 'exitCode' => 1, 'address' => 'compare'];
        yield 'compare, different' => ['command' => 'compare', 'arguments' => ['/^a+$/', '/^a*$/'], 'options' => ['--method' => 'equivalence'], 'exitCode' => 1, 'address' => 'compare'];
        yield 'compare, an invalid pattern' => ['command' => 'compare', 'arguments' => ['/a/', '/(b/'], 'options' => [], 'exitCode' => 1, 'address' => 'error'];
        yield 'compare, a backreference' => ['command' => 'compare', 'arguments' => ['/(a)\1/', '/aa/'], 'options' => [], 'exitCode' => 1, 'address' => 'error'];
        yield 'transpile' => ['command' => 'transpile', 'arguments' => ['/(?<y>\d{4})/'], 'options' => [], 'exitCode' => 0, 'address' => 'transpile'];
        yield 'transpile, a construct the dialect lacks' => ['command' => 'transpile', 'arguments' => ['/a\Kb/'], 'options' => [], 'exitCode' => 1, 'address' => 'error'];
    }

    /**
     * The JSON a conflict prints is checked against the engine: the example
     * is one both patterns match.
     */
    #[Test]
    public function test_compare_json_example_matches_both_patterns(): void
    {
        $document = JsonContract::decodeDocument($this->runLaravel('compare', ['/[a-z0-9-]+/', '/new/'], ['--format' => 'json'], false)[1]);
        $example = $document['example'] ?? null;

        $this->assertIsString($example);
        $this->assertSame(1, preg_match('/[a-z0-9-]+/', $example));
        $this->assertSame(1, preg_match('/new/', $example));
        $this->assertFalse($document['disjoint'] ?? null);
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $options
     */
    #[Test]
    #[DataProvider('provideUsageErrors')]
    public function test_usage_error_is_the_same_in_every_front_end(string $command, array $arguments, array $options, string $message): void
    {
        foreach (['cli' => $this->runCli(...), 'symfony' => $this->runSymfony(...), 'laravel' => $this->runLaravel(...)] as $frontEnd => $run) {
            [$exitCode, $stdout, $stderr] = $run($command, $arguments, $options, false);
            $this->assertSame(2, $exitCode, $frontEnd.': '.$stdout.$stderr);
            $this->assertSame('', $stdout, $frontEnd);
            $this->assertSame('Error: '.$message, explode("\n", Newlines::lf($stderr))[0], $frontEnd);

            [$exitCode, $stdout] = $run($command, $arguments, ['--format' => 'json'] + $options, false);
            if (\array_key_exists('--format', $options)) {
                // A format it cannot read: JSON was not asked for.
                continue;
            }
            $this->assertSame(2, $exitCode, $frontEnd.': '.$stdout);
            $this->assertSame(['error' => $message, 'stage' => 'usage'], JsonContract::decodeDocument($stdout), $frontEnd);
        }
    }

    /**
     * @return iterable<string, array{command: string, arguments: list<string>, options: array<string, string>, message: string}>
     */
    public static function provideUsageErrors(): iterable
    {
        yield 'explain, a format' => ['command' => 'explain', 'arguments' => ['/a/'], 'options' => ['--format' => 'yaml'], 'message' => "Invalid value for --format: 'yaml'. Use console, html or json."];
        yield 'compare, a format' => ['command' => 'compare', 'arguments' => ['/a/', '/b/'], 'options' => ['--format' => 'yaml'], 'message' => "Invalid value for --format: 'yaml'. Use console or json."];
        yield 'compare, a method' => ['command' => 'compare', 'arguments' => ['/a/', '/b/'], 'options' => ['--method' => 'union'], 'message' => "Invalid value for --method: 'union'. Use intersection, subset or equivalence."];
        yield 'compare, a minimizer' => ['command' => 'compare', 'arguments' => ['/a/', '/b/'], 'options' => ['--minimizer' => 'brzozowski'], 'message' => "Invalid value for --minimizer: 'brzozowski'. Use hopcroft or moore."];
        yield 'compare, a determinizer' => ['command' => 'compare', 'arguments' => ['/a/', '/b/'], 'options' => ['--determinizer' => 'powerset'], 'message' => "Invalid value for --determinizer: 'powerset'. Use subset or subset_indexed."];
        yield 'compare, a method before an invalid pattern' => ['command' => 'compare', 'arguments' => ['/(a/', '/b/'], 'options' => ['--method' => 'union'], 'message' => "Invalid value for --method: 'union'. Use intersection, subset or equivalence."];
        yield 'transpile, a format' => ['command' => 'transpile', 'arguments' => ['/a/'], 'options' => ['--format' => 'yaml'], 'message' => "Invalid value for --format: 'yaml'. Use console or json."];
        yield 'transpile, a dialect' => ['command' => 'transpile', 'arguments' => ['/a/'], 'options' => ['--dialect' => 'ruby'], 'message' => "Invalid value for --dialect: 'ruby'. Use javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust or rs."];
        yield 'transpile, a dialect before an invalid pattern' => ['command' => 'transpile', 'arguments' => ['/(a/'], 'options' => ['--dialect' => 'ruby'], 'message' => "Invalid value for --dialect: 'ruby'. Use javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust or rs."];
        // The value is quoted as it was typed, whatever case the command reads it in.
        yield 'explain, a format in capitals' => ['command' => 'explain', 'arguments' => ['/a/'], 'options' => ['--format' => 'YAML'], 'message' => "Invalid value for --format: 'YAML'. Use console, html or json."];
        yield 'compare, a format in capitals' => ['command' => 'compare', 'arguments' => ['/a/', '/b/'], 'options' => ['--format' => 'Xml'], 'message' => "Invalid value for --format: 'Xml'. Use console or json."];
        yield 'transpile, a format in capitals' => ['command' => 'transpile', 'arguments' => ['/a/'], 'options' => ['--format' => 'YAML'], 'message' => "Invalid value for --format: 'YAML'. Use console or json."];
        yield 'transpile, a Python version' => ['command' => 'transpile', 'arguments' => ['/a/'], 'options' => ['--dialect' => 'python', '--python-version' => 'three'], 'message' => "Invalid value for --python-version: 'three'. Use a Python release, as 3.11 or 3.11.4."];
        yield 'transpile, a release of the regex crate' => ['command' => 'transpile', 'arguments' => ['/a/'], 'options' => ['--dialect' => 'rust', '--rust-regex-version' => '1.8'], 'message' => "Invalid value for --rust-regex-version: '1.8'. Use a release of the regex crate from 1.9 on, as 1.10 or 1.13.2."];
    }

    /**
     * The two bridges declare each command alike: its description, its
     * help, its arguments and its options with their shortcuts and
     * defaults.
     */
    #[Test]
    #[DataProvider('provideCommands')]
    public function test_both_bridges_declare_the_same_command(string $command): void
    {
        $symfony = $this->symfonyCommand($command);
        $laravel = self::laravelCommand($command);

        $this->assertSame(self::definitionOf($symfony), self::definitionOf($laravel));
        $this->assertNotSame('', $symfony->getHelp());
    }

    /**
     * @return iterable<string, array{command: string}>
     */
    public static function provideCommands(): iterable
    {
        yield 'explain' => ['command' => 'explain'];
        yield 'compare' => ['command' => 'compare'];
        yield 'transpile' => ['command' => 'transpile'];
    }

    /**
     * The banner names the author under -v only, as regex:lint's does.
     */
    #[Test]
    #[DataProvider('provideCommands')]
    public function test_banner_names_the_author_when_verbose(string $command): void
    {
        $arguments = 'compare' === $command ? ['/a/', '/b/'] : ['/a/'];
        foreach ([$this->runSymfony(...), $this->runLaravel(...)] as $run) {
            $quiet = explode("\n", Newlines::lf($run($command, $arguments, [], false)[1]))[0];
            $verbose = explode("\n", Newlines::lf($run($command, $arguments, [], false, OutputInterface::VERBOSITY_VERBOSE)[1]))[0];

            $this->assertMatchesRegularExpression('/^PHPRegex \S+$/', $quiet);
            $this->assertMatchesRegularExpression('/^PHPRegex \S+ by Younes ENNAJI$/', $verbose);
        }
    }

    #[Before]
    protected function rememberTheWorkingDirectory(): void
    {
        $this->rememberWorkingDirectory();
    }

    #[After]
    protected function removeTheProjects(): void
    {
        $this->removeTemporaryProjects();
        $this->symfonyDirectories = null;
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        $config = self::configOf($app);
        $config->set('php-regex.cache.directory', null);
        $config->set('php-regex.cache.store', null);
        $config->set('php-regex.runtime_pcre_validation', false);
        $config->set('php-regex.php_version', self::php());
    }

    /**
     * The PHP version every front end judges for: the running one, named
     * explicitly so that no front end reads a composer.json of its own.
     */
    private static function php(): string
    {
        return \sprintf('%d.%d', \PHP_MAJOR_VERSION, \PHP_MINOR_VERSION);
    }

    /**
     * Where the target came from, and how long the solver took, are the
     * words a front end says its own way.
     */
    private static function normalized(string $text): string
    {
        $text = Newlines::lf($text);
        $text = (string) preg_replace('/^(.*Target.* : .*) \([^()\n]*\)$/m', '$1 (…)', $text);

        // The time, colours around it or not: "\e[33m7.4 ms" has no word
        // boundary before the digit.
        return (string) preg_replace('/(?<![0-9.])[0-9]+(?:\.[0-9]+)? ms\b/', '… ms', $text);
    }

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<array-key, mixed>
     */
    private static function comparable(array $document): array
    {
        if (\array_key_exists('elapsed_ms', $document)) {
            $document['elapsed_ms'] = 0;
        }
        if (\is_array($document['target'] ?? null)) {
            foreach (['php_source', 'pcre_source', 'locale_source'] as $key) {
                $document['target'][$key] = null;
            }
        }

        return $document;
    }

    /**
     * @return array{description: string, help: string, arguments: list<array{string, bool, bool, mixed}>, options: list<array{string, string|null, bool, bool, bool, mixed}>}
     */
    private static function definitionOf(Command $command): array
    {
        $definition = $command->getDefinition();

        return [
            'description' => $command->getDescription(),
            'help' => $command->getHelp(),
            'arguments' => array_values(array_map(
                static fn (InputArgument $argument): array => [$argument->getName(), $argument->isRequired(), $argument->isArray(), $argument->getDefault()],
                $definition->getArguments(),
            )),
            'options' => array_values(array_map(
                static fn (InputOption $option): array => [$option->getName(), $option->getShortcut(), $option->acceptValue(), $option->isValueRequired(), $option->isArray(), $option->getDefault()],
                $definition->getOptions(),
            )),
        ];
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $options
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runCli(string $command, array $arguments, array $options, bool $decorated): array
    {
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);
        $application = ApplicationFactory::create(new Output($decorated, false, '#', '-', $errors));
        $argv = ['regex', $decorated ? '--ansi' : '--no-ansi', $command, ...$arguments];
        foreach ($options as $name => $value) {
            $argv[] = $name.'='.$value;
        }
        $argv[] = '--php-version='.self::php();

        $level = ob_get_level();
        ob_start();

        try {
            $exitCode = $application->run($argv);
            $stdout = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        rewind($errors);
        $stderr = (string) stream_get_contents($errors);
        fclose($errors);

        return [$exitCode, $stdout, $stderr];
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $options
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runSymfony(string $command, array $arguments, array $options, bool $decorated, int $verbosity = OutputInterface::VERBOSITY_NORMAL): array
    {
        $kernel = $this->symfonyKernel();

        try {
            $tester = new CommandTester((new Application($kernel))->find('regex:'.$command));
            $exitCode = $tester->execute(self::input($command, $arguments, $options), ['decorated' => $decorated, 'capture_stderr_separately' => true, 'verbosity' => $verbosity]);
        } finally {
            $kernel->shutdown();
        }

        return [$exitCode, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $options
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runLaravel(string $command, array $arguments, array $options, bool $decorated, int $verbosity = OutputInterface::VERBOSITY_NORMAL): array
    {
        $tester = new CommandTester(self::laravelCommand($command));
        $exitCode = $tester->execute(self::input($command, $arguments, $options), ['decorated' => $decorated, 'capture_stderr_separately' => true, 'verbosity' => $verbosity]);

        return [$exitCode, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $options
     *
     * @return array<string, string>
     */
    private static function input(string $command, array $arguments, array $options): array
    {
        $names = 'compare' === $command ? ['pattern1', 'pattern2'] : ['pattern'];
        $input = [];
        foreach ($arguments as $index => $argument) {
            $input[$names[$index]] = $argument;
        }

        return $input + $options;
    }

    /**
     * One project and one cache for the whole test: the container compiled
     * by the first run serves the next ones.
     */
    private function symfonyKernel(): FrameworkKernel
    {
        $this->symfonyDirectories ??= [$this->makeProject(), $this->makeProject()];

        return new FrameworkKernel($this->symfonyDirectories[0], $this->symfonyDirectories[1], ['php_version' => self::php()]);
    }

    private function symfonyCommand(string $command): Command
    {
        $kernel = $this->symfonyKernel();

        try {
            return (new Application($kernel))->find('regex:'.$command);
        } finally {
            $kernel->shutdown();
        }
    }

    private static function laravelCommand(string $command): Command
    {
        $found = Artisan::all()['regex:'.$command] ?? null;
        self::assertInstanceOf(Command::class, $found);

        return $found;
    }
}
