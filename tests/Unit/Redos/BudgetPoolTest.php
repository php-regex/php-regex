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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A budget drawn from a pool takes its steps from the pool too: the budgets
 * that share one stop together once it runs out, each within its own limit
 * still.
 */
final class BudgetPoolTest extends TestCase
{
    #[Test]
    public function test_the_budgets_of_one_pool_stop_once_it_runs_out(): void
    {
        $pool = new Budget(10, 1);
        $first = new Budget(8, 100, $pool);
        $first->step(6);
        $second = new Budget(8, 100, $pool);
        $second->step(4);

        try {
            $second->step();
            $this->fail('The eleventh step of the pool goes past it.');
        } catch (ModelLimitException $limit) {
            $this->assertTrue($limit->budgetExceeded);
            $this->assertSame('Steps over the analysis budget', $limit->getMessage());
        }

        $this->expectException(ModelLimitException::class);
        $first->state();
    }

    #[Test]
    public function test_a_budget_of_a_pool_stops_at_its_own_limit_first(): void
    {
        $pool = new Budget(100, 1);
        $budget = new Budget(5, 100, $pool);
        $budget->step(5);

        try {
            $budget->step();
            $this->fail('The sixth step goes past the budget\'s own limit.');
        } catch (ModelLimitException $limit) {
            $this->assertTrue($limit->budgetExceeded);
        }

        // The step past the budget's own limit is not drawn from the pool.
        $other = new Budget(100, 100, $pool);
        $other->step(95);
        $this->expectException(ModelLimitException::class);
        $other->step();
    }

    /**
     * A run of the engine that passes what is left is not made and takes
     * nothing: a shorter one still may be.
     */
    #[Test]
    public function test_a_run_past_the_budget_takes_nothing_of_it(): void
    {
        $budget = new Budget(100, 1);

        try {
            $budget->engineRun(1_000_000);
            $this->fail('A million steps of the engine go past a hundred of the analysis.');
        } catch (ModelLimitException $limit) {
            $this->assertTrue($limit->budgetExceeded);
        }

        // 4 for the call and 96 for the 12,288 steps.
        $budget->engineRun(12_288);
        $this->expectException(ModelLimitException::class);
        $budget->step();
    }

    /**
     * A search in half the budget stops there, and leaves the rest.
     */
    #[Test]
    public function test_a_search_in_half_the_budget_leaves_the_rest(): void
    {
        $budget = new Budget(100, 1);
        $budget->step(10);
        $takes = static fn (int $steps): \Closure => static function () use ($budget, $steps): void {
            $budget->step($steps);
        };

        $budget->inPart(2, $takes(20));

        try {
            $budget->inPart(2, $takes(51));
            $this->fail('Half of a hundred steps is fifty.');
        } catch (ModelLimitException $limit) {
            $this->assertTrue($limit->budgetExceeded);
        }

        // 81 are taken, and nineteen are left to all.
        $budget->step(19);
        $this->expectException(ModelLimitException::class);
        $budget->step();
    }
}
