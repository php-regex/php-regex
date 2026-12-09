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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Redos\Backtrack\WitnessCheck;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the proof asks of the running engine about one attempt of a
 * witness, each answer beside the call of preg_match() it stands for.
 */
final class WitnessCheckTest extends TestCase
{
    #[Test]
    public function test_reaches_says_whether_the_match_of_the_attempt_ends_at_the_byte_or_past_it(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)a+/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the attempt after the "x" matches.');
        $this->assertSame(['aa', 1], $matches[0], 'Oracle: it matches "aa", from byte 1 to byte 3.');
        $this->assertSame(0, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)a+/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 0), 'Oracle: the attempt at the "x" fails.');

        $check = new WitnessCheck('/(?<=x)a+/');
        $this->assertTrue($check->reaches('xaa!', 1, 2, false));
        $this->assertTrue($check->reaches('xaa!', 1, 3, false));
        $this->assertFalse($check->reaches('xaa!', 1, 4, false));
        $this->assertFalse($check->reaches('xaa!', 0, 0, false));
    }

    #[Test]
    public function test_reaches_counts_from_where_a_match_ends_not_from_where_it_is_reported_to_start(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)a\Ka+/A', 'xaaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the attempt after the "x" matches.');
        $this->assertSame(['aa', 2], $matches[0], 'Oracle: it reports "aa" from byte 2, and ends at byte 4.');

        $check = new WitnessCheck('/(?<=x)a\Ka+/');
        $this->assertTrue($check->reaches('xaaa!', 1, 4, false));
        $this->assertFalse($check->reaches('xaaa!', 1, 5, false));
    }

    #[Test]
    public function test_reaches_asks_the_retry_where_the_witness_stands_for_it(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)(?:|a+)/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the attempt after the "x" matches.');
        $this->assertSame(['', 1], $matches[0], 'Oracle: it matches empty.');
        $this->assertSame(1, preg_match('/(*NOTEMPTY_ATSTART)(*NO_JIT)(*NO_START_OPT)(?<=x)(?:|a+)/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the retry after the "x" matches.');
        $this->assertSame(['aa', 1], $matches[0], 'Oracle: it refuses the empty match and takes "aa".');

        $check = new WitnessCheck('/(?<=x)(?:|a+)/');
        $this->assertFalse($check->reaches('xaa!', 1, 3, false));
        $this->assertTrue($check->reaches('xaa!', 1, 3, true));
    }

    /**
     * The pattern moves to no other delimiter and to no bracket pair: the
     * class holds the \x01 byte itself and the closer of each pair. The
     * engine is then not asked, and nothing is said to be reached.
     */
    #[Test]
    public function test_reaches_nothing_where_no_delimiter_is_left_for_the_verbs(): void
    {
        $pattern = "_a|[\x01#~%!@;,)}>[]_";
        $this->assertSame(1, preg_match($pattern, 'a'), 'Oracle: the pattern matches "a".');

        $check = new WitnessCheck($pattern);
        $this->assertNull($check->matches('a', 0, false));
        $this->assertFalse($check->reaches('a', 0, 0, false));
    }
}
