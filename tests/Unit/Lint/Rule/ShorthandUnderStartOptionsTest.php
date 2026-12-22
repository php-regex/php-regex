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
use PHPRegex\Tests\Support\CpuClock;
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
        // The u modifier turns UCP on as "(*UCP)" does: the options of "a"
        // keep the shorthand to ASCII under it all the same.
        yield 'word under (?aW) with the u modifier' => ['pattern' => '/(?aW)\w/u', 'subject' => 'é', 'matches' => 0, 'reported' => true];
        yield 'space under (?aS) with the u modifier' => ['pattern' => '/(?aS)\s/u', 'subject' => "\u{A0}", 'matches' => 0, 'reported' => true];
        yield 'digit under (?aD) with the u modifier' => ['pattern' => '/(?aD)\d/u', 'subject' => "\u{663}", 'matches' => 0, 'reported' => true];
        yield 'word under (?a) with the u modifier' => ['pattern' => '/(?a)\w/u', 'subject' => 'é', 'matches' => 0, 'reported' => true];
        yield 'word in the branch after (?aW) with the u modifier' => ['pattern' => '/(?aW)x|\w/u', 'subject' => 'é', 'matches' => 0, 'reported' => true];
        yield 'word under (?aD) with the u modifier' => ['pattern' => '/(?aD)\w/u', 'subject' => 'é', 'matches' => 1, 'reported' => false];
        yield 'word under (?aP) with the u modifier' => ['pattern' => '/(?aP)\w/u', 'subject' => 'é', 'matches' => 1, 'reported' => false];
        yield 'word under (?aT) with the u modifier' => ['pattern' => '/(?aT)\w/u', 'subject' => 'é', 'matches' => 1, 'reported' => false];
        yield 'word after (?aW) is turned off with the u modifier' => ['pattern' => '/(?aW)(?-aW)\w/u', 'subject' => 'é', 'matches' => 1, 'reported' => false];
        yield 'word after the group (?aW) is scoped to with the u modifier' => ['pattern' => '/(?aW:x)\w/u', 'subject' => 'xé', 'matches' => 1, 'reported' => false];
        // "(?a)" sets the option of each shorthand: one of them set again
        // or taken off, or "(?^)", which resets the other options, leaves
        // the rest in force.
        yield 'digit under (?a) then (?aW)' => ['pattern' => '/(?a)(?aW)\d/u', 'subject' => "\u{663}", 'matches' => 0, 'reported' => true];
        yield 'word under (?a) then (?aD), under (*UCP)' => ['pattern' => '/(*UCP)(?a)(?aD)\w/', 'subject' => "\xE9", 'matches' => 0, 'reported' => true];
        yield 'digit under (?a) without (?aW)' => ['pattern' => '/(?a)(?-aW)\d/u', 'subject' => "\u{663}", 'matches' => 0, 'reported' => true];
        yield 'space under (?a-aW)' => ['pattern' => '/(?a-aW)\s/u', 'subject' => "\u{A0}", 'matches' => 0, 'reported' => true];
        yield 'word under (?a-aW)' => ['pattern' => '/(?a-aW)\w/u', 'subject' => 'é', 'matches' => 1, 'reported' => false];
        yield 'word under (?aW) then (?-a)' => ['pattern' => '/(?aW)(?-a)\w/u', 'subject' => 'é', 'matches' => 1, 'reported' => false];
        yield 'word under (?aW) then (?^)' => ['pattern' => '/(?aW)(?^)\w/u', 'subject' => 'é', 'matches' => 0, 'reported' => true];
        yield 'word after a group that takes (?aW) off' => ['pattern' => '/(?aW)(?-aW:x)\w/u', 'subject' => 'xé', 'matches' => 0, 'reported' => true];
    }

    /**
     * Where an option of "a" keeps the shorthand to ASCII, the hint names
     * that option as written and the option that leaves the shorthand
     * free, and asks for /u only where the pattern needs it too: the
     * rewrite it gives matches the character the shorthand refused.
     */
    #[Test]
    #[DataProvider('provideOptionsOfAInTheHint')]
    public function test_the_hint_names_the_option_of_a_that_keeps_the_shorthand_to_ascii(string $pattern, string $subject, string $hint, string $rewritten): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: the shorthand refuses the
        // character, and the rewrite the hint gives matches it.
        $this->assertSame(0, preg_match($pattern, $subject));
        $this->assertSame(1, preg_match($rewritten, $subject));

        $linter = new PatternLinter(rules: ['unicode.shorthandWithoutU' => true]);
        $hints = [];
        foreach ($linter->analyze(Regex::create(['cache' => null])->parse($pattern)) as $issue) {
            $hints[] = $issue->hint;
        }

        $this->assertSame([$hint], $hints);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, hint: string, rewritten: string}>
     */
    public static function provideOptionsOfAInTheHint(): iterable
    {
        yield 'word under (?aW)' => ['pattern' => '/(*UCP)(?aW)\w/', 'subject' => "\xE9", 'hint' => 'Remove "(?aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(*UCP)\w/'];
        yield 'space under (?a)' => ['pattern' => '/(*UCP)(?a)\s/', 'subject' => "\xA0", 'hint' => 'Remove "(?a)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(*UCP)\s/'];
        yield 'word under (?iaW)' => ['pattern' => '/(*UCP)(?iaW)\w/', 'subject' => "\xE9", 'hint' => 'Change "(?iaW)" to "(?i)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(*UCP)(?i)\w/'];
        yield 'word under (?aDaW)' => ['pattern' => '/(*UCP)(?aDaW)\w/', 'subject' => "\xE9", 'hint' => 'Change "(?aDaW)" to "(?aD)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(*UCP)(?aD)\w/'];
        yield 'word under a scoped (?aW:' => ['pattern' => '/(*UCP)(?aW:\w)/', 'subject' => "\xE9", 'hint' => 'Change "(?aW:" to "(?:" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(*UCP)(?:\w)/'];
        yield 'space in the branch after (?aS)' => ['pattern' => '/(*UCP)(?aS)x|\s/', 'subject' => "\xA0", 'hint' => 'Remove "(?aS)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(*UCP)x|\s/'];
        yield 'word under (?aW) without (*UCP)' => ['pattern' => '/(?aW)\w/', 'subject' => 'é', 'hint' => 'Remove "(?aW)" and add /u flag for Unicode support, or use \p{L} for letters.', 'rewritten' => '/\w/u'];
        yield 'digit under (?aD) without UTF' => ['pattern' => '/(*UCP)(?aD)\d/', 'subject' => "\u{663}", 'hint' => 'Remove "(?aD)" and add /u flag for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(*UCP)\d/u'];
        // Under the u modifier, the option alone keeps the shorthand to
        // ASCII: /u is not asked for again.
        yield 'word under (?aW) with the u modifier' => ['pattern' => '/(?aW)\w/u', 'subject' => 'é', 'hint' => 'Remove "(?aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/\w/u'];
        yield 'word under (?iaW) with the u modifier' => ['pattern' => '/(?iaW)\w/u', 'subject' => 'é', 'hint' => 'Change "(?iaW)" to "(?i)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?i)\w/u'];
        yield 'digit under (?aD) with the u modifier' => ['pattern' => '/(?aD)\d/u', 'subject' => "\u{663}", 'hint' => 'Remove "(?aD)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/\d/u'];
    }

    /**
     * Among several options of "a", the hint names the one that keeps the
     * shorthand to ASCII: "(?a)" for "\d" after "(?a)(?aW)", not the last
     * one written.
     */
    #[Test]
    #[DataProvider('provideTheOptionInForceAmongSeveral')]
    public function test_the_hint_names_the_option_in_force_among_several(string $pattern, string $subject, string $hint, string $rewritten): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: the shorthand refuses the
        // character, and the rewrite the hint gives matches it.
        $this->assertSame(0, preg_match($pattern, $subject));
        $this->assertSame(1, preg_match($rewritten, $subject));

        $linter = new PatternLinter(rules: ['unicode.shorthandWithoutU' => true]);
        $hints = [];
        foreach ($linter->analyze(Regex::create(['cache' => null])->parse($pattern)) as $issue) {
            if (self::ID === $issue->id) {
                $hints[] = $issue->hint;
            }
        }

        $this->assertSame([$hint], $hints);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, hint: string, rewritten: string}>
     */
    public static function provideTheOptionInForceAmongSeveral(): iterable
    {
        yield 'digit under (?a) then (?aW)' => ['pattern' => '/(?a)(?aW)\d/u', 'subject' => "\u{663}", 'hint' => 'Remove "(?a)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?aW)\d/u'];
        yield 'space under (?a-aW)' => ['pattern' => '/(?a-aW)\s/u', 'subject' => "\u{A0}", 'hint' => 'Change "(?a-aW)" to "(?-aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?-aW)\s/u'];
        // An option set twice in one group is dropped with "a", which sets it too.
        yield 'word under (?aaW)' => ['pattern' => '/(?aaW)\w/u', 'subject' => 'é', 'hint' => 'Remove "(?aaW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/\w/u'];
        // Where an earlier group keeps the shorthand to ASCII as well,
        // dropping the last option leaves it there: the group takes the
        // option off instead, and what else it sets stays.
        yield 'word under (?a) then (?aW)' => ['pattern' => '/(?a)(?aW)\w/u', 'subject' => 'é', 'hint' => 'Change "(?aW)" to "(?-aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?a)(?-aW)\w/u'];
        yield 'word under (?aW) twice' => ['pattern' => '/(?aW)(?aW)\w/u', 'subject' => 'é', 'hint' => 'Change "(?aW)" to "(?-aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?aW)(?-aW)\w/u'];
        yield 'word under (?aW) then (?a)' => ['pattern' => '/(?aW)(?a)\w/u', 'subject' => 'é', 'hint' => 'Change "(?a)" to "(?a-aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?aW)(?a-aW)\w/u'];
        yield 'word under (?a) then (?iaW-s)' => ['pattern' => '/(?a)(?iaW-s)\w/u', 'subject' => 'é', 'hint' => 'Change "(?iaW-s)" to "(?i-saW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?a)(?i-saW)\w/u'];
        yield 'word under (?a) then a scoped (?aW:' => ['pattern' => '/(?a)(?aW:\w)/u', 'subject' => 'é', 'hint' => 'Change "(?aW:" to "(?-aW:" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?a)(?-aW:\w)/u'];
        yield 'word under a scoped (?aW: then (?aW)' => ['pattern' => '/(?aW:(?aW)\w)/u', 'subject' => 'é', 'hint' => 'Change "(?aW)" to "(?-aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?aW:(?-aW)\w)/u'];
        yield 'word in the branch after (?aW), under (?aW)' => ['pattern' => '/(?aW)x|(?aW)\w/u', 'subject' => 'é', 'hint' => 'Change "(?aW)" to "(?-aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?aW)x|(?-aW)\w/u'];
        yield 'word under (?a) then (?aW), without UCP' => ['pattern' => '/(?a)(?aW)\w/', 'subject' => 'é', 'hint' => 'Change "(?aW)" to "(?-aW)" and add /u flag for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?a)(?-aW)\w/u'];
        // An option taken off in between is inherited no more.
        yield 'word under (?a), (?-aW) and (?aW)' => ['pattern' => '/(?a)(?-aW)(?aW)\w/u', 'subject' => 'é', 'hint' => 'Remove "(?aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?a)(?-aW)\w/u'];
        // PCRE2 takes no hyphen after "^": the option is taken off after
        // the group.
        yield 'word under (?a) then (?^aW)' => ['pattern' => '/(?a)(?^aW)\w/u', 'subject' => 'é', 'hint' => 'Add "(?-aW)" after "(?^aW)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?a)(?^aW)(?-aW)\w/u'];
        yield 'word under (?a) then a scoped (?^aW:' => ['pattern' => '/(?a)(?^aW:\w)/u', 'subject' => 'é', 'hint' => 'Add "(?-aW)" after "(?^aW:" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?a)(?^aW:(?-aW)\w)/u'];
        yield 'word under (?^aW) alone' => ['pattern' => '/(?^aW)\w/u', 'subject' => 'é', 'hint' => 'Change "(?^aW)" to "(?^)" for Unicode support, or use \p{L} for letters.', 'rewritten' => '/(?^)\w/u'];
    }

    /**
     * The finding names what keeps the shorthand to ASCII: the option of
     * "a", as written, where UCP is on and the option alone keeps it there;
     * the missing /u where UCP is off, or where "\d" is without UTF, which
     * UCP leaves ASCII, whatever option stands before it.
     */
    #[Test]
    #[DataProvider('provideFindingMessages')]
    public function test_the_finding_names_what_keeps_the_shorthand_to_ascii(string $pattern, string $subject, string $message): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: the shorthand refuses the
        // character past ASCII.
        $this->assertSame(0, preg_match($pattern, $subject));

        $linter = new PatternLinter(rules: ['unicode.shorthandWithoutU' => true]);
        $messages = [];
        foreach ($linter->analyze(Regex::create(['cache' => null])->parse($pattern)) as $issue) {
            $messages[] = $issue->message;
        }

        $this->assertSame([$message], $messages);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, message: string}>
     */
    public static function provideFindingMessages(): iterable
    {
        yield 'word under (?aW) with the u modifier' => ['pattern' => '/(?aW)\w/u', 'subject' => 'é', 'message' => 'Shorthand "\w" at offset 5 matches only ASCII under "(?aW)".'];
        yield 'digit under (?aD) with the u modifier' => ['pattern' => '/(?aD)\d/u', 'subject' => "\u{663}", 'message' => 'Shorthand "\d" at offset 5 matches only ASCII under "(?aD)".'];
        yield 'space under (?a) with the u modifier' => ['pattern' => '/(?a)\s/u', 'subject' => "\u{A0}", 'message' => 'Shorthand "\s" at offset 4 matches only ASCII under "(?a)".'];
        yield 'word under a scoped (?iaW: with the u modifier' => ['pattern' => '/(?iaW:\w)/u', 'subject' => 'é', 'message' => 'Shorthand "\w" at offset 6 matches only ASCII under "(?iaW:".'];
        yield 'word under (*UCP) and (?aW)' => ['pattern' => '/(*UCP)(?aW)\w/', 'subject' => "\xE9", 'message' => 'Shorthand "\w" at offset 11 matches only ASCII under "(?aW)".'];
        yield 'word under (?aW) without UCP' => ['pattern' => '/(?aW)\w/', 'subject' => 'é', 'message' => 'Shorthand "\w" at offset 5 matches only ASCII without /u flag.'];
        yield 'digit under (*UCP) and (?aD) without UTF' => ['pattern' => '/(*UCP)(?aD)\d/', 'subject' => "\u{663}", 'message' => 'Shorthand "\d" at offset 11 matches only ASCII without /u flag.'];
        yield 'word without an option' => ['pattern' => '/\w/', 'subject' => "\xE9", 'message' => 'Shorthand "\w" at offset 0 matches only ASCII without /u flag.'];
    }

    /**
     * A negated shorthand matches what is past ASCII where the plain one
     * refuses it: the finding says it leaves out ASCII only, not that it
     * matches ASCII only.
     */
    #[Test]
    #[DataProvider('provideNegatedShorthands')]
    public function test_the_finding_on_a_negated_shorthand_says_it_leaves_out_ascii_only(string $pattern, string $subject, string $message): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: the negated shorthand matches
        // the character past ASCII, a word character, a digit or a space.
        $this->assertSame(1, preg_match($pattern, $subject));

        $linter = new PatternLinter(rules: ['unicode.shorthandWithoutU' => true]);
        $messages = [];
        foreach ($linter->analyze(Regex::create(['cache' => null])->parse($pattern)) as $issue) {
            $messages[] = $issue->message;
        }

        $this->assertSame([$message], $messages);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, message: string}>
     */
    public static function provideNegatedShorthands(): iterable
    {
        yield 'no word character under (?aW) with the u modifier' => ['pattern' => '/(?aW)\W/u', 'subject' => 'é', 'message' => 'Shorthand "\W" at offset 5 excludes only ASCII under "(?aW)".'];
        yield 'no digit under (?aD) with the u modifier' => ['pattern' => '/(?aD)\D/u', 'subject' => "\u{663}", 'message' => 'Shorthand "\D" at offset 5 excludes only ASCII under "(?aD)".'];
        yield 'no space under (?a) with the u modifier' => ['pattern' => '/(?a)\S/u', 'subject' => "\u{A0}", 'message' => 'Shorthand "\S" at offset 4 excludes only ASCII under "(?a)".'];
        yield 'no word character without an option' => ['pattern' => '/\W/', 'subject' => "\xE9", 'message' => 'Shorthand "\W" at offset 0 excludes only ASCII without /u flag.'];
    }

    #[Test]
    public function test_the_hint_without_an_option_of_a_asks_for_u(): void
    {
        $linter = new PatternLinter(rules: ['unicode.shorthandWithoutU' => true]);
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse('/(?i)\w/'));

        $this->assertCount(1, $issues);
        $this->assertSame('Add /u flag for Unicode support, or use \p{L} for letters.', $issues[0]->hint);
    }

    /**
     * The options of "a" are read once for the whole pattern: sixteen times
     * the shorthands take about sixteen times as long, where walking the
     * pattern again for each of them took 256 (1.0 s for 1,000 "\w" under
     * "(?a)", 4.1 s for 2,000). The limit stands between the two, a factor
     * of four from each.
     */
    #[Test]
    public function test_the_options_of_a_are_read_in_time_linear_in_the_shorthands(): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        $linter = new PatternLinter(rules: ['unicode.shorthandWithoutU' => true]);
        $short = Regex::create(['cache' => null])->parse('/(?a)'.str_repeat('\w-', 250).'/u');
        $long = Regex::create(['cache' => null])->parse('/(?a)'.str_repeat('\w-', 4000).'/u');
        $issues = [];
        $seconds = CpuClock::leastInTurn([
            'short' => static function () use ($linter, $short): void {
                $linter->analyze($short);
            },
            'long' => static function () use ($linter, $long, &$issues): void {
                $issues = $linter->analyze($long);
            },
        ]);

        $this->assertCount(4000, $issues);
        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.1f ms for 250 shorthands, %.1f ms for 4,000.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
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
