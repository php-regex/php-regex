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

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the "simplify" option takes out of a pattern: the class around one
 * character, a member another one covers, a flag "i" with no letter to
 * read, a backslash that says nothing, an item written once more before its
 * own repeat, a group that holds nothing together, and branches of one
 * character each.
 */
final class SimplerPatternTest extends TestCase
{
    use PcreGates;

    /**
     * @param non-empty-list<string> $subjects texts the pattern finds something in, and texts it does not
     * @param list<RewriteKind>      $kinds
     */
    #[Test]
    #[DataProvider('provideClassesOfOneCharacter')]
    #[DataProvider('provideCoveredMembers')]
    #[DataProvider('provideFlagsWithNothingToRead')]
    #[DataProvider('provideIdleBackslashes')]
    #[DataProvider('provideItemsBeforeTheirRepeat')]
    #[DataProvider('provideIdleGroups')]
    #[DataProvider('provideBranchesOfOneCharacter')]
    public function test_a_simpler_pattern_is_written(string $pattern, string $expected, array $subjects, array $kinds): void
    {
        $this->assertFindTheSame($pattern, $expected, $subjects);

        $result = (new Optimizer())->optimize($pattern);
        $this->assertSame($expected, $result->optimized);
        $this->assertSame($kinds, $result->kinds);

        // The option off, another rewrite may still be made: "_____+" is "_{4}_+".
        $this->assertNotSame($expected, (new Optimizer())->optimize($pattern, new OptimizerOptions(simplify: false))->optimized);
        $this->assertSame($expected, (new Optimizer())->optimize($expected)->optimized, 'A second call has nothing left to do.');
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideClassesOfOneCharacter(): iterable
    {
        $kinds = [RewriteKind::ClassOfOne];
        yield 'a type' => ['pattern' => '/a[\s]+b/', 'expected' => '/a\s+b/', 'subjects' => ['a b', "a\t\nb", 'ab'], 'kinds' => $kinds];
        yield 'a type, negated' => ['pattern' => '/a[^\d]b/', 'expected' => '/a\Db/', 'subjects' => ['axb', 'a1b'], 'kinds' => $kinds];
        yield 'a negated type, negated' => ['pattern' => '/a[^\S]b/', 'expected' => '/a\sb/', 'subjects' => ['a b', 'axb'], 'kinds' => $kinds];
        yield 'a type under u' => ['pattern' => '/[\w]+/u', 'expected' => '/\w+/u', 'subjects' => ['é_1', '-'], 'kinds' => $kinds];
        yield 'a letter' => ['pattern' => '/x[a]*y/', 'expected' => '/xa*y/', 'subjects' => ['xaay', 'xy', 'xby'], 'kinds' => $kinds];
        yield 'a letter past ASCII, repeated, where the pattern turns UTF on' => ['pattern' => '/(*UTF)[é]+x/', 'expected' => '/(*UTF)é+x/', 'subjects' => ['ééx', 'x'], 'kinds' => $kinds];
        yield 'a letter under i' => ['pattern' => '/x[k]y/i', 'expected' => '/xky/i', 'subjects' => ['XKY', 'xky', 'xy'], 'kinds' => $kinds];
        yield 'a digit' => ['pattern' => '/v[1]\.x/', 'expected' => '/v1\.x/', 'subjects' => ['v1.x', 'v2.x'], 'kinds' => $kinds];
        yield 'an underscore' => ['pattern' => '/a[_]b/', 'expected' => '/a_b/', 'subjects' => ['a_b', 'a-b'], 'kinds' => $kinds];
        yield 'a letter past ASCII under u' => ['pattern' => '/x[é]y/u', 'expected' => '/xéy/u', 'subjects' => ['xéy', 'xey'], 'kinds' => $kinds];
        yield 'a property' => ['pattern' => '/^[\p{L}]+$/u', 'expected' => '/^\p{L}+$/u', 'subjects' => ['été', 'a1'], 'kinds' => $kinds];
        yield 'a property, negated' => ['pattern' => '/^[^\p{L}]+$/', 'expected' => '/^\P{L}+$/', 'subjects' => ['1-', 'a1'], 'kinds' => $kinds];
        yield 'a negated property, negated' => ['pattern' => '/^[^\P{L}]+$/', 'expected' => '/^\p{L}+$/', 'subjects' => ['ab', 'a1'], 'kinds' => $kinds];
        yield 'a property of one letter, negated' => ['pattern' => '/^[^\pN]+$/', 'expected' => '/^\PN+$/', 'subjects' => ['ab', 'a1'], 'kinds' => $kinds];
        yield 'an escaped line feed' => ['pattern' => '/a[\n]b/', 'expected' => '/a\nb/', 'subjects' => ["a\nb", 'ab'], 'kinds' => $kinds];
        yield 'a letter written by its number' => ['pattern' => '/a[\x41]b/', 'expected' => '/a\x41b/', 'subjects' => ['aAb', 'aab'], 'kinds' => $kinds];
        yield 'two of them' => ['pattern' => '/[\d]+[\s]*/', 'expected' => '/\d+\s*/', 'subjects' => ['12 ', 'a'], 'kinds' => $kinds];
        yield 'one in a capture' => ['pattern' => '/([\w])-/', 'expected' => '/(\w)-/', 'subjects' => ['ab-', '-'], 'kinds' => $kinds];
        yield 'a letter that is a branch, and one that opens another' => ['pattern' => '/^(?:a|[b]c|[b])$/', 'expected' => '/^(?:a|bc|b)$/', 'subjects' => ['bc', 'b', 'c'], 'kinds' => $kinds];
        yield 'laid out under x' => ['pattern' => "/a [\\s] # one\n b/x", 'expected' => "/a \\s # one\n b/x", 'subjects' => ['a b', 'ab'], 'kinds' => $kinds];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideCoveredMembers(): iterable
    {
        $kinds = [RewriteKind::CoveredMember];
        yield 'white space beside its type' => ['pattern' => '/[\s\t\n;]+/', 'expected' => '/[\s;]+/', 'subjects' => ["a \t\n;b", 'ab'], 'kinds' => $kinds];
        yield 'digits and the underscore beside a word character' => ['pattern' => '/[\w\d_-]+/', 'expected' => '/[\w-]+/', 'subjects' => ['a_1-', '+'], 'kinds' => $kinds];
        yield 'letters beside a word character' => ['pattern' => '/[a-z\w.]+/', 'expected' => '/[\w.]+/', 'subjects' => ['aB.', '+'], 'kinds' => $kinds];
        yield 'digits beside a word character, negated' => ['pattern' => '/[^\w\d.]+/', 'expected' => '/[^\w.]+/', 'subjects' => ['+-', 'a1.'], 'kinds' => $kinds];
        yield 'capitals under i' => ['pattern' => '/^[a-fA-F-]+$/i', 'expected' => '/^[a-f-]+$/i', 'subjects' => ['aB-', '1'], 'kinds' => $kinds];
        yield 'capitals first, under i' => ['pattern' => '/^[J-Zj-z.]+$/i', 'expected' => '/^[J-Z.]+$/i', 'subjects' => ['kR.', '1'], 'kinds' => $kinds];
        yield 'letters beside a word character, by name' => ['pattern' => '/^[\w[:alpha:]-]+$/', 'expected' => '/^[\w-]+$/', 'subjects' => ['aB-', '+'], 'kinds' => $kinds];
        yield 'small letters and capitals beside every letter' => ['pattern' => '/^[[:upper:][:lower:][:alpha:]-]+$/', 'expected' => '/^[[:alpha:]-]+$/', 'subjects' => ['aB-', '1'], 'kinds' => $kinds];
        yield 'all but a word character beside all but a letter' => ['pattern' => '/^[\W[:^alpha:]_]+$/', 'expected' => '/^[[:^alpha:]]+$/', 'subjects' => ['1_-', 'a'], 'kinds' => $kinds];
        yield 'small letters beside capitals under i, by name' => ['pattern' => '/^[[:upper:][:lower:].]+$/i', 'expected' => '/^[[:upper:].]+$/i', 'subjects' => ['aB.', '1'], 'kinds' => $kinds];
        yield 'capitals under i and u' => ['pattern' => '/^[a-zA-Z.]+$/iu', 'expected' => '/^[a-z.]+$/iu', 'subjects' => ['aB.', "\u{212A}\u{17F}", '1'], 'kinds' => $kinds];
        yield 'one letter in both cases under i' => ['pattern' => '/[aA.]b/i', 'expected' => '/[a.]b/i', 'subjects' => ['AB', '.b', 'b'], 'kinds' => $kinds];
        yield 'a letter beside a property' => ['pattern' => '/[\p{L}a-z.]+/u', 'expected' => '/[\p{L}.]+/u', 'subjects' => ['éa.', '1'], 'kinds' => $kinds];
        yield 'the ten digits beside those of Unicode' => ['pattern' => '/[\d0-9a-f]+/u', 'expected' => '/[\da-f]+/u', 'subjects' => ["\u{663}a", '-'], 'kinds' => $kinds];
        yield 'all but a type, then the type alone' => ['pattern' => '/x[\s\t]+y/', 'expected' => '/x\s+y/', 'subjects' => ["x\t y", 'xy'], 'kinds' => [RewriteKind::CoveredMember, RewriteKind::ClassOfOne]];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideFlagsWithNothingToRead(): iterable
    {
        $kinds = [RewriteKind::UnusedFlag];
        yield 'i beside a type' => ['pattern' => '/\W+/i', 'expected' => '/\W+/', 'subjects' => ['a-b', 'ab'], 'kinds' => $kinds];
        yield 'i beside digits and signs' => ['pattern' => '/^\d{2}:[0-5]\d$/i', 'expected' => '/^\d{2}:[0-5]\d$/', 'subjects' => ['12:34', '12:74'], 'kinds' => $kinds];
        yield 'i under u' => ['pattern' => '/^\s+|\s+$/iu', 'expected' => '/^\s+|\s+$/u', 'subjects' => [' a ', 'a'], 'kinds' => $kinds];
        yield 'i beside a flag that is read' => ['pattern' => '/<.+>/si', 'expected' => '/<.+>/s', 'subjects' => ["<a\nb>", 'a'], 'kinds' => $kinds];
        yield 'i beside a property in a class of its own' => ['pattern' => '/^[\p{L}]+-$/i', 'expected' => '/^\p{L}+-$/', 'subjects' => ['aB-', '1-'], 'kinds' => [RewriteKind::UnusedFlag, RewriteKind::ClassOfOne]];
        yield 'i, then all but a property' => ['pattern' => '/^[^\p{L}]{1,}$/i', 'expected' => '/^\P{L}+$/', 'subjects' => ['12', 'a1'], 'kinds' => [RewriteKind::ShortQuantifier, RewriteKind::UnusedFlag, RewriteKind::ClassOfOne]];
        yield 'i beside letters a type holds' => ['pattern' => '/^[\D[:^space:]a-z]+-$/i', 'expected' => '/^[\D[:^space:]]+-$/', 'subjects' => ['aB-', '-'], 'kinds' => [RewriteKind::CoveredMember, RewriteKind::UnusedFlag]];
        yield 'i beside a capture' => ['pattern' => '/^(\d+)-(.*)$/i', 'expected' => '/^(\d+)-(.*)$/', 'subjects' => ['12-aB', 'x'], 'kinds' => $kinds];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideIdleBackslashes(): iterable
    {
        $kinds = [RewriteKind::Respelled];
        yield 'a percent sign' => ['pattern' => '/^\%/', 'expected' => '/^%/', 'subjects' => ['%a', 'a%'], 'kinds' => $kinds];
        yield 'a dot in a class' => ['pattern' => '/[^\.]+/', 'expected' => '/[^.]+/', 'subjects' => ['a.b', '.'], 'kinds' => $kinds];
        yield 'several backslashes' => ['pattern' => '/\<a\ href\=\"[^\"]+\"\>/', 'expected' => '/<a href="[^"]+">/', 'subjects' => ['<a href="b">', '<a>'], 'kinds' => $kinds];
        yield 'a slash under another delimiter' => ['pattern' => '~\/a\-b~', 'expected' => '~/a-b~', 'subjects' => ['/a-b', 'ab'], 'kinds' => $kinds];
        yield 'beside a capture and a reference' => ['pattern' => '/([\'\"])\:\1/', 'expected' => '/([\'"]):\1/', 'subjects' => ['":"', '":\''], 'kinds' => $kinds];
        yield 'one in each of two branches' => ['pattern' => '/\@a|b\#/', 'expected' => '/@a|b#/', 'subjects' => ['@a', 'b#', 'a'], 'kinds' => $kinds];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideItemsBeforeTheirRepeat(): iterable
    {
        $kinds = [RewriteKind::RunCounted];
        yield 'before a star' => ['pattern' => '/\.\.*x/', 'expected' => '/\.+x/', 'subjects' => ['...x', '.x', 'x'], 'kinds' => $kinds];
        yield 'before a lazy star' => ['pattern' => '/\d\d*?x/', 'expected' => '/\d+?x/', 'subjects' => ['12x', 'x'], 'kinds' => $kinds];
        yield 'before a possessive star' => ['pattern' => '/\d\d*+x/', 'expected' => '/\d++x/', 'subjects' => ['12x', 'x'], 'kinds' => $kinds];
        yield 'five times' => ['pattern' => '/_____+/', 'expected' => '/_{5,}/', 'subjects' => ['______', '____'], 'kinds' => $kinds];
        yield 'before a range' => ['pattern' => '/^\d\d{1,2}$/', 'expected' => '/^\d{2,3}$/', 'subjects' => ['12', '123', '1', '1234'], 'kinds' => $kinds];
        yield 'a group' => ['pattern' => '/^(?:ab)(?:ab)*$/', 'expected' => '/^(?:ab)+$/', 'subjects' => ['abab', 'ab', ''], 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::RunCounted]];
        yield 'the end of a word' => ['pattern' => '/^foo*$/', 'expected' => '/^fo+$/', 'subjects' => ['fo', 'fooo', 'f'], 'kinds' => $kinds];
        yield 'the end of a group, several times' => ['pattern' => '/^(?:xaaaaaa)a*$/', 'expected' => '/^xa{6,}$/', 'subjects' => ['xaaaaaa', 'xaaaaaaa', 'xaaaaa'], 'kinds' => [RewriteKind::RunCounted, RewriteKind::GroupRemoved]];
        yield 'the whole of a group, several times' => ['pattern' => '/^(?:aaaaaa)a*$/', 'expected' => '/^a{6,}$/', 'subjects' => ['aaaaaa', 'aaaaaaa', 'aaaaa'], 'kinds' => [RewriteKind::RunCounted, RewriteKind::GroupRemoved]];
        yield 'the end of a word, several times' => ['pattern' => '/^a-----+$/', 'expected' => '/^a-{5,}$/', 'subjects' => ['a-----', 'a----'], 'kinds' => $kinds];
        yield 'the end of a word counted once' => ['pattern' => '/^(?:xab){1}(?:ab)*$/', 'expected' => '/^x(?:ab)+$/', 'subjects' => ['xab', 'xabab', 'x'], 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::CountOfOne, RewriteKind::RunCounted]];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideBranchesOfOneCharacter(): iterable
    {
        $kinds = [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved];
        yield 'two signs' => ['pattern' => '/^(?:\+|-)?\d/', 'expected' => '/^[+-]?\d/', 'subjects' => ['+1', '-1', '1', 'a'], 'kinds' => $kinds];
        yield 'signs a class reads' => ['pattern' => '/a(?:\]|\^|-|\\\\)+b/', 'expected' => '/a[-\\\\-^]+b/', 'subjects' => ['a]^-\\b', 'ab'], 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::ClassMembers, RewriteKind::GroupRemoved]];
        yield 'a bracket and a type' => ['pattern' => '/^(?:\[|\s)\d/', 'expected' => '/^[[\s]\d/', 'subjects' => ['[1', ' 1', '1'], 'kinds' => $kinds];
        yield 'all but a space, and a newline' => ['pattern' => '/^(?:\S|\n)x/', 'expected' => '/^[\S\n]x/', 'subjects' => ["\nx", 'ax', ' x'], 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved]];
        yield 'a type and what it holds' => ['pattern' => '/a(?:\s|\n|\r)+b/', 'expected' => '/a\s+b/', 'subjects' => ["a \n\rb", 'ab'], 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::CoveredMember, RewriteKind::ClassOfOne, RewriteKind::GroupRemoved]];
        yield 'a class and a sign' => ['pattern' => '/x(?:[a-f]|\d|\.)+y/', 'expected' => '/x[a-f0-9.]+y/', 'subjects' => ['xa1.y', 'xy'], 'kinds' => [RewriteKind::MergedClasses, ...$kinds]];
        yield 'a group of two letters and a class that holds them' => ['pattern' => '/x(?:(?:a|b)|[a-c])+y/', 'expected' => '/x[a-c]+y/', 'subjects' => ['xabcy', 'xy'], 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::MergedClasses, RewriteKind::ClassMembers]];
        yield 'in a capture' => ['pattern' => '/(\$|\\\\|\x00)\d/', 'expected' => '/([$\\\\\x00])\d/', 'subjects' => ['$1', "\x001", '\\1', '1'], 'kinds' => [RewriteKind::AlternationToClass]];
        yield 'past ASCII under u' => ['pattern' => '/^(?:é|\.)x/u', 'expected' => '/^[é.]x/u', 'subjects' => ['éx', '.x', 'ex'], 'kinds' => $kinds];
        yield 'a letter and its number, the first of the pattern' => ['pattern' => '/a|\x61/i', 'expected' => '/a/i', 'subjects' => ['xA', 'a', 'b'], 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::CoveredMember, RewriteKind::ClassOfOne]];
        yield 'two of three branches' => ['pattern' => '/^(?:ab|\.|\d)x/', 'expected' => '/^(?:ab|[.\d])x/', 'subjects' => ['abx', '.x', '1x', 'x'], 'kinds' => [RewriteKind::AlternationToClass]];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideIdleGroups(): iterable
    {
        $kinds = [RewriteKind::GroupRemoved];
        yield 'items in a row' => ['pattern' => '/^a(?:b\d)c$/', 'expected' => '/^ab\dc$/', 'subjects' => ['ab1c', 'abc'], 'kinds' => $kinds];
        yield 'a repeat no quantifier repeats' => ['pattern' => '/a(?:\d+)b/', 'expected' => '/a\d+b/', 'subjects' => ['a12b', 'ab'], 'kinds' => $kinds];
        yield 'a capture' => ['pattern' => '/(?:(\d))-/', 'expected' => '/(\d)-/', 'subjects' => ['12-', '-'], 'kinds' => $kinds];
        yield 'a repeated group' => ['pattern' => '/^(?:(?:\d-)+)x/', 'expected' => '/^(?:\d-)+x/', 'subjects' => ['1-2-x', 'x'], 'kinds' => $kinds];
        yield 'a group in the group a quantifier repeats' => ['pattern' => '/^(?:(?:\d-))+x/', 'expected' => '/^(?:\d-)+x/', 'subjects' => ['1-2-x', 'x'], 'kinds' => $kinds];
        yield 'one that repeats a group and more, repeated' => ['pattern' => '/^(?:(?:(?:\d-)+x))+$/', 'expected' => '/^(?:(?:\d-)+x)+$/', 'subjects' => ['1-2-x3-x', 'x'], 'kinds' => $kinds];
        yield 'a group before its own repeat' => ['pattern' => '/^(?:a\d)(?:a\d)*$/', 'expected' => '/^(?:a\d)+$/', 'subjects' => ['a1a2', 'a1', 'a'], 'kinds' => [RewriteKind::RunCounted]];
        yield 'the branches of a whole pattern, taken once' => ['pattern' => '/(?:a\d|bc){1}/', 'expected' => '/a\d|bc/', 'subjects' => ['xbc', 'a1', 'ab'], 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::CountOfOne]];
        yield 'a group taken once in a repeated one' => ['pattern' => '/^(?:(?:\d-){1})+$/', 'expected' => '/^(?:\d-)+$/', 'subjects' => ['1-2-', '1'], 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::CountOfOne]];
        yield 'one inside a repeat' => ['pattern' => '/^(?:a(?:\d-)b)+$/', 'expected' => '/^(?:a\d-b)+$/', 'subjects' => ['a1-ba2-b', 'a1-'], 'kinds' => $kinds];
        yield 'the branches of a whole pattern' => ['pattern' => '/(?:a\d|bc)/', 'expected' => '/a\d|bc/', 'subjects' => ['xbc', 'a1', 'ab'], 'kinds' => $kinds];
        yield 'the branches of a whole capture' => ['pattern' => '/x((?:a\d|bc))y/', 'expected' => '/x(a\d|bc)y/', 'subjects' => ['xbcy', 'xa1y', 'xy'], 'kinds' => $kinds];
        yield 'the branches of a whole branch' => ['pattern' => '/x(?:a\d|(?:bc|\d))y/', 'expected' => '/x(?:a\d|bc|\d)y/', 'subjects' => ['xbcy', 'x1y', 'xy'], 'kinds' => $kinds];
        yield 'the branches of a lookahead' => ['pattern' => '/a(?=(?:b\d|cd))/', 'expected' => '/a(?=b\d|cd)/', 'subjects' => ['acd', 'ab1', 'ab'], 'kinds' => $kinds];
        yield 'one with a reference' => ['pattern' => '/^(\w)(?:-\1)$/', 'expected' => '/^(\w)-\1$/', 'subjects' => ['a-a', 'a-b'], 'kinds' => $kinds];
        yield 'a reference before a repeated group' => ['pattern' => '/^(a)(?:\1)(?:2b)?c$/', 'expected' => '/^(a)\1(?:2b)?c$/', 'subjects' => ['aa2bc', 'aac', 'a2bc'], 'kinds' => $kinds];
        yield 'one laid out under x' => ['pattern' => "/a (?: b \\d ) # one\n c/x", 'expected' => "/a b \\d # one\n c/x", 'subjects' => ['ab1c', 'abc'], 'kinds' => $kinds];
    }

    /**
     * What looks as if it said nothing, and changes what the pattern finds
     * when it goes.
     */
    #[Test]
    #[DataProvider('provideWhatSaysSomething')]
    public function test_what_says_something_stays(string $pattern, string $without, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        preg_match($without, $subject, $others);
        $this->assertSame('No error', preg_last_error_msg());
        $this->assertNotSame($matches, $others);

        // Held by what reads the pattern, and not by the check of the result
        // alone, which the caller may turn off.
        foreach ([true, false] as $verified) {
            $this->assertSame($pattern, (new Optimizer())->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verified))->optimized, $verified ? 'Checked.' : 'Unchecked.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideWhatSaysSomething(): iterable
    {
        yield 'a number sign under x' => ['pattern' => '/a[#]b/x', 'without' => '/a#b/x', 'subject' => 'a#b'];
        yield 'a backspace' => ['pattern' => '/a[\b]/', 'without' => '/a\b/', 'subject' => "a\x08"];
        yield 'a digit after a reference' => ['pattern' => '/(a)\1[2]/', 'without' => '/(a)\12/', 'subject' => 'aa2'];
        yield 'a digit that would be a count' => ['pattern' => '/a{[2]}/', 'without' => '/a{2}/', 'subject' => 'a{2}'];
        yield 'a digit of a longer escape' => ['pattern' => '/\x4[1]/', 'without' => '/\x41/', 'subject' => "\x041"];
        yield 'an i a letter reads' => ['pattern' => '/\d+px/i', 'without' => '/\d+px/', 'subject' => '12PX'];
        yield 'an i a letter of a class reads' => ['pattern' => '/\d+[pq]*;/i', 'without' => '/\d+[pq]*;/', 'subject' => '12Pq;'];
        yield 'an i a letter written by its number reads' => ['pattern' => '/\d\x{70}/i', 'without' => '/\d\x{70}/', 'subject' => '1P'];
        yield 'an i a range between two signs reads' => ['pattern' => '/^[@-`]$/i', 'without' => '/^[@-`]$/', 'subject' => 'a'];
        yield 'an i a range past ASCII reads under u' => ['pattern' => '/^[é-ü]+$/iu', 'without' => '/^[é-ü]+$/u', 'subject' => 'éÉ'];
        yield 'an i a letter past ASCII reads under u' => ['pattern' => '/^é+$/iu', 'without' => '/^é+$/u', 'subject' => 'éÉ'];
        yield 'a backslash before a space under x' => ['pattern' => '/a\ b/x', 'without' => '/a b/x', 'subject' => 'a b'];
        yield 'one before a quantifier' => ['pattern' => '/a\{2}/', 'without' => '/a{2}/', 'subject' => 'a{2}'];
        yield 'an item before one that may not be there' => ['pattern' => '/aa?/', 'without' => '/a+/', 'subject' => 'aaa'];
        yield 'a group that keeps the branches from the rest' => ['pattern' => '/a(?:b\d|c)/', 'without' => '/ab\d|c/', 'subject' => 'ac'];
        yield 'a group whose repeat is repeated' => ['pattern' => '/^(?:\d+)?$/', 'without' => '/^\d+?$/', 'subject' => ''];
        yield 'a group that holds a repeat and more, repeated' => ['pattern' => '/^(?:(?:\d-)+x)+$/', 'without' => '/^(?:\d-)+x+$/', 'subject' => '1-x2-x'];
        yield 'a group an option ends with' => ['pattern' => '/(?:(?i)a\d)b/', 'without' => '/(?i)a\db/', 'subject' => 'A1B A1b'];
        yield 'a group whose branches a branch reset would number' => ['pattern' => '/(?|(?:(a)|(b)))(c)/', 'without' => '/(?|(a)|(b))(c)/', 'subject' => 'bc'];
        yield 'a branch of a branch reset that numbers two captures' => ['pattern' => '/(?|(?:(a)|(b))|(c))(d)/', 'without' => '/(?|(a)|(b)|(c))(d)/', 'subject' => 'bd'];
        yield 'a group whose branches a condition would take' => ['pattern' => '/^(a)?(?(1)(?:b\d|cd))$/', 'without' => '/^(a)?(?(1)b\d|cd)$/', 'subject' => 'acd'];
        yield 'a branch of several characters' => ['pattern' => '/^(?:\R|-)x/', 'without' => '/^[\r\n-]x/', 'subject' => "\r\nx"];
        yield 'a branch of all but one character' => ['pattern' => '/^(?:[^a]|b)x/', 'without' => '/^[ab]x/', 'subject' => 'cx'];
        yield 'a branch of two bytes' => ['pattern' => '/^(?:é|-)x/', 'without' => '/^[é-]x/', 'subject' => 'éx'];
        yield 'captures side by side' => ['pattern' => '/^(\d)(\d)(\d)(\d)(\d)$/', 'without' => '/^(\d){5}$/', 'subject' => '12345'];
        yield 'a capture beside the same one counted' => ['pattern' => '/^(\d)(\d){3}(\d)$/', 'without' => '/^(\d){5}$/', 'subject' => '12345'];
        yield 'a capture before its repeat' => ['pattern' => '/^(a)(a)*$/', 'without' => '/^(a)+$/', 'subject' => 'aaa'];
        yield 'a capture in a script run beside the same one' => ['pattern' => '/^(*sr:(a))(*sr:(a))+b/u', 'without' => '/^(*sr:(a)){2,}b/u', 'subject' => 'aab'];
        yield 'one in a script run beside a count of the same' => ['pattern' => '/^(*sr:x(a)){2}(*sr:x(a)){2}b/u', 'without' => '/^(*sr:x(a)){4}b/u', 'subject' => 'xaxaxaxab'];
        yield 'a group between a reference and a digit' => ['pattern' => '/(a)(?:\1)2/', 'without' => '/(a)\12/', 'subject' => 'aa2'];
        yield 'one that ends on the reference' => ['pattern' => '/(a)(?:x\1)0/', 'without' => '/(a)x\10/', 'subject' => 'axa0'];
        yield 'one where an inline flag ends "x"' => ['pattern' => '/(?-x)(a)(?:\1)2/x', 'without' => '/(?-x)(a)\12/x', 'subject' => 'aa2'];
    }

    /**
     * PCRE2 reads a property of one case in both under "i" from 10.45 on: the
     * flag stays for every release.
     */
    #[Test]
    #[DataProvider('provideCasePropertiesUnderI')]
    public function test_an_i_beside_a_property_of_one_case_stays(string $pattern, string $without, string $subject, bool $caseless): void
    {
        $folds = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
        $this->assertSame($folds ? $caseless : !$caseless, 1 === preg_match($pattern, $subject));
        $this->assertSame(!$caseless, 1 === preg_match($without, $subject));

        foreach (['10.42', '10.44', '10.45', '10.50'] as $release) {
            $optimizer = new Optimizer(RegexParser::create(['pcre_version' => $release]));
            foreach ([true, false] as $verified) {
                $this->assertSame($pattern, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verified))->optimized, 'PCRE2 '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, caseless: bool}> whether the subject matches where "i" reads both cases
     */
    public static function provideCasePropertiesUnderI(): iterable
    {
        yield 'a capital' => ['pattern' => '/^\p{Lu}+$/i', 'without' => '/^\p{Lu}+$/', 'subject' => 'a', 'caseless' => true];
        yield 'a small letter' => ['pattern' => '/^\p{Ll}+$/i', 'without' => '/^\p{Ll}+$/', 'subject' => 'A', 'caseless' => true];
        yield 'all but a capital' => ['pattern' => '/^\P{Lu}+$/i', 'without' => '/^\P{Lu}+$/', 'subject' => 'a', 'caseless' => false];
        yield 'a capital in a class' => ['pattern' => '/^[\p{Lu}-]+$/i', 'without' => '/^[\p{Lu}-]+$/', 'subject' => 'a', 'caseless' => true];
    }

    /**
     * What is put there to be seen, or has no shorter spelling.
     */
    #[Test]
    #[DataProvider('provideWhatIsWrittenToBeSeen')]
    public function test_what_is_written_to_be_seen_stays(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));

        $this->assertSame($pattern, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideWhatIsWrittenToBeSeen(): iterable
    {
        yield 'a dot in a class' => ['pattern' => '/a[.]b/', 'subject' => 'a.b'];
        yield 'a space in a class' => ['pattern' => '/a[ ]b/', 'subject' => 'a b'];
        yield 'branches of one character, two of three, that a class would not shorten' => ['pattern' => '/^(?:ab|_|\d)x/', 'subject' => '1x'];
        yield 'a count that would be past 65535' => ['pattern' => '/a{65535}a+/', 'subject' => str_repeat('a', 65_536)];
        yield 'a letter past ASCII twice under i, which is compared with no other' => ['pattern' => '/[\x{E9}\x{E9}]b/i', 'subject' => "\xE9b"];
        yield 'a range past ASCII and a letter of it, under i and u' => ['pattern' => '/[é-üé]b/iu', 'subject' => 'Éb'];
        yield 'all but one character' => ['pattern' => '/a[^b]/', 'subject' => 'ac'];
        yield 'a POSIX class' => ['pattern' => '/[[:alpha:]]b/', 'subject' => 'ab'];
        yield 'an i beside an option that takes it off' => ['pattern' => '/\d(?-i)-/i', 'subject' => '1-'];
        yield 'a backslash before the delimiter' => ['pattern' => '~a\~b~', 'subject' => 'a~b'];
        yield 'an item before a repeat of another' => ['pattern' => '/ab*/', 'subject' => 'abb'];
        yield 'a quoted run, and what follows it' => ['pattern' => '/^\Qa[b]\E\-c/', 'subject' => 'a[b]-c'];
    }

    /**
     * A count of one or none that goes leaves its item, or what stands
     * beside it, written so that it reads as it did.
     *
     * @param non-empty-list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideCountsThatGo')]
    public function test_a_count_that_goes_leaves_the_rest_reading_as_it_did(string $pattern, string $expected, array $subjects): void
    {
        $this->assertFindTheSame($pattern, $expected, $subjects);

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
        $this->assertSame($expected, (new Optimizer())->optimize($expected)->optimized, 'A second call has nothing left to do.');
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>}>
     */
    public static function provideCountsThatGo(): iterable
    {
        yield 'a word that ends on another than the one repeated' => ['pattern' => '/^(?:xac){1}(?:ab)*$/', 'expected' => '/^xac(?:ab)*$/', 'subjects' => ['xac', 'xacab', 'xab']];
        // The count stands past the "\E" of the quote: written over alone,
        // it would leave the quote open.
        yield 'the last letter of a quoted word' => ['pattern' => '/^\Qab\E{1}c$/', 'expected' => '/^abc$/', 'subjects' => ['abc', 'ab']];
        // Without "u" the count is that of the last byte, and the first one
        // is no character by itself: it is written as an escape.
        yield 'the last byte of a letter of two' => ['pattern' => '/^é{0}\d$/', 'expected' => '/^\xC3\d$/', 'subjects' => ["\xC31", 'é1']];
    }

    /**
     * A flag that goes takes nothing out of a quoted run, and none of the
     * backslashes beside it.
     */
    #[Test]
    public function test_a_quoted_run_stays_where_a_flag_goes(): void
    {
        $this->assertFindTheSame('/^\Qa[b]\E\d/s', '/^\Qa[b]\E\d/', ['a[b]1', 'ab1']);

        $this->assertSame('/^\Qa[b]\E\d/', (new Optimizer())->optimize('/^\Qa[b]\E\d/s')->optimized);
    }

    /**
     * A pattern the check refuses with these rewrites is still given the
     * others, as it is where the option is off. Asked for PCRE2 10.50: the
     * JIT of an older release may misread a pattern that holds a verb, which
     * is then left as written.
     *
     * @param non-empty-list<string> $subjects
     * @param list<RewriteKind>      $kinds
     */
    #[Test]
    #[DataProvider('provideRefusedRewrites')]
    public function test_the_option_costs_no_other_rewrite(string $pattern, string $expected, array $subjects, array $kinds): void
    {
        $this->assertFindTheSame($pattern, $expected, $subjects);

        $result = (new Optimizer(RegexParser::create(['pcre_version' => '10.50'])))->optimize($pattern);
        $this->assertSame($expected, $result->optimized);
        $this->assertSame($kinds, $result->kinds);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideRefusedRewrites(): iterable
    {
        yield 'a repeat of a type before another repeat' => ['pattern' => '/x*+[^\w][^\w][^\w][^\w][^\w]*?ab/', 'expected' => '/x*+[^\w]{4}[^\w]*?ab/', 'subjects' => ['----ab', '---ab'], 'kinds' => [RewriteKind::RunCounted]];
        yield 'a class of branches in a possessive repeat before a verb' => ['pattern' => '/"(\w|-)*+"(*SKIP)(*F)|[0-9]{1,}/', 'expected' => '/"(\w|-)*+"(*SKIP)(*F)|\d+/', 'subjects' => ['"a-1"2', '"1-a"'], 'kinds' => [RewriteKind::Digits, RewriteKind::ShortQuantifier]];
        yield 'a branch of a branch reset that numbers two captures' => ['pattern' => '/(?|(?:(a)|(b))|(c))[\s\t]/', 'expected' => '/(?|(?:(a)|(b))|(c))\s/', 'subjects' => ["b\t", 'c ', 'd'], 'kinds' => [RewriteKind::CoveredMember, RewriteKind::ClassOfOne]];
        // The "s" goes with the count and the "i" after it: one kind.
        yield 'one that loses two flags, one after the other' => ['pattern' => '/1*+[^\w][^\w][^\w][^\w][^\w]*?12/si', 'expected' => '/1*+[^\w]{4}[^\w]*?12/', 'subjects' => ['1----12', '-----12', '1---12'], 'kinds' => [RewriteKind::RunCounted, RewriteKind::UnusedFlag]];
        // "a{65536,}" is past what PCRE counts: the class goes without it.
        yield 'beside a count that would be past 65535' => ['pattern' => '/a{65535}a+[\s\t]/', 'expected' => '/a{65535}a+\s/', 'subjects' => [str_repeat('a', 65_536)."\t", str_repeat('a', 65_535).' '], 'kinds' => [RewriteKind::CoveredMember, RewriteKind::ClassOfOne]];
        yield 'one that loses a flag and a backslash too' => ['pattern' => '/\%x*+[^\w][^\w][^\w][^\w][^\w]*?ab/s', 'expected' => '/%x*+[^\w]{4}[^\w]*?ab/', 'subjects' => ['%----ab', '%---ab'], 'kinds' => [RewriteKind::RunCounted, RewriteKind::UnusedFlag]];
    }

    /**
     * "[[:<:]]" is read as a "\b" and a look at the next character, which no
     * brackets hold: there is no group to take off.
     */
    #[Test]
    #[DataProvider('provideWordEdges')]
    public function test_a_word_edge_is_no_group_that_holds_nothing(string $pattern, string $without, string $subject, int $found): void
    {
        $this->requiresCompile($pattern);

        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame($found, preg_match($without, $subject));

        foreach ([true, false] as $verified) {
            $this->assertSame($pattern, (new Optimizer())->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verified))->optimized);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, found: int}>
     */
    public static function provideWordEdges(): iterable
    {
        yield 'both edges of a word' => ['pattern' => '/[[:<:]]foo[[:>:]]/', 'without' => '/\b(?=\w)foo\b(?<=\w)/', 'subject' => 'a foo.', 'found' => 1];
        yield 'an edge alone' => ['pattern' => '/[[:>:]]/', 'without' => '/\b(?<=\w)/', 'subject' => 'a.', 'found' => 1];
        yield 'an edge all its group holds' => ['pattern' => '/([[:<:]])a/', 'without' => '/(\b(?=\w))a/', 'subject' => '.a', 'found' => 1];
        yield 'an edge that is a branch' => ['pattern' => '/(?:[[:<:]]|\d,)a/', 'without' => '/(?:\b(?=\w)|\d,)a/', 'subject' => '.a', 'found' => 1];
        // The option keeps a written "\w" to ASCII, and not the look of an edge.
        yield 'before a letter past ASCII' => ['pattern' => '/(?aW)a[[:<:]]é/u', 'without' => '/(?aW)a\b(?=\w)é/u', 'subject' => 'aé', 'found' => 0];
    }

    /**
     * With no check of the result, a rewrite is made only where nothing in
     * the pattern may tell the two apart.
     */
    #[Test]
    #[DataProvider('provideRewritesOnlyACheckWouldRefuse')]
    public function test_an_unchecked_rewrite_finds_what_the_pattern_does(string $pattern, string $without, string $subject, string $expected): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(0, preg_match($without, $subject));
        $this->assertSame(1, preg_match($expected, $subject));

        // The JIT of 10.35 to 10.40 may misread some of them once rewritten.
        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44']));
        $this->assertSame($expected, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, expected: string}>
     */
    public static function provideRewritesOnlyACheckWouldRefuse(): iterable
    {
        // The first of two branches may be tried again, and not one of a
        // possessive repeat.
        yield 'an alternation before its own possessive repeat' => ['pattern' => '/(?:a|ab)(?:a|ab)*+c/', 'without' => '/(?:a|ab)++c/', 'subject' => 'abc', 'expected' => '/(?:a|ab)(?:a|ab)*+c/'];
        yield 'one that may match nothing' => ['pattern' => '/^(?:|a)(?:|a)*+b/', 'without' => '/^(?:|a)++b/', 'subject' => 'ab', 'expected' => '/^(?:|a)(?:|a)*+b/'];
        yield 'a repeat before its own possessive repeat' => ['pattern' => '/(?:ab?)(?:ab?)*+b/', 'without' => '/(?:ab?)++b/', 'subject' => 'ab', 'expected' => '/ab?(?:ab?)*+b/'];
        yield 'a branch of a branch reset that numbers two captures' => ['pattern' => '/(?|(?:(a)|(b))|(c))(d)(?(2)e|f)/', 'without' => '/(?|(a)|(b)|(c))(d)(?(2)e|f)/', 'subject' => 'adf', 'expected' => '/(?|(?:(a)|(b))|(c))(d)(?(2)e|f)/'];
        // PCRE2 makes "\R*" possessive before "\s", and not before a class.
        yield 'a class of a space after a newline sequence' => ['pattern' => '/a\R*[\s]b/', 'without' => '/a\R*\sb/', 'subject' => "a\nb", 'expected' => '/a\R*[\s]b/'];
    }

    /**
     * The same rewrites, where nothing tells the two apart.
     *
     * @param non-empty-list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideRewritesThatNeedNoCheck')]
    public function test_an_unchecked_rewrite_is_made_where_nothing_tells_the_two_apart(string $pattern, string $expected, array $subjects): void
    {
        $this->assertFindTheSame($pattern, $expected, $subjects);

        $this->assertSame($expected, (new Optimizer())->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>}>
     */
    public static function provideRewritesThatNeedNoCheck(): iterable
    {
        yield 'a word before its own possessive repeat' => ['pattern' => '/(?:ab)(?:ab)*+c/', 'expected' => '/(?:ab)++c/', 'subjects' => ['ababc', 'abc', 'ac']];
        yield 'an alternation before its own greedy repeat' => ['pattern' => '/(?:a|ab)(?:a|ab)*c/', 'expected' => '/(?:a|ab)+c/', 'subjects' => ['abac', 'abc', 'bc']];
        yield 'a letter past ASCII in a group of its own, where the pattern turns UTF on' => ['pattern' => '/(*UTF)x(?:é)+y/', 'expected' => '/(*UTF)xé+y/', 'subjects' => ['xééy', 'xy']];
        yield 'a class of a digit after a newline sequence' => ['pattern' => '/a\R*[\d]b/', 'expected' => '/a\R*\db/', 'subjects' => ["a\n1b", "a\r\n\n1b", 'a1b', "a\nb"]];
    }

    /**
     * @param non-empty-list<string> $subjects
     */
    private function assertFindTheSame(string $pattern, string $expected, array $subjects): void
    {
        $found = 0;
        foreach ($subjects as $subject) {
            $count = preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
            $this->assertIsInt($count, preg_last_error_msg());
            $this->assertSame($count, preg_match_all($expected, $subject, $kept, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL), $expected.' on '.json_encode($subject));
            $this->assertSame($matches, $kept, $expected.' on '.json_encode($subject));
            $found += $count > 0 ? 1 : 0;
        }
        $this->assertGreaterThan(0, $found, 'No subject shows what the pattern finds.');
        $this->assertLessThan(\count($subjects), $found, 'No subject shows what the pattern leaves.');
    }
}
