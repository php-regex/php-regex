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
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Transform\LastByteLookedForAlone;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\Greed;
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Without "u", PCRE2 looks for the first byte of a match, and for the last
 * one a match must hold, in either case below 0xFF only: the byte 0xFF is
 * looked for in its own case, whatever other case the tables of the locale
 * give it. Under ru_RU.KOI8-R, whose tables pair 0xFF with 0xDF, the
 * interpreter finds no match of "/\xFF/i" in "\xDF", where the JIT, which
 * looks for either case of a first byte, finds one; "/a\xFF/i" finds none
 * in "a\xDF" on either, and "/a\xFFb/i", which looks for neither, finds
 * one. So does fr_FR.ISO8859-15, which pairs 0xFF with 0xBE. The language
 * of such a pattern holds matches the engine misses, which the solver then
 * answers nothing of where a missed match could change the answer, as it
 * does for a lookahead looked for in the wrong place. A byte below 0xFF,
 * as "\xE9" under fr_FR.ISO8859-1, is looked for in either case.
 *
 * Checked on PHP 8.4.29 with PCRE2 10.50, the JIT on and off.
 */
final class CaselessByteTheSearchMissesTest extends TestCase
{
    use InstalledLocales;

    #[Test]
    #[DataProvider('provideLocalesOfTwoCases')]
    public function test_a_byte_looked_for_in_its_own_case_has_no_answer_a_missed_match_changes(string $locale, string $byte, string $other, bool $missed): void
    {
        $this->requiresLocale($locale, 'The other case of a byte');
        $found = [];
        CharacterTables::under($locale, static function () use ($byte, $other, &$found): void {
            $found = [
                'alone' => preg_match('/(*NO_JIT)'.$byte.'/i', $other),
                'required' => preg_match('/a'.$byte.'/i', 'a'.$other),
                'in the middle' => preg_match('/(*NO_JIT)a'.$byte.'b/i', 'a'.$other.'b'),
                'in an alternation' => preg_match('/(*NO_JIT)(?:'.$byte.'|b)/i', $other),
                'a lookahead without the byte' => preg_match('/(*NO_JIT)(?=a)b?A/i', 'a'),
            ];
        });
        $this->assertSame(['alone' => $missed ? 0 : 1, 'required' => $missed ? 0 : 1, 'in the middle' => 1, 'in an alternation' => 1, 'a lookahead without the byte' => 0], $found, 'Oracle: under '.$locale);

        $solver = new LanguageSolver(RegexParser::create(['locale' => $locale]));
        $caseless = '/a'.$byte.'/i';
        foreach ([MatchMode::Full, MatchMode::Partial] as $mode) {
            $options = new SolverOptions(matchMode: $mode);
            if (!$missed) {
                $this->assertTrue($solver->equivalent($caseless, '/a['.$byte.$other.']/i', $options)->isEquivalent, $locale);
                $this->assertSame('A'.$other, $solver->subsetOf($caseless, '/a'.$byte.'/', $options)->counterExample, $locale);

                continue;
            }

            $this->assertRefused(static fn (): object => $solver->equivalent($caseless, '/a'.$byte.'/', $options), $locale);
            $this->assertRefused(static fn (): object => $solver->subsetOf($caseless, '/a'.$byte.'/', $options), $locale);
            $this->assertRefused(static fn (): object => $solver->subsetOf('/a'.$byte.'/', $caseless, $options), $locale);
            $this->assertRefused(static fn (): object => $solver->intersection($caseless, '/a'.$other.'/', $options), $locale);

            // The engine finds no string the language leaves out: none in
            // common, and a subset of a pattern the search reads whole,
            // answer for it.
            $this->assertTrue($solver->intersection($caseless, '/\Ab\z/', $options)->isEmpty, $locale);
            $this->assertTrue($solver->subsetOf($caseless, '/a[^b]/i', $options)->isSubset, $locale);
        }

        if ($missed) {
            $this->assertRefused(static fn (): object => $solver->matchEquivalent($caseless, '/a['.$byte.$other.']/i'), $locale);
            $this->assertRefused(static fn (): object => $solver->language($caseless), $locale);
            $this->assertRefused(static fn (): bool => $solver->acceptsPrefix($caseless, 'a'), $locale);
            // Wherever the byte stands.
            $this->assertRefused(static fn (): object => $solver->equivalent('/a'.$byte.'b/i', '/a['.$byte.$other.']b/i'), $locale);
        }

        // A pattern without the byte is still refused for a lookahead
        // looked for in the wrong place.
        try {
            $solver->equivalent('/(?=a)b?A/i', '/b?a/i');
            self::fail('An answer was given under '.$locale.'.');
        } catch (ComplexityException $exception) {
            $this->assertStringStartsWith('PCRE2 looks for the character a lookahead opening the pattern asserts', $exception->getMessage(), $locale);
        }
    }

    /**
     * @return iterable<string, array{locale: string, byte: string, other: string, missed: bool}>
     */
    public static function provideLocalesOfTwoCases(): iterable
    {
        yield 'KOI8-R' => ['locale' => 'ru_RU.KOI8-R', 'byte' => "\xFF", 'other' => "\xDF", 'missed' => true];
        yield 'Latin-9' => ['locale' => 'fr_FR.ISO8859-15', 'byte' => "\xFF", 'other' => "\xBE", 'missed' => true];
        yield 'a byte below 0xFF, Latin-1' => ['locale' => 'fr_FR.ISO8859-1', 'byte' => "\xE9", 'other' => "\xC9", 'missed' => false];
    }

    /**
     * The same reading on every machine, under the cases of KOI8-R given
     * under a name no machine sets: one character of 0xFF and the byte the
     * tables pair it with is the byte looked for alone.
     */
    #[Test]
    public function test_the_byte_and_the_case_the_given_tables_pair_it_with_are_found(): void
    {
        $given = 'xx_XX.LASTBYTEALONE';
        $cases = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $cases .= \chr(match ($byte) {
                0xFF => 0xDF,
                0xDF => 0xFF,
                default => $byte,
            });
        }
        CharacterTables::useTables($given, $cases);
        $target = PcreTarget::runtime()->withLocale($given);

        $pair = new ClassHir(CharSet::fromRanges([[0xDF, 0xDF], [0xFF, 0xFF]]), 3, 7);
        $repeated = new ConcatHir([new LiteralHir([0x61], 0, 1), new RepetitionHir($pair, 1, null, Greed::Greedy, 1, 8)], 0, 8);
        $this->assertSame($pair, LastByteLookedForAlone::in($repeated, $target, false));

        // The byte alone, another set of it, a pattern read as UTF-8, and
        // tables that give 0xFF no other case.
        foreach ([
            'the byte alone' => [new ClassHir(CharSet::single(0xFF)), $target, false],
            'with a third byte' => [new ClassHir(CharSet::fromRanges([[0x61, 0x61], [0xDF, 0xDF], [0xFF, 0xFF]])), $target, false],
            'under UTF' => [$pair, $target, true],
            'under C' => [$pair, PcreTarget::runtime()->withLocale(CharacterTables::BUILT_IN), false],
        ] as $name => [$hir, $under, $unicode]) {
            $this->assertNull(LastByteLookedForAlone::in($hir, $under, $unicode), $name);
        }
    }

    /**
     * @param \Closure(): (object|bool) $question
     */
    private function assertRefused(\Closure $question, string $locale): void
    {
        try {
            $answer = $question();
            self::fail(\sprintf('An answer was given under %s: %s.', $locale, json_encode($answer, \JSON_INVALID_UTF8_SUBSTITUTE)));
        } catch (ComplexityException $exception) {
            $this->assertSame(LastByteLookedForAlone::MESSAGE, $exception->getMessage(), $locale);
        }
    }
}
