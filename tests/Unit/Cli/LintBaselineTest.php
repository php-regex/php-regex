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

namespace PHPRegex\Tests\Unit\Cli;

use PHPRegex\Cli\Command\LintBaseline;
use PHPRegex\Cli\Exception\CliException;
use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\Diagnostic;
use PHPRegex\Linter\Formatter\JsonFormatter;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintRequest;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\LintStatsCounter;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\Source\PatternSourceCollection;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Tests\Support\ArgumentCarriers;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\TestUtils\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The baseline file as read and written on its own: what it refuses to
 * load, what a filtered result keeps, and the paths it holds when the
 * working directory cannot shorten them.
 *
 * @phpstan-import-type LintResult from LintReport
 * @phpstan-import-type OptimizationEntry from LintReport
 */
final class LintBaselineTest extends TestCase
{
    use PhpUnitForwardCompat;

    private const WRAPPER = 'lint-baseline-unreadable';

    private string $directory = '';

    private string $previousDirectory = '';

    protected function setUp(): void
    {
        $this->previousDirectory = (string) getcwd();
        $this->directory = TemporaryDirectory::create('regex-lint-baseline');
        // The baselines are written there: their files are named from it.
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->previousDirectory);
        if (\in_array(self::WRAPPER, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::WRAPPER);
        }
        if (is_dir($this->directory)) {
            foreach (array_diff(scandir($this->directory) ?: [], ['.', '..']) as $file) {
                unlink($this->directory.'/'.$file);
            }
            rmdir($this->directory);
        }
    }

    /**
     * A file that exists but cannot be read is said so, apart from one
     * that is missing: a stream wrapper stands for it, whoever runs the
     * test.
     */
    #[Test]
    public function test_load_reports_a_baseline_file_it_cannot_read(): void
    {
        $wrapper = new class {
            /**
             * @var resource|null
             */
            public $context;

            /**
             * @return array<string, int>
             */
            public function url_stat(string $path, int $flags): array
            {
                return ['mode' => 0o100644, 'size' => 2];
            }

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                return false;
            }
        };
        $this->assertTrue(stream_wrapper_register(self::WRAPPER, $wrapper::class));
        $file = self::WRAPPER.'://baseline.json';
        $this->assertTrue(is_file($file));

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains('Could not read the baseline file: '.$file);

        LintBaseline::load($file);
    }

    /**
     * A missing file is said missing, apart from one that cannot be read.
     */
    #[Test]
    public function test_load_reports_a_missing_baseline_file(): void
    {
        $file = $this->directory.'/missing.json';

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains('Baseline file not found: '.$file);

        LintBaseline::load($file);
    }

    #[Test]
    #[DataProvider('provideFilesThatAreNoBaseline')]
    public function test_load_rejects_a_file_that_is_no_baseline(string $content): void
    {
        $file = $this->directory.'/baseline.json';
        file_put_contents($file, $content);

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The file %s is not a lint baseline: expected {"version": 1, "issues": [...]}, as written by --generate-baseline.', $file));

        LintBaseline::load($file);
    }

    /**
     * @return iterable<string, array{content: string}>
     */
    public static function provideFilesThatAreNoBaseline(): iterable
    {
        yield '1.x list holding a number' => ['content' => '[1]'];
        yield '1.x entry without a message' => ['content' => '[{"file": "a.php", "line": 3}]'];
        yield '1.x entry without a file' => ['content' => '[{"line": 3, "message": "m"}]'];
        yield '1.x entry whose line is a string' => ['content' => '[{"file": "a.php", "line": "3", "message": "m"}]'];
        yield 'a well-formed 1.x list' => ['content' => '[{"file": "a.php", "line": 3, "message": "Known issue"}]'];
        yield 'an empty 1.x list' => ['content' => '[]'];
        yield 'document without a version' => ['content' => '{"issues": []}'];
        yield 'document whose issues are an object' => ['content' => '{"version": 1, "issues": {}}'];
        yield 'entry holding a number' => ['content' => '{"version": 1, "issues": [1]}'];
        yield 'entry without a line' => ['content' => '{"version": 1, "issues": [{"issue_id": "r", "file": "a.php", "pattern_hash": "h"}]}'];
        yield 'entry without an issue identifier' => ['content' => '{"version": 1, "issues": [{"file": "a.php", "pattern_hash": "h", "line": 3}]}'];
        yield 'entry without a file' => ['content' => '{"version": 1, "issues": [{"issue_id": "r", "pattern_hash": "h", "line": 3}]}'];
        yield 'entry without a pattern hash' => ['content' => '{"version": 1, "issues": [{"issue_id": "r", "file": "a.php", "line": 3}]}'];
    }

    #[Test]
    #[DataProvider('provideOtherVersions')]
    public function test_load_rejects_a_baseline_of_another_version(string $version): void
    {
        $file = $this->directory.'/baseline.json';
        file_put_contents($file, '{"version": '.$version.', "issues": []}');

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The baseline file %s is not of version 1, the one this version reads: regenerate it with --generate-baseline.', $file));

        LintBaseline::load($file);
    }

    /**
     * @return iterable<string, array{version: string}>
     */
    public static function provideOtherVersions(): iterable
    {
        yield 'the version before' => ['version' => '0'];
        yield 'the version after' => ['version' => '2'];
        yield 'the version as a string' => ['version' => '"1"'];
        yield 'no version' => ['version' => 'null'];
    }

    /**
     * Of a result where the baseline knows one issue, the other issue
     * stays, and so do the optimizations of the result, which keeps its
     * column and file offset.
     */
    #[Test]
    public function test_filter_keeps_what_the_baseline_does_not_know_in_a_result(): void
    {
        $known = self::issue('regex.lint.known', 'Known issue', 'error');
        $unknown = self::issue('regex.lint.unknown', 'Unknown issue', 'warning');
        $optimization = ['file' => 'src/a.php', 'line' => 3, 'optimization' => new OptimizationResult('/a+b/', '/a++b/', ['possessive']), 'savings' => 1];

        $baseline = $this->baselineOf(self::report([self::lintResult([$known])]));

        $filtered = $baseline->filter(self::report([
            self::lintResult([$known, $unknown], [$optimization]),
        ]));

        $this->assertSame([self::lintResult([$unknown], [$optimization])], $filtered->results);
        $this->assertSame(['errors' => 0, 'warnings' => 1, 'optimizations' => 1], $filtered->stats);
    }

    /**
     * The files read again with the tokenizer are no issue a baseline can
     * know: their count stays.
     */
    #[Test]
    public function test_filter_keeps_the_parser_fallback_count(): void
    {
        $known = self::issue('regex.lint.known', 'Known issue', 'error');
        $baseline = $this->baselineOf(self::report([self::lintResult([$known])]));
        $results = [self::lintResult([$known])];

        $filtered = $baseline->filter(new LintReport($results, ['parserFallbacks' => 1] + LintStatsCounter::count($results)));

        $this->assertSame([], $filtered->results);
        $this->assertSame(1, $filtered->stats['parserFallbacks'] ?? null);
    }

    /**
     * A report may key its results by file and the issues of a result by
     * anything: the known issue is still the one taken out, and the other
     * results and issues stay.
     */
    #[Test]
    public function test_filter_takes_out_the_known_issue_whatever_the_keys_of_the_report(): void
    {
        $known = self::issue('regex.lint.known', 'Known issue', 'error', 'src/b.php');
        $unknown = self::issue('regex.lint.unknown', 'Unknown issue', 'warning', 'src/b.php');
        $other = self::issue('regex.lint.unknown', 'Unknown issue', 'warning');
        $baseline = $this->baselineOf(self::report([self::lintResult([$known])]));

        $results = [
            'src/a.php' => self::lintResult([$other]),
            'src/b.php' => ['file' => 'src/b.php', 'issues' => [7 => $unknown, 9 => $known]] + self::lintResult([]),
        ];

        $filtered = $baseline->filter(new LintReport($results, LintStatsCounter::count($results)));

        $this->assertSame([
            self::lintResult([$other]),
            ['file' => 'src/b.php', 'issues' => [$unknown]] + self::lintResult([]),
        ], $filtered->results);
    }

    /**
     * A baseline names each file from its own directory, "../" segments
     * included, as PHPStan's does: the baseline moves with the project,
     * and one written under build/ serves a run from the project root.
     */
    #[Test]
    public function test_generate_writes_each_file_from_the_directory_of_the_baseline(): void
    {
        $report = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', 'src/a.php')])]);

        $this->assertSame(['src/a.php'], self::filesOf(LintBaseline::generate($report, 'baseline.json')));
        $this->assertSame(['src/a.php'], self::filesOf(LintBaseline::generate($report, $this->directory.'/baseline.json')));
        $this->assertSame(['../src/a.php'], self::filesOf(LintBaseline::generate($report, 'build/baseline.json')));
        $this->assertSame(['../../src/a.php'], self::filesOf(LintBaseline::generate($report, './build/ci/../ci/baseline.json')));
        $this->assertSame(['a.php'], self::filesOf(LintBaseline::generate($report, 'src/baseline.json')));
        $this->assertSame([basename($this->directory).'/src/a.php'], self::filesOf(LintBaseline::generate($report, '../baseline.json')));
    }

    /**
     * A file on another root than the baseline, a drive of its own, is
     * written absolute, and matched so.
     */
    #[Test]
    public function test_generate_writes_a_file_on_another_root_absolute(): void
    {
        $report = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', 'D:\\app\\a.php')])]);

        $this->assertSame(['D:/app/a.php'], self::filesOf(LintBaseline::generate($report, '/baseline.json')));
        $this->assertSame([], $this->baselineOf($report)->filter($report)->results);
    }

    /**
     * A baseline reads each file from its own directory, whatever the
     * directory the run starts from: written under build/ from the
     * project root, it hides the same issues for a run from src/.
     */
    #[Test]
    public function test_load_reads_each_file_from_the_directory_of_the_baseline(): void
    {
        mkdir($this->directory.'/build');
        mkdir($this->directory.'/src');

        try {
            $atRoot = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', 'src/a.php')])]);
            file_put_contents('build/baseline.json', LintBaseline::generate($atRoot, 'build/baseline.json'));
            $this->assertSame(['../src/a.php'], self::filesOf((string) file_get_contents('build/baseline.json')));
            $this->assertSame([], LintBaseline::load('build/baseline.json')->filter($atRoot)->results);

            chdir('src');
            $inSrc = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', 'a.php')])]);
            $this->assertSame([], LintBaseline::load('../build/baseline.json')->filter($inSrc)->results);
            // Another file of the same name, elsewhere, is not the one baselined.
            $elsewhere = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', 'src/a.php')])]);
            $this->assertCount(1, LintBaseline::load('../build/baseline.json')->filter($elsewhere)->results);
        } finally {
            chdir($this->directory);
            unlink($this->directory.'/build/baseline.json');
            rmdir($this->directory.'/build');
            rmdir($this->directory.'/src');
        }
    }

    /**
     * A baseline read through a stream wrapper has no directory on disk:
     * its files are read from the working directory, as they are written
     * to one.
     */
    #[Test]
    public function test_a_baseline_behind_a_stream_wrapper_names_its_files_from_the_working_directory(): void
    {
        $report = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', 'src/a.php')])]);

        $this->assertSame(['src/a.php'], self::filesOf(LintBaseline::generate($report, 'php://memory')));
    }

    /**
     * With no working directory to read (it was removed), a path is written
     * with its backslashes turned to slashes and nothing taken off. PHP 8.5
     * and older then give no working directory, PHP 8.6 the removed one.
     */
    // Windows keeps a working directory from being removed.
    #[RequiresOperatingSystem('Linux|Darwin')]
    #[Test]
    public function test_generate_keeps_the_path_when_the_working_directory_is_gone(): void
    {
        $gone = $this->directory.'/gone';
        mkdir($gone);
        chdir($gone);
        rmdir($gone);
        $this->assertDirectoryDoesNotExist($gone);

        $report = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', 'C:\\app\\src\\a.php')])]);

        try {
            $generated = LintBaseline::generate($report, 'baseline.json');
        } finally {
            chdir($this->previousDirectory);
        }

        $this->assertSame(['C:/app/src/a.php'], self::filesOf($generated));
    }

    /**
     * An entry takes out an issue of the same rule, in the same file, on
     * the same pattern bytes, whatever its line; a difference in any of the
     * three keeps the issue, and so does a rule and a file that only run
     * together into the same text.
     *
     * @param array<mixed> $entry
     */
    #[Test]
    #[DataProvider('provideEntries')]
    public function test_filter_takes_out_an_issue_only_for_its_own_entry(array $entry, bool $known): void
    {
        $report = self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error')])]);

        $filtered = $this->baselineFrom(['version' => 1, 'issues' => [$entry]])->filter($report);

        $this->assertSame($known ? [] : $report->results, $filtered->results);
    }

    /**
     * A file name that is no valid UTF-8 is written with its stray bytes
     * spelled "\xHH": a hand-written entry naming it behind a "." segment
     * still matches, its spelling read back before the path is resolved.
     */
    #[Test]
    public function test_filter_matches_a_hand_written_entry_for_a_file_name_that_is_no_utf8(): void
    {
        $issue = self::issue('regex.lint.known', 'Known issue', 'error', "src/\xFF.php");
        $report = self::report([self::lintResult([$issue])]);
        $entry = ['file' => './src/\xFF.php'] + self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 3);

        $filtered = $this->baselineFrom(['version' => 1, 'issues' => [$entry]])->filter($report);

        $this->assertSame([], $filtered->results);
    }

    /**
     * @return iterable<string, array{entry: array<mixed>, known: bool}>
     */
    public static function provideEntries(): iterable
    {
        yield 'the same rule, file and pattern' => ['entry' => self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 3), 'known' => true];
        yield 'the same rule, file and pattern on another line' => ['entry' => self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 9), 'known' => true];
        yield 'another rule' => ['entry' => self::entryFor('regex.lint.other', 'src/a.php', '/a+b/', 3), 'known' => false];
        yield 'another file' => ['entry' => self::entryFor('regex.lint.known', 'src/b.php', '/a+b/', 3), 'known' => false];
        yield 'another pattern' => ['entry' => self::entryFor('regex.lint.known', 'src/a.php', '/a+c/', 3), 'known' => false];
        yield 'a rule and a file that run together into the same text' => ['entry' => self::entryFor('regex.lint.knownsrc', '/a.php', '/a+b/', 3), 'known' => false];
        // A hand-written entry names the file as it likes: its "." and ".."
        // segments are resolved as those of the issue are.
        yield 'the same file behind a leading dot segment' => ['entry' => ['file' => './src/a.php'] + self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 3), 'known' => true];
        yield 'the same file behind a parent segment' => ['entry' => ['file' => 'src/../src/a.php'] + self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 3), 'known' => true];
        yield 'the same file behind a doubled separator' => ['entry' => ['file' => 'src//a.php'] + self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 3), 'known' => true];
        yield 'another file behind a leading dot segment' => ['entry' => ['file' => './src/b.php'] + self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 3), 'known' => false];
    }

    /**
     * An issue still on the line of an entry takes that entry first: a new
     * issue of the same rule, file and pattern above it is reported.
     */
    #[Test]
    public function test_filter_gives_an_entry_to_the_issue_on_its_line(): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 20)]]);

        $filtered = $baseline->filter(self::report([self::lintResult([self::issueOnLine(10), self::issueOnLine(20)])]));

        $this->assertSame([10], array_column($filtered->results[0]['issues'] ?? [], 'line'));
    }

    /**
     * One entry takes out one issue: of two issues off its line, the first
     * is known and the second reported.
     */
    #[Test]
    public function test_filter_gives_an_entry_to_one_issue_only(): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 5)]]);

        $filtered = $baseline->filter(self::report([self::lintResult([self::issueOnLine(10), self::issueOnLine(20)])]));

        $this->assertSame([20], array_column($filtered->results[0]['issues'] ?? [], 'line'));
    }

    /**
     * More entries than issues: the one issue off their lines takes one
     * entry, the entries left take nothing, and nothing is reported.
     */
    #[Test]
    public function test_filter_leaves_the_entries_no_issue_is_left_for(): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [
            self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 5),
            self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 30),
            self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 40),
        ]]);

        $filtered = $baseline->filter(self::report([self::lintResult([self::issueOnLine(10)])]));

        $this->assertSame([], $filtered->results);
    }

    /**
     * Asked for, the entries no issue takes in a file the run read are
     * reported on their own lines: the one issue takes the entry nearest
     * to it, the two others are left, and the entries of a file the run
     * did not read are not reported.
     */
    #[Test]
    public function test_filter_reports_the_entries_left_in_a_file_the_run_read(): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [
            self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 5),
            self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 30),
            self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', 40),
            self::entryFor('regex.lint.known', 'src/b.php', '/a+b/', 7),
        ]]);
        $report = self::report([self::lintResult([self::issueOnLine(10)])]);

        $filtered = $baseline->filter($report, ['src/a.php']);

        $this->assertSame([['src/a.php', 30], ['src/a.php', 40]], array_map(static fn (array $result): array => [$result['file'], $result['line']], $filtered->results));
        $this->assertSame(['regex.ignore.unmatched'], array_unique(array_map(static fn (LintIssue $issue): ?string => $issue->issueId, array_merge([], ...array_column($filtered->results, 'issues')))));
        $this->assertSame(2, $filtered->stats['errors']);
        $this->assertSame([], $baseline->filter($report, ['src/c.php'])->results);
        $this->assertSame([], $baseline->filter($report)->results);
        $this->assertSame(['regex.ignore.unmatched'], array_map(static fn (Diagnostic $problem): ?string => $problem->code, LintReport::problems($filtered->results[0])));
    }

    /**
     * An entry of a file gone from a path the run lints is stale and
     * reported; one of a file outside the paths linted, or under a path
     * the run excludes, or of a file still there, is not.
     */
    #[Test]
    public function test_filter_reports_the_entries_of_a_file_gone_from_a_linted_path(): void
    {
        chdir($this->directory);
        file_put_contents($this->directory.'/kept.php', "<?php\n");
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [
            self::entryFor('regex.lint.known', 'src/gone.php', '/a+b/', 5),
            self::entryFor('regex.lint.known', 'lib/gone.php', '/a+b/', 6),
            self::entryFor('regex.lint.known', 'src/vendor/gone.php', '/a+b/', 7),
            self::entryFor('regex.lint.known', 'kept.php', '/a+b/', 8),
        ]]);
        $report = self::report([]);
        $lines = static fn (LintReport $filtered): array => array_map(static fn (array $result): array => [$result['file'], $result['line']], $filtered->results);

        $this->assertSame([['src/gone.php', 5]], $lines($baseline->filter($report, [], ['src'], ['vendor'])));
        $this->assertSame([['src/gone.php', 5]], $lines($baseline->filter($report, [], ['./src/'], ['/vendor/'])));
        $this->assertSame([['lib/gone.php', 6], ['src/gone.php', 5], ['src/vendor/gone.php', 7]], $lines($baseline->filter($report, [], ['.'])));
        $this->assertSame([['lib/gone.php', 6], ['src/gone.php', 5], ['src/vendor/gone.php', 7]], $lines($baseline->filter($report, [], [$this->directory])));
        $this->assertSame([['src/gone.php', 5]], $lines($baseline->filter($report, [], ['src/gone.php'])));
        $this->assertSame([], $lines($baseline->filter($report, [], ['lib/other'])));
        unlink($this->directory.'/kept.php');
    }

    /**
     * A path excluded or linted holds the files under it by whole
     * segments: "old" holds "old/a.php", not "older/a.php", and "gone"
     * holds "src/gone/a.php", not "src/agone/a.php" nor "src/gonex/a.php".
     * An excluded path is read with either separator.
     */
    #[Test]
    public function test_filter_reads_the_paths_by_whole_segments(): void
    {
        chdir($this->directory);
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [
            self::entryFor('regex.lint.known', 'src/agone/a.php', '/a+b/', 9),
            self::entryFor('regex.lint.known', 'src/gonex/a.php', '/a+b/', 10),
            self::entryFor('regex.lint.known', 'src/gone/a.php', '/a+b/', 11),
            self::entryFor('regex.lint.known', 'old/a.php', '/a+b/', 12),
            self::entryFor('regex.lint.known', 'older/a.php', '/a+b/', 13),
            self::entryFor('regex.lint.known', 'win/dir/a.php', '/a+b/', 14),
            self::entryFor('regex.lint.known', 'srcx/a.php', '/a+b/', 15),
        ]]);

        $filtered = $baseline->filter(self::report([]), [], ['src', 'old', 'older', 'win'], ['gone', 'old', 'win\\dir']);

        $this->assertSame(
            [['older/a.php', 13], ['src/agone/a.php', 9], ['src/gonex/a.php', 10]],
            array_map(static fn (array $result): array => [$result['file'], $result['line']], $filtered->results),
        );
    }

    /**
     * The excludes hold a file gone as they leave a file out of the lint:
     * the path of a file or a directory, behind "./" or absolute, read
     * from the working directory, holds the entries of the files gone
     * under it, which are not reported.
     *
     * @param list<array{string, int}> $reported
     */
    #[Test]
    #[DataProvider('provideExcludesOfFilesGone')]
    public function test_filter_reads_the_excludes_as_the_lint_reads_them(string $exclude, array $reported): void
    {
        chdir($this->directory);
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [
            self::entryFor('regex.lint.known', 'app/Legacy/Gone.php', '/a+b/', 5),
            self::entryFor('regex.lint.known', 'app/Gone.php', '/a+b/', 6),
        ]]);

        $filtered = $baseline->filter(self::report([]), [], ['app'], [str_replace('{root}', $this->directory, $exclude)]);

        $this->assertSame($reported, array_map(static fn (array $result): array => [$result['file'], $result['line']], $filtered->results));
    }

    /**
     * @return iterable<string, array{exclude: string, reported: list<array{string, int}>}>
     */
    public static function provideExcludesOfFilesGone(): iterable
    {
        yield 'a directory behind ./' => ['exclude' => './app/Legacy', 'reported' => [['app/Gone.php', 6]]];
        yield 'a directory by its absolute path' => ['exclude' => '{root}/app/Legacy', 'reported' => [['app/Gone.php', 6]]];
        yield 'a file' => ['exclude' => 'app/Gone.php', 'reported' => [['app/Legacy/Gone.php', 5]]];
        yield 'a file behind ./' => ['exclude' => './app/Gone.php', 'reported' => [['app/Legacy/Gone.php', 5]]];
        yield 'a directory name' => ['exclude' => 'Legacy', 'reported' => [['app/Gone.php', 6]]];
    }

    /**
     * The one issue left takes the entry on its line, whichever comes
     * last, and the entries left are reported in file and line order among
     * the results the baseline keeps.
     */
    #[Test]
    public function test_filter_reports_the_entries_left_in_order_among_the_others(): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => [
            self::entryFor('regex.lint.known', 'src/b.php', '/a+b/', 5),
            self::entryFor('regex.lint.known', 'src/b.php', '/a+b/', 30),
            self::entryFor('regex.lint.known', 'src/b.php', '/a+b/', 40),
        ]]);
        $issue = self::issue('regex.lint.known', 'Known issue', 'error', 'src/b.php', 40);
        $kept = self::lintResult([self::issue('regex.lint.other', 'Other issue', 'error', 'src/c.php')]);
        $kept['file'] = 'src/c.php';
        $known = self::lintResult([$issue]);
        $known['file'] = 'src/b.php';
        $known['line'] = 40;

        $filtered = $baseline->filter(self::report([$kept, $known]), ['src/b.php']);

        $this->assertSame([['src/b.php', 5], ['src/b.php', 30], ['src/c.php', 3]], array_map(static fn (array $result): array => [$result['file'], $result['line']], $filtered->results));
    }

    /**
     * The entries of one rule, file and pattern are aligned with its
     * issues in line order, as a diff aligns two versions of a file: the
     * issues no entry is aligned with are the inserted copies, and they are
     * the ones reported; an entry no issue is aligned with is a deleted
     * copy, and reports nothing. An issue still on the line of an entry
     * does not take that entry when lines inserted above have moved the
     * copies below it.
     *
     * @param list<int> $entries the lines of the entries
     * @param list<int> $issues  the lines of the issues, in report order
     * @param list<int> $left    the lines of the issues reported
     */
    #[Test]
    #[DataProvider('provideAlignments')]
    public function test_filter_aligns_the_entries_with_the_issues_in_line_order(array $entries, array $issues, array $left, bool $oneResultPerIssue): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => array_map(
            static fn (int $line): array => self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', $line),
            $entries,
        )]);
        $found = array_map(self::issueOnLine(...), $issues);
        $results = $oneResultPerIssue
            ? array_map(static fn (LintIssue $issue): array => self::lintResult([$issue]), $found)
            : [self::lintResult($found, [])];

        $filtered = $baseline->filter(self::report($results));

        $reported = [];
        foreach ($filtered->results as $result) {
            $reported = [...$reported, ...array_column($result['issues'], 'line')];
        }
        $this->assertSame($left, $reported);
    }

    /**
     * Past the work an alignment may take, the entries take the last copies
     * in line order and the first ones are reported: as many as the copies
     * outnumber the entries, whatever the lines.
     */
    #[Test]
    public function test_filter_reports_the_first_copies_when_the_alignment_is_too_large(): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => array_map(
            static fn (int $line): array => self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', $line),
            range(1, 1000),
        )]);
        $found = array_map(self::issueOnLine(...), range(1, 2000));

        $filtered = $baseline->filter(self::report([self::lintResult($found, [])]));

        $reported = [];
        foreach ($filtered->results as $result) {
            $reported = [...$reported, ...array_column($result['issues'], 'line')];
        }
        $this->assertSame(range(1, 1000), $reported);
    }

    /**
     * Stale entries use the same bounded alignment: with fewer issues,
     * the last entries are taken and the first entries are reported.
     */
    #[Test]
    public function test_filter_reports_stale_entries_when_the_alignment_is_too_large(): void
    {
        $baseline = $this->baselineFrom(['version' => 1, 'issues' => array_map(
            static fn (int $line): array => self::entryFor('regex.lint.known', 'src/a.php', '/a+b/', $line),
            range(1, 2000),
        )]);
        $found = array_map(self::issueOnLine(...), range(1, 1000));

        $filtered = $baseline->filter(self::report([self::lintResult($found)]), ['src/a.php']);

        $this->assertSame(range(1, 1000), array_column($filtered->results, 'line'));
        foreach ($filtered->results as $result) {
            $this->assertSame('regex.ignore.unmatched', $result['issues'][0]->issueId);
        }
    }

    /**
     * @return iterable<string, array{entries: list<int>, issues: list<int>, left: list<int>, oneResultPerIssue: bool}>
     */
    public static function provideAlignments(): iterable
    {
        $cases = [
            // Ten lines holding a copy inserted above line 10 move the three
            // baselined copies to 20, 30 and 40: the copy on line 5 is new,
            // though two issues sit on the lines of two entries.
            'a block inserted above three copies' => ['entries' => [10, 20, 30], 'issues' => [5, 20, 30, 40], 'left' => [5]],
            'a block inserted above two copies' => ['entries' => [10, 20], 'issues' => [3, 20, 30], 'left' => [3]],
            'a block inserted above two copies five lines apart' => ['entries' => [10, 15], 'issues' => [2, 15, 20], 'left' => [2]],
            // One copy inserted on line 5 moves the copies below it down one
            // line, a second on line 25 moves the last one down one more.
            'two copies inserted between three' => ['entries' => [10, 20, 30], 'issues' => [5, 11, 21, 25, 32], 'left' => [5, 25]],
            // The alignment follows the lines, not the order the issues are
            // reported in.
            'a block inserted above three copies, issues reported bottom up' => ['entries' => [10, 20, 30], 'issues' => [40, 30, 20, 5], 'left' => [5]],
        ];

        foreach ($cases as $name => $case) {
            yield $name.', one result' => $case + ['oneResultPerIssue' => false];
            yield $name.', one result per issue' => $case + ['oneResultPerIssue' => true];
        }
    }

    /**
     * A ".." segment above the root of an absolute path is dropped, as the
     * file system reads it; one above the start of a relative path is kept.
     */
    #[Test]
    #[DataProvider('provideParentSegmentsAboveTheStart')]
    public function test_generate_resolves_a_parent_segment_above_the_start_of_a_path(string $file, string $baseline, string $written): void
    {
        $this->assertSame([$written], self::filesOf(LintBaseline::generate(self::report([self::lintResult([self::issue('regex.lint.known', 'Known issue', 'error', $file)])]), $baseline)));
    }

    /**
     * @return iterable<string, array{file: string, baseline: string, written: string}>
     */
    public static function provideParentSegmentsAboveTheStart(): iterable
    {
        yield 'above the root' => ['file' => '/../srv/app/a.php', 'baseline' => '/baseline.json', 'written' => 'srv/app/a.php'];
        yield 'twice above the root' => ['file' => '/../../srv/app/a.php', 'baseline' => '/baseline.json', 'written' => 'srv/app/a.php'];
        yield 'above the root of a drive' => ['file' => 'C:\\..\\app\\a.php', 'baseline' => '/baseline.json', 'written' => 'C:/app/a.php'];
        yield 'above the start of a relative path' => ['file' => '../app/a.php', 'baseline' => 'baseline.json', 'written' => '../app/a.php'];
    }

    /**
     * A 1.x baseline, a plain list, is no baseline any more: whatever its
     * entries hold, the file is refused with the one message that says what
     * a baseline is. The rows are the entries 1.x wrote, well-formed or not.
     *
     * @param array<string, mixed> $entry
     */
    #[Test]
    #[DataProvider('provideLegacyEntries')]
    public function test_a_legacy_list_entry_is_refused_like_any_non_baseline(array $entry): void
    {
        $file = $this->directory.'/baseline.json';
        file_put_contents($file, json_encode([$entry], \JSON_THROW_ON_ERROR));

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The file %s is not a lint baseline: expected {"version": 1, "issues": [...]}, as written by --generate-baseline.', $file));

        LintBaseline::load($file);
    }

    /**
     * @return iterable<string, array{entry: array<string, mixed>}>
     */
    public static function provideLegacyEntries(): iterable
    {
        yield 'the same file, line and message an issue has' => ['entry' => ['file' => 'src/v1', 'line' => 23, 'message' => 'm3']];
        yield 'another file' => ['entry' => ['file' => 'src/v2', 'line' => 23, 'message' => 'm3']];
        yield 'another message' => ['entry' => ['file' => 'src/v1', 'line' => 23, 'message' => 'm4']];
        yield 'a file and a line that run together' => ['entry' => ['file' => 'src/v12', 'line' => 3, 'message' => 'm3']];
        yield 'a line and a message that run together' => ['entry' => ['file' => 'src/v1', 'line' => 2, 'message' => '3m3']];
    }

    /**
     * A string that is no valid UTF-8 is written with each byte that is no
     * part of a UTF-8 character spelled "\xHH", and every valid character
     * of any width kept: a lead byte at either end of its range, a
     * character cut short, an overlong form and a surrogate are told apart.
     */
    #[Test]
    #[DataProvider('provideTextsThatAreNoUtf8')]
    public function test_generate_spells_each_byte_that_is_no_part_of_a_utf8_character(string $text, string $spelled): void
    {
        $data = json_decode(LintBaseline::generate(self::report([self::lintResult([self::issue('regex.lint.known', $text, 'error')])]), 'baseline.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);
        $this->assertIsArray($data['issues'] ?? null);

        $this->assertSame([$spelled], array_column($data['issues'], 'message'));
    }

    /**
     * @return iterable<string, array{text: string, spelled: string}>
     */
    public static function provideTextsThatAreNoUtf8(): iterable
    {
        yield 'a two-byte character, then a stray byte' => ['text' => "é\xFF", 'spelled' => 'é\xFF'];
        yield 'a stray byte, then a two-byte character' => ['text' => "\xFFé", 'spelled' => '\xFFé'];
        yield 'the lowest two-byte lead' => ['text' => "\u{A0}\xFF", 'spelled' => "\u{A0}\\xFF"];
        yield 'the highest two-byte lead' => ['text' => "\u{7FF}\xFF", 'spelled' => "\u{7FF}\\xFF"];
        yield 'a three-byte character, then a stray byte' => ['text' => "€\xFF", 'spelled' => '€\xFF'];
        yield 'a stray byte, then a three-byte character' => ['text' => "\xFF€", 'spelled' => '\xFF€'];
        yield 'the lowest three-byte lead' => ['text' => "\u{800}\xFF", 'spelled' => "\u{800}\\xFF"];
        yield 'the highest three-byte lead' => ['text' => "\u{FFFD}\xFF", 'spelled' => "\u{FFFD}\\xFF"];
        yield 'a four-byte character, then a stray byte' => ['text' => "\u{1F600}\xFF", 'spelled' => "\u{1F600}\\xFF"];
        yield 'a stray byte, then a four-byte character' => ['text' => "\xFF\u{1F600}", 'spelled' => "\\xFF\u{1F600}"];
        yield 'the highest four-byte lead' => ['text' => "\u{100000}\xFF", 'spelled' => "\u{100000}\\xFF"];
        yield 'a three-byte character cut short' => ['text' => "a\xE2\x82", 'spelled' => 'a\xE2\x82'];
        yield 'an overlong form' => ['text' => "\xC0\x80", 'spelled' => '\xC0\x80'];
        yield 'a surrogate' => ['text' => "\xED\xA0\x80", 'spelled' => '\xED\xA0\x80'];
        yield 'a continuation byte alone' => ['text' => "a\x80b", 'spelled' => 'a\x80b'];
    }

    /**
     * An issue is named by its identifier; the error code of its
     * validation stands in only when it has none.
     */
    #[Test]
    public function test_generate_names_an_issue_by_its_identifier_before_its_error_code(): void
    {
        $validation = new ValidationResult(false, 'Reference to a group that does not exist', errorCode: ErrorCode::BackrefMissingGroup);
        $named = new LintIssue(LintSeverity::Error, 'Known issue', 'src/a.php', 3, issueId: 'regex.lint.known', validation: $validation);
        $unnamed = new LintIssue(LintSeverity::Error, 'Invalid pattern', 'src/a.php', 3, validation: $validation);

        $data = json_decode(LintBaseline::generate(self::report([self::lintResult([$named, $unnamed])]), 'baseline.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);
        $this->assertIsArray($data['issues'] ?? null);

        $this->assertSame(['regex.lint.known', ErrorCode::BackrefMissingGroup->value], array_column($data['issues'], 'issue_id'));
    }

    /**
     * An argument built at run time has no pattern to name it by: its
     * entry gives the argument as the source writes it, and its hash is
     * the hash of that text, taken as the hash of a pattern is. Two such
     * arguments of one file are two entries, told apart by what they
     * write.
     */
    #[Test]
    public function test_generate_names_an_argument_built_at_run_time_by_its_expression(): void
    {
        $entries = self::entriesOf(LintBaseline::generate(self::lintReportingArguments([
            PatternOccurrence::argument('opaque', 'src/a.php', 3, 12, 18, 'preg_match()', '$first'),
            PatternOccurrence::argument('opaque', 'src/a.php', 4, 12, 44, 'preg_match()', '$second'),
        ]), 'baseline.json'));

        $this->assertSame(
            [
                ['src/a.php', 3, 12, 'regex.lint.source.dynamic', 'info', '$first'],
                ['src/a.php', 4, 12, 'regex.lint.source.dynamic', 'info', '$second'],
            ],
            array_map(static fn (array $entry): array => [$entry['file'] ?? null, $entry['line'] ?? null, $entry['column'] ?? null, $entry['issue_id'] ?? null, $entry['severity'] ?? null, $entry['expression'] ?? null], $entries),
        );
        $this->assertNotSame($entries[0]['pattern_hash'] ?? null, $entries[1]['pattern_hash'] ?? null);
        $this->assertSame(self::entryFor('regex.lint.known', 'src/a.php', '$first', 3)['pattern_hash'] ?? null, $entries[0]['pattern_hash'] ?? null);
        $this->assertSame(self::entryFor('regex.lint.known', 'src/a.php', '$second', 4)['pattern_hash'] ?? null, $entries[1]['pattern_hash'] ?? null);
    }

    /**
     * Each of two arguments built at run time is hidden by its own entry
     * and by no other: the baseline of one leaves the other reported.
     */
    #[Test]
    public function test_filter_hides_an_argument_built_at_run_time_for_its_own_entry(): void
    {
        $report = self::lintReportingArguments([
            PatternOccurrence::argument('opaque', 'src/a.php', 3, 12, 18, 'preg_match()', '$first'),
            PatternOccurrence::argument('opaque', 'src/a.php', 4, 12, 44, 'preg_match()', '$second'),
        ]);
        $this->assertSame(['$first', '$second'], self::expressionsOf($report));
        $entries = self::entriesOf(LintBaseline::generate($report, 'baseline.json'));
        $this->assertCount(2, $entries);

        $this->assertSame(['$second'], self::expressionsOf($this->baselineFrom(['version' => 1, 'issues' => [$entries[0]]])->filter($report)));
        $this->assertSame(['$first'], self::expressionsOf($this->baselineFrom(['version' => 1, 'issues' => [$entries[1]]])->filter($report)));
        $this->assertSame([], $this->baselineFrom(['version' => 1, 'issues' => $entries])->filter($report)->results);
    }

    /**
     * The same argument written twice is two entries that share their
     * hash, as two copies of a pattern do: one entry takes out one of
     * them, on its line first.
     */
    #[Test]
    public function test_filter_gives_an_entry_to_one_copy_of_an_argument_built_at_run_time(): void
    {
        $report = self::lintReportingArguments([
            PatternOccurrence::argument('opaque', 'src/a.php', 3, 12, 18, 'preg_match()', '$re'),
            PatternOccurrence::argument('opaque', 'src/a.php', 3, 32, 38, 'preg_match()', '$re'),
            PatternOccurrence::argument('opaque', 'src/a.php', 9, 12, 90, 'preg_match()', '$re'),
        ]);
        $entries = self::entriesOf(LintBaseline::generate($report, 'baseline.json'));
        $this->assertCount(3, $entries);
        $hash = $entries[0]['pattern_hash'] ?? null;
        $this->assertIsString($hash);
        $this->assertSame([$hash, $hash], [$entries[1]['pattern_hash'] ?? null, $entries[2]['pattern_hash'] ?? null]);

        $filtered = $this->baselineFrom(['version' => 1, 'issues' => [$entries[2]]])->filter($report);

        $this->assertSame([3, 3], array_column($filtered->results, 'line'));
        $this->assertSame([], $this->baselineFrom(['version' => 1, 'issues' => $entries])->filter($report)->results);
    }

    /**
     * A baseline written before the arguments were reported names each
     * issue by its pattern alone: it is read as it was, hides what it hid,
     * and knows no argument. "/a{1}/" is "/a/" (the engine: it matches
     * "a").
     */
    #[Test]
    public function test_filter_reads_an_entry_written_without_an_expression(): void
    {
        $this->assertSame(1, preg_match('/^a{1}$/', 'a'));

        $report = self::lintReportingArguments([
            new PatternOccurrence('/a{1}/', 'src/a.php', 3, 'preg_match()', column: 12, fileOffset: 18),
            PatternOccurrence::argument('constant', 'src/a.php', 3, 12, 18, 'preg_match()', "'/a{1}/'"),
            PatternOccurrence::argument('opaque', 'src/a.php', 4, 12, 44, 'preg_match()', '$re'),
        ]);
        $entries = self::entriesOf(LintBaseline::generate($report, 'baseline.json'));
        $this->assertSame(['regex.lint.quantifier.useless', 'regex.lint.source.dynamic'], array_column($entries, 'issue_id'));

        $older = $entries[0];
        unset($older['expression']);
        $this->assertSame(['file', 'line', 'column', 'issue_id', 'message', 'severity', 'pattern', 'pattern_hash'], array_keys($older));

        $filtered = $this->baselineFrom(['version' => 1, 'issues' => [$older]])->filter($report);

        $this->assertSame(['$re'], self::expressionsOf($filtered));
        $this->assertSame(1, $filtered->stats['infos'] ?? null);
        $this->assertSame(0, $filtered->stats['warnings']);
    }

    /**
     * A baseline a project stored is read by every later release: its
     * hashes are written out, not computed. "/a{1}/" is "/a/" (the engine:
     * it matches "a").
     */
    #[Test]
    public function test_filter_reads_the_hashes_a_stored_baseline_holds(): void
    {
        $this->assertSame(1, preg_match('/^a{1}$/', 'a'));

        $report = self::lintReportingArguments([
            new PatternOccurrence('/a{1}/', 'src/a.php', 3, 'preg_match()', column: 12, fileOffset: 18),
            PatternOccurrence::argument('opaque', 'src/a.php', 4, 12, 44, 'preg_match()', '$re'),
        ]);
        $this->assertCount(2, $report->results);

        $stored = $this->baselineFrom(['version' => 1, 'issues' => [
            ['file' => 'src/a.php', 'line' => 3, 'issue_id' => 'regex.lint.quantifier.useless', 'pattern_hash' => 'ab3b355408a3f887a352f957bc29e98a'],
            ['file' => 'src/a.php', 'line' => 4, 'issue_id' => 'regex.lint.source.dynamic', 'pattern_hash' => 'a6f7e5c12d20817e5dae22e79beeeb12'],
        ]]);

        $this->assertSame([], $stored->filter($report)->results);
    }

    /**
     * The arguments are no issue a baseline can know: their counts stay,
     * whatever it takes out.
     */
    #[Test]
    public function test_filter_keeps_the_counts_of_the_arguments(): void
    {
        $counts = ['constant' => 4, 'finite_set' => 1, 'quoted_shell' => 2, 'raw_shell' => 3, 'opaque' => 5];
        $report = self::lintReportingArguments(ArgumentCarriers::of($counts));
        $this->assertSame($counts, ArgumentCarriers::counts($report->stats));
        $this->assertSame(10, $report->stats['infos'] ?? null);

        $filtered = $this->baselineOf($report)->filter($report);

        $this->assertSame([], $filtered->results);
        $this->assertSame(0, $filtered->stats['infos'] ?? 0);
        $this->assertSame($counts, ArgumentCarriers::counts($filtered->stats));
    }

    /**
     * The report of a run asked to report the arguments it could not
     * verify.
     *
     * @param list<PatternOccurrence> $occurrences
     */
    private static function lintReportingArguments(array $occurrences): LintReport
    {
        $service = new LintService(new AnalysisService(RegexParser::create(['cache' => null])), new PatternSourceCollection([]));

        return $service->analyze($occurrences, new LintRequest(['.'], [], 0, checkOptimizations: false, reportDynamic: true));
    }

    /**
     * The expression of each result of the report that holds no pattern,
     * as the JSON report gives it.
     *
     * @return list<mixed>
     */
    private static function expressionsOf(LintReport $report): array
    {
        $document = json_decode((new JsonFormatter())->format($report), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['results'] ?? null);

        $expressions = [];
        foreach ($document['results'] as $result) {
            self::assertIsArray($result);
            self::assertArrayHasKey('expression', $result);
            if (null === $result['pattern']) {
                $expressions[] = $result['expression'];
            }
        }

        return $expressions;
    }

    /**
     * @return list<array<mixed>>
     */
    private static function entriesOf(string $generated): array
    {
        $data = json_decode($generated, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['issues'] ?? null);

        $entries = [];
        foreach ($data['issues'] as $entry) {
            self::assertIsArray($entry);
            $entries[] = $entry;
        }

        return $entries;
    }

    private function baselineOf(LintReport $report): LintBaseline
    {
        $file = $this->directory.'/baseline.json';
        file_put_contents($file, LintBaseline::generate($report, 'baseline.json'));

        return LintBaseline::load($file);
    }

    /**
     * @param array<mixed> $document
     */
    private function baselineFrom(array $document): LintBaseline
    {
        $file = $this->directory.'/baseline.json';
        file_put_contents($file, json_encode($document, \JSON_THROW_ON_ERROR));

        return LintBaseline::load($file);
    }

    /**
     * The entry generate() writes for one issue.
     *
     * @return array<mixed>
     */
    private static function entryFor(string $issueId, string $file, string $pattern, int $line): array
    {
        $issue = self::issue($issueId, 'Known issue', 'error', $file, $line);
        $result = self::lintResult([$issue]);
        $result['pattern'] = $pattern;

        $data = json_decode(LintBaseline::generate(self::report([$result]), 'baseline.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['issues'] ?? null);
        self::assertIsArray($data['issues'][0] ?? null);

        return $data['issues'][0];
    }

    private static function issueOnLine(int $line): LintIssue
    {
        return new LintIssue(LintSeverity::Error, 'Known issue', 'src/a.php', $line, issueId: 'regex.lint.known');
    }

    /**
     * @return list<mixed>
     */
    private static function filesOf(string $generated): array
    {
        $data = json_decode($generated, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['issues'] ?? null);

        return array_column($data['issues'], 'file');
    }

    /**
     * @param list<LintResult> $results
     */
    private static function report(array $results): LintReport
    {
        return new LintReport($results, LintStatsCounter::count($results));
    }

    private static function issue(string $issueId, string $message, string $type, string $file = 'src/a.php', int $line = 3): LintIssue
    {
        return new LintIssue(LintSeverity::from($type), $message, $file, $line, issueId: $issueId);
    }

    /**
     * @param list<LintIssue>         $issues
     * @param list<OptimizationEntry> $optimizations
     *
     * @return LintResult
     */
    private static function lintResult(array $issues, array $optimizations = []): array
    {
        return [
            'file' => ($issues[0]->file ?? 'src/a.php'),
            'line' => 3,
            'column' => 12,
            'fileOffset' => 40,
            'source' => 'preg_match',
            'pattern' => '/a+b/',
            'location' => null,
            'issues' => $issues,
            'optimizations' => $optimizations,
        ];
    }
}
