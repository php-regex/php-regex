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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Minimization\MinimizationAlgorithm;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Options\SolverStrategy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The search the solver runs is its own choice: SolverStrategy is internal,
 * so the public constructor of SolverOptions does not name it, and only the
 * internal withStrategy() sets it.
 */
final class SolverOptionsStrategyTest extends TestCase
{
    #[Test]
    public function test_the_constructor_does_not_take_the_internal_strategy(): void
    {
        $parameters = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), (new \ReflectionMethod(SolverOptions::class, '__construct'))->getParameters());

        $this->assertNotContains('strategy', $parameters);
        $this->assertSame(['matchMode', 'maxNfaStates', 'maxDfaStates', 'minimizeDfa', 'minimizationAlgorithm', 'maxTransitionsProcessed', 'determinizationAlgorithm'], $parameters);
    }

    #[Test]
    public function test_no_public_property_holds_the_internal_strategy(): void
    {
        foreach ((new \ReflectionClass(SolverOptions::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $type = $property->getType();
            $this->assertFalse($type instanceof \ReflectionNamedType && SolverStrategy::class === $type->getName(), $property->getName());
        }
    }

    #[Test]
    public function test_the_strategy_is_set_by_an_internal_method(): void
    {
        $method = new \ReflectionMethod(SolverOptions::class, 'withStrategy');

        $this->assertTrue($method->isPublic());
        $this->assertStringContainsString('@internal', (string) $method->getDocComment());
    }

    #[Test]
    public function test_the_solver_searches_lazily_by_default(): void
    {
        $this->assertSame(SolverStrategy::Lazy, (new SolverOptions())->strategy());
    }

    #[Test]
    public function test_with_strategy_returns_a_copy_with_every_other_option(): void
    {
        $options = new SolverOptions(MatchMode::Partial, 7, 8, false, MinimizationAlgorithm::Moore, null, DeterminizationAlgorithm::Subset);

        $eager = $options->withStrategy(SolverStrategy::Eager);

        $this->assertNotSame($options, $eager);
        $this->assertSame(SolverStrategy::Lazy, $options->strategy());
        $this->assertSame(SolverStrategy::Eager, $eager->strategy());
        $this->assertSame(
            [MatchMode::Partial, 7, 8, false, MinimizationAlgorithm::Moore, null, DeterminizationAlgorithm::Subset],
            [$eager->matchMode, $eager->maxNfaStates, $eager->maxDfaStates, $eager->minimizeDfa, $eager->minimizationAlgorithm, $eager->maxTransitionsProcessed, $eager->determinizationAlgorithm],
        );
        $this->assertSame(SolverStrategy::Lazy, $eager->withStrategy(SolverStrategy::Lazy)->strategy());
    }
}
