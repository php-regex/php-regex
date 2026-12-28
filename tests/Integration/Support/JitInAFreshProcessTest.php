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

namespace PHPRegex\Tests\Integration\Support;

use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The PHP the tests ask the JIT in answers for every pattern, those PCRE2
 * refuses included.
 */
final class JitInAFreshProcessTest extends TestCase
{
    use PcreGates;

    /**
     * PHP warns of a pattern it cannot compile, on its standard output where
     * no php.ini says otherwise: the answer stands there too, and is read
     * without the warning.
     */
    #[Test]
    public function test_a_pattern_that_does_not_compile_is_answered(): void
    {
        $refused = '/(/';
        $this->assertFalse(EngineProbe::compiles($refused));
        $this->requiresJit('/a/');

        $this->assertFalse(JitInAFreshProcess::matched($refused, 'a'));
        $this->assertFalse(JitInAFreshProcess::matches($refused, 'a'));
        $this->assertFalse(JitInAFreshProcess::returned($refused, 'a'));
        $this->assertTrue(JitInAFreshProcess::answers($refused, 'a'));
        $this->assertStringContainsString('missing closing parenthesis', (string) JitInAFreshProcess::warning($refused, 'a'));
    }

    #[Test]
    public function test_a_pattern_that_compiles_is_answered(): void
    {
        $pattern = '/a(b)?/';
        $this->assertSame([1, 0], [preg_match($pattern, 'xa'), preg_match($pattern, 'x')]);
        $this->requiresJit($pattern);

        $this->assertSame([1, 0], [JitInAFreshProcess::matched($pattern, 'xa'), JitInAFreshProcess::matched($pattern, 'x')]);
        $this->assertSame([['a', 1], [null, -1]], JitInAFreshProcess::matches($pattern, 'xa'));
        $this->assertSame([1, 0], [JitInAFreshProcess::returned($pattern, 'xa'), JitInAFreshProcess::returned($pattern, 'x')]);
        $this->assertTrue(JitInAFreshProcess::answers($pattern, 'xa'));
        $this->assertNull(JitInAFreshProcess::warning($pattern, 'xa'));
    }
}
