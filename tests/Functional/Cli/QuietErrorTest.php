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

use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * --quiet silences the output, the warnings and the notes, never an error:
 * a run that fails says why on stderr in one "Error: " line, with its exit
 * code, and stdout stays empty, whatever the command.
 */
final class QuietErrorTest extends TestCase
{
    use RunsRegexCli;
    use TemporaryProject;

    private const UNCLOSED = 'Expected ) at end of input (found eof).';

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideFailingRuns')]
    public function test_a_quiet_run_that_fails_says_why_on_stderr(array $arguments, string $error): void
    {
        $this->enterProject(['src/a.php' => "<?php\n\npreg_match('/(a/', \$s);\n"]);

        [$exitCode, $stdout, $stderr] = $this->runRegex(['--quiet', ...$arguments]);

        $this->assertSame(1, $exitCode, $stderr);
        $this->assertSame('', $stdout);
        $this->assertStringStartsWith('Error: ', $stderr);
        $this->assertStringContainsString($error, $stderr);
    }

    /**
     * --silent silences everything, as Symfony's does from 7.2 on: the
     * output, the document and the errors alike. The exit code alone says
     * how the run went.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideSilentRuns')]
    public function test_a_silent_run_writes_nothing_and_keeps_its_exit_code(array $arguments, int $exitCode): void
    {
        $this->enterProject(['src/a.php' => "<?php\n\npreg_match('/(a/', \$s);\n"]);

        [$code, $stdout, $stderr] = $this->runRegex(['--silent', ...$arguments]);

        $this->assertSame($exitCode, $code);
        $this->assertSame('', $stdout);
        $this->assertSame('', $stderr);
    }

    /**
     * @return iterable<string, array{arguments: list<string>, exitCode: int}>
     */
    public static function provideSilentRuns(): iterable
    {
        yield 'the output' => ['arguments' => ['validate', '/a/'], 'exitCode' => 0];
        yield 'a document' => ['arguments' => ['analyze', '/a/', '--format=json'], 'exitCode' => 0];
        yield 'an error' => ['arguments' => ['validate', '/(a/'], 'exitCode' => 1];
        yield 'an error the command line holds' => ['arguments' => ['bogus'], 'exitCode' => 2];
        yield 'the errors of lint' => ['arguments' => ['lint', 'src', '--jobs=1'], 'exitCode' => 1];
        yield 'a note of the target' => ['arguments' => ['validate', '/a/', '--pcre-version=10.99', '--format=json'], 'exitCode' => 0];
    }

    /**
     * @return iterable<string, array{arguments: list<string>, error: string}>
     */
    public static function provideFailingRuns(): iterable
    {
        yield 'analyze' => ['arguments' => ['analyze', '/(a/'], 'error' => self::UNCLOSED];
        yield 'analyze, a confirmed ReDoS' => ['arguments' => ['analyze', '/(a+)+$/', '--redos-mode=confirmed'], 'error' => 'ReDoS'];
        yield 'compare' => ['arguments' => ['compare', '/(a/', '/a/'], 'error' => 'Pattern 1: '.self::UNCLOSED];
        yield 'compare, the answer no' => ['arguments' => ['compare', '/a/', '/b/', '--method=subset'], 'error' => 'Pattern 1 allows strings that Pattern 2 forbids.'];
        yield 'compare, a construct no automaton compares' => ['arguments' => ['compare', '/(a)\1/', '/a/'], 'error' => 'Comparison not supported: Backreferences'];
        yield 'debug' => ['arguments' => ['debug', '/(a/'], 'error' => self::UNCLOSED];
        yield 'debug, a confirmed ReDoS' => ['arguments' => ['debug', '/(a+)+$/', '--redos-mode=confirmed'], 'error' => 'ReDoS risk CRITICAL'];
        yield 'debug, a pattern left open' => ['arguments' => ['debug', '/a'], 'error' => 'No closing delimiter "/" found.'];
        yield 'diagram' => ['arguments' => ['diagram', '/(a/'], 'error' => self::UNCLOSED];
        yield 'explain' => ['arguments' => ['explain', '/(a/'], 'error' => self::UNCLOSED];
        yield 'format' => ['arguments' => ['format', '/(a/'], 'error' => self::UNCLOSED];
        yield 'generate' => ['arguments' => ['generate', '/(a/'], 'error' => self::UNCLOSED];
        yield 'graph' => ['arguments' => ['graph', '/(a/'], 'error' => self::UNCLOSED];
        yield 'graph, a construct no automaton draws' => ['arguments' => ['graph', '/(a)\1/'], 'error' => 'Graph generation failed: Backreferences'];
        yield 'highlight' => ['arguments' => ['highlight', '/(a/'], 'error' => self::UNCLOSED];
        yield 'lint' => ['arguments' => ['lint', 'src', '--jobs=1'], 'error' => '1 invalid pattern'];
        yield 'parse' => ['arguments' => ['parse', '/(a/'], 'error' => self::UNCLOSED];
        yield 'parse, a pattern that parses and is invalid' => ['arguments' => ['parse', '/a{2,1}/', '--validate'], 'error' => 'Invalid quantifier range "{2,1}": min > max.'];
        yield 'redos' => ['arguments' => ['redos', '/(a/', '--input=a'], 'error' => self::UNCLOSED];
        yield 'transpile' => ['arguments' => ['transpile', '/(a/'], 'error' => self::UNCLOSED];
        yield 'transpile, a construct the dialect lacks' => ['arguments' => ['transpile', '/a\Kb/', '--dialect=python'], 'error' => 'Transpile failed: \K is not supported in Python re. Capture what follows it and read the group, as "a(b)" for "a\Kb".'];
        yield 'validate' => ['arguments' => ['validate', '/(a/'], 'error' => self::UNCLOSED];
    }
}
