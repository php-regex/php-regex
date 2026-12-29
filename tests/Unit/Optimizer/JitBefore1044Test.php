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

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.39 to 10.42, which PHP 8.1 to 8.3 bundle, reads two
 * patterns otherwise than its interpreter where 10.44 reads them alike.
 * In an atomic group, or a group repeated by "{1}+", "{1,2}+" or "{2,}+",
 * that holds a character repeated without an upper bound, it goes on through a branch
 * the group never tried once what follows fails: "/(?>b*+..+|)b/" finds
 * "b" in "bbaa", where its interpreter, and "/(?>(?:b)*+..+|)b/" with
 * either, find nothing. And it keeps what a group repeated possessively
 * captured at an earlier start: "/a(a)*+b/" leaves "a" in group 1 on
 * "aacab", where "/a(?:(a))*+b/" leaves it unset. For a target before
 * 10.44, or one the release of which is unknown, the Modernizer leaves a
 * pattern that holds such a group as written and keeps the group
 * around such a capture, and group.redundant and group.empty report no
 * group of such a pattern.
 */
final class JitBefore1044Test extends TestCase
{
    use PcreGates;

    /**
     * The PHP versions that bundle a PCRE2 before 10.44, with that release.
     */
    private const BEFORE = ['8.1' => '10.39', '8.2' => '10.40', '8.3' => '10.42'];

    /**
     * Two that bundle 10.44 or later.
     */
    private const FROM = ['8.4' => '10.44', '8.5' => '10.49'];

    /**
     * @param string $modernized what the Modernizer writes for 10.44 and later
     * @param string $subject    one the JIT of 10.39 to 10.42 tells the two apart on
     */
    #[Test]
    #[DataProvider('providePatternsWithAnAtomicGroupTheJitReenters')]
    public function test_a_pattern_with_an_atomic_group_the_jit_before_10_44_reenters_is_left_as_written(string $pattern, string $modernized, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter reads the two alike.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($modernized), $subject));

        // Oracle: the JIT reads the pattern as written as the interpreter
        // does, and the modernized one otherwise from 10.39 to 10.42 only.
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(!PcreTarget::runtime()->pcreAtLeast('10.44'), $read !== JitInAFreshProcess::matches($modernized, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (self::BEFORE as $php => $release) {
            $this->assertSame($pattern, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }
        $this->assertSame($pattern, self::modernized($pattern, null), 'The release unknown.');
        foreach (self::FROM as $php => $release) {
            $this->assertSame($modernized, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modernized);
    }

    /**
     * @return iterable<string, array{pattern: string, modernized: string, subject: string}>
     */
    public static function providePatternsWithAnAtomicGroupTheJitReenters(): iterable
    {
        yield 'a possessive repeat before two characters' => ['pattern' => '/(?>(?:b)*+..+|)b/', 'modernized' => '/(?>b*+..+|)b/', 'subject' => 'bbaa'];
        yield 'a repeat of any character' => ['pattern' => '/(?>(?:.)+|)(?:a[ab]+(?:(?:x)?(?:(?:b)+b(?:a)[ab]?))?+c+?)(b(?U))?/', 'modernized' => '/(?>.+|)a[ab]+(?:(?:x)?(?:(?:b)+ba[ab]?))?+c+?(b(?U))?/', 'subject' => 'aaac'];
        yield 'a repeat of a class under U' => ['pattern' => '/(?>(?:[b])*+.{2,}c?|)(?:(?:)|b)?+b(?:)/U', 'modernized' => '/(?>[b]*+.{2,}c?|)(?:|b)?+b/U', 'subject' => 'bbaa'];
        yield 'a lazy repeat inside a capture' => ['pattern' => '/(?:(?>((?:[ab])+?[ab])(?:[ab])|)(?:c)|(?:(a?c?b(?>(?:)|b))(?:c)*|((?:)(?:a)+.*(?>(?:b*+c*?(?:a))?))ca(a)))a/', 'modernized' => '/(?:(?>([ab]+?[ab])[ab]|)c|(?:(a?c?b(?>|b))c*|((?:a)+.*(?>(?:b*+c*?(?:a))?))ca(a)))a/', 'subject' => 'xaabaca'];
        yield 'a repeat after a capture, under U' => ['pattern' => '/(?>(b?b{0,2}?)x(?:a)+|)(?:(?:(?:a)(?:b)*(?:c)*)(?:a+?(?>)|(?:.?a)(?>)(?:(?:)|b){0,2}+)(?>)(?i)|x(a?)(?>)(?:a+?(?:(?>(?:b?c?)?)a??b++(?:a)+?)+.)?+)a/U', 'modernized' => '/(?>(b?b{0,2}?)xa+|)(?:ab*c*(?:a+?(?>)|.?a(?>)(?:|b){0,2}+)(?>)(?i)|x(a?)(?>)(?:a+?(?:(?>(?:b?c?)?)a??b++(?:a)+?)+.)?+)a/U', 'subject' => 'bxa'];
        yield 'a lazy repeat in two atomic groups' => ['pattern' => '/((?>(?:(?:a)*?(?>c(?:b)?|)b++|(?:))|))((?:b?(?:b|c){0,2}+((?:)(?:b)++ba{1,2}?)?a))(?>)(?:)/', 'modernized' => '/((?>(?:a*?(?>cb?|)b++|)|))(b?(?:b|c){0,2}+((?:b)++ba{1,2}?)?a)(?>)/', 'subject' => 'aab'];
        yield 'a repeat before a counted group' => ['pattern' => '/(?>(?:.)+(?:c?+x.{0,2}?)(?:(?:a*?[ab]?){2})+[ab]|)a/', 'modernized' => '/(?>.+c?+x.{0,2}?(?:(?:a*?[ab]?){2})+[ab]|)a/', 'subject' => 'xaxbxbab'];
        yield 'a repeat before lazy ones' => ['pattern' => '/(?>(?:b)*a{2}?a+?|)a+?/', 'modernized' => '/(?>b*a{2}?a+?|)a+?/', 'subject' => 'baaa'];
        yield 'a repeat in a capture at the end of the branch' => ['pattern' => '/(?>b*?.?(.?(?:a)+)|)a{1,2}/', 'modernized' => '/(?>b*?.?(.?a+)|)a{1,2}/', 'subject' => 'aa'];
        yield 'a possessive repeat at the end of the branch' => ['pattern' => '/a(?>c?a?(?:b)++|).+b/', 'modernized' => '/a(?>c?a?b++|).+b/', 'subject' => 'aabb'];
        yield 'a repeat before a branch that takes a character' => ['pattern' => '/(?>(?:b)*+..+|c)b/', 'modernized' => '/(?>b*+..+|c)b/', 'subject' => 'bbcb'];
        yield 'branches that each take a character' => ['pattern' => '/(?>(?:b)*+..+|c)b/', 'modernized' => '/(?>b*+..+|c)b/', 'subject' => 'acb'];
        yield 'a last branch that takes the letter repeated' => ['pattern' => '/(?>(?:b)+a|b)b/', 'modernized' => '/(?>b+a|b)b/', 'subject' => 'bbba'];
        yield 'one branch after an option' => ['pattern' => '/b?(?>(?:.)+(?:a)+)b/', 'modernized' => '/b?(?>.+a+)b/', 'subject' => 'baba'];
        yield 'a group repeated once possessively' => ['pattern' => '/(?:(?:b)+a|){1}+b/', 'modernized' => '/(?:b+a|){1}+b/', 'subject' => 'bba'];
        yield 'a group repeated up to twice possessively' => ['pattern' => '/(?:(?:a)+|.){1,2}+b/', 'modernized' => '/(?:a+|.){1,2}+b/', 'subject' => 'aaab'];
    }

    /**
     * @param string $without the pattern without the group
     * @param string $subject one the JIT of 10.39 to 10.42 tells the two apart on
     */
    #[Test]
    #[DataProvider('provideGroupsInAnAtomicGroupTheJitReenters')]
    public function test_a_group_of_a_pattern_with_an_atomic_group_the_jit_before_10_44_reenters_is_not_reported(string $pattern, string $group, string $without, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter reads the two alike.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($without), $subject));

        // Oracle: the JIT reads the pattern as written as the interpreter
        // does, and the one without the group otherwise from 10.39 to 10.42
        // only.
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(!PcreTarget::runtime()->pcreAtLeast('10.44'), $read !== JitInAFreshProcess::matches($without, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (self::BEFORE as $php => $release) {
            $this->assertNotContains($group, self::reported($pattern, 'regex.lint.group.redundant', $php, $release), 'PCRE2 '.$release);
        }
        foreach (self::FROM as $php => $release) {
            $this->assertContains($group, self::reported($pattern, 'regex.lint.group.redundant', $php, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($without);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, subject: string}>
     */
    public static function provideGroupsInAnAtomicGroupTheJitReenters(): iterable
    {
        yield 'a group repeated possessively' => ['pattern' => '/(?>(?:b)*+..+|)b/', 'group' => '(?:b)', 'without' => '/(?>b*+..+|)b/', 'subject' => 'bbaa'];
        yield 'a group repeated lazily before a nested atomic group' => ['pattern' => '/((?>(?:(?:a)*?(?>c(?:b)?|)b++|(?:))|))((?:b?(?:b|c){0,2}+((?:)(?:b)++ba{1,2}?)?a))(?>)(?:)/', 'group' => '(?:a)', 'without' => '/((?>(?:a*?(?>c(?:b)?|)b++|(?:))|))((?:b?(?:b|c){0,2}+((?:)(?:b)++ba{1,2}?)?a))(?>)(?:)/', 'subject' => 'aab'];
        yield 'a class repeated lazily inside a capture' => ['pattern' => '/(?:(?>((?:[ab])+?[ab])(?:[ab])|)(?:c)|(?:(a?c?b(?>(?:)|b))(?:c)*|((?:)(?:a)+.*(?>(?:b*+c*?(?:a))?))ca(a)))a/', 'group' => '(?:[ab])', 'without' => '/(?:(?>([ab]+?[ab])(?:[ab])|)(?:c)|(?:(a?c?b(?>(?:)|b))(?:c)*|((?:)(?:a)+.*(?>(?:b*+c*?(?:a))?))ca(a)))a/', 'subject' => 'xaabaca'];
        yield 'any character repeated before a counted group' => ['pattern' => '/(?>(?:.)+(?:c?+x.{0,2}?)(?:(?:a*?[ab]?){2})+[ab]|)a/', 'group' => '(?:.)', 'without' => '/(?>.+(?:c?+x.{0,2}?)(?:(?:a*?[ab]?){2})+[ab]|)a/', 'subject' => 'xaxbxbab'];
        yield 'any character repeated alone in its branch' => ['pattern' => '/(?>(?:.)+|)(?:a[ab]+(?:(?:x)?(?:(?:b)+b(?:a)[ab]?))?+c+?)(b(?U))?/', 'group' => '(?:.)', 'without' => '/(?>.+|)(?:a[ab]+(?:(?:x)?(?:(?:b)+b(?:a)[ab]?))?+c+?)(b(?U))?/', 'subject' => 'aaac'];
        yield 'a class repeated possessively under U' => ['pattern' => '/(?>(?:[b])*+.{2,}c?|)(?:(?:)|b)?+b(?:)/U', 'group' => '(?:[b])', 'without' => '/(?>[b]*+.{2,}c?|)(?:(?:)|b)?+b(?:)/U', 'subject' => 'bbaa'];
        yield 'a group repeated before lazy repeats' => ['pattern' => '/(?>(?:b)*a{2}?a+?|)a+?/', 'group' => '(?:b)', 'without' => '/(?>b*a{2}?a+?|)a+?/', 'subject' => 'baaa'];
        yield 'a group repeated after a capture, under U' => ['pattern' => '/(?>(b?b{0,2}?)x(?:a)+|)(?:(?:(?:a)(?:b)*(?:c)*)(?:a+?(?>)|(?:.?a)(?>)(?:(?:)|b){0,2}+)(?>)(?i)|x(a?)(?>)(?:a+?(?:(?>(?:b?c?)?)a??b++(?:a)+?)+.)?+)a/U', 'group' => '(?:a)', 'without' => '/(?>(b?b{0,2}?)xa+|)(?:(?:(?:a)(?:b)*(?:c)*)(?:a+?(?>)|(?:.?a)(?>)(?:(?:)|b){0,2}+)(?>)(?i)|x(a?)(?>)(?:a+?(?:(?>(?:b?c?)?)a??b++(?:a)+?)+.)?+)a/U', 'subject' => 'bxa'];
        yield 'a group repeated inside a capture' => ['pattern' => '/(?>b*?.?(.?(?:a)+)|)a{1,2}/', 'group' => '(?:a)', 'without' => '/(?>b*?.?(.?a+)|)a{1,2}/', 'subject' => 'aa'];
        yield 'branches that each take a character' => ['pattern' => '/(?>(?:b)*+..+|c)b/', 'group' => '(?:b)', 'without' => '/(?>b*+..+|c)b/', 'subject' => 'acb'];
        yield 'a group repeated in a group repeated once possessively' => ['pattern' => '/(?:(?:b)+a|){1}+b/', 'group' => '(?:b)', 'without' => '/(?:b+a|){1}+b/', 'subject' => 'bba'];
        yield 'a group repeated possessively at the end of the branch' => ['pattern' => '/a(?>c?a?(?:b)++|).+b/', 'group' => '(?:b)', 'without' => '/a(?>c?a?b++|).+b/', 'subject' => 'aabb'];
        yield 'a group repeated before a branch that takes a character' => ['pattern' => '/(?>(?:b)*+..+|c)b/', 'group' => '(?:b)', 'without' => '/(?>b*+..+|c)b/', 'subject' => 'bbcb'];
    }

    /**
     * Without an empty group the atomic group reads as it did, yet the JIT
     * of 10.39 to 10.42 is not read from the outside: the empty group goes
     * from 10.44 only.
     */
    #[Test]
    public function test_an_empty_group_of_a_pattern_with_an_atomic_group_the_jit_before_10_44_reenters_is_reported_from_10_44(): void
    {
        $pattern = '/(?>b*+..+|(?:))b/';

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the two read
        // alike, with the interpreter and with the JIT.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), 'bbaa');
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern('/(?>b*+..+|)b/'), 'bbaa'));

        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($pattern, 'bbaa'), JitInAFreshProcess::matches('/(?>b*+..+|)b/', 'bbaa'));
        }

        foreach (self::BEFORE as $php => $release) {
            $this->assertNotContains('(?:)', self::reported($pattern, 'regex.lint.group.empty', $php, $release), 'PCRE2 '.$release);
        }
        foreach (self::FROM as $php => $release) {
            $this->assertContains('(?:)', self::reported($pattern, 'regex.lint.group.empty', $php, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * Behind "^" the search starts once, and no release was seen to misread
     * such a run: PCRE2 10.32 to 10.50 answer as below, their JIT on and
     * off. It is left as written there all the same before 10.44, by the
     * Modernizer, by group.redundant and by the Optimizer whether it checks
     * its rewrites or not.
     */
    #[Test]
    public function test_a_run_of_an_atomic_group_behind_the_start_is_left_as_written_before_10_44(): void
    {
        [$group, $run] = ['/^(?>(?:b)*+..+|)b/', '/^(?>b*+..+|)b/'];
        [$choice, $class] = ['/^(?>(?:a|b)+c|)b/', '/^(?>[ab]+c|)b/'];
        [$counted, $repeated] = ['/^(?>[ab][ab][ab][ab]+c|)b/', '/^(?>[ab]{4,}c|)b/'];
        // Without the "^", the JIT of 10.39 to 10.42 finds a "b" in the first
        // two subjects.
        foreach ([[$group, $run, 'bbaa', []], [$choice, $class, 'abac', []], [$choice, $class, 'abacb', [['abacb', 0]]], [$counted, $repeated, 'abaacb', [['abaacb', 0]]], [$counted, $repeated, 'abacb', []]] as [$written, $shorter, $subject, $read]) {
            $this->assertSame([$read, $read], [self::matchesOf(PcreInterpreter::pattern($written), $subject), self::matchesOf(PcreInterpreter::pattern($shorter), $subject)]);
            if (self::runsTheJit()) {
                $this->assertSame([$read, $read], [JitInAFreshProcess::matches($written, $subject), JitInAFreshProcess::matches($shorter, $subject)]);
            }
        }

        foreach ([...self::BEFORE, ...self::FROM] as $php => $release) {
            $kept = \in_array($release, self::BEFORE, true);
            $this->assertSame($kept ? $group : $run, self::modernized($group, self::target($php, $release)), 'PCRE2 '.$release);
            $this->assertSame($kept ? [] : ['(?:b)'], self::reported($group, 'regex.lint.group.redundant', $php, $release), 'PCRE2 '.$release);
            foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
                $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => $release]));
                $this->assertSame([$kept ? $choice : $class, $kept ? $counted : $repeated], [$optimizer->optimize($choice, $options)->optimized, $optimizer->optimize($counted, $options)->optimized], 'PCRE2 '.$release);
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($group);
    }

    /**
     * @param string      $modernized what the Modernizer writes for 10.44 and later
     * @param string      $kept       what it writes for an earlier release
     * @param string      $subject    one the JIT of 10.39 to 10.42 tells the two apart on
     * @param string|null $unnamed    what it writes without a target and up to 10.40, whose JIT may misread a repeat after another; $kept unless named
     */
    #[Test]
    #[DataProvider('provideCapturesRepeatedPossessively')]
    public function test_a_group_around_a_capture_repeated_possessively_stays_before_10_44(string $pattern, string $modernized, string $kept, string $subject, ?string $unnamed = null): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter reads the three alike.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($modernized), $subject));
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($kept), $subject));

        // Oracle: the JIT reads the pattern as written, and with the group
        // kept, as the interpreter does, and the modernized one otherwise
        // from 10.39 to 10.42 only.
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame($read, JitInAFreshProcess::matches($kept, $subject));
            $this->assertSame(!PcreTarget::runtime()->pcreAtLeast('10.44'), $read !== JitInAFreshProcess::matches($modernized, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (self::BEFORE as $php => $release) {
            $this->assertSame('10.42' === $release ? $kept : $unnamed ?? $kept, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }
        $this->assertSame($unnamed ?? $kept, self::modernized($pattern, null), 'The release unknown.');
        foreach (self::FROM as $php => $release) {
            $this->assertSame($modernized, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modernized);
    }

    /**
     * @return iterable<string, array{pattern: string, modernized: string, kept: string, subject: string, unnamed?: string}>
     */
    public static function provideCapturesRepeatedPossessively(): iterable
    {
        yield 'a capture repeated possessively after a character' => ['pattern' => '/a(?:(a))*+b/', 'modernized' => '/a(a)*+b/', 'kept' => '/a(?:(a))*+b/', 'subject' => 'aacab'];
        yield 'a named capture repeated possessively' => ['pattern' => '/a(?:(?<n>a))*+b/', 'modernized' => '/a(?<n>a)*+b/', 'kept' => '/a(?:(?<n>a))*+b/', 'subject' => 'aacab'];
        yield 'a capture in a branch after an empty atomic group' => ['pattern' => '/[ab]?b(?>)(?:(?:.).++|(?:)(?:(x?(?:c)*?(?:)))*+([ab]?(?i)x))/', 'modernized' => '/[ab]?b(?>)(?:..++|(x?c*?)*+([ab]?(?i)x))/', 'kept' => '/[ab]?b(?>)(?:..++|(?:(x?c*?))*+([ab]?(?i)x))/', 'subject' => 'bba', 'unnamed' => '/[ab]?b(?>)(?:(?:.).++|(?:)(?:(x?(?:c)*?(?:)))*+([ab]?(?i)x))/'];
    }

    /**
     * The optimizer writes no run into an atomic group for such a release:
     * a class for the alternation repeated in it, or a character for a group.
     */
    #[Test]
    #[DataProvider('provideAtomicGroupsTheOptimizerKeeps')]
    public function test_the_optimizer_writes_no_run_in_an_atomic_group_before_10_44(string $pattern, string $optimized, string $subject): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($optimized), $subject));
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(!PcreTarget::runtime()->pcreAtLeast('10.44'), $read !== JitInAFreshProcess::matches($optimized, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        $optimize = static fn (string $release, OptimizerOptions $options): string => (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->optimize($pattern, $options)->optimized;
        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            foreach (self::BEFORE as $release) {
                $this->assertSame($pattern, $optimize($release, $options), 'PCRE2 '.$release);
                $this->assertSame($pattern, $optimize($release, new OptimizerOptions(possessive: true, verifyWithAutomata: $options->verifyWithAutomata)), 'PCRE2 '.$release);
            }
            foreach (self::FROM as $release) {
                $this->assertSame($optimized, $optimize($release, $options), 'PCRE2 '.$release);
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, subject: string}>
     */
    public static function provideAtomicGroupsTheOptimizerKeeps(): iterable
    {
        yield 'an alternation repeated' => ['pattern' => '/(?>(?:a|b)+c|)b/', 'optimized' => '/(?>[ab]+c|)b/', 'subject' => 'abc'];
        yield 'an alternation repeated in a group repeated once possessively' => ['pattern' => '/(?:(?:a|b)+c|){1}+b/', 'optimized' => '/(?:[ab]+c|){1}+b/', 'subject' => 'abc'];
        yield 'a character in a group' => ['pattern' => '/(?>(?:b)++a|)b/', 'optimized' => '/(?>b++a|)b/', 'subject' => 'bba'];
    }

    /**
     * Without such an atomic group or such a capture, the JIT of 10.39 to
     * 10.42 reads the pattern as its interpreter does, and it is modernized
     * for these targets as for the later ones. Where it has a shape the JIT
     * up to 10.40 may misread, a repeat after another (see
     * RewritesTheJitMisreadsTest), it is left as written up to that release,
     * and without a target.
     *
     * @param string|null $group the group group.redundant reports, for every target that takes it away
     * @param bool        $older whether the pattern has such a shape
     */
    #[Test]
    #[DataProvider('providePatternsTheJitBefore1044ReadsAsItsInterpreter')]
    public function test_a_pattern_the_jit_before_10_44_reads_as_its_interpreter_is_modernized_unless_its_shape_is_doubted(string $pattern, string $modernized, ?string $group, bool $older = false): void
    {
        $subjects = ['bbaa', 'aacab', 'aab', 'ab', 'b', '', 'abab', 'bab', 'aaab', 'cb', 'bbaab', 'baab', 'xb'];

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the two read
        // alike, with the interpreter.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($modernized), $subject), $subject);
        }

        // Oracle: and with the JIT.
        if (self::runsTheJit()) {
            foreach (\array_slice($subjects, 0, 4) as $subject) {
                $this->assertSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($modernized, $subject), $subject);
            }
        }

        foreach (self::BEFORE + self::FROM as $php => $release) {
            $kept = $older && \in_array($release, ['10.39', '10.40'], true);
            $this->assertSame($kept ? $pattern : $modernized, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
            if (null !== $group) {
                $this->assertSame(!$kept, \in_array($group, self::reported($pattern, 'regex.lint.group.redundant', $php, $release), true), 'PCRE2 '.$release);
            }
        }
        $this->assertSame($older ? $pattern : $modernized, self::modernized($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modernized);
    }

    /**
     * @return iterable<string, array{pattern: string, modernized: string, group: string|null, older?: bool}>
     */
    public static function providePatternsTheJitBefore1044ReadsAsItsInterpreter(): iterable
    {
        yield 'an alternation outside every atomic group' => ['pattern' => '/(?:(?:b)*+..+|)b/', 'modernized' => '/(?:b*+..+|)b/', 'group' => '(?:b)', 'older' => true];
        yield 'an atomic group in a branch of it' => ['pattern' => '/(?:(?>(?:b)*+..+)|)b/', 'modernized' => '/(?:(?>b*+..+)|)b/', 'group' => '(?:b)', 'older' => true];
        yield 'an atomic group whose first branch only is empty' => ['pattern' => '/(?>|(?:b)*+..+)b/', 'modernized' => '/(?>|b*+..+)b/', 'group' => '(?:b)', 'older' => true];
        yield 'an atomic group with one repeat, opening the pattern' => ['pattern' => '/(?>(?:a)+)b/', 'modernized' => '/(?>a+)b/', 'group' => '(?:a)'];
        yield 'a group repeated possessively any number of times' => ['pattern' => '/a(?:(?:b)+c|b)*+b/', 'modernized' => '/a(?:b+c|b)*+b/', 'group' => '(?:b)'];
        yield 'an alternation of one repeat outside every atomic group' => ['pattern' => '/(?:(?:b)*+.|)b/', 'modernized' => '/(?:b*+.|)b/', 'group' => '(?:b)'];
        yield 'an atomic group of one character in a branch of it' => ['pattern' => '/(?:(?>(?:b).)|)b/', 'modernized' => '/(?:(?>b.)|)b/', 'group' => '(?:b)'];
        yield 'an atomic group of one character whose first branch only is empty' => ['pattern' => '/(?>|(?:b).)b/', 'modernized' => '/(?>|b.)b/', 'group' => '(?:b)'];
        yield 'a capture repeated greedily' => ['pattern' => '/a(?:(a))*b/', 'modernized' => '/a(a)*b/', 'group' => null];
    }

    private static function target(string $php, string $release): PcreTarget
    {
        [$major, $minor] = explode('.', $php);

        return new PcreTarget((int) $major * 10000 + (int) $minor * 100, $release);
    }

    private static function modernized(string $pattern, ?PcreTarget $target): string
    {
        return RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer($target))->accept(PatternPrinter::asWritten());
    }

    /**
     * The groups the rule reports in the pattern, as each message quotes
     * them, for the PHP and the PCRE2 named.
     *
     * @return list<string>
     */
    private static function reported(string $pattern, string $id, string $php, string $release): array
    {
        $groups = [];
        foreach (Regex::create(['cache' => null, 'php_version' => $php, 'pcre_version' => $release])->lint($pattern) as $violation) {
            if ($id === $violation->id && 1 === preg_match('/^(?:Redundant non-capturing group|Empty group) "(.+?)"/', $violation->message, $quoted)) {
                $groups[] = $quoted[1];
            }
        }

        return $groups;
    }

    /**
     * The matches, offsets with them and unset groups as null, or false
     * when the pattern does not compile.
     *
     * @return array<array-key, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
