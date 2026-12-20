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
use PHPRegex\Linter\Rule\GroupIndex;
use PHPRegex\Linter\Rule\JitCrashRule;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Linter\Rule\PatternInfo;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.47 to 10.49 writes out of bounds on a capturing group
 * repeated possessively without an upper bound that holds a call returning
 * that group (advisory GHSA-xp6h-2mfg-88g9, fixed in 10.50 by
 * PCRE2Project/pcre2@b8457cc); the interpreter is safe. The rule reports
 * the shapes the JIT of 10.49 was seen to crash on, and only those.
 *
 * Oracle: PHP 8.4.29, PCRE2 10.49, each pattern run on its subject by a
 * PHP of its own with the JIT on, then in the interpreter here.
 */
final class JitCrashRuleTest extends TestCase
{
    use PcreGates;

    private const RULE = 'regex.lint.compat.jitCrash';

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideShapesTheJitCrashesOn(): iterable
    {
        yield 'a recursion returning the group around it, star' => ['pattern' => '/(a(?R(1)))*+b/', 'subject' => 'aaab'];
        yield 'a recursion returning a named group by its name' => ['pattern' => '/(?<n>a(?R(<n>)))*+b/', 'subject' => 'aaab'];
        yield 'the name quoted' => ['pattern' => "/(?<n>a(?R('n')))*+b/", 'subject' => 'aaab'];
        yield 'a call returning the group around it, plus' => ['pattern' => '/(?:(a)((?1(2)))++X|k)/', 'subject' => 'aak'];
        yield 'a call by name returning a named group' => ['pattern' => '/(?:(?<m>a)(?<n>(?&m(<n>)))++X|k)/', 'subject' => 'aak'];
        yield 'braces from one, without an upper bound' => ['pattern' => '/(?:(a)((?1(2))){1,}+X|k)/', 'subject' => 'aak'];
        yield 'braces from zero, without an upper bound' => ['pattern' => '/(a(?R(1))){0,}+b/', 'subject' => 'aaab'];
        yield 'the call in a group inside' => ['pattern' => '/(?:(a)((?:(?1(2))))++X|k)/', 'subject' => 'aak'];
        yield 'the call in a lookahead inside' => ['pattern' => '/(?:(a)((?=(?1(2)))a)++X|k)/', 'subject' => 'aak'];
        yield 'the call in an alternative' => ['pattern' => '/(?:(a)(x|(?1(2)))++X|k)/', 'subject' => 'aak'];
        yield 'the call returning another group too' => ['pattern' => '/(?:(a)((?1(1,2)))++X|k)/', 'subject' => 'aak'];
        yield 'the call inside a group the outer one holds' => ['pattern' => '/((a(?R(1)))*)*+b/', 'subject' => 'aaab'];
        yield 'a name two groups share' => ['pattern' => '/(?J)(?<n>a(?R(<n>)))*+(?<n>x)?b/', 'subject' => 'aaab'];
    }

    #[Test]
    #[DataProvider('provideShapesTheJitCrashesOn')]
    public function test_a_shape_the_jit_of_pcre2_10_49_crashes_on_is_an_error(string $pattern, string $subject): void
    {
        if (self::crashesHere()) {
            $this->assertFalse(JitInAFreshProcess::answers($pattern, $subject), 'Oracle: the JIT brings PHP down on '.$pattern.'.');
            $this->assertNotFalse(preg_match(self::interpreted($pattern), $subject), 'Oracle: the interpreter answers.');
        }

        $issues = self::issues($pattern, '10.49');

        $this->assertCount(1, $issues, $pattern);
        $this->assertSame(LintSeverity::Error, $issues[0]->severity);
        $this->assertStringContainsString('GHSA-xp6h-2mfg-88g9', $issues[0]->message);

        // The oracle needs the JIT of the release the rows were read on.
        $this->requiresPcre2Release('10.49', $pattern);
        $this->requiresJit($pattern);
    }

    /**
     * A repeat that needs the group twice or more and has no upper bound is
     * the shape of the regression test the fix adds upstream,
     * "/(a(?R(1))){2,}+b/" (PCRE2Project/pcre2@b8457cc): the JIT of 10.49
     * was not seen to crash on it here, and a write out of bounds need not
     * crash to corrupt memory, so the rule reports it as the advisory names
     * it.
     *
     * @return iterable<string, array{pattern: string, subject: string, matched: int}>
     */
    public static function provideShapesTheFixTests(): iterable
    {
        yield 'twice at least' => ['pattern' => '/(?:(a)((?1(2))){2,}+X|k)/', 'subject' => 'aaaak', 'matched' => 1];
        yield 'twice at least, a recursion' => ['pattern' => '/(a(?R(1))){2,}+b/', 'subject' => 'aaab', 'matched' => 0];
        yield 'three times at least' => ['pattern' => '/(a(?R(1))){3,}+b/', 'subject' => 'aaab', 'matched' => 0];
    }

    #[Test]
    #[DataProvider('provideShapesTheFixTests')]
    public function test_a_repeat_without_an_upper_bound_the_fix_tests_is_an_error(string $pattern, string $subject, int $matched): void
    {
        // Oracle: the interpreter compiles the shape and answers on it.
        if (PcreTarget::runtime()->supports(PcreFeature::CallsReturnCaptureGroups)) {
            $this->assertSame($matched, preg_match(self::interpreted($pattern), $subject), $pattern);
        }

        $issues = self::issues($pattern, '10.49');

        $this->assertCount(1, $issues, $pattern);
        $this->assertSame(LintSeverity::Error, $issues[0]->severity);
        $this->assertCount(0, self::issues($pattern, '10.50'), $pattern);

        // On an older engine, everything above but the oracle has run.
        $this->requiresPcre2('10.47', $pattern);
    }

    /**
     * The repeats that need the group twice, or bound it, the atomic group,
     * a greedy repeat, a group the repeat is not on, a call returning
     * another group or none, and "(*NO_JIT)": the JIT of 10.49 answers as
     * the interpreter does on each.
     *
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideShapesTheJitAnswers(): iterable
    {
        yield 'once at most' => ['pattern' => '/(?:(a)((?1(2)))?+X|k)/', 'subject' => 'aak'];
        yield 'an upper bound' => ['pattern' => '/(?:(a)((?1(2))){0,5}+X|k)/', 'subject' => 'aak'];
        yield 'an atomic group around a greedy repeat' => ['pattern' => '/(?:(a)(?>((?1(2)))+)X|k)/', 'subject' => 'aak'];
        yield 'a greedy repeat' => ['pattern' => '/(a(?R(1)))*b/', 'subject' => 'aaab'];
        yield 'a group without a name or a number under the repeat' => ['pattern' => '/(?:(a(?R(1))))*+b/', 'subject' => 'aaab'];
        yield 'a call returning another group' => ['pattern' => '/(?:(a)((?1(1)))++X|k)/', 'subject' => 'aak'];
        yield 'a call returning the group inside' => ['pattern' => '/((a(?R(2)))*)*+b/', 'subject' => 'aaab'];
        yield 'a call returning nothing' => ['pattern' => '/(?:(a)((?1))++X|k)/', 'subject' => 'aak'];
        yield 'the JIT turned off' => ['pattern' => '/(*NO_JIT)(a(?R(1)))*+b/', 'subject' => 'aaab'];
    }

    #[Test]
    #[DataProvider('provideShapesTheJitAnswers')]
    public function test_a_shape_the_jit_of_pcre2_10_49_answers_is_not_reported(string $pattern, string $subject): void
    {
        if (self::crashesHere()) {
            $this->assertTrue(JitInAFreshProcess::answers($pattern, $subject), 'Oracle: the JIT answers on '.$pattern.'.');
            $this->assertSame(preg_match(self::interpreted($pattern), $subject), JitInAFreshProcess::matched($pattern, $subject), 'Oracle: the JIT answers as the interpreter does.');
        }

        $this->assertSame([], self::issues($pattern, '10.49'));

        // The oracle needs the JIT of the release the rows were read on.
        $this->requiresPcre2Release('10.49', $pattern);
        $this->requiresJit($pattern);
    }

    /**
     * The releases whose JIT writes out of bounds: from 10.47, which reads
     * a call returning groups, through 10.49; 10.50 carries the fix. Read
     * off the upstream commit, no engine of those releases but 10.49
     * running here.
     *
     * @return iterable<string, array{release: string, reported: bool}>
     */
    public static function provideReleases(): iterable
    {
        yield 'PCRE2 10.47' => ['release' => '10.47', 'reported' => true];
        yield 'PCRE2 10.48' => ['release' => '10.48', 'reported' => true];
        yield 'PCRE2 10.49' => ['release' => '10.49', 'reported' => true];
        yield 'PCRE2 10.50' => ['release' => '10.50', 'reported' => false];
    }

    #[Test]
    #[DataProvider('provideReleases')]
    public function test_the_target_says_whether_its_jit_crashes(string $release, bool $reported): void
    {
        // Oracle: the interpreter matches, and the JIT of 10.49 brings PHP
        // down, where they run here.
        $this->assertTheInterpreterAnswers('/(a(?R(1)))*+b/', 'aaab', ['b']);
        if (self::crashesHere()) {
            $this->assertFalse(JitInAFreshProcess::answers('/(a(?R(1)))*+b/', 'aaab'), 'Oracle: the JIT brings PHP down.');
        }

        $this->assertCount($reported ? 1 : 0, self::issues('/(a(?R(1)))*+b/', $release));

        // On an older engine, everything above but the oracle has run.
        $this->requiresPcre2('10.47', '/(a(?R(1)))*+b/');
    }

    #[Test]
    public function test_the_finding_names_the_group_the_call_and_the_rewrite(): void
    {
        // Oracle: the interpreter reads the pattern, and a group after it is
        // number 2: the repeated one is group 1.
        $this->assertTheInterpreterAnswers('/x(a(?R(1)))*+b/', 'xb', ['xb']);
        if (PcreTarget::runtime()->supports(PcreFeature::CallsReturnCaptureGroups)) {
            $this->assertSame(1, preg_match('/(*NO_JIT)x(a(?R(1)))*+b|(?<g>)/', '', $matches, \PREG_UNMATCHED_AS_NULL));
            $this->assertSame([0 => '', 1 => null, 'g' => '', 2 => ''], $matches);
        }

        $issues = self::issues('/x(a(?R(1)))*+b/', '10.49');

        $this->assertCount(1, $issues);
        $this->assertSame(
            'Capturing group 1 "(a(?R(1)))" repeated with "*+" holds "(?R(1))", a call that returns it, at offset 1: the JIT of PCRE2 10.49 writes out of bounds on it and may crash PHP (advisory GHSA-xp6h-2mfg-88g9, fixed in PCRE2 10.50).',
            $issues[0]->message,
        );
        $this->assertSame('Start the pattern with "(*NO_JIT)", which keeps its matches; dropping the possessive quantifier, or the argument of the call that names the group, may change them.', $issues[0]->hint);
        $this->assertSame([1, 13], [$issues[0]->offset, $issues[0]->end]);

        $this->requiresPcre2('10.47', '/x(a(?R(1)))*+b/');
    }

    /**
     * A context that holds no group numbers, as a rule run by hand may get,
     * cannot tell which group a call returns: the rule says nothing there.
     */
    #[Test]
    public function test_a_context_without_group_numbers_reports_nothing(): void
    {
        $this->assertTheInterpreterAnswers('/x(a(?R(1)))*+b/', 'xb', ['xb']);

        $tree = RegexParser::create(['cache' => null, 'pcre_version' => '10.49'])->parse('/x(a(?R(1)))*+b/');
        $this->assertInstanceOf(SequenceNode::class, $tree->pattern);
        $quantifier = $tree->pattern->children[1];
        $this->assertInstanceOf(QuantifierNode::class, $quantifier);

        $context = new LintContext(
            new PatternInfo($tree->flags, $tree->delimiter, 'x(a(?R(1)))*+b', false, 'x(a(?R(1)))*+b'),
            new GroupIndex(0, [], [], [], false),
            new CharSetAnalyzer($tree->flags),
            target: new PcreTarget(80400, '10.49'),
        );

        $this->assertSame([], (new JitCrashRule())->check($quantifier, $context));

        $this->requiresPcre2('10.47', '/x(a(?R(1)))*+b/');
    }

    /**
     * Whether the running engine is the one the rows were read on, its JIT
     * on: PCRE2 10.49.
     */
    private static function crashesHere(): bool
    {
        return str_starts_with(\PCRE_VERSION, '10.49 ') && self::runsTheJit();
    }

    /**
     * The interpreter's groups on the subject, where the running engine
     * compiles a call that returns groups.
     *
     * @param list<string> $groups
     */
    private function assertTheInterpreterAnswers(string $pattern, string $subject, array $groups): void
    {
        if (PcreTarget::runtime()->supports(PcreFeature::CallsReturnCaptureGroups)) {
            $this->assertSame(1, preg_match(self::interpreted($pattern), $subject, $matches, \PREG_UNMATCHED_AS_NULL), 'Oracle: the interpreter matches.');
            $this->assertSame($groups, array_values(array_filter($matches, 'is_string')), 'Oracle: the interpreter matches.');
        }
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
        $target = new PcreTarget(80400, $release);
        $linter = new PatternLinter($target);

        return array_values(array_filter(
            $linter->analyze(RegexParser::create(['cache' => null, 'pcre_version' => $release])->parse($pattern)),
            static fn (RuleViolation $issue): bool => self::RULE === $issue->id,
        ));
    }
}
