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
use PHPRegex\Optimizer\RewriteKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A class written again is no longer than the author's, and a part the
 * rewrite does not touch gets no backslash it was written without.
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
        yield 'beside a rewrite of another item' => ['pattern' => '/[^ -~]x{1}/', 'expected' => '/[^ -~]x/'];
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
        yield 'digits and the colon' => ['pattern' => '/[:0-99]/', 'expected' => '/[0-9:]/'];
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
        yield 'from punctuation over the uppercase letters' => ['pattern' => '/[,-_AB]x{1}/', 'expected' => '/[,-_AB]x/'];
        yield 'from punctuation over the digits, to punctuation' => ['pattern' => '/[+-:15]x{1}/', 'expected' => '/[+-:15]x/'];
        yield 'over every printable character, meant' => ['pattern' => '/[ -~a]x{1}/', 'expected' => '/[ -~]x/'];
        yield 'from the first one after the space, meant' => ['pattern' => '/[!-Za]x{1}/', 'expected' => '/[!-Za]x/'];
        yield 'to the last printable one, meant' => ['pattern' => '/[@-~a]x{1}/', 'expected' => '/[@-~]x/'];
        yield 'over every digit and letter, meant' => ['pattern' => '/[+-{az]x{1}/', 'expected' => '/[+-{]x/'];
        yield 'punctuation alone' => ['pattern' => '/[+-.,]x{1}/', 'expected' => '/[+-.]x/'];
        yield 'one kind of letters' => ['pattern' => '/[a-zm]x{1}/', 'expected' => '/[a-z]x/'];
        yield 'from punctuation to the letters beside it' => ['pattern' => '/[@-ZA]x{1}/', 'expected' => '/[@-Z]x/'];
    }

    #[Test]
    #[DataProvider('provideBracketsWrittenBare')]
    public function test_a_part_left_as_written_gets_no_backslash(string $pattern, string $expected, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        $this->assertSame(1, preg_match($expected, $subject, $rewritten));
        $this->assertSame($matches, $rewritten);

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
    }
}
