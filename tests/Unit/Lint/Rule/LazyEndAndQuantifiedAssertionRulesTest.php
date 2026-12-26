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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lazy quantifier nothing follows matches its minimum, and a quantifier on
 * a lookaround either lets the match skip it or changes nothing. Every
 * verdict below is the engine's.
 */
final class LazyEndAndQuantifiedAssertionRulesTest extends TestCase
{
    use PcreGates;

    private const LAZY_END = 'regex.lint.quantifier.lazyEnd';

    private const ASSERTION = 'regex.lint.quantifier.assertion';

    #[Test]
    public function test_the_engine_stops_a_trailing_lazy_quantifier_at_its_minimum(): void
    {
        preg_match('/a\d+?/', 'a123', $matches);
        $this->assertSame(['a1'], $matches);

        preg_match('/a.*?/', 'abc', $matches);
        $this->assertSame(['a'], $matches);

        preg_match('/a\d+?$/', 'a123', $matches);
        $this->assertSame(['a123'], $matches);
    }

    #[Test]
    public function test_the_engine_skips_an_optional_lookaround(): void
    {
        $this->assertSame(1, preg_match('/(?=a)?b/', 'b'));
        $this->assertSame(0, preg_match('/(?=a)b/', 'b'));
        $this->assertSame(0, preg_match('/(?=a){2}b/', 'b'));
    }

    #[Test]
    #[DataProvider('provideLazyEnds')]
    public function test_a_trailing_lazy_quantifier_is_reported(string $pattern, string $quantifier): void
    {
        $violation = $this->violation($pattern, self::LAZY_END);

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertStringContainsString('"'.$quantifier.'"', $violation->message);
    }

    #[Test]
    #[DataProvider('provideLazyQuantifiersSomethingFollows')]
    public function test_a_lazy_quantifier_something_follows_is_not_reported(string $pattern): void
    {
        $this->assertNull($this->violation($pattern, self::LAZY_END));
    }

    #[Test]
    #[DataProvider('provideSkippableLookarounds')]
    public function test_a_lookaround_the_match_may_skip_is_reported(string $pattern): void
    {
        $violation = $this->violation($pattern, self::ASSERTION);

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertStringContainsString('skip', $violation->message);
    }

    #[Test]
    #[DataProvider('provideRepeatedLookarounds')]
    public function test_a_repeated_lookaround_is_reported(string $pattern): void
    {
        $violation = $this->violation($pattern, self::ASSERTION);

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertStringContainsString('once', $violation->message);
    }

    #[Test]
    #[DataProvider('provideMeaningfulLookarounds')]
    public function test_a_lookaround_whose_quantifier_matters_is_not_reported(string $pattern): void
    {
        $this->assertNull($this->violation($pattern, self::ASSERTION));
    }

    /**
     * A verb and "\K" act on the match from the lookaround that holds them:
     * the match may skip it, and what it does matters still. Repeated once
     * or more, it is checked once, whatever it holds.
     */
    #[Test]
    #[DataProvider('provideLookaroundsThatHoldAControlItem')]
    public function test_a_lookaround_that_acts_on_the_match_is_not_said_to_constrain_nothing(string $pattern, string $edited, string $subject, bool $reported): void
    {
        // PHP 8.5 refuses "\K" in a lookaround.
        $this->requiresCompile($pattern);

        // Oracle, PCRE2 10.35 to 10.50: the edit the hint asks for reads the
        // subject as the pattern does where the finding is given.
        $this->assertSame($reported, self::placeOf($pattern, $subject) === self::placeOf($edited, $subject));
        $this->assertNotNull(self::placeOf($edited, $subject));

        $this->assertSame($reported, null !== $this->violation($pattern, self::ASSERTION), $pattern);
    }

    /**
     * A call that returns a group sets it as a capture written there does.
     */
    #[Test]
    public function test_a_lookaround_whose_call_returns_a_group_is_not_said_to_constrain_nothing(): void
    {
        // Oracle: a call that returns none leaves the group unset either way.
        $this->assertSame([null, null], [self::placeOf('/(?=(?1))?a(?:(a(b))){0}b\2/', 'abb'), self::placeOf('/a(?:(a(b))){0}b\2/', 'abb')]);
        $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?=(?1))?a(?:(a(b))){0}b\2/', self::ASSERTION));

        $this->requiresCompile('/(?=(?1(2)))?a(?:(a(b))){0}b\2/');

        // Oracle, PCRE2 10.50: "\2" reads the "b" the lookaround returned.
        $this->assertSame(['abb', 0], self::placeOf('/(?=(?1(2)))?a(?:(a(b))){0}b\2/', 'abb'));
        $this->assertNull(self::placeOf('/a(?:(a(b))){0}b\2/', 'abb'));
        $this->assertNull($this->violation('/(?=(?1(2)))?a(?:(a(b))){0}b\2/', self::ASSERTION));
    }

    /**
     * @return iterable<string, array{pattern: string, edited: string, subject: string, reported: bool}>
     */
    public static function provideLookaroundsThatHoldAControlItem(): iterable
    {
        yield 'a lookahead whose verb gives the match up' => ['pattern' => '/(?=(*COMMIT)b)?a/', 'edited' => '/a/', 'subject' => 'a', 'reported' => false];
        yield 'a lookahead that moves the start of the match' => ['pattern' => '/a(?=\K)?/', 'edited' => '/a/', 'subject' => 'a', 'reported' => false];
        yield 'a lookahead whose call moves the start of the match' => ['pattern' => '/(?=(?1))?ab(?:(a\K)){0}/', 'edited' => '/ab(?:(a\K)){0}/', 'subject' => 'ab', 'reported' => false];
        yield 'a lookahead whose call by name moves the start of the match' => ['pattern' => '/(?=(?&k))?ab(?(DEFINE)(?<k>a\K))/', 'edited' => '/ab(?(DEFINE)(?<k>a\K))/', 'subject' => 'ab', 'reported' => false];
        yield 'a lookahead that holds neither' => ['pattern' => '/(?=b)?a/', 'edited' => '/a/', 'subject' => 'a', 'reported' => true];
        yield 'a verb in a lookahead repeated once or more' => ['pattern' => '/(?=(*COMMIT)a)+a/', 'edited' => '/(?=(*COMMIT)a)a/', 'subject' => 'ba', 'reported' => true];
    }

    /**
     * A callout is called where the lookaround is tried. PHP gives PCRE2
     * nothing to call, and finds the same without the lookaround; another
     * host may stop the match there, and the rule says nothing of one.
     */
    #[Test]
    public function test_an_optional_lookaround_that_holds_a_callout_is_not_reported(): void
    {
        // Oracle: neither lookaround changes what PHP finds.
        foreach (['/(?=(?C1)b)?a/', '/(?=b)?a/', '/a/'] as $pattern) {
            $this->assertSame(['a', 0], self::placeOf($pattern, 'a'), $pattern);
        }

        $this->assertNull($this->violation('/(?=(?C1)b)?a/', self::ASSERTION));
        $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?=b)?a/', self::ASSERTION));
        // Checked once or more, it is checked once.
        $this->assertSame(['a', 0], self::placeOf('/(?=(?C1)a)+a/', 'a'));
        $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?=(?C1)a)+a/', self::ASSERTION));
    }

    /**
     * The group a call runs may hold the verb: "(*:m)" names the match PHP
     * gives, from the lookaround that calls it too.
     */
    #[Test]
    public function test_an_optional_lookaround_that_calls_a_group_with_a_verb_is_not_reported(): void
    {
        // Oracle: the mark goes with the lookaround.
        $this->assertSame(1, preg_match('/(?=(?1))?a(?:((*:m)a)){0}/', 'a', $matches));
        $this->assertSame(['a', 'MARK' => 'm'], $matches);
        $this->assertSame(1, preg_match('/a(?:((*:m)a)){0}/', 'a', $matches));
        $this->assertSame(['a'], $matches);
        // Without a verb, the two give the same.
        foreach (['/(?=(?1))?a(?:(a)){0}/', '/a(?:(a)){0}/'] as $pattern) {
            $this->assertSame(1, preg_match($pattern, 'a', $matches), $pattern);
            $this->assertSame(['a'], $matches, $pattern);
        }

        $this->assertNull($this->violation('/(?=(?1))?a(?:((*:m)a)){0}/', self::ASSERTION));
        $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?=(?1))?a(?:(a)){0}/', self::ASSERTION));
        // The lookaround that calls nothing.
        $this->assertSame(1, preg_match('/(?=b)?((*:m)a)/', 'a', $matches));
        $this->assertSame(['a', 'a', 'MARK' => 'm'], $matches);
        $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?=b)?((*:m)a)/', self::ASSERTION));
    }

    /**
     * @return iterable<string, array{pattern: string, quantifier: string}>
     */
    public static function provideLazyEnds(): iterable
    {
        yield 'star' => ['pattern' => '/a.*?/', 'quantifier' => '*?'];
        yield 'plus' => ['pattern' => '/a\d+?/', 'quantifier' => '+?'];
        yield 'range' => ['pattern' => '/a.{2,5}?/', 'quantifier' => '{2,5}?'];
        yield 'in a trailing group' => ['pattern' => '/(a.*?)/', 'quantifier' => '*?'];
        yield 'in the last branch' => ['pattern' => '/x|a.*?/', 'quantifier' => '*?'];
        yield 'in a branch of a trailing group' => ['pattern' => '/(?:a|b\w*?)/', 'quantifier' => '*?'];
        yield 'before a comment' => ['pattern' => '/a.*?(?#tail)/', 'quantifier' => '*?'];
        yield 'ungreedy flag' => ['pattern' => '/a.*/U', 'quantifier' => '*'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLazyQuantifiersSomethingFollows(): iterable
    {
        yield 'end anchor' => ['pattern' => '/a.*?$/'];
        yield 'literal' => ['pattern' => '/a.*?b/'];
        yield 'lookahead' => ['pattern' => '/a.*?(?=b)/'];
        yield 'word boundary' => ['pattern' => '/a.*?\b/'];
        yield 'repeated group' => ['pattern' => '/(a.*?)+/'];
        yield 'greedy' => ['pattern' => '/a.*/'];
        yield 'possessive' => ['pattern' => '/a.*+/'];
        yield 'inside a lookahead' => ['pattern' => '/(?=a.*?)b/'];
        yield 'fixed count' => ['pattern' => '/a{2}?/'];
        yield 'ungreedy flag makes it greedy' => ['pattern' => '/a.*?/U'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSkippableLookarounds(): iterable
    {
        yield 'optional lookahead' => ['pattern' => '/(?=a)?b/'];
        yield 'starred negative lookahead' => ['pattern' => '/(?!a)*b/'];
        yield 'optional lookbehind' => ['pattern' => '/(?<=a)?b/'];
        yield 'lazy optional' => ['pattern' => '/(?=a)??b/'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRepeatedLookarounds(): iterable
    {
        yield 'plus' => ['pattern' => '/(?<=a)+b/'];
        yield 'exact count' => ['pattern' => '/(?=a){2}b/'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideMeaningfulLookarounds(): iterable
    {
        yield 'plain lookahead' => ['pattern' => '/(?=a)b/'];
        yield 'optional lookahead that captures' => ['pattern' => '/(?=(a))?a/'];
        yield 'optional lookahead with a nested capture' => ['pattern' => '/(?=x(a))?x/'];
        yield 'zero count is another rule' => ['pattern' => '/(?=a){0}b/'];
        yield 'quantified group' => ['pattern' => '/(?:a)?b/'];
    }

    /**
     * A subroutine call runs the group again where something follows it:
     * that instance takes more than its minimum. The rule skips a node
     * inside a group a subroutine calls.
     *
     * @return iterable<string, array{pattern: string, subject: string, match: string}>
     */
    public static function provideLazyQuantifiersReenteredBySubroutine(): iterable
    {
        // The called instance takes "aaa" before the "x".
        yield 'numbered call before the group' => ['pattern' => '/(?1)x(a+?)/', 'subject' => 'aaaxa', 'match' => 'aaaxa'];
        yield 'named call before the group' => ['pattern' => '/(?&w)!(?<w>\w+?)/', 'subject' => 'abc!de', 'match' => 'abc!d'];
        // The call inside the first branch must reach the "y".
        yield 'call from another branch' => ['pattern' => '/(?:x(?1)y|(a+?))/', 'subject' => 'xaay', 'match' => 'xaay'];
    }

    #[Test]
    #[DataProvider('provideLazyQuantifiersReenteredBySubroutine')]
    public function test_a_lazy_quantifier_a_subroutine_reenters_is_not_reported(string $pattern, string $subject, string $match): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        $this->assertSame($match, $matches[0]);

        $this->assertNull($this->violation($pattern, self::LAZY_END));
    }

    /**
     * Inside a branch reset two groups share a number, and (?1) calls the
     * first of them.
     */
    #[Test]
    public function test_a_lazy_quantifier_in_the_branch_reset_group_a_call_reaches_is_not_reported(): void
    {
        // The called instance takes "aaa" before the "x".
        $this->assertSame(1, preg_match('/(?1)x(?|(a+?)|(b))/', 'aaaxa', $matches));
        $this->assertSame('aaaxa', $matches[0]);

        $this->assertNull($this->violation('/(?1)x(?|(a+?)|(b))/', self::LAZY_END));
    }

    #[Test]
    public function test_a_lazy_quantifier_in_the_branch_reset_group_no_call_reaches_is_still_reported(): void
    {
        // (?1) calls (b): "a+?" only runs at the end, at its minimum.
        $this->assertSame(1, preg_match('/(?1)x(?|(b)|(a+?))/', 'bxaaa', $matches));
        $this->assertSame('bxa', $matches[0]);
        $this->assertSame(0, preg_match('/(?1)x(?|(b)|(a+?))/', 'aaaxa'));

        $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?1)x(?|(b)|(a+?))/', self::LAZY_END));
    }

    /**
     * A pattern that recurses into itself is skipped whole.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRecursivePatterns(): iterable
    {
        yield 'recursion with (?R)' => ['pattern' => '/x(?R)y|a+?/'];
        yield 'recursion with (?0)' => ['pattern' => '/x(?0)y|a+?/'];
    }

    #[Test]
    #[DataProvider('provideRecursivePatterns')]
    public function test_a_lazy_quantifier_in_a_recursive_pattern_is_not_reported(string $pattern): void
    {
        // Both rows failed on the PCRE2 10.42 CI engines and pass on 10.44
        // and later: the oracle is replayed where 10.43 runs.
        $this->requiresPcre2('10.43', $pattern);

        // Oracle: the recursed instance of "a+?" takes "aa" to reach the "y".
        $this->assertSame(1, preg_match($pattern, 'xaay', $matches));
        $this->assertSame('xaay', $matches[0]);

        $this->assertNull($this->violation($pattern, self::LAZY_END));
    }

    /**
     * Deliberate loss of recall: here every instance of "b+?" does stop at
     * its minimum ("aabbb" matches "aabb"), so the report would be true, but
     * a recursive pattern is skipped whole rather than reasoned about.
     */
    #[Test]
    public function test_a_recursive_pattern_is_skipped_even_when_the_report_would_hold(): void
    {
        $this->assertSame(1, preg_match('/a(?R)?b+?/', 'aabbb', $matches));
        $this->assertSame('aabb', $matches[0]);

        $this->assertNull($this->violation('/a(?R)?b+?/', self::LAZY_END));
    }

    /**
     * A subroutine call elsewhere does not silence a trailing lazy
     * quantifier outside every called group.
     */
    #[Test]
    public function test_a_lazy_quantifier_outside_every_called_group_is_still_reported(): void
    {
        preg_match('/(?1)x(a+?)z|(b)c+?/', 'bccc', $matches);
        $this->assertSame('bc', $matches[0]);

        $violation = $this->violation('/(?1)x(a+?)z|(b)c+?/', self::LAZY_END);

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame('Lazy quantifier "+?" in "c+?" at offset 15 ends the pattern, so it always matches its minimum.', $violation->message);
    }

    /**
     * Under U a quantifier written greedy is lazy; the message says why.
     *
     * @return iterable<string, array{pattern: string, message: string}>
     */
    public static function provideLazyEndsUnderTheUFlag(): iterable
    {
        yield 'R escape under U and u' => [
            'pattern' => '/\R+/Uu',
            'message' => 'Quantifier "+" in "\R+" at offset 0 is lazy under the U flag and ends the pattern, so it always matches its minimum.',
        ];
        yield 'dot star under U' => [
            'pattern' => '/a.*/U',
            'message' => 'Quantifier "*" in ".*" at offset 1 is lazy under the U flag and ends the pattern, so it always matches its minimum.',
        ];
        yield 'inline U' => [
            'pattern' => '/(?U)a\d+/',
            'message' => 'Quantifier "+" in "\d+" at offset 5 is lazy under the U flag and ends the pattern, so it always matches its minimum.',
        ];
        yield 'explicit lazy keeps its message' => [
            'pattern' => '/a\d+?/',
            'message' => 'Lazy quantifier "+?" in "\d+?" at offset 1 ends the pattern, so it always matches its minimum.',
        ];
    }

    #[Test]
    #[DataProvider('provideLazyEndsUnderTheUFlag')]
    public function test_a_lazy_end_under_the_u_flag_says_the_flag_made_it_lazy(string $pattern, string $message): void
    {
        $violation = $this->violation($pattern, self::LAZY_END);

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame($message, $violation->message);
    }

    #[Test]
    public function test_the_engine_stops_a_quantifier_made_lazy_by_u_at_its_minimum(): void
    {
        preg_match('/\R+/Uu', "\n\n\n", $matches);
        $this->assertSame(["\n"], $matches);

        preg_match('/(?U)a\d+/', 'a123', $matches);
        $this->assertSame(['a1'], $matches);
    }

    /**
     * Where the match starts and what it is, or null without one.
     *
     * @return array{string, int}|null
     */
    private static function placeOf(string $pattern, string $subject): ?array
    {
        $found = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);
        self::assertNotFalse($found, $pattern);

        return 1 === $found ? $matches[0] : null;
    }

    private function violation(string $pattern, string $id): ?RuleViolation
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create()->parse($pattern));

        foreach ($issues as $violation) {
            if ($id === $violation->id) {
                return $violation;
            }
        }

        return null;
    }
}
