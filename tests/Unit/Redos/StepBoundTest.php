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

use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\ItemAutomaton;
use PHPRegex\Redos\Backtrack\PnfaBuilder;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An upper bound on the steps of one match attempt, as the degree d of n^d:
 * without a state that has two paths back to itself on one word, an attempt
 * follows at most n^c partial paths, c the most loops a path through the
 * automaton crosses. It holds with or without an attack input, so a verdict
 * left unknown for want of a witness still gets a ceiling.
 */
final class StepBoundTest extends TestCase
{
    /**
     * The power of the run the engine pays on the text of the row is under
     * the ceiling, or at it. A pattern whose steps each pump multiplies has
     * none, and one the model does not read has none either, though the
     * engine reads it in linear steps.
     *
     * @param int<0, max>|null $degree the power of the run the attempt costs on the text, null for an exponential
     */
    #[Test]
    #[DataProvider('provideBounds')]
    public function test_each_attempt_costs_at_most_n_to_the_bound(string $pattern, string $lead, string $pump, string $after, ?int $degree, ?int $bound): void
    {
        $cost = self::cost($pattern, $lead, $pump, $after, $degree);

        $ceiling = (new RedosAnalyzer(RegexParser::create()))->analyze($pattern)->upperBoundDegree;
        $this->assertSame($bound, $ceiling);
        if (null !== $ceiling) {
            $this->assertLessThan($ceiling + 0.1, $cost, 'No text costs more than the ceiling.');
        }
    }

    /**
     * @param int<0, max>|null $degree the power of the run the attempt costs on the text, null for an exponential
     */
    #[Test]
    #[DataProvider('provideBounds')]
    public function test_the_json_carries_the_ceiling(string $pattern, string $lead, string $pump, string $after, ?int $degree, ?int $bound): void
    {
        self::cost($pattern, $lead, $pump, $after, $degree);

        $json = (new RedosAnalyzer(RegexParser::create()))->analyze($pattern)->jsonSerialize();

        $this->assertArrayHasKey('upper_bound_degree', $json);
        $this->assertSame($bound, $json['upper_bound_degree']);
    }

    /**
     * The engine reads the text of the row, which fails, in linear steps:
     * the ceiling is a bound, not a cost.
     */
    #[Test]
    #[DataProvider('provideUnwitnessedPatterns')]
    public function test_an_ambiguity_without_witness_still_gets_a_ceiling(string $pattern, string $lead, string $pump, string $after, int $bound): void
    {
        $this->assertSame(0, preg_match($pattern, $lead.str_repeat($pump, 40).$after), 'Oracle: the attempt fails.');
        $cost = self::cost($pattern, $lead, $pump, $after, 1);

        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze($pattern);

        $this->assertSame(RedosComplexity::Unknown, $analysis->complexity);
        $this->assertSame($bound, $analysis->upperBoundDegree);
        $this->assertLessThan($bound + 0.1, $cost, 'No text costs more than the ceiling.');
    }

    #[Test]
    #[DataProvider('provideProvenPatterns')]
    public function test_the_ceiling_is_never_below_a_proven_degree(string $pattern): void
    {
        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        if (RedosComplexity::Exponential === $analysis->complexity) {
            $this->assertNull($analysis->upperBoundDegree);

            return;
        }

        $this->assertNotNull($analysis->upperBoundDegree);
        $this->assertGreaterThanOrEqual($analysis->degree ?? 0, $analysis->upperBoundDegree);
    }

    #[Test]
    public function test_a_bound_past_its_budget_is_no_bound(): void
    {
        $regex = RegexParser::create()->parse('/a*b*$/');
        $pnfa = (new PnfaBuilder($regex, new Budget(250_000, 2_000), 16))->build()[0];
        $automaton = new ItemAutomaton($pnfa, new Budget(250_000, 2_000), [ItemAutomaton::CONTEXT_START]);

        // A bound gets a budget of its own: one step is not enough.
        $boundOf = new \ReflectionMethod(BacktrackProver::class, 'boundOf');

        $this->assertNull($boundOf->invoke(new BacktrackProver(2_000, 1, 16), $automaton, 0));
        $this->assertSame(2, $boundOf->invoke(new BacktrackProver(2_000, 250_000, 16), $automaton, 0));
    }

    #[Test]
    public function test_the_ceiling_survives_a_confirmed_analysis(): void
    {
        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/(a+)+$/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $theoretical = (new RedosAnalyzer(RegexParser::create()))->analyze('/a*a*$/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));

        $this->assertNull($analysis->upperBoundDegree);
        $this->assertSame(2, $theoretical->upperBoundDegree);
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string, degree: int<0, max>|null, bound: int|null}>
     */
    public static function provideBounds(): iterable
    {
        yield 'no loop' => ['pattern' => '/^abc$/', 'lead' => 'ab', 'pump' => 'c', 'after' => '!', 'degree' => 0, 'bound' => 0];
        yield 'one loop' => ['pattern' => '/^a+b$/', 'lead' => '', 'pump' => 'a', 'after' => '!b', 'degree' => 1, 'bound' => 1];
        yield 'three loops in a row' => ['pattern' => '/a*a*a*$/', 'lead' => '', 'pump' => 'a', 'after' => '!', 'degree' => 3, 'bound' => 3];
        yield 'loops that cannot overlap still count' => ['pattern' => '/^(?:a|b)*c+d*$/', 'lead' => '', 'pump' => 'a', 'after' => 'cd!', 'degree' => 1, 'bound' => 3];
        yield 'two paths back to a state' => ['pattern' => '/(a+)+$/', 'lead' => '', 'pump' => 'a', 'after' => '!', 'degree' => null, 'bound' => null];
        yield 'out of the model' => ['pattern' => '/(a+)\1/', 'lead' => '', 'pump' => 'a', 'after' => '!', 'degree' => 1, 'bound' => null];
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string, bound: int}>
     */
    public static function provideUnwitnessedPatterns(): iterable
    {
        yield 'three wildcards around quotes' => ['pattern' => "/(.*)'(.*)'(.*)'/", 'lead' => "''", 'pump' => 'a', 'after' => '', 'bound' => 3];
        yield 'blank lines' => ['pattern' => '/[\r\n]+[\s\t]*[\r\n]+/', 'lead' => "\n", 'pump' => ' ', 'after' => '!', 'bound' => 3];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideProvenPatterns(): iterable
    {
        yield 'linear' => ['pattern' => '/^\d{3}-\d{4}$/'];
        yield 'quadratic' => ['pattern' => '/a*a*$/'];
        yield 'cubic' => ['pattern' => '/\s*\s*\s*$/'];
        yield 'nested' => ['pattern' => '/^(\w+\s?)+$/'];
        yield 'alternation in a loop' => ['pattern' => '/^(a|a)*$/'];
        yield 'email-like' => ['pattern' => '/^[\w.+-]+@[\w-]+\.[\w.]+$/'];
    }

    /**
     * The power of the run the engine pays on the text, once checked to be
     * the one the row says; INF where each pump multiplies the steps.
     *
     * @param int<0, max>|null $degree
     */
    private static function cost(string $pattern, string $lead, string $pump, string $after, ?int $degree): float
    {
        if (null === $degree) {
            self::assertTrue(PcreAttemptSteps::isExponential($pattern, $lead, $pump, $after), 'Oracle: each pump multiplies the steps of '.$pattern.'.');

            return \INF;
        }

        $cost = PcreAttemptSteps::degree($pattern, $lead, $pump, $after);
        self::assertEqualsWithDelta($degree, $cost, 0.3, 'Oracle: '.$pattern.' costs that power of the run.');

        return $cost;
    }
}
