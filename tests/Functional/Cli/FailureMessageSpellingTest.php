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
     * A command that fails on a pattern says so on a line of its own, in
     * its own words, then the message, spelled as the pattern is read: a
     * hidden character by its code point under "u", by its bytes otherwise.
     * Whatever the reader refused: a delimiter, a class, a name or a depth.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideFailureLines')]
    public function test_a_failure_is_reported_on_its_own_line_as_the_pattern_is_read(string $pattern, array $arguments, string $line, bool $onStderr): void
    {
        $this->assertFalse(EngineProbe::compiles($pattern), 'Oracle: PCRE2 refuses '.json_encode($pattern).'.');

        [$code, $stdout, $stderr] = $this->runRegex($arguments);

        $this->assertSame(1, $code, $stdout.$stderr);
        $this->assertStringContainsString("\n".$line."\n", "\n".($onStderr ? $stderr : $stdout));
    }

    /**
     * @return iterable<string, array{pattern: string, arguments: list<string>, line: string, onStderr: bool}>
     */
    public static function provideFailureLines(): iterable
    {
        $patterns = [
            'a pattern left open' => ["/a\e[2Jb", 'No closing delimiter "/" found. You opened with "/"; expected closing "/". Tip: escape "/" inside the pattern (\/) or use a different delimiter, e.g. #a\x1B[2Jb#.', []],
            'a class left open' => ["/[a\e/", 'Unclosed character class "]" at end of input.', []],
            'a hidden character in a name, read by bytes' => ["/(?<n\u{200B}>a)/", 'Invalid group name "n\xE2\x80\x8B": the name ends at position 4, and nothing closes it there.', []],
            'a hidden character in a name, read by code points' => ["/(?<n\u{200B}>a)/u", 'Invalid group name "n\x{200B}": the name ends at position 4, and nothing closes it there.', []],
            // A command that validates the pattern first reads the depth
            // PCRE2 allows first.
            'groups nested past the limit' => ['/'.str_repeat('(?:', 600).'a'.str_repeat(')', 600).'/', 'Nesting limit of 512 exceeded.', ['explain' => 'Parentheses are nested too deeply: PCRE allows at most 250 levels.', 'transpile' => 'Parentheses are nested too deeply: PCRE allows at most 250 levels.', 'compare' => 'Parentheses are nested too deeply: PCRE allows at most 250 levels.']],
        ];
        $lines = [
            'analyze' => ['  FAIL Analyze failed: %s', false],
            'diagram' => ['  FAIL Diagram failed: %s', false],
            'explain' => ['      FAIL Invalid pattern: %s', false],
            'format' => ['Error: %s', true],
            'graph' => ['Error: %s', true],
            'highlight' => ['Error: %s', true],
            'parse' => ['  FAIL Parse failed: %s', false],
            'transpile' => ['      FAIL Invalid pattern: %s', false],
        ];
        foreach ($patterns as $name => [$pattern, $message, $own]) {
            foreach ($lines as $command => [$line, $onStderr]) {
                yield $command.', '.$name => ['pattern' => $pattern, 'arguments' => [$command, $pattern], 'line' => \sprintf($line, $own[$command] ?? $message), 'onStderr' => $onStderr];
            }
            yield 'compare, '.$name.' first' => ['pattern' => $pattern, 'arguments' => ['compare', $pattern, '/b/'], 'line' => '      FAIL Invalid pattern 1: '.($own['compare'] ?? $message), 'onStderr' => false];
            yield 'compare, '.$name.' second' => ['pattern' => $pattern, 'arguments' => ['compare', '/b/', $pattern], 'line' => '      FAIL Invalid pattern 2: '.($own['compare'] ?? $message), 'onStderr' => false];
        }

        // The message names the pattern it is about, and is spelled as that
        // one is read, whatever the other one is.
        yield 'compare, a hidden character in a name, beside a pattern read by code points' => ['pattern' => "/(?<n\u{200B}>a)/", 'arguments' => ['compare', "/(?<n\u{200B}>a)/", '/b/u'], 'line' => '      FAIL Invalid pattern 1: Invalid group name "n\xE2\x80\x8B": the name ends at position 4, and nothing closes it there.', 'onStderr' => false];
        // Its caret snippet is spelled so too, the caret under the character.
        yield 'compare, the caret snippet of a hidden character' => ['pattern' => "/(?<n\u{200B}>a)/", 'arguments' => ['compare', "/(?<n\u{200B}>a)/", '/b/u'], 'line' => "      Line 1: (?<n\\xE2\\x80\\x8B>a)\n                  ^", 'onStderr' => false];
        // Where the pattern cannot be closed, the analysis is not run.
        yield 'debug, a pattern left open' => ['pattern' => "/a\e[2Jb", 'arguments' => ['debug', "/a\e[2Jb"], 'line' => '  FAIL Debug failed: '.$patterns['a pattern left open'][1], 'onStderr' => false];
        // Otherwise the heatmap says why the pattern was not analyzed.
        yield 'debug, a hidden character in a name, read by bytes' => ['pattern' => "/(?<n\u{200B}>a)/", 'arguments' => ['debug', "/(?<n\u{200B}>a)/"], 'line' => '  Error:      '.$patterns['a hidden character in a name, read by bytes'][1], 'onStderr' => false];
        yield 'debug, a hidden character in a name, read by code points' => ['pattern' => "/(?<n\u{200B}>a)/u", 'arguments' => ['debug', "/(?<n\u{200B}>a)/u"], 'line' => '  Error:      '.$patterns['a hidden character in a name, read by code points'][1], 'onStderr' => false];
    }

    /**
     * A valid pattern a command shows, or one the command cannot carry out,
     * is spelled too: the control never reaches the terminal raw.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideRunsOnAValidPattern')]
    public function test_a_control_of_a_valid_pattern_reaches_no_terminal_raw(string $pattern, array $arguments, int $code, ?string $shown, bool $onStderr): void
    {
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');

        [$exitCode, $stdout, $stderr] = $this->runRegex($arguments);

        $this->assertSame($code, $exitCode, $stdout.$stderr);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $stdout, bin2hex($stdout));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $stderr, bin2hex($stderr));
        if (null !== $shown) {
            $this->assertStringContainsString($shown, $onStderr ? $stderr : $stdout);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, arguments: list<string>, code: int, shown: string|null, onStderr: bool}>
     */
    public static function provideRunsOnAValidPattern(): iterable
    {
        $atomic = "/\e(?>a)/";
        yield 'transpile, the source' => ['pattern' => $atomic, 'arguments' => ['transpile', $atomic, '--dialect=js'], 'code' => 0, 'shown' => '/\x1B(?>a)/', 'onStderr' => false];
        // Python's re has no atomic group: the translation fails.
        yield 'transpile, a construct the dialect lacks' => ['pattern' => $atomic, 'arguments' => ['transpile', $atomic, '--dialect=python'], 'code' => 1, 'shown' => null, 'onStderr' => false];
        yield 'compare, the first pattern' => ['pattern' => "/\e/", 'arguments' => ['compare', "/\e/", '/b/'], 'code' => 0, 'shown' => '/\x1B/', 'onStderr' => false];
        yield 'compare, the second pattern' => ['pattern' => "/\e/", 'arguments' => ['compare', '/b/', "/\e/"], 'code' => 0, 'shown' => '/\x1B/', 'onStderr' => false];
        // A backreference is no language an automaton draws, nor compares.
        yield 'graph, a construct no automaton draws' => ['pattern' => "/(\e)\\1/", 'arguments' => ['graph', "/(\e)\\1/"], 'code' => 1, 'shown' => "Graph generation failed: Backreferences, subroutines, callouts and control verbs carry match state the automata solver cannot read as a pure language.\n", 'onStderr' => true];
        yield 'compare, a construct no automaton compares' => ['pattern' => "/(\e)\\1/", 'arguments' => ['compare', "/(\e)\\1/", '/b/'], 'code' => 1, 'shown' => "\n      FAIL Comparison not supported: Backreferences, subroutines, callouts and control verbs carry match state the automata solver cannot read as a pure language.\n", 'onStderr' => false];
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
