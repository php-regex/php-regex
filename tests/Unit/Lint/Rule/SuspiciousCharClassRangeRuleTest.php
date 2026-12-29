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
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A range between two characters written as themselves takes in every
 * character between them in ASCII order: "[+-^]" is not "+", "-" and "^",
 * but forty-two characters, digits and uppercase letters among them. The
 * rule reports a range whose endpoints are letters or digits and that
 * takes in punctuation, and a range with a punctuation endpoint that takes
 * in digits or letters neither endpoint is, unless it reads as a span of
 * the printable characters, "[ -~]" or "[@-~]", or its class writes another
 * range of punctuation, as a class listing code points does. A range
 * written with escapes meant as code points, "[\x00-\x1F]", is left alone.
 */
final class SuspiciousCharClassRangeRuleTest extends TestCase
{
    private const ID = 'regex.lint.charclass.suspiciousRange';

    #[Test]
    #[DataProvider('provideRangesThatTakeInAnotherKind')]
    public function test_a_range_that_takes_in_another_kind_of_character_is_reported(string $pattern, string $message, string $hint, string $stray, string $meant): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the range takes in the stray
        // subject, the pattern the tip writes does not.
        $this->assertSame(1, preg_match($pattern, $stray), $pattern);
        $this->assertSame(0, preg_match($meant, $stray), $meant);

        $violation = $this->violation($pattern);
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertSame($message, $violation->message);
        $this->assertSame($hint, $violation->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, message: string, hint: string, stray: string, meant: string}>
     */
    public static function provideRangesThatTakeInAnotherKind(): iterable
    {
        // The token characters of a media type, "+", "-" and "^" meant as
        // three: the range takes in ":" and "@" besides.
        yield 'from "+" to "^", meant as three characters' => [
            'pattern' => '~^application/(json|[\w!#$&.+-^_]+\+json)\s*(;|$)~',
            'message' => 'Suspicious ASCII range "+-^" at offset 27 takes in digits and uppercase letters between "+" and "^" in ASCII order.',
            'hint' => 'If the hyphen is meant as itself, escape it: "+\-^".',
            'stray' => 'application/a:b+json',
            'meant' => '~^application/(json|[\w!#$&.+\-^_]+\+json)\s*(;|$)~',
        ];
        yield 'from "." to "_"' => [
            'pattern' => '/^[\w.-_]+$/',
            'message' => 'Suspicious ASCII range ".-_" at offset 4 takes in digits and uppercase letters between "." and "_" in ASCII order.',
            'hint' => 'If the hyphen is meant as itself, escape it: ".\-_".',
            'stray' => 'a@b',
            'meant' => '/^[\w.\-_]+$/',
        ];
        yield 'from "(" to "["' => [
            'pattern' => '/^[(-[]+$/',
            'message' => 'Suspicious ASCII range "(-[" at offset 2 takes in digits and uppercase letters between "(" and "[" in ASCII order.',
            'hint' => 'If the hyphen is meant as itself, escape it: "(\-[".',
            'stray' => 'Q',
            'meant' => '/^[(\-[]+$/',
        ];
        yield 'from "+" to "Z", meant as a time zone' => [
            'pattern' => '/^\d{2}:\d{2}[+-Z]$/',
            'message' => 'Suspicious ASCII range "+-Z" at offset 13 takes in digits between "+" and "Z" in ASCII order.',
            'hint' => 'If the hyphen is meant as itself, escape it: "+\-Z".',
            'stray' => '10:305',
            'meant' => '/^\d{2}:\d{2}[+\-Z]$/',
        ];
        yield 'from "," to ":" beside a space' => [
            'pattern' => '/[ ,-:;]+$/',
            'message' => 'Suspicious ASCII range ",-:" at offset 2 takes in digits between "," and ":" in ASCII order.',
            'hint' => 'If the hyphen is meant as itself, escape it: ",\-:".',
            'stray' => 'a1',
            'meant' => '/[ ,\-:;]+$/',
        ];
        // Ranges of letters or digits beside it are no sign of a class
        // written by code point.
        yield 'from "." to "_" beside ranges of letters and digits' => [
            'pattern' => '/^[a-zA-Z0-9.-_:]+$/',
            'message' => 'Suspicious ASCII range ".-_" at offset 11 takes in digits and uppercase letters between "." and "_" in ASCII order.',
            'hint' => 'If the hyphen is meant as itself, escape it: ".\-_".',
            'stray' => '@',
            'meant' => '/^[a-zA-Z0-9.\-_:]+$/',
        ];
        // An escaped punctuation character is still the character itself.
        yield 'from an escaped "+" to an escaped "^"' => [
            'pattern' => '/^[\w\+-\^]+$/',
            'message' => 'Suspicious ASCII range "\+-\^" at offset 4 takes in digits and uppercase letters between "+" and "^" in ASCII order.',
            'hint' => 'If the hyphen is meant as itself, escape it: "\+\-\^".',
            'stray' => 'a:b',
            'meant' => '/^[\w\+\-\^]+$/',
        ];
        yield 'from a digit to a lowercase letter' => [
            'pattern' => '/^[0-z]+$/',
            'message' => 'Suspicious ASCII range "0-z" at offset 2 includes punctuation between "0" and "z" in ASCII order.',
            'hint' => 'Use separate ranges for the digits and letters: [0-9A-Za-z].',
            'stray' => ':',
            'meant' => '/^[0-9A-Za-z]+$/',
        ];
        yield 'from a digit to an uppercase letter' => [
            'pattern' => '/^[0-Z]+$/',
            'message' => 'Suspicious ASCII range "0-Z" at offset 2 includes punctuation between "0" and "Z" in ASCII order.',
            'hint' => 'Use separate ranges for the digits and letters: [0-9A-Z].',
            'stray' => '@',
            'meant' => '/^[0-9A-Z]+$/',
        ];
        yield 'from a digit to a lowercase letter, both inside their kinds' => [
            'pattern' => '/^[5-c]+$/',
            'message' => 'Suspicious ASCII range "5-c" at offset 2 includes punctuation between "5" and "c" in ASCII order.',
            'hint' => 'Use separate ranges for the digits and letters: [5-9A-Za-c].',
            'stray' => '_',
            'meant' => '/^[5-9A-Za-c]+$/',
        ];
        yield 'from the last digit to the first lowercase letter' => [
            'pattern' => '/^[9-a]+$/',
            'message' => 'Suspicious ASCII range "9-a" at offset 2 includes punctuation between "9" and "a" in ASCII order.',
            'hint' => 'Use separate ranges for the digits and letters: [9A-Za].',
            'stray' => '_',
            'meant' => '/^[9A-Za]+$/',
        ];
        yield 'from an uppercase letter to a lowercase one, as before' => [
            'pattern' => '/^[A-z]+$/',
            'message' => 'Suspicious ASCII range "A-z" at offset 2 includes non-letters between "A" and "z" in ASCII order.',
            'hint' => 'Use separate ranges like [A-Z] and [a-z] (or combine as [A-Za-z]).',
            'stray' => '_',
            'meant' => '/^[A-Za-z]+$/',
        ];
    }

    #[Test]
    #[DataProvider('provideRangesMeantAsWritten')]
    public function test_a_range_meant_as_written_is_not_reported(string $pattern, string $subject): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the range takes in the subject.
        $this->assertSame(1, preg_match($pattern, $subject), $pattern);

        $this->assertNull($this->violation($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideRangesMeantAsWritten(): iterable
    {
        $printable = implode('', array_map(\chr(...), range(0x20, 0x7E)));

        yield 'every printable character' => ['pattern' => '/^[ -~]+$/', 'subject' => $printable];
        yield 'every printable character but the space' => ['pattern' => '/^[!-~]+$/', 'subject' => substr($printable, 1)];
        yield 'lowercase letters' => ['pattern' => '/^[a-z]+$/', 'subject' => 'az'];
        yield 'uppercase letters' => ['pattern' => '/^[A-Z]+$/', 'subject' => 'AZ'];
        yield 'digits' => ['pattern' => '/^[0-9]+$/', 'subject' => '09'];
        yield 'control characters by code point' => ['pattern' => '/^[\x00-\x1F]+$/', 'subject' => "\x00\x1F"];
        yield 'printable characters by code point' => ['pattern' => '/^[\x20-\x7E]+$/', 'subject' => $printable];
        yield 'from "+" to "^" by code point' => ['pattern' => '/^[\x2B-\x5E]+$/', 'subject' => '+5K^'];
        yield 'from "+" to "^" in octal' => ['pattern' => '/^[\053-\136]+$/', 'subject' => '+5K^'];
        yield 'one endpoint by code point' => ['pattern' => '/^[\x2B-^]+$/', 'subject' => '+5K^'];
        yield 'from a space by code point to "~"' => ['pattern' => '/^[\x20-~]+$/', 'subject' => $printable];
        yield 'punctuation only' => ['pattern' => '/^[!-\/:-@[-`{-~]+$/', 'subject' => '!/:@[`{~'];
        // The endpoints name every kind the range takes in.
        yield 'from punctuation to a digit' => ['pattern' => '/^[+-9]+$/', 'subject' => '+,-./09'];
        yield 'from an underscore to a lowercase letter' => ['pattern' => '/^[_-z]+$/', 'subject' => '_`az'];
        // A range from punctuation over every digit and letter reads as a
        // span of the printable characters.
        yield 'from punctuation over every digit and letter' => ['pattern' => '/^[!-z]+$/', 'subject' => '!09AZaz'];
        // A range from or to the edge of the printable characters spans a
        // block of them: the final byte of an ANSI escape sequence, its
        // parameter and intermediate bytes.
        yield 'from "@" to the last printable character' => ['pattern' => '/^\e\[[0-?]*[ -\/]*[@-~]$/', 'subject' => "\e[1;31m"];
        yield 'from the space to "?"' => ['pattern' => '/^[ -?]+$/', 'subject' => ' 09?'];
        yield 'from "^" to the last printable character' => ['pattern' => '/^[\^-~]+$/', 'subject' => '^_`az{~'];
        // A class with another range of punctuation is written by code
        // point: the characters a URL or an address allows, as RFC 3986 and
        // RFC 5322 list them.
        yield 'URL characters by range' => ['pattern' => '/^[!#$&-;=?-\[\]_a-z~]+$/', 'subject' => 'a/b?c=1&d'];
        yield 'URL characters by range, negated' => ['pattern' => '/[^!#-&*-;=?-Z_a-z~]/', 'subject' => '"'];
        yield 'address characters by range' => ['pattern' => '/^[\x01-\x08\x0B\x0C\x0E-!#-\[\]-\x7F]+$/', 'subject' => 'a.b@c'];
        yield 'hyphen escaped' => ['pattern' => '/^[+\-^]+$/', 'subject' => '+-^'];
        yield 'hyphen last' => ['pattern' => '/^[+^-]+$/', 'subject' => '+-^'];
    }

    /**
     * "_" is covered by "A-z" only as long as the range is wrong: to remove
     * it first would take it out of the class for good.
     */
    #[Test]
    #[DataProvider('provideMembersASuspiciousRangeCovers')]
    public function test_a_member_the_range_covers_is_not_reported_beside_it(string $pattern, string $meant, string $member, string $other): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $member), preg_match($meant, $member)], 'Oracle: the class matches the member, as it is written and as it is meant.');

        $this->assertSame([self::ID], $this->ids($pattern));
        $this->assertSame([$other], $this->ids($pattern, [self::ID => false]));
        $this->assertSame([], $this->ids($meant));
    }

    /**
     * @return iterable<string, array{pattern: string, meant: string, member: string, other: string}>
     */
    public static function provideMembersASuspiciousRangeCovers(): iterable
    {
        yield 'a character the range takes in' => ['pattern' => '/^[A-z0-9_]+$/', 'meant' => '/^[A-Za-z0-9_]+$/', 'member' => '_', 'other' => 'regex.lint.charclass.redundant'];
        yield 'a range the range holds' => ['pattern' => '/^[a-zA-z]+$/', 'meant' => '/^[a-zA-Z]+$/', 'member' => 'b', 'other' => 'regex.lint.charclass.redundant'];
        yield 'a range a shorthand covers' => ['pattern' => '/^[\S+-:]+$/', 'meant' => '/^[\S]+$/', 'member' => '+', 'other' => 'regex.lint.charclass.duplicateChars'];
    }

    #[Test]
    public function test_a_letter_repeated_beside_the_range_is_reported_whatever_its_case(): void
    {
        $this->assertSame(preg_match_all('/[A-zii]/iu', 'aI_z-'), preg_match_all('/[A-zi]/iu', 'aI_z-'), 'Oracle: under the tables PCRE2 is built with, the second "i" adds nothing.');

        // Tables that give "i" and "I" no other case: "[ii]" and "[i]" are
        // read otherwise there, and a class of two members is not.
        CharacterTables::useTables('xx_XX.RANGE', implode('', array_map(
            static fn (int $byte): string => \chr(Ascii::isAlpha(\chr($byte)) && !\in_array(\chr($byte), ['i', 'I'], true) ? $byte ^ 0x20 : $byte),
            range(0, 255),
        )));

        foreach (['/[A-zii]/iu' => ['regex.lint.charclass.redundant', self::ID], '/[A-zi]/iu' => [self::ID], '/[ii]/iu' => []] as $pattern => $ids) {
            $regex = Regex::create(['cache' => null, 'locale' => 'xx_XX.RANGE']);

            $this->assertSame($ids, array_column((new PatternLinter($regex->target()))->analyze($regex->parse($pattern)), 'id'), $pattern);
        }
    }

    /**
     * @param array<string, bool> $rules
     *
     * @return list<string>
     */
    private function ids(string $pattern, array $rules = []): array
    {
        return array_column((new PatternLinter(rules: $rules))->analyze(Regex::create()->parse($pattern)), 'id');
    }

    private function violation(string $pattern): ?RuleViolation
    {
        foreach ((new PatternLinter())->analyze(Regex::create()->parse($pattern)) as $violation) {
            if (self::ID === $violation->id) {
                return $violation;
            }
        }

        return null;
    }
}
