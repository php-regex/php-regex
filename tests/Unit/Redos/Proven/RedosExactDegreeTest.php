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
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The degree a text costs is the degree of the attempt where the bound
 * proven on its steps is of that degree too: no worse class is possible, and
 * "or more" would leave open what the bound rules out.
 */
final class RedosExactDegreeTest extends TestCase
{
    #[Test]
    #[DataProvider('provideDegreesTheBoundReaches')]
    public function test_a_degree_the_bound_reaches_is_exact(string $pattern, string $pump, string $suffix): void
    {
        $degree = PcreAttemptSteps::degree($pattern, '', $pump, $suffix);
        $this->assertEqualsWithDelta(2.0, $degree, 0.3, 'Oracle: twice the text takes four times as many steps.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2, 2], [$analysis->proof, $analysis->complexity, $analysis->degree, $analysis->upperBoundDegree], $analysis->headline());
        $this->assertFalse($analysis->isLowerBound, $analysis->headline());
        $this->assertSame(RedosSeverity::Medium, $analysis->severity);
        $this->assertSame('Polynomial backtracking, degree 2 (proven)', $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string}>
     */
    public static function provideDegreesTheBoundReaches(): iterable
    {
        yield 'a run a lookahead refuses at each step' => ['pattern' => '/^(?:(?!a+b)a)+$/', 'pump' => 'a', 'suffix' => '!'];
        yield 'a word a lookahead refuses at each step' => ['pattern' => '/^(?:(?!.*foo).)*$/', 'pump' => 'a', 'suffix' => "\n!"];
    }

    /**
     * Below the bound, a worse class is neither proven nor ruled out.
     */
    #[Test]
    public function test_a_degree_below_the_bound_is_a_lower_one(): void
    {
        $pattern = '/^a*a*bc*c*$/';
        $counted = PcreAttemptSteps::counted($pattern);
        [$few, $many] = array_map(static fn (int $times): int => PcreAttemptSteps::steps($counted, str_repeat('a', $times).'b'.str_repeat('c', $times).'!'), [20, 40]);
        $this->assertGreaterThan(6 * $few, $many, 'Oracle: twice the text takes about eight times the steps, the cube.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertTrue($analysis->isLowerBound, $analysis->headline());
        $this->assertGreaterThan($analysis->degree, $analysis->upperBoundDegree ?? \PHP_INT_MAX);
    }
}
