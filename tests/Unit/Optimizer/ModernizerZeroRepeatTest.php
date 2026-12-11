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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 reads the second alternative of a group repeated no time as the
 * item the pattern opens with, once it has passed over what stands before
 * it: "/(?:x|.*){0}a/" finds nothing in "ba", where "/(?:)(?:x|.*){0}a/"
 * finds "a". The Modernizer leaves a pattern holding such a group as
 * written, whole, and modernizes the others.
 */
final class ModernizerZeroRepeatTest extends TestCase
{
    use PcreGates;

    /**
     * @param string $written what the pattern would be modernized into
     */
    #[Test]
    #[DataProvider('providePatternsWhoseZeroRepeatMovesTheStart')]
    public function test_a_pattern_whose_zero_repeat_moves_the_start_is_left_as_written(string $pattern, string $written): void
    {
        // Oracle, PCRE2 10.39, 10.44 and 10.49, with the JIT and without.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), 'ba'), \sprintf('Oracle, interpreter: %s finds nothing in "ba".', $pattern));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($written), 'ba'), \sprintf('Oracle, interpreter: %s finds something in "ba".', $written));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, 'ba'), \sprintf('Oracle, JIT: %s finds nothing in "ba".', $pattern));
            $this->assertSame(0, JitInAFreshProcess::matched($written, 'ba'), \sprintf('Oracle, JIT: %s finds something in "ba".', $written));
        }

        $this->assertSame($pattern, self::modernized($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, written: string}>
     */
    public static function providePatternsWhoseZeroRepeatMovesTheStart(): iterable
    {
        yield 'an empty group before a dot repeated in a later alternative' => ['pattern' => '/(?:)(?:x|.*){0}a/', 'written' => '/(?:x|.*){0}a/'];
        yield 'an empty group before an anchor in a later alternative' => ['pattern' => '/(?:)(?:x|^){0}a/', 'written' => '/(?:x|^){0}a/'];
        yield 'a group around the alternatives, an anchor in the later' => ['pattern' => '/(?:(?:x|^)){0}a/', 'written' => '/(?:x|^){0}a/'];
        yield 'a group around the alternatives, a dot repeated in the later' => ['pattern' => '/(?:(?:x|.*)){0}a/', 'written' => '/(?:x|.*){0}a/'];
        yield 'an empty group in the later alternative, before its anchor' => ['pattern' => '/(?:x|(?:)^){0}a/', 'written' => '/(?:x|^){0}a/'];
    }

    /**
     * A group repeated no time whose later alternatives move nothing leaves
     * the pattern to be modernized as before: written either way, it
     * matches alike.
     */
    #[Test]
    public function test_a_pattern_whose_zero_repeat_moves_nothing_is_modernized(): void
    {
        foreach (['ba', 'a', 'xa', ''] as $subject) {
            $this->assertSame(preg_match('/(?:)(?:x|.+){0}a/', $subject), preg_match('/(?:x|.+){0}a/', $subject), $subject);
            $this->assertSame(preg_match(PcreInterpreter::pattern('/(?:)(?:x|.+){0}a/'), $subject), preg_match(PcreInterpreter::pattern('/(?:x|.+){0}a/'), $subject), $subject);
        }

        $this->assertSame('/(?:x|.+){0}a/', self::modernized('/(?:)(?:x|.+){0}a/'));
    }

    private static function modernized(string $pattern): string
    {
        return RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer())->accept(PatternPrinter::asWritten());
    }
}
