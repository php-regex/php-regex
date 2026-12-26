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
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under u the tables of the locale still decide "[:ascii:]", and the types
 * and POSIX classes an option of "a" keeps to ASCII: under a Latin-1 locale
 * "[[:ascii:]]", "(?aW)\w" and "(?aP)[[:alpha:]]" match "é". The digits, and
 * what Unicode's properties give, are the same under every locale.
 */
final class ClassesOfLocaleTablesUnderUtfTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    private const LOCALES = ['fr_FR.ISO8859-1', 'kk_KZ.PT154', 'tr_TR.UTF-8'];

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
     * Asked under one locale, then under the other, both ways round: neither
     * answers for the other, whether the locale is named or in force.
     */
    #[Test]
    #[DataProvider('provideClassesOfTheTables')]
    public function test_a_class_the_tables_decide_follows_the_locale(string $locale, string $modifiers, string $atom): void
    {
        $this->requiresLocale($locale, $atom);
        $written = ('' === $modifiers ? $atom : '(?'.$modifiers.':'.$atom.')').'/u';
        $this->requiresCompile('/'.$written);
        $matched = [];
        foreach ([$locale, 'C'] as $name) {
            $matched[$name] = self::underLocale($name, static fn (): array => array_map(self::codePointsMatched(...), ['/(*NO_START_OPT)'.$written, '/(*NO_JIT)(*NO_START_OPT)'.$written]));
            $this->assertNotNull($matched[$name][0], 'Oracle: '.preg_last_error_msg());
            $this->assertSame($matched[$name][0], $matched[$name][1], 'Oracle: the JIT and the interpreter read it alike.');
        }

        foreach ([[$locale, 'C'], ['C', $locale]] as $order) {
            StaticCaches::clear();
            foreach ($order as $name) {
                $this->assertSame($matched[$name][0], self::held($atom, $modifiers, $name), $name.' is named, '.$order[0].' first.');
            }

            StaticCaches::clear();
            foreach ($order as $name) {
                $held = self::underLocale($name, static fn (): array => [self::held($atom, $modifiers, null)]);
                $this->assertSame([$matched[$name][0]], $held, $name.' is in force, '.$order[0].' first.');
            }
        }
    }

    /**
     * @return iterable<string, array{locale: string, modifiers: string, atom: string}>
     */
    public static function provideClassesOfTheTables(): iterable
    {
        foreach (self::LOCALES as $locale) {
            foreach ([
                ['', '[[:ascii:]]'], ['', '[[:^ascii:]]'], ['', '[^[:ascii:]]'], ['', '[[:ascii:]é]'], ['', '[^[:ascii:]é]'], ['', '[[:ascii:]\p{Greek}]'],
                ['i', '[[:ascii:]]'], ['i', '[[:ascii:]é]'], ['xx', '[[:ascii:] é]'],
                ['aW', '\w'], ['aW', '\W'], ['aW', '[\w]'], ['aW', '[^\w]'], ['aW', '[\w\x{3C3}]'], ['aS', '\s'], ['aS', '\S'], ['aS', '[\s-]'],
                ['aP', '[[:alpha:]]'], ['aP', '[[:^alpha:]]'], ['aP', '[[:lower:]]'], ['iaP', '[[:lower:]]'], ['aP', '[[:punct:]]'], ['aP', '[[:space:]é]'], ['aP', '[[:word:]]'],
                ['a', '\w'], ['a', '\W'], ['a', '\s'], ['a', '[[:graph:]]'], ['aDaSaWaP', '[\w[:print:]]'],
            ] as [$modifiers, $atom]) {
                yield $atom.('' === $modifiers ? '' : ' under '.$modifiers).', '.$locale => ['locale' => $locale, 'modifiers' => $modifiers, 'atom' => $atom];
            }
        }
    }

    /**
     * A class no table decides is asked once, whatever the locales it is
     * asked for.
     */
    #[Test]
    #[DataProvider('provideClassesOfUnicode')]
    public function test_a_class_no_table_decides_keeps_one_answer(string $modifiers, string $atom): void
    {
        $locale = 'fr_FR.ISO8859-1';
        $this->requiresLocale($locale, $atom);
        $pattern = '/'.('' === $modifiers ? $atom : '(?'.$modifiers.':'.$atom.')').'/u';
        $this->requiresCompile($pattern);
        $matched = self::underLocale($locale, static fn (): array => [self::codePointsMatched($pattern)])[0];
        $this->assertNotNull($matched, 'Oracle: '.preg_last_error_msg());
        $this->assertSame([$matched], self::underLocale('C', static fn (): array => [self::codePointsMatched($pattern)]), 'Oracle: the locale changes nothing.');

        $this->assertSame($matched, self::held($atom, $modifiers, $locale));
        $provider = new \ReflectionClass(ClassSetProvider::class);
        $kept = $provider->getStaticPropertyValue('sets');
        $this->assertNotSame([], $kept);
        $this->assertSame($matched, self::held($atom, $modifiers, 'C'));
        $this->assertSame([$matched], self::underLocale($locale, static fn (): array => [self::held($atom, $modifiers, null)]));

        $this->assertSame($kept, $provider->getStaticPropertyValue('sets'), 'One answer was kept for each locale.');
    }

    /**
     * @return iterable<string, array{modifiers: string, atom: string}>
     */
    public static function provideClassesOfUnicode(): iterable
    {
        foreach ([
            ['', '\w'], ['', '\s'], ['', '[[:alpha:]]'], ['', '[[:lower:]é]'], ['', '\p{L}'], ['', '[\w[:punct:]]'], ['i', '[éa]'],
            ['aD', '\d'], ['aD', '\w'], ['aS', '\w'], ['aW', '\s'], ['aW', '[[:alpha:]]'], ['aP', '\w'],
            ['aP', '[[:digit:]]'], ['aP', '[[:^xdigit:]]'], ['aT', '[[:digit:]]'], ['aT', '[[:alpha:]]'], ['a', '\d'], ['a', '\h'], ['a', '[é]'],
        ] as [$modifiers, $atom]) {
            yield $atom.('' === $modifiers ? '' : ' under '.$modifiers) => ['modifiers' => $modifiers, 'atom' => $atom];
        }
    }

    /**
     * @return list<int>|null
     */
    private static function held(string $atom, string $modifiers, ?string $locale): ?array
    {
        $set = ClassSetProvider::query($atom, true, $modifiers, locale: $locale);

        return null === $set ? null : array_values(array_filter(self::asked(), $set->contains(...)));
    }

    /**
     * The characters of the tables, and some past them.
     *
     * @return list<int>
     */
    private static function asked(): array
    {
        return [...range(0x00, 0xFF), 0x100, 0x130, 0x17F, 0x3C3, 0x660, 0x1680, 0x2003, 0x212A, 0x4E00, 0x1F600];
    }

    /**
     * @return list<int>|null
     */
    private static function codePointsMatched(string $pattern): ?array
    {
        $subject = implode('', array_map(static fn (int $codePoint): string => mb_chr($codePoint, 'UTF-8'), self::asked()));

        return false === preg_match_all($pattern, $subject, $found) ? null : array_map(static fn (string $character): int => mb_ord($character, 'UTF-8'), $found[0]);
    }

    /**
     * @param \Closure(): array<int, list<int>|null> $read
     *
     * @return array<int, list<int>|null>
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
