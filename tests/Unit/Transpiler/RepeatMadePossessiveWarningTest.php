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

use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a character repeated before an atomic group, or a possessive
 * repeat of a group, that may match nothing possessive, as if the group
 * could not be skipped: "/a+(?:b)?+a/" finds nothing in "aa". JavaScript
 * and Python run the repeat as written, and find "aa" in what the
 * transpiler writes for them: the pattern is written, with a warning that
 * names the repeat and the group.
 */
final class RepeatMadePossessiveWarningTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'aa', 'aaa', 'ab', 'aba', 'aab', 'aaba', 'axa', 'aaxa', 'axba', 'aca', 'aaca', 'b', 'ba', 'abab', 'x', 'c', 'aac', 'aabc', '11', '1x1', 'éé'];

    #[Test]
    #[DataProvider('provideRepeatsPcreMakesPossessive')]
    public function test_a_repeat_pcre_makes_possessive_is_warned_of(string $pattern, string $subject, string $dialect, ?string $pythonVersion, string $literal, string $warning): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39 to 10.44: under
        // "(*NO_AUTO_POSSESS)" PCRE2 runs the repeat as written, as the
        // target does, and finds the subject it finds nothing in.
        $asWritten = $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        $this->assertSame([0, 1], [preg_match($pattern, $subject), preg_match($asWritten, $subject)]);
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($asWritten), $subject)]);

        $result = (new Transpiler(RegexParser::create(['cache' => null])))->transpile($pattern, $dialect, new TranspileOptions(pythonVersion: $pythonVersion));

        $this->assertSame($literal, $result->literal);
        $this->assertSame([$warning], $result->warnings);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, dialect: string, pythonVersion: string|null, literal: string, warning: string}>
     */
    public static function provideRepeatsPcreMakesPossessive(): iterable
    {
        $before = static fn (string $repeat, int $at, string $group, int $groupAt): string => \sprintf('PCRE2 makes "%s" at offset %d possessive before "%s" at offset %d, as if that group could not be skipped, and this target does not: the two differ on a subject where the repeat must give back to what follows the group.', $repeat, $at, $group, $groupAt);

        yield 'a possessive repeat of a group, for JavaScript' => ['pattern' => '/a+(?:b)?+a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?a/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'an atomic group, for JavaScript' => ['pattern' => '/a+(?>(?:b)?)a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:(?:b)?)a/', 'warning' => $before('a+', 0, '(?>(?:b)?)', 2)];
        yield 'a possessive repeat of a group, for the HTML pattern attribute' => ['pattern' => '/a+(?:b)?+a/', 'subject' => 'aa', 'dialect' => 'html_pattern', 'pythonVersion' => null, 'literal' => '[\s\S]*(?:a+(?:b)?a)[\s\S]*', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'a possessive repeat of a group, for Python 3.11' => ['pattern' => '/a+(?:b)?+a/', 'subject' => 'aa', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>(?:b)?)a'", 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'a possessive repeat of a group, for Python 3.11.5' => ['pattern' => '/a+(?:b)?+a/', 'subject' => 'aa', 'dialect' => 'python', 'pythonVersion' => '3.11.5', 'literal' => "r'(?a)a+(?:b)?+a'", 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'an atomic group, for Python 3.11' => ['pattern' => '/a+(?>(?:b)?)a/', 'subject' => 'aa', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>(?:b)?)a'", 'warning' => $before('a+', 0, '(?>(?:b)?)', 2)];
        yield 'an optional letter between the repeat and the group' => ['pattern' => '/xa+c?(?:b)?+a/', 'subject' => 'xaa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/xa+c?(?:b)?a/', 'warning' => $before('a+', 1, '(?:b)?+', 5)];
        yield 'the first of two repeats the engine makes possessive' => ['pattern' => '/a+c*(?:b)?+a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+c*(?:b)?a/', 'warning' => $before('a+', 0, '(?:b)?+', 4)];
        yield 'the first of two groups the repeat is read against' => ['pattern' => '/a+(?:b)?+(?>(?:c)?)a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?(?:(?:c)?)a/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        // Under U a repeat written lazy is the greedy one.
        yield 'a repeat written lazy under U' => ['pattern' => '/a+?(?:b)?+a/U', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?a/', 'warning' => $before('a+?', 0, '(?:b)?+', 3)];
        yield 'a repeat written lazy under an inline U' => ['pattern' => '/(?U)a+?(?:b)?+a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?a/', 'warning' => $before('a+?', 4, '(?:b)?+', 7)];
        yield 'a greedy repeat before an inline U' => ['pattern' => '/a+(?:b)?+a(?U)/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?a/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        // What follows the group may start with a character the repeat
        // takes, which the repeat must then give back.
        yield 'an atomic group with an empty branch, for Python 3.11' => ['pattern' => '/a+(?>|b)a/', 'subject' => 'aa', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>|b)a'", 'warning' => $before('a+', 0, '(?>|b)', 2)];
        yield 'a class after the group that holds the letter' => ['pattern' => '/a+(?:b)?+[ax]/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?[ax]/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'a negated class after the group that holds the letter' => ['pattern' => '/a+(?:b)?+[^b]/u', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?[^b]/u', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'an alternation after the group, a branch of which starts with the letter' => ['pattern' => '/a+(?:b)?+(?:c|a)/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?(?:c|a)/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'the letter in the other case under i' => ['pattern' => '/a+(?:b)?+A/i', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?A/i', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'the letter in the other case under an inline i, for Python 3.11' => ['pattern' => '/(?i)a+(?:b)?+A/', 'subject' => 'aa', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)(?i:a)+(?>(?:(?i:b))?)(?i:A)'", 'warning' => $before('a+', 4, '(?:b)?+', 6)];
        yield 'the Kelvin sign after a repeated k under iu' => ['pattern' => '/k+(?:b)?+\x{212A}/iu', 'subject' => 'kk', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/k+(?:b)?\u212A/iu', 'warning' => $before('k+', 0, '(?:b)?+', 2)];
        yield 'a letter of several bytes under u' => ['pattern' => '/é+(?:b)?+é/u', 'subject' => 'éé', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/é+(?:b)?é/u', 'warning' => $before('é+', 0, '(?:b)?+', 3)];
        yield 'the letter behind an optional letter' => ['pattern' => '/a+(?:b)?+c?a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?c?a/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'the letter behind a letter repeated from zero' => ['pattern' => '/a+(?:b)?+c*a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?c*a/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'the letter behind a second group the engine may skip' => ['pattern' => '/a+(?:b)?+(?:c)?+a/', 'subject' => 'aa', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?(?:c)?a/', 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'a digit after a repeated word character' => ['pattern' => '/\w+(?:!)?+\d/', 'subject' => 'a1', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/\w+(?:!)?\d/', 'warning' => $before('\w+', 0, '(?:!)?+', 3)];
        yield 'a line end under m after repeated white space' => ['pattern' => '/\s+(?:b)?+$/m', 'subject' => " \nx", 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/[\t-\r ]+(?:b)?(?=\n|$)/', 'warning' => $before('\s+', 0, '(?:b)?+', 3)];
        yield 'a dot under s after a repeated newline, for Python 3.11' => ['pattern' => '/\n+(?:b)?+./su', 'subject' => "\n\n", 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?s)\\n+(?>(?:b)?).'", 'warning' => $before('\n+', 0, '(?:b)?+', 3)];
        yield 'the repeat of the next round of a counted group' => ['pattern' => '/(?:a+(?:b)?+){2}c/', 'subject' => 'aac', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/(?:a+(?:b)?){2}c/', 'warning' => $before('a+', 3, '(?:b)?+', 5)];
        // What is not read exactly after the group keeps the warning.
        yield 'a lookahead after the group, for Python 3.11' => ['pattern' => '/a+(?:b)?+(?!c)/', 'subject' => 'aac', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>(?:b)?)(?!c)'", 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'a word boundary after the group, for Python 3.11' => ['pattern' => '/a+(?:b)?+\B/', 'subject' => 'aa', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>(?:b)?)(?:\\B|\\A\\Z)'", 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'an alternation after the group, a branch of which looks ahead, for Python 3.11' => ['pattern' => '/a+(?:b)?+(?:c|(?=a))/', 'subject' => 'aa', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>(?:b)?)(?:c|(?=a))'", 'warning' => $before('a+', 0, '(?:b)?+', 2)];
        yield 'a backreference after the group, for Python 3.11' => ['pattern' => '/(a)a+(?:b)?+\1/', 'subject' => 'aaa', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)(a)a+(?>(?:b)?)\\1'", 'warning' => $before('a+', 3, '(?:b)?+', 5)];
    }

    /**
     * PCRE2 also reads "\R" and the dot, or "\s", as sharing no character,
     * where both take "\r": the repeat of the one keeps it from the other.
     */
    #[Test]
    #[DataProvider('provideRepeatsBesideALineBreak')]
    public function test_a_repeat_pcre_makes_possessive_beside_a_line_break_is_warned_of(string $pattern, string $subject, string $dialect, string $repeat, int $at, string $before, string $written): void
    {
        $asWritten = $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        $inAGroup = substr_replace($pattern, $written, $at + 1, \strlen($repeat));
        $this->assertSame([0, 1, 1], [preg_match($pattern, $subject), preg_match($asWritten, $subject), preg_match($inAGroup, $subject)]);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject));

        $transpiler = new Transpiler(RegexParser::create(['cache' => null]));

        $this->assertContains(\sprintf('PCRE2 makes "%s" at offset %d possessive before %s, as if the two shared no character, and this target does not: the two differ on a subject where the repeat must give a character back. Write "%s", which PCRE2 runs as written.', $repeat, $at, $before, $written), $transpiler->transpile($pattern, $dialect)->warnings);
        $this->assertSame([], preg_grep('/possessive/', $transpiler->transpile($inAGroup, $dialect)->warnings));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, dialect: string, repeat: string, at: int, before: string, written: string}>
     */
    public static function provideRepeatsBesideALineBreak(): iterable
    {
        foreach (['javascript', 'html_pattern', 'python', 'go', 'rust'] as $dialect) {
            yield 'dots before a line break, for '.$dialect => ['pattern' => '/^.*\R/', 'subject' => "a\r", 'dialect' => $dialect, 'repeat' => '.*', 'at' => 1, 'before' => '"\R"', 'written' => '(?:.)*'];
            yield 'line breaks before a dot, for '.$dialect => ['pattern' => '/^\R?./', 'subject' => "\r", 'dialect' => $dialect, 'repeat' => '\R?', 'at' => 1, 'before' => 'a dot, "\N" or "\s"', 'written' => '(?:\R)?'];
        }

        yield 'line breaks before a space, for JavaScript' => ['pattern' => '/^\R+\s/', 'subject' => "\n\n", 'dialect' => 'javascript', 'repeat' => '\R+', 'at' => 1, 'before' => 'a dot, "\N" or "\s"', 'written' => '(?:\R)+'];
        // "(?s)" ends with the conditional it stands in, as with a group.
        yield 'dots after a conditional whose first branch sets s, for Python' => ['pattern' => '/^(a)?(?(1)(?s)x|y).*\R/', 'subject' => "ax\r", 'dialect' => 'python', 'repeat' => '.*', 'at' => 18, 'before' => '"\R"', 'written' => '(?:.)*'];
        yield 'dots after a conditional whose last branch sets s, for Python' => ['pattern' => '/^(a)?(?(1)x|(?s)y).*\R/', 'subject' => "y\r", 'dialect' => 'python', 'repeat' => '.*', 'at' => 18, 'before' => '"\R"', 'written' => '(?:.)*'];
        yield 'as few line breaks as may be before a space, for Python' => ['pattern' => '/^\R+?\s/', 'subject' => "\n\n", 'dialect' => 'python', 'repeat' => '\R+?', 'at' => 1, 'before' => 'a dot, "\N" or "\s"', 'written' => '(?:\R)+?'];
    }

    /**
     * Under "s" the dot takes "\n" too, and PCRE2 leaves it as written.
     */
    #[Test]
    public function test_dots_under_s_before_a_line_break_are_not_warned_of(): void
    {
        $this->assertSame([1, 0], [preg_match('/^.*\R/s', "a\r"), preg_match('/^.*\R/', "a\r")]);

        foreach (['/^(.*?)\R/s', '/^(?s:.*)\R/', '/^.*\n/', '/^.\R/'] as $pattern) {
            $this->assertSame([], preg_grep('/possessive/', (new Transpiler(RegexParser::create(['cache' => null])))->transpile($pattern, 'javascript')->warnings), $pattern);
        }
    }

    /**
     * A branch of a conditional that unsets "s" unsets it for the branches
     * after it alone, and one that sets it sets it for them.
     */
    #[Test]
    public function test_dots_under_s_around_a_conditional_are_not_warned_of(): void
    {
        foreach (['/^(a)?(?(1)(?-s)x|y).*\R/s' => "ax\r", '/^(a)?(?(1)(?s)x|y.*\R)/' => "y\r"] as $pattern => $subject) {
            $this->assertSame(1, preg_match($pattern, $subject), $pattern);

            $this->assertSame([], preg_grep('/possessive/', (new Transpiler(RegexParser::create(['cache' => null])))->transpile($pattern, 'python')->warnings), $pattern);
        }
    }

    /**
     * No warning where PCRE2 runs the pattern as written: a letter that
     * must be there parts the repeat from the group, the repeat is written
     * as a group or possessive, or it is lazy, which PCRE2 leaves alone.
     */
    #[Test]
    #[DataProvider('provideRepeatsPcreRunsAsWritten')]
    public function test_a_repeat_pcre_runs_as_written_is_not_warned_of(string $pattern, string $literal): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39 to 10.44: with and
        // without "(*NO_AUTO_POSSESS)" the engine writes the same matches.
        $asWritten = $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $made), preg_match($asWritten, $subject, $written), 'Oracle: '.$subject);
            $this->assertSame($made, $written, 'Oracle: '.$subject);
        }

        $result = (new Transpiler(RegexParser::create(['cache' => null])))->transpile($pattern, 'javascript');

        $this->assertSame($literal, $result->literal);
        $this->assertSame([], $result->warnings);
    }

    /**
     * @return iterable<string, array{pattern: string, literal: string}>
     */
    public static function provideRepeatsPcreRunsAsWritten(): iterable
    {
        yield 'a letter between the repeat and the group' => ['pattern' => '/a+x(?:b)?+a/', 'literal' => '/a+x(?:b)?a/'];
        yield 'a letter repeated possessively, no group' => ['pattern' => '/a+b?+c/', 'literal' => '/a+b?c/'];
        yield 'a repeat written as a group' => ['pattern' => '/(?:a)+(?:b)?+a/', 'literal' => '/(?:a)+(?:b)?a/'];
        yield 'a repeat written possessive' => ['pattern' => '/a++(?:b)?+c/', 'literal' => '/a+(?:b)?c/'];
        yield 'a lazy repeat' => ['pattern' => '/a+?(?:b)?+a/', 'literal' => '/a+?(?:b)?a/'];
        yield 'a repeat written greedy under U, which runs lazy' => ['pattern' => '/a+(?:b)?+a/U', 'literal' => '/a+?(?:b)?a/'];
        yield 'a repeat written possessive under U' => ['pattern' => '/a++(?:b)?+c/U', 'literal' => '/a+(?:b)?c/'];
        yield 'a letter counted, which runs one way' => ['pattern' => '/a{2}(?:b)?+a/', 'literal' => '/a{2}(?:b)?a/'];
        yield 'no repeat before the group' => ['pattern' => '/x(?:b)?+a+/', 'literal' => '/x(?:b)?a+/'];
    }

    /**
     * No warning where the repeat PCRE2 makes possessive has nothing to
     * give back: what may follow the group never starts with a character
     * the repeat takes, or nothing follows it up to the end of the pattern
     * or of an atomic group around it.
     *
     * @param string $alphabet the characters of the subjects the oracle reads
     */
    #[Test]
    #[DataProvider('provideRepeatsWithNothingToGiveBack')]
    public function test_a_repeat_with_nothing_to_give_back_is_not_warned_of(string $pattern, string $alphabet, string $dialect, ?string $pythonVersion, string $literal): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: with and without
        // "(*NO_AUTO_POSSESS)", with and without the JIT, the engine finds
        // the same match in every subject of up to four characters.
        $asWritten = $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        foreach (self::subjectsOver($alphabet, 4) as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $made, \PREG_OFFSET_CAPTURE), preg_match($asWritten, $subject, $written, \PREG_OFFSET_CAPTURE), 'Oracle: '.$subject);
            $this->assertSame($made, $written, 'Oracle: '.$subject);
            $this->assertSame(preg_match(PcreInterpreter::pattern($pattern), $subject, $made, \PREG_OFFSET_CAPTURE), preg_match(PcreInterpreter::pattern($asWritten), $subject, $written, \PREG_OFFSET_CAPTURE), 'Oracle, interpreter: '.$subject);
            $this->assertSame($made, $written, 'Oracle, interpreter: '.$subject);
        }

        $result = (new Transpiler(RegexParser::create(['cache' => null])))->transpile($pattern, $dialect, new TranspileOptions(pythonVersion: $pythonVersion));

        $this->assertSame($literal, $result->literal);
        $this->assertSame([], array_values(array_filter($result->warnings, static fn (string $warning): bool => str_contains($warning, 'as if that group could not be skipped'))));
    }

    /**
     * @return iterable<string, array{pattern: string, alphabet: string, dialect: string, pythonVersion: string|null, literal: string}>
     */
    public static function provideRepeatsWithNothingToGiveBack(): iterable
    {
        yield 'a letter the repeat does not take' => ['pattern' => '/a+(?:b)?+c/', 'alphabet' => 'abcx', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?c/'];
        yield 'the end of the pattern' => ['pattern' => '/a+(?:b)?+/', 'alphabet' => 'abx', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?/'];
        yield 'a dollar' => ['pattern' => '/a+(?:b)?+$/', 'alphabet' => "abx\n", 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?(?=\n?$)/'];
        yield 'a dollar under m' => ['pattern' => '/a+(?:b)?+$/m', 'alphabet' => "abx\n", 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?(?=\n|$)/'];
        yield 'the end of the subject or before its last newline' => ['pattern' => '/a+(?:b)?+\Z/', 'alphabet' => "abx\n", 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?(?=\n?$)/'];
        yield 'the very end of the subject, for Python 3.11' => ['pattern' => '/a+(?:b)?+\z/', 'alphabet' => "abx\n", 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>(?:b)?)\\Z'"];
        yield 'a negated class without the letter, for Python 3.11' => ['pattern' => '/a+(?:b)?+[^a]/', 'alphabet' => "abx\n", 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)a+(?>(?:b)?)[^a]'"];
        yield 'a class of letters after repeated digits, for Python 3.11' => ['pattern' => '/\d+(?:x)?+[a-z]/', 'alphabet' => '1xa?', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)\\d+(?>(?:x)?)[a-z]'"];
        yield 'a non-word character after repeated word characters, for Python 3.11' => ['pattern' => '/\w+(?:!)?+\W/', 'alphabet' => 'a1!?', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)\\w+(?>(?:!)?)\\W'"];
        yield 'the letter in the other case without i' => ['pattern' => '/a+(?:b)?+A/', 'alphabet' => 'abAB', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?A/'];
        yield 'the repeat under a scoped i, the letter after it without, for Python 3.11' => ['pattern' => '/(?i:a+)(?:b)?+C/', 'alphabet' => 'abcAC', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)(?:(?i:a)+)(?>(?:b)?)C'"];
        yield 'a letter of several bytes under u' => ['pattern' => '/é+(?:b)?+a/u', 'alphabet' => 'éba', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/é+(?:b)?a/u'];
        yield 'a dot without s after a repeated newline, for Python 3.11' => ['pattern' => '/\n+(?:b)?+./', 'alphabet' => "\nabx", 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)\\n+(?>(?:b)?).'"];
        yield 'a newline after a repeated dot without s, for Python 3.11' => ['pattern' => '/.+(?:\n)?+\n/', 'alphabet' => "a\nb", 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a).+(?>(?:\\n)?)\\n'"];
        yield 'a letter the repeat does not take behind a letter repeated from zero' => ['pattern' => '/a+(?:b)?+c*d/', 'alphabet' => 'abcd', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?c*d/'];
        yield 'a letter the repeat does not take behind a second group the engine may skip' => ['pattern' => '/a+(?:b)?+(?:c)?+d/', 'alphabet' => 'abcd', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/a+(?:b)?(?:c)?d/'];
        yield 'an optional letter between the repeat and the group' => ['pattern' => '/xa+c?(?:b)?+d/', 'alphabet' => 'xabcd', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/xa+c?(?:b)?d/'];
        yield 'the end of an atomic group around the repeat, for Python 3.11' => ['pattern' => '/(?>a+(?:b)?+)a/', 'alphabet' => 'abx', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)(?>a+(?>(?:b)?))a'"];
        yield 'an optional letter then the end of an atomic group, for Python 3.11' => ['pattern' => '/(?>a+(?:b)?+c?)a/', 'alphabet' => 'abcx', 'dialect' => 'python', 'pythonVersion' => '3.11', 'literal' => "r'(?a)(?>a+(?>(?:b)?)c?)a'"];
        yield 'the end of the branch the repeat ends' => ['pattern' => '/(?:x|a+)(?:b)?+c/', 'alphabet' => 'abcx', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/(?:x|a+)(?:b)?c/'];
        yield 'the end of an optional group around the repeat' => ['pattern' => '/(?:a+(?:b)?+)?c/', 'alphabet' => 'abcx', 'dialect' => 'javascript', 'pythonVersion' => null, 'literal' => '/(?:a+(?:b)?)?c/'];
    }

    /**
     * Every subject of up to $longest characters of the alphabet.
     *
     * @return list<string>
     */
    private static function subjectsOver(string $alphabet, int $longest): array
    {
        $characters = mb_str_split($alphabet);
        $subjects = [''];
        $last = [''];
        for ($length = 1; $length <= $longest; $length++) {
            $next = [];
            foreach ($last as $prefix) {
                foreach ($characters as $character) {
                    $next[] = $prefix.$character;
                }
            }
            array_push($subjects, ...$next);
            $last = $next;
        }

        return $subjects;
    }
}
