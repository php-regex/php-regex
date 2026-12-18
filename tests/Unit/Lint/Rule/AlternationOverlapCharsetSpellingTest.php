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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The message of a character-set overlap names the two branches that
 * overlap, spelled as the pattern holds them: a pattern holding three
 * alternations that each overlap, as a quoted-string matcher does, gives
 * three findings a reader tells apart.
 */
final class AlternationOverlapCharsetSpellingTest extends TestCase
{
    /**
     * @param array{string, string} $subjects a subject each branch starts, both with one character
     * @param int                   $offset   where the alternation starts in the body
     */
    #[Test]
    #[DataProvider('provideOverlaps')]
    public function test_the_message_names_the_two_branches_that_overlap(string $pattern, string $first, string $second, string $flags, array $subjects, int $offset): void
    {
        // The oracle: each branch, as the message quotes it, takes its
        // subject, and the two subjects start with the same character.
        $this->assertSame(1, preg_match('/^(?:'.$first.')/'.$flags, $subjects[0]), $first);
        $this->assertSame(1, preg_match('/^(?:'.$second.')/'.$flags, $subjects[1]), $second);
        $this->assertSame(1, preg_match('/^(.)/s'.$flags, $subjects[0], $lead));
        $this->assertSame(1, preg_match('/^(.)/s'.$flags, $subjects[1], $other));
        $this->assertSame($lead[1], $other[1]);

        $message = $this->charsetOverlapMessages($pattern)[0] ?? null;

        $this->assertNotNull($message, $pattern);
        $this->assertSame(
            \sprintf('Alternation at offset %d has branches "%s" and "%s" with overlapping character sets, which may cause unnecessary backtracking.', $offset, $first, $second),
            $message,
            $pattern,
        );
    }

    #[Test]
    public function test_three_alternations_that_each_overlap_give_three_findings_a_reader_tells_apart(): void
    {
        // One quoted-string matcher per kind of quote, as a changelog
        // parser writes them: each holds one alternation whose branches
        // overlap on the backslash.
        $pattern = '/^\[([^]]+)\]: *(\S+(?: +(?:"(?:[^"]|\\\\.)+"|\'(?:[^\']|\\\\.)+\'|\((?:[^()]|\\\\.)+\)))?)\s*\Z/m';

        $messages = $this->charsetOverlapMessages($pattern);

        $this->assertCount(3, $messages, $pattern);
        $this->assertSame(array_unique($messages), $messages, 'The three findings tell their alternation apart.');
    }

    /**
     * A long branch is quoted on thirty columns at most, as the reader sees
     * it, its escapes counted, and never cut inside one.
     */
    #[Test]
    #[DataProvider('provideLongBranches')]
    public function test_a_long_branch_is_quoted_on_thirty_columns_at_most(string $pattern, string $subject, string $quoted): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: '.$pattern);

        $message = $this->charsetOverlapMessages($pattern)[0] ?? '';

        $this->assertStringStartsWith('Alternation at offset 3 has branches "'.$quoted.'" and ', $message);
        $this->assertLessThanOrEqual(31, mb_strlen($quoted));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, quoted: string}>
     */
    public static function provideLongBranches(): iterable
    {
        yield 'text' => ['pattern' => '/(?:abcdefghijklmnopqrstuvwxyz0123456789|a+)+!/', 'subject' => 'aa!', 'quoted' => 'abcdefghijklmnopqrstuvwxyz0123…'];
        yield 'bytes past ASCII without u' => ['pattern' => '/(?:'.str_repeat("\xE9", 30)."|\xE9+)+\x01/", 'subject' => "\xE9\x01", 'quoted' => str_repeat('\xE9', 7).'…'];
        yield 'hidden characters under u' => ['pattern' => '/(?:'.str_repeat("\u{202E}", 30)."|\u{202E}+)+\u{202E}/u", 'subject' => "\u{202E}\u{202E}", 'quoted' => str_repeat('\x{202E}', 3).'…'];
    }

    #[Test]
    public function test_a_tree_without_its_source_quotes_the_branches_as_printed(): void
    {
        $this->assertSame(1, preg_match('/^\d+/', '3'));
        $this->assertSame(1, preg_match('/^[0-4]a/', '3a'));

        $ast = Regex::create(['cache' => null])->parse('/(?:\d+|[0-4]a)+/');
        $linter = new PatternLinter();
        $issues = $linter->analyze(new RegexNode($ast->pattern, $ast->flags, $ast->delimiter, $ast->startPosition, $ast->endPosition));

        $messages = array_values(array_filter(array_map(static fn ($issue): string => $issue->message, $issues), static fn (string $message): bool => str_contains($message, 'with overlapping character sets')));

        $this->assertSame(['Alternation at offset 3 has branches "\\d+" and "[0-4]a" with overlapping character sets, which may cause unnecessary backtracking.'], $messages);
    }

    /**
     * @return iterable<string, array{pattern: string, first: string, second: string, flags: string, subjects: array{string, string}, offset: int}>
     */
    public static function provideOverlaps(): iterable
    {
        yield 'a negated class beside an escaped backslash' => [
            'pattern' => '/(?:"(?:[^"]|\\\\.)+")+/',
            'first' => '[^"]',
            'second' => '\\\\.',
            'flags' => '',
            'subjects' => ['\\', '\\a'],
            'offset' => 7,
        ];
        // Under u a character is spelled as written, as the literal
        // findings print it.
        yield 'a character past ASCII under u' => [
            'pattern' => '/(?:é+|\w)+/u',
            'first' => 'é+',
            'second' => '\w',
            'flags' => 'u',
            'subjects' => ['é', 'é'],
            'offset' => 3,
        ];
        // Without u each byte past ASCII is "\xHH".
        yield 'a byte past ASCII without u' => [
            'pattern' => "/(?:[\xE0-\xEF]+|\xE9)+/",
            'first' => '[\xE0-\xEF]+',
            'second' => '\xE9',
            'flags' => '',
            'subjects' => ["\xE9", "\xE9"],
            'offset' => 3,
        ];
        // Under x the layout is no part of the branch: a branch laid out
        // over lines is quoted without its line breaks and indentation,
        // which would fill the thirty columns before its first atom.
        yield 'branches laid out over lines under x' => [
            'pattern' => "/(?:\n    (?:\n        @class\\( [^()]* \\)\n    )\n    |\n    (?:\n        [\\w@]+ = \"[^\"]*\"\n    )\n)+!/x",
            'first' => '(?:@class\([^()]*\))',
            'second' => '(?:[\w@]+="[^"]*")',
            'flags' => 'x',
            'subjects' => ['@class()', '@a=""'],
            'offset' => 3,
        ];
        yield 'a comment under x' => [
            'pattern' => "/(?: \\d+ # the digits\n | [0-4] a # a digit, then a\n )+!/x",
            'first' => '\d+',
            'second' => '[0-4]a',
            'flags' => 'x',
            'subjects' => ['3', '3a'],
            'offset' => 3,
        ];
        // A comment group is no part of the branch either, with or
        // without x.
        yield 'a comment group' => [
            'pattern' => '/(?:\d+(?#the digits)|[0-4](?#a digit, then)a)+!/',
            'first' => '\d+',
            'second' => '[0-4]a',
            'flags' => '',
            'subjects' => ['3', '3a'],
            'offset' => 3,
        ];
        // What x does not ignore stays: an escaped space, and a space in a
        // class, which only xx drops.
        yield 'an escaped space and a class holding a space under x' => [
            'pattern' => '/(?: [ x] y | \  z )+!/x',
            'first' => '[ x]y',
            'second' => '\ z',
            'flags' => 'x',
            'subjects' => [' y', ' z'],
            'offset' => 3,
        ];
    }

    /**
     * @return list<string>
     */
    private function charsetOverlapMessages(string $pattern): array
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));

        $messages = [];
        foreach ($issues as $issue) {
            if (str_contains($issue->message, 'with overlapping character sets')) {
                $messages[] = $issue->message;
            }
        }

        return $messages;
    }
}
