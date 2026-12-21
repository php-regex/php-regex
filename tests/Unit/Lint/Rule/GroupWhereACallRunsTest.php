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

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat possessive by the brackets the pattern writes around
 * it, and inside a group a call runs its JIT then misses matches its
 * interpreter finds: "/(a+b)c(?1)d/" finds nothing in "abcabcabd" with the
 * JIT, where "/((?:a)+b)c(?1)d/" finds "abcabd". A group anywhere in a
 * pattern whose calls run something repeated some number of times is
 * neither redundant nor empty.
 */
final class GroupWhereACallRunsTest extends TestCase
{
    use PcreGates;

    private const REDUNDANT = 'regex.lint.group.redundant';

    private const EMPTY = 'regex.lint.group.empty';

    /**
     * @param string $subject one the two tell apart with the JIT
     */
    #[Test]
    #[DataProvider('provideGroupsWhereACallRunsARepeat')]
    public function test_a_group_where_a_call_runs_a_repeat_is_not_reported(string $pattern, string $group, string $without, string $id, string $subject): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: the
        // interpreter finds a match of each in the subject.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($without), $subject)], \sprintf('Oracle, interpreter: %s or %s finds nothing in "%s".', $pattern, $without, $subject));

        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49. A PHP of its
        // own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subject), \sprintf('Oracle, JIT: %s finds nothing in "%s".', $pattern, $subject));
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($without, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $without, $subject));
        }

        $this->assertNotContains($group, self::reported($pattern, $id));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($without);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, id: string, subject: string}>
     */
    public static function provideGroupsWhereACallRunsARepeat(): iterable
    {
        yield 'a repeat written as a group' => ['pattern' => '/((?:a)+b)c(?1)d/', 'group' => '(?:a)', 'without' => '/(a+b)c(?1)d/', 'id' => self::REDUNDANT, 'subject' => 'abcabcabd'];
        yield 'a group after a repeat' => ['pattern' => '/(a+(?:b))c(?1)d/', 'group' => '(?:b)', 'without' => '/(a+b)c(?1)d/', 'id' => self::REDUNDANT, 'subject' => 'abcabcabd'];
        yield 'a group around a repeat' => ['pattern' => '/((?:a+)b)c(?1)d/', 'group' => '(?:a+)', 'without' => '/(a+b)c(?1)d/', 'id' => self::REDUNDANT, 'subject' => 'abcabcabd'];
        yield 'a repeat called by name' => ['pattern' => '/(?<n>(?:a)+b)c(?&n)d/', 'group' => '(?:a)', 'without' => '/(?<n>a+b)c(?&n)d/', 'id' => self::REDUNDANT, 'subject' => 'abcabcabd'];
        yield 'an empty group after a repeat' => ['pattern' => '/(a+(?:)c)x(?1)d/', 'group' => '(?:)', 'without' => '/(a+c)x(?1)d/', 'id' => self::EMPTY, 'subject' => 'acxacxacd'];
    }

    /**
     * In a pattern that calls itself whole, PCRE2 up to 10.49 makes a repeat
     * at its end possessive with the JIT: "~x(?R)a|a*~" finds the empty
     * string in "xaa", where "~x(?R)a|(?:a)*~" finds "xaa". From 10.50 the
     * repeat is left as written (PCRE2#1034), and both find "xaa". The group
     * is reported for a target of 10.50, and not for an older one.
     */
    #[Test]
    public function test_a_group_at_the_end_of_a_pattern_that_calls_itself_whole_is_reported_from_pcre2_10_50(): void
    {
        $pattern = '/x(?R)a|(?:a)*/';
        $without = '/x(?R)a|a*/';
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), 'xaa'), preg_match(PcreInterpreter::pattern($without), 'xaa')], 'Oracle, interpreter: each finds a match.');

        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, 'xaa'), 'Oracle, JIT: the group finds a match.');
            if (PcreTarget::runtime()->pcreAtLeast('10.50')) {
                $this->assertSame(JitInAFreshProcess::matches($pattern, 'xaa'), JitInAFreshProcess::matches($without, 'xaa'), 'Oracle, JIT of PCRE2 10.50: the two write the same.');
            } else {
                $this->assertNotSame(JitInAFreshProcess::matches($pattern, 'xaa'), JitInAFreshProcess::matches($without, 'xaa'), 'Oracle, JIT up to PCRE2 10.49: the two write the same.');
            }
        }

        $this->assertNotContains('(?:a)', self::reported($pattern, self::REDUNDANT, '10.49'));
        $this->assertContains('(?:a)', self::reported($pattern, self::REDUNDANT, '10.50'));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($without);
    }

    /**
     * A group in a pattern whose calls run nothing repeated some number of
     * times is reported as before.
     *
     * @param non-empty-list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideGroupsBesideACall')]
    public function test_a_group_beside_a_call_is_reported_where_no_repeat_runs_some_number_of_times_inside_it(string $pattern, string $group, string $without, string $id, array $subjects): void
    {
        // Oracle, PCRE2 10.49.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf($pattern, $subject), self::matchesOf($without, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $without, $subject));
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($without), $subject), \sprintf('Oracle, interpreter: %s and %s differ on "%s".', $pattern, $without, $subject));
        }
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($without, $subjects[0]), \sprintf('Oracle, JIT: %s and %s differ on "%s".', $pattern, $without, $subjects[0]));
        }

        $this->assertContains($group, self::reported($pattern, $id));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($without);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, id: string, subjects: non-empty-list<string>}>
     */
    public static function provideGroupsBesideACall(): iterable
    {
        yield 'a repeat written as a group before a call' => ['pattern' => '/(?:a)+b(?1)(c)/', 'group' => '(?:a)', 'without' => '/a+b(?1)(c)/', 'id' => self::REDUNDANT, 'subjects' => ['abcc', 'aabcc', 'bcc', 'abc', '']];
        yield 'a group counted to one number in the group a call runs' => ['pattern' => '/((?:a){2}b)c(?1)d/', 'group' => '(?:a)', 'without' => '/(a{2}b)c(?1)d/', 'id' => self::REDUNDANT, 'subjects' => ['aabcaabcaabd', 'aabcaabd', 'abcabd', '']];
        yield 'an empty group before a call' => ['pattern' => '/a+(?:)c(?1)(x)/', 'group' => '(?:)', 'without' => '/a+c(?1)(x)/', 'id' => self::EMPTY, 'subjects' => ['acxx', 'aacxx', 'cxx', 'acx', '']];
    }

    /**
     * The groups the rule reports in the pattern, as each message quotes
     * them.
     *
     * @return list<string>
     */
    private static function reported(string $pattern, string $id, ?string $pcre = null): array
    {
        $groups = [];
        foreach (Regex::create(null === $pcre ? ['cache' => null] : ['cache' => null, 'php_version' => '8.4', 'pcre_version' => $pcre])->lint($pattern) as $violation) {
            if ($id === $violation->id && 1 === preg_match('/^(?:Redundant non-capturing group|Empty group) "(.+)"/', $violation->message, $quoted)) {
                $groups[] = $quoted[1];
            }
        }

        return $groups;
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
