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

use PHPRegex\Automata\Match\MatchRun;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\ConditionPatterns;
use PHPRegex\Tests\Support\MatchRunOracle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the optimizer ships with its default options, for the engine that
 * runs the test: a pattern of lookarounds, anchors, word boundaries, atomic
 * groups and possessive quantifiers matches as before, with the JIT and
 * without, on every subject of up to four letters.
 */
final class DrawnPatternsTest extends TestCase
{
    #[Test]
    #[DataProvider('provideSeeds')]
    public function test_a_drawn_pattern_matches_as_before(int $seed): void
    {
        $optimizer = new Optimizer(RegexParser::create(['cache' => null]));
        $rewritten = 0;
        foreach ((new ConditionPatterns($seed))->pairs(300) as ['left' => $pattern, 'letters' => $letters]) {
            if (false === @preg_match($pattern, '')) {
                continue;
            }

            $optimized = $optimizer->optimize($pattern)->optimized;
            if ($optimized === $pattern) {
                continue;
            }

            $rewritten++;
            foreach (MatchRun::cases() as $run) {
                $this->assertNull(MatchRunOracle::apart($run, $pattern, $optimized, $letters, 4), \sprintf('%s became %s, which the engine runs otherwise in the %s run.', $pattern, $optimized, $run->name));
            }
        }

        $this->assertGreaterThan(120, $rewritten);
    }

    /**
     * @return iterable<string, array{seed: int}>
     */
    public static function provideSeeds(): iterable
    {
        yield 'one seed' => ['seed' => 11];
        yield 'another seed' => ['seed' => 22];
    }
}
