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

use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rewrite matches what preg_match() matches, not what the PCRE2
 * documentation says it should. Two of the engine's own optimizations
 * read items a rewrite would drop or reshape, on PCRE2 10.44 and 10.49,
 * with and without the JIT:
 *
 * - an item repeated zero times whose last branch is an assertion still
 *   tells the engine where a match may start: "/(?:x|(?=a)){0}\w/" never
 *   matches "\tb", where "/\w/" does;
 * - "\N" repeated right before "\R" is made possessive, though both match
 *   "\r": "/\N*\R/" does not match "a\r\x0Bb\r", where "/(?:\N)*\R/" does;
 * - a character repeated right before a group repeated possessively from
 *   zero is made possessive, as if the group could not be skipped:
 *   "/\.a+(?:-b)?+a/" does not match ".aaaa", where "/\.(?:a)+(?:-b)?+a/" does.
 */
final class EngineAgreementTest extends TestCase
{
    use PcreGates;

    /**
     * The releases PHP 8.1 to 8.4 bundle, and some a distribution may link.
     */
    private const JUDGED = ['10.39', '10.40', '10.42', '10.44', '10.46', '10.47', '10.50'];

    /**
     * A row whose lookbehind varies in length runs from PCRE2 10.43.
     *
     * @param list<string> $subjects
     * @param list<string> $asWritten the releases that keep the pattern, whose JIT may misread the rewrite
     * @param string       $since     the first release that compiles the pattern
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_rewrite_matches_what_the_engine_matched(string $pattern, string $expected, array $subjects, array $asWritten = [], string $since = '10.39'): void
    {
        $this->requiresCompile($pattern);
        foreach ($subjects as $subject) {
            $this->assertSame(
                [preg_match($pattern, $subject, $before), $before],
                [preg_match($expected, $subject, $after), $after],
                \sprintf('%s rewritten as %s differs on %s.', $pattern, $expected, json_encode($subject)),
            );
        }

        foreach (self::JUDGED as $release) {
            if (version_compare($release, $since, '>=')) {
                $optimized = Regex::create(['cache' => null, 'pcre_version' => $release])->optimize($pattern)->optimized;
                $this->assertSame(\in_array($release, $asWritten, true) ? $pattern : $expected, $optimized, 'PCRE2 '.$release);
            }
        }
    }

    /**
     * PCRE2 reads the second alternative of a group repeated no time as the
     * item the pattern opens with: such a pattern is left as written, as the
     * rewrites it was given find otherwise, with the JIT and without.
     */
    #[Test]
    #[DataProvider('provideStartsMovedByAZeroRepeat')]
    public function test_a_pattern_whose_zero_repeat_moves_the_start_is_left_as_written(string $pattern, string $rewritten, string $subject): void
    {
        $this->assertNotSame(self::firstMatch($pattern, $subject), self::firstMatch($rewritten, $subject), $pattern.' and '.$rewritten);
        $this->assertNotSame(self::firstMatch(PcreInterpreter::pattern($pattern), $subject), self::firstMatch(PcreInterpreter::pattern($rewritten), $subject), $pattern.' and '.$rewritten.' without the JIT');

        $result = Regex::create(['cache' => null])->optimize($pattern);

        $this->assertSame($pattern, $result->optimized);
        $this->assertSame([], $result->changes);
    }

    /**
     * @return iterable<string, array{pattern: string, rewritten: string, subject: string}>
     */
    public static function provideStartsMovedByAZeroRepeat(): iterable
    {
        yield 'a dot repeated in a later alternative' => ['pattern' => '/(?:x|.*){0}a/', 'rewritten' => '/a/', 'subject' => 'ba'];
        yield 'a dot repeated in a later alternative of a group counted from zero to zero' => ['pattern' => '/(?:x|.*){0,0}a/', 'rewritten' => '/a/', 'subject' => 'ba'];
        yield 'a dot counted from zero in a later alternative' => ['pattern' => '/(?:x|.{0,}){0}a/', 'rewritten' => '/a/', 'subject' => 'ba'];
        yield 'no newline repeated in a later alternative' => ['pattern' => '/(?:x|\N*){0}a/', 'rewritten' => '/a/', 'subject' => 'ba'];
        yield 'a dot repeated in a group in a later alternative' => ['pattern' => '/(?:x|(?:.*)){0}a/', 'rewritten' => '/a/', 'subject' => 'ba'];
        yield 'a dot repeated under s' => ['pattern' => '/(?:x|.*){0}a/s', 'rewritten' => '/a/', 'subject' => "b\na"];
        yield 'an empty group before a capture' => ['pattern' => '/(?:)(x|.*){0}a/', 'rewritten' => '/(x|.*){0}a/', 'subject' => 'ba'];
        yield 'an empty group before an anchor' => ['pattern' => '/(?:)(?:x|^){0}a/', 'rewritten' => '/(?:x|^){0}a/', 'subject' => 'ba'];
        yield 'a group repeated no time before an anchor' => ['pattern' => '/(?:a|b){0}(?:x|^){0}a/', 'rewritten' => '/(?:x|^){0}a/', 'subject' => 'ba'];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: list<string>, asWritten?: list<string>, since?: string}>
     */
    public static function providePatterns(): iterable
    {
        yield 'a lookahead last in an item repeated zero times' => [
            'pattern' => '/(?:x|(?=a)){0}\w/',
            'expected' => '/(?:x|(?=a)){0}\w/',
            'subjects' => ["\tb", 'ab'],
        ];

        yield 'a start of line last in an item repeated zero times' => [
            'pattern' => '/(?:x|^){0}\w/',
            'expected' => '/(?:x|^){0}\w/',
            'subjects' => ["\tb", 'b'],
        ];

        yield 'a possessive zero repeat of a start of line' => [
            'pattern' => '/c(?:1|^a){0}+\w/',
            'expected' => '/c(?:1|^a){0}+\w/',
            'subjects' => ['cb', "\tcb"],
        ];

        yield 'a zero repeat without an assertion still goes' => [
            'pattern' => '/a(?:x|y){0}b/',
            'expected' => '/ab/',
            'subjects' => ['ab', 'axb'],
        ];

        yield 'a zero repeat of a dot repeated from one in a later alternative still goes' => [
            'pattern' => '/(?:x|.+){0}a/',
            'expected' => '/a/',
            'subjects' => ['ba', 'a', 'xa', "b\na"],
        ];

        yield 'a zero repeat of a dot repeated up to a bound in a later alternative still goes' => [
            'pattern' => '/(?:x|.{0,3}){0}a/',
            'expected' => '/a/',
            'subjects' => ['ba', 'a', 'xa', "b\na"],
        ];

        yield 'a zero repeat of a dot repeated in its first alternative still goes' => [
            'pattern' => '/(?:.*|x){0}a/',
            'expected' => '/a/',
            'subjects' => ['ba', 'a', 'xa', "b\na"],
        ];

        yield 'a zero repeat beside a group repeated once at most with a dot repeated in a later alternative still goes' => [
            'pattern' => '/(?:x|.*)?b(?:y){0}a/',
            'expected' => '/(?:x|.*)?ba/',
            'subjects' => ['ba', 'xba', 'bba', "c\nba"],
        ];

        yield 'a grouped non-newline repeated before a newline sequence' => [
            'pattern' => '/(?:\N)*\R/',
            'expected' => '/(?:\N)*\R/',
            'subjects' => ["a\r\x0Bb\r", "a\n"],
        ];

        yield 'a grouped non-newline repeated lazily before a newline sequence' => [
            'pattern' => '/(?:\s{4}){2,}(?:\N){0,2}?\R/',
            'expected' => '/(?:\s{4}){2,}(?:\N){0,2}?\R/',
            'subjects' => ["\t\n \n \n\t\t  \t\t?\r"],
        ];

        yield 'a grouped letter repeated before an optional group of one character' => [
            'pattern' => '/\.(?:a)+(?:-)?+a/',
            'expected' => '/\.a+-?+a/',
            'subjects' => ['.aaaa', '.a-a'],
        ];

        // The JIT of 10.45 to 10.47 may misread a class counted from none
        // beside another choice, as in "/abcd[ef]{0,2}|wxyz/", and a group
        // counted so is taken for one.
        yield 'a grouped letter repeated before a counted atomic group made possessive' => [
            'pattern' => '/\.(?:\x61)+(?:(?>-)){0,2}+a{1}a{1}a{1}a{1}|a/',
            'expected' => '/\.(?:\x61)+(?:(?>-)){0,2}+a{4}|a/',
            'subjects' => ['.aaaaaaaa', '.a--aaaa'],
            'asWritten' => ['10.46', '10.47'],
        ];

        // The JIT of 10.35 to 10.40 may misread a run before another repeat.
        yield 'a grouped letter repeated before a group made possessive from one' => [
            'pattern' => '/\.(?:a)+(?:-b)++a/',
            'expected' => '/\.a+(?:-b)++a/',
            'subjects' => ['.a-ba', '.aaaa'],
            'asWritten' => ['10.39', '10.40'],
        ];

        yield 'a grouped letter repeated before an optional group of two made possessive' => [
            'pattern' => '/\.(?:a)+(?:-b)?+a/',
            'expected' => '/\.(?:a)+(?:-b)?+a/',
            'subjects' => ['.aaaa', '.a-ba'],
        ];

        yield 'a grouped letter repeated before an atomic group that can match empty' => [
            'pattern' => '/\.(?:a)+(?>(?:-b)?)a/',
            'expected' => '/\.(?:a)+(?>(?:-b)?)a/',
            'subjects' => ['.aaaa', '.a-ba'],
        ];

        yield 'a grouped letter repeated before an atomic group that cannot' => [
            'pattern' => '/\.(?:a)+(?>-b)a/',
            'expected' => '/\.a+(?>-b)a/',
            'subjects' => ['.a-ba', '.aaaa'],
        ];

        // In a lookbehind, "(?(c)X)" has the length of X alone, where
        // "(?(c)X|)" may also be empty: a rewritten "yes" branch writes no
        // "|" its source did not write.
        yield 'a conditional without a "no" branch whose "yes" branch is a group' => [
            'pattern' => '/(?<!(?(?=b)(?:bb)))c/',
            'expected' => '/(?<!(?(?=b)bb))c/',
            'subjects' => ['c', 'bc', 'bbc'],
        ];

        yield 'a conditional on a group without a "no" branch' => [
            'pattern' => '/(a)?(?<!(?(1)(?:a)))c/',
            'expected' => '/(a)?(?<!(?(1)a))c/',
            'subjects' => ['c', 'ac'],
        ];

        yield 'a conditional without a "no" branch whose "yes" branch is counted once' => [
            'pattern' => '/(a)?(?<!(?(1)(?:b){1}))c/',
            'expected' => '/(a)?(?<!(?(1)b))c/',
            'subjects' => ['c', 'ac', 'abc'],
        ];

        yield 'a conditional without a "no" branch whose "yes" branch is counted from one to one' => [
            'pattern' => '/(a)?(?<!(?(1)b{1,1}))c/',
            'expected' => '/(a)?(?<!(?(1)b))c/',
            'subjects' => ['c', 'ac', 'abc'],
        ];

        yield 'a conditional without a "no" branch whose "yes" branch holds a space under x' => [
            'pattern' => '/(a)?(?<!(?(1)a a))c/x',
            'expected' => '/(a)?(?<!(?(1)a a))c/x',
            'subjects' => ['c', 'ac', 'aac'],
        ];

        yield 'a conditional whose "no" branch is written empty' => [
            'pattern' => '/(a)?(?<!(?(1)(?:a)|))c/',
            'expected' => '/(a)?(?<!(?(1)a|))c/',
            'subjects' => ['c', 'ac'],
            'asWritten' => [],
            'since' => '10.43',
        ];
    }

    /**
     * The first match and its offset, none where there is none.
     *
     * @return array<array{string, int}>
     */
    private static function firstMatch(string $pattern, string $subject): array
    {
        preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE);

        return $match;
    }
}
