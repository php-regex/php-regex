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
 * A preg_* call written in a closure that takes $matches by reference: the
 * closure leaves the variable of its scope with what the call held where
 * the closure returned or threw. Psalm 7.34 and earlier give that scope
 * what the variable held where the body ends alone, which is never the []
 * the plugin asserts where the call returned 0 and the closure returned or
 * threw: there, the variable holds every type the calls of the closure
 * left it with, on every release. A closure that neither returns nor
 * throws keeps what its body ends with.
 *
 * Each fixture function returns what it read: the engine runs it, and Psalm
 * traces the type of $matches where it reads it.
 */
final class PsalmPluginClosureByReferenceTest extends TestCase
{
    private const FILE = 'ClosureByReference/closure_by_reference.php';

    private const FIXTURE_NAMESPACE = 'PHPRegex\\Tests\\Integration\\Bridge\\Psalm\\Fixtures\\ClosureByReference\\';

    /**
     * @param list<array{arguments: list<string>, returns: mixed}> $runs what the function returns on the engine
     */
    #[Test]
    #[DataProvider('provideCalls')]
    public function test_plugin_types_matches_a_closure_takes_by_reference(string $function, string $expected, array $runs): void
    {
        self::load();
        $read = self::FIXTURE_NAMESPACE.$function;
        $this->assertTrue(\function_exists($read), \sprintf('%s declares no %s().', self::FILE, $function));
        foreach ($runs as ['arguments' => $arguments, 'returns' => $returns]) {
            $this->assertSame($returns, $read(...$arguments), \sprintf('%s(%s)', $function, json_encode($arguments)));
        }

        $issues = array_map(static fn (IssueData $issue): string => PsalmRun::canonicalTrace($issue->type.' '.$issue->message), self::issuesOf($function));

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
        $either = PsalmRun::besideTheEmptyArray("list{'x', 'x'}").'|null';
        $matchedOrEmpty = [
            ['arguments' => ['x'], 'returns' => ['x', 'x']],
            ['arguments' => ['y'], 'returns' => []],
        ];

        yield 'a closure throws where the call matched, read in the catch' => [
            'function' => 'thrown_in_a_closure_read_in_the_catch',
            'expected' => $either,
            'runs' => $matchedOrEmpty,
        ];
        yield 'a closure written before the try throws, read in the catch' => [
            'function' => 'thrown_in_a_closure_written_before_the_try',
            'expected' => $either,
            'runs' => $matchedOrEmpty,
        ];
        yield 'a closure of a closure throws, read in the catch' => [
            'function' => 'thrown_in_a_closure_of_a_closure',
            'expected' => $either,
            'runs' => $matchedOrEmpty,
        ];
        yield 'a closure returns where the call matched, read past the call' => [
            'function' => 'returned_where_it_matched',
            'expected' => $either,
            'runs' => $matchedOrEmpty,
        ];
        yield 'a closure returns where none matched, read past the call' => [
            'function' => 'returned_where_none_matched',
            // Psalm reads the [] of the return and the null of the end itself.
            'expected' => PsalmRun::readsWhereAClosureReturnsOrThrows() ? 'array<never, never>|null' : $either,
            'runs' => [
                ['arguments' => ['x'], 'returns' => null],
                ['arguments' => ['y'], 'returns' => []],
            ],
        ];
        yield 'a closure that neither returns nor throws: what its body ends with' => [
            'function' => 'ended_without_a_return',
            'expected' => "list{'x', 'x'}|null",
            'runs' => [
                ['arguments' => ['x'], 'returns' => ['x', 'x']],
                ['arguments' => ['y'], 'returns' => null],
            ],
        ];
        yield 'a closure that takes it by value leaves it alone' => [
            'function' => 'taken_by_value',
            'expected' => 'null',
            'runs' => [
                ['arguments' => ['x'], 'returns' => null],
                ['arguments' => ['y'], 'returns' => null],
            ],
        ];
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
