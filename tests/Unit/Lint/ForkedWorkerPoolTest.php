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

use PHPRegex\Linter\Exception\LintException;
use PHPRegex\Linter\LintProgress;
use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Tests\Support\Deadline;
use PHPRegex\Tests\Support\LintFunctionOverrides;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The engine the linter shares its work with: long-lived forked workers,
 * chunks handed out on demand, progress streamed back while they work, and
 * the results put back in the order of the items.
 *
 * Every run is under a deadline: a test that waits for a worker that will
 * never answer fails, it does not hang.
 */
#[RequiresPhpExtension('pcntl')]
final class ForkedWorkerPoolTest extends TestCase
{
    use PcreGates;

    /**
     * Seconds a run is given before it is taken for a hang. It is no
     * budget: forking the process that runs the whole suite takes seconds
     * on the macOS runners, and four forks outlasted ten there.
     */
    private const DEADLINE = 60;

    /**
     * Where the workers' tempnam() creates their payload files during the
     * test: a directory of its own, so files another process writes to the
     * shared temp directory at the same time are never counted.
     */
    private string $tempDirectory = '';

    /**
     * What the progress recorder received, in order.
     *
     * @var list<array{method: string, count: int|null, at: float, file: string|null}>
     */
    private array $events = [];

    /**
     * Files a worker and its parent tell each other through, removed once
     * the test is over.
     *
     * @var list<string>
     */
    private array $markers = [];

    /**
     * The markers the progress recorder creates when it is told a call: a
     * worker waits for one instead of sleeping for a time a busy machine
     * may outlast.
     *
     * @var list<array{method: string, file: string|null, path: string}>
     */
    private array $createdOnCall = [];

    protected function setUp(): void
    {
        LintFunctionOverrides::reset();
        $this->events = [];
        $this->markers = [];
        $this->createdOnCall = [];
        $this->tempDirectory = sys_get_temp_dir().'/regexparser_pool_test_'.bin2hex(random_bytes(6));
        mkdir($this->tempDirectory);
        LintFunctionOverrides::$tempnamDirectory = $this->tempDirectory;
    }

    protected function tearDown(): void
    {
        LintFunctionOverrides::reset();
        foreach ($this->tempFiles() as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDirectory);
        foreach ($this->markers as $marker) {
            @unlink($marker);
        }

        // A test that failed may leave a worker behind (a deadline hit
        // mid-run): reap it here, so the next test, whatever the order,
        // does not count it as its own.
        if (\function_exists('pcntl_waitpid')) {
            $until = microtime(true) + 1.0;
            while (-1 !== ($pid = pcntl_waitpid(-1, $status, \WNOHANG)) && ($pid > 0 || microtime(true) < $until)) {
                if (0 === $pid) {
                    usleep(10_000);
                }
            }
        }
    }

    /**
     * The chunks holding the first items sleep the longest, so they finish
     * last; the results still come back in the order of the items. Three
     * workers and six chunks: the chunks are handed out as workers free up.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_returns_the_results_in_input_order_whatever_the_completion_order(): void
    {
        $items = range(0, 11);
        $pool = new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 2);

        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => $pool->run(
            $items,
            3,
            /** @param list<int> $chunk */
            static function (array $chunk, \Closure $done): array {
                usleep((11 - $chunk[0]) * 15_000);
                $done(\count($chunk));

                return array_map(static fn (int $item): string => 'r'.$item, $chunk);
            },
            null,
            'Parallel analysis failed',
            [],
            static fn (int $item): string => 'file'.$item.'.php',
        ));

        $this->assertSame(array_map(static fn (int $item): string => 'r'.$item, $items), $results);
        $this->assertNothingLeftBehind();
    }

    /**
     * What a worker gives comes back through unserialize(), which rebuilds
     * the classes it is allowed to.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_rebuilds_the_allowed_classes_of_the_results(): void
    {
        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
            ['2024-01-01', '2025-06-15', '2026-10-13'],
            2,
            /** @param list<string> $chunk */
            static fn (array $chunk, \Closure $done): array => array_map(static fn (string $day): \DateTimeImmutable => new \DateTimeImmutable($day.' 00:00:00 UTC'), $chunk),
            null,
            'Parallel analysis failed',
            [\DateTimeImmutable::class],
            static fn (string $day): string => $day,
        ));

        $this->assertEquals([
            new \DateTimeImmutable('2024-01-01 00:00:00 UTC'),
            new \DateTimeImmutable('2025-06-15 00:00:00 UTC'),
            new \DateTimeImmutable('2026-10-13 00:00:00 UTC'),
        ], $results);
        $this->assertNothingLeftBehind();
    }

    /**
     * One worker holds the first chunk until the parent is told of some
     * progress; the other works through the rest. Its reports reach the
     * parent while the first chunk runs, not once the last worker is
     * reaped, however long the machine takes to fork the workers, and every
     * item is counted exactly once.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_reports_the_progress_of_every_item_as_it_is_done(): void
    {
        $pool = new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1);
        $progress = $this->recorder();
        $reported = $this->fileCreatedOn('advance');
        $ended = $this->marker();

        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => $pool->run(
            range(0, 5),
            2,
            static function (array $chunk, \Closure $done) use ($reported, $ended): array {
                foreach ($chunk as $item) {
                    if (0 === $item) {
                        self::awaitFile($reported, 'No progress reached the parent while the slowest chunk ran.');
                        // When the slowest chunk ended, for the parent to compare.
                        file_put_contents($ended, (string) microtime(true));
                    }
                    $done(1);
                }

                return $chunk;
            },
            $progress,
            'Parallel analysis failed',
            [],
            static fn (int $item): string => 'file'.$item.'.php',
        ));

        $this->assertSame(range(0, 5), $results);
        $advances = $this->calls('advance');
        $this->assertNotSame([], $advances);
        $this->assertSame(6, array_sum(array_map(static fn (array $call): int => (int) $call['count'], $advances)));
        $this->assertLessThan((float) file_get_contents($ended), $advances[0]['at'], 'The first progress waited for the slowest chunk.');
    }

    /**
     * The workers have nothing to report until the clock is redrawn: it is,
     * while they are silent, before the first progress.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_ticks_the_clock_while_a_worker_is_silent(): void
    {
        $progress = $this->recorder();
        $ticked = $this->fileCreatedOn('tick');

        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
            ['a', 'b'],
            2,
            static function (array $chunk, \Closure $done) use ($ticked): array {
                self::awaitFile($ticked, 'The clock was never redrawn while the workers were silent.');
                $done(\count($chunk));

                return $chunk;
            },
            $progress,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertSame(['a', 'b'], $results);
        $methods = array_column($this->events, 'method');
        $this->assertContains('tick', $methods, 'The clock was never redrawn while the workers were silent.');
        $this->assertContains('advance', $methods);
        $this->assertLessThan(array_search('advance', $methods, true), array_search('tick', $methods, true), 'No tick before the first progress.');
    }

    /**
     * No worker reports for a while: the progress is told the first file of
     * the chunk in flight the longest, once, so that a pattern holding the
     * run is named while it holds it. The slow worker holds its chunk until
     * it is named.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_names_the_file_a_silent_worker_is_on(): void
    {
        $progress = $this->recorder();
        $named = $this->fileCreatedOn('stalled', 'slow.php');
        $pool = new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1, stallAfter: 0.2);

        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => $pool->run(
            ['fast', 'slow'],
            2,
            static function (array $chunk, \Closure $done) use ($named): array {
                if (['slow'] === $chunk) {
                    self::awaitFile($named, 'The silent worker was never named.');
                }
                $done(\count($chunk));

                return $chunk;
            },
            $progress,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertSame(['fast', 'slow'], $results);
        $stalls = $this->calls('stalled');
        // A busy machine may start the workers slowly enough that the fast
        // one is named first, before its report; the slow one is named once,
        // last, while it holds the run.
        $this->assertContains(array_column($stalls, 'file'), [['slow.php'], ['fast.php', 'slow.php']]);
        $this->assertCount(1, array_keys(array_column($stalls, 'file'), 'slow.php', true));
        $this->assertNotSame([], $stalls);
        $last = $stalls[\count($stalls) - 1];
        $this->assertSame('slow.php', $last['file']);
        // Whole seconds of silence: the 0.2 asked gives a few at most on a
        // busy machine; the default threshold, or another unit, ten or more.
        $this->assertLessThan(10, $last['count'], 'Named after the silence asked, not the default ten seconds.');
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_names_no_file_while_the_workers_report(): void
    {
        $progress = $this->recorder();

        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
            ['a', 'b'],
            2,
            static function (array $chunk, \Closure $done): array {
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
        $this->assertSame([], $this->calls('stalled'));
    }

    /**
     * @return iterable<string, array{items: int, workers: int, started: int}>
     */
    public static function provideStartedWorkers(): iterable
    {
        yield 'more workers than chunks' => ['items' => 3, 'workers' => 8, 'started' => 3];
        yield 'more chunks than workers' => ['items' => 10, 'workers' => 2, 'started' => 2];
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[DataProvider('provideStartedWorkers')]
    public function test_run_tells_the_progress_how_many_workers_it_started(int $items, int $workers, int $started): void
    {
        $progress = $this->recorder();
        $input = range(1, $items);

        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
            $input,
            $workers,
            /** @param list<int> $chunk */
            static fn (array $chunk, \Closure $done): array => array_map(static fn (int $item): int => $item * 2, $chunk),
            $progress,
            'Parallel analysis failed',
            [],
            static fn (int $item): string => 'file'.$item.'.php',
        ));

        $this->assertSame(array_map(static fn (int $item): int => $item * 2, $input), $results);
        $this->assertSame([$started], array_map(static fn (array $call): ?int => $call['count'], $this->calls('workers')));
        $this->assertNothingLeftBehind();
    }

    /**
     * The callers run a single item themselves; the engine still gives the
     * right result when it gets one.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_with_a_single_item_returns_its_result(): void
    {
        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
            ['only'],
            4,
            /** @param list<string> $chunk */
            static fn (array $chunk, \Closure $done): array => array_map(strtoupper(...), $chunk),
            null,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertSame(['ONLY'], $results);
        $this->assertNothingLeftBehind();
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_without_items_returns_no_results(): void
    {
        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
            [],
            4,
            static fn (array $chunk, \Closure $done): array => $chunk,
            null,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item,
        ));

        $this->assertSame([], $results);
        $this->assertNothingLeftBehind();
    }

    /**
     * Ten items, two workers, five items per chunk: x.php:1 x.php:2 y.php:1
     * z.php:1 y.php:2, then five lines of a second file. The message names
     * the first file of the chunk that failed and counts the other distinct
     * files in it.
     *
     * @return iterable<string, array{second: string, prefix: string, failOn: string, message: string}>
     */
    public static function provideWorkerFailure(): iterable
    {
        yield 'chunk spanning three files' => [
            'second' => 'w.php',
            'prefix' => 'Parallel analysis failed',
            'failOn' => 'y.php:1',
            'message' => 'Parallel analysis failed: RuntimeException: Boom (in x.php and 2 more)',
        ];

        yield 'chunk of a single file' => [
            'second' => 'w.php',
            'prefix' => 'Parallel collection failed',
            'failOn' => 'w.php:3',
            'message' => 'Parallel collection failed: RuntimeException: Boom (in w.php)',
        ];

        yield 'non-ASCII file name, kept as it is' => [
            'second' => 'données/éxpressions.php',
            'prefix' => 'Parallel analysis failed',
            'failOn' => 'données/éxpressions.php:2',
            'message' => 'Parallel analysis failed: RuntimeException: Boom (in données/éxpressions.php)',
        ];
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[DataProvider('provideWorkerFailure')]
    public function test_run_reports_a_worker_that_threw_with_the_files_of_its_chunk(string $second, string $prefix, string $failOn, string $message): void
    {
        $pool = new ForkedWorkerPool(chunkFactor: 1);
        $items = $this->failureItems($second);

        $error = $this->failureOf(static fn (): ?array => $pool->run(
            $items,
            2,
            static function (array $chunk, \Closure $done) use ($failOn): array {
                if (\in_array($failOn, $chunk, true)) {
                    throw new \RuntimeException('Boom');
                }
                $done(\count($chunk));

                return $chunk;
            },
            null,
            $prefix,
            [],
            self::fileOf(...),
        ));

        $this->assertSame($message, $error->getMessage());
        $this->assertNothingLeftBehind();
    }

    /**
     * @return iterable<string, array{second: string, failOn: string, message: string}>
     */
    public static function provideWorkerDeath(): iterable
    {
        yield 'chunk spanning three files' => [
            'second' => 'w.php',
            'failOn' => 'y.php:1',
            'message' => 'Parallel analysis failed: a worker exited unexpectedly while reading x.php and 2 more',
        ];

        yield 'chunk of a single file' => [
            'second' => 'w.php',
            'failOn' => 'w.php:3',
            'message' => 'Parallel analysis failed: a worker exited unexpectedly while reading w.php',
        ];

        yield 'non-ASCII file name, kept as it is' => [
            'second' => 'données/éxpressions.php',
            'failOn' => 'données/éxpressions.php:2',
            'message' => 'Parallel analysis failed: a worker exited unexpectedly while reading données/éxpressions.php',
        ];
    }

    /**
     * A worker that dies mid-chunk (a fatal error, the OOM killer, SIGKILL)
     * sends no payload: the message names the files it was reading.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[DataProvider('provideWorkerDeath')]
    public function test_run_reports_a_worker_that_died_with_the_files_of_its_chunk(string $second, string $failOn, string $message): void
    {
        $pool = new ForkedWorkerPool(chunkFactor: 1);
        $items = $this->failureItems($second);

        $error = $this->failureOf(static fn (): ?array => $pool->run(
            $items,
            2,
            static function (array $chunk, \Closure $done) use ($failOn): array {
                if (\in_array($failOn, $chunk, true)) {
                    posix_kill(posix_getpid(), \SIGKILL);
                }
                $done(\count($chunk));

                return $chunk;
            },
            null,
            'Parallel analysis failed',
            [],
            self::fileOf(...),
        ));

        $this->assertSame($message, $error->getMessage());
        $this->assertNothingLeftBehind();
    }

    /**
     * A worker writes its payload file only once told to stop. When it
     * cannot create one, its results cannot reach the parent: the run
     * fails, and leaves nothing behind.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_fails_when_a_worker_cannot_create_its_payload_file(): void
    {
        // Each forked worker inherits this queue: its own tempnam() fails.
        // It also proves the workers create their payload through the
        // tempnam() this test watches.
        LintFunctionOverrides::queueTempnam(false);

        $error = $this->failureOf(static fn (): ?array => (new ForkedWorkerPool())->run(
            ['a', 'b'],
            2,
            static fn (array $chunk, \Closure $done): array => $chunk,
            null,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertStringStartsWith('Parallel analysis failed: ', $error->getMessage());
        $this->assertNothingLeftBehind();
    }

    /**
     * A worker that names a payload file its parent cannot read (written
     * nowhere: its directory does not exist) hands back nothing the parent
     * can trust: the run fails, rather than return no results for its
     * chunks, and leaves nothing behind.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_fails_when_a_worker_payload_cannot_be_read(): void
    {
        // Each forked worker inherits this queue: its own tempnam() gives a
        // path no file can be written to, and sends it all the same.
        LintFunctionOverrides::queueTempnam($this->tempDirectory.'/missing/regexparser_payload');

        $error = $this->failureOf(static fn (): ?array => (new ForkedWorkerPool())->run(
            ['a', 'b'],
            2,
            static fn (array $chunk, \Closure $done): array => $chunk,
            null,
            'Parallel analysis failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertSame('Parallel analysis failed: Invalid worker output.', $error->getMessage());
        $this->assertNothingLeftBehind();
    }

    /**
     * A chunk gives a list of results; anything else cannot be put back in
     * the order of the items, so the run fails rather than drop it.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_rejects_a_chunk_result_that_is_not_a_list(): void
    {
        $error = $this->failureOf(static fn (): ?array => (new ForkedWorkerPool())->run(
            ['a', 'b'],
            2,
            static fn (array $chunk, \Closure $done): string => 'not a list',
            null,
            'Parallel collection failed',
            [],
            static fn (string $item): string => $item.'.php',
        ));

        $this->assertSame('Parallel collection failed: Invalid worker output.', $error->getMessage());
        $this->assertNothingLeftBehind();
    }

    /**
     * What the progress throws stops the run as it is; the workers are
     * still reaped and their payload files removed.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_leaves_nothing_behind_when_the_progress_throws(): void
    {
        $progress = new class implements LintProgress {
            public function step(string $step, ?int $total): void {}

            public function advance(int $count = 1): void
            {
                throw new \LogicException('The display failed.');
            }

            public function tick(): void {}

            public function workers(int $count): void {}

            public function stalled(string $file, int $seconds): void {}

            public function finish(): void {}
        };

        try {
            $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
                range(1, 6),
                3,
                static function (array $chunk, \Closure $done): array {
                    $done(\count($chunk));

                    return $chunk;
                },
                $progress,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            ));
            $this->fail('The run did not fail.');
        } catch (\LogicException $e) {
            $this->assertSame('The display failed.', $e->getMessage());
        }

        $this->assertNothingLeftBehind();
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_returns_null_when_no_channel_can_be_opened(): void
    {
        LintFunctionOverrides::queueStreamSocketPair(false);

        $results = $this->withDeadline(self::DEADLINE, $this->runOfSixItems(...));

        $this->assertNull($results);
        $this->assertNothingLeftBehind();
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_returns_null_when_the_first_fork_fails(): void
    {
        LintFunctionOverrides::queuePcntlForkResult(-1);

        $results = $this->withDeadline(self::DEADLINE, $this->runOfSixItems(...));

        $this->assertNull($results);
        $this->assertNothingLeftBehind();
    }

    /**
     * One worker really started, then the second fork fails: the run gives
     * up (the caller goes serial) and reaps the worker it started.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_returns_null_and_reaps_the_started_worker_when_a_later_fork_fails(): void
    {
        LintFunctionOverrides::$pcntlForkFailAfter = 1;

        $results = $this->withDeadline(self::DEADLINE, $this->runOfSixItems(...));

        $this->assertNull($results);
        $this->assertNothingLeftBehind();
    }

    /**
     * A worker sent SIGTERM the moment it is forked (the next fork failed,
     * the run ends) leaves its parent alive. PHP's own handler re-raises
     * the signal with kill(getpid()), and on macOS a process just forked
     * can still read its parent's pid there: the parent died with it, one
     * run in a few dozen. Run in a PHP process of its own, many times.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_worker_ended_as_it_starts_leaves_its_parent_alive(): void
    {
        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            for ($run = 0; $run < 150; $run++) {
                PHPRegex\Tests\Support\LintFunctionOverrides::reset();
                PHPRegex\Tests\Support\LintFunctionOverrides::$pcntlForkFailAfter = 1;
                $results = (new PHPRegex\Linter\Parallel\ForkedWorkerPool())->run(
                    [1, 2],
                    2,
                    static fn (array $chunk, Closure $done): array => $chunk,
                    null,
                    'Parallel analysis failed',
                    [],
                    static fn (int $item): string => 'file'.$item.'.php',
                );
                if (null !== $results) {
                    echo 'the run did not give up';

                    exit(1);
                }
            }
            echo 'alive';
            PHP_WRAP, var_export(\dirname(__DIR__, 2).'/bootstrap.php', true));

        $this->assertSame('alive', $this->runPhp($script));
    }

    /**
     * The first "worker" is a process id no process has: it never answers
     * on its channel. When the next fork fails the run gives up at once,
     * without waiting for it.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_does_not_wait_for_a_silent_worker_when_a_later_fork_fails(): void
    {
        LintFunctionOverrides::queuePcntlForkResult(99_999_901);
        LintFunctionOverrides::queuePcntlForkResult(-1);
        $start = microtime(true);

        $results = $this->withDeadline(3, $this->runOfSixItems(...));

        $this->assertNull($results);
        $this->assertLessThan(2.0, microtime(true) - $start);
        $this->assertNothingLeftBehind();
    }

    /**
     * @return iterable<string, array{function: string}>
     */
    public static function provideForkFunctions(): iterable
    {
        yield 'pcntl_fork missing' => ['function' => 'pcntl_fork'];
        yield 'pcntl_waitpid missing' => ['function' => 'pcntl_waitpid'];
        yield 'stream_socket_pair missing' => ['function' => 'stream_socket_pair'];
        yield 'stream_select missing' => ['function' => 'stream_select'];
        yield 'pcntl_signal missing' => ['function' => 'pcntl_signal'];
        yield 'pcntl_signal_get_handler missing' => ['function' => 'pcntl_signal_get_handler'];
        yield 'pcntl_async_signals missing' => ['function' => 'pcntl_async_signals'];
        yield 'pcntl_sigprocmask missing' => ['function' => 'pcntl_sigprocmask'];
    }

    #[Test]
    #[DataProvider('provideForkFunctions')]
    public function test_can_fork_is_false_when_a_function_it_needs_is_missing(string $function): void
    {
        LintFunctionOverrides::$missingFunctions = [$function];

        $this->assertFalse(ForkedWorkerPool::canFork());
    }

    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('pcntl_waitpid')]
    public function test_can_fork_is_true_when_everything_it_needs_is_available(): void
    {
        $this->assertTrue(ForkedWorkerPool::canFork());
    }

    /**
     * A worker inherits the output buffers of its parent: it drops them, so
     * what the parent buffered is not written once more when the worker
     * ends. Run in a PHP process of its own, where no test support stands
     * in for a function.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_worker_does_not_write_out_what_its_parent_buffered(): void
    {
        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            ob_start();
            echo "buffered by the parent";
            $results = (new PHPRegex\Linter\Parallel\ForkedWorkerPool())->run(
                [1, 2],
                2,
                static fn (array $chunk, Closure $done): array => $chunk,
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            );
            ob_end_clean();
            echo serialize($results);
            PHP_WRAP, var_export($this->autoload(), true));

        $this->assertSame(serialize([1, 2]), $this->runPhp($script));
    }

    /**
     * A worker ends without running what its parent registered to run at
     * shutdown, nor its destructors: those belong to the parent process (a
     * logger flush, a connection close), and loading the classes they need
     * from a phar in several workers at once reads corrupted bytes (the
     * suite saw "Unterminated comment" in a PHPStan class).
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_worker_does_not_run_its_parents_shutdown_functions(): void
    {
        $marker = sys_get_temp_dir().'/regexparser_pool_marker_'.uniqid('', true);
        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            $parent = getmypid();
            register_shutdown_function(static function () use ($parent): void {
                if (getmypid() !== $parent) {
                    file_put_contents(%s, 'shutdown ran in a worker', FILE_APPEND);
                }
            });
            $guard = new class($parent) {
                public function __construct(private int $parent) {}
                public function __destruct() { if (getmypid() !== $this->parent) { file_put_contents(%2$s, 'destructor ran in a worker', FILE_APPEND); } }
            };
            $results = (new PHPRegex\Linter\Parallel\ForkedWorkerPool())->run(
                [1, 2],
                2,
                static fn (array $chunk, Closure $done): array => $chunk,
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            );
            echo serialize($results);
            PHP_WRAP, var_export($this->autoload(), true), var_export($marker, true));

        $stdout = $this->runPhp($script);
        $ran = is_file($marker);
        @unlink($marker);

        $this->assertSame(serialize([1, 2]), $stdout, 'The workers still hand their results back.');
        $this->assertFalse($ran, 'A shutdown function or a destructor of the parent ran in a worker.');
    }

    /**
     * @return iterable<string, array{death: string}>
     */
    public static function provideParentDeath(): iterable
    {
        yield 'out of memory' => ['death' => "ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024)); \$held = []; while (true) { \$held[] = str_repeat('x', 1024 * 1024); }"];
        yield 'exit' => ['death' => 'exit(0);'];
    }

    /**
     * A parent that dies in the middle of a run, a fatal error as it reads
     * a payload (the memory limit, the most likely) or an exit, never
     * reaches the end of the run: the payload it was reading, and those
     * its other workers had written, stayed in the temp directory, several
     * megabytes each on a large project.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[DataProvider('provideParentDeath')]
    public function test_a_parent_that_dies_reading_a_payload_leaves_no_payload_file(string $death): void
    {
        if (str_contains($death, 'memory_limit')) {
            $this->requiresShutdownOfAnExhaustedProcess('The end of the run');
        }

        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            final class DiesOnRead
            {
                public function __wakeup(): void
                {
                    // Only the parent reads a payload back: it dies once the
                    // other worker has written its own, or a second later.
                    $until = microtime(true) + 1.0;
                    while (count(glob(sys_get_temp_dir().'/regex-lint-*') ?: []) < 2 && microtime(true) < $until) {
                        usleep(10_000);
                    }
                    %s
                }
            }
            (new PHPRegex\Linter\Parallel\ForkedWorkerPool())->run(
                [1, 2],
                2,
                static fn (array $chunk, Closure $done): array => [new DiesOnRead()],
                null,
                'Parallel analysis failed',
                [DiesOnRead::class],
                static fn (int $item): string => 'file'.$item.'.php',
            );
            PHP_WRAP, var_export($this->autoload(), true), $death);

        $this->runPhp($script, ['sys_temp_dir='.$this->tempDirectory]);

        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
    }

    /**
     * The payload may be too large for the memory the parent has left: it
     * dies as it reads the file, whose name nothing holds any more. The
     * file stayed in the temp directory.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_parent_out_of_memory_on_a_payload_file_leaves_no_payload_file(): void
    {
        $this->requiresShutdownOfAnExhaustedProcess('The end of the run');

        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            (new PHPRegex\Linter\Parallel\ForkedWorkerPool())->run(
                [1],
                1,
                static function (array $chunk, Closure $done): array {
                    ini_set('memory_limit', '-1');

                    return [str_repeat('x', 48 * 1024 * 1024)];
                },
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            );
            echo 'the run went on';
            PHP_WRAP, var_export($this->autoload(), true));

        $stdout = $this->runPhp($script, ['sys_temp_dir='.$this->tempDirectory, 'memory_limit=32M', 'display_errors=1']);

        $this->assertStringContainsString('Allowed memory size of 33554432 bytes exhausted', $stdout);
        $this->assertStringNotContainsString('the run went on', $stdout);
        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
    }

    /**
     * The signals by their POSIX number: the rows are read on a PHP without
     * pcntl too, where the constants do not exist.
     *
     * @return iterable<string, array{signal: int}>
     */
    public static function provideEndingSignal(): iterable
    {
        yield 'SIGTERM' => ['signal' => 15];
        yield 'SIGINT' => ['signal' => 2];
        yield 'SIGHUP' => ['signal' => 1];
    }

    /**
     * A signal that ends the parent as a worker hands its results over
     * (Ctrl-C, a CI job cancelled, a terminal closed) skipped the end of
     * the run: the payload files the other workers had written stayed in
     * the temp directory. The parent ends its workers first, then dies of
     * the signal, as it would have.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[DataProvider('provideEndingSignal')]
    public function test_a_signal_at_the_handover_leaves_no_payload_file_and_ends_the_parent(int $signal): void
    {
        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            final class SignalledOnRead
            {
                public function __wakeup(): void
                {
                    // Only the parent reads a payload back: the signal comes
                    // once the other worker has written its own, or a second
                    // later.
                    $until = microtime(true) + 1.0;
                    while (count(glob(sys_get_temp_dir().'/regex-lint-*') ?: []) < 1 && microtime(true) < $until) {
                        usleep(10_000);
                    }
                    posix_kill(getmypid(), %d);
                    usleep(500_000);
                }
            }
            (new PHPRegex\Linter\Parallel\ForkedWorkerPool())->run(
                [1, 2],
                2,
                static fn (array $chunk, Closure $done): array => [new SignalledOnRead()],
                null,
                'Parallel analysis failed',
                [SignalledOnRead::class],
                static fn (int $item): string => 'file'.$item.'.php',
            );
            echo 'the run went on';
            PHP_WRAP, var_export($this->autoload(), true), $signal);

        $process = proc_open([\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'sys_temp_dir='.$this->tempDirectory, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $until = microtime(true) + self::DEADLINE;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $until) {
            usleep(10_000);
        }
        proc_close($process);

        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
        $this->assertSame('', $stdout, 'The run went on past the signal.');
        $this->assertTrue($status['signaled'], 'The parent did not die of the signal.');
        $this->assertSame($signal, $status['termsig']);
    }

    /**
     * @return iterable<string, array{function: string, parameters: string, body: string}>
     */
    public static function provideMomentsOfTheParent(): iterable
    {
        yield 'the name of a payload file read, before the file is removed' => [
            'function' => 'unlink',
            'parameters' => 'string $path',
            'body' => 'if (\str_contains($path, "regex-lint-")) { \posix_kill(\getmypid(), \SIGINT); \usleep(1); } return \unlink($path);',
        ];
        yield 'the last worker reaped, before the handlers are put back' => [
            'function' => 'pcntl_waitpid',
            'parameters' => 'int $pid, ?int &$status = null',
            'body' => '$reaped = \pcntl_waitpid($pid, $status); if (-1 === \pcntl_waitpid(-1, $other, \WNOHANG)) { \posix_kill(\getmypid(), \SIGINT); \usleep(1); } return $reaped;',
        ];
    }

    /**
     * Whenever the signal reaches the parent, no payload file stays and the
     * parent dies of it: a file whose name it has read, and not removed
     * yet, stayed.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[DataProvider('provideMomentsOfTheParent')]
    public function test_a_signal_between_two_steps_of_the_parent_leaves_no_payload_file(string $function, string $parameters, string $body): void
    {
        [$stdout, $status] = $this->runSignalledPool(\sprintf('function %s(%s) { %s }', $function, $parameters, $body));

        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
        $this->assertSame('', $stdout, 'The run went on past the signal.');
        $this->assertTrue($status['signaled'], 'The parent did not die of the signal.');
        $this->assertSame(\SIGINT, $status['termsig']);
    }

    /**
     * A PHP without posix cannot send itself the signal: the run ends its
     * workers and throws, and the caller decides how the process ends.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function test_a_signal_on_a_php_without_posix_stops_the_run_with_an_exception(): void
    {
        [$stdout, $status] = $this->runSignalledPool(<<<'PHP_WRAP'
            function function_exists(string $function): bool { return !\str_starts_with($function, 'posix_') && \function_exists($function); }
            function unlink(string $path): bool { if (\str_contains($path, 'regex-lint-')) { \posix_kill(\getmypid(), \SIGINT); \usleep(1); } return \unlink($path); }
            PHP_WRAP);

        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
        $this->assertSame('The run was stopped by signal 2.', $stdout);
        $this->assertFalse($status['signaled'], 'The library ended the process.');
    }

    /**
     * Ctrl-C and a closed terminal reach the workers too, the whole process
     * group: a worker between the creation of its payload file and the
     * message that names it holds the signal, as it holds SIGTERM. It died
     * of it, and nobody knew the name of the file.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[DataProvider('provideEndingSignal')]
    public function test_a_signal_to_a_worker_writing_its_payload_waits_for_the_name_of_the_file(int $signal): void
    {
        [$stdout] = $this->runSignalledPool(\sprintf('function file_put_contents(string $path, string $data) { $written = \file_put_contents($path, $data); \posix_kill(\posix_getpid(), %d); \usleep(1); return $written; }', $signal));

        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
        $this->assertSame('1,2', $stdout, 'The worker died before it named its file.');
    }

    /**
     * A handler of the host's own takes the signal in the parent alone:
     * the workers inherit it with the rest of the process, and Ctrl-C
     * reaches them too, which ran it once more in each of them.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function test_a_worker_does_not_run_the_signal_handler_of_the_host(): void
    {
        $marker = $this->marker();
        pcntl_signal(\SIGINT, static function () use ($marker): void {
            file_put_contents($marker, 'the handler of the host ran');
        });

        try {
            $error = $this->failureOf(static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
                [1, 2],
                2,
                static function (array $chunk, \Closure $done): array {
                    if ([2] === $chunk) {
                        posix_kill(posix_getpid(), \SIGINT);
                        pcntl_signal_dispatch();
                    }

                    return $chunk;
                },
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            ));

            $this->assertSame('Parallel analysis failed: a worker exited unexpectedly while reading file2.php', $error->getMessage());
            $this->assertFileDoesNotExist($marker);
            $this->assertNothingLeftBehind();
        } finally {
            pcntl_signal(\SIGINT, \SIG_DFL);
        }
    }

    /**
     * A worker that runs out of memory stops the run as the same run in
     * one process stops: a fatal error, named in PHP's words, where it
     * said only that a worker exited. What PHP prints of it goes to the
     * error output, never into the report.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_worker_out_of_memory_fails_the_run_with_the_fatal_error(): void
    {
        $this->requiresShutdownOfAnExhaustedProcess('The fatal error of a worker');

        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            try {
                (new PHPRegex\Linter\Parallel\ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
                    [1, 2],
                    2,
                    static function (array $chunk, Closure $done): array {
                        if ([2] === $chunk) {
                            ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));
                            $held = [];
                            while (true) {
                                $held[] = str_repeat('x', 1024 * 1024);
                            }
                        }

                        return $chunk;
                    },
                    null,
                    'Parallel analysis failed',
                    [],
                    static fn (int $item): string => 'file'.$item.'.php',
                );
            } catch (PHPRegex\Linter\Exception\LintException $e) {
                echo serialize([$e->getMessage(), $e->lintedFile, $e->fatalError]);
            }
            PHP_WRAP, var_export($this->autoload(), true));

        // PHP prints the fatal error of the worker where display_errors
        // says: on the standard output, it went into the middle of the
        // report its parent writes there.
        $stdout = $this->runPhp($script, ['sys_temp_dir='.$this->tempDirectory, 'display_errors=1']);
        $failure = @unserialize($stdout);

        $this->assertIsArray($failure, $stdout);
        [$message, $file, $fatal] = $failure;
        $this->assertIsString($message);
        $this->assertMatchesRegularExpression('/^Fatal error: Allowed memory size of \d+ bytes exhausted \(tried to allocate \d+ bytes\) \(in file2\.php\)\z/', $message);
        $this->assertSame('file2.php', $file);
        $this->assertTrue($fatal);
        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
    }

    /**
     * A handler of the host's own (Symfony Console's, for one) takes the
     * signal once the workers are ended; a host that goes on gets the run
     * stopped, never a report missing what the workers held.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[RequiresFunction('posix_getppid')]
    public function test_a_signal_the_host_handles_ends_the_workers_then_reaches_its_handler(): void
    {
        $received = [];
        $this->assertTheHostHandlesTheEnd(static function (int $signal) use (&$received): void {
            $received[] = $signal;
        });

        $this->assertSame([\SIGTERM], $received);
    }

    /**
     * PHP gives a handler what it knows of the signal beside its number: a
     * handler that asks for it gets it too when the run hands the signal
     * over, where it was called with the number alone and threw.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[RequiresFunction('posix_getppid')]
    public function test_the_handler_of_the_host_gets_what_php_knows_of_the_signal(): void
    {
        $received = [];
        $this->assertTheHostHandlesTheEnd(static function (int $signal, array $info) use (&$received): void {
            $received[] = [$signal, $info['signo'] ?? null];
        });

        $this->assertSame([[\SIGTERM, \SIGTERM]], $received);
    }

    /**
     * A signal the process ignores, as a shell ignores SIGINT for a command
     * it runs in the background, stays ignored: the run goes on.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[RequiresFunction('posix_getppid')]
    public function test_a_signal_the_process_ignores_leaves_the_run_going(): void
    {
        pcntl_signal(\SIGHUP, \SIG_IGN);

        try {
            $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
                [1, 2],
                2,
                static function (array $chunk, \Closure $done): array {
                    if ([1] === $chunk) {
                        posix_kill(posix_getppid(), \SIGHUP);
                    }

                    return $chunk;
                },
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            ));

            $this->assertSame([1, 2], $results);
            $this->assertSame(\SIG_IGN, pcntl_signal_get_handler(\SIGHUP));
            $this->assertNothingLeftBehind();
        } finally {
            pcntl_signal(\SIGHUP, \SIG_DFL);
        }
    }

    /**
     * nohup ignores SIGHUP for the command it starts, and a shell SIGINT
     * for one a script runs in the background: PHP names the default
     * handler for such a signal, and still ignores it. The run goes on past
     * it, where it took the signal for one that ends the process.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[RequiresFunction('posix_getppid')]
    #[DataProvider('provideEndingSignal')]
    public function test_a_signal_ignored_before_php_started_leaves_the_run_going(int $signal): void
    {
        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            $results = (new PHPRegex\Linter\Parallel\ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
                [1, 2],
                2,
                static function (array $chunk, Closure $done): array {
                    if ([1] === $chunk) {
                        posix_kill(posix_getppid(), %2$d);
                        usleep(200_000);
                    }

                    return $chunk;
                },
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            );
            posix_kill(getmypid(), %2$d);
            usleep(1);
            echo implode(',', $results);
            PHP_WRAP, var_export($this->autoload(), true), $signal);

        $command = \sprintf("trap '' %d; exec \"$@\"", $signal);
        $process = proc_open(['/bin/sh', '-c', $command, 'sh', \PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'sys_temp_dir='.$this->tempDirectory, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame('1,2', $stdout, 'The run did not go on past the ignored signal.');
        $this->assertSame([], $this->tempFiles(), 'A payload file was left behind.');
    }

    /**
     * @return iterable<string, array{death: string}>
     */
    public static function provideWorkerEnd(): iterable
    {
        yield 'a worker that threw' => ['death' => 'throw'];
        yield 'a worker that died' => ['death' => 'kill'];
    }

    /**
     * A failure names the first file of the chunk it stopped on, for a
     * report that sets the failure on a file: the checkstyle and GitHub
     * documents of a failed run.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[DataProvider('provideWorkerEnd')]
    public function test_a_failing_worker_names_the_first_file_of_its_chunk(string $death): void
    {
        $pool = new ForkedWorkerPool(chunkFactor: 1);
        $items = $this->failureItems('w.php');

        $error = $this->failureOf(static fn (): ?array => $pool->run(
            $items,
            2,
            static function (array $chunk, \Closure $done) use ($death): array {
                if (\in_array('y.php:1', $chunk, true)) {
                    if ('kill' === $death) {
                        posix_kill(posix_getpid(), \SIGKILL);
                    }

                    throw new \RuntimeException('Boom');
                }

                return $chunk;
            },
            null,
            'Parallel analysis failed',
            [],
            self::fileOf(...),
        ));

        $this->assertSame('x.php', $error->lintedFile);
        $this->assertFalse($error->fatalError);
        $this->assertNothingLeftBehind();
    }

    /**
     * A phar the parent holds open (a Phar object, a stream on one of its
     * files) is read through one descriptor that every worker inherits,
     * with one file offset for all: workers loading its classes at once
     * moved each other's offset and compiled each other's bytes, and died
     * on a parse error (the suite saw it on macOS with PHPStan's phar
     * loaded before a parallel lint). Each worker loads every class of the
     * phar here, in an order of its own.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresPhpExtension('phar')]
    public function test_workers_load_classes_from_a_phar_their_parent_holds_open(): void
    {
        $directory = sys_get_temp_dir().'/regexparser_pool_phar_'.bin2hex(random_bytes(6));
        mkdir($directory);
        $script = \sprintf(<<<'PHP_WRAP'
            require %s;
            $path = %s.'/classes.phar';
            $phar = new Phar($path);
            $phar->startBuffering();
            for ($i = 0; $i < 24; $i++) {
                $phar->addFromString('C'.$i.'.php', "<?php\nnamespace PharClasses;\n/*".str_repeat('x', 32 * 1024)."*/\nfinal class C".$i." { public const ID = ".$i."; }\n");
            }
            $phar->setStub('<?php __HALT_COMPILER();');
            $phar->stopBuffering();
            spl_autoload_register(static function (string $class) use ($path): void {
                if (str_starts_with($class, 'PharClasses\\')) {
                    require 'phar://'.$path.'/'.substr($class, 12).'.php';
                }
            });
            $held = fopen('phar://'.$path.'/C0.php', 'r');
            try {
                echo serialize((new PHPRegex\Linter\Parallel\ForkedWorkerPool())->run(
                    [0, 1, 2, 3],
                    4,
                    static function (array $chunk, Closure $done): array {
                        $ids = [];
                        for ($i = 0; $i < 24; $i++) {
                            $ids[] = ('PharClasses\\C'.(($i + 7 * $chunk[0]) %% 24))::ID;
                        }
                        sort($ids);

                        return [$ids === range(0, 23)];
                    },
                    null,
                    'Parallel analysis failed',
                    [],
                    static fn (int $item): string => 'file'.$item.'.php',
                ));
            } catch (PHPRegex\Linter\Exception\LintException $e) {
                echo substr($e->getMessage(), 0, 200);
            }
            PHP_WRAP, var_export($this->autoload(), true), var_export($directory, true));

        try {
            $stdout = $this->runPhp($script, ['phar.readonly=0', 'sys_temp_dir='.$directory]);
            $left = glob($directory.'/*') ?: [];
        } finally {
            @unlink($directory.'/classes.phar');
            @rmdir($directory);
        }

        $this->assertSame(serialize([true, true, true, true]), $stdout);
        $this->assertSame([$directory.'/classes.phar'], $left, 'The run left a file behind in the temp directory.');
    }

    /**
     * The parent loads its classes under the same lock while its workers
     * run: a class and its parent class, loaded one inside the other, and a
     * class no loader knows. Once the run is over, its class loaders are
     * the ones it had.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_the_parent_loads_classes_while_its_workers_run(): void
    {
        $namespace = 'PHPRegex\Tests\Unit\Lint\Loaded'.bin2hex(random_bytes(6));
        $definitions = [
            $namespace.'\Child' => 'class Child extends Base {}',
            $namespace.'\Base' => 'class Base {}',
        ];
        $define = static function (string $class) use ($namespace, $definitions): void {
            if (isset($definitions[$class])) {
                eval('namespace '.$namespace.'; '.$definitions[$class]);
            }
        };
        spl_autoload_register($define);
        $before = spl_autoload_functions();
        $found = [];

        try {
            $progress = new class(static function () use ($namespace, &$found): void {
                $found = [class_exists($namespace.'\Child'), class_exists($namespace.'\Missing')];
            }) implements LintProgress {

                /**
                 * @param \Closure(): void $onWorkers
                 */
                public function __construct(private readonly \Closure $onWorkers) {}

                public function step(string $step, ?int $total): void {}

                public function advance(int $count = 1): void {}

                public function tick(): void {}

                public function workers(int $count): void
                {
                    ($this->onWorkers)();
                }

                public function stalled(string $file, int $seconds): void {}

                public function finish(): void {}
            };

            $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
                [1, 2],
                2,
                static fn (array $chunk, \Closure $done): array => $chunk,
                $progress,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            ));
            $after = spl_autoload_functions();
        } finally {
            spl_autoload_unregister($define);
        }

        $this->assertSame([1, 2], $results);
        $this->assertSame([true, false], $found, 'The class and its parent load, the unknown class does not.');
        $this->assertSame(get_parent_class($namespace.'\Child'), $namespace.'\Base');
        $this->assertSame($before, $after, 'The run left a class loader of its own behind.');
        $this->assertNothingLeftBehind();
    }

    #[Test]
    public function test_lock_file_is_private_even_with_a_permissive_umask(): void
    {
        $previous = umask(0);
        $path = null;

        try {
            $path = (new \ReflectionMethod(ForkedWorkerPool::class, 'createLock'))->invoke(null);
            $this->assertIsString($path);
            $this->assertSame(0o600, fileperms($path) & 0o777);

            // Independent opens must contend on the same inode.
            $first = fopen($path, 'r');
            $second = fopen($path, 'r');
            $this->assertIsResource($first);
            $this->assertIsResource($second);

            try {
                $this->assertTrue(flock($first, \LOCK_EX | \LOCK_NB));
                $this->assertFalse(flock($second, \LOCK_EX | \LOCK_NB));
                $this->assertTrue(flock($first, \LOCK_UN));
                $this->assertTrue(flock($second, \LOCK_EX | \LOCK_NB));
            } finally {
                fclose($first);
                fclose($second);
            }
        } finally {
            umask($previous);
            if (\is_string($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Without a lock file (the temp directory is full or read-only) the run
     * goes on, its classes loaded as they come.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_goes_on_without_the_lock_file(): void
    {
        LintFunctionOverrides::$lockFileFails = true;
        $before = spl_autoload_functions();

        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
            [1, 2, 3],
            2,
            static fn (array $chunk, \Closure $done): array => $chunk,
            null,
            'Parallel analysis failed',
            [],
            static fn (int $item): string => 'file'.$item.'.php',
        ));

        $this->assertSame([1, 2, 3], $results);
        $this->assertSame($before, spl_autoload_functions());
        $this->assertNothingLeftBehind();
    }

    /**
     * A failure ends the run without waiting for a busy worker to finish its
     * chunk, whatever the parent does with SIGTERM: a handler of its own is
     * not the worker's, and a SIGTERM the parent blocks is let through in
     * the worker.
     *
     * The failure waits for the busy worker to be in its chunk. That worker
     * sleeps for longer than the deadline of the run, then leaves a file: a
     * run that waits for it outlasts the deadline, and a worker let finish
     * its chunk leaves the file. No time is read.
     *
     * Without posix_kill() the pool has no way to end a worker, and waits
     * for it.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    #[DataProvider('provideParentSigterm')]
    public function test_run_ends_a_busy_worker_whatever_the_parent_does_with_sigterm(string $parent): void
    {
        $async = pcntl_async_signals();
        if ('handles' === $parent) {
            pcntl_async_signals(true);
            pcntl_signal(\SIGTERM, static function (): void {});
        } else {
            pcntl_sigprocmask(\SIG_BLOCK, [\SIGTERM]);
        }
        $pool = new ForkedWorkerPool(chunkFactor: 1);
        // Outside the directory of the payload files, which stays empty.
        $marker = sys_get_temp_dir().'/regexparser_pool_busy_'.bin2hex(random_bytes(6));
        $started = $marker.'.started';

        try {
            $error = $this->failureOf(static fn (): ?array => $pool->run(
                ['fails', 'busy'],
                2,
                static function (array $chunk, \Closure $done) use ($marker, $started): array {
                    if (['fails'] === $chunk) {
                        // Fails once the other worker is in its chunk,
                        // however long the machine takes to get it there.
                        for ($waits = 0; $waits < 100 * self::DEADLINE && !is_file($started); $waits++) {
                            usleep(10_000);
                        }

                        throw new \RuntimeException(is_file($started) ? 'Boom' : 'The busy worker never started.');
                    }
                    touch($started);
                    sleep(self::DEADLINE + 2);
                    touch($marker);
                    $done(\count($chunk));

                    return $chunk;
                },
                null,
                'Parallel analysis failed',
                [],
                static fn (string $item): string => $item.'.php',
            ));
        } finally {
            pcntl_sigprocmask(\SIG_UNBLOCK, [\SIGTERM]);
            pcntl_signal(\SIGTERM, \SIG_DFL);
            pcntl_async_signals($async);
            $finished = is_file($marker);
            @unlink($marker);
            @unlink($started);
        }

        $this->assertSame('Parallel analysis failed: RuntimeException: Boom (in fails.php)', $error->getMessage());
        $this->assertFalse($finished, 'The run waited for the busy worker.');
        $this->assertNothingLeftBehind();
    }

    /**
     * @return iterable<string, array{parent: string}>
     */
    public static function provideParentSigterm(): iterable
    {
        yield 'the parent handles SIGTERM' => ['parent' => 'handles'];
        yield 'the parent blocks SIGTERM' => ['parent' => 'blocks'];
    }

    /**
     * A worker told to stop may be slow to write its payload: the parent,
     * ending the run on another worker's failure, still reads its name past
     * the socket timeout, and removes the file.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_reads_a_slow_payload_name_past_the_socket_timeout(): void
    {
        $timeout = (string) \ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', '1');
        $pool = new ForkedWorkerPool(chunkFactor: 1);

        try {
            $error = $this->failureOf(static fn (): ?array => $pool->run(
                ['fails', 'slow'],
                2,
                static function (array $chunk, \Closure $done): array {
                    if (['fails'] === $chunk) {
                        usleep(300_000);

                        throw new \RuntimeException('Boom');
                    }
                    // Its payload file, written once it is told to stop,
                    // takes longer than the socket timeout to name.
                    LintFunctionOverrides::$tempnamDelayMicroseconds = 2_000_000;
                    $done(\count($chunk));

                    return $chunk;
                },
                null,
                'Parallel analysis failed',
                [],
                static fn (string $item): string => $item.'.php',
            ));
        } finally {
            ini_set('default_socket_timeout', $timeout);
        }

        $this->assertSame('Parallel analysis failed: RuntimeException: Boom (in fails.php)', $error->getMessage());
        $this->assertNothingLeftBehind();
    }

    /**
     * A process with many files open (a long-lived host, an IDE plugin)
     * opens the channels past FD_SETSIZE (1024), which select() cannot
     * watch: stream_select() gives false on every call. The run must still
     * end, with the results or with null (the caller then runs serially),
     * not spin for ever counting each failed wait as a silent one.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_setrlimit')]
    public function test_run_does_not_spin_when_the_channels_cannot_be_selected(): void
    {
        $limit = $this->raiseOpenFileLimit(2048);
        $handles = [];

        try {
            for ($i = 0; $i < 1100; $i++) {
                $handle = @fopen(__FILE__, 'r');
                if (false === $handle) {
                    break;
                }
                $handles[] = $handle;
            }
            $this->assertCount(1100, $handles, 'Not enough files could be opened to push the channels past FD_SETSIZE.');

            // The deadline the other runs have: forking the process that
            // runs the whole suite takes seconds on a slow runner, and a run
            // that spins never ends, whatever the deadline.
            $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
                range(0, 9),
                2,
                static fn (array $chunk, \Closure $done): array => $chunk,
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            ));
        } finally {
            foreach ($handles as $handle) {
                fclose($handle);
            }
            $this->restoreOpenFileLimit($limit);
        }

        $this->assertContains($results, [range(0, 9), null]);
        $this->assertNothingLeftBehind();
    }

    /**
     * The parent stalls on its first progress redraw longer than
     * default_socket_timeout (a terminal paused with Ctrl-S, a full stderr
     * pipe). A worker waiting for its next chunk must keep waiting: a
     * channel read that times out is not the parent gone.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_survives_a_parent_stalled_longer_than_the_socket_timeout(): void
    {
        $progress = new class implements LintProgress {
            private bool $stalled = false;

            public function step(string $step, ?int $total): void {}

            public function advance(int $count = 1): void
            {
                if (!$this->stalled) {
                    $this->stalled = true;
                    sleep(2);
                }
            }

            public function tick(): void {}

            public function workers(int $count): void {}

            public function stalled(string $file, int $seconds): void {}

            public function finish(): void {}
        };
        $timeout = ini_set('default_socket_timeout', '1');

        try {
            $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 5))->run(
                range(0, 99),
                2,
                static function (array $chunk, \Closure $done): array {
                    usleep(10_000);
                    $done(\count($chunk));

                    return $chunk;
                },
                $progress,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            ));
        } finally {
            ini_set('default_socket_timeout', false === $timeout ? '60' : $timeout);
        }

        $this->assertSame(range(0, 99), $results);
        $this->assertNothingLeftBehind();
    }

    /**
     * Every chunk throws. One worker hands its failure back quickly; the
     * others are slower to write their payload (a slow disk): each has
     * created its file and not named it yet when the run fails. The run
     * ends on the first failure it reads, without waiting for the other
     * workers, so which of the four chunks it names depends on the
     * machine. Their files are still removed.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_leaves_no_payload_file_when_several_workers_fail_at_once(): void
    {
        $error = $this->failureOf(static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 2))->run(
            range(0, 7),
            4,
            self::workThatThrowsOnEveryChunk(),
            null,
            'Parallel analysis failed',
            [],
            static fn (int $item): string => 'file'.$item.'.php',
        ));

        // Eight items in chunks of two: a chunk starts on an even item.
        $this->assertMatchesRegularExpression('/^Parallel analysis failed: RuntimeException: Boom \(in file[0246]\.php and 1 more\)\z/', $error->getMessage());
        $this->assertNothingLeftBehind();
    }

    /**
     * A worker count no machine has (a typo, a value read from elsewhere)
     * times the chunk factor no longer fits an int: the run still shares
     * the items out, one worker per chunk at most.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_run_with_more_workers_than_an_int_can_multiply(): void
    {
        // Four items, so four workers at most: ten forks of the process
        // running the whole suite outlast the deadline on the macOS runners.
        $results = $this->withDeadline(self::DEADLINE, static fn (): ?array => (new ForkedWorkerPool())->run(
            range(0, 3),
            \PHP_INT_MAX,
            static fn (array $chunk, \Closure $done): array => $chunk,
            null,
            'Parallel analysis failed',
            [],
            static fn (int $item): string => 'file'.$item.'.php',
        ));

        $this->assertSame(range(0, 3), $results);
        $this->assertNothingLeftBehind();
    }

    /**
     * Throws on every chunk: the one holding item 0 after 200 ms, by when
     * the others are writing their payload file unless the machine held
     * them back; the others at once, with a slow tempnam() in their own
     * worker.
     *
     * @return \Closure(list<int>, \Closure(int): void): list<int>
     */
    private static function workThatThrowsOnEveryChunk(): \Closure
    {
        return static function (array $chunk, \Closure $done): array {
            if (\in_array(0, $chunk, true)) {
                usleep(200_000);
            } else {
                // Set in this worker only.
                LintFunctionOverrides::$tempnamDelayMicroseconds = 1_000_000;
            }

            throw new \RuntimeException('Boom');
        };
    }

    /**
     * Raises the soft limit of open files to at least $wanted when the hard
     * limit allows it; the limit it found, to restore, or null.
     */
    private function raiseOpenFileLimit(int $wanted): ?int
    {
        if (!\function_exists('posix_getrlimit') || !\function_exists('posix_setrlimit')) {
            return null;
        }

        $limits = posix_getrlimit();
        $soft = \is_array($limits) ? $limits['soft openfiles'] ?? null : null;
        $hard = \is_array($limits) ? $limits['hard openfiles'] ?? null : null;
        if (!is_numeric($soft) || (int) $soft >= $wanted) {
            return null;
        }

        // The hard limit is kept as it is: lowering it cannot be undone.
        $ceiling = is_numeric($hard) ? (int) $hard : \POSIX_RLIMIT_INFINITY;
        posix_setrlimit(\POSIX_RLIMIT_NOFILE, is_numeric($hard) ? min($wanted, $ceiling) : $wanted, $ceiling);

        return (int) $soft;
    }

    private function restoreOpenFileLimit(?int $soft): void
    {
        if (null === $soft) {
            return;
        }

        $limits = posix_getrlimit();
        $hard = \is_array($limits) ? $limits['hard openfiles'] ?? null : null;
        posix_setrlimit(\POSIX_RLIMIT_NOFILE, $soft, is_numeric($hard) ? (int) $hard : \POSIX_RLIMIT_INFINITY);
    }

    /**
     * @return list<int>|null
     */
    private function runOfSixItems(): ?array
    {
        return (new ForkedWorkerPool())->run(
            range(1, 6),
            3,
            static fn (array $chunk, \Closure $done): array => $chunk,
            null,
            'Parallel analysis failed',
            [],
            static fn (int $item): string => 'file'.$item.'.php',
        );
    }

    /**
     * @return list<string>
     */
    private function failureItems(string $second): array
    {
        return [
            'x.php:1', 'x.php:2', 'y.php:1', 'z.php:1', 'y.php:2',
            $second.':1', $second.':2', $second.':3', $second.':4', $second.':5',
        ];
    }

    private static function fileOf(string $item): string
    {
        return substr($item, 0, (int) strrpos($item, ':'));
    }

    /**
     * @param \Closure(): mixed $run
     */
    private function failureOf(\Closure $run): LintException
    {
        try {
            $this->withDeadline(self::DEADLINE, $run);
        } catch (LintException $e) {
            return $e;
        }

        $this->fail('The run did not fail.');
    }

    /**
     * A SIGTERM sent in the middle of a run ends the workers, reaches the
     * handler of the host, which is put back, and stops the run.
     */
    private function assertTheHostHandlesTheEnd(\Closure $handler): void
    {
        pcntl_signal(\SIGTERM, $handler);

        try {
            $error = $this->failureOf(static fn (): ?array => (new ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
                [1, 2],
                2,
                static function (array $chunk, \Closure $done): array {
                    if ([1] === $chunk) {
                        posix_kill(posix_getppid(), \SIGTERM);
                        sleep(30);
                    }

                    return $chunk;
                },
                null,
                'Parallel analysis failed',
                [],
                static fn (int $item): string => 'file'.$item.'.php',
            ));

            $this->assertSame('The run was stopped by signal 15.', $error->getMessage());
            $this->assertSame($handler, pcntl_signal_get_handler(\SIGTERM), 'The handler of the host was not put back.');
            $this->assertNothingLeftBehind();
        } finally {
            pcntl_signal(\SIGTERM, \SIG_DFL);
        }
    }

    /**
     * Runs under an alarm: a run that waits for ever is interrupted and
     * fails the test instead of hanging the suite.
     *
     * @template R
     *
     * @param \Closure(): R $run
     *
     * @return R
     */
    private function withDeadline(int $seconds, \Closure $run): mixed
    {
        return Deadline::within($seconds, $run);
    }

    /**
     * No payload file left behind, and no worker left to reap: every child
     * was waited for.
     */
    private function assertNothingLeftBehind(): void
    {
        $this->assertSame([], $this->tempFiles(), 'A temp file was left behind.');
        $this->assertSame(-1, pcntl_waitpid(-1, $status, \WNOHANG), 'A worker was left unreaped.');
    }

    /**
     * @return list<string>
     */
    private function tempFiles(): array
    {
        return glob($this->tempDirectory.'/*') ?: [];
    }

    /**
     * A path no file has yet, for a worker and its parent to tell each
     * other through. Outside the directory of the payload files, which
     * stays empty.
     */
    private function marker(): string
    {
        $path = sys_get_temp_dir().'/regexparser_pool_marker_'.bin2hex(random_bytes(6));
        $this->markers[] = $path;

        return $path;
    }

    /**
     * A marker the progress recorder creates once it is told $method (on
     * $file, when one is given).
     */
    private function fileCreatedOn(string $method, ?string $file = null): string
    {
        $path = $this->marker();
        $this->createdOnCall[] = ['method' => $method, 'file' => $file, 'path' => $path];

        return $path;
    }

    /**
     * Waits, in a worker, for a marker its parent creates. Half the deadline
     * at most: a marker that never comes fails the run with $failure, named,
     * before the deadline ends it.
     */
    private static function awaitFile(string $path, string $failure): void
    {
        for ($waits = 0; $waits < 50 * self::DEADLINE && !is_file($path); $waits++) {
            usleep(10_000);
        }

        if (!is_file($path)) {
            throw new \RuntimeException($failure);
        }
    }

    /**
     * A progress that records every call it gets, with the time it got it,
     * and creates the markers asked for that call.
     */
    private function recorder(): LintProgress
    {
        $record = function (string $method, ?int $count, ?string $file = null): void {
            $this->events[] = ['method' => $method, 'count' => $count, 'at' => microtime(true), 'file' => $file];
            foreach ($this->createdOnCall as $created) {
                if ($method === $created['method'] && (null === $created['file'] || $file === $created['file'])) {
                    touch($created['path']);
                }
            }
        };

        return new class($record) implements LintProgress {
            /**
             * @param \Closure(string, ?int, ?string=): void $record
             */
            public function __construct(private readonly \Closure $record) {}

            public function step(string $step, ?int $total): void
            {
                ($this->record)('step', $total);
            }

            public function advance(int $count = 1): void
            {
                ($this->record)('advance', $count);
            }

            public function tick(): void
            {
                ($this->record)('tick', null);
            }

            public function workers(int $count): void
            {
                ($this->record)('workers', $count);
            }

            public function stalled(string $file, int $seconds): void
            {
                ($this->record)('stalled', $seconds, $file);
            }

            public function finish(): void
            {
                ($this->record)('finish', null);
            }
        };
    }

    /**
     * @return list<array{method: string, count: int|null, at: float, file: string|null}>
     */
    private function calls(string $method): array
    {
        return array_values(array_filter($this->events, static fn (array $event): bool => $method === $event['method']));
    }

    private function autoload(): string
    {
        return \dirname(__DIR__, 3).'/vendor/autoload.php';
    }

    /**
     * Runs a pool of two workers on two items in a process of its own,
     * where $override, a function of the namespace of the pool, stands for
     * the one of PHP: it sends a signal at the moment the test is about.
     * The process prints the results once the run is over, or the message
     * of the exception that stopped it.
     *
     * @return array{string, array{signaled: bool, termsig: int}} the standard output, and how the process ended
     */
    private function runSignalledPool(string $override): array
    {
        $script = \sprintf(<<<'PHP_WRAP'
            namespace PHPRegex\Linter\Parallel {
                %s
            }
            namespace {
                require %s;
                try {
                    echo implode(',', (new PHPRegex\Linter\Parallel\ForkedWorkerPool(chunkFactor: 1, maxChunkSize: 1))->run(
                        [1, 2],
                        2,
                        static fn (array $chunk, Closure $done): array => $chunk,
                        null,
                        'Parallel analysis failed',
                        [],
                        static fn (int $item): string => 'file'.$item.'.php',
                    ));
                } catch (PHPRegex\Linter\Exception\LintException $exception) {
                    echo $exception->getMessage();
                }
            }
            PHP_WRAP, $override, var_export($this->autoload(), true));

        $process = proc_open([\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'sys_temp_dir='.$this->tempDirectory, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $until = microtime(true) + self::DEADLINE;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $until) {
            usleep(10_000);
        }
        proc_close($process);

        return [$stdout, ['signaled' => $status['signaled'], 'termsig' => $status['termsig']]];
    }

    /**
     * @param list<string> $ini settings for the process, as "name=value"
     */
    private function runPhp(string $script, array $ini = []): string
    {
        $settings = [];
        foreach ($ini as $setting) {
            $settings[] = '-d';
            $settings[] = $setting;
        }

        $process = proc_open([\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', ...$settings, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $stdout;
    }
}
