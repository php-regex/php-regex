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

namespace PHPRegex\Linter\Parallel;

use PHPRegex\Linter\Exception\LintException;
use PHPRegex\Linter\LintProgress;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Text\Ascii;

/**
 * Shares the linter's work out between long-lived forked workers.
 *
 * The items are cut into small chunks, handed out one at a time as the
 * workers free up, so no worker idles while another works through a long
 * tail. Each worker talks to its parent over a socket pair, one ASCII line
 * per message:
 *
 *  - parent to worker: "<chunk index>", or "stop";
 *  - worker to parent: "p <n>" (n more items done; at most once per report
 *    interval, and at the end of each chunk), "d <chunk index>" (the chunk
 *    is done), "f <path>" (its payload file, written once told to stop or
 *    once a chunk threw).
 *
 * The worker holds the items through the fork: only chunk indexes travel.
 * It creates its payload file only when it stops, so a parent killed midway
 * leaves no file behind. A worker ended early is sent SIGTERM, and Ctrl-C or a
 * closed terminal reaches it as it reaches its parent: it holds these signals
 * from just before it creates its payload file to its end. Either it dies
 * with no file, or its parent reads the name and removes the file.
 *
 * The channels never time out: a parent stalled on its output (a terminal
 * paused with Ctrl-S) is not a parent gone, and a worker waiting for its
 * next chunk keeps waiting.
 *
 * Library code returns; a worker is the one exception. Once its payload is
 * written it must end, not return into the code of its parent (which would
 * go on linting, twice), so it exits here: the only "exit" in the library.
 *
 * @internal
 */
final class ForkedWorkerPool
{
    /**
     * The prefix of the files the workers hand their results over in.
     */
    public const PAYLOAD_PREFIX = 'regex-lint-';

    /**
     * The read and write timeout of the channels, in seconds: about 23
     * days, as long as poll() can wait (its milliseconds fit a C int).
     */
    private const NO_TIMEOUT = 2_000_000;

    /**
     * The errors of PHP that end a process.
     */
    private const FATAL_ERRORS = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR;

    /**
     * The process id of each worker, by worker number.
     *
     * @var array<int, int>
     */
    private array $pids = [];

    /**
     * The parent's end of each worker's channel, while it is open.
     *
     * @var array<int, resource>
     */
    private array $channels = [];

    /**
     * What each worker sent that is not read as a line yet.
     *
     * @var array<int, string>
     */
    private array $buffers = [];

    /**
     * The chunk each worker is on.
     *
     * @var array<int, int>
     */
    private array $inFlight = [];

    /**
     * The workers told to stop: they write a payload file.
     *
     * @var array<int, true>
     */
    private array $stopping = [];

    /**
     * The workers whose payload file was read.
     *
     * @var array<int, true>
     */
    private array $handedBack = [];

    /**
     * The payload file being read, until it is removed: its name has left
     * the buffer, and the shutdown removes the file if the read ends the
     * process.
     */
    private ?string $reading = null;

    private int $nextChunk = 0;

    /**
     * The class loader the parent takes the lock with while its workers
     * run, and the lock file it holds open.
     *
     * @var array{\Closure(string): void, resource}|null
     */
    private ?array $parentLoader = null;

    /**
     * How many classes this process is loading, one inside the other, under
     * the lock: it takes the lock for the outermost one only.
     */
    private static int $loading = 0;

    /**
     * The pool whose workers this process runs now, for the function that
     * ends them when the process ends in the middle of a run.
     */
    private static ?self $running = null;

    /**
     * The process that registered that function: a worker inherits it, and
     * must not end its parent's workers.
     */
    private static ?int $endsRunsOf = null;

    /**
     * What the run replaced to end its workers on a signal: the handler
     * each ending signal had, and whether signals were handled as they
     * came. Empty outside a run, and where pcntl cannot say.
     *
     * @var array{async?: bool, handlers?: array<int, callable|int>}
     */
    private array $trapped = [];

    /**
     * The first ending signal the run received, which ends it, with what
     * PHP knows of it.
     *
     * @var array{int, array<string, int|float>|null}|null
     */
    private ?array $endedBy = null;

    /**
     * Whether this process has ignored a signal since before PHP started,
     * by signal, once it was asked.
     *
     * @var array<int, bool>
     */
    private static array $ignored = [];

    /**
     * When a worker last reported progress.
     */
    private float $reportedAt = 0.0;

    /**
     * Whether the progress was told which file the run is held on since
     * the last report.
     */
    private bool $stallNamed = false;

    /**
     * @param float $stallAfter the seconds without a report after which the progress is told which file holds the run
     */
    public function __construct(
        private readonly int $chunkFactor = 16,
        private readonly int $maxChunkSize = 2000,
        private readonly float $reportInterval = 0.1,
        private readonly float $stallAfter = 10.0,
    ) {}

    /**
     * Whether workers can be forked here: the CLI, with pcntl, the signal
     * calls a worker makes, and the stream functions the channels need.
     */
    public static function canFork(): bool
    {
        return 'cli' === \PHP_SAPI
            && function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_signal_get_handler')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_sigprocmask')
            && function_exists('stream_socket_pair')
            && function_exists('stream_select');
    }

    /**
     * Runs the work on every item across the workers. The progress
     * advances as the workers report, and its clock ticks while they are
     * silent.
     *
     * @template T
     * @template R
     *
     * @param list<T>                                         $items
     * @param \Closure(list<T>, \Closure(int): void): list<R> $work           runs one chunk; calls $done(n) as n items finish
     * @param list<class-string>                              $allowedClasses for unserialize()
     * @param \Closure(T): string                             $describe       names an item (its file) for failure messages
     *
     * @throws LintException a worker threw, or exited without its payload, or a signal the host handles stopped the run
     *
     * @return list<R>|null the results of every chunk, in the order of the items; null when the workers could not be started (the caller runs serially)
     */
    public function run(array $items, int $workers, \Closure $work, ?LintProgress $progress, string $failurePrefix, array $allowedClasses, \Closure $describe): ?array
    {
        if ([] === $items) {
            return [];
        }

        // More workers than items would idle; capped first, the count times
        // the chunk factor cannot overflow.
        $workers = max(1, min($workers, \count($items)));
        $chunks = array_chunk($items, max(1, min($this->maxChunkSize, intdiv(\count($items), $workers * $this->chunkFactor))));
        $seconds = (int) $this->reportInterval;
        $microseconds = (int) (($this->reportInterval - $seconds) * 1_000_000);
        $resultsByChunk = [];

        $this->reset();
        $this->endedBy = null;
        // A fatal error or an exit in the middle of the run skips its
        // finally: the process still ends the workers, and removes the
        // payload files they wrote, on its way out.
        self::$running = $this;
        if (getmypid() !== self::$endsRunsOf) {
            self::$endsRunsOf = (int) getmypid();
            register_shutdown_function(self::endInterruptedRun(...));
        }

        try {
            if (!$this->start(min($workers, \count($chunks)), $chunks, $work) || !$this->selectable()) {
                return null;
            }

            $this->trapEndingSignals();
            $progress?->workers(\count($this->pids));
            // The silence of the workers starts with their first chunk:
            // forking a large process takes seconds on a slow machine, and
            // no chunk is on its way while the workers are forked.
            $this->reportedAt = microtime(true);
            foreach (array_keys($this->channels) as $worker) {
                $this->dispatch($worker, \count($chunks));
            }

            while ([] !== $this->channels && null === $this->endedBy) {
                $read = $this->channels;
                $write = null;
                $except = null;
                // A signal interrupts the wait with false, which leaves the
                // channels untouched: counted as a wait that read nothing.
                // The channels were found selectable, and only fewer of them
                // are waited on as the run goes: false is never a failure
                // that would come back on every wait.
                if (0 === (int) @stream_select($read, $write, $except, $seconds, $microseconds)) {
                    $progress?->tick();
                    if (null !== $progress) {
                        $this->nameStall($progress, $chunks, $describe);
                    }

                    continue;
                }

                foreach (array_keys($read) as $worker) {
                    $this->receive($worker, $chunks, $failurePrefix, $describe);

                    while (null !== ($line = $this->nextLine($worker))) {
                        if (str_starts_with($line, 'p ')) {
                            $this->reportedAt = microtime(true);
                            $this->stallNamed = false;
                            $progress?->advance((int) substr($line, 2));
                        } elseif (str_starts_with($line, 'd ')) {
                            $this->dispatch($worker, \count($chunks));
                        } elseif (str_starts_with($line, 'x ')) {
                            // Reached in a process of a test's own, never in
                            // the test process: see fatalError().
                            $this->fatalError($worker, substr($line, 2), $chunks, $describe);
                        } elseif (str_starts_with($line, 'f ')) {
                            $resultsByChunk += $this->payload($worker, substr($line, 2), $chunks, $failurePrefix, $allowedClasses, $describe);
                        }
                    }
                }
            }
        } finally {
            $this->shutdown();
            $this->releaseParentLoader();
            $handlers = $this->releaseEndingSignals();
            self::$running = null;
            // Read last: the signal may come as late as the lines above.
            if (null !== $this->endedBy) {
                self::endOn($this->endedBy, $handlers[$this->endedBy[0]] ?? \SIG_DFL);
            }
        }

        ksort($resultsByChunk);
        $results = [];
        foreach ($resultsByChunk as $chunkResults) {
            foreach ($chunkResults as $result) {
                $results[] = $result;
            }
        }

        return $results;
    }

    private function reset(): void
    {
        $this->pids = [];
        $this->channels = [];
        $this->buffers = [];
        $this->inFlight = [];
        $this->stopping = [];
        $this->handedBack = [];
        $this->reading = null;
        $this->nextChunk = 0;
        $this->reportedAt = microtime(true);
        $this->stallNamed = false;
    }

    /**
     * No worker reported for $stallAfter seconds: the progress is told,
     * once until the next report, the first file of the chunk in flight
     * the longest, the lowest index, as the chunks go out in order.
     *
     * @template T
     *
     * @param list<list<T>>       $chunks
     * @param \Closure(T): string $describe
     */
    private function nameStall(LintProgress $progress, array $chunks, \Closure $describe): void
    {
        $silent = microtime(true) - $this->reportedAt;
        if ($this->stallNamed || $silent < $this->stallAfter || [] === $this->inFlight) {
            return;
        }

        $this->stallNamed = true;
        $progress->stalled($describe($chunks[min($this->inFlight)][0]), (int) $silent);
    }

    /**
     * Forks the workers, each with its channel. False when a channel or a
     * fork failed: the workers already started are left to the shutdown,
     * which ends them.
     *
     * @template T
     * @template R
     *
     * @param list<list<T>>                                   $chunks
     * @param \Closure(list<T>, \Closure(int): void): list<R> $work
     */
    private function start(int $count, array $chunks, \Closure $work): bool
    {
        // A file the parent holds open, a phar it loaded classes from among
        // them, is one descriptor every worker inherits, with one offset for
        // all: two processes reading it at once read each other's bytes. The
        // workers and their parent load their classes one at a time, each
        // through a lock file of its own opening; the file is gone once they
        // all hold it, so a run killed midway leaves none behind.
        $lock = self::createLock();

        try {
            for ($worker = 0; $worker < $count; $worker++) {
                $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
                if (false === $pair) {
                    return false;
                }

                [$parentEnd, $workerEnd] = $pair;
                $workerLock = null === $lock ? false : @fopen($lock, 'r');
                // PHP handles SIGTERM itself and raises it again with
                // kill(getpid()): on macOS a process just forked can still
                // read its parent's pid there, and a worker ended as it
                // starts killed its parent. The worker is forked with the
                // ending signals blocked, and lets them through once set up.
                pcntl_sigprocmask(\SIG_BLOCK, self::endingSignals(), $mask);
                $mask = array_values(array_filter(\is_array($mask) ? $mask : [], \is_int(...)));
                $pid = pcntl_fork();
                if (0 !== $pid) {
                    pcntl_sigprocmask(\SIG_SETMASK, $mask);
                }

                if (-1 === $pid) {
                    fclose($parentEnd);
                    fclose($workerEnd);
                    if (false !== $workerLock) {
                        fclose($workerLock);
                    }

                    return false;
                }

                if (0 === $pid) {
                    // Unreachable from a test: only the forked worker runs
                    // this line, and its coverage ends with it.
                    self::takeSignalsAsAWorker($mask);
                    $this->work($parentEnd, $workerEnd, $chunks, $work, $workerLock);
                }

                // The parent keeps its own end only: once the worker is gone,
                // nothing holds the other end open, and the channel reads
                // EOF. The worker's lock is its own: a worker that dies
                // holding it lets it go.
                fclose($workerEnd);
                if (false !== $workerLock) {
                    fclose($workerLock);
                }

                stream_set_timeout($parentEnd, self::NO_TIMEOUT);
                $this->pids[$worker] = $pid;
                $this->channels[$worker] = $parentEnd;
                $this->buffers[$worker] = '';
            }

            $parentLock = null === $lock ? false : @fopen($lock, 'r');
            if (false !== $parentLock) {
                $this->parentLoader = [self::loadClassesOneAtATime($parentLock), $parentLock];
            }
        } finally {
            if (null !== $lock) {
                @unlink($lock);
            }
        }

        return true;
    }

    /**
     * An empty file for the workers and their parent to lock, in the temp
     * directory; null when it cannot be created: the run goes on without
     * the lock.
     */
    private static function createLock(): ?string
    {
        // tempnam creates the inode with mode 0600, before it is exposed.
        $path = @tempnam(sys_get_temp_dir(), 'regexparser_lock_');

        return false === $path ? null : $path;
    }

    /**
     * Registers, before every other, a class loader that runs the others
     * under the lock held through $lock: one class loaded at a time across
     * the processes that lock the same file.
     *
     * @param resource $lock
     *
     * @return \Closure(string): void
     */
    private static function loadClassesOneAtATime($lock): \Closure
    {
        $loader = null;
        $loader = static function (string $class) use ($lock, &$loader): void {
            // The parent class or an interface of the class being loaded is
            // loaded under the lock already held.
            if (0 === self::$loading++) {
                flock($lock, \LOCK_EX);
            }

            try {
                foreach (spl_autoload_functions() as $next) {
                    if ($next === $loader) {
                        continue;
                    }

                    $next($class);
                    if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
                        return;
                    }
                }
            } finally {
                if (0 === --self::$loading) {
                    flock($lock, \LOCK_UN);
                }
            }
        };
        spl_autoload_register($loader, true, true);

        return $loader;
    }

    /**
     * The parent loads its classes as it did before the run.
     */
    private function releaseParentLoader(): void
    {
        if (null === $this->parentLoader) {
            return;
        }

        [$loader, $lock] = $this->parentLoader;
        spl_autoload_unregister($loader);
        fclose($lock);
        $this->parentLoader = null;
    }

    /**
     * Whether the channels can be waited on. select() cannot watch a
     * descriptor numbered past FD_SETSIZE (a process with many files open):
     * stream_select() then gives false at once, on every call, and the
     * caller runs serially. A signal interrupts one wait, not three in a
     * row.
     */
    private function selectable(): bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $read = $this->channels;
            $write = null;
            $except = null;
            if (false !== @stream_select($read, $write, $except, 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hands the worker the next chunk, or tells it to stop.
     */
    private function dispatch(int $worker, int $chunkCount): void
    {
        unset($this->inFlight[$worker]);
        if ($this->nextChunk < $chunkCount) {
            $this->inFlight[$worker] = $this->nextChunk;
            $message = $this->nextChunk++."\n";
        } else {
            $this->stopping[$worker] = true;
            $message = "stop\n";
        }

        // A worker already gone breaks the pipe: the write fails, and its
        // channel reads EOF, which the loop reports.
        @fwrite($this->channels[$worker], $message);
    }

    /**
     * Reads what the worker sent into its buffer. At EOF the worker is
     * gone: reaped, and reported when it left without its payload.
     *
     * @template T
     *
     * @param list<list<T>>       $chunks
     * @param \Closure(T): string $describe
     */
    private function receive(int $worker, array $chunks, string $failurePrefix, \Closure $describe): void
    {
        $data = fread($this->channels[$worker], 8192);
        if (false !== $data && '' !== $data) {
            $this->buffers[$worker] .= $data;

            return;
        }

        $this->close($worker);
        if (isset($this->handedBack[$worker])) {
            return;
        }

        $chunk = $this->inFlight[$worker] ?? null;

        throw new LintException(null === $chunk
            ? $failurePrefix.': a worker exited without handing back its results'
            : \sprintf('%s: a worker exited unexpectedly while reading %s', $failurePrefix, self::describeChunk($chunks[$chunk], $describe)), lintedFile: null === $chunk ? null : self::firstFile($chunks[$chunk], $describe));
    }

    /**
     * Takes the next full line out of the worker's buffer, so a line not
     * handled yet stays there for the shutdown.
     */
    private function nextLine(int $worker): ?string
    {
        $end = strpos($this->buffers[$worker], "\n");
        if (false === $end) {
            return null;
        }

        $line = substr($this->buffers[$worker], 0, $end);
        $this->buffers[$worker] = substr($this->buffers[$worker], $end + 1);

        return $line;
    }

    /**
     * Reads a worker's payload file and removes it: the results of its
     * chunks by chunk index, or the failure its chunk threw.
     *
     * @template T
     *
     * @param list<list<T>>       $chunks
     * @param list<class-string>  $allowedClasses
     * @param \Closure(T): string $describe
     *
     * @return array<int, array<mixed>>
     */
    private function payload(int $worker, string $path, array $chunks, string $failurePrefix, array $allowedClasses, \Closure $describe): array
    {
        $this->handedBack[$worker] = true;
        // Removed before it is read back: reading a large payload is where
        // the parent runs out of memory. It may as it reads the file: the
        // shutdown removes the one being read.
        $this->reading = $path;
        $data = (string) @file_get_contents($path);
        @unlink($path);
        $this->reading = null;
        $payload = @unserialize($data, ['allowed_classes' => $allowedClasses]);
        unset($data);

        $chunk = $this->inFlight[$worker] ?? null;
        $class = \is_array($payload) ? $payload['class'] ?? null : null;
        $message = \is_array($payload) ? $payload['message'] ?? null : null;
        if (\is_string($class) && \is_string($message) && null !== $chunk) {
            throw new LintException(\sprintf('%s: %s: %s (in %s)', $failurePrefix, $class, $message, self::describeChunk($chunks[$chunk], $describe)), lintedFile: self::firstFile($chunks[$chunk], $describe));
        }

        // Each chunk gives a list: anything else cannot be put back in the
        // order of the items.
        $results = \is_array($payload) && true === ($payload['ok'] ?? null) ? $payload['results'] ?? null : null;
        $valid = \is_array($results);
        $byChunk = [];
        foreach (\is_array($results) ? $results : [] as $index => $chunkResults) {
            if (\is_int($index) && \is_array($chunkResults)) {
                $byChunk[$index] = $chunkResults;
            } else {
                $valid = false;
            }
        }

        if (!$valid) {
            throw new LintException($failurePrefix.': Invalid worker output.');
        }

        return $byChunk;
    }

    /**
     * "x.php", or "x.php and 2 more": the first file of the chunk, and how
     * many other files it holds.
     *
     * @template T
     *
     * @param list<T>             $chunk
     * @param \Closure(T): string $describe
     */
    private static function describeChunk(array $chunk, \Closure $describe): string
    {
        $files = array_unique(array_map($describe, $chunk));
        $first = (string) array_shift($files);

        return [] === $files ? $first : \sprintf('%s and %d more', $first, \count($files));
    }

    /**
     * The first file of a chunk, the one a failure in it is set on.
     *
     * @template T
     *
     * @param list<T>             $chunk
     * @param \Closure(T): string $describe
     */
    private static function firstFile(array $chunk, \Closure $describe): ?string
    {
        return [] === $chunk ? null : $describe($chunk[0]);
    }

    /**
     * A worker died of a fatal error of PHP, the memory limit for one: the
     * run stops on it as a run in one process stops, in PHP's words, with
     * the files the worker was reading.
     *
     * @template T
     *
     * @param list<list<T>>       $chunks
     * @param \Closure(T): string $describe
     */
    private function fatalError(int $worker, string $error, array $chunks, \Closure $describe): never
    {
        // Unreachable from a test in the test process: a worker forked from
        // it that dies of a fatal error runs the test runner's own shutdown
        // code. A test runs these lines in a process of their own.
        $chunk = $this->inFlight[$worker] ?? null;

        throw new LintException(
            null === $chunk ? 'Fatal error: '.$error : \sprintf('Fatal error: %s (in %s)', $error, self::describeChunk($chunks[$chunk], $describe)),
            lintedFile: null === $chunk ? null : self::firstFile($chunks[$chunk], $describe),
            fatalError: true,
        );
    }

    /**
     * The signals that end a process from the outside: Ctrl-C, a cancelled
     * CI job, a closed terminal. Read where pcntl is there: Windows has no
     * such constants.
     *
     * @return list<int>
     */
    private static function endingSignals(): array
    {
        return [\SIGINT, \SIGTERM, \SIGHUP];
    }

    /**
     * Ends the run, and its workers with it, before an ending signal ends
     * the process: the payload files a worker wrote would stay in the temp
     * directory. The signal is only noted as it comes, between any two
     * steps of the run, and the run ends on it where it holds no file. A
     * signal the process ignores stays ignored.
     */
    private function trapEndingSignals(): void
    {
        $handlers = [];
        foreach (self::endingSignals() as $signal) {
            $handler = pcntl_signal_get_handler($signal);
            if (\SIG_IGN !== $handler) {
                $handlers[$signal] = $handler;
            }
        }

        $handlers = array_diff_key($handlers, array_flip(self::ignoredSignals(array_keys($handlers, \SIG_DFL, true))));
        $this->trapped = ['async' => pcntl_async_signals(true), 'handlers' => $handlers];
        foreach (array_keys($handlers) as $signal) {
            pcntl_signal($signal, $this->endBy(...));
        }
    }

    /**
     * Notes the first ending signal of the run: the handler of each of
     * them while it lasts.
     *
     * @param array<string, int|float>|null $info
     */
    private function endBy(int $signal, ?array $info): void
    {
        $this->endedBy ??= [$signal, $info];
    }

    /**
     * Those of the signals this process has ignored since before PHP
     * started: nohup ignores SIGHUP for the command it runs, and a shell
     * SIGINT for one a script runs in the background. PHP names the default
     * handler for them, so a process forked from this one is sent each: it
     * outlives a signal both ignore.
     *
     * @param list<int> $signals
     *
     * @return list<int>
     */
    private static function ignoredSignals(array $signals): array
    {
        $probes = [];
        foreach (function_exists('posix_kill') && function_exists('posix_getpid') ? $signals : [] as $signal) {
            if (isset(self::$ignored[$signal])) {
                continue;
            }

            // Blocked while it is forked, as a worker is.
            pcntl_sigprocmask(\SIG_BLOCK, self::endingSignals(), $mask);
            $pid = pcntl_fork();
            if (0 === $pid) {
                // Unreachable from a test: only the forked process runs these
                // lines, and its coverage ends with it.
                posix_kill(posix_getpid(), $signal);
                pcntl_sigprocmask(\SIG_UNBLOCK, [$signal]);
                posix_kill(posix_getpid(), \SIGKILL);
            }

            pcntl_sigprocmask(\SIG_SETMASK, \is_array($mask) ? $mask : []);
            if ($pid > 0) {
                $probes[$signal] = $pid;
            }
        }

        foreach ($probes as $signal => $pid) {
            pcntl_waitpid($pid, $status);
            self::$ignored[$signal] = \is_int($status) && pcntl_wifsignaled($status) && \SIGKILL === pcntl_wtermsig($status);
        }

        return array_values(array_filter($signals, static fn (int $signal): bool => self::$ignored[$signal] ?? false));
    }

    /**
     * Puts back the handlers the run replaced, and gives them.
     *
     * @return array<int, callable|int>
     */
    private function releaseEndingSignals(): array
    {
        $handlers = $this->trapped['handlers'] ?? [];
        foreach ($handlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        if (isset($this->trapped['async'])) {
            pcntl_async_signals($this->trapped['async']);
        }

        $this->trapped = [];

        return $handlers;
    }

    /**
     * The handler the process had takes the signal that ended the run: the
     * default one ends the process with it, as it would have, and the exit
     * status says which. A handler of the host's is called as PHP calls it.
     *
     * @param array{int, array<string, int|float>|null} $endedBy the signal, and what PHP knows of it
     *
     * @throws LintException the handler of the host returned, or PHP has no posix to send the signal with
     */
    private static function endOn(array $endedBy, callable|int $handler): never
    {
        [$signal, $info] = $endedBy;
        if (\is_callable($handler)) {
            $handler($signal, $info);
        } elseif (function_exists('posix_kill') && function_exists('posix_getpid')) {
            // Ends the process: a test reaches it in a process of its own.
            pcntl_signal($signal, \SIG_DFL);
            posix_kill(posix_getpid(), $signal);
        }

        throw new LintException(\sprintf('The run was stopped by signal %d.', $signal));
    }

    /**
     * What a worker does with the ending signals. A handler of the host's
     * own belongs to the parent, which gets Ctrl-C as well: the worker dies
     * of the signal instead. The parent ends it with SIGTERM, whatever the
     * process did with that signal, blocked or not.
     *
     * @param list<int> $mask the signals its parent blocks
     */
    private static function takeSignalsAsAWorker(array $mask): void
    {
        // Only a worker runs these lines: its coverage ends with it.
        foreach (self::endingSignals() as $signal) {
            if (\SIGTERM === $signal || \is_callable(pcntl_signal_get_handler($signal))) {
                pcntl_signal($signal, \SIG_DFL);
            }
        }

        pcntl_sigprocmask(\SIG_SETMASK, array_diff($mask, [\SIGTERM]));
    }

    private function close(int $worker): void
    {
        fclose($this->channels[$worker]);
        unset($this->channels[$worker]);
        // Its channel at EOF, the worker has exited: the wait does not
        // block, and a process id no process has gives -1 at once.
        pcntl_waitpid($this->pids[$worker], $status);
    }

    /**
     * Ends every worker still running, however the run ended. A worker not
     * told to stop is sent SIGTERM: in the middle of a chunk it has no
     * payload file yet, and one writing its failure holds the signal until
     * it has named its file. A worker told to stop is let write its payload
     * file. Every file named is removed, and every worker reaped.
     */
    private function shutdown(): void
    {
        if (null !== $this->reading) {
            @unlink($this->reading);
        }

        foreach ($this->channels as $worker => $channel) {
            // A worker waiting for its next chunk reads EOF, and exits.
            stream_socket_shutdown($channel, \STREAM_SHUT_WR);
            if (!isset($this->stopping[$worker]) && function_exists('posix_kill')) {
                posix_kill($this->pids[$worker], \SIGTERM);
            }

            // Read up to EOF: the worker is gone, its file named if it had one.
            $rest = $this->buffers[$worker].stream_get_contents($channel);
            if (1 === LibraryPcre::match('/^f (.+)$/m', $rest, $match)) {
                @unlink($match[1]);
            }

            $this->close($worker);
        }

        $this->reset();
    }

    /**
     * Ends the workers of a run the process left in the middle, a fatal
     * error or an exit having skipped its finally. It runs once the process
     * ends, past what a test can measure; in a worker, which inherits it,
     * it does nothing.
     */
    private static function endInterruptedRun(): void
    {
        // Unreachable from a test: only a process ending in the middle of
        // a run, after its coverage stops, runs these lines.
        if (null !== self::$running && getmypid() === self::$endsRunsOf) {
            self::$running->shutdown();
        }
    }

    /**
     * What a worker does until it ends: runs each chunk it is handed,
     * reports its progress, then writes its payload file. It never returns.
     *
     * @template T
     * @template R
     *
     * @param resource                                        $parentEnd
     * @param resource                                        $channel
     * @param list<list<T>>                                   $chunks
     * @param \Closure(list<T>, \Closure(int): void): list<R> $work
     * @param resource|false                                  $lock      the lock file this worker opened, false without one
     */
    private function work($parentEnd, $channel, array $chunks, \Closure $work, $lock): never
    {
        // Only a worker runs these lines: its coverage ends with it.
        if (false !== $lock) {
            self::loadClassesOneAtATime($lock);
        }

        // The parent's ends, of this channel and of the channels forked
        // before it: held open here, they would keep this worker from
        // reading EOF when the parent is gone.
        fclose($parentEnd);
        foreach ($this->channels as $sibling) {
            fclose($sibling);
        }

        // What the parent buffered would be written once more when the
        // worker ends.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // The channel waits as long as the parent does.
        stream_set_timeout($channel, self::NO_TIMEOUT);

        // A worker writes nothing on the standard output, its parent's
        // report: an error PHP displays goes to the error output.
        $display = \function_exists('ini_get') ? Ascii::lower((string) ini_get('display_errors')) : '';
        if (!\in_array($display, ['', '0', 'off', 'stderr'], true) && \function_exists('ini_set')) {
            @ini_set('display_errors', 'stderr');
        }

        // A fatal error of PHP, the memory limit for one, still names
        // itself to the parent: the run stops on it as a run in one process
        // does. The reserve makes room to say it once the memory is gone.
        $reserve = str_repeat("\0", 65_536);
        register_shutdown_function(static function () use ($channel, &$reserve): void {
            $reserve = null;
            $error = error_get_last();
            if (null !== $error && 0 !== ($error['type'] & self::FATAL_ERRORS)) {
                @fwrite($channel, 'x '.strtr($error['message'], "\r\n", '  ')."\n");
            }
        });

        try {
            $this->serve($channel, $chunks, $work);
        } catch (\Throwable) {
            // Nothing to hand back: the parent reads EOF and reports it.
        }

        // The shutdown functions and destructors the worker inherited belong
        // to its parent: they would flush, close or notify on its behalf, and
        // load their classes in every worker at once, which reads corrupted
        // bytes from a phar. The worker ends without them; its parent reads
        // the channel, never the exit code.
        if (function_exists('posix_kill') && function_exists('posix_getpid')) {
            posix_kill(posix_getpid(), \SIGKILL);
        }

        exit(0);
    }

    /**
     * @template T
     * @template R
     *
     * @param resource                                        $channel
     * @param list<list<T>>                                   $chunks
     * @param \Closure(list<T>, \Closure(int): void): list<R> $work
     */
    private function serve($channel, array $chunks, \Closure $work): void
    {
        $results = [];
        $reported = microtime(true);

        while (true) {
            $line = fgets($channel);
            // The parent is gone: nobody would read the payload.
            if (false === $line) {
                return;
            }

            if ("stop\n" === $line) {
                $payload = ['ok' => true, 'results' => $results];

                break;
            }

            $index = (int) $line;
            $pending = 0;
            $done = function (int $count) use ($channel, &$pending, &$reported): void {
                $pending += $count;
                if (microtime(true) - $reported >= $this->reportInterval) {
                    @fwrite($channel, 'p '.$pending."\n");
                    $pending = 0;
                    $reported = microtime(true);
                }
            };

            try {
                $results[$index] = $work($chunks[$index], $done);
            } catch (\Throwable $e) {
                $payload = ['ok' => false, 'class' => $e::class, 'message' => $e->getMessage()];

                break;
            }

            @fwrite($channel, ($pending > 0 ? 'p '.$pending."\n" : '').'d '.$index."\n");
        }

        // Serialized first: what cannot be serialized throws before a file
        // exists. From the file created to its name sent, the ending signals
        // wait: the worker never dies holding a file its parent cannot
        // name. They are never let through again: the worker ends by
        // SIGKILL, or by exit without posix.
        $data = serialize($payload);
        pcntl_sigprocmask(\SIG_BLOCK, self::endingSignals());
        $path = tempnam(sys_get_temp_dir(), self::PAYLOAD_PREFIX);
        if (false !== $path) {
            file_put_contents($path, $data);
            fwrite($channel, 'f '.$path."\n");
        }
    }
}
