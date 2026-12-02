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

namespace PHPRegex\Tests\Unit\Lint;

use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Tests\Support\Deadline;
use PHPRegex\Tests\Support\LintFunctionOverrides;
use PHPRegex\Tests\Support\RecordingLintProgress;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Forking a large process takes seconds on a slow machine: on the macOS CI
 * runners, two forks of the process running the whole suite took about
 * seven. No chunk has gone out while the workers are forked, so the time
 * the forks take is no silence of a worker: the file the run is held on is
 * named once a worker has had a chunk for the stall delay, never because
 * the workers were slow to start.
 *
 * Each fork moves the pool's clock on by six seconds, which the test does
 * not wait for.
 */
#[RequiresPhpExtension('pcntl')]
final class ForkedWorkerPoolSlowForkTest extends TestCase
{
    private string $tempDirectory = '';

    protected function setUp(): void
    {
        LintFunctionOverrides::reset();
        $this->tempDirectory = sys_get_temp_dir().'/regexparser_slow_fork_test_'.bin2hex(random_bytes(6));
        mkdir($this->tempDirectory);
        LintFunctionOverrides::$tempnamDirectory = $this->tempDirectory;
        LintFunctionOverrides::$pcntlForkSeconds = 6.0;
    }

    protected function tearDown(): void
    {
        LintFunctionOverrides::reset();
        foreach (glob($this->tempDirectory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDirectory);
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_slow_forks_name_no_file_while_the_workers_report(): void
    {
        $progress = new RecordingLintProgress();

        $results = Deadline::within(60, static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
            ['a', 'b'],
            2,
            static function (array $chunk, \Closure $done): array {
                // Long enough that the parent waits on its workers once.
                usleep(300_000);
                $done(\count($chunk));

                return $chunk;
            },
            $progress,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertSame(['a', 'b'], $results);
        $this->assertContains(['tick', []], $progress->calls(), 'The parent never waited on its workers: the test proves nothing.');
        $this->assertSame([], $this->stalled($progress));
    }

    /**
     * A worker silent past the stall delay is still named, with the
     * seconds it was silent: the forks before it are not counted in.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_slow_forks_are_not_counted_in_the_silence_of_a_worker(): void
    {
        $progress = new RecordingLintProgress();

        $results = Deadline::within(60, static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1, stallAfter: 0.3))->run(
            ['a', 'b'],
            2,
            static function (array $chunk, \Closure $done): array {
                usleep(800_000);
                $done(\count($chunk));

                return $chunk;
            },
            $progress,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertSame(['a', 'b'], $results);
        $stalled = $this->stalled($progress);
        $this->assertNotSame([], $stalled, 'A worker silent past the stall delay was not named.');
        $this->assertSame('a.php', $stalled[0][0]);
        $this->assertLessThan(6, $stalled[0][1], 'The seconds named count the forks.');
    }

    /**
     * @return list<array{string, int}>
     */
    private function stalled(RecordingLintProgress $progress): array
    {
        $stalled = [];
        foreach ($progress->calls() as [$method, $args]) {
            if ('stalled' === $method) {
                $stalled[] = [(string) $args[0], (int) $args[1]];
            }
        }

        return $stalled;
    }
}
