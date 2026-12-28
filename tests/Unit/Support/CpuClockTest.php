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

namespace PHPRegex\Tests\Unit\Support;

use PHPRegex\Tests\Support\CpuClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two reads compared by their times are timed in turn, after a first round
 * left out: a machine slower for a while, as it warms or as a shared runner
 * serves others, charges both alike. Timed one after the other, the slow
 * start went to the first alone: on Windows, where the wall clock is read,
 * a quadratic search took 7.8 then 9.3 times as long on four times the
 * subject, where it takes sixteen.
 */
final class CpuClockTest extends TestCase
{
    #[Test]
    public function test_the_reads_are_timed_in_turn_after_a_round_left_out(): void
    {
        $calls = [];
        $seconds = CpuClock::leastInTurn([
            'short' => static function () use (&$calls): void {
                $calls[] = 'short';
            },
            'long' => static function () use (&$calls): void {
                $calls[] = 'long';
            },
        ], 3, 0.0);

        $this->assertSame(['short', 'long', 'short', 'long', 'short', 'long', 'short', 'long'], $calls);
        $this->assertSame(['short', 'long'], array_keys($seconds));
    }

    #[Test]
    public function test_a_slow_first_round_charges_no_read(): void
    {
        $runs = ['short' => 0, 'long' => 0];
        $read = static function (string $name) use (&$runs): \Closure {
            return static function () use ($name, &$runs): void {
                // The first round alone burns 20 ms.
                if (1 === ++$runs[$name]) {
                    $end = CpuClock::nanoseconds() + 20_000_000;
                    while (CpuClock::nanoseconds() < $end) {
                        // Busy, so that the CPU time counts it.
                    }
                }
            };
        };

        $seconds = CpuClock::leastInTurn(['short' => $read('short'), 'long' => $read('long')], 2, 0.0);

        $this->assertSame(['short' => 3, 'long' => 3], $runs);
        $this->assertLessThan(0.01, $seconds['short']);
        $this->assertLessThan(0.01, $seconds['long']);
    }

    #[Test]
    public function test_each_read_gets_its_least_time(): void
    {
        $runs = 0;
        $seconds = CpuClock::leastInTurn(['read' => static function () use (&$runs): void {
            // The last of three counted rounds alone is quick.
            if (++$runs < 4) {
                $end = CpuClock::nanoseconds() + 20_000_000;
                while (CpuClock::nanoseconds() < $end) {
                    // Busy, so that the CPU time counts it.
                }
            }
        }], 3, 0.0);

        $this->assertSame(4, $runs);
        $this->assertLessThan(0.01, $seconds['read']);
    }

    /**
     * PHP keeps the frames of its calls on a stack of pages of 256 KB. A
     * read that calls itself deep, over the edge of a page again and again,
     * asks for that page and gives it back each time, which costs much in a
     * process that holds much memory: a linear read of nested groups then
     * took up to three times as long, or its short twin up to eighteen. Each
     * round starts at another height of the stack, where the same calls
     * cross no edge.
     */
    #[Test]
    public function test_each_round_starts_at_another_height_of_the_stack(): void
    {
        $heights = ['short' => [], 'long' => []];
        $read = static function (string $name) use (&$heights): \Closure {
            return static function () use ($name, &$heights): void {
                $heights[$name][] = max(0, ...array_map(static fn (array $call): int => \count($call['args'] ?? []), debug_backtrace()));
            };
        };

        CpuClock::leastInTurn(['short' => $read('short'), 'long' => $read('long')], 4, 0.0);

        $this->assertCount(5, $heights['short']);
        $this->assertSame($heights['short'], $heights['long'], 'The reads of a round start at one height.');
        $this->assertCount(5, array_unique($heights['short']), implode(', ', $heights['short']));

        // The rounds added to span the time asked do too.
        $heights = ['short' => [], 'long' => []];
        $now = 0;
        CpuClock::leastInTurn(['short' => $read('short'), 'long' => $read('long')], 1, 3e-8, static function () use (&$now): int {
            return $now++;
        });
        $this->assertGreaterThan(3, \count($heights['short']));
        $this->assertGreaterThan(3, \count(array_unique($heights['short'])), implode(', ', $heights['short']));
    }

    /**
     * Three rounds of a short read last a few hundredths of a second, less
     * than a machine may stay slow: the rounds go on until they span the
     * time asked, and a read slow for the first ten gets the time of the
     * next. What the collector takes between two reads is not part of that
     * time: in the process of the whole suite, under coverage, it took all
     * of it in four rounds. The clock is the test's: the reads and the
     * collector move it, whatever the machine does meanwhile.
     */
    #[Test]
    public function test_the_rounds_go_on_until_they_span_the_time_asked(): void
    {
        $now = 0;
        $runs = ['slowed' => 0, 'steady' => 0];
        $spent = 0;
        // Each read lasts its time, and leaves a cycle the collector takes fifty milliseconds to free.
        $read = static function (string $name, int $nanoseconds) use (&$now, &$runs, &$spent): void {
            $runs[$name]++;
            $now += $nanoseconds;
            $spent += $nanoseconds;
            $cycle = new class(static function () use (&$now): void {
                $now += 50_000_000;
            }) {

                public ?object $itself = null;

                public function __construct(private readonly \Closure $freed) {}

                public function __destruct()
                {
                    ($this->freed)();
                }
            };
            $cycle->itself = $cycle;
        };

        $collects = gc_enabled();
        $seconds = CpuClock::leastInTurn([
            'slowed' => static function () use ($read, &$runs): void {
                $read('slowed', $runs['slowed'] < 10 ? 5_000_000 : 100_000);
            },
            'steady' => static fn () => $read('steady', 100_000),
        ], 3, 0.2, static function () use (&$now): int {
            return $now;
        });

        $this->assertGreaterThan(10, $runs['slowed']);
        $this->assertSame($runs['slowed'], $runs['steady']);
        $this->assertGreaterThanOrEqual(199_000_000, $spent);
        $this->assertLessThan(206_000_000, $spent);
        $this->assertEqualsWithDelta(['slowed' => 0.0001, 'steady' => 0.0001], $seconds, 1e-9);
        $this->assertSame($collects, gc_enabled());
    }

    /**
     * A piece of a millisecond is run four times in a row to last the four
     * milliseconds asked: once, twice, then four times to find it, and
     * twice more to be sure of it, then four times in each of the four
     * rounds, as its twin is.
     */
    #[Test]
    public function test_the_shortest_read_is_run_as_often_as_lasts_the_time_asked(): void
    {
        $runs = ['short' => 0, 'long' => 0];
        $read = static function (string $name, int $nanoseconds) use (&$runs): \Closure {
            return static function () use ($name, $nanoseconds, &$runs): void {
                $runs[$name]++;
                $end = CpuClock::nanoseconds() + $nanoseconds;
                while (CpuClock::nanoseconds() < $end) {
                    // Busy, so that the CPU time counts it.
                }
            };
        };

        $seconds = CpuClock::leastPerRunInTurn(['short' => $read('short', 1_000_000), 'long' => $read('long', 3_000_000)], 0.004, span: 0.0);

        // The count found is a power of two, four at most: four runs of a
        // millisecond or more last the four asked. A pause the clock counts,
        // as the wall clock of Windows does, may end the search sooner, so
        // the count is read back from the runs: those of the search, 1, 2,
        // and so on up to it, it twice more, then it in each of the four
        // rounds. A count one pause made look long enough is read again, two
        // times at most, before it doubles.
        $times = intdiv($runs['long'], 4);
        $this->assertContains($times, [1, 2, 4], json_encode($runs, \JSON_THROW_ON_ERROR));
        $this->assertSame(4 * $times, $runs['long']);
        $this->assertGreaterThanOrEqual(4 * $times - 1, $runs['short'] - $runs['long']);
        $this->assertLessThanOrEqual(3 * (2 * $times - 1), $runs['short'] - $runs['long']);
        $this->assertSame(['short', 'long'], array_keys($seconds));
        $this->assertGreaterThanOrEqual(0.001, $seconds['short']);
        $this->assertLessThan(0.002, $seconds['short']);
        $this->assertGreaterThanOrEqual(0.003, $seconds['long']);
        $this->assertLessThan(0.004, $seconds['long']);
    }

    /**
     * The first run of a piece may be slow for a reason of its own, code and
     * memory read for the first time: a count decided on it alone would time
     * a piece of a millisecond one run at a time where four are asked.
     */
    #[Test]
    public function test_a_slow_first_run_does_not_decide_how_often_a_read_is_run(): void
    {
        $runs = ['short' => 0, 'long' => 0];
        $busy = static function (int $nanoseconds): void {
            $end = CpuClock::nanoseconds() + $nanoseconds;
            while (CpuClock::nanoseconds() < $end) {
                // Busy, so that the CPU time counts it.
            }
        };

        CpuClock::leastPerRunInTurn([
            'short' => static function () use (&$runs, $busy): void {
                $busy(0 === $runs['short']++ ? 20_000_000 : 1_000_000);
            },
            'long' => static function () use (&$runs): void {
                $runs['long']++;
            },
        ], 0.004, span: 0.0);

        $this->assertGreaterThan(1, intdiv($runs['long'], 4), json_encode($runs, \JSON_THROW_ON_ERROR));
    }

    /**
     * A read that takes no time the clock tells is run a million times in
     * a row at most, not for ever: once, twice and so on up to half a
     * million times to find that, then a million in each round.
     */
    #[Test]
    public function test_a_read_the_clock_does_not_see_is_run_a_million_times_at_most(): void
    {
        $runs = 0;
        $seconds = CpuClock::leastPerRunInTurn(['read' => static function () use (&$runs): void {
            $runs++;
        }], 3600.0, 1, 0.0);

        $this->assertSame((1 << 20) - 1 + 2 * (1 << 20), $runs);
        $this->assertLessThan(1e-5, $seconds['read']);
    }

    #[Test]
    public function test_no_read_is_timed_as_nothing(): void
    {
        $this->assertSame([], CpuClock::leastPerRunInTurn([]));
    }
}
