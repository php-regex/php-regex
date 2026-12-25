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

use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Without u PCRE reads bytes, and "\B" holds between the two bytes of "é",
 * where a target that reads characters never stands. The engine reads the
 * pattern as the target does under "(*UTF)", which reads characters and
 * keeps "\w" to ASCII.
 */
final class NotWordBoundaryWarningTest extends TestCase
{
    /**
     * @param int $at where the "\B" stands in the pattern
     */
    #[Test]
    #[DataProvider('provideBoundariesInsideACharacter')]
    public function test_a_boundary_that_may_hold_inside_a_character_is_warned_of(string $pattern, string $subject, int $at): void
    {
        $this->assertNotSame(self::found(self::byCharacters($pattern), $subject), self::found($pattern, $subject));

        foreach (self::dialectsThatCarry($pattern) as $dialect) {
            $result = Regex::create()->transpile($pattern, $dialect);
            $warnings = $result->warnings;

            $this->assertCount(1, preg_grep('/outside ASCII/', $warnings) ?: [], $dialect);
            // JavaScript reads UTF-16 units without its u or v flag, and a property asks for u.
            $stands = 'javascript' === $dialect && !str_contains($result->flags, 'u') ? 'stands inside one past U+FFFF alone' : 'never stands';
            $warning = \sprintf('Without the u flag "\B" at offset %d also holds between two bytes of a character in PCRE, where this target %s, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. ', $at, $stands);
            $this->assertStringContainsString($warning, implode("\n", $warnings), $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, at: int}>
     */
    public static function provideBoundariesInsideACharacter(): iterable
    {
        yield 'alone' => ['pattern' => '/\B/', 'subject' => 'aé', 'at' => 0];
        yield 'before what may match nothing' => ['pattern' => '/\Ba*/', 'subject' => 'aé', 'at' => 0];
        yield 'before a group repeated no time' => ['pattern' => '/\B(?:a){0}/', 'subject' => 'aé', 'at' => 0];
        yield 'before a class that takes no byte of one' => ['pattern' => '/\B[^"\x80-\xFF]*/', 'subject' => 'aé', 'at' => 0];
        yield 'after what may match nothing' => ['pattern' => '/(a|)\B/', 'subject' => 'xéx', 'at' => 4];
        yield 'in a group, the second of two' => ['pattern' => '/a\B|(?:\B)/', 'subject' => 'xé', 'at' => 7];
        yield 'in a repeated group' => ['pattern' => '/(?:-?\B)+/', 'subject' => 'aé', 'at' => 5];
        yield 'in a lookahead' => ['pattern' => '/(?=\B)b?/', 'subject' => 'aéb', 'at' => 3];
        yield 'before a lookahead that refuses a character' => ['pattern' => '/\B(?!a)/', 'subject' => 'aé', 'at' => 0];
        yield 'before a property, which JavaScript reads under u' => ['pattern' => '/\B-?(?:\p{Nd}x)?/', 'subject' => 'aé', 'at' => 0];
        yield 'after a lookbehind that refuses a character' => ['pattern' => '/(?<!b)\B/', 'subject' => 'aé', 'at' => 6];
    }

    /**
     * Beside a character of ASCII, a whole character, a word boundary or an
     * end, "\B" is asked between two characters alone.
     */
    #[Test]
    #[DataProvider('provideBoundariesBetweenCharacters')]
    public function test_a_boundary_that_holds_between_characters_alone_is_not_warned_of(string $pattern): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::found(self::byCharacters($pattern), $subject), self::found($pattern, $subject), $subject);
        }

        foreach (self::dialectsThatCarry($pattern) as $dialect) {
            $this->assertSame([], preg_grep('/outside ASCII/', Regex::create()->transpile($pattern, $dialect)->warnings), $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideBoundariesBetweenCharacters(): iterable
    {
        yield 'before a letter' => ['pattern' => '/\Ba/'];
        yield 'before a letter outside ASCII' => ['pattern' => '/\Bé/'];
        yield 'after a letter' => ['pattern' => '/a\B/'];
        yield 'after a letter and what may match nothing' => ['pattern' => '/a+(?:b)?\B/'];
        yield 'after a letter outside ASCII' => ['pattern' => '/é\B/'];
        yield 'before digits' => ['pattern' => '/\B\d{1,3}/'];
        yield 'between a letter and what may match nothing' => ['pattern' => '/a\Bb*/'];
        yield 'a separator of thousands' => ['pattern' => '/\B(?=(\d{3})+(?!\d))/'];
        yield 'after a letter behind' => ['pattern' => '/(?<=a)\B/'];
        yield 'at the start' => ['pattern' => '/^\B-?/'];
        yield 'at the end' => ['pattern' => '/-?\B$/'];
        yield 'in a lookahead that must fail' => ['pattern' => '/(?!\B)a?/'];
        yield 'each branch beside a letter' => ['pattern' => '/(?:a\B|\Bb)/'];
    }

    /**
     * A set that takes one byte of a character has the warning already, and
     * a pattern has one: adding u settles both.
     */
    #[Test]
    public function test_a_pattern_has_one_warning_on_the_characters_outside_ascii(): void
    {
        $this->assertNotSame(self::found(self::byCharacters('/.\B/'), 'é'), self::found('/.\B/', 'é'));

        foreach (['/.\B/' => '"."', '/\B.?/' => '"\B"', '/\B\B/' => '"\B"'] as $pattern => $named) {
            $warnings = array_filter(Regex::create()->transpile($pattern, 'javascript')->warnings, static fn (string $warning): bool => str_contains($warning, 'outside ASCII'));

            $this->assertCount(1, $warnings, $pattern);
            $this->assertStringStartsWith('Without the u flag '.$named.' at offset 0 ', implode("\n", $warnings));
        }
    }

    #[Test]
    public function test_a_boundary_under_u_is_not_warned_of(): void
    {
        $this->assertSame(1, preg_match('/\B/u', 'aé', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame([['', 1]], $matches);

        $this->assertSame([], Regex::create()->transpile('/\B/u', 'javascript')->warnings);
    }

    /**
     * Go and Rust have no lookaround.
     *
     * @return list<string>
     */
    private static function dialectsThatCarry(string $pattern): array
    {
        return ['javascript', 'html_pattern', 'python', ...(1 === preg_match('/\(\?<?[=!]/', $pattern) ? [] : ['go', 'rust'])];
    }

    private static function byCharacters(string $pattern): string
    {
        return $pattern[0].'(*UTF)'.substr($pattern, 1);
    }

    /**
     * Every match, with the offset of each group, or null where the engine
     * gives up.
     */
    private static function found(string $pattern, string $subject): ?string
    {
        return false === preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? null : serialize($matches);
    }

    /**
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = $last = [''];
        for ($length = 1; $length <= 4; $length++) {
            $longer = [];
            foreach ($last as $subject) {
                foreach (['a', 'b', '-', '1', 'é'] as $character) {
                    $longer[] = $subject.$character;
                }
            }

            array_push($subjects, ...$longer);
            $last = $longer;
        }

        return $subjects;
    }
}
