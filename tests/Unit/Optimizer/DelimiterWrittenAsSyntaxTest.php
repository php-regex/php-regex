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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A delimiter that is also a character of regex syntax cannot be written as
 * that syntax inside the pattern: PHP ends the pattern at it, and its
 * escaped form is a literal. A rewrite that would write it there, a range
 * under "-", a "?" quantifier under "?", a possessive "+" under "+", is no
 * rewrite: the pattern comes back as written, and never as an error about
 * a pattern PHP compiles.
 */
final class DelimiterWrittenAsSyntaxTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'aa', 'b', 'd', 'e', 'x5', 'xa', 'Ab', 'abcd', 'zz', '-', '?', '+'];

    #[Test]
    #[DataProvider('provideRewritesTheDelimiterCannotHold')]
    public function test_a_rewrite_the_delimiter_cannot_hold_leaves_the_pattern_as_written(string $pattern, string $unreadable, string $readable, bool $possessive): void
    {
        // Oracle: the pattern compiles; the rewrite compiles under another
        // delimiter and matches what the pattern matches, but under the
        // pattern's own delimiter PHP refuses it.
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        $this->assertFalse(@preg_match($unreadable, ''), $unreadable);
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::allMatches($pattern, $subject), self::allMatches($readable, $subject), \sprintf('%s and %s differ on "%s".', $pattern, $readable, $subject));
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(possessive: $possessive));

        $this->assertSame($pattern, $result->optimized);
        $this->assertFalse($result->isChanged());
    }

    #[Test]
    public function test_the_analysis_reports_no_error_for_such_a_pattern(): void
    {
        $this->assertSame(1, preg_match('-[abcd]-', 'c'));

        $report = Regex::create(['cache' => null])->analyze('-[abcd]-');

        $this->assertSame([], $report->errors);
        $this->assertFalse($report->optimization->isChanged());
    }

    /**
     * A flag nothing reads goes with the body as written; where the library
     * cannot read back the body it would print, the pattern stays whole.
     */
    #[Test]
    #[DataProvider('provideUnreadFlagsBesideASpellingTheDelimiterEnds')]
    public function test_an_unread_flag_beside_a_spelling_the_delimiter_ends_raises_no_error(string $pattern, string $symbolic): void
    {
        // Oracle: the pattern compiles, the library's own spelling of its
        // body does not.
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        $this->assertFalse(@preg_match($symbolic, ''), $symbolic);

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern);

        $this->assertSame($pattern, $result->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, symbolic: string}>
     */
    public static function provideUnreadFlagsBesideASpellingTheDelimiterEnds(): iterable
    {
        yield 'a named group under ">"' => ['pattern' => ">(?'n'a)\\k'n'>s", 'symbolic' => ">(?<n>a)\\k'n'>s"];
        yield 'a script run under "_"' => ['pattern' => '_(*sr:Latin)a_s', 'symbolic' => '_(*script_run:Latin)a_s'];
    }

    /**
     * Where the body reads back, a flag nothing reads goes on its own when
     * the rest of the rewrite is refused.
     */
    #[Test]
    public function test_an_unread_flag_goes_where_the_body_reads_back(): void
    {
        foreach (['aa', 'aba', 'a', "a\na"] as $subject) {
            $this->assertSame(preg_match_all('/a+(?:b)?+a/m', $subject, $withFlag, \PREG_OFFSET_CAPTURE), preg_match_all('/a+(?:b)?+a/', $subject, $withoutFlag, \PREG_OFFSET_CAPTURE));
            $this->assertSame($withFlag, $withoutFlag);
        }

        $this->assertSame('/a+(?:b)?+a/', (new Optimizer(RegexParser::create(['cache' => null])))->optimize('/a+(?:b)?+a/m')->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, unreadable: string, readable: string, possessive: bool}>
     */
    public static function provideRewritesTheDelimiterCannotHold(): iterable
    {
        yield 'a range under a dash' => ['pattern' => '-[abcd]-', 'unreadable' => '-[a-d]-', 'readable' => '/[a-d]/', 'possessive' => false];
        yield 'a class of alternatives under a dash' => ['pattern' => '-(?:a|b|c)-', 'unreadable' => '-[a-c]-', 'readable' => '/[a-c]/', 'possessive' => false];
        yield 'an optional repeat under a question mark' => ['pattern' => '?xa{0,1}?', 'unreadable' => '?xa??', 'readable' => '/xa?/', 'possessive' => false];
        yield 'a possessive repeat under a plus' => ['pattern' => '+[A-Za-z]*+', 'unreadable' => '+[A-Za-z]*++', 'readable' => '/[A-Za-z]*+/', 'possessive' => true];
    }

    /**
     * @return array<mixed>|false
     */
    private static function allMatches(string $pattern, string $subject): array|false
    {
        if (false === preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE)) {
            return false;
        }

        return $matches;
    }
}
