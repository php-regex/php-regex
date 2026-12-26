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
use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\FirstTriedStep;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProfiler;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What is proven where more may be there.
 *
 * An ambiguity found and left without witness hides the lower one that has
 * its own: in /^[!]*[!a]*a*b$/ no one word pumps the three loops, while "!"
 * alone drives the first two, n^2. The lower one is proven, with its text,
 * and the verdict says "or more": the class above it is not disproved.
 *
 * A recursion, a reference to a group of many texts, a verb: the model does
 * not read them. A subject on which no path of the attempt gets past the
 * first character of one costs the engine what it costs the model: an
 * ambiguity found on such a subject is proven, and what lies past the
 * construct may only cost more. A call is read as what it runs, one level
 * deep: "(" . "!" x n . "()" needs it, for the ")" PCRE2 looks for first.
 */
final class RedosLowerBoundTest extends TestCase
{
    /**
     * PHP 8.4.29 / PCRE2 10.50, counted with "(*NO_AUTO_POSSESS)": twice the
     * pumps take four times the steps on the text of each row, and on the
     * witness published.
     */
    #[Test]
    #[DataProvider('provideAmbiguitiesAboveAWitness')]
    public function test_the_ambiguity_with_a_witness_is_proven_as_a_lower_bound(string $pattern, string $lead, string $pump, string $after): void
    {
        $this->assertEqualsWithDelta(2, PcreAttemptSteps::degree($pattern, $lead, $pump, $after), 0.3, 'Oracle: '.$pattern.' costs the square of the run.');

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
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string}>
     */
    public static function provideAmbiguitiesAboveAWitness(): iterable
    {
        yield 'a chain whose links read two words' => ['pattern' => '/^[!]*[!a]*a*b$/', 'lead' => '', 'pump' => '!', 'after' => '"b'];
        yield 'a chain over two literals' => ['pattern' => '~1.*hidden.*2.*hidden~', 'lead' => '1', 'pump' => '!hidden', 'after' => '!2'];
        yield 'a lazy chain over two tags' => ['pattern' => '/<html.*?>.*?<body.*?>/is', 'lead' => '<html', 'pump' => '>>', 'after' => '!<body'];
        yield 'a chain over an attribute' => ['pattern' => '/a\s*.*class\s*=\s*\".*btn.*\"/', 'lead' => 'a', 'pump' => ' ', 'after' => '!"'];
        yield 'two loops an atomic group stands between, or two letters' => ['pattern' => '/^(?>a|b|ab)+x+(?:(?>x|xy)|xx)x+c/', 'lead' => 'a', 'pump' => 'xxx', 'after' => '!c'];
        yield 'a loop around a repeat read as unbounded' => ['pattern' => '/^[ab]*(?:(?:a){0,40}b)+?c*$/', 'lead' => '', 'pump' => 'b', 'after' => '!'];
        yield 'two loops a possessive group stands between' => ['pattern' => '/<\w+(?:\s\w)*+[^<]+>/', 'lead' => '<', 'pump' => '0', 'after' => '<>'];
        yield 'the same, in a tag' => ['pattern' => '/(?:<\/\w+(?:\s+\w+="[^"]+")*+[^<]+>)+/', 'lead' => '</', 'pump' => '0', 'after' => '<>'];
        yield 'two loops an atomic group stands between, or a letter and one of two' => ['pattern' => '/^(?>a|b|ab)+,x*(?:(?>x|xy)|x[xy])x*c/', 'lead' => 'a,', 'pump' => 'xxx', 'after' => '!c'];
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
     * the one the structure of the pattern alone gives, nor than the medium
     * one of the square the engine pays.
     */
    #[Test]
    #[DataProvider('provideAmbiguitiesAboveAWitness')]
    public function test_the_severity_is_the_higher_of_the_proven_one_and_the_heuristics(string $pattern, string $lead, string $pump, string $after): void
    {
        $this->assertGreaterThan(1.7, PcreAttemptSteps::degree($pattern, $lead, $pump, $after), 'Oracle: '.$pattern.' costs the square of the run.');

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
     * Each pattern has three loops on the "a", and costs the square of the
     * run, not its cube.
     */
    #[Test]
    #[DataProvider('provideLoopsTheEngineMayNeverRun')]
    public function test_a_loop_the_engine_may_never_run_is_not_counted(string $pattern): void
    {
        $this->assertEqualsWithDelta(2, PcreAttemptSteps::degree($pattern, 'b', 'a', '!c'), 0.3, 'Oracle: '.$pattern.' costs the square of the run.');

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
     * A lookaround that a loop leads to reads its run again from each place
     * the loop gives: the attempt costs one degree more than either search,
     * and the verdict, which counts each alone, says "or more".
     */
    #[Test]
    #[DataProvider('provideLookaroundsReadAgain')]
    public function test_a_run_read_again_at_each_step_of_a_loop_leaves_a_lower_bound(string $pattern, int $offset): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(32));
        $long = PcreAttemptSteps::steps($counted, $witness->build(64));
        $this->assertGreaterThan(5.5 * $short, $long, \sprintf('Oracle: %d then %d steps on %s, 32 then 64 times: more than n^2.', $short, $long, $witness->render()));

        $this->assertSame('Polynomial backtracking, degree 2 or more (proven)', $analysis->headline(), $pattern);
        $this->assertContains('lookaround at offset '.$offset.' read again at each step of a loop', $analysis->abstractions, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function provideLookaroundsReadAgain(): iterable
    {
        yield 'a lookahead of two loops' => ['pattern' => '/^a*(?=a*a*c)x/', 'offset' => 3];
        yield 'a lookahead of one loop after two' => ['pattern' => '/^.*.*(?=.*c)x/s', 'offset' => 5];
        yield 'a lookahead in a lookahead' => ['pattern' => '/^a*(?=(?=a*a*c))x/', 'offset' => 6];
        yield 'a lookahead in a lookbehind' => ['pattern' => '/^\w*(?<=(?=\w*\w*!)\w)x/', 'offset' => 8];
    }

    /**
     * A verdict whose degree is the one the engine pays on the attack is no
     * lower bound: nor is an exponential one, which no class is above, nor a
     * linear one.
     *
     * @param int<1, max>|null $degree the power of the run the attempt costs, null for an exponential
     */
    #[Test]
    #[DataProvider('provideSettledPatterns')]
    public function test_a_settled_verdict_is_no_lower_bound(string $pattern, string $pump, string $after, ?int $degree, string $headline): void
    {
        if (null === $degree) {
            $this->assertTrue(PcreAttemptSteps::isExponential($pattern, '', $pump, $after), 'Oracle: each pump multiplies the steps of '.$pattern.'.');
        } else {
            $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree($pattern, '', $pump, $after), 0.3, 'Oracle: '.$pattern.' costs that power of the run.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame($headline, $analysis->headline());
        $this->assertFalse($analysis->isLowerBound, $pattern);
        $this->assertFalse($analysis->jsonSerialize()['lower_bound'], $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, after: string, degree: int<1, max>|null, headline: string}>
     */
    public static function provideSettledPatterns(): iterable
    {
        yield 'a quadratic pair' => ['pattern' => '/^[!a]*.*b$/', 'pump' => '!', 'after' => "\nb", 'degree' => 2, 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'a cubic chain' => ['pattern' => '/^a*a*a*b$/', 'pump' => 'a', 'after' => '!b', 'degree' => 3, 'headline' => 'Polynomial backtracking, degree 3 (proven)'];
        yield 'an exponential loop' => ['pattern' => '/^(?:a|a)+$/', 'pump' => 'a', 'after' => '!', 'degree' => null, 'headline' => 'Exponential backtracking (proven)'];
        yield 'one loop' => ['pattern' => '/^a+b$/', 'pump' => 'a', 'after' => '!b', 'degree' => 1, 'headline' => 'safe (proven)'];
    }

    /**
     * Each pump multiplies the steps of the engine on the text of the row,
     * where every way of the attempt ends before the construct the model
     * does not read; and on the witness published.
     */
    #[Test]
    #[DataProvider('provideExponentialPatterns')]
    public function test_an_exponential_loop_no_unread_construct_stops_is_proven(string $pattern, string $lead, string $pump, string $after): void
    {
        $this->assertTrue(PcreAttemptSteps::isExponential($pattern, $lead, $pump, $after), 'Oracle: each pump multiplies the steps of '.$pattern.'.');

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
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string}>
     */
    public static function provideExponentialPatterns(): iterable
    {
        yield 'a recursion in the loop' => ['pattern' => '/\((([^()]*|(?R))*)\)/', 'lead' => '(', 'pump' => '!', 'after' => '()'];
        yield 'a recursion between braces' => ['pattern' => '/(@[^{]+{(?:[^{}]*|(?R))*})/', 'lead' => '@!{', 'pump' => '!', 'after' => '{}'];
        yield 'a call of the group around it' => ['pattern' => '/^(\[(?:[^\[\]]+|(?1))*\])$/', 'lead' => '[', 'pump' => '!', 'after' => '[]'];
        yield 'a call after the loop' => ['pattern' => '/^(\d+),(?:a|a)+(?1)$/', 'lead' => '0,', 'pump' => 'a', 'after' => ''];
        yield 'a call of a defined group' => ['pattern' => '/(?(DEFINE)(?<sign>[+-]))^(?:a|a)+(?&sign)$/', 'lead' => '', 'pump' => 'a', 'after' => ''];
        yield 'a call of a group named R' => ['pattern' => '/^b(?&R)$(?(DEFINE)(?<R>(?:a|a)*c))/', 'lead' => 'b', 'pump' => 'a', 'after' => ''];
        yield 'a reference after the loop' => ['pattern' => '/^<([a-z]+)([^<]+)*<\/\1>$/i', 'lead' => '<a', 'pump' => '!', 'after' => '!>'];
        yield 'a verb after the loop' => ['pattern' => '/^(?:a+b?)+c(*SKIP)(*F)|x/', 'lead' => '', 'pump' => 'a', 'after' => '!c'];
        yield 'a condition after the loop' => ['pattern' => '/^(\d+)?(?:a|a)+b(?(1)c|d)/', 'lead' => '', 'pump' => 'a', 'after' => '!b'];
        yield 'a grapheme after the loop' => ['pattern' => '/^(?:a|a)+b\X$/', 'lead' => '', 'pump' => 'a', 'after' => '!b'];
    }

    /**
     * The steps of the engine grow as that power of the run on the text of
     * the row, whose ways all end before the construct the model does not
     * read, and as much at least on the witness published.
     */
    #[Test]
    #[DataProvider('providePolynomialPatterns')]
    public function test_a_polynomial_no_unread_construct_stops_is_a_lower_bound(string $pattern, string $lead, string $pump, string $after, int $degree): void
    {
        $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree($pattern, $lead, $pump, $after), 0.3, 'Oracle: '.$pattern.' costs that power of the run.');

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
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string, degree: int}>
     */
    public static function providePolynomialPatterns(): iterable
    {
        yield 'a call after the loops' => ['pattern' => '/^(\d+)a*a*(?1)$/', 'lead' => '0', 'pump' => 'a', 'after' => '', 'degree' => 2];
        yield 'loops after a call' => ['pattern' => '/^(\w)-(?1)a*a*$/', 'lead' => '0-0', 'pump' => 'a', 'after' => '!', 'degree' => 2];
        yield 'a reference after the loops' => ['pattern' => '/^(\d+)a*a*a*\1$/', 'lead' => '0', 'pump' => 'a', 'after' => '', 'degree' => 3];
        yield 'a character cluster after the loops' => ['pattern' => '/^a*a*-\X$/', 'lead' => '', 'pump' => 'a', 'after' => '!-', 'degree' => 2];
        yield 'a recursion in one of the loops' => ['pattern' => '/^\{\s*([^{}]*(?:\{(?1)\}[^{}]*)*)\}$/', 'lead' => '{', 'pump' => ' ', 'after' => '{}', 'degree' => 2];
    }

    /**
     * Each path that gets to the construct may end the attempt there: where
     * the paths of the ambiguity all come after it, nothing is proven,
     * whether the engine pays the square of the run past it, as for a
     * reference and a verb, or nothing, as where a call reads the run first.
     *
     * @param int<0, max> $degree the power of the run the attempt costs
     */
    #[Test]
    #[DataProvider('providePatternsTheConstructMayStop')]
    public function test_an_ambiguity_an_unread_construct_may_stop_is_left_to_the_heuristics(string $pattern, string $lead, string $pump, string $after, int $degree): void
    {
        $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree($pattern, $lead, $pump, $after), 0.3, 'Oracle: '.$pattern.' costs that power of the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern.' is "'.$analysis->headline().'"');
        $this->assertNull($analysis->witness);
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string, degree: int<0, max>}>
     */
    public static function providePatternsTheConstructMayStop(): iterable
    {
        yield 'loops after a reference' => ['pattern' => '/^(\w+)-\1a*a*$/', 'lead' => 'b-b', 'pump' => 'a', 'after' => '!', 'degree' => 2];
        yield 'a call that reads the run first' => ['pattern' => '/^(?:(?1)|(?:a|a)+b)(a*)/', 'lead' => '', 'pump' => 'a', 'after' => '', 'degree' => 0];
        yield 'loops after a verb' => ['pattern' => '/^x(*COMMIT)a*a*$/', 'lead' => 'x', 'pump' => 'a', 'after' => '!', 'degree' => 2];
        yield 'loops that read the run one way' => ['pattern' => '/^(\d+)a+b+\1$/', 'lead' => '0', 'pump' => 'a', 'after' => 'b!', 'degree' => 1];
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

    /**
     * The call of the first way reads the whole run, and the attempt matches
     * before it gets to the loop of two ways: the "(?:a|a)+" of the second
     * one is no attack.
     */
    #[Test]
    public function test_a_call_that_reads_the_run_first_ends_the_attempt(): void
    {
        $pattern = '/^(?:(?1)|(?:a|a)+b)(a*)/';
        $counted = PcreAttemptSteps::counted($pattern);

        $this->assertLessThan(20, PcreAttemptSteps::steps($counted, str_repeat('a', 100)), 'Oracle: the call reads the run, and the attempt matches.');
        $this->assertSame(1, preg_match($pattern, str_repeat('a', 100)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'"');
        $this->assertNull($analysis->witness);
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

    private static function heuristicSeverity(string $pattern): RedosSeverity
    {
        $ast = RegexParser::create()->parse($pattern);
        $profiler = new RedosProfiler(CharSetAnalyzer::forRegex($ast, true));
        $ast->accept($profiler);

        return $profiler->getResult()['severity'];
    }
}
