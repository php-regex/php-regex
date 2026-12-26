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

use PHPRegex\Tests\Support\EngineProbe;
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
     * Each finding with the call it is about, for a subject PHP answers
     * wrongly: a preg_match() where no replacement is given.
     *
     * @return iterable<string, array{code: string, pattern: string, replacement: string|null, subject: string, answer: string|false, expected: array{line: int, column: int, issueId: string, message: string, hint: string, pattern: string|null, expression: string|null}}>
     */
    public static function provideFindings(): iterable
    {
        yield 'a quoted text without the delimiter' => [
            'code' => "<?php\n\nfunction f(\$q, \$s) {\n    return preg_match('/^' . preg_quote(\$q) . '$/', \$s);\n}\n",
            'pattern' => '/^'.preg_quote('km/h').'$/',
            'replacement' => null,
            'subject' => 'km/h',
            'answer' => false,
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
        yield 'a group the pattern does not have' => [
            'code' => "<?php\n\nfunction f(\$s) {\n    return preg_replace(\n        '/(\\d+)px/',\n        '$10%',\n        \$s,\n    );\n}\n",
            'pattern' => '/(\d+)px/',
            'replacement' => '$10%',
            'subject' => '12px',
            'answer' => '%',
            'expected' => [
                'line' => 6,
                'column' => 9,
                'issueId' => 'regex.lint.replacement.undefinedGroup',
                'message' => 'Replacement reference $10 names group 10, but /(\d+)px/ has 1 capturing group: preg_replace() substitutes an empty string.',
                'hint' => 'Two digits are read after "$": write ${1}0 for group 1 followed by "0".',
                'pattern' => null,
                'expression' => '\'$10%\'',
            ],
        ];
        yield 'a group named in the replacement' => [
            'code' => "<?php\n\nfunction f(\$s) {\n    return preg_replace('/(?<amount>\\d+)px/', '\${amount}em', \$s);\n}\n",
            'pattern' => '/(?<amount>\d+)px/',
            'replacement' => '${amount}em',
            'subject' => '12px',
            'answer' => '${amount}em',
            'expected' => [
                'line' => 4,
                'column' => 47,
                'issueId' => 'regex.lint.replacement.undefinedGroup',
                'message' => 'Replacement text ${amount} is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.',
                'hint' => 'Write ${1}, the number of the group "amount".',
                'pattern' => null,
                'expression' => '\'${amount}em\'',
            ],
        ];
    }

    /**
     * @param array{line: int, column: int, issueId: string, message: string, hint: string, pattern: string|null, expression: string|null} $expected
     */
    #[Test]
    #[DataProvider('provideFindings')]
    public function test_a_finding_on_the_call_stands_where_the_code_to_change_does(string $code, string $pattern, ?string $replacement, string $subject, string|false $answer, array $expected): void
    {
        $this->assertSame($answer, null === $replacement ? @preg_match($pattern, $subject) : self::replaced($pattern, $replacement, $subject));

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
     * The replacement is what the issue is about: it starts the region of
     * the SARIF result and gives it its name, whatever the pattern, so that
     * the order alone tells two calls with the same one apart.
     */
    #[Test]
    public function test_a_finding_on_a_replacement_is_named_by_it(): void
    {
        $this->assertSame(['', ''], [self::replaced('/(a)/', '$3', 'a'), self::replaced('/(b)(c)/', '$3', 'bc')], 'Oracle: neither has a group 3.');

        $first = "preg_replace('/(a)/', '$3', \$s);\n";
        $second = "preg_replace('/(b)(c)/', '$3', \$s);\n";
        $this->enterProject(['both.php' => "<?php\n".$first.$second]);
        $both = $this->sarifResults();
        $this->assertSame([[2, 23], [3, 26]], array_column($both, 'start'));
        $this->assertNotSame($both[0]['fingerprint'], $both[1]['fingerprint']);

        file_put_contents('both.php', "<?php\n".$second);
        $this->assertSame([$both[0]['fingerprint']], array_column($this->sarifResults(), 'fingerprint'));
    }

    /**
     * The same pattern is a mistake where the answer alone is read, and
     * has a use where the match is.
     */
    #[Test]
    public function test_a_test_every_subject_passes_is_reported_where_the_answer_alone_is_read(): void
    {
        $this->assertSame([1, 1], [preg_match('/[0-9]*/', 'abc'), preg_match('/[0-9]*/', '')]);

        $this->enterProject([
            'src/a.php' => "<?php\nfunction f(\$s) {\n    if (preg_match('/[0-9]*/', \$s)) {\n        return 'a number';\n    }\n}\n",
            'src/b.php' => "<?php\nfunction g(\$s) {\n    if (preg_match('/[0-9]*/', \$s, \$m)) {\n        return \$m[0];\n    }\n}\n",
        ]);

        [$exitCode, $stdout] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json']);
        $this->assertSame(['regex.lint.test.alwaysTrue'], self::issueIds($stdout));
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('a.php', $stdout);

        [, $stdout] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json', '--disable-rule=test.alwaysTrue']);
        $this->assertSame([], self::issueIds($stdout));
    }

    /**
     * @param array{line: int, column: int, issueId: string, message: string, hint: string, pattern: string|null, expression: string|null} $expected
     */
    #[Test]
    #[DataProvider('provideFindings')]
    public function test_a_marker_the_rules_map_and_a_baseline_silence_the_finding(string $code, string $pattern, ?string $replacement, string $subject, string|false $answer, array $expected): void
    {
        $this->assertSame($answer, null === $replacement ? @preg_match($pattern, $subject) : self::replaced($pattern, $replacement, $subject));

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
     * A replacement a pattern the code may choose defines the group of is
     * right there; one no pattern defines it of is named once, against the
     * pattern with the most groups.
     */
    #[Test]
    public function test_a_replacement_given_for_one_of_several_patterns_is_wrong_when_none_defines_its_group(): void
    {
        $this->assertSame(['[]', '[b]'], [self::replaced('/a/', '[$1]', 'a'), self::replaced('/(b)/', '[$1]', 'b')]);
        $this->assertSame(['[]', '[]'], [self::replaced('/a/', '[$2]', 'a'), self::replaced('/(b)/', '[$2]', 'b')]);

        $this->enterProject(['src/a.php' => "<?php\n\nfunction f(\$c, \$s) {\n    \$re = \$c ? '/a/' : '/(b)/';\n    \$s = preg_replace(\$re, '$1', \$s);\n    return preg_replace(\$re, '$2', \$s);\n}\n"]);

        [, $stdout] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json']);

        $results = JsonContract::asArray(JsonContract::decodeDocument($stdout)['results'] ?? null);
        $this->assertCount(1, $results, $stdout);
        $issues = JsonContract::asArray(JsonContract::asArray($results[0])['issues']);
        $this->assertCount(1, $issues);
        $this->assertSame([6, 'Replacement reference $2 names group 2, but /(b)/ has 1 capturing group: preg_replace() substitutes an empty string.'], [JsonContract::asArray($issues[0])['line'], JsonContract::asArray($issues[0])['message']]);
    }

    /**
     * The code chooses the text with the pattern, in the branch that reads
     * it: each call is right with one of the texts.
     */
    #[Test]
    public function test_a_replacement_chosen_with_its_pattern_is_left_alone(): void
    {
        $this->assertSame(['a-b', 'a'], [self::replaced('/(a)(b)/', '$1-$2', 'ab'), self::replaced('/(a)/', '$1', 'a')]);

        $this->enterProject(['src/a.php' => "<?php\n\nfunction f(\$c, \$s) {\n    \$r = \$c ? '\$1-\$2' : '\$1';\n    if (\$c) {\n        return preg_replace('/(a)(b)/', \$r, \$s);\n    }\n\n    return preg_replace('/(a)/', \$r, \$s);\n}\n"]);

        [$exitCode, $stdout] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json']);

        $this->assertSame([], self::issueIds($stdout));
        $this->assertSame(0, $exitCode);
    }

    /**
     * A comment longer than what PCRE takes in one search is read all the
     * same, with the JIT and without, and hides nothing of the other files.
     */
    #[Test]
    public function test_a_comment_on_one_long_line_leaves_the_run_whole(): void
    {
        $this->assertFalse(EngineProbe::compiles('/(/'));

        $this->enterProject([
            'src/a.php' => "<?php\nfunction f(\$q, \$s) {\n    /* @param string \$a ".str_repeat('x', 1_200_000)." */\n    return preg_match('/' . preg_quote(\$q) . '/', \$s);\n}\n",
            'src/b.php' => "<?php\npreg_match('/(/', '');\n",
        ]);

        foreach (['pcre.jit=1', 'pcre.jit=0'] as $setting) {
            [$exitCode, $stdout, $stderr] = $this->runRegexProcess(['lint', 'src', '--jobs=1', '--format=json'], [$setting]);

            $this->assertSame(['regex.lint.quote.missingDelimiter', 'regex.group.unclosed'], self::issueIds($stdout), $setting.$stderr);
            $this->assertSame(1, $exitCode);
        }
    }

    /**
     * PHP leaves "${y}" in the result whichever pattern runs, and the group
     * is named by one of them alone, the one with fewer groups. A name no
     * pattern gives a group is the text it looks like.
     */
    #[Test]
    public function test_a_name_one_of_several_patterns_gives_a_group_is_reported_once(): void
    {
        foreach (['${y}', '$y'] as $name) {
            $this->assertSame([$name.'b', $name], [self::replaced('/(?<y>a)/', $name, 'ab'), self::replaced('/(a)(b)/', $name, 'ab')]);
        }

        $this->assertSame('HOST=${HOST}', preg_replace('/^HOST=.*$/m', 'HOST=${HOST}', 'HOST=a'));

        $this->enterProject(['src/a.php' => "<?php\n\nfunction f(\$c, \$t) {\n    \$t = preg_replace(\$c ? '/(?<y>a)/' : '/(a)(b)/', '\${y}', \$t);\n    \$t = preg_replace(\$c ? '/(a)(b)/' : '/(?<y>a)/', '\$y', \$t);\n    return preg_replace('/^HOST=.*\$/m', 'HOST=\${HOST}', \$t);\n}\n"]);

        [, $stdout] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json']);

        $found = [];
        foreach (JsonContract::asArray(JsonContract::decodeDocument($stdout)['results'] ?? null) as $result) {
            foreach (JsonContract::asArray(JsonContract::asArray($result)['issues']) as $issue) {
                $issue = JsonContract::asArray($issue);
                $found[] = [$issue['line'], $issue['message'], $issue['hint']];
            }
        }
        $this->assertSame([
            [4, 'Replacement text ${y} is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${1}, the number of the group "y".'],
            [5, 'Replacement text $y is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.', 'Write ${1}, the number of the group "y".'],
        ], $found);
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
        $this->assertStringContainsString('found 1 patterns', $stdout.$stderr);
    }

    /**
     * The facts of the calls cross from a worker to the run that reads them.
     */
    #[Test]
    public function test_two_processes_report_what_one_does(): void
    {
        $code = "<?php\n\nfunction f(\$q, \$s) {\n    preg_match('/^' . preg_quote(\$q) . '$/', \$s);\n    return preg_replace('/(a)/', '$2', \$s);\n}\n";
        $this->enterProject(['src/a.php' => $code, 'src/b.php' => $code]);

        [, $alone] = $this->runRegex(['lint', 'src', '--jobs=1', '--format=json']);
        [, $together] = $this->runRegex(['lint', 'src', '--jobs=2', '--format=json']);

        $this->assertSame(['regex.lint.quote.missingDelimiter', 'regex.lint.replacement.undefinedGroup', 'regex.lint.quote.missingDelimiter', 'regex.lint.replacement.undefinedGroup'], self::issueIds($alone));
        $this->assertSame(JsonContract::decodeDocument($alone)['results'], JsonContract::decodeDocument($together)['results']);
    }

    /**
     * @return list<array{start: array{int, int}, fingerprint: string}>
     */
    private function sarifResults(): array
    {
        [, $stdout] = $this->runRegex(['lint', '.', '--jobs=1', '--format=sarif']);
        $results = [];
        $run = JsonContract::asArray(JsonContract::asArray(JsonContract::asArray(json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR))['runs'])[0]);
        foreach (JsonContract::asArray($run['results']) as $result) {
            $result = JsonContract::asArray($result);
            $location = JsonContract::asArray(JsonContract::asArray($result['locations'])[0]);
            $region = JsonContract::asArray(JsonContract::asArray($location['physicalLocation'])['region']);
            $fingerprint = JsonContract::asArray($result['partialFingerprints'])['phpRegexFinding/v1'];
            $this->assertIsInt($region['startLine']);
            $this->assertIsInt($region['startColumn']);
            $this->assertIsString($fingerprint);
            $results[] = ['start' => [$region['startLine'], $region['startColumn']], 'fingerprint' => $fingerprint];
        }

        return $results;
    }

    /**
     * What PHP makes of a replacement; the mistake is meant.
     */
    private static function replaced(string $pattern, string $replacement, string $subject): ?string
    {
        return preg_replace($pattern, $replacement, $subject);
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
