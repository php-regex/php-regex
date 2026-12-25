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
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\LastByteWords;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat possessive before an item it holds apart from it
 * though the two share a character: "/^\w+\p{Pc}$/u" finds nothing in "a_".
 * What stands between the two, or how the item is written, may be all that
 * keeps the repeat as written: a group repeated no time, "(?:a){0}", and a
 * class that writes one mark twice, "[\x{301}\x{301}]". No rule asks for an
 * edit that loses the match, and none asks for a greedy repeat PCRE2 would
 * make possessive again.
 */
final class AdviceBesideAPossessiveRepeatTest extends TestCase
{
    use InstalledLocales;
    use LinearTimeAssertions;
    use PcreGates;

    private const ZERO = 'regex.lint.quantifier.zero';

    private const REDUNDANT = 'regex.lint.charclass.redundant';

    private const IMPOSSIBLE = 'regex.lint.quantifier.possessiveImpossible';

    private const LATIN1 = 'fr_FR.ISO8859-1';

    private const GREEDY = 'Make the repeat greedy, or exclude from it what must follow.';

    private const EXCLUDE = 'Exclude from the repeat what must follow: written greedy, PCRE2 may make it possessive here too.';

    /**
     * The witness is found as written, and not once the edit the rule asks
     * for is made, the JIT on and off: nothing is reported. An engine older
     * than $from reads the two alike.
     */
    #[Test]
    #[DataProvider('provideEditsThatLoseAMatch')]
    public function test_an_edit_that_loses_a_match_beside_a_repeat_made_possessive_is_not_asked_for(string $rule, string $pattern, string $edited, string $witness, string $from = '10.32'): void
    {
        $lost = PcreTarget::runtime()->pcreAtLeast($from);
        CharacterTables::under(CharacterTables::BUILT_IN, function () use ($pattern, $edited, $witness, $lost): void {
            $written = preg_match($pattern, $witness);
            $this->assertSame($lost ? [1, 0] : [$written, $written], [$written, preg_match($edited, $witness)], \sprintf('Oracle: %s and %s.', $pattern, $edited));
            $this->assertSame($lost ? [1, 0] : [$written, $written], [preg_match(PcreInterpreter::pattern($pattern), $witness), preg_match(PcreInterpreter::pattern($edited), $witness)], \sprintf('Oracle: %s and %s without the JIT.', $pattern, $edited));
        });

        $this->assertNull(self::violation($rule, $pattern, ['pcre_version' => '10.50']));
        $this->assertCount($lost ? 0 : 1, array_filter([self::violation($rule, $pattern)]), 'For the release at hand.');
        if ('10.32' !== $from) {
            $this->assertInstanceOf(RuleViolation::class, self::violation($rule, $pattern, ['pcre_version' => '10.42']), 'For a release that reads the repeat as written.');
        }
    }

    /**
     * @return iterable<string, array{rule: string, pattern: string, edited: string, witness: string, from?: string}>
     */
    public static function provideEditsThatLoseAMatch(): iterable
    {
        yield 'a group repeated no time before a connector' => ['rule' => self::ZERO, 'pattern' => '/^\w+(?:a){0}\p{Pc}$/u', 'edited' => '/^\w+\p{Pc}$/u', 'witness' => 'a_'];
        yield 'an atomic group repeated no time' => ['rule' => self::ZERO, 'pattern' => '/^\w+(?>a){0}\p{Pc}$/u', 'edited' => '/^\w+\p{Pc}$/u', 'witness' => 'a_'];
        yield 'a group repeated no time before a mark' => ['rule' => self::ZERO, 'pattern' => '/^\w+(?:a){0}\p{M}$/u', 'edited' => '/^\w+\p{M}$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a group repeated no time before "\S"' => ['rule' => self::ZERO, 'pattern' => '/^\v+(?:a){0}\S$/', 'edited' => '/^\v+\S$/', 'witness' => "\x85\x85"];
        yield 'a group repeated no time before a group the engine may skip' => ['rule' => self::ZERO, 'pattern' => '/^a+(?:x){0}(?:b)?+a$/', 'edited' => '/^a+(?:b)?+a$/', 'witness' => 'aa'];
        yield 'a mark written twice after a word character' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+[\x{301}\x{301}]$/u', 'edited' => '/^\w+[\x{301}]$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a connector written twice after a word character' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+[\x{203F}\x{203F}]$/u', 'edited' => '/^\w+[\x{203F}]$/u', 'witness' => "a\u{203F}", 'from' => '10.43'];
        yield 'a mark written once, then as a range' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+[\x{301}\x{301}-\x{301}]$/u', 'edited' => '/^\w+[\x{301}]$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a mark written twice before a word character' => ['rule' => self::REDUNDANT, 'pattern' => '/^[\x{301}\x{301}]+\w$/u', 'edited' => '/^[\x{301}]+\w$/u', 'witness' => "\u{301}\u{301}", 'from' => '10.43'];
        yield 'a mark written twice after the word property' => ['rule' => self::REDUNDANT, 'pattern' => '/^\p{Xwd}+[\x{301}\x{301}]$/u', 'edited' => '/^\p{Xwd}+[\x{301}]$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
    }

    /**
     * The edit writes the same matches on every subject over the letters,
     * and is asked for.
     */
    #[Test]
    #[DataProvider('provideEditsThatLoseNothing')]
    public function test_an_edit_that_loses_nothing_is_still_asked_for(string $rule, string $pattern, string $edited, string $letters): void
    {
        foreach (self::subjects($letters) as $subject) {
            $this->assertSame(preg_match($edited, $subject), preg_match($pattern, $subject), \sprintf('Oracle: %s on %s.', $pattern, json_encode($subject)));
            $this->assertSame(preg_match(PcreInterpreter::pattern($edited), $subject), preg_match(PcreInterpreter::pattern($pattern), $subject), \sprintf('Oracle: %s on %s without the JIT.', $pattern, json_encode($subject)));
        }

        $this->assertInstanceOf(RuleViolation::class, self::violation($rule, $pattern));
    }

    /**
     * @return iterable<string, array{rule: string, pattern: string, edited: string, letters: string}>
     */
    public static function provideEditsThatLoseNothing(): iterable
    {
        // PCRE2 compiles a character repeated no time to nothing.
        yield 'a character repeated no time before a connector' => ['rule' => self::ZERO, 'pattern' => '/^\w+a{0}\p{Pc}$/u', 'edited' => '/^\w+\p{Pc}$/u', 'letters' => 'a_-'];
        yield 'a group repeated no time before a letter' => ['rule' => self::ZERO, 'pattern' => '/^\w+(?:a){0}\p{L}$/u', 'edited' => '/^\w+\p{L}$/u', 'letters' => 'a_-'];
        yield 'a letter written twice after a word character' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+[aa]$/u', 'edited' => '/^\w+[a]$/u', 'letters' => 'a_-'];
        yield 'a mark written twice after a letter' => ['rule' => self::REDUNDANT, 'pattern' => '/^\p{L}+[\x{301}\x{301}]$/u', 'edited' => '/^\p{L}+[\x{301}]$/u', 'letters' => "a\u{301}_"];
        yield 'a mark written twice beside another' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+[\x{301}\x{301}\x{300}]$/u', 'edited' => '/^\w+[\x{301}\x{300}]$/u', 'letters' => "a\u{301}\u{300}"];
        yield 'a mark written twice, refused' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+[^\x{301}\x{301}]$/u', 'edited' => '/^\w+[^\x{301}]$/u', 'letters' => "a\u{301}_"];
        yield 'a mark written twice past a letter' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+b[\x{301}\x{301}]$/u', 'edited' => '/^\w+b[\x{301}]$/u', 'letters' => "ab\u{301}"];
    }

    /**
     * Under Latin-1 "\w" takes the byte 0xFF, and PCRE2 makes "\w+"
     * possessive before it alone, not before a class that writes it twice,
     * nor past a group repeated no time.
     */
    #[Test]
    #[DataProvider('provideEditsBesideTheLastByte')]
    public function test_an_edit_that_loses_a_match_beside_the_last_byte_is_not_asked_for(string $rule, string $pattern, string $edited, string $witness): void
    {
        LastByteWords::give();
        $this->assertNull(self::violation($rule, $pattern, ['locale' => LastByteWords::LATIN1]), 'Under tables that hold the byte in "\w".');
        $this->assertInstanceOf(RuleViolation::class, self::violation($rule, $pattern, ['locale' => LastByteWords::GREEK]), 'Under tables that leave it out.');

        $this->requiresLocale(self::LATIN1, $pattern);
        CharacterTables::under(self::LATIN1, function () use ($pattern, $edited, $witness): void {
            $this->assertSame([1, 0], [preg_match($pattern, $witness), preg_match($edited, $witness)], \sprintf('Oracle: %s and %s under Latin-1.', $pattern, $edited));
        });
    }

    /**
     * @return iterable<string, array{rule: string, pattern: string, edited: string, witness: string}>
     */
    public static function provideEditsBesideTheLastByte(): iterable
    {
        yield 'a group repeated no time' => ['rule' => self::ZERO, 'pattern' => '/^\w+(?:a){0}\xFF$/', 'edited' => '/^\w+\xFF$/', 'witness' => "a\xFF"];
        yield 'the byte written twice after a word character' => ['rule' => self::REDUNDANT, 'pattern' => '/^\w+[\xFF\xFF]$/', 'edited' => '/^\w+[\xFF]$/', 'witness' => "a\xFF"];
        yield 'the byte written twice before a word character' => ['rule' => self::REDUNDANT, 'pattern' => '/^[\xFF\xFF]+\w$/', 'edited' => '/^[\xFF]+\w$/', 'witness' => "\xFF\xFF"];
    }

    /**
     * A possessive repeat that can never match is reported whatever PCRE2
     * makes of the greedy one; the hint asks for a greedy one only where it
     * would find a match.
     */
    #[Test]
    #[DataProvider('provideImpossibleRepeats')]
    public function test_a_greedy_repeat_is_asked_for_only_where_it_finds_a_match(string $pattern, string $greedy, string $witness, string $hint, string $from = '10.32'): void
    {
        // Before 10.43 "\w" leaves a connector past ASCII to what follows.
        $taken = PcreTarget::runtime()->pcreAtLeast($from);
        $found = [$taken ? 0 : 1, !$taken || self::GREEDY === $hint ? 1 : 0];
        $this->assertSame($found, [preg_match($pattern, $witness), preg_match($greedy, $witness)], \sprintf('Oracle: %s and %s.', $pattern, $greedy));
        $this->assertSame($found, [preg_match(PcreInterpreter::pattern($pattern), $witness), preg_match(PcreInterpreter::pattern($greedy), $witness)], \sprintf('Oracle: %s and %s without the JIT.', $pattern, $greedy));

        $this->assertSame($taken ? $hint : null, self::violation(self::IMPOSSIBLE, $pattern)?->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, greedy: string, witness: string, hint: string, from?: string}>
     */
    public static function provideImpossibleRepeats(): iterable
    {
        // Before 10.43 "\w" leaves a connector other than "_" out, which the
        // possessive repeat then stops at.
        yield 'a word character before a connector' => ['pattern' => '/^\w++\p{Pc}$/u', 'greedy' => '/^\w+\p{Pc}$/u', 'witness' => "a\u{203F}", 'hint' => self::EXCLUDE, 'from' => '10.43'];
        yield 'in an atomic group' => ['pattern' => '/^(?>\w+)\p{Pc}$/u', 'greedy' => '/^(?:\w+)\p{Pc}$/u', 'witness' => "a\u{203F}", 'hint' => self::EXCLUDE, 'from' => '10.43'];
        yield 'before a connector under i' => ['pattern' => '/^\w++\p{Pc}$/iu', 'greedy' => '/^\w+\p{Pc}$/iu', 'witness' => "a\u{203F}", 'hint' => self::EXCLUDE, 'from' => '10.43'];
        yield 'before a connector written out' => ['pattern' => '/^\w++\x{203F}$/u', 'greedy' => '/^\w+\x{203F}$/u', 'witness' => "a\u{203F}", 'hint' => self::EXCLUDE, 'from' => '10.43'];
        yield 'under (*UCP)' => ['pattern' => '/(*UCP)^\w++\p{Pc}$/', 'greedy' => '/(*UCP)^\w+\p{Pc}$/', 'witness' => 'a_', 'hint' => self::EXCLUDE];
        yield 'a repeat written as a group' => ['pattern' => '/^(?:\w)++\p{Pc}$/u', 'greedy' => '/^(?:\w)+\p{Pc}$/u', 'witness' => "a\u{203F}", 'hint' => self::GREEDY, 'from' => '10.43'];
        yield 'before a connector in a class' => ['pattern' => '/^\w++[\p{Pc}]$/u', 'greedy' => '/^\w+[\p{Pc}]$/u', 'witness' => "a\u{203F}", 'hint' => self::GREEDY, 'from' => '10.43'];
        yield 'a class of word characters' => ['pattern' => '/^[\w]++\p{Pc}$/u', 'greedy' => '/^[\w]+\p{Pc}$/u', 'witness' => "a\u{203F}", 'hint' => self::GREEDY, 'from' => '10.43'];
        yield 'before a letter' => ['pattern' => '/^\w++\p{L}$/u', 'greedy' => '/^\w+\p{L}$/u', 'witness' => 'aa', 'hint' => self::GREEDY];
    }

    /**
     * Under tables that hold 0xFF in "\w", the greedy repeat finds nothing
     * before that byte either.
     */
    #[Test]
    public function test_a_greedy_repeat_is_not_asked_for_before_the_last_byte(): void
    {
        $this->requiresLocale(self::LATIN1, '/^\w+\xFF$/');
        CharacterTables::under(self::LATIN1, function (): void {
            $this->assertSame([0, 0], [preg_match('/^\w++\xFF$/', "a\xFF"), preg_match('/^\w+\xFF$/', "a\xFF")], 'Oracle: neither gives the byte back.');
            $this->assertSame([0, 1], [preg_match('/^\w++\xFE$/', "a\xFE"), preg_match('/^\w+\xFE$/', "a\xFE")], 'Oracle: the greedy one gives the byte below back.');
        });

        $this->assertSame(self::EXCLUDE, self::violation(self::IMPOSSIBLE, '/^\w++\xFF$/', ['locale' => self::LATIN1])?->hint);
        $this->assertSame(self::GREEDY, self::violation(self::IMPOSSIBLE, '/^\w++\xFE$/', ['locale' => self::LATIN1])?->hint);
    }

    /**
     * The pattern is read beside its repeats once, whichever item is asked
     * about.
     */
    #[Test]
    #[DataProvider('provideManyItems')]
    public function test_many_items_beside_a_repeat_are_linted_in_linear_time(string $item, string $tail, int $reported): void
    {
        // Parsed before: only the reading of the rules is timed.
        $tree = Regex::create(['cache' => null, 'pcre_version' => '10.50'])->parse('/'.str_repeat($item, 4 * 1000).$tail.'/u');
        $linter = new PatternLinter(rules: ['quantifier.zero' => true, 'charclass.redundant' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false), target: new PcreTarget(\PHP_VERSION_ID, '10.50'));

        $this->assertLinearTime(static function () use ($tree, $linter): void {
            $linter->analyze($tree);
        }, 1000, $item.' before '.$tail);
        $this->assertCount($reported, $linter->analyze($tree));
    }

    /**
     * @return iterable<string, array{item: string, tail: string, reported: int}>
     */
    public static function provideManyItems(): iterable
    {
        yield 'groups repeated no time, before a connector' => ['item' => '(?:a){0}', 'tail' => '\w+\p{Pc}', 'reported' => 0];
        yield 'groups repeated no time, before a letter' => ['item' => '(?:a){0}', 'tail' => '\w+\p{L}', 'reported' => 4 * 1000];
        yield 'groups repeated no time, before a group the engine may skip' => ['item' => '(?:a){0}', 'tail' => 'a+(?:b)?+a', 'reported' => 0];
        yield 'groups repeated no time, before a space and what is not one' => ['item' => '(?:a){0}', 'tail' => '\v+\S', 'reported' => 4 * 1000];
        yield 'marks written twice, after a word character' => ['item' => '[\x{301}\x{301}]', 'tail' => '\w+[\x{301}\x{301}]', 'reported' => 0];
        yield 'marks written twice, after a letter' => ['item' => '[\x{301}\x{301}]', 'tail' => '\p{L}+[\x{301}\x{301}]', 'reported' => 4 * 1000 + 1];
    }

    /**
     * @param array{locale?: string, pcre_version?: string} $target the options that name an engine
     */
    private static function violation(string $rule, string $pattern, array $target = []): ?RuleViolation
    {
        foreach (Regex::create(['cache' => null] + $target)->lint($pattern) as $violation) {
            if ($rule === $violation->id) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * Every string over the letters, up to three.
     *
     * @return list<string>
     */
    private static function subjects(string $letters): array
    {
        $all = [''];
        $layer = [''];
        for ($size = 1; $size <= 3; $size++) {
            $next = [];
            foreach ($layer as $prefix) {
                foreach (mb_str_split($letters, 1, 'UTF-8') as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            $all = [...$all, ...$next];
            $layer = $next;
        }

        return $all;
    }
}
