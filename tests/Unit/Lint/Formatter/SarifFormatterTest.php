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

namespace PHPRegex\Tests\Unit\Lint\Formatter;

use PHPRegex\Linter\Formatter\FindingFingerprints;
use PHPRegex\Linter\Formatter\SarifFormatter;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\LintIssueFixtures;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The SARIF 2.1.0 report, with what GitHub code scanning reads of it: the
 * rules, one result per finding, the place of each in the file and what
 * names it from one run to the next.
 *
 * @phpstan-import-type LintResult from LintReport
 */
final class SarifFormatterTest extends TestCase
{
    use TemporaryProject;

    #[Test]
    public function test_a_report_with_no_finding_is_one_run_with_no_result(): void
    {
        $output = (new SarifFormatter('2.0.0'))->format(self::report());
        $document = JsonContract::decodeDocument($output);

        $this->assertSame('2.1.0', $document['version'] ?? null);
        $this->assertSame('https://json.schemastore.org/sarif-2.1.0.json', $document['$schema'] ?? null);
        $this->assertCount(1, JsonContract::asArray($document['runs'] ?? null));

        $run = self::sarifRun($output);
        $this->assertSame([], $run['results'] ?? null, 'An empty list closes the alerts of the last run.');
        $this->assertSame('utf16CodeUnits', $run['columnKind'] ?? null);
        $this->assertSame([['executionSuccessful' => true]], $run['invocations'] ?? null);
        $this->assertSame(['%SRCROOT%'], array_keys(JsonContract::asArray($run['originalUriBaseIds'] ?? null)));

        $driver = self::driver($run);
        $this->assertSame('PHPRegex', $driver['name'] ?? null);
        $this->assertSame('2.0.0', $driver['semanticVersion'] ?? null);
        $this->assertSame('https://php-regex.com/', $driver['informationUri'] ?? null);
    }

    #[Test]
    public function test_the_version_is_left_out_when_it_is_not_given(): void
    {
        $this->assertArrayNotHasKey('semanticVersion', self::driver(self::sarifRun((new SarifFormatter())->format(self::report()))));
    }

    /**
     * GitHub shows a rule by the texts of its descriptor, and refuses an
     * empty one or one past 1,024 characters.
     */
    #[Test]
    public function test_the_rules_are_the_whole_catalogue_whatever_the_run_found(): void
    {
        $rules = self::rules(self::sarifRun((new SarifFormatter())->format(self::report())));

        $this->assertSame([...array_keys(RuleCatalog::docsUrls()), 'regex.optimization'], array_keys($rules));
        foreach ($rules as $id => $rule) {
            foreach (['shortDescription', 'fullDescription', 'help'] as $key) {
                $text = JsonContract::asArray($rule[$key] ?? null)['text'] ?? null;
                $this->assertIsString($text, $id.' '.$key);
                $this->assertNotSame('', $text, $id.' '.$key);
                $this->assertLessThanOrEqual(1024, \strlen($text), $id.' '.$key);
            }
            $this->assertSame(RuleCatalog::docsUrl($id), $rule['helpUri'] ?? null, $id);
        }

        $nested = $rules['regex.lint.quantifier.nested'];
        $this->assertSame(['text' => RuleCatalog::description('regex.lint.quantifier.nested')], $nested['shortDescription'] ?? null);
        $this->assertArrayNotHasKey('properties', $nested);
        $this->assertSame(['tags' => ['security']], $rules['regex.lint.redos']['properties'] ?? null);
        $this->assertSame(['tags' => ['security']], $rules['regex.lint.redos.search']['properties'] ?? null);
    }

    /**
     * The texts of a rule are messages as those of the results are: a
     * single brace would name an argument.
     */
    #[Test]
    public function test_the_braces_of_the_text_of_a_rule_are_doubled(): void
    {
        $rules = self::rules(self::sarifRun((new SarifFormatter())->format(self::report())));

        $this->assertSame('Warn about useless quantifiers like {1}.', RuleCatalog::description('regex.lint.quantifier.useless'));
        $rule = $rules['regex.lint.quantifier.useless'];
        $this->assertSame(['text' => 'Warn about useless quantifiers like {{1}}.'], $rule['shortDescription'] ?? null);
        $this->assertSame(['text' => 'Warn about useless quantifiers like {{1}}.'], $rule['fullDescription'] ?? null);
        $this->assertStringStartsWith("Warn about useless quantifiers like {{1}}.\nRead more: ", self::text($rule['help'] ?? null));
    }

    /**
     * An error code of a pattern that does not compile is no rule of the
     * catalogue: its descriptor comes with the first result that uses it.
     */
    #[Test]
    public function test_an_error_code_of_the_results_is_described_once_after_the_catalogue(): void
    {
        $result = self::linted('a.php', 1, '/a**/', [LintIssueFixtures::invalid(), LintIssueFixtures::invalid()]);
        $rules = self::rules(self::sarifRun((new SarifFormatter())->format(self::report($result))));

        $this->assertSame([...array_keys(RuleCatalog::docsUrls()), 'regex.optimization', LintIssueFixtures::INVALID_CODE], array_keys($rules));
        $descriptor = $rules[LintIssueFixtures::INVALID_CODE];
        $this->assertSame('https://php-regex.com/reference/diagnostics/#error-codes', $descriptor['helpUri'] ?? null);
        $this->assertStringContainsString('does not compile', self::text($descriptor['shortDescription'] ?? null));
    }

    /**
     * A pattern past a limit of the library may well compile: its rule does
     * not say that it does not.
     */
    #[Test]
    public function test_a_limit_of_the_library_is_not_described_as_a_pattern_that_does_not_compile(): void
    {
        $validation = RegexParser::create(['cache' => null, 'max_pattern_length' => 2])->validate('/abc/');
        $this->assertSame(1, preg_match('/abc/', 'abc'));
        $code = $validation->errorCode?->value;
        $this->assertIsString($code);

        $result = self::linted('a.php', 1, '/abc/', [new LintIssue(LintSeverity::Warning, 'Not analyzed: too long.', 'a.php', 1, validation: $validation)]);
        $rules = self::rules(self::sarifRun((new SarifFormatter())->format(self::report($result))));

        $this->assertStringContainsString('was not judged', self::text($rules[$code]['shortDescription'] ?? null));
    }

    /**
     * @return iterable<string, array{severity: LintSeverity, level: string}>
     */
    public static function provideLevels(): iterable
    {
        yield 'critical' => ['severity' => LintSeverity::Critical, 'level' => 'error'];
        yield 'error' => ['severity' => LintSeverity::Error, 'level' => 'error'];
        yield 'warning' => ['severity' => LintSeverity::Warning, 'level' => 'warning'];
        yield 'style' => ['severity' => LintSeverity::Style, 'level' => 'note'];
        yield 'perf' => ['severity' => LintSeverity::Perf, 'level' => 'note'];
        yield 'info' => ['severity' => LintSeverity::Info, 'level' => 'note'];
    }

    #[Test]
    #[DataProvider('provideLevels')]
    public function test_a_result_gives_the_level_of_the_finding(LintSeverity $severity, string $level): void
    {
        $result = self::linted('a.php', 1, '/a/', [LintIssueFixtures::finding($severity, 'Message', 'regex.lint.quantifier.nested')]);
        $results = self::results((new SarifFormatter())->format(self::report($result)));

        $this->assertSame([$level], array_column($results, 'level'));
        $this->assertSame(['regex.lint.quantifier.nested'], array_column($results, 'ruleId'));
    }

    /**
     * The message says what the other reports say, but for the link, which
     * the rule holds. A brace is doubled: SARIF reads "{1}" as the second
     * argument of the message.
     */
    #[Test]
    public function test_the_message_holds_the_location_the_snippet_and_the_suggestion(): void
    {
        $refused = LintIssueFixtures::invalid('Invalid pattern');
        $result = ['location' => 'in route "home"'] + self::linted('a.php', 1, '/a{1}/', [
            $refused,
            LintIssueFixtures::finding(LintSeverity::Warning, 'Useless quantifier {1}.', 'regex.lint.quantifier.useless', 'Write "a" for "a{1}".'),
        ]);
        [$invalid, $useless] = self::results((new SarifFormatter())->format(self::report($result)));

        // Where the caret stands, each release of PCRE2 says.
        $snippet = $refused->validation?->caretSnippet;
        $this->assertNotNull($snippet);
        $this->assertMatchesRegularExpression('/^Line 1: a\*\*\n +\^$/D', $snippet);
        $this->assertSame("Invalid pattern\nLocation: in route \"home\"\n".$snippet."\nSuggestion: ".LintIssueFixtures::INVALID_HINT, self::text($invalid['message'] ?? null));
        $this->assertSame("Useless quantifier {{1}}.\nLocation: in route \"home\"\nSuggestion: Write \"a\" for \"a{{1}}\".", self::text($useless['message'] ?? null));
    }

    #[Test]
    public function test_an_optimization_is_a_note_with_the_rewrite(): void
    {
        $result = self::linted('a.php', 3, '/[0-9]/', []);
        $result['optimizations'] = [['file' => 'a.php', 'line' => 3, 'optimization' => new OptimizationResult('/[0-9]/', '/\d/', ['shorthand']), 'savings' => 3]];
        $results = self::results((new SarifFormatter())->format(self::report($result)));

        $this->assertCount(1, $results);
        $this->assertSame('regex.optimization', $results[0]['ruleId'] ?? null);
        $this->assertSame('note', $results[0]['level'] ?? null);
        $this->assertSame("Optimization available (saves 3 chars).\nSuggestion: /\\d/", self::text($results[0]['message'] ?? null));
    }

    /**
     * @return iterable<string, array{line: string, column: int, startColumn: int, endColumn: int}>
     */
    public static function provideColumns(): iterable
    {
        // The column is the byte the literal starts on, counted from 1.
        yield 'ASCII' => ['line' => "preg_match('/a/', \$s);", 'column' => 12, 'startColumn' => 12, 'endColumn' => 23];
        yield 'after a character of two bytes, one code unit' => ['line' => "f('é', '/a/');", 'column' => 9, 'startColumn' => 8, 'endColumn' => 15];
        yield 'after a character of three bytes, one code unit' => ['line' => "f('€', '/a/');", 'column' => 10, 'startColumn' => 8, 'endColumn' => 15];
        yield 'after a character of four bytes, two code units' => ['line' => "f('🚀', '/a/');", 'column' => 11, 'startColumn' => 9, 'endColumn' => 16];
        yield 'before a character of four bytes' => ['line' => "f('/a/', '🚀');", 'column' => 3, 'startColumn' => 3, 'endColumn' => 16];
    }

    /**
     * SARIF counts the columns in characters, in UTF-16 code units here, as
     * GitHub and the editors do; the finding holds a byte.
     */
    #[Test]
    #[DataProvider('provideColumns')]
    public function test_the_region_runs_from_the_literal_to_the_end_of_its_line(string $line, int $column, int $startColumn, int $endColumn): void
    {
        foreach (["\n", "\r\n"] as $newline) {
            $this->enterProject(['src/a.php' => '<?php'.$newline.'// é🚀'.$newline.$line.$newline.'// é']);

            $this->assertSame(
                ['startLine' => 3, 'startColumn' => $startColumn, 'endLine' => 3, 'endColumn' => $endColumn],
                self::region(self::placed('src/a.php', 3, $column)),
            );
        }
    }

    #[Test]
    public function test_the_region_of_the_last_line_of_a_file_needs_no_newline(): void
    {
        $this->enterProject(['a.php' => "<?php f('/a/');"]);

        $this->assertSame(['startLine' => 1, 'startColumn' => 9, 'endLine' => 1, 'endColumn' => 16], self::region(self::placed('a.php', 1, 9)));
    }

    /**
     * The specification leaves a byte order mark out of the columns.
     */
    #[Test]
    public function test_a_byte_order_mark_is_no_column(): void
    {
        $this->enterProject(['a.php' => "\xEF\xBB\xBF<?php f('/a/');"]);

        $this->assertSame(['startLine' => 1, 'startColumn' => 9, 'endLine' => 1, 'endColumn' => 16], self::region(self::placed('a.php', 1, 12)));
    }

    /**
     * A column that cannot be counted in characters is left out: a viewer
     * then marks the whole line.
     */
    #[Test]
    public function test_a_column_that_is_not_known_in_characters_is_left_out(): void
    {
        $this->enterProject([
            'latin1.php' => "<?php\nf('\xE9', '/a/');\n",
            'short.php' => "<?php\nf();\n",
            // PHP counts a line at each lone carriage return, the column of a
            // finding does not start again there.
            'classic.php' => "<?php\rf();\n  f('/a/');\n",
        ]);

        $this->assertSame(['startLine' => 2], self::region(self::placed('latin1.php', 2, 8)), 'A line that is no UTF-8.');
        $this->assertSame(['startLine' => 2], self::region(self::placed('classic.php', 2, 5)), 'A file with a lone carriage return.');
        $this->assertSame(['startLine' => 2], self::region(self::placed('gone.php', 2, 8)), 'A file that is gone.');
        $this->assertSame(['startLine' => 2], self::region(self::placed('short.php', 2, 8)), 'A file that changed since.');
        $this->assertSame(['startLine' => 2], self::region(self::placed('short.php', 2, null)), 'A finding with no column.');
        $this->assertSame(['startLine' => 1], self::region(self::placed('Symfony routes', -4, null)), 'A finding with no line.');
    }

    /**
     * A column counted in bytes that falls inside a character is none of
     * the line, a file that changed since.
     */
    #[Test]
    public function test_a_column_inside_a_character_is_left_out(): void
    {
        $this->enterProject(['a.php' => "<?php\n'é';\n"]);

        $this->assertSame(['startLine' => 2, 'startColumn' => 2, 'endLine' => 2, 'endColumn' => 5], self::region(self::placed('a.php', 2, 2)));
        $this->assertSame(['startLine' => 2], self::region(self::placed('a.php', 2, 3)));
        $this->assertSame(['startLine' => 2, 'startColumn' => 3, 'endLine' => 2, 'endColumn' => 5], self::region(self::placed('a.php', 2, 4)));
    }

    /**
     * Each finding of a line is placed from the one before it, whatever
     * order they come in: a line read again for each of them made the report
     * of 16,000 patterns written on one line twenty times as long as that of
     * the same patterns on a line each.
     */
    #[Test]
    public function test_the_findings_of_one_line_are_placed_without_reading_it_again(): void
    {
        $count = 4000;
        $call = "f('/é/'); ";
        $this->enterProject(['one.php' => '<?php '.str_repeat($call, $count), 'many.php' => '<?php '.str_repeat($call."\n", $count)]);

        $one = $many = [];
        for ($i = 0; $i < $count; $i++) {
            $one[] = self::placed('one.php', 1, 9 + $i * \strlen($call));
            $many[] = self::placed('many.php', $i + 1, 0 === $i ? 9 : 3);
        }

        $seconds = CpuClock::leastInTurn([
            'many' => static function () use ($many): void {
                (new SarifFormatter())->format(self::report(...$many));
            },
            'one' => static function () use ($one): void {
                (new SarifFormatter())->format(self::report(...$one));
            },
        ]);
        $this->assertLessThan(6 * $seconds['many'], $seconds['one'], \sprintf('%.4f s on one line, %.4f s on a line each.', $seconds['one'], $seconds['many']));

        // "é" is two bytes, one code unit.
        $end = 7 + $count * 10;
        $columns = static fn (int ...$places): array => array_map(
            static fn (array $result): mixed => self::physical($result)['region'] ?? null,
            self::results((new SarifFormatter())->format(self::report(...array_map(static fn (int $i): array => $one[$i], $places)))),
        );
        $expected = static fn (int ...$places): array => array_map(static fn (int $i): array => ['startLine' => 1, 'startColumn' => 9 + 10 * $i, 'endLine' => 1, 'endColumn' => $end], $places);
        $this->assertSame($expected(0, 1, 3999), $columns(0, 1, 3999));
        $this->assertSame($expected(2000, 7, 7, 3998), $columns(2000, 7, 7, 3998), 'In another order.');
    }

    /**
     * The entry of a baseline that matches nothing any more keeps the line
     * it was written for: past the end of a file that got shorter, the last
     * line is marked, as GitHub asks for a line of the file in each result.
     */
    #[Test]
    #[DataProvider('provideShorterFiles')]
    public function test_a_line_past_the_end_of_its_file_marks_the_last_one(string $code, int $lines): void
    {
        $this->enterProject(['a.php' => $code]);

        $this->assertSame(['startLine' => $lines], self::region(self::placed('a.php', $lines, null)));
        foreach ([$lines + 1, $lines + 7] as $past) {
            $this->assertSame(['startLine' => $lines], self::region(self::placed('a.php', $past, null)));
            $this->assertSame(['startLine' => $lines], self::region(self::placed('a.php', $past, 1)), 'The column is one of the line that is gone.');
        }
    }

    /**
     * @return iterable<string, array{code: string, lines: int}>
     */
    public static function provideShorterFiles(): iterable
    {
        yield 'with a newline at the end' => ['code' => "<?php\nf();\n", 'lines' => 2];
        yield 'without one' => ['code' => "<?php\nf();", 'lines' => 2];
        yield 'with the newlines of Windows' => ['code' => "<?php\r\nf();\r\n", 'lines' => 2];
        yield 'with lone carriage returns, which PHP counts' => ['code' => "<?php\rf();\r", 'lines' => 2];
        yield 'empty' => ['code' => '', 'lines' => 1];
    }

    /**
     * PHP ends a line at each of the three, a lone carriage return
     * included, which a reader of the report leaves out unless told.
     */
    #[Test]
    public function test_the_report_says_which_newlines_it_counts(): void
    {
        $this->assertSame(["\r\n", "\n", "\r"], self::sarifRun((new SarifFormatter())->format(self::report()))['newlineSequences'] ?? null);
        $this->assertSame([3, 4], array_column(array_filter(token_get_all("<?php\r\nf();\r'a';\n'b';"), static fn (array|string $token): bool => \is_array($token) && \T_CONSTANT_ENCAPSED_STRING === $token[0]), 2));
    }

    /**
     * @return iterable<string, array{file: string, expected: array<string, string>}>
     */
    public static function provideFiles(): iterable
    {
        yield 'under the directory' => ['file' => 'src/a.php', 'expected' => ['uri' => 'src/a.php', 'uriBaseId' => '%SRCROOT%']];
        yield 'with characters a URI reserves' => ['file' => 'src/a b#c%20?d:e.php', 'expected' => ['uri' => 'src/a%20b%23c%2520%3Fd%3Ae.php', 'uriBaseId' => '%SRCROOT%']];
        yield 'with a character past ASCII' => ['file' => 'src/é.php', 'expected' => ['uri' => 'src/%C3%A9.php', 'uriBaseId' => '%SRCROOT%']];
        yield 'with a byte that is no UTF-8' => ['file' => "src/\xE9.php", 'expected' => ['uri' => 'src/%E9.php', 'uriBaseId' => '%SRCROOT%']];
        yield 'outside the directory' => ['file' => '/opt/lib a/b.php', 'expected' => ['uri' => 'file:///opt/lib%20a/b.php']];
        yield 'on another drive' => ['file' => 'D:/lib a/b.php', 'expected' => ['uri' => 'file:///D:/lib%20a/b.php']];
        yield 'behind a stream wrapper' => ['file' => 'phar:///opt/a b.phar/c.php', 'expected' => ['uri' => 'phar:///opt/a%20b.phar/c.php']];
    }

    /**
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('provideFiles')]
    public function test_a_file_is_named_by_a_uri(string $file, array $expected): void
    {
        $results = self::results((new SarifFormatter())->format(self::report(self::placed($file, 1, null))));

        $this->assertSame($expected, self::physical($results[0])['artifactLocation'] ?? null);
    }

    #[Test]
    public function test_a_finding_without_a_code_is_named_as_the_other_reports_name_it(): void
    {
        $results = self::results((new SarifFormatter())->format(self::report(self::linted('a.php', 1, '/a/', [LintIssueFixtures::finding(LintSeverity::Error, 'Refused.')]))));

        $this->assertSame(['regex.pcre.runtime'], array_column($results, 'ruleId'));
    }

    #[Test]
    public function test_each_finding_has_its_fingerprint(): void
    {
        $issue = LintIssueFixtures::finding(LintSeverity::Warning, 'One', 'regex.lint.x');
        $result = self::linted('a.php', 1, '/a/', [$issue, $issue]);
        $fingerprints = new FindingFingerprints();

        $this->assertSame([
            ['phpRegexFinding/v1' => $fingerprints->next('regex.lint.x', $result)],
            ['phpRegexFinding/v1' => $fingerprints->next('regex.lint.x', $result)],
        ], array_column(self::results((new SarifFormatter())->format(self::report($result))), 'partialFingerprints'));
    }

    /**
     * What a finding quotes is written as the JSON report writes it, a byte
     * that is no part of a UTF-8 character "\xHH".
     */
    #[Test]
    public function test_a_byte_that_is_no_utf8_is_spelled(): void
    {
        $result = self::linted('a.php', 1, "/\xE9/", [LintIssueFixtures::finding(LintSeverity::Warning, "The byte \xE9 and é.", 'regex.lint.x')]);
        $results = self::results((new SarifFormatter())->format(self::report($result)));

        $this->assertSame('The byte \xE9 and é.', self::text($results[0]['message'] ?? null));
    }

    /**
     * The caret of a snippet stands under the character it names once the
     * bytes before it are spelled and the braces read back as one, as in
     * the JSON report.
     */
    #[Test]
    public function test_the_caret_of_a_snippet_holds_with_braces_and_a_byte_that_is_no_utf8(): void
    {
        $snippet = "Line 1: a{2}b{3}\xE9(\n".str_repeat(' ', 18).'^';
        $result = self::linted('a.php', 1, "/a{2}b{3}\xE9(/", [LintIssueFixtures::finding(LintSeverity::Warning, $snippet, 'regex.lint.x')]);
        $text = self::text(self::results((new SarifFormatter())->format(self::report($result)))[0]['message'] ?? null);

        $this->assertSame("Line 1: a{{2}}b{{3}}\\xE9(\n".str_repeat(' ', 21).'^', $text);
        $this->assertSame(JsonDocument::spellInvalidBytes($snippet), strtr($text, ['{{' => '{', '}}' => '}']));
    }

    /**
     * A run that stopped found nothing out: with "results" left out, GitHub
     * keeps the alerts of the last run, which an empty list would close.
     */
    #[Test]
    public function test_a_failed_run_is_a_failed_invocation_with_no_results(): void
    {
        $project = $this->enterProject(['var/a.php' => '<?php']);

        $run = self::sarifRun((new SarifFormatter('2.0.0'))->formatError('The directory "{x}" cannot be read.', 'collect', './var'));
        $this->assertArrayNotHasKey('results', $run);
        $this->assertSame('2.0.0', self::driver($run)['semanticVersion'] ?? null);
        $this->assertSame([[
            'executionSuccessful' => false,
            'toolExecutionNotifications' => [[
                'level' => 'error',
                'message' => ['text' => 'The directory "{{x}}" cannot be read.'],
                'locations' => [['physicalLocation' => ['artifactLocation' => ['uri' => 'var', 'uriBaseId' => '%SRCROOT%']]]],
            ]],
        ]], $run['invocations'] ?? null);

        foreach (['.', $project] as $directory) {
            $run = self::sarifRun((new SarifFormatter())->formatError('Cannot be read.', 'collect', $directory));
            $this->assertSame([[
                'executionSuccessful' => false,
                'toolExecutionNotifications' => [[
                    'level' => 'error',
                    'message' => ['text' => 'Cannot be read.'],
                    'locations' => [['physicalLocation' => ['artifactLocation' => ['uri' => '.', 'uriBaseId' => '%SRCROOT%']]]],
                ]],
            ]], $run['invocations'] ?? null, 'The directory of the run, which the report does not name.');
        }

        $run = self::sarifRun((new SarifFormatter())->formatError('Unknown key.', 'config', $project.'/regex.json'));
        $this->assertSame([[
            'executionSuccessful' => false,
            'toolConfigurationNotifications' => [[
                'level' => 'error',
                'message' => ['text' => 'Unknown key.'],
                'locations' => [['physicalLocation' => ['artifactLocation' => ['uri' => 'regex.json', 'uriBaseId' => '%SRCROOT%']]]],
            ]],
        ]], $run['invocations'] ?? null);

        $run = self::sarifRun((new SarifFormatter())->formatError('Unknown option.', 'usage'));
        $this->assertSame([[
            'executionSuccessful' => false,
            'toolConfigurationNotifications' => [['level' => 'error', 'message' => ['text' => 'Unknown option.']]],
        ]], $run['invocations'] ?? null);
    }

    /**
     * @param LintResult ...$results
     */
    private static function report(array ...$results): LintReport
    {
        return new LintReport(array_values($results), ['errors' => 0, 'warnings' => 0, 'optimizations' => 0]);
    }

    /**
     * @param list<LintIssue> $issues
     *
     * @return LintResult
     */
    private static function linted(string $file, int $line, ?string $pattern, array $issues, ?string $expression = null): array
    {
        return ['file' => $file, 'line' => $line, 'pattern' => $pattern, 'issues' => $issues, 'optimizations' => [], 'expression' => $expression];
    }

    /**
     * @return LintResult
     */
    private static function placed(string $file, int $line, ?int $column): array
    {
        return ['column' => $column] + self::linted($file, $line, '/a/', [LintIssueFixtures::finding(LintSeverity::Warning, 'Message', 'regex.lint.x')]);
    }

    /**
     * @param LintResult $result
     *
     * @return array<mixed>
     */
    private static function region(array $result): array
    {
        return JsonContract::asArray(self::physical(self::results((new SarifFormatter())->format(self::report($result)))[0])['region'] ?? null);
    }

    /**
     * @param array<mixed> $result
     *
     * @return array<mixed>
     */
    private static function physical(array $result): array
    {
        $locations = JsonContract::asArray($result['locations'] ?? null);
        self::assertCount(1, $locations);

        return JsonContract::asArray(JsonContract::asArray($locations[0] ?? null)['physicalLocation'] ?? null);
    }

    private static function text(mixed $message): string
    {
        $text = JsonContract::asArray($message)['text'] ?? null;
        self::assertIsString($text);

        return $text;
    }

    /**
     * @return array<mixed>
     */
    private static function sarifRun(string $output): array
    {
        return JsonContract::asArray(JsonContract::asArray(JsonContract::decodeDocument($output)['runs'] ?? null)[0] ?? null);
    }

    /**
     * @param array<mixed> $run
     *
     * @return array<mixed>
     */
    private static function driver(array $run): array
    {
        return JsonContract::asArray(JsonContract::asArray($run['tool'] ?? null)['driver'] ?? null);
    }

    /**
     * @param array<mixed> $run
     *
     * @return array<string, array<mixed>> by identifier
     */
    private static function rules(array $run): array
    {
        $rules = [];
        foreach (JsonContract::asArray(self::driver($run)['rules'] ?? null) as $rule) {
            $rule = JsonContract::asArray($rule);
            self::assertIsString($rule['id'] ?? null);
            self::assertArrayNotHasKey($rule['id'], $rules, 'A rule is described once.');
            $rules[$rule['id']] = $rule;
        }

        return $rules;
    }

    /**
     * @return list<array<mixed>>
     */
    private static function results(string $output): array
    {
        return array_map(static fn (mixed $result): array => JsonContract::asArray($result), array_values(JsonContract::asArray(self::sarifRun($output)['results'] ?? null)));
    }
}
