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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Validation\OtherCases;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The i flag of a pattern is useless where it changes the case of nothing
 * the pattern matches: a class that holds the other case of every byte it
 * holds, "[aA]", and a character whose case an inline option decides, off
 * in "(?-i)a", on again in "(?i)a". An option set in an alternative holds
 * for the alternatives after it, up to the end of the group around them.
 *
 * Engine: PHP 8.4.28 / PCRE2 10.49 on macOS, with the JIT and without it:
 * of the 256 bytes, "/[aA]/i" matches "a" and "A", as "/[aA]/" does; of
 * the 256 bytes and their 65,536 pairs, "/(?-i)a|b/i" matches the strings
 * "/(?-i)a|b/" matches, and "/(?:(?-i)a|b)c/i" matches "bC" besides.
 * "/(*UCP)[\xC9\xE9]/i", "/(*UCP)[\xC0-\xFE]/i" and "/(*UCP)[\xC5\xE5]/i"
 * match the bytes they match without i on 10.34, 10.35 and 10.39 too
 * (php:7.4.10, php:8.0 and php:8.1), with the JIT and without it.
 */
final class UselessIFlagOfClassesAndInlineOptionsTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    private const ID = 'regex.lint.flag.useless.i';

    private const LATIN1 = 'fr_FR.ISO8859-1';

    private const TURKISH = 'tr_TR.ISO8859-9';

    private const UNSETTLED = 'xx_XX.GIVEN_UNSETTLED';

    /**
     * The rows verified against a newer release than the floor: \p{Lu}
     * reads as \p{Lc} under i from 10.45, as written before.
     */
    private const RELEASES = [
        '10.45' => ['/[aA\p{Lu}]/i', '/\p{Lu}/i'],
    ];

    private static ?string $everyCharacter = null;

    /**
     * @param bool $useless what the engine says: no byte answers otherwise without i
     */
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_flag_i_is_called_useless_where_a_class_holds_every_other_case(string $pattern, string $locale, bool $useless): void
    {
        $this->requiresCompile($pattern);
        $this->requiresPcre2For($pattern, self::RELEASES);
        if (CharacterTables::BUILT_IN !== $locale) {
            $this->requiresLocale($locale, $pattern);
        }

        // Oracle: every byte once, under the row's locale; i is useless
        // where no byte answers otherwise without it.
        $differs = new \ArrayObject();
        $without = (string) preg_replace('/i([a-z]*)$/', '$1', $pattern);
        CharacterTables::under($locale, static function () use ($pattern, $without, $differs): void {
            for ($byte = 0; $byte < 256; $byte++) {
                if (preg_match($pattern, \chr($byte)) !== preg_match($without, \chr($byte))) {
                    $differs[] = \sprintf('%02x', $byte);
                }
            }
        });
        $this->assertSame($useless, [] === $differs->getArrayCopy(), \sprintf('Oracle: %s under %s answers otherwise without i on %s.', addcslashes($pattern, "\200..\377"), $locale, json_encode($differs->getArrayCopy())));

        $this->assertSame($useless, self::reports($pattern, $locale), addcslashes($pattern, "\200..\377").' under '.$locale);
    }

    /**
     * @return iterable<string, array{pattern: string, locale: string, useless: bool}>
     */
    public static function provideClasses(): iterable
    {
        foreach ([
            'a letter and its capital' => ['/[aA]/i', true],
            'a letter and its capital written as escapes' => ['/[\x61\x41]/i', true],
            'a letter and its capital quoted' => ['/[\QaA\E]/i', true],
            'a negated class of a letter and its capital' => ['/[^aA]/i', true],
            'the ASCII letters' => ['/[a-zA-Z]/i', true],
            // "[A-z]" holds "[", "\", "]", "^", "_" and "`" between them.
            'a range from the first capital to the last small letter' => ['/[A-z]/i', true],
            'a range stopping before the last small letter' => ['/[A-y]/i', false],
            'a range starting past the first capital' => ['/[B-z]/i', false],
            'a letter without its capital' => ['/[a]/i', false],
            'a negated class of a letter without its capital' => ['/[^a]/i', false],
            'a letter and its capital with another letter' => ['/[aAb]/i', false],
            // A type matches the same characters with i: its own are read
            // apart from the letters written.
            'a letter and its capital with digits' => ['/[aA\d]/i', true],
            'a letter and its capital with a POSIX class without case' => ['/[aA[:digit:]]/i', true],
            // With i, [:upper:] matches the small letters too, and \p{Lu}.
            'a letter and its capital with the capitals' => ['/[aA[:upper:]]/i', false],
            'a letter and its capital with the capital property' => ['/[aA\p{Lu}]/i', false],
            // Under (*UCP) they read as \p{Lu} and \p{Ll}, which i leaves as
            // written in a class.
            'a letter and its capital with the capitals under (*UCP)' => ['/(*UCP)[aA[:upper:]]/i', true],
            'a letter and its capital with the small letters under (*UCP)' => ['/(*UCP)[aA[:lower:]]/i', true],
            'the small letters under (*UCP)' => ['/(*UCP)[[:lower:]]/i', true],
            'every byte but the capitals under (*UCP)' => ['/(*UCP)[[:^upper:]]/i', true],
            'a Latin-1 letter and its capital with the capitals under (*UCP)' => ['/(*UCP)[\xC9\xE9[:upper:]]/i', true],
            'a letter with the small letters under (*UCP)' => ['/(*UCP)[a[:lower:]]/i', false],
            'the small letters' => ['/[[:lower:]]/i', false],
            'a letter and its capital with the capitals under (*UCP) and the ASCII option of the POSIX classes' => ['/(*UCP)(?aP)[aA[:upper:]]/i', false],
            // A POSIX class stands on its own among the operands of an
            // extended class, from 10.45, and i widens it there too.
            'the capitals as the operand of an extended class' => ['/(?[ [:upper:] ])/i', false],
            'every byte but the small letters as the operand of an extended class' => ['/(?[ [:^lower:] ])/i', false],
            'the complement of the capitals in an extended class' => ['/(?[ ![:upper:] ])/i', false],
            'the letters less the small letters in an extended class' => ['/(?[ [:alpha:] - [:lower:] ])/i', false],
            'the digits or the capitals in an extended class' => ['/(?[ \d + [:upper:] ])/i', false],
            'the capitals or a digit, less the small letters, in an extended class' => ['/(?[ ( [:upper:] + [1] ) - [:lower:] ])/i', false],
            'the capitals in a class of an extended class' => ['/(?[ [[:upper:]] ])/i', false],
            'the digits as the operand of an extended class' => ['/(?[ [:digit:] ])/i', true],
            'the complement of the digits or a letter and its capital in an extended class' => ['/(?[ ![:digit:] + [aA] ])/i', true],
            'the capitals as the operand of an extended class under (*UCP)' => ['/(*UCP)(?[ [:upper:] ])/i', true],
            'the letters less the small letters in an extended class under (*UCP)' => ['/(*UCP)(?[ [:alpha:] - [:lower:] ])/i', true],
            'a letter and its capital with the last byte' => ['/[aA\xFF]/i', true],
            'a letter and its capital with a Latin-1 letter' => ['/[aA\xE9]/i', true],
            'every byte' => ['/[\x00-\xFF]/i', true],
            'a letter and its capital with a range of control characters' => ['/[aA\cA-\cZ]/i', true],
            // Under (*UCP) a byte past ASCII takes the case of the
            // character of the same value, from 10.35.
            'a Latin-1 letter and its capital under (*UCP)' => ['/(*UCP)[\xC9\xE9]/i', true],
            'the Latin-1 letters and two signs under (*UCP)' => ['/(*UCP)[\xC0-\xFE]/i', true],
            'the Latin-1 letters up to the small y with diaeresis under (*UCP)' => ['/(*UCP)[\xC0-\xFF]/i', true],
            'the Latin-1 capitals under (*UCP)' => ['/(*UCP)[\xC0-\xDF]/i', false],
            'the Latin-1 small letters under (*UCP)' => ['/(*UCP)[\xE0-\xFE]/i', false],
            'both runs of Latin-1 letters under (*UCP)' => ['/(*UCP)[\xC0-\xDE\xE0-\xFE]/i', true],
            // The Angstrom sign and the Kelvin sign, in a caseless set with
            // them, are no bytes.
            'the A with ring above and its capital under (*UCP)' => ['/(*UCP)[\xC5\xE5]/i', true],
            'the K and its small letter under (*UCP)' => ['/(*UCP)[kK]/i', true],
            'a range from the first capital to the last small letter under (*UCP)' => ['/(*UCP)[A-z]/i', true],
            // Their other cases, U+039C, U+1E9E and U+0178, are no bytes.
            'a Latin-1 letter and its capital with the micro sign, the sharp s and the small y with diaeresis under (*UCP)' => ['/(*UCP)[\xC9\xE9\xB5\xDF\xFF]/i', true],
            'a negated class of a Latin-1 letter and its capital under (*UCP)' => ['/(*UCP)[^\xC9\xE9]/i', true],
            'a Latin-1 letter and its capital with an ASCII letter under (*UCP)' => ['/(*UCP)[\xC9\xE9a]/i', false],
            'a Latin-1 letter without its capital under (*UCP)' => ['/(*UCP)[\xE9]/i', false],
        ] as $name => [$pattern, $useless]) {
            yield $name => ['pattern' => $pattern, 'locale' => CharacterTables::BUILT_IN, 'useless' => $useless];
        }

        // The Latin-1 tables pair 0xE9 with 0xC9, and every letter but the
        // sharp s and the small y with diaeresis with another.
        yield 'a Latin-1 letter and its capital under Latin-1' => ['pattern' => '/[\xC9\xE9]/i', 'locale' => self::LATIN1, 'useless' => true];
        yield 'the Latin-1 letters and two signs under Latin-1' => ['pattern' => '/[\xC0-\xFE]/i', 'locale' => self::LATIN1, 'useless' => true];
        yield 'a Latin-1 letter without its capital under Latin-1' => ['pattern' => '/[\xE9]/i', 'locale' => self::LATIN1, 'useless' => false];
        // The Turkish tables pair "I" with "i", and 0xFD with "I" alone: a
        // class of 0xFD matches "I" with i, and of "I" matches "i".
        yield 'a capital and the dotless small letter under Turkish' => ['pattern' => '/[I\xFD]/i', 'locale' => self::TURKISH, 'useless' => false];
        // Under (*UCP) a byte past ASCII takes Unicode's case whatever the
        // tables give it, and an ASCII letter keeps "its capital" where the
        // tables give it the one Unicode does.
        yield 'a Latin-1 letter and its capital under (*UCP) and Latin-1' => ['pattern' => '/(*UCP)[\xC9\xE9]/i', 'locale' => self::LATIN1, 'useless' => true];
        yield 'a letter, its capital, a Latin-1 letter and its capital under (*UCP) and Latin-1' => ['pattern' => '/(*UCP)[aA\xC9\xE9]/i', 'locale' => self::LATIN1, 'useless' => true];
        yield 'both runs of Latin-1 letters under (*UCP) and Latin-1' => ['pattern' => '/(*UCP)[\xC0-\xDE\xE0-\xFE]/i', 'locale' => self::LATIN1, 'useless' => true];
        yield 'a Latin-1 letter and its capital with a letter under (*UCP) and Latin-1' => ['pattern' => '/(*UCP)[\xC9\xE9a]/i', 'locale' => self::LATIN1, 'useless' => false];
        yield 'the Y with acute and its small letter under (*UCP) and Turkish' => ['pattern' => '/(*UCP)[\xDD\xFD]/i', 'locale' => self::TURKISH, 'useless' => true];
        // A class of several bytes that holds the other case the tables
        // give each, whatever the interpreter reads of "I", "i" or 0xDD
        // matched alone.
        yield 'both cases of "i" and the Turkish letters under Turkish' => ['pattern' => '/[Ii\xDD\xFD]/i', 'locale' => self::TURKISH, 'useless' => true];
        yield 'both cases of "i" under Turkish' => ['pattern' => '/[Ii]/i', 'locale' => self::TURKISH, 'useless' => true];
        yield 'both cases of "i" and the dotted capital under Turkish' => ['pattern' => '/[Ii\xDD]/i', 'locale' => self::TURKISH, 'useless' => true];
        yield 'both cases of "i" under (*UCP) and Turkish' => ['pattern' => '/(*UCP)[iI]/i', 'locale' => self::TURKISH, 'useless' => true];
        yield 'both cases of "i" and the Turkish letters under (*UCP) and Turkish' => ['pattern' => '/(*UCP)[iI\xDD\xFD]/i', 'locale' => self::TURKISH, 'useless' => true];
        yield 'the Turkish letters without "i" under Turkish' => ['pattern' => '/[\xDD\xFD]/i', 'locale' => self::TURKISH, 'useless' => false];
        yield 'the Y with acute and "i" under (*UCP) and Turkish' => ['pattern' => '/(*UCP)[i\xDD]/i', 'locale' => self::TURKISH, 'useless' => false];
    }

    /**
     * A class of two bytes or more is compiled from the pairs of the tables
     * alone, with i and without it: to the bytes it holds and their other
     * cases, or, where it holds one byte and its other case, to that byte
     * matched caselessly either way. Where it holds the other case of each
     * of its bytes the flag changes nothing, whatever the interpreter reads
     * of a byte matched alone: macOS's tr_TR.ISO8859-9 pairs "I" with "i"
     * but 0xDD with "i" and 0xFD with "I", and its interpreter takes 0xDD
     * for "I" or "i" alone. A class of one byte is compiled as that byte,
     * and keeps the flag there. The tables are given as macOS reads them,
     * which a Linux runner does not.
     *
     * Engine: PHP 8.4.28 / PCRE2 10.49 on macOS, under tr_TR.ISO8859-9,
     * with the JIT and without it: of the 256 bytes, each row reported
     * matches the same with i and without. "/[\xDDi]/i" does too, compiled
     * to 0xDD matched caselessly either way from 10.34, where "/[i\xDD]/i"
     * matches "I" with i alone: the rule keeps both.
     */
    #[Test]
    #[DataProvider('provideClassesOfUnsettledBytes')]
    public function test_flag_i_is_called_useless_where_a_class_of_several_bytes_holds_the_pairs_of_bytes_left_unsettled(string $pattern, bool $reported): void
    {
        $others = [0xDD => 0x69, 0xFD => 0x49];
        $cases = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $cases .= \chr($others[$byte] ?? (Ascii::isAlpha(\chr($byte)) ? $byte ^ 0x20 : $byte));
        }
        CharacterTables::useTables(self::UNSETTLED, $cases, [0x49, 0x69, 0xDD]);

        $this->assertSame($reported, self::reports($pattern, self::UNSETTLED), addcslashes($pattern, "\200..\377"));
    }

    /**
     * @return iterable<string, array{pattern: string, reported: bool}>
     */
    public static function provideClassesOfUnsettledBytes(): iterable
    {
        yield 'both cases of "i" and the Turkish letters' => ['pattern' => '/[Ii\xDD\xFD]/i', 'reported' => true];
        yield 'both cases of "i"' => ['pattern' => '/[Ii]/i', 'reported' => true];
        yield 'both cases of "i" and the dotted capital' => ['pattern' => '/[Ii\xDD]/i', 'reported' => true];
        yield 'a negated class of both cases of "i"' => ['pattern' => '/[^Ii]/i', 'reported' => true];
        yield 'both cases of "i" under (*UCP)' => ['pattern' => '/(*UCP)[iI]/i', 'reported' => true];
        yield 'both cases of "i" and the Turkish letters under (*UCP)' => ['pattern' => '/(*UCP)[iI\xDD\xFD]/i', 'reported' => true];
        yield 'the capital alone' => ['pattern' => '/[I]/i', 'reported' => false];
        yield 'the dotted capital alone' => ['pattern' => '/[\xDD]/i', 'reported' => false];
        yield 'the dotted capital and the small letter it pairs with' => ['pattern' => '/[\xDDi]/i', 'reported' => false];
        yield 'the small letter and the dotted capital' => ['pattern' => '/[i\xDD]/i', 'reported' => false];
        yield 'the Turkish letters without "i"' => ['pattern' => '/[\xDD\xFD]/i', 'reported' => false];
        yield 'the small letter and the dotted capital under (*UCP)' => ['pattern' => '/(*UCP)[i\xDD]/i', 'reported' => false];
    }

    /**
     * Under i, "\p{Lu}", "\p{Ll}" and "\p{Lt}" match every cased letter
     * from PCRE2 10.45, as "\p{Lc}" does, and match as written before it.
     * "\p{Lc}", "\p{L&}", "\p{Upper}" and "\p{Lower}" match as written on
     * every release.
     *
     * Engine, with the JIT and without it, every character under u and
     * every byte without: each row matches the same with i and without on
     * PCRE2 10.39, 10.40, 10.42 and 10.44 (php:8.1 to php:8.4), where
     * "/\p{Lu}/iu" matches 1,831 characters with i and without; on 10.49
     * (PHP 8.4.28, macOS) it matches 4,200 with i and 1,886 without, and
     * "/\p{L&}/iu" 4,200 either way. The oracle runs where the engine
     * stands on the side of 10.45 the row does.
     */
    #[Test]
    #[DataProvider('provideCaseProperties')]
    public function test_flag_i_is_called_useless_on_a_case_property_where_the_release_reads_it_as_written(string $pattern, string $pcre, bool $useless): void
    {
        // PCRE2 10.39 knows no \p{Lc}, \p{Lower} or \p{Upper}: an engine
        // that refuses the pattern has nothing to say of the row.
        if (PcreTarget::runtime()->pcreAtLeast('10.45') === version_compare($pcre, '10.45', '>=') && false !== @preg_match($pattern, '')) {
            $without = substr($pattern, 0, -\strlen(strrchr($pattern, '/') ?: '')).str_replace('i', '', strrchr($pattern, '/') ?: '');
            $subject = str_contains($pattern, '/iu') ? self::everyCharacter() : implode('', array_map(\chr(...), range(0, 255)));
            $this->assertSame($useless, preg_match_all($pattern, $subject) === preg_match_all($without, $subject), \sprintf('Oracle: %s matches otherwise than %s.', $pattern, $without));
        }

        $this->assertSame($useless, self::reports($pattern, CharacterTables::BUILT_IN, $pcre), $pattern.' on PCRE2 '.$pcre);
    }

    /**
     * @return iterable<string, array{pattern: string, pcre: string, useless: bool}>
     */
    public static function provideCaseProperties(): iterable
    {
        foreach (['/\p{Lu}/i', '/\p{Ll}/iu', '/\p{Lt}/i', '/\P{Lu}/iu', '/[^\p{Ll}]/i', '/[aA\p{Lu}]/i'] as $pattern) {
            yield $pattern.' on 10.44' => ['pattern' => $pattern, 'pcre' => '10.44', 'useless' => true];
            yield $pattern.' on 10.45' => ['pattern' => $pattern, 'pcre' => '10.45', 'useless' => false];
        }

        yield '/\p{Lu}/i on 10.40' => ['pattern' => '/\p{Lu}/i', 'pcre' => '10.40', 'useless' => true];
        foreach (['/\p{L&}/iu', '/\p{Lc}/i', '/\p{Upper}/iu', '/\p{Lower}/i', '/[aA\p{L&}]/i'] as $pattern) {
            yield $pattern.' on 10.44' => ['pattern' => $pattern, 'pcre' => '10.44', 'useless' => true];
            yield $pattern.' on 10.49' => ['pattern' => $pattern, 'pcre' => '10.49', 'useless' => true];
        }
    }

    /**
     * @param bool $useless what the engine says: no string of one or two bytes answers otherwise without i
     */
    #[Test]
    #[DataProvider('provideInlineOptions')]
    public function test_flag_i_is_called_useless_where_inline_options_decide_the_case(string $pattern, bool $useless): void
    {
        $this->requiresCompile($pattern);
        $this->requiresPcre2For($pattern, self::RELEASES);

        // Oracle: every byte and every pair of bytes, which every row
        // matches within.
        $differs = [];
        $without = substr($pattern, 0, -1);
        $seconds = ['', ...array_map(\chr(...), range(0, 255))];
        for ($first = 0; $first < 256; $first++) {
            foreach ($seconds as $second) {
                $subject = \chr($first).$second;
                if (preg_match($pattern, $subject) !== preg_match($without, $subject)) {
                    $differs[] = bin2hex($subject);
                }
            }
        }
        $this->assertSame($useless, [] === $differs, \sprintf('Oracle: %s answers otherwise without i on %s.', addcslashes($pattern, "\200..\377"), json_encode(\array_slice($differs, 0, 8))));

        $this->assertSame($useless, self::reports($pattern, CharacterTables::BUILT_IN), addcslashes($pattern, "\200..\377"));
    }

    /**
     * @return iterable<string, array{pattern: string, useless: bool}>
     */
    public static function provideInlineOptions(): iterable
    {
        foreach ([
            'a letter after i turned off' => ['/(?-i)a/i', true],
            'a Latin-1 letter after i turned off under (*UCP)' => ['/(*UCP)(?-i)\xE9/i', true],
            'a Latin-1 letter after i turned on again under (*UCP)' => ['/(*UCP)(?i)\xE9/i', true],
            'a letter after i turned on again' => ['/(?i)a/i', true],
            'a letter after every option reset' => ['/(?^)a/i', true],
            'a letter after the options reset and i turned on again' => ['/(?^i)a/i', true],
            'a letter in a group turning i off' => ['/(?-i:a)/i', true],
            'a letter in a group turning i on' => ['/(?i:a)/i', true],
            'a letter in a group turning i on, before a digit' => ['/(?i:a)1/i', true],
            'a letter in a group turning i on, then a branch turning it on' => ['/(?:(?i:a))|(?i)b/i', true],
            'a letter in a group turning i on after a branch turning it off' => ['/(?i:(?-i)1|a)/i', true],
            'letters around a group turning i on, off within it' => ['/(?i)a(?i:b(?-i)1)c/i', true],
            'a letter after a group turning i off' => ['/(?-i:a)b/i', false],
            'a letter after a group turning i on' => ['/(?i:a)b/i', false],
            'a letter turning i on again after a letter with it off' => ['/(?-i)a(?i)b/i', true],
            'a letter turning i off after a letter with it on again' => ['/(?i)a(?-i)b/i', true],
            'a letter in a group turning i on, then one after it' => ['/(?:(?i)a)b/i', false],
            'a letter in a group turning i off, then one after it' => ['/(?:(?-i)a)b/i', false],
            // An option set in an alternative holds for the next ones.
            'an alternative after one turning i off' => ['/(?-i)a|b/i', true],
            'an alternative after one turning i off at its end' => ['/1(?-i)|b/i', true],
            'an alternative after one turning i off at its end, after a letter' => ['/a(?-i)|b/i', false],
            'an alternative turning i on again after one turning it off' => ['/(?-i)a|(?i)b/i', true],
            'a group of alternatives after one turning i off' => ['/(?:(?-i)a|b)/i', true],
            'a letter after a group of alternatives turning i off' => ['/(?:(?-i)a|b)c/i', false],
            'a letter after a group of alternatives turning i on' => ['/((?i)a|b)c/i', false],
            'the branches of a reset group after one turning i off' => ['/(?|(?-i)a|b)/i', true],
            'an atomic group of alternatives after one turning i off' => ['/(?>(?-i)a|b)/i', true],
            'the no branch of a condition after its yes branch turning i off' => ['/(?(?=1)(?-i)a|b)/i', true],
            'a letter after a repeated group turning i off' => ['/(?:a(?-i))+b/i', false],
            'a letter after a lookbehind turning i off' => ['/(?<=(?-i)a)b/i', false],
            'a lookbehind turning i off' => ['/(?<=(?-i)a)1/i', true],
            'a class of a letter after i turned off' => ['/(?-i)[a]b/i', true],
            'a class of a letter and its capital before i turned off' => ['/[aA](?-i)b/i', true],
            'a quoted letter after i turned off' => ['/(?-i)\Qab\E/i', true],
            'a quoted letter before i turned off' => ['/\Qab\E(?-i)/i', false],
            'the capital property after i turned off' => ['/(?-i)\p{Lu}/i', true],
            'the capital property' => ['/\p{Lu}/i', false],
            'the digit property after i turned on again' => ['/(?i)\p{Nd}/i', true],
            // A reference reads its case where it is written; the group
            // captures it where the group is.
            'a reference to a letter' => ['/(a)\1/i', false],
            'a reference after i turned off' => ['/(?-i)(a)\1/i', true],
            'a reference to a letter in a group turning i off' => ['/(?-i:(a))\1/i', false],
            'a reference turning i on again to a digit' => ['/(?-i)(1)(?i)\1/i', true],
            'a reference to a letter in a group turning i off within it' => ['/((?-i)a)\1/i', false],
            // A reference matches the text its group captured, in either
            // case: where the group captures nothing with a case, it
            // matches that text alone.
            'a reference to a digit' => ['/(1)\1/i', true],
            'a reference to a digit type' => ['/(\d)\1/i', true],
            'a reference to a space type' => ['/(\s)\1/i', true],
            'a reference to a class of digits' => ['/([0-9])\1/i', true],
            'a reference to a repeated class of digits and signs' => ['/([0-9+-]+)\1/i', true],
            'a relative reference to a choice of digits' => ['/(1|2)\g{-1}/i', true],
            'a reference by name to a digit' => ['/(?<n>1)\k<n>/i', true],
            'a reference to a digit after a group capturing a letter with i turned off' => ['/(?-i:(a)?)(1)\2/i', true],
            'a reference to the digits of a reset group' => ['/(?|(1)|(2))\1/i', true],
            'a reference to a reset group holding a letter' => ['/(?|(1)|(a))\1/i', false],
            'a reference to a word type' => ['/(\w)\1/i', false],
            'a reference to any character' => ['/(.)\1/i', false],
            'a reference to a negated class of digits' => ['/([^0-9])\1/i', false],
            'a reference to a letter written as an escape' => ['/(\x41)\1/i', false],
            'a reference to a letter type, the class of the letters' => ['/([[:alpha:]])\1/i', false],
            'a reference to a class of the letter property' => ['/([\p{L}])\1/i', false],
        ] as $name => [$pattern, $useless]) {
            yield $name => ['pattern' => $pattern, 'useless' => $useless];
        }
    }

    /**
     * The options in force at the nodes of a pattern are those of that
     * pattern: a linter reading a second pattern reads them again.
     */
    #[Test]
    public function test_the_options_of_a_pattern_are_not_kept_for_the_next_one(): void
    {
        $regex = Regex::create(['cache' => null]);
        $linter = new PatternLinter($regex->target());
        // Both trees are kept, so that no node of the second takes the
        // place of one of the first.
        $first = $regex->parse('/(?i)a/i');
        $second = $regex->parse('/a(?i)b/i');

        // Oracle: "A" matches the first without its i, not the second.
        $this->assertSame(1, preg_match('/(?i)a/', 'A'));
        $this->assertSame(0, preg_match('/a(?i)b/', 'Ab'));
        $this->assertSame(1, preg_match('/a(?i)b/i', 'Ab'));

        $ids = static fn (array $issues): array => array_map(static fn ($issue): string => $issue->id, $issues);
        $this->assertContains(self::ID, $ids($linter->analyze($first)));
        $this->assertNotContains(self::ID, $ids($linter->analyze($second)));
        $this->assertContains(self::ID, $ids($linter->analyze($first)), 'Read again after another pattern');
    }

    /**
     * Under (*UCP) PCRE2's Unicode tables are read for a byte past ASCII in
     * a class, and only there: a class of ASCII is read without them,
     * which keeps a lint of "/(*UCP)[aA]/i" from paying for them.
     */
    #[Test]
    #[DataProvider('provideTablesReadsUnderUcp')]
    public function test_pcre2_case_tables_are_read_for_a_class_past_ascii_only(string $pattern, bool $read): void
    {
        $regex = Regex::create(['cache' => null]);
        $tree = $regex->parse($pattern);
        StaticCaches::clear();

        $tree->accept(new PatternLinter($regex->target()));

        $this->assertSame($read, [] !== (new \ReflectionClass(OtherCases::class))->getStaticPropertyValue('tables'), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, read: bool}>
     */
    public static function provideTablesReadsUnderUcp(): iterable
    {
        yield 'a letter and its capital' => ['pattern' => '/(*UCP)[aA]/i', 'read' => false];
        yield 'a letter, its capital and the last ASCII character' => ['pattern' => '/(*UCP)[aA\x7F]/i', 'read' => false];
        yield 'a letter, its capital and the first byte past ASCII' => ['pattern' => '/(*UCP)[aA\x80]/i', 'read' => true];
    }

    /**
     * PCRE2 refuses a code point past a byte without UTF, and a character
     * named but by its code point: such a class is not read, nor its range
     * walked.
     */
    #[Test]
    #[DataProvider('provideClassesPastAByte')]
    public function test_a_class_past_a_byte_without_utf_keeps_the_flag(string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 refuses '.$pattern);

        $this->assertFalse(self::reports($pattern, CharacterTables::BUILT_IN), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideClassesPastAByte(): iterable
    {
        yield 'a letter and its capital with the first code point past a byte' => ['pattern' => '/[aA\x{100}]/i'];
        yield 'a letter and its capital with every code point' => ['pattern' => '/[\x00-\x{10FFFF}aA]/i'];
        yield 'a letter and its capital with every code point, backwards' => ['pattern' => '/[\x{10FFFF}-\x00aA]/i'];
        yield 'a range from a character no name gives to the last small letter' => ['pattern' => '/[\N{NO SUCH NAME}-z]/i'];
        yield 'a range from the last small letter to a character no name gives' => ['pattern' => '/[z-\N{NO SUCH NAME}]/i'];
        yield 'a range from a character no name gives to the last small letter under u' => ['pattern' => '/[\N{NO SUCH NAME}-z]/iu'];
    }

    /**
     * Every character in UTF-8 once, in order, but the surrogates.
     */
    private static function everyCharacter(): string
    {
        if (null === self::$everyCharacter) {
            self::$everyCharacter = '';
            foreach ([[0, 0xD7FF], [0xE000, 0x10FFFF]] as [$first, $last]) {
                for ($from = $first; $from <= $last; $from += 0x10000) {
                    self::$everyCharacter .= mb_convert_encoding(pack('N*', ...range($from, min($from + 0xFFFF, $last))), 'UTF-8', 'UTF-32BE');
                }
            }
        }

        return self::$everyCharacter;
    }

    private static function reports(string $pattern, string $locale, ?string $pcre = null): bool
    {
        $regex = Regex::create(['cache' => null, 'locale' => $locale] + (null === $pcre ? [] : ['pcre_version' => $pcre]));
        $linter = new PatternLinter($regex->target());
        $issues = $linter->analyze($regex->parse($pattern));

        return \in_array(self::ID, array_map(static fn ($issue): string => $issue->id, $issues), true);
    }
}
