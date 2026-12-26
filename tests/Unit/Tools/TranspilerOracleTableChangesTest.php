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

namespace PHPRegex\Tests\Unit\Tools;

use PHPRegex\Tests\Integration\Transpiler\Oracle\DifferentialRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where PCRE2 and the engine a pattern is transpiled for read a property
 * atom otherwise, only the characters that property gained or lost between
 * their two Unicode versions, as a run measured them, are left out of the
 * comparison: any other is a divergence, and so is one of them on another
 * property.
 */
final class TranspilerOracleTableChangesTest extends TestCase
{
    /**
     * @param string       $atom        the property, as a pattern writes it
     * @param list<string> $differing   the characters the two read otherwise
     * @param list<string> $unexplained those no recorded change explains
     */
    #[Test]
    #[DataProvider('provideCharactersReadOtherwise')]
    public function test_a_character_read_otherwise_is_left_out_only_where_its_change_is_recorded(string $atom, array $differing, ?string $pcreUnicode, ?string $engineUnicode, array $unexplained): void
    {
        // Oracle, PCRE2 10.48 to 10.50 (Unicode 17): "\p{Newa}" takes U+0951,
        // "\p{Nandinagari}" too and U+0952 not, and U+0301 is in the
        // extensions of Greek, neither in the script nor in Thai.
        if (str_starts_with(\PCRE_VERSION, '10.48 ') || str_starts_with(\PCRE_VERSION, '10.49 ') || str_starts_with(\PCRE_VERSION, '10.50 ')) {
            $this->assertSame([1, 1, 0], [preg_match('/\p{Newa}/u', "\u{951}"), preg_match('/\p{Nandinagari}/u', "\u{951}"), preg_match('/\p{Nandinagari}/u', "\u{952}")]);
            $this->assertSame([1, 1, 0], [preg_match('/\p{Grek}/u', "\u{301}"), preg_match('/\p{scx:Latn}/u', "\u{301}"), preg_match('/\p{sc=Grek}/u', "\u{301}")]);
            $this->assertSame([1, 0, 0], [preg_match('/\p{Greek}/u', "\u{301}"), preg_match('/\p{sc:Greek}/u', "\u{301}"), preg_match('/\p{Thai}/u', "\u{301}")]);
        }

        $this->assertSame($unexplained, DifferentialRun::unexplained($atom, array_fill_keys($differing, true), $pcreUnicode, $engineUnicode));
    }

    /**
     * @return iterable<string, array{atom: string, differing: list<string>, pcreUnicode: ?string, engineUnicode: ?string, unexplained: list<string>}>
     */
    public static function provideCharactersReadOtherwise(): iterable
    {
        $newa = ["\u{951}", "\u{952}", "\u{1CD5}", "\u{1CD7}", "\u{1CD8}", "\u{1CEB}"];

        yield 'the six characters Unicode 17 gives Newa, against tables of 16' => ['atom' => '\p{Newa}', 'differing' => $newa, 'pcreUnicode' => '17.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => []];
        yield 'one more character beside them' => ['atom' => '\p{Newa}', 'differing' => [...$newa, "\u{915}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => ["\u{915}"]];
        yield 'the same characters, tables of one version' => ['atom' => '\p{Newa}', 'differing' => ["\u{951}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{951}"]];
        yield 'the same characters, the pair the other way round' => ['atom' => '\p{Newa}', 'differing' => ["\u{951}"], 'pcreUnicode' => '16.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{951}"]];
        yield 'a pair no run measured' => ['atom' => '\p{Greek}', 'differing' => ["\u{301}"], 'pcreUnicode' => '15.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{301}"]];
        yield 'U+0301, against tables of 17' => ['atom' => '\p{Greek}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
        yield 'U+0301 on another property' => ['atom' => '\p{Thai}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{301}"]];
        yield 'U+0301 on the script, which keeps its characters' => ['atom' => '\p{Script=Greek}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{301}"]];
        yield 'a character of Newa on a word character' => ['atom' => '\w', 'differing' => ["\u{951}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => ["\u{951}"]];
        yield 'the one Nandinagari gains, and one it does not' => ['atom' => '\p{Nandinagari}', 'differing' => ["\u{951}", "\u{952}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => ["\u{952}"]];
        yield 'the script negated' => ['atom' => '\P{latin}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => []];
        yield 'the script negated inside' => ['atom' => '\p{^Osage}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => []];
        yield 'the extensions named' => ['atom' => '\P{Script_Extensions=Cyrillic}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
        yield 'the extensions by their short name' => ['atom' => '\p{ scx : newa }', 'differing' => ["\u{1CD7}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => []];
        yield 'the extensions of a script by its four letters' => ['atom' => '\p{scx=Grek}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
        yield 'the extensions of a script by its four letters, past a colon' => ['atom' => '\p{scx:Latn}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
        yield 'a script by its four letters alone' => ['atom' => '\p{Grek}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
        yield 'U+0301 on a script by its four letters, which keeps its characters' => ['atom' => '\p{sc=Grek}', 'differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{301}"]];
        yield 'an engine that does not say' => ['atom' => '\p{Newa}', 'differing' => ["\u{951}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => null, 'unexplained' => ["\u{951}"]];
        yield 'a release the library does not map' => ['atom' => '\p{Greek}', 'differing' => ["\u{301}"], 'pcreUnicode' => null, 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{301}"]];
        yield 'nothing read otherwise' => ['atom' => '\p{Newa}', 'differing' => [], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
    }
}
