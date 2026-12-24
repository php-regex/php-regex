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

use PHPRegex\Linter\RedosFinding;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProfiler;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An ambiguity found and left without witness hides the lower one that has
 * its own: in /^[!]*[!a]*a*b$/ no one word pumps the three loops, while "!"
 * alone drives the first two, n^2. The lower one is proven, with its text,
 * and the verdict says "or more": the class above it is not disproved.
 */
final class RedosLowerBoundTest extends TestCase
{
    /**
     * PHP 8.4.29 / PCRE2 10.50, counted with "(*NO_AUTO_POSSESS)": twice the
     * pumps take four times the steps on each witness.
     */
    #[Test]
    #[DataProvider('provideAmbiguitiesAboveAWitness')]
    public function test_the_ambiguity_with_a_witness_is_proven_as_a_lower_bound(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $message);
        $this->assertSame(2, $analysis->degree, $message);
        $this->assertTrue($analysis->isLowerBound, $message);
        $this->assertSame('Polynomial backtracking, degree 2 or more (proven)', $analysis->headline());
        $this->assertTrue($analysis->jsonSerialize()['lower_bound']);
        $this->assertFalse($analysis->isProvenSafe(), $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $counted = PcreAttemptSteps::counted($pattern);
        $repetitions = max(4, intdiv(80, \strlen($witness->pump)));
        $short = PcreAttemptSteps::steps($counted, $witness->build($repetitions));
        $long = PcreAttemptSteps::steps($counted, $witness->build(2 * $repetitions));
        $this->assertGreaterThan(3.2, $long / $short, \sprintf('%s on %s: %d -> %d steps.', $message, $witness->render(), $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideAmbiguitiesAboveAWitness(): iterable
    {
        yield 'a chain whose links read two words' => ['pattern' => '/^[!]*[!a]*a*b$/'];
        yield 'a chain over two literals' => ['pattern' => '~1.*hidden.*2.*hidden~'];
        yield 'a lazy chain over two tags' => ['pattern' => '/<html.*?>.*?<body.*?>/is'];
        yield 'a chain over an attribute' => ['pattern' => '/a\s*.*class\s*=\s*\".*btn.*\"/'];
        yield 'two loops an atomic group stands between, or two letters' => ['pattern' => '/^(?:(?>a|b|ab)+)+x+(?:(?>x|xy)|xx)x+c/'];
        yield 'a loop around a repeat read as unbounded' => ['pattern' => '/^[ab]*(?:(?:a){0,40}b)+?$/'];
        yield 'two loops an atomic group stands between, or a letter and one of two' => ['pattern' => '/^(?:(?>a|b|ab)+)+,x*(?:(?>x|xy)|x[xy])x*c/'];
    }

    /**
     * Two pairs of loops that read two words one after the other multiply
     * their costs: a pump drives one of them, the subject drives both.
     */
    #[Test]
    #[DataProvider('provideAmbiguitiesApart')]
    public function test_a_second_ambiguity_after_the_first_multiplies_its_cost(string $pattern, string $first, string $between, string $second, string $end): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, str_repeat($first, 30).$between.str_repeat($second, 30).$end);
        $long = PcreAttemptSteps::steps($counted, str_repeat($first, 60).$between.str_repeat($second, 60).$end);
        $this->assertGreaterThan(6.0, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $this->assertSame('Polynomial backtracking, degree 2 or more (proven)', (new RedosAnalyzer())->analyze($pattern)->headline(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, first: string, between: string, second: string, end: string}>
     */
    public static function provideAmbiguitiesApart(): iterable
    {
        yield 'two pairs around a letter' => ['pattern' => '/^a*a*bc*c*$/', 'first' => 'a', 'between' => 'b', 'second' => 'c', 'end' => '!'];
        yield 'two pairs around a loop of their own' => ['pattern' => '/^a*a*b(?:cd*e)*fg*g*$/', 'first' => 'a', 'between' => 'bf', 'second' => 'g', 'end' => '!'];
    }

    /**
     * The class above is not disproved, so the alert is never quieter than
     * the one the structure of the pattern alone gives.
     */
    #[Test]
    #[DataProvider('provideAmbiguitiesAboveAWitness')]
    public function test_the_severity_is_the_higher_of_the_proven_one_and_the_heuristics(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $heuristic = self::heuristicSeverity($pattern);

        $this->assertSame(max($heuristic->rank(), RedosSeverity::Medium->rank()), $analysis->severity->rank(), $pattern);
        // The part at fault is the loop the witness pumps.
        $this->assertCount(1, $analysis->hotspots);
        $this->assertSame($analysis->hotspots[0]->pattern, $analysis->vulnerablePart);
        $this->assertSame($analysis->severity, $analysis->hotspots[0]->severity);
        $this->assertSame([], $analysis->findings);
    }

    #[Test]
    public function test_the_ambiguity_left_open_is_said(): void
    {
        $analysis = (new RedosAnalyzer())->analyze('/^[!]*[!a]*a*b$/');

        $this->assertContains('ambiguity without witness at offset 1', $analysis->abstractions);
        $this->assertSame('Severity: medium, polynomial degree 2 or more (proven).', RedosFinding::details($analysis, null)[0]);
    }

    /**
     * The model reads each way through an atomic group, where the engine
     * takes the first, and takes no lookaround for sure: a loop reached
     * through one may never run, and counts for nothing in what is proven.
     */
    #[Test]
    #[DataProvider('provideLoopsTheEngineMayNeverRun')]
    public function test_a_loop_the_engine_may_never_run_is_not_counted(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame('Polynomial backtracking, degree 2 or more (proven)', $analysis->headline(), $pattern);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(3.2, $long / $short, \sprintf('Oracle: %s on %s: %d -> %d steps.', $pattern, $witness->render(), $short, $long));
        $this->assertLessThan(4.8, $long / $short, \sprintf('Oracle: %s on %s: %d -> %d steps.', $pattern, $witness->render(), $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLoopsTheEngineMayNeverRun(): iterable
    {
        yield 'a lookahead that refuses the run' => ['pattern' => '/^ba*?a*(?!a)a*c/'];
        yield 'a lookbehind for another letter' => ['pattern' => '/^ba*?a*(?<=b)a*c/'];
        yield 'a lookahead for another letter, in the loop' => ['pattern' => '/^ba*?a*(?:(?=b)a)*c/'];
        yield 'an atomic group that reads nothing' => ['pattern' => '/^ba*?a*(?>(?:a|b)*?)c/'];
    }

    /**
     * A verdict whose degree is the whole of the cost is no lower bound:
     * nor is a linear one, nor one the heuristics decide.
     */
    #[Test]
    #[DataProvider('provideSettledPatterns')]
    public function test_a_settled_verdict_is_no_lower_bound(string $pattern, string $headline): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame($headline, $analysis->headline());
        $this->assertFalse($analysis->isLowerBound, $pattern);
        $this->assertFalse($analysis->jsonSerialize()['lower_bound'], $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, headline: string}>
     */
    public static function provideSettledPatterns(): iterable
    {
        yield 'a quadratic pair' => ['pattern' => '/^[!a]*.*b$/', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'a cubic chain' => ['pattern' => '/^a*a*a*b$/', 'headline' => 'Polynomial backtracking, degree 3 (proven)'];
        yield 'an exponential loop' => ['pattern' => '/^(?:a|a)+$/', 'headline' => 'Exponential backtracking (proven)'];
        yield 'one loop' => ['pattern' => '/^a+b$/', 'headline' => 'safe (proven)'];
    }

    private static function heuristicSeverity(string $pattern): RedosSeverity
    {
        $ast = RegexParser::create()->parse($pattern);
        $profiler = new RedosProfiler(CharSetAnalyzer::forRegex($ast, true));
        $ast->accept($profiler);

        return $profiler->getResult()['severity'];
    }
}
