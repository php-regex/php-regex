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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 compiles a pattern whose calls run a part that repeats something by
 * how the whole pattern is written, and its JIT then misses matches its
 * interpreter finds: "/(a+(?:x){0}b)c(?1)d/" finds "abcabd" in "abcabcabd"
 * with the JIT, where "/(a+b)c(?1)d/" finds nothing, and so does
 * "/(?:x){0}(a+b)c(?1)d/", the zero repeat standing outside the part the
 * call runs. In such a pattern a rule offers no rewrite as matching what
 * the pattern matches.
 */
final class RewriteWhereACallRunsARepeatTest extends TestCase
{
    use PcreGates;

    /**
     * @param array<string, bool> $rules   the rules the linter runs beside the defaults
     * @param string              $subject one the two tell apart with the JIT
     */
    #[Test]
    #[DataProvider('provideRewritesTheJitReadsOtherwise')]
    public function test_a_rewrite_the_jit_reads_otherwise_where_a_call_runs_a_repeat_is_not_reported(string $pattern, string $id, array $rules, string $rewrite, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter finds a match of each in the subject.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($rewrite), $subject)], \sprintf('Oracle, interpreter: %s or %s finds nothing in "%s".', $pattern, $rewrite, $subject));

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49. A PHP of its
        // own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($rewrite, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $rewrite, $subject));
        }

        $this->assertSame([], self::findings($pattern, $id, $rules));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, rules: array<string, bool>, rewrite: string, subject: string}>
     */
    public static function provideRewritesTheJitReadsOtherwise(): iterable
    {
        yield 'a zero repeat in the part a call runs' => ['pattern' => '/(a+(?:x){0}b)c(?1)d/', 'id' => 'regex.lint.quantifier.zero', 'rules' => [], 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a zero repeat before the part a call runs' => ['pattern' => '/(?:x){0}(a+b)c(?1)d/', 'id' => 'regex.lint.quantifier.zero', 'rules' => [], 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a zero repeat in a group called by name' => ['pattern' => '/(?<n>a+(?:x){0}b)c(?&n)d/', 'id' => 'regex.lint.quantifier.zero', 'rules' => [], 'rewrite' => '/(?<n>a+b)c(?&n)d/', 'subject' => 'abcabcabd'];
        yield 'an optional assertion in the part a call runs' => ['pattern' => '/(a+(?=a)?b)c(?1)d/', 'id' => 'regex.lint.quantifier.assertion', 'rules' => [], 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'an optional assertion before the part a call runs' => ['pattern' => '/(?=a)?(a+b)c(?1)d/', 'id' => 'regex.lint.quantifier.assertion', 'rules' => [], 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'two repeats of one character in the part a call runs' => ['pattern' => '/(a*a+b)c(?1)d/', 'id' => 'regex.lint.quantifier.concatenation', 'rules' => [], 'rewrite' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a dot or a newline in the part a call runs' => ['pattern' => '/(a++(?:.|\n))c(?1)d/', 'id' => 'regex.lint.alternation.dotNewline', 'rules' => [], 'rewrite' => '/(a++[\s\S])c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a lazy repeat before the part a call runs' => ['pattern' => '/b*?(a*b)c(?1)d/', 'id' => 'regex.lint.quantifier.uselessLazy', 'rules' => ['quantifier.uselessLazy' => true], 'rewrite' => '/b*(a*b)c(?1)d/', 'subject' => 'abcabcabd'];
    }

    /**
     * In a pattern that calls itself whole, PCRE2 up to 10.49 makes a repeat
     * at its end possessive with the JIT: "/x(?R)c|a[a-c]+/" and
     * "/x(?R)c|a[a-c]+(?:b)?/" write differently on "xaaca". From 10.50 the
     * repeat is left as written (PCRE2#1034), and both write the same. The
     * rewrite is offered for a target of 10.50, and not for an older one.
     */
    #[Test]
    public function test_a_rewrite_at_the_end_of_a_pattern_that_calls_itself_whole_is_reported_from_pcre2_10_50(): void
    {
        $pattern = '/x(?R)c|a[a-c]+(?:b)?/';
        $rewrite = '/x(?R)c|a[a-c]+/';
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), 'xaaca'), preg_match(PcreInterpreter::pattern($rewrite), 'xaaca')], 'Oracle, interpreter: each finds a match.');

        if (self::runsTheJit()) {
            if (PcreTarget::runtime()->pcreAtLeast('10.50')) {
                $this->assertSame(JitInAFreshProcess::matches($pattern, 'xaaca'), JitInAFreshProcess::matches($rewrite, 'xaaca'), 'Oracle, JIT of PCRE2 10.50: the two write the same.');
            } else {
                $this->assertNotSame(JitInAFreshProcess::matches($pattern, 'xaaca'), JitInAFreshProcess::matches($rewrite, 'xaaca'), 'Oracle, JIT up to PCRE2 10.49: the two write the same.');
            }
        }

        $this->assertSame([], self::findings($pattern, 'regex.lint.quantifier.concatenation', [], new PcreTarget(80400, '10.49')));
        $this->assertCount(1, self::findings($pattern, 'regex.lint.quantifier.concatenation', [], new PcreTarget(80400, '10.50')));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * A repeat of what may match nothing is still reported there, without
     * the rewrite; so is an empty alternative, without the quantifier the
     * hint would write.
     *
     * @param array<string, bool> $rules   the rules the linter runs beside the defaults
     * @param string              $subject one the two tell apart with the JIT
     */
    #[Test]
    #[DataProvider('provideFindingsWithoutTheirRewrite')]
    public function test_a_finding_where_a_call_runs_a_repeat_comes_without_its_rewrite(string $pattern, string $id, array $rules, string $rewrite, string $subject, string $message): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter finds a match of each in the subject.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($rewrite), $subject)], \sprintf('Oracle, interpreter: %s or %s finds nothing in "%s".', $pattern, $rewrite, $subject));

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49. A PHP of its
        // own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($rewrite, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $rewrite, $subject));
        }

        $this->assertSame([[$message, null]], self::findings($pattern, $id, $rules));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, rules: array<string, bool>, rewrite: string, subject: string, message: string}>
     */
    public static function provideFindingsWithoutTheirRewrite(): iterable
    {
        yield 'a repeat of a repeat in the part a call runs' => ['pattern' => '/((?:a*)+b)c(?1)d/', 'id' => 'regex.lint.quantifier.emptyRepeat', 'rules' => ['quantifier.nested' => false], 'rewrite' => '/(a*b)c(?1)d/', 'subject' => 'abcabcabd', 'message' => 'Quantifier "+" in "(?:a*)+" at offset 1 repeats an item that can match the empty string: an empty iteration matches nothing more.'];
        yield 'a repeat of a repeat before the part a call runs' => ['pattern' => '/(?:a*)+(a+b)c(?1)d/', 'id' => 'regex.lint.quantifier.emptyRepeat', 'rules' => ['quantifier.nested' => false], 'rewrite' => '/a*(a+b)c(?1)d/', 'subject' => 'abcabcabd', 'message' => 'Quantifier "+" in "(?:a*)+" at offset 0 repeats an item that can match the empty string: an empty iteration matches nothing more.'];
        yield 'an empty alternative before the part a call runs' => ['pattern' => '/(?:a*(?:b|)a)(a++b)c(?1)d/', 'id' => 'regex.lint.alternation.empty', 'rules' => [], 'rewrite' => '/(?:a*(?:b)?a)(a++b)c(?1)d/', 'subject' => 'aabcaabcaabd', 'message' => 'Alternation in group "(?:b|)" has an empty alternative at offset 10.'];
    }

    /**
     * Where the part a call runs repeats nothing, or where no call runs
     * the pattern, each rewrite is offered as before.
     *
     * @param array<string, bool>    $rules    the rules the linter runs beside the defaults
     * @param non-empty-list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideRewritesWhereNoCallRunsARepeat')]
    public function test_a_rewrite_where_no_call_runs_a_repeat_is_reported(string $pattern, string $id, array $rules, string $rewrite, array $subjects, string $hint): void
    {
        // Oracle, PCRE2 10.39, 10.44 and 10.49.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf($pattern, $subject), self::matchesOf($rewrite, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $rewrite, $subject));
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($rewrite), $subject), \sprintf('Oracle, interpreter: %s and %s differ on "%s".', $pattern, $rewrite, $subject));
        }
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($rewrite, $subjects[0]), \sprintf('Oracle, JIT: %s and %s differ on "%s".', $pattern, $rewrite, $subjects[0]));
        }

        // The JIT of 10.35 to 10.40 may misread the rewrite of two repeats of
        // one character: the rule is silent there.
        $this->assertSame([$hint], array_column(self::findings($pattern, $id, $rules, new PcreTarget(\PHP_VERSION_ID, '10.44')), 1));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, rules: array<string, bool>, rewrite: string, subjects: non-empty-list<string>, hint: string}>
     */
    public static function provideRewritesWhereNoCallRunsARepeat(): iterable
    {
        yield 'a zero repeat in a part a call runs that repeats nothing' => ['pattern' => '/(b(?:x){0}c)x(?1)d/', 'id' => 'regex.lint.quantifier.zero', 'rules' => [], 'rewrite' => '/(bc)x(?1)d/', 'subjects' => ['bcxbcxbcd', 'bcxbcd', 'bcd', ''], 'hint' => 'Remove the quantified element or replace it with an empty pattern.'];
        yield 'a zero repeat before a part a call runs that repeats nothing' => ['pattern' => '/a+(?:x){0}b(c)x(?1)/', 'id' => 'regex.lint.quantifier.zero', 'rules' => [], 'rewrite' => '/a+b(c)x(?1)/', 'subjects' => ['aabcxc', 'abcxcabcxc', 'bcxc', ''], 'hint' => 'Remove the quantified element or replace it with an empty pattern.'];
        yield 'an optional assertion beside a call' => ['pattern' => '/a+(?=a)?b(c)x(?1)/', 'id' => 'regex.lint.quantifier.assertion', 'rules' => [], 'rewrite' => '/a+b(c)x(?1)/', 'subjects' => ['aabcxc', 'abcxcabcxc', 'bcxc', ''], 'hint' => 'Remove the quantifier to require the assertion, or remove the assertion.'];
        yield 'two repeats of one character beside a call' => ['pattern' => '/a*a+b(c)x(?1)/', 'id' => 'regex.lint.quantifier.concatenation', 'rules' => [], 'rewrite' => '/a+b(c)x(?1)/', 'subjects' => ['aabcxc', 'abcxcabcxc', 'bcxc', ''], 'hint' => 'The first quantifier can match zero times already: consider dropping the whole quantified term.'];
        yield 'a dot or a newline beside a call' => ['pattern' => '/a++(?:.|\n)(c)x(?1)/', 'id' => 'regex.lint.alternation.dotNewline', 'rules' => [], 'rewrite' => '/a++[\s\S](c)x(?1)/', 'subjects' => ['aabcxc', "aa\ncxc", 'acxc', ''], 'hint' => 'Use the "s" (PCRE_DOTALL) flag to make "." match newlines, or use [\s\S] instead of (.|\n).'];
        yield 'a lazy repeat before a part a call runs that repeats nothing' => ['pattern' => '/b*?(ab)c(?1)d/', 'id' => 'regex.lint.quantifier.uselessLazy', 'rules' => ['quantifier.uselessLazy' => true], 'rewrite' => '/b*(ab)c(?1)d/', 'subjects' => ['babcabd', 'abcabcabd', 'bbabcabd', ''], 'hint' => 'Drop the "?".'];
        yield 'a repeat of a repeat beside a call' => ['pattern' => '/(?:a*)+b(c)x(?1)/', 'id' => 'regex.lint.quantifier.emptyRepeat', 'rules' => ['quantifier.nested' => false], 'rewrite' => '/a*b(c)x(?1)/', 'subjects' => ['aabcxc', 'abcxcabcxc', 'bcxc', ''], 'hint' => 'Write "a*" instead.'];
        yield 'an empty alternative beside a call' => ['pattern' => '/(?:a*(?:b|)a)(c)x(?1)/', 'id' => 'regex.lint.alternation.empty', 'rules' => [], 'rewrite' => '/(?:a*(?:b)?a)(c)x(?1)/', 'subjects' => ['aacxc', 'abacxc', 'cxc', ''], 'hint' => 'Use a quantifier (e.g., "?") if the empty string should be allowed.'];
    }

    /**
     * The message and the hint of each finding of the rule.
     *
     * @param array<string, bool> $rules
     *
     * @return list<array{string, string|null}>
     */
    private static function findings(string $pattern, string $id, array $rules, ?PcreTarget $target = null): array
    {
        $findings = [];
        foreach ((new PatternLinter($target, $rules))->analyze(Regex::create(['cache' => null])->parse($pattern)) as $violation) {
            if ($id === $violation->id) {
                $findings[] = [$violation->message, $violation->hint];
            }
        }

        return $findings;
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
