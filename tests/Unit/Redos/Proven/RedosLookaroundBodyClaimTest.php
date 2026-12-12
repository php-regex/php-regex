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

use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\WitnessCall;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A loop inside a lookaround's body is a search of its own, which the model
 * reads alone: its witness is the way the pattern takes to the lookaround,
 * then the body's own. Whether the attempt gets there with the run ahead,
 * and the body fails there, the model does not read: a lookbehind is read
 * forward from its mark, an earlier part of the pattern may read the pump
 * itself, a body that matches ends the lookaround at once. Such a claim is
 * asked of the running PCRE2 on its witness, as PHP runs the pattern in
 * the interpreter; where the engine does not pay the cost, the heuristics
 * decide.
 *
 * Each row carries its engine fact, measured in the same test: the steps of
 * the search as preg_match() runs it, in the interpreter, auto-possession
 * off so that every step shows, and whether PHP gives up at its default
 * limits. PHP 8.4.28, PCRE2 10.49: "/^(?<=b(?=(?:aa|a)+c))./" takes 3 steps
 * on "b", 8 then 16 "aaaa" and "!c", the lookbehind failing at the one
 * offset "^" allows, where the lookahead's body alone doubles its steps
 * with each "a".
 */
final class RedosLookaroundBodyClaimTest extends TestCase
{
    /**
     * The pumps PHP is run with at its default limits, to show it never
     * gives up on the witness.
     */
    private const MANY_PUMPS = 64;

    /**
     * The witness the model builds for the body never reaches it as the
     * engine runs the pattern: the steps do not grow with the pumps, and
     * PHP never gives up. The claim goes back to the heuristics.
     */
    #[Test]
    #[DataProvider('provideClaimsTheEngineRefutes')]
    public function test_a_claim_inside_a_lookaround_the_engine_refutes_is_not_proven(string $pattern, string $lead, string $pump, string $tail): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $steps = [
            PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, 16).$tail),
            PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, 32).$tail),
        ];
        $this->assertLessThan(3 * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps on 16 then 32 %s after %s.', $pattern, $steps[0], $steps[1], json_encode($pump), json_encode($lead)));
        $subject = $lead.str_repeat($pump, self::MANY_PUMPS).$tail;
        $this->assertNotFalse(@preg_match(PcreInterpreter::pattern($pattern), $subject, $matches), \sprintf('Oracle: PHP gives up on %s with %d %s.', $pattern, self::MANY_PUMPS, json_encode($pump)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(
            RedosProof::Proven,
            $analysis->proof,
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
        $this->assertNull($analysis->witness, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, tail: string}>
     */
    public static function provideClaimsTheEngineRefutes(): iterable
    {
        // A lookbehind holds where its body ends: the model reads it on from
        // its mark, and the lookahead after the "b" it reads.
        yield 'a lookahead inside a lookbehind, after the start' => ['pattern' => '/^(?<=b(?=(?:aa|a)+c))./', 'lead' => 'b', 'pump' => 'aaaa', 'tail' => '!c'];
        yield 'a lazy lookahead inside a lookbehind, after a letter it does not ask for' => ['pattern' => '/x(?<=aa(?=(?:aa|a)*?b))[ab]*/x', 'lead' => 'xaa', 'pump' => 'aaaa', 'tail' => '!b'];
        yield 'a polynomial lookahead inside a negative lookbehind' => ['pattern' => '/!(?<!aa(?=a+a+a+\z))./', 'lead' => '!aa', 'pump' => 'a', 'tail' => '!'];
        yield 'a polynomial lookahead inside a negative lookbehind, under /u' => ['pattern' => '/(?<!aa(?=a+a+x))./u', 'lead' => 'aa', 'pump' => 'a', 'tail' => '!x'];
        // The run before the lookahead reads the pump first: the body starts
        // after it, where it fails at once, and the negative lookahead holds.
        yield 'a negative lookahead after a run that reads the pump' => ['pattern' => '/(?:[ab]+(?!(?:a+)*!)|a*)/', 'lead' => 'a', 'pump' => 'a', 'tail' => '"!'];
        // The pattern requires an "x" the witness does not hold: PCRE2 gives
        // up on the subject before it tries an attempt.
        yield 'a negative lookahead before a letter the witness does not hold' => ['pattern' => '/(?!(?:a|a)*$)x/', 'lead' => '', 'pump' => 'aa', 'tail' => '!'];
        // Each search is linear, and the loop reads the negative lookahead
        // again at each step; the pattern requires a "b", which PCRE2 looks
        // for first, and which the lookahead then finds from every offset.
        yield 'a negative lookahead a loop reads again, before a letter the witness does not hold' => ['pattern' => '/(?:(?!.*b)a)*b/', 'lead' => '', 'pump' => 'a', 'tail' => ''];
    }

    /**
     * Where the engine reaches the body with the run ahead, and the body
     * fails there, it pays the cost the claim names: the verdict stands,
     * with the witness the engine paid it on.
     *
     * @param array{int, int, int} $growth the pumps of two runs of the search, and how many times
     *                                     the steps of the first the second takes at least
     */
    #[Test]
    #[DataProvider('provideClaimsTheEngineConfirms')]
    public function test_a_claim_inside_a_lookaround_the_engine_confirms_stays_proven(string $pattern, RedosComplexity $complexity, ?int $degree, string $witness, string $lead, string $pump, string $tail, array $growth): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        [$few, $more, $factor] = $growth;
        $steps = [
            PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, $few).$tail),
            PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, $more).$tail),
        ];
        $this->assertGreaterThanOrEqual($factor * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps on %d then %d %s after %s.', $pattern, $steps[0], $steps[1], $few, $more, json_encode($pump), json_encode($lead)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, $complexity, $degree], [$analysis->proof, $analysis->complexity, $analysis->degree], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithMatches, $analysis->witness->call, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, complexity: RedosComplexity, degree: int|null, witness: string, lead: string, pump: string, tail: string, growth: array{int, int, int}}>
     */
    public static function provideClaimsTheEngineConfirms(): iterable
    {
        // The steps double with each "a": 1,024 on 4 "aa" and a "!",
        // 262,144 on 8.
        $doubling = [4, 8, 128];
        // The steps of a polynomial claim triple at least when the pumps double.
        $polynomial = [16, 32, 3];

        yield 'a lookahead at the start' => ['pattern' => '/(?=(?:a|a)+$)/', 'complexity' => RedosComplexity::Exponential, 'degree' => null, 'witness' => '"aa" x n . "!"', 'lead' => '', 'pump' => 'aa', 'tail' => '!', 'growth' => $doubling];
        yield 'a lookahead after a letter' => ['pattern' => '/x(?=(?:a|a)*$)/', 'complexity' => RedosComplexity::Exponential, 'degree' => null, 'witness' => '"x" . "aa" x n . "!"', 'lead' => 'x', 'pump' => 'aa', 'tail' => '!', 'growth' => $doubling];
        yield 'a lookahead inside a lookbehind the engine reaches' => ['pattern' => '/(?<=!(?=(?:a|a)*$))/', 'complexity' => RedosComplexity::Exponential, 'degree' => null, 'witness' => '"!" . "aa" x n . "!"', 'lead' => '!', 'pump' => 'aa', 'tail' => '!', 'growth' => $doubling];
        yield 'a nested run in a lookahead at the start' => ['pattern' => '/^(?=(?:a+)+!)/', 'complexity' => RedosComplexity::Exponential, 'degree' => null, 'witness' => '"a" x n . "\"!"', 'lead' => '', 'pump' => 'a', 'tail' => '"!', 'growth' => [8, 10, 3]];
        yield 'two runs in a lookahead at the start' => ['pattern' => '/^(?=a*a*\z)\w+/s', 'complexity' => RedosComplexity::Polynomial, 'degree' => 2, 'witness' => '"a" x n . "!"', 'lead' => '', 'pump' => 'a', 'tail' => '!', 'growth' => $polynomial];
        // Each search is linear, and the loop reads the negative lookahead
        // again at each step: 172 then 596 steps on 16 then 32 "a" and a "!".
        yield 'one run in a negative lookahead a loop reads again' => ['pattern' => '/^(?:(?!a*b)a)*$/', 'complexity' => RedosComplexity::Polynomial, 'degree' => 2, 'witness' => '"a" x n . "!"', 'lead' => '', 'pump' => 'a', 'tail' => '!', 'growth' => $polynomial];
        // The body's own claim is quadratic, and the loop around the
        // negative lookahead reads it again at each step: the claim of the
        // pattern read with the body in place, cubic, is the one asked.
        yield 'two runs in a negative lookahead a loop reads again' => ['pattern' => '/a*(?:(?!a*b?a*b))+!/s', 'complexity' => RedosComplexity::Polynomial, 'degree' => 3, 'witness' => '"a" x n . "\"!"', 'lead' => '', 'pump' => 'a', 'tail' => '"!', 'growth' => [16, 32, 6]];
    }

    /**
     * The engine may pay the cost on another of the suffixes the model
     * found than the one it would publish: that one is published. The body
     * of the negative lookahead matches on "bx", through "b(?!c)" and the
     * "x", where it fails after every way through the run without it.
     */
    #[Test]
    public function test_the_suffix_the_engine_pays_the_cost_on_is_published(): void
    {
        $pattern = '/x(?!(?:[^b]|b(?!c)|a)*x)[ab]*/';
        $counted = PcreAttemptSteps::counted($pattern);
        $refused = [PcreAttemptSteps::steps($counted, 'x'.str_repeat('aa', 8).'bx'), PcreAttemptSteps::steps($counted, 'x'.str_repeat('aa', 16).'bx')];
        $this->assertLessThan(3 * $refused[0], $refused[1], \sprintf('Oracle: %s takes %d then %d steps on "x", 8 then 16 "aa" and "bx".', $pattern, $refused[0], $refused[1]));
        $paid = [PcreAttemptSteps::steps($counted, 'x'.str_repeat('aa', 4)), PcreAttemptSteps::steps($counted, 'x'.str_repeat('aa', 8))];
        $this->assertGreaterThanOrEqual(128 * $paid[0], $paid[1], \sprintf('Oracle: %s takes %d then %d steps on "x" and 4 then 8 "aa".', $pattern, $paid[0], $paid[1]));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame('"x" . "aa" x n', $analysis->witness?->render(), $pattern);
    }

    /**
     * Two bodies hold a claim of the same class: the first, inside the
     * lookbehind, is read first, and the engine pays the cost of the second
     * alone, which is the one published.
     */
    #[Test]
    public function test_the_claim_of_another_body_the_engine_pays_the_cost_of_is_published(): void
    {
        $pattern = '/^(?<=b(?=(?:aa|a)+c))|(?=(?:x|x)+$)/';
        $counted = PcreAttemptSteps::counted($pattern);
        $refused = [PcreAttemptSteps::steps($counted, 'b'.str_repeat('aaaa', 8).'!c'), PcreAttemptSteps::steps($counted, 'b'.str_repeat('aaaa', 16).'!c')];
        $this->assertLessThan(3 * $refused[0], $refused[1], \sprintf('Oracle: %s takes %d then %d steps on "b", 8 then 16 "aaaa" and "!c".', $pattern, $refused[0], $refused[1]));
        $paid = [PcreAttemptSteps::steps($counted, str_repeat('xx', 4).'!'), PcreAttemptSteps::steps($counted, str_repeat('xx', 8).'!')];
        $this->assertGreaterThanOrEqual(128 * $paid[0], $paid[1], \sprintf('Oracle: %s takes %d then %d steps on 4 then 8 "xx" and a "!".', $pattern, $paid[0], $paid[1]));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame('"xx" x n . "!"', $analysis->witness?->render(), $pattern);
    }

    /**
     * The claim the engine refutes names the ambiguity in the abstractions,
     * as any ambiguity left without witness: at the first "a" of the body's
     * loop.
     */
    #[Test]
    public function test_a_refuted_claim_names_the_ambiguity_left_without_witness(): void
    {
        $pattern = '/^(?<=b(?=(?:aa|a)+c))./';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), 'b'.str_repeat('aaaa', 16).'!c'), 'Oracle: the lookbehind fails at the start of the subject, the one offset "^" allows.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(['ambiguity without witness at offset 12'], $analysis->abstractions, $pattern);
    }

    /**
     * Without the pattern as written, the engine cannot be asked: a claim
     * inside a lookaround's body is then no proof, where one of the
     * pattern's own search still is.
     */
    #[Test]
    public function test_a_claim_inside_a_lookaround_is_not_proven_without_the_pattern_to_ask(): void
    {
        $options = new RedosOptions();
        $prover = new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff);
        $parser = RegexParser::create();

        $inside = '/(?=(?:a|a)+$)/';
        $this->assertSame(RedosComplexity::Exponential, $prover->prove($parser->parse($inside), $inside)->result?->complexity, $inside);
        $unasked = $prover->prove($parser->parse($inside));
        $this->assertNull($unasked->result, $inside);
        $this->assertSame('ambiguity without witness at offset 6', $unasked->limit?->abstraction, $inside);

        $outside = '/(?:a|a)+$/';
        $this->assertSame(RedosComplexity::Exponential, $prover->prove($parser->parse($outside))->result?->complexity, $outside);
    }
}
