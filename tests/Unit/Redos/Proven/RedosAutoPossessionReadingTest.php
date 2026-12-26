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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\PnfaBuilder;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of one character possessive when it finds what may
 * follow it apart from the character, and it finds so of a few items that
 * do read it: a part of an atomic group that matches nothing, read as if
 * the group could not be skipped, and the pairs its own tables name apart
 * (PossessivePairsTest). The repeat then gives nothing back, and the
 * pattern matches nowhere in a subject that "(*NO_AUTO_POSSESS)" matches:
 * "/\d*(?:\s)?+\d/" finds nothing in "11". The model reads such a repeat
 * possessive, every other one as written, and loses the proof where it
 * cannot tell which PCRE2 does.
 *
 * Engine: PHP 8.4.28 / PCRE2 10.49, PHP 8.4.29 / PCRE2 10.50, and the PCRE2
 * 10.40, 10.42 and 10.44 of
 * the php:8.2, 8.3 and 8.4 images, with and without the JIT: each row
 * matches, or not, as written here on all of them, but for the rows a
 * feature of a release decides, which say so.
 */
final class RedosAutoPossessionReadingTest extends TestCase
{
    use PcreGates;

    /**
     * @param list<string> $possessive the repeats the model reads possessive, as written
     */
    #[Test]
    #[DataProvider('provideRepeatsMadePossessive')]
    public function test_a_repeat_made_possessive_beside_what_it_reads_is_read_possessive(string $pattern, string $subject, array $possessive): void
    {
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches nowhere.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');

        $this->assertSame($possessive, self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, possessive: list<string>}>
     */
    public static function provideRepeatsMadePossessive(): iterable
    {
        yield 'a type before an optional type in an atomic group' => ['pattern' => '/\d*(?:\s)?+\d/', 'subject' => '11', 'possessive' => ['\d*']];
        yield 'a class of one character before a class of one' => ['pattern' => '/[a]*(?:[b])?+a/', 'subject' => 'aa', 'possessive' => ['[a]*']];
        yield 'classes of one character all along' => ['pattern' => '/[a]*(?:[b])?+[a]/', 'subject' => 'aa', 'possessive' => ['[a]*']];
        yield 'a class before a class' => ['pattern' => '/[a-z]*(?:[0-9])?+[a-z]/', 'subject' => 'aa', 'possessive' => ['[a-z]*']];
        yield 'a class before a type' => ['pattern' => '/[a-z]*(?:\d)?+[a-z]/', 'subject' => 'aa', 'possessive' => ['[a-z]*']];
        yield 'a type before a class' => ['pattern' => '/\d*(?:[a-z])?+\d/', 'subject' => '11', 'possessive' => ['\d*']];
        yield 'a type before a type under u' => ['pattern' => '/\w*(?:\s)?+\w/u', 'subject' => 'aa', 'possessive' => ['\w*']];
        yield 'a property before a type' => ['pattern' => '/\pL*(?:\d)?+\pL/u', 'subject' => 'aa', 'possessive' => ['\pL*']];
        yield 'an empty alternative followed by more of the group' => ['pattern' => '/a*(?:(?:|b)c)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'an atomic group around alternatives, the first of them empty' => ['pattern' => '/\d*(?>|\s)\d/', 'subject' => '11', 'possessive' => ['\d*']];
        yield 'a bounded possessive repeat of a group' => ['pattern' => '/\d*(?:\s){0,2}+\d/', 'subject' => '11', 'possessive' => ['\d*']];
        yield 'an atomic group in a group' => ['pattern' => '/a*(?:(?:b)?+)a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'an atomic group around a group' => ['pattern' => '/a*(?:(?>|b))a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'an atomic group in the last alternative' => ['pattern' => '/a*(?:x|(?:b)?+)a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'an atomic group past an optional group' => ['pattern' => '/a*(?:b)?(?:c)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'an atomic group in a capturing group' => ['pattern' => '/a*((?:b)?+)a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'a connector before word characters under u' => ['pattern' => '/\p{Pc}+\w/u', 'subject' => '__', 'possessive' => ['\p{Pc}+']];
        yield 'into a group repeated once or twice' => ['pattern' => '/\h+(?:\S){1,2}/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'past a group repeated from none without bound' => ['pattern' => '/\h+(?:a)*\S/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'past a character allowed no round' => ['pattern' => '/\h+a{0}\S/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'in each copy of a group repeated once or twice' => ['pattern' => '/(?:a\h+){1,2}\S/', 'subject' => "a\xA0\xA0", 'possessive' => ['\h+']];
        yield 'horizontal space before what is no space' => ['pattern' => '/\h+\S/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'what is no space before horizontal space' => ['pattern' => '/\S+\h/', 'subject' => "\xA0\xA0", 'possessive' => ['\S+']];
        yield 'vertical space before what is no space' => ['pattern' => '/\v+\S/', 'subject' => "\x85\x85", 'possessive' => ['\v+']];
        yield 'what is no space before vertical space' => ['pattern' => '/\S+\v/', 'subject' => "\x85\x85", 'possessive' => ['\S+']];
        yield 'a counted repeat' => ['pattern' => '/\h{2,5}\S/', 'subject' => "\xA0\xA0\xA0", 'possessive' => ['\h{2,5}']];
        yield 'an optional character' => ['pattern' => '/\h?\S/', 'subject' => "\xA0", 'possessive' => ['\h?']];
        yield 'past an optional item it does not read' => ['pattern' => '/\h+a?\S/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'out of the group it ends' => ['pattern' => '/(?:a|\h+)\S/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'into each alternative of a group' => ['pattern' => '/\h+(?:a|\S)/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'into an optional group and past it' => ['pattern' => '/\h+(?:\S)?\S/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'into a group repeated without bound' => ['pattern' => '/\h+(?:\S)+/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'into the first of two copies' => ['pattern' => '/\h+(?:\S){2}/', 'subject' => "\xA0\xA0\xA0", 'possessive' => ['\h+']];
        yield 'under an option set in a group' => ['pattern' => '/\h+(?i:\S)/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'word characters before a connector under u' => ['pattern' => '/\w+\p{Pc}/u', 'subject' => 'a__', 'possessive' => ['\w+']];
        yield 'spaces before a format character under u' => ['pattern' => '/\s+\p{Cf}/u', 'subject' => "\u{180E}\u{180E}", 'possessive' => ['\s+']];
        yield 'all but the cased letters before a letter or digit' => ['pattern' => '/\P{L&}+\p{Xan}/u', 'subject' => '11', 'possessive' => ['\P{L&}+']];
        yield 'after copies of a group of exact repeats' => ['pattern' => '/(?:a{2}){2}\h+\S/', 'subject' => "aaaa\xA0\xA0", 'possessive' => ['\h+']];
        yield 'before an atomic group, after copies of a group of exact repeats' => ['pattern' => '/(?:a{2}){2}\d*(?:\s)?+\d/', 'subject' => 'aaaa11', 'possessive' => ['\d*']];
        yield 'into optional copies of a group of exact repeats' => ['pattern' => '/\h+(?:a{2}){0,2}\S/', 'subject' => "\xA0\xA0", 'possessive' => ['\h+']];
        yield 'in each copy of a group beside an exact repeat' => ['pattern' => '/(?:b{2}\d*(?:\s)?+\d){2}/', 'subject' => 'bb11bb11', 'possessive' => ['\d*']];
    }

    /**
     * A repeat PCRE2 leaves as written gives back what the next item needs,
     * and the model reads it so.
     */
    #[Test]
    #[DataProvider('provideRepeatsLeftAsWritten')]
    public function test_a_repeat_the_engine_leaves_as_written_is_read_as_written(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches.');

        $this->assertSame([], self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideRepeatsLeftAsWritten(): iterable
    {
        yield 'a class of horizontal space before what is no space' => ['pattern' => '/[\h]+\S/', 'subject' => "\xA0\xA0"];
        yield 'horizontal space before a space under u' => ['pattern' => '/\h+\s/u', 'subject' => "\u{A0}\u{A0}"];
        yield 'auto-possession off' => ['pattern' => '/(*NO_AUTO_POSSESS)\h+\S/', 'subject' => "\xA0\xA0"];
        yield 'a type before a type it shares with in an atomic group' => ['pattern' => '/\d*(?:\w)?+\d/', 'subject' => '11'];
        yield 'a type before an optional type and one it reads' => ['pattern' => '/\d*\s?\d/', 'subject' => '11'];
        yield 'a group it may not skip in the atomic group' => ['pattern' => '/\d*(?>(?:\s)?\d)/', 'subject' => '11'];
        yield 'a possessive group repeated without bound' => ['pattern' => '/\h+(?:\S)*+/', 'subject' => "\xA0\xA0"];
        yield 'a group that may match nothing, repeated without bound' => ['pattern' => '/\d*(?>(?:\s|)*)\d/', 'subject' => '11'];
        yield 'a group allowed no round' => ['pattern' => '/\h+(?:a){0}\S/', 'subject' => "\xA0\xA0"];
        yield 'a lookahead' => ['pattern' => '/\h+(?=\S)/', 'subject' => "\xA0\xA0"];
        yield 'a word boundary' => ['pattern' => '/\h+\b\S/', 'subject' => " \xA0a"];
        yield 'the end of a group repeated without bound' => ['pattern' => '/(?:\h+)+\S/', 'subject' => "\xA0\xA0"];
        yield 'a character it reads in the first alternative' => ['pattern' => '/\h+(?:\xA0|\S)/', 'subject' => "\xA0\xA0"];
        yield 'a character it reads past an optional one' => ['pattern' => '/\h+\S?\xA0/', 'subject' => "\xA0\xA0"];
        yield 'a repeat of an exact count' => ['pattern' => '/\h{2}\S/', 'subject' => "\xA0\xA0!"];
        yield 'a character before word characters' => ['pattern' => '/a+\w/', 'subject' => 'aa'];
        yield 'a group that may match nothing, repeated once at least' => ['pattern' => '/a*(?:b?)+a/', 'subject' => 'aa'];
        yield 'past a group repeated from none, to a character it reads' => ['pattern' => '/a*(?:b)*a/', 'subject' => 'aa'];
    }

    /**
     * A repeat PCRE2 makes possessive beside nothing that reads one of its
     * characters, as at the end of the pattern, matches as written: the
     * model reads it so, and counts what it would give back. PCRE2 10.49
     * compiles "\S++" for "/\S+$/", "\h++" for "/a\h+/".
     */
    #[Test]
    #[DataProvider('provideRepeatsMadePossessiveApart')]
    public function test_a_repeat_made_possessive_beside_nothing_it_reads_is_read_as_written(string $pattern, string $subject): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $subject), preg_match(self::withoutAutoPossession($pattern), $subject)], 'Oracle: '.$pattern.' matches, as without auto-possession.');

        $this->assertSame([], self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideRepeatsMadePossessiveApart(): iterable
    {
        yield 'what is no space before the end of the subject' => ['pattern' => '/\S+$/', 'subject' => "ab\x85"];
        yield 'what is no space before the end of a line' => ['pattern' => '/^\S+$/m', 'subject' => "ab\x85\ncd"];
        yield 'horizontal space before the very end' => ['pattern' => '/\h+\z/', 'subject' => "\xA0"];
        yield 'any character but a newline before the very end' => ['pattern' => '/\N+\z/', 'subject' => 'ab'];
        yield 'a repeat that ends the pattern' => ['pattern' => '/a\h+/', 'subject' => "a\xA0"];
    }

    /**
     * The model does not read a lazy repeat possessive, nor copies of one
     * repeat PCRE2 reads in two ways, nor a pair whose compiled form it
     * cannot tell: no proof is given then.
     */
    #[Test]
    #[DataProvider('provideRepeatsNotRead')]
    public function test_a_repeat_the_model_cannot_read_loses_the_proof(string $pattern, string $subject, int $offset): void
    {
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches nowhere.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');

        try {
            self::readPossessive($pattern);
            $this->fail($pattern.' is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame(\sprintf('Whether PCRE2 makes the repeat at offset %d possessive is outside the backtracking model', $offset), $limit->getMessage());
        }

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze($pattern)->proof, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, offset: int}>
     */
    public static function provideRepeatsNotRead(): iterable
    {
        yield 'a lazy repeat made possessive' => ['pattern' => '/\h+?\S/', 'subject' => "\xA0\xA0", 'offset' => 0];
        yield 'a greedy repeat made possessive under U' => ['pattern' => '/a\h+\S/U', 'subject' => "a\xA0\xA0", 'offset' => 1];
        yield 'two copies read in two ways' => ['pattern' => '/(?:\h+\S?){2}\S/', 'subject' => " \xA0\xA0", 'offset' => 3];
    }

    /**
     * The false "safe (proven)" of the family: each pattern finds nothing in
     * a run of the character and a "!", where it matches at once without
     * auto-possession, and each attempt reads the rest of the run.
     */
    #[Test]
    #[DataProvider('provideSearchesARepeatMadePossessiveSlowsDown')]
    public function test_a_search_a_repeat_made_possessive_slows_down_is_not_proven_safe(string $pattern, string $run): void
    {
        $subject = str_repeat($run, 64).'!';
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches nowhere on the run.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches the run without auto-possession.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertInstanceOf(RedosSearchCost::class, $analysis->searchCost, $pattern.' is "'.$analysis->headline().'".');
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertSame($run, $analysis->searchCost->run, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideSearchesARepeatMadePossessiveSlowsDown(): iterable
    {
        yield 'a type before a type' => ['pattern' => '/\d*(?:\s)?+\d/', 'run' => '0'];
        yield 'classes of one character' => ['pattern' => '/[a]*(?:[b])?+[a]/', 'run' => 'a'];
        yield 'an empty alternative followed by more of the group' => ['pattern' => '/a*(?:(?:|b)c)?+a/', 'run' => 'a'];
        yield 'a property' => ['pattern' => '/\pL*(?:\d)?+\pL/u', 'run' => 'A'];
        yield 'a class before a class' => ['pattern' => '/[a-z]*(?:[0-9])?+[a-z]/', 'run' => 'a'];
        yield 'an atomic group in a group' => ['pattern' => '/a*(?:(?:b)?+)a/', 'run' => 'a'];
        yield 'a connector before word characters' => ['pattern' => '/\p{Pc}+\w/u', 'run' => '_'];
    }

    /**
     * PCRE2 stops comparing at its 1,000th comparison for the whole pattern,
     * and leaves every repeat from there as written. Before "a*(?:b)?+a",
     * "x*" and an optional group of K alternatives take K + 2 comparisons,
     * "a*" two more: with 995 alternatives "a*" is made possessive, with 996
     * its second comparison is the 1,000th. "x*" is made possessive on the
     * way, read as if "(?:b)?+" could not be skipped.
     */
    #[Test]
    public function test_the_comparisons_are_counted_as_the_engine_counts_them(): void
    {
        $pattern = static fn (int $alternatives): string => '/x*(?:'.implode('|', array_map(static fn (int $code): string => \sprintf('\x{%X}', $code), range(0x100, 0xFF + $alternatives))).')?a*(?:b)?+a/u';
        $this->assertSame([0, 0, 1], [preg_match($pattern(900), 'aa'), preg_match($pattern(995), 'aa'), preg_match($pattern(996), 'aa')], 'Oracle: "a*" is possessive up to 995 alternatives.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern(995)), 'aa'), 'Oracle: without auto-possession.');

        $this->assertSame(['x*', 'a*'], self::readPossessive($pattern(900)));
        $this->assertSame(['x*', 'a*'], self::readPossessive($pattern(995)));
        $this->assertSame(['x*'], self::readPossessive($pattern(996)));
    }

    /**
     * A comparison the model does not read may end sooner in PCRE2, which
     * then makes fewer: past it the model no longer counts on the bound.
     * "[\w.]*" before "\s" under u is such a comparison, and takes one: PCRE2
     * makes "a*" possessive with 994 alternatives, not with 995, and the
     * model reads it possessive with 994 and gives no proof with 995.
     */
    #[Test]
    public function test_the_comparisons_past_one_not_read_are_not_counted_on(): void
    {
        $pattern = static fn (int $alternatives): string => '/[\w.]*\sx*(?:'.implode('|', array_map(static fn (int $code): string => \sprintf('\x{%X}', $code), range(0x100, 0xFF + $alternatives))).')?a*(?:b)?+a/u';
        $this->assertSame([0, 1], [preg_match($pattern(994), ' aa'), preg_match($pattern(995), ' aa')], 'Oracle: "a*" is possessive up to 994 alternatives.');

        $this->assertSame(['x*', 'a*'], self::readPossessive($pattern(994)));

        try {
            self::readPossessive($pattern(995));
            $this->fail('The pattern is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame(\sprintf('Whether PCRE2 makes the repeat at offset %d possessive is outside the backtracking model', \strlen(strstr($pattern(995), 'a*(?:b)?+a', true) ?: '') - 1), $limit->getMessage());
        }
    }

    /**
     * Under i PCRE2 reads "\p{Lu}" as the cased letters from 10.45, as
     * written before, and the model does not compare it: beside an item it
     * shares a character with, the repeat may be left as written or made
     * possessive, and no proof is given.
     */
    #[Test]
    public function test_a_case_property_under_i_beside_what_it_reads_loses_the_proof(): void
    {
        $cased = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
        $this->assertSame([$cased ? 1 : 0, 1], [preg_match('/^\p{Lu}+$/iu', 'a'), preg_match('/^\p{Lu}+$/iu', 'A')], 'Oracle: under i "\p{Lu}" reads "a" from PCRE2 10.45, "A" on every release.');

        try {
            self::readPossessive('/\p{Lu}+a/iu');
            $this->fail('The pattern is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame('Whether PCRE2 makes the repeat at offset 0 possessive is outside the backtracking model', $limit->getMessage());
        }

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze('/\p{Lu}+a/iu')->proof);
    }

    /**
     * From PCRE2 10.40 the letters of a property name are read in either
     * case: "\P{l}" is "\P{L}", "\p{PC}" is "\p{Pc}", and a repeat beside
     * one is made possessive, or left as written, as beside the name the
     * tables spell. A repeat made possessive matches nowhere in the subject,
     * one left as written matches it. The model maps the letters as PCRE2
     * does, A to Z only, whatever the locale of the process.
     *
     * @param list<string> $possessive the repeats the model reads possessive, as written
     */
    #[Test]
    #[DataProvider('providePropertiesNamedInAnotherCase')]
    public function test_a_property_named_in_another_case_is_read_as_the_name_the_tables_spell(string $pattern, string $subject, array $possessive): void
    {
        $this->requiresPcre2('10.40', $pattern);
        $this->assertSame([] === $possessive ? 1 : 0, preg_match($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');

        $this->assertSame($possessive, self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, possessive: list<string>}>
     */
    public static function providePropertiesNamedInAnotherCase(): iterable
    {
        yield 'one general category refused, in either case' => ['pattern' => '/\P{l}+\P{L}/u', 'subject' => '!!', 'possessive' => []];
        yield 'a general category in lower case among the letters and digits' => ['pattern' => '/\p{l}+\p{Xan}/u', 'subject' => 'aa', 'possessive' => []];
        yield 'a particular category in capitals' => ['pattern' => '/\p{PC}+\w/u', 'subject' => '__', 'possessive' => ['\p{PC}+']];
        yield 'a particular category in lower case, written loosely' => ['pattern' => '/\p{p_c}+\w/u', 'subject' => '__', 'possessive' => ['\p{p_c}+']];
        yield 'a particular category in capitals among the letters and digits' => ['pattern' => '/\p{LU}+\p{Xan}/u', 'subject' => 'AA', 'possessive' => []];
        yield 'the letters and digits in capitals' => ['pattern' => '/\P{L&}+\p{XAN}/u', 'subject' => '11', 'possessive' => ['\P{L&}+']];
    }

    /**
     * From PCRE2 10.40 the ASCII spaces in a property name are skipped as
     * the space is: "\P{L\t}" is "\P{L}", and a repeat beside one is made
     * possessive, or left as written, as beside the name the tables spell.
     *
     * @param list<string> $possessive the repeats the model reads possessive, as written
     */
    #[Test]
    #[DataProvider('providePropertiesNamedWithWhiteSpace')]
    public function test_a_property_named_with_white_space_is_read_as_the_name_the_tables_spell(string $pattern, string $subject, array $possessive): void
    {
        $this->requiresPcre2('10.40', $pattern);
        $this->assertSame([] === $possessive ? 1 : 0, preg_match($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');

        $this->assertSame($possessive, self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, possessive: list<string>}>
     */
    public static function providePropertiesNamedWithWhiteSpace(): iterable
    {
        yield 'one general category refused, with a tab and without' => ['pattern' => "/\\P{L\t}+\\P{L}/u", 'subject' => '!!', 'possessive' => []];
        yield 'a particular category with a tab among the word characters' => ['pattern' => "/\\p{P\tc}+\\w/u", 'subject' => '__', 'possessive' => ["\\p{P\tc}+"]];
    }

    /**
     * Under i a case property named with white space is the one the tables
     * spell, which PCRE2 reads as the cased letters from 10.45: the model
     * does not compare it either, and beside a letter it reads on every
     * release no proof is given.
     */
    #[Test]
    #[DataProvider('provideCasePropertiesNamedWithWhiteSpace')]
    public function test_a_case_property_named_with_white_space_under_i_loses_the_proof(string $property, string $letter, string $otherCase): void
    {
        $this->requiresPcre2('10.40', $property);
        $cased = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
        $alone = '/^'.$property.'+$/iu';
        $this->assertSame([$cased ? 1 : 0, 1], [preg_match($alone, $otherCase), preg_match($alone, $letter)], 'Oracle: under i '.$property.' reads "'.$otherCase.'" from PCRE2 10.45, "'.$letter.'" on every release.');

        $pattern = '/'.$property.'+'.$letter.'/iu';

        try {
            self::readPossessive($pattern);
            $this->fail($pattern.' is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame('Whether PCRE2 makes the repeat at offset 0 possessive is outside the backtracking model', $limit->getMessage());
        }

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze($pattern)->proof, $pattern);
    }

    /**
     * @return iterable<string, array{property: string, letter: string, otherCase: string}>
     */
    public static function provideCasePropertiesNamedWithWhiteSpace(): iterable
    {
        yield 'capitals, with a tab' => ['property' => "\\p{L\tu}", 'letter' => 'A', 'otherCase' => 'a'];
        yield 'small letters, with a line feed' => ['property' => "\\p{L\nl}", 'letter' => 'a', 'otherCase' => 'A'];
        yield 'title case, with a carriage return' => ['property' => "\\p{\rLt}", 'letter' => "\u{1C5}", 'otherCase' => 'a'];
    }

    /**
     * From PCRE2 10.45 a "^" after the characters a property name skips
     * refuses the property, as a "^" first does: "\p{_^L}" is "\P{L}", and
     * "\P{_^L}" is "\p{L}". Before 10.45 PCRE2 refuses the spelling.
     *
     * @param list<string> $possessive the repeats the model reads possessive, as written
     */
    #[Test]
    #[DataProvider('providePropertiesRefusedAfterSkippedCharacters')]
    public function test_a_property_refused_after_skipped_characters_is_read_as_the_name_the_tables_spell(string $pattern, string $subject, array $possessive): void
    {
        $this->requiresPcre2('10.45', $pattern);
        $this->assertSame([] === $possessive ? 1 : 0, preg_match($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');

        $this->assertSame($possessive, self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, possessive: list<string>}>
     */
    public static function providePropertiesRefusedAfterSkippedCharacters(): iterable
    {
        yield 'a particular category refused after an underscore, beside another' => ['pattern' => '/\p{_^Lu}+\p{Ll}/u', 'subject' => 'aa', 'possessive' => []];
        yield 'after a hyphen' => ['pattern' => '/\p{-^Lu}+\p{Ll}/u', 'subject' => 'aa', 'possessive' => []];
        yield 'refused by "\P" and after an underscore' => ['pattern' => '/\P{_^L}+\P{N}/u', 'subject' => 'aa', 'possessive' => []];
    }

    /**
     * Under i "\p{LU}" is the "\p{Lu}" PCRE2 reads as the cased letters from
     * 10.45, whatever the case of its letters: the model does not compare it
     * either, and no proof is given.
     */
    #[Test]
    public function test_a_case_property_named_in_capitals_under_i_loses_the_proof(): void
    {
        $this->requiresPcre2('10.40', '/\p{LU}+a/iu');
        $cased = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
        foreach (['/^\p{Lu}+$/iu', '/^\p{LU}+$/iu'] as $property) {
            $this->assertSame([$cased ? 1 : 0, 1], [preg_match($property, 'a'), preg_match($property, 'A')], 'Oracle: under i '.$property.' reads "a" from PCRE2 10.45, "A" on every release.');
        }

        try {
            self::readPossessive('/\p{LU}+a/iu');
            $this->fail('The pattern is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame('Whether PCRE2 makes the repeat at offset 0 possessive is outside the backtracking model', $limit->getMessage());
        }

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze('/\p{LU}+a/iu')->proof);
    }

    /**
     * A case property written loosely, as "\p{L_u}", "\p{ Ll }" or
     * "\p{l-t}", is the one the tables spell, and the model reads it so.
     * From PCRE2 10.45 two of them read the cased letters under i: PCRE2
     * leaves the repeat as written, which matches the subject a repeat made
     * possessive would read whole, and the model, which does not compare
     * them, gives no proof. Before 10.45 they read no letter in common, and
     * the repeat matches as written whatever PCRE2 makes of it.
     */
    #[Test]
    #[DataProvider('provideCasePropertiesWrittenLoosely')]
    public function test_a_case_property_written_loosely_under_i_is_read_as_the_name_the_tables_spell(string $pattern, string $subject): void
    {
        $this->requiresPcre2('10.40', $pattern);
        $cased = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
        $this->assertSame($cased ? [1, 1] : [0, 0], [preg_match($pattern, $subject), preg_match(self::withoutAutoPossession($pattern), $subject)], 'Oracle: '.$pattern.' matches "'.$subject.'" from PCRE2 10.45, as without auto-possession.');

        if (!$cased) {
            $this->assertSame([], self::readPossessive($pattern), $pattern);

            return;
        }

        try {
            self::readPossessive($pattern);
            $this->fail($pattern.' is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame('Whether PCRE2 makes the repeat at offset 0 possessive is outside the backtracking model', $limit->getMessage());
        }

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze($pattern)->proof, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideCasePropertiesWrittenLoosely(): iterable
    {
        yield 'capitals before small letters, with underscores' => ['pattern' => '/\p{L_u}+\p{L_l}/iu', 'subject' => 'AA'];
        yield 'capitals before small letters, with spaces' => ['pattern' => '/\p{ Lu }+\p{ Ll }/iu', 'subject' => 'AA'];
        yield 'capitals before small letters, in lower case with hyphens' => ['pattern' => '/\p{l-u}+\p{l-l}/iu', 'subject' => 'AA'];
        yield 'title case before capitals' => ['pattern' => '/\p{L_t}+\p{L_u}/iu', 'subject' => 'aa'];
    }

    /**
     * Two case properties refused and written loosely both read the digits:
     * PCRE2 makes the repeat possessive before 10.45, where the tables name
     * the two apart, and leaves it as written from 10.45, where under i both
     * refuse the cased letters. The model does not compare them, and gives
     * no proof on any release.
     */
    #[Test]
    public function test_two_case_properties_refused_and_written_loosely_under_i_lose_the_proof(): void
    {
        $this->requiresPcre2('10.40', '/\P{L_u}+\P{L_l}/iu');
        $cased = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
        $this->assertSame([$cased ? 1 : 0, 1], [preg_match('/\P{L_u}+\P{L_l}/iu', '11'), preg_match('/(*NO_AUTO_POSSESS)\P{L_u}+\P{L_l}/iu', '11')], 'Oracle: PCRE2 makes "\P{L_u}+" possessive before 10.45 only.');

        try {
            self::readPossessive('/\P{L_u}+\P{L_l}/iu');
            $this->fail('The pattern is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame('Whether PCRE2 makes the repeat at offset 0 possessive is outside the backtracking model', $limit->getMessage());
        }

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze('/\P{L_u}+\P{L_l}/iu')->proof);
    }

    /**
     * A group allowed no round is compiled once, and skipped: PCRE2 compares
     * a repeat of a varying count in it, and the model names its class, but
     * it compares a possessive one with nothing, and a class of an exact
     * count for the number of comparisons alone: the model asks the engine
     * for the class of neither. Under iu asking for a class scans the
     * Unicode range, which a budget of a thousand steps does not cover.
     */
    #[Test]
    #[DataProvider('provideRepeatsInAGroupAllowedNoRound')]
    public function test_only_a_compared_repeat_in_a_group_allowed_no_round_has_its_class_read(string $pattern, RedosProof $proof): void
    {
        $this->assertSame([1, 0], [preg_match($pattern, ''), preg_match($pattern, 'ab')], 'Oracle: '.$pattern.' reads nothing.');

        $this->assertSame($proof, (new RedosAnalyzer(options: new RedosOptions(maxSteps: 1_000)))->analyze($pattern)->proof, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, proof: RedosProof}>
     */
    public static function provideRepeatsInAGroupAllowedNoRound(): iterable
    {
        yield 'an exact count' => ['pattern' => '/^(?:[a-z]{2}){0}$/iu', 'proof' => RedosProof::Proven];
        yield 'an exact count, possessive' => ['pattern' => '/^(?:[a-z]{2}+){0}$/iu', 'proof' => RedosProof::Proven];
        yield 'a possessive repeat' => ['pattern' => '/^(?:[a-z]++){0}$/iu', 'proof' => RedosProof::Proven];
        yield 'a varying count, which PCRE2 compares' => ['pattern' => '/^(?:[a-z]+){0}$/iu', 'proof' => RedosProof::BudgetExceeded];
    }

    /**
     * The end a comparison reads beside a repeat stands before a line feed:
     * under another newline convention, where "\S" may hold the newline
     * and PCRE2 still makes "\S+" possessive before "$", an end that reads
     * a newline is outside the model.
     */
    #[Test]
    public function test_an_end_under_another_newline_convention_is_outside_the_model(): void
    {
        $this->assertSame([0, 1], [preg_match('/(*ANY)^\S+$/m', "ab\x85 "), preg_match('/(*NO_AUTO_POSSESS)(*ANY)^\S+$/m', "ab\x85 ")], 'Oracle: "\S+" is possessive before the end of a line.');

        try {
            self::readPossessive('/(*ANY)^\S+$/m');
            $this->fail('The pattern is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame('The anchor $ under (*ANY) is outside the backtracking model', $limit->getMessage());
        }
    }

    /**
     * PCRE2 bounds the comparisons it starts, not how far each reads: a run
     * of different optional characters is compared each with all those after
     * it. The model reads 50,000 items at most, and a longer run is outside
     * it.
     */
    #[Test]
    public function test_comparisons_reading_too_far_lose_the_proof(): void
    {
        $run = static fn (int $length): string => '/'.implode('', array_map(static fn (int $code): string => \sprintf('\x{%X}?', $code), range(0x100, 0xFF + $length))).'/u';
        $this->assertSame(1, preg_match($run(317), "\u{100}"), 'Oracle: the run compiles.');

        $this->assertSame([], self::readPossessive($run(316)));

        try {
            self::readPossessive($run(317));
            $this->fail('The run is read.');
        } catch (ModelLimitException $limit) {
            $this->assertSame('Whether PCRE2 makes the repeats of so long a pattern possessive is outside the backtracking model', $limit->getMessage());
        }
    }

    /**
     * From PCRE2 10.43 "\w" under u reads the marks and the connectors,
     * which the comparison of "\w" with a category, or with a character,
     * still leaves out: "\w+" is made possessive before "\pM", and so is a
     * run of U+0301 before "\w". Before 10.43 "\w" reads none of them, and
     * the repeat made possessive gives nothing back that the next item
     * could read: the pattern matches as without auto-possession, nowhere
     * in a run of marks.
     *
     * @param int $matchedBefore what the pattern matches before 10.43, with or without auto-possession
     */
    #[Test]
    #[DataProvider('provideWordCharactersBesideAMark')]
    public function test_word_characters_beside_a_mark_follow_the_release(string $pattern, string $subject, string $repeat, int $matchedBefore): void
    {
        $marks = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);
        $this->assertSame($marks ? 1 : $matchedBefore, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' without auto-possession.');
        $this->assertSame($marks ? 0 : $matchedBefore, preg_match($pattern, $subject), 'Oracle: '.$pattern);

        $this->assertSame($marks ? [$repeat] : [], self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, repeat: string, matchedBefore: int}>
     */
    public static function provideWordCharactersBesideAMark(): iterable
    {
        yield 'word characters before a mark' => ['pattern' => '/\w+\pM/u', 'subject' => "a\u{301}\u{301}", 'repeat' => '\w+', 'matchedBefore' => 1];
        yield 'word characters before a nonspacing mark' => ['pattern' => '/\w+\p{Mn}/u', 'subject' => "a\u{301}\u{301}", 'repeat' => '\w+', 'matchedBefore' => 1];
        yield 'nonspacing marks before word characters' => ['pattern' => '/\p{Mn}+\w/u', 'subject' => "\u{301}\u{301}", 'repeat' => '\p{Mn}+', 'matchedBefore' => 0];
        yield 'a mark written alone before word characters' => ['pattern' => '/\x{301}+\w/u', 'subject' => "\u{301}\u{301}", 'repeat' => '\x{301}+', 'matchedBefore' => 0];
    }

    /**
     * Two refused properties of one kind that differ, "\P{L}" and "\P{N}",
     * are found apart up to PCRE2 10.49, which makes a repeat of the first
     * possessive before the second, and share a character from 10.50, which
     * leaves it as written (PCRE2#1112): "/\P{L}+\P{N}/u" finds nothing in
     * "!!" on 10.49, "!!" on 10.50. The model reads the repeat as the
     * release judged does, the running one where none is named. A name
     * spelled in lower case or with white space is read from 10.40, a "^"
     * after the characters skipped from 10.45.
     */
    #[Test]
    #[DataProvider('provideRefusedPropertiesOfOneKind')]
    public function test_a_repeat_of_a_refused_property_before_another_of_its_kind_is_read_as_the_release_judged_compares_them(string $pattern, string $subject, string $repeat): void
    {
        $this->requiresPcre2For($pattern, [
            '10.40' => ['/\P{l}+\P{n}/u', "/\\P{L\t}+\\P{N}/u", "/\\P{L\n}+\\P{N}/u", "/\\P{L\v}+\\P{N}/u", "/\\P{L\f}+\\P{N}/u", "/\\P{L\r}+\\P{N}/u"],
            '10.45' => ['/\p{_^L}+\P{N}/u', '/\p{ _^L}+\P{N}/u', "/\\p{_\t^L}+\\P{N}/u"],
        ]);
        $apart = !PcreTarget::runtime()->supports(PcreFeature::RefusedPropertiesOfOneKindShareACharacter);
        $this->assertSame($apart ? 0 : 1, preg_match($pattern, $subject), 'Oracle: '.$pattern.' on the running PCRE2.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');

        $this->assertSame($apart ? [$repeat] : [], self::readPossessive($pattern), $pattern);
        $this->assertSame([$repeat], self::readPossessive($pattern, new PcreTarget(80400, '10.49')), $pattern.', judged for PCRE2 10.49');
        $this->assertSame([], self::readPossessive($pattern, new PcreTarget(80400, '10.50')), $pattern.', judged for PCRE2 10.50');
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, repeat: string}>
     */
    public static function provideRefusedPropertiesOfOneKind(): iterable
    {
        yield 'two categories refused' => ['pattern' => '/\P{L}+\P{N}/u', 'subject' => '!!', 'repeat' => '\P{L}+'];
        yield 'a property refused by its name' => ['pattern' => '/\p{^L}+\P{N}/u', 'subject' => '!!', 'repeat' => '\p{^L}+'];
        yield 'two particular categories refused' => ['pattern' => '/\P{Lu}+\P{Ll}/u', 'subject' => 'a1', 'repeat' => '\P{Lu}+'];
        yield 'two general categories refused, in lower case' => ['pattern' => '/\P{l}+\P{n}/u', 'subject' => '!!', 'repeat' => '\P{l}+'];
        yield 'two general categories refused, one with a tab' => ['pattern' => "/\\P{L\t}+\\P{N}/u", 'subject' => '!!', 'repeat' => "\\P{L\t}+"];
        yield 'with a line feed' => ['pattern' => "/\\P{L\n}+\\P{N}/u", 'subject' => '!!', 'repeat' => "\\P{L\n}+"];
        yield 'with a vertical tab' => ['pattern' => "/\\P{L\v}+\\P{N}/u", 'subject' => '!!', 'repeat' => "\\P{L\v}+"];
        yield 'with a form feed' => ['pattern' => "/\\P{L\f}+\\P{N}/u", 'subject' => '!!', 'repeat' => "\\P{L\f}+"];
        yield 'with a carriage return' => ['pattern' => "/\\P{L\r}+\\P{N}/u", 'subject' => '!!', 'repeat' => "\\P{L\r}+"];
        yield 'a general category refused after an underscore, beside another refused' => ['pattern' => '/\p{_^L}+\P{N}/u', 'subject' => '!!', 'repeat' => '\p{_^L}+'];
        yield 'after a space and an underscore' => ['pattern' => '/\p{ _^L}+\P{N}/u', 'subject' => '!!', 'repeat' => '\p{ _^L}+'];
        yield 'after an underscore and a tab' => ['pattern' => "/\\p{_\t^L}+\\P{N}/u", 'subject' => '!!', 'repeat' => "\\p{_\t^L}+"];
    }

    private static function withoutAutoPossession(string $pattern): string
    {
        return $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
    }

    /**
     * The repeats the model reads possessive where the pattern writes them
     * greedy, as written, judged for the target, or for the running engine.
     *
     * @throws ModelLimitException
     *
     * @return list<string>
     */
    private static function readPossessive(string $pattern, ?PcreTarget $target = null): array
    {
        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $pnfa = (new PnfaBuilder($regex, new Budget(250_000, 2_000), 16, $target))->build()[0];
        $repeats = [];
        foreach ($pnfa->madePossessive as $start => $end) {
            $repeats[] = substr((string) $regex->source, $start, $end - $start);
        }

        return $repeats;
    }
}
