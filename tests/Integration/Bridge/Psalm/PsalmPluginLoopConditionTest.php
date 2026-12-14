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
 * A preg_match() call in the condition of a loop: the loop ends where the
 * condition is false, and past it $matches holds what the call leaves
 * there. Past "while (preg_match(…))" that is [], past
 * "while (!preg_match(…))" the pattern's shape; past any other condition,
 * and past a loop a break may leave, either of the two, beside what Psalm
 * kept of the variable. Never the shape alone, which held inside the body.
 *
 * Each fixture function returns its $matches: the engine runs it, and
 * Psalm traces the type of what it returns.
 */
final class PsalmPluginLoopConditionTest extends TestCase
{
    private const FILE = 'Loops/loop_conditions.php';

    private const NAMESPACE = 'PHPRegex\\Tests\\Integration\\Bridge\\Psalm\\Fixtures\\Loops\\';

    /**
     * @param list<array{arguments: list<string>, leaves: array<array-key, mixed>}> $runs what the loop leaves in $matches on the engine
     */
    #[Test]
    #[DataProvider('provideLoops')]
    public function test_plugin_types_matches_past_a_loop_as_its_condition_leaves_it(string $function, string $expected, bool $knownPastTheLoop, array $runs): void
    {
        require_once PsalmRun::FIXTURES.'/'.self::FILE;
        $loop = self::NAMESPACE.$function;
        $this->assertTrue(\function_exists($loop), \sprintf('%s declares no %s().', self::FILE, $function));
        foreach ($runs as ['arguments' => $arguments, 'leaves' => $leaves]) {
            $this->assertSame($leaves, $loop(...$arguments), \sprintf('%s(%s)', $function, json_encode($arguments)));
        }

        // Psalm 7.22 and earlier hold a variable first written in the condition
        // of a while or a for for undefined past the loop, with or without the plugin.
        $expected = $knownPastTheLoop || PsalmRun::keepsPastALoopWhatItsConditionWrote() ? 'Trace $m: '.$expected : 'UndefinedTrace Attempt to trace undefined variable $m';

        $this->assertSame([PsalmRun::canonicalTrace($expected)], self::traces($function, 'return $m;'));
    }

    /**
     * Inside the body, the condition held: $matches is the shape there, as
     * inside an if, on the releases that read what a call asserts in the
     * condition of a loop, and the type of Psalm's stub on the others.
     */
    #[Test]
    public function test_plugin_types_matches_in_the_body_of_a_loop_where_psalm_reads_its_condition(): void
    {
        $this->assertSame(1, preg_match('/(a)(b)?/', 'ab', $m));
        $this->assertSame(['ab', 'a', 'b'], $m);
        $this->assertSame(1, preg_match('/(a)(b)?/', 'a', $m));
        $this->assertSame(['a', 'a'], $m);

        $expected = PsalmRun::readsWhatACallAssertsInTheConditionOfALoop() ? "array{0: 'a'|'ab', 1: 'a', 2?: 'b'}" : 'array<array-key, string>';

        $this->assertSame(['Trace $m: '.$expected], self::traces('past_a_while', '$s = substr($s, 1);'));
    }

    #[Test]
    public function test_plugin_types_every_loop_of_the_fixture(): void
    {
        preg_match_all('~^function (\w+)\(~m', (string) file_get_contents(PsalmRun::FIXTURES.'/'.self::FILE), $declared);
        $rows = [];
        foreach (self::provideLoops() as $row) {
            $rows[] = $row['function'];
        }

        sort($rows);
        sort($declared[1]);

        // A loop without a row would be traced and never read.
        $this->assertSame($declared[1], array_values(array_unique($rows)));
    }

    /**
     * @return iterable<string, array{function: string, expected: string, knownPastTheLoop: bool, runs: list<array{arguments: list<string>, leaves: array<array-key, mixed>}>}>
     */
    public static function provideLoops(): iterable
    {
        yield 'while (call): [] where it returned 0' => [
            'function' => 'past_a_while',
            'expected' => 'array<never, never>',
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => []],
            ],
        ];
        yield 'while (!call): the shape where it returned 1' => [
            'function' => 'past_a_negated_while',
            'expected' => "array{0: 'a'|'ab', 1: 'a', 2?: 'b'}",
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => ['ab', 'a', 'b']],
                ['arguments' => ['x'], 'leaves' => ['a', 'a']],
            ],
        ];
        yield 'while (call && counter): [] where it returned 0, the shape where the counter ended the loop' => [
            'function' => 'past_a_while_and_a_counter',
            'expected' => self::either("array{0: 'x', 1: 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'while (!call && counter): the shape where it returned 1, [] where the counter ended the loop' => [
            'function' => 'past_a_negated_while_and_a_counter',
            'expected' => self::either("array{0: 'x', 1: 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
                ['arguments' => [''], 'leaves' => []],
            ],
        ];
        yield 'while (call) left by a break: the shape at the break, [] where it returned 0' => [
            'function' => 'past_a_while_left_by_a_break',
            'expected' => self::either("array{0: 'a'|'ab', 1: 'a', 2?: 'b'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['aab'], 'leaves' => ['ab', 'a', 'b']],
                ['arguments' => ['a'], 'leaves' => []],
            ],
        ];
        yield 'for (; call;): [] where it returned 0' => [
            'function' => 'past_a_for',
            'expected' => 'array<never, never>',
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => []],
            ],
        ];
        yield 'for (; call && counter;): either' => [
            'function' => 'past_a_for_and_a_counter',
            'expected' => self::either("array{0: 'x', 1: 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'do … while (call): [] where it returned 0' => [
            'function' => 'past_a_do_while',
            'expected' => 'array<never, never>',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['xab'], 'leaves' => []],
            ],
        ];
        yield 'do … while (call) left by a break: what it held before, or [] where it returned 0' => [
            'function' => 'past_a_do_while_left_by_a_break',
            // Psalm keeps the type of its stub past such a loop, which holds each of them.
            'expected' => 'array<array-key, string>',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => [''], 'leaves' => ['before']],
                ['arguments' => ['xa'], 'leaves' => []],
            ],
        ];
        yield 'while (call), $matches written before: [] where it returned 0' => [
            'function' => 'past_a_while_whose_matches_is_written_before',
            'expected' => 'array<never, never>',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x'], 'leaves' => []],
            ],
        ];
        yield 'while (call && counter), $matches written before: either' => [
            'function' => 'past_a_while_and_a_counter_whose_matches_is_written_before',
            // Psalm keeps the type of its stub past such a loop, which holds both.
            'expected' => 'array<array-key, string>',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
                ['arguments' => [''], 'leaves' => []],
            ],
        ];
        yield 'while (call && !call) writing the same $matches: what either call left' => [
            'function' => 'past_a_while_writing_matches_twice',
            // The left call says nothing of a variable the right one writes
            // again, and may be the last to run: the type of Psalm's stub.
            'expected' => 'array<array-key, string>',
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['', ''], 'leaves' => []],
                ['arguments' => ['x', 'a'], 'leaves' => ['a', 'a']],
                ['arguments' => ['xx', ''], 'leaves' => ['a', 'a']],
            ],
        ];
        yield 'while (preg_match_all()): the lists, empty where it counted none' => [
            'function' => 'past_a_while_over_all_matches',
            'expected' => "array{0: list<'a'|'ab'>, 1: list<'a'>, 2: list<''|'b'>}",
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => [[], [], []]],
            ],
        ];
        yield 'while (1 === call): the plugin types nothing, and the type is the one of the release' => [
            'function' => 'past_a_while_compared_with_one',
            // Psalm 7.39 and later read the groups themselves, and keep past
            // the loop what held in its body, although the call left [].
            'expected' => PsalmRun::typesMatchesFromThePattern() ? 'list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}' : 'array<array-key, string>',
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => []],
            ],
        ];
    }

    /**
     * [] or the shape, on Psalm 7.30 and later; the earlier releases keep
     * the type of Psalm's stub past such a loop, which holds both.
     */
    private static function either(string $shape): string
    {
        return PsalmRun::readsTheConditionOfACallFromItsAssertions() ? 'array<never, never>|'.$shape : 'array<array-key, string>';
    }

    /**
     * "Type message", the traces of $m Psalm reported on the statement of
     * the function, each type written as every release agrees on.
     *
     * @return list<string>
     */
    private static function traces(string $function, string $statement): array
    {
        $lines = file(PsalmRun::FIXTURES.'/'.self::FILE) ?: [];
        $from = array_key_first(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'function '.$function.'(')));
        self::assertNotNull($from, \sprintf('%s declares no %s().', self::FILE, $function));
        $at = array_key_first(array_filter($lines, static fn (string $line, int $index): bool => $index > $from && $statement === trim($line), \ARRAY_FILTER_USE_BOTH));
        self::assertNotNull($at, \sprintf('%s() holds no "%s".', $function, $statement));

        $traces = array_values(array_filter(
            PsalmRun::inFile(PsalmRun::issues([self::FILE]), self::FILE),
            static fn (IssueData $issue): bool => $issue->line_from === $at + 1 && \in_array($issue->type, ['Trace', 'UndefinedTrace'], true),
        ));

        return array_map(static fn (IssueData $issue): string => PsalmRun::canonicalTrace($issue->type.' '.$issue->message), $traces);
    }
}
