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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\MissedStart;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where a pattern sets no first character of its own, PCRE2 starts a match
 * at the one a lookahead opening it asserts, and looks for the character
 * the pattern requires past that one: "/(?=a)b?A/i" finds nothing in "a",
 * whose one letter is both. JavaScript and Python start a match anywhere
 * and find it: the pattern is written, with a warning that names the
 * lookahead. The same warning says where PCRE2 reads the wrong character
 * in the lookahead, as in "/(?=(?:x|y){0})a?/", which matches from a "y"
 * alone.
 *
 * "(*NO_START_OPT)" has PCRE2 start a match anywhere, as the targets do.
 * The rows were measured on PCRE2 10.35, 10.39, 10.40, 10.42, 10.44 and
 * 10.50, with the JIT and without.
 */
final class LookaheadStartWarningTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    #[Test]
    #[DataProvider('provideMatchesEveryReleaseMisses')]
    public function test_a_match_every_release_misses_is_warned_of(string $pattern, string $subject, string $lookahead, int $at, ?string $required): void
    {
        $this->assertSame([0, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject));

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            foreach (['javascript', 'python'] as $dialect) {
                $this->assertSame([self::warning($lookahead, $at, $required)], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, lookahead: string, at: int, required: string|null}>
     */
    public static function provideMatchesEveryReleaseMisses(): iterable
    {
        yield 'the letter in the other case' => ['pattern' => '/(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'the letter in the other case, under u' => ['pattern' => '/(?=a)b?A/iu', 'subject' => 'éa', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'under A, behind an item of any length' => ['pattern' => '/(?=a)b?A/iA', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'a letter repeated in the lookahead' => ['pattern' => '/(?=a+)b?A/i', 'subject' => 'xa', 'lookahead' => '(?=a+)', 'at' => 0, 'required' => 'A'];
        yield 'a class of both cases' => ['pattern' => '/(?=[aA])b?[Aa]/', 'subject' => 'A', 'lookahead' => '(?=[aA])', 'at' => 0, 'required' => 'A'];
        yield 'a class that names the letter twice' => ['pattern' => '/(?=[aa])b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=[aa])', 'at' => 0, 'required' => 'A'];
        yield 'a class that names the letter in three ways, repeated' => ['pattern' => '/(?=[aa-a\x61]{2}|a)b?[Aa]/u', 'subject' => 'a', 'lookahead' => '(?=[aa-a\x61]{2}|a)', 'at' => 0, 'required' => 'A'];
        yield 'a class that leaves the letter out of the bytes' => ['pattern' => '/(?=[^\x00-\x60\x62-\xFF])b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=[^\x00-\x60\x62-\xFF])', 'at' => 0, 'required' => 'A'];
        yield 'a class that leaves the letter out of a type' => ['pattern' => '/(?=[^\Wb-zA-Z0-9_])b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=[^\Wb-zA-Z0-9_])', 'at' => 0, 'required' => 'A'];
        yield 'a class that leaves the letter, by a POSIX class, under u' => ['pattern' => '/(?=[^\x00-\x60b-\x7F[:^ascii:]])b?[Aa]/u', 'subject' => 'a', 'lookahead' => '(?=[^\x00-\x60b-\x7F[:^ascii:]])', 'at' => 0, 'required' => 'A'];
        yield 'a class that leaves the letter, by a POSIX class and a character below U+0100, under u' => ['pattern' => '/(?=[^\x00-\x60b-\x7F[:^ascii:]\xE9])b?[Aa]/u', 'subject' => 'a', 'lookahead' => '(?=[^\x00-\x60b-\x7F[:^ascii:]\xE9])', 'at' => 0, 'required' => 'A'];
        yield 'behind a boundary and a lookbehind' => ['pattern' => '/\b(?<!x)(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 8, 'required' => 'A'];
        yield 'behind a negative lookahead' => ['pattern' => '/(?!b)(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 5, 'required' => 'A'];
        yield 'behind a negative lookahead of several characters' => ['pattern' => '/(?!b|(y)|x+)(?=a)b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 12, 'required' => 'A'];
        yield 'behind an option and a comment' => ['pattern' => '/(?s)(?#c)(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 9, 'required' => 'A'];
        yield 'before a letter of three cases' => ['pattern' => '/(?=a)k?A/iu', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'in a group, in a lookahead' => ['pattern' => '/((?=(?=a)))b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 4, 'required' => 'A'];
        yield 'in a lookahead of a lookahead' => ['pattern' => '/(?=(?=(?=a)a))b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 6, 'required' => 'A'];
        yield 'in a lookahead of a lookahead, past the start' => ['pattern' => '/^(?=(?=a))b?[Aa]/A', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 4, 'required' => 'A'];
        yield 'behind a letter that may be left out, before another' => ['pattern' => '/a?(?=a)b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 2, 'required' => 'A'];
        yield 'past the start, behind an item of any length' => ['pattern' => '/^(?=a)b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 1, 'required' => 'A'];
        yield 'before an atomic group that may leave the letter' => ['pattern' => '/(?=a)(?>|a)A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before an atomic group that would leave the letter first' => ['pattern' => '/(?=a)(?>a??)A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before an atomic group that takes the letter where another follows' => ['pattern' => '/(?=a)(?>ab|)A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before a possessive repeat of another letter' => ['pattern' => '/(?=a)b?+A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'in each alternative' => ['pattern' => '/(?=a)b?A|(?=a)c?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before an alternation that ends with the letter' => ['pattern' => '/(?=a)(?:c|b?)A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before an alternation that starts with two letters' => ['pattern' => '/(?=a)(?:bc|b?)[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before an atomic group that may be empty' => ['pattern' => '/(?=a)(?>b|)A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before a letter that may end the match' => ['pattern' => '/(?=a)b?Ac?/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'where the lookahead may read the letter twice' => ['pattern' => '/(?=a?a)b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a?a)', 'at' => 0, 'required' => 'A'];
        yield 'in a group repeated without bound' => ['pattern' => '/^(?:(?=a))+b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 4, 'required' => 'A'];
        yield 'before the end' => ['pattern' => '/(?=a)b?A$/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];

        yield 'an alternative past a repeat of no copies' => ['pattern' => '/(?=(?:x|y){0})a?/', 'subject' => 'a', 'lookahead' => '(?=(?:x|y){0})', 'at' => 0, 'required' => null];
        yield 'an alternative past a repeat of no copies, before a letter' => ['pattern' => '/(?=(?:x|y){0}a)\w?/', 'subject' => 'a', 'lookahead' => '(?=(?:x|y){0}a)', 'at' => 0, 'required' => null];
        yield 'a character of two bytes' => ['pattern' => '/(?=(?:x|é){0})a?/u', 'subject' => 'a', 'lookahead' => '(?=(?:x|é){0})', 'at' => 0, 'required' => null];
        yield 'a character of three bytes' => ['pattern' => '/(?=(?:x|漢){0})a?/u', 'subject' => 'a', 'lookahead' => '(?=(?:x|漢){0})', 'at' => 0, 'required' => null];
        yield 'a character of four bytes' => ['pattern' => '/(?=(?:x|😀){0})a?/u', 'subject' => 'a', 'lookahead' => '(?=(?:x|😀){0})', 'at' => 0, 'required' => null];
        yield 'the capital, then either case' => ['pattern' => '/(?=A|[Aa])\w/', 'subject' => 'a', 'lookahead' => '(?=A|[Aa])', 'at' => 0, 'required' => null];
    }

    /**
     * Under u a class that leaves out every character past ASCII compiles,
     * from PCRE2 10.45, to the bytes it takes, which the study reads.
     * Before, one that names a character past U+00FF, or a type, compiles
     * to a class the study does not read. Python refuses a type and a POSIX
     * class that read Unicode's properties.
     *
     * @param list<string> $dialects
     */
    #[Test]
    #[DataProvider('provideMatchesMissedFrom1045')]
    public function test_a_match_missed_from_pcre2_10_45_is_warned_of_for_those_releases(string $class, array $dialects): void
    {
        $pattern = '/(?='.$class.')b?[Aa]/u';
        $this->assertSame([PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, 1], self::startedByTheLookaheadAndAnywhere($pattern, 'a'));

        foreach ($dialects as $dialect) {
            foreach (['10.39', '10.44'] as $release) {
                $this->assertSame([], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
            foreach (['10.45', '10.50'] as $release) {
                $this->assertSame([self::warning('(?='.$class.')', 0, 'A')], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{class: string, dialects: list<string>}>
     */
    public static function provideMatchesMissedFrom1045(): iterable
    {
        yield 'a range to the last character' => ['class' => '[^\x00-\x60\x62-\x{10FFFF}]', 'dialects' => ['javascript', 'python']];
        yield 'a range that starts past ASCII' => ['class' => '[^\x00-\x60\x62-\x7F\x80-\x{10FFFF}]', 'dialects' => ['javascript', 'python']];
        yield 'ranges that meet, the last one first' => ['class' => '[^\x{100}-\x{10FFFF}\x00-\x60b-\x7F\x80-\xFF]', 'dialects' => ['javascript', 'python']];
        yield 'ranges that overlap' => ['class' => '[^\x00-\x60b-\x7F\x{80}-\x{D7FF}\x{D7FE}-\x{10FFFF}]', 'dialects' => ['javascript', 'python']];
        yield 'a type beside the range' => ['class' => '[^\Wb-zA-Z0-9_\x80-\x{10FFFF}]', 'dialects' => ['javascript']];
        yield 'a POSIX class beside a character past U+00FF' => ['class' => '[^\x00-\x60b-\x7F[:^ascii:]\x{100}]', 'dialects' => ['javascript', 'python']];
        yield 'a POSIX class beside a type' => ['class' => '[^\Wb-zA-Z0-9_[:^ascii:]]', 'dialects' => ['javascript']];
        yield 'two POSIX classes' => ['class' => '[^[:^ascii:][:^alpha:]b-zA-Z]', 'dialects' => ['javascript']];
    }

    /**
     * From PCRE2 10.45 the asserted character is left out when the pattern
     * requires the same value.
     */
    #[Test]
    #[DataProvider('provideMatchesMissedBefore1045')]
    public function test_a_match_missed_before_pcre2_10_45_is_warned_of_for_those_releases(string $pattern, string $subject, string $lookahead, string $required): void
    {
        $this->assertSame([PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject));

        foreach (['javascript', 'python'] as $dialect) {
            $this->assertSame([self::warning($lookahead, 0, $required)], self::warningsFor($pattern, $dialect, '10.44'), $dialect);
            $this->assertSame([], self::warningsFor($pattern, $dialect, '10.45'), $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, lookahead: string, required: string}>
     */
    public static function provideMatchesMissedBefore1045(): iterable
    {
        yield 'the letter again' => ['pattern' => '/(?=a)b?a/', 'subject' => 'a', 'lookahead' => '(?=a)', 'required' => 'a'];
        yield 'the letter again, caseless' => ['pattern' => '/(?=a)b?a/i', 'subject' => 'A', 'lookahead' => '(?=a)', 'required' => 'a'];
        yield 'under A, behind items of no length or one' => ['pattern' => '/(?=a)(?:b|)a/A', 'subject' => 'a', 'lookahead' => '(?=a)', 'required' => 'a'];
        yield 'a digit' => ['pattern' => '/(?=1)[+-]?1/', 'subject' => '1', 'lookahead' => '(?=1)', 'required' => '1'];
        yield 'a tab' => ['pattern' => '/(?=\t) *\x09/', 'subject' => "\t", 'lookahead' => '(?=\t)', 'required' => '\x09'];
    }

    /**
     * The start-up study of PCRE2 10.43 passes over a lookahead that stands
     * before an item that always reads a character: it finds that one letter
     * alone starts a match where 10.42 read the lookahead first, and no
     * longer where the lookahead was all that said so.
     */
    #[Test]
    #[DataProvider('provideMatchesTheStudyDecides')]
    public function test_a_match_missed_from_pcre2_10_43_or_before_it_is_warned_of_for_those_releases(string $pattern, string $lookahead, int $at, bool $before): void
    {
        $this->assertSame([PcreTarget::runtime()->pcreAtLeast('10.43') === $before ? 1 : 0, 1], self::startedByTheLookaheadAndAnywhere($pattern, 'a'));

        foreach (['10.39', '10.42', '10.43', '10.50'] as $release) {
            $missed = $before === version_compare($release, '10.43', '<');
            foreach (['javascript', 'python'] as $dialect) {
                $this->assertSame($missed ? [self::warning($lookahead, $at, 'A')] : [], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, lookahead: string, at: int, before: bool}>
     */
    public static function provideMatchesTheStudyDecides(): iterable
    {
        yield 'a lookahead on a type before the letter' => ['pattern' => '/(?=(?=\w)a)b?[Aa]/', 'lookahead' => '(?=(?=\w)a)', 'at' => 0, 'before' => false];
        yield 'a lookahead on any character before the letter' => ['pattern' => '/(?=(?=.)a)b?[Aa]/u', 'lookahead' => '(?=(?=.)a)', 'at' => 0, 'before' => false];
        yield 'a lookahead on a class before the letter' => ['pattern' => '/(?=(?=[ab])a)b?[Aa]/', 'lookahead' => '(?=(?=[ab])a)', 'at' => 0, 'before' => false];
        yield 'a lookahead before the letter in one alternative' => ['pattern' => '/(?:(?=\w)a|(?=a))[Aa]/', 'lookahead' => '(?=a)', 'at' => 11, 'before' => false];
        yield 'two lookaheads before the letter' => ['pattern' => '/(?=(?=\w)(?=\w)a)b?[Aa]/', 'lookahead' => '(?=(?=\w)(?=\w)a)', 'at' => 0, 'before' => false];
        yield 'a lookahead asked twice before the letter' => ['pattern' => '/(?=(?=\w){2}a)b?[Aa]/', 'lookahead' => '(?=(?=\w){2}a)', 'at' => 0, 'before' => false];
        yield 'assertions between the lookahead and the letter' => ['pattern' => '/(?=(?=\w)(?!b)(?<!b)\ba)b?[Aa]/', 'lookahead' => '(?=(?=\w)(?!b)(?<!b)\ba)', 'at' => 0, 'before' => false];
        yield 'a letter repeated behind the lookahead' => ['pattern' => '/(?=(?=\w)a+)b?[Aa]/', 'lookahead' => '(?=(?=\w)a+)', 'at' => 0, 'before' => false];
        yield 'behind a letter that may be left out' => ['pattern' => '/a?(?=a)[Aa]/', 'lookahead' => '(?=a)', 'at' => 2, 'before' => true];
        yield 'behind a letter repeated from zero' => ['pattern' => '/a*(?=a)[Aa]/', 'lookahead' => '(?=a)', 'at' => 2, 'before' => true];
        yield 'behind a group that may be left out' => ['pattern' => '/(?:a)?(?=a)[Aa]/', 'lookahead' => '(?=a)', 'at' => 6, 'before' => true];
        yield 'behind a group that may match nothing' => ['pattern' => '/(?:a|)(?=a)[Aa]/', 'lookahead' => '(?=a)', 'at' => 6, 'before' => true];
        yield 'before another lookahead and a letter' => ['pattern' => '/a?(?=a)(?=\w)[Aa]/', 'lookahead' => '(?=a)', 'at' => 2, 'before' => true];
        yield 'before a boundary and a letter' => ['pattern' => '/a?(?=a)\b[Aa]/', 'lookahead' => '(?=a)', 'at' => 2, 'before' => true];
    }

    /**
     * From PCRE2 10.45 the character the first lookahead asserts is left out
     * where the pattern requires it, and the study then starts the match by
     * the letter behind it, in one case: the match is missed all the same.
     */
    #[Test]
    #[DataProvider('provideLettersTheStudyFindsBehind')]
    public function test_a_letter_the_study_finds_behind_the_one_left_out_is_warned_of(string $pattern, string $outer, int $at): void
    {
        $this->assertSame([0, 1], self::startedByTheLookaheadAndAnywhere($pattern, 'A'));

        foreach (['javascript', 'python'] as $dialect) {
            foreach (['10.39', '10.42', '10.44'] as $release) {
                $this->assertSame([self::warning('(?=[aA])', $at + 3, 'a')], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }

            foreach (['10.45', '10.50'] as $release) {
                $this->assertSame([self::warning($outer, $at, 'a')], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, outer: string, at: int}>
     */
    public static function provideLettersTheStudyFindsBehind(): iterable
    {
        yield 'the capital' => ['pattern' => '/(?=(?=[aA])A)b?[aA]/', 'outer' => '(?=(?=[aA])A)', 'at' => 0];
        yield 'the capital, before what may be left out' => ['pattern' => '/(?=(?=[aA])Ab?)a??[aA]/', 'outer' => '(?=(?=[aA])Ab?)', 'at' => 0];
        yield 'the capital, behind an option' => ['pattern' => '/(?m)(?=(?=[aA])A)b?[aA]/', 'outer' => '(?=(?=[aA])A)', 'at' => 4];
    }

    /**
     * What stands between a lookahead and the character, where the study
     * looks for no further, keeps the lookahead in it. A class that names
     * a letter twice gives the study that letter and the compiler none; one
     * that takes more than the letter gives neither.
     */
    #[Test]
    #[DataProvider('provideLookaheadsTheStudyKeeps')]
    public function test_a_lookahead_the_study_keeps_is_not_warned_of(string $pattern): void
    {
        $this->assertSame([1, 1], self::startedByTheLookaheadAndAnywhere($pattern, 'a'));

        foreach (['10.39', '10.42', '10.43', '10.50'] as $release) {
            $this->assertSame([], self::warningsFor($pattern, 'javascript', $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaheadsTheStudyKeeps(): iterable
    {
        yield 'a letter that may be left out' => ['pattern' => '/(?=(?=\w)a?a)b?[Aa]/'];
        yield 'a group' => ['pattern' => '/(?=(?=\w)(?:a))b?[Aa]/'];
        yield 'the lookahead again, which may be left out' => ['pattern' => '/(?=(?=\w)+a)b?[Aa]/'];
        yield 'a class that names the letter twice, before the same letter' => ['pattern' => '/(?=[aa])b?a/'];
        yield 'a class that names the letter twice, under i' => ['pattern' => '/(?=[aa])b?A/i'];
        yield 'a class that leaves two letters out of the bytes' => ['pattern' => '/(?=[^\x00-\x60\x63-\xFF])b?[Aa]/'];
        yield 'a class that leaves the letter and those past ASCII' => ['pattern' => '/(?=[^\x00-\x60\x62-\x7F])b?[Aa]/u'];
        yield 'a class that leaves the surrogates, which no subject holds' => ['pattern' => '/(?=[^\x00-\x60b-\x7F\x{80}-\x{D7FF}\x{E000}-\x{10FFFF}])b?[Aa]/u'];
        yield 'a class that leaves the letter out of a type, under u' => ['pattern' => '/(?=[^\Wb-zA-Z0-9_])b?[Aa]/u'];
        yield 'a class that names the letter twice and another' => ['pattern' => '/(?=[aab])b?[Aa]/'];
    }

    /**
     * Before PCRE2 10.34 a class of a letter and its other case stays a
     * class: no letter is asserted by it, and none is required. PHP 7.3.33
     * (10.32) and 7.4.0 (10.33) find each match.
     */
    #[Test]
    #[DataProvider('provideClassesOfBothCases')]
    public function test_a_class_of_both_cases_is_no_letter_before_pcre2_10_34(string $pattern, string $subject, string $lookahead, string $required): void
    {
        $this->assertSame([0, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject), 'Oracle, from 10.34.');

        foreach (['javascript', 'python'] as $dialect) {
            foreach (['10.32' => false, '10.33' => false, '10.34' => true] as $release => $missed) {
                $this->assertSame($missed ? [self::warning($lookahead, 0, $required)] : [], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, lookahead: string, required: string}>
     */
    public static function provideClassesOfBothCases(): iterable
    {
        yield 'required' => ['pattern' => '/(?=a)b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'required' => 'A'];
        yield 'asserted and required' => ['pattern' => '/(?=[aA])b?[Aa]/', 'subject' => 'A', 'lookahead' => '(?=[aA])', 'required' => 'A'];
    }

    /**
     * Before PCRE2 10.34 the first byte of a letter past ASCII is looked for
     * in the case it is written in: PHP 7.3.33 (10.32) and 7.4.0 (10.33)
     * find nothing in the letter in the other case.
     */
    #[Test]
    #[DataProvider('provideLettersWhoseCasesStartApart')]
    public function test_a_letter_past_ascii_in_the_other_case_is_warned_of_before_pcre2_10_34(string $pattern, string $subject, string $lookahead): void
    {
        $this->assertSame([1, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject), 'Oracle, from 10.34.');

        foreach (['javascript', 'python'] as $dialect) {
            foreach (['10.32' => true, '10.33' => true, '10.34' => false, '10.50' => false] as $release => $missed) {
                $this->assertSame($missed ? [self::warning($lookahead, 0, null)] : [], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, lookahead: string}>
     */
    public static function provideLettersWhoseCasesStartApart(): iterable
    {
        yield 'two letters of two bytes' => ['pattern' => '/(?=ÿ)./iu', 'subject' => 'Ÿ', 'lookahead' => '(?=ÿ)'];
        yield 'a letter of three bytes, its capital of two' => ['pattern' => '/(?=ⱥ)./iu', 'subject' => 'Ⱥ', 'lookahead' => '(?=ⱥ)'];
        yield 'a class of the letter' => ['pattern' => '/(?=[ÿ])./iu', 'subject' => 'Ÿ', 'lookahead' => '(?=[ÿ])'];
        yield 'a letter repeated' => ['pattern' => '/(?=ÿ{2})../iu', 'subject' => 'ŸŸ', 'lookahead' => '(?=ÿ{2})'];
        yield 'before the letter again' => ['pattern' => '/(?=ÿ)x?ÿ/iu', 'subject' => 'Ÿ', 'lookahead' => '(?=ÿ)'];
        yield 'a letter whose capital is of three bytes' => ['pattern' => '/(?=ß)./iu', 'subject' => 'ẞ', 'lookahead' => '(?=ß)'];
    }

    /**
     * The two cases start with one byte, or the pattern reads the letter in
     * the case it is written in: where the same two releases start a match
     * loses none.
     */
    #[Test]
    #[DataProvider('provideLettersFoundByTheirFirstByte')]
    public function test_a_letter_past_ascii_found_by_its_first_byte_is_not_warned_of(string $pattern, string $subject, string $dialect = 'javascript'): void
    {
        $this->assertSame([1, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject));

        foreach (['10.32', '10.33', '10.34', '10.50'] as $release) {
            $this->assertSame([], self::warningsFor($pattern, $dialect, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, dialect?: string}>
     */
    public static function provideLettersFoundByTheirFirstByte(): iterable
    {
        yield 'two cases of one first byte' => ['pattern' => '/(?=é)./iu', 'subject' => 'É'];
        yield 'no option i' => ['pattern' => '/(?=ÿ)./u', 'subject' => 'ÿ'];
        yield 'a lookahead that is not first' => ['pattern' => '/.(?=ÿ)/iu', 'subject' => 'xŸ'];
        yield 'a letter of three cases' => ['pattern' => '/(?=µ)./iu', 'subject' => 'Μ'];
        yield 'both cases, as a class' => ['pattern' => '/(?=[ÿŸ])./iu', 'subject' => 'Ÿ'];
        yield 'both cases, as alternatives' => ['pattern' => '/(?=ÿ|Ÿ)./iu', 'subject' => 'Ÿ'];
        yield 'an ASCII letter beside it' => ['pattern' => '/(?=ÿ|x)./iu', 'subject' => 'Ÿ'];
        // Read in one case and in either, a byte is none they share.
        yield 'a letter of the same first byte, in one case' => ['pattern' => '/(?=é|(?i:ÿ))./u', 'subject' => 'Ÿ', 'dialect' => 'python'];
        yield 'the letter in one case' => ['pattern' => '/(?=(?i:ÿ){1,2}|(?-i:ÿ))./iu', 'subject' => 'Ÿ', 'dialect' => 'python'];
        // Unicode 12 gave the letter its capital: those releases read it in
        // one case, and find nothing in the capital wherever they start.
        yield 'a letter whose capital came later' => ['pattern' => '/(?=ʂ)./iu', 'subject' => 'Ʂ'];
        yield 'a character of one case' => ['pattern' => '/(?=漢)./iu', 'subject' => '漢'];
    }

    /**
     * The JIT looks for what a match may start with on its own in some
     * patterns, and finds what the interpreter misses.
     */
    #[Test]
    public function test_a_match_the_interpreter_alone_misses_is_warned_of(): void
    {
        $pattern = '/(?=(?:x|y){0}a)[ab]/';
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern('/(*NO_START_OPT)'.substr($pattern, 1)), 'a')]);
        if (self::runsTheJit()) {
            $this->assertSame(1, preg_match($pattern, 'a'));
        }

        $this->assertSame([self::warning('(?=(?:x|y){0}a)', 0, null)], self::warningsFor($pattern, 'javascript', '10.50'));
    }

    /**
     * PCRE2 looks for the first byte of the character asserted and for the
     * last one of the character required, which one character holds both.
     */
    #[Test]
    public function test_a_character_of_several_bytes_is_found_where_it_is_asserted(): void
    {
        foreach (['é', '漢', '😀'] as $character) {
            $pattern = '/(?='.$character.')b?'.$character.'/u';
            $this->assertSame([1, 1], self::startedByTheLookaheadAndAnywhere($pattern, $character));

            foreach (['10.39', '10.50'] as $release) {
                $this->assertSame([], self::warningsFor($pattern, 'javascript', $release), $pattern.' '.$release);
            }
        }
    }

    /**
     * Python alone carries a condition, which requires a letter where both
     * its branches do.
     */
    #[Test]
    #[DataProvider('provideConditions')]
    public function test_a_letter_a_condition_requires_is_read_in_both_branches(string $pattern, ?string $required): void
    {
        $missed = array_filter(self::words(), static function (string $subject) use ($pattern): bool {
            [$byTheLookahead, $anywhere] = self::startedByTheLookaheadAndAnywhere($pattern, $subject);

            return $byTheLookahead !== $anywhere;
        });
        $this->assertSame(null !== $required, \in_array('a', $missed, true));
        $this->assertSame(null === $required, [] === $missed);

        $this->assertSame(null === $required ? [] : [self::warning('(?=a)', 0, $required)], self::warningsFor($pattern, 'python', '10.50'));
    }

    /**
     * @return iterable<string, array{pattern: string, required: string|null}>
     */
    public static function provideConditions(): iterable
    {
        yield 'the letter in both branches' => ['pattern' => '/(?=a)(b)?(?(1)A|A)/i', 'required' => 'A'];
        yield 'the letter in one branch' => ['pattern' => '/(?=a)(b)?(?(1)c|A)/i', 'required' => null];
        yield 'one branch alone' => ['pattern' => '/(?=a)(b)?(?(1)A)/i', 'required' => null];
    }

    /**
     * PCRE2 finds every match of these, whatever it looks for first.
     */
    #[Test]
    #[DataProvider('provideMatchesNoReleaseMisses')]
    public function test_a_match_no_release_misses_is_not_warned_of(string $pattern): void
    {
        foreach (self::words() as $subject) {
            [$byTheLookahead, $anywhere] = self::startedByTheLookaheadAndAnywhere($pattern, $subject);
            $this->assertSame($anywhere, $byTheLookahead, $subject);
        }

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            foreach (['javascript', 'python'] as $dialect) {
                $this->assertSame([], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideMatchesNoReleaseMisses(): iterable
    {
        yield 'the pattern opens with a letter of its own' => ['pattern' => '/(?=a)A/i'];
        yield 'an item takes the asserted letter first' => ['pattern' => '/(?=a)\wx?A/i'];
        yield 'the letter required is another' => ['pattern' => '/(?=a)b?Ab/i'];
        yield 'the lookahead holds the letter further on' => ['pattern' => '/(?=ab*a)b?A\w/i'];
        yield 'no letter is required' => ['pattern' => '/(?=a)b?\w/'];
        yield 'the letter is required in the other case alone' => ['pattern' => '/(?=a)b?\wA/'];
        yield 'the letter may be left out' => ['pattern' => '/(?=a)b?A?/i'];
        yield 'an item before the lookahead' => ['pattern' => '/x?(?=a)b?A/i'];
        yield 'a lookahead on either of two letters' => ['pattern' => '/(?=a|b)b?A/i'];
        yield 'a lookahead on a letter it may skip' => ['pattern' => '/(?=b?a)b?A/i'];
        yield 'a negative lookahead' => ['pattern' => '/(?!a)b?A/i'];
        yield 'a negative lookahead that takes the letter' => ['pattern' => '/(?!b|(a)|x+)(?=a)b?[Aa]/'];
        yield 'a negative lookahead that always fails' => ['pattern' => '/(?!x?)(?=a)b?A/i'];
        yield 'a group of two copies, which opens with the letter' => ['pattern' => '/(?=a)(?:ab?){2}/'];
        yield 'a lookahead that may be skipped' => ['pattern' => '/(?:(?=a))?b?A/i'];
        yield 'an alternative without a lookahead' => ['pattern' => '/(?=a)b?A|b/i'];
        yield 'either case in one order' => ['pattern' => '/(?=[Aa]|A)\w/'];
        yield 'where the lookahead may read the letter twice, in the case required' => ['pattern' => '/(?=a?a)b?[aA]/'];
        yield 'where the lookahead reads either of two letters' => ['pattern' => '/(?=b?a)b?[Aa]/'];
        yield 'one alternative repeated no time' => ['pattern' => '/(?=(?:x){0}a)\w/'];
        yield 'the start of the subject' => ['pattern' => '/^(?=a)b?A/i'];
        yield 'the start of the subject, behind a comment' => ['pattern' => '/(?#c)^(?=a)(?:b|)[Aa]/'];
        yield 'a negative lookahead that never holds, before it' => ['pattern' => '/(?!b|)(?=a)b?A/i'];
        yield 'past the start, behind items of no length or one' => ['pattern' => '/^(?=a)(?:b|)[Aa]/'];
        yield 'a possessive repeat that takes the letter' => ['pattern' => '/(?=a)a?+A/i'];
        yield 'a possessive repeat of any word character' => ['pattern' => '/(?=a)\w*+A/i'];
        yield 'an atomic group that takes the letter' => ['pattern' => '/(?=a)(?>\w?)A/i'];
        yield 'an atomic group that takes the letter past another' => ['pattern' => '/(?=a)(?>b?a?)A/i'];
        yield 'an atomic group that takes the letter before another' => ['pattern' => '/(?=a)(?>a?b?)A/i'];
        yield 'an atomic group that takes the letter in its second alternative' => ['pattern' => '/(?=a)(?>b|a|)A/i'];
        yield 'a group that captures what an atomic one takes' => ['pattern' => '/(?=a)(?>(a?))A/i'];
    }

    /**
     * The analysis reads each item of the pattern a few times, whatever the
     * groups it stands in.
     */
    #[Test]
    public function test_the_cost_stays_linear_in_the_pattern(): void
    {
        $parser = RegexParser::create(['cache' => null, 'max_pattern_length' => 1_000_000]);
        $shapes = [
            'groups one in the other' => static fn (int $n): string => '/(?=a)'.str_repeat(str_repeat('(?:', 200).'b?'.str_repeat(')+', 200), intdiv($n, 200)).'A/i',
            'lookaheads one in the other' => static fn (int $n): string => '/'.str_repeat(str_repeat('(?=', 200).'a'.str_repeat(')', 200), intdiv($n, 200)).'b?A/i',
            'lookaheads in a row' => static fn (int $n): string => '/'.str_repeat('(?=a)', $n).'b?A/i',
            'alternatives' => static fn (int $n): string => '/(?='.str_repeat('a|', $n).'a)b?A/i',
            'negative lookaheads on a set of many ranges' => static fn (int $n): string => '/'.str_repeat('(?!\W)', $n).'(?=a)b?A/iu',
            'repeats of no copies' => static fn (int $n): string => '/(?='.str_repeat('(?:x|y){0}', $n).')a?/',
        ];
        foreach ($shapes as $name => $shape) {
            $regex = $parser->parse($shape(4_000));
            $missed = null;
            $this->assertLinearTime(static function () use ($regex, &$missed): void {
                $missed = MissedStart::of($regex, null);
            }, 1_000, $name);

            $this->assertNotNull($missed, $name);
        }
    }

    /**
     * "\w" under u has some 900 ranges: the sets of an item are let go once
     * it is read, and the walk takes no more than the translation of the
     * pattern and a fixed amount.
     */
    #[Test]
    #[DataProvider('provideLargeSets')]
    public function test_the_memory_of_the_walk_stays_that_of_the_translation(string $pattern, string $subject, int $started): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a read', 'has no memory_reset_peak_usage()');
        $this->assertSame([$started, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject));

        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $translated = self::peakOf(static fn (): object => (new HirTranslator(PcreTarget::runtime()))->translate($regex));
        $missed = null;
        $walked = self::peakOf(static function () use ($regex, &$missed): ?array {
            return $missed = MissedStart::of($regex, null);
        });

        $this->assertNotNull($missed);
        $this->assertLessThan($translated + 32 * 1024 * 1024, $walked);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, started: int}>
     */
    public static function provideLargeSets(): iterable
    {
        yield 'one set again and again' => ['pattern' => '/'.str_repeat('(?!\W)', 1_000).'(?=a)b?A/iu', 'subject' => 'a', 'started' => 0];
        yield 'as many sets as alternatives' => ['pattern' => '/(?=(?:x|y){0}y)(?:'.self::setsPast(0x2190, 200).')/u', 'subject' => 'y', 'started' => 1];
    }

    /**
     * Go reads no lookaround: nothing is asked of a pattern it refuses.
     */
    #[Test]
    public function test_a_pattern_the_dialect_refuses_is_not_walked(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a read', 'has no memory_reset_peak_usage()');

        $parser = RegexParser::create(['cache' => null]);
        $pattern = '/(?=(?:x|y){0}y)(?:'.self::setsPast(0x2190, 200).')/u';
        $regex = $parser->parse($pattern);
        $walked = self::peakOf(static fn (): ?array => MissedStart::of($regex, null));
        $refusal = null;
        $refused = self::peakOf(static function () use ($parser, $pattern, &$refusal): void {
            try {
                (new Transpiler($parser))->transpile($pattern, 'go');
            } catch (TranspileException $e) {
                $refusal = $e->getMessage();
            }
        });

        $this->assertStringContainsString('ookahead', (string) $refusal);
        $this->assertLessThan(intdiv($walked, 4), $refused);
    }

    /**
     * Past the ranges it may go through the walk is given up, and the
     * warning says so: a match may be missed, and nothing tells.
     */
    #[Test]
    public function test_a_walk_given_up_is_warned_of_as_one(): void
    {
        $pattern = '/(?=(?:x|y){0}y)(?:'.self::setsPast(0x2190, 200).')?/u';
        $this->assertSame([1, 1], self::startedByTheLookaheadAndAnywhere($pattern, 'y'));

        $this->assertSame(
            [self::warning('(?=(?:x|y){0}y)', 0, null).' Whether the pattern has such a match was not read: its sets hold too many ranges of characters together.'],
            self::warningsFor($pattern, 'javascript', '10.44'),
        );
        $this->assertSame([], self::warningsFor('/(?=(?:x|y){0}y)(?:'.self::setsPast(0x2190, 20).')?/u', 'javascript', '10.44'));
    }

    /**
     * Alternatives of "\w" and a character past it, each its own set.
     */
    private static function setsPast(int $first, int $count): string
    {
        return implode('|', array_map(static fn (int $at): string => \sprintf('[\w\x{%X}]', $first + 2 * $at), range(0, $count - 1)));
    }

    /**
     * What the peak of the memory grows by, the second time a read runs: the
     * first fills the tables the process keeps.
     *
     * @param \Closure(): mixed $read
     */
    private static function peakOf(\Closure $read): int
    {
        $read();
        gc_collect_cycles();
        PeakMemory::reset();
        $before = memory_get_usage();
        $read();

        return memory_get_peak_usage() - $before;
    }

    /**
     * What preg_match() finds as it is and under "(*NO_START_OPT)", by the
     * JIT, where it runs, and by the interpreter, which agree here.
     *
     * @return array{int|false, int|false}
     */
    private static function startedByTheLookaheadAndAnywhere(string $pattern, string $subject): array
    {
        $anywhere = $pattern[0].'(*NO_START_OPT)'.substr($pattern, 1);
        $interpreted = [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($anywhere), $subject)];
        self::assertSame($interpreted, [preg_match($pattern, $subject), preg_match($anywhere, $subject)]);

        return $interpreted;
    }

    /**
     * @return array<int, string>
     */
    private static function warningsFor(string $pattern, string $dialect, string $release): array
    {
        return (new Transpiler(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->transpile($pattern, $dialect)->warnings;
    }

    private static function warning(string $lookahead, int $at, ?string $required): string
    {
        return (null === $required
            ? \sprintf('PCRE2 starts a match only at a character it reads in "%s" at offset %d, and this target starts one anywhere: it finds a match PCRE2 may miss, one that starts at another character.', $lookahead, $at)
            : \sprintf('PCRE2 starts a match only at the character "%s" at offset %d asserts, and looks past it for the "%s" the pattern requires, and this target does neither: it finds a match PCRE2 may miss, one where a single character is both.', $lookahead, $at, $required))
            .' PCRE2 finds it too in a pattern that opens with "(*NO_START_OPT)".';
    }

    /**
     * @return list<string> the texts of at most three of the letters the patterns read
     */
    private static function words(): array
    {
        $words = $longest = [''];
        for ($length = 1; $length <= 3; $length++) {
            $longer = [];
            foreach ($longest as $word) {
                array_push($longer, $word.'a', $word.'A', $word.'b', $word.'x', $word.'y');
            }

            $words = [...$words, ...$longest = $longer];
        }

        return $words;
    }
}
