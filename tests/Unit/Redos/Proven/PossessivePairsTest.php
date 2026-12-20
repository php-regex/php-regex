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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\Backtrack\PossessivePairs;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of one character possessive when it finds the next
 * item apart from it, and it compares two types of character, or two
 * properties, by tables of its own (pcre2_auto_possess.c), which name a few
 * pairs apart that share characters: "\h" and "\S" both read U+00A0.
 *
 * The oracle is the engine itself: one attempt of the repeat on a run of a
 * character it reads, then the next item, then "(*FAIL)". A repeat made
 * possessive gives nothing back, and the attempt takes as many steps on 24
 * characters as on 8; a repeat left as written gives each character back.
 * The tables are the same from PCRE2 10.39 to 10.50, but for two refused
 * properties of one kind, which 10.50 compares as sharing a character.
 */
final class PossessivePairsTest extends TestCase
{
    /**
     * The types of character, each with how PossessivePairs names it, how
     * it is written, and a character it reads.
     */
    private const TYPES = [
        ['D', '\D', 'a'], ['d', '\d', '1'], ['S', '\S', 'a'], ['s', '\s', ' '], ['W', '\W', '!'], ['w', '\w', 'a'],
        ['.', '.', 'a'], ['.', '\N', 'a'], ['A', '(?s).', 'a'], ['h', '\h', ' '], ['H', '\H', 'a'], ['v', '\v', "\n"],
        ['V', '\V', 'a'], ['R', '\R', "\n"], ['X', '\X', 'a'],
    ];

    /**
     * What ends a subject or a line, which no repeat is made of.
     */
    private const ENDS = [['z', '\z'], ['Z', '\Z'], ['$', '$'], ['M', '(?m)$']];

    /**
     * The properties: the name, and a character with it and one without.
     */
    private const PROPERTIES = [
        ['L', 'a', '1'], ['Lu', 'A', 'a'], ['Ll', 'a', 'A'], ['N', '1', 'a'], ['Nd', '1', 'a'], ['Nl', "\u{2160}", 'a'],
        ['P', '!', 'a'], ['Pc', '_', 'a'], ['Po', '!', 'a'], ['Z', ' ', 'a'], ['Zs', ' ', 'a'], ['C', "\x01", 'a'],
        ['Cc', "\x01", 'a'], ['Cf', "\u{200B}", 'a'], ['M', "\u{301}", 'a'], ['Mn', "\u{301}", 'a'], ['S', '+', 'a'],
        ['L&', 'a', '1'], ['Xan', 'a', '!'], ['Xsp', ' ', 'a'], ['Xps', ' ', 'a'], ['Xwd', 'a', '!'], ['Xuc', '$', 'a'],
    ];

    #[Test]
    public function test_two_types_of_character_are_compared_as_the_engine_compares_them(): void
    {
        $nexts = [...array_map(static fn (array $type): array => [$type[0], $type[1]], self::TYPES), ...self::ENDS];
        foreach (self::TYPES as [$repeated, $atom, $unit]) {
            foreach ($nexts as [$next, $nextAtom]) {
                // An option set for the item before ends with it.
                $pattern = '/(*NO_START_OPT)(*NO_JIT)(?:'.$atom.'+(?-s)'.$nextAtom.')(*FAIL)/A';
                $this->assertSame(
                    self::givesNothingBack($pattern, $unit),
                    PossessivePairs::APART === PossessivePairs::compare($repeated, $next),
                    \sprintf('%s before %s, compared as "%s" and "%s".', $atom, $nextAtom, $repeated, $next),
                );
            }
        }
    }

    #[Test]
    public function test_two_properties_are_compared_as_the_engine_compares_them(): void
    {
        $atoms = [];
        foreach (self::PROPERTIES as [$name, $with, $without]) {
            $atoms[] = [PossessivePairs::property($name, false), '\p{'.$name.'}', $with];
            $atoms[] = [PossessivePairs::property($name, true), '\P{'.$name.'}', $without];
        }

        // The running engine is the oracle: it is compared as the release
        // it is.
        $refusedApart = !PcreTarget::runtime()->supports(PcreFeature::RefusedPropertiesOfOneKindShareACharacter);
        foreach ($atoms as [$repeated, $atom, $unit]) {
            foreach ([...$atoms, ['z', '\z', '']] as [$next, $nextAtom]) {
                $pattern = '/(*NO_START_OPT)(*NO_JIT)'.$atom.'+'.$nextAtom.'(*FAIL)/Au';
                $this->assertSame(
                    self::givesNothingBack($pattern, $unit),
                    PossessivePairs::APART === PossessivePairs::compare($repeated, $next, $refusedApart),
                    \sprintf('%s before %s, compared as "%s" and "%s".', $atom, $nextAtom, $repeated, $next),
                );
            }
        }
    }

    /**
     * Two refused properties of one kind, two general categories, two
     * particular ones or two scripts, share a character to PCRE2 from
     * 10.50, where up to 10.49 it found them apart when they differ and
     * made the repeat possessive, missing matches (PCRE2#1112): "\P{L}+"
     * before "\P{N}" finds nothing in "!!" there. One taken and one refused,
     * or two taken, are compared alike on every release.
     */
    #[Test]
    #[DataProvider('provideRefusedPropertiesOfOneKind')]
    public function test_two_refused_properties_of_one_kind_are_compared_as_the_target_compares_them(string $repeated, string $next, string $pattern, string $unit, int $through, int $from): void
    {
        $refusedApart = !PcreTarget::runtime()->supports(PcreFeature::RefusedPropertiesOfOneKindShareACharacter);
        $running = $refusedApart ? $through : $from;
        if (PossessivePairs::UNREAD !== $running) {
            $this->assertSame(PossessivePairs::APART === $running, self::givesNothingBack('/(*NO_START_OPT)(*NO_JIT)'.$pattern.'(*FAIL)/Au', $unit), 'Oracle: '.$pattern);
        }

        $this->assertSame($through, PossessivePairs::compare($repeated, $next, true), $pattern.', up to PCRE2 10.49');
        $this->assertSame($from, PossessivePairs::compare($repeated, $next, false), $pattern.', from PCRE2 10.50');
    }

    /**
     * @return iterable<string, array{repeated: string, next: string, pattern: string, unit: string, through: int, from: int}>
     */
    public static function provideRefusedPropertiesOfOneKind(): iterable
    {
        yield 'two general categories refused' => ['repeated' => 'PG:L', 'next' => 'PG:N', 'pattern' => '\P{L}+\P{N}', 'unit' => '!', 'through' => PossessivePairs::APART, 'from' => PossessivePairs::SHARED];
        yield 'two particular categories refused' => ['repeated' => 'PC:Lu', 'next' => 'PC:Ll', 'pattern' => '\P{Lu}+\P{Ll}', 'unit' => '1', 'through' => PossessivePairs::APART, 'from' => PossessivePairs::SHARED];
        yield 'two symbols refused' => ['repeated' => 'PC:So', 'next' => 'PC:Sm', 'pattern' => '\P{So}+\P{Sm}', 'unit' => 'a', 'through' => PossessivePairs::APART, 'from' => PossessivePairs::SHARED];
        yield 'two scripts refused' => ['repeated' => 'PO:hiragana', 'next' => 'PO:katakana', 'pattern' => '\P{Hiragana}+\P{Katakana}', 'unit' => 'a', 'through' => PossessivePairs::UNREAD, 'from' => PossessivePairs::SHARED];
        yield 'one general category refused twice' => ['repeated' => 'PG:L', 'next' => 'PG:L', 'pattern' => '\P{L}+\P{L}', 'unit' => '1', 'through' => PossessivePairs::SHARED, 'from' => PossessivePairs::SHARED];
        yield 'two general categories taken' => ['repeated' => 'pG:L', 'next' => 'pG:N', 'pattern' => '\p{L}+\p{N}', 'unit' => 'a', 'through' => PossessivePairs::APART, 'from' => PossessivePairs::APART];
        yield 'one taken, one refused' => ['repeated' => 'pC:Nd', 'next' => 'PC:Nd', 'pattern' => '\p{Nd}+\P{Nd}', 'unit' => '1', 'through' => PossessivePairs::APART, 'from' => PossessivePairs::APART];
        yield 'one refused, another taken' => ['repeated' => 'PC:Nd', 'next' => 'pC:Ll', 'pattern' => '\P{Nd}+\p{Ll}', 'unit' => 'a', 'through' => PossessivePairs::SHARED, 'from' => PossessivePairs::SHARED];
    }

    /**
     * A character written alone is compared with the characters the other
     * item reads, and a class of characters below 256 with those of another
     * such class or of "\d", "\s", "\w": apart where they share none. Any
     * other pair shares a character to PCRE2, whatever the two read: a
     * newline before the dot, a class before "\h" or the end of the subject.
     *
     * @param bool|null $apart whether PCRE2 finds the two apart; null where the library does not read it
     */
    #[Test]
    #[DataProvider('provideItemsComparedByWhatTheyRead')]
    public function test_items_are_compared_by_what_they_read_where_the_engine_does(string $repeated, string $next, int $expected, string $pattern, string $unit, ?bool $apart): void
    {
        if (null !== $apart) {
            $this->assertSame($apart, self::givesNothingBack('/(*NO_START_OPT)(*NO_JIT)(?:'.$pattern.')(*FAIL)/A', $unit), 'Oracle: '.$pattern);
        }

        $this->assertSame($expected, PossessivePairs::compare($repeated, $next), $pattern);
    }

    /**
     * @return iterable<string, array{repeated: string, next: string, expected: int, pattern: string, unit: string, apart: bool|null}>
     */
    public static function provideItemsComparedByWhatTheyRead(): iterable
    {
        yield 'two characters' => ['repeated' => 'c', 'next' => 'c', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+b', 'unit' => 'a', 'apart' => true];
        yield 'a character before one it is' => ['repeated' => 'c', 'next' => 'c', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+a', 'unit' => 'a', 'apart' => false];
        yield 'a character before every other one' => ['repeated' => 'c', 'next' => 'n', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+[^a]', 'unit' => 'a', 'apart' => true];
        yield 'every character but one before that one' => ['repeated' => 'n', 'next' => 'c', 'expected' => PossessivePairs::COMPARED, 'pattern' => '[^a]+a', 'unit' => 'b', 'apart' => true];
        yield 'a character before a type' => ['repeated' => 'c', 'next' => 'h', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+\h', 'unit' => 'a', 'apart' => true];
        yield 'a type before a character' => ['repeated' => 'h', 'next' => 'c', 'expected' => PossessivePairs::COMPARED, 'pattern' => '\h+a', 'unit' => ' ', 'apart' => true];
        yield 'a character before a class' => ['repeated' => 'c', 'next' => 'b', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+[bc]', 'unit' => 'a', 'apart' => true];
        yield 'a character before a property' => ['repeated' => 'c', 'next' => 'pC:Nd', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+\p{Nd}', 'unit' => 'a', 'apart' => true];
        yield 'a property before a character' => ['repeated' => 'PG:L', 'next' => 'c', 'expected' => PossessivePairs::COMPARED, 'pattern' => '\PL+a', 'unit' => '1', 'apart' => true];
        yield 'a character before a class with a property' => ['repeated' => 'c', 'next' => 'x', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+[\p{Nd}!]', 'unit' => 'a', 'apart' => true];
        yield 'a character before a class of unread form' => ['repeated' => 'c', 'next' => '?', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+[b-b]', 'unit' => 'a', 'apart' => true];
        yield 'a character before the end of the subject' => ['repeated' => 'c', 'next' => 'z', 'expected' => PossessivePairs::APART, 'pattern' => 'a+\z', 'unit' => 'a', 'apart' => true];
        yield 'a character before the end of a line' => ['repeated' => 'c', 'next' => '$', 'expected' => PossessivePairs::COMPARED, 'pattern' => 'a+$', 'unit' => 'a', 'apart' => true];
        yield 'a newline before the end of a line' => ['repeated' => 'c', 'next' => 'Z', 'expected' => PossessivePairs::COMPARED, 'pattern' => '\n+\Z', 'unit' => "\n", 'apart' => false];
        yield 'a character before the end of any line' => ['repeated' => 'c', 'next' => 'M', 'expected' => PossessivePairs::SHARED, 'pattern' => 'a+(?m)$', 'unit' => 'a', 'apart' => false];
        yield 'a newline before the dot' => ['repeated' => 'c', 'next' => '.', 'expected' => PossessivePairs::SHARED, 'pattern' => '\n+.', 'unit' => "\n", 'apart' => false];
        yield 'the dot before a newline' => ['repeated' => '.', 'next' => 'c', 'expected' => PossessivePairs::SHARED, 'pattern' => '.+\n', 'unit' => 'a', 'apart' => false];
        yield 'a character before any character' => ['repeated' => 'c', 'next' => 'A', 'expected' => PossessivePairs::SHARED, 'pattern' => 'a+(?s).', 'unit' => 'a', 'apart' => false];
        yield 'a character before a cluster' => ['repeated' => 'c', 'next' => 'X', 'expected' => PossessivePairs::SHARED, 'pattern' => '\n+\X', 'unit' => "\n", 'apart' => false];
        yield 'a character before a script' => ['repeated' => 'c', 'next' => 'pO:greek', 'expected' => PossessivePairs::UNREAD_APART, 'pattern' => 'a+\p{Greek}', 'unit' => 'a', 'apart' => null];
        yield 'a character before the characters of a universal name' => ['repeated' => 'c', 'next' => 'pU:', 'expected' => PossessivePairs::SHARED, 'pattern' => 'a+\p{Xuc}', 'unit' => 'a', 'apart' => false];
        yield 'all but the characters of a universal name before one' => ['repeated' => 'PU:', 'next' => 'c', 'expected' => PossessivePairs::SHARED, 'pattern' => '\P{Xuc}+\$', 'unit' => 'a', 'apart' => false];
        yield 'two classes' => ['repeated' => 'b', 'next' => 'b', 'expected' => PossessivePairs::COMPARED, 'pattern' => '[ab]+[cd]', 'unit' => 'a', 'apart' => true];
        yield 'a class before a type it shares with' => ['repeated' => 'b', 'next' => 'w', 'expected' => PossessivePairs::COMPARED, 'pattern' => '[ab]+\w', 'unit' => 'a', 'apart' => false];
        yield 'a class before a type' => ['repeated' => 'b', 'next' => 'D', 'expected' => PossessivePairs::COMPARED, 'pattern' => '[12]+\D', 'unit' => '1', 'apart' => true];
        yield 'a type before a class' => ['repeated' => 's', 'next' => 'b', 'expected' => PossessivePairs::COMPARED, 'pattern' => '\s+[ab]', 'unit' => ' ', 'apart' => true];
        yield 'a class before a type it is not compared with' => ['repeated' => 'b', 'next' => 'h', 'expected' => PossessivePairs::SHARED, 'pattern' => '[ab]+\h', 'unit' => 'a', 'apart' => false];
        yield 'a type before a class it is not compared with' => ['repeated' => 'v', 'next' => 'b', 'expected' => PossessivePairs::SHARED, 'pattern' => '\v+[ab]', 'unit' => "\n", 'apart' => false];
        yield 'a class before the end of the subject' => ['repeated' => 'b', 'next' => 'z', 'expected' => PossessivePairs::SHARED, 'pattern' => '[ab]+\z', 'unit' => 'a', 'apart' => false];
        yield 'a class before every character but one' => ['repeated' => 'b', 'next' => 'n', 'expected' => PossessivePairs::SHARED, 'pattern' => '[ab]+[^a]', 'unit' => 'a', 'apart' => false];
        yield 'a class before a class with a property' => ['repeated' => 'b', 'next' => 'x', 'expected' => PossessivePairs::SHARED, 'pattern' => '[ab]+[\p{Nd}!]', 'unit' => 'a', 'apart' => false];
        yield 'a class before a property' => ['repeated' => 'b', 'next' => 'pC:Nd', 'expected' => PossessivePairs::SHARED, 'pattern' => '[ab]+\p{Nd}', 'unit' => 'a', 'apart' => false];
        yield 'a class before a class of unread form' => ['repeated' => 'b', 'next' => '?', 'expected' => PossessivePairs::UNREAD_APART, 'pattern' => '[ab]+[c-c]', 'unit' => 'a', 'apart' => null];
        yield 'a class of unread form before a class' => ['repeated' => '?', 'next' => 'b', 'expected' => PossessivePairs::UNREAD_APART, 'pattern' => '[c-c]+[ab]', 'unit' => 'c', 'apart' => null];
        yield 'a class of unread form before a type' => ['repeated' => '?', 'next' => 'h', 'expected' => PossessivePairs::UNREAD_APART, 'pattern' => '[c-c]+\h', 'unit' => 'c', 'apart' => null];
        yield 'a class of unread form before the end of the subject' => ['repeated' => '?', 'next' => 'z', 'expected' => PossessivePairs::UNREAD_APART, 'pattern' => '[c-c]+\z', 'unit' => 'c', 'apart' => null];
        yield 'every character but one before a type' => ['repeated' => 'n', 'next' => 'z', 'expected' => PossessivePairs::SHARED, 'pattern' => '[^a]+\z', 'unit' => 'b', 'apart' => false];
        yield 'a type before every character but one' => ['repeated' => 'd', 'next' => 'n', 'expected' => PossessivePairs::SHARED, 'pattern' => '\d+[^1]', 'unit' => '1', 'apart' => false];
        yield 'a class with a property before the end of the subject' => ['repeated' => 'x', 'next' => 'z', 'expected' => PossessivePairs::SHARED, 'pattern' => '[\p{Nd}!]+\z', 'unit' => '1', 'apart' => false];
        yield 'a type before a class with a property' => ['repeated' => 'h', 'next' => 'x', 'expected' => PossessivePairs::SHARED, 'pattern' => '\h+[\p{Nd}!]', 'unit' => ' ', 'apart' => false];
        yield 'a property before a type' => ['repeated' => 'pC:Nd', 'next' => 'h', 'expected' => PossessivePairs::SHARED, 'pattern' => '\p{Nd}+\h', 'unit' => '1', 'apart' => false];
        yield 'a type before a property' => ['repeated' => 'h', 'next' => 'pC:Nd', 'expected' => PossessivePairs::SHARED, 'pattern' => '\h+\p{Nd}', 'unit' => ' ', 'apart' => false];
        yield 'a property before the end of a line' => ['repeated' => 'pC:Nd', 'next' => '$', 'expected' => PossessivePairs::SHARED, 'pattern' => '\p{Nd}+$', 'unit' => '1', 'apart' => false];
        yield 'an item of unread form' => ['repeated' => 'u', 'next' => 'c', 'expected' => PossessivePairs::UNREAD, 'pattern' => '\P{Any}+a', 'unit' => 'a', 'apart' => null];
        yield 'an item before one of unread form' => ['repeated' => 'c', 'next' => 'u', 'expected' => PossessivePairs::UNREAD, 'pattern' => 'a+\P{Any}', 'unit' => 'a', 'apart' => null];
    }

    /**
     * A script, a Bidi class and a binary property are not told apart: two
     * of them of one name, both taken or both refused, share a character to
     * PCRE2 whichever they are; any other two are not read. Beside a
     * category PCRE2 compares none of them.
     *
     * @param bool|null $apart whether PCRE2 finds the two apart; null where the answer moves with the release
     */
    #[Test]
    #[DataProvider('provideOtherProperties')]
    public function test_a_property_that_is_no_category_is_read_only_beside_itself(string $repeated, string $next, int $expected, string $pattern, string $unit, ?bool $apart): void
    {
        if (null !== $apart) {
            $this->assertSame($apart, self::givesNothingBack('/(*NO_START_OPT)(*NO_JIT)'.$pattern.'(*FAIL)/Au', $unit), 'Oracle: '.$pattern);
        }

        $this->assertSame($expected, PossessivePairs::compare($repeated, $next), $pattern);
    }

    /**
     * @return iterable<string, array{repeated: string, next: string, expected: int, pattern: string, unit: string, apart: bool|null}>
     */
    public static function provideOtherProperties(): iterable
    {
        $greek = PossessivePairs::property('Greek', false);
        $notGreek = PossessivePairs::property('Greek', true);
        $latin = PossessivePairs::property('Latin', false);
        yield 'a script before itself' => ['repeated' => $greek, 'next' => $greek, 'expected' => PossessivePairs::SHARED, 'pattern' => '\p{Greek}+\p{Greek}', 'unit' => "\u{3B1}", 'apart' => false];
        yield 'all but a script before the same' => ['repeated' => $notGreek, 'next' => $notGreek, 'expected' => PossessivePairs::SHARED, 'pattern' => '\P{Greek}+\P{Greek}', 'unit' => 'a', 'apart' => false];
        yield 'a script before all but it' => ['repeated' => $greek, 'next' => $notGreek, 'expected' => PossessivePairs::UNREAD, 'pattern' => '\p{Greek}+\P{Greek}', 'unit' => "\u{3B1}", 'apart' => true];
        yield 'a script before another' => ['repeated' => $greek, 'next' => $latin, 'expected' => PossessivePairs::UNREAD, 'pattern' => '\p{Greek}+\p{Latin}', 'unit' => "\u{3B1}", 'apart' => true];
        yield 'a script before a category' => ['repeated' => $greek, 'next' => 'pG:N', 'expected' => PossessivePairs::SHARED, 'pattern' => '\p{Greek}+\pN', 'unit' => "\u{3B1}", 'apart' => false];
        yield 'a category before a script' => ['repeated' => 'pG:N', 'next' => $greek, 'expected' => PossessivePairs::SHARED, 'pattern' => '\pN+\p{Greek}', 'unit' => '1', 'apart' => false];
        yield 'a script before the end of the subject' => ['repeated' => $greek, 'next' => 'z', 'expected' => PossessivePairs::APART, 'pattern' => '\p{Greek}+\z', 'unit' => "\u{3B1}", 'apart' => true];
    }

    /**
     * @param string $name     as written between the braces
     * @param bool   $negated  whether "\P" or "^" refuses the property
     * @param string $expected how PossessivePairs names it
     */
    #[Test]
    #[DataProvider('providePropertyNames')]
    public function test_a_property_is_named_by_its_kind_and_value(string $name, bool $negated, string $expected): void
    {
        $this->assertSame($expected, PossessivePairs::property($name, $negated));
    }

    /**
     * @return iterable<string, array{name: string, negated: bool, expected: string}>
     */
    public static function providePropertyNames(): iterable
    {
        yield 'a general category' => ['name' => 'L', 'negated' => false, 'expected' => 'pG:L'];
        yield 'a general category refused' => ['name' => 'Z', 'negated' => true, 'expected' => 'PG:Z'];
        yield 'a general category refused by its name' => ['name' => '^N', 'negated' => false, 'expected' => 'PG:N'];
        yield 'a category refused twice' => ['name' => '^N', 'negated' => true, 'expected' => 'pG:N'];
        yield 'a category refused after the characters skipped' => ['name' => "_ \t-^Lu", 'negated' => false, 'expected' => 'PC:Lu'];
        yield 'a category refused by "\P" and after the characters skipped' => ['name' => '_^N', 'negated' => true, 'expected' => 'pG:N'];
        yield 'a category refused first and after the characters skipped' => ['name' => '^-^N', 'negated' => false, 'expected' => 'pG:N'];
        yield 'no character, refused after the characters skipped' => ['name' => '_^Any', 'negated' => false, 'expected' => 'u'];
        yield 'a particular category' => ['name' => 'Lu', 'negated' => false, 'expected' => 'pC:Lu'];
        yield 'a particular category written loosely' => ['name' => ' p_C-', 'negated' => false, 'expected' => 'pC:Pc'];
        yield 'a particular category written with a tab' => ['name' => "L\tu", 'negated' => false, 'expected' => 'pC:Lu'];
        yield 'a general category written with the other ASCII spaces' => ['name' => "\nL\v\f\r", 'negated' => true, 'expected' => 'PG:L'];
        yield 'a script written with a tab' => ['name' => "Gr\teek", 'negated' => false, 'expected' => 'pO:greek'];
        yield 'every character written with a tab' => ['name' => "A\tny", 'negated' => false, 'expected' => 'A'];
        yield 'the last particular category' => ['name' => 'Zs', 'negated' => false, 'expected' => 'pC:Zs'];
        yield 'the first particular category' => ['name' => 'Cc', 'negated' => true, 'expected' => 'PC:Cc'];
        yield 'the cased letters' => ['name' => 'L&', 'negated' => false, 'expected' => 'pL:'];
        yield 'the cased letters by their other name' => ['name' => 'Lc', 'negated' => false, 'expected' => 'pL:'];
        yield 'the letters and digits' => ['name' => 'Xan', 'negated' => false, 'expected' => 'pA:'];
        yield 'the spaces' => ['name' => 'Xsp', 'negated' => false, 'expected' => 'pS:'];
        yield 'the POSIX spaces' => ['name' => 'Xps', 'negated' => true, 'expected' => 'PS:'];
        yield 'the word characters' => ['name' => 'Xwd', 'negated' => false, 'expected' => 'pW:'];
        yield 'the characters of a universal name' => ['name' => 'Xuc', 'negated' => false, 'expected' => 'pU:'];
        yield 'a script' => ['name' => 'Old_Italic', 'negated' => false, 'expected' => 'pO:olditalic'];
        yield 'a script of two letters that name no category' => ['name' => 'Yi', 'negated' => true, 'expected' => 'PO:yi'];
        yield 'a script of one letter more than a category' => ['name' => 'Lao', 'negated' => false, 'expected' => 'pO:lao'];
        yield 'every character' => ['name' => 'Any', 'negated' => false, 'expected' => 'A'];
        yield 'no character' => ['name' => 'Any', 'negated' => true, 'expected' => 'u'];
    }

    /**
     * Whether PCRE2 makes the repeat of the pattern possessive: one attempt
     * on a run of the character takes as many steps whatever its length.
     */
    private static function givesNothingBack(string $pattern, string $unit): bool
    {
        return PcreAttemptSteps::steps($pattern, str_repeat($unit, 8)) === PcreAttemptSteps::steps($pattern, str_repeat($unit, 24));
    }
}
