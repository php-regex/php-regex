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
            'optimized' => '/(a)b[a]/',
            'changes' => [Rewriter::DUPLICATE_ALTERNATIVE, Rewriter::COUNT_OF_ONE, Rewriter::CLASS_MEMBERS],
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

        // Only the group an alternation leaves is removed: one written
        // around a repeat stays as written.
        yield 'a group written around a repeat' => [
            'pattern' => '/(?:a*)b/',
            'optimized' => '/(?:a*)b/',
            'changes' => [],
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

        yield 'two classes of the same letters, merged' => [
            'pattern' => '/(?:[ab]|[ba])x/',
            'optimized' => '/[ab]x/',
            'changes' => [Rewriter::MERGED_CLASSES, Rewriter::GROUP_REMOVED],
            'canonicalize' => false,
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
