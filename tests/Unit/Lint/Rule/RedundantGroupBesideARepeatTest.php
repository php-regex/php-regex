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
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a character repeated before an atomic group, or a possessive
 * repeat of a group, that may match nothing possessive, as if the group
 * could not be skipped, and the brackets decide which. It judges the repeat
 * against what stands after it, no further than the first item that must
 * take a character: the brackets it reads on the way stay, a group it never
 * reaches goes as anywhere else.
 */
final class RedundantGroupBesideARepeatTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    private const ID = 'regex.lint.group.redundant';

    private const LETTERS = ['', 'a', 'aa', 'aaa', 'ab', 'aba', 'aab', 'aaba', 'ax', 'axa', 'aaxa', 'axba', 'aaxba', 'aca', 'aaca', 'acba', 'ac', 'aac', 'b', 'ba', 'baa', 'baba', 'abab', 'c', 'x', 'xaa', 'aaaa', 'ababa', 'baab'];

    /**
     * The pattern PHPStan reads the symbols of a file with, an "enum" among
     * its types.
     */
    private const SYMBOLS = <<<'REGEX'
        {
                    (?:
                        \b(?<![\$:>])(?:
                            (?: (?P<type>class|interface|trait|enum) \s++ (?P<name>[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\-]*+) )
                            | (?: (?P<function>function) \s++ (?:&\s*)? (?P<fname>[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\-]*+) \s*+ [&\(] )
                            | (?: (?P<constant>const) \s++ (?P<cname>[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\-]*+) \s*+ [^;] )
                            | (?: (?:\\)? (?P<define>define) \s*+ \( \s*+ ['"] (?P<dname>[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+(?:[\\]{1,2}[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+)*+) )
                            | (?: (?P<ns>namespace) (?P<nsname>\s++[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+(?:\s*+\\\s*+[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+)*+)? \s*+ [\{;] )
                        )
                    )
                }ix
        REGEX;

    /**
     * The pattern WordPress-Coding-Standards reads an unsupported
     * placeholder of a prepared SQL statement with.
     */
    private const PLACEHOLDER = <<<'REGEX'
        `(?:
                (?<!%)                     # Don't match a literal % (%%).
                (
                    %                          # Start of placeholder.
                    (?!                        # Negative look ahead.
                        %[^%]                       # Not a correct literal % (%%).
                        |
                        %%[dfFsi]                   # Nor a correct literal % (%%), followed by a simple placeholder.
                    )
                    (?:[0-9]+\\??\$)?+       # Optional ordering of the placeholders.
                    [+-]?+                     # Optional sign specifier.
                    (?:
                        (?:0|'.)?+                 # Optional padding specifier - excluding the space.
                        -?+                         # Optional alignment specifier.
                        [0-9]*+                     # Optional width specifier.
                        (?:\.(?:[ 0]|'.)?[0-9]+)?+ # Optional precision specifier with optional padding character.
                        |                      # Only recognize the space as padding in combination with a width specifier.
                        (?:[ ])?+                   # Optional space padding specifier.
                        -?+                         # Optional alignment specifier.
                        [0-9]++                     # Width specifier.
                        (?:\.(?:[ 0]|'.)?[0-9]+)?+ # Optional precision specifier with optional padding character.
                    )
                    (?![dfFsi])                # Negative look ahead: not one of the supported placeholders.
                    (?:[^ '"]*|$)             # but something else instead.
                )
            )`x
        REGEX;

    /**
     * The engine never reads the group on its way from a repeat to a group
     * it may skip: it writes the same matches with and without it, with and
     * without the JIT, and the group is reported. For an older release it is
     * not in some of them, which its JIT may misread by their shape.
     *
     * @param non-empty-list<string> $subjects     the first is one the pattern finds
     * @param string                 $reportedFrom the first release the group is reported for
     */
    #[Test]
    #[DataProvider('provideGroupsTheEngineDoesNotReadBesideARepeat')]
    public function test_a_group_the_engine_does_not_read_beside_a_repeat_is_reported(string $pattern, string $group, string $without, array $subjects, string $reportedFrom = '10.35'): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39, 10.40, 10.42 and 10.44.
        $this->assertNotSame($pattern, $without);
        foreach ($subjects as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($without, $subject), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $without, var_export($subject, true)));
            $this->assertSame(self::matched(PcreInterpreter::pattern($pattern), $subject), self::matched(PcreInterpreter::pattern($without), $subject), \sprintf('Oracle, interpreter: %s and %s differ on %s.', $pattern, $without, var_export($subject, true)));
        }

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subjects[0]), 'Oracle, JIT: the first subject is one the pattern finds.');
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($without, $subjects[0]), \sprintf('Oracle, JIT: %s and %s differ on %s.', $pattern, $without, var_export($subjects[0], true)));
        }

        foreach (['10.35', '10.37', '10.38', '10.40', '10.41', '10.42', '10.43', '10.44', '10.50'] as $release) {
            $this->assertSame(version_compare($release, $reportedFrom, '>='), \in_array($group, self::reportedGroups($pattern, ['pcre_version' => $release]), true), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, subjects: non-empty-list<string>, reportedFrom?: string}>
     */
    public static function provideGroupsTheEngineDoesNotReadBesideARepeat(): iterable
    {
        yield 'a group far before a possessive repeat of a group' => [
            'pattern' => '/(?:\\\\)?define [a-z]++ (?:,x)*+ /',
            'group' => '(?:\\\\)',
            'without' => '/\\\\?define [a-z]++ (?:,x)*+ /',
            'subjects' => ['\\define ab ,x ', 'define a ,x,x ', '\\\\define a  ', 'xdefine z ', 'define  ', 'define a,x ', '\\define', ''],
            'reportedFrom' => '10.41',
        ];
        yield 'the same in an alternative of a long pattern' => [
            'pattern' => self::SYMBOLS,
            'group' => '(?:\\\\)',
            'without' => str_replace('(?:\\\\)?', '\\\\?', self::SYMBOLS),
            'subjects' => ['\\define("A\\\\B", 1); define(\'c\', 2);', 'x = \\\\define ( "a_b\\c"', 'function &foo( ) { } namespace A \\ B;', 'enum Suit: string { const X = 1; }', '$a->define("x")', ''],
            'reportedFrom' => '10.43',
        ];
        yield 'a group repeated possessively behind a letter the repeat stops at' => ['pattern' => '/a+x(?:b)?+a/', 'group' => '(?:b)', 'without' => '/a+xb?+a/', 'subjects' => ['aaxba', ...self::LETTERS]];
        yield 'a repeat written as a group, a letter between it and the group' => ['pattern' => '/(?:a)+x(?:b)?+a/', 'group' => '(?:a)', 'without' => '/a+x(?:b)?+a/', 'subjects' => ['aaxa', ...self::LETTERS]];
        yield 'a group read after a repeat, a letter before the possessive group' => ['pattern' => '/a+(?:b)?x(?:,x)*+a/', 'group' => '(?:b)', 'without' => '/a+b?x(?:,x)*+a/', 'subjects' => ['aabx,x,xa', ...self::LETTERS, 'ax,xa', 'aax,a'], 'reportedFrom' => '10.41'];
        yield 'a group in an atomic group behind a letter' => ['pattern' => '/a+(?:c(?>(?:b)?))a/', 'group' => '(?:b)', 'without' => '/a+(?:c(?>b?))a/', 'subjects' => ['aacba', ...self::LETTERS]];
        yield 'an atomic group before the repeat, in a group read once' => ['pattern' => '/(?:(?>(?:b)?)a+)?a/', 'group' => '(?:b)', 'without' => '/(?:(?>b?)a+)?a/', 'subjects' => ['baaa', ...self::LETTERS]];
        yield 'the atomic group of the next round behind a letter' => ['pattern' => '/(?:c(?:(?>(?:b)?)a+)){2}/', 'group' => '(?:b)', 'without' => '/(?:c(?:(?>b?)a+)){2}/', 'subjects' => ['cbaacbaa', ...self::LETTERS, 'caca', 'cacaa', 'caacaa', 'cbacba'], 'reportedFrom' => '10.41'];
        yield 'a group behind a letter in the atomic group the repeat is read against' => ['pattern' => '/a+(?>c(?:b)?|)a/', 'group' => '(?:b)', 'without' => '/a+(?>cb?|)a/', 'subjects' => ['aacba', ...self::LETTERS]];
        yield 'an optional group a letter parts from the repeat the engine reads from' => ['pattern' => '/(?:c)?xa+(?>(?:b)?)a/', 'group' => '(?:c)', 'without' => '/c?xa+(?>(?:b)?)a/', 'subjects' => ['cxaba', ...self::LETTERS, 'xaba', 'cxaa', 'xaaba'], 'reportedFrom' => '10.41'];
        // A counted letter runs one way: PCRE2 has nothing to make possessive.
        yield 'a group repeated possessively after a letter counted' => ['pattern' => '/a{2}(?:b)?+a/', 'group' => '(?:b)', 'without' => '/a{2}b?+a/', 'subjects' => ['aaba', ...self::LETTERS]];
        // PCRE2 leaves a repeat that runs lazy as written: under "U" the
        // repeats written greedy run lazy.
        yield 'a group repeated possessively after a lazy repeat' => ['pattern' => '/a+?(?:b)?+a/', 'group' => '(?:b)', 'without' => '/a+?b?+a/', 'subjects' => ['aaba', ...self::LETTERS]];
        yield 'a lazy repeat written as a group' => ['pattern' => '/(?:a)+?(?:b)?+a/', 'group' => '(?:a)', 'without' => '/a+?(?:b)?+a/', 'subjects' => ['aa', ...self::LETTERS]];
        yield 'a group repeated possessively after a repeat written greedy under U' => ['pattern' => '/a+(?:b)?+a/U', 'group' => '(?:b)', 'without' => '/a+b?+a/U', 'subjects' => ['aa', ...self::LETTERS]];
    }

    /**
     * The engine reads the brackets on its way from a repeat to a group it
     * may skip: with and without them it tells the subject apart, with and
     * without the JIT, and the group is not reported.
     */
    #[Test]
    #[DataProvider('provideGroupsTheEngineReadsBesideARepeat')]
    public function test_a_group_the_engine_reads_beside_a_repeat_is_not_reported(string $pattern, string $group, string $without, string $subject = 'aa'): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39, 10.40, 10.42 and 10.44.
        $this->assertNotSame(preg_match($pattern, $subject), preg_match($without, $subject));
        $this->assertNotSame(preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($without), $subject));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matched($pattern, $subject), JitInAFreshProcess::matched($without, $subject), 'Oracle, JIT.');
        }

        $this->assertNotContains($group, self::reportedGroups($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, subject?: string}>
     */
    public static function provideGroupsTheEngineReadsBesideARepeat(): iterable
    {
        yield 'an optional letter between the repeat and the group' => ['pattern' => '/a+c?(?:b)?+a/', 'group' => '(?:b)', 'without' => '/a+c?b?+a/'];
        yield 'a repeat written as a group, an optional letter after it' => ['pattern' => '/(?:a)+c?(?:b)?+a/', 'group' => '(?:a)', 'without' => '/a+c?(?:b)?+a/'];
        yield 'an atomic group that opens a group, after an optional letter' => ['pattern' => '/a+(?:c?(?>(?:b)?))a/', 'group' => '(?:b)', 'without' => '/a+(?:c?(?>b?))a/'];
        yield 'a comment in a group of an atomic group' => ['pattern' => '/a+(?>(?:(?#c))|b)a/', 'group' => '(?:(?#c))', 'without' => '/a+(?>(?#c)|b)a/'];
        yield 'a letter before the repeat' => ['pattern' => '/xa+c?(?:b)?+a/', 'group' => '(?:b)', 'without' => '/xa+c?b?+a/', 'subject' => 'xaa'];
        yield 'a letter after the atomic group, in the group it opens' => ['pattern' => '/a+(?:(?>(?:b)?)a)c/', 'group' => '(?:b)', 'without' => '/a+(?:(?>b?)a)c/', 'subject' => 'aac'];
        yield 'a repeat that ends a counted group' => ['pattern' => '/(?:a+){2}(?:b)?+a/', 'group' => '(?:b)', 'without' => '/(?:a+){2}b?+a/', 'subject' => 'aaa'];
        // A counted group is compiled once per round: the repeat of one
        // round stands before the atomic group of the next.
        yield 'the atomic group of the next round of a counted group' => ['pattern' => '/(?:(?>(?:b)?)a+){2}/', 'group' => '(?:b)', 'without' => '/(?:(?>b?)a+){2}/'];
        yield 'the same, counted with no upper bound' => ['pattern' => '/(?:(?>(?:b)?)a+){2,}/', 'group' => '(?:b)', 'without' => '/(?:(?>b?)a+){2,}/'];
        yield 'a repeat written as a group before the atomic group of the next round' => ['pattern' => '/(?:(?>(?:b)?)(?:a)+){2}/', 'group' => '(?:a)', 'without' => '/(?:(?>(?:b)?)a+){2}/'];
        yield 'the atomic group of the next round, in a group of the counted one' => ['pattern' => '/(?:c?(?:(?>(?:b)?)a+)){2}/', 'group' => '(?:b)', 'without' => '/(?:c?(?:(?>b?)a+)){2}/'];
        // Under "U" the repeats written lazy run greedy.
        yield 'a repeat written lazy under U' => ['pattern' => '/a+?(?:b)?+a/U', 'group' => '(?:b)', 'without' => '/a+?b?+a/U'];
        yield 'a repeat written lazy after an inline U' => ['pattern' => '/(?U)a+?(?:b)?+a/', 'group' => '(?:b)', 'without' => '/(?U)a+?b?+a/'];
    }

    /**
     * Brackets that stand where the engine reads, on its way from a repeat
     * to a group it may skip, are kept though it reads the two patterns
     * alike today: which of them it reads to decide is not told from the
     * outside. So is a group anywhere in a pattern whose calls run a repeat,
     * which the JIT reads whole.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideGroupsKeptWhereTheEngineReads')]
    public function test_a_group_where_the_engine_reads_is_kept(string $pattern, string $group, string $without, array $subjects): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the two match alike on these.
        $this->assertNotSame($pattern, $without);
        foreach ($subjects as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($without, $subject), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $without, var_export($subject, true)));
        }

        $this->assertNotContains($group, self::reportedGroups($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, subjects: list<string>}>
     */
    public static function provideGroupsKeptWhereTheEngineReads(): iterable
    {
        yield 'a group between the repeat and the atomic group' => ['pattern' => '/a+(?:b)?(?>(?:c)?)a/', 'group' => '(?:b)', 'without' => '/a+b?(?>(?:c)?)a/', 'subjects' => self::LETTERS];
        yield 'a group repeated possessively, right after a possessive repeat' => [
            'pattern' => self::PLACEHOLDER,
            'group' => '(?:[ ])',
            'without' => str_replace('(?:[ ])?+', '[ ]?+', self::PLACEHOLDER),
            'subjects' => ['%1$ 5x', '% 5x', '%+ -12.\'x4q', '%%d', '% d', '%5.2z %-08k', 'a%1\\$ 3y', ''],
        ];
        yield 'a group of a round that may run again' => ['pattern' => '/(?:(?>(?:b)?)a+)+/', 'group' => '(?:b)', 'without' => '/(?:(?>b?)a+)+/', 'subjects' => self::LETTERS];
        yield 'a group outside the group a call runs, which repeats' => ['pattern' => '/(?:a)+b(?1)(c+d)/', 'group' => '(?:a)', 'without' => '/a+b(?1)(c+d)/', 'subjects' => ['abcdcd', 'aabccdcd', 'bcdccd', 'abcd', '']];
    }

    /**
     * A pattern that holds a call is read whole, as before: PCRE2's JIT
     * misses matches of a repeat made possessive where a call runs, and
     * taking a group out of such a pattern may make one.
     */
    #[Test]
    public function test_a_pattern_that_holds_a_call_is_read_whole(): void
    {
        $pattern = '/((?:a)+b)c(?1)dx*(?>y?)/';
        $without = '/(a+b)c(?1)dx*(?>y?)/';

        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39 to 10.44: the
        // interpreter finds "abcabd" in both.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), 'abcabcabd'), preg_match(PcreInterpreter::pattern($without), 'abcabcabd')]);

        // Oracle, PCRE2 10.39 to 10.49: with the JIT, "a+" made possessive
        // inside the group the call runs finds nothing.
        if (self::runsTheJit()) {
            $this->assertSame([1, 0], [JitInAFreshProcess::matched($pattern, 'abcabcabd'), JitInAFreshProcess::matched($without, 'abcabcabd')]);
        }

        // The same pattern without the call has no brackets the engine
        // reads beside a repeat: the group goes.
        $this->assertSame([1, 1], [preg_match('/((?:a)+b)cdx*(?>y?)/', 'abcd'), preg_match('/(a+b)cdx*(?>y?)/', 'abcd')]);
        $this->assertContains('(?:a)', self::reportedGroups('/((?:a)+b)cdx*(?>y?)/'));

        $this->assertNotContains('(?:a)', self::reportedGroups($pattern));

        // Read whole, a group that is no repeat's and stands in no group
        // the engine may skip decides nothing, a call or not.
        $this->assertSame([1, 1], [preg_match('/(?:a)b+(?>c?)(x)(?1)/', 'abbcxx'), preg_match('/ab+(?>c?)(x)(?1)/', 'abbcxx')]);
        $this->assertContains('(?:a)', self::reportedGroups('/(?:a)b+(?>c?)(x)(?1)/'));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($without);
    }

    /**
     * How the whole pattern is written decides what the JIT finds of a
     * repeat inside a group a call runs: a group anywhere else in such a
     * pattern is kept, though the engine reads none of it beside a repeat.
     */
    #[Test]
    #[DataProvider('provideGroupsOfAPatternWhoseCallsRunARepeat')]
    public function test_a_group_of_a_pattern_whose_calls_run_a_repeat_is_not_reported(string $pattern, string $group, string $without, string $subject): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39 to 10.44: the
        // interpreter reads the two alike.
        [, $read] = self::matched(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame([1, $read], self::matched(PcreInterpreter::pattern($without), $subject));

        // Oracle, PCRE2 10.39 to 10.49: with the JIT, the pattern as written
        // finds what the interpreter finds, and the one without the group
        // does not.
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertNotSame($read, JitInAFreshProcess::matches($without, $subject));
        }

        $this->assertNotContains($group, self::reportedGroups($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($without);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, subject: string}>
     */
    public static function provideGroupsOfAPatternWhoseCallsRunARepeat(): iterable
    {
        $subject = 'aabcaabcabd';
        yield 'an optional group after an empty one' => ['pattern' => '/(?:)(?:a)?(?<q>a+b)c(?&q)d/', 'group' => '(?:a)', 'without' => '/(?:)a?(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'an optional group inside a group' => ['pattern' => '/(?:(?:)(?:c)?)c??(?<q>a+b)c(?&q)d/', 'group' => '(?:c)', 'without' => '/(?:(?:)c?)c??(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'an optional group before a possessive repeat' => ['pattern' => '/(?:(?:a)?)c?+(?<q>a+b)c(?&q)d/', 'group' => '(?:a)', 'without' => '/(?:a?)c?+(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a class repeated possessively' => ['pattern' => '/(?:[b])?+c*+(?<q>a+b)c(?&q)d/s', 'group' => '(?:[b])', 'without' => '/[b]?+c*+(?<q>a+b)c(?&q)d/s', 'subject' => $subject];
        yield 'an optional group under i' => ['pattern' => '/(?:a)?(?<q>a+b)c(?&q)d/i', 'group' => '(?:a)', 'without' => '/a?(?<q>a+b)c(?&q)d/i', 'subject' => $subject];
        yield 'a group repeated before a lazy repeat' => ['pattern' => '/(?:a)*a??(?<q>a+b)c(?&q)d/s', 'group' => '(?:a)', 'without' => '/a*a??(?<q>a+b)c(?&q)d/s', 'subject' => $subject];
        yield 'a repeated group in a branch' => ['pattern' => '/(?:b?c|c??(?:a)+)(?<q>a+b)c(?&q)d/', 'group' => '(?:a)', 'without' => '/(?:b?c|c??a+)(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a possessive group before an empty one' => ['pattern' => '/(?:b)?+a(?:)(?<q>a+b)c(?&q)d/', 'group' => '(?:b)', 'without' => '/b?+a(?:)(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a possessive group before a character' => ['pattern' => '/(?:b)?+a(?<q>a+b)c(?&q)d/', 'group' => '(?:b)', 'without' => '/b?+a(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a possessive group under U' => ['pattern' => '/(?:b)?+c?(?<q>a+b)c(?&q)d/U', 'group' => '(?:b)', 'without' => '/b?+c?(?<q>a+b)c(?&q)d/U', 'subject' => $subject];
        yield 'an optional group under s' => ['pattern' => '/(?:c)?(?<q>a+b)c(?&q)d/s', 'group' => '(?:c)', 'without' => '/c?(?<q>a+b)c(?&q)d/s', 'subject' => $subject];
        yield 'a group repeated any number of times' => ['pattern' => '/(?:c)*(?<q>a+b)c(?&q)d/s', 'group' => '(?:c)', 'without' => '/c*(?<q>a+b)c(?&q)d/s', 'subject' => $subject];
        yield 'a possessive group after (?i)' => ['pattern' => '/(?i)(?:b)?+c?(?<q>a+b)c(?&q)d/', 'group' => '(?:b)', 'without' => '/(?i)b?+c?(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a lazy group after (?U)' => ['pattern' => '/(?U)(?:a)+?(?<q>a+b)c(?&q)d/', 'group' => '(?:a)', 'without' => '/(?U)a+?(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a repeated group after a class' => ['pattern' => '/[ab]?(?:a)+(?<q>a+b)c(?&q)d/s', 'group' => '(?:a)', 'without' => '/[ab]?a+(?<q>a+b)c(?&q)d/s', 'subject' => $subject];
        yield 'an optional group inside a capture' => ['pattern' => '/a??(a*(?:b)?a)(?<q>a+b)c(?&q)d/', 'group' => '(?:b)', 'without' => '/a??(a*b?a)(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a repeated group after an optional character' => ['pattern' => '/a?(?:a)+(?<q>a+b)c(?&q)d/', 'group' => '(?:a)', 'without' => '/a?a+(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a repeated group after an empty one' => ['pattern' => '/a(?:)(?:a)*(?<q>a+b)c(?&q)d/', 'group' => '(?:a)', 'without' => '/a(?:)a*(?<q>a+b)c(?&q)d/', 'subject' => $subject];
        yield 'a lazy group under U' => ['pattern' => '/a(?:a)*?(?<q>a+b)c(?&q)d/U', 'group' => '(?:a)', 'without' => '/aa*?(?<q>a+b)c(?&q)d/U', 'subject' => $subject];
        yield 'a group repeated no time' => ['pattern' => '/(?:x){0}(a+b)c(?1)d/', 'group' => '(?:x)', 'without' => '/x{0}(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'an optional group after a lazy class' => ['pattern' => '/[a]+?(?:b)?(a*b)c(?1)d/m', 'group' => '(?:b)', 'without' => '/[a]+?b?(a*b)c(?1)d/m', 'subject' => 'aabcaabcaabd'];
        yield 'a repeated group between two repeats' => ['pattern' => '/a?(?:a)+a+(a*b)c(?1)d/', 'group' => '(?:a)', 'without' => '/a?a+a+(a*b)c(?1)d/', 'subject' => 'abaabcaabcabd'];
    }

    /**
     * Which brackets decide is read once for the pattern, whatever the
     * number of its groups the rules ask about: read again for each, a
     * pattern of n groups beside one the engine may skip cost n² (250 then
     * 1,000 groups: 2 s then 25 s to 41 s).
     *
     * They are linted for PCRE2 10.44: up to 10.42 the JIT may misread some of
     * these patterns as they would read with the hint, and none is given.
     *
     * @param string $edited          the unit without the group, or the repeat, the rule is about
     * @param int    $findingsPerUnit how many of its groups the rule names, one of quantifier.emptyRepeat with its hint
     */
    #[Test]
    #[DataProvider('provideManyGroupsBesideOneTheEngineMaySkip')]
    public function test_many_groups_beside_one_the_engine_may_skip_are_linted_in_linear_time(string $unit, string $edited, string $tail, string $rule, int $findingsPerUnit): void
    {
        // An earlier pattern may have turned the JIT off: asked, it runs again.
        self::runsTheJit();

        // Oracle: the engine reads the two alike, with the JIT and without.
        $found = 0;
        foreach (self::strings('abxc', 6) as $subject) {
            foreach ([static fn (string $pattern): string => $pattern, PcreInterpreter::pattern(...)] as $engine) {
                $read = self::matched($engine('/'.$unit.$unit.$tail.'/'), $subject);
                $this->assertSame($read, self::matched($engine('/'.$edited.$edited.$tail.'/'), $subject), $edited.' on '.$subject);
                $found += (int) $read[0];
            }
        }
        $this->assertGreaterThan(0, $found);

        // Parsed before: only the reading of the rules is timed.
        $size = 1000;
        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.44']);
        $tree = $parser->parse('/'.str_repeat($unit, 4 * $size).$tail.'/');
        $linter = new PatternLinter($parser->target(), [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));

        $this->assertLinearTime(static function () use ($tree, $linter): void {
            $linter->analyze($tree);
        }, $size, $unit.' before "'.$tail.'"');

        $findings = $linter->analyze($tree);
        $this->assertCount($findingsPerUnit * 4 * $size, $findings);
        if ('quantifier.emptyRepeat' === $rule) {
            $this->assertSame([], array_filter($findings, static fn (RuleViolation $finding): bool => null === $finding->hint));
        }

        // Without the JIT, the interpreter alone has answered above.
        $this->requiresJit($unit);
    }

    /**
     * @return iterable<string, array{unit: string, edited: string, tail: string, rule: string, findingsPerUnit: int}>
     */
    public static function provideManyGroupsBesideOneTheEngineMaySkip(): iterable
    {
        yield 'a repeat of a repeat the engine reads' => ['unit' => '(?>(?:a*)+)x', 'edited' => '(?>a*)x', 'tail' => '', 'rule' => 'quantifier.emptyRepeat', 'findingsPerUnit' => 1];
        yield 'a repeat of a repeat it never reaches' => ['unit' => '(?:a*)+x', 'edited' => 'a*x', 'tail' => '(?>b?)', 'rule' => 'quantifier.emptyRepeat', 'findingsPerUnit' => 1];
        yield 'a repeated group it never reaches' => ['unit' => '(?:a)+x', 'edited' => 'a+x', 'tail' => '(?>b?)', 'rule' => 'group.redundant', 'findingsPerUnit' => 1];
        // Nothing is lost there either: no group is named in a pattern whose
        // call may run a repeat, whatever the group does.
        yield 'a repeated group in a pattern that holds a call' => ['unit' => '(?:a)+x', 'edited' => 'a+x', 'tail' => '(?>b?)(c)(?1)', 'rule' => 'group.redundant', 'findingsPerUnit' => 0];
        yield 'an empty group' => ['unit' => 'a+(?:)(?>b?)x', 'edited' => 'a+(?>b?)x', 'tail' => '', 'rule' => 'group.empty', 'findingsPerUnit' => 1];
        yield 'a counted group for each' => ['unit' => '(?:(?>(?:b)?)x){2}', 'edited' => '(?:(?>b?)x){2}', 'tail' => '', 'rule' => 'group.redundant', 'findingsPerUnit' => 1];
    }

    /**
     * Every string of the letters, up to a length.
     *
     * @return iterable<string>
     */
    private static function strings(string $letters, int $length): iterable
    {
        $strings = [''];
        for ($size = 0; $size <= $length; $size++) {
            yield from $strings;
            $longer = [];
            foreach ($size < $length ? $strings : [] as $string) {
                foreach (str_split($letters) as $letter) {
                    $longer[] = $string.$letter;
                }
            }
            $strings = $longer;
        }
    }

    /**
     * What preg_match() answers, with the text and the offset of the match
     * and of each group.
     *
     * @return array{int|false, array<array-key, mixed>}
     */
    private static function matched(string $pattern, string $subject): array
    {
        $result = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);

        return [$result, $matches];
    }

    /**
     * The groups the rule reports in the pattern, as each message quotes
     * them.
     *
     * @param array{pcre_version?: string} $options those of the release asked for, the one that runs without them
     *
     * @return list<string>
     */
    private static function reportedGroups(string $pattern, array $options = []): array
    {
        $groups = [];
        foreach (Regex::create(['cache' => null, ...$options])->lint($pattern) as $violation) {
            if (self::ID === $violation->id && 1 === preg_match('/^Redundant non-capturing group "(.+)" at offset \d+; it can be removed without changing behavior\.$/', $violation->message, $quoted)) {
                $groups[] = $quoted[1];
            }
        }

        return $groups;
    }
}
