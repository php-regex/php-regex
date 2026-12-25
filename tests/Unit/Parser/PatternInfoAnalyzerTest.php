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

namespace PHPRegex\Tests\Unit\Parser;

use PHPRegex\Parser\Analysis\PatternInfo;
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\BsrConvention;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\NewlineConvention;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The facts PCRE2 computes on a compiled pattern, read from the tree. Every
 * expected value was read from pcre2test 10.49 ("/I") or, for what PCRE2
 * does not report (match lengths, the end anchor), from preg_match() on PHP
 * 8.4.26; the witness tests below replay the engine.
 *
 * The exact facts (capture count, names, back reference, \C, limits,
 * newline, BSR) equal PCRE2's. The others are sound bounds: a length range
 * holds every match, an anchor is true only when proven.
 */
final class PatternInfoAnalyzerTest extends TestCase
{
    use PcreGates;

    /**
     * Every row is read for one target, so that no row depends on the PHP
     * running the suite: the variable-length lookbehinds need PCRE2 10.43.
     */
    private const TARGET = ['php_version' => '8.4', 'pcre_version' => '10.44'];

    /**
     * The subjects every always-matching row is replayed on: nothing, one
     * character, a newline in the middle, a newline alone, a final newline,
     * the spaced word of phpstan/phpstan#14490, a "0" and an invalid UTF-8
     * byte, which "u" turns into false, outside the facts.
     */
    private const SUBJECTS = ['', 'a', "a\nb", "\n", "ab\n", ' DESC', '0', "\xff"];

    #[Test]
    public function test_analysis_version_is_4(): void
    {
        $this->assertSame('4', PatternInfoAnalyzer::ANALYSIS_VERSION);
    }

    #[Test]
    public function test_pattern_info_is_a_final_readonly_value_with_the_documented_facts(): void
    {
        $class = new \ReflectionClass(PatternInfo::class);

        $this->assertTrue($class->isFinal());
        $this->assertTrue(self::everyPropertyIsReadonly(PatternInfo::class));

        $properties = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            $class->getProperties(\ReflectionProperty::IS_PUBLIC),
        );
        sort($properties);

        // canMatchEmpty was cut: it is minMatchLength === 0.
        $this->assertSame([
            'alwaysMatches', 'alwaysMatchesFromAnyOffset', 'anchoredEnd', 'anchoredStart', 'bsr', 'captureCount', 'depthLimit', 'heapLimit', 'matchLimit',
            'maxBackreference', 'maxLookbehind', 'maxMatchLength', 'minMatchLength', 'names', 'newline', 'usesBackslashC',
        ], $properties);

        $constructor = $class->getConstructor();
        $this->assertInstanceOf(\ReflectionMethod::class, $constructor);
        $this->assertStringContainsString('@internal', (string) $constructor->getDocComment());
    }

    /**
     * From PCRE2 10.45 on, "\p{Lu}" takes every cased letter under i, and the
     * class every character: before, "a" does not match.
     */
    #[Test]
    public function test_the_facts_are_those_of_the_target(): void
    {
        $pattern = '/^[\p{Lu}\P{L&}]*$/iu';
        $this->assertSame(1, preg_match($pattern, 'A1'));
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters) ? 1 : 0, preg_match($pattern, 'a'));

        foreach (['10.44' => false, '10.45' => true] as $release => $alwaysMatches) {
            $parser = RegexParser::create(['pcre_version' => $release]);

            $this->assertSame($alwaysMatches, PatternInfoAnalyzer::analyzePattern($parser, $pattern)->alwaysMatches, 'PCRE2 '.$release);
        }
    }

    #[Test]
    #[DataProvider('provideCaptureCounts')]
    public function test_capture_count_is_read_from_the_pattern(string $pattern, int $expected): void
    {
        $this->assertSame($expected, $this->info($pattern)->captureCount);
    }

    /**
     * pcre2test "Capture group count".
     *
     * @return iterable<string, array{pattern: string, expected: int}>
     */
    public static function provideCaptureCounts(): iterable
    {
        yield 'no group' => ['pattern' => '/abc/', 'expected' => 0];
        yield 'empty pattern' => ['pattern' => '//', 'expected' => 0];
        yield 'three groups' => ['pattern' => '/(a)(b)(c)/', 'expected' => 3];
        yield 'groups that do not capture' => ['pattern' => '/(?:a)(?>b)(?=c)(?<=d)/', 'expected' => 0];
        yield 'branch reset counts its widest branch' => ['pattern' => '/(?|(a)|(b)(c))\k<n>(?<n>d)/', 'expected' => 3];
        yield 'n modifier keeps named groups only' => ['pattern' => '/(a)(?<n>b)/n', 'expected' => 1];
        yield 'inline n keeps named groups only' => ['pattern' => '/(?n)(a)(?<n>b)/', 'expected' => 1];
        yield 'group inside DEFINE' => ['pattern' => '/(?(DEFINE)(?<d>\d))(?&d)/', 'expected' => 1];
        yield 'duplicate names under J' => ['pattern' => '/(?<n>a)|(?<n>b)/J', 'expected' => 2];
    }

    /**
     * @param array<string, list<int>> $expected
     */
    #[Test]
    #[DataProvider('provideNames')]
    public function test_names_map_each_name_to_its_group_numbers(string $pattern, array $expected): void
    {
        $this->assertSame($expected, $this->info($pattern)->names);
    }

    /**
     * pcre2test "Named capture groups": sorted by name, as PCRE2's name
     * table is, each name with its numbers ascending.
     *
     * @return iterable<string, array{pattern: string, expected: array<string, list<int>>}>
     */
    public static function provideNames(): iterable
    {
        yield 'no name' => ['pattern' => '/(a)(b)/', 'expected' => []];
        yield 'names sorted as PCRE2 sorts them' => ['pattern' => '/(?<b>x)(?<a>y)/', 'expected' => ['a' => [2], 'b' => [1]]];
        yield 'duplicate names under J' => ['pattern' => '/(?<n>a)|(?<n>b)/J', 'expected' => ['n' => [1, 2]]];
        yield 'duplicate names under inline J' => ['pattern' => '/(?J)(?<n>a)|(?<n>b)/', 'expected' => ['n' => [1, 2]]];
        yield 'one name in a branch reset' => ['pattern' => '/(?|(?<x>a)|(?<x>b))/', 'expected' => ['x' => [1]]];
        yield 'named group after a branch reset' => ['pattern' => '/(?|(a)|(b)(c))\k<n>(?<n>d)/', 'expected' => ['n' => [3]]];
        yield 'Python and quoted spellings' => ['pattern' => "/(?P<name>a)(?'q'b)/", 'expected' => ['name' => [1], 'q' => [2]]];
        yield 'n modifier numbers the named group 1' => ['pattern' => '/(a)(?<n>b)/n', 'expected' => ['n' => [1]]];
        // Met as group 2 first, then as group 1: listed ascending.
        yield 'duplicate name met out of order in a branch reset' => ['pattern' => '/(?J)(?|(x)(?<b>y)|(?<b>z))/', 'expected' => ['b' => [1, 2]]];
    }

    #[Test]
    #[DataProvider('provideMaxBackreferences')]
    public function test_max_backreference_is_the_highest_group_a_reference_can_resolve_to(string $pattern, int $expected): void
    {
        $this->assertSame($expected, $this->info($pattern)->maxBackreference);
    }

    /**
     * pcre2test "Max back reference", 0 when it prints none.
     *
     * @return iterable<string, array{pattern: string, expected: int}>
     */
    public static function provideMaxBackreferences(): iterable
    {
        yield 'no reference' => ['pattern' => '/(a)(b)/', 'expected' => 0];
        yield 'numbered' => ['pattern' => '/(a)\1/', 'expected' => 1];
        yield 'the highest referenced, not the group count' => ['pattern' => '/(a)(b)\g{1}/', 'expected' => 1];
        yield 'relative' => ['pattern' => '/(a)(b)(c)\g{-2}/', 'expected' => 2];
        yield 'relative without braces' => ['pattern' => '/(a)\g-1/', 'expected' => 1];
        yield 'relative forward' => ['pattern' => '/(a)\g{+1}(b)/', 'expected' => 2];
        yield 'numbered without braces' => ['pattern' => '/(a)(b)\g1/', 'expected' => 1];
        yield 'relative condition, forward' => ['pattern' => '/(?(+1)a)(b)/', 'expected' => 1];
        yield 'relative condition, backward' => ['pattern' => '/(a)(?(-1)b)/', 'expected' => 1];
        yield 'named condition in quotes' => ['pattern' => "/(?('n')a)(?<n>b)/", 'expected' => 1];
        yield 'named recursion condition' => ['pattern' => '/(?(R&n)a|b)(?<n>c)/', 'expected' => 1];
        yield 'named recursion condition to a duplicate name' => ['pattern' => '/(?J)(?<n>a)|(?<n>b)(?(R&n)c)/', 'expected' => 2];
        yield 'forward reference' => ['pattern' => '/(a)(?:\2)?(b)/', 'expected' => 2];
        yield 'named reference in a branch reset' => ['pattern' => '/(?|(a)|(b)(c))\k<n>(?<n>d)/', 'expected' => 3];
        yield 'named reference to a duplicate name' => ['pattern' => '/(?J)(?<n>a)|(?<n>b)\k<n>/', 'expected' => 2];
        yield 'Python spelling, the call is not a reference' => ['pattern' => '/(?P<n>a)(?P=n)(?P>n)/', 'expected' => 1];
        yield 'numbered condition' => ['pattern' => '/(?(2)a)()()/', 'expected' => 2];
        yield 'named condition' => ['pattern' => '/(?(<n>)a)(?<n>b)/', 'expected' => 1];
        yield 'subroutine call' => ['pattern' => '/(?1)(a)/', 'expected' => 0];
        yield 'whole-pattern recursion' => ['pattern' => '/(a)(?R)?/', 'expected' => 0];
        yield 'recursion condition by number' => ['pattern' => '/(?(R1)a|b)(c)/', 'expected' => 0];
        // A group with the exact name "R2" or "R" makes the condition a test
        // of that group, wherever it stands (pcre2test 10.49).
        yield 'condition R2 on a group named R2' => ['pattern' => '/(?<R2>a)(?(R2)b|c)/', 'expected' => 1];
        yield 'condition R2 on a group named R2 after it' => ['pattern' => '/(?(R2)b|c)(?<R2>a)/', 'expected' => 1];
        yield 'condition R on a group named R' => ['pattern' => '/(?<R>a)(?(R)b|c)/', 'expected' => 1];
        yield 'condition R1, the name wins over group 1' => ['pattern' => '/(a)(?<R1>x)?(?(R1)b|c)/', 'expected' => 2];
        yield 'condition R1 on a group named R1 that is group 1' => ['pattern' => '/(?<R1>x)(a)(?(R1)b|c)/', 'expected' => 1];
        yield 'condition R on a duplicate name' => ['pattern' => '/(?J)(?:(?<R>a)|(?<R>b))(?(R)c|d)/', 'expected' => 2];
        yield 'condition R2 on a group named R2 inside an assertion' => ['pattern' => '/(?(R2)a|c)(*pla:(?<R2>a))/', 'expected' => 1];
    }

    /**
     * The tree is read as written: a reference the validator refuses, as it
     * names no group, gets an answer, not an error.
     */
    #[Test]
    #[DataProvider('provideReferencesToNoGroup')]
    public function test_a_reference_to_no_group_counts_nothing(string $pattern, int $expected): void
    {
        $this->assertFalse(RegexParser::create(self::TARGET)->validate($pattern)->isValid, 'PCRE2 refuses it.');
        $this->assertSame($expected, $this->info($pattern)->maxBackreference);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: int}>
     */
    public static function provideReferencesToNoGroup(): iterable
    {
        yield 'unknown name' => ['pattern' => '/\k<zz>/', 'expected' => 0];
        yield 'relative, before any group' => ['pattern' => '/\g{-1}(a)/', 'expected' => 0];
        yield 'relative zero' => ['pattern' => '/(a)\g{-0}(b)/', 'expected' => 0];
        yield 'named recursion condition, unknown name' => ['pattern' => '/(?(R&zz)a|b)/', 'expected' => 0];
        yield 'unknown name beside a known group' => ['pattern' => '/(a)(b)\2\k<zz>/', 'expected' => 2];
        yield 'numbered, past the last group' => ['pattern' => '/(a)\2/', 'expected' => 0];
        yield 'numbered condition, past the last group' => ['pattern' => '/(a)(?(2)b)/', 'expected' => 0];
        yield 'relative, forward past the last group' => ['pattern' => '/(a)\g{+1}/', 'expected' => 0];
        yield 'relative condition, forward past the last group' => ['pattern' => '/(a)(?(+1)b)/', 'expected' => 0];
        yield 'relative, back past a branch reset' => ['pattern' => '/(?|(a)|(b))\g{-2}/', 'expected' => 0];
    }

    #[Test]
    #[DataProvider('provideMatchLengths')]
    public function test_match_length_bounds_what_matches_0_holds(string $pattern, int $min, ?int $max): void
    {
        $info = $this->info($pattern);

        $this->assertSame($min, $info->minMatchLength, 'minimum');
        $this->assertSame($max, $info->maxMatchLength, 'maximum');
    }

    /**
     * Lengths of $matches[0]: characters under "u" or "(*UTF)", bytes
     * otherwise; null is unbounded.
     *
     * @return iterable<string, array{pattern: string, min: int, max: int|null}>
     */
    public static function provideMatchLengths(): iterable
    {
        yield 'empty pattern' => ['pattern' => '//', 'min' => 0, 'max' => 0];
        yield 'zero repeat' => ['pattern' => '/a{0}/', 'min' => 0, 'max' => 0];
        yield 'bounded repeat' => ['pattern' => '/a{2,5}/', 'min' => 2, 'max' => 5];
        yield 'unbounded repeat' => ['pattern' => '/a+/', 'min' => 1, 'max' => null];
        yield 'star on a group' => ['pattern' => '/(?:ab)*/', 'min' => 0, 'max' => null];
        yield 'alternation' => ['pattern' => '/a|bcd/', 'min' => 1, 'max' => 3];
        yield 'empty branch' => ['pattern' => '/a|/', 'min' => 0, 'max' => 1];
        yield 'optional group' => ['pattern' => '/(a)?b/', 'min' => 1, 'max' => 2];
        yield 'lookahead consumes nothing' => ['pattern' => '/(?=abc)a/', 'min' => 1, 'max' => 1];
        yield 'assertions consume nothing' => ['pattern' => '/^\bx$/', 'min' => 1, 'max' => 1];
        yield 'newline sequence' => ['pattern' => '/\R/', 'min' => 1, 'max' => 2];
        yield 'two-byte character in bytes' => ['pattern' => '/é/', 'min' => 2, 'max' => 2];
        yield 'two-byte character under u' => ['pattern' => '/é/u', 'min' => 1, 'max' => 1];
        yield 'two-byte character under (*UTF)' => ['pattern' => '/(*UTF)é/', 'min' => 1, 'max' => 1];
        yield 'caseless k matches the three-byte Kelvin sign as one character' => ['pattern' => '/(?i)k/u', 'min' => 1, 'max' => 1];
        yield 'extended grapheme cluster' => ['pattern' => '/\X/u', 'min' => 1, 'max' => null];
        // \K moves where $matches[0] starts: it may hold nothing, and at most
        // what the match consumed.
        yield '\K drops the minimum to 0' => ['pattern' => '/a\Kb/', 'min' => 0, 'max' => 2];
        // A \K inside a lookbehind starts $matches[0] before the match: "bc"
        // for /(?<=a\Kb)c/ on "abc", longer than the one byte consumed.
        yield '\K inside a lookbehind' => ['pattern' => '/(?<=a\Kb)c/', 'min' => 0, 'max' => null];
        yield '\K reached from a call inside a lookbehind' => ['pattern' => '/(?<=(?1))c(a\Kb)?/', 'min' => 0, 'max' => null];
        // parse() takes a length past PHP_INT_MAX, which PCRE refuses as too
        // large (PHP 8.4.27, PCRE2 10.49): the minimum saturates, the maximum
        // reads as unbounded.
        yield 'a length past PHP_INT_MAX' => ['pattern' => '/(?:(?:(?:(?:a{65535}){65535}){65535}){65535}){65535}/', 'min' => \PHP_INT_MAX, 'max' => null];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideMatchLengthSubjects')]
    public function test_match_length_holds_every_match_the_engine_finds(string $pattern, array $subjects): void
    {
        // "\K" inside a lookbehind follows the PHP version, not the PCRE2
        // release: PCRE2 has refused it at compile by default since 10.37
        // (error 199), PHP 8.2 to 8.4 set PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK
        // in every compile and allow it on any engine, and PHP 8.5 does not
        // set it, so the pattern is refused there (src/Parser/PcreTarget.php
        // documents the 8.5 rule).
        if ('/(?<=a\Kb)c/' === $pattern) {
            $this->forbidsPhp('8.4', $pattern, 'no longer allows \K in a lookbehind and refuses it at compile');
        }

        $info = $this->info($pattern);
        $flags = substr($pattern, (int) strrpos($pattern, '/') + 1);
        $characters = str_contains($flags, 'u') || str_starts_with($pattern, '/(*UTF)');

        $found = 0;
        foreach ($subjects as $subject) {
            $this->assertNotFalse(preg_match_all($pattern, $subject, $matches));
            foreach ($matches[0] as $match) {
                $length = $characters ? mb_strlen($match, 'UTF-8') : \strlen($match);
                $this->assertGreaterThanOrEqual($info->minMatchLength, $length, \sprintf('"%s" on "%s"', $match, $subject));
                if (null !== $info->maxMatchLength) {
                    $this->assertLessThanOrEqual($info->maxMatchLength, $length, \sprintf('"%s" on "%s"', $match, $subject));
                }
                $found++;
            }
        }

        $this->assertGreaterThan(0, $found, 'No subject matched: the row checks nothing.');
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideMatchLengthSubjects(): iterable
    {
        yield 'bounded repeat' => ['pattern' => '/a{2,5}/', 'subjects' => ['aa', 'aaaaaaa', 'xaaax']];
        yield 'alternation' => ['pattern' => '/a|bcd/', 'subjects' => ['a', 'bcd', 'abcda']];
        yield 'newline sequence' => ['pattern' => '/\R/', 'subjects' => ["\r\n", "\n", "\r"]];
        yield 'two-byte character in bytes' => ['pattern' => '/é/', 'subjects' => ['é', 'café']];
        yield 'two-byte character under u' => ['pattern' => '/é/u', 'subjects' => ['é', 'café']];
        yield 'Kelvin sign under u' => ['pattern' => '/(?i)k/u', 'subjects' => ["\u{212A}", 'k', 'K']];
        yield '\K' => ['pattern' => '/a\Kb/', 'subjects' => ['ab', 'xaby']];
        yield 'lookahead' => ['pattern' => '/(?=abc)a/', 'subjects' => ['abc', 'xabcx']];
        yield '\K inside a lookbehind' => ['pattern' => '/(?<=a\Kb)c/', 'subjects' => ['abc', 'xabcy']];
        yield '\K reached from a call inside a lookbehind' => ['pattern' => '/(?<=(?1))c(a\Kb)?/', 'subjects' => ['abc']];
    }

    #[Test]
    #[DataProvider('provideMaxLookbehinds')]
    public function test_max_lookbehind_is_the_longest_lookbehind_body(string $pattern, int $expected): void
    {
        $this->assertSame($expected, $this->info($pattern)->maxLookbehind);
    }

    /**
     * pcre2test "Max lookbehind", except where PCRE2 also counts the one
     * character "\b", "\B" or "\A" look back at: those rows say so.
     *
     * @return iterable<string, array{pattern: string, expected: int}>
     */
    public static function provideMaxLookbehinds(): iterable
    {
        yield 'no lookbehind' => ['pattern' => '/abc/', 'expected' => 0];
        // PCRE2 says 1: it counts the character \b reads. Documented.
        yield 'word boundary is not a lookbehind' => ['pattern' => '/\bx/', 'expected' => 0];
        yield 'longest branch' => ['pattern' => '/(?<=ab|c)\bx\1(a)/', 'expected' => 2];
        yield 'beside a word boundary' => ['pattern' => '/a\b(?<=xyz)/', 'expected' => 3];
        yield 'nested lookbehind' => ['pattern' => '/(?<=a(?<=bc))d/', 'expected' => 2];
        yield 'variable-length repeat' => ['pattern' => '/(?<=a{1,3})b/', 'expected' => 3];
        yield 'negative lookbehind under u, in characters' => ['pattern' => '/(?<!\x{100}ab)c/u', 'expected' => 3];
        yield 'two-byte character in bytes' => ['pattern' => '/(?<=é)a/', 'expected' => 2];
        yield 'two-byte character under u' => ['pattern' => '/(?<=é)a/u', 'expected' => 1];
        // A group repeated zero times is empty, as PCRE2 10.43 and later
        // measure it (pcre2test 10.49: 1).
        yield 'group repeated zero times' => ['pattern' => '/(?<=(?:a|bc){0}d)x/', 'expected' => 1];
    }

    /**
     * @param array<string, int> $expected by PCRE2 release
     */
    #[Test]
    #[DataProvider('provideLookbehindsMeasuredOrNot')]
    public function test_max_lookbehind_counts_only_the_lookbehinds_pcre2_measures(string $pattern, array $expected): void
    {
        foreach ($expected as $release => $max) {
            $ast = RegexParser::create(['php_version' => '8.0', 'pcre_version' => $release])->parse($pattern);

            $this->assertSame($max, (new PatternInfoAnalyzer(new PcreTarget(80000, $release)))->analyze($ast)->maxLookbehind, \sprintf('%s on PCRE2 %s', $pattern, $release));
        }
    }

    /**
     * pcre2test "/I" of each release named, 0 where it prints no "Max
     * lookbehind". PCRE2 measures the lookbehinds the pattern holds outside
     * any other, and those it meets while measuring one: not after a
     * "(*ACCEPT)" or a "(*FAIL)" that ends the branch, nor in a DEFINE group
     * from 10.35, nor in a lookahead before 10.34. Before 10.34 it reports
     * the longest branch it measures for them, of a group too.
     *
     * @return iterable<string, array{pattern: string, expected: array<string, int>}>
     */
    public static function provideLookbehindsMeasuredOrNot(): iterable
    {
        yield 'after an accept' => ['pattern' => '/(?<=(*ACCEPT)(?<=abcd))/', 'expected' => ['10.32' => 0, '10.34' => 0, '10.35' => 0, '10.43' => 0, '10.49' => 0]];
        yield 'after a fail' => ['pattern' => '/(?<=(*FAIL)(?<=abcd))/', 'expected' => ['10.32' => 0, '10.49' => 0]];
        yield 'after an accept in a group' => ['pattern' => '/(?<=(?:(*ACCEPT)(?<=abcd)))/', 'expected' => ['10.32' => 0, '10.49' => 0]];
        yield 'after an accept behind two characters' => ['pattern' => '/(?<=ab(*ACCEPT)(?<=abcd))/', 'expected' => ['10.32' => 2, '10.42' => 2, '10.49' => 2]];
        yield 'after an accept in the second branch' => ['pattern' => '/(?<=a|(*ACCEPT)(?<=abcd))/', 'expected' => ['10.32' => 1, '10.49' => 1]];
        yield 'after an accept in a condition' => ['pattern' => '/(?<=(?(1)(*ACCEPT)(?<=abcd)))()/', 'expected' => ['10.32' => 0, '10.49' => 0]];
        yield 'after an accept beside another lookbehind' => ['pattern' => '/(?<=(*ACCEPT)(?<=abcd))(?<=xy)/', 'expected' => ['10.32' => 2, '10.49' => 2]];
        yield 'after an accept in a nested lookbehind' => ['pattern' => '/(?<=a(?<=(*ACCEPT)(?<=abcde)))/', 'expected' => ['10.32' => 1, '10.49' => 1]];
        yield 'in a DEFINE group' => ['pattern' => '/(?<=(?(DEFINE)(?<=abcd)))/', 'expected' => ['10.35' => 0, '10.43' => 0, '10.49' => 0]];
        yield 'in a DEFINE group before a character' => ['pattern' => '/(?<=(?(DEFINE)(?<=abcd))b)/', 'expected' => ['10.35' => 1, '10.49' => 1]];
        yield 'in a group in a DEFINE group' => ['pattern' => '/(?<=(?(DEFINE)((?<=abcd))))/', 'expected' => ['10.32' => 4, '10.34' => 4, '10.35' => 0, '10.49' => 0]];
        yield 'in a DEFINE group after a character' => ['pattern' => '/(?<=(?(DEFINE)x(?<=abcde))y)/', 'expected' => ['10.32' => 5, '10.34' => 5, '10.35' => 1, '10.49' => 1]];
        yield 'in a lookahead' => ['pattern' => '/(?<=(?=(?<=abcd)))/', 'expected' => ['10.32' => 0, '10.33' => 0, '10.34' => 4, '10.49' => 4]];
        yield 'in a negative lookahead' => ['pattern' => '/(?<=(?!(?<=abcd)))/', 'expected' => ['10.33' => 0, '10.34' => 4]];
        yield 'in a lookahead after a character' => ['pattern' => '/(?<=(?=a(?<=abcd))b)/', 'expected' => ['10.33' => 1, '10.34' => 4]];
        yield 'after an accept in a lookahead' => ['pattern' => '/(?<=(?=(*ACCEPT)(?<=abcd)))/', 'expected' => ['10.33' => 0, '10.34' => 4, '10.49' => 4]];
        yield 'in a lookahead condition' => ['pattern' => '/(?<=(?(?=(?<=abcd))x))/', 'expected' => ['10.33' => 1, '10.34' => 4, '10.49' => 4]];
        yield 'in a DEFINE group in a lookahead' => ['pattern' => '/(?<=(?=x(?(DEFINE)(?<=abcde))))/', 'expected' => ['10.33' => 0, '10.35' => 5, '10.49' => 5]];
        yield 'after an accept, reached through a call' => ['pattern' => '/(?<=(*ACCEPT)((?<=abcd)))(?<=(?1))/', 'expected' => ['10.32' => 4, '10.49' => 4]];
        yield 'in a DEFINE group outside any lookbehind' => ['pattern' => '/(?(DEFINE)(?<=abcd))/', 'expected' => ['10.35' => 4, '10.49' => 4]];
        yield 'after a commit' => ['pattern' => '/(?<=(*COMMIT)(?<=abcd))/', 'expected' => ['10.32' => 4, '10.49' => 4]];
        // Before 10.34 PCRE2 counts every branch it measures for a
        // lookbehind, those of a group in it or of a group it calls too.
        yield 'group called and repeated zero times' => ['pattern' => '/(?<n>ab)(c)(?<!(?2){0})/', 'expected' => ['10.32' => 1, '10.33' => 1, '10.34' => 0, '10.49' => 0]];
        yield 'longer group repeated zero times' => ['pattern' => '/(?<=(?:abc|xyz){0}d)/', 'expected' => ['10.32' => 3, '10.33' => 3, '10.34' => 1, '10.49' => 1]];
        yield 'branch of a group ended by an accept, repeated zero times' => ['pattern' => '/(?<=(?:abcd(*ACCEPT)efgh){0}x)/', 'expected' => ['10.33' => 4, '10.34' => 1]];
        yield 'condition repeated zero times' => ['pattern' => '/(?<=(?(?=a)bcd|efg){0}x)/', 'expected' => ['10.33' => 3, '10.35' => 1]];
        yield 'group called from two lookbehinds' => ['pattern' => '/(abcde)(?<=(?1){0}x)(?<=(?1){0}y)/', 'expected' => ['10.32' => 5, '10.34' => 1]];
        // A lookbehind valid only as its length wraps past 2^31, which it
        // does before 10.34: the group of 65535 is the longest branch.
        // From 10.34 it is too long, and prints none.
        yield 'lookbehind whose length wraps around' => ['pattern' => '/(a{65535})(b{2048})(?<=\\1{65535}\\2{64})/', 'expected' => ['10.32' => 65535, '10.33' => 65535, '10.34' => 0, '10.49' => 0]];
        yield 'met outside any lookbehind and through a call' => ['pattern' => '/(?<=(?1))((?<=ab)c)/', 'expected' => ['10.32' => 2, '10.35' => 2, '10.49' => 2]];
        // A lookbehind met twice is measured once, and those met after it
        // are measured too.
        yield 'met twice, then in a lookahead after them' => ['pattern' => '/(?<=(?1))(?<=x(?=(?<=abcdef)))((?<=ab)c)/', 'expected' => ['10.32' => 2, '10.33' => 2, '10.34' => 6, '10.35' => 6, '10.49' => 6]];
        // Up to 10.34 the first item of a DEFINE group in a lookbehind is
        // skipped and the rest measured: without u, the first byte of a
        // character of several bytes.
        yield 'DEFINE group opened by a two-byte character' => ['pattern' => '/(?<=(?(DEFINE)éab)c)/', 'expected' => ['10.32' => 4, '10.33' => 4, '10.34' => 4, '10.35' => 1, '10.49' => 1]];
        yield 'DEFINE group opened by a three-byte character' => ['pattern' => '/(?<=(?(DEFINE)€ab)c)/', 'expected' => ['10.32' => 5, '10.34' => 5, '10.35' => 1, '10.49' => 1]];
        yield 'DEFINE group opened by a counted two-byte character' => ['pattern' => '/(?<=(?(DEFINE)é{2}a.)c)/', 'expected' => ['10.32' => 5, '10.33' => 5, '10.34' => 5, '10.35' => 1, '10.49' => 1]];
        yield 'DEFINE group opened by a counted three-byte character' => ['pattern' => '/(?<=(?(DEFINE)€{2}ab.)c)/', 'expected' => ['10.32' => 7, '10.34' => 7, '10.35' => 1, '10.49' => 1]];
        // A lookbehind of no bound is refused, and none is printed.
        yield 'lookbehind of no bound' => ['pattern' => '/(?<=a+)b/', 'expected' => ['10.32' => 0, '10.34' => 0, '10.49' => 0]];
    }

    #[Test]
    #[DataProvider('provideBackslashC')]
    public function test_uses_backslash_c_is_true_for_the_one_code_unit_escape_only(string $pattern, bool $expected): void
    {
        $this->assertSame($expected, $this->info($pattern)->usesBackslashC);
    }

    /**
     * pcre2test "Contains \C".
     *
     * @return iterable<string, array{pattern: string, expected: bool}>
     */
    public static function provideBackslashC(): iterable
    {
        yield 'none' => ['pattern' => '/abc/', 'expected' => false];
        yield 'in a sequence' => ['pattern' => '/a\Cb/', 'expected' => true];
        yield 'in a lookbehind, without u' => ['pattern' => '/(?<=\C)a/', 'expected' => true];
        // The tree of a pattern validate() refuses: \C in UTF-8 mode.
        yield 'under (*UTF)' => ['pattern' => '/(*UTF)a\Cb/', 'expected' => true];
        yield 'quoted' => ['pattern' => '/\Q\C\E/', 'expected' => false];
        yield 'escaped backslash then C' => ['pattern' => '/a\\\\Cb/', 'expected' => false];
        yield 'in a comment' => ['pattern' => '/a(?#\C)b/', 'expected' => false];
        yield 'in an x-mode comment' => ['pattern' => '/a#\C/x', 'expected' => false];
    }

    #[Test]
    #[DataProvider('provideLimits')]
    public function test_limits_are_the_pattern_requests_last_setting_wins(string $pattern, ?int $match, ?int $depth, ?int $heap): void
    {
        $info = $this->info($pattern);

        $this->assertSame($match, $info->matchLimit, 'match limit');
        $this->assertSame($depth, $info->depthLimit, 'depth limit');
        $this->assertSame($heap, $info->heapLimit, 'heap limit');
    }

    /**
     * pcre2test "Match limit", "Depth limit", "Heap limit".
     *
     * @return iterable<string, array{pattern: string, match: int|null, depth: int|null, heap: int|null}>
     */
    public static function provideLimits(): iterable
    {
        yield 'none' => ['pattern' => '/a/', 'match' => null, 'depth' => null, 'heap' => null];
        yield 'last match limit wins, lower' => ['pattern' => '/(*LIMIT_MATCH=100)(*LIMIT_MATCH=50)a/', 'match' => 50, 'depth' => null, 'heap' => null];
        yield 'last match limit wins, higher' => ['pattern' => '/(*LIMIT_MATCH=50)(*LIMIT_MATCH=100)a/', 'match' => 100, 'depth' => null, 'heap' => null];
        yield 'depth and heap' => ['pattern' => '/(*LIMIT_DEPTH=10)(*LIMIT_HEAP=20)a/', 'match' => null, 'depth' => 10, 'heap' => 20];
        yield 'LIMIT_RECURSION is the depth limit' => ['pattern' => '/(*LIMIT_RECURSION=7)a/', 'match' => null, 'depth' => 7, 'heap' => null];
        yield 'last of the two depth spellings wins' => ['pattern' => '/(*LIMIT_DEPTH=10)(*LIMIT_RECURSION=7)a/', 'match' => null, 'depth' => 7, 'heap' => null];
        yield 'zero is a limit, not none' => ['pattern' => '/(*LIMIT_MATCH=0)a/', 'match' => 0, 'depth' => null, 'heap' => null];
        yield 'last heap limit wins, to zero' => ['pattern' => '/(*LIMIT_HEAP=5)(*LIMIT_HEAP=0)a/', 'match' => null, 'depth' => null, 'heap' => 0];
        yield 'largest value PCRE2 reads' => ['pattern' => '/(*LIMIT_MATCH=4294967289)a/', 'match' => 4294967289, 'depth' => null, 'heap' => null];
    }

    #[Test]
    #[DataProvider('provideNewlines')]
    public function test_newline_is_the_convention_the_pattern_sets(string $pattern, ?string $expected): void
    {
        $newline = $this->info($pattern)->newline;

        if (null === $expected) {
            $this->assertNull($newline);

            return;
        }

        $this->assertInstanceOf(NewlineConvention::class, $newline);
        $this->assertSame($expected, $newline->value);
    }

    /**
     * pcre2test "Forced newline is ...".
     *
     * @return iterable<string, array{pattern: string, expected: string|null}>
     */
    public static function provideNewlines(): iterable
    {
        yield 'not set' => ['pattern' => '/a$/', 'expected' => null];
        yield 'CR' => ['pattern' => '/(*CR)a/', 'expected' => 'CR'];
        yield 'LF, the default, still set' => ['pattern' => '/(*LF)a/', 'expected' => 'LF'];
        yield 'CRLF' => ['pattern' => '/(*CRLF)a$/', 'expected' => 'CRLF'];
        yield 'ANY' => ['pattern' => '/(*ANY)a/', 'expected' => 'ANY'];
        yield 'ANYCRLF' => ['pattern' => '/(*ANYCRLF)a/', 'expected' => 'ANYCRLF'];
        yield 'NUL' => ['pattern' => '/(*NUL)a/', 'expected' => 'NUL'];
        yield 'last setting wins' => ['pattern' => '/(*CR)(*LF)a/', 'expected' => 'LF'];
        yield 'after other start verbs' => ['pattern' => '/(*UTF)(*UCP)(*NO_JIT)(*CRLF)a/', 'expected' => 'CRLF'];
    }

    #[Test]
    #[DataProvider('provideBsrs')]
    public function test_bsr_is_what_the_pattern_makes_r_match(string $pattern, ?string $expected): void
    {
        $bsr = $this->info($pattern)->bsr;

        if (null === $expected) {
            $this->assertNull($bsr);

            return;
        }

        $this->assertInstanceOf(BsrConvention::class, $bsr);
        $this->assertSame($expected, $bsr->value);
    }

    /**
     * pcre2test "\R matches ...".
     *
     * @return iterable<string, array{pattern: string, expected: string|null}>
     */
    public static function provideBsrs(): iterable
    {
        yield 'not set' => ['pattern' => '/\R/', 'expected' => null];
        yield 'ANYCRLF' => ['pattern' => '/(*BSR_ANYCRLF)\R/', 'expected' => 'ANYCRLF'];
        yield 'UNICODE' => ['pattern' => '/(*BSR_UNICODE)\R/', 'expected' => 'UNICODE'];
        yield 'last setting wins' => ['pattern' => '/(*BSR_ANYCRLF)(*BSR_UNICODE)a/', 'expected' => 'UNICODE'];
        yield 'beside a newline setting' => ['pattern' => '/(*CRLF)(*BSR_UNICODE)a$/', 'expected' => 'UNICODE'];
    }

    #[Test]
    public function test_conventions_are_backed_by_pcre2_names(): void
    {
        $newlines = array_map(static fn (NewlineConvention $case): string => $case->value, NewlineConvention::cases());
        $bsrs = array_map(static fn (BsrConvention $case): string => $case->value, BsrConvention::cases());
        sort($newlines);
        sort($bsrs);

        $this->assertSame(['ANY', 'ANYCRLF', 'CR', 'CRLF', 'LF', 'NUL'], $newlines);
        $this->assertSame(['ANYCRLF', 'UNICODE'], $bsrs);
    }

    #[Test]
    #[DataProvider('provideAnchoredStarts')]
    public function test_anchored_start_is_proven_from_each_top_level_alternative(string $pattern, bool $expected): void
    {
        $this->assertSame($expected, $this->info($pattern)->anchoredStart);
    }

    /**
     * pcre2test "anchored" among the options for every true row.
     *
     * @return iterable<string, array{pattern: string, expected: bool}>
     */
    public static function provideAnchoredStarts(): iterable
    {
        yield 'A modifier' => ['pattern' => '/a/A', 'expected' => true];
        yield '\A' => ['pattern' => '/\Aa/', 'expected' => true];
        yield '\G' => ['pattern' => '/\Ga/', 'expected' => true];
        yield 'caret without m' => ['pattern' => '/^a/', 'expected' => true];
        yield 'caret then a min-0 repeat' => ['pattern' => '/^a*/', 'expected' => true];
        yield 'every alternative anchored' => ['pattern' => '/^a|\Ab/', 'expected' => true];
        // Every attempt is tied to the search start; \K only moves where
        // $matches[0] starts.
        yield '\K after \A' => ['pattern' => '/\Aa\Kb/', 'expected' => true];
        yield 'inline option before the caret' => ['pattern' => '/(?i)^a/', 'expected' => true];
        yield 'limit verb before the caret' => ['pattern' => '/(*LIMIT_MATCH=10)^a/', 'expected' => true];
        yield 'x-mode whitespace before the caret' => ['pattern' => '/ ^a/x', 'expected' => true];
        yield 'm cancelled inline' => ['pattern' => '/(?-m)^a/m', 'expected' => true];
        yield 'comment before the anchor' => ['pattern' => '/(?#c)\Aa/', 'expected' => true];
        yield 'DEFINE group before the anchor' => ['pattern' => '/(?(DEFINE)(a))\Ab/', 'expected' => true];
        yield 'empty group after the anchor' => ['pattern' => '/\A(?:)a/', 'expected' => true];
        yield 'empty group after the anchor on an earlier alternative' => ['pattern' => '/(?:\A(?:)|\Ab)c/', 'expected' => true];
        yield 'option setting before the anchor inside a group' => ['pattern' => '/(?:(?i)\Aa)/', 'expected' => true];
        yield 'inside a capturing group' => ['pattern' => '/(\Aa)b/', 'expected' => true];
        yield 'inside an atomic group' => ['pattern' => '/(?>\Aa)b/', 'expected' => true];
        yield 'inside a group repeated at least once' => ['pattern' => '/(?:\Aa)+b/', 'expected' => true];

        yield 'no anchor' => ['pattern' => '/a/', 'expected' => false];
        yield 'empty pattern' => ['pattern' => '//', 'expected' => false];
        yield 'caret under m' => ['pattern' => '/^a/m', 'expected' => false];
        yield 'caret under inline m' => ['pattern' => '/(?m)^a/', 'expected' => false];
        yield 'one alternative unanchored' => ['pattern' => '/^a|b/', 'expected' => false];
        yield 'one alternative a multiline caret' => ['pattern' => '/(?m)^a|\Ab/', 'expected' => false];
        yield 'anchor under a min-0 repeat' => ['pattern' => '/(?:\Aa)?b/', 'expected' => false];
        yield '\G on one alternative only' => ['pattern' => '/\Ga|b/', 'expected' => false];
        // PCRE2 anchors ".*" under "s" itself (it reports "anchored"); not
        // modelled, and false stays sound. Documented.
        yield 'dot-star under s' => ['pattern' => '/.*a/s', 'expected' => false];
        // PCRE2 counts an empty group as an item before the anchor, whatever
        // the group: capturing or not, scoped options, an option setting
        // alone inside it (pcre2test reports none of these "anchored").
        yield 'empty group before the anchor' => ['pattern' => '/(?:)\Aa/', 'expected' => false];
        yield 'empty group before the anchor inside a group' => ['pattern' => '/(?:(?:)\Aa)/', 'expected' => false];
        yield 'group holding an option setting only' => ['pattern' => '/(?:(?i))\Aa/', 'expected' => false];
        yield 'empty capturing group' => ['pattern' => '/()\Aa/', 'expected' => false];
        yield 'group of two empty alternatives' => ['pattern' => '/(?:|)\Aa/', 'expected' => false];
        yield 'empty group with scoped options' => ['pattern' => '/(?i:)\Aa/', 'expected' => false];
        yield 'empty branch-reset group' => ['pattern' => '/(?|)\Aa/', 'expected' => false];
        yield 'empty group before the anchor alone' => ['pattern' => '/(?:)\A/', 'expected' => false];
        yield 'empty group on a later alternative' => ['pattern' => '/\Aa|(?:)\Ab/', 'expected' => false];
        yield 'empty group after a start option' => ['pattern' => '/(*UTF)(?:)\Aa/', 'expected' => false];
        // Under JIT, PHP's default, a (*SKIP) moves the next attempt past an
        // "A" modifier: /aa(*SKIP)b|a/A matches "aaa" at 2 (at no offset with
        // pcre.jit=0). Any (*SKIP), named or not, wherever it stands.
        yield 'A modifier and (*SKIP)' => ['pattern' => '/aa(*SKIP)b|a/A', 'expected' => false];
        yield 'A modifier and (*SKIP:name)' => ['pattern' => '/aa(*MARK:x)(*SKIP:x)b|a/A', 'expected' => false];
        yield 'A modifier and (*SKIP:name) with no such mark' => ['pattern' => '/aa(*SKIP:x)b|a/A', 'expected' => false];
        yield 'A modifier and (*SKIP) in a lookahead' => ['pattern' => '/(?=aa(*SKIP)b)|a/A', 'expected' => false];
        yield 'A modifier and (*SKIP) in an assertion read apart' => ['pattern' => '/(*pla:aa(*SKIP)b)|a/A', 'expected' => false];
        yield 'A modifier, \A on one alternative only, and (*SKIP)' => ['pattern' => '/\Aaa(*SKIP)b|a/A', 'expected' => false];
        // An anchor the next attempt cannot pass stays proven.
        yield 'A modifier and (*PRUNE)' => ['pattern' => '/aa(*PRUNE)b|a/A', 'expected' => true];
        yield 'A modifier and (*COMMIT)' => ['pattern' => '/aa(*COMMIT)b|a/A', 'expected' => true];
        yield 'A modifier and (*THEN)' => ['pattern' => '/aa(*THEN)b|a/A', 'expected' => true];
        yield '\A on every alternative and (*SKIP)' => ['pattern' => '/\Aaa(*SKIP)b|\Aa/', 'expected' => true];
        yield '\A on every alternative, A modifier and (*SKIP)' => ['pattern' => '/\Aaa(*SKIP)b|\Aa/A', 'expected' => true];
        yield 'caret on every alternative, A modifier and (*SKIP)' => ['pattern' => '/^aa(*SKIP)b|^a/A', 'expected' => true];
        yield '\G on every alternative, A modifier and (*SKIP)' => ['pattern' => '/\Gaa(*SKIP)b|\Ga/A', 'expected' => true];
    }

    /**
     * The JIT, PHP's default, starts the next attempt where a (*SKIP) points
     * even under "A"; the interpreter (pcre.jit=0) does not. The verdict
     * follows what a caller may observe: not proven.
     */
    #[Test]
    #[DataProvider('provideSkipPastTheAModifier')]
    public function test_a_skip_lets_a_jit_match_start_past_the_a_modifier(string $pattern, string $subject, int $offset): void
    {
        $this->assertFalse($this->info($pattern)->anchoredStart);

        $jit = ini_set('pcre.jit', '1');

        try {
            $found = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);
        } finally {
            ini_set('pcre.jit', false === $jit ? '1' : $jit);
        }

        if (true === \constant('PCRE_JIT_SUPPORT')) {
            $this->assertSame(1, $found);
            $this->assertSame($offset, $matches[0][1]);
        } else {
            $this->assertSame(0, $found);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, offset: int}>
     */
    public static function provideSkipPastTheAModifier(): iterable
    {
        yield '(*SKIP)' => ['pattern' => '/aa(*SKIP)b|a/A', 'subject' => 'aaa', 'offset' => 2];
        yield '(*SKIP:name)' => ['pattern' => '/aa(*MARK:x)(*SKIP:x)b|a/A', 'subject' => 'aaa', 'offset' => 2];
        yield '(*SKIP) in a lookahead' => ['pattern' => '/(?=aa(*SKIP)b)|a/A', 'subject' => 'aaa', 'offset' => 2];
        yield '\A on one alternative only' => ['pattern' => '/\Aaa(*SKIP)b|a/A', 'subject' => 'aaa', 'offset' => 2];
    }

    /**
     * An anchor on every alternative holds a (*SKIP) back: whatever the
     * offset the search starts at, a match starts there.
     */
    #[Test]
    #[DataProvider('provideSkipHeldByAnAnchor')]
    public function test_a_skip_does_not_move_a_match_past_an_anchor(string $pattern): void
    {
        $this->assertTrue($this->info($pattern)->anchoredStart);

        foreach (['aaa', 'xaaa', 'aab', 'xaab', 'xa'] as $subject) {
            for ($start = 0; $start <= \strlen($subject); $start++) {
                if (1 === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE, $start)) {
                    $this->assertSame($start, $matches[0][1], \sprintf('%s on "%s" from %d', $pattern, $subject, $start));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSkipHeldByAnAnchor(): iterable
    {
        yield '\A' => ['pattern' => '/\Aaa(*SKIP)b|\Aa/A'];
        yield 'caret' => ['pattern' => '/^aa(*SKIP)b|^a/A'];
        yield '\G' => ['pattern' => '/\Gaa(*SKIP)b|\Ga/A'];
        yield '\G without A' => ['pattern' => '/\Gaa(*SKIP)b|\Ga/'];
        yield 'A and (*PRUNE)' => ['pattern' => '/aa(*PRUNE)b|a/A'];
        yield 'A and (*COMMIT)' => ['pattern' => '/aa(*COMMIT)b|a/A'];
    }

    #[Test]
    #[DataProvider('provideUnanchoredStartWitnesses')]
    public function test_anchored_start_false_rows_match_past_the_search_start(string $pattern, string $subject): void
    {
        $this->assertFalse($this->info($pattern)->anchoredStart);
        $this->assertSame(1, preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertGreaterThan(0, $matches[0][1], 'The match starts at the search start: the row proves nothing.');
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideUnanchoredStartWitnesses(): iterable
    {
        yield 'no anchor' => ['pattern' => '/a/', 'subject' => 'xa'];
        yield 'caret under m' => ['pattern' => '/^a/m', 'subject' => "x\na"];
        yield 'caret under inline m' => ['pattern' => '/(?m)^a/', 'subject' => "x\na"];
        yield 'one alternative unanchored' => ['pattern' => '/^a|b/', 'subject' => 'xb'];
        yield 'anchor under a min-0 repeat' => ['pattern' => '/(?:\Aa)?b/', 'subject' => 'xb'];
        yield '\G on one alternative only' => ['pattern' => '/\Ga|b/', 'subject' => 'xb'];
    }

    #[Test]
    #[DataProvider('provideAnchoredEnds')]
    public function test_anchored_end_is_proven_from_the_last_item_of_each_alternative(string $pattern, bool $expected): void
    {
        $this->assertSame($expected, $this->info($pattern)->anchoredEnd);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: bool}>
     */
    public static function provideAnchoredEnds(): iterable
    {
        yield '\z' => ['pattern' => '/a\z/', 'expected' => true];
        yield 'dollar under D' => ['pattern' => '/a$/D', 'expected' => true];
        yield 'every alternative anchored' => ['pattern' => '/a\z|b\z/', 'expected' => true];
        yield 'one alternative ending in a group' => ['pattern' => '/(?:a|b)\z/', 'expected' => true];
        yield 'm cancelled inline' => ['pattern' => '/(?-m)a$/Dm', 'expected' => true];
        yield 'x-mode whitespace after \z' => ['pattern' => '/a\z /x', 'expected' => true];
        yield 'inside a capturing group' => ['pattern' => '/a(b\z)/', 'expected' => true];
        yield 'inside an atomic group' => ['pattern' => '/a(?>b\z)/', 'expected' => true];
        yield 'inside a group repeated at least once' => ['pattern' => '/a(?:b\z)+/', 'expected' => true];

        yield 'no anchor' => ['pattern' => '/a/', 'expected' => false];
        yield 'empty pattern' => ['pattern' => '//', 'expected' => false];
        yield 'dollar without D' => ['pattern' => '/a$/', 'expected' => false];
        yield 'dollar under D and m' => ['pattern' => '/a$/Dm', 'expected' => false];
        yield 'dollar under D and inline m' => ['pattern' => '/a(?m)$/D', 'expected' => false];
        yield '\Z' => ['pattern' => '/a\Z/', 'expected' => false];
        yield 'under a min-0 repeat' => ['pattern' => '/a(?:\z)?/', 'expected' => false];
        yield 'inside an assertion' => ['pattern' => '/a(?=b\z)/', 'expected' => false];
        yield 'reachable ACCEPT' => ['pattern' => '/a(*ACCEPT)b\z/', 'expected' => false];
        yield 'one alternative unanchored' => ['pattern' => '/a\z|b/', 'expected' => false];
        yield 'a repeat without the anchor' => ['pattern' => '/ab+/', 'expected' => false];
    }

    #[Test]
    #[DataProvider('provideUnanchoredEndWitnesses')]
    public function test_anchored_end_false_rows_end_before_the_subject_end(string $pattern, string $subject): void
    {
        $this->assertFalse($this->info($pattern)->anchoredEnd);
        $this->assertSame(1, preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertLessThan(\strlen($subject), $matches[0][1] + \strlen($matches[0][0]), 'The match ends at the subject end: the row proves nothing.');
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideUnanchoredEndWitnesses(): iterable
    {
        yield 'dollar without D' => ['pattern' => '/a$/', 'subject' => "a\n"];
        yield 'dollar under D and m' => ['pattern' => '/a$/Dm', 'subject' => "a\nb"];
        yield 'dollar under D and inline m' => ['pattern' => '/a(?m)$/D', 'subject' => "a\nb"];
        yield '\Z' => ['pattern' => '/a\Z/', 'subject' => "a\n"];
        yield 'under a min-0 repeat' => ['pattern' => '/a(?:\z)?/', 'subject' => 'ab'];
        yield 'inside an assertion' => ['pattern' => '/a(?=b\z)/', 'subject' => 'ab'];
        yield 'reachable ACCEPT' => ['pattern' => '/a(*ACCEPT)b\z/', 'subject' => 'ac'];
        yield 'one alternative unanchored' => ['pattern' => '/a\z|b/', 'subject' => 'bc'];
    }

    #[Test]
    #[DataProvider('provideAnchoredEndSubjects')]
    public function test_anchored_end_true_rows_end_at_the_subject_end(string $pattern, string $subject): void
    {
        $this->assertTrue($this->info($pattern)->anchoredEnd);
        $this->assertSame(1, preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(\strlen($subject), $matches[0][1] + \strlen($matches[0][0]));
    }

    /**
     * Each subject would let an unanchored version of the row end earlier.
     *
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideAnchoredEndSubjects(): iterable
    {
        yield '\z' => ['pattern' => '/a\z/', 'subject' => 'aa'];
        yield 'dollar under D, no match before the final newline' => ['pattern' => '/a$/D', 'subject' => "a\na"];
        yield 'm cancelled inline' => ['pattern' => '/(?-m)a$/Dm', 'subject' => "a\na"];
        yield 'every alternative anchored' => ['pattern' => '/a\z|b\z/', 'subject' => 'abb'];
    }

    #[Test]
    public function test_analyzer_reads_a_tree_it_did_not_parse_itself(): void
    {
        // One analyzer, two trees: no fact from the first leaks into the second.
        $analyzer = new PatternInfoAnalyzer();
        $parser = RegexParser::create(self::TARGET);

        $first = $analyzer->analyze($parser->parse('/(*LIMIT_MATCH=5)(*CR)(a)\1\C/A'));
        $second = $analyzer->analyze($parser->parse('/b/'));

        $this->assertSame(5, $first->matchLimit);
        $this->assertSame(0, $second->captureCount);
        $this->assertSame(0, $second->maxBackreference);
        $this->assertNull($second->matchLimit);
        $this->assertNull($second->newline);
        $this->assertFalse($second->usesBackslashC);
        $this->assertFalse($second->anchoredStart);
    }

    #[Test]
    #[DataProvider('provideAcceptedPatterns')]
    public function test_analyze_pattern_is_the_analyzer_answer_at_the_parsers_target(string $pattern): void
    {
        $parser = RegexParser::create(self::TARGET);

        $this->assertEquals(
            (new PatternInfoAnalyzer($parser->target()))->analyze($parser->parse($pattern)),
            PatternInfoAnalyzer::analyzePattern($parser, $pattern),
        );
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideAcceptedPatterns(): iterable
    {
        yield 'plain' => ['pattern' => '/abc/'];
        yield 'every fact set' => ['pattern' => '/(*LIMIT_MATCH=5)(*LIMIT_DEPTH=6)(*LIMIT_HEAP=7)(*CRLF)(*BSR_ANYCRLF)\A(?<n>a)\1\Cb\z/'];
        yield 'unicode' => ['pattern' => '/(?<=é)\X+/u'];
        // preg_match() on PHP 8.4.26 compiles it and returns 1 on "abc".
        yield '\K in a lookbehind up to PHP 8.4' => ['pattern' => '/(?<=a\Kb)c/'];
    }

    /**
     * The longest lookbehind is the one PCRE2 measures at the parser's own
     * target: pcre2test 10.33 prints no "Max lookbehind" for it, 10.34
     * prints 4.
     */
    #[Test]
    public function test_analyze_pattern_reads_the_longest_lookbehind_at_the_parsers_target(): void
    {
        $older = RegexParser::create(['php_version' => '8.0', 'pcre_version' => '10.33']);
        $newer = RegexParser::create(['php_version' => '8.0', 'pcre_version' => '10.34']);

        $this->assertSame(0, PatternInfoAnalyzer::analyzePattern($older, '/(?<=(?=(?<=abcd)))/')->maxLookbehind);
        $this->assertSame(4, PatternInfoAnalyzer::analyzePattern($newer, '/(?<=(?=(?<=abcd)))/')->maxLookbehind);
    }

    #[Test]
    #[DataProvider('provideUnparsablePatterns')]
    public function test_analyze_pattern_throws_what_parse_throws(string $pattern): void
    {
        $parser = RegexParser::create(self::TARGET);

        try {
            $parser->parse($pattern);
            self::fail('The row must be a pattern parse() refuses.');
        } catch (ExceptionInterface $expected) {
        }

        try {
            PatternInfoAnalyzer::analyzePattern($parser, $pattern);
            self::fail('Expected analyzePattern() to throw.');
        } catch (ExceptionInterface $thrown) {
            $this->assertSame($expected::class, $thrown::class);
            $this->assertSame($expected->getMessage(), $thrown->getMessage());
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideUnparsablePatterns(): iterable
    {
        yield 'unclosed group' => ['pattern' => '/(a/'];
        yield 'no closing delimiter' => ['pattern' => '/abc'];
        yield 'alphanumeric delimiter' => ['pattern' => 'abc'];
    }

    /**
     * A pattern that parses can still be one PCRE refuses at the target:
     * PHP 8.5 compiles without PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK (pcre2test
     * 10.49 without that option: error 199), so its facts would describe
     * nothing the engine runs.
     */
    #[Test]
    public function test_analyze_pattern_throws_the_validation_error_for_a_pattern_the_target_refuses(): void
    {
        $parser = RegexParser::create(['php_version' => '8.5', 'pcre_version' => '10.44']);
        $validation = $parser->validate('/(?<=a\Kb)c/');
        $this->assertFalse($validation->isValid, 'The row must be a pattern the target refuses.');

        try {
            PatternInfoAnalyzer::analyzePattern($parser, '/(?<=a\Kb)c/');
            self::fail('Expected analyzePattern() to throw.');
        } catch (SemanticErrorException $refusal) {
            $this->assertSame($validation->error, $refusal->getMessage());
            $this->assertSame(ErrorCode::KeepInLookaround, $refusal->errorCode);
            $this->assertSame($validation->offset, $refusal->offset);
            $this->assertSame($validation->hint, $refusal->hint);
            $this->assertStringStartsWith('Line 1: (?<=a\Kb)c', (string) $refusal->caretSnippet);
        }
    }

    /**
     * @param array{string, int}|null $offsetWitness a subject and an offset within it the engine returns 0 at
     */
    #[Test]
    #[DataProvider('provideAlwaysMatchingPatterns')]
    public function test_always_matches_is_proven_from_a_path_that_consumes_nothing(string $pattern, bool $fromAnyOffset, ?array $offsetWitness = null): void
    {
        $info = $this->info($pattern);

        $this->assertTrue($info->alwaysMatches);
        $this->assertSame($fromAnyOffset, $info->alwaysMatchesFromAnyOffset);
        $this->assertFalse($fromAnyOffset && null !== $offsetWitness, 'A row proven from any offset names no offset witness.');
    }

    /**
     * The engine never returns 0 for a proven row: at offset 0 on every
     * subject, and at every offset within the subject when the fact says
     * so. A row proven at offset 0 only names an offset the engine returns
     * 0 at, or says the fact is withheld where the engine would allow it.
     *
     * @param array{string, int}|null $offsetWitness a subject and an offset within it the engine returns 0 at
     */
    #[Test]
    #[DataProvider('provideAlwaysMatchingPatterns')]
    public function test_a_proven_row_never_returns_0_on_the_engine(string $pattern, bool $fromAnyOffset, ?array $offsetWitness = null): void
    {
        foreach (self::SUBJECTS as $subject) {
            $this->assertNotSame(0, preg_match($pattern, $subject), \sprintf('%s returns 0 on %s.', $pattern, json_encode($subject)));
        }

        if (null !== $offsetWitness) {
            $this->assertFalse($fromAnyOffset, 'The row names an offset the engine returns 0 at: it cannot be proven from any offset.');
            [$subject, $offset] = $offsetWitness;
            $this->assertSame(0, preg_match($pattern, $subject, $matches, 0, $offset), 'The offset witness is not one: the engine matches there.');

            return;
        }

        foreach (self::SUBJECTS as $subject) {
            for ($offset = 0; $offset <= \strlen($subject); $offset++) {
                $this->assertNotSame(0, preg_match($pattern, $subject, $matches, 0, $offset), \sprintf('%s returns 0 on %s at offset %d.', $pattern, json_encode($subject), $offset));
            }
        }
    }

    /**
     * Each proven row was replayed on PHP 8.4.27 / PCRE2 10.49; the test
     * above replays it on the running engine.
     *
     * @return iterable<string, array{pattern: string, fromAnyOffset: bool, offsetWitness?: array{string, int}}>
     */
    public static function provideAlwaysMatchingPatterns(): iterable
    {
        // The issue's own reductions.
        yield 'any text, captured' => ['pattern' => '/(.*)/', 'fromAnyOffset' => true];
        yield 'any text from the start' => ['pattern' => '/^(.*)/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'any text to the end' => ['pattern' => '/(.*)$/', 'fromAnyOffset' => true];

        // Boundaries: a path that consumes nothing.
        yield 'empty pattern' => ['pattern' => '//', 'fromAnyOffset' => true];
        yield 'empty group' => ['pattern' => '/(?:)/', 'fromAnyOffset' => true];
        yield 'empty capture' => ['pattern' => '/()/', 'fromAnyOffset' => true];
        yield 'repeated zero times' => ['pattern' => '/a{0}/', 'fromAnyOffset' => true];
        yield 'repeated zero or more times' => ['pattern' => '/a{0,}/', 'fromAnyOffset' => true];
        yield 'a free repeat under a required one' => ['pattern' => '/(a*)+/', 'fromAnyOffset' => true];
        yield 'atomic group' => ['pattern' => '/(?>a*)/', 'fromAnyOffset' => true];
        yield 'branch reset with an empty alternative' => ['pattern' => '/(?|a|)/', 'fromAnyOffset' => true];
        yield 'one empty alternative is enough' => ['pattern' => '/^$|a*/', 'fromAnyOffset' => true];
        yield 'the end-only branch of a start-or-end alternation' => ['pattern' => '/(?:^|$)$/', 'fromAnyOffset' => true];
        yield 'the start-only branch of a start-or-end alternation' => ['pattern' => '/(?:^|$)^/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];

        // Unicode.
        yield 'graphemes' => ['pattern' => '/\X*/u', 'fromAnyOffset' => true];
        yield 'letters' => ['pattern' => '/\p{L}*/u', 'fromAnyOffset' => true];
        yield 'everything, in UTF mode' => ['pattern' => '/[\s\S]*/u', 'fromAnyOffset' => true];
        yield 'graphemes, bytes' => ['pattern' => '/\X*/', 'fromAnyOffset' => true];
        yield 'letters, bytes' => ['pattern' => '/\p{L}*/', 'fromAnyOffset' => true];
        yield 'everything, bytes' => ['pattern' => '/[\s\S]*/', 'fromAnyOffset' => true];

        // Groups.
        yield 'optional named group' => ['pattern' => '/(?<n>a)?/', 'fromAnyOffset' => true];
        yield 'optional branch reset' => ['pattern' => '/(?|(a)|(b))?/', 'fromAnyOffset' => true];
        yield 'DEFINE alone' => ['pattern' => '/(?(DEFINE)(a))/', 'fromAnyOffset' => true];

        // Escapes and classes under a free repeat.
        yield 'digits' => ['pattern' => '/\d*/', 'fromAnyOffset' => true];
        yield 'a negated class, not universal, under a free repeat' => ['pattern' => '/[^a]*/', 'fromAnyOffset' => true];
        yield 'newlines' => ['pattern' => '/\R*/', 'fromAnyOffset' => true];
        yield 'horizontal spaces' => ['pattern' => '/\h*/', 'fromAnyOffset' => true];

        // Flags: the full class between the anchors.
        yield 'dot-all between the anchors' => ['pattern' => '/^(.*)$/s', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all between the anchors, UTF mode' => ['pattern' => '/^(.*)$/su', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'everything between the anchors' => ['pattern' => '/^[\s\S]*$/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'everything between the anchors, UTF mode' => ['pattern' => '/^[\s\S]*$/u', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'everything between the line anchors' => ['pattern' => '/^[\s\S]*$/m', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'everything between \A and \z' => ['pattern' => '/\A(?s:.*)\z/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'everything between \A and \Z' => ['pattern' => '/\A[\s\S]*\Z/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all set inline before the anchor' => ['pattern' => '/(?s)^.*$/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all set inline after the anchor' => ['pattern' => '/^(?s).*$/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all, lazy' => ['pattern' => '/^.*?$/s', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all, possessive' => ['pattern' => '/^.*+$/s', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all, atomic' => ['pattern' => '/^(?>.*)$/s', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all with a comment' => ['pattern' => "/^.* # all of it\n\$/sx", 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all under D' => ['pattern' => '/^.*$/sD', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'dot-all under A' => ['pattern' => '/^.*$/sA', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'one code unit, bytes' => ['pattern' => '/^\C*$/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'the full class in a capture' => ['pattern' => '/(^.*$)/s', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield 'the full class repeated at least once' => ['pattern' => '/(?:^.*$)+/s', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];

        // Anchors.
        yield 'caret then a free repeat' => ['pattern' => '/^a*/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield '\A then a free repeat' => ['pattern' => '/\Aa*/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield '\G then a free repeat' => ['pattern' => '/\Ga*/', 'fromAnyOffset' => false];
        yield 'a free repeat then dollar' => ['pattern' => '/a*$/', 'fromAnyOffset' => true];
        yield 'a free repeat then \z' => ['pattern' => '/a*\z/', 'fromAnyOffset' => true];
        yield 'a free repeat then \Z' => ['pattern' => '/a*\Z/', 'fromAnyOffset' => true];
        yield 'a free repeat then dollar under m' => ['pattern' => '/a*$/m', 'fromAnyOffset' => true];
        yield 'caret on one alternative' => ['pattern' => '/^|a/', 'fromAnyOffset' => false, 'offsetWitness' => ['bb', 1]];
        yield 'dollar on one alternative' => ['pattern' => '/a|$/', 'fromAnyOffset' => true];
        yield 'caret repeated at least once' => ['pattern' => '/(^)+/', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];
        yield '\K after a free repeat' => ['pattern' => '/a*\K/', 'fromAnyOffset' => true];
        yield '\K before a free repeat' => ['pattern' => '/\Ka*/', 'fromAnyOffset' => true];

        // The A modifier: the attempt is tied to the offset.
        yield 'a free repeat under A' => ['pattern' => '/a*/A', 'fromAnyOffset' => true];
        yield 'caret then a free repeat under A' => ['pattern' => '/^a*/A', 'fromAnyOffset' => false, 'offsetWitness' => ['ab', 1]];

        // Verbs the engine reads as options of the pattern.
        yield 'a match limit' => ['pattern' => '/(*LIMIT_MATCH=1000)a*/', 'fromAnyOffset' => true];
        yield 'a newline convention' => ['pattern' => '/(*CRLF)a*$/', 'fromAnyOffset' => true];
    }

    #[Test]
    #[DataProvider('provideWithheldWitnesses')]
    public function test_a_withheld_row_has_a_subject_the_engine_returns_0_on(string $pattern, string $subject, bool $jit = true): void
    {
        $info = $this->info($pattern);
        $this->assertFalse($info->alwaysMatches);
        $this->assertFalse($info->alwaysMatchesFromAnyOffset);

        $before = ini_get('pcre.jit');

        try {
            ini_set('pcre.jit', $jit ? '1' : '0');
            $this->assertSame(0, preg_match($pattern, $subject), 'The witness is not one: the engine matches.');
        } finally {
            ini_set('pcre.jit', (string) $before);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, jit?: bool}>
     */
    public static function provideWithheldWitnesses(): iterable
    {
        // The issue's own reduction, and the pattern it came from: "." does
        // not read the newline without "s".
        yield 'any text between the anchors' => ['pattern' => '/^(.*)$/', 'subject' => "a\nb"];
        yield 'the pattern of phpstan/phpstan#14490' => ['pattern' => '/^(.*)(\s+(DESC|ASC|))*$/Ui', 'subject' => "a\nb"];
        yield 'any text between the anchors under D' => ['pattern' => '/^(.*)$/D', 'subject' => "a\nb"];
        yield 'dot-all cancelled inline' => ['pattern' => '/(?-s)^.*$/s', 'subject' => "a\nb"];
        yield 'both anchors around nothing' => ['pattern' => '/^$/', 'subject' => 'a'];
        yield 'both anchors around a free repeat' => ['pattern' => '/^a*$/', 'subject' => 'ab'];
        yield 'a word boundary' => ['pattern' => '/x?\b/', 'subject' => ''];
        yield 'a full class from the start to a word boundary' => ['pattern' => '/^.*\b/s', 'subject' => ''];
        yield 'a full class from a word boundary to the end' => ['pattern' => '/\b.*$/s', 'subject' => ''];
        yield 'one character between the anchors' => ['pattern' => '/^a$/', 'subject' => ''];
        yield 'a full class at least once between the anchors' => ['pattern' => '/^.+$/s', 'subject' => ''];
        yield 'a full class at most three times between the anchors' => ['pattern' => '/^.{0,3}$/s', 'subject' => 'abcd'];
        yield 'a word boundary before a free repeat' => ['pattern' => '/\ba*/', 'subject' => ''];
        yield 'a non-boundary before a free repeat' => ['pattern' => '/\Ba*/', 'subject' => 'a'];

        // Failure paths.
        yield 'lookahead' => ['pattern' => '/(?=a)/', 'subject' => ''];
        yield 'lookbehind' => ['pattern' => '/(?<=a)/', 'subject' => ''];
        yield 'a reference to an unset group' => ['pattern' => '/(a)?\1/', 'subject' => ''];
        yield 'a call to a group needing a character' => ['pattern' => '/(a)?(?1)/', 'subject' => ''];
        yield 'FAIL' => ['pattern' => '/(*FAIL)/', 'subject' => ''];

        // What may consume before a start anchor: an atomic group or a
        // possessive repeat does not give the text back for the anchor to
        // hold, and the idiom of a full class between the anchors eats the
        // subject before a second start anchor.
        yield 'an atomic group before a caret' => ['pattern' => '/(?>a|)^/', 'subject' => 'a'];
        yield 'a possessive repeat before a caret' => ['pattern' => '/a?+^/', 'subject' => 'a'];
        yield 'a possessive repeat before \\G' => ['pattern' => '/a?+\G/', 'subject' => 'a'];
        yield 'an atomic group in a group before a caret' => ['pattern' => '/(?:(?>a|)b?)^/', 'subject' => 'a'];
        yield 'the full class between the anchors, twice' => ['pattern' => '/(^.*$){2}/s', 'subject' => 'a'];
        yield 'the full class between the anchors, then a caret' => ['pattern' => '/(^.*$)^/s', 'subject' => 'a'];
        yield 'the full class between the anchors, repeated at least once, then a caret' => ['pattern' => '/(?:^.*$)+^/s', 'subject' => 'a'];

        // A backtracking verb, wherever it stands: the empty path next to
        // it, under a repeat or in another alternative, is never tried.
        yield 'COMMIT under an optional group' => ['pattern' => '/(?:a(*COMMIT)b)?/', 'subject' => 'a'];
        yield 'COMMIT under a free repeat' => ['pattern' => '/(?:(*COMMIT)a)*/', 'subject' => ''];
        yield 'COMMIT beside an empty alternative' => ['pattern' => '/(*COMMIT)a|/', 'subject' => ''];
        yield 'COMMIT beside a dollar alternative' => ['pattern' => '/(*COMMIT)a|$/', 'subject' => ''];
        yield 'PRUNE under an optional group under A' => ['pattern' => '/(?:(*PRUNE)a)?/A', 'subject' => 'b'];
        yield 'THEN under an optional group under A' => ['pattern' => '/(?:(*THEN)a)?/A', 'subject' => 'b'];
        yield 'PRUNE under an optional group after a caret' => ['pattern' => '/^(?:a(*PRUNE)b)?/', 'subject' => 'a'];
        // The JIT, PHP's default, returns 1 here; the interpreter 0.
        yield 'SKIP under an optional group under A' => ['pattern' => '/(?:a(*SKIP)b)?/A', 'subject' => 'a', 'jit' => false];

        // A free repeat then an end anchor under A: the attempt is tied to
        // the offset, and the anchor is not reached from there.
        yield 'a free repeat then dollar under A' => ['pattern' => '/a*$/A', 'subject' => 'ab'];

        // The pattern forbids the empty match. The JIT, PHP's default, does
        // not honour either option (preg_match() returns 1 on "" under
        // pcre.jit=1); the interpreter and pcre2test return 0.
        yield 'NOTEMPTY' => ['pattern' => '/(*NOTEMPTY)a*/', 'subject' => '', 'jit' => false];
        yield 'NOTEMPTY_ATSTART' => ['pattern' => '/(*NOTEMPTY_ATSTART)a*/', 'subject' => '', 'jit' => false];

        // A quantifier after "[[:<:]]" or "[[:>:]]" repeats the lookaround
        // PCRE2 reads there, and the "\b" before it stays: nothing is a word
        // boundary in a subject that holds no word character.
        yield 'a start of a word any number of times' => ['pattern' => '/[[:<:]]*/', 'subject' => ''];
        yield 'an optional end of a word' => ['pattern' => '/[[:>:]]?/', 'subject' => ' '];
        yield 'a start of a word any number of times in an alternative' => ['pattern' => '/x|[[:<:]]*/', 'subject' => ''];
    }

    /**
     * The fact is withheld though the engine never returns 0: sound, not
     * exact. Each row says what stops the proof.
     */
    #[Test]
    #[DataProvider('provideWithheldWithoutWitness')]
    public function test_a_withheld_row_without_a_witness_is_sound_not_exact(string $pattern): void
    {
        $info = $this->info($pattern);
        $this->assertFalse($info->alwaysMatches);
        $this->assertFalse($info->alwaysMatchesFromAnyOffset);

        foreach (self::SUBJECTS as $subject) {
            $this->assertNotSame(0, preg_match($pattern, $subject), 'The engine returns 0: the row belongs with the witnesses.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideWithheldWithoutWitness(): iterable
    {
        yield 'a line anchor around a dot that is not a full class' => ['pattern' => '/^.*$/m'];
        yield 'graphemes between the anchors are not a class' => ['pattern' => '/^\X*$/u'];
        yield 'a negative lookahead' => ['pattern' => '/(?!a)/'];
        yield 'a negative lookbehind' => ['pattern' => '/(?<!a)/'];
        yield 'a conditional' => ['pattern' => '/(a)?(?(1)b)/'];
        yield 'COMMIT before a free repeat' => ['pattern' => '/(*COMMIT)a*/'];
        yield 'ACCEPT' => ['pattern' => '/(*ACCEPT)/'];
        yield 'a callout' => ['pattern' => '/(?C)a*/'];
        yield 'THEN beside an empty alternative: the verb jumps to it, the fact does not read verbs' => ['pattern' => '/(*THEN)a|/'];
        yield 'a free repeat before a caret: the engine gives the text back, the fact does not read greed' => ['pattern' => '/a*^/'];
        yield 'an empty alternative before a caret' => ['pattern' => '/(?:a|)^/'];
    }

    #[Test]
    public function test_the_facts_speak_of_0_only_false_stays_with_the_caller(): void
    {
        $this->assertTrue($this->info('/(.*)/u')->alwaysMatchesFromAnyOffset);

        $this->assertFalse(preg_match('/(.*)/u', "\xff"));
        $this->assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());

        $this->assertFalse(preg_match('/(.*)/', 'ab', $matches, 0, 5));
        $this->assertSame(\PREG_INTERNAL_ERROR, preg_last_error());
    }

    #[Test]
    public function test_a_pattern_info_built_without_the_sure_match_facts_withholds_them(): void
    {
        // The two trailing parameters default: a value built by hand before
        // they existed keeps compiling, and claims nothing.
        $info = new PatternInfo(0, [], 0, 0, null, 0, false, null, null, null, null, null, false, false);

        $this->assertFalse($info->alwaysMatches);
        $this->assertFalse($info->alwaysMatchesFromAnyOffset);
    }

    #[Test]
    public function test_a_nesting_of_anchored_sequences_is_read_in_one_walk(): void
    {
        // Each level a sequence of three parts whose first part is the level
        // below: a second reading of the parts at every level doubles the
        // cost per level.
        $depth = 24;
        $pattern = '/'.str_repeat('(', $depth).'^'.str_repeat('a$)', $depth).'/';

        $started = hrtime(true);
        $info = $this->info($pattern);
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;

        $this->assertFalse($info->alwaysMatches);
        $this->assertLessThan(1.0, $elapsed, \sprintf('%d levels read in %.1f s: the parts are walked more than once per level.', $depth, $elapsed));
    }

    #[Test]
    public function test_a_nesting_at_the_recursion_depth_limit_still_answers(): void
    {
        $depth = ParserOptions::DEFAULT_MAX_NESTING_DEPTH - 1;
        $info = $this->info('/'.str_repeat('(?:', $depth).'a*'.str_repeat(')', $depth).'/');

        $this->assertTrue($info->alwaysMatches);
        $this->assertTrue($info->alwaysMatchesFromAnyOffset);
    }

    /**
     * A thousand lookbehinds calling a group of fifty branches, all three
     * letters long as PCRE2 before 10.43 wants them: PCRE compiles it, and
     * every lookbehind counts, the last one included.
     */
    #[Test]
    public function test_max_lookbehind_counts_every_lookbehind_of_a_pattern_pcre_compiles(): void
    {
        $regex = '/('.implode('|', array_map(static fn (int $index): string => 'a'.\chr(97 + intdiv($index, 26)).\chr(97 + $index % 26), range(0, 49))).')'.str_repeat('(?<=(?1))', 1000).'(?<='.str_repeat('b', 61).')/';
        $this->assertSame(0, preg_match($regex, ''));

        $this->assertSame(61, PatternInfoAnalyzer::analyzePattern(RegexParser::create(['cache' => null]), $regex)->maxLookbehind);
    }

    /**
     * Past 2,001 branches measured PCRE gives up on the lookbehinds, and so
     * does the library: such a pattern has no facts.
     */
    #[Test]
    public function test_a_pattern_whose_lookbehinds_pcre_gives_up_on_has_no_facts(): void
    {
        $regex = '/'.str_repeat('(?<=a)', 10_000).'(?<=ab)/';
        $this->assertStringContainsString('lookbehind is too complicated', (string) EngineProbe::warning($regex));

        try {
            PatternInfoAnalyzer::analyzePattern(RegexParser::create(['cache' => null]), $regex);
            $this->fail('The pattern is refused.');
        } catch (SemanticErrorException $exception) {
            $this->assertSame(ErrorCode::LookbehindTooComplex, $exception->errorCode);
        }
    }

    private function info(string $pattern): PatternInfo
    {
        return (new PatternInfoAnalyzer())->analyze(RegexParser::create(self::TARGET)->parse($pattern));
    }

    /**
     * @param class-string $class
     */
    private static function everyPropertyIsReadonly(string $class): bool
    {
        foreach ((new \ReflectionClass($class))->getProperties() as $property) {
            if (!$property->isReadOnly()) {
                return false;
            }
        }

        return true;
    }
}
