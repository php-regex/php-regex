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

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\FirstTriedStep;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A recursion, a reference to a group of many texts, a verb: the model does
 * not read them. A subject on which no path of the attempt gets past the
 * first character of one costs the engine what it costs the model: an
 * ambiguity found on such a subject is proven, and what lies past the
 * construct may only cost more. A call is read as what it runs, one level
 * deep: "(" . "!" x n . "()" needs it, for the ")" PCRE2 looks for first.
 */
final class RedosWitnessBeforeACallTest extends TestCase
{
    #[Test]
    #[DataProvider('provideExponentialPatterns')]
    public function test_an_exponential_loop_no_unread_construct_stops_is_proven(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $message);
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);

        $counted = PcreAttemptSteps::counted($pattern);
        $message .= ' on '.$witness->render();
        $this->assertNotFalse(PcreAttemptSteps::searchUnderLimit($counted, $witness->build(4), 10_000), 'Oracle: a short subject is read. '.$message);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $witness->build(24), 1_000_000), 'Oracle: a few pumps more are not. '.$message);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideExponentialPatterns(): iterable
    {
        yield 'a recursion in the loop' => ['pattern' => '/\((([^()]*|(?R))*)\)/'];
        yield 'a recursion between braces' => ['pattern' => '/(@[^{]+{(?:[^{}]*|(?R))*})/'];
        yield 'a call of the group around it' => ['pattern' => '/^(\[(?:[^\[\]]+|(?1))*\])$/'];
        yield 'a call after the loop' => ['pattern' => '/^(\d+),(?:a|a)+(?1)$/'];
        yield 'a call of a defined group' => ['pattern' => '/(?(DEFINE)(?<sign>[+-]))^(?:a|a)+(?&sign)$/'];
        yield 'a call of a group named R' => ['pattern' => '/^b(?&R)$(?(DEFINE)(?<R>(?:a|a)*c))/'];
        yield 'a reference after the loop' => ['pattern' => '/^<([a-z]+)([^<]+)*<\/\1>$/i'];
        yield 'a verb after the loop' => ['pattern' => '/^(?:a+b?)+c(*SKIP)(*F)|x/'];
        yield 'a condition after the loop' => ['pattern' => '/^(\d+)?(?:a|a)+b(?(1)c|d)/'];
        yield 'a grapheme after the loop' => ['pattern' => '/^(?:a|a)+b\X$/'];
    }

    #[Test]
    #[DataProvider('providePolynomialPatterns')]
    public function test_a_polynomial_no_unread_construct_stops_is_a_lower_bound(string $pattern, int $degree): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $message);
        $this->assertSame($degree, $analysis->degree, $message);
        $this->assertTrue($analysis->isLowerBound, $message);
        $this->assertStringContainsString($degree.' or more (proven)', $analysis->headline());

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(0.85 * 2 ** $degree, $long / $short, \sprintf('Oracle: %s: %d -> %d steps.', $message, $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string, degree: int}>
     */
    public static function providePolynomialPatterns(): iterable
    {
        yield 'a call after the loops' => ['pattern' => '/^(\d+)a*a*(?1)$/', 'degree' => 2];
        yield 'loops after a call' => ['pattern' => '/^(\w)-(?1)a*a*$/', 'degree' => 2];
        yield 'a reference after the loops' => ['pattern' => '/^(\d+)a*a*a*\1$/', 'degree' => 3];
        yield 'a character cluster after the loops' => ['pattern' => '/^a*a*-\X$/', 'degree' => 2];
        yield 'a recursion in one of the loops' => ['pattern' => '/^\{\s*([^{}]*(?:\{(?1)\}[^{}]*)*)\}$/', 'degree' => 2];
    }

    /**
     * Each path that gets to the construct may end the attempt there: where
     * the paths of the ambiguity all come after it, nothing is proven.
     */
    #[Test]
    #[DataProvider('providePatternsTheConstructMayStop')]
    public function test_an_ambiguity_an_unread_construct_may_stop_is_left_to_the_heuristics(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern.' is "'.$analysis->headline().'"');
        $this->assertNull($analysis->witness);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsTheConstructMayStop(): iterable
    {
        yield 'loops after a reference' => ['pattern' => '/^(\w+)-\1a*a*$/'];
        yield 'a call that reads the run first' => ['pattern' => '/^(?:(?1)|(?:a|a)+b)(a*)/'];
        yield 'loops after a verb' => ['pattern' => '/^x(*COMMIT)a*a*$/'];
        yield 'loops no subject makes slow' => ['pattern' => '/^(\d+)a+b+\1$/'];
    }

    /**
     * The model takes no success past a lookaround for sure: the engine is
     * asked whether the attempt fails on the witness. Here it matches at a
     * "b" of the last pump, after the square of the subject, though two ways
     * lead round the loop on each pump.
     */
    #[Test]
    public function test_a_success_past_a_lookaround_is_asked_of_the_engine(): void
    {
        $pattern = '/((?2)a*b(c|b(?!b))([bc]*?))*(){0,2}(c|.+bb)*+b/';
        $subject = static fn (int $pumps): string => 'b'.str_repeat('abccb'.str_repeat('c', 32), $pumps);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $subject(6));
        $long = PcreAttemptSteps::steps($counted, $subject(12));
        $this->assertSame(1, preg_match($pattern, $subject(12)), 'Oracle: the attempt matches.');
        $this->assertLessThan(5, $long / $short, \sprintf('Oracle: %d -> %d steps.', $short, $long));

        $this->assertNotSame(RedosComplexity::Exponential, (new RedosAnalyzer())->analyze($pattern)->complexity, $pattern);
    }

    #[Test]
    public function test_a_call_that_reads_the_run_first_ends_the_attempt(): void
    {
        $counted = PcreAttemptSteps::counted('/^(?:(?1)|(?:a|a)+b)(a*)/');

        $this->assertLessThan(20, PcreAttemptSteps::steps($counted, str_repeat('a', 100)), 'Oracle: the call reads the run, and the attempt matches.');
        $this->assertSame(1, preg_match('/^(?:(?1)|(?:a|a)+b)(a*)/', str_repeat('a', 100)));
    }

    /**
     * "(?R)" calls the whole pattern, "(?&R)" a group that bears the name:
     * the attempt reads the "a" the group reads first, where a recursion
     * there would never end.
     */
    #[Test]
    public function test_a_call_of_a_group_named_r_is_no_recursion(): void
    {
        $pattern = '/(?&R)(?(DEFINE)(?<R>a))/';
        $this->assertSame(1, preg_match($pattern, 'ba'));
        $this->assertFalse(@preg_match('/(*NO_JIT)(?R)a/', 'ba'));
        $this->assertSame(\PREG_INTERNAL_ERROR, preg_last_error());

        $regex = RegexParser::create()->parse($pattern);

        $this->assertFalse($regex->accept(new FirstTriedStep()));
        $this->assertFalse(GroupIndex::of($regex->pattern)->recursesWhole());
        foreach (['(?R)', '(?0)', '\g<0>', "\g'0'"] as $call) {
            $this->assertTrue(GroupIndex::of(RegexParser::create()->parse('/a'.$call.'?/')->pattern)->recursesWhole(), $call);
        }
    }

    /**
     * The interpreter of PCRE2 10.39 to 10.42 takes ten steps for each "!{}"
     * of "{" . "!{}" x n, and that of 10.44 and 10.50 twice as many with
     * each: 106 steps on ten there, 16,374 here. What a call costs is the
     * release's own, so the engine that runs answers for its release alone.
     */
    #[Test]
    public function test_a_call_is_proven_slow_for_the_release_that_runs_alone(): void
    {
        $pattern = '{\{([^{}]*+|(?R))*\}}';
        $counted = '{(*NO_JIT)(*NO_START_OPT)'.substr($pattern, 1);
        $doubles = PcreAttemptSteps::steps($counted, '{'.str_repeat('!{}', 10)) > 32 * PcreAttemptSteps::steps($counted, '{'.str_repeat('!{}', 4));
        $running = PcreTarget::runtime()->pcreVersion;
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43'), $doubles, 'Oracle: the steps on 4 then 10 "!{}" with PCRE2 '.$running.'.');

        foreach (['10.42', '10.44', '10.50'] as $release) {
            $analysis = Regex::create(['cache' => null, 'pcre_version' => $release])->redos($pattern);

            $this->assertSame($doubles && $release === $running ? RedosProof::Proven : RedosProof::Heuristic, $analysis->proof, 'For PCRE2 '.$release.' on '.$running.': "'.$analysis->headline().'"');
        }
    }
}
