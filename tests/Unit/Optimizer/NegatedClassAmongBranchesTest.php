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

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A branch that is all but one type, "[^\d]", is the other type, "\D", which
 * the branches beside it are written with, in the same call.
 */
final class NegatedClassAmongBranchesTest extends TestCase
{
    #[Test]
    #[DataProvider('provideNegatedClassesAmongBranches')]
    public function test_a_negated_type_is_read_with_the_branches_beside_it(string $pattern, string $expected): void
    {
        $matched = [0 => 0, 1 => 0];
        for ($byte = 0; $byte < 0x100; $byte++) {
            foreach ([\chr($byte), \chr($byte).'b', 'a'.\chr($byte)] as $subject) {
                $found = (int) preg_match($pattern, $subject, $before, \PREG_OFFSET_CAPTURE);
                $matched[$found]++;
                $this->assertSame($found, preg_match($expected, $subject, $after, \PREG_OFFSET_CAPTURE), $expected.' on '.bin2hex($subject));
                $this->assertSame($before, $after, $expected.' on '.bin2hex($subject));
            }
        }
        $this->assertGreaterThan(0, min($matched), 'The subjects tell two patterns apart.');

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
        $this->assertSame($expected, (new Optimizer())->optimize($expected)->optimized, 'Nothing is left for a second call.');
        $this->assertSame($expected, (new Optimizer())->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideNegatedClassesAmongBranches(): iterable
    {
        yield 'a character the type holds' => ['pattern' => '/^(?:[^\d]|a)$/', 'expected' => '/^\D$/'];
        yield 'one it does not hold' => ['pattern' => '/^(?:[^\w]|a)b/', 'expected' => '/^[\Wa]b/'];
        yield 'the type, written twice' => ['pattern' => '/^(?:[^\d]|\D)$/', 'expected' => '/^\D$/'];
        yield 'a class of one character' => ['pattern' => '/^(?:[^\w]|[a])b/', 'expected' => '/^[\Wa]b/'];
        yield 'a negated class of several' => ['pattern' => '/^(?:[^ac]|a)b/', 'expected' => '/^(?:[^ac]|a)b/'];
    }
}
