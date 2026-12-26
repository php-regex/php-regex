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

use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A shorthand class is written for a class only where the two match the
 * same characters whatever the program does. Without "u", PHP builds the
 * tables of "\w" from LC_CTYPE once a program calls setlocale(): under a
 * Latin-1 locale "\w" takes "\xE9" and "[a-zA-Z0-9_]" does not, so a word
 * class is never written "\w". "\d" stays the ten ASCII digits under every
 * locale, as C's isdigit() is; under "(*UCP)" it reads Unicode properties,
 * as under "u". A class whose members would only move keeps the order it
 * is written in.
 */
final class LocaleIndependentShorthandTest extends TestCase
{
    /**
     * The locales that read "\xE9" as a letter, under the names systems
     * give them.
     */
    private const LATIN1_LOCALES = ['fr_FR.ISO8859-1', 'fr_FR.iso88591', 'fr_FR.ISO-8859-1', 'de_DE.ISO8859-1', 'en_US.ISO8859-1', 'fr_FR'];

    /**
     * The locales whose tables pair "i" with no "I", as glibc's Turkish does
     * and macOS's does not.
     */
    private const TURKISH_LOCALES = ['tr_TR.utf8', 'tr_TR.UTF-8', 'tr_TR.ISO8859-9', 'tr_TR.iso88599', 'tr_TR'];

    /**
     * The locales that read the byte of the no-break space as a space, on
     * macOS and not under glibc.
     */
    private const SPACING_LOCALES = ['en_US.UTF-8', 'fr_FR.UTF-8'];

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_the_rewrite_keeps_the_class_where_the_shorthand_may_differ(string $pattern, string $expected, array $subjects): void
    {
        $optimized = Regex::create(['cache' => null])->optimize($pattern)->optimized;

        $this->assertSame($expected, $optimized);
        foreach ($subjects as $subject) {
            $this->assertSame(preg_match($pattern, $subject), preg_match($optimized, $subject), \sprintf('%s rewritten as %s differs on %s.', $pattern, $optimized, bin2hex($subject)));
        }
    }

    /**
     * Run apart: once setlocale() named a locale, PHP keeps building PCRE's
     * tables from LC_CTYPE, even after the previous name is set back. Where
     * the machine has no Latin-1 locale, the C locale stays, and the answer
     * must be the same.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_the_rewrite_matches_what_the_class_matches_under_a_latin1_locale(): void
    {
        setlocale(\LC_CTYPE, self::LATIN1_LOCALES);
        $regex = Regex::create(['cache' => null]);

        foreach (self::provideClasses() as ['pattern' => $pattern, 'subjects' => $subjects]) {
            $optimized = $regex->optimize($pattern)->optimized;
            foreach ($subjects as $subject) {
                $this->assertSame(
                    preg_match($pattern, $subject),
                    preg_match($optimized, $subject),
                    \sprintf('%s rewritten as %s differs on %s under %s.', $pattern, $optimized, bin2hex($subject), (string) setlocale(\LC_CTYPE, '0')),
                );
            }
        }
    }

    /**
     * What a member holds beside the others, some locale alone tells: the
     * tables of C, which a target that names no locale reads, do not. Run
     * apart, as above. A machine that has no such locale compares the two
     * under C.
     *
     * @param non-empty-list<string> $locales
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideMembersALocaleTakesOut')]
    public function test_a_member_some_locale_takes_out_of_the_others_stays(string $pattern, string $shorter, string $subject, array $locales): void
    {
        $this->assertSame(preg_match($shorter, $subject), preg_match($pattern, $subject), 'The tables of C tell the two apart.');
        $optimized = Regex::create(['cache' => null])->optimize($pattern)->optimized;

        setlocale(\LC_CTYPE, $locales);
        $told = 0 === match ($locales) {
            self::TURKISH_LOCALES => preg_match('/i/i', 'I'),
            self::SPACING_LOCALES => preg_match('/[^[:space:]]/', "\xA0"),
            default => preg_match('/[^[:alpha:]]/', "\xE9"),
        };
        $this->assertSame($told, preg_match($shorter, $subject) !== preg_match($pattern, $subject), \sprintf('%s and %s on %s under %s.', $pattern, $shorter, bin2hex($subject), (string) setlocale(\LC_CTYPE, '0')));

        $this->assertSame($pattern, $optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string, locales: non-empty-list<string>}>
     */
    public static function provideMembersALocaleTakesOut(): iterable
    {
        yield 'a byte beside all but a word character' => ['pattern' => '/[\W\xE9]/', 'shorter' => '/\W/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'the bytes past ASCII' => ['pattern' => '/[\W\x80-\xFF]/', 'shorter' => '/\W/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'a byte in a class of all but' => ['pattern' => '/[^\W\xE9]/', 'shorter' => '/\w/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'a byte beside all but a letter' => ['pattern' => '/[[:^alpha:]\xE9]/', 'shorter' => '/[[:^alpha:]]/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'the no-break space beside all but a space' => ['pattern' => '/[\S\xA0]/', 'shorter' => '/\S/', 'subject' => "\xA0", 'locales' => self::SPACING_LOCALES];
        yield 'capitals beside small letters, under i' => ['pattern' => '/[a-zA-Z.]/i', 'shorter' => '/[a-z.]/i', 'subject' => 'I', 'locales' => self::TURKISH_LOCALES];
        yield 'small letters beside capitals, under i' => ['pattern' => '/[A-Za-z.]/i', 'shorter' => '/[A-Z.]/i', 'subject' => 'i', 'locales' => self::TURKISH_LOCALES];
        yield 'i in both cases, under i' => ['pattern' => '/[iI]/i', 'shorter' => '/i/i', 'subject' => 'I', 'locales' => self::TURKISH_LOCALES];
        yield 'i in both cases, under i and u' => ['pattern' => '/[iI]/iu', 'shorter' => '/i/iu', 'subject' => 'I', 'locales' => self::TURKISH_LOCALES];
    }

    /**
     * The rewriter merges the members of a word class, keeps their order
     * where they would only move, and never writes it "\w": no change it
     * records names a shorthand for it.
     */
    #[Test]
    #[DataProvider('provideWordClasses')]
    public function test_the_word_class_stays_a_class_for_the_rewriter(string $pattern, string $expected): void
    {
        $rewriter = new Rewriter();
        $rewritten = Regex::create(['cache' => null])->parse($pattern)->accept($rewriter);

        $this->assertSame($expected, $rewritten->accept(PatternPrinter::asWritten()));
        $this->assertSame([], array_values(array_filter($rewriter->changes(), static fn (string $change): bool => str_contains($change, '\\w'))));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideWordClasses(): iterable
    {
        yield 'the word class' => ['pattern' => '/[a-zA-Z0-9_]/', 'expected' => '/[a-zA-Z0-9_]/'];
        yield 'negated' => ['pattern' => '/[^_0-9A-Za-z]/', 'expected' => '/[^_0-9A-Za-z]/'];
        yield 'a member written twice' => ['pattern' => '/[a-zA-Z0-9__]/', 'expected' => '/[0-9A-Z_a-z]/'];
        yield 'one member more' => ['pattern' => '/[a-zA-Z0-9_-]/', 'expected' => '/[a-zA-Z0-9_-]/'];
        yield 'the underscore missing' => ['pattern' => '/[a-zA-Z0-9]/', 'expected' => '/[a-zA-Z0-9]/'];
        yield 'under u' => ['pattern' => '/[a-zA-Z0-9_]/u', 'expected' => '/[a-zA-Z0-9_]/u'];
        yield 'under (*UCP)' => ['pattern' => '/(*UCP)[a-zA-Z0-9_]/', 'expected' => '/(*UCP)[a-zA-Z0-9_]/'];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: list<string>}>
     */
    public static function provideClasses(): iterable
    {
        yield 'the word class without u' => [
            'pattern' => '/^[a-zA-Z0-9_]+$/',
            'expected' => '/^[a-zA-Z0-9_]+$/',
            'subjects' => ["caf\xE9", 'cafe_1', '-'],
        ];

        yield 'the negated word class without u' => [
            'pattern' => '/^[^a-zA-Z0-9_]$/',
            'expected' => '/^[^a-zA-Z0-9_]$/',
            'subjects' => ["\xE9", '-', 'a'],
        ];

        yield 'the word class under u' => [
            'pattern' => '/^[a-zA-Z0-9_]+$/u',
            'expected' => '/^[a-zA-Z0-9_]+$/u',
            'subjects' => ['café', 'cafe_1'],
        ];

        yield 'the digits without u' => [
            'pattern' => '/^[0-9]+$/',
            'expected' => '/^\d+$/',
            'subjects' => ['2026', "\xB2", "\xBD"],
        ];

        yield 'the digits under (*UCP) in UTF mode' => [
            'pattern' => '/(*UTF)(*UCP)^[0-9]$/',
            'expected' => '/(*UTF)(*UCP)^[0-9]$/',
            'subjects' => ["\u{0663}", '3'],
        ];

        yield 'the digits merged into a class under (*UCP) in UTF mode' => [
            'pattern' => '/(*UTF)(*UCP)^(?:\d|[a])$/',
            'expected' => '/(*UTF)(*UCP)^(?:\d|a)$/',
            'subjects' => ["\u{0663}", '3', 'a'],
        ];
    }
}
