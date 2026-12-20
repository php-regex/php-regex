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

namespace PHPRegex\Tests\Unit\Parser\Printer;

use PHPRegex\Parser\Printer\PatternFormatter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The body of a script run, "(*sr:...)", is a pattern x reads like any
 * other: the formatter that adds x, or the compactor that drops it, writes
 * that body again as it does a group's, and the pattern matches what it
 * matched.
 */
final class ScriptRunLayoutTest extends TestCase
{
    private const SUBJECTS = ['', 'a', ' a', 'a ', ' ', 'b', 'ab', 'a b', '#', 'a#', "a\n", 'ba ', 'Ab', 'aB'];

    #[Test]
    #[DataProvider('provideScriptRuns')]
    public function test_the_body_of_a_script_run_keeps_its_matches_once_laid_out_or_compacted(string $pattern, string $method, string $expected): void
    {
        $tree = RegexParser::create(['cache' => null])->parse($pattern);
        $formatter = new PatternFormatter(4);
        $result = 'compact' === $method ? $formatter->compact($tree) : $formatter->format($tree);

        $this->assertNull($result->refusal);
        $this->assertSame($expected, $result->pattern);
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::allMatches($pattern, $subject), self::allMatches($expected, $subject), \sprintf('%s and %s differ on "%s".', $pattern, $expected, $subject));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, method: string, expected: string}>
     */
    public static function provideScriptRuns(): iterable
    {
        yield 'a space x would skip, compacted' => ['pattern' => '/(*sr: a)/x', 'method' => 'compact', 'expected' => '/(*sr:a)/'];
        yield 'a comment x would skip, compacted' => ['pattern' => "/(*sr:a # c\n|b)/x", 'method' => 'compact', 'expected' => '/(*sr:a|b)/'];
        yield 'an atomic script run, compacted' => ['pattern' => '/(*asr: a | b )c/x', 'method' => 'compact', 'expected' => '/(*asr:a|b)c/'];
        yield 'an inline flag the body holds, compacted' => ['pattern' => '/(*sr: (?i) a ) a/x', 'method' => 'compact', 'expected' => '/(*sr:(?i)a)a/'];
        yield 'an inline flag the body holds, laid out' => ['pattern' => '/(*sr:(?i)| )a/', 'method' => 'format', 'expected' => "/\n    (*sr:(?i)|\\ )\n    a\n/x"];
        yield 'a space x would skip, laid out' => ['pattern' => '/(*sr:a| )/', 'method' => 'format', 'expected' => "/\n    (*sr:a|\\ )\n/x"];
        yield 'a hash x would read as a comment, laid out' => ['pattern' => '/x(*sr:a#)/', 'method' => 'format', 'expected' => "/\n    x\n    (*sr:a\\#)\n/x"];
    }

    /**
     * @return array<mixed>|false
     */
    private static function allMatches(string $pattern, string $subject): array|false
    {
        if (false === @preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE)) {
            return false;
        }

        return $matches;
    }
}
