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
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A shorthand reads Unicode under UCP, which the u modifier and "(*UCP)"
 * turn on, and "(*UTF)" does not: under "(*UTF)" alone "\w" matches ASCII
 * only, under "(*UCP)" without UTF it matches a byte past ASCII as the
 * code point it is, "\xE9" (é) for "\w". No byte past ASCII is a decimal
 * digit, so "\d" stays ASCII under "(*UCP)" until UTF is on.
 */
final class ShorthandUnderStartOptionsTest extends TestCase
{
    use PcreGates;

    private const ID = 'regex.lint.unicode.shorthandWithoutU';

    #[Test]
    #[DataProvider('provideShorthandsThatReadPastAscii')]
    public function test_a_shorthand_that_matches_past_ascii_is_not_reported(string $pattern, string $subject): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50, and PHP 8.2 / PCRE2 10.40: the
        // shorthand matches a character past ASCII.
        $this->assertSame(1, preg_match($pattern, $subject));

        $this->assertNotContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideShorthandsThatReadPastAscii(): iterable
    {
        yield 'word under (*UCP)' => ['pattern' => '/(*UCP)\w/', 'subject' => "\xE9"];
        yield 'space under (*UCP)' => ['pattern' => '/(*UCP)\s/', 'subject' => "\xA0"];
        yield 'digit under (*UTF)(*UCP)' => ['pattern' => '/(*UTF)(*UCP)\d/', 'subject' => "\u{661}"];
        yield 'word under the u modifier' => ['pattern' => '/\w/u', 'subject' => 'é'];
    }

    #[Test]
    #[DataProvider('provideShorthandsThatMatchAsciiOnly')]
    public function test_a_shorthand_that_matches_ascii_only_is_reported(string $pattern, string $subject): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50, and PHP 8.2 / PCRE2 10.40: the
        // shorthand refuses the character past ASCII.
        $this->assertSame(0, preg_match($pattern, $subject));

        $this->assertContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideShorthandsThatMatchAsciiOnly(): iterable
    {
        yield 'word under (*UTF)' => ['pattern' => '/(*UTF)\w/', 'subject' => 'é'];
        yield 'space under (*UTF)' => ['pattern' => '/(*UTF)\s/', 'subject' => "\u{A0}"];
        yield 'digit under (*UTF)' => ['pattern' => '/(*UTF)\d/', 'subject' => "\u{661}"];
        yield 'digit under (*UCP) without UTF' => ['pattern' => '/(*UCP)\d/', 'subject' => "\xB2"];
        yield 'word without an option' => ['pattern' => '/\w/', 'subject' => "\xE9"];
    }

    /**
     * The options of "a" keep a shorthand to ASCII under (*UCP): "(?aW)"
     * restricts \w, "(?aS)" \s, "(?aD)" \d and "(?a)" all three, from where
     * they stand to the end of their group. Their other letters, "(?aP)" for
     * the POSIX classes and "(?aT)" for their digits, leave the shorthands.
     */
    #[Test]
    #[DataProvider('provideShorthandsUnderTheOptionsOfA')]
    public function test_a_shorthand_the_options_of_a_keep_to_ascii_is_reported_under_ucp(string $pattern, string $subject, int $matches, bool $reported): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: the shorthand reads the character
        // past ASCII, or refuses it.
        $this->assertSame($matches, preg_match($pattern, $subject));
        if ($reported) {
            $this->assertContains(self::ID, $this->issueIds($pattern));
        } else {
            $this->assertNotContains(self::ID, $this->issueIds($pattern));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, matches: int, reported: bool}>
     */
    public static function provideShorthandsUnderTheOptionsOfA(): iterable
    {
        yield 'word under (?aW)' => ['pattern' => '/(*UCP)(?aW)\w/', 'subject' => "\xE9", 'matches' => 0, 'reported' => true];
        yield 'space under (?aS)' => ['pattern' => '/(*UCP)(?aS)\s/', 'subject' => "\xA0", 'matches' => 0, 'reported' => true];
        yield 'word under (?a)' => ['pattern' => '/(*UCP)(?a)\w/', 'subject' => "\xE9", 'matches' => 0, 'reported' => true];
        yield 'digit under (?aD) with UTF' => ['pattern' => '/(*UTF)(*UCP)(?aD)\d/', 'subject' => "\u{661}", 'matches' => 0, 'reported' => true];
        yield 'word in the branch after (?aW)' => ['pattern' => '/(*UCP)(?aW)x|\w/', 'subject' => "\xE9", 'matches' => 0, 'reported' => true];
        yield 'word under (?aD)' => ['pattern' => '/(*UCP)(?aD)\w/', 'subject' => "\xE9", 'matches' => 1, 'reported' => false];
        yield 'word under (?aP)' => ['pattern' => '/(*UCP)(?aP)\w/', 'subject' => "\xE9", 'matches' => 1, 'reported' => false];
        yield 'word under (?aT)' => ['pattern' => '/(*UCP)(?aT)\w/', 'subject' => "\xE9", 'matches' => 1, 'reported' => false];
        yield 'word after (?aW) is turned off' => ['pattern' => '/(*UCP)(?aW)(?-aW)\w/', 'subject' => "\xE9", 'matches' => 1, 'reported' => false];
        yield 'word after the group (?aW) is scoped to' => ['pattern' => '/(*UCP)(?aW:x)\w/', 'subject' => "x\xE9", 'matches' => 1, 'reported' => false];
    }

    /**
     * @return list<string>
     */
    private function issueIds(string $pattern): array
    {
        $linter = new PatternLinter(rules: ['unicode.shorthandWithoutU' => true]);
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));

        return array_map(static fn ($issue): string => $issue->id, $issues);
    }
}
