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

use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Without u a class that holds bytes above 0x7F takes one byte of a
 * character, where the targets take a character. It is written where the
 * two find the same match in every UTF-8 subject: the class holds none of
 * those bytes once negated, or all of them in a repeat that takes a
 * character to its end.
 */
final class WholeCharactersTest extends TestCase
{
    use PhpUnitForwardCompat;

    private const SUBJECTS = ['', 'a', 'é', 'жук', 'aé b', '漢字', '😀', 'x😀é=', '"é\\é"', "é\n", '$é1', '1é', "a\u{A0}", 'é,é', '9漢', 'caf', 'café!'];

    /**
     * @param string $alike the pattern that takes characters, under u
     */
    #[Test]
    #[DataProvider('provideWrittenClasses')]
    public function test_a_class_that_takes_characters_whole_is_written(string $pattern, string $alike, string $javascript, string $python, string $go): void
    {
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($alike, $subject), self::matched($pattern, $subject), $pattern.' on '.$subject);
        }

        $regex = Regex::create();
        $this->assertSame($javascript, $regex->transpile($pattern, 'javascript')->pattern);
        $this->assertSame($python, $regex->transpile($pattern, 'python')->pattern);
        $this->assertSame($go, $regex->transpile($pattern, 'go')->pattern);
        $this->assertSame($go, $regex->transpile($pattern, 'rust')->pattern);
        $this->assertStringNotContainsString('takes one byte', implode(' ', $regex->transpile($pattern, 'javascript')->warnings));
    }

    /**
     * @return iterable<string, array{pattern: string, alike: string, javascript: string, python: string, go: string}>
     */
    public static function provideWrittenClasses(): iterable
    {
        yield 'a run' => [
            'pattern' => '/[\x80-\xFF]+/',
            'alike' => '/[\x{80}-\x{10FFFF}]+/u',
            'javascript' => '[\x80-\uFFFF]+',
            'python' => '[\x80-\U0010FFFF]+',
            'go' => '[\x80-\x{10FFFF}]+',
        ];
        yield 'an identifier' => [
            'pattern' => '/^[a-z\x7f-\xff][a-z0-9\x7f-\xff]*\z/',
            'alike' => '/^[a-z\x7f-\x{10FFFF}][a-z0-9\x7f-\x{10FFFF}]*\z/u',
            'javascript' => '^[a-z\x7F-\uFFFF][0-9a-z\x7F-\uFFFF]*$',
            'python' => '^[a-z\x7F-\U0010FFFF][0-9a-z\x7F-\U0010FFFF]*\Z',
            'go' => '^[a-z\x7F-\x{10FFFF}][0-9a-z\x7F-\x{10FFFF}]*\z',
        ];
        yield 'both cases under i' => [
            'pattern' => '/[k\x80-\xFF]+/i',
            'alike' => '/[kK\x{80}-\x{10FFFF}]+/u',
            'javascript' => '[Kk\x80-\uFFFF]+',
            'python' => '(?-i:[Kk\x80-\U0010FFFF])+',
            'go' => '[Kk\x80-\x{10FFFF}]+',
        ];
        yield 'a run given back to what follows' => [
            'pattern' => '/([a\x80-\xFF]+)a/',
            'alike' => '/([a\x{80}-\x{10FFFF}]+)a/u',
            'javascript' => '([a\x80-\uFFFF]+)a',
            'python' => '([a\x80-\U0010FFFF]+)a',
            'go' => '([a\x80-\x{10FFFF}]+)a',
        ];
        yield 'turns of one character' => [
            'pattern' => '/"(?:\\\\.|[^"\\\\]|[\x80-\xFF])*"/',
            'alike' => '/"(?:\\\\.|[^"\\\\]|[\x{80}-\x{10FFFF}])*"/u',
            'javascript' => '"(?:\\\\[^\n]|[^"\\\\]|[\x80-\uFFFF])*"',
            'python' => '"(?:\\\\.|[^"\\\\]|[\x80-\U0010FFFF])*"',
            'go' => '"(?:\\\\.|[^"\\\\]|[\x80-\x{10FFFF}])*"',
        ];
        yield 'a class of ASCII characters' => [
            'pattern' => '/^[^@"\x80-\xFF]@?/',
            'alike' => '/^[\x00-!#-?A-\x7F]@?/u',
            'javascript' => '^[\x00-\x21\x23-\x3FA-\x7F]@?',
            'python' => '^[\x00-\x21\x23-\x3FA-\x7F]@?',
            'go' => '^[\x00-!#-?A-\x7F]@?',
        ];
        yield 'no character' => [
            'pattern' => '/a[^\x00-\xFF]|1/',
            'alike' => '/1/u',
            'javascript' => 'a[]|1',
            'python' => 'a(?!)|1',
            'go' => 'a[^\x00-\x{10FFFF}]|1',
        ];
        yield 'a character among the bytes' => [
            'pattern' => '/[é\x80-\xFF]+a/',
            'alike' => '/[\x{80}-\x{10FFFF}]+a/u',
            'javascript' => '[\x80-\uFFFF]+a',
            'python' => '[\x80-\U0010FFFF]+a',
            'go' => '[\x80-\x{10FFFF}]+a',
        ];
        yield 'a possessive run' => [
            'pattern' => '/^[^,\x80-\xFF]*+[\x80-\xFF]++,/',
            'alike' => '/^[\x00-+\--\x7F]*+[\x{80}-\x{10FFFF}]++,/u',
            'javascript' => '^[\x00-\x2B\x2D-\x7F]*[\x80-\uFFFF]+,',
            'python' => '^[\x00-\x2B\x2D-\x7F]*[\x80-\U0010FFFF]+,',
            'go' => '^[\x00-+\--\x7F]*[\x80-\x{10FFFF}]+,',
        ];
        yield 'a character spelled by its bytes' => [
            'pattern' => '/^\xC3\xA9|\xE6\xBC\xA2/',
            'alike' => '/^\x{E9}|\x{6F22}/u',
            'javascript' => '^\xE9|\u6F22',
            'python' => '^\xE9|\u6F22',
            'go' => '^\xE9|\x{6F22}',
        ];
        yield 'a character of four bytes' => [
            'pattern' => '/\xF0\x9F\x98\x80/',
            'alike' => '/😀/u',
            'javascript' => '😀',
            'python' => '😀',
            'go' => '😀',
        ];
    }

    #[Test]
    public function test_the_note_says_what_the_two_agree_on(): void
    {
        $this->assertSame(
            ['Wrote "[\w\x80-\xFF]" with every character past ASCII for its bytes above 0x7F: the two agree on a subject that is valid UTF-8.'],
            Regex::create()->transpile('/\{[\w\x80-\xFF]+}/', 'javascript')->notes,
        );
    }

    /**
     * A dot takes a byte that starts no character, where a subject read as
     * characters has none.
     */
    #[Test]
    public function test_a_set_beside_a_class_of_ascii_bytes_is_noted_too(): void
    {
        $this->assertSame(1, preg_match('/^[^\x80-\xFF].*$/', "a\xFF"));
        $this->assertFalse(@preg_match('/^[\x00-\x7F].*$/u', "a\xFF"));

        $this->assertSame(
            [
                'Wrote "[^\x80-\xFF]" by the characters it takes, all of them in ASCII.',
                'Read "." at offset 12 by characters, each of which the pattern takes whole: the two agree on a subject that is valid UTF-8.',
            ],
            Regex::create()->transpile('/[^\x80-\xFF].\D*/', 'go')->notes,
        );
        // Said of a class with its bytes, it is not said again.
        $this->assertSame(
            ['Wrote "[\x80-\xFF]" with every character past ASCII for its bytes above 0x7F: the two agree on a subject that is valid UTF-8.'],
            Regex::create()->transpile('/[\x80-\xFF]+.*/', 'go')->notes,
        );
    }

    /**
     * Go gets no "i", as it folds Unicode where PCRE folds ASCII without u.
     */
    #[Test]
    public function test_a_flag_i_spelled_in_the_class_is_noted(): void
    {
        $result = Regex::create()->transpile('/^[k\x80-\xFF]+/i', 'go');

        $this->assertSame('', $result->flags);
        $this->assertContains('Spelled /i out: each letter is written with every case it matches, as [aA]. Without u PCRE folds the ASCII letters alone, where Go regexp folds Unicode; under u both do, and "(?i)" is written.', $result->notes);
    }

    /**
     * In each subject PCRE finds something else than the pattern that takes
     * characters does.
     */
    #[Test]
    #[DataProvider('provideRefusedClasses')]
    public function test_a_class_that_stops_inside_a_character_is_refused(string $pattern, string $alike, string $subject): void
    {
        $this->assertNotSame(self::matched($alike, $subject), self::matched($pattern, $subject));

        $refused = [];
        foreach (Dialect::cases() as $dialect) {
            try {
                Regex::create()->transpile($pattern, $dialect);
            } catch (TranspileException) {
                $refused[] = $dialect;
            }
        }

        $this->assertSame(Dialect::cases(), $refused);
    }

    /**
     * @return iterable<string, array{pattern: string, alike: string, subject: string}>
     */
    public static function provideRefusedClasses(): iterable
    {
        yield 'once' => ['pattern' => '/[\x80-\xFF]/', 'alike' => '/[\x{80}-\x{10FFFF}]/u', 'subject' => 'é'];
        yield 'a counted repeat' => ['pattern' => '/^[\x80-\xFF]{2}$/', 'alike' => '/^[\x{80}-\x{10FFFF}]{2}$/u', 'subject' => 'é'];
        yield 'two at least' => ['pattern' => '/[\x80-\xFF][\x80-\xFF]+/', 'alike' => '/[\x{80}-\x{10FFFF}][\x{80}-\x{10FFFF}]+/u', 'subject' => 'é'];
        yield 'a lazy repeat that ends the match' => ['pattern' => '/[\x80-\xFF]+?/', 'alike' => '/[\x{80}-\x{10FFFF}]+?/u', 'subject' => 'é'];
        yield 'a repeat that gives back to a class' => ['pattern' => '/^[\x80-\xFF]+[^a]$/', 'alike' => '/^[\x{80}-\x{10FFFF}]+[^a]$/u', 'subject' => 'é'];
        yield 'a group inside a character' => ['pattern' => '/([\x80-\xFF])[\x80-\xFF]*/', 'alike' => '/([\x{80}-\x{10FFFF}])[\x{80}-\x{10FFFF}]*/u', 'subject' => 'é'];
        yield 'a repeated group' => ['pattern' => '/([a\x80-\xFF])+/', 'alike' => '/([a\x{80}-\x{10FFFF}])+/u', 'subject' => 'é'];
        yield 'some of the bytes' => ['pattern' => '/[\x80-\xBF]+/', 'alike' => '/[\x{80}-\x{BF}]+/u', 'subject' => 'é'];
        yield 'all but one byte' => ['pattern' => '/^[^\xC3]+/', 'alike' => '/^[^\x{C3}]+/u', 'subject' => 'é'];
        yield 'some of the bytes, under i' => ['pattern' => '/[a\x80-\xBF]+/i', 'alike' => '/[a\x{80}-\x{BF}]+/iu', 'subject' => 'é'];
        yield 'a run before "\B"' => ['pattern' => '/[\x80-\xFF]+\B/', 'alike' => '/[\x{80}-\x{10FFFF}]+(?![a-z])/u', 'subject' => 'éa'];
        yield 'an atomic group that keeps a character' => ['pattern' => '/(?>é|[\x80-\xFF]+)b/', 'alike' => '/(?>é|[\x{80}-\x{10FFFF}]+)b/u', 'subject' => 'ééb'];
    }

    #[Test]
    public function test_the_refusal_says_what_to_write(): void
    {
        // Under u "\x80-\xFF" names characters, up to "ÿ".
        $this->assertSame(0, preg_match('/[\x80-\xFF]/u', 'ж'));
        $this->assertSame(1, preg_match('/[\x{80}-\x{10FFFF}]/u', 'ж'));

        // "[^:]" stops inside "é" too, and the class named is repeated already.
        $this->assertSame('/[\x09\x80-\uFFFF]+:[^:]+/', Regex::create()->transpile('/[\t\x80-\xFF]+:[^:]+/', 'javascript')->literal);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('A byte above 0x7F has no equivalent in this target, which reads characters, not bytes: without the u flag "[\t\x80-\xFF]" takes one byte of a character, and the match may stop inside it. Add u, and write the characters to match: \x80-\xFF names U+0080 to U+00FF there, and \x{80}-\x{10FFFF} every character past ASCII.');
        $this->expectExceptionMessageMatches('/ every character past ASCII\.$/D');

        Regex::create()->transpile('/[\t\x80-\xFF]+:[^:]/', 'javascript');
    }

    /**
     * @return array<int|string, array{string|null, int}>|false
     */
    private static function matched(string $pattern, string $subject): array|false
    {
        return 1 === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? $matches : false;
    }
}
