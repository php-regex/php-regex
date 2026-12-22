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
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A witness the engine is asked about may need what the model leaves out
 * for the engine to pay its cost: the word a lookbehind at the start of the
 * pattern's own search reads, ahead of the run; the first literal every
 * match holds, the code unit PCRE2 requires where there is one, ahead of
 * the run, or after the suffix, alone or before what a negative lookaround
 * refuses; what a negative lookahead in a lookaround's body refuses, after
 * the suffix. Where the engine pays the cost only on such a witness, that
 * one is published.
 *
 * Each row measures, in the same test, the steps of the search as
 * preg_match() runs it, in the interpreter, auto-possession off, on the
 * witness the model builds and on the one published, and whether PHP gives
 * up on them at its default limits. PHP 8.4.28, PCRE2 10.49.
 */
final class RedosWitnessLeadTest extends TestCase
{
    /**
     * @param array{string, string, string} $unpaid the witness the model builds: prefix, pump, suffix
     * @param array{string, string, string} $paid   the witness published
     * @param array{int, int, int}          $growth the pumps of two runs on the witness published, and how
     *                                              many times the steps of the first the second takes at least
     */
    #[Test]
    #[DataProvider('provideWitnessesTheEnginePaysWithALead')]
    public function test_the_witness_published_holds_what_the_engine_needs_to_pay_the_cost(string $pattern, array $unpaid, array $paid, array $growth, string $witness): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        [$prefix, $pump, $suffix] = $unpaid;
        $flat = [PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 8).$suffix), PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 16).$suffix)];
        $this->assertLessThan(3 * $flat[0], $flat[1], \sprintf('Oracle: %s takes %d then %d steps on 8 then 16 pumps of the witness the model builds.', $pattern, $flat[0], $flat[1]));
        $this->assertNotFalse(@preg_match(PcreInterpreter::pattern($pattern), $prefix.str_repeat($pump, 64).$suffix), \sprintf('Oracle: PHP gives up on %s with 64 pumps of the witness the model builds.', $pattern));

        [$prefix, $pump, $suffix] = $paid;
        [$few, $more, $factor] = $growth;
        $doubling = [PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, $few).$suffix), PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, $more).$suffix)];
        $this->assertGreaterThanOrEqual($factor * $doubling[0], $doubling[1], \sprintf('Oracle: %s takes %d then %d steps on %d then %d pumps of the witness published.', $pattern, $doubling[0], $doubling[1], $few, $more));
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), $prefix.str_repeat($pump, 32).$suffix), \sprintf('Oracle: PHP does not give up on %s with 32 pumps of the witness published.', $pattern));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), $pattern);

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, unpaid: array{string, string, string}, paid: array{string, string, string}, growth: array{int, int, int}, witness: string}>
     */
    public static function provideWitnessesTheEnginePaysWithALead(): iterable
    {
        // The steps double with each character of the run: 254 to 256
        // times as many on 8 pumps of two characters as on 4.
        $doubling = [4, 8, 128];

        // The first branch alone holds the loop, behind a lookbehind that
        // fails at the start of the subject; the second reads the run too,
        // which the check that the attempt reaches the loop takes for it.
        yield 'a lookbehind at the start of a branch' => ['pattern' => '/(?:(?<=a)(?:\n|\n)*$|\n+$)/', 'unpaid' => ['', "\n\n", '!'], 'paid' => ['a', "\n\n", '!'], 'growth' => $doubling, 'witness' => '"a" . "\n\n" x n . "!"'];
        // An "x" after the run ends the match: one ahead of it lets PCRE2
        // try the attempts, whose loop reads it.
        yield 'the code unit PCRE2 requires, ahead of the run' => ['pattern' => '/\b(?:[^b]|b(?!c)|a)+?x+/', 'unpaid' => ['', 'aa', ''], 'paid' => ['x', 'aa', ''], 'growth' => $doubling, 'witness' => '"x" . "aa" x n'];
        // The loop reads an "x" after the run as well, and gives it back to
        // the match: the "z" after it makes that way fail.
        yield 'the code unit PCRE2 requires, then what a negative lookahead refuses' => ['pattern' => '/(?<=!)(?:[^b]|a){0,}b?x(?:y)?+(?!z)/u', 'unpaid' => ['!', 'aa', ''], 'paid' => ['!', 'aa', 'xz'], 'growth' => $doubling, 'witness' => '"!" . "aa" x n . "xz"'];
        // The claims of a lookaround's body. Every match is the "x" after
        // the negative lookahead, which an anchored attempt of PCRE2 looks
        // for first: 1 step on "aa" x n . "b", whatever n.
        yield 'the literal every match holds, ahead of the run' => ['pattern' => '/\A(?!(?:[^b]|a)+$)x/', 'unpaid' => ['', 'aa', 'b'], 'paid' => ['x', 'aa', 'b'], 'growth' => $doubling, 'witness' => '"x" . "aa" x n . "b"'];
        yield 'a lookbehind at the start, before a lookahead' => ['pattern' => '/(?<=0)(?=(?:ab?|a){1,}x)[ab]*/', 'unpaid' => ['', 'aa', '!x'], 'paid' => ['0', 'aa', '!x'], 'growth' => $doubling, 'witness' => '"0" . "aa" x n . "!x"'];
        // 387 then 98,307 steps on 8 then 16 "a".
        yield 'a lookbehind at the start, before a negative lookahead' => ['pattern' => '/(?<=b)(?!(?:a+)*\z)/', 'unpaid' => ['', 'a', '!'], 'paid' => ['b', 'a', '!'], 'growth' => [8, 16, 128], 'witness' => '"b" . "a" x n . "!"'];
        // "b(?!c)" lets the body match on a "b" at the end: a "c" after it
        // refuses that.
        yield 'what a negative lookahead in the body refuses, after the suffix' => ['pattern' => '/(?=(?:[^b]|b(?!c)|a)*?$)\w+/', 'unpaid' => ['', 'aa', 'b'], 'paid' => ['', 'aa', 'bc'], 'growth' => $doubling, 'witness' => '"aa" x n . "bc"'];
    }

    /**
     * A polynomial claim the work of a lookahead raises in a loop needs the
     * code unit PCRE2 requires as much: after the suffix, the steps grow as
     * the square of the run, 155 then 563 on 16 then 32 "a".
     */
    #[Test]
    public function test_the_code_unit_pcre2_requires_follows_the_suffix_of_a_polynomial_claim(): void
    {
        $pattern = '/x(?:(?!a+b)a)+x/s';
        $counted = PcreAttemptSteps::counted($pattern);
        $flat = [PcreAttemptSteps::steps($counted, 'x'.str_repeat('a', 16)), PcreAttemptSteps::steps($counted, 'x'.str_repeat('a', 32))];
        $this->assertLessThan(3 * $flat[0], $flat[1], \sprintf('Oracle: %s takes %d then %d steps on "x", 16 then 32 "a".', $pattern, $flat[0], $flat[1]));
        $growth = [PcreAttemptSteps::steps($counted, 'x'.str_repeat('a', 16).'x'), PcreAttemptSteps::steps($counted, 'x'.str_repeat('a', 32).'x')];
        $this->assertGreaterThanOrEqual(3 * $growth[0], $growth[1], \sprintf('Oracle: %s takes %d then %d steps on "x", 16 then 32 "a" and an "x".', $pattern, $growth[0], $growth[1]));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2], [$analysis->proof, $analysis->complexity, $analysis->degree], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame('"x" . "a" x n . "x"', $analysis->witness?->render(), $pattern);
    }

    /**
     * A witness the engine pays the cost on as the model builds it is
     * published as it is: nothing is led where nothing is needed.
     */
    #[Test]
    #[DataProvider('provideWitnessesTheEnginePaysAsBuilt')]
    public function test_a_witness_the_engine_pays_as_built_is_published_as_it_is(string $pattern, string $prefix, string $pump, string $suffix, string $witness): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $doubling = [PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 4).$suffix), PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 8).$suffix)];
        $this->assertGreaterThanOrEqual(128 * $doubling[0], $doubling[1], \sprintf('Oracle: %s takes %d then %d steps on 4 then 8 pumps of its witness.', $pattern, $doubling[0], $doubling[1]));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string, witness: string}>
     */
    public static function provideWitnessesTheEnginePaysAsBuilt(): iterable
    {
        // The witness holds what the lookbehind at the start reads: it is
        // not asked again.
        yield 'a witness led by what the lookbehind at the start reads' => ['pattern' => '/(?<=x)(?:a|a)+$/', 'prefix' => 'x', 'pump' => 'aa', 'suffix' => '!', 'witness' => '"x" . "aa" x n . "!"'];
        // The witness misses what the lookbehind at the start of the first
        // branch reads, and is asked: the loop of the second needs no "a".
        yield 'a witness of a branch without the lookbehind' => ['pattern' => '/(?:(?<=a)x|(?:b|b)+$)/', 'prefix' => '', 'pump' => 'bb', 'suffix' => '!x', 'witness' => '"bb" x n . "!x"'];
    }

    /**
     * Where the engine pays the cost on none of the witnesses the model
     * built, the verdict of the pattern's own search is published on one
     * it pays it on. Here the "x" PCRE2 requires, missing from the model's
     * witness, is read by the loop where it stands after the "!" of the
     * lookbehind: 2,052 then 524,292 steps on 4 then 8 "aa" (the
     * interpreter, without auto-possession), where "b" then "c" also stop
     * the loop before it.
     */
    #[Test]
    public function test_a_verdict_of_the_search_is_published_on_a_witness_the_engine_pays_on(): void
    {
        $pattern = '/(?<=!)(?:[^b]|b(?!c)|a){0,}(?=x)x+.?$/';
        $counted = PcreAttemptSteps::counted($pattern);
        $flat = [PcreAttemptSteps::steps($counted, '!'.str_repeat('aa', 8)), PcreAttemptSteps::steps($counted, '!'.str_repeat('aa', 16))];
        $this->assertLessThan(3 * $flat[0], $flat[1], \sprintf('Oracle: %s takes %d then %d steps on "!" and 8 then 16 "aa".', $pattern, $flat[0], $flat[1]));
        $doubling = [PcreAttemptSteps::steps($counted, '!'.str_repeat('aa', 4).'bcx'), PcreAttemptSteps::steps($counted, '!'.str_repeat('aa', 8).'bcx')];
        $this->assertGreaterThanOrEqual(128 * $doubling[0], $doubling[1], \sprintf('Oracle: %s takes %d then %d steps on "!", 4 then 8 "aa" and "bcx".', $pattern, $doubling[0], $doubling[1]));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame('"!x" . "aa" x n', $analysis->witness?->render(), $pattern);
        $published = [PcreAttemptSteps::steps($counted, '!x'.str_repeat('aa', 4)), PcreAttemptSteps::steps($counted, '!x'.str_repeat('aa', 8))];
        $this->assertGreaterThanOrEqual(128 * $published[0], $published[1], \sprintf('Oracle: %s takes %d then %d steps on "!x" and 4 then 8 "aa".', $pattern, $published[0], $published[1]));
    }
}
