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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under UTF, PCRE2 compares a letter of ASCII written alone, "i", "\x69",
 * "[i]", "[i-i]" or "[^i]", by the tables of the locale it compiles under, where a
 * class of several characters reads Unicode's cases: under glibc's
 * tr_TR.UTF-8, whose tables give "i" and "I" no other case, "/^I$/iu"
 * matches "I" alone, as "/^I$/u" does, and "/^[^i]$/iu" takes "I". "k" and
 * "s" keep both cases, Unicode pairing them with the Kelvin sign and the
 * long s whatever the tables say, and so does a character past ASCII.
 *
 * Engine, glibc's tr_TR.UTF-8 (Debian, locale-gen): PHP 8.2.36 with PCRE2
 * 10.40, 8.3.37 with 10.42, 8.4.28 and 8.5.13 with 10.44, 8.4.28 and 8.5.4
 * with the system's 10.46, the JIT on and off: "/^I$/iu" does not match
 * "i", "/^[^i]$/iu" matches "I", "/^[ij]$/iu" matches "I", "/^k$/iu"
 * matches "\u{212A}" and "/^\x{e9}$/iu" matches "\u{c9}". macOS's
 * kk_KZ.PT154, whose tables pair no letter, reads every letter but "k" and
 * "s" so with PHP 8.4.28 and PCRE2 10.49.
 */
final class SolverLettersOfOneCaseUnderUtfTest extends TestCase
{
    use InstalledLocales;

    /**
     * The locales whose tables may give a letter no other case: glibc's
     * tr_TR.UTF-8 leaves "i" and "I" alone, macOS's pairs them; macOS's
     * kk_KZ.PT154 pairs no letter. The engine says which, row by row.
     */
    private const LOCALES = [CharacterTables::BUILT_IN, 'tr_TR.UTF-8', 'kk_KZ.PT154'];

    /**
     * The tables a test gives, ASCII's cases but for "i" and "I", which
     * have no other case, as under glibc's tr_TR.UTF-8.
     */
    private const GIVEN = 'xx_XX.UTF8TR';

    /**
     * The characters the patterns are tried on: the letters, the
     * characters past ASCII that Unicode or Turkish pair them with, and
     * others.
     */
    private const CANDIDATES = ['i', 'I', 'j', 'J', 'k', 'K', 'x', "\u{212A}", "\u{17F}", "\u{130}", "\u{131}", 'é', 'É', '1', ' '];

    #[Test]
    #[DataProvider('providePairsTheEngineDecides')]
    public function test_a_letter_written_alone_is_read_as_the_engine_reads_it_under_the_locale(string $left, string $right, string $locale): void
    {
        if (CharacterTables::BUILT_IN !== $locale) {
            $this->requiresLocale($locale, $left);
        }

        // Oracle: the characters each pattern takes under the locale.
        $taken = [[], []];
        CharacterTables::under($locale, static function () use ($left, $right, &$taken): void {
            foreach ([$left, $right] as $index => $pattern) {
                foreach (self::CANDIDATES as $character) {
                    if (1 === preg_match($pattern, $character)) {
                        $taken[$index][] = $character;
                    }
                }
            }
        });

        $result = (new LanguageSolver(RegexParser::create(['cache' => null, 'locale' => $locale])))->equivalent($left, $right);
        $this->assertSame($taken[0] === $taken[1], $result->isEquivalent, \sprintf('%s and %s under %s, which take %s', $left, $right, $locale, json_encode($taken)));
    }

    /**
     * @return iterable<string, array{left: string, right: string, locale: string}>
     */
    public static function providePairsTheEngineDecides(): iterable
    {
        foreach (self::LOCALES as $locale) {
            foreach (self::pairs() as $name => [$left, $right]) {
                yield $name.', '.$locale => ['left' => $left, 'right' => $right, 'locale' => $locale];
            }
        }
    }

    /**
     * Under tables a test gives, as few machines hold a locale that gives
     * a letter no other case: "i" and "I" match themselves alone there,
     * every other letter both its cases.
     * The engine cannot be asked: preg_match reads only the tables of a
     * locale the machine holds. The same pairs are checked against it under
     * the installed locales, in
     * test_a_letter_written_alone_is_read_as_the_engine_reads_it_under_the_locale().
     */
    #[Test]
    #[DataProvider('providePairsUnderGivenTables')]
    public function test_a_letter_written_alone_is_read_from_given_tables(string $left, string $right, bool $equivalent): void
    {
        $table = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $table .= \chr(0x49 === $byte || 0x69 === $byte || !Ascii::isAlpha(\chr($byte)) ? $byte : $byte ^ 0x20);
        }

        CharacterTables::useTables(self::GIVEN, $table);

        $result = (new LanguageSolver(RegexParser::create(['cache' => null, 'locale' => self::GIVEN])))->equivalent($left, $right);
        $this->assertSame($equivalent, $result->isEquivalent, $left.' and '.$right);
    }

    /**
     * @return iterable<string, array{left: string, right: string, equivalent: bool}>
     */
    public static function providePairsUnderGivenTables(): iterable
    {
        $equivalent = [
            'a capital I alone' => true,
            'a capital I and the class of both cases' => false,
            'a class of a small i alone' => true,
            'a range of a small i alone' => true,
            'anything but a range of a small i alone' => true,
            'a class of a small i twice' => true,
            'an escaped small i' => true,
            'anything but a small i' => true,
            'a class of two letters' => true,
            'a small j' => true,
            'a small k' => true,
            'a small e with an acute accent' => true,
            'a capital I read caselessly in a group' => true,
        ];

        foreach (self::pairs() as $name => [$left, $right]) {
            yield $name => ['left' => $left, 'right' => $right, 'equivalent' => $equivalent[$name]];
        }
    }

    /**
     * Each pattern read caselessly, and one it may be the same as.
     *
     * @return array<string, array{string, string}>
     */
    private static function pairs(): array
    {
        return [
            'a capital I alone' => ['/^I$/iu', '/^I$/u'],
            'a capital I and the class of both cases' => ['/^I$/iu', '/^[iI]$/u'],
            'a class of a small i alone' => ['/^[i]$/iu', '/^i$/u'],
            'a range of a small i alone' => ['/^[i-i]$/iu', '/^i$/u'],
            'anything but a range of a small i alone' => ['/^[^i-i]$/iu', '/^[^i]$/u'],
            'a class of a small i twice' => ['/^[ii]$/iu', '/^[iI]$/u'],
            'an escaped small i' => ['/^\x69$/iu', '/^i$/u'],
            'anything but a small i' => ['/^[^i]$/iu', '/^[^i]$/u'],
            'a class of two letters' => ['/^[ij]$/iu', '/^[iIjJ]$/u'],
            'a small j' => ['/^j$/iu', '/^[jJ]$/u'],
            'a small k' => ['/^k$/iu', '/^[kK\x{212A}]$/u'],
            'a small e with an acute accent' => ['/^é$/iu', '/^[éÉ]$/u'],
            'a capital I read caselessly in a group' => ['/^(?i:I)$/u', '/^I$/u'],
        ];
    }
}
