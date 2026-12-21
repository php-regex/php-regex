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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat possessive by how the pattern writes what stands
 * around it, and inside a group a call runs its JIT then misses matches its
 * interpreter finds: "/(a+b)c(?1)d/" finds nothing in "abcabcabd" with the
 * JIT, where "/((?:a)+b)c(?1)d/" finds "abcabd". PCRE2 compiles such a
 * pattern by how the whole of it is written: "/(?:x){0}(a+b)c(?1)d/" finds
 * "abcabd" there too, the zero repeat standing outside the group. A pattern
 * whose calls run a group that repeats something some number of times, or
 * that calls itself whole, is rewritten nowhere; one whose calls run groups
 * that repeat nothing is rewritten as before.
 */
final class RepeatInCalledGroupTest extends TestCase
{
    use PcreGates;

    /**
     * @param string $subject one the pattern and the rewrite once offered tell apart with the JIT
     */
    #[Test]
    #[DataProvider('provideRepeatsWhereACallRuns')]
    public function test_a_group_a_call_runs_that_repeats_is_not_rewritten(string $pattern, string $former, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter finds a match of each in the subject.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($former), $subject)], \sprintf('Oracle, interpreter: %s or %s finds nothing in "%s".', $pattern, $former, $subject));

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49. A PHP of its
        // own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subject), \sprintf('Oracle, JIT: %s finds nothing in "%s".', $pattern, $subject));
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($former, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $former, $subject));
        }

        $optimizer = new Optimizer(RegexParser::create(['cache' => null]));
        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            $result = $optimizer->optimize($pattern, $options);

            $this->assertSame($pattern, $result->optimized);
            $this->assertSame([], $result->changes);
        }

        // Nor for a target of PCRE2 10.50, whose JIT reads such a group as
        // 10.49 does.
        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50']));
        $this->assertSame($pattern, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($former);
    }

    /**
     * @return iterable<string, array{pattern: string, former: string, subject: string}>
     */
    public static function provideRepeatsWhereACallRuns(): iterable
    {
        yield 'a repeat written as a group' => ['pattern' => '/((?:a)+b)c(?1)d/', 'former' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a group after a repeat' => ['pattern' => '/(a+(?:b))c(?1)d/', 'former' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'an alternation of letters after a repeat' => ['pattern' => '/(a+(?:b|c))x(?1)d/', 'former' => '/(a+[bc])x(?1)d/', 'subject' => 'acxacxacd'];
        yield 'a class of digits' => ['pattern' => '/([0-9]+b)c(?1)d/', 'former' => '/(\d+b)c(?1)d/', 'subject' => '1bc1bc1bd'];
    }

    /**
     * In a pattern that calls itself whole, PCRE2 10.39 to 10.49 make a
     * repeat at its end possessive with the JIT: "~x(?R)a|a*~" finds the
     * empty string in "xaa", where "~x(?R)a|(?:a)*~" finds "xaa". 10.50
     * leaves the repeat as written (PCRE2#1034), and both find "xaa". The
     * pattern is rewritten for a target of 10.50 alone, where the options
     * do not ask the automata, which read no call of the whole pattern.
     */
    #[Test]
    public function test_a_repeat_at_the_end_of_a_pattern_that_calls_itself_whole_is_rewritten_from_pcre2_10_50(): void
    {
        $pattern = '/x(?R)a|(?:a)*/';
        $former = '/x(?R)a|a*/';

        // Oracle, PCRE2 10.39 to 10.50: the interpreter finds a match of
        // each in "xaa".
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), 'xaa'), preg_match(PcreInterpreter::pattern($former), 'xaa')]);

        // Oracle, PCRE2 10.39 to 10.49: apart with the JIT; 10.50: alike.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, 'xaa'));
            $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.50'), JitInAFreshProcess::matches($pattern, 'xaa') === JitInAFreshProcess::matches($former, 'xaa'));
        }

        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.49']));
        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            $result = $optimizer->optimize($pattern, $options);

            $this->assertSame($pattern, $result->optimized);
            $this->assertSame([], $result->changes);
        }

        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50']));
        $this->assertSame($pattern, $optimizer->optimize($pattern)->optimized);
        $this->assertSame($former, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($former);
    }

    /**
     * Nor is what stands outside the group, under any options.
     *
     * @param string $subject one the pattern and the rewrite once offered tell apart with the JIT
     */
    #[Test]
    #[DataProvider('provideRewritesOutsideAGroupACallRunsThatRepeats')]
    public function test_what_stands_outside_a_group_a_call_runs_that_repeats_is_not_rewritten(string $pattern, OptimizerOptions $options, string $former, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49.
        $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($former), $subject), \sprintf('Oracle, interpreter: %s and %s differ on "%s".', $pattern, $former, $subject));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($former, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $former, $subject));
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, $options);

        $this->assertSame($pattern, $result->optimized);
        $this->assertSame([], $result->changes);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($former);
    }

    /**
     * @return iterable<string, array{pattern: string, options: OptimizerOptions, former: string, subject: string}>
     */
    public static function provideRewritesOutsideAGroupACallRunsThatRepeats(): iterable
    {
        yield 'a zero repeat before the group' => ['pattern' => '/(?:x){0}(a+b)c(?1)d/', 'options' => new OptimizerOptions(), 'former' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'the same, unchecked' => ['pattern' => '/(?:x){0}(a+b)c(?1)d/', 'options' => new OptimizerOptions(verifyWithAutomata: false), 'former' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a zero repeat before a letter before the group' => ['pattern' => '/(?:x){0}a(a+b)c(?1)d/', 'options' => new OptimizerOptions(), 'former' => '/a(a+b)c(?1)d/', 'subject' => 'aabcaabcaabd'];
        yield 'a zero repeat after a repeat, caseless' => ['pattern' => '/a*(?:x){0}(a*b)c(?1)d/i', 'options' => new OptimizerOptions(), 'former' => '/a*(a*b)c(?1)d/i', 'subject' => 'abcabcabd'];
        yield 'an alternation factorized before the group' => ['pattern' => '/(?:a?[abcd](?:ab|a))(a*b)c(?1)d/i', 'options' => new OptimizerOptions(factorize: true, minQuantifierCount: 2), 'former' => '/(?:a?[a-d](?:a(?:b)?))(a*b)c(?1)d/i', 'subject' => 'aabcaabcaabd'];
        yield 'a repeat made possessive before the group' => ['pattern' => '/(?:b+(?i)a(?:b)?|a*a)(a+?b)c(?1)d/', 'options' => new OptimizerOptions(possessive: true), 'former' => '/(?:b++(?i)ab?|a*a)(a+?b)c(?1)d/', 'subject' => 'aabcaabcaabd'];
    }

    /**
     * What stands outside every group a call runs is rewritten as before
     * where those groups repeat nothing, or repeat it a fixed count.
     *
     * @param non-empty-list<string> $subjects
     * @param list<string>           $changes
     */
    #[Test]
    #[DataProvider('provideRewritesOutsideTheGroupsACallRuns')]
    public function test_what_stands_outside_the_groups_a_call_runs_is_rewritten(string $pattern, string $optimized, array $subjects, array $changes): void
    {
        // Oracle, PCRE2 10.49.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf($pattern, $subject), self::matchesOf($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $optimized, $subject));
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($optimized), $subject), \sprintf('Oracle, interpreter: %s and %s differ on "%s".', $pattern, $optimized, $subject));
        }
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($optimized, $subjects[0]), \sprintf('Oracle, JIT: %s and %s differ on "%s".', $pattern, $optimized, $subjects[0]));
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern);

        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($changes, $result->changes);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, subjects: non-empty-list<string>, changes: list<string>}>
     */
    public static function provideRewritesOutsideTheGroupsACallRuns(): iterable
    {
        yield 'a repeat written as a group before a call' => ['pattern' => '/(?:a)+b(?1)(c)/', 'optimized' => '/a+b(?1)(c)/', 'subjects' => ['abcc', 'aabcc', 'bcc', 'abc', ''], 'changes' => ['Removed a group that changes nothing.']];
        yield 'the same before a group a call runs that repeats a fixed count' => ['pattern' => '/(?:a)+b(?1)(c{2}d)/', 'optimized' => '/a+b(?1)(c{2}d)/', 'subjects' => ['abccdccd', 'aabccdccd', 'bccdccd', 'abccd', ''], 'changes' => ['Removed a group that changes nothing.']];
    }

    /**
     * @return array<array-key, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
