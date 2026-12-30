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

use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An alternation whose alternatives are all written alike is the one
 * alternative left once the others are removed: "(a|a)" is "(a)", not a
 * class of one character, "([a])". Each rewrite finds what the pattern
 * finds, captures included.
 */
final class DuplicateAlternativeTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'aa', 'ab', 'abaa', 'xaab', 'b', 'A', '.', 'x.a', 'abab', 'xaaa', 'abbc', 'xaay', '12a', 'x1y', 'bax', 'abx', '9'];

    /**
     * @param list<string> $changes
     */
    #[Test]
    #[DataProvider('provideAlternativesWrittenAlike')]
    public function test_an_alternation_written_alike_is_its_one_alternative(string $pattern, string $optimized, array $changes, bool $canonicalize = true): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');
        $this->assertNotFalse(@preg_match($optimized, ''), 'Oracle: PCRE2 compiles '.json_encode($optimized).'.');
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(
                self::found($pattern, $subject),
                self::found($optimized, $subject),
                'Oracle: '.$optimized.' finds what '.$pattern.' finds in '.json_encode($subject).'.',
            );
        }

        $result = Regex::create()->optimize($pattern, new OptimizerOptions(canonicalizeCharClasses: $canonicalize));

        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($changes, $result->changes);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, changes: list<string>, canonicalize?: bool}>
     */
    public static function provideAlternativesWrittenAlike(): iterable
    {
        yield 'a capture of one character written twice' => [
            'pattern' => '/(a|a)/',
            'optimized' => '/(a)/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        yield 'a character written three times' => [
            'pattern' => '/(a|a|a)/',
            'optimized' => '/(a)/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        yield 'the pattern itself written twice' => [
            'pattern' => '/a|a/',
            'optimized' => '/a/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        // The group that then holds one character changes nothing.
        yield 'a group that captures nothing' => [
            'pattern' => '/(?:a|a)b/',
            'optimized' => '/ab/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::GROUP_REMOVED],
        ];

        yield 'a repeated group that captures nothing' => [
            'pattern' => '/x(?:a|a)+/',
            'optimized' => '/xa+/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::GROUP_REMOVED],
        ];

        yield 'an escaped character written twice' => [
            'pattern' => '/(\.|\.)/',
            'optimized' => '/(\.)/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        yield 'an alternative of two characters written twice' => [
            'pattern' => '/(ab|ab)/',
            'optimized' => '/(ab)/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        yield 'a lookahead' => [
            'pattern' => '/(?=a|a)a/',
            'optimized' => '/(?=a)a/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        yield 'a named capture' => [
            'pattern' => '/(?<n>a|a)/',
            'optimized' => '/(?<n>a)/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        // Two alternatives that differ still make a class.
        yield 'two characters left' => [
            'pattern' => '/(a|b|a)/',
            'optimized' => '/([ab])/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::ALTERNATION_TO_CLASS],
        ];

        yield 'beside a count of one and a class written twice' => [
            'pattern' => '/(a|a)b{1}[aa]/',
            'optimized' => '/(a)ba/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::COUNT_OF_ONE, Rewriter::CLASS_MEMBERS, Rewriter::CLASS_OF_ONE],
        ];

        // Without canonical classes, a class keeps its members as written.
        yield 'beside a class kept as written' => [
            'pattern' => '/(a|a)b{1}[aa]/',
            'optimized' => '/(a)b[aa]/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::COUNT_OF_ONE],
            'canonicalize' => false,
        ];

        // The group left around a repeat changes nothing either, where no
        // quantifier repeats it.
        yield 'a repeat written twice in a group' => [
            'pattern' => '/(?:a*|a*)b/',
            'optimized' => '/a*b/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::GROUP_REMOVED],
        ];

        yield 'a lazy repeat written twice in a group' => [
            'pattern' => '/x(?:a+?|a+?)y/',
            'optimized' => '/xa+?y/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::GROUP_REMOVED],
        ];

        yield 'a sequence ending in a repeat written twice in a group' => [
            'pattern' => '/(?:ab*|ab*)c/',
            'optimized' => '/ab*c/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::GROUP_REMOVED],
        ];

        // A quantifier repeats the group: it stays.
        yield 'a repeat written twice in a repeated group' => [
            'pattern' => '/(?:a+|a+)+b/',
            'optimized' => '/(?:a+)+b/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        // The group an alternation leaves goes, and so does one written
        // around a repeat.
        yield 'a group written around a repeat' => [
            'pattern' => '/(?:a*)b/',
            'optimized' => '/a*b/',
            'changes' => [Rewriter::GROUP_REMOVED],
        ];

        // Alternatives written alike go before classes are merged: "\d|\d"
        // is "\d", not a class of "0-9" twice.
        yield 'a shorthand written twice, repeated' => [
            'pattern' => '/(?:\d|\d)+/',
            'optimized' => '/\d+/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::GROUP_REMOVED],
        ];

        yield 'a shorthand written twice, repeated, classes kept as written' => [
            'pattern' => '/(?:\d|\d)+/',
            'optimized' => '/\d+/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::GROUP_REMOVED],
            'canonicalize' => false,
        ];

        yield 'a shorthand around a class of digits' => [
            'pattern' => '/\d|[0-9]|\d/',
            'optimized' => '/\d/',
            'changes' => [Rewriter::DIGITS, Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        // A class and a shorthand are merged: a member the class already
        // holds is not written again.
        yield 'a class holding the digits and a shorthand, merged' => [
            'pattern' => '/(?:[a0-9]|\d)+/',
            'optimized' => '/[a0-9]+/',
            'changes' => [Rewriter::MERGED_CLASSES, Rewriter::GROUP_REMOVED],
        ];

        yield 'a class holding the digits and a shorthand, merged, classes kept as written' => [
            'pattern' => '/(?:[a0-9]|\d)+/',
            'optimized' => '/[a0-9]+/',
            'changes' => [Rewriter::MERGED_CLASSES, Rewriter::GROUP_REMOVED],
            'canonicalize' => false,
        ];

        yield 'two classes and the class they make, merged' => [
            'pattern' => '/[a]|[b]|[ab]/',
            'optimized' => '/[ab]/',
            'changes' => [Rewriter::MERGED_CLASSES],
            'canonicalize' => false,
        ];

        // The first sets the option, and the second is read under it.
        yield 'an option at the start of both' => [
            'pattern' => '/(?i)ab|(?i)ab/',
            'optimized' => '/(?i)ab/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE],
        ];

        yield 'two classes of the same letters, merged' => [
            'pattern' => '/(?:[ab]|[ba])x/',
            'optimized' => '/[ab]x/',
            'changes' => [Rewriter::MERGED_CLASSES, Rewriter::GROUP_REMOVED],
            'canonicalize' => false,
        ];
    }

    /**
     * An option set in an alternative, "(?i)", holds for the alternatives
     * after it, and in the group around it alone; "(*THEN)" goes on to the
     * next alternative of its group, and past the group where it has one
     * only. The rewriter reads both itself: the automata, which would refuse
     * the whole rewrite, are off.
     *
     * Engine: PCRE2 10.40 to 10.50, with the JIT and with "(*NO_JIT)".
     *
     * @param string $naive   the pattern without the alternative or the group
     * @param string $subject where the engine tells the two apart
     */
    #[Test]
    #[DataProvider('provideAlternativesReadApart')]
    public function test_an_alternative_read_otherwise_than_the_one_written_alike_stays(string $pattern, string $optimized, string $naive, string $subject): void
    {
        foreach (['', '(*NO_JIT)'] as $verb) {
            $this->assertNotSame(
                self::found('/'.$verb.substr($pattern, 1), $subject),
                self::found('/'.$verb.substr($naive, 1), $subject),
                'Oracle: '.$pattern.' and '.$naive.' read '.json_encode($subject).' apart.',
            );
            foreach ([$subject, ...self::SUBJECTS] as $read) {
                $this->assertSame(
                    self::found('/'.$verb.substr($pattern, 1), $read),
                    self::found('/'.$verb.substr($optimized, 1), $read),
                    'Oracle: '.$optimized.' finds what '.$pattern.' finds in '.json_encode($read).'.',
                );
            }
        }

        $this->assertSame($optimized, Regex::create()->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, naive: string, subject: string}>
     */
    public static function provideAlternativesReadApart(): iterable
    {
        yield 'an alternative past an option' => [
            'pattern' => '/ab|b(?i)|ab/',
            'optimized' => '/ab|b(?i)|ab/',
            'naive' => '/ab|b(?i)/',
            'subject' => 'AB',
        ];

        yield 'an option set after the first letter' => [
            'pattern' => '/x(?:a(?i)|a(?i))b/',
            'optimized' => '/x(?:a(?i)|a(?i))b/',
            'naive' => '/x(?:a(?i))b/',
            'subject' => 'xAb',
        ];

        // The group ends the option: "b" after it is read as written.
        yield 'a group around an option' => [
            'pattern' => '/(?:(?i)a|(?i)a)b/',
            'optimized' => '/(?:(?i)a)b/',
            'naive' => '/(?i)ab/',
            'subject' => 'aB',
        ];

        yield 'an option set and taken back between the two' => [
            'pattern' => '/(?i)ab|(?-i)x|(?i)ab|c/',
            'optimized' => '/(?i)ab|(?-i)x|(?i)ab|c/',
            'naive' => '/(?i)ab|(?-i)x|c/',
            'subject' => 'C',
        ];

        // Both read under the option: the second goes.
        yield 'two alternatives past an option' => [
            'pattern' => '/ab|x(?i)|ab|ab/',
            'optimized' => '/ab|x(?i)|ab/',
            'naive' => '/ab|x(?i)/',
            'subject' => 'AB',
        ];

        yield 'an alternative that goes on to the next' => [
            'pattern' => '/b*(?:(*THEN)\b|(*THEN)\b)b/',
            'optimized' => '/b*(?:(*THEN)\b|(*THEN)\b)b/',
            'naive' => '/b*(*THEN)\bb/',
            'subject' => 'bx',
        ];

        // The last "#" opens a comment, which matches the empty string.
        yield 'a comment that ends the pattern' => [
            'pattern' => '/\#|ab|#/x',
            'optimized' => '/\#|ab|#/x',
            'naive' => '/\#|ab/x',
            'subject' => 'b',
        ];

        yield 'a type and a comment that ends the pattern' => [
            'pattern' => '/a\w\#|b|a\w#/x',
            'optimized' => '/a\w\#|b|a\w#/x',
            'naive' => '/a\w\#|b/x',
            'subject' => 'aa',
        ];
    }

    /**
     * What preg_match_all() finds, each match with its captures, or false
     * when the pattern fails.
     *
     * @return array<mixed>|false
     */
    private static function found(string $pattern, string $subject): array|false
    {
        if (false === @preg_match_all($pattern, $subject, $found, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            return false;
        }

        return $found;
    }
}
