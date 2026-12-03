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

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under "(*TURKISH_CASING)", PCRE2 10.45 and later pair "i" with the
 * capital dotted I, U+0130, and "I" with the small dotless i, U+0131, read
 * caselessly under UTF, and no longer "i" with "I", written alone or in a
 * class, whatever the tables of the locale say; where r holds, which the
 * pattern may set inline, "i" and "I" are read as without the verb, a
 * letter written alone by those tables. Before 10.45 PCRE2 refuses the
 * verb.
 *
 * Engine: PHP 8.4.28 with the system's PCRE2 10.46 (Debian trixie), under
 * C and glibc's tr_TR.UTF-8, the JIT on and off: "/(*TURKISH_CASING)^I$/iu"
 * matches "I" and "\u{131}" and neither "i" nor "\u{130}", "[ij]" takes
 * "i", "\u{130}", "j" and "J", "[^i]" takes "I"; under "(?r)" "I" matches
 * "i" and "I" under C and "I" alone under tr_TR.UTF-8. PHP 8.4.28 with
 * PCRE2 10.49 on macOS reads them alike under C.
 */
final class SolverTurkishCasingTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    /**
     * The locales the pairs are read under: glibc's tr_TR.UTF-8 gives "i"
     * and "I" no other case, macOS's pairs them.
     */
    private const LOCALES = [CharacterTables::BUILT_IN, 'tr_TR.UTF-8'];

    /**
     * The tables a test gives, ASCII's cases but for "i" and "I", which
     * have no other case, as under glibc's tr_TR.UTF-8.
     */
    private const GIVEN = 'xx_XX.UTF8TR';

    /**
     * The characters the patterns are tried on: the letters, the Turkish
     * ones, and others.
     */
    private const CANDIDATES = ['i', 'I', "\u{130}", "\u{131}", 'j', 'J', 'k', 'K', "\u{212A}", 'x'];

    #[Test]
    #[DataProvider('providePairsTheEngineDecides')]
    public function test_a_letter_under_turkish_casing_is_read_as_the_engine_reads_it(string $left, string $right, string $locale): void
    {
        $this->requiresPcre2('10.45', $left);
        if (CharacterTables::BUILT_IN !== $locale) {
            $this->requiresLocale($locale, $left);
        }

        // Oracle: the characters each pattern takes under the locale, by
        // the JIT where it is on and by the interpreter.
        $taken = [];
        CharacterTables::under($locale, static function () use ($left, $right, &$taken): void {
            foreach (['', '(*NO_JIT)'] as $path) {
                foreach ([$left, $right] as $index => $pattern) {
                    foreach (self::CANDIDATES as $character) {
                        if (1 === preg_match('/'.$path.substr($pattern, 1), $character)) {
                            $taken[$path][$index][] = $character;
                        }
                    }
                }
            }
        });

        $label = \sprintf('%s and %s under %s', $left, $right, $locale);
        $this->assertSame($taken[''], $taken['(*NO_JIT)'], \sprintf('Oracle: both paths of the engine read %s alike, taking %s.', $label, json_encode($taken)));

        $result = (new LanguageSolver(RegexParser::create(['cache' => null, 'locale' => $locale])))->equivalent($left, $right);
        $this->assertSame(($taken[''][0] ?? []) === ($taken[''][1] ?? []), $result->isEquivalent, \sprintf('%s, which take %s', $label, json_encode($taken[''])));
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
     * Under tables a test gives, which give "i" and "I" no other case:
     * Turkish casing reads them as under C, and r as the tables say.
     * The engine cannot be asked: preg_match reads only the tables of a
     * locale the machine holds. The same pairs are checked against it under
     * the installed locales, in
     * test_a_letter_under_turkish_casing_is_read_as_the_engine_reads_it().
     */
    #[Test]
    #[DataProvider('providePairsUnderGivenTables')]
    public function test_a_letter_under_turkish_casing_is_read_from_given_tables(string $left, string $right, bool $equivalent): void
    {
        $this->requiresPcre2('10.45', $left);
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
            'a capital I and the small dotless i' => true,
            'a capital I and the small i' => false,
            'a small i and the capital dotted I' => true,
            'the small dotless i and a capital I' => true,
            'the capital dotted I and a small i' => true,
            'anything but a capital I' => true,
            'a class of two letters' => true,
            'a range around the small i' => true,
            'a capital I read in its own case' => true,
            'a capital I read caselessly in a group' => true,
            'a capital I under r' => false,
            'a capital I alone under r' => true,
        ];

        foreach (self::pairs() as $name => [$left, $right]) {
            yield $name => ['left' => $left, 'right' => $right, 'equivalent' => $equivalent[$name]];
        }
    }

    /**
     * A target whose PCRE2 is older than 10.45 refuses the verb, as that
     * PCRE2 does (PHP 8.4.28 with its own PCRE2 10.44: "(*VERB) not
     * recognized or malformed"): the solver answers nothing.
     */
    #[Test]
    public function test_a_target_before_pcre2_10_45_refuses_the_verb(): void
    {
        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.44']));

        $this->expectException(SemanticErrorException::class);
        $solver->equivalent('/(*TURKISH_CASING)^I$/iu', '/^[Ii]$/u');
    }

    /**
     * Run on a PCRE2 older than 10.45, which refuses the verb, the sets
     * of a letter read under it are not asked of the engine: the solver
     * answers nothing for a target that reads it, where it read "I" as
     * "[Ii]" and called the two patterns equivalent (PHP 8.4.28 with its
     * own PCRE2 10.44).
     */
    #[Test]
    public function test_an_engine_that_refuses_the_verb_gives_no_answer_for_a_target_that_reads_it(): void
    {
        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'locale' => CharacterTables::BUILT_IN, 'php_version' => '8.4', 'pcre_version' => '10.46']));

        try {
            $result = $solver->equivalent('/(*TURKISH_CASING)^I$/iu', '/^[Ii]$/u');
        } catch (ComplexityException) {
            $this->assertFalse(@preg_match('/(*TURKISH_CASING)I/iu', 'I'), 'Only an engine that refuses the verb leaves the solver without an answer.');

            return;
        }

        $this->assertSame(1, preg_match('/(*TURKISH_CASING)^I$/iu', "\u{131}"), 'Oracle: the engine matches the dotless i with a capital I.');
        $this->assertSame(0, preg_match('/(*TURKISH_CASING)^I$/iu', 'i'), 'Oracle: the engine does not match a small i with a capital I.');
        $this->assertFalse($result->isEquivalent);
    }

    /**
     * Each pattern read under Turkish casing, and one it may be the same as.
     *
     * @return array<string, array{string, string}>
     */
    private static function pairs(): array
    {
        return [
            'a capital I and the small dotless i' => ['/(*TURKISH_CASING)^I$/iu', '/^[I\x{131}]$/u'],
            'a capital I and the small i' => ['/(*TURKISH_CASING)^I$/iu', '/^[Ii]$/u'],
            'a small i and the capital dotted I' => ['/(*TURKISH_CASING)^i$/iu', '/^[i\x{130}]$/u'],
            'the small dotless i and a capital I' => ['/(*TURKISH_CASING)^\x{131}$/iu', '/^[I\x{131}]$/u'],
            'the capital dotted I and a small i' => ['/(*TURKISH_CASING)^\x{130}$/iu', '/^[i\x{130}]$/u'],
            'anything but a capital I' => ['/(*TURKISH_CASING)^[^I]$/iu', '/^[^I\x{131}]$/u'],
            'a class of two letters' => ['/(*TURKISH_CASING)^[ij]$/iu', '/^[i\x{130}jJ]$/u'],
            'a range around the small i' => ['/(*TURKISH_CASING)^[h-j]$/iu', '/^[hHi\x{130}jJ]$/u'],
            'a capital I read in its own case' => ['/(*TURKISH_CASING)^I$/u', '/^I$/u'],
            'a capital I read caselessly in a group' => ['/(*TURKISH_CASING)^(?i:I)$/u', '/^[I\x{131}]$/u'],
            'a capital I under r' => ['/(*TURKISH_CASING)(?r)^I$/iu', '/^[Ii]$/u'],
            'a capital I alone under r' => ['/(*TURKISH_CASING)(?r)^I$/iu', '/^I$/u'],
        ];
    }
}
