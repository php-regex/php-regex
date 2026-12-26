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

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Optimizer\RewriteCheck;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rewrite the check refuses is made again without some of its steps, and
 * may come out the same: its proof is not tried twice.
 */
final class RefusedRewriteTest extends TestCase
{
    #[Test]
    public function test_a_rewrite_just_refused_is_refused_again_at_once(): void
    {
        [$original, $rewrite, $subject] = ['/'.str_repeat('a', 8_000).'/', '/a{8000}/', str_repeat('a', 8_000)];
        $this->assertSame([1, 1], [preg_match($original, $subject), preg_match($rewrite, $subject)]);

        $check = new RewriteCheck(new LanguageSolver(RegexParser::create(['cache' => null])));
        $first = CpuClock::time(fn () => $this->assertFalse($check->verify($original, $rewrite)));
        $again = CpuClock::time(fn () => $this->assertFalse($check->verify($original, $rewrite)));

        $this->assertLessThan($first / 10, $again, \sprintf('%.4f s, then %.4f s.', $first, $again));
    }

    #[Test]
    public function test_another_rewrite_is_judged_on_its_own(): void
    {
        foreach (['/a|ab/' => 'a', '/ab|a/' => 'ab', '/ab?/' => 'ab', '/(?:a|ab)/' => 'a'] as $pattern => $found) {
            $this->assertSame([1, $found], [preg_match($pattern, 'ab', $matches), $matches[0] ?? null], $pattern);
        }

        $check = new RewriteCheck(new LanguageSolver(RegexParser::create(['cache' => null])));
        $this->assertFalse($check->verify('/a|ab/', '/ab|a/'));
        $this->assertTrue($check->verify('/a|ab/', '/(?:a|ab)/'), 'another rewrite of the pattern');
        $this->assertFalse($check->verify('/a|ab/', '/ab|a/'));
        $this->assertTrue($check->verify('/ab?/', '/ab|a/'), 'the same rewrite of another pattern');
        $this->assertFalse($check->verify('/ab|a/', '/a|ab/'));
    }
}
