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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests for optimizer safety to prevent semantic changes.
 */
final class OptimizerSafetyTest extends TestCase
{
    /**
     * @param array{digits?: bool, word?: bool, ranges?: bool, possessive?: bool, factorize?: bool} $options
     */
    #[Test]
    #[DataProvider('provideOptimizationCases')]
    public function test_optimization_does_not_change_semantics(string $input, string $expected, array $options): void
    {
        $optimized = Regex::create()->optimize($input, OptimizerOptions::fromArray($options))->optimized;

        foreach (['', 'a', 'b', 'aaaa', 'abab', 'abc', 'def', 'foo', 'AB', 'ABc', 'Ab', '0', '_', 'WIN7', 'WINDOWS10'] as $subject) {
            $this->assertSame([preg_match($input, $subject, $before, \PREG_OFFSET_CAPTURE), $before], [preg_match($optimized, $subject, $after, \PREG_OFFSET_CAPTURE), $after], \sprintf('Oracle: %s and %s differ on "%s".', $input, $optimized, $subject));
        }

        $this->assertSame($expected, $optimized);
    }

    /**
     * An atomicity-introducing rewrite the solver cannot verify must not
     * ship: the safety net answers null when the LanguageSolver refuses the
     * possessive form — the atom of "(?:ab|a)++" is multi-character, out of
     * the disjoint-follower rule — and an unverified possessive can change
     * the language PCRE matches. Verified possessives still ship: "a++b"
     * holds, its follower is disjoint.
     */
    #[Test]
    public function test_an_unverifiable_atomic_rewrite_is_kept_back(): void
    {
        $options = new OptimizerOptions(possessive: true);

        $this->assertSame(
            '/(?:ab|a)+c/',
            Regex::create()->optimize('/(?:ab|a)+c/', $options)->optimized,
            'the solver refuses this possessive; the rewrite must not ship unverified',
        );
        $this->assertSame(
            '/(?:foo|bar)+!/',
            Regex::create()->optimize('/(?:foo|bar)+!/', $options)->optimized,
        );

        $this->assertSame(
            '/a++b/',
            Regex::create()->optimize('/a+b/', $options)->optimized,
            'the solver verifies this one; it ships',
        );
    }

    /**
     * The marker walk behind the gate: an atomic group counts like a
     * possessive quantifier — no rule emits one today, the gate is ready
     * for the one that will — and a pattern the parser refuses reads as
     * maximally atomic: an unparseable rewrite never ships.
     */
    #[Test]
    public function test_the_atomicity_marker_walk_counts_every_form(): void
    {
        $optimizer = new \ReflectionMethod(Optimizer::class, 'atomicityMarkers');
        $instance = (new \ReflectionClass(Optimizer::class))->newInstance(Regex::create()->parser());

        $this->assertSame(0, $optimizer->invoke($instance, '/(a+)b/'));
        $this->assertSame(1, $optimizer->invoke($instance, '/(?>a+)b/'));
        $this->assertSame(2, $optimizer->invoke($instance, '/(?>a+)b++/'));
        $this->assertSame(2, $optimizer->invoke($instance, '/a++b++/'));
        $this->assertSame(\PHP_INT_MAX, $optimizer->invoke($instance, '/['));
    }

    /**
     * The gate counts the markers of both sides, and with possessive on it
     * checks any rewrite that holds one: dropping "a{0}+" while making
     * "b+" possessive leaves the count as it was.
     */
    #[Test]
    public function test_the_atomicity_gate_checks_a_rewrite_that_trades_one_possessive_for_another(): void
    {
        $gate = new \ReflectionMethod(Optimizer::class, 'mayIntroduceAtomicity');
        $instance = new Optimizer(Regex::create()->parser());

        $this->assertTrue($gate->invoke($instance, '/a{0}+b+c/', '/b++c/', true));
        $this->assertFalse($gate->invoke($instance, '/a{0}+b+c/', '/b++c/', false));
        $this->assertTrue($gate->invoke($instance, '/a+b/', '/a++b/', false));
        $this->assertFalse($gate->invoke($instance, '/[0-9]+b/', '/\d+b/', true));
        $this->assertFalse($gate->invoke($instance, '/a++[0-9]/', '/a++\d/', false));
    }

    /**
     * A rewrite the parser refuses is refused, not reported: the error of
     * the check would name a pattern the caller never wrote, "/{2}/" for
     * "/(?:B{0}){2}/". The pattern comes back as written.
     */
    #[Test]
    public function test_a_rewrite_that_does_not_parse_is_refused(): void
    {
        $verify = new \ReflectionMethod(Optimizer::class, 'verifyOptimizedPatternWithAutomata');
        $instance = new Optimizer(Regex::create()->parser());

        $this->assertFalse($verify->invoke($instance, '/(?:B{0}){2}/', '/{2}/'));
        $this->assertFalse($verify->invoke($instance, '/a/', '/['));
        $this->assertTrue($verify->invoke($instance, '/a+b/', '/a++b/'));
    }

    /**
     * @return \Generator<string, array{string, string, array<mixed>}|array{input: string, expected: string, options: array<mixed>}>
     */
    public static function provideOptimizationCases(): \Generator
    {
        // --- 1. Sanity Checks (No Change Expected) ---
        yield 'Different literals' => ['/a|b/', '/[ab]/', ['possessive' => true]];
        yield 'Distinct ranges' => ['/[a-z]|[0-9]/', '/[a-z0-9]/', ['possessive' => true]];
        yield 'Distinct words' => ['/fo{2}|bar/', '/fo{2}|bar/', ['possessive' => true]];

        // --- 2. The Regression Case (CRITICAL) ---
        // Ensure distinct patterns are NOT deduplicated
        // The count ends its branch at the end of the pattern, where nothing
        // takes back what it matched.
        yield 'Distinct patterns with different quantifiers' => ['/[A-Z]{2,}|[a-z]/', '/[A-Z]{2,}+|[a-z]/', ['possessive' => true]];
        yield 'Distinct literals with same length' => ['/abc|def/', '/abc|def/', ['possessive' => true]];

        // --- 3. Sequence Compaction (Safe) ---
        yield 'Repeat literal 4 times' => ['/aaaa/', '/a{4}/', ['possessive' => true]];
        yield 'Repeat literal 3 times stays unchanged' => ['/aaa/', '/aaa/', ['possessive' => true]];
        yield 'Repeat literal 2 times stays unchanged' => ['/aa/', '/aa/', ['possessive' => true]];

        // --- 4. Character Class Optimization (Safe) ---
        yield 'Digits to char type' => ['/[0-9]/', '/\d/', ['possessive' => true]];
        yield 'Word class kept as written, its shorthand following the locale' => ['/[a-zA-Z0-9_]/', '/[a-zA-Z0-9_]/', ['possessive' => true]];

        // --- 5. Group Unwrapping (Safe) ---
        yield 'Unwrap non-capturing group' => ['/(?:abc)/', '/abc/', ['possessive' => true]];

        // --- 6. Prefix Factorization (Safe) ---
        yield 'Prefix factorization disabled by default' => ['/ab|ac/', '/ab|ac/', ['possessive' => true]];

        // --- 7. Safety First ---
        // Scenario A: Capturing groups prevent compaction
        yield 'Capturing groups block compaction' => ['input' => '/(?:(a)b)(?:(a)b)/', 'expected' => '/(a)b(a)b/', 'options' => ['possessive' => true]];
        // Scenario B: Non-capturing groups allow compaction
        yield 'Non-capturing groups allow compaction but count < 4' => ['/(?:ab)(?:ab)/', '/abab/', ['possessive' => true]];
        // Scenario C: Alternation factorization disabled by default
        yield 'Alternation factorization disabled' => ['/(a)b|(c)b/', '/(a)b|(c)b/', ['possessive' => true]];

        // Regression tests for specific cases from audit
        yield 'WIN|WINDOWS alternation not factorized' => ['/(WIN|WINDOWS)(\d+)/', '/(WIN|WINDOWS)(\d+)/', []];
        yield 'a|ab alternation not factorized' => ['/(a|ab)/', '/(a|ab)/', []];
        yield 'possessive disabled by default' => ['/\d+/', '/\d+/', []];
    }

    /**
     * An inline (?s:...) scope lets the dot take the newline after it:
     * `(?:(?s:.))++` would stop before the newline the group could have
     * consumed. The possessifier never reads a dot as disjoint from what
     * follows it.
     */
    #[Test]
    public function test_possessify_refuses_inline_flag_scopes(): void
    {
        $optimized = Regex::create(['cache' => null])->optimize(
            '/(?:(?s:.))+\n/',
            new OptimizerOptions(possessive: true, verifyWithAutomata: false),
        )->optimized;

        $this->assertSame('/(?:(?s:.))+\n/', $optimized);
    }

    /**
     * The possessifier reads the flags in force wherever the inline scope
     * hides — directly under the quantifier, inside a sequence, an
     * alternation or a conditional: "s" changes no "a", and the rewrite
     * matches what the pattern matched.
     *
     * @param array{possessive: bool} $options
     * @param string|null             $expected the optimized pattern, when it is not the input
     * @param list<string>            $subjects more to run, for a pattern that needs other characters or a longer text
     */
    #[DataProvider('provideInlineFlagScopeShapes')]
    #[Test]
    public function test_possessify_reads_inline_flag_scopes_at_any_depth(string $input, array $options, ?string $expected = null, array $subjects = []): void
    {
        $optimized = Regex::create(['cache' => null])->optimize(
            $input,
            OptimizerOptions::fromArray($options + ['verify_with_automata' => false]),
        )->optimized;

        $answers = self::matchedOnEverySubject($input, $subjects);
        $this->assertContains(1, array_column($answers, 0), 'Oracle: no subject shows what the pattern finds.');
        $this->assertContains(0, array_column($answers, 0), 'Oracle: no subject shows what the pattern leaves.');
        $this->assertSame($answers, self::matchedOnEverySubject($optimized, $subjects), \sprintf('Oracle: %s and %s differ.', $input, $optimized));
        $this->assertSame($expected ?? $input, $optimized);
    }

    /**
     * @return iterable<string, array{input: string, options: array{possessive: bool}, expected?: string, subjects?: list<string>}>
     */
    public static function provideInlineFlagScopeShapes(): iterable
    {
        yield 'scoped group under the quantifier' => [
            'input' => '/(?:(?s:a))+\n/',
            'options' => ['possessive' => true],
            'expected' => '/(?:(?s:a))++\n/',
        ];

        yield 'scoped group inside a sequence' => [
            'input' => '/(?:(?s:a)b)+\n/',
            'options' => ['possessive' => true],
            'expected' => '/(?:(?s:a)b)++\n/',
        ];

        yield 'scoped group inside an alternation' => [
            'input' => '/(?:(?s:a)|b)+\n/',
            'options' => ['possessive' => true],
        ];

        yield 'scoped group inside a conditional' => [
            'input' => '/()(?(1)(?s:a)|b)+\n/',
            'options' => ['possessive' => true],
        ];

        yield 'conditional wrapped in the quantified group' => [
            'input' => '/(x)?(?:(?(1)(?s:a)|b))+\n/',
            'options' => ['possessive' => true],
        ];

        yield 'quantifier under the quantified group' => [
            'input' => '/(?:(?s:a)+)+\n/',
            'options' => ['possessive' => true],
        ];

        yield 'lookahead-conditioned scoped group in a conditional' => [
            'input' => '/(?:(?(?=\w)(?s:a)|b))+\n/',
            'options' => ['possessive' => true],
        ];

        yield 'scoped group inside a conditional in the suffix' => [
            'input' => '/(x)?\n+(?(1)(?s:.)|b)/',
            'options' => ['possessive' => true],
        ];

        yield 'plain nested groups are still possessified' => [
            'input' => '/(?:a(?:bc)d)+e/',
            'options' => ['possessive' => true],
            'expected' => '/(?:abcd)++e/',
            'subjects' => ['abcde', 'xabcdabcdex', 'abcdabce', 'abcd', 'abde'],
        ];
    }

    /**
     * Two alternatives written alike are each a group of their own number:
     * /(a)|(a)/ never fills group 2, but its key is there under
     * PREG_UNMATCHED_AS_NULL, and a reference may name it. The duplicate
     * stays, whether the automata verify the rewrite or not.
     */
    #[Test]
    public function test_a_duplicate_alternative_holding_a_group_stays(): void
    {
        preg_match('/(a)|(a)/', 'a', $matches, \PREG_UNMATCHED_AS_NULL);
        $this->assertSame(['a', 'a', null], $matches);

        foreach ([true, false] as $verify) {
            $result = Regex::create(['cache' => null])->optimize('/(a)|(a)/', new OptimizerOptions(verifyWithAutomata: $verify));
            $this->assertSame('/(a)|(a)/', $result->optimized);
        }

        // Without a group the duplicate goes.
        $this->assertSame('/a/', Regex::create(['cache' => null])->optimize('/a|a/', new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * What preg_match() answers on every string of "a", "b", "x" and a
     * newline up to four characters long, and on the others given, with the
     * text and the offset of the match and of each group.
     *
     * @param list<string> $others
     *
     * @return list<array{int|false, array<array-key, mixed>}>
     */
    private static function matchedOnEverySubject(string $pattern, array $others = []): array
    {
        $answers = [];
        foreach ($others as $subject) {
            $answers[] = [preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), $matches];
        }

        $subjects = [''];
        for ($length = 0; $length <= 4; $length++) {
            $longer = [];
            foreach ($subjects as $subject) {
                $answers[] = [preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), $matches];
                foreach (['a', 'b', 'x', "\n"] as $character) {
                    $longer[] = $subject.$character;
                }
            }

            $subjects = $longer;
        }

        return $answers;
    }
}
