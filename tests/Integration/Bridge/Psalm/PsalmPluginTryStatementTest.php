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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\IssueData;

/**
 * A preg_* call written inside a try: a throw leaves the try with what
 * $matches held where it was thrown, the shape the call asserts where it
 * returned 1 as well as the [] it asserts where it returned 0. Psalm 7.38
 * and earlier give a catch and a finally what the variable held before the
 * try and at its end, never at the throw: there, and past a catch that
 * lets the run go on, $matches holds every type the calls of the try left
 * it with, on every release. Inside the try, and past it where no throw
 * left it, the call keeps its shape.
 *
 * Each fixture function returns what it read: the engine runs it, and Psalm
 * traces the type of $matches where it reads it.
 */
final class PsalmPluginTryStatementTest extends TestCase
{
    private const FILE = 'TryStatements/try_statements.php';

    private const FIXTURE_NAMESPACE = 'PHPRegex\\Tests\\Integration\\Bridge\\Psalm\\Fixtures\\TryStatements\\';

    /**
     * @param list<array{arguments: list<string>, returns: mixed}> $runs what the function returns on the engine
     */
    #[Test]
    #[DataProvider('provideCalls')]
    public function test_plugin_types_matches_where_a_throw_may_leave_a_try(string $function, string $expected, array $runs): void
    {
        self::load();
        $read = self::FIXTURE_NAMESPACE.$function;
        $this->assertTrue(\function_exists($read), \sprintf('%s declares no %s().', self::FILE, $function));
        foreach ($runs as ['arguments' => $arguments, 'returns' => $returns]) {
            $this->assertSame($returns, $read(...$arguments), \sprintf('%s(%s)', $function, json_encode($arguments)));
        }

        $issues = array_map(static fn (IssueData $issue): string => PsalmRun::canonicalTrace($issue->type.' '.$issue->message), self::issuesOf($function));

        // The trace alone: no EmptyArrayAccess, no access to a key the type rules out.
        $this->assertSame([PsalmRun::canonicalTrace('Trace $m: '.$expected)], $issues);
    }

    #[Test]
    public function test_plugin_types_every_function_of_the_fixture(): void
    {
        preg_match_all('~^function (\w+)\(~m', (string) file_get_contents(PsalmRun::FIXTURES.'/'.self::FILE), $declared);
        $rows = [];
        foreach (self::provideCalls() as $row) {
            $rows[] = $row['function'];
        }

        sort($rows);
        sort($declared[1]);

        // A function without a row would be traced and never read.
        $this->assertSame($declared[1], $rows);
    }

    /**
     * @return iterable<string, array{function: string, expected: string, runs: list<array{arguments: list<string>, returns: mixed}>}>
     */
    public static function provideCalls(): iterable
    {
        yield 'if (call) throw, read in the catch: the shape, [] where it returned 0' => [
            'function' => 'if_in_a_try_read_in_its_catch',
            'expected' => self::either("list{'x', 'x'}").'|null',
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => []],
            ],
        ];
        yield 'if (!call) throw, read in the catch: [], the shape where it returned 1' => [
            'function' => 'negated_in_a_try_read_in_its_catch',
            'expected' => self::either("list{'x', 'x'}").'|null',
            'runs' => [
                ['arguments' => ['y'], 'returns' => []],
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
            ],
        ];
        yield 'if (call) throw, a group read in the catch: no empty array' => [
            'function' => 'if_in_a_try_read_in_its_catch_under_isset',
            'expected' => self::either("list{'x', 'x'}").'|null',
            'runs' => [
                ['arguments' => ['x'], 'returns' => 'x'],
                ['arguments' => ['y'], 'returns' => 'not thrown'],
            ],
        ];
        yield 'call ? throw : …, read in the catch' => [
            'function' => 'ternary_in_a_try_read_in_its_catch',
            'expected' => self::either("list{'x', 'x'}").'|null',
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => []],
            ],
        ];
        yield 'if (call) throw, read in the finally' => [
            'function' => 'if_in_a_try_read_in_its_finally',
            'expected' => self::either("list{'x', 'x'}").'|null',
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => []],
            ],
        ];
        yield 'if (call) throw, read past an empty catch' => [
            'function' => 'if_in_a_try_read_past_an_empty_catch',
            'expected' => self::either("list{'x', 'x'}").'|null',
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => []],
            ],
        ];
        yield 'if (call) throw in a catch, read in the finally' => [
            'function' => 'in_a_catch_read_in_the_finally',
            'expected' => self::either("list{'x', 'x'}").'|null',
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => []],
            ],
        ];
        yield 'if (!preg_match_all()) throw, read in the catch: the lists, empty where it counted none' => [
            'function' => 'match_all_in_a_try_read_in_its_catch',
            'expected' => "list{list<'a'>, list<'a'>}|null",
            'runs' => [
                ['arguments' => ['y'], 'returns' => [[], []]],
                ['arguments' => ['a'], 'returns' => [['a'], ['a']]],
            ],
        ];
        yield 'inside the try: the shape' => [
            'function' => 'inside_the_try',
            'expected' => "list{'x', 'x'}",
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => null],
            ],
        ];
        yield 'in a catch of a try without a finally: the shape' => [
            'function' => 'in_a_catch_without_a_finally',
            'expected' => "list{'x', 'x'}",
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => null],
            ],
        ];
        yield 'past a try no throw left: the shape' => [
            'function' => 'past_a_try_that_threw_nothing',
            'expected' => "list{'x', 'x'}",
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => null],
            ],
        ];
        yield 'past a try and its finally, which no throw left: the shape' => [
            'function' => 'past_a_try_and_its_finally',
            'expected' => "list{'x', 'x'}",
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => null],
            ],
        ];
    }

    /**
     * [] or the shape: a throw may leave the try with either, the two as
     * the release combines them.
     */
    private static function either(string $shape): string
    {
        return PsalmRun::besideTheEmptyArray($shape);
    }

    /**
     * Declares the fixture's functions for the engine to run, once Psalm
     * read the file: Psalm takes a function declared before its run for a
     * core one unless the path it was declared from is spelled as Psalm's,
     * which it is not on Windows, and reports a DuplicateFunction.
     */
    private static function load(): void
    {
        PsalmRun::issues([self::FILE]);
        require_once PsalmRun::FIXTURES.'/'.self::FILE;
    }

    /**
     * The issues Psalm reported inside the function, in order.
     *
     * @return list<IssueData>
     */
    private static function issuesOf(string $function): array
    {
        $lines = file(PsalmRun::FIXTURES.'/'.self::FILE) ?: [];
        $from = array_key_first(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'function '.$function.'(')));
        self::assertNotNull($from, \sprintf('%s declares no %s().', self::FILE, $function));
        $to = array_key_first(array_filter($lines, static fn (string $line, int $index): bool => $index > $from && '}' === rtrim($line), \ARRAY_FILTER_USE_BOTH));
        self::assertNotNull($to, \sprintf('%s() never ends.', $function));

        return array_values(array_filter(
            PsalmRun::inFile(PsalmRun::issues([self::FILE]), self::FILE),
            static fn (IssueData $issue): bool => $issue->line_from > $from && $issue->line_from <= $to + 1,
        ));
    }
}
