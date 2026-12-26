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

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A pattern under i and u is written for a target by Unicode's cases, in
 * every dialect: the tables of a locale, which PCRE2 compares a letter of
 * ASCII written alone by, say nothing of the engine it is written for.
 */
final class LettersUnderLocaleTablesTest extends TestCase
{
    use InstalledLocales;

    protected function tearDown(): void
    {
        StaticCaches::clear();
    }

    #[Test]
    #[DataProvider('providePatterns')]
    public function test_a_letter_is_written_with_both_its_cases_whatever_the_locale(string $locale, string $pattern, string $capital, int $matched): void
    {
        // The tables of one name differ by the C library: macOS's tr_TR.UTF-8
        // pairs the letters.
        $alone = 0x69 === $this->requiresLocale($locale, $pattern)->settledOtherCase(0x69) ? 0 : 1;
        $matches = static fn (): array => [preg_match('/^i$/iu', 'I'), preg_match('/^[i]$/iu', 'I'), preg_match('/^[ij]$/iu', 'I')];
        $this->assertSame([1, 1, 1], $matches(), 'Oracle: PCRE2\'s own tables.');
        $this->assertSame($matched, preg_match($pattern, $capital), 'Oracle: a capital under PCRE2\'s own tables.');
        $written = self::writtenInEveryDialect($pattern, null);
        $previous = setlocale(\LC_CTYPE, '0');

        try {
            setlocale(\LC_CTYPE, $locale);
            $this->assertSame([$alone, $alone, 1], $matches(), 'Oracle: the tables of '.$locale);
            $inForce = self::writtenInEveryDialect($pattern, null);
        } finally {
            setlocale(\LC_CTYPE, false === $previous ? 'C' : $previous);
        }

        $this->assertSame($written, $inForce, 'The locale is the one in force.');
        $this->assertSame($written, self::writtenInEveryDialect($pattern, $locale), 'The locale is the one named.');
    }

    /**
     * @return iterable<string, array{locale: string, pattern: string, capital: string, matched: int}>
     */
    public static function providePatterns(): iterable
    {
        foreach (['macOS' => 'kk_KZ.PT154', 'glibc' => 'tr_TR.UTF-8'] as $where => $locale) {
            foreach ([
                'a letter' => ['/^i$/iu', 'I', 1],
                'a class of one letter' => ['/^[i]$/iu', 'I', 1],
                'letters in branches' => ['/^(?:ia|ib)+$/iu', 'IaIb', 1],
                'a class that leaves a letter out' => ['/^[^i]$/iu', 'I', 0],
                'repeats that begin alike' => ['/^(?:i+x|i+y)$/iu', 'iIx', 1],
                'repeats of one letter spelled apart' => ['/^(?:i+x|[iI]+y)$/iu', 'iIx', 1],
                'repeats of a class of one letter spelled apart' => ['/^(?:[i-i]+x|[iI]+y)$/iu', 'iIx', 1],
                'a letter by its number' => ['/^\x{69}j$/iu', 'Ij', 1],
                'a repeat of a class of one letter' => ['/^(?:[i]{2,3}i|[i]{2,3}x)$/iu', 'IiIx', 1],
            ] as $what => [$pattern, $capital, $matched]) {
                yield $what.', '.$where => ['locale' => $locale, 'pattern' => $pattern, 'capital' => $capital, 'matched' => $matched];
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function writtenInEveryDialect(string $pattern, ?string $locale): array
    {
        StaticCaches::clear();
        $regex = Regex::create(['cache' => null] + (null === $locale ? [] : ['locale' => $locale]));
        $written = [];
        foreach (Dialect::cases() as $dialect) {
            $written[$dialect->value] = $regex->transpile($pattern, $dialect)->literal;
        }

        return $written;
    }
}
