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
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where the library's spelling of a name, a reference, a call, a script run
 * or a group holds the delimiter, "(?<n>" under ">", "(*script_run:" under
 * "_", "(?:" under "?", every printer writes a spelling without it: PHP
 * would end the pattern there.
 */
final class SpellingUnderDelimiterTest extends TestCase
{
    use PcreGates;

    private const SUBJECTS = ['', 'a', 'aa', 'ab', 'ac', 'bc', 'aab', 'abc', 'cab'];

    #[Test]
    #[DataProvider('provideSpellings')]
    public function test_every_printer_writes_a_spelling_the_delimiter_does_not_end(string $pattern, string $library, string $normalized): void
    {
        $this->requiresPhpReading($pattern);

        // Oracle: the pattern compiles under its delimiter, the library's
        // usual spelling does not.
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        $this->assertFalse(@preg_match($library, ''), $library);

        $tree = RegexParser::create(['cache' => null])->parse($pattern);

        $this->assertSame($pattern, $tree->accept(PatternPrinter::asWritten()));
        $this->assertSame($normalized, $tree->accept(PatternPrinter::normalized()));
        $this->assertSame($normalized, $tree->accept(PatternPrinter::pretty()));
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::allMatches($pattern, $subject), self::allMatches($normalized, $subject), \sprintf('%s and %s differ on "%s".', $pattern, $normalized, $subject));
        }
    }

    #[Test]
    public function test_the_formatter_writes_a_script_run_by_its_short_name_under_an_underscore(): void
    {
        $this->assertSame(1, preg_match('_(*sr: a)_x', 'a'));
        $this->assertSame(1, preg_match('_(*sr:a)_', 'a'));

        $tree = RegexParser::create(['cache' => null])->parse('_(*sr: a)_x');

        $this->assertSame('_(*sr:a)_', (new PatternFormatter())->compact($tree)->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, library: string, normalized: string}>
     */
    public static function provideSpellings(): iterable
    {
        yield 'a call by name under ">"' => ['pattern' => ">(?'n'a)\\g'n'>", 'library' => '>(?<n>a)\g<n>>', 'normalized' => ">(?'n'a)\\g'n'>"];
        yield 'a call by number under ">"' => ['pattern' => ">(a)\\g'1'>", 'library' => '>(a)\g<1>>', 'normalized' => ">(a)\\g'1'>"];
        yield 'a reference by name under ">"' => ['pattern' => ">(?'n'a)(?P=n)>", 'library' => '>(?<n>a)\k<n>>', 'normalized' => ">(?'n'a)\\k{n}>"];
        yield 'a reference by a name past ASCII under ">"' => ['pattern' => ">(?'é'a)(?P=é)>u", 'library' => '>(?<é>a)\k<é>>u', 'normalized' => ">(?'é'a)\\k{é}>u"];
        yield 'a quoted reference under ">"' => ['pattern' => ">(?'n'a)\\k'n'>", 'library' => ">(?<n>a)\\k'n'>", 'normalized' => ">(?'n'a)\\k'n'>"];
        yield 'a script run under "_"' => ['pattern' => '_(*sr:Latin)a_', 'library' => '_(*script_run:Latin)a_', 'normalized' => '_(*sr:Latin)a_'];
        yield 'an atomic script run under "_"' => ['pattern' => '_(*asr:Latin)a_', 'library' => '_(*atomic_script_run:Latin)a_', 'normalized' => '_(*asr:Latin)a_'];
        yield 'a group "n" keeps from capturing under "?"' => ['pattern' => '?(a|b)c?n', 'library' => '?(?:a|b)c?n', 'normalized' => '?(a|b)c?n'];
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
