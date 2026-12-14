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
     * What the calls a fixture checks $matches after return and write, by
     * fixture: matches_written_twice.php reads two calls writing the same
     * $m, which holds what the right one wrote where it ran, the left one's
     * [] where it did not; assigned_condition.php reads a call that wrote []
     * where its result is false; loop.php a pattern the loop body replaces,
     * whose shape differs.
     */
    private const ENGINE_RUNS = [
        'matches_written_twice.php' => [
            ['function' => 'preg_match', 'pattern' => '/(x)/', 'subject' => 'x', 'returns' => 1, 'matches' => ['x', 'x']],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ['function' => 'preg_match', 'pattern' => '/(x)/', 'subject' => 'y', 'returns' => 0, 'matches' => []],
        ],
        'assigned_condition.php' => [
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'a', 'returns' => 1, 'matches' => ['a', 'a']],
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'x', 'returns' => 0, 'matches' => []],
        ],
        'loop.php' => [
            ['function' => 'preg_match', 'pattern' => '/(a)(b)?/', 'subject' => 'ab', 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
            ['function' => 'preg_match', 'pattern' => '/(x)(y)(z)/', 'subject' => 'xyz', 'returns' => 1, 'matches' => ['xyz', 'x', 'y', 'z']],
            ['function' => 'preg_match_all', 'pattern' => '/(x)(y)(z)/', 'subject' => 'xyz', 'returns' => 1, 'matches' => [['xyz'], ['x'], ['y'], ['z']]],
        ],
    ];

    /**
     * @param list<array{function: 'preg_match'|'preg_match_all', pattern: string, subject: string, returns: int, matches: list<string|list<string>>}> $runs what the engine returns and writes for the calls the check rests on
     */
    #[Test]
    #[DataProvider('provideTypeChecks')]
    public function test_plugin_types_matches_as_the_fixture_checks(string $file, int $from, int $to, string $variable, string $expected, array $runs): void
    {
        // The engine first: the type the fixture expects holds what it writes.
        foreach ($runs as ['function' => $function, 'pattern' => $pattern, 'subject' => $subject, 'returns' => $returns, 'matches' => $matches]) {
            $this->assertSame($returns, 'preg_match' === $function ? preg_match($pattern, $subject, $actual) : preg_match_all($pattern, $subject, $actual), \sprintf('%s(%s) on %s', $function, $pattern, json_encode($subject)));
            $this->assertSame($matches, $actual, \sprintf('%s(%s) on %s', $function, $pattern, json_encode($subject)));
        }

        // The patterns the check reads, from the function it stands in.
        $lines = file(PsalmRun::FIXTURES.'/'.$file) ?: [];
        $this->requiresPhpReadingCode(implode('', \array_slice($lines, max(0, $from - 6), $to - $from + 7)));

        $issues = array_values(array_filter(
            PsalmRun::inFile(self::issues(), $file),
            static fn (IssueData $issue): bool => $issue->line_from >= $from && $issue->line_from <= $to + 1,
        ));
        $traces = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' === $issue->type && str_starts_with($issue->message, $variable.': ')));
        $failures = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' !== $issue->type));

        $this->assertNotSame([], $traces, \sprintf('%s:%d: Psalm never reached the check of %s.', $file, $from, $variable));
        $this->assertSame([], array_map(PsalmRun::describe(...), $failures), \sprintf('%s:%d expects %s = %s; Psalm traced %s.', $file, $from, $variable, $expected, $traces[0]->message));
    }

    #[Test]
    public function test_plugin_types_fixtures_raise_no_other_issue(): void
    {
        foreach (PsalmRun::filesIn(self::DIRECTORY) as $file) {
            $this->requiresPhpReadingCode((string) file_get_contents(PsalmRun::FIXTURES.'/'.$file));
        }

        $others = array_values(array_filter(self::issues(), static fn (IssueData $issue): bool => !\in_array($issue->type, ['Trace', 'CheckType'], true)));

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
     * of the pattern as Psalm reads them itself. Of two compared calls
     * writing the same $m, such a Psalm keeps the right one's groups past
     * the condition, where the left one may have left []: the plugin types
     * neither. Beside one compared call it reads itself, the plugin's call
     * that writes $m again says nothing of it.
     *
     * @param list<array{pattern: string, subject: string, flags: int-mask<256, 512>, offset: int, returns: int, matches: list<string|list<string|int|null>|null>}> $runs what the engine returns and writes for the call
     */
    #[Test]
    #[DataProvider('provideTypesTheReleaseDecides')]
    public function test_plugin_types_matches_as_the_installed_release_reads_them(string $file, int $line, string $expected, array $runs): void
    {
        foreach ($runs as ['pattern' => $pattern, 'subject' => $subject, 'flags' => $flags, 'offset' => $offset, 'returns' => $returns, 'matches' => $matches]) {
            $this->assertSame($returns, preg_match($pattern, $subject, $actual, $flags, $offset), \sprintf('%s on %s', $pattern, json_encode($subject)));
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
     * @return iterable<string, array{file: string, from: int, to: int, variable: string, expected: string, runs: list<array{function: 'preg_match'|'preg_match_all', pattern: string, subject: string, returns: int, matches: list<string|list<string>>}>}>
     */
    public static function provideTypeChecks(): iterable
    {
        foreach (PsalmRun::typeChecks(PsalmRun::filesIn(self::DIRECTORY)) as $name => $check) {
            yield $name => $check + ['runs' => self::ENGINE_RUNS[basename($check['file'])] ?? []];
        }
    }

    /**
     * @return iterable<string, array{file: string, line: int, expected: string, runs: list<array{pattern: string, subject: string, flags: int-mask<256, 512>, offset: int, returns: int, matches: list<string|list<string|int|null>|null>}>}>
     */
    public static function provideTypesTheReleaseDecides(): iterable
    {
        yield 'narrowing.php bare_call(), after the if' => [
            'file' => 'Types/narrowing.php',
            'line' => 35,
            'expected' => self::afterTheIf("array{0: 'a'|'ab', 1: 'a', 2?: 'b'}", "array{0?: 'a'|'ab', 1?: 'a', 2?: 'b'}"),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'flags.php flags_and_offset(), after the if' => [
            'file' => 'Types/flags.php',
            'line' => 72,
            'expected' => self::afterTheIf("array{0: 'a'|'ab', 1: 'a', 2: 'b'|null}", "array{0?: 'a'|'ab', 1?: 'a', 2?: 'b'|null}"),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'xa', 'flags' => \PREG_UNMATCHED_AS_NULL, 'offset' => 1, 'returns' => 1, 'matches' => ['a', 'a', null]],
                ['pattern' => '/(a)(b)?/', 'subject' => 'xx', 'flags' => \PREG_UNMATCHED_AS_NULL, 'offset' => 1, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'subject.php subject_kept_where_matches_is_typed(), after the if' => [
            'file' => 'Types/subject.php',
            'line' => 190,
            'expected' => self::afterTheIf('array{0: non-falsy-string, 1: non-falsy-string}', 'array{0?: non-falsy-string, 1?: non-falsy-string}'),
            'runs' => [
                ['pattern' => '/(a+)/', 'subject' => 'baab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['aa', 'aa']],
                ['pattern' => '/(a+)/', 'subject' => 'zzz', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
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
        yield 'not_narrowed.php identical_to_one()' => [
            'file' => 'Types/not_narrowed.php',
            'line' => 30,
            'expected' => self::leftToPsalm('list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}'),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
            ],
        ];
        yield 'not_narrowed.php loosely_equal_to_false_with_an_early_exit()' => [
            'file' => 'Types/not_narrowed.php',
            'line' => 216,
            'expected' => self::leftToPsalm('list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}'),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'not_narrowed.php loosely_not_equal_to_true_with_an_early_exit()' => [
            'file' => 'Types/not_narrowed.php',
            'line' => 229,
            'expected' => self::leftToPsalm('list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}'),
            'runs' => [
                ['pattern' => '/(a)(b)?/', 'subject' => 'ab', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['ab', 'a', 'b']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'a', 'flags' => 0, 'offset' => 0, 'returns' => 1, 'matches' => ['a', 'a']],
                ['pattern' => '/(a)(b)?/', 'subject' => 'x', 'flags' => 0, 'offset' => 0, 'returns' => 0, 'matches' => []],
            ],
        ];
        yield 'matches_written_twice.php written_twice_after_a_left_call_compared_with_one()' => [
            'file' => 'Types/matches_written_twice.php',
            'line' => 85,
            'expected' => PsalmRun::typesMatchesFromThePattern() ? 'array<array-key, string>' : "array{0: 'a'|'ab', 1: 'a', 2?: 'b'}",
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
    }

    /**
     * Where the plugin types nothing, the type of Psalm's stub, or the
     * groups of the pattern as Psalm 7.39 and later read them themselves.
     */
    private static function leftToPsalm(string $groups): string
    {
        return PsalmRun::typesMatchesFromThePattern() ? $groups : 'array<array-key, string>';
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

        return PsalmRun::readsTheConditionOfACallFromItsAssertions() ? 'array<never, never>|'.$shape : $merged;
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
