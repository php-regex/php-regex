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
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A class sorted again is no longer than the author's, and a part the
 * rewrite does not touch keeps the spelling the author gave it, where
 * the library's own is no shorter.
 */
final class RewriteNoLongerThanWrittenTest extends TestCase
{
    /**
     * A range the author wrote stays one range, though it holds letters,
     * digits and signs: cut at each of them, "[^ -~]" was written
     * "[^ -\/0-9:-@A-Z[-`a-z{-~]", 19 characters more.
     */
    #[Test]
    #[DataProvider('provideRangesOfSeveralKinds')]
    public function test_a_range_of_letters_digits_and_signs_stays_whole(string $pattern, string $expected): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte)), preg_match($expected, \chr($byte)), $pattern.' on byte '.$byte);
        }

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideRangesOfSeveralKinds(): iterable
    {
        yield 'every printable character' => ['pattern' => '/[ -~]/', 'expected' => '/[ -~]/'];
        yield 'negated' => ['pattern' => '/[^ -~]/', 'expected' => '/[^ -~]/'];
        yield 'beside another member' => ['pattern' => '/[^\n -~]/', 'expected' => '/[^\n -~]/'];
        yield 'beside a property' => ['pattern' => '/[^ -~\p{L}]/', 'expected' => '/[^ -~\p{L}]/'];
        yield 'digits and signs' => ['pattern' => '/[0-?]/', 'expected' => '/[0-?]/'];
        yield 'capitals, signs and small letters' => ['pattern' => '/[A-z]/', 'expected' => '/[A-z]/'];
        yield 'a member the range holds' => ['pattern' => '/[a -~]/', 'expected' => '/[ -~]/'];
        yield 'two ranges that overlap' => ['pattern' => '/[ -ZA-~]/', 'expected' => '/[ -~]/'];
    }

    /**
     * Two ranges that only touch are written apart: "[0-:]" says less than
     * "[0-9:]".
     */
    #[Test]
    #[DataProvider('provideNeighbours')]
    public function test_neighbours_of_two_kinds_are_not_joined(string $pattern, string $expected): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte)), preg_match($expected, \chr($byte)), $pattern.' on byte '.$byte);
        }

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideNeighbours(): iterable
    {
        yield 'digits and the colon' => ['pattern' => '/[:0-95-7]/', 'expected' => '/[0-9:]/'];
        yield 'capitals and the bracket' => ['pattern' => '/[A-ZZ[]/', 'expected' => '/[A-Z[]/'];
        yield 'the slash and digits' => ['pattern' => '~[/0-55-9]~', 'expected' => '~[/0-9]~'];
    }

    /**
     * Sorted, a class may take a backslash or an escape the author did
     * without, and "<=>" is no shorter as "<->": it is left as written.
     */
    #[Test]
    #[DataProvider('provideClassesNoShorterSorted')]
    public function test_a_class_longer_once_sorted_is_left_as_written(string $pattern, string $expected): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte).'x'), preg_match($expected, \chr($byte).'x'), $pattern.' on byte '.$byte);
        }

        $result = (new Optimizer())->optimize($pattern);
        $this->assertSame($expected, $result->optimized);
        $this->assertNotContains(RewriteKind::ClassMembers, $result->kinds);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideClassesNoShorterSorted(): iterable
    {
        yield 'a caret that needs a backslash' => ['pattern' => '/[>=<^~]/', 'expected' => '/[>=<^~]/'];
        yield 'a tab written raw' => ['pattern' => "/[>=<\t~]/", 'expected' => "/[>=<\t~]/"];
        yield 'beside a rewrite of another item' => ['pattern' => '/[>=<^~]x{1}/', 'expected' => '/[>=<^~]x/'];
        yield 'negated' => ['pattern' => '/[^>=<^~]x{1}/', 'expected' => '/[^>=<^~]x/'];
        yield 'a range of several kinds, negated' => ['pattern' => '/[^ -~]x{1}/', 'expected' => '/[^ -~]x/'];
        yield 'under a quantifier written again' => ['pattern' => '/[>=<^~]{1,}x/', 'expected' => '/[>=<^~]+x/'];
        yield 'out of a group that said nothing' => ['pattern' => '/(?:[>=<^~])+x/', 'expected' => '/[>=<^~]+x/'];
        yield 'beside backslashes that said nothing' => ['pattern' => '/\-{0,1}[>=<^~]x{1}/', 'expected' => '/-?[>=<^~]x/'];
        yield 'its own backslash that said nothing' => ['pattern' => '/[\>=<^~]x{1}/', 'expected' => '/[>=<^~]x/'];
        yield 'signs in a row, beside a digit "\d" holds' => ['pattern' => '/[>=<\d0]/', 'expected' => '/[>=<\d]/'];
        yield 'signs in a row, beside a space "\s" holds' => ['pattern' => '/[*+,\s ]/', 'expected' => '/[*+,\s]/'];
    }

    /**
     * From PCRE2 10.43 on spaces and tabs may stand in a count: out of its
     * class, the digit would close one begun long before.
     */
    #[Test]
    public function test_a_digit_that_would_close_a_count_stays_in_its_class(): void
    {
        $braces = '{'.str_repeat(" \t", 14).'%s}x';
        $pattern = '/a'.\sprintf($braces, '1[0]').'{1}/';
        $expected = '/a'.\sprintf($braces, '1[0]').'/';
        $bare = '/a'.\sprintf($braces, '10').'/';
        $asWritten = 'a'.\sprintf($braces, '10');
        $counted = str_repeat('a', 10).'x';
        $this->assertSame([1, 0], [preg_match($pattern, $asWritten), preg_match($pattern, $counted)]);
        $this->assertSame([1, 0], [preg_match($expected, $asWritten), preg_match($expected, $counted)]);
        $isACount = PcreTarget::runtime()->supports(PcreFeature::OpenAndPaddedRepeatCounts);
        $this->assertSame($isACount ? [0, 1] : [1, 0], [preg_match($bare, $asWritten), preg_match($bare, $counted)]);

        $result = (new Optimizer())->optimize($pattern);
        $this->assertSame($expected, $result->optimized);
        $this->assertNotContains(RewriteKind::ClassMembers, $result->kinds);
    }

    /**
     * An "\E" nothing opened says nothing, but may stand between a number
     * and a digit out of its class: "(?:)" in its place is longer.
     */
    #[Test]
    #[DataProvider('provideEndsOfAQuote')]
    public function test_the_end_of_a_quote_that_parts_two_items_stays(string $pattern, string $expected, string $subject): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $subject), preg_match($expected, $subject)]);
        $this->assertSame([0, 0], [preg_match($pattern, substr($subject, 0, -1)), preg_match($expected, substr($subject, 0, -1))]);

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string}>
     */
    public static function provideEndsOfAQuote(): iterable
    {
        yield 'after a reference' => ['pattern' => '/(a)\1\E[2]/', 'expected' => '/(a)\1\E2/', 'subject' => 'aa2'];
        yield 'after a character by its number' => ['pattern' => '/\x4\E[1]/', 'expected' => '/\x4\E1/', 'subject' => "\x041"];
        yield 'after a group, where it says nothing' => ['pattern' => '/(a)\E[2]/', 'expected' => '/(a)2/', 'subject' => 'a2'];
        yield 'before a letter, where it says nothing' => ['pattern' => '/(a)\1\E[b]/', 'expected' => '/(a)\1b/', 'subject' => 'aab'];
    }

    /**
     * The length of a class is the one it is written at: past a delimiter
     * that needs a backslash there, and with a letter past ASCII written as
     * itself.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideClassesUnderTheirDelimiterAndFlags')]
    public function test_a_class_is_measured_as_its_pattern_writes_it(string $pattern, string $expected, array $subjects): void
    {
        // Without u a letter past ASCII is two bytes, each a member; under it
        // a byte past ASCII is no subject, and both answer false.
        for ($byte = 0; $byte < 0x100; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte)), preg_match($expected, \chr($byte)), $pattern.' on byte '.$byte);
        }
        foreach ($subjects as $subject) {
            $this->assertSame(1, preg_match($pattern, $subject));
            $this->assertSame(1, preg_match($expected, $subject));
        }

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: list<string>}>
     */
    public static function provideClassesUnderTheirDelimiterAndFlags(): iterable
    {
        yield 'a letter past ASCII under u' => ['pattern' => '/[abcdefé]/u', 'expected' => '/[a-fé]/u', 'subjects' => ['é', 'f']];
        yield 'three of them' => ['pattern' => '/[a-zA-Z0-9a-zéèà]+/u', 'expected' => '/[0-9A-Za-zéèà]+/u', 'subjects' => ['é', 'è', 'à']];
        yield 'under a UTF verb' => ['pattern' => '/(*UTF)[abcdefé]/', 'expected' => '/(*UTF)[a-fé]/', 'subjects' => ['é', 'f']];
        yield 'without u' => ['pattern' => '/[abcdefé]/', 'expected' => '/[a-fé]/', 'subjects' => ['é', 'f']];
        yield 'a tilde under tildes' => ['pattern' => '~[>=<\~^]~', 'expected' => '~[>=<\~^]~', 'subjects' => ['~', '^']];
        yield 'a number sign under them' => ['pattern' => '#[>=<\#^]#', 'expected' => '#[>=<\#^]#', 'subjects' => ['#', '^']];
        yield 'a brace under braces' => ['pattern' => '{[>=<\}^]}', 'expected' => '{[>=<\}^]}', 'subjects' => ['}', '^']];
        yield 'a slash under tildes' => ['pattern' => '~[/cba]~', 'expected' => '~[/a-c]~', 'subjects' => ['/', 'b']];
        yield 'a space under xx' => ['pattern' => '/(?xx)[\ !"^]/', 'expected' => '/(?xx)[\ !"^]/', 'subjects' => [' ', '^']];
    }

    /**
     * A character the author wrote raw stays raw in the class the branches
     * become.
     */
    #[Test]
    #[DataProvider('provideAlternationsOfRawCharacters')]
    public function test_an_alternation_of_raw_characters_becomes_a_class_of_them(string $pattern, string $expected): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte)), preg_match($expected, \chr($byte)), 'byte '.$byte);
        }

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideAlternationsOfRawCharacters(): iterable
    {
        yield 'a tab beside a letter' => ['pattern' => "/a|\t/", 'expected' => "/[a\t]/"];
        yield 'three control characters' => ['pattern' => "/\t|\n|\x0B/", 'expected' => "/[\t\n\x0B]/"];
        yield 'five of them' => ['pattern' => "/\x01|\x02|\x03|\x04|\x05/", 'expected' => "/[\x01-\x05]/"];
    }

    /**
     * "[a-zA-z]" is "[A-z]", and more often a slip for "[a-zA-Z]": what the
     * author wrote beside such a range says what the range was meant to be,
     * and stays.
     */
    #[Test]
    #[DataProvider('provideDoubtfulRanges')]
    public function test_the_members_beside_a_range_that_looks_like_a_slip_stay(string $pattern, string $expected): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte).'x'), preg_match($expected, \chr($byte).'x'), $pattern.' on byte '.$byte);
        }

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideDoubtfulRanges(): iterable
    {
        yield 'from an uppercase to a lowercase letter' => ['pattern' => '/[a-zA-z]x{1}/', 'expected' => '/[a-zA-z]x/'];
        yield 'an underscore the range holds' => ['pattern' => '/[A-z_]x{1}/', 'expected' => '/[A-z_]x/'];
        yield 'from a digit to a letter' => ['pattern' => '/[0-z_]x{1}/', 'expected' => '/[0-z_]x/'];
        yield 'from punctuation over the uppercase letters' => ['pattern' => '/[:-_AB]x{1}/', 'expected' => '/[:-_AB]x/'];
        yield 'from punctuation over the lowercase letters' => ['pattern' => '/[[-{aa]x{1}/', 'expected' => '/[[-{aa]x/'];
        yield 'from punctuation over the digits, to punctuation' => ['pattern' => '/[+-:15]x{1}/', 'expected' => '/[+-:15]x/'];
        yield 'over every printable character, meant' => ['pattern' => '/[ -~a]x{1}/', 'expected' => '/[ -~]x/'];
        yield 'from the first one after the space, meant' => ['pattern' => '/[!-ZA]x{1}/', 'expected' => '/[!-Z]x/'];
        yield 'to the last printable one, meant' => ['pattern' => '/[@-~a]x{1}/', 'expected' => '/[@-~]x/'];
        yield 'over every digit and letter, meant' => ['pattern' => '/[+-{az]x{1}/', 'expected' => '/[+-{]x/'];
        yield 'punctuation alone' => ['pattern' => '/[+-.,]x{1}/', 'expected' => '/[+-.]x/'];
        yield 'one kind of letters' => ['pattern' => '/[a-zm]x{1}/', 'expected' => '/[a-z]x/'];
        yield 'from punctuation to the letters beside it' => ['pattern' => '/[@-ZA]x{1}/', 'expected' => '/[@-Z]x/'];
        yield 'beside another range of punctuation, meant' => ['pattern' => '/[&-;=?-\[\]_a-z~&]x{1}/', 'expected' => '/[&-;=?-\[\]_a-z~]x/'];
        yield 'numbers written as a range' => ['pattern' => '/[0-255]x{1}/', 'expected' => '/[0-255]x/'];
        yield 'numbers written as a range, beside every digit' => ['pattern' => '/[\d0-2551]x{1}/', 'expected' => '/[\d0-2551]x/'];
        yield 'from punctuation over the digits, beside every digit' => ['pattern' => '/[A-Za-z\d+-_1]x{1}/', 'expected' => '/[A-Za-z\d+-_1]x/'];
    }

    /**
     * Without "u" a letter of two bytes is two items, and a repeat after it
     * is one of its last byte. A pattern that was whole characters is left
     * so: the first byte written "\xC3" beside the last one as it is would
     * be no text a file in UTF-8 or a JSON answer could hold.
     *
     * @param non-empty-list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideLettersOfTwoBytes')]
    public function test_a_letter_of_two_bytes_is_not_written_in_halves(string $pattern, string $expected, array $subjects): void
    {
        $found = [];
        foreach ($subjects as $subject) {
            $found[] = preg_match($pattern, $subject, $matches);
            $this->assertSame(end($found), preg_match($expected, $subject, $kept), bin2hex($subject));
            $this->assertSame($matches, $kept, bin2hex($subject));
        }
        $this->assertContains(1, $found);
        $this->assertContains(0, $found);

        $this->assertTrue(mb_check_encoding($pattern, 'UTF-8'));
        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>}>
     */
    public static function provideLettersOfTwoBytes(): iterable
    {
        yield 'a repeat of its last byte between two others' => ['pattern' => '/é{1}é*é{1}\xC3/', 'expected' => '/éé*é\xC3/', 'subjects' => ["\u{E9}\u{E9}\u{E9}\xC3", "\u{E9}\xC3\xA9\xA9\u{E9}\xC3", "\u{E9}\u{E9}"]];
        yield 'the same under i' => ['pattern' => '/é{1}é*é{1}\xC3/i', 'expected' => '/éé*é\xC3/i', 'subjects' => ["\u{E9}\xC3\u{E9}\xC3", "\u{E9}\u{E9}"]];
        yield 'after a byte written by its number' => ['pattern' => '/\x82é{1}é*/', 'expected' => '/\x82éé*/', 'subjects' => ["\x82\u{E9}\u{E9}", "\x82\u{E9}\xC3", "\u{E9}\u{E9}"]];
        yield 'a letter of three bytes' => ['pattern' => '/\x82€{1}€+/', 'expected' => '/\x82€€+/', 'subjects' => ["\x82\u{20AC}\u{20AC}", "\u{20AC}\u{20AC}"]];
        yield 'beside others that lose their group' => ['pattern' => '/(?:é)è é{1,}/', 'expected' => '/éè é+/', 'subjects' => ["\u{E9}\u{E8} \u{E9}\xA9", "\u{E9}\u{E8}"]];
        yield 'a space between its two bytes, under x' => ['pattern' => '/(?:é)é{1,} é{1}è/x', 'expected' => '/éé+ éè/x', 'subjects' => ["\u{E9}\u{E9}\xA9\u{E9}\u{E8}", "\u{E9}\u{E9}"]];
        yield 'before the first byte of another' => ['pattern' => '/é{1}\xC3é*/', 'expected' => '/é\xC3é*/', 'subjects' => ["\u{E9}\xC3\u{E9}", "\u{E9}\u{E9}"]];
    }

    #[Test]
    #[DataProvider('provideBracketsWrittenBare')]
    public function test_a_part_left_as_written_keeps_its_spelling(string $pattern, string $expected, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        $this->assertSame(1, preg_match($expected, $subject, $rewritten));
        $this->assertSame($matches, $rewritten);
        // Any other byte in the place of each of the subject tells a wider
        // or a narrower class.
        $this->assertSame(self::answersOneByteAway($pattern, $subject), self::answersOneByteAway($expected, $subject));

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string}>
     */
    public static function provideBracketsWrittenBare(): iterable
    {
        yield 'a closing bracket' => ['pattern' => '/\[Page]a{1}/', 'expected' => '/\[Page]a/', 'subject' => '[Page]a'];
        yield 'closing brackets of a lookbehind' => ['pattern' => '~(?<!]]>)\s+a{1}~', 'expected' => '~(?<!]]>)\s+a~', 'subject' => '> a'];
        yield 'an opening bracket in a class' => ['pattern' => '/[^[]+a{1}/', 'expected' => '/[^[]+a/', 'subject' => 'xa'];
        yield 'beside a class written again' => ['pattern' => '/\[Page] [cbaa]/', 'expected' => '/\[Page] [a-c]/', 'subject' => '[Page] b'];
        yield 'beside a class that loses its own backslashes' => ['pattern' => '/\[Page][@\-\-]/', 'expected' => '/\[Page][-@]/', 'subject' => '[Page]-'];
        yield 'under a quantifier written again' => ['pattern' => '/[^[]{1,}x/', 'expected' => '/[^[]+x/', 'subject' => 'ax'];
        yield 'out of a group that said nothing' => ['pattern' => '/(?:[^[])+x/', 'expected' => '/[^[]+x/', 'subject' => 'ax'];
        yield 'a letter of two bytes, four times' => ['pattern' => '/ééééx{1}/', 'expected' => '/ééééx/', 'subject' => 'ééééx'];
        yield 'one more time, repeated' => ['pattern' => '/ééééé?x{1}/', 'expected' => '/ééééé?x/', 'subject' => 'éééééx'];
        yield 'that letter five times, shorter counted' => ['pattern' => '/éééééx/', 'expected' => '/(?:é){5}x/', 'subject' => 'éééééx'];
        yield 'beside a counted run' => ['pattern' => '/\[]aaaa/', 'expected' => '/\[]a{4}/', 'subject' => '[]aaaa'];
        yield 'on both sides of the item written again' => ['pattern' => '/\[x{1}]/', 'expected' => '/\[x]/', 'subject' => '[x]'];
        yield 'beside a backslash that says nothing' => ['pattern' => '/[^\)]+]a{1}/', 'expected' => '/[^)]+]a/', 'subject' => 'b]a'];
        yield 'a line feed after the pattern' => ['pattern' => "/\\[Page]a{1}/\n", 'expected' => "/\\[Page]a/\n", 'subject' => '[Page]a'];
        yield 'letters past ASCII in a class' => ['pattern' => '/[éè]{1,}/', 'expected' => '/[éè]+/', 'subject' => 'é'];
        yield 'one whose first byte another member holds' => ['pattern' => '/[é\p{Lu}]{1}x/', 'expected' => '/[é\p{Lu}]x/', 'subject' => "\xC3x"];
        yield 'one whose last byte does, under x' => ['pattern' => '/[é\P{L}] {1,1}x/x', 'expected' => '/[é\P{L}]x/x', 'subject' => "\xA9x"];
        yield 'a repeat of the last byte of a letter' => ['pattern' => '/é+\[p]x{1}/', 'expected' => '/é+\[p]x/', 'subject' => 'é[p]x'];
        yield 'that repeat, laid out under x' => ['pattern' => '/é+  a  b  c{1}/x', 'expected' => '/é+  a  b  c/x', 'subject' => 'éabc'];
        yield 'a script run by its short name' => ['pattern' => '/(*sr:a)x{1}/', 'expected' => '/(*sr:a)x/', 'subject' => 'ax'];
        yield 'a lookahead by its name' => ['pattern' => '/(*pla:a)ax{1}/', 'expected' => '/(*pla:a)ax/', 'subject' => 'ax'];
        yield 'a lookahead by its name, written again inside' => ['pattern' => '/(*pla:a{1})ax/', 'expected' => '/(*pla:a)ax/', 'subject' => 'ax'];
        yield 'letters past ASCII in a class sorted again' => ['pattern' => '/[é!-\/<!]{1}x/', 'expected' => '/[!-\/<é]x/', 'subject' => '/x'];
        yield 'a letter past ASCII out of its group' => ['pattern' => '/(?:é)x/', 'expected' => '/éx/', 'subject' => 'éx'];
        yield 'one before the same letter, repeated' => ['pattern' => '/(?:é)é?x/', 'expected' => '/éé?x/', 'subject' => 'ééx'];
        yield 'one read once, whose last byte alone is written again' => ['pattern' => '/aé{1}b/', 'expected' => '/aéb/', 'subject' => 'aéb'];
        yield 'one after the same letter, read once' => ['pattern' => '/éé{1,1}[ab]/', 'expected' => '/éé[ab]/', 'subject' => 'ééa'];
        yield 'one before the same letter, read once' => ['pattern' => '/xé{1,1}é/', 'expected' => '/xéé/', 'subject' => 'xéé'];
        yield 'one whose last byte is read twice' => ['pattern' => '/(.{1}éé{2,2})/i', 'expected' => '/(.éé{2})/i', 'subject' => "xéé\xA9"];
        yield 'one under x' => ['pattern' => '/(?:é)x /x', 'expected' => '/éx /x', 'subject' => 'éx'];
        yield 'one after its first byte, escaped' => ['pattern' => '/\xC3(?:é)x/', 'expected' => '/\xC3éx/', 'subject' => "\xC3éx"];
        yield 'one written as two escapes' => ['pattern' => '/\xC3\xA9(?:x)y/', 'expected' => '/\xC3\xA9xy/', 'subject' => 'éxy'];
        yield 'one whose last byte x skips, out of its class' => ['pattern' => '/[Å]\xC3\x85(?:a)b/x', 'expected' => '/[Å]\xC3\x85ab/x', 'subject' => "\xC3\xC3\x85ab"];
        yield 'a closing bracket sorted off the front' => ['pattern' => '/[]é~;~]x/', 'expected' => '/[;\]~é]x/', 'subject' => ']x'];
        yield 'one sorted off the front of a negated class' => ['pattern' => '/[^]~;~]x/', 'expected' => '/[^;\]~]x/', 'subject' => 'ax'];
        yield 'one sorted off the front, that opens a range' => ['pattern' => '/[]-a;;]x/', 'expected' => '/[;\]-a]x/', 'subject' => '_x'];
        yield 'a hyphen sorted off the front' => ['pattern' => '/[-!=\]=é]x/', 'expected' => '/[!\-=\]é]x/', 'subject' => '-x'];
        yield 'one sorted before a range' => ['pattern' => '/[-:~+-9é+]x/', 'expected' => '/[+-9:~é]x/', 'subject' => '-x'];
        yield 'one after a range, sorted' => ['pattern' => '/[0-9-!!é]x/', 'expected' => '/[!\-0-9é]x/', 'subject' => '-x'];
        yield 'one that opens a range, sorted' => ['pattern' => '/[--\/!!é]x/', 'expected' => '/[!\--\/é]x/', 'subject' => '.x'];
        yield 'one after a range, left there' => ['pattern' => '/[0-9-é]x{1}/', 'expected' => '/[0-9-é]x/', 'subject' => '-x'];
        yield 'a mark by its short name' => ['pattern' => '/(*:m)ab{1}/', 'expected' => '/(*:m)ab/', 'subject' => 'ab'];
        yield 'a quoted run' => ['pattern' => '/\Q[a]\Ex{1}/', 'expected' => '/\Q[a]\Ex/', 'subject' => '[a]x'];
        yield 'a pair of brackets that need one backslash' => ['pattern' => '/\[Page\]a{1}/', 'expected' => '/\[Page\]a/', 'subject' => '[Page]a'];
        yield 'both brackets in a class, written alike' => ['pattern' => '/[\[\]a]x{1}/', 'expected' => '/[\[\]a]x/', 'subject' => '[x'];
        yield 'one that opens a class, with a backslash it needs none of' => ['pattern' => '/[a\[]x{1}/', 'expected' => '/[a[]x/', 'subject' => '[x'];
        yield 'a caret that negates nothing' => ['pattern' => '/[a\^]x{1}/', 'expected' => '/[a^]x/', 'subject' => '^x'];
        yield 'a caret that opens its class' => ['pattern' => '/[\^a]x{1}/', 'expected' => '/[\^a]x/', 'subject' => '^x'];
        yield 'one that opens a range' => ['pattern' => '/[\^-a]x{1}/', 'expected' => '/[\^-a]x/', 'subject' => '_x'];
        yield 'one of a negated class' => ['pattern' => '/[^\^a]x{1}/', 'expected' => '/[^^a]x/', 'subject' => 'bx'];
        yield 'a caret sorted to the front' => ['pattern' => '/[aab^]/', 'expected' => '/[\^ab]/', 'subject' => '^'];
    }

    /**
     * Each group taken off gives what it holds to the items before it, which
     * are not written again.
     */
    #[Test]
    public function test_thousands_of_groups_in_a_row_are_taken_off_in_one_pass(): void
    {
        $this->assertSame([1, 0], [preg_match('/'.str_repeat('(?:abc)\d', 3).'/', 'abc1abc2abc3'), preg_match('/'.str_repeat('(?:abc)\d', 3).'/', 'abc1abc2')]);
        $this->assertSame([1, 0], [preg_match('/'.str_repeat('abc\d', 3).'/', 'abc1abc2abc3'), preg_match('/'.str_repeat('abc\d', 3).'/', 'abc1abc2')]);

        $parser = RegexParser::create(['cache' => null, 'max_pattern_length' => 1_000_000]);
        $rewritten = $parser->parse('/'.str_repeat('(?:abc)\d', 3).'/')->accept(new Rewriter());
        $this->assertInstanceOf(RegexNode::class, $rewritten);
        $this->assertSame('/'.str_repeat('abc\d', 3).'/', $rewritten->accept(new PatternPrinter()));

        // Parsed before: only the rewrite is timed. Sixteen times the groups
        // take sixteen times as long, and sixty where the items before a
        // group are written again at each.
        $rewriting = static function (int $groups) use ($parser): \Closure {
            $tree = $parser->parse('/'.str_repeat('(?:abc)\d', $groups).'/');

            return static function () use ($tree): void {
                $tree->accept(new Rewriter());
            };
        };
        $seconds = CpuClock::leastInTurn(['few' => $rewriting(1_250), 'many' => $rewriting(20_000)]);
        $this->assertLessThan(32 * $seconds['few'], $seconds['many'], \sprintf('%.1f ms for 1,250 groups, %.1f ms for 20,000.', 1e3 * $seconds['few'], 1e3 * $seconds['many']));
    }

    /**
     * The letters before one written in halves are read in one run, which
     * takes nothing from the stack of the JIT for each of them.
     */
    #[Test]
    public function test_a_letter_after_thousands_of_others_is_written_whole(): void
    {
        $letters = str_repeat('éèà', 1500);
        $this->assertSame(1, preg_match('/'.$letters.'é{1}é*é{1}\xC3/', $letters."ééé\xC3"), preg_last_error_msg());
        $this->assertSame(1, preg_match('/'.$letters.'éé*é\xC3/', $letters."ééé\xC3"), preg_last_error_msg());

        $this->assertSame('/'.$letters.'éé*é\xC3/', (new Optimizer())->optimize('/'.$letters.'é{1}é*é{1}\xC3/')->optimized);
    }

    /**
     * Each level of nesting is gone through once, and not printed again at
     * each.
     */
    #[Test]
    #[DataProvider('provideNestedPatterns')]
    public function test_nested_groups_are_written_in_one_pass(string $body, string $flags): void
    {
        $nested = static fn (int $depth, int $items): string => '/'.str_repeat('(?:', $depth).str_repeat($body, $items).'a{1}'.str_repeat('c)?', $depth).'/'.$flags;
        $this->assertSame(1, preg_match($nested(240, 2000), ''));

        $optimizer = new Optimizer(RegexParser::create(['cache' => null]));
        $this->assertSame(str_replace('a{1}', 'a', $nested(240, 2000)), $optimizer->optimize($nested(240, 2000))->optimized);

        $this->assertReadOnceAtAnyDepth(static function (int $depth, int $items) use ($optimizer, $nested): \Closure {
            $pattern = $nested($depth, $items);

            return static function () use ($optimizer, $pattern): void {
                $optimizer->optimize($pattern);
            };
        }, 125);
    }

    /**
     * The items of a group taken off go into those around it, and are not
     * read again with them at each level. The rewriter is timed alone: the
     * rest of the call, which takes longer, would hide it.
     */
    #[Test]
    #[DataProvider('provideNestedIdleGroups')]
    public function test_nested_groups_that_hold_nothing_are_taken_off_in_one_pass(string $level, string $written): void
    {
        // Read again, a word is taken apart into its letters.
        $word = str_repeat('abcdefghij', 10);
        $nested = static fn (int $depth, int $items): string => '/'.str_repeat('(?:', $depth).str_repeat($word.'\d', $items).str_repeat($level.')', $depth).'z/';
        $flat = static fn (int $depth, int $items): string => '/'.str_repeat($word.'\d', $items).str_repeat($written, $depth).'z/';
        $parser = RegexParser::create(['cache' => null]);
        $optimizer = new Optimizer($parser);
        $options = new OptimizerOptions(verifyWithAutomata: false);
        foreach ([[3, 6], [240, 80]] as [$depth, $items]) {
            $subject = str_repeat($word.'1', $items).str_repeat('xx1', $depth).'z';
            $this->assertSame(1, preg_match($nested($depth, $items), $subject), preg_last_error_msg());
            $this->assertSame(1, preg_match($flat($depth, $items), $subject), preg_last_error_msg());
            $this->assertSame([0, 0], [preg_match($nested($depth, $items), substr($subject, 1)), preg_match($flat($depth, $items), substr($subject, 1))]);

            $this->assertSame($flat($depth, $items), $optimizer->optimize($nested($depth, $items), $options)->optimized);
        }

        $this->assertReadOnceAtAnyDepth(static function (int $depth, int $items) use ($parser, $nested): \Closure {
            $tree = $parser->parse($nested($depth, $items));

            return static function () use ($parser, $tree): void {
                $tree->accept(new Rewriter(simplify: true, target: $parser->target()));
            };
        }, 5);
    }

    /**
     * A long word that groups which hold nothing stand around: only the
     * letters at its two ends may go on those beside it.
     */
    #[Test]
    public function test_a_long_word_in_nested_groups_is_read_once(): void
    {
        $nested = static fn (int $depth, int $items): string => '/'.str_repeat('(?:', $depth).str_repeat('ab', 50 * $items).str_repeat('c)', $depth).'/';
        $parser = RegexParser::create(['cache' => null]);
        $optimizer = new Optimizer($parser);
        $options = new OptimizerOptions(verifyWithAutomata: false);
        foreach ([[1, 1], [2, 1], [3, 1], [4, 1], [240, 20]] as [$depth, $items]) {
            $ends = $depth < 4 ? str_repeat('c', $depth) : 'c{'.$depth.'}';
            $flat = '/'.str_repeat('ab', 50 * $items).$ends.'/';
            $subject = str_repeat('ab', 50 * $items).str_repeat('c', $depth);
            $this->assertSame([1, 1], [preg_match($nested($depth, $items), $subject), preg_match($flat, $subject)], preg_last_error_msg());
            $this->assertSame([0, 0], [preg_match($nested($depth, $items), substr($subject, 0, -1)), preg_match($flat, substr($subject, 0, -1))]);

            $this->assertSame($flat, $optimizer->optimize($nested($depth, $items), $options)->optimized, $depth.' groups');
        }

        $this->assertReadOnceAtAnyDepth(static function (int $depth, int $items) use ($parser, $nested): \Closure {
            $tree = $parser->parse($nested($depth, $items));

            return static function () use ($parser, $tree): void {
                $tree->accept(new Rewriter(simplify: true, target: $parser->target()));
            };
        }, 5);
    }

    /**
     * @return iterable<string, array{level: string, written: string}>
     */
    public static function provideNestedIdleGroups(): iterable
    {
        yield 'items after each' => ['level' => 'xx\w', 'written' => 'xx\w'];
        yield 'a group after each' => ['level' => '(?:xx\w)', 'written' => 'xx\w'];
    }

    /**
     * @return iterable<string, array{body: string, flags: string}>
     */
    public static function provideNestedPatterns(): iterable
    {
        yield 'on one line' => ['body' => '\]b', 'flags' => ''];
        yield 'laid out under x' => ['body' => '\] b', 'flags' => 'x'];
    }

    /**
     * What a pattern finds in the subject with one of its bytes replaced, by
     * the subjects it finds something in, written in hexadecimal.
     *
     * @return array<string, list<array{string, int}>>
     */
    private static function answersOneByteAway(string $pattern, string $subject): array
    {
        $answers = [];
        for ($at = 0, $length = \strlen($subject); $at < $length; $at++) {
            for ($byte = 0; $byte < 0x100; $byte++) {
                $other = substr_replace($subject, \chr($byte), $at, 1);
                if (0 !== preg_match($pattern, $other, $matches, \PREG_OFFSET_CAPTURE)) {
                    $answers[bin2hex($other)] = array_values($matches);
                }
            }
        }

        return $answers;
    }

    /**
     * Sixteen times the levels around sixteen times the items take some
     * twenty times as long where each item is read once, and about two
     * hundred where each level reads again all it holds. The bound stands
     * between the two, a factor of two and more from each.
     *
     * @param \Closure(int, int): (\Closure(): void) $reading what reads a pattern of so many levels around so many items
     */
    private function assertReadOnceAtAnyDepth(\Closure $reading, int $items): void
    {
        $seconds = CpuClock::leastInTurn([15 => $reading(15, $items), 240 => $reading(240, 16 * $items)]);

        $this->assertLessThan(64 * $seconds[15], $seconds[240], \sprintf('%.1f ms for 15 levels, %.1f ms for 240.', 1e3 * $seconds[15], 1e3 * $seconds[240]));
    }
}
