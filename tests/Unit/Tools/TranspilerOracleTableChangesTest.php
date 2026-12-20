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
 * atom otherwise, only the characters whose properties changed between
 * their two Unicode versions, as a run measured them, are left out of the
 * comparison: any other is a divergence.
 */
final class TranspilerOracleTableChangesTest extends TestCase
{
    /**
     * @param list<string> $differing   the characters the two read otherwise
     * @param list<string> $unexplained those no recorded change explains
     */
    #[Test]
    #[DataProvider('provideCharactersReadOtherwise')]
    public function test_a_character_read_otherwise_is_left_out_only_where_its_change_is_recorded(array $differing, ?string $pcreUnicode, ?string $engineUnicode, array $unexplained): void
    {
        // Oracle, PCRE2 10.48 to 10.50 (Unicode 17): "\p{Newa}" takes U+0951.
        if (str_starts_with(\PCRE_VERSION, '10.48 ') || str_starts_with(\PCRE_VERSION, '10.49 ') || str_starts_with(\PCRE_VERSION, '10.50 ')) {
            $this->assertSame(1, preg_match('/\p{Newa}/u', "\u{951}"));
        }

        $this->assertSame($unexplained, DifferentialRun::unexplained(array_fill_keys($differing, true), $pcreUnicode, $engineUnicode));
    }

    /**
     * @return iterable<string, array{differing: list<string>, pcreUnicode: ?string, engineUnicode: ?string, unexplained: list<string>}>
     */
    public static function provideCharactersReadOtherwise(): iterable
    {
        $newa = ["\u{951}", "\u{952}", "\u{1CD5}", "\u{1CD7}", "\u{1CD8}", "\u{1CEB}"];

        yield 'the six characters Unicode 17 gives Newa, against tables of 16' => ['differing' => $newa, 'pcreUnicode' => '17.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => []];
        yield 'one more character beside them' => ['differing' => [...$newa, "\u{915}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '16.0.0', 'unexplained' => ["\u{915}"]];
        yield 'the same characters, tables of one version' => ['differing' => ["\u{951}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{951}"]];
        yield 'the same characters, the pair the other way round' => ['differing' => ["\u{951}"], 'pcreUnicode' => '16.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{951}"]];
        yield 'a pair no run measured' => ['differing' => ["\u{301}"], 'pcreUnicode' => '15.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{301}"]];
        yield 'U+0301, against tables of 17' => ['differing' => ["\u{301}"], 'pcreUnicode' => '14.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
        yield 'an engine that does not say' => ['differing' => ["\u{951}"], 'pcreUnicode' => '17.0.0', 'engineUnicode' => null, 'unexplained' => ["\u{951}"]];
        yield 'a release the library does not map' => ['differing' => ["\u{301}"], 'pcreUnicode' => null, 'engineUnicode' => '17.0.0', 'unexplained' => ["\u{301}"]];
        yield 'nothing read otherwise' => ['differing' => [], 'pcreUnicode' => '17.0.0', 'engineUnicode' => '17.0.0', 'unexplained' => []];
    }
}
