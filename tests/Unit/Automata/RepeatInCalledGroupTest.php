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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat possessive by what it compiles around it: whether
 * the repeat is written as a group, the brackets after it or around it,
 * whether a class is compiled as a class or as "\d". Inside a group a call
 * runs, its JIT then misses matches its interpreter finds, and in a pattern
 * that calls itself whole the interpreter too, from PCRE2 10.44 to 10.49. What the
 * pattern writes before such a group counts as well: "/(?:x){0}(a+b)c(?1)d/"
 * finds "abcabd" in "abcabcabd" with the JIT, "/(a+b)c(?1)d/" nothing. The
 * match solver reads neither: it proves alike to no other spelling a
 * pattern that repeats something but a call some number of times inside a
 * group a call runs.
 */
final class RepeatInCalledGroupTest extends TestCase
{
    use PcreGates;

    /**
     * @param string $subject one the two tell apart with the JIT
     */
    #[Test]
    #[DataProvider('provideRewritesOfARepeatWhereACallRuns')]
    public function test_a_rewrite_of_a_repeat_where_a_call_runs_is_never_proven(string $pattern, string $rewrite, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter finds a match of each in the subject.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($rewrite), $subject)], \sprintf('Oracle, interpreter: %s or %s finds nothing in "%s".', $pattern, $rewrite, $subject));

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: one finds a
        // match the other misses, or another one, with the JIT. A PHP of
        // its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($rewrite, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $rewrite, $subject));
        }

        $solver = new LanguageSolver();
        $this->assertNull($solver->runsOfEveryCall($pattern, $rewrite), 'No run proves the pair.');

        // A pattern that calls itself whole is refused for the call first.
        $refusal = self::refusal(static fn () => $solver->matchEquivalent($pattern, $rewrite));
        $this->assertInstanceOf(ComplexityException::class, $refusal, \sprintf('%s and %s are compared.', $pattern, $rewrite));
        $this->assertMatchesRegularExpression('/^(?:A pattern whose calls run a part that repeats something some number of times is proven alike to no other spelling|A call that may run its own group again)/', $refusal->getMessage());

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string}>
     */
    public static function provideRewritesOfARepeatWhereACallRuns(): iterable
    {
        yield 'a repeat written as a group' => ['pattern' => '/((?:a)+b)c(?1)d/', 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a group after a repeat' => ['pattern' => '/(a+(?:b))c(?1)d/', 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a group around a repeat' => ['pattern' => '/((?:a+)b)c(?1)d/', 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'an empty group after a repeat' => ['pattern' => '/(a+(?:)c)x(?1)d/', 'rewrite' => '/(a+c)x(?1)d/', 'subject' => 'acxacxacd'];
        yield 'an alternation after a repeat written as a class' => ['pattern' => '/(a+(?:b|c))x(?1)d/', 'rewrite' => '/(a+[bc])x(?1)d/', 'subject' => 'acxacxacd'];
        yield 'a class of digits written as \d' => ['pattern' => '/([0-9]+b)c(?1)d/', 'rewrite' => '/(\d+b)c(?1)d/', 'subject' => '1bc1bc1bd'];
        yield 'a repeat called by name' => ['pattern' => '/(?<n>(?:a)+b)c(?&n)d/', 'rewrite' => '/(?<n>a+b)c(?&n)d/', 'subject' => 'abcabcabd'];
        yield 'a group written out where the rewrite calls it' => ['pattern' => '/(a+b)c(a+b)d/', 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a call written out' => ['pattern' => '/(a+b)c(?1)d/', 'rewrite' => '/(a+b)c(a+b)d/', 'subject' => 'abcabcabd'];
        // The text before the group a call runs, the group itself alike.
        yield 'a repeat counted no time before the group' => ['pattern' => '/(?:x){0}(a+b)c(?1)d/', 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a repeat counted no time before a letter before the group' => ['pattern' => '/(?:x){0}a(a+b)c(?1)d/', 'rewrite' => '/a(a+b)c(?1)d/', 'subject' => 'aabcaabcaabd'];
        yield 'a lazy repeat written as a group before the group' => ['pattern' => '/a+?a+?(a*b)(?:b)?c\g<1>d/', 'rewrite' => '/(?:a)+?a+?(a*b)(?:b)?c\g<1>d/', 'subject' => 'aabcaaaabcabd'];
        yield 'an optional letter written as a group before a group called by name' => ['pattern' => '/\d*a?(?<n>a+b)(?:x){0}c\g<n>b?d/', 'rewrite' => '/\d*(?:a)?(?<n>a+b)(?:x){0}c\g<n>b?d/', 'subject' => 'aabcaaaabcabd'];
    }

    /**
     * In a pattern that calls itself whole, the interpreter, which the
     * match solver reads, makes "a*" possessive at the end of the pattern
     * from PCRE2 10.44 to 10.49, as if no call could run on after it; 10.50
     * leaves it as written (PCRE2#1034). The solver proves the pair on no
     * release.
     */
    #[Test]
    public function test_the_interpreter_reads_apart_a_repeat_written_as_a_group_where_the_pattern_calls_itself(): void
    {
        // Oracle, PCRE2 10.44 and 10.49: "(?:a)*" finds "xaa", "a*" the
        // empty string; 10.39 to 10.42 find the empty string with both, and
        // 10.50 "xaa" with both.
        $runtime = PcreTarget::runtime();
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern('/x(?R)a|(?:a)*/'), 'xaa', $group), preg_match(PcreInterpreter::pattern('/x(?R)a|a*/'), 'xaa', $bare)]);
        $this->assertSame([$runtime->pcreAtLeast('10.44') ? 'xaa' : '', $runtime->pcreAtLeast('10.50') ? 'xaa' : ''], [$group[0], $bare[0]]);

        // Oracle, PCRE2 10.39 to 10.49: the JIT finds the empty string with
        // "a*", "xaa" with "(?:a)*"; 10.50 "xaa" with both.
        if (self::runsTheJit()) {
            $this->assertSame($runtime->pcreAtLeast('10.50'), JitInAFreshProcess::matches('/x(?R)a|(?:a)*/', 'xaa') === JitInAFreshProcess::matches('/x(?R)a|a*/', 'xaa'));
        }

        $solver = new LanguageSolver();
        $this->assertNull($solver->runsOfEveryCall('/x(?R)a|(?:a)*/', '/x(?R)a|a*/'));

        // A pattern that calls itself whole is refused for the call first.
        $refusal = self::refusal(static fn () => $solver->matchEquivalent('/x(?R)a|(?:a)*/', '/x(?R)a|a*/'));
        $this->assertInstanceOf(ComplexityException::class, $refusal);
        $this->assertMatchesRegularExpression('/^(?:A pattern whose calls run a part that repeats something some number of times is proven alike to no other spelling|A call that may run its own group again)/', $refusal->getMessage());

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/x(?R)a|a*/');
    }

    /**
     * A repeat outside every group a call runs, one counted to a single
     * number, and a repeat of the call itself are read as before, and the
     * same pattern on both sides runs alike.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideRewritesProvenBesideACall')]
    public function test_a_rewrite_beside_a_call_is_proven_where_no_repeat_runs_some_number_of_times_inside_it(string $pattern, string $rewrite, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf($pattern, $subject), self::matchesOf($rewrite, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $rewrite, $subject));
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($rewrite), $subject), \sprintf('Oracle, interpreter: %s and %s differ on "%s".', $pattern, $rewrite, $subject));
        }
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($rewrite, $subjects[0]), \sprintf('Oracle, JIT: %s and %s differ on "%s".', $pattern, $rewrite, $subjects[0]));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'pcre_version' => '10.44']));
        $this->assertNotNull($solver->runsOfEveryCall($pattern, $rewrite));
        $this->assertTrue($solver->matchEquivalent($pattern, $rewrite)->isEquivalent);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subjects: non-empty-list<string>}>
     */
    public static function provideRewritesProvenBesideACall(): iterable
    {
        yield 'a repeat written as a group, outside the group a call runs' => ['pattern' => '/(?:a)+b(?1)(c)/', 'rewrite' => '/a+b(?1)(c)/', 'subjects' => ['abcc', 'aabcc', 'bcc', 'abc', 'xaabccd', '']];
        yield 'a group counted to one number, in the group a call runs' => ['pattern' => '/((?:a){2}b)c(?1)d/', 'rewrite' => '/(a{2}b)c(?1)d/', 'subjects' => ['aabcaabcaabd', 'aabcaabd', 'abcabd', 'aabcabd', '']];
        yield 'a call repeated in the group it runs' => ['pattern' => '/(x(?1)?y)(?:a)+b/', 'rewrite' => '/(x(?1)?y)a+b/', 'subjects' => ['xyaab', 'xxyyab', 'xyb', 'xxyab', '']];
        yield 'the same pattern on both sides' => ['pattern' => '/(a+b)c(?1)d/', 'rewrite' => '/(a+b)c(?1)d/', 'subjects' => ['abcabcabd', 'abcabd', '']];
    }

    /**
     * @return array<array-key, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }

    /**
     * The refusal the call ends on, or null where it ends on none.
     *
     * @param \Closure(): mixed $call
     */
    private static function refusal(\Closure $call): ?ComplexityException
    {
        try {
            $call();
        } catch (ComplexityException $refusal) {
            return $refusal;
        }

        return null;
    }
}
