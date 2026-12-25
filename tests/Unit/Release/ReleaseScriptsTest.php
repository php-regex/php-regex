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

use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\TestUtils\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * bin/bump, bin/release and bin/status, run against a scratch copy of the
 * files they read: no network, no tag, no push.
 */
// The scripts under bin/ are bash scripts, started without a shell.
#[RequiresOperatingSystem('Linux|Darwin')]
#[Group('documentation')]
final class ReleaseScriptsTest extends TestCase
{
    private const CHANGELOG = <<<'MD'
        # Changelog

        ## [2.0.0] - Unreleased

        ### Added

        - Something.

        ## [1.3.0] - 2026-01-12

        ### Added

        - Something older.

        MD;

    /**
     * The install story before the first stable release: the packages are
     * `2.x-dev`, so the consuming project allows the dev channel first.
     */
    private const PRODUCT = <<<'YAML'
        release: 2.x
        version: 2.0.0-DEV
        stable: false
        version_label: 2.x pre-release
        php_floor: '8.1'

        YAML;

    private const README = <<<'MD'
        # PHPRegex

        ## 2.0 is coming

        The focused packages are published as `2.x-dev`; shape the release with us:

        ```bash
        composer config minimum-stability dev
        composer config prefer-stable true
        composer require --dev php-regex/regex-cli:2.x-dev
        ```

        ## Getting started

        ```bash
        # Install the CLI
        composer config minimum-stability dev
        composer config prefer-stable true
        composer require --dev php-regex/regex-cli:2.x-dev

        # Try it
        vendor/bin/regex explain '/a/'
        ```

        MD;

    /**
     * The README once a stable release exists: the pre-release section is
     * gone, and the install command names the package alone.
     */
    private const README_STABLE = <<<'MD'
        # PHPRegex

        ## Getting started

        ```bash
        # Install the CLI
        composer require --dev php-regex/regex-cli

        # Try it
        vendor/bin/regex explain '/a/'
        ```

        MD;

    /**
     * A page that says how to install before the first stable release, in
     * a block of its own, between two comments a reader does not see.
     */
    private const GUIDE = <<<'MD'
        # Upgrading

        Install the toolkit.

        <!-- dev-channel -->
        Until 2.0.0 is tagged, pin the development branch:

        ```bash
        composer require php-regex/regex-toolkit:2.x-dev
        ```
        <!-- /dev-channel -->

        Every package runs on PHP 8.1.

        MD;

    private const GUIDE_STABLE = <<<'MD'
        # Upgrading

        Install the toolkit.

        Every package runs on PHP 8.1.

        MD;

    /**
     * The identity bin/release tags with: a CI runner has none of its own.
     */
    private const IDENTITY = ['GIT_AUTHOR_NAME' => 't', 'GIT_AUTHOR_EMAIL' => 't@t', 'GIT_COMMITTER_NAME' => 't', 'GIT_COMMITTER_EMAIL' => 't@t'];

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/php-regex-release-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/src/Toolkit', 0o777, true);
        file_put_contents($this->root.'/src/Toolkit/Regex.php', "<?php\n\nfinal class Regex\n{\n    public const VERSION = '2.0.0-DEV';\n    public const VERSION_ID = 20000;\n}\n");
        file_put_contents($this->root.'/CHANGELOG.md', self::CHANGELOG);
        mkdir($this->root.'/docs/_data', 0o777, true);
        mkdir($this->root.'/docs/guides', 0o777, true);
        file_put_contents($this->root.'/docs/_data/product.yml', self::PRODUCT);
        file_put_contents($this->root.'/README.md', self::README);
        file_put_contents($this->root.'/docs/llms.txt', "# PHPRegex\n\nInstall: composer require --dev php-regex/regex-cli:2.x-dev for the CLI\n");
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root, $this->root.'.origin.git');
    }

    #[Test]
    public function test_bump_refuses_a_version_that_is_not_semver(): void
    {
        [$code, $output] = $this->script('bump', 'v2.1');

        $this->assertSame(2, $code);
        $this->assertStringContainsString('not a version', $output);
    }

    #[Test]
    public function test_bump_refuses_a_version_that_does_not_move_forward(): void
    {
        [$code, $output] = $this->script('bump', '1.9.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('2.0.0-DEV', $output);
        $this->assertSame(self::CHANGELOG, $this->changelog());
    }

    #[Test]
    public function test_bump_sets_the_version_and_dates_the_unreleased_section(): void
    {
        [$code] = $this->script('bump', '--date', '2026-10-01', '2.0.0');

        $this->assertSame(0, $code);
        $this->assertSame('2.0.0', $this->version());
        $this->assertStringContainsString("## [2.0.0] - 2026-10-01\n", $this->changelog());
        $this->assertStringNotContainsString('Unreleased', $this->changelog());
    }

    #[Test]
    public function test_bump_names_the_section_after_the_released_version(): void
    {
        [$code] = $this->script('bump', '--date', '2026-10-01', '2.1.0');

        $this->assertSame(0, $code);
        $this->assertStringContainsString("## [2.1.0] - 2026-10-01\n", $this->changelog());
    }

    #[Test]
    public function test_bump_leaves_the_changelog_alone_for_a_pre_release(): void
    {
        [$code] = $this->script('bump', '2.0.0-BETA1');

        $this->assertSame(0, $code);
        $this->assertSame('2.0.0-BETA1', $this->version());
        $this->assertSame(self::CHANGELOG, $this->changelog());
    }

    #[Test]
    public function test_bump_dry_run_changes_nothing(): void
    {
        [$code, $output] = $this->script('bump', '--dry-run', '2.0.0');

        $this->assertSame(0, $code);
        $this->assertSame('2.0.0-DEV', $this->version());
        $this->assertSame(self::CHANGELOG, $this->changelog());
        $this->assertStringContainsString('src/Toolkit/Regex.php', $output);
        $this->assertStringContainsString('CHANGELOG.md', $output);
    }

    #[Test]
    public function test_bump_next_opens_the_following_version(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        [$code] = $this->script('bump', '--next', '2.0.1');

        $this->assertSame(0, $code);
        $this->assertSame('2.0.1-DEV', $this->version());
        $this->assertStringContainsString("## [2.0.1] - Unreleased\n\n## [2.0.0] - 2026-10-01\n", $this->changelog());
    }

    #[Test]
    public function test_bump_keeps_the_version_id_in_step(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        [$code] = $this->script('bump', '--next', '2.1.3');

        $this->assertSame(0, $code);
        $this->assertSame('2.1.3-DEV', $this->version());
        $this->assertStringContainsString('public const VERSION_ID = 20103;', (string) file_get_contents($this->root.'/src/Toolkit/Regex.php'));
    }

    /**
     * The first final release moves every install command of the docs from
     * the dev channel to the package alone, in the same bump: the pages read
     * product.yml, which also carries the version the sample outputs of the
     * docs print, and the README and llms.txt are rewritten.
     */
    #[Test]
    public function test_bump_of_a_final_version_switches_the_install_story_to_the_release(): void
    {
        [$code, $output] = $this->script('bump', '--date', '2026-10-01', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertSame(self::README_STABLE, (string) file_get_contents($this->root.'/README.md'));
        $this->assertSame("# PHPRegex\n\nInstall: composer require --dev php-regex/regex-cli for the CLI\n", (string) file_get_contents($this->root.'/docs/llms.txt'));
        $this->assertSame("release: 2.x\nversion: 2.0.0\nstable: true\nversion_label: 2.0.0\nphp_floor: '8.1'\n", (string) file_get_contents($this->root.'/docs/_data/product.yml'));
        $this->assertStringContainsString('README.md', $output);
        $this->assertStringContainsString('docs/_data/product.yml: version: 2.0.0, stable: true, version_label: 2.0.0', $output);
    }

    /**
     * The upgrade guide and the organization's profile say it between two
     * comments: the first final release takes the block away, and a run
     * that finds none changes nothing.
     */
    #[Test]
    public function test_bump_of_a_final_version_takes_the_dev_channel_out_of_the_guide_and_the_profile(): void
    {
        $guide = $this->root.'/UPGRADE-2.0.md';
        $profile = $this->root.'/.github/organization/profile/README.md';
        mkdir(\dirname($profile), 0o777, true);
        file_put_contents($guide, self::GUIDE);
        file_put_contents($profile, self::GUIDE);

        [$code, $output] = $this->script('bump', '2.0.0-RC1');
        $this->assertSame(0, $code, $output);
        $this->assertSame(self::GUIDE, (string) file_get_contents($guide));
        $this->assertSame(self::GUIDE, (string) file_get_contents($profile));

        [$code, $output] = $this->script('bump', '--dry-run', '2.0.0');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('UPGRADE-2.0.md: the dev channel removed', $output);
        $this->assertStringContainsString('.github/organization/profile/README.md: the dev channel removed', $output);
        $this->assertSame(self::GUIDE, (string) file_get_contents($guide));

        [$code, $output] = $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->assertSame(0, $code, $output);
        $this->assertSame(self::GUIDE_STABLE, (string) file_get_contents($guide));
        $this->assertSame(self::GUIDE_STABLE, (string) file_get_contents($profile));

        $this->script('bump', '--next', '2.0.1');
        [$code, $output] = $this->script('bump', '--date', '2026-12-01', '2.0.1');
        $this->assertSame(0, $code, $output);
        $this->assertSame(self::GUIDE_STABLE, (string) file_get_contents($guide));
        $this->assertStringNotContainsString('dev channel', $output);
    }

    /**
     * A block nobody closed would take the rest of the page with it: the
     * bump names the page and stops before it writes anything.
     */
    #[Test]
    public function test_bump_refuses_a_dev_channel_block_left_open(): void
    {
        $guide = $this->root.'/UPGRADE-2.0.md';
        $open = str_replace("<!-- /dev-channel -->\n", '', self::GUIDE);
        file_put_contents($guide, $open);

        [$code, $output] = $this->script('bump', '--date', '2026-10-01', '2.0.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('UPGRADE-2.0.md', $output);
        $this->assertStringContainsString('dev-channel', $output);
        $this->assertSame($open, (string) file_get_contents($guide));
        $this->assertSame('2.0.0-DEV', $this->version());
        $this->assertSame(self::README, (string) file_get_contents($this->root.'/README.md'));
    }

    /**
     * The pages themselves, bumped: none still tells its reader to install
     * the development branch, or that the release is to come.
     */
    #[Test]
    public function test_no_page_speaks_of_the_dev_channel_once_a_final_version_is_bumped(): void
    {
        $pages = ['README.md', 'UPGRADE-2.0.md', 'docs/llms.txt', '.github/organization/profile/README.md'];
        mkdir($this->root.'/.github/organization/profile', 0o777, true);
        foreach ($pages as $page) {
            copy(\dirname(__DIR__, 3).'/'.$page, $this->root.'/'.$page);
        }

        [$code, $output] = $this->script('bump', '--date', '2026-10-01', '2.0.0');

        $this->assertSame(0, $code, $output);
        foreach ($pages as $page) {
            $text = (string) file_get_contents($this->root.'/'.$page);
            $this->assertDoesNotMatchRegularExpression('/:2\.x-dev|minimum-stability|is coming|dev-channel|Until 2\.0\.0 is tagged/', $text, $page);
            $this->assertStringNotContainsString("\n\n\n", $text, $page);
        }
    }

    #[Test]
    public function test_bump_of_a_pre_release_keeps_the_dev_channel_and_names_itself_as_the_version(): void
    {
        [$code, $output] = $this->script('bump', '2.0.0-RC1');

        $this->assertSame(0, $code, $output);
        $this->assertSame(self::README, (string) file_get_contents($this->root.'/README.md'));
        $this->assertSame(str_replace('version: 2.0.0-DEV', 'version: 2.0.0-RC1', self::PRODUCT), (string) file_get_contents($this->root.'/docs/_data/product.yml'));
    }

    #[Test]
    public function test_bump_next_keeps_the_stable_install_story_and_names_the_next_version(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        [$code, $output] = $this->script('bump', '--next', '2.0.1');

        $this->assertSame(0, $code, $output);
        $this->assertSame(self::README_STABLE, (string) file_get_contents($this->root.'/README.md'));
        $this->assertSame("release: 2.x\nversion: 2.0.0\nstable: true\nversion_label: 2.0.0\nphp_floor: '8.1'\n", (string) file_get_contents($this->root.'/docs/_data/product.yml'), 'The docs print the released version, which the installed package reports, not the next one the tree moves to.');
    }

    /**
     * A pre-release after a stable release moves the tree, not the docs:
     * the installed package still reports the stable version.
     */
    #[Test]
    public function test_a_pre_release_after_a_stable_release_leaves_the_version_the_docs_print(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->script('bump', '--next', '2.1.0');
        [$code, $output] = $this->script('bump', '2.1.0-RC1');

        $this->assertSame(0, $code, $output);
        $this->assertSame('2.1.0-RC1', $this->version());
        $this->assertSame("release: 2.x\nversion: 2.0.0\nstable: true\nversion_label: 2.0.0\nphp_floor: '8.1'\n", (string) file_get_contents($this->root.'/docs/_data/product.yml'));
        $this->assertStringNotContainsString('product.yml', $output);
    }

    /**
     * A later final release, after the switch, keeps the install story and
     * names itself: nothing of the first release's switch is repeated.
     */
    #[Test]
    public function test_a_later_final_bump_names_itself_and_leaves_the_switched_story_alone(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->script('bump', '--next', '2.1.0');
        [$code, $output] = $this->script('bump', '--date', '2026-12-01', '2.1.0');

        $this->assertSame(0, $code, $output);
        $this->assertSame(self::README_STABLE, (string) file_get_contents($this->root.'/README.md'));
        $this->assertSame("release: 2.x\nversion: 2.1.0\nstable: true\nversion_label: 2.1.0\nphp_floor: '8.1'\n", (string) file_get_contents($this->root.'/docs/_data/product.yml'));
        $this->assertStringContainsString('docs/_data/product.yml: version: 2.1.0, version_label: 2.1.0', $output);
        $this->assertStringNotContainsString('README.md', $output);
    }

    #[Test]
    public function test_bump_dry_run_names_the_install_story_of_a_final_version(): void
    {
        [$code, $output] = $this->script('bump', '--dry-run', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertSame(self::README, (string) file_get_contents($this->root.'/README.md'));
        $this->assertSame(self::PRODUCT, (string) file_get_contents($this->root.'/docs/_data/product.yml'));
        $this->assertStringContainsString('README.md', $output);
        $this->assertStringContainsString('docs/llms.txt', $output);
        $this->assertStringContainsString('docs/_data/product.yml: version: 2.0.0, stable: true, version_label: 2.0.0', $output);
    }

    /**
     * A bump that stopped halfway can run again: the version the code
     * reports is written last, so the version check still lets it in, and
     * every rewrite before it is one that holds already-rewritten files
     * as they are.
     */
    #[Test]
    public function test_a_final_bump_that_stopped_halfway_runs_again_to_the_end(): void
    {
        file_put_contents($this->root.'/docs/_data/product.yml', str_replace('stable: false', 'stable: true', self::PRODUCT));

        [$code, $output] = $this->script('bump', '--date', '2026-10-01', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertSame('2.0.0', $this->version());
        $this->assertSame(self::README_STABLE, (string) file_get_contents($this->root.'/README.md'));
        $this->assertSame("# PHPRegex\n\nInstall: composer require --dev php-regex/regex-cli for the CLI\n", (string) file_get_contents($this->root.'/docs/llms.txt'));
        $this->assertSame("release: 2.x\nversion: 2.0.0\nstable: true\nversion_label: 2.0.0\nphp_floor: '8.1'\n", (string) file_get_contents($this->root.'/docs/_data/product.yml'));
    }

    /**
     * The CHANGELOG is written before the version the code reports: a
     * retry finds the section already dated and leaves it so.
     */
    #[Test]
    public function test_a_final_bump_that_stopped_after_the_changelog_runs_again_to_the_end(): void
    {
        file_put_contents($this->root.'/CHANGELOG.md', str_replace('## [2.0.0] - Unreleased', '## [2.0.0] - 2026-10-01', self::CHANGELOG));

        [$code, $output] = $this->script('bump', '--date', '2026-10-02', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertSame('2.0.0', $this->version());
        $this->assertStringContainsString("## [2.0.0] - 2026-10-01\n", $this->changelog());
        $this->assertStringNotContainsString('2026-10-02', $this->changelog());
        $this->assertStringContainsString('CHANGELOG.md: ## [2.0.0] already dated', $output);
    }

    #[Test]
    public function test_bump_refuses_a_product_file_without_the_stable_or_version_key(): void
    {
        foreach (["release: 2.x\nversion: 2.0.0-DEV\n" => 'stable', "release: 2.x\nstable: false\n" => 'version'] as $product => $missing) {
            file_put_contents($this->root.'/docs/_data/product.yml', $product);

            [$code, $output] = $this->script('bump', '--date', '2026-10-01', '2.0.0');

            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($missing, $output);
            $this->assertSame('2.0.0-DEV', $this->version());
        }
    }

    #[Test]
    public function test_release_refuses_a_final_version_whose_install_story_still_reads_the_dev_channel(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        file_put_contents($this->root.'/docs/_data/product.yml', self::PRODUCT);
        file_put_contents($this->root.'/README.md', self::README);
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('docs/_data/product.yml', $output);
        $this->assertStringContainsString('README.md', $output);
        $this->assertStringContainsString('bin/bump', $output);
    }

    /**
     * The dev channel left in one install command, the branch suffix alone
     * or in llms.txt, is enough to refuse the release.
     *
     * @return iterable<string, array{file: string, content: string}>
     */
    public static function provideDevChannelLeftovers(): iterable
    {
        yield 'the suffix alone in the README' => ['file' => 'README.md', 'content' => "# PHPRegex\n\n```bash\ncomposer require --dev php-regex/regex-cli:2.x-dev\n```\n"];
        yield 'the suffix in llms.txt' => ['file' => 'docs/llms.txt', 'content' => "Install: composer require --dev php-regex/regex-cli:2.x-dev\n"];
        yield 'the composer configuration in llms.txt' => ['file' => 'docs/llms.txt', 'content' => "composer config minimum-stability dev\ncomposer require --dev php-regex/regex-cli\n"];
    }

    #[Test]
    #[DataProvider('provideDevChannelLeftovers')]
    public function test_release_refuses_a_final_version_with_the_dev_channel_left_in_one_file(string $file, string $content): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        file_put_contents($this->root.'/'.$file, $content);
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString($file, $output);
        $this->assertStringContainsString('bin/bump', $output);
    }

    #[Test]
    public function test_release_refuses_a_version_the_code_does_not_carry(): void
    {
        $this->commit();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('2.0.0-DEV', $output);
    }

    #[Test]
    public function test_release_refuses_an_undated_changelog(): void
    {
        file_put_contents($this->root.'/src/Toolkit/Regex.php', str_replace('2.0.0-DEV', '2.0.0', (string) file_get_contents($this->root.'/src/Toolkit/Regex.php')));
        $this->commit();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('CHANGELOG', $output);
    }

    #[Test]
    public function test_release_refuses_a_dirty_tree(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        file_put_contents($this->root.'/stray.txt', 'x');

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('clean', $output);
    }

    #[Test]
    public function test_release_refuses_an_existing_tag(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->git('tag', 'v2.0.0');

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('v2.0.0', $output);
    }

    #[Test]
    public function test_release_dry_run_says_what_it_would_do(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('would tag v2.0.0', $output);
        $this->assertSame('', trim($this->git('tag', '--list')));
    }

    #[Test]
    public function test_release_dry_run_names_the_changelog_section_as_the_notes(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('release notes: the CHANGELOG section', $output);
    }

    #[Test]
    public function test_release_notes_summarize_a_section_too_long_for_github(): void
    {
        $entries = str_repeat("- A change described at length, as a major release lists many.\n", 2500);
        file_put_contents($this->root.'/CHANGELOG.md', str_replace("### Added\n\n- Something.\n", "Opening words of the release.\n\n### Added\n\n".$entries, self::CHANGELOG));
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('release notes: a summary linking CHANGELOG.md', $output);
        $this->assertStringContainsString('Opening words of the release.', $output);
        $this->assertStringContainsString('https://github.com/php-regex/php-regex/blob/v2.0.0/CHANGELOG.md', $output);
    }

    #[Test]
    public function test_release_dry_run_leaves_the_phar_to_the_release_workflow(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('phar.yml', $output);
        $this->assertStringNotContainsString('phar/build', $output);
    }

    #[Test]
    public function test_release_no_longer_takes_skip_phar(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '--skip-phar', '2.0.0');

        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString('--skip-phar', $output);
    }

    /**
     * The release is drafted before the tag leaves, and stays a draft: the
     * phar workflow the tag starts builds the phar, attests it, attaches it
     * and only then publishes the release, so the latest release never goes
     * without its phar.
     */
    #[Test]
    public function test_release_drafts_the_release_and_leaves_publishing_to_the_phar_workflow(): void
    {
        // A phar/build that fails if it is run, a gh that records each call
        // and whether the tag had reached origin by then.
        mkdir($this->root.'/phar');
        file_put_contents($this->root.'/phar/build', "#!/usr/bin/env bash
echo 'built locally' >&2
exit 1
");
        chmod($this->root.'/phar/build', 0o755);
        file_put_contents($this->root.'/.gitignore', "/fake/\n/gh.log\n");
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->publish();
        mkdir($this->root.'/fake');
        file_put_contents($this->root.'/fake/gh', "#!/usr/bin/env bash\npushed=no\ngit ls-remote --tags origin | grep -q 'refs/tags/v2.0.0' && pushed=yes\necho \"\$* [tag on origin: \$pushed]\" >> \"\$GH_LOG\"\n");
        chmod($this->root.'/fake/gh', 0o755);

        [$code, $output] = $this->runScript('release', ['--skip-ci', '2.0.0'], ['PATH' => $this->root.'/fake:'.getenv('PATH'), 'GH_LOG' => $this->root.'/gh.log', ...self::IDENTITY]);

        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('built locally', $output);
        $this->assertFileDoesNotExist($this->root.'/bin/regex.phar');
        $calls = file($this->root.'/gh.log', \FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($calls);
        $this->assertCount(1, $calls, implode("\n", $calls));
        $this->assertStringStartsWith('release create v2.0.0 --title ', $calls[0]);
        $this->assertStringContainsString('--draft', $calls[0]);
        $this->assertStringEndsWith('[tag on origin: no]', $calls[0]);
        $this->assertStringContainsString('refs/tags/v2.0.0', $this->git('ls-remote', '--tags', 'origin'));
        $this->assertStringContainsString('phar.yml', $output);
    }

    #[Test]
    public function test_release_refuses_a_head_origin_does_not_hold(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->publish();
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--allow-empty', '-m', 'not pushed');

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('HEAD is 1 commit ahead of origin/2.x', $output);
    }

    /**
     * What origin holds is read when the release runs, not when it was last
     * fetched: a commit pushed from elsewhere, then reset away here, leaves
     * HEAD on origin's history.
     */
    #[Test]
    public function test_release_reads_origin_as_it_stands_now(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();
        $this->publish();
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--allow-empty', '-m', 'pushed from elsewhere');
        $this->git('push', '-q', 'origin', 'HEAD:refs/heads/2.x');
        $this->git('update-ref', 'refs/remotes/origin/2.x', 'HEAD~1');

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(0, $code, $output);
    }

    #[Test]
    public function test_release_refuses_a_branch_origin_does_not_serve(): void
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        $this->commit();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.0.0');

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('cannot read 2.x from origin', $output);
    }

    #[Test]
    public function test_release_reads_a_workflow_a_change_did_not_start_from_the_run_before_it(): void
    {
        $this->publishedWithRuns(['docs/guides/new.md' => 'prose']);

        [$code, $output] = $this->runScript('release', ['--dry-run', '2.0.0'], $this->fakeGitHub());

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('would tag v2.0.0', $output);
    }

    #[Test]
    public function test_release_refuses_a_change_no_run_has_read(): void
    {
        $this->publishedWithRuns(['src/Other.php' => '<?php']);

        [$code, $output] = $this->runScript('release', ['--dry-run', '2.0.0'], $this->fakeGitHub());

        $this->assertSame(1, $code, $output);
        $short = $this->git('rev-parse', '--short', 'HEAD');
        foreach (self::gatedWorkflows('release') as $workflow) {
            $this->assertStringContainsString($workflow.' has no run for '.$short.', which changed src/Other.php', $output);
        }
    }

    #[Test]
    public function test_release_refuses_a_run_that_did_not_pass(): void
    {
        $runs = $this->publishedWithRuns(['docs/guides/new.md' => 'prose'], 'completed failure');

        [$code, $output] = $this->runScript('release', ['--dry-run', '2.0.0'], $this->fakeGitHub());

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('ci.yml on '.$this->git('rev-parse', '--short', $runs).' is "failure", not "success".', $output);
    }

    #[Test]
    public function test_status_names_the_run_that_answers_for_head(): void
    {
        $runs = $this->publishedWithRuns(['docs/guides/new.md' => 'prose']);

        [, $output] = $this->runScript('status', [], $this->fakeGitHub());

        $this->assertStringContainsString('ci.yml passed on '.$this->git('rev-parse', '--short', $runs).', and nothing it reads changed since', $output);
        $this->assertFileExists($this->root.'/fake/curl.log', 'The package channels are read through the stub, never the network.');
    }

    #[Test]
    public function test_status_reports_a_package_packagist_does_not_serve_as_missing(): void
    {
        $this->publishedWithRuns(['docs/guides/new.md' => 'prose']);
        $environment = $this->fakeGitHub();
        // Packagist answers 404 for a package nobody submitted: the body,
        // then the status curl writes after it.
        file_put_contents($this->root.'/fake/curl', "#!/usr/bin/env bash\necho \"curl \$*\" >> \"\$CURL_LOG\"\nprintf '404 not found, no packages here\\n404'\n");

        [, $output] = $this->runScript('status', [], $environment);

        $this->assertMatchesRegularExpression('~^  php-regex/regex-infection .*✗ Packagist$~m', $output);
        $this->assertStringNotContainsString('registered, no versions', $output);
    }

    #[Test]
    public function test_status_reads_a_page_cut_off_after_its_status_as_no_answer(): void
    {
        $this->publishedWithRuns(['docs/guides/new.md' => 'prose']);
        $environment = $this->fakeGitHub();
        // The status came, then the transfer broke: curl still writes 200,
        // and exits 18 for the partial body.
        file_put_contents($this->root.'/fake/curl', "#!/usr/bin/env bash\necho \"curl \$*\" >> \"\$CURL_LOG\"\nprintf '{\"packages\":{\"php-regex/regex-infection\":[\\n200'\nexit 18\n");

        [, $output] = $this->runScript('status', [], $environment);

        $this->assertMatchesRegularExpression('~^  php-regex/regex-infection .*· Packagist did not answer$~m', $output);
        $this->assertStringNotContainsString('registered, no versions', $output);
    }

    #[Test]
    public function test_status_tells_a_packagist_that_does_not_answer_from_a_missing_package(): void
    {
        $this->publishedWithRuns(['docs/guides/new.md' => 'prose']);

        // The stub fails every request, as curl does when it cannot connect.
        [, $output] = $this->runScript('status', [], $this->fakeGitHub());

        $this->assertMatchesRegularExpression('~^  php-regex/regex-infection .*· Packagist did not answer$~m', $output);
        $this->assertDoesNotMatchRegularExpression('~^  php-regex/.*✗ Packagist~m', $output);
    }

    #[Test]
    #[DataProvider('provideChannelsOneOfWhichDoesNotAnswer')]
    public function test_status_tells_one_channel_that_does_not_answer_from_what_the_other_serves(string $stable, string $dev): void
    {
        $this->publishedWithRuns(['docs/guides/new.md' => 'prose']);
        $environment = $this->fakeGitHub();
        $answers = [
            'no answer' => 'exit 7',
            '404' => "printf '404 not found, no packages here\\n404'",
            '200' => "printf '{\"packages\":{\"php-regex/regex-infection\":[{\"version\":\"2.x-dev\"}]}}\\n200'",
        ];
        file_put_contents($this->root.'/fake/curl', <<<BASH
            #!/usr/bin/env bash
            echo "curl \$*" >> "\$CURL_LOG"
            for url; do :; done
            case "\$url" in
                *'~dev.json') {$answers[$dev]} ;;
                *) {$answers[$stable]} ;;
            esac

            BASH);

        [, $output] = $this->runScript('status', [], $environment);

        $this->assertMatchesRegularExpression('~^  php-regex/regex-infection .*· Packagist did not answer$~m', $output);
    }

    /**
     * @return iterable<string, array{stable: string, dev: string}>
     */
    public static function provideChannelsOneOfWhichDoesNotAnswer(): iterable
    {
        yield 'stable unanswered, dev served' => ['stable' => 'no answer', 'dev' => '200'];
        yield 'stable served, dev unanswered' => ['stable' => '200', 'dev' => 'no answer'];
        yield 'stable unanswered, dev unknown' => ['stable' => 'no answer', 'dev' => '404'];
        yield 'stable unknown, dev unanswered' => ['stable' => '404', 'dev' => 'no answer'];
    }

    #[Test]
    public function test_status_names_the_change_no_run_has_read(): void
    {
        $this->publishedWithRuns(['src/Other.php' => '<?php']);

        [, $output] = $this->runScript('status', [], $this->fakeGitHub());

        $this->assertStringContainsString('no ci.yml run for '.$this->git('rev-parse', '--short', 'HEAD').', which changed src/Other.php', $output);
    }

    /**
     * When GitHub will not give the record of the branch's pushes, the
     * merge is refused, and both scripts say why, once, not once a
     * workflow.
     *
     * @return iterable<string, array{script: string, arguments: list<string>}>
     */
    public static function provideScriptsReadingTheRuns(): iterable
    {
        yield 'release' => ['script' => 'release', 'arguments' => ['--dry-run', '2.0.0']];
        yield 'status' => ['script' => 'status', 'arguments' => []];
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideScriptsReadingTheRuns')]
    public function test_a_record_of_the_pushes_that_cannot_be_read_is_said_once(string $script, array $arguments): void
    {
        $this->publishedWithRuns(['docs/guides/new.md' => 'prose']);
        $branch = $this->git('rev-parse', '--abbrev-ref', 'HEAD');
        $this->git('checkout', '-q', '-b', 'feature');
        file_put_contents($this->root.'/src/Merged.php', '<?php');
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--no-verify', '-m', 'feature');
        $this->git('checkout', '-q', $branch);
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'merge', '-q', '--no-ff', '--no-verify', '-m', 'Merge feature', 'feature');
        $this->git('push', '-q', 'origin', 'HEAD:refs/heads/2.x');
        $env = $this->fakeGitHub();
        $fake = (string) file_get_contents($this->root.'/fake/gh');
        file_put_contents($this->root.'/fake/gh', str_replace("#!/usr/bin/env bash\n", "#!/usr/bin/env bash\n[ \"\$1\" = api ] && { echo 'HTTP 403' >&2; exit 1; }\n", $fake));

        [, $output] = $this->runScript($script, $arguments, $env);

        $this->assertSame(1, substr_count($output, 'the pushes to 2.x could not be read from GitHub, so no pull request run answers for a merge'), $output);
        $this->assertStringContainsString('src/Merged.php', $output, 'The merge is still refused for what it changed.');
    }

    #[Test]
    public function test_release_and_status_check_the_same_workflows(): void
    {
        $release = self::gatedWorkflows('release');

        $this->assertSame($release, self::gatedWorkflows('status'));
        // ci.yml answers for every workflow it calls: the suite, the
        // engines, the static analysis, the packages, the coverage, the
        // benchmarks and the public API.
        $this->assertSame(['ci.yml', 'workflows.yml', 'spelling.yml', 'demo.yml'], $release);
    }

    /**
     * A release reads the checks of the pull request a commit came from:
     * each gating workflow runs on every pull request to the branch, never
     * on the merge into it, and by hand on any branch.
     */
    #[Test]
    public function test_every_workflow_a_release_checks_runs_on_the_pull_requests_not_the_merges(): void
    {
        foreach (self::gatedWorkflows('release') as $workflow) {
            $source = (string) file_get_contents(\dirname(__DIR__, 3).'/.github/workflows/'.$workflow);
            $this->assertSame(1, preg_match('~^on:\n((?:  .*\n)+)~m', $source, $on), $workflow);
            $this->assertStringNotContainsString("\n  push:", "\n".$on[1], $workflow);
            $this->assertMatchesRegularExpression('~^  pull_request:\n    branches: \[ ?2\.x ?\]$~m', $on[1], $workflow);
            $this->assertStringContainsString("\n  workflow_dispatch:", "\n".$on[1], $workflow);
        }
    }

    #[Test]
    public function test_status_offline_shows_how_far_head_is_ahead_of_origin(): void
    {
        $this->commit();
        $this->publish();
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--allow-empty', '-m', 'one');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--allow-empty', '-m', 'two');

        [$code, $output] = $this->script('status', '--offline');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('HEAD is 2 commits ahead of origin/2.x', $output);
    }

    #[Test]
    public function test_status_offline_says_when_head_is_on_origin(): void
    {
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('status', '--offline');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('HEAD is on origin/2.x', $output);
    }

    #[Test]
    public function test_release_notes_of_a_pre_release_link_the_upgrade_guide_of_its_major(): void
    {
        file_put_contents($this->root.'/UPGRADE-2.0.md', '# Upgrade');
        $this->script('bump', '2.1.0-BETA1');
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '2.1.0-BETA1');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Pre-release of 2.1.0.', $output);
        $this->assertStringContainsString('[UPGRADE-2.0.md](https://github.com/php-regex/php-regex/blob/v2.1.0-BETA1/UPGRADE-2.0.md)', $output);
    }

    #[Test]
    public function test_release_notes_of_a_pre_release_link_the_changelog_alone_without_an_upgrade_guide(): void
    {
        file_put_contents($this->root.'/UPGRADE-2.0.md', '# Upgrade');
        $this->script('bump', '3.0.0-RC1');
        $this->commit();
        $this->publish();

        [$code, $output] = $this->script('release', '--dry-run', '--skip-ci', '3.0.0-RC1');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Pre-release of 3.0.0. See [CHANGELOG.md](https://github.com/php-regex/php-regex/blob/v3.0.0-RC1/CHANGELOG.md).', $output);
        $this->assertStringNotContainsString('UPGRADE', $output);
    }

    #[Test]
    public function test_split_reads_the_branch_a_tag_checkout_only_knows_as_a_remote(): void
    {
        // A tag checkout: HEAD detached on the tag, 2.x known only as origin/2.x.
        mkdir($this->root.'/src/Parser');
        file_put_contents($this->root.'/src/Parser/Parser.php', '<?php');
        $this->commit();
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'tag', '-a', 'v2.0.0', '-m', 'v2.0.0');
        $this->git('update-ref', 'refs/remotes/origin/2.x', 'HEAD');
        $this->git('checkout', '-q', '--detach', 'v2.0.0');
        $this->git('branch', '-q', '-D', '2.x');
        $remotes = $this->root.'/remotes';
        mkdir($remotes);
        exec('git init -q --bare '.escapeshellarg($remotes.'/regex-parser.git'));
        $head = trim($this->git('rev-parse', 'HEAD'));

        // A splitsh-lite that fails on an origin the repository cannot resolve.
        mkdir($this->root.'/fake');
        file_put_contents($this->root.'/fake/splitsh-lite', "#!/usr/bin/env bash\nfor a in \"\$@\"; do case \$a in --origin=*) git rev-parse -q --verify \"\${a#--origin=}^{commit}\" >/dev/null || exit 1 ;; esac; done\necho {$head}\n");
        chmod($this->root.'/fake/splitsh-lite', 0o755);

        $process = proc_open(
            [\dirname(__DIR__, 3).'/bin/split', '--root', $this->root, '--branch', '2.x', '--tag', 'v2.0.0', '--only', 'regex-parser'],
            ProcessPipes::descriptors(),
            $pipes,
            null,
            ['PATH' => $this->root.'/fake:'.getenv('PATH'), 'SPLIT_REMOTE_BASE' => $remotes, 'HOME' => (string) getenv('HOME')],
        );
        $this->assertIsResource($process);
        $output = implode('', ProcessPipes::drain($pipes));
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $output);
        $this->assertSame($head, trim((string) shell_exec('git -C '.escapeshellarg($remotes.'/regex-parser.git').' rev-parse 2.x')));
        $this->assertSame($head, trim((string) shell_exec('git -C '.escapeshellarg($remotes.'/regex-parser.git').' rev-parse v2.0.0')));
    }

    #[Test]
    public function test_split_never_pushes_into_the_monorepo(): void
    {
        // The monorepo: a commit holding bin/split, pushed as 2.x to a bare
        // repository named like a package, as a GitHub redirect would serve it.
        mkdir($this->root.'/bin');
        mkdir($this->root.'/src/Parser');
        file_put_contents($this->root.'/bin/split', '#');
        file_put_contents($this->root.'/src/Parser/Parser.php', '<?php');
        $this->commit();
        $remotes = $this->root.'/remotes';
        mkdir($remotes);
        // regex-automata is missing: reading it fails, as a refused connection does.
        foreach (['regex-parser', 'regex-explain'] as $name) {
            exec('git init -q --bare '.escapeshellarg($remotes.'/'.$name.'.git'));
        }
        $this->git('push', '-q', $remotes.'/regex-parser.git', 'HEAD:refs/heads/2.x');
        $monorepo = trim($this->git('rev-parse', 'HEAD'));

        // A splitsh-lite that hands back a commit without bin/split.
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--allow-empty', '-m', 'split');
        $this->git('rm', '-q', 'bin/split');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'without split');
        $split = trim($this->git('rev-parse', 'HEAD'));
        $this->git('reset', '-q', '--hard', $monorepo);
        mkdir($this->root.'/fake');
        file_put_contents($this->root.'/fake/splitsh-lite', "#!/usr/bin/env bash\necho {$split}\n");
        chmod($this->root.'/fake/splitsh-lite', 0o755);

        $process = proc_open(
            [\dirname(__DIR__, 3).'/bin/split', '--root', $this->root, '--branch', '2.x', '--only', 'regex-automata', '--only', 'regex-parser', '--only', 'regex-explain'],
            ProcessPipes::descriptors(),
            $pipes,
            null,
            ['PATH' => $this->root.'/fake:'.getenv('PATH'), 'SPLIT_REMOTE_BASE' => $remotes, 'HOME' => (string) getenv('HOME')],
        );
        $this->assertIsResource($process);
        $output = implode('', ProcessPipes::drain($pipes));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('regex-parser', $output);
        $this->assertStringContainsString('monorepo', $output);
        // Serving the monorepo means the repository is not created yet: a
        // skip, not a failure. Only the unreadable regex-automata fails.
        $this->assertStringContainsString('1 split(s) failed', $output);
        $this->assertStringContainsString('skipped', $output);
        // A repository that cannot be read is skipped, and the run goes on.
        $this->assertStringContainsString('✓ regex-explain', $output);
        $this->assertSame($monorepo, trim((string) shell_exec('git -C '.escapeshellarg($remotes.'/regex-parser.git').' rev-parse 2.x')));
        $this->assertSame($split, trim((string) shell_exec('git -C '.escapeshellarg($remotes.'/regex-explain.git').' rev-parse 2.x')));
    }

    #[Test]
    public function test_split_pushes_the_organization_repository_to_its_own_branch_without_the_tag(): void
    {
        mkdir($this->root.'/.github/organization/profile', 0o777, true);
        file_put_contents($this->root.'/.github/organization/profile/README.md', '# PHPRegex');
        $this->commit();
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'tag', '-a', 'v2.0.0', '-m', 'v2.0.0');
        $remotes = $this->root.'/remotes';
        mkdir($remotes);
        exec('git init -q --bare '.escapeshellarg($remotes.'/.github.git'));
        $head = trim($this->git('rev-parse', 'HEAD'));
        mkdir($this->root.'/fake');
        file_put_contents($this->root.'/fake/splitsh-lite', "#!/usr/bin/env bash\necho {$head}\n");
        chmod($this->root.'/fake/splitsh-lite', 0o755);

        $process = proc_open(
            [\dirname(__DIR__, 3).'/bin/split', '--root', $this->root, '--branch', '2.x', '--tag', 'v2.0.0', '--only', '.github'],
            ProcessPipes::descriptors(),
            $pipes,
            null,
            ['PATH' => $this->root.'/fake:'.getenv('PATH'), 'SPLIT_REMOTE_BASE' => $remotes, 'HOME' => (string) getenv('HOME')],
        );
        $this->assertIsResource($process);
        $output = implode('', ProcessPipes::drain($pipes));
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $output);
        $refs = (string) shell_exec('git -C '.escapeshellarg($remotes.'/.github.git').' for-each-ref --format="%(refname)"');
        $this->assertSame("refs/heads/main\n", $refs);
        $this->assertSame($head, trim((string) shell_exec('git -C '.escapeshellarg($remotes.'/.github.git').' rev-parse main')));
    }

    /**
     * The PHP 7.4 twin is committed under build/php74: it is split from
     * there, and tagged with the packages.
     */
    #[Test]
    public function test_split_pushes_the_twin_with_the_tag(): void
    {
        mkdir($this->root.'/build/php74/src', 0o777, true);
        file_put_contents($this->root.'/build/php74/composer.json', '{"name": "php-regex/regex-parser-php74"}');
        $this->commit();
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'tag', '-a', 'v2.0.0', '-m', 'v2.0.0');
        $remotes = $this->root.'/remotes';
        mkdir($remotes);
        exec('git init -q --bare '.escapeshellarg($remotes.'/regex-parser-php74.git'));
        $head = trim($this->git('rev-parse', 'HEAD'));
        mkdir($this->root.'/fake');
        file_put_contents($this->root.'/fake/splitsh-lite', "#!/usr/bin/env bash\necho {$head}\n");
        chmod($this->root.'/fake/splitsh-lite', 0o755);

        [$code, $output] = $this->split(['--branch', '2.x', '--tag', 'v2.0.0', '--only', 'regex-parser-php74'], $remotes);

        $this->assertSame(0, $code, $output);
        $twin = escapeshellarg($remotes.'/regex-parser-php74.git');
        $this->assertSame($head, trim((string) shell_exec('git -C '.$twin.' rev-parse 2.x')));
        $this->assertSame($head, trim((string) shell_exec('git -C '.$twin.' rev-parse v2.0.0')));
    }

    #[Test]
    public function test_split_splits_the_twin_from_build_php74(): void
    {
        $this->commit();

        [$code, $output] = $this->split(['--dry-run', '--branch', '2.x', '--only', 'regex-parser-php74'], $this->root.'/remotes');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('build/php74 -> '.$this->root.'/remotes/regex-parser-php74.git (2.x)', $output);
    }

    /**
     * In CI the remote base carries the token: no message shows it, whether
     * the run only says what it would push or fails to reach a repository.
     */
    #[Test]
    public function test_split_never_shows_the_credential_of_a_remote(): void
    {
        mkdir($this->root.'/src/Parser');
        file_put_contents($this->root.'/src/Parser/Parser.php', '<?php');
        $this->commit();
        $head = trim($this->git('rev-parse', 'HEAD'));
        mkdir($this->root.'/fake');
        file_put_contents($this->root.'/fake/splitsh-lite', "#!/usr/bin/env bash\necho {$head}\n");
        chmod($this->root.'/fake/splitsh-lite', 0o755);
        // A made-up token, written in pieces as it is no secret.
        $token = implode('-', ['s3cr3t', 't0ken']);
        $base = 'https://x-access-token:'.$token.'@127.0.0.1:1/php-regex';

        $dryRun = $this->split(['--branch', '2.x', '--only', 'regex-parser', '--dry-run'], $base);
        $run = $this->split(['--branch', '2.x', '--only', 'regex-parser'], $base);

        $this->assertSame(0, $dryRun[0], $dryRun[1]);
        $this->assertStringContainsString('https://127.0.0.1:1/php-regex/regex-parser.git', $dryRun[1]);
        $this->assertStringNotContainsString($token, $dryRun[1]);
        $this->assertStringNotContainsString('x-access-token', $dryRun[1]);
        $this->assertSame(1, $run[0], $run[1]);
        $this->assertStringContainsString('cannot read https://127.0.0.1:1/php-regex/regex-parser.git', $run[1]);
        $this->assertStringNotContainsString($token, $run[1]);
        $this->assertStringNotContainsString('x-access-token', $run[1]);
    }

    /**
     * A repository pushed to a branch of its own is still a redirect to the
     * monorepo when the branch being split holds bin/split there.
     */
    #[Test]
    public function test_split_never_pushes_into_the_monorepo_from_a_repository_with_its_own_branch(): void
    {
        mkdir($this->root.'/bin');
        mkdir($this->root.'/.github/organization/profile', 0o777, true);
        file_put_contents($this->root.'/bin/split', '#');
        file_put_contents($this->root.'/.github/organization/profile/README.md', '# PHPRegex');
        $this->commit();
        $remotes = $this->root.'/remotes';
        mkdir($remotes);
        exec('git init -q --bare '.escapeshellarg($remotes.'/.github.git'));
        $this->git('push', '-q', $remotes.'/.github.git', 'HEAD:refs/heads/2.x');
        $this->git('rm', '-q', 'bin/split');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'without split');
        $split = trim($this->git('rev-parse', 'HEAD'));
        mkdir($this->root.'/fake');
        file_put_contents($this->root.'/fake/splitsh-lite', "#!/usr/bin/env bash\necho {$split}\n");
        chmod($this->root.'/fake/splitsh-lite', 0o755);

        [$code, $output] = $this->split(['--branch', '2.x', '--only', '.github'], $remotes);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('serves the monorepo (its 2.x holds bin/split)', $output);
        $this->assertStringContainsString('skipped', $output);
        $refs = (string) shell_exec('git -C '.escapeshellarg($remotes.'/.github.git').' for-each-ref --format="%(refname)"');
        $this->assertSame("refs/heads/2.x\n", $refs);
    }

    #[Test]
    public function test_status_offline_lists_every_package(): void
    {
        [$code, $output] = $this->script('status', '--offline');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('2.0.0-DEV', $output);
        foreach (['parser', 'explain', 'optimizer', 'generator', 'automata', 'redos', 'transpiler', 'linter', 'toolkit', 'cli', 'language-server', 'phpstan', 'symfony', 'laravel', 'parser-php74'] as $name) {
            $this->assertStringContainsString('php-regex/regex-'.$name, $output);
        }
    }

    #[Test]
    public function test_status_offline_does_not_list_the_organization_repository(): void
    {
        [$code, $output] = $this->script('status', '--offline');

        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('php-regex/.github', $output);
    }

    #[Test]
    public function test_status_offline_prints_no_colour_when_piped(): void
    {
        [$code, $output] = $this->script('status', '--offline');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('· php-regex/regex-parser', $output);
        $this->assertStringNotContainsString("\033[", $output);
    }

    /**
     * @return iterable<string, array{script: string, description: non-empty-string, options: list<string>}>
     */
    public static function provideHelpCases(): iterable
    {
        yield 'bump' => ['script' => 'bump', 'description' => 'Sets the version every package reports', 'options' => ['--dry-run', '--next', '--date', '--root']];
        yield 'split' => ['script' => 'split', 'description' => 'Splits the monorepo into the read-only repositories', 'options' => ['--dry-run', '--branch', '--tag', '--only', '--root']];
        yield 'release' => ['script' => 'release', 'description' => 'Releases a version', 'options' => ['--dry-run', '--skip-ci', '--branch', '--root']];
        yield 'status' => ['script' => 'status', 'description' => 'Where the release stands', 'options' => ['--offline', '--root']];
    }

    /**
     * @param non-empty-string $description
     * @param list<string>     $options
     */
    #[Test]
    #[DataProvider('provideHelpCases')]
    public function test_help_describes_the_script_and_names_every_option(string $script, string $description, array $options): void
    {
        [$code, $output] = $this->script($script, '--help');

        $this->assertSame(0, $code, $output);
        $this->assertStringStartsWith($description, $output);
        $this->assertStringContainsString('Usage:', $output);
        $this->assertStringNotContainsString('set -', $output);
        foreach ($options as $option) {
            $this->assertStringContainsString($option, $output);
        }
    }

    /**
     * @return array{int, string}
     */
    private function script(string $script, string ...$arguments): array
    {
        return $this->runScript($script, array_values($arguments));
    }

    /**
     * @param list<string>               $arguments
     * @param array<string, string>|null $env
     *
     * @return array{int, string}
     */
    private function runScript(string $script, array $arguments, ?array $env = null): array
    {
        $command = [\dirname(__DIR__, 3).'/bin/'.$script, '--root', $this->root, ...$arguments];
        $process = proc_open($command, ProcessPipes::descriptors(), $pipes, null, null === $env ? null : $env + ['HOME' => (string) getenv('HOME')]);
        $this->assertIsResource($process);
        $output = implode('', ProcessPipes::drain($pipes));
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    private function git(string ...$arguments): string
    {
        $output = [];
        exec('git -C '.escapeshellarg($this->root).' '.implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1', $output);

        return implode("\n", $output);
    }

    /**
     * Runs bin/split on the scratch repository, with the fakes first on the
     * PATH and the repositories reached at $base.
     *
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function split(array $arguments, string $base): array
    {
        $process = proc_open(
            [\dirname(__DIR__, 3).'/bin/split', '--root', $this->root, ...$arguments],
            ProcessPipes::descriptors(),
            $pipes,
            null,
            ['PATH' => $this->root.'/fake:'.getenv('PATH'), 'SPLIT_REMOTE_BASE' => $base, 'GIT_TERMINAL_PROMPT' => '0', 'HOME' => (string) getenv('HOME')],
        );
        $this->assertIsResource($process);
        $output = implode('', ProcessPipes::drain($pipes));
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    /**
     * The workflows a script reads the CI of HEAD from.
     *
     * @return list<string>
     */
    private static function gatedWorkflows(string $script): array
    {
        preg_match('~for workflow in ([a-z.\- ]+); do~', (string) file_get_contents(\dirname(__DIR__, 3).'/bin/'.$script), $match);

        return explode(' ', $match[1] ?? '');
    }

    /**
     * Gives the scratch repository an origin holding its 2.x, as the release
     * branch is once pushed.
     */
    private function publish(): void
    {
        exec('git init -q --bare '.escapeshellarg($this->root.'.origin.git'));
        $this->git('remote', 'add', 'origin', $this->root.'.origin.git');
        $this->git('push', '-q', 'origin', 'HEAD:refs/heads/2.x');
    }

    private function commit(): void
    {
        $this->git('init', '-q', '-b', '2.x');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--no-verify', '-m', 'state');
    }

    /**
     * A release-ready 2.x on origin whose gating workflows each ignore the
     * site, with a run of each on its first commit, then a second commit
     * making the change given, pushed too.
     *
     * @param array<string, string> $change
     *
     * @return string the commit the runs are on
     */
    private function publishedWithRuns(array $change, string $state = 'completed success'): string
    {
        $this->script('bump', '--date', '2026-10-01', '2.0.0');
        mkdir($this->root.'/.github/workflows', 0o777, true);
        foreach (self::gatedWorkflows('release') as $workflow) {
            file_put_contents($this->root.'/.github/workflows/'.$workflow, "on:\n  pull_request:\n    branches: [ 2.x ]\n    paths-ignore:\n      - 'docs/**'\n  workflow_dispatch:\n");
        }
        file_put_contents($this->root.'/.gitignore', "/fake/\n/runs\n");
        $this->commit();
        $this->publish();
        $runs = $this->git('rev-parse', 'HEAD');
        $lines = array_map(static fn (string $workflow): string => $runs.' '.$workflow.' '.$state, self::gatedWorkflows('release'));
        file_put_contents($this->root.'/runs', implode("\n", $lines)."\n");

        foreach ($change as $path => $content) {
            if (!is_dir(\dirname($this->root.'/'.$path))) {
                mkdir(\dirname($this->root.'/'.$path), 0o777, true);
            }
            file_put_contents($this->root.'/'.$path, $content);
        }
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--no-verify', '-m', 'change');
        $this->git('push', '-q', 'origin', 'HEAD:refs/heads/2.x');

        return $runs;
    }

    /**
     * A gh first on the PATH that answers "gh run list --commit <sha>
     * --workflow <file>" from the runs file and every other call with
     * nothing.
     *
     * @return array<string, string>
     */
    private function fakeGitHub(): array
    {
        if (!is_dir($this->root.'/fake')) {
            mkdir($this->root.'/fake');
        }
        file_put_contents($this->root.'/fake/gh', <<<'BASH'
            #!/usr/bin/env bash
            sha=""; workflow=""
            while [ $# -gt 0 ]; do
                case "$1" in
                    --commit) sha=$2; shift ;;
                    --workflow) workflow=$2; shift ;;
                esac
                shift
            done
            [ -n "$sha" ] || exit 0
            awk -v sha="$sha" -v workflow="$workflow" '$1 == sha && $2 == workflow { print $3 " " $4; exit }' "$GH_RUNS"

            BASH);
        chmod($this->root.'/fake/gh', 0o755);
        // No request leaves the test: Packagist and the package channels
        // bin/status reads answer as if offline.
        file_put_contents($this->root.'/fake/curl', "#!/usr/bin/env bash\necho \"curl \$*\" >> \"\$CURL_LOG\"\nexit 7\n");
        chmod($this->root.'/fake/curl', 0o755);

        return ['PATH' => $this->root.'/fake:'.getenv('PATH'), 'GH_RUNS' => $this->root.'/runs', 'CURL_LOG' => $this->root.'/fake/curl.log'];
    }

    private function version(): string
    {
        preg_match("~VERSION = '([^']+)'~", (string) file_get_contents($this->root.'/src/Toolkit/Regex.php'), $match);

        return $match[1] ?? '';
    }

    private function changelog(): string
    {
        return (string) file_get_contents($this->root.'/CHANGELOG.md');
    }
}
