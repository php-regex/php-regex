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

namespace PHPRegex\Tests\Unit\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A pull request runs what its changes can affect: the prose (the site
 * under docs/, the READMEs, the changelogs, the upgrade guide, the community
 * files) is read by the spelling check and the documentation tests, by the
 * link check when the site changes, and by nothing else; the tools' settings
 * (the review bot, Dependabot, the workflow audit, the dictionary, the
 * editor and the commit template) are read by those tools alone. The
 * workflow that judges the code, ci.yml, stays out of a pull request that
 * changes the prose or those settings alone, and with it every workflow it
 * calls, which no pull request starts by itself.
 */
#[Group('documentation')]
final class PullRequestScopeTest extends TestCase
{
    /**
     * The paths a pull request changes without a line of code changing.
     */
    private const PROSE = [
        'docs/**',
        'art/**',
        'README.md',
        'CHANGELOG.md',
        'UPGRADE-2.0.md',
        'CONTRIBUTING.md',
        'CODE_OF_CONDUCT.md',
        'SECURITY.md',
        'TODO.md',
        'LICENSE',
        'src/*/README.md',
        'src/*/CHANGELOG.md',
        '.github/organization/**',
        '.github/ISSUE_TEMPLATE/**',
        '.github/PULL_REQUEST_TEMPLATE.md',
        '.github/FUNDING.yml',
        '.github/CODEOWNERS',
    ];

    /**
     * The tools' settings no code workflow reads: the review bot's, the
     * dependency updates', the workflow audit's (its own workflow reads it),
     * the dictionary (the spelling check runs on every pull request), the
     * editor's and the commit template.
     */
    private const SETTINGS = [
        '.github/dependabot.yml',
        '.github/zizmor.yml',
        '.coderabbit.yaml',
        '.editorconfig',
        '.gitmessage',
        '_typos.toml',
    ];

    /**
     * The workflow that judges the code: it stays out of a pull request
     * that changes the prose or the tools' settings alone, and calls, stage
     * after stage, the workflows that hold the checks (the suite, the
     * engines, the static analysis, the packages, the coverage, the
     * benchmarks, the public API, the twin).
     */
    private const CODE = [
        'ci.yml',
    ];

    /**
     * The workflows that run on a pull request for what it changes, each
     * scoped by its own list: the prose readers, the demo applications, the
     * workflow checks, the playground's PHP engine rebuild, and the workflow
     * that reports CI for a pull request ci.yml stays out of.
     */
    private const SCOPED = [
        'ci-prose.yml',
        'documentation.yml',
        'docs-links.yml',
        'spelling.yml',
        'demo.yml',
        'workflows.yml',
        'php-engine.yml',
    ];

    /**
     * The PHP files the prose carries on purpose: the playground's driver
     * and the class loader it shares with the runnable examples, which the
     * documentation workflow tests and bundles.
     */
    private const PROSE_CODE = ['docs/assets/playground/autoload.php', 'docs/assets/playground/driver.php'];

    /**
     * A workflow a pull request starts has chosen its scope: it judges the
     * code and stays out of a prose change, or it names the paths it reads.
     */
    #[Test]
    public function test_every_workflow_a_pull_request_starts_has_chosen_its_scope(): void
    {
        $started = [];
        foreach (glob(self::root().'/.github/workflows/*.yml') ?: [] as $path) {
            if (1 === preg_match('~^  pull_request:~m', (string) file_get_contents($path))) {
                $started[] = basename($path);
            }
        }
        sort($started);
        $known = [...self::CODE, ...self::SCOPED];
        sort($known);

        $this->assertSame($known, $started, 'A workflow a pull request starts is listed here, as judging the code or as scoped; a check of the code is a stage of ci.yml.');
    }

    /**
     * @return iterable<string, array{workflow: string}>
     */
    public static function provideCodeWorkflows(): iterable
    {
        foreach (self::CODE as $workflow) {
            yield $workflow => ['workflow' => $workflow];
        }
    }

    #[Test]
    #[DataProvider('provideCodeWorkflows')]
    public function test_a_code_workflow_stays_out_of_a_pull_request_changing_the_prose_or_the_settings_alone(string $workflow): void
    {
        $block = self::pullRequestBlock($workflow);

        $this->assertMatchesRegularExpression('~^    branches: \[ 2\.x \]$~m', $block, $workflow);
        $this->assertSame([...self::PROSE, ...self::SETTINGS], self::listUnder('paths-ignore', $block), $workflow.' ignores the prose, then the settings, each list as is.');
        $this->assertStringNotContainsString("\n    paths:", $block, $workflow.' names what it ignores, not what it reads.');
    }

    #[Test]
    public function test_the_documentation_tests_run_on_a_pull_request_changing_the_prose(): void
    {
        $workflow = self::workflow('documentation.yml');
        $block = self::pullRequestBlock('documentation.yml');

        $this->assertMatchesRegularExpression('~^    branches: \[ 2\.x \]$~m', $block);
        // The prose, plus what only this workflow runs: the trace module's
        // sources (rebuilt and compared with the bundle), the two bundle
        // scripts and the pinned traces the Node check reads.
        $expected = self::PROSE;
        array_splice($expected, array_search('art/**', $expected, true) + 1, 0, ['wasm/**', 'bin/playground-bundle', 'bin/playground-check', 'tests/Documentation/Fixtures/pcre2-trace/**']);
        $this->assertSame($expected, self::listUnder('paths', $block), 'The documentation tests read the prose, the module sources and what the bundle check reads.');
        $this->assertStringNotContainsString("\n  push:", $workflow, 'A push to the branch runs the whole suite, these tests in it.');
        $this->assertStringContainsString("\n  workflow_dispatch:\n", $workflow);
        $this->assertStringContainsString("permissions:\n  contents: read\n", $workflow);
        $this->assertStringNotContainsString(': write', $workflow);
        $this->assertStringContainsString('run: tools/phpunit/vendor/bin/phpunit --colors=always --group documentation', $workflow);
    }

    #[Test]
    public function test_the_spelling_check_runs_on_every_pull_request(): void
    {
        $block = self::pullRequestBlock('spelling.yml');

        $this->assertMatchesRegularExpression('~^    branches: \[ 2\.x \]$~m', $block);
        $this->assertStringNotContainsString('paths', $block, 'The spelling check reads the prose and the sources: every pull request runs it.');
    }

    #[Test]
    public function test_the_workflow_checks_run_when_a_workflow_or_an_action_changes(): void
    {
        $block = self::pullRequestBlock('workflows.yml');

        $this->assertSame(
            ['.github/workflows/**', '.github/actions/**', '.github/zizmor.yml', 'src/*/.github/**', 'action.yml'],
            self::listUnder('paths', $block),
            'The checks read the workflows and the local actions: the community files under .github/ do not start them.',
        );
    }

    /**
     * The playground's PHP engine takes about an hour to rebuild: it is
     * rebuilt when its recipe, its served files or the workflow change, and
     * the documentation tests compare the served files with the manifest on
     * every other change to the site.
     */
    #[Test]
    public function test_the_php_engine_is_rebuilt_when_its_recipe_or_its_files_change(): void
    {
        $workflow = self::workflow('php-engine.yml');
        $block = self::pullRequestBlock('php-engine.yml');

        $this->assertMatchesRegularExpression('~^    branches: \[ 2\.x \]$~m', $block);
        $this->assertSame(
            ['wasm/php-wasm/**', 'docs/assets/php-wasm/**', 'docs/assets/php-wasm-mbstring/**', '.github/workflows/php-engine.yml'],
            self::listUnder('paths', $block),
            'The rebuild reads the recipe, the served files and itself.',
        );
        $this->assertStringContainsString("\n  workflow_dispatch:\n", $workflow);
        $this->assertStringContainsString("permissions:\n  contents: read\n", $workflow);
        $this->assertStringNotContainsString(': write', $workflow);
        $this->assertStringContainsString('run: wasm/php-wasm/build.sh 8.6.0 --check', $workflow);
    }

    #[Test]
    public function test_the_demo_applications_stay_out_of_a_pull_request_changing_a_package_readme(): void
    {
        $paths = self::listUnder('paths', self::pullRequestBlock('demo.yml'));

        $this->assertContains('src/**', $paths);
        $this->assertContains('!src/*/README.md', $paths);
        $this->assertContains('!src/*/CHANGELOG.md', $paths);
    }

    /**
     * The prose holds no code: a tracked file the prose patterns match is
     * never a PHP file, a test, a manifest or a configuration the code
     * workflows judge, the playground's driver and class loader aside.
     */
    #[Test]
    public function test_the_prose_holds_no_code(): void
    {
        exec('git -C '.escapeshellarg(self::root()).' ls-files', $tracked, $code);
        $this->assertSame(0, $code);
        $this->assertNotSame([], $tracked);

        $patterns = array_map(self::globToRegex(...), self::PROSE);
        $prose = array_values(array_filter($tracked, static function (string $path) use ($patterns): bool {
            foreach ($patterns as $pattern) {
                if (1 === preg_match($pattern, $path)) {
                    return true;
                }
            }

            return false;
        }));

        $this->assertContains('docs/index.md', $prose);
        $this->assertContains('src/Parser/README.md', $prose);
        foreach (self::PROSE_CODE as $path) {
            $this->assertContains($path, $prose);
        }
        foreach (array_diff($prose, self::PROSE_CODE) as $path) {
            // A PHP file ends with .php, not a file whose name holds it (the
            // card drawn for the findings of scrivo/highlight.php).
            $this->assertDoesNotMatchRegularExpression('~\.php$~', $path, $path.' is code, not prose.');
            // A manifest is a file named composer.json, not a file whose name
            // ends so (the findings of composer/composer).
            $this->assertDoesNotMatchRegularExpression('~^(tests|bin|tools|phar|build|demo)/|(?:^|/)composer\.json(?:/|$)|\.neon$|\.dist$~', $path, $path.' is code, not prose.');
        }
    }

    /**
     * A setting the code workflows ignore is a tracked file no package
     * ships: a test or an install that reads it would read a file the
     * archive leaves out.
     */
    #[Test]
    public function test_the_settings_are_tracked_and_no_package_ships_them(): void
    {
        exec('git -C '.escapeshellarg(self::root()).' ls-files', $tracked, $code);
        $this->assertSame(0, $code);
        $attributes = (string) file_get_contents(self::root().'/.gitattributes');

        foreach (self::SETTINGS as $path) {
            $this->assertContains($path, $tracked, $path.' is a tracked file.');
            $this->assertStringNotContainsString('.php', $path, $path.' is code, not a setting.');
            $exported = 1 === preg_match('~^/'.preg_quote($path, '~').'\s+export-ignore$~m', $attributes)
                || (str_starts_with($path, '.github/') && 1 === preg_match('~^/\.github\s+export-ignore$~m', $attributes));
            $this->assertTrue($exported, $path.' is left out of the archive.');
        }
    }

    /**
     * The lines of the list under a key of the pull request block, as
     * "      - 'docs/**'".
     *
     * @return list<string>
     */
    private static function listUnder(string $key, string $block): array
    {
        if (1 !== preg_match('~^    '.preg_quote($key, '~').":\n((?:      - '[^']+'\n)+)~m", $block, $match)) {
            return [];
        }
        preg_match_all("~^      - '([^']+)'$~m", $match[1], $items);

        return $items[1];
    }

    private static function pullRequestBlock(string $workflow): string
    {
        $source = self::workflow($workflow);
        self::assertSame(1, preg_match('~^  pull_request:\n((?:    .*\n)+)~m', $source, $match), $workflow.' runs on a pull request.');

        return $match[1];
    }

    private static function workflow(string $name): string
    {
        return (string) file_get_contents(self::root().'/.github/workflows/'.$name);
    }

    /**
     * A workflow path pattern as a regular expression: "**" crosses
     * directories, "*" stays in one.
     */
    private static function globToRegex(string $glob): string
    {
        $regex = str_replace(['\*\*', '\*'], ['.*', '[^/]*'], preg_quote($glob, '~'));

        return '~^'.$regex.'$~';
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }
}
