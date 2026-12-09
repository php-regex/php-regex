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
        ], 3);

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

        $seconds = CpuClock::leastInTurn(['short' => $read('short'), 'long' => $read('long')], 2);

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
        }], 3);

        $this->assertSame(4, $runs);
        $this->assertLessThan(0.01, $seconds['read']);
    }
}
