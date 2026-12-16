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
 * The suite runs where the library runs: the Linux matrix of PHP versions
 * and dependency floors, and Windows on every PHP with the stable
 * dependencies; macOS is the engines workflow's, on every PHP from 8.2.
 * Every cell gates; every step runs under the bash each runner carries.
 */
final class TestsWorkflowTest extends TestCase
{
    #[Test]
    public function test_the_matrix_crosses_linux_and_windows_with_every_php_and_both_dependency_floors(): void
    {
        $job = self::job('tests');

        $this->assertMatchesRegularExpression('~^        os: \[ ubuntu-latest, windows-latest \]$~m', $job);
        $this->assertMatchesRegularExpression("~^        php: \\[ '8\\.6', '8\\.5', '8\\.4', '8\\.3', '8\\.2', '8\\.1' \\]$~m", $job);
        $this->assertMatchesRegularExpression('~^        dependency: \[ prefer-lowest, prefer-stable \]$~m', $job);
        $this->assertStringNotContainsString('include:', $job, 'A row an include adds back is one no exclusion takes out.');
        $this->assertStringContainsString('runs-on: ${{ matrix.os }}', $job);
        $this->assertStringContainsString('name: Tests (PHP ${{ matrix.php }}, ${{ matrix.dependency }}, ${{ matrix.os }})', $job);
    }

    /**
     * Run by itself, every Monday or by hand, the workflow runs Linux on
     * every PHP with both dependency floors and Windows on every PHP with
     * the stable dependencies, the floors being Composer's business, not
     * the host's.
     */
    #[Test]
    public function test_the_weekly_run_and_a_run_by_hand_run_every_cell(): void
    {
        $cells = self::cells(pullRequest: false, afterReference: false);

        $expected = [];
        foreach (['8.6', '8.5', '8.4', '8.3', '8.2', '8.1'] as $php) {
            $expected[] = 'ubuntu-latest '.$php.' prefer-lowest';
            $expected[] = 'ubuntu-latest '.$php.' prefer-stable';
            $expected[] = 'windows-latest '.$php.' prefer-stable';
        }
        sort($expected);

        $this->assertSame($expected, $cells);
    }

    /**
     * ci.yml runs the reference cell one stage before, on a pull request as
     * by hand: the matrix leaves it out, and a run of ci.yml by hand runs
     * every other cell.
     */
    #[Test]
    public function test_a_run_of_ci_by_hand_runs_every_cell_but_the_reference(): void
    {
        $this->assertSame(
            array_values(array_diff(self::cells(pullRequest: false, afterReference: false), ['ubuntu-latest 8.4 prefer-stable'])),
            self::cells(pullRequest: false, afterReference: true),
        );
    }

    /**
     * A pull request runs the oldest and the newest PHP, the reference
     * between them, with both floors on Linux and on Windows: the PHP
     * versions between them run every Monday and on a run by hand.
     */
    #[Test]
    public function test_a_pull_request_runs_the_oldest_and_the_newest_php(): void
    {
        $this->assertSame([
            'ubuntu-latest 8.1 prefer-lowest',
            'ubuntu-latest 8.1 prefer-stable',
            'ubuntu-latest 8.6 prefer-lowest',
            'ubuntu-latest 8.6 prefer-stable',
            'windows-latest 8.1 prefer-stable',
            'windows-latest 8.6 prefer-stable',
        ], self::cells(pullRequest: true, afterReference: true));
    }

    /**
     * The next PHP is a watchtower that never gates: it is read every Monday
     * and on a run by hand.
     */
    #[Test]
    public function test_the_experimental_cell_is_left_out_of_a_pull_request(): void
    {
        $this->assertMatchesRegularExpression('~^    if: \$\{\{ !inputs\.pull-request \}\}$~m', self::job('tests-experimental'));
    }

    /**
     * The engines workflow runs the suite on macOS with the same PHP setup,
     * the same dependencies (the root has none to lower, and no lock file)
     * and the same command, on every PHP from 8.2: a macOS cell here would
     * run one of its cells a second time, on the scarcest runners.
     */
    #[Test]
    public function test_macos_is_left_to_the_engines_workflow(): void
    {
        $this->assertStringNotContainsString('macos', self::job('tests'));

        $engines = (string) file_get_contents(\dirname(__DIR__, 3).'/.github/workflows/engines.yml');
        $this->assertSame(1, preg_match('~\n  engines-latest:\n(.*?)(?=\n  [\w-]+:\n|\z)~s', $engines, $latest));
        $this->assertMatchesRegularExpression('~^    runs-on: macos-latest$~m', $latest[1]);
        $this->assertMatchesRegularExpression("~^        php: \\[ '8\\.6', '8\\.5', '8\\.4', '8\\.3', '8\\.2' \\]$~m", $latest[1]);
        foreach (['ini-values: phar.readonly=0', 'tools: phpunit phpstan phpbench', 'run: tools/phpunit/vendor/bin/phpunit --colors=always'] as $line) {
            $this->assertStringContainsString($line, $latest[1]);
            $this->assertStringContainsString($line, self::job('tests'));
        }
    }

    #[Test]
    public function test_every_cell_gates_and_every_step_runs_under_bash(): void
    {
        $job = self::job('tests');

        $this->assertStringNotContainsString('continue-on-error', $job);
        $this->assertStringNotContainsString('|| true', str_replace("(grep -v '^No syntax errors detected' || true)", '', $job));

        preg_match_all('~^      - name: (.+)\n((?:        .*\n)*)~m', $job, $steps, \PREG_SET_ORDER);
        $this->assertNotSame([], $steps);
        foreach ($steps as [, $name, $body]) {
            if (!str_contains($body, 'run:')) {
                continue;
            }
            $this->assertStringContainsString('shell: bash', $body, $name.' runs under the bash of the runner, on Windows as elsewhere.');
        }
    }

    /**
     * The cells the matrix runs, as "os php dependency", once its
     * exclusions are read for these inputs.
     *
     * @return list<string>
     */
    private static function cells(bool $pullRequest, bool $afterReference): array
    {
        $job = self::job('tests');
        $axes = [];
        foreach (['os', 'php', 'dependency'] as $axis) {
            self::assertSame(1, preg_match('~^        '.$axis.': \[ (.+) \]$~m', $job, $list), $axis);
            $axes[$axis] = array_map(static fn (string $value): string => trim($value, "'"), explode(', ', $list[1]));
        }

        self::assertSame(1, preg_match('~^        exclude:\n((?:          .*\n)+)~m', $job, $exclude), 'The matrix leaves cells out.');
        $rows = preg_split('~^          - ~m', $exclude[1], -1, \PREG_SPLIT_NO_EMPTY);
        self::assertIsArray($rows);
        $exclusions = [];
        foreach ($rows as $row) {
            $exclusion = [];
            foreach (explode("\n", trim($row)) as $line) {
                $line = trim($line);
                if ('' === $line || str_starts_with($line, '#')) {
                    continue;
                }
                self::assertSame(1, preg_match('~^(os|php|dependency): (.+)$~', $line, $pair), $line);
                $exclusion[$pair[1]] = self::value($pair[2], $pullRequest, $afterReference);
            }
            self::assertNotSame([], $exclusion, 'An exclusion names what it leaves out.');
            $exclusions[] = $exclusion;
        }

        $cells = [];
        foreach ($axes['os'] as $os) {
            foreach ($axes['php'] as $php) {
                foreach ($axes['dependency'] as $dependency) {
                    $cell = ['os' => $os, 'php' => $php, 'dependency' => $dependency];
                    foreach ($exclusions as $exclusion) {
                        if ($exclusion === array_intersect_assoc($exclusion, $cell)) {
                            continue 2;
                        }
                    }
                    $cells[] = $os.' '.$php.' '.$dependency;
                }
            }
        }
        sort($cells);

        return $cells;
    }

    /**
     * The value of an exclusion, its expression read for these inputs.
     */
    private static function value(string $value, bool $pullRequest, bool $afterReference): string
    {
        if (1 === preg_match("~^\\$\\{\\{ inputs\\.(pull-request|after-reference) && '([^']+)' \\|\\| '(no [a-zA-Z]+)' \\}\\}$~", $value, $expression)) {
            $on = 'pull-request' === $expression[1] ? $pullRequest : $afterReference;

            return $on ? $expression[2] : $expression[3];
        }
        self::assertStringNotContainsString('${{', $value);

        return trim($value, "'");
    }

    /**
     * The body of the job with this key.
     */
    private static function job(string $key): string
    {
        $workflow = (string) file_get_contents(\dirname(__DIR__, 3).'/.github/workflows/tests.yml');
        self::assertSame(1, preg_match('~\n  '.$key.':\n(.*?)(?=\n  [\w-]+:\n|\z)~s', $workflow, $job), 'tests.yml has a '.$key.' job.');

        return $job[1];
    }
}
