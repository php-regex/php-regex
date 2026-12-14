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

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Psalm plugin reaches a few of Psalm's internal classes, which a
 * release may move: its tests run on the lowest Psalm the package admits,
 * on the newest release of each major it admits, and on the releases on
 * either side of a change in how Psalm reads them, whatever the other cells
 * resolve.
 */
final class PsalmWorkflowTest extends TestCase
{
    #[Test]
    public function test_psalm_job_runs_the_plugin_tests_on_the_floor_and_the_newest_of_each_major(): void
    {
        $constraint = self::pluginConstraint();
        $this->assertSame(1, preg_match('~^\^(\d+)\.(\d+)(?:\|\^\d+\.0)*$~', $constraint, $version), 'The plugin admits Psalm majors from a floor: '.$constraint);

        $job = self::job('psalm');
        $this->assertStringContainsString("- { psalm: 'lowest', constraint: '".$version[1].'.'.$version[2].".0' }", $job);
        $majors = explode('|', $constraint);
        $this->assertCount(2, $majors, 'The plugin admits Psalm 6 and 7: '.$constraint);
        foreach ($majors as $major) {
            $this->assertStringContainsString("- { psalm: 'newest ".substr($major, 1, strcspn($major, '.', 1))."', constraint: '".$major."' }", $job);
        }
        $this->assertStringContainsString('composer update -d tools/phpunit vimeo/psalm --with "vimeo/psalm:$PSALM" --with-all-dependencies', $job);
        $this->assertStringContainsString('tools/phpunit/vendor/bin/phpunit tests/Integration/Bridge/Psalm', $job);
    }

    /**
     * The tools the tests run with admit every Psalm the plugin admits, so
     * that the newest release of each major is the one the job installs.
     */
    #[Test]
    public function test_the_tools_admit_every_psalm_the_plugin_admits(): void
    {
        $constraint = self::pluginConstraint();
        $this->assertSame('^6.19|^7.0', $constraint, 'The plugin admits every Psalm 7.');

        foreach (['tools/phpunit', 'tools/paratest'] as $tool) {
            $manifest = json_decode((string) file_get_contents(self::root().'/'.$tool.'/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertIsArray($manifest);
            $this->assertIsArray($manifest['require-dev'] ?? null);
            $this->assertSame($constraint, $manifest['require-dev']['vimeo/psalm'] ?? null, $tool);
        }
    }

    /**
     * Psalm 7.10 is the last release that reads the assertions the plugin
     * sets on a preg_match() call, 7.12 one that reads them only from the
     * cache the plugin writes: each way stays tested whatever the newest
     * Psalm 7 does.
     */
    #[Test]
    public function test_psalm_job_runs_the_plugin_tests_on_either_side_of_psalm_7_11(): void
    {
        $job = self::job('psalm');

        $this->assertStringContainsString("- { psalm: '7.10', constraint: '7.10.*' }", $job);
        $this->assertStringContainsString("- { psalm: '7.12', constraint: '7.12.*' }", $job);
    }

    /**
     * Psalm 7.23 to 7.29 drop the false branch of a preg_match() condition
     * after the if, and 7.30 reads a call asserting something where it is
     * false from the call's assertions alone: 7.22 keeps the merge, 7.29
     * the release that drops it, the one that reads the cache alone and the
     * newest of the stubs typing the offset -1 apart, which 7.29 brought.
     */
    #[Test]
    public function test_psalm_job_runs_the_plugin_tests_on_either_side_of_psalm_7_23_and_7_30(): void
    {
        $job = self::job('psalm');

        $this->assertStringContainsString("- { psalm: '7.22', constraint: '7.22.*' }", $job);
        $this->assertStringContainsString("- { psalm: '7.29', constraint: '7.29.*' }", $job);
    }

    /**
     * Psalm 7.39 and later type the $matches of a preg_match() call
     * themselves, from the groups of its pattern: 7.38 is the last release
     * that leaves it with the type of the stub, the newest the side that
     * reads the groups.
     */
    #[Test]
    public function test_psalm_job_runs_the_plugin_tests_on_either_side_of_psalm_7_39(): void
    {
        $job = self::job('psalm');

        $this->assertStringContainsString("- { psalm: '7.38', constraint: '7.38.*' }", $job);
        $this->assertStringContainsString("- { psalm: 'newest 7', constraint: '^7.0' }", $job);
    }

    #[Test]
    public function test_psalm_job_pins_its_actions_as_the_other_jobs_do(): void
    {
        $job = self::job('psalm');

        $this->assertStringContainsString("uses: actions/checkout@v7\n        with:\n          persist-credentials: false", $job);
        $this->assertStringContainsString('uses: ./.github/actions/setup-php-project', $job);
        $this->assertSame(1, (int) preg_match_all('~^\s+uses: ~m', $job) - substr_count($job, 'uses: ./.github/actions/'));
    }

    private static function job(string $name): string
    {
        $workflow = (string) file_get_contents(self::root().'/.github/workflows/tests.yml');
        $found = preg_match('~^  '.$name.":\n(.*?)(?=^  \\w[\\w-]*:\n|\\z)~ms", $workflow, $match);
        self::assertSame(1, $found, 'tests.yml has no '.$name.' job.');

        return $match[1];
    }

    private static function pluginConstraint(): string
    {
        $manifest = json_decode((string) file_get_contents(self::root().'/src/Psalm/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['require'] ?? null);
        $constraint = $manifest['require']['vimeo/psalm'] ?? null;
        self::assertIsString($constraint);

        return $constraint;
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }
}
