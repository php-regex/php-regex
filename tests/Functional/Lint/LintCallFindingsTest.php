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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `regex lint` on the call around a pattern: what it reports is in the
 * call, stands where the code to change does, and is silenced, turned off
 * and baselined as any finding is.
 */
final class LintCallFindingsTest extends TestCase
{
    use RunsRegexCli;
    use TemporaryProject;

    /**
     * @return iterable<string, array{code: string, expected: array{line: int, column: int, issueId: string, message: string, hint: string, pattern: string|null, expression: string|null}}>
     */
    public static function provideFindings(): iterable
    {
        yield 'a quoted text without the delimiter' => [
            'code' => "<?php\n\nfunction f(\$q, \$s) {\n    return preg_match('/^' . preg_quote(\$q) . '$/', \$s);\n}\n",
            'expected' => [
                'line' => 4,
                'column' => 30,
                'issueId' => 'regex.lint.quote.missingDelimiter',
                'message' => 'preg_quote() does not escape "/", the delimiter of the pattern: a text that holds "/" ends the pattern early.',
                'hint' => 'Pass the delimiter as its second argument: preg_quote($text, \'/\').',
                'pattern' => null,
                'expression' => 'preg_quote($q)',
            ],
        ];
    }

    /**
     * @param array{line: int, column: int, issueId: string, message: string, hint: string, pattern: string|null, expression: string|null} $expected
     */
    #[Test]
    #[DataProvider('provideFindings')]
    public function test_a_finding_on_the_call_stands_where_the_code_to_change_does(string $code, array $expected): void
    {
        $this->enterProject(['src/a.php' => $code]);

        [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json']);

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $document = JsonContract::decodeDocument($stdout);
        JsonContract::assertShape('lint.results', $document['results']);
        $results = JsonContract::asArray($document['results']);
        $this->assertCount(1, $results);
        $result = JsonContract::asArray($results[0]);
        $issues = JsonContract::asArray($result['issues']);
        $this->assertCount(1, $issues);
        $issue = JsonContract::asArray($issues[0]);
        $this->assertSame('warning', $issue['severity']);
        $this->assertSame($expected, [
            'line' => $issue['line'],
            'column' => $issue['column'],
            'issueId' => $issue['issue_id'],
            'message' => $issue['message'],
            'hint' => $issue['hint'],
            'pattern' => $result['pattern'],
            'expression' => $result['expression'],
        ]);
        $this->assertIsString($issue['docs_url']);
        $this->assertStringStartsWith('https://php-regex.com/reference/rules/', $issue['docs_url']);

        // The binary reads the file with the tokenizer.
        [, $fromBinary] = $this->runRegexProcess(['lint', 'src', '--jobs=1', '--format=json']);
        $this->assertSame($document['results'], JsonContract::decodeDocument($fromBinary)['results']);
    }

    /**
     * @param array{line: int, column: int, issueId: string, message: string, hint: string, pattern: string|null, expression: string|null} $expected
     */
    #[Test]
    #[DataProvider('provideFindings')]
    public function test_a_marker_the_rules_map_and_a_baseline_silence_the_finding(string $code, array $expected): void
    {
        $lines = explode("\n", $code);
        $lines[$expected['line'] - 1] .= ' // @regex-ignore '.$expected['issueId'];
        $this->enterProject(['src/a.php' => $code, 'marked/a.php' => implode("\n", $lines)]);

        [$exitCode, $stdout] = $this->runRegex(['lint', 'marked', '--jobs=1', '--format=json']);
        $this->assertSame([], self::issueIds($stdout));
        $this->assertSame(0, $exitCode);

        // Turned off, it is not reported, and a marker that names it is
        // not said to silence nothing.
        [$exitCode, $stdout] = $this->runRegex(['lint', 'src', 'marked', '--jobs=1', '--format=json', '--disable-rule='.substr($expected['issueId'], \strlen('regex.lint.'))]);
        $this->assertSame([], self::issueIds($stdout));
        $this->assertSame(0, $exitCode);

        [, $stdout] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json', '--no-lint']);
        $this->assertSame([], self::issueIds($stdout));

        $this->runRegex(['lint', 'src', '--jobs=1', '--generate-baseline=baseline.json']);
        [$exitCode, $stdout] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json', '--baseline=baseline.json']);
        $this->assertSame([], self::issueIds($stdout));
        $this->assertSame(0, $exitCode);
    }

    /**
     * A file given twice is read twice, and its finding is one; the counts
     * of the run are those of its patterns.
     */
    #[Test]
    public function test_a_finding_on_the_call_is_no_pattern_of_the_run(): void
    {
        $this->enterProject(['src/a.php' => "<?php\n\nfunction f(\$q, \$s) {\n    return preg_match('/^' . preg_quote(\$q) . '$/', \$s) + preg_match('/a+b/', \$s);\n}\n"]);

        [, $stdout] = $this->runRegex(['lint', 'src', 'src/a.php', '--jobs=1', '--format=json']);
        $this->assertSame(['regex.lint.quote.missingDelimiter'], self::issueIds($stdout));

        [, $stdout, $stderr] = $this->runRegex(['lint', 'src', '--jobs=1']);
        $this->assertStringContainsString('1 pattern', $stdout.$stderr);
    }

    /**
     * @return list<string>
     */
    private static function issueIds(string $stdout): array
    {
        $ids = [];
        foreach (JsonContract::asArray(JsonContract::decodeDocument($stdout)['results'] ?? null) as $result) {
            foreach (JsonContract::asArray(JsonContract::asArray($result)['issues'] ?? null) as $issue) {
                $id = JsonContract::asArray($issue)['issue_id'];
                self::assertIsString($id);
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
