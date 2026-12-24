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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "(?(1)a|b)" reads "a" where the group took part in the match and "b" where
 * it did not: past a group that reads a few texts only, one branch is read
 * after each of them, and the other after none.
 */
final class RedosConditionOnAGroupTest extends TestCase
{
    #[Test]
    #[DataProvider('provideSlowPatterns')]
    public function test_the_branch_of_a_condition_is_read_where_the_group_is_set(string $pattern, string $headline): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame($headline, $analysis->headline(), $pattern);
        $this->assertSame([], $analysis->abstractions, $pattern);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        [$first, $second] = str_starts_with($headline, 'Exponential') ? [8, 10] : [40, 80];
        $short = PcreAttemptSteps::steps($counted, $witness->build($first));
        $long = PcreAttemptSteps::steps($counted, $witness->build($second));
        $this->assertGreaterThan(3.4, $long / $short, \sprintf('Oracle: %s on %s: %d -> %d steps.', $pattern, $witness->render(), $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string, headline: string}>
     */
    public static function provideSlowPatterns(): iterable
    {
        yield 'a parenthesis closed where it was opened' => ['pattern' => '/^(\()?(.*?)(?(1)\))(?:::.+)?$/', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'the branch of the group set' => ['pattern' => '/^(x)?(?(1)a*a*|b)c$/', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'the branch of the group left out' => ['pattern' => '/^(x)?(?(1)b|a*a*)c$/', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'a named group' => ['pattern' => '/^(?<quote>["\'])?(?(quote)(?:a|a)+|b)$/', 'headline' => 'Exponential backtracking (proven)'];
        yield 'a branch that meets the loop where the group is set' => ['pattern' => '/^(x)?(?:(?(1)a|b)|a)+$/', 'headline' => 'Exponential backtracking (proven)'];
        yield 'no second branch, the group left out' => ['pattern' => '/^(x)?a*(?(1)b)a*$/', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'an option of the first branch, in force in the second' => ['pattern' => '/^(x)?(?:(?(1)(?i)c|b)|B)+$/', 'headline' => 'Exponential backtracking (proven)'];
    }

    #[Test]
    #[DataProvider('provideFastPatterns')]
    public function test_a_branch_the_group_rules_out_costs_nothing(string $pattern, string $prefix, string $run): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 100).'!');
        $long = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 200).'!');
        $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $this->assertSame('safe (proven)', (new RedosAnalyzer())->analyze($pattern)->headline(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, run: string}>
     */
    public static function provideFastPatterns(): iterable
    {
        yield 'one branch at a time' => ['pattern' => '/^(x)?(?:(?(1)a|b)|(?(1)b|a))+$/', 'prefix' => 'x', 'run' => 'a'];
        yield 'one branch at a time, the group left out' => ['pattern' => '/^(x)?(?:(?(1)a|b)|(?(1)b|a))+$/', 'prefix' => '', 'run' => 'a'];
        yield 'a group that read nothing is set' => ['pattern' => '/^(x?)(?:(?(1)a|b)|b)+$/', 'prefix' => '', 'run' => 'b'];
    }

    #[Test]
    #[DataProvider('provideConditionsLeftUnread')]
    public function test_any_other_condition_is_left_to_the_heuristics(string $pattern): void
    {
        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze($pattern)->proof, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideConditionsLeftUnread(): iterable
    {
        yield 'a group of many texts' => ['pattern' => '/^(\w+)?(?(1)a*a*|b)$/'];
        yield 'a group another round may have set' => ['pattern' => '/^(?:(a)|b(?(1)c*c*|d))+$/'];
        yield 'a group after it' => ['pattern' => '/^(?:(?(1)c*c*|d)(a))+$/'];
        yield 'a lookahead' => ['pattern' => '/^(?(?=a)a*a*|b)$/'];
        yield 'a recursion' => ['pattern' => '/^(x)?(?(R)a*a*|b)$/'];
    }
}
