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
 * The JIT refuses a few verbs inside a non-atomic assertion, and PHP then
 * warns at each compile and runs the pattern in the interpreter: from
 * 10.45, "(*ACCEPT)" alone, which a substring scan refuses too; from 10.35
 * through 10.44, "(*COMMIT)", "(*PRUNE)", "(*SKIP)" and the named
 * "(*THEN:NAME)" as well, reported as a failed allocation, on which PHP
 * turns its JIT off for every pattern compiled after it; in 10.34, any
 * non-atomic assertion.
 *
 * Oracle: PHP 8.4.29 with PCRE2 10.50 here, php:7.4 to php:8.5-cli (PCRE2
 * 10.35 to 10.44) under Docker, each pattern compiled with the JIT by a PHP
 * of its own; pcre2test of 10.34, 10.35, 10.44 and 10.45 built with the
 * JIT, which marks a match the JIT made.
 */
final class JitUnsupportedRuleTest extends TestCase
{
    use PcreGates;

    private const RULE = 'regex.lint.compat.jitUnsupported';

    private const NOT_SUPPORTED = 'JIT compilation failed: feature is not supported by the JIT compiler';

    private const ALLOCATION_FAILED = 'Allocation of JIT memory failed';

    /**
     * @return iterable<string, array{pattern: string, subject: string, matched: int}>
     */
    public static function provideAcceptInANonAtomicAssertion(): iterable
    {
        yield 'a lookahead' => ['pattern' => '/(*napla:(*ACCEPT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'the short lookahead' => ['pattern' => '/(?*a|(*ACCEPT))b/', 'subject' => 'b', 'matched' => 1];
        yield 'a lookbehind' => ['pattern' => '/(*naplb:(*ACCEPT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'the short lookbehind' => ['pattern' => '/(?<*(*ACCEPT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'the long name' => ['pattern' => '/(*non_atomic_positive_lookahead:(*ACCEPT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'a name on the verb' => ['pattern' => '/(*napla:(*ACCEPT:x))a/', 'subject' => 'a', 'matched' => 1];
        yield 'after an item' => ['pattern' => '/(*napla:a(*ACCEPT))b/', 'subject' => 'ab', 'matched' => 0];
        yield 'in a group under a repeat' => ['pattern' => '/(*napla:(?:(*ACCEPT))+)a/', 'subject' => 'a', 'matched' => 1];
        yield 'in a group repeated no time' => ['pattern' => '/(*napla:(?:(*ACCEPT)){0})a/', 'subject' => 'a', 'matched' => 1];
        yield 'in a DEFINE group' => ['pattern' => '/(*napla:(?(DEFINE)(*ACCEPT)))a/', 'subject' => 'a', 'matched' => 1];
        yield 'in a conditional' => ['pattern' => '/(*napla:(?(1)(*ACCEPT)))(a)/', 'subject' => 'a', 'matched' => 1];
        yield 'in a lookahead inside' => ['pattern' => '/(*napla:(?=(*ACCEPT)))a/', 'subject' => 'a', 'matched' => 1];
        yield 'after a start option' => ['pattern' => '/(*NO_START_OPT)(*napla:(*ACCEPT))a/', 'subject' => 'a', 'matched' => 1];
    }

    #[Test]
    #[DataProvider('provideAcceptInANonAtomicAssertion')]
    public function test_accept_in_a_non_atomic_assertion_is_reported_on_every_release(string $pattern, string $subject, int $matched): void
    {
        // Oracle: the JIT refuses the pattern and PHP warns, with the words
        // of the running release; the interpreter answers.
        if (self::runsTheJit()) {
            $this->assertStringStartsWith(self::warningOf(PcreTarget::runtime()), (string) JitInAFreshProcess::warning($pattern, $subject), $pattern);
        }

        $this->assertSame($matched, preg_match(self::interpreted($pattern), $subject), $pattern);

        foreach (['10.35', '10.44', '10.45', '10.50'] as $release) {
            $issues = self::issues($pattern, $release);
            $this->assertCount(1, $issues, $pattern.' on '.$release);
            $this->assertSame(LintSeverity::Warning, $issues[0]->severity);
        }

        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, matched: int}>
     */
    public static function provideCutVerbsInANonAtomicAssertion(): iterable
    {
        yield 'commit' => ['pattern' => '/(*napla:(*COMMIT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'prune' => ['pattern' => '/(*napla:(*PRUNE))a/', 'subject' => 'a', 'matched' => 1];
        yield 'skip' => ['pattern' => '/(*napla:(*SKIP))a/', 'subject' => 'a', 'matched' => 1];
        yield 'then with a name' => ['pattern' => '/(*napla:(*THEN:x))a/', 'subject' => 'a', 'matched' => 1];
        yield 'skip with a name' => ['pattern' => '/(*napla:(*SKIP:x))a/', 'subject' => 'a', 'matched' => 1];
        yield 'prune with a name' => ['pattern' => '/(*napla:(*PRUNE:x))a/', 'subject' => 'a', 'matched' => 1];
        yield 'commit with a name' => ['pattern' => '/(*napla:(*COMMIT:x))a/', 'subject' => 'a', 'matched' => 1];
        yield 'in a lookbehind' => ['pattern' => '/(?<*(*COMMIT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'in an atomic group inside' => ['pattern' => '/(*napla:(?>(*COMMIT)))a/', 'subject' => 'a', 'matched' => 1];
        yield 'in an assertion inside an atomic one' => ['pattern' => '/(*pla:(*napla:(*COMMIT)))a/', 'subject' => 'a', 'matched' => 1];
        yield 'after an item' => ['pattern' => '/(*napla:a(*COMMIT))b/', 'subject' => 'ab', 'matched' => 0];
    }

    #[Test]
    #[DataProvider('provideCutVerbsInANonAtomicAssertion')]
    public function test_a_cut_verb_in_a_non_atomic_assertion_is_reported_through_pcre2_10_44(string $pattern, string $subject, int $matched): void
    {
        // Oracle: the JIT of 10.44 and earlier refuses the pattern, as a
        // failed allocation; that of 10.45 and later compiles it.
        if (self::runsTheJit()) {
            $warning = JitInAFreshProcess::warning($pattern, $subject);
            if (PcreTarget::runtime()->supports(PcreFeature::JitCompilesCutVerbsInNonAtomicAssertions)) {
                $this->assertNull($warning, $pattern);
            } else {
                $this->assertStringStartsWith(self::ALLOCATION_FAILED, (string) $warning, $pattern);
            }
        }

        $this->assertSame($matched, preg_match(self::interpreted($pattern), $subject), $pattern);

        $this->assertCount(1, self::issues($pattern, '10.35'), $pattern);
        $this->assertCount(1, self::issues($pattern, '10.44'), $pattern);
        $this->assertSame([], self::issues($pattern, '10.45'), $pattern);
        $this->assertSame([], self::issues($pattern, '10.50'), $pattern);

        $this->requiresJit($pattern);
    }

    /**
     * Shapes the JIT compiles on every release: "(*ACCEPT)" in an atomic
     * assertion, or after the non-atomic one, or in a group it calls; the
     * verbs the JIT runs there; a verb written as text, or in a comment;
     * and a pattern that turns the JIT off.
     *
     * @return iterable<string, array{pattern: string, subject: string, matched: int}>
     */
    public static function provideShapesTheJitCompiles(): iterable
    {
        yield 'an atomic lookahead' => ['pattern' => '/(?=(*ACCEPT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'after the assertion' => ['pattern' => '/(*napla:a)(*ACCEPT)/', 'subject' => 'a', 'matched' => 1];
        yield 'in a group the assertion calls' => ['pattern' => '/(*napla:(?1))((*ACCEPT))/', 'subject' => 'a', 'matched' => 1];
        yield 'a mark' => ['pattern' => '/(*napla:(*MARK:x)a)a/', 'subject' => 'aa', 'matched' => 1];
        yield 'then without a name' => ['pattern' => '/(*napla:(*THEN))a/', 'subject' => 'a', 'matched' => 1];
        // An empty name is no name: 10.42 compiles it with its JIT.
        yield 'then with an empty name' => ['pattern' => '/(*napla:(*THEN:))a/', 'subject' => 'a', 'matched' => 1];
        yield 'fail' => ['pattern' => '/(*napla:(*FAIL)|a)a/', 'subject' => 'aa', 'matched' => 1];
        yield 'quoted text' => ['pattern' => '/(*napla:\Q(*ACCEPT)\E)a/', 'subject' => '(*ACCEPT)', 'matched' => 0];
        yield 'a comment under x' => ['pattern' => "/(*napla:#(*ACCEPT)\n)a/x", 'subject' => 'a', 'matched' => 1];
        yield 'commit in an atomic lookahead' => ['pattern' => '/(?!(*COMMIT))a|a/', 'subject' => 'a', 'matched' => 1];
        yield 'the JIT turned off, accept' => ['pattern' => '/(*NO_JIT)(*napla:(*ACCEPT))a/', 'subject' => 'a', 'matched' => 1];
        yield 'the JIT turned off, commit' => ['pattern' => '/(*NO_JIT)(*napla:(*COMMIT))a/', 'subject' => 'a', 'matched' => 1];
    }

    #[Test]
    #[DataProvider('provideShapesTheJitCompiles')]
    public function test_a_shape_the_jit_compiles_is_not_reported(string $pattern, string $subject, int $matched): void
    {
        if (self::runsTheJit()) {
            $this->assertNull(JitInAFreshProcess::warning($pattern, $subject), 'Oracle: the JIT compiles '.$pattern.'.');
        }

        $this->assertSame($matched, preg_match(self::interpreted($pattern), $subject), $pattern);

        $this->assertSame([], self::issues($pattern, '10.44'), $pattern);
        $this->assertSame([], self::issues($pattern, '10.50'), $pattern);

        $this->requiresJit($pattern);
    }

    #[Test]
    public function test_accept_in_a_substring_scan_is_reported(): void
    {
        // Oracle: a substring scan arrived in 10.45, whose JIT refuses
        // "(*ACCEPT)" in it.
        if (PcreTarget::runtime()->supports(PcreFeature::ScanSubstring)) {
            if (self::runsTheJit()) {
                $this->assertSame(self::NOT_SUPPORTED, JitInAFreshProcess::warning('/(a)(*scs:(1)a(*ACCEPT))/', 'a'));
            }

            $this->assertSame(1, preg_match('/(*NO_JIT)(a)(*scs:(1)a(*ACCEPT))/', 'a'));
        }

        $issues = self::issues('/(a)(*scs:(1)a(*ACCEPT))/', '10.50');

        $this->assertCount(1, $issues);
        $this->assertSame(
            'Substring scan "(*scs:(1)a(*ACCEPT))" holds "(*ACCEPT)" at offset 13: the JIT of PCRE2 10.50 does not compile it, so PHP warns "'.self::NOT_SUPPORTED.'" each time it compiles the pattern, and runs it without the JIT.',
            $issues[0]->message,
        );
        $this->assertSame([], self::issues('/(a)(*scs:(1)a(*COMMIT))/', '10.50'));

        $this->requiresPcre2('10.45', '/(a)(*scs:(1)a(*ACCEPT))/');
        $this->requiresJit('/(a)(*scs:(1)a(*ACCEPT))/');
    }

    /**
     * The releases read off the builds of pcre2test with the JIT: 10.34
     * leaves every non-atomic assertion to the interpreter, 10.35 compiles
     * them; 10.44 refuses "(*COMMIT)" in one, 10.45 compiles it; "(*ACCEPT)"
     * is refused from 10.35 through 10.50.
     *
     * @return iterable<string, array{pattern: string, release: string, reported: bool}>
     */
    public static function provideReleases(): iterable
    {
        yield 'an assertion, PCRE2 10.34' => ['pattern' => '/(*napla:a)a/', 'release' => '10.34', 'reported' => true];
        yield 'an assertion, PCRE2 10.35' => ['pattern' => '/(*napla:a)a/', 'release' => '10.35', 'reported' => false];
        yield 'commit, PCRE2 10.44' => ['pattern' => '/(*napla:(*COMMIT))a/', 'release' => '10.44', 'reported' => true];
        yield 'commit, PCRE2 10.45' => ['pattern' => '/(*napla:(*COMMIT))a/', 'release' => '10.45', 'reported' => false];
        yield 'accept, PCRE2 10.34' => ['pattern' => '/(*napla:(*ACCEPT))a/', 'release' => '10.34', 'reported' => true];
        yield 'accept, PCRE2 10.49' => ['pattern' => '/(*napla:(*ACCEPT))a/', 'release' => '10.49', 'reported' => true];
    }

    #[Test]
    #[DataProvider('provideReleases')]
    public function test_the_target_says_whether_its_jit_compiles_the_assertion(string $pattern, string $release, bool $reported): void
    {
        // Oracle: the interpreter matches on every release.
        $this->assertSame(1, preg_match(self::interpreted($pattern), 'aa'), $pattern);

        $this->assertCount($reported ? 1 : 0, self::issues($pattern, $release), $pattern.' on '.$release);
    }

    /**
     * Before 10.45, PHP reads the refusal as a failed allocation and turns
     * the JIT off for the rest of the process: the finding says so on
     * those releases, and only there.
     *
     * @return iterable<string, array{release: string, turnsTheJitOff: bool}>
     */
    public static function provideConsequences(): iterable
    {
        yield 'PCRE2 10.35' => ['release' => '10.35', 'turnsTheJitOff' => true];
        yield 'PCRE2 10.39' => ['release' => '10.39', 'turnsTheJitOff' => true];
        yield 'PCRE2 10.44' => ['release' => '10.44', 'turnsTheJitOff' => true];
        yield 'PCRE2 10.45' => ['release' => '10.45', 'turnsTheJitOff' => false];
        yield 'PCRE2 10.50' => ['release' => '10.50', 'turnsTheJitOff' => false];
    }

    #[Test]
    #[DataProvider('provideConsequences')]
    public function test_the_finding_says_when_php_turns_the_jit_off_for_the_process(string $release, bool $turnsTheJitOff): void
    {
        // Oracle: on the running release, a pattern compiled after the
        // refused one still runs in the JIT from 10.45 on, and not before:
        // the JIT alone exhausts its stack on this search.
        if (self::runsTheJit()) {
            $this->assertSame(
                !PcreTarget::runtime()->supports(PcreFeature::JitCompilesCutVerbsInNonAtomicAssertions),
                self::theJitIsOffAfter('/(*napla:(*ACCEPT))a/'),
            );
        }

        $issues = self::issues('/(*napla:(*ACCEPT))a/', $release);

        $this->assertCount(1, $issues);
        $consequence = 'turns the JIT off for every pattern compiled after it in the process';
        if ($turnsTheJitOff) {
            $this->assertStringContainsString($consequence, $issues[0]->message);
            $this->assertStringContainsString(self::ALLOCATION_FAILED, $issues[0]->message);
        } else {
            $this->assertStringNotContainsString($consequence, $issues[0]->message);
            $this->assertStringContainsString(self::NOT_SUPPORTED, $issues[0]->message);
        }

        $this->requiresJit('/(*napla:(*ACCEPT))a/');
    }

    #[Test]
    public function test_the_finding_names_the_assertion_the_verb_and_the_fix(): void
    {
        // Oracle: the interpreter reads both patterns, and the JIT of the
        // running release refuses them as it says.
        $this->assertSame(0, preg_match('/(*NO_JIT)(*napla:a(*ACCEPT))b/', 'ab'));
        $this->assertSame(1, preg_match('/(*NO_JIT)(?<*a(*COMMIT))b/', 'ab'));
        if (self::runsTheJit()) {
            $this->assertStringStartsWith(self::warningOf(PcreTarget::runtime()), (string) JitInAFreshProcess::warning('/(*napla:a(*ACCEPT))b/', 'ab'));
        }

        $issues = self::issues('/(*napla:a(*ACCEPT))b/', '10.50');
        $this->assertCount(1, $issues);
        $this->assertSame(
            'Non-atomic lookahead "(*napla:a(*ACCEPT))" holds "(*ACCEPT)" at offset 9: the JIT of PCRE2 10.50 does not compile it, so PHP warns "'.self::NOT_SUPPORTED.'" each time it compiles the pattern, and runs it without the JIT.',
            $issues[0]->message,
        );
        $this->assertSame('Start the pattern with "(*NO_JIT)": the interpreter runs it as it does now, without the warning.', $issues[0]->hint);
        $this->assertSame([9, 18], [$issues[0]->offset, $issues[0]->end]);

        $issues = self::issues('/(?<*a(*COMMIT))b/', '10.44');
        $this->assertCount(1, $issues);
        $this->assertSame(
            'Non-atomic lookbehind "(?<*a(*COMMIT))" holds "(*COMMIT)" at offset 5: the JIT of PCRE2 10.44 does not compile it, so PHP warns "'.self::ALLOCATION_FAILED.'" when it compiles the pattern, runs it without the JIT, and turns the JIT off for every pattern compiled after it in the process.',
            $issues[0]->message,
        );
        $this->assertSame([5, 14], [$issues[0]->offset, $issues[0]->end]);

        $issues = self::issues('/(*napla:a)a/', '10.34');
        $this->assertCount(1, $issues);
        $this->assertSame(
            'Non-atomic lookahead "(*napla:a)" at offset 0: the JIT of PCRE2 10.34 does not compile a non-atomic assertion, so PHP warns "'.self::ALLOCATION_FAILED.'" when it compiles the pattern, runs it without the JIT, and turns the JIT off for every pattern compiled after it in the process.',
            $issues[0]->message,
        );
        $this->assertSame([0, 10], [$issues[0]->offset, $issues[0]->end]);

        $this->requiresJit('/(*napla:a(*ACCEPT))b/');
    }

    /**
     * PHP warns once for the pattern, at the first verb the JIT refuses:
     * an assertion inside another is not reported apart.
     */
    #[Test]
    public function test_an_assertion_inside_another_is_reported_with_it(): void
    {
        $pattern = '/(*napla:(*napla:(*ACCEPT))(*ACCEPT))a/';
        if (self::runsTheJit()) {
            $this->assertStringStartsWith(self::warningOf(PcreTarget::runtime()), (string) JitInAFreshProcess::warning($pattern, 'a'));
        }

        $this->assertSame(1, preg_match(self::interpreted($pattern), 'a'));

        $issues = self::issues($pattern, '10.50');

        $this->assertCount(1, $issues);
        $this->assertSame([16, 25], [$issues[0]->offset, $issues[0]->end]);
        $this->assertStringStartsWith('Non-atomic lookahead "', $issues[0]->message);
        $this->assertStringContainsString('" holds "(*ACCEPT)" at offset 16: ', $issues[0]->message);

        $this->requiresJit($pattern);
    }

    /**
     * What PHP says when the JIT of the release refuses a pattern: 10.45
     * named the refusal; before it, the JIT reported a failed allocation.
     *
     * @return non-empty-string
     */
    private static function warningOf(PcreTarget $target): string
    {
        return $target->supports(PcreFeature::JitCompilesCutVerbsInNonAtomicAssertions) ? self::NOT_SUPPORTED : self::ALLOCATION_FAILED;
    }

    /**
     * Whether a PHP of its own, having compiled the pattern with the JIT,
     * runs the patterns it compiles next without it: the search below
     * exhausts the stack of the JIT, and the interpreter answers it.
     */
    private static function theJitIsOffAfter(string $pattern): bool
    {
        $code = '@preg_match(base64_decode($argv[1]), ""); preg_match("/(?:a|b)*d/", str_repeat("ab", 300000)); echo preg_last_error();';
        $process = proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcre.jit=1', '-r', $code, '--', base64_encode($pattern)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return (string) \PREG_JIT_STACKLIMIT_ERROR !== $output;
    }

    private static function interpreted(string $pattern): string
    {
        return str_starts_with($pattern, '/(*NO_JIT)') ? $pattern : '/(*NO_JIT)'.substr($pattern, 1);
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
