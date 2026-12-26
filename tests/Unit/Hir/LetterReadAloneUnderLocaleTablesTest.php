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

namespace PHPRegex\Tests\Unit\Hir;

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 compares a letter of ASCII written alone by the tables of the
 * locale, under UTF too, and a class of several characters by Unicode's
 * cases: under glibc's tr_TR.UTF-8 and macOS's kk_KZ.PT154, "i" and "[i]"
 * match "i" and not "I", which "[ii]" and "[iq]" match. "k" and "s", which
 * Unicode folds past ASCII, are compared by its cases, but under "r". A
 * class of the two characters the tables pair is one of them read alone:
 * "[Az]" under macOS's kk_KZ.PT154.
 */
final class LetterReadAloneUnderLocaleTablesTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    private const LOCALES = ['kk_KZ.PT154', 'tr_TR.UTF-8', 'tr_TR.ISO8859-9', 'fr_FR.ISO8859-1'];

    protected function setUp(): void
    {
        StaticCaches::clear();
        ClassSetProvider::persistIn(null);
    }

    protected function tearDown(): void
    {
        StaticCaches::clear();
    }

    /**
     * The set is the one the JIT and the interpreter read, and is not known
     * where they read the letter apart, as "a" under kk_KZ.PT154.
     */
    #[Test]
    #[DataProvider('provideLettersAloneAndNot')]
    public function test_a_letter_holds_what_the_engine_matches_under_the_tables(string $locale, string $startVerbs, bool $unicodeFlag, string $modifiers, string $atom): void
    {
        $this->requiresLocale($locale, $atom);
        $written = $startVerbs.'(?'.$modifiers.':'.$atom.')/'.($unicodeFlag ? 'u' : '');
        $this->requiresCompile('/'.$written);
        $reads = self::underLocale($locale, static fn (): array => array_map(self::codePointsMatched(...), ['/(*NO_START_OPT)'.$written, '/(*NO_JIT)(*NO_START_OPT)'.$written]));
        $this->assertNotContains(null, $reads, 'Oracle: '.preg_last_error_msg());

        $set = ClassSetProvider::query($atom, true, $modifiers, $startVerbs, $unicodeFlag, $locale);

        $this->assertSame($reads[0] === $reads[1] ? $reads[0] : null, null === $set ? null : self::among($set), $locale.' '.$written);
    }

    /**
     * @return iterable<string, array{locale: string, startVerbs: string, unicodeFlag: bool, modifiers: string, atom: string}>
     */
    public static function provideLettersAloneAndNot(): iterable
    {
        foreach (self::LOCALES as $locale) {
            foreach (['under u' => ['', true], 'under (*UTF)' => ['(*UTF)', false], 'under (*UTF)(*UCP)' => ['(*UTF)(*UCP)', false], 'under (*NO_JIT)' => ['(*NO_JIT)', true]] as $scope => [$startVerbs, $unicodeFlag]) {
                foreach (['i', '\x{69}', '[i]', '[\x{69}]', '[^i]', '[i-i]', '[\Qi\E]', '[\E^i]', '[ii]', '[iI]', '[iq]', '[^iq]', '[\x{69}\d]', 'q', 'Q', 'a', 'Z', 'k', '[k]', '[ks]', 'é', '[é]', '[é\x{69}]', '7', '\x69', '\151', '\o{151}', '\x41', '\x{71}', '[Az]', '[zA]', '[AzA]', '[\QAz\E]', '[A-Az-z]', '[^Az]', '[Azq]', '[Az\d]', '[i\x{DD}]', '[\x{DD}i]', '[^i\x{DD}]', '[iq\x{DD}]'] as $atom) {
                    yield $atom.' '.$scope.', '.$locale => ['locale' => $locale, 'startVerbs' => $startVerbs, 'unicodeFlag' => $unicodeFlag, 'modifiers' => 'i', 'atom' => $atom];
                }
            }

            foreach (['k', '[k]', '[^k]', '[\E^k]', '[kk]', '[kq]', 's', 'i', '[^i]', "\u{17F}", "[\u{17F}]", "[\u{17F}k]"] as $atom) {
                yield $atom.' under r, '.$locale => ['locale' => $locale, 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'ir', 'atom' => $atom];
                yield $atom.' under (*CASELESS_RESTRICT), '.$locale => ['locale' => $locale, 'startVerbs' => '(*CASELESS_RESTRICT)', 'unicodeFlag' => true, 'modifiers' => 'i', 'atom' => $atom];
            }

            foreach (['i', '[I]', '[^i]', '[iq]', '[ii]', "\u{130}", "[\u{131}]"] as $atom) {
                yield $atom.' under (*TURKISH_CASING), '.$locale => ['locale' => $locale, 'startVerbs' => '(*TURKISH_CASING)', 'unicodeFlag' => true, 'modifiers' => 'i', 'atom' => $atom];
                yield $atom.' under (*TURKISH_CASING) and r, '.$locale => ['locale' => $locale, 'startVerbs' => '(*TURKISH_CASING)', 'unicodeFlag' => true, 'modifiers' => 'ir', 'atom' => $atom];
            }
        }
    }

    /**
     * Behind "(*UCP)" without UTF, PCRE2 10.46 and 10.50 fold a class of
     * several bytes by the tables of the locale, with "r" or without: "[ik]"
     * holds "k" and not "K" under kk_KZ.PT154. 10.44 folds it by Unicode's
     * cases, with "r" too. What "r" changes is a letter read alone: "k" and
     * "[k]" hold "K" without it, whatever the tables, and follow them with it.
     */
    #[Test]
    #[DataProvider('provideBytesBehindUcp')]
    public function test_a_byte_behind_ucp_holds_what_the_engine_matches_under_the_tables(string $locale, string $modifiers, string $atom): void
    {
        $this->requiresLocale($locale, $atom);
        $written = '(*UCP)(?'.$modifiers.':'.$atom.')/';
        $this->requiresCompile('/'.$written);
        $bytes = implode('', array_map(\chr(...), range(0x00, 0xFF)));
        $reads = self::underLocale($locale, static fn (): array => array_map(static fn (string $pattern): ?array => false === preg_match_all($pattern, $bytes, $found) ? null : array_map(\ord(...), $found[0]), ['/(*NO_START_OPT)'.$written, '/(*NO_JIT)(*NO_START_OPT)'.$written]));
        $this->assertNotContains(null, $reads, 'Oracle: '.preg_last_error_msg());

        $set = ClassSetProvider::query($atom, false, $modifiers, '(*UCP)', false, $locale);

        $this->assertSame($reads[0] === $reads[1] ? $reads[0] : null, null === $set ? null : array_values(array_filter(range(0x00, 0xFF), $set->contains(...))), $locale.' '.$written);
    }

    /**
     * @return iterable<string, array{locale: string, modifiers: string, atom: string}>
     */
    public static function provideBytesBehindUcp(): iterable
    {
        foreach (self::LOCALES as $locale) {
            foreach (['k', 'K', '[k]', '[^k]', '[\E^k]', '[ik]', '[^ik]', '[ks]', '[KS]', '[i-k]', '[\xE9k]', '[\xE9]', 'i', 'q', 'a', '[a]'] as $atom) {
                yield $atom.' under i, '.$locale => ['locale' => $locale, 'modifiers' => 'i', 'atom' => $atom];
                yield $atom.' under ir, '.$locale => ['locale' => $locale, 'modifiers' => 'ir', 'atom' => $atom];
            }
        }
    }

    /**
     * A letter a scan reads, in an extended class or by a code of two digits,
     * is read under the tables of the locale named, whatever the one in
     * force, and is not kept for another.
     */
    #[Test]
    #[DataProvider('provideScannedLetters')]
    public function test_a_letter_a_scan_reads_follows_the_locale_named(string $locale, string $atom): void
    {
        $this->requiresLocale($locale, $atom);
        $this->requiresCompile('/'.$atom.'/iu');
        $matched = [];
        foreach ([$locale, 'C'] as $name) {
            $reads = self::underLocale($name, static fn (): array => array_map(self::codePointsMatched(...), ['/(*NO_START_OPT)'.$atom.'/iu', '/(*NO_JIT)(*NO_START_OPT)'.$atom.'/iu']));
            $this->assertNotContains(null, $reads, 'Oracle: '.preg_last_error_msg());
            $matched[$name] = $reads[0] === $reads[1] ? $reads[0] : null;
        }

        foreach ([$locale, 'C'] as $inForce) {
            StaticCaches::clear();
            foreach ([$locale, 'C', $locale] as $named) {
                $held = self::underLocale($inForce, static function () use ($atom, $named): array {
                    $set = ClassSetProvider::query($atom, true, 'i', locale: $named);

                    return [null === $set ? null : self::among($set)];
                });
                $this->assertSame([$matched[$named]], $held, $named.' is named, '.$inForce.' in force.');
            }
        }
    }

    /**
     * @return iterable<string, array{locale: string, atom: string}>
     */
    public static function provideScannedLetters(): iterable
    {
        foreach (self::LOCALES as $locale) {
            foreach (['\x69', '\o{151}', '\151', '\x41', '(?[\x{69}])', '(?[[i] + [\x{71}]])', '(?[[iq]])'] as $atom) {
                yield $atom.', '.$locale => ['locale' => $locale, 'atom' => $atom];
            }
        }
    }

    /**
     * No locale named, the tables are those PHP compiles with now: a set
     * read under one locale does not answer under another.
     */
    #[Test]
    #[DataProvider('provideLocales')]
    public function test_a_letter_read_alone_follows_the_locale_in_force(string $locale): void
    {
        $this->requiresLocale($locale, '\x{69}');
        foreach ([$locale, 'C', $locale] as $inForce) {
            [$matched, $set, $class] = self::underLocale($inForce, static fn (): array => [
                self::codePointsMatched('/\x{69}/iu'),
                ClassSetProvider::query('\x{69}', true, 'i'),
                ClassSetProvider::query('[^\x{69}]', true, 'i'),
            ]);

            $this->assertNotNull($matched);
            $this->assertInstanceOf(CharSet::class, $set, $inForce);
            $this->assertSame($matched, self::among($set), $inForce);
            $this->assertInstanceOf(CharSet::class, $class, $inForce);
            $this->assertSame([], array_values(array_intersect($matched, self::among($class))), $inForce);
            $this->assertCount(260 - \count($matched), self::among($class), $inForce);
        }
    }

    /**
     * @return iterable<string, array{locale: string}>
     */
    public static function provideLocales(): iterable
    {
        yield 'tables that give no letter of ASCII another case, on macOS' => ['locale' => 'kk_KZ.PT154'];
        yield 'tables that give "i" none, on glibc' => ['locale' => 'tr_TR.UTF-8'];
        yield 'tables that pair the letters' => ['locale' => 'fr_FR.ISO8859-1'];
    }

    /**
     * The characters the tables of a locale can tell apart, and the ones
     * Unicode folds with a letter of ASCII. No other: the interpreter
     * compares a letter with one byte, which under tr_TR.ISO8859-9 is the
     * first of U+0740.
     */
    private static function subject(): string
    {
        return implode('', array_map(static fn (int $codePoint): string => mb_chr($codePoint, 'UTF-8'), self::asked()));
    }

    /**
     * @return list<int>
     */
    private static function asked(): array
    {
        return [...range(0x00, 0xFF), 0x130, 0x131, 0x17F, 0x212A];
    }

    /**
     * @return list<int>|null
     */
    private static function codePointsMatched(string $pattern): ?array
    {
        if (false === preg_match_all($pattern, self::subject(), $found)) {
            return null;
        }

        return array_map(static fn (string $character): int => mb_ord($character, 'UTF-8'), $found[0]);
    }

    /**
     * @return list<int>
     */
    private static function among(CharSet $set): array
    {
        return array_values(array_filter(self::asked(), $set->contains(...)));
    }

    /**
     * @template T of array<array-key, CharSet|list<int>|null>
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private static function underLocale(string $locale, \Closure $read): array
    {
        $previous = setlocale(\LC_CTYPE, '0');

        try {
            setlocale(\LC_CTYPE, $locale);

            return $read();
        } finally {
            setlocale(\LC_CTYPE, false === $previous ? 'C' : $previous);
        }
    }
}
