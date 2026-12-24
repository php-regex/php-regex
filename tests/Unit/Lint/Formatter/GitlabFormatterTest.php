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

use PHPRegex\Linter\Formatter\GitlabFormatter;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\LintIssueFixtures;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The GitLab Code Quality report: a JSON array, one entry per finding, with
 * the keys GitLab reads and no other.
 *
 * @phpstan-import-type LintResult from LintReport
 */
final class GitlabFormatterTest extends TestCase
{
    use TemporaryProject;

    /**
     * GitLab refuses a report that starts with a byte order mark, or that
     * is no array.
     */
    #[Test]
    public function test_a_report_with_no_finding_is_an_empty_array(): void
    {
        $this->assertSame("[]\n", (new GitlabFormatter())->format(self::report()));
    }

    #[Test]
    public function test_a_finding_is_an_entry_with_the_keys_gitlab_reads(): void
    {
        $entries = self::entries(self::linted('src/a.php', 12, '/a**/', [LintIssueFixtures::invalid('Invalid pattern')]));

        $this->assertCount(1, $entries);
        $this->assertSame(['description', 'check_name', 'fingerprint', 'severity', 'location'], array_keys($entries[0]));
        $this->assertSame(LintIssueFixtures::INVALID_CODE, $entries[0]['check_name']);
        $this->assertSame(['path' => 'src/a.php', 'lines' => ['begin' => 12]], $entries[0]['location']);
        $this->assertIsString($entries[0]['fingerprint']);
        $this->assertNotSame('', $entries[0]['fingerprint']);
    }

    /**
     * GitLab shows the description as one paragraph, which would run the
     * two lines of a snippet together: it holds none.
     */
    #[Test]
    public function test_the_description_holds_the_location_the_suggestion_and_the_link_but_no_snippet(): void
    {
        $entries = self::entries(['location' => 'in route "home"'] + self::linted('a.php', 1, '/a{1}/', [
            LintIssueFixtures::invalid('Invalid pattern'),
            LintIssueFixtures::finding(LintSeverity::Warning, 'Useless quantifier {1}.', 'regex.lint.quantifier.useless', 'Write "a" for "a{1}".'),
        ]));

        $this->assertSame([
            "Invalid pattern\nLocation: in route \"home\"\nSuggestion: ".LintIssueFixtures::INVALID_HINT,
            "Useless quantifier {1}.\nLocation: in route \"home\"\nSuggestion: Write \"a\" for \"a{1}\".\nRead more: https://php-regex.com/reference/rules/useless-quantifier/",
        ], array_column($entries, 'description'));
    }

    /**
     * @return iterable<string, array{severity: LintSeverity, expected: string}>
     */
    public static function provideSeverities(): iterable
    {
        yield 'critical' => ['severity' => LintSeverity::Critical, 'expected' => 'critical'];
        yield 'error' => ['severity' => LintSeverity::Error, 'expected' => 'major'];
        yield 'warning' => ['severity' => LintSeverity::Warning, 'expected' => 'minor'];
        yield 'style' => ['severity' => LintSeverity::Style, 'expected' => 'info'];
        yield 'perf' => ['severity' => LintSeverity::Perf, 'expected' => 'info'];
        yield 'info' => ['severity' => LintSeverity::Info, 'expected' => 'info'];
    }

    #[Test]
    #[DataProvider('provideSeverities')]
    public function test_a_severity_is_one_of_gitlab(LintSeverity $severity, string $expected): void
    {
        $entries = self::entries(self::linted('a.php', 1, '/a/', [LintIssueFixtures::finding($severity, 'Message', 'regex.lint.x')]));

        $this->assertSame([$expected], array_column($entries, 'severity'));
    }

    #[Test]
    public function test_an_optimization_is_an_entry_with_the_rewrite(): void
    {
        $result = self::linted('a.php', 3, '/[0-9]/', []);
        $result['optimizations'] = [['file' => 'a.php', 'line' => 3, 'optimization' => new OptimizationResult('/[0-9]/', '/\d/', ['shorthand']), 'savings' => 3]];
        $entries = self::entries($result);

        $this->assertSame(['regex.optimization'], array_column($entries, 'check_name'));
        $this->assertSame(['info'], array_column($entries, 'severity'));
        $this->assertSame(["Optimization available (saves 3 chars).\nSuggestion: /\\d/"], array_column($entries, 'description'));
    }

    /**
     * GitLab matches a finding of the merge request with one of the target
     * branch by its fingerprint.
     */
    #[Test]
    public function test_a_fingerprint_holds_when_the_line_moves_and_the_message_changes(): void
    {
        $before = self::entries(self::linted('a.php', 3, '/a/', [LintIssueFixtures::finding(LintSeverity::Warning, 'One', 'regex.lint.x')]));
        $after = self::entries(self::linted('a.php', 9, '/a/', [LintIssueFixtures::finding(LintSeverity::Error, 'Two', 'regex.lint.x')]));

        $this->assertCount(1, $before);
        $this->assertSame(array_column($before, 'fingerprint'), array_column($after, 'fingerprint'));
    }

    /**
     * GitLab shows the findings of one fingerprint as one.
     */
    #[Test]
    public function test_a_fingerprint_is_unique_in_its_report(): void
    {
        $issue = LintIssueFixtures::finding(LintSeverity::Warning, 'One', 'regex.lint.x');
        $fingerprints = array_column(self::entries(
            self::linted('a.php', 1, '/a/', [$issue, $issue]),
            self::linted('a.php', 2, '/a/', [$issue]),
            self::linted('b.php', 1, '/a/', [$issue]),
            self::linted('a.php', 3, '/b/', [$issue, LintIssueFixtures::finding(LintSeverity::Warning, 'One', 'regex.lint.y')]),
        ), 'fingerprint');

        $this->assertCount(6, $fingerprints);
        $this->assertCount(6, array_flip(array_filter($fingerprints, \is_string(...))));
    }

    /**
     * @return iterable<string, array{file: string, line: int, expected: array{path: string, lines: array{begin: int}}}>
     */
    public static function provideLocations(): iterable
    {
        yield 'a file of the project' => ['file' => 'src/é.php', 'line' => 4, 'expected' => ['path' => 'src/é.php', 'lines' => ['begin' => 4]]];
        yield 'with a "./" GitLab refuses' => ['file' => './src/a.php', 'line' => 4, 'expected' => ['path' => 'src/a.php', 'lines' => ['begin' => 4]]];
        yield 'with a byte that is no UTF-8' => ['file' => "src/\xE9.php", 'line' => 4, 'expected' => ['path' => 'src/\xE9.php', 'lines' => ['begin' => 4]]];
        yield 'with no line' => ['file' => 'Symfony routes', 'line' => -4, 'expected' => ['path' => 'Symfony routes', 'lines' => ['begin' => 1]]];
    }

    /**
     * @param array{path: string, lines: array{begin: int}} $expected
     */
    #[Test]
    #[DataProvider('provideLocations')]
    public function test_a_location_is_a_relative_path_and_a_line(string $file, int $line, array $expected): void
    {
        $entries = self::entries(self::linted($file, $line, '/a/', [LintIssueFixtures::finding(LintSeverity::Warning, 'Message', 'regex.lint.x')]));

        $this->assertSame([$expected], array_column($entries, 'location'));
    }

    /**
     * A run that stopped is a finding of its own: an empty array would say
     * that every finding of the target branch is fixed.
     */
    #[Test]
    public function test_a_failed_run_is_one_blocker(): void
    {
        $project = $this->enterProject(['var/a.php' => '<?php']);

        $entries = self::decode((new GitlabFormatter())->formatError('The directory "x" cannot be read.', $project.'/var'));
        $this->assertCount(1, $entries);
        $this->assertSame(['description', 'check_name', 'fingerprint', 'severity', 'location'], array_keys($entries[0]));
        $this->assertSame('The directory "x" cannot be read.', $entries[0]['description']);
        $this->assertSame('php-regex', $entries[0]['check_name']);
        $this->assertSame('blocker', $entries[0]['severity']);
        $this->assertSame(['path' => 'var', 'lines' => ['begin' => 1]], $entries[0]['location']);
        $this->assertIsString($entries[0]['fingerprint']);
        $this->assertNotSame('', $entries[0]['fingerprint']);

        $entries = self::decode((new GitlabFormatter())->formatError('Unknown option.'));
        $this->assertSame([['path' => '.', 'lines' => ['begin' => 1]]], array_column($entries, 'location'));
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
    private static function linted(string $file, int $line, string $pattern, array $issues): array
    {
        return ['file' => $file, 'line' => $line, 'pattern' => $pattern, 'issues' => $issues, 'optimizations' => []];
    }

    /**
     * @param LintResult ...$results
     *
     * @return list<array<mixed>>
     */
    private static function entries(array ...$results): array
    {
        return self::decode((new GitlabFormatter())->format(self::report(...$results)));
    }

    /**
     * @return list<array<mixed>>
     */
    private static function decode(string $output): array
    {
        $entries = JsonContract::decodeDocument($output);
        self::assertTrue(array_is_list($entries));

        return array_map(static fn (mixed $entry): array => JsonContract::asArray($entry), $entries);
    }
}
