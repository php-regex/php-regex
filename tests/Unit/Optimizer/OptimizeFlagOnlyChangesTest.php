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

use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OptimizeFlagOnlyChangesTest extends TestCase
{
    #[Test]
    #[DataProvider('provideFlagOnlyOptimizations')]
    public function test_flag_only_optimizations_preserve_pattern_body(string $pattern, string $expectedOptimized): void
    {
        foreach (['<HTML a lang="fr" dir="rtl" style="x">', "<html lang='f\nr' dir=' rtl ' style='x'>", '<p lang=a>'] as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), preg_match($expectedOptimized, $subject, $kept, \PREG_OFFSET_CAPTURE));
            $this->assertSame($matches, $kept);
        }

        $optimized = Regex::create()->optimize($pattern, new OptimizerOptions(simplify: false))->optimized;

        $this->assertSame($expectedOptimized, $optimized);
    }

    /**
     * With the simplifications, a pattern that loses a flag loses the
     * backslashes that say nothing with it.
     */
    #[Test]
    #[DataProvider('provideFlagOnlyOptimizations')]
    public function test_a_flag_that_goes_takes_the_idle_backslashes_with_it(string $pattern, string $expectedOptimized): void
    {
        $shorter = str_replace('\\"', '"', $expectedOptimized);
        foreach (['<HTML a lang="fr" dir="rtl" style="x">', "<html lang='f\nr' dir=' rtl ' style='x'>", '<p lang=a>'] as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), preg_match($shorter, $subject, $kept, \PREG_OFFSET_CAPTURE));
            $this->assertSame($matches, $kept);
        }

        $this->assertSame($shorter, Regex::create()->optimize($pattern)->optimized);
    }

    public static function provideFlagOnlyOptimizations(): \Generator
    {
        yield 'lang attribute keeps escaped quotes' => [
            "/<html [^>]*lang=['\\\"](.*?)['\\\"]/ism",
            "/<html [^>]*lang=['\\\"](.*?)['\\\"]/is",
        ];
        yield 'dir attribute keeps escaped quotes' => [
            "/<html [^>]*dir=['\\\"]\\s*rtl\\s*['\\\"]/ism",
            "/<html [^>]*dir=['\\\"]\\s*rtl\\s*['\\\"]/i",
        ];
        yield 'style attribute keeps escaped quotes' => [
            '/style=[\\"](.*?)[\\"]/ism',
            '/style=[\\"](.*?)[\\"]/is',
        ];
        yield 'style attribute single quotes' => [
            "/style=['](.*?)[']/ism",
            "/style=['](.*?)[']/is",
        ];
        yield 'lang attribute shorthand' => [
            "/lang=['\\\"](.*?)['\\\"]/ism",
            "/lang=['\\\"](.*?)['\\\"]/is",
        ];
    }
}
