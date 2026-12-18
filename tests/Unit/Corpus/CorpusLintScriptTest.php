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

namespace PHPRegex\Tests\Unit\Corpus;

use PHPRegex\Tests\Support\Newlines;
use PHPRegex\Tests\Support\PcreRule;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\TestUtils\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * bin/corpus-lint, run against a scratch checkout holding its own corpus/
 * tree: every repository is judged under the PHP its own composer.json
 * requires, and the per-repository logs merge into one file.
 */
final class CorpusLintScriptTest extends TestCase
{
    use PcreRule;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/php-regex-corpus-lint-'.bin2hex(random_bytes(6));
        foreach ([
            'corpus/ownerA/repoNew' => true,
            'corpus/ownerB/repoOld' => true,
            'corpus/ownerC/repoBare' => false,
            'corpus/ownerD/repoClean' => true,
        ] as $repo => $withComposer) {
            mkdir($this->root.'/'.$repo, 0o777, true);
            if ($withComposer) {
                $constraint = match (basename($repo)) {
                    'repoNew' => '^8.2',
                    'repoClean' => '^8.1',
                    default => '>=7.4',
                };
                file_put_contents(
                    $this->root.'/'.$repo.'/composer.json',
                    sprintf("{\n    \"require\": {\n        \"php\": \"%s\"\n    }\n}\n", $constraint),
                );
            }
        }

        file_put_contents($this->root.'/corpus/ownerA/repoNew/patterns.php', "<?php\n\npreg_match('/ab{1}c/', \$x);\n");
        file_put_contents($this->root.'/corpus/ownerB/repoOld/patterns.php', "<?php\n\npreg_match('/[\\p{scx:Greek}]/u', \$x);\n");
        file_put_contents($this->root.'/corpus/ownerC/repoBare/patterns.php', "<?php\n\npreg_match('/cd{1}e/', \$x);\n");
        file_put_contents($this->root.'/corpus/ownerD/repoClean/patterns.php', "<?php\n\npreg_match('/^\\d{4}-\\d{2}-\\d{2}\$/', \$x);\n");
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    #[Test]
    public function test_sweep_judges_each_repository_under_its_own_target(): void
    {
        [$code, $output] = $this->script([]);

        $log = (string) file_get_contents($this->root.'/corpus.log');

        $this->assertSame(1, $code, $output);
        $this->assertSame(
            '### corpus/ownerA/repoNew — Target: PHP 8.2, PCRE2 '.self::judgedPcre(80200).' (composer.json require.php) — exit 0',
            $this->line($log, '### corpus/ownerA/repoNew'),
            $output.$log,
        );
        $this->assertSame(
            '### corpus/ownerB/repoOld — Target: PHP 7.4, PCRE2 10.33 (composer.json require.php) — exit 1',
            $this->line($log, '### corpus/ownerB/repoOld'),
            $log,
        );
        $this->assertSame(
            '### corpus/ownerC/repoBare — Target: PHP 8.1, PCRE2 '.self::judgedPcre(80100).' (--php-version, fallback: no require.php) — exit 0',
            $this->line($log, '### corpus/ownerC/repoBare'),
            $log,
        );

        // The old floor of repoOld is announced inside its own section.
        $this->assertSame(
            1,
            substr_count($log, 'Note: '),
            $log,
        );
        $this->assertStringContainsString(
            'PCRE2 10.33 and 10.35 are judged with the PCRE2 10.39 rules',
            $this->line($log, 'Note: '),
            $log,
        );

        // Per-repository findings keep the exact shape of a single-run log.
        $this->assertStringContainsString('WARN  Quantifier in "b{1}" at offset 1 is redundant; it matches exactly once.', $log);
        $this->assertStringContainsString('FAIL  Invalid or unsupported Unicode property', $log);

        // The merged log ends on the last section: no sweep summary at
        // the bottom, the per-repository headers carry everything.
        $this->assertStringNotContainsString('corpus-lint summary', $log);
        $this->assertStringNotContainsString('Total:', $log);
        $this->assertStringNotContainsString(' repositories,', $log);
        $this->assertStringNotContainsString('fallback target', $log);
        $this->assertStringNotContainsString('floor clamped', $log);

        // One part per repository, kept beside the merged log.
        $this->assertFileExists($this->root.'/parts/ownerA__repoNew.log');
        $this->assertFileExists($this->root.'/parts/ownerB__repoOld.log');
        $this->assertFileExists($this->root.'/parts/ownerC__repoBare.log');
    }

    #[Test]
    public function test_console_follows_the_corpus_update_style(): void
    {
        [, $output] = $this->script([]);

        $lines = array_values(array_filter(explode("\n", $output), static fn (string $line): bool => '' !== trim($line)));

        // No header: the console opens on the first repository row.
        $this->assertStringNotContainsString('Corpus Linter', $output);
        $this->assertStringNotContainsString('Runtime :', $output);
        $this->assertStringNotContainsString('Output  :', $output);
        $this->assertStringNotContainsString('Parts   :', $output);

        // One bare paginated row per repository — counter, name, then its
        // own target — with no tag and no findings detail: the merged log
        // and the summary carry those.
        $this->assertSame('[1/4] ownerA/repoNew  PHP 8.2, PCRE2 '.self::judgedPcre(80200), $lines[0]);
        $this->assertStringContainsString('[2/4] ownerB/repoOld  PHP 7.4, PCRE2 10.33', $output);
        $this->assertStringContainsString('[3/4] ownerC/repoBare  PHP 8.1, PCRE2 '.self::judgedPcre(80100), $output);
        $this->assertStringContainsString('[4/4] ownerD/repoClean  PHP 8.1, PCRE2 '.self::judgedPcre(80100), $output);

        $this->assertStringNotContainsString('[OK]', $output);
        $this->assertStringNotContainsString('[WARN]', $output);
        $this->assertStringNotContainsString('[FAIL]', $output);
        $this->assertStringNotContainsString('FAIL — ', $output);
        $this->assertStringNotContainsString('floor clamped', $output);

        // No closing summary on the console: the run ends on the last row.
        $this->assertStringNotContainsString('Summary', $output);
        $this->assertStringNotContainsString('Repositories :', $output);
        $this->assertStringNotContainsString('With findings', $output);
        $this->assertStringNotContainsString('With errors', $output);
        $this->assertStringNotContainsString('Verdicts', $output);
        $this->assertStringNotContainsString('Fallback', $output);
        $this->assertStringNotContainsString('Clamped', $output);
        $this->assertStringNotContainsString('Not judged', $output);
        $this->assertStringNotContainsString('Elapsed', $output);
    }

    #[Test]
    public function test_pagination_pads_the_counter_to_the_width_of_the_total(): void
    {
        $this->loadScriptFunctions();

        $this->assertSame('[  1/314]', paginationPrefix(1, 314));
        $this->assertSame('[ 10/314]', paginationPrefix(10, 314));
        $this->assertSame('[100/314]', paginationPrefix(100, 314));
        $this->assertSame('[2/4]', paginationPrefix(2, 4));
    }

    #[Test]
    public function test_only_sweeps_the_repositories_whose_path_matches(): void
    {
        [$code, $output] = $this->script(['--only', 'ownerB']);

        $log = (string) file_get_contents($this->root.'/corpus.log');

        $this->assertSame(1, $code, $output);
        $this->assertSame(1, substr_count($log, '### corpus/'), $log);
        $this->assertStringContainsString('### corpus/ownerB/repoOld', $log);
    }

    /**
     * A repository that left corpus/ leaves the log, its parts and the
     * manifest at the next sweep, a partial one included: its section was
     * judged by the library of an earlier day, and its JSON part would
     * stay on the site. The repositories still there keep their sections.
     */
    #[Test]
    public function test_a_repository_that_left_the_corpus_leaves_the_log_and_its_parts(): void
    {
        [, $output] = $this->script([]);
        $this->assertFileExists($this->root.'/parts/ownerB__repoOld.log', $output);
        $this->assertFileExists($this->root.'/parts/ownerB__repoOld.json', $output);
        TemporaryDirectory::remove($this->root.'/corpus/ownerB');

        [, $output] = $this->script(['--only', 'ownerA']);

        $log = (string) file_get_contents($this->root.'/corpus.log');
        $manifest = json_decode((string) file_get_contents($this->root.'/parts/manifest.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $this->assertStringNotContainsString('ownerB/repoOld', $log, $output);
        $this->assertFileDoesNotExist($this->root.'/parts/ownerB__repoOld.log');
        $this->assertFileDoesNotExist($this->root.'/parts/ownerB__repoOld.json');
        $this->assertArrayNotHasKey('ownerB/repoOld', $manifest);
        $this->assertStringContainsString('ownerB/repoOld', $output, 'The sweep names the repository it dropped.');
        foreach (['ownerA/repoNew', 'ownerC/repoBare', 'ownerD/repoClean'] as $repo) {
            $this->assertStringContainsString('### corpus/'.$repo.' ', $log);
            $this->assertArrayHasKey($repo, $manifest);
        }
        $this->assertFileExists($this->root.'/parts/ownerC__repoBare.json', 'A repository the partial sweep left alone keeps its parts.');
    }

    /**
     * A repository whose require.php allows no PHP on PCRE2 is refused, not
     * judged: its section says so, with no target and the refusal's exit
     * code, and the sweep does not count it as clean.
     */
    #[Test]
    public function test_a_repository_on_pcre1_is_recorded_as_refused(): void
    {
        mkdir($this->root.'/corpus/ownerE/repoAncient', 0o777, true);
        file_put_contents($this->root.'/corpus/ownerE/repoAncient/composer.json', '{"require": {"php": ">=5.4 <7.3"}}');
        file_put_contents($this->root.'/corpus/ownerE/repoAncient/patterns.php', "<?php\n\npreg_match('/a/', \$x);\n");

        [$code, $output] = $this->script(['--only', 'ownerE']);

        $log = (string) file_get_contents($this->root.'/corpus.log');

        $this->assertSame(1, $code, $output);
        $this->assertSame('### corpus/ownerE/repoAncient — Target: none — exit 2', $this->line($log, '### corpus/ownerE/repoAncient'), $log);
        $this->assertSame(
            'Error: composer.json require.php allows PHP 5.4: PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.',
            $this->line($log, 'Error: '),
            $log,
        );
        $this->assertStringContainsString('[1/1] ownerE/repoAncient  none', $output);
    }

    /**
     * A repository whose require.php reaches from PCRE1 into PCRE2 is
     * judged from 7.3, with the note that the versions below are not.
     */
    #[Test]
    public function test_a_repository_reaching_pcre2_from_below_7_3_is_judged_from_7_3(): void
    {
        mkdir($this->root.'/corpus/ownerF/repoLong', 0o777, true);
        file_put_contents($this->root.'/corpus/ownerF/repoLong/composer.json', '{"require": {"php": ">=5.4"}}');
        file_put_contents($this->root.'/corpus/ownerF/repoLong/patterns.php', "<?php\n\npreg_match('/a/', \$x);\n");

        [$code, $output] = $this->script(['--only', 'ownerF']);

        $log = (string) file_get_contents($this->root.'/corpus.log');

        $this->assertSame(0, $code, $output.$log);
        $this->assertSame('### corpus/ownerF/repoLong — Target: PHP 7.3, PCRE2 10.32 (composer.json require.php) — exit 0', $this->line($log, '### corpus/ownerF/repoLong'), $log);
        $this->assertSame(
            'Note: composer.json require.php allows PHP 5.4, and PHP 7.2 and earlier ship PCRE1, which this library does not judge: judging from PHP 7.3, the lowest version it allows on PCRE2.',
            $this->line($log, 'Note: composer.json'),
            $log,
        );
        $this->assertStringNotContainsString('Error: ', $log);
        $this->assertStringContainsString('[1/1] ownerF/repoLong  PHP 7.3, PCRE2 10.32', $output);
    }

    #[Test]
    public function test_exit_is_zero_when_no_repository_has_errors(): void
    {
        [, $output] = $this->script(['--only', 'ownerA']);

        $this->assertStringContainsString('exit 0', (string) file_get_contents($this->root.'/corpus.log'), $output);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    public function test_run_command_returns_when_the_child_exits_even_if_a_worker_holds_the_descriptors(): void
    {
        $this->loadScriptFunctions();

        $child = <<<'CODE'
            $holder = pcntl_fork();
            if (0 === $holder) {
                sleep(60);
                exit(0);
            }
            fwrite(STDERR, 'progress noise before the parent exits');
            exit(3);
            CODE;

        $start = microtime(true);
        [$exitCode, $console] = runCommand([\PHP_BINARY, '-r', $child], null);
        $elapsed = microtime(true) - $start;

        $this->assertSame(3, $exitCode, $console);
        $this->assertStringContainsString('progress noise before the parent exits', (string) $console);
        $this->assertLessThan(
            15.0,
            $elapsed,
            'the command waited on a leaked output descriptor instead of returning when its child exited',
        );
    }

    /**
     * A repository that pins its platform PHP and declares no require.php
     * is judged for the PHP it pins, as a single lint run reads it, never
     * for the fallback.
     */
    #[Test]
    public function test_a_repository_pinning_its_platform_php_is_judged_for_it(): void
    {
        mkdir($this->root.'/corpus/ownerF/repoPinned', 0o777, true);
        file_put_contents($this->root.'/corpus/ownerF/repoPinned/composer.json', '{"config": {"platform": {"php": "8.3.0"}}}');
        file_put_contents($this->root.'/corpus/ownerF/repoPinned/patterns.php', "<?php\n\npreg_match('/ab{1}c/', \$x);\n");

        $this->loadScriptFunctions();
        $plan = planRepositoryLint($this->root.'/corpus/ownerF/repoPinned', '8.1', '/tmp/ownerF__repoPinned.log');
        $this->assertFalse($plan['fallback'], 'The pinned platform is the repository\'s own target.');
        $this->assertNotContains('--php-version', $plan['args']);

        [, $output] = $this->script(['--only', 'ownerF']);
        $log = (string) file_get_contents($this->root.'/corpus.log');
        $this->assertStringContainsString('(composer.json config.platform.php)', $this->line($log, '### corpus/ownerF/repoPinned'), $output.$log);
    }

    /**
     * A pin the linter's own reading of composer.json does not take
     * ("8.3.0 ", a constraint rather than a version) is no target: the
     * repository falls back, as one without a pin does.
     */
    #[Test]
    public function test_a_platform_pin_the_linter_does_not_read_falls_back(): void
    {
        mkdir($this->root.'/corpus/ownerG/repoLoose', 0o777, true);
        file_put_contents($this->root.'/corpus/ownerG/repoLoose/composer.json', '{"config": {"platform": {"php": "8.3.0 "}}}');

        $this->loadScriptFunctions();
        $plan = planRepositoryLint($this->root.'/corpus/ownerG/repoLoose', '8.1', '/tmp/ownerG__repoLoose.log');

        $this->assertTrue($plan['fallback']);
        $this->assertContains('--php-version', $plan['args']);
    }

    /**
     * A pin on PCRE1 is a target the linter refuses, not an absent one: the
     * repository runs under its own composer.json, is recorded as refused,
     * and publishes nothing, never judged for the fallback.
     */
    #[Test]
    public function test_a_platform_pin_on_pcre1_is_refused_not_judged_for_the_fallback(): void
    {
        mkdir($this->root.'/corpus/ownerH/repoPinnedOld', 0o777, true);
        file_put_contents($this->root.'/corpus/ownerH/repoPinnedOld/composer.json', '{"config": {"platform": {"php": "7.2.0"}}}');
        file_put_contents($this->root.'/corpus/ownerH/repoPinnedOld/patterns.php', "<?php\n\npreg_match('/ab{1}c/', \$x);\n");

        $this->loadScriptFunctions();
        $this->assertFalse(planRepositoryLint($this->root.'/corpus/ownerH/repoPinnedOld', '8.1', '/tmp/ownerH__repoPinnedOld.log')['fallback']);

        [, $output] = $this->script(['--only', 'ownerH']);
        $log = (string) file_get_contents($this->root.'/corpus.log');
        $this->assertSame('### corpus/ownerH/repoPinnedOld — Target: none — exit 2', $this->line($log, '### corpus/ownerH/repoPinnedOld'), $output.$log);
        $this->assertFileDoesNotExist($this->root.'/parts/ownerH__repoPinnedOld.json');
    }

    #[Test]
    public function test_require_php_constraint_reads_the_repository_floor(): void
    {
        $this->loadScriptFunctions();

        $this->assertSame('^8.2', requirePhpConstraint($this->root.'/corpus/ownerA/repoNew'));
        $this->assertSame('>=7.4', requirePhpConstraint($this->root.'/corpus/ownerB/repoOld'));
        $this->assertNull(requirePhpConstraint($this->root.'/corpus/ownerC/repoBare'));
    }

    #[Test]
    public function test_the_linter_runs_with_the_pinned_columns_whatever_the_shell_exports(): void
    {
        $this->loadScriptFunctions();

        $columns = getenv('COLUMNS');
        putenv('COLUMNS=80');

        try {
            [$exitCode, $output] = runCommand([\PHP_BINARY, '-r', 'echo getenv("COLUMNS");'], null, ['COLUMNS' => '120']);
        } finally {
            putenv(false === $columns ? 'COLUMNS' : 'COLUMNS='.$columns);
        }

        $this->assertSame(0, $exitCode);
        $this->assertSame('120', $output);
    }

    /**
     * Beside each console part, the same judgement as JSON: what the
     * site's findings are written from, never parsed out of console text.
     */
    #[Test]
    public function test_each_repository_also_gets_a_json_part(): void
    {
        [, $output] = $this->script([]);

        $new = $this->jsonPart('ownerA__repoNew', $output);
        $this->assertSame('8.2', $new['target']['php'], 'The JSON part is judged under the same target as the log part.');
        $this->assertSame('regex.lint.quantifier.useless', $new['results'][0]['issues'][0]['issue_id']);
        $this->assertSame(3, $new['results'][0]['line']);

        $bare = $this->jsonPart('ownerC__repoBare', $output);
        $this->assertSame('8.1', $bare['target']['php'], 'The fallback target reaches the JSON part too.');

        $this->assertStringNotContainsString('"results"', (string) file_get_contents($this->root.'/corpus.log'), 'The merged log is built from the console parts alone.');
    }

    /**
     * A repository the linter refuses writes no JSON: yesterday's part goes,
     * or the site would publish findings judged on yesterday's code.
     */
    #[Test]
    public function test_a_refused_repository_leaves_no_json_part_of_an_earlier_day(): void
    {
        mkdir($this->root.'/corpus/ownerE/repoAncient', 0o777, true);
        file_put_contents($this->root.'/corpus/ownerE/repoAncient/composer.json', '{"require": {"php": ">=5.4 <7.3"}}');
        file_put_contents($this->root.'/corpus/ownerE/repoAncient/patterns.php', "<?php\n\npreg_match('/a/', \$x);\n");
        mkdir($this->root.'/parts', 0o777, true);
        file_put_contents($this->root.'/parts/ownerE__repoAncient.json', '{"old": 1}');

        [, $output] = $this->script(['--only', 'ownerE']);

        $this->assertFileDoesNotExist($this->root.'/parts/ownerE__repoAncient.json', $output);
    }

    /**
     * The JSON part names the commit it judged, so the report can tell a
     * part of today's code from yesterday's whatever touched the clone.
     */
    #[Test]
    public function test_the_json_part_names_the_commit_it_judged(): void
    {
        $repo = $this->root.'/corpus/ownerA/repoNew';
        $git = 'git -C '.escapeshellarg($repo).' ';
        shell_exec($git.'init -q && '.$git.'add -A && '.$git.'-c user.email=t@e.st -c user.name=t commit -q -m one 2>&1');
        $head = trim((string) shell_exec($git.'rev-parse HEAD'));

        [, $output] = $this->script(['--only', 'owner']);

        $this->assertMatchesRegularExpression('~^[0-9a-f]{40}$~D', $head);
        $this->assertSame($head, $this->jsonPart('ownerA__repoNew', $output)['head'] ?? null);
        $this->assertArrayNotHasKey('head', $this->jsonPart('ownerC__repoBare', $output), 'A directory that is no clone names no commit.');
    }

    /**
     * The JSON run judges what the console run judged: when it writes no
     * part, the sweep says so and is not clean, rather than letting the
     * repository fall silently out of the site's findings.
     */
    #[Test]
    public function test_a_json_run_that_writes_no_part_is_reported(): void
    {
        // A directory where the part should go: the linter cannot write it.
        mkdir($this->root.'/parts/ownerA__repoNew.json', 0o777, true);

        [$code, $output] = $this->script(['--only', 'ownerA']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('ownerA/repoNew', $output);
        $this->assertStringContainsString('JSON part', $output);
    }

    #[Test]
    public function test_no_json_skips_the_json_parts(): void
    {
        [, $output] = $this->script(['--no-json']);

        $this->assertFileExists($this->root.'/parts/ownerA__repoNew.log', $output);
        $this->assertFileDoesNotExist($this->root.'/parts/ownerA__repoNew.json');
    }

    /**
     * @return iterable<string, array{repository: string, part: string, arguments: list<string>}>
     */
    public static function provideRepositoriesWithADynamicArgument(): iterable
    {
        // Judged under its own composer.json: the option before another.
        yield 'a repository that requires a PHP' => ['repository' => 'corpus/ownerD/repoClean', 'part' => 'ownerD__repoClean', 'arguments' => ['--report-dynamic', '--only', 'ownerD']];
        // Judged under the fallback PHP: the option last.
        yield 'a repository that requires none' => ['repository' => 'corpus/ownerC/repoBare', 'part' => 'ownerC__repoBare', 'arguments' => ['--only', 'ownerC', '--report-dynamic']];
    }

    /**
     * --report-dynamic is a flag of the sweep, passed on to the linter for
     * both parts of each repository: the console part and the JSON part
     * report each pattern argument built at run time. Without it neither
     * does. Such a report is an info: the exit code of the repository does
     * not move.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideRepositoriesWithADynamicArgument')]
    public function test_report_dynamic_reaches_the_console_part_and_the_json_part(string $repository, string $part, array $arguments): void
    {
        file_put_contents($this->root.'/'.$repository.'/dynamic.php', "<?php\n\npreg_match(\$re, \$x);\n");
        $message = 'The pattern is built at run time: it is not verified.';

        [$code, $output] = $this->script(array_values(array_diff($arguments, ['--report-dynamic'])));

        $exit = $this->line((string) file_get_contents($this->root.'/corpus.log'), '### '.$repository);
        $this->assertStringNotContainsString($message, (string) file_get_contents($this->root.'/parts/'.$part.'.log'), $output);
        $this->assertNotContains('regex.lint.source.dynamic', self::issueIds($this->jsonPart($part, $output)));

        [$reportedCode, $output] = $this->script($arguments);

        $this->assertSame($code, $reportedCode, $output);
        $this->assertSame($exit, $this->line((string) file_get_contents($this->root.'/corpus.log'), '### '.$repository), $output);
        $this->assertStringContainsString($message, (string) file_get_contents($this->root.'/parts/'.$part.'.log'), $output);
        $this->assertContains('regex.lint.source.dynamic', self::issueIds($this->jsonPart($part, $output)), $output);
    }

    #[Test]
    public function test_the_json_plan_is_the_console_plan_written_as_json(): void
    {
        $this->loadScriptFunctions();

        $plan = jsonPlan(planRepositoryLint($this->root.'/corpus/ownerC/repoBare', '8.1', '/tmp/ownerC__repoBare.log'), '/tmp/ownerC__repoBare.json');
        $this->assertNull($plan['env']);
        $this->assertSame(
            ['lint', $this->root.'/corpus/ownerC/repoBare', '--php-version', '8.1', '--redos', '--redos-mode=confirmed', '--output', '/tmp/ownerC__repoBare.json', '--format=json'],
            $plan['args'],
            'Same target, same analysis, no colors, another file.',
        );
    }

    #[Test]
    public function test_plan_uses_composer_env_or_the_fallback_flag(): void
    {
        $this->loadScriptFunctions();

        $plan = planRepositoryLint($this->root.'/corpus/ownerA/repoNew', '8.1', '/tmp/ownerA__repoNew.log');
        $this->assertSame($this->root.'/corpus/ownerA/repoNew/composer.json', $plan['env']);
        $this->assertFalse($plan['fallback']);
        $this->assertSame(['COLUMNS' => '120'], $plan['environment']);
        $this->assertSame(
            ['--ansi', 'lint', $this->root.'/corpus/ownerA/repoNew', '--redos', '--redos-mode=confirmed', '--output', '/tmp/ownerA__repoNew.log'],
            $plan['args'],
        );

        $plan = planRepositoryLint($this->root.'/corpus/ownerC/repoBare', '8.1', '/tmp/ownerC__repoBare.log');
        $this->assertNull($plan['env']);
        $this->assertTrue($plan['fallback']);
        $this->assertSame(['COLUMNS' => '120'], $plan['environment']);
        $this->assertSame(
            ['--ansi', 'lint', $this->root.'/corpus/ownerC/repoBare', '--php-version', '8.1', '--redos', '--redos-mode=confirmed', '--output', '/tmp/ownerC__repoBare.log'],
            $plan['args'],
        );
    }

    #[Test]
    public function test_extract_target_line_strips_ansi_and_keeps_the_source(): void
    {
        $this->loadScriptFunctions();

        $console = "\e[1mTarget       \e[0m : PHP \e[33m8.1\e[0m, PCRE2 \e[33m10.39\e[0m (/tmp/x/corpus/ownerB/repoOld/composer.json require.php)\n";

        $this->assertSame(
            'PHP 8.1, PCRE2 10.39 (/tmp/x/corpus/ownerB/repoOld/composer.json require.php)',
            extractTargetLine($console),
        );
        $this->assertSame('', extractTargetLine("Runtime : PHP 8.4\n"));
    }

    #[Test]
    public function test_section_header_normalizes_the_source_path(): void
    {
        $this->loadScriptFunctions();

        $this->assertSame(
            '### corpus/ownerB/repoOld — Target: PHP 8.1, PCRE2 10.39 (composer.json require.php) — exit 1',
            sectionHeader(
                'corpus/ownerB/repoOld',
                'PHP 8.1, PCRE2 10.39 (/tmp/x/corpus/ownerB/repoOld/composer.json require.php)',
                1,
                false,
            ),
        );
    }

    #[Test]
    public function test_count_severities_reads_the_padded_badges(): void
    {
        $this->loadScriptFunctions();

        $part = "corpus/ownerA/repoNew/patterns.php:3:12\n".
            "    → /ab{1}c/\n".
            "   WARN  Quantifier is redundant; it matches exactly once.\n".
            "   TIP \n".
            "       - /ab{1}c/\n".
            "corpus/ownerB/repoOld/patterns.php:3:12\n".
            "   FAIL  Invalid or unsupported Unicode property\n";

        $this->assertSame(
            ['fail' => 1, 'warn' => 1, 'tip' => 1],
            countSeverities($part),
        );
    }

    /**
     * The suite loads bin/corpus as well, for its own functions: the two
     * scripts declare nothing under the same name, or the process dies on
     * the second one, whichever test needs it first.
     */
    #[Test]
    public function test_the_script_loads_beside_bin_corpus(): void
    {
        if (!\defined('CORPUS_INCLUDED')) {
            \define('CORPUS_INCLUDED', true);
        }
        require_once \dirname(__DIR__, 3).'/bin/corpus';
        $this->loadScriptFunctions();

        $this->assertTrue(\function_exists('deriveTargetPath'));
        $this->assertTrue(\function_exists('requirePhpConstraint'));
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: string}
     */
    private function script(array $arguments): array
    {
        $command = [
            \PHP_BINARY,
            \dirname(__DIR__, 3).'/bin/corpus-lint',
            '--root', $this->root,
            '--output', $this->root.'/corpus.log',
            '--parts', $this->root.'/parts',
            ...$arguments,
        ];
        $process = proc_open($command, ProcessPipes::descriptors(), $pipes);
        $this->assertIsResource($process);
        $output = Newlines::lf(implode('', ProcessPipes::drain($pipes)));
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    /**
     * @return array{target: array{php: string}, results: list<array{line: int, issues: list<array{issue_id: string}>}>, head?: string}
     */
    private function jsonPart(string $name, string $output): array
    {
        $this->assertFileExists($this->root.'/parts/'.$name.'.json', $output);
        /** @var array{target: array{php: string}, results: list<array{line: int, issues: list<array{issue_id: string}>}>, head?: string} $part */
        $part = json_decode((string) file_get_contents($this->root.'/parts/'.$name.'.json'), true, 512, \JSON_THROW_ON_ERROR);

        return $part;
    }

    /**
     * The identifier of every issue of a JSON part.
     *
     * @param array{target: array{php: string}, results: list<array{line: int, issues: list<array{issue_id: string}>}>, head?: string} $part
     *
     * @return list<string>
     */
    private static function issueIds(array $part): array
    {
        $ids = [];
        foreach ($part['results'] as $result) {
            array_push($ids, ...array_column($result['issues'], 'issue_id'));
        }

        return $ids;
    }

    private function loadScriptFunctions(): void
    {
        if (!\defined('CORPUS_LINT_INCLUDED')) {
            \define('CORPUS_LINT_INCLUDED', true);
            require \dirname(__DIR__, 3).'/bin/corpus-lint';
        }
    }

    private function line(string $haystack, string $prefix): string
    {
        foreach (explode("\n", $haystack) as $line) {
            if (str_starts_with($line, $prefix)) {
                return $line;
            }
        }

        return '';
    }
}
