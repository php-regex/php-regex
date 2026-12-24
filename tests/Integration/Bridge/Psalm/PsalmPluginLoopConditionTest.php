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
 * kept of the variable unless the call is the last to write it. Never the
 * shape alone, which held inside the body.
 *
 * A throw leaves a loop with what its body held, and Psalm gives a catch
 * and a finally what the variable held before the try and at its end: past
 * a loop written inside a try, $matches is either of the two as well, never
 * one of them alone.
 *
 * Each fixture function returns its $matches: the engine runs it, and
 * Psalm traces the type of what it returns.
 */
final class PsalmPluginLoopConditionTest extends TestCase
{
    private const FILE = 'Loops/loop_conditions.php';

    private const FIXTURE_NAMESPACE = 'PHPRegex\\Tests\\Integration\\Bridge\\Psalm\\Fixtures\\Loops\\';

    /**
     * @param list<array{arguments: list<string>, leaves: array<array-key, mixed>}> $runs   what the loop leaves in $matches on the engine
     * @param string                                                                $traced the statement that reads $matches, the return unless a finally reads it
     */
    #[Test]
    #[DataProvider('provideLoops')]
    public function test_plugin_types_matches_past_a_loop_as_its_condition_leaves_it(string $function, string $expected, bool $knownPastTheLoop, array $runs, string $traced = 'return $m;'): void
    {
        self::load();
        $loop = self::FIXTURE_NAMESPACE.$function;
        $this->assertTrue(\function_exists($loop), \sprintf('%s declares no %s().', self::FILE, $function));
        foreach ($runs as ['arguments' => $arguments, 'leaves' => $leaves]) {
            $this->assertSame($leaves, $loop(...$arguments), \sprintf('%s(%s)', $function, json_encode($arguments)));
        }

        // Psalm 7.22 and earlier hold a variable first written in the condition
        // of a while or a for for undefined past the loop, with or without the plugin.
        $expected = $knownPastTheLoop || PsalmRun::keepsPastALoopWhatItsConditionWrote() ? 'Trace $m: '.$expected : 'UndefinedTrace Attempt to trace undefined variable $m';

        $this->assertSame([PsalmRun::canonicalTrace($expected)], self::traces($function, $traced));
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

        $expected = PsalmRun::readsWhatACallAssertsInTheConditionOfALoop() ? "list{0: 'a'|'ab', 1: 'a', 2?: 'b'}" : 'array<array-key, string>';

        $this->assertSame(['Trace $m: '.$expected], self::traces('past_a_while', '$s = substr($s, 1);'));
    }

    /**
     * What a catch or a finally reads of $matches under isset() is there:
     * Psalm reports no access to an empty array, which the false side alone
     * would be.
     *
     * @param list<array{arguments: list<string>, returns: string}> $runs what the function reads of $matches on the engine
     */
    #[Test]
    #[DataProvider('provideLoopsInATryReadUnderIsset')]
    public function test_plugin_reports_nothing_where_matches_is_read_past_a_loop_a_throw_left(string $function, array $runs): void
    {
        self::load();
        $loop = self::FIXTURE_NAMESPACE.$function;
        $this->assertTrue(\function_exists($loop), \sprintf('%s declares no %s().', self::FILE, $function));
        foreach ($runs as ['arguments' => $arguments, 'returns' => $returns]) {
            $this->assertSame($returns, $loop(...$arguments), \sprintf('%s(%s)', $function, json_encode($arguments)));
        }

        $lines = file(PsalmRun::FIXTURES.'/'.self::FILE) ?: [];
        $from = array_key_first(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'function '.$function.'(')));
        $this->assertNotNull($from, \sprintf('%s declares no %s().', self::FILE, $function));
        $to = array_key_first(array_filter($lines, static fn (string $line, int $index): bool => $index > $from && '}' === rtrim($line), \ARRAY_FILTER_USE_BOTH));
        $this->assertNotNull($to, \sprintf('%s() never ends.', $function));

        $issues = array_values(array_filter(
            PsalmRun::inFile(PsalmRun::issues([self::FILE]), self::FILE),
            static fn (IssueData $issue): bool => $issue->line_from > $from && $issue->line_from <= $to + 1,
        ));

        $this->assertSame([], array_map(PsalmRun::describe(...), $issues));
    }

    /**
     * PHP 8.5's |> calls what stands on its right, here a closure that takes
     * $matches by reference. Earlier releases cannot parse it, so the test
     * writes the file, and the engine runs it where it can.
     */
    #[Test]
    public function test_plugin_keeps_the_type_of_psalm_where_the_condition_pipes_into_a_closure(): void
    {
        $directory = sys_get_temp_dir().'/php-regex-psalm-'.bin2hex(random_bytes(4));
        mkdir($directory);

        try {
            file_put_contents($directory.'/pipe.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                /**
                 * @return array<array-key, mixed>
                 */
                function past_a_while_whose_condition_pipes_into_a_closure_that_writes_matches(string $s): array
                {
                    $i = 0;
                    $m = [];
                    $write = static function (int $n) use (&$m): bool {
                        $m = ['closure'];

                        return $n > 0;
                    };
                    while (preg_match('/(x)/', $s, $m) && (1 |> $write) && $i < 2) {
                        ++$i;
                    }

                    /** @psalm-trace $m */
                    return $m;
                }

                return past_a_while_whose_condition_pipes_into_a_closure_that_writes_matches(...);
                PHP);

            $issues = PsalmRun::issues(['pipe.php'], '8.5', [], baseDir: $directory);
            if (\PHP_VERSION_ID >= 80500) {
                $loop = require $directory.'/pipe.php';
                $this->assertIsCallable($loop);
                $this->assertSame([], $loop(''));
                $this->assertSame(['closure'], $loop('x'));
            }
        } finally {
            @unlink($directory.'/pipe.php');
            @rmdir($directory);
        }

        $traces = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' === $issue->type));
        $this->assertSame(['$m: array<array-key, string>'], array_map(static fn (IssueData $issue): string => $issue->message, $traces));
    }

    #[Test]
    public function test_plugin_types_every_loop_of_the_fixture(): void
    {
        preg_match_all('~^function (\w+)\(~m', (string) file_get_contents(PsalmRun::FIXTURES.'/'.self::FILE), $declared);
        $rows = [];
        foreach (self::provideLoops() as $row) {
            $rows[] = $row['function'];
        }

        foreach (self::provideLoopsInATryReadUnderIsset() as $row) {
            $rows[] = $row['function'];
        }

        sort($rows);
        sort($declared[1]);

        // A loop without a row would be traced and never read.
        $this->assertSame($declared[1], array_values(array_unique($rows)));
    }

    /**
     * @return iterable<string, array{function: string, expected: string, knownPastTheLoop: bool, runs: list<array{arguments: list<string>, leaves: array<array-key, mixed>}>, traced?: string}>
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
            'expected' => "list{0: 'a'|'ab', 1: 'a', 2?: 'b'}",
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => ['ab', 'a', 'b']],
                ['arguments' => ['x'], 'leaves' => ['a', 'a']],
            ],
        ];
        yield 'while (call && counter): [] where it returned 0, the shape where the counter ended the loop' => [
            'function' => 'past_a_while_and_a_counter',
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'while (!call && counter): the shape where it returned 1, [] where the counter ended the loop' => [
            'function' => 'past_a_negated_while_and_a_counter',
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
                ['arguments' => [''], 'leaves' => []],
            ],
        ];
        yield 'while (call) left by a break: the shape at the break, [] where it returned 0' => [
            'function' => 'past_a_while_left_by_a_break',
            'expected' => self::eitherPastTheLoop("list{0: 'a'|'ab', 1: 'a', 2?: 'b'}"),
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
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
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
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
                ['arguments' => [''], 'leaves' => []],
            ],
        ];
        yield 'while (call && counter), $matches written in the body: either, never what the body wrote' => [
            'function' => 'past_a_while_whose_body_writes_matches',
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'while (call && group && counter): either' => [
            'function' => 'past_a_while_that_reads_a_group_in_its_condition',
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'while (operand && call): what it held before, where the operand ended the loop' => [
            'function' => 'past_a_while_whose_call_may_not_run_last',
            // The call may never run: the type Psalm kept stays beside what the call left.
            'expected' => 'array<array-key, string>',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => [''], 'leaves' => ['before']],
                ['arguments' => ['a'], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'while (call && $matches = …): the plugin types nothing, and the type is the one of the release' => [
            'function' => 'past_a_while_whose_condition_writes_matches_again',
            // Psalm 7.23 to 7.47 keep what the condition wrote last where it
            // held, although the call that returned 0 left [].
            'expected' => PsalmRun::givesPastALoopTheTypeItsConditionWrote() ? 'array<array-key, string>' : "list{'after'}",
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['after']],
            ],
        ];
        yield 'while (call && function($matches)): what the function wrote by reference' => [
            'function' => 'past_a_while_whose_condition_gives_matches_to_a_function',
            // Where Psalm reads in the condition what the call asserts, it adds to the shape what array_push() wrote.
            'expected' => PsalmRun::readsWhatACallAssertsInTheConditionOfALoop() && !PsalmRun::givesPastALoopTheTypeItsConditionWrote() ? "list{0?: 'x', 1?: 'x', 2?: 'given', ...<'given'>}" : 'array<array-key, string>',
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x', 'given']],
            ],
        ];
        yield 'while (call && $closure()): what the closure wrote by reference' => [
            'function' => 'past_a_while_whose_condition_calls_a_closure_that_writes_matches',
            'expected' => 'array<array-key, string>',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['closure']],
            ],
        ];
        yield 'while (call && function($closure)): what the closure wrote by reference' => [
            'function' => 'past_a_while_whose_condition_gives_a_function_a_closure_that_writes_matches',
            'expected' => 'array<array-key, string>',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['closure']],
            ],
        ];
        yield 'while (call && $alias = …): what the condition wrote through the reference' => [
            'function' => 'past_a_while_whose_condition_writes_a_reference_to_matches',
            'expected' => PsalmRun::readsTheConditionOfACallFromItsAssertions() ? "array<never, never>|list{'alias'}|list{'x', 'x'}" : "list{0?: 'alias'|'x', 1?: 'x'}",
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['alias']],
            ],
        ];
        yield 'while (call && isset(group) && ++counter): either' => [
            'function' => 'past_a_while_that_counts_in_its_condition',
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'while (call && reads and comparisons): either' => [
            'function' => 'past_a_while_that_only_reads_in_its_condition',
            'expected' => PsalmRun::besideTheEmptyArray("list{'x', 'x'}"),
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => [''], 'leaves' => []],
                ['arguments' => ['x'], 'leaves' => ['x', 'x']],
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
            'expected' => "list{list<'a'|'ab'>, list<'a'>, list<''|'b'>}",
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => [[], [], []]],
            ],
        ];
        yield 'while (1 === call): the plugin types nothing, and the type is the one of the release' => [
            'function' => 'past_a_while_compared_with_one',
            // Psalm 7.39 to 7.47 read the groups themselves, and keep past
            // the loop what held in its body, although the call left [].
            'expected' => PsalmRun::readsTheGroupsOfAPatternItself() && !PsalmRun::givesPastALoopTheTypeItsConditionWrote() ? 'list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}' : 'array<array-key, string>',
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['ab'], 'leaves' => []],
            ],
        ];
        yield 'while (call) in a try, left by a throw: the shape in the catch, [] where it returned 0' => [
            'function' => 'in_a_try_left_by_a_throw',
            'expected' => self::either("list{'x', 'x'}", PsalmRun::readsWhatACallAssertsInTheConditionOfALoop()).'|null',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x', 'a'], 'leaves' => ['x', 'x']],
                ['arguments' => ['x', ''], 'leaves' => []],
            ],
        ];
        yield 'while (call) in a try, left by a call that throws: the shape in the catch' => [
            'function' => 'in_a_try_left_by_a_call_that_throws',
            'expected' => self::either("list{'x', 'x'}", PsalmRun::readsWhatACallAssertsInTheConditionOfALoop()).'|null',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x', ''], 'leaves' => ['x', 'x']],
                ['arguments' => ['x', 'a'], 'leaves' => []],
            ],
        ];
        yield 'while (!call) in a try, left by a throw: [] in the catch, the shape where it returned 1' => [
            'function' => 'negated_in_a_try_left_by_a_throw',
            'expected' => self::either("list{'x', 'x'}", PsalmRun::readsWhatANegatedCallAssertsInTheConditionOfALoop()).'|null',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['', 'a'], 'leaves' => []],
                ['arguments' => ['', ''], 'leaves' => ['x', 'x']],
            ],
        ];
        yield 'while (call) in a try, left by a throw: the shape in the finally' => [
            'function' => 'in_a_try_read_in_its_finally',
            'expected' => self::either("list{'x', 'x'}", PsalmRun::readsWhatACallAssertsInTheConditionOfALoop()).'|null',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x', 'a'], 'leaves' => ['x', 'x']],
                ['arguments' => ['x', ''], 'leaves' => []],
            ],
            'traced' => '$read = $m;',
        ];
        yield 'for (; call;) in a try, left by a throw: the shape in the catch' => [
            'function' => 'for_in_a_try_left_by_a_throw',
            'expected' => self::either("list{'x', 'x'}", PsalmRun::readsWhatACallAssertsInTheConditionOfALoop()).'|null',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x', 'a'], 'leaves' => ['x', 'x']],
                ['arguments' => ['x', ''], 'leaves' => []],
            ],
        ];
        yield 'while (call) in a try inside another, left by a throw the outer one catches: the shape in that catch' => [
            'function' => 'in_a_try_inside_another_left_by_a_throw',
            'expected' => self::either("list{'x', 'x'}", PsalmRun::readsWhatACallAssertsInTheConditionOfALoop()).'|null',
            'knownPastTheLoop' => true,
            'runs' => [
                ['arguments' => ['x', 'a'], 'leaves' => ['x', 'x']],
                ['arguments' => ['x', ''], 'leaves' => []],
            ],
        ];
        yield 'while (call) past a try that holds another loop: [] where it returned 0' => [
            'function' => 'past_a_while_next_to_a_try',
            'expected' => 'array<never, never>',
            'knownPastTheLoop' => false,
            'runs' => [
                ['arguments' => ['x', 'a'], 'leaves' => []],
                ['arguments' => ['xx', 'ba'], 'leaves' => []],
            ],
        ];
    }

    /**
     * @return iterable<string, array{function: string, runs: list<array{arguments: list<string>, returns: string}>}>
     */
    public static function provideLoopsInATryReadUnderIsset(): iterable
    {
        yield 'in the catch of a throw' => [
            'function' => 'in_a_try_read_under_isset_in_its_catch',
            'runs' => [
                ['arguments' => ['x', 'a'], 'returns' => 'x'],
                ['arguments' => ['x', ''], 'returns' => 'done'],
            ],
        ];
        yield 'in the catch of a call that throws' => [
            'function' => 'in_a_try_left_by_a_call_that_throws_read_under_isset',
            'runs' => [
                ['arguments' => ['x', ''], 'returns' => 'x'],
                ['arguments' => ['x', 'a'], 'returns' => 'done'],
            ],
        ];
        yield 'in the finally a throw reaches' => [
            'function' => 'in_a_try_read_under_isset_in_its_finally',
            'runs' => [
                ['arguments' => ['x', 'a'], 'returns' => 'x'],
                ['arguments' => ['x', ''], 'returns' => 'never'],
            ],
        ];
    }

    /**
     * [] or the shape, past a loop either may leave: the two as Psalm 7.30
     * and later combine them. An earlier release that read in the body
     * what the call asserts there ($readInTheBody) holds one shape, each
     * key of which may be missing; the others keep the type of Psalm's stub
     * past such a loop, which holds both.
     */
    private static function either(string $shape, bool $readInTheBody = false): string
    {
        return match (true) {
            PsalmRun::readsTheConditionOfACallFromItsAssertions() => PsalmRun::besideTheEmptyArray($shape),
            $readInTheBody => PsalmRun::everyKeyOptional($shape),
            default => 'array<array-key, string>',
        };
    }

    /**
     * The same past a loop a break may leave, outside a try: from 7.48 on,
     * Psalm keeps there the type of its stub, which holds both, and the
     * plugin adds them to it.
     */
    private static function eitherPastTheLoop(string $shape, bool $readInTheBody = false): string
    {
        return PsalmRun::givesPastALoopTheTypeItsConditionWrote() ? 'array<array-key, string>' : self::either($shape, $readInTheBody);
    }

    /**
     * Declares the fixture's functions for the engine to run, once Psalm
     * read the file: Psalm takes a function declared before its run for a
     * core one unless the path it was declared from is spelled as Psalm's,
     * which it is not on Windows, and reports a DuplicateFunction. Psalm's
     * reading is kept for every test of the class.
     */
    private static function load(): void
    {
        PsalmRun::issues([self::FILE]);
        require_once PsalmRun::FIXTURES.'/'.self::FILE;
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
