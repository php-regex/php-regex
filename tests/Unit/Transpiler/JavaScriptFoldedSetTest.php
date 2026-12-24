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
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function provideSetsOfOneCase(): iterable
    {
        yield 'the uppercase characters' => ['\p{Uppercase}', 'iu', 'a', 0];
        yield 'the lowercase characters' => ['\p{Lowercase}', 'iu', 'A', 0];
        yield 'all but the lowercase characters' => ['\P{Lowercase}', 'iu', 'a', 0];
        yield 'ASCII, without the long s' => ['\p{ASCII}', 'iu', "\u{17F}", 0];
        yield 'ASCII as a POSIX class' => ['[[:ascii:]]', 'iu', "\u{212A}", 0];
        yield 'the uppercase characters in a class' => ['[\p{Uppercase}1]', 'iu', 'a', 0];
        yield 'all but the uppercase characters and a digit' => ['[^\p{Uppercase}1]', 'iu', 'a', 1];
        yield 'the uppercase characters without u, which JavaScript needs to name them' => ['\p{Uppercase}', 'i', 'a', 0];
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
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function provideSetsThatSplitACharacter(): iterable
    {
        $iota = ["\u{345}", "\u{399}", "\u{3B9}", "\u{1FBE}"];
        $mu = ["\u{B5}", "\u{39C}", "\u{3BC}"];
        yield 'the letters, without the iota below' => ['\p{L}', '\p{L}', 'U+0345, U+0399, U+03B9 and U+1FBE', $iota];
        yield 'all but the letters' => ['\P{L}', '\P{L}', 'U+0345, U+0399, U+03B9 and U+1FBE', $iota];
        yield 'the letters as a POSIX class' => ['[[:alpha:]]', '[\p{L}]', 'U+0345, U+0399, U+03B9 and U+1FBE', $iota];
        yield 'the letters and the digits in a negated class' => ['[^[:alnum:]_]', '[^\p{L}\p{N}_]', 'U+0345, U+0399, U+03B9 and U+1FBE', $iota];
        yield 'the combining marks' => ['\p{Mn}', '\p{Mn}', 'U+0345, U+0399, U+03B9 and U+1FBE', $iota];
        yield 'the micro sign, of no script' => ['\p{Greek}', '\p{Script_Extensions=Greek}', 'U+00B5, U+039C and U+03BC', $mu];
        yield 'two scripts apart' => ['[\p{Common}\P{L}]', '[\p{Script=Common}\P{L}]', 'U+00B5, U+0345, U+0399, U+039C and 3 more', [...$iota, ...$mu]];
    }

    /**
     * "\w" takes the combining marks, the iota below among them, from PCRE2
     * 10.43.
     */
    #[Test]
    public function test_a_word_character_is_warned_of_where_it_leaves_out_the_marks(): void
    {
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

    #[Test]
    #[DataProvider('provideSetsOfEveryCase')]
    public function test_a_set_that_holds_every_case_goes_without_a_word(string $pattern): void
    {
        $this->requiresCompile($pattern);

        $this->assertSame([], array_values(array_filter(
            Regex::create()->transpile($pattern, 'javascript')->warnings,
            static fn (string $warning): bool => str_contains($warning, 'folds the case'),
        )));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSetsOfEveryCase(): iterable
    {
        yield 'the numbers' => ['/\p{N}+/iu'];
        yield 'the digits and the spaces' => ['/\d\s\D\S/iu'];
        yield 'the punctuation' => ['/[\p{P}a-z]/iu'];
        yield 'a script' => ['/\p{Latin}\p{Han}\p{Cyrillic}/iu'];
        yield 'the letters and the marks' => ['/[\p{L}\p{M}]/iu'];
        yield 'the letters where the case counts' => ['/\p{L}/u'];
        yield 'letters alone' => ['/[a-zµ]k/iu'];
    }
}
