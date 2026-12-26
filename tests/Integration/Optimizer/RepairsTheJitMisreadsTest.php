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

namespace PHPRegex\Tests\Integration\Optimizer;

use PHPRegex\Optimizer\RedosRepairer;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The search for a repair asks what the JIT of the target reads of a rewrite
 * before it proves the rewrite safe.
 */
final class RepairsTheJitMisreadsTest extends TestCase
{
    use PcreGates;

    /**
     * A rewrite the JIT of the target may lose a match of is dropped before
     * it is proven. With the first of them refused, which would have ended
     * the search, every possessive after it was proven in vain, one analysis
     * for each repeat of the pattern.
     */
    #[Test]
    public function test_a_rewrite_the_jit_of_the_target_may_misread_is_dropped_before_it_is_proven(): void
    {
        $repeats = 64;
        $pattern = '/(?:19|1)(?:\d+)+99'.str_repeat('x+y', $repeats).'/';
        $rewrite = '/(?:19|1)\d+99'.str_repeat('x+y', $repeats).'/';
        $subject = '1999'.str_repeat('xy', $repeats);

        // Oracle: the interpreter gives a digit back to "99" either way; the
        // JIT of 10.35 to 10.42 does only in the pattern as written.
        foreach ([$pattern, $rewrite] as $read) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($read), $subject), $read);
        }
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subject), 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43') ? 1 : 0, JitInAFreshProcess::matched($rewrite, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        // Where the JIT reads it right, that rewrite is the repair.
        $later = RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.44']);
        $this->assertSame($rewrite, (new RedosRepairer($later))->firstRepair($pattern)?->pattern);

        $parser = RegexParser::create(['cache' => null, 'php_version' => '8.3', 'pcre_version' => '10.42']);
        $repairer = new RedosRepairer($parser);
        $analyzer = new RedosAnalyzer($parser);
        $seconds = CpuClock::leastInTurn([
            'search' => static function () use ($repairer, $pattern): void {
                self::assertNull($repairer->firstRepair($pattern));
            },
            'proof' => static function () use ($analyzer, $pattern): void {
                self::assertFalse($analyzer->provesSafe($pattern));
            },
        ]);

        // The question on the JIT is asked first, at some fiftieth of what a
        // proof takes: the search is two or three proofs, not one a repeat.
        $this->assertGreaterThan(3e-4, $seconds['proof']);
        $this->assertLessThan(0.6 * $repeats * $seconds['proof'], $seconds['search'], \sprintf('%.1f ms for the search, %.1f ms for one proof.', 1e3 * $seconds['search'], 1e3 * $seconds['proof']));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }
}
