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

use PHPRegex\Automata\Transform\JitMisreading;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The patterns the JIT of a release may misread. Every pattern it does
 * misread is told; so are others beside them, which it reads right: the
 * answer refuses a rewrite, and one refused costs less than a match lost.
 */
final class JitMisreadingTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    private const BEFORE_10_38 = ['10.35', '10.37'];

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    private const BEFORE_10_50 = ['10.35', '10.37', '10.42', '10.44', '10.49'];

    /**
     * @param string       $subject one the JIT of the releases misread reads otherwise than the interpreter
     * @param list<string> $told    the releases the pattern is told for (JitReadings)
     * @param list<string> $misread those whose JIT does misread it, among them
     */
    #[Test]
    #[DataProvider('providePatternsTheJitMayMisread')]
    public function test_a_pattern_the_jit_may_misread_is_told(string $pattern, string $subject, array $told, array $misread): void
    {
        // Oracle: the JIT parts from the interpreter on those releases only.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        if (self::runsTheJit()) {
            $this->assertSame(self::runsOneOf($misread), $read !== JitInAFreshProcess::matches($pattern, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertSame(self::countsFor($release, $told), self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, told: list<string>, misread: list<string>}>
     */
    public static function providePatternsTheJitMayMisread(): iterable
    {
        // A repeat after a choice of several lengths.
        $rows = [
            'after a longer alternative, then a shorter one' => ['/(?:19|1)\d+99/', '1999'],
            'the group captures' => ['/(19|1)\d+99/', '1999'],
            'the group is named' => ['/(?<year>19|1)\d+99/', '1999'],
            'the group resets its numbers' => ['/(?|19|1)\d+99/', '1999'],
            'the group is counted once' => ['/(?:19|1){1}\d+99/', '1999'],
            'the group a group holds' => ['/((?:19|1))\d+99/', '1999'],
            'the repeat stands in a group' => ['/(?:19|1)(\d+)99/', '1999'],
            'an alternative is empty' => ['/(b|)b*b/', 'b'],
            'an alternative is an anchor' => ['/(?:b|^)x*b/', 'b'],
            'the shorter alternative starts further on' => ['/(?:abac|b)a*c.d/', 'abaccd'],
            'the repeat is lazy' => ['/(?:19|1)\d+?99/', '1999'],
            'the repeat is possessive' => ['/(a|)b*+a/', 'a'],
            'any character' => ['/(?:19|1)[\s\S]+99/', '1999'],
            'under u' => ['/(?:é|^)x*é/u', 'é'],
            'in bytes' => ['/(?:é|^)x*é/', 'é'],
            'a start of line' => ['/^(?:19|1)\d+99/m', '1999'],
            'a start of line set inside' => ['/(?m)^(?:19|1)\d+99/', '1999'],
            'a start of line set in the alternative before' => ['/^(?m)x|^(?:19|1)\d+99/', "\n1999"],
            'an empty group before the anchor' => ['/(?:)^(?:19|1)\d+99/', '1999'],
            'no auto-possession' => ['/(*NO_AUTO_POSSESS)(?:19|1)\d+99/', '1999'],
            'a character read once between' => ['/(?:19|1)\d{1}\d+99/', '19199'],
            'a repeat that comes round after the one beside it' => ['/(?:b|^)(?:b*?a?){3}b+/', 'b'],
            'a group that sets no option before the anchor' => ['/(?i:)^(?:19|1)\d+99/', '1999'],
            'a group that holds nothing without m before the anchor' => ['/(?-m:)^(?:19|1)\d+99/m', '1999'],
            'a run after a group that holds an option and a comment alone' => ['/(?:(?i)(?#c))(?:19|1)\d+99/', '1999'],
            // In what is atomic.
            'an alternative left once it matched' => ['/(?>9+1|9)91/', '9991'],
            'a lazy repeat in an atomic group' => ['/(?>9+?)1/', '991'],
            'a repeat U makes lazy in an atomic group' => ['/(?>9+)1/U', '991'],
            'a repeat an option makes lazy in an atomic group' => ['/(?U)(?>9+)1/', '991'],
            'a lazy repeat in a group counted possessively' => ['/(?:9+?){2}+1/', '9991'],
            'a lazy repeat in a group counted once possessively' => ['/(?:9+?){1}+1/', '991'],
            'an alternative of a group counted once possessively' => ['/(?:9+1|9){1}+91/', '9991'],
            'a lazy repeat in a group repeated possessively, twice or more' => ['/(?:a+?a){2,}+b/', 'aaaaab'],
            'an alternative of an atomic group an atomic group holds' => ['/(?>(?>9+)1|9)91/', '9991'],
        ];
        foreach ($rows as $name => [$pattern, $subject]) {
            yield $name => ['pattern' => $pattern, 'subject' => $subject, 'told' => self::BEFORE_10_43, 'misread' => self::BEFORE_10_43];
        }

        // Some of those releases read these right.
        yield 'five groups deep' => ['pattern' => '/(((((?:19|1)\d+))))99/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => ['10.35']];
        yield 'an optional character between' => ['pattern' => '/(?:19|1)a?\d+99/', 'subject' => '11 1199', 'told' => self::BEFORE_10_43, 'misread' => self::BEFORE_10_38];
        yield 'a count from two that starts an atomic group again' => ['pattern' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'told' => self::BEFORE_10_43, 'misread' => ['10.42']];
        yield 'an item before the repeat of an atomic group' => ['pattern' => '/(?>.??b*)aa/', 'subject' => 'bxaa', 'told' => self::BEFORE_10_43, 'misread' => ['10.42']];
        yield 'an item before the repeat of a group counted possessively' => ['pattern' => '/(?:.??b*){2}+a/', 'subject' => 'bxa', 'told' => self::BEFORE_10_43, 'misread' => ['10.42']];

        // Every release reads these right.
        yield 'the shorter alternative comes first' => ['pattern' => '/(?:1|19)\d+99/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a count from two' => ['pattern' => '/(?:19|1)\d{2,}99/', 'subject' => '19999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'an item repeated no time between' => ['pattern' => '/(b(?:x){0}|)b*b/', 'subject' => 'b', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a repeat of a choice of characters before the last alternative of an atomic group' => ['pattern' => '/(?>(?:9|8)+1|9+)91/', 'subject' => '9991', 'told' => self::BEFORE_10_43, 'misread' => []];

        // Up to 10.37, a repeat after an item of any length.
        yield 'digits after a grapheme cluster' => ['pattern' => '/\X\d+99/', 'subject' => '99a999', 'told' => self::BEFORE_10_38, 'misread' => self::BEFORE_10_38];
        yield 'a run after an optional character' => ['pattern' => '/x?[^b]+a/', 'subject' => 'abaa', 'told' => self::BEFORE_10_38, 'misread' => self::BEFORE_10_38];
        yield 'word characters after a sign' => ['pattern' => '/-?\w+a/', 'subject' => 'b ba', 'told' => self::BEFORE_10_38, 'misread' => self::BEFORE_10_38];
        yield 'a run after a possessive one in an atomic group' => ['pattern' => '/(?>a*+\w+b)/', 'subject' => 'b bb', 'told' => self::BEFORE_10_38, 'misread' => ['10.37']];
        yield 'a run after another' => ['pattern' => '/x*y*\w+a/', 'subject' => 'b ba', 'told' => self::BEFORE_10_38, 'misread' => ['10.37']];
        yield 'a run after a count' => ['pattern' => '/c{3}[^b]+a/', 'subject' => 'cccabcccaa', 'told' => self::BEFORE_10_38, 'misread' => self::BEFORE_10_38];
        yield 'a greedy repeat alone in an atomic group, after another repeat' => ['pattern' => '/a+(?>9+)1/', 'subject' => 'a991', 'told' => self::BEFORE_10_38, 'misread' => []];
        yield 'a greedy repeat alone in an atomic group, after a lookahead' => ['pattern' => '/(?=9)(?>9+)1/', 'subject' => '991', 'told' => self::BEFORE_10_38, 'misread' => []];
        yield 'a greedy repeat alone in an atomic group, in a group that comes round' => ['pattern' => '/(?:[13](?>9+)){2}1/', 'subject' => '199391', 'told' => self::BEFORE_10_38, 'misread' => []];
        yield 'a repeated group after an optional character' => ['pattern' => '/x?(?:[^b])*a/', 'subject' => 'abaa', 'told' => self::BEFORE_10_38, 'misread' => []];

        // A verb gives up the start of the match, and the run with it.
        yield 'a prune after a lazy repeat' => ['pattern' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a named then after a lazy repeat' => ['pattern' => '/b+?(*THEN:n)ab/', 'subject' => 'bbab', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a skip after a lazy repeat, before an alternative' => ['pattern' => '/b+?(*SKIP)ba|/', 'subject' => 'bb', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'an item before a repeat a prune gives up' => ['pattern' => '/.??b*(*PRUNE)aa/', 'subject' => 'bxaa', 'told' => self::BEFORE_10_50, 'misread' => ['10.42', '10.44', '10.49']];
        yield 'a prune after a count and a lazy repeat' => ['pattern' => '/[xb]{2}b+?(*PRUNE)ab/', 'subject' => 'bbbbab', 'told' => self::BEFORE_10_50, 'misread' => ['10.44', '10.49']];
        yield 'a then after a possessive repeat and a lazy one' => ['pattern' => '/[^b]*+b+?(*THEN)a/', 'subject' => 'bba', 'told' => self::BEFORE_10_50, 'misread' => ['10.49']];
        yield 'a prune in a group of one repeat' => ['pattern' => '/(?:b+?(*PRUNE)ab)*c/', 'subject' => 'bbabc', 'told' => self::BEFORE_10_50, 'misread' => []];

        // From 10.45 to 10.49, under UTF, a count beside a choice.
        yield 'a type counted after a longer alternative, then a shorter one' => ['pattern' => '/(?:ab|b)\w{2}/u', 'subject' => 'baa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'any character counted after an optional one' => ['pattern' => '/x?a.{2}/u', 'subject' => 'abc', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a type counted after a character repeated two or three times' => ['pattern' => '/b{2,3}b\w{2}/u', 'subject' => 'bbbaa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'any character counted after one repeated lazily, two or three times' => ['pattern' => '/b{2,3}?b.{2}/u', 'subject' => 'bbbaa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a type counted after alternatives, UTF set in the pattern' => ['pattern' => '/(*UTF)(*UCP)(?:ab|b)\w{2,}+/', 'subject' => 'baa', 'told' => ['10.35', '10.37', '10.42', '10.49'], 'misread' => ['10.49']];
        yield 'a type counted before the choice' => ['pattern' => '/\w{2}(?:ab|b)/u', 'subject' => 'aab', 'told' => ['10.49'], 'misread' => []];

        // And in bytes, the count of one of six types.
        yield 'horizontal spaces counted after a character repeated two or three times' => ['pattern' => '/b{2,3}b\h{2}/', 'subject' => 'bbb  ', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'horizontal spaces counted after an optional character' => ['pattern' => '/x?a\h{2}/', 'subject' => 'a  ', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'anything but a horizontal space, counted' => ['pattern' => '/x?a\H{2}/', 'subject' => 'abb', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'vertical spaces counted' => ['pattern' => '/x?a\v{2}/', 'subject' => "a\n\n", 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'anything but a vertical space, counted' => ['pattern' => '/x?a\V{2}/', 'subject' => 'abb', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'line breaks counted' => ['pattern' => '/x?a\R{2}/', 'subject' => "a\n\n", 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'grapheme clusters counted after a longer alternative, then a shorter one' => ['pattern' => '/(?:ab|b)\X{2}/', 'subject' => 'baa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'horizontal spaces counted in brackets' => ['pattern' => '/x?a(?:\h){2}/', 'subject' => 'a  ', 'told' => ['10.49'], 'misread' => []];
        yield 'horizontal spaces of a class, counted' => ['pattern' => '/x?a[\h]{2}/', 'subject' => 'a  ', 'told' => ['10.49'], 'misread' => []];
    }

    /**
     * A class that holds a property and that the match may skip counts among
     * the first characters the JIT looks for: after one character four
     * times on every release up to 10.50, on 10.40 after any four.
     */
    #[Test]
    #[DataProvider('providePropertiesInBytes')]
    public function test_a_property_in_bytes_beside_an_item_the_match_may_skip_is_told_for_every_release(string $pattern, string $subject, bool $missed): void
    {
        // Oracle, PCRE2 10.35 to 10.50: the engine finds the subject. The
        // JIT of 10.40 was seen to miss "abcd" on one processor alone.
        $this->assertSame([[$subject, 0]], self::matchesOf(PcreInterpreter::pattern($pattern), $subject));
        if (self::runsTheJit() && version_compare(\PCRE_VERSION, '10.51', '<') && ($missed || !str_starts_with(\PCRE_VERSION, '10.40'))) {
            $this->assertSame($missed ? [] : [[$subject, 0]], JitInAFreshProcess::matches($pattern, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertTrue(self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, missed: bool}>
     */
    public static function providePropertiesInBytes(): iterable
    {
        yield 'a property that may be skipped' => ['pattern' => '/aaaa[\pL]*/', 'subject' => 'aaaa', 'missed' => true];
        yield 'a property refused' => ['pattern' => '/----[^\p{L}]?/', 'subject' => '----', 'missed' => true];
        yield 'a type under UCP' => ['pattern' => '/(*UCP)a{4}[\w-]*/', 'subject' => 'aaaa', 'missed' => true];
        yield 'a group in brackets of its own' => ['pattern' => '/aaaa(?:[\p{L}\d])*/', 'subject' => 'aaaa', 'missed' => false];
        yield 'a class that holds a property' => ['pattern' => '/abcd[\p{L}\d]*/', 'subject' => 'abcd', 'missed' => false];
        yield 'a class of Unicode under UCP' => ['pattern' => '/(*UCP)abcd[\s\S]?/', 'subject' => 'abcd', 'missed' => false];
        yield 'the class in a group' => ['pattern' => '/abcd(?:[\p{L}\d])*/', 'subject' => 'abcd', 'missed' => false];
        yield 'the class to be written yet' => ['pattern' => '/abcd(?:\p{L}|\d)*/', 'subject' => 'abcd', 'missed' => false];
    }

    /**
     * Where "\r\n" ends a line and the pattern names neither character, no
     * match may start between the two: the JIT finds one there where it goes
     * straight to the characters a match starts with.
     */
    #[Test]
    #[DataProvider('provideNewlinesOfTwoCharacters')]
    public function test_a_pattern_under_a_newline_of_two_characters_is_told_for_every_release(string $pattern, bool $misread): void
    {
        // Oracle, PCRE2 10.35 to 10.50: the interpreter finds nothing.
        $this->assertSame([], self::matchesOf(PcreInterpreter::pattern($pattern), "a\r\nc"));
        if (self::runsTheJit() && version_compare(\PCRE_VERSION, '10.51', '<')) {
            $this->assertSame($misread ? [["\nc", 2]] : [], JitInAFreshProcess::matches($pattern, "a\r\nc"), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertTrue(self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, misread: bool}>
     */
    public static function provideNewlinesOfTwoCharacters(): iterable
    {
        yield 'any newline of one character, or the two' => ['pattern' => '/(*ANYCRLF)[^a]b?c/', 'misread' => true];
        yield 'the two characters alone' => ['pattern' => '/(*CRLF)[^a]b?c/', 'misread' => true];
        yield 'any newline of Unicode' => ['pattern' => '/(*ANY)[^a]b?c/', 'misread' => true];
        yield 'the last of two options' => ['pattern' => '/(*LF)(*ANYCRLF)[^a]b?c/', 'misread' => true];
        yield 'a start of line' => ['pattern' => '/(*ANYCRLF)^[^a]b?c/m', 'misread' => true];
        yield 'brackets around the character the match may skip' => ['pattern' => '/(*ANYCRLF)[^a](?:b)?c/', 'misread' => false];
        yield 'a character read in UTF' => ['pattern' => '/(*UTF)(*ANYCRLF)[^a]b?c/', 'misread' => false];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('providePatternsEveryJitReadsRight')]
    public function test_a_pattern_every_jit_reads_right_is_told_so(string $pattern, array $subjects): void
    {
        // Oracle, PCRE2 10.35, 10.37, 10.39, 10.40, 10.42, 10.44, 10.46 and
        // 10.50: the JIT finds what the interpreter finds.
        if (self::runsTheJit()) {
            foreach ($subjects as $subject) {
                $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), JitInAFreshProcess::matches($pattern, $subject), $subject);
            }
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertFalse(self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertFalse(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function providePatternsEveryJitReadsRight(): iterable
    {
        yield 'alternatives of one length' => ['pattern' => '/(?:99|19)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'alternatives of one length in a group that comes round' => ['pattern' => '/(?:a|b){3}\d*9/', 'subjects' => ['aba99', 'ab9']];
        yield 'a repeat before the choice' => ['pattern' => '/\d+(?:19|1)9/', 'subjects' => ['1999', '19199']];
        yield 'a repeat in one alternative' => ['pattern' => '/\d+9|1/', 'subjects' => ['1999', '1']];
        yield 'a count with an end' => ['pattern' => '/(?:19|1)\d{1,9}99/', 'subjects' => ['1999', '19999']];
        yield 'an optional character' => ['pattern' => '/(?:19|1)\d?99/', 'subjects' => ['1999', '199']];
        yield 'an atomic group that repeats nothing' => ['pattern' => '/(?>19|1)99/', 'subjects' => ['1999', '199']];
        yield 'a greedy repeat alone in an atomic group' => ['pattern' => '/(?>9+)1/', 'subjects' => ['991', '9919']];
        yield 'a greedy repeat alone in an atomic group, after a character' => ['pattern' => '/1(?>9+)1/', 'subjects' => ['1991', '19919', '11991']];
        yield 'a greedy repeat alone in an atomic group a group captures, after a character' => ['pattern' => '/1((?>9+))1/', 'subjects' => ['1991', '19919']];
        yield 'a greedy repeat in the last alternative of an atomic group, after a boundary' => ['pattern' => '/\b(?>1|9+)1/', 'subjects' => ['8991 991', '911']];
        yield 'a possessive repeat in a group counted once possessively' => ['pattern' => '/(?:9++){1}+1/', 'subjects' => ['991', '9919']];
        yield 'a repeat in a lookahead' => ['pattern' => '/(?=(?:19|1)\d+99)1/', 'subjects' => ['1999', '19999']];
        yield 'a repeat in a repeated group' => ['pattern' => '/(?:(?:19|1)\d+;)*9/', 'subjects' => ['1999;9', '199']];
        yield 'a match starts at the start of the subject' => ['pattern' => '/^(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'the anchor stands in a group' => ['pattern' => '/(?i:^(?:19|1)\d+99)/', 'subjects' => ['1999', '19999']];
        yield 'the anchor stands after an option and a comment' => ['pattern' => '/(?i)(?#c)\G(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'every alternative is anchored' => ['pattern' => '/\A(?:19|1)\d+99|(^x)/', 'subjects' => ['1999', 'x']];
        yield 'under A' => ['pattern' => '/(?:19|1)\d+99/A', 'subjects' => ['1999', '19999']];
        yield 'm turned off before the anchor' => ['pattern' => '/(?-m)^(?:19|1)\d+99/m', 'subjects' => ['1999', "\n1999"]];
        yield 'without the JIT' => ['pattern' => '/(*NO_JIT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'without the start optimizations' => ['pattern' => '/(*NO_START_OPT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'a commit after a lazy repeat' => ['pattern' => '/b+?(*COMMIT)ab/', 'subjects' => ['bbab', 'bab']];
        yield 'a mark after a lazy repeat' => ['pattern' => '/b+?(*:n)ab/', 'subjects' => ['bbab', 'bab']];
        yield 'a prune that no repeat stands with' => ['pattern' => '/(?:ab|b)(*PRUNE)a/', 'subjects' => ['bab', 'aba']];
        yield 'a type counted under u, and no choice' => ['pattern' => '/a\w{2}b/u', 'subjects' => ['aabb', 'aaab']];
        yield 'a type counted after a class under u' => ['pattern' => '/[ab]\w{2}b/u', 'subjects' => ['aabb', 'baab']];
        yield 'a property the match reads, in bytes' => ['pattern' => '/aaaa[\p{L}\d]+/', 'subjects' => ['aaaa', 'aaaaa']];
        yield 'a property the match may skip, under u' => ['pattern' => '/aaaa[\p{L}\d]*/u', 'subjects' => ['aaaa', 'aaaaé']];
        yield 'a property the match may skip, after the start' => ['pattern' => '/^aaaa[\p{L}\d]*/', 'subjects' => ['aaaa', 'aaaaa']];
        yield 'a type counted after a choice, in bytes' => ['pattern' => '/(?:ab|b)\w{2}/', 'subjects' => ['baa', 'abaa']];
        yield 'horizontal spaces counted, and no choice' => ['pattern' => '/a\h{2}b/', 'subjects' => ['a  b', 'a b']];
        yield 'a horizontal space after a choice, in bytes' => ['pattern' => '/(?:ab|b)\h/', 'subjects' => ['ab ', 'b  ']];
        yield 'a newline of one character' => ['pattern' => '/(*CR)[^a]b?c/', 'subjects' => ["a\r\nc", "a\nbc"]];
        yield 'the start of the subject, under a newline of two characters' => ['pattern' => '/(*ANYCRLF)^[^a]b?c/', 'subjects' => ["a\r\nc", "\nc"]];
        yield 'a newline of two characters, without the JIT' => ['pattern' => '/(*ANYCRLF)(*NO_JIT)[^a]b?c/', 'subjects' => ["a\r\nc", "\nc"]];
        yield 'a group counted once possessively that repeats nothing' => ['pattern' => '/(?:19|1){1}+99/', 'subjects' => ['1999', '199']];
    }

    /**
     * Only a tree built by hand has a repeat whose count cannot be read: it
     * is taken for one without bound.
     */
    #[Test]
    public function test_a_repeat_whose_count_cannot_be_read_has_no_bound(): void
    {
        // Oracle: the JIT before 10.43 misreads the repeat without bound.
        $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern('/(?:19|1)\d+99/'), '1999'));
        if (self::runsTheJit()) {
            $this->assertSame(self::runsOneOf(self::BEFORE_10_43) ? [] : [['1999', 0]], JitInAFreshProcess::matches('/(?:19|1)\d+99/', '1999'), 'PCRE2 '.\PCRE_VERSION);
        }

        $sequence = self::tree('/(?:19|1)\d{3}/')->pattern;
        $this->assertInstanceOf(SequenceNode::class, $sequence);
        [$choice] = $sequence->children;
        $digits = new GroupNode(new LiteralNode('9', 0, 0), GroupType::NonCapturing);
        foreach (['{two}' => true, '{2}' => false] as $count => $told) {
            $built = new SequenceNode([$choice, new QuantifierNode($digits, $count, QuantifierType::Greedy, 0, 0)], 0, 0);
            $this->assertSame($told, JitMisreading::mayMisread($built, '', null, self::target('10.42')), $count);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)\d+99/');
    }

    /**
     * One tree for "(?i)" and "(?i:)", which only the source tells apart:
     * the option comes to nothing, and the group is an item before "^".
     */
    #[Test]
    public function test_an_option_before_the_anchor_is_a_group_where_the_source_is_unknown(): void
    {
        // Oracle: a match of either starts at the start of a subject alone.
        foreach (['/(?i)^(?:19|1)\d+99/' => false, '/(?i:)^(?:19|1)\d+99/' => true] as $pattern => $told) {
            $this->assertSame([], self::matchesOf(PcreInterpreter::pattern($pattern), ' 1999'), $pattern);

            $tree = self::tree($pattern);
            $this->assertSame($told, JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target('10.42')), $pattern);
            $this->assertTrue(JitMisreading::mayMisread($tree->pattern, $tree->flags, null, self::target('10.42')), $pattern);
        }
    }

    #[Test]
    public function test_a_rewrite_may_lose_a_match_for_a_target_before_10_43_only(): void
    {
        // Oracle: the interpreter finds "1999" with both, and the JIT with
        // the rewrite from 10.43 only.
        foreach (['/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/'] as $read) {
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern($read), '1999'), $read);
        }
        if (self::runsTheJit()) {
            $this->assertSame([['1999', 0]], JitInAFreshProcess::matches('/(?:19|1)(?:\d)+99/', '1999'));
            $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace), [['1999', 0]] === JitInAFreshProcess::matches('/(?:19|1)\d+99/', '1999'));
        }

        foreach (['10.33', '10.35', '10.37', '10.39', '10.40', '10.42'] as $release) {
            $this->assertTrue(self::mayLoseAMatch('/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', self::target($release)), $release);
        }
        foreach (['10.43', '10.44', '10.46', '10.50'] as $release) {
            $this->assertFalse(self::mayLoseAMatch('/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', self::target($release)), $release);
        }
        $this->assertTrue(self::mayLoseAMatch('/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', null), 'The release unknown.');

        // Another spelling loses no more, nor a rewrite the JIT reads right.
        $this->assertFalse(self::mayLoseAMatch('/(?P<n>19|1)\d+99/', '/(?<n>19|1)\d+99/', null));
        $this->assertFalse(self::mayLoseAMatch('/(?:19|1)(?:\d)?99/', '/(?:19|1)\d?99/', null));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)(?:\d)+99/');
    }

    /**
     * PCRE2 compiles a class and a type apart, "[0-9]" and "\d": the JIT of
     * 10.46 and 10.50 reads the first alone right, that of the releases up
     * to 10.44 neither.
     */
    #[Test]
    public function test_a_class_written_as_a_type_may_lose_a_match_on_every_release(): void
    {
        // Oracle, PCRE2 10.35 to 10.50.
        foreach (['/a{4}[0-9][\pL]?/', '/a{4}\d[\pL]?/'] as $read) {
            $this->assertSame([['aaaa1', 0]], self::matchesOf(PcreInterpreter::pattern($read), 'aaaa1'), $read);
        }
        if (self::runsTheJit() && version_compare(\PCRE_VERSION, '10.51', '<')) {
            $this->assertSame(self::runsOneOf(['10.49', '10.50']) ? [['aaaa1', 0]] : [], JitInAFreshProcess::matches('/a{4}[0-9][\pL]?/', 'aaaa1'), 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame([], JitInAFreshProcess::matches('/a{4}\d[\pL]?/', 'aaaa1'), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertTrue(self::mayLoseAMatch('/a{4}[0-9][\pL]?/', '/a{4}\d[\pL]?/', self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayLoseAMatch('/a{4}[0-9][\pL]?/', '/a{4}\d[\pL]?/', null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/a{4}\d[\pL]?/');
    }

    /**
     * A pattern in bytes that holds a property has its rewrite read for
     * every release, as one under a newline of two characters. No other has
     * for one whose JIT reads it right, nor for 10.43 and 10.44 one without
     * a verb, nor from 10.45 on one in bytes that holds none of the six
     * types whose count it misreads either.
     */
    #[Test]
    public function test_a_rewrite_is_read_where_the_jit_of_the_target_may_misread_it(): void
    {
        // Oracle: the engine compiles the patterns.
        foreach (['/(?:19|1)\d+99/', '/(?:19|1)\d+99/u', '/b+?(*PRUNE)ab/', '/aaaa\pL*/', '/aaaa\PL*/', '/(*UCP)aaaa\w*/', '/aaaa\pL*/u', '/x?a(?:\h){2}/', '/x?a(?:\w){2}/', '/(*ANYCRLF)[^a]b?c/', '/(*CR)[^a]b?c/'] as $pattern) {
            $this->assertNotFalse(preg_match($pattern, ''), $pattern);
        }

        $reads = static function (string $pattern, string $release): bool {
            $read = false;
            JitMisreading::mayLoseAMatch(self::tree($pattern), static function () use ($pattern, &$read): RegexNode {
                $read = true;

                return self::tree($pattern);
            }, self::target($release));

            return $read;
        };

        $this->assertTrue($reads('/(?:19|1)\d+99/', '10.42'));
        foreach (['/(?:19|1)\d+99/' => false, '/(?:19|1)\d+99/u' => true, '/b+?(*PRUNE)ab/' => true, '/x?a(?:\h){2}/' => true, '/x?a(?:\w){2}/' => false] as $pattern => $read) {
            $this->assertSame($read, $reads($pattern, '10.45'), $pattern);
            $this->assertSame('/b+?(*PRUNE)ab/' === $pattern, $reads($pattern, '10.44'), $pattern);
            $this->assertFalse($reads($pattern, '10.50'), $pattern);
        }
        foreach (['/aaaa\pL*/' => true, '/aaaa\PL*/' => true, '/(*UCP)aaaa\w*/' => true, '/aaaa\pL*/u' => false, '/(*ANYCRLF)[^a]b?c/' => true, '/(*CR)[^a]b?c/' => false] as $pattern => $read) {
            $this->assertSame($read, $reads($pattern, '10.50'), $pattern);
        }
    }

    /**
     * Sixteen times the pattern takes about sixteen times as long, how deep
     * its groups stand included.
     *
     * @param \Closure(int): string $pattern
     */
    #[Test]
    #[DataProvider('provideWidePatterns')]
    public function test_reading_a_wide_pattern_takes_time_in_line_with_its_length(\Closure $pattern, int $units): void
    {
        [$short, $long] = [$pattern($units), $pattern(16 * $units)];
        // Oracle: the engine compiles both.
        $this->assertNotFalse(preg_match(PcreInterpreter::pattern($short), ''));
        $this->assertNotFalse(preg_match(PcreInterpreter::pattern($long), ''));

        // A rewrite that changes nothing is compared to its end. The parser
        // is not timed: how long it takes over deep groups turns on what the
        // process holds.
        $read = static function (string $source): \Closure {
            $tree = self::tree($source);

            return static function () use ($tree): void {
                self::assertFalse(JitMisreading::mayLoseAMatch($tree, static fn (): RegexNode => $tree, self::target('10.35')));
                self::assertTrue(JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target('10.35')));
            };
        };
        $seconds = CpuClock::leastPerRunInTurn(['short' => $read($short), 'long' => $read($long)]);

        $this->assertGreaterThan(5e-5, $seconds['short']);
        $this->assertLessThan(40 * $seconds['short'], $seconds['long'], \sprintf('%.2f ms for %d units, %.2f ms for %d.', 1e3 * $seconds['short'], $units, 1e3 * $seconds['long'], 16 * $units));
    }

    /**
     * How deep an item stands costs nothing: the same items take about as
     * long to read under 240 groups in one another as under ten.
     */
    #[Test]
    public function test_an_item_is_read_as_fast_however_deep_it_stands(): void
    {
        $reads = [];
        foreach ([10, 240] as $depth) {
            $pattern = '/'.str_repeat('(?:19|1', $depth).str_repeat('a?b', 3200).str_repeat(')', $depth).'\d+99/';
            // Oracle: the engine compiles both.
            $this->assertNotFalse(preg_match(PcreInterpreter::pattern($pattern), ''));
            $tree = self::tree($pattern);
            $reads[$depth] = static function () use ($tree): void {
                self::assertTrue(JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target('10.35')));
            };
        }

        $seconds = CpuClock::leastPerRunInTurn($reads);

        $this->assertLessThan(1.6 * $seconds[10], $seconds[240], \sprintf('%.2f ms under 240 groups, %.2f ms under ten.', 1e3 * $seconds[240], 1e3 * $seconds[10]));
    }

    /**
     * @return iterable<string, array{pattern: \Closure(int): string, units: int}>
     */
    public static function provideWidePatterns(): iterable
    {
        yield 'alternatives that each hold a misread repeat' => ['pattern' => static fn (int $units): string => '/x'.str_repeat('|(?:19|1)(?:\d)+99', $units).'/', 'units' => 50];
        yield 'a long word' => ['pattern' => static fn (int $units): string => '/(?:19|1)'.str_repeat('word', $units).'\d+99/', 'units' => 200];
        yield 'copies of a group' => ['pattern' => static fn (int $units): string => '/(?:'.str_repeat('(?:19|1)', $units).'){9}\d+99/', 'units' => 25];
        yield 'choices in one another' => ['pattern' => static fn (int $units): string => '/'.str_repeat('(?:19|1', $units).str_repeat('a?b', 10 * $units).str_repeat(')', $units).'\d+99/', 'units' => 10];
        yield 'references to one name' => ['pattern' => static fn (int $units): string => '/(?<n>19|1)\d+'.str_repeat('\k<n>', $units).'/', 'units' => 200];
    }

    private static function target(string $release): PcreTarget
    {
        return new PcreTarget(80400, $release);
    }

    private static function mayMisread(string $pattern, ?PcreTarget $target): bool
    {
        $tree = self::tree($pattern);

        return JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, $target);
    }

    private static function mayLoseAMatch(string $written, string $rewrite, ?PcreTarget $target): bool
    {
        return JitMisreading::mayLoseAMatch(self::tree($written), static fn (): RegexNode => self::tree($rewrite), $target);
    }

    private static function tree(string $pattern): RegexNode
    {
        return RegexParser::create(['cache' => null])->parse($pattern);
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
