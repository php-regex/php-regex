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

namespace PHPRegex\Tests\Integration\Bridge\Psalm;

use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\IssueData;

/**
 * Psalm with the plugin, on PHP 8.4, reads the fixtures of Fixtures/Types:
 * each "@psalm-check-type-exact" holds, on a line the run reached. Where
 * preg_match() returned 1, $matches is the pattern's shape; where it did not,
 * []; everywhere else, and for every call the plugin cannot read, Psalm's
 * stub decides.
 */
final class PsalmPluginTypesTest extends TestCase
{
    use PcreGates;

    private const DIRECTORY = 'Types';

    /**
     * Each == or != Psalm 7.44 reports, which the fixtures write on purpose,
     * to read the calls a loose comparison narrows.
     */
    private const LOOSE_COMPARISON = 'LooseEqualityComparison';

    /**
     * The issues that say what the fixtures are written to read, not what
     * the plugin found: the traces the checks ask for, and the loose
     * comparisons.
     */
    private const OF_THE_FIXTURES = ['Trace', self::LOOSE_COMPARISON];

    /**
     * What the calls a fixture checks $matches after return and write, by
     * fixture: matches_written_twice.php reads two calls writing the same
     * $m, which holds what the right one wrote where it ran, [] where it
     * returned 0, the left one's [] where it did not run, and a third one,
     * or preg_match_all(), which writes lists, three empty ones where it
     * counts none, and under PREG_SET_ORDER one array for each match, none
     * where it counts none; assigned_condition.php reads a call that wrote
     * [] where its result is false; loop.php a pattern the loop body replaces,
     * whose shape differs; list_parameter.php calls of patterns without a
     * name, which PHP writes as lists whatever the flags, and one of a named
     * group, which it does not; not_narrowed.php a call that returns 0, which is
     * not false, and leaves []; match_true.php the arms of a match (true),
     * the default one where the left call of an arm's && returned 0; scan.php
     * calls from another offset than 0, where "^" may no longer match, and a
     * scan, which resumes after an empty match: the rows a callback receives;
     * scans.php a zero-width first branch, which wins from the start of the
     * subject alone: preg_match() from an offset, positive or counted from
     * the end, and a scan, whose callback receives each match in turn (its
     * "matches" lists them), reach the later branches.
     */
    private const ENGINE_RUNS = [
        'matches_written_twice.php' => [
            ['function' => 'preg_match', 'pattern' => '/(x)/', 'subject' => 'x', 'returns' => 1, 'matches' => ['x', 'x']],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ['function' => 'preg_match', 'pattern' => '/(x)/', 'subject' => 'y', 'returns' => 0, 'matches' => []],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'c', 'returns' => 0, 'matches' => []],
            ['function' => 'preg_match', 'pattern' => '/(y)(z)/', 'subject' => 'yz', 'returns' => 1, 'matches' => ['yz', 'y', 'z']],
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => [['ab'], ['a'], ['b']]],
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'c', 'returns' => 0, 'matches' => [[], [], []]],
            ['function' => 'preg_match_all', 'pattern' => '/(x)/', 'subject' => 'y', 'returns' => 0, 'matches' => [[], []]],
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => \PREG_SET_ORDER, 'returns' => 1, 'matches' => [['ab', 'a', 'b']]],
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'c', 'flags' => \PREG_SET_ORDER, 'returns' => 0, 'matches' => []],
        ],
        'assigned_condition.php' => [
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'a', 'returns' => 1, 'matches' => ['a', 'a']],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'x', 'returns' => 0, 'matches' => []],
        ],
        'not_narrowed.php' => [
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'x', 'returns' => 0, 'matches' => []],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
        ],
        'match_true.php' => [
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'x', 'returns' => 0, 'matches' => []],
            ['function' => 'preg_match', 'pattern' => '/(x)/', 'subject' => 'y', 'returns' => 0, 'matches' => []],
            ['function' => 'preg_match', 'pattern' => '/(x)/', 'subject' => 'x', 'returns' => 1, 'matches' => ['x', 'x']],
        ],
        'list_parameter.php' => [
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'a', 'returns' => 1, 'matches' => ['a', 'a']],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => \PREG_UNMATCHED_AS_NULL, 'returns' => 1, 'matches' => ['a', 'a', null]],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => \PREG_OFFSET_CAPTURE, 'returns' => 1, 'matches' => [['a', 0], ['a', 0]]],
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'a ab', 'returns' => 2, 'matches' => [['a', 'ab'], ['a', 'a'], ['', 'b']]],
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'a ab', 'flags' => \PREG_SET_ORDER, 'returns' => 2, 'matches' => [['a', 'a'], ['ab', 'a', 'b']]],
            ['function' => 'preg_match', 'pattern' => '/(?<x>a)/', 'subject' => 'a', 'returns' => 1, 'matches' => ['a', 'x' => 'a', 1 => 'a']],
        ],
        'loop.php' => [
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ['function' => 'preg_match', 'pattern' => '/(x)(y)(z)/', 'subject' => 'xyz', 'returns' => 1, 'matches' => ['xyz', 'x', 'y', 'z']],
            ['function' => 'preg_match_all', 'pattern' => '/(x)(y)(z)/', 'subject' => 'xyz', 'returns' => 1, 'matches' => [['xyz'], ['x'], ['y'], ['z']]],
        ],
        'scan.php' => [
            ['function' => 'preg_match', 'pattern' => '/^|a/', 'subject' => 'xa', 'returns' => 1, 'matches' => ['']],
            ['function' => 'preg_match', 'pattern' => '/^|a/', 'subject' => 'xa', 'offset' => 1, 'returns' => 1, 'matches' => ['a']],
            ['function' => 'preg_match', 'pattern' => '/^|a/', 'subject' => 'xa', 'offset' => -1, 'returns' => 1, 'matches' => ['a']],
            ['function' => 'preg_match_all', 'pattern' => '/^|1?$/', 'subject' => '1', 'flags' => \PREG_SET_ORDER, 'returns' => 3, 'matches' => [[''], ['1'], ['']]],
        ],
        'scans.php' => [
            ['function' => 'preg_match', 'pattern' => '/^|b/', 'subject' => 'xb', 'returns' => 1, 'matches' => ['']],
            ['function' => 'preg_match', 'pattern' => '/^|b/', 'subject' => 'xb', 'offset' => 1, 'returns' => 1, 'matches' => ['b']],
            ['function' => 'preg_match', 'pattern' => '/^|b/', 'subject' => 'xb', 'offset' => -1, 'returns' => 1, 'matches' => ['b']],
            ['function' => 'preg_replace_callback', 'pattern' => '/^|b/', 'subject' => 'b', 'returns' => 2, 'matches' => [[''], ['b']]],
            ['function' => 'preg_match_all', 'pattern' => '/^|(b)/', 'subject' => 'b', 'returns' => 2, 'matches' => [['', 'b'], ['', 'b']]],
        ],
    ];

    /**
     * @param list<array{function: 'preg_match'|'preg_match_all'|'preg_replace_callback', pattern: string, subject: string, flags?: 0|2|256|512, offset?: int, returns: int, matches: array<array-key, string|list<string|int>|null>}> $runs what the engine returns and writes for the calls the check rests on, preg_match_all() in the order of its flags, and the arrays the callback of preg_replace_callback() receives, in turn
     */
    #[Test]
    #[DataProvider('provideTypeChecks')]
    public function test_plugin_types_matches_as_the_fixture_checks(string $file, int $from, int $to, string $variable, string $expected, array $runs): void
    {
        // The engine first: the type the fixture expects holds what it writes.
        foreach ($runs as $run) {
            ['function' => $function, 'pattern' => $pattern, 'subject' => $subject, 'returns' => $returns, 'matches' => $matches] = $run;
            // PREG_SET_ORDER is for preg_match_all() alone, the order of its matches.
            $flags = $run['flags'] ?? 0;
            $offset = $run['offset'] ?? 0;
            $actual = [];
            $this->assertSame($returns, match ($function) {
                'preg_match' => preg_match($pattern, $subject, $actual, \PREG_SET_ORDER === $flags ? 0 : $flags, $offset),
                'preg_match_all' => preg_match_all($pattern, $subject, $actual, 0 === $flags ? \PREG_PATTERN_ORDER : $flags, $offset),
                // The count of the callback's calls; $actual lists what each call received.
                'preg_replace_callback' => \is_string(preg_replace_callback($pattern, static function (array $match) use (&$actual): string {
                    $actual[] = $match;

                    return '';
                }, $subject, -1, $count, $flags)) ? $count : -1,
            }, \sprintf('%s(%s) on %s', $function, $pattern, json_encode($subject)));
            // The keys and their order too: a list where PHP writes one.
            $this->assertSame($matches, $actual, \sprintf('%s(%s) on %s', $function, $pattern, json_encode($subject)));
            $this->assertSame(array_is_list($matches), array_is_list($actual), \sprintf('%s(%s) on %s', $function, $pattern, json_encode($subject)));
        }

        // The patterns the check reads, from the function it stands in.
        $lines = file(PsalmRun::FIXTURES.'/'.$file) ?: [];
        $this->requiresPhpReadingCode(implode('', \array_slice($lines, max(0, $from - 6), $to - $from + 7)));

        $issues = array_values(array_filter(
            PsalmRun::inFile(self::issues(), $file),
            static fn (IssueData $issue): bool => $issue->line_from >= $from && $issue->line_from <= $to + 1,
        ));
        $traces = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' === $issue->type && str_starts_with($issue->message, $variable.': ')));
        $failures = array_values(array_filter($issues, static fn (IssueData $issue): bool => !\in_array($issue->type, self::OF_THE_FIXTURES, true)));

        $this->assertNotSame([], $traces, \sprintf('%s:%d: Psalm never reached the check of %s.', $file, $from, $variable));
        $this->assertSame([], array_map(PsalmRun::describe(...), $failures), \sprintf('%s:%d expects %s = %s; Psalm traced %s.', $file, $from, $variable, $expected, $traces[0]->message));
    }

    #[Test]
    public function test_plugin_types_fixtures_raise_no_other_issue(): void
    {
        foreach (PsalmRun::filesIn(self::DIRECTORY) as $file) {
            $this->requiresPhpReadingCode((string) file_get_contents(PsalmRun::FIXTURES.'/'.$file));
        }

        $others = array_values(array_filter(self::issues(), static fn (IssueData $issue): bool => !\in_array($issue->type, [...self::OF_THE_FIXTURES, 'CheckType'], true)));

        $this->assertSame([], array_map(static fn (IssueData $issue): string => basename($issue->file_path).' '.PsalmRun::describe($issue), $others));
    }

    #[Test]
    public function test_plugin_types_engine_runs_belong_to_a_fixture(): void
    {
        $files = array_map(basename(...), PsalmRun::filesIn(self::DIRECTORY));

        // A run kept for a fixture that is gone would never run.
        $this->assertSame([], array_values(array_diff(array_keys(self::ENGINE_RUNS), $files)));
    }

    /**
     * The types the Psalm release decides, each traced on the last line of
     * its docblock: after an if without an else, the shape where the call
     * returned 1 and [] where it did not, which 7.22 and earlier merge into
     * one shape of optional keys, 7.23 to 7.29 drop the second of, and 7.30
     * and later keep apart; under PREG_OFFSET_CAPTURE, the offset pairs of
     * Psalm's stub where the plugin reads no constant flags, the offset -1
     * kept apart from 7.29 on; and where a call on a subject cast to a
     * string returned 0, [] up to 7.10, which read the plugin's condition,
     * and Psalm's type from 7.11 on, whose own reading of the pattern
     * speaks of the value cast, which no argument holds; and where the
     * plugin types nothing, a call compared with 1 or loosely with a
     * boolean, the type of the stub up to 7.38 and from 7.39 on the groups
     * of the pattern as Psalm reads them itself, a silenced call from 7.58
     * on. Of two compared calls
     * writing the same $m, such a Psalm keeps the right one's groups past
     * the condition, where the left one may have left []: the plugin types
     * neither. Beside one compared call it reads itself, the plugin's call
     * that writes $m again says nothing of it, be it preg_match_all(), and
     * so beside a call loosely compared with 1 or with a boolean, which
     * such a Psalm reads as well. In the else of a &&, Psalm 7.6 and
     * earlier keep what the left operand left, and 7.7 and later what the
     * right one wrote as well.
     *
     * @param list<array{function?: 'preg_match_all', pattern: string, subject: string, flags: int-mask<256, 512>, offset: int, returns: int, matches: list<string|list<string|int|null>|null>}> $runs what the engine returns and writes for the call, preg_match() unless it names preg_match_all()
     */
    #[Test]
    #[DataProvider('provideTypesTheReleaseDecides')]
    public function test_plugin_types_matches_as_the_installed_release_reads_them(string $file, int $line, string $expected, array $runs): void
    {
        foreach ($runs as $run) {
            ['pattern' => $pattern, 'subject' => $subject, 'flags' => $flags, 'offset' => $offset, 'returns' => $returns, 'matches' => $matches] = $run;
            $this->assertSame($returns, isset($run['function']) ? preg_match_all($pattern, $subject, $actual, $flags, $offset) : preg_match($pattern, $subject, $actual, $flags, $offset), \sprintf('%s on %s', $pattern, json_encode($subject)));
            $this->assertSame($matches, $actual, \sprintf('%s on %s', $pattern, json_encode($subject)));
        }

        $lines = file(PsalmRun::FIXTURES.'/'.$file) ?: [];
        $this->assertSame('*/', trim($lines[$line - 1] ?? ''), \sprintf('%s:%d ends no docblock.', $file, $line));
        $this->assertStringContainsString('@psalm-trace $m', $lines[$line - 2] ?? '');

        // "Type line:column message", the issues Psalm raised on that line.
        $issues = array_values(array_filter(
            array_map(PsalmRun::describe(...), PsalmRun::inFile(self::issues(), $file)),
            static fn (string $issue): bool => str_starts_with(explode(' ', $issue, 3)[1] ?? '', $line.':'),
        ));

        $this->assertSame([PsalmRun::canonicalTrace(\sprintf('Trace %d:0 $m: %s', $line, $expected))], array_map(PsalmRun::canonicalTrace(...), $issues));
    }

    /**
     * Two calls writing the same $m in a && or a || that is no condition,
     * returned, assigned or passed on, and in the condition of a ternary:
     * Psalm reads the right operand where the left one let it run, as soon
     * as it analysed the left one. A call that is to say nothing of $m has
     * said nothing by then, and Psalm reports no type that cannot hold: the
     * left call leaves [] or its groups, the right one its own.
     *
     * @param list<array{function?: 'preg_match_all', pattern: string, subject: string, returns: int, matches: list<string|list<string>>}> $runs what the engine returns and writes for the two calls, preg_match() unless it names preg_match_all()
     */
    #[Test]
    #[DataProvider('provideConditionsWritingMatchesTwice')]
    public function test_plugin_types_raise_no_issue_where_matches_is_written_twice(string $function, array $runs): void
    {
        foreach ($runs as $run) {
            ['pattern' => $pattern, 'subject' => $subject, 'returns' => $returns, 'matches' => $matches] = $run;
            $this->assertSame($returns, isset($run['function']) ? preg_match_all($pattern, $subject, $actual) : preg_match($pattern, $subject, $actual), \sprintf('%s on %s', $pattern, json_encode($subject)));
            $this->assertSame($matches, $actual, \sprintf('%s on %s', $pattern, json_encode($subject)));
        }

        $file = 'Types/matches_written_twice.php';
        $lines = file(PsalmRun::FIXTURES.'/'.$file) ?: [];
        $from = array_key_first(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'function '.$function.'(')));
        $this->assertNotNull($from, \sprintf('%s declares no %s().', $file, $function));
        $to = array_key_first(array_filter($lines, static fn (string $line, int $index): bool => $index > $from && '}' === rtrim($line), \ARRAY_FILTER_USE_BOTH));
        $this->assertNotNull($to, \sprintf('%s() never ends.', $function));

        $issues = array_values(array_filter(
            PsalmRun::inFile(self::issues(), $file),
            static fn (IssueData $issue): bool => $issue->line_from > $from && $issue->line_from <= $to + 1 && self::LOOSE_COMPARISON !== $issue->type,
        ));

        $this->assertSame([], array_map(PsalmRun::describe(...), $issues));
    }

    /**
     * A function written in an operand has its own variables: what it
     * writes to its $m, the $m of the condition keeps, and a call inside it
     * is no call of the condition, which a closure writes only through a
     * variable it takes by reference. extract() and an assignment to a
     * variable variable may write any variable, the $m of the condition
     * too. Each fixture function returns its $m: the engine runs it, and
     * Psalm traces the statement that reads it.
     *
     * @param list<array{arguments: list<string>, returns: array<array-key, mixed>}> $runs   what the function returns on the engine
     * @param string                                                                 $traced the statement that reads the variable
     */
    #[Test]
    #[DataProvider('provideOperandsThatAreOrCallAFunction')]
    public function test_plugin_types_matches_as_a_function_of_an_operand_leaves_it(string $function, string $expected, array $runs, string $traced = 'return $m;'): void
    {
        $file = 'Types/matches_written_twice.php';
        // Psalm reads the fixture before the engine declares its functions:
        // one declared first is taken for a core function, where the path
        // it was declared from is not spelled as Psalm's, as on Windows.
        self::issues();
        require_once PsalmRun::FIXTURES.'/'.$file;
        $condition = 'PHPRegex\\Tests\\Integration\\Bridge\\Psalm\\Fixtures\\Types\\'.$function;
        $this->assertTrue(\function_exists($condition), \sprintf('%s declares no %s().', $file, $function));
        foreach ($runs as ['arguments' => $arguments, 'returns' => $returns]) {
            $this->assertSame($returns, $condition(...$arguments), \sprintf('%s(%s)', $function, json_encode($arguments)));
        }

        $lines = file(PsalmRun::FIXTURES.'/'.$file) ?: [];
        $from = array_key_first(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'function '.$function.'(')));
        $this->assertNotNull($from, \sprintf('%s declares no %s().', $file, $function));
        $at = array_key_first(array_filter($lines, static fn (string $line, int $index): bool => $index > $from && $traced === trim($line), \ARRAY_FILTER_USE_BOTH));
        $this->assertNotNull($at, \sprintf('%s() holds no "%s".', $function, $traced));

        $traces = array_values(array_filter(
            PsalmRun::inFile(self::issues(), $file),
            static fn (IssueData $issue): bool => $issue->line_from === $at + 1 && 'Trace' === $issue->type,
        ));

        // Psalm reads a closure passed to a function more than once, and traces it each time.
        $this->assertSame([PsalmRun::canonicalTrace($expected)], array_values(array_unique(array_map(static fn (IssueData $issue): string => PsalmRun::canonicalTrace($issue->message), $traces))));
    }

    /**
     * A callback of preg_replace_callback() the plugin does not type has
     * Psalm's own type. It runs on a match alone, so that its array always
     * holds the whole match, which Psalm says from 7.59.1 on of a call
     * without flags.
     *
     * @param string|list<string> $pattern  what the function passes, for one call of it
     * @param list<list<string>>  $received what the engine passes to the callback
     * @param int                 $traces   the callbacks of the function
     */
    #[Test]
    #[DataProvider('provideCallbacksLeftToPsalm')]
    public function test_plugin_types_a_callback_left_to_psalm_as_the_installed_release_does(string $function, string|array $pattern, array $received, int $traces): void
    {
        $calls = [];
        preg_replace_callback($pattern, static function (array $matches) use (&$calls): string {
            $calls[] = $matches;

            return '';
        }, 'ab');
        $this->assertSame($received, $calls);

        $file = 'Types/returns.php';
        $lines = file(PsalmRun::FIXTURES.'/'.$file) ?: [];
        $from = array_key_first(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'function '.$function.'(')));
        $this->assertNotNull($from, \sprintf('%s declares no %s().', $file, $function));
        $to = array_key_first(array_filter($lines, static fn (string $line, int $index): bool => $index > $from && '}' === rtrim($line), \ARRAY_FILTER_USE_BOTH));
        $this->assertNotNull($to, \sprintf('%s() does not end.', $function));

        $issues = array_values(array_filter(
            PsalmRun::inFile(self::issues(), $file),
            static fn (IssueData $issue): bool => $issue->line_from > $from && $issue->line_from <= $to,
        ));

        $type = PsalmRun::givesTheCallbackTheWholeMatch() ? 'array{0: string, ...<array-key, string>}' : 'array<array-key, string>';
        $this->assertSame(
            array_fill(0, $traces, PsalmRun::canonicalTrace('$m: '.$type)),
            array_map(static fn (IssueData $issue): string => PsalmRun::canonicalTrace($issue->message), $issues),
        );
    }

    /**
     * @return iterable<string, array{function: string, pattern: string|list<string>, received: list<list<string>>, traces: int}>
     */
    public static function provideCallbacksLeftToPsalm(): iterable
    {
        yield 'a pattern built with a call' => ['function' => 'replace_callback_around_another_call', 'pattern' => '/(a)'.strtolower('B').'/', 'received' => [['ab', 'a']], 'traces' => 2];
        yield 'a pattern that is not constant' => ['function' => 'replace_callback_pattern_not_constant', 'pattern' => '/a|b/', 'received' => [['a'], ['b']], 'traces' => 1];
        yield 'an array of patterns' => ['function' => 'replace_callback_array_of_patterns', 'pattern' => ['/(a)/', '/(b)/'], 'received' => [['a', 'a'], ['b', 'b']], 'traces' => 1];
    }

    /**
     * @return iterable<string, array{file: string, from: int, to: int, variable: string, expected: string, runs: list<array{function: 'preg_match'|'preg_match_all'|'preg_replace_callback', pattern: string, subject: string, flags?: 0|2|256|512, offset?: int, returns: int, matches: array<array-key, string|list<string|int>|null>}>}>
     */
    public static function provideTypeChecks(): iterable
    {
        foreach (PsalmRun::typeChecks(PsalmRun::filesIn(self::DIRECTORY)) as $name => $check) {
            yield $name => $check + ['runs' => self::ENGINE_RUNS[basename($check['file'])] ?? []];
        }
    }

    /**
     * @return iterable<string, array{file: string, line: int, expected: string, runs: list<array{function?: 'preg_match_all', pattern: string, subject: string, flags: int-mask<256, 512>, offset: int, returns: int, matches: list<string|list<string|int|null>|null>}>}>
     */
    public static function provideTypesTheReleaseDecides(): iterable
    {
        yield 'narrowing.php bare_call(), after the if' => [
            'file' => 'Types/narrowing.php',
            'line' => 35,
            'expected' => self::afterTheIf("list{0: 'a'|'ab', 1: 'a', 2?: 'b'}", "list{0?: 'a'|'ab', 1?: 'a', 2?: 'b'}"),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'flags.php flags_and_offset(), after the if' => [
            'file' => 'Types/flags.php',
            'line' => 72,
            'expected' => self::afterTheIf("list{'a'|'ab', 'a', 'b'|null}", "list{0?: 'a'|'ab', 1?: 'a', 2?: 'b'|null}"),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'xa', 'flags' => \PREG_UNMATCHED_AS_NULL, 'offset' => 1, 'returns' => 1, 'matches' => ['a', 'a', null]],
                ['pattern' => '/(a)(b)?/', 'subject' => 'xx', 'flags' => \PREG_UNMATCHED_AS_NULL, 'offset' => 1, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'subject.php subject_kept_where_matches_is_typed(), after the if' => [
            'file' => 'Types/subject.php',
            'line' => 190,
            'expected' => self::afterTheIf('list{non-falsy-string, non-falsy-string}', 'list{0?: non-falsy-string, 1?: non-falsy-string}'),
            'runs' => [
                ['pattern' => '/(a+)/', 'subject' => 'baab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['aa', 'aa']],
                ['pattern' => '/(a+)/', 'subject' => 'zzz', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'not_narrowed.php silenced_call()' => [
            'file' => 'Types/not_narrowed.php',
            'line' => 118,
            'expected' => PsalmRun::readsTheGroupsOfASilencedCall() ? 'list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}' : 'array<array-key, string>',
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ],
        ];
        yield 'not_narrowed.php flags_not_constant()' => [
            'file' => 'Types/not_narrowed.php',
            'line' => 176,
            'expected' => self::offsetPairs("array<array-key, list{''|null, -1}|list{string, int<0, max>}|null|string>", 'array<array-key, list{null|string, int<-1, max>}|null|string>'),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => \PREG_OFFSET_CAPTURE, 'offset' => 0, 'returns' => 1, 'matches' => [['ab', 0], ['a', 0], ['b', 1]]],
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, 'offset' => 0, 'returns' => 1, 'matches' => [['a', 0], ['a', 0], [null, -1]]],
            ],
        ];
        yield 'not_narrowed.php unpacked_arguments()' => [
            'file' => 'Types/not_narrowed.php',
            'line' => 189,
            'expected' => self::offsetPairs("array<array-key, list{'', -1}|list{string, int<0, max>}|string>", 'array<array-key, list{string, int<-1, max>}|string>'),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => \PREG_OFFSET_CAPTURE, 'offset' => 0, 'returns' => 1, 'matches' => [['a', 0], ['a', 0]]],
            ],
        ];
        yield 'subject.php subject_read_from_the_matches_variable()' => [
            'file' => 'Types/subject.php',
            'line' => 205,
            'expected' => self::offsetPairs("array<array-key, list{''|null, -1}|list{string, int<0, max>}|null|string>", 'array<array-key, list{null|string, int<-1, max>}|null|string>'),
            'runs' => [
                ['pattern' => '/(\d)/', 'subject' => '7', 'flags' => \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, 'offset' => 0, 'returns' => 1, 'matches' => [['7', 0], ['7', 0]]],
            ],
        ];
        yield 'anchored_pattern.php anchored_pattern_on_a_subject_cast_to_a_string(), where the call returned 0' => [
            'file' => 'Types/anchored_pattern.php',
            'line' => 68,
            'expected' => PsalmRun::readsPregMatchAssertionsAsItsOwn() ? 'array<never, never>' : 'array<array-key, string>',
            'runs' => [
                ['pattern' => '/^(\d+)$/D', 'subject' => (string) 12, 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['12', '12']],
                ['pattern' => '/^(\d+)$/D', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'matches_written_twice.php written_twice_with_the_left_call_silenced()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 807,
            'expected' => PsalmRun::readsTheGroupsOfASilencedCall() ? "list{0: 'a'|'ab', 1: 'a', 2?: 'b'}" : 'array<array-key, string>',
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'q', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ],
        ];
        yield 'matches_written_twice.php written_twice_with_both_calls_silenced()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 818,
            'expected' => PsalmRun::readsTheGroupsOfASilencedCall() ? 'list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}' : 'array<array-key, string>',
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'q', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ],
        ];
        yield 'matches_written_twice.php written_twice_in_an_or_after_a_silenced_left_call()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 928,
            'expected' => PsalmRun::readsTheGroupsOfASilencedCall() ? "list{0: non-empty-string, 1: non-empty-string, 2?: 'b'}" : 'array<array-key, string>',
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ],
        ];
        yield 'matches_written_twice.php written_twice_after_a_left_call_compared_with_one()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 85,
            'expected' => PsalmRun::readsTheGroupsOfAPatternItself() ? 'array<array-key, string>' : "list{0: 'a'|'ab', 1: 'a', 2?: 'b'}",
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
            ],
        ];
        yield 'matches_written_twice.php written_twice_with_both_calls_compared_with_one()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 99,
            'expected' => self::leftToPsalm('list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}'),
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
                // Where the left call returns 0, the right one never runs: $m is [].
                ['pattern' => '/(x)/', 'subject' => 'y', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'matches_written_twice.php written_twice_with_flags_after_a_left_call_compared_with_one()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 147,
            'expected' => self::offsetPairs("array<array-key, list{'', -1}|list{string, int<0, max>}|string>", 'array<array-key, list{string, int<-1, max>}|string>'),
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'y', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => \PREG_OFFSET_CAPTURE, 'offset' => 0, 'returns' => 1, 'matches' => [['ab', 0], ['a', 0], ['b', 1]]],
            ],
        ];
        yield 'matches_written_twice.php written_twice_after_a_left_call_loosely_equal_to_one()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 447,
            'expected' => PsalmRun::readsTheGroupsOfAPatternItself() ? 'array<array-key, string>' : "list{0: 'a'|'ab', 1: 'a', 2?: 'b'}",
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
            ],
        ];
        yield 'matches_written_twice.php written_twice_after_a_left_call_loosely_not_equal_to_false()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 456,
            'expected' => PsalmRun::readsTheGroupsOfAPatternItself() ? 'array<array-key, string>' : "list{0: 'a'|'ab', 1: 'a', 2?: 'b'}",
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
            ],
        ];
        yield 'matches_written_twice.php written_again_by_all_matches_after_a_left_call_compared_with_one()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 468,
            'expected' => PsalmRun::readsTheGroupsOfAPatternItself() ? "list{list<'a'|'ab'>, list<'a'>, list<''|'b'>}" : "list{non-empty-list<'a'|'ab'>, non-empty-list<'a'>, non-empty-list<''|'b'>}",
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => [['ab'], ['a'], ['b']]],
                ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'aab', 'flags' => 0, 'offset' => 0, 'returns' => 2, 'matches' => [['a', 'ab'], ['a', 'a'], ['', 'b']]],
            ],
        ];
        yield 'matches_written_twice.php written_again_by_all_matches_in_the_else_of_an_and()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 280,
            'expected' => PsalmRun::keepsInTheElseWhatTheRightOperandWrote() ? "array<array-key, list<''|'a'|'ab'|'b'>|string>" : 'array<array-key, string>',
            'runs' => [
                ['pattern' => '/(x)/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['x', 'x']],
                // Where the left call returns 0 and the right one counts none, the else holds three empty lists.
                ['pattern' => '/(x)/', 'subject' => 'y', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
                ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'c', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => [[], [], []]],
            ],
        ];
    }

    /**
     * @return iterable<string, array{function: string, runs: list<array{function?: 'preg_match_all', pattern: string, subject: string, returns: int, matches: list<string|list<string>>}>}>
     */
    public static function provideConditionsWritingMatchesTwice(): iterable
    {
        $left = ['pattern' => '/(x)/', 'subject' => 'x', 'returns' => 1, 'matches' => ['x', 'x']];
        $leftWithout = ['pattern' => '/(x)/', 'subject' => '', 'returns' => 0, 'matches' => []];
        $right = ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'returns' => 1, 'matches' => ['a', 'a']];
        $rightWithout = ['pattern' => '/(a)(b)?/', 'subject' => '', 'returns' => 0, 'matches' => []];

        yield 'a returned ||' => ['function' => 'written_twice_in_a_returned_or', 'runs' => [$left, $right, $leftWithout, $rightWithout]];
        yield 'a returned ||, the left call compared with 1' => ['function' => 'written_twice_in_a_returned_or_with_the_left_call_compared_with_one', 'runs' => [$left, $right, $leftWithout, $rightWithout]];
        yield 'an assigned ||, the right call compared with 1' => ['function' => 'written_twice_in_an_assigned_or_with_the_right_call_compared_with_one', 'runs' => [$left, $right, $leftWithout, $rightWithout]];
        yield 'a || passed on, the left call compared with 1' => ['function' => 'written_twice_in_an_or_passed_on', 'runs' => [$left, $right, $leftWithout, $rightWithout]];
        yield 'the condition of a ternary, an inner chain' => ['function' => 'written_twice_with_an_inner_chain_in_the_condition_of_a_ternary', 'runs' => [$left, $right, $leftWithout, $rightWithout]];
        yield 'the condition of a ternary, preg_match_all()' => ['function' => 'written_again_by_all_matches_in_the_condition_of_a_ternary', 'runs' => [
            $left,
            $leftWithout,
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => [['ab'], ['a'], ['b']]],
            ['function' => 'preg_match_all', 'pattern' => '/(a)(b)?/', 'subject' => 'c', 'returns' => 0, 'matches' => [[], [], []]],
        ]];
    }

    /**
     * @return iterable<string, array{function: string, expected: string, runs: list<array{arguments: list<string>, returns: array<array-key, mixed>}>, traced?: string}>
     */
    public static function provideOperandsThatAreOrCallAFunction(): iterable
    {
        yield 'an arrow function of the right operand writes its own $m: the left call keeps its shape' => [
            'function' => 'written_by_an_arrow_function_of_the_right_operand',
            'expected' => "\$m: list{'x', 'x'}",
            'runs' => [['arguments' => ['x', 'a'], 'returns' => ['x', 'x']]],
        ];
        yield 'a closure of the right operand writes its own $m: the left call keeps its shape' => [
            'function' => 'written_by_a_closure_of_the_right_operand',
            'expected' => "\$m: list{'x', 'x'}",
            'runs' => [['arguments' => ['x', 'a'], 'returns' => ['x', 'x']]],
        ];
        yield 'a closure of the right operand assigns its own $m: the left call keeps its shape' => [
            'function' => 'assigned_by_a_closure_of_the_right_operand',
            'expected' => "\$m: list{'x', 'x'}",
            'runs' => [['arguments' => ['x', 'a'], 'returns' => ['x', 'x']]],
        ];
        yield 'an arrow function of the right operand of a ||: [] in the else, where the left call returned 0' => [
            'function' => 'written_by_an_arrow_function_of_the_right_operand_of_an_or',
            'expected' => '$m: array<never, never>',
            'runs' => [
                ['arguments' => ['y', 'c'], 'returns' => []],
                ['arguments' => ['y', 'a'], 'returns' => ['either']],
            ],
        ];
        yield 'a call inside a closure of the left operand is no call of the condition: it keeps its shape' => [
            'function' => 'read_by_a_closure_of_the_left_operand',
            'expected' => "\$found: list{'x', 'x'}",
            'runs' => [
                ['arguments' => ['x', 'a'], 'returns' => ['x', 'x']],
                ['arguments' => ['y', 'a'], 'returns' => ['neither']],
            ],
            'traced' => '$m = $found;',
        ];
        yield 'a closure of the right operand takes $m by reference: the left call says nothing of it' => [
            'function' => 'written_by_a_closure_that_takes_it_by_reference',
            'expected' => '$m: array<array-key, string>',
            'runs' => [['arguments' => ['x', 'q'], 'returns' => ['q']]],
        ];
        yield 'extract() in the right operand: the left call says nothing of $m, which Psalm types from what extract() writes' => [
            'function' => 'written_by_extract_in_the_right_operand',
            'expected' => '$m: list{string}',
            'runs' => [['arguments' => ['x', 'q'], 'returns' => ['q']]],
        ];
        yield 'extract() in the right operand of a ||: the left call says nothing of $m in the else' => [
            'function' => 'written_by_extract_in_the_right_operand_of_an_or',
            // Psalm 7.3 and earlier keep in the else what the left operand left, the type of their stub.
            'expected' => PsalmRun::keepsInTheElseOfAnOrWhatTheRightOperandWrote() ? '$m: list{string}' : '$m: array<array-key, string>',
            'runs' => [
                ['arguments' => ['y', 'q'], 'returns' => ['q']],
                ['arguments' => ['x', 'q'], 'returns' => ['either']],
            ],
        ];
        yield 'a variable variable assigned in the right operand: the left call says nothing of $m' => [
            'function' => 'written_through_a_variable_variable_in_the_right_operand',
            'expected' => '$m: array<array-key, string>',
            'runs' => [['arguments' => ['x', 'q'], 'returns' => ['q']]],
        ];
    }

    /**
     * Where the plugin types nothing, the type of Psalm's stub, or the
     * groups of the pattern as Psalm 7.39 and later read them themselves.
     */
    private static function leftToPsalm(string $groups): string
    {
        return PsalmRun::readsTheGroupsOfAPatternItself() ? $groups : 'array<array-key, string>';
    }

    /**
     * After an if without an else, the shape where the call returned 1 and
     * [] where it did not, as the release merges them.
     */
    private static function afterTheIf(string $shape, string $merged): string
    {
        if (PsalmRun::dropsTheFalseBranchAfterTheIf()) {
            return $shape;
        }

        return PsalmRun::readsTheConditionOfACallFromItsAssertions() ? PsalmRun::besideTheEmptyArray($shape) : $merged;
    }

    /**
     * The matches of Psalm's stub under PREG_OFFSET_CAPTURE, as the release
     * types the offset of a group that did not match.
     */
    private static function offsetPairs(string $apart, string $joined): string
    {
        return PsalmRun::splitsTheOffsetOfAGroupThatDidNotMatch() ? $apart : $joined;
    }

    /**
     * @return list<IssueData>
     */
    private static function issues(): array
    {
        return PsalmRun::issues(PsalmRun::filesIn(self::DIRECTORY));
    }
}
