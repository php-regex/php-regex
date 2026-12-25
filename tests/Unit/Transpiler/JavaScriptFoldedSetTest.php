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

use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\JavaScript\CaseFolding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under /iu PCRE folds a letter and a range, and reads what a property holds
 * as it is; JavaScript folds that too, so "\p{Uppercase}" takes "a" there.
 * Each verdict on the JavaScript side was read from Node.js 24.
 */
final class JavaScriptFoldedSetTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * @param string $apart a letter JavaScript reads otherwise than PCRE
     */
    #[Test]
    #[DataProvider('provideSetsOfOneCase')]
    public function test_a_set_that_holds_one_case_of_a_letter_is_refused(string $set, string $flags, string $apart, int $verdict): void
    {
        $pattern = '/^'.$set.'$/'.$flags;
        $this->requiresCompile($pattern);
        $this->assertSame($verdict, preg_match($pattern, $apart));

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Under /i and u JavaScript folds the case of what "'.$set.'" holds, where PCRE does not: leave out i, and write both cases where they matter.');

        Regex::create()->transpile($pattern, 'javascript');
    }

    /**
     * @return iterable<string, array{set: string, flags: string, apart: string, verdict: int}>
     */
    public static function provideSetsOfOneCase(): iterable
    {
        yield 'the uppercase characters' => ['set' => '\p{Uppercase}', 'flags' => 'iu', 'apart' => 'a', 'verdict' => 0];
        yield 'the lowercase characters' => ['set' => '\p{Lowercase}', 'flags' => 'iu', 'apart' => 'A', 'verdict' => 0];
        yield 'all but the lowercase characters' => ['set' => '\P{Lowercase}', 'flags' => 'iu', 'apart' => 'a', 'verdict' => 0];
        yield 'ASCII, without the long s' => ['set' => '\p{ASCII}', 'flags' => 'iu', 'apart' => "\u{17F}", 'verdict' => 0];
        yield 'ASCII as a POSIX class' => ['set' => '[[:ascii:]]', 'flags' => 'iu', 'apart' => "\u{212A}", 'verdict' => 0];
        yield 'the uppercase characters in a class' => ['set' => '[\p{Uppercase}1]', 'flags' => 'iu', 'apart' => 'a', 'verdict' => 0];
        yield 'all but the uppercase characters and a digit' => ['set' => '[^\p{Uppercase}1]', 'flags' => 'iu', 'apart' => 'a', 'verdict' => 1];
        yield 'the uppercase characters without u, which JavaScript needs to name them' => ['set' => '\p{Uppercase}', 'flags' => 'i', 'apart' => 'a', 'verdict' => 0];
    }

    /**
     * Without u the property is written by the bytes PCRE takes for it, and
     * "/i" folds those as it folds any other.
     */
    #[Test]
    #[DataProvider('provideBytesOfOneCase')]
    public function test_a_property_written_by_its_bytes_is_refused_where_they_hold_one_case(string $pattern, string $set, string $apart, int $verdict): void
    {
        $this->requiresCompile($pattern);
        $this->assertSame($verdict, preg_match($pattern, $apart));
        $this->assertSame(1 - $verdict, preg_match($pattern, strtoupper($apart)));

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Under /i JavaScript folds the case of what "'.$set.'" holds, where PCRE does not: leave out i, and write both cases where they matter.');

        Regex::create()->transpile($pattern, 'javascript');
    }

    /**
     * @return iterable<string, array{pattern: string, set: string, apart: string, verdict: int}>
     */
    public static function provideBytesOfOneCase(): iterable
    {
        yield 'all but the lowercase characters, in a class of bytes' => ['pattern' => '/^[^\p{Lowercase}\x80-\xFF]$/i', 'set' => '[^\p{Lowercase}\x80-\xFF]', 'apart' => 'a', 'verdict' => 0];
        yield 'the lowercase characters of ASCII' => ['pattern' => '/^[^\P{Lowercase}\x80-\xFF]$/i', 'set' => '[^\P{Lowercase}\x80-\xFF]', 'apart' => 'a', 'verdict' => 1];
    }

    /**
     * @param list<string> $apart the characters the warning names
     */
    #[Test]
    #[DataProvider('provideSetsThatSplitACharacter')]
    public function test_a_set_that_leaves_out_a_case_past_ascii_is_warned_of(string $set, string $javaScript, string $named, array $apart): void
    {
        // A bare script name is read as its extensions from 10.40.
        $this->requiresPcre2For($set, ['10.40' => ['\p{Greek}']]);
        $pattern = '/^'.$set.'$/iu';
        $verdicts = array_map(static fn (string $character): int|false => preg_match($pattern, $character), $apart);
        $this->assertContains(0, $verdicts);
        $this->assertContains(1, $verdicts);

        $result = Regex::create()->transpile($pattern, 'javascript');

        $this->assertSame('^'.$javaScript.'(?=\n?$)', $result->pattern);
        $this->assertContains('Under /i and u JavaScript folds the case of what "'.$set.'" holds, where PCRE does not: the two may differ on a subject that holds one of '.$named.'.', $result->warnings);
    }

    /**
     * @return iterable<string, array{set: string, javaScript: string, named: string, apart: list<string>}>
     */
    public static function provideSetsThatSplitACharacter(): iterable
    {
        $iota = ["\u{345}", "\u{399}", "\u{3B9}", "\u{1FBE}"];
        $mu = ["\u{B5}", "\u{39C}", "\u{3BC}"];
        yield 'the letters, without the iota below' => ['set' => '\p{L}', 'javaScript' => '\p{L}', 'named' => 'U+0345, U+0399, U+03B9 and U+1FBE', 'apart' => $iota];
        yield 'all but the letters' => ['set' => '\P{L}', 'javaScript' => '\P{L}', 'named' => 'U+0345, U+0399, U+03B9 and U+1FBE', 'apart' => $iota];
        yield 'the letters as a POSIX class' => ['set' => '[[:alpha:]]', 'javaScript' => '[\p{L}]', 'named' => 'U+0345, U+0399, U+03B9 and U+1FBE', 'apart' => $iota];
        yield 'the letters and the digits in a negated class' => ['set' => '[^[:alnum:]_]', 'javaScript' => '[^\p{L}\p{N}_]', 'named' => 'U+0345, U+0399, U+03B9 and U+1FBE', 'apart' => $iota];
        yield 'the combining marks' => ['set' => '\p{Mn}', 'javaScript' => '\p{Mn}', 'named' => 'U+0345, U+0399, U+03B9 and U+1FBE', 'apart' => $iota];
        yield 'the micro sign, of no script' => ['set' => '\p{Greek}', 'javaScript' => '\p{Script_Extensions=Greek}', 'named' => 'U+00B5, U+039C and U+03BC', 'apart' => $mu];
        yield 'two scripts apart' => ['set' => '[\p{Common}\P{L}]', 'javaScript' => '[\p{Script=Common}\P{L}]', 'named' => 'U+00B5, U+0345, U+0399, U+039C and 3 more', 'apart' => [...$iota, ...$mu]];
    }

    /**
     * "\w" takes the combining marks, the iota below among them, from PCRE2
     * 10.43.
     */
    #[Test]
    public function test_a_word_character_is_warned_of_where_it_leaves_out_the_marks(): void
    {
        $marks = PcreTarget::runtime()->pcreAtLeast('10.43') ? 1 : 0;
        $this->assertSame([$marks, $marks], [preg_match('/^\w$/iu', "\u{345}"), preg_match('/^.\b$/iu', "\u{345}")], 'Oracle: the iota below is a word character from 10.43.');
        $this->assertSame([1, 1], [preg_match('/^\w$/iu', "\u{399}"), preg_match('/^.\b$/iu', "\u{399}")]);

        $warned = [];
        foreach (['10.42', '10.44'] as $release) {
            foreach (['\w', '\b'] as $word) {
                $warnings = Regex::create(['cache' => null, 'pcre_version' => $release])->transpile('/'.$word.'x/iu', 'javascript')->warnings;
                $warned[$release][$word] = \in_array('Under /i and u JavaScript folds the case of what "'.$word.'" holds, where PCRE does not: the two may differ on a subject that holds one of U+0345, U+0399, U+03B9 and U+1FBE.', $warnings, true);
            }
        }

        $this->assertSame(['10.42' => ['\w' => true, '\b' => true], '10.44' => ['\w' => false, '\b' => false]], $warned);
    }

    /**
     * PHP and the PCRE2 it runs may follow two versions of Unicode: PHP 8.4
     * pairs U+0264 with U+A7CB, a character PCRE2 10.44 does not have yet,
     * and "\p{L}" leaves out no case of the first there.
     */
    #[Test]
    public function test_a_character_pcre_does_not_have_yet_is_no_case_of_another(): void
    {
        $letters = CharSet::fromRanges([[0x4B, 0x4B], [0x6B, 0x6B]]);

        $this->assertSame([[0x4B, 0x4B], [0x6B, 0x6B], [0x212A, 0x212A]], (new CaseFolding(CharSet::empty()))->splitBy($letters)->ranges);
        $this->assertSame([], (new CaseFolding(CharSet::single(0x212A)))->splitBy($letters)->ranges);
        $this->assertSame([], (new CaseFolding(CharSet::single(0x4B)))->splitBy($letters->union(CharSet::single(0x212A)))->ranges);
    }

    /**
     * The engine matches each case of the character, as JavaScript does
     * with the folding it adds: nothing is left to warn of.
     *
     * @param list<string> $cases the cases of one character, where one is asked about
     */
    #[Test]
    #[DataProvider('provideSetsOfEveryCase')]
    public function test_a_set_that_holds_every_case_goes_without_a_word(string $pattern, array $cases, int $matched): void
    {
        $this->requiresCompile($pattern);
        $this->assertSame(array_fill(0, \count($cases), $matched), array_map(static fn (string $case): int|false => preg_match($pattern, $case), $cases));

        $this->assertSame([], array_values(array_filter(
            Regex::create()->transpile($pattern, 'javascript')->warnings,
            static fn (string $warning): bool => str_contains($warning, 'folds the case'),
        )));
    }

    /**
     * @return iterable<string, array{pattern: string, cases: list<string>, matched: int}>
     */
    public static function provideSetsOfEveryCase(): iterable
    {
        yield 'the numbers, two of which are a Roman numeral in both cases' => ['pattern' => '/^\p{N}+$/iu', 'cases' => ["\u{2160}", "\u{2170}"], 'matched' => 1];
        yield 'the digits and the spaces, neither of which has a case' => ['pattern' => '/^(?:\d|\s)$/iu', 'cases' => ['k', 'K', "\u{212A}"], 'matched' => 0];
        yield 'all but the digits, all but the spaces' => ['pattern' => '/^\D\S$/iu', 'cases' => ['kk', 'KK', "\u{212A}\u{212A}"], 'matched' => 1];
        yield 'the punctuation, beside letters' => ['pattern' => '/^[\p{P}a-z]$/iu', 'cases' => ['k', 'K', "\u{212A}"], 'matched' => 1];
        yield 'a script' => ['pattern' => '/^(?:\p{Latin}|\p{Han}|\p{Cyrillic})$/iu', 'cases' => ['s', 'S', "\u{17F}"], 'matched' => 1];
        yield 'the letters and the marks' => ['pattern' => '/^[\p{L}\p{M}]$/iu', 'cases' => ["\u{345}", "\u{399}", "\u{3B9}", "\u{1FBE}"], 'matched' => 1];
        yield 'letters alone' => ['pattern' => '/^[a-zµ]k$/iu', 'cases' => ["\u{B5}k", "\u{39C}K", "\u{3BC}\u{212A}"], 'matched' => 1];
    }

    /**
     * Where the case counts, "\p{L}" takes one case of a character and
     * leaves out another, and JavaScript reads it so: it folds nothing.
     */
    #[Test]
    public function test_a_set_that_leaves_out_a_case_goes_without_a_word_where_the_case_counts(): void
    {
        $this->assertSame([0, 1], [preg_match('/^\p{L}$/u', "\u{345}"), preg_match('/^\p{L}$/u', "\u{3B9}")]);

        $this->assertSame([], Regex::create()->transpile('/^\p{L}$/u', 'javascript')->warnings);
    }

    /**
     * What JavaScript folds of a set is read once, however often the
     * pattern writes the set: nine hundred and sixty of them take some five
     * times as long as one, most of it to read and to print them, where
     * walking the folding table for each took two hundred and more. The
     * limit is eight times the first: on a busy machine one of the readings
     * may take twice its time.
     */
    #[Test]
    #[DataProvider('provideSetsReadUnderIu')]
    public function test_a_set_written_again_is_not_folded_again(string $set, string $subject): void
    {
        $this->assertSame(1, preg_match('/^'.$set.'/iu', $subject));

        $regex = Regex::create(['cache' => null]);
        $once = '/'.$set.'/iu';
        $often = '/'.str_repeat($set, 960).'/iu';
        $seconds = CpuClock::leastInTurn([
            'once' => static function () use ($regex, $once): void {
                $regex->transpile($once, 'javascript');
            },
            'often' => static function () use ($regex, $often): void {
                $regex->transpile($often, 'javascript');
            },
        ]);

        $this->assertLessThan(40 * $seconds['once'], $seconds['often'], \sprintf('%.4f s for one, %.4f s for 960', $seconds['once'], $seconds['often']));
    }

    /**
     * @return iterable<string, array{set: string, subject: string}>
     */
    public static function provideSetsReadUnderIu(): iterable
    {
        yield 'a word character' => ['set' => '\w', 'subject' => 'a'];
        yield 'a word boundary' => ['set' => '\b', 'subject' => 'a'];
        yield 'a property' => ['set' => '\p{L}', 'subject' => 'a'];
        yield 'a POSIX class' => ['set' => '[[:alpha:]]', 'subject' => 'a'];
    }
}
