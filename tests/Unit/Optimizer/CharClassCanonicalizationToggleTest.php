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

final class CharClassCanonicalizationToggleTest extends TestCase
{
    #[Test]
    #[DataProvider('provideCanonicalizationCases')]
    public function test_canonicalization_toggle(string $pattern, string $expectedCanonical, string $expectedPreserved): void
    {
        $regex = Regex::create();

        $canonical = $regex->optimize($pattern, new OptimizerOptions(canonicalizeCharClasses: true, digits: false))->optimized;
        $this->assertSame($expectedCanonical, $canonical);

        $preserved = $regex->optimize($pattern, new OptimizerOptions(canonicalizeCharClasses: false, digits: false))->optimized;
        $this->assertSame($expectedPreserved, $preserved);
    }

    public static function provideCanonicalizationCases(): \Generator
    {
        yield 'keeps a dot and a range that would only move' => [
            '/[0-9.]/',
            '/[0-9.]/',
            '/[0-9.]/',
        ];
        yield 'deduplicates literals' => [
            '/[aay]/',
            '/[ay]/',
            '/[aay]/',
        ];
        yield 'keeps a range and a letter that would only move' => [
            '/[a0-9]/',
            '/[a0-9]/',
            '/[a0-9]/',
        ];
        yield 'sorts letters it merges into a range' => [
            '/[cba0-9]/',
            '/[0-9a-c]/',
            '/[cba0-9]/',
        ];
    }
}
