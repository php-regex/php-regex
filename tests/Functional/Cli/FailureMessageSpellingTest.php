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

use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Cli\Output;
use PHPRegex\Tests\Support\EngineProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A command that fails on a pattern says why, and the message quotes the
 * pattern: a control byte in it is spelled as the pattern is shown, never
 * written raw to the terminal, on stdout or on stderr, nor is the pattern a
 * command shows before it fails.
 */
final class FailureMessageSpellingTest extends TestCase
{
    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideFailingRuns')]
    public function test_a_control_the_failure_quotes_reaches_no_terminal_raw(string $pattern, array $arguments): void
    {
        $this->assertFalse(EngineProbe::compiles($pattern), 'Oracle: PCRE2 refuses '.json_encode($pattern).'.');

        [$code, $stdout, $stderr] = $this->runRegex($arguments);

        $this->assertSame(1, $code, $stdout.$stderr);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $stdout, bin2hex($stdout));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $stderr, bin2hex($stderr));
        $this->assertStringContainsString('\x1B', $stdout.$stderr);
    }

    /**
     * @return iterable<string, array{pattern: string, arguments: list<string>}>
     */
    public static function provideFailingRuns(): iterable
    {
        // With no closing delimiter, the message quotes the whole pattern;
        // a group name it refuses, the character it found.
        $patterns = ['a pattern left open' => "/a\e[2Jb", 'a refused group name' => "/(?<\e>a)/"];
        foreach ($patterns as $name => $pattern) {
            foreach (['analyze', 'debug', 'diagram', 'explain', 'format', 'graph', 'highlight', 'parse', 'transpile'] as $command) {
                yield $command.', '.$name => ['pattern' => $pattern, 'arguments' => [$command, $pattern]];
            }
            yield 'compare, '.$name.' first' => ['pattern' => $pattern, 'arguments' => ['compare', $pattern, '/b/']];
            yield 'compare, '.$name.' second' => ['pattern' => $pattern, 'arguments' => ['compare', '/b/', $pattern]];
        }
    }

    /**
     * A valid pattern a command shows, or one the command cannot carry out,
     * is spelled too: the control never reaches the terminal raw.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideRunsOnAValidPattern')]
    public function test_a_control_of_a_valid_pattern_reaches_no_terminal_raw(string $pattern, array $arguments, int $code, ?string $shown): void
    {
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');

        [$exitCode, $stdout, $stderr] = $this->runRegex($arguments);

        $this->assertSame($code, $exitCode, $stdout.$stderr);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $stdout, bin2hex($stdout));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $stderr, bin2hex($stderr));
        if (null !== $shown) {
            $this->assertStringContainsString($shown, $stdout);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, arguments: list<string>, code: int, shown: string|null}>
     */
    public static function provideRunsOnAValidPattern(): iterable
    {
        $atomic = "/\e(?>a)/";
        yield 'transpile, the source' => ['pattern' => $atomic, 'arguments' => ['transpile', $atomic, '--dialect=js'], 'code' => 0, 'shown' => '/\x1B(?>a)/'];
        // Python's re has no atomic group: the translation fails.
        yield 'transpile, a construct the target lacks' => ['pattern' => $atomic, 'arguments' => ['transpile', $atomic, '--dialect=python'], 'code' => 1, 'shown' => null];
        yield 'compare, the first pattern' => ['pattern' => "/\e/", 'arguments' => ['compare', "/\e/", '/b/'], 'code' => 0, 'shown' => '/\x1B/'];
        yield 'compare, the second pattern' => ['pattern' => "/\e/", 'arguments' => ['compare', '/b/', "/\e/"], 'code' => 0, 'shown' => '/\x1B/'];
        // A backreference is no language an automaton draws.
        yield 'graph, a construct no automaton draws' => ['pattern' => "/(\e)\\1/", 'arguments' => ['graph', "/(\e)\\1/"], 'code' => 1, 'shown' => null];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} the exit code, stdout and stderr
     */
    private function runRegex(array $arguments): array
    {
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);

        $application = ApplicationFactory::create(new Output(false, false, '#', '-', $errors));

        $level = ob_get_level();
        ob_start();

        try {
            $exitCode = $application->run(['regex', '--no-ansi', ...$arguments]);
            $written = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        rewind($errors);
        $stderr = (string) stream_get_contents($errors);
        fclose($errors);

        return [$exitCode, $written, $stderr];
    }
}
