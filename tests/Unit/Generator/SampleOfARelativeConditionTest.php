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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\SampleGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "(?(-1)...)" and "(?(+1)...)" ask whether a group counted from the
 * condition captured, as "(?(1)...)" does by its number: the branch drawn is
 * the one the engine takes there.
 */
final class SampleOfARelativeConditionTest extends TestCase
{
    /**
     * @param list<string> $samples
     */
    #[Test]
    #[DataProvider('conditions')]
    public function test_the_branch_drawn_is_the_one_the_condition_takes(string $pattern, array $samples): void
    {
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample), 'Oracle: '.$pattern.' matches '.$sample.'.');
        }

        $drawn = [];
        for ($seed = 1; $seed <= 30; $seed++) {
            $drawn[(new SampleGenerator(seed: $seed))->generate($pattern)] = true;
        }
        ksort($drawn);

        $this->assertSame($samples, array_keys($drawn));
    }

    /**
     * @return iterable<string, array{pattern: string, samples: list<string>}>
     */
    public static function conditions(): iterable
    {
        yield 'the group before' => ['pattern' => '/^(a)(?(-1)b|c)$/', 'samples' => ['ab']];
        yield 'the group two before, optional' => ['pattern' => '/^(a)?(b)(?(-2)c|d)$/', 'samples' => ['abc', 'bd']];
        yield 'the group after, not read yet' => ['pattern' => '/^(?(+1)X|Y)(a)$/', 'samples' => ['Ya']];
        yield 'the group after, captured by the turn before' => ['pattern' => '/^(?:(?(+1)X|Y)(a)){2}$/', 'samples' => ['YaXa']];
    }
}
