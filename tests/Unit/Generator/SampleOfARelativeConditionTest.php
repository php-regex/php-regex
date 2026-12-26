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
    #[DataProvider('provideConditions')]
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
    public static function provideConditions(): iterable
    {
        yield 'the group before' => ['pattern' => '/^(a)(?(-1)b|c)$/', 'samples' => ['ab']];
        yield 'the group two before, optional' => ['pattern' => '/^(a)?(b)(?(-2)c|d)$/', 'samples' => ['abc', 'bd']];
        yield 'the group after, not read yet' => ['pattern' => '/^(?(+1)X|Y)(a)$/', 'samples' => ['Ya']];
        yield 'the group after, captured by the turn before' => ['pattern' => '/^(?:(?(+1)X|Y)(a)){2}$/', 'samples' => ['YaXa']];
        yield 'the group before, in a later branch of a branch reset' => ['pattern' => '/^(?|(a)(b)|(c)(?(-1)x|y))$/', 'samples' => ['ab', 'cx']];
        yield 'the group before, in the only branch that matches' => ['pattern' => '/^(?|(?!)(a)(b)|(c)(?(-1)x|y))$/', 'samples' => ['cx']];
        yield 'the group after, of the same branch' => ['pattern' => '/^(?:(?|(?!)(a)(b)|(c)(?(+1)x|y)(d))){2}$/', 'samples' => ['cydcxd']];
        yield 'the last group of the longest branch, past the branch reset' => ['pattern' => '/^(?|(?!)(a)(b)(q)|(c)(?(-1)x|y))(?(-1)m|n)$/', 'samples' => ['cxn']];
    }

    /**
     * A branch reset numbers the groups of each branch from the same one: a
     * count from a later branch passes over the groups of the others.
     */
    #[Test]
    public function test_the_branch_drawn_near_a_length_is_the_one_the_condition_takes(): void
    {
        $pattern = '/^(?|(a)(b)|(c)(?(-1)xxx|yyy))$/';
        $this->assertSame([1, 0], [preg_match($pattern, 'cxxx'), preg_match($pattern, 'cyyy')]);

        $this->assertSame('cxxx', (new SampleGenerator(seed: 1))->generate($pattern, 4));
    }

    /**
     * So do a reference and a call, wherever each is read: drawn, in what a
     * lookahead asks for, or in a pattern written for a part of this one.
     */
    #[Test]
    #[DataProvider('provideReferencesOfALaterBranch')]
    public function test_what_a_later_branch_of_a_branch_reset_names_is_in_that_branch(string $pattern, string $sample): void
    {
        $this->assertSame(1, preg_match($pattern, $sample), 'Oracle: '.$pattern.' matches '.$sample.'.');

        for ($seed = 1; $seed <= 5; $seed++) {
            $this->assertSame($sample, (new SampleGenerator(seed: $seed))->generate($pattern), \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, sample: string}>
     */
    public static function provideReferencesOfALaterBranch(): iterable
    {
        yield 'a reference' => ['pattern' => '/^(?|(?!)(a)(b)|(c)\g{-1})$/', 'sample' => 'cc'];
        yield 'a call' => ['pattern' => '/^(?|(?!)(a)(b)|(c)(?-1))$/', 'sample' => 'ca'];
        yield 'a reference in a lookahead' => ['pattern' => '/^(?|(?!)(a)(b)|(c)(?=(d)\g{-1})(d)d)$/', 'sample' => 'cdd'];
    }
}
