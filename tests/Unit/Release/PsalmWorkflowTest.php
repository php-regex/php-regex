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
    /**
     * The Psalm 7 releases the tests run on (test_the_tests_stay_below_psalm_7_23()).
     */
    private const BELOW_7_23 = '>=7.0 <7.23';

    #[Test]
    public function test_psalm_job_runs_the_plugin_tests_on_the_floor_and_the_newest_of_each_major(): void
    {
        $manifest = json_decode((string) file_get_contents(self::root().'/src/Psalm/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $this->assertIsArray($manifest['require'] ?? null);
        $constraint = $manifest['require']['vimeo/psalm'] ?? null;
        $this->assertIsString($constraint);
        $this->assertSame(1, preg_match('~^\^(\d+)\.(\d+)(?:\|\^\d+\.0)*$~', $constraint, $version), 'The plugin admits Psalm majors from a floor: '.$constraint);

        $job = self::job('psalm');
        $this->assertStringContainsString("- { psalm: 'lowest', constraint: '".$version[1].'.'.$version[2].".0' }", $job);
        $majors = explode('|', $constraint);
        $this->assertCount(2, $majors, 'The plugin admits Psalm 6 and 7: '.$constraint);
        foreach ($majors as $major) {
            // The newest Psalm 7 the tests run on is the one below 7.23 (test_the_tests_stay_below_psalm_7_23()).
            $newest = '^7.0' === $major ? self::BELOW_7_23 : $major;
            $this->assertStringContainsString("- { psalm: 'newest ".substr($major, 1, strcspn($major, '.', 1))."', constraint: '".$newest."' }", $job);
        }
        $this->assertStringContainsString('composer update -d tools/phpunit vimeo/psalm --with "vimeo/psalm:$PSALM" --with-all-dependencies', $job);
        $this->assertStringContainsString('tools/phpunit/vendor/bin/phpunit tests/Integration/Bridge/Psalm', $job);
    }

    /**
     * Psalm 7.10 is the last release that reads the assertions the plugin
     * sets on a preg_match() call, 7.12 one that reads them only from the
     * cache the plugin writes: each way stays tested whatever the newest
     * Psalm 7 does.
     */
    /**
     * Psalm 7.23 drops the false branch of a condition whose call asserts
     * a shape where it is true and the empty array where it is false: in
     * the OR group of the else, the negation of the shape became « not an
     * array », which fails on an array and marks the reconciliation failed,
     * and the merge after the if keeps the true branch alone. The plugin
     * cannot write that group itself; its tests run below 7.23, where the
     * merge holds, and the plugin still admits every Psalm 7.
     */
    #[Test]
    public function test_the_tests_stay_below_psalm_7_23(): void
    {
        $tools = json_decode((string) file_get_contents(self::root().'/tools/phpunit/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($tools);
        $this->assertIsArray($tools['require-dev'] ?? null);
        $this->assertSame('^6.19|'.self::BELOW_7_23, $tools['require-dev']['vimeo/psalm'] ?? null);

        $manifest = json_decode((string) file_get_contents(self::root().'/src/Psalm/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $this->assertIsArray($manifest['require'] ?? null);
        $this->assertSame('^6.19|^7.0', $manifest['require']['vimeo/psalm'] ?? null, 'The plugin admits every Psalm 7.');
    }

    #[Test]
    public function test_psalm_job_runs_the_plugin_tests_on_either_side_of_psalm_7_11(): void
    {
        $job = self::job('psalm');

        $this->assertStringContainsString("- { psalm: '7.10', constraint: '7.10.*' }", $job);
        $this->assertStringContainsString("- { psalm: '7.12', constraint: '7.12.*' }", $job);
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

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }
}
