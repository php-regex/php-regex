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
     * Where the body reads back, a flag nothing reads goes on its own when
     * the rest of the rewrite is refused. A body PHP reads under its
     * delimiter is printed in a spelling that holds no delimiter, where the
     * symbolic spelling would end the pattern: "(?'n'a)" stays so under
     * ">", "(*sr:" under "_", and the flag goes all the same.
     */
    #[Test]
    #[DataProvider('provideUnreadFlagsTheBodyReadsBackWithout')]
    public function test_an_unread_flag_goes_where_the_body_reads_back(string $pattern, string $expected, ?string $symbolic): void
    {
        // Oracle: the pattern and the one without the flag find the same
        // matches, and the symbolic spelling of the body does not compile.
        $this->assertNotFalse(@preg_match($expected, ''), $expected);
        foreach (['aa', 'aba', 'a', "a\na"] as $subject) {
            $this->assertSame(preg_match_all($pattern, $subject, $withFlag, \PREG_OFFSET_CAPTURE), preg_match_all($expected, $subject, $withoutFlag, \PREG_OFFSET_CAPTURE));
            $this->assertSame($withFlag, $withoutFlag);
        }
        if (null !== $symbolic) {
            $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
            $this->assertFalse(@preg_match($symbolic, ''), $symbolic);
        }

        $this->assertSame($expected, (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, symbolic: ?string}>
     */
    public static function provideUnreadFlagsTheBodyReadsBackWithout(): iterable
    {
        yield 'a possessive group after a repeat' => ['pattern' => '/a+(?:b)?+a/m', 'expected' => '/a+(?:b)?+a/', 'symbolic' => null];
        yield 'a named group under ">"' => ['pattern' => ">(?'n'a)\\k'n'>s", 'expected' => ">(?'n'a)\\k'n'>", 'symbolic' => ">(?<n>a)\\k'n'>s"];
        yield 'a script run under "_"' => ['pattern' => '_(*sr:Latin)a_s', 'expected' => '_(*sr:Latin)a_', 'symbolic' => '_(*script_run:Latin)a_s'];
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
