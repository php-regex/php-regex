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

use PHPRegex\Parser\ParserOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\IssueData;

/**
 * Past Psalm's maxShapedArraySize keys, Psalm keeps no array shape: the
 * plugin leaves such a $matches to Psalm, as it leaves a pattern the
 * library cannot judge (past its length limit). $matches then holds the
 * type of Psalm's stub, and from Psalm 7.39 on the groups of the pattern as
 * Psalm reads them itself, whatever the budget. A value is written as a
 * literal only below Psalm's maxStringLength.
 */
final class PsalmPluginBudgetTest extends TestCase
{
    private const DIRECTORY = 'Budget';

    private const ATTRIBUTES = ['maxShapedArraySize' => '4'];

    private const STRING_LENGTH_DIRECTORY = 'StringLength';

    private const STRING_LENGTH_ATTRIBUTES = ['maxStringLength' => '20'];

    #[Test]
    #[DataProvider('provideTypeChecks')]
    public function test_plugin_keeps_a_shape_up_to_psalms_budget(string $file, int $from, int $to, string $variable, string $expected): void
    {
        $issues = array_values(array_filter(
            PsalmRun::inFile(PsalmRun::issues(PsalmRun::filesIn(self::DIRECTORY), '8.4', [], self::ATTRIBUTES), $file),
            static fn (IssueData $issue): bool => $issue->line_from >= $from && $issue->line_from <= $to + 1,
        ));
        $traces = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' === $issue->type && str_starts_with($issue->message, $variable.': ')));
        $failures = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' !== $issue->type));

        $this->assertNotSame([], $traces, \sprintf('%s:%d: Psalm never reached the check of %s.', $file, $from, $variable));
        $this->assertSame([], array_map(PsalmRun::describe(...), $failures), \sprintf('%s:%d expects %s = %s; Psalm traced %s.', $file, $from, $variable, $expected, $traces[0]->message));
    }

    /**
     * @param list<array{subject: string, matches: array<int|string, string>}> $runs what the engine writes for the call where it returns 1
     */
    #[Test]
    #[DataProvider('provideShapesPastTheBudget')]
    public function test_plugin_leaves_a_shape_past_psalms_budget_to_psalm(int $line, string $pattern, string $groups, array $runs): void
    {
        foreach ($runs as ['subject' => $subject, 'matches' => $matches]) {
            $this->assertSame(1, preg_match($pattern, $subject, $actual), \sprintf('%s on %s', $pattern, json_encode($subject)));
            $this->assertSame($matches, $actual, \sprintf('%s on %s', $pattern, json_encode($subject)));
        }

        // The trace ends the docblock that follows the call of the pattern.
        $lines = file(PsalmRun::FIXTURES.'/'.self::DIRECTORY.'/budget.php') ?: [];
        $this->assertSame('*/', trim($lines[$line - 1] ?? ''), \sprintf('budget.php:%d ends no docblock.', $line));
        $this->assertStringContainsString('@psalm-trace $m', $lines[$line - 2] ?? '');
        $this->assertStringContainsString("preg_match('".$pattern."', ", $lines[$line - 4] ?? '');

        $issues = array_values(array_filter(
            array_map(PsalmRun::describe(...), PsalmRun::inFile(PsalmRun::issues(PsalmRun::filesIn(self::DIRECTORY), '8.4', [], self::ATTRIBUTES), self::DIRECTORY.'/budget.php')),
            static fn (string $issue): bool => str_starts_with(explode(' ', $issue, 3)[1] ?? '', $line.':'),
        ));

        $this->assertSame([\sprintf('Trace %d:0 $m: %s', $line, PsalmRun::typesMatchesFromThePattern() ? $groups : 'array<array-key, string>')], $issues);
    }

    #[Test]
    public function test_plugin_leaves_a_pattern_past_the_length_limit_to_the_stub(): void
    {
        // PCRE2 compiles a comment of any length; the library stops reading at
        // its length limit. Psalm keeps the literal only below maxStringLength.
        $pattern = '/(a)(?#'.str_repeat('x', ParserOptions::DEFAULT_MAX_PATTERN_LENGTH).')/';
        $this->assertSame(1, preg_match($pattern, 'a', $written), 'The engine must compile the row\'s pattern.');
        $this->assertSame(['a', 'a'], $written);

        $directory = sys_get_temp_dir().'/php-regex-psalm-'.bin2hex(random_bytes(4));
        mkdir($directory);

        try {
            file_put_contents($directory.'/long_pattern.php', "<?php\n\ndeclare(strict_types=1);\n\nfunction long_pattern(string \$s): void\n{\n    if (preg_match('".$pattern."', \$s, \$m)) {\n        /** @psalm-trace \$m */\n    }\n}\n");

            $issues = PsalmRun::issues(['long_pattern.php'], '8.4', [], ['maxStringLength' => '200000'], false, $directory);
        } finally {
            @unlink($directory.'/long_pattern.php');
            @rmdir($directory);
        }

        $traces = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' === $issue->type));
        $this->assertCount(1, $traces);
        // The plugin types nothing: the stub's type, or the groups Psalm 7.39 and later read themselves.
        $this->assertSame(PsalmRun::typesMatchesFromThePattern() ? '$m: list{non-empty-string, non-empty-string}' : '$m: array<array-key, string>', $traces[0]->message);
        // Neither reported: the library's limit is not PCRE's, which compiles the pattern.
        $this->assertSame([], array_map(PsalmRun::describe(...), array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' !== $issue->type))));
    }

    /**
     * Psalm keeps a literal string only below maxStringLength bytes, and
     * refuses to build a longer one: a value at the limit is written as the
     * facts of its group, as Psalm types a string literal that long.
     */
    #[Test]
    #[DataProvider('provideStringLengthChecks')]
    public function test_plugin_writes_a_literal_only_below_psalms_string_length(string $file, int $from, int $to, string $variable, string $expected): void
    {
        $issues = array_values(array_filter(
            PsalmRun::inFile(PsalmRun::issues(PsalmRun::filesIn(self::STRING_LENGTH_DIRECTORY), '8.4', [], self::STRING_LENGTH_ATTRIBUTES), $file),
            static fn (IssueData $issue): bool => $issue->line_from >= $from && $issue->line_from <= $to + 1,
        ));
        $traces = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' === $issue->type && str_starts_with($issue->message, $variable.': ')));
        $failures = array_values(array_filter($issues, static fn (IssueData $issue): bool => 'Trace' !== $issue->type));

        $this->assertNotSame([], $traces, \sprintf('%s:%d: Psalm never reached the check of %s.', $file, $from, $variable));
        $this->assertSame([], array_map(PsalmRun::describe(...), $failures), \sprintf('%s:%d expects %s = %s; Psalm traced %s.', $file, $from, $variable, $expected, $traces[0]->message));
    }

    /**
     * The shapes of budget.php that hold more keys than the budget, each
     * with the line its trace ends on and the groups as Psalm 7.39 and
     * later read them: a list of non-empty strings, its last key optional
     * where the last group is, and no list once a group has a name.
     *
     * @return iterable<string, array{line: int, pattern: string, groups: string, runs: list<array{subject: string, matches: array<int|string, string>}>}>
     */
    public static function provideShapesPastTheBudget(): iterable
    {
        yield 'five keys' => [
            'line' => 35,
            'pattern' => '/(a)(b)(c)(d)/',
            'groups' => 'list{non-empty-string, non-empty-string, non-empty-string, non-empty-string, non-empty-string}',
            'runs' => [
                ['subject' => 'abcd', 'matches' => ['abcd', 'a', 'b', 'c', 'd']],
            ],
        ];
        yield 'a name counts as a key' => [
            'line' => 45,
            'pattern' => '/(?<x>a)(b)(c)/',
            'groups' => 'array{0: non-empty-string, 1: non-empty-string, 2: non-empty-string, 3: non-empty-string, x: non-empty-string}',
            'runs' => [
                ['subject' => 'abc', 'matches' => [0 => 'abc', 'x' => 'a', 1 => 'a', 2 => 'b', 3 => 'c']],
            ],
        ];
        yield 'optional keys count too' => [
            'line' => 55,
            'pattern' => '/(a)(b)(c)(d)?/',
            'groups' => 'list{0: non-empty-string, 1: non-empty-string, 2: non-empty-string, 3: non-empty-string, 4?: non-empty-string}',
            'runs' => [
                ['subject' => 'abcd', 'matches' => ['abcd', 'a', 'b', 'c', 'd']],
                ['subject' => 'abc', 'matches' => ['abc', 'a', 'b', 'c']],
            ],
        ];
    }

    /**
     * @return iterable<string, array{file: string, from: int, to: int, variable: string, expected: string}>
     */
    public static function provideStringLengthChecks(): iterable
    {
        return PsalmRun::typeChecks(PsalmRun::filesIn(self::STRING_LENGTH_DIRECTORY));
    }

    /**
     * @return iterable<string, array{file: string, from: int, to: int, variable: string, expected: string}>
     */
    public static function provideTypeChecks(): iterable
    {
        return PsalmRun::typeChecks(PsalmRun::filesIn(self::DIRECTORY));
    }
}
