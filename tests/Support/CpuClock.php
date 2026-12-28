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

namespace PHPRegex\Tests\Support;

use PHPRegex\Parser\Text\Path;

/**
 * The CPU time of the process, for the tests that hold a computation to a
 * time budget: unlike the wall clock, it does not count the time the
 * process waits while the machine runs others, the other processes of a
 * parallel run among them. The time of the processes it starts is not
 * counted either: a budget on work done in a child process reads the wall
 * clock.
 */
final class CpuClock
{
    /**
     * How many values a round starts above the one before it: 48 KB of the
     * 256 KB of a page of PHP's stack, which the rounds go through without
     * coming back to one height soon.
     */
    private const VALUES_BETWEEN_ROUNDS = 3001;

    private const VALUES_OF_A_PAGE = 16384;

    /**
     * The user and system time of the process, in nanoseconds, to subtract
     * as hrtime(true) is: their sum is exact to the microsecond on Linux and
     * macOS, where each alone may be sampled.
     */
    public static function nanoseconds(): int
    {
        // Windows accounts the CPU time of a process in quanta of 15.6 ms,
        // which say nothing of a read of a few milliseconds: the wall
        // clock is read there.
        if (Path::onWindows()) {
            return (int) hrtime(true); // an int on the 64-bit PHP the suite runs on
        }

        $usage = getrusage();
        if (false === $usage) {
            throw new \RuntimeException('getrusage() failed: the CPU time of the process cannot be read.');
        }

        $microseconds = 0;
        foreach (['ru_utime.tv_sec' => 1_000_000, 'ru_utime.tv_usec' => 1, 'ru_stime.tv_sec' => 1_000_000, 'ru_stime.tv_usec' => 1] as $field => $unit) {
            $value = $usage[$field] ?? 0;
            $microseconds += (\is_int($value) ? $value : 0) * $unit;
        }

        return $microseconds * 1000;
    }

    /**
     * The same, in seconds.
     */
    public static function seconds(): float
    {
        return self::nanoseconds() / 1e9;
    }

    /**
     * The CPU time $work takes, in seconds, with the cycle collector held.
     *
     * The collector runs once the engine has counted enough values that may
     * be garbage, and each run walks what those values reach: what it costs
     * is the process's, not the work's. A larger read sets it off where its
     * smaller twin does not, and in the process of the whole suite a linear
     * read then took ten to twelve times its twin, four to five with the
     * collector held. The cycles earlier work left are collected first, so
     * that they do not add up from one reading to the next.
     *
     * @param \Closure(): void       $work
     * @param (\Closure(): int)|null $clock as timed() takes it
     */
    public static function time(\Closure $work, ?\Closure $clock = null): float
    {
        self::timed($work, $seconds, $clock);

        return $seconds;
    }

    /**
     * The least CPU time each piece of work takes over $runs rounds at
     * least, for the reads a test compares by their times: within a round
     * the pieces run in turn, and a first round is left out. A machine
     * slower for a while, as it warms or as a shared runner serves others,
     * then charges every piece alike, where timing the runs of one piece
     * before those of the next charged the slow start to the first alone.
     *
     * The rounds go on until the readings span $span seconds of CPU time,
     * so that a process the machine leaves aside meanwhile is still given
     * its rounds. Three rounds
     * of a loop of a tenth of a millisecond last a few hundredths of a
     * second: a runner that slows down in the middle of them shows its quick
     * side to one piece and its slow side alone to the other, and a linear
     * loop then took 7.7 times its twin of a quarter of its length, a
     * quadratic one 7.3 times where it takes fifteen. The collector is held
     * over the rounds added, and not run before each reading: in the process
     * of the whole suite it takes longer than the reading.
     *
     * Each round starts at another height of PHP's stack: a work that calls
     * itself deep, right over the edge of a page of it, asks for the page and
     * gives it back at each call, and took up to three times as long there in
     * a process that holds much memory.
     *
     * @template K of array-key
     *
     * @param array<K, \Closure(): void> $works
     * @param (\Closure(): int)|null     $clock as timed() takes it
     *
     * @return array<K, float>
     */
    public static function leastInTurn(array $works, int $runs = 3, float $span = 0.2, ?\Closure $clock = null): array
    {
        $clock ??= self::nanoseconds(...);
        $least = [];
        $read = 0.0;
        for ($round = 0; $round <= $runs; $round++) {
            foreach ($works as $key => $work) {
                $seconds = self::atHeight($round, static fn (): float => self::time($work, $clock));
                $read += $seconds;
                if (0 < $round) {
                    $least[$key] = min($least[$key] ?? \INF, $seconds);
                }
            }
        }

        if ($read >= $span) {
            return $least;
        }

        $collects = gc_enabled();
        gc_disable();

        try {
            $end = $clock() + (int) (($span - $read) * 1e9);
            for (; $clock() < $end; $round++) {
                foreach ($works as $key => $work) {
                    $least[$key] = min($least[$key] ?? \INF, self::atHeight($round, static function () use ($work, $clock): float {
                        $start = $clock();
                        $work();

                        return ($clock() - $start) / 1e9;
                    }));
                }
            }
        } finally {
            if ($collects) {
                gc_enable();
            }
        }

        return $least;
    }

    /**
     * The least CPU time one run of each piece of work takes, read as
     * leastInTurn() reads it, each piece run as many times in a row as
     * bring the first, the shortest, to $atLeast seconds: the number of
     * runs doubles from one until each of three readings does, since a
     * first run, slow for a reason of its own, would stop it at one. A
     * piece that lasts a few hundredths of a millisecond is then read over
     * hundreds of runs, and neither the grain of the clock nor a moment the
     * machine spends elsewhere weighs on one reading of it more than on its
     * long twin.
     *
     * @template K of array-key
     *
     * @param array<K, \Closure(): void> $works
     *
     * @return array<K, float>
     */
    public static function leastPerRunInTurn(array $works, float $atLeast = 0.002, int $runs = 3, float $span = 0.2): array
    {
        $first = reset($works);
        if (false === $first) {
            return [];
        }

        // A clock that does not move would double for ever: a million runs
        // of the shortest piece is the most it is read over.
        $times = 1;
        $enough = 0;
        while ($times < 1 << 20 && $enough < 3) {
            if (self::time(self::repeated($first, $times)) < $atLeast) {
                $times *= 2;
                $enough = 0;
            } else {
                $enough++;
            }
        }

        $least = self::leastInTurn(array_map(static fn (\Closure $work): \Closure => self::repeated($work, $times), $works), $runs, $span);

        return array_map(static fn (float $seconds): float => $seconds / $times, $least);
    }

    /**
     * What $work returns, the CPU time it took written to $seconds, with
     * the cycle collector held as time() holds it: for the work whose
     * result the test reads.
     *
     * @template T
     *
     * @param \Closure(): T          $work
     * @param (\Closure(): int)|null $clock the nanoseconds read before and after; those of the process by default
     *
     * @param-out float $seconds
     *
     * @return T
     */
    public static function timed(\Closure $work, ?float &$seconds = null, ?\Closure $clock = null): mixed
    {
        $clock ??= self::nanoseconds(...);
        $seconds = 0.0;
        $collects = gc_enabled();
        gc_collect_cycles();
        gc_disable();

        // The clock itself may fail: the collector is given back whatever
        // throws, the work or a reading, and no time is told then.
        try {
            $start = $clock();
            $result = $work();
            $seconds = ($clock() - $start) / 1e9;

            return $result;
        } finally {
            if ($collects) {
                gc_enable();
            }
        }
    }

    /**
     * What $work returns, called with values below it on PHP's stack, more or
     * fewer of them from one round to the next.
     *
     * @param \Closure(): float $work
     */
    private static function atHeight(int $round, \Closure $work): float
    {
        return $work(...array_fill(0, $round * self::VALUES_BETWEEN_ROUNDS % self::VALUES_OF_A_PAGE, null));
    }

    /**
     * $work run $times times in a row.
     *
     * @param \Closure(): void $work
     *
     * @return \Closure(): void
     */
    private static function repeated(\Closure $work, int $times): \Closure
    {
        return static function () use ($work, $times): void {
            for ($run = 0; $run < $times; $run++) {
                $work();
            }
        };
    }
}
