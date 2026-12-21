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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat possessive by how the pattern writes it and what
 * stands around it, and inside a part a call runs its JIT then misses
 * matches its interpreter finds: "/(a+b)c(?1)d/" finds nothing in
 * "abcabcabd" with the JIT, where "/((?:a)+b)c(?1)d/" finds "abcabd".
 * How the rest of the pattern is written decides it as well:
 * "/(?:x){0}(a+b)c(?1)d/" finds "abcabd" there with the JIT, and
 * "/x{0}(a+b)c(?1)d/" nothing. The Modernizer leaves a pattern whose calls
 * run a repeat as written, whole, and modernizes the others.
 */
final class ModernizerWhereACallRunsTest extends TestCase
{
    use PcreGates;

    /**
     * @param string $written what the pattern would be modernized into
     * @param string $subject one the two tell apart with the JIT
     */
    #[Test]
    #[DataProvider('providePatternsWhoseCallsRunARepeat')]
    public function test_a_pattern_whose_calls_run_a_repeat_is_left_as_written(string $pattern, string $written, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter finds a match of each in the subject.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($written), $subject)], \sprintf('Oracle, interpreter: %s or %s finds nothing in "%s".', $pattern, $written, $subject));

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49. A PHP of its
        // own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subject), \sprintf('Oracle, JIT: %s finds nothing in "%s".', $pattern, $subject));
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($written, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $written, $subject));
        }

        $this->assertSame($pattern, self::modernized($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($written);
    }

    /**
     * @return iterable<string, array{pattern: string, written: string, subject: string}>
     */
    public static function providePatternsWhoseCallsRunARepeat(): iterable
    {
        yield 'a repeat written as a group' => ['pattern' => '/((?:a)+b)c(?1)d/', 'written' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a group after a repeat' => ['pattern' => '/(a+(?:b))c(?1)d/', 'written' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a repeat called by name' => ['pattern' => '/(?<n>(?:a)+b)c(?&n)d/', 'written' => '/(?<n>a+b)c(?&n)d/', 'subject' => 'abcabcabd'];
        yield 'a class of the ten digits repeated' => ['pattern' => '/([0-9]+b)c(?1)d/', 'written' => '/(\d+b)c(?1)d/', 'subject' => '1bc1bc1bd'];
        // Outside the part the call runs, how the pattern is written decides
        // what the JIT finds there as well.
        yield 'a group repeated no time before the part a call runs' => ['pattern' => '/(?:x){0}(a+b)c(?1)d/', 'written' => '/x{0}(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'a group after a lazy class, before the part a call runs' => ['pattern' => '/[a]+?(?:b)?(a*b)c(?1)d/m', 'written' => '/[a]+?b?(a*b)c(?1)d/m', 'subject' => 'aabcaabcaabd'];
        yield 'a repeat written as a group before the part a call runs' => ['pattern' => '/a?(?:a)+a+(a*b)c(?1)d/', 'written' => '/a?a+a+(a*b)c(?1)d/', 'subject' => 'abaabcaabcabd'];
    }

    /**
     * In a pattern that calls itself whole, PCRE2 10.39 to 10.49 make a
     * repeat at its end possessive with the JIT, and the pattern and its
     * modernized spelling part ways; 10.50 leaves the repeat as written
     * (PCRE2#1034), and both find the same. The pattern is modernized for
     * a target of 10.50, and left as written for an older one or none.
     *
     * @param string $written what the pattern is modernized into
     * @param string $subject one the two tell apart with the JIT of 10.49
     */
    #[Test]
    #[DataProvider('providePatternsThatCallThemselvesWhole')]
    public function test_a_pattern_that_calls_itself_whole_is_modernized_from_pcre2_10_50(string $pattern, string $written, string $subject): void
    {
        // Oracle, PCRE2 10.39 to 10.50: the interpreter finds a match of
        // each in the subject.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($written), $subject)], \sprintf('Oracle, interpreter: %s or %s finds nothing in "%s".', $pattern, $written, $subject));

        // Oracle, PCRE2 10.39 to 10.49: the two write apart with the JIT;
        // 10.50: alike. A PHP of its own runs the JIT whatever the suite
        // compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subject), \sprintf('Oracle, JIT: %s finds nothing in "%s".', $pattern, $subject));
            $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.50'), JitInAFreshProcess::matches($pattern, $subject) === JitInAFreshProcess::matches($written, $subject), \sprintf('Oracle, JIT: %s and %s on "%s".', $pattern, $written, $subject));
        }

        $this->assertSame($pattern, self::modernized($pattern));
        $this->assertSame($pattern, self::modernized($pattern, new PcreTarget(80400, '10.49')));
        $this->assertSame($written, self::modernized($pattern, new PcreTarget(80400, '10.50')));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($written);
    }

    /**
     * @return iterable<string, array{pattern: string, written: string, subject: string}>
     */
    public static function providePatternsThatCallThemselvesWhole(): iterable
    {
        yield 'a repeat written as a group in a pattern that calls itself whole' => ['pattern' => '/x(?R)a|(?:a)*/', 'written' => '/x(?R)a|a*/', 'subject' => 'xaa'];
        yield 'an empty group in a pattern that calls itself whole' => ['pattern' => '/c(?R)b|(?:b)+?(?:(?:))/U', 'written' => '/c(?R)b|b+?/U', 'subject' => 'cbb'];
    }

    /**
     * Under the C locale the six white space characters are "\s", which a
     * part a call runs keeps written as a class.
     */
    #[Test]
    public function test_a_class_of_white_space_a_call_runs_is_left_as_written(): void
    {
        $pattern = '/([\t\n\x0B\f\r ]+b)c(?1)d/';

        // Outside the group the call runs, the class is written "\s".
        foreach ([' bcd', '  bcd', 'bcd', ' bc', ''] as $subject) {
            $this->assertSame(preg_match('/[\t\n\x0B\f\r ]+bc(?1)(d)/', $subject, $class), preg_match('/\s+bc(?1)(d)/', $subject, $shorthand), $subject);
            $this->assertSame($class, $shorthand, $subject);
        }

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: inside the
        // group the call runs, the interpreter finds " bc bd" with the class
        // and with "\s".
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), ' bc bc bd', $asWritten), preg_match(PcreInterpreter::pattern('/(\s+b)c(?1)d/'), ' bc bc bd', $asShorthand)]);
        $this->assertSame([' bc bd', ' bc bd'], [$asWritten[0], $asShorthand[0]]);

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: "\s+" made
        // possessive inside the group finds nothing with the JIT. A PHP of
        // its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, ' bc bc bd'));
            $this->assertSame(0, JitInAFreshProcess::matched('/(\s+b)c(?1)d/', ' bc bc bd'));
        }

        $target = PcreTarget::runtime()->withLocale('C');
        $this->assertSame('/\s+bc(?1)(d)/', self::modernized('/[\t\n\x0B\f\r ]+bc(?1)(d)/', $target));
        $this->assertSame($pattern, self::modernized($pattern, $target));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * A pattern none of whose calls runs a repeat is modernized as before:
     * written either way, it matches alike.
     *
     * @param non-empty-list<string> $subjects
     */
    #[Test]
    #[DataProvider('providePatternsWhoseCallsRunNoRepeat')]
    public function test_a_pattern_whose_calls_run_no_repeat_is_modernized(string $pattern, string $expected, array $subjects): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf($pattern, $subject), self::matchesOf($expected, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $expected, $subject));
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($expected), $subject), \sprintf('Oracle, interpreter: %s and %s differ on "%s".', $pattern, $expected, $subject));
        }
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($expected, $subjects[0]), \sprintf('Oracle, JIT: %s and %s differ on "%s".', $pattern, $expected, $subjects[0]));
        }

        $this->assertSame($expected, self::modernized($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($expected);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>}>
     */
    public static function providePatternsWhoseCallsRunNoRepeat(): iterable
    {
        yield 'a repeat written as a group before a call' => ['pattern' => '/(?:a)+b(?1)(c)/', 'expected' => '/a+b(?1)(c)/', 'subjects' => ['abcc', 'aabcc', 'bcc', 'abc', '']];
        yield 'a class of digits before a group a call runs' => ['pattern' => '/[0-9]+b(?1)(cd)/', 'expected' => '/\d+b(?1)(cd)/', 'subjects' => ['1bcdcd', '12bcdcd', 'bcdcd', '1bcd', '']];
        yield 'a group a call runs that repeats nothing' => ['pattern' => '/((?:a)b)c(?1)d/', 'expected' => '/(ab)c(?1)d/', 'subjects' => ['abcabd', 'abcabcabd', 'abcd', '']];
    }

    private static function modernized(string $pattern, ?PcreTarget $target = null): string
    {
        return RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer($target))->accept(PatternPrinter::asWritten());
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
