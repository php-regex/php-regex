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

use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.48 and 10.49 reads the bounds of a back reference
 * repeated possessively with a count range, as "\1{2,}+", from the wrong
 * place, and leaves out the room for its count where the bytes it reads
 * happen to be equal: it then writes past its memory (advisory
 * GHSA-q9x7-hgmq-fm6m, fixed in 10.50). 10.48 is the first release that
 * compiles such a repeat in place (PcreFeature::PossessiveReferenceRepeatedInPlace).
 * The interpreter is safe.
 *
 * Oracle: PHP 8.4.29 linked to PCRE2 10.44, 10.47, 10.48 and 10.49 built
 * with the JIT, each pattern run on its subject by a PHP of its own with
 * the JIT on, then in the interpreter: on 10.48 and 10.49 "preg_match()"
 * returns false with the warning "Get subpatterns list failed" where the
 * interpreter matches; on 10.44 and 10.47 both match.
 */
final class JitBackrefRangeRuleTest extends TestCase
{
    use PcreGates;

    private const RULE = 'regex.lint.compat.jitBackrefRange';

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideShapesTheJitAnswersWrongly(): iterable
    {
        yield 'a caseless reference, from two' => ['pattern' => '/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u', 'subject' => "aaa\0a"];
        yield 'the match further on' => ['pattern' => '/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u', 'subject' => "xyzaaaaaa\0a"];
        yield 'a name two groups share' => ['pattern' => '/(*NO_START_OPT)(?i)(?:(?<n>a+)|(?<n>b+))\k<n>{2,}+\x00a/uJ', 'subject' => "bbb\0a"];
    }

    #[Test]
    #[DataProvider('provideShapesTheJitAnswersWrongly')]
    public function test_a_reference_the_jit_of_pcre2_10_49_answers_wrongly_on_is_a_warning(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match(self::interpreted($pattern), $subject), 'Oracle: the interpreter matches.');
        if (self::misreadHere()) {
            $this->assertFalse(JitInAFreshProcess::returned($pattern, $subject), 'Oracle: the JIT gives no answer on '.$pattern.'.');
        } elseif (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::returned($pattern, $subject), 'Oracle: the JIT matches on '.$pattern.'.');
        }

        $issues = self::issues($pattern, '10.49');

        $this->assertCount(1, $issues, $pattern);
        $this->assertSame(LintSeverity::Warning, $issues[0]->severity);
        $this->assertStringContainsString('GHSA-q9x7-hgmq-fm6m', $issues[0]->message);
        $this->assertCount(0, self::issues($pattern, '10.50'), $pattern);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * On a subject the pattern does not match, the JIT of 10.48 and 10.49
     * brings PHP down on these: from two without an upper bound before
     * "\0", and from one to two before "\x02", the bytes it reads in place
     * of the bounds then being equal.
     *
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideShapesTheJitCrashesOn(): iterable
    {
        yield 'from two, before a nul' => ['pattern' => '/(*NO_START_OPT)(a+)\1{2,}+\x00a/iu', 'subject' => 'aaab'];
        yield 'from one to two, before a "\x02"' => ['pattern' => '/(*NO_START_OPT)(a+)\1{1,2}+\x02a/iu', 'subject' => 'aaab'];
    }

    #[Test]
    #[DataProvider('provideShapesTheJitCrashesOn')]
    public function test_a_reference_the_jit_of_pcre2_10_49_crashes_on_is_a_warning(string $pattern, string $subject): void
    {
        $this->assertSame(0, preg_match(self::interpreted($pattern), $subject), 'Oracle: the interpreter finds no match.');
        if (self::misreadHere()) {
            $this->assertFalse(JitInAFreshProcess::answers($pattern, $subject), 'Oracle: the JIT brings PHP down on '.$pattern.'.');
        } elseif (self::runsTheJit()) {
            $this->assertSame(0, JitInAFreshProcess::returned($pattern, $subject), 'Oracle: the JIT finds no match on '.$pattern.'.');
        }

        $this->assertCount(1, self::issues($pattern, '10.48'), $pattern);
        $this->assertCount(1, self::issues($pattern, '10.49'), $pattern);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * The rule reads wider than the JIT misreads: whether the room for the
     * count goes depends on the compiled bytes after the repeat, which
     * the linter does not write. Every count range with two different
     * bounds on a back reference is reported, by number, by name, or
     * relative, under any options.
     *
     * @return iterable<string, array{pattern: string, quantifier: string}>
     */
    public static function provideRangesOnAReference(): iterable
    {
        yield 'from two, without an upper bound' => ['pattern' => '/(a+)\1{2,}+b/', 'quantifier' => '{2,}'];
        yield 'from three' => ['pattern' => '/(a+)\1{3,}+b/', 'quantifier' => '{3,}'];
        yield 'two bounds' => ['pattern' => '/(a+)\1{2,5}+b/', 'quantifier' => '{2,5}'];
        yield 'from zero to two' => ['pattern' => '/(a+)\1{0,2}+b/', 'quantifier' => '{0,2}'];
        yield 'from one to three' => ['pattern' => '/(a+)\1{1,3}+b/', 'quantifier' => '{1,3}'];
        yield 'by name' => ['pattern' => '/(?<n>a+)\k<n>{2,}+b/', 'quantifier' => '{2,}'];
        yield 'relative' => ['pattern' => '/(a+)\g{-1}{2,}+b/', 'quantifier' => '{2,}'];
        yield 'caseless' => ['pattern' => '/(a+)\1{2,}+b/i', 'quantifier' => '{2,}'];
    }

    #[Test]
    #[DataProvider('provideRangesOnAReference')]
    public function test_a_count_range_on_a_reference_is_reported(string $pattern, string $quantifier): void
    {
        // Oracle: each compiles, and the interpreter answers.
        $this->assertNotFalse(preg_match(self::interpreted($pattern), 'aaaab'), $pattern);

        $issues = self::issues($pattern, '10.48');

        $this->assertCount(1, $issues, $pattern);
        $this->assertStringContainsString('repeated with "'.$quantifier.'+"', $issues[0]->message);
    }

    /**
     * A repeat PCRE2 compiles to another code, "*+", "++", "?+" and the
     * same counts in braces, one of a single count, a greedy or a lazy
     * range, a range on a group around the reference or on a class, and a
     * pattern that turns the JIT off: none needs the room the JIT leaves
     * out.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRepeatsThatNeedNoCount(): iterable
    {
        yield 'a star' => ['pattern' => '/(a+)\1*+b/'];
        yield 'a plus' => ['pattern' => '/(a+)\1++b/'];
        yield 'a question mark' => ['pattern' => '/(a+)\1?+b/'];
        yield 'from zero, without an upper bound' => ['pattern' => '/(a+)\1{0,}+b/'];
        yield 'from one, without an upper bound' => ['pattern' => '/(a+)\1{1,}+b/'];
        yield 'from zero to one' => ['pattern' => '/(a+)\1{0,1}+b/'];
        yield 'a single count' => ['pattern' => '/(a+)\1{2}+b/'];
        yield 'the same count twice' => ['pattern' => '/(a+)\1{3,3}+b/'];
        yield 'a greedy range' => ['pattern' => '/(a+)\1{2,}b/'];
        yield 'a lazy range' => ['pattern' => '/(a+)\1{2,}?b/'];
        yield 'a group around the reference' => ['pattern' => '/(a+)(?:\1){2,}+b/'];
        yield 'a class' => ['pattern' => '/(a+)[a]{2,}+b/'];
        yield 'the JIT turned off' => ['pattern' => '/(*NO_JIT)(a+)\1{2,}+b/'];
    }

    #[Test]
    #[DataProvider('provideRepeatsThatNeedNoCount')]
    public function test_a_repeat_that_needs_no_count_is_not_reported(string $pattern): void
    {
        $this->assertNotFalse(preg_match(self::interpreted($pattern), 'aaaab'), $pattern);

        $this->assertSame([], self::issues($pattern, '10.49'));
    }

    /**
     * From 10.48, which compiles a possessive count on a reference in
     * place, through 10.49; 10.50 carries the fix. Measured on 10.44,
     * 10.47, 10.48 and 10.49.
     *
     * @return iterable<string, array{release: string, reported: bool}>
     */
    public static function provideReleases(): iterable
    {
        yield 'PCRE2 10.47' => ['release' => '10.47', 'reported' => false];
        yield 'PCRE2 10.48' => ['release' => '10.48', 'reported' => true];
        yield 'PCRE2 10.49' => ['release' => '10.49', 'reported' => true];
        yield 'PCRE2 10.50' => ['release' => '10.50', 'reported' => false];
    }

    #[Test]
    #[DataProvider('provideReleases')]
    public function test_the_target_says_whether_its_jit_misreads(string $release, bool $reported): void
    {
        $pattern = '/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u';
        $this->assertSame(1, preg_match(self::interpreted($pattern), "aaa\0a"), 'Oracle: the interpreter matches.');
        $target = new PcreTarget(80400, $release);
        $this->assertSame($reported, $target->supports(PcreFeature::PossessiveReferenceRepeatedInPlace) && !$target->supports(PcreFeature::JitSizesAPossessiveReferenceRange));

        $this->assertCount($reported ? 1 : 0, self::issues($pattern, $release));
    }

    #[Test]
    public function test_the_finding_names_the_reference_the_count_and_the_way_out(): void
    {
        $pattern = '/x(a+)\1{2,}+b/';
        $this->assertSame(1, preg_match(self::interpreted($pattern), 'xaaab'), 'Oracle: the interpreter matches.');

        $issues = self::issues($pattern, '10.49');

        $this->assertCount(1, $issues);
        $this->assertSame(
            'Back reference "\1" repeated with "{2,}+" at offset 5: the JIT of PCRE2 10.49 may leave out the room for its count and write past its memory, so that preg_match() returns false, with the warning "Get subpatterns list failed", where the pattern matches, or PHP crashes (advisory GHSA-q9x7-hgmq-fm6m, fixed in PCRE2 10.50).',
            $issues[0]->message,
        );
        $this->assertSame('Start the pattern with "(*NO_JIT)", which keeps its matches.', $issues[0]->hint);
        $this->assertSame([5, 12], [$issues[0]->offset, $issues[0]->end]);
    }

    /**
     * Whether the running engine is one whose JIT misreads the rows: PCRE2
     * 10.48 or 10.49, the JIT on.
     */
    private static function misreadHere(): bool
    {
        return (str_starts_with(\PCRE_VERSION, '10.48 ') || str_starts_with(\PCRE_VERSION, '10.49 ')) && self::runsTheJit();
    }

    private static function interpreted(string $pattern): string
    {
        return '/(*NO_JIT)'.substr($pattern, 1);
    }

    /**
     * @return list<RuleViolation>
     */
    private static function issues(string $pattern, string $release): array
    {
        $linter = new PatternLinter(new PcreTarget(80400, $release));

        return array_values(array_filter(
            $linter->analyze(RegexParser::create(['cache' => null, 'pcre_version' => $release])->parse($pattern)),
            static fn (RuleViolation $issue): bool => self::RULE === $issue->id,
        ));
    }
}
