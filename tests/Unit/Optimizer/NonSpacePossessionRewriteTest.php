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

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of "\h" or "\v" possessive before "\S", and a repeat
 * of "\S" before "\h", "\v" or "\R", lazy ones too, as if they shared no
 * character, but never a repeat written as a group, and it stops a lazy
 * repeat at the end of a group. Under C's tables, which leave 0x85 and 0xA0
 * out of "\s", "/^(?:\v)+\S\z/" finds "\x85\x85" where "/^\v+\S\z/" finds
 * nothing, and "/^\v+?(?:)\S\z/" finds it where "/^\v+?\S\z/" does not. The
 * optimizer keeps such a group, whether or not the options ask the automata
 * to check the others, and so does the Modernizer, whatever locale it is
 * given.
 * Under "u" or "(*UCP)", where "\s" takes both bytes, and where a letter
 * stands between, both take the group out; the optimizer does so too under
 * a locale whose tables hold the byte the two escapes share in "\s".
 *
 * Checked on PHP 8.4.28 with PCRE2 10.49, and in the php:8.1-cli to
 * php:8.4-cli images with PCRE2 10.39, 10.40, 10.42 and 10.44, the JIT on
 * and off, under C; on macOS under fr_FR.ISO8859-1, whose tables leave both
 * bytes out of "\s", and fr_FR.UTF-8, whose tables hold 0xA0 in it.
 */
final class NonSpacePossessionRewriteTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    private const FLAGS = \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL;

    /**
     * The witness tells the pattern apart from the rewrite, the JIT on and
     * off: a target that names no locale but C, which may run under any,
     * keeps the group, whether or not the options ask for every check.
     */
    #[Test]
    #[DataProvider('provideGroupsTheEngineReads')]
    public function test_a_group_around_a_repeat_beside_a_non_space_stays_whatever_the_options(string $pattern, string $unchecked, string $witness): void
    {
        $apart = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($pattern, $unchecked, $witness, $apart): void {
            $apart[] = self::matchesOf($pattern, $witness) !== self::matchesOf($unchecked, $witness);
            $apart[] = self::matchesOf(PcreInterpreter::pattern($pattern), $witness) !== self::matchesOf(PcreInterpreter::pattern($unchecked), $witness);
        });
        $this->assertSame([true, true], $apart->getArrayCopy(), \sprintf('%s and %s write the same matches on %s.', $pattern, $unchecked, json_encode(bin2hex($witness))));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matched($pattern, $witness), JitInAFreshProcess::matched($unchecked, $witness));
        }

        foreach ([[], ['locale' => CharacterTables::BUILT_IN]] as $target) {
            $optimizer = new Optimizer(RegexParser::create(['cache' => null] + $target));
            foreach ([true, false] as $verify) {
                $this->assertSame($pattern, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verify))->optimized, \sprintf('verifyWithAutomata: %s', $verify ? 'true' : 'false'));
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, unchecked: string, witness: string}>
     */
    public static function provideGroupsTheEngineReads(): iterable
    {
        yield '"\v" repeated before "\S"' => ['pattern' => '/^(?:\v)+\S\z/', 'unchecked' => '/^\v+\S\z/', 'witness' => "\x85\x85"];
        yield '"\h" repeated before "\S"' => ['pattern' => '/^(?:\h)+\S\z/', 'unchecked' => '/^\h+\S\z/', 'witness' => "\xA0\xA0"];
        yield '"\S" repeated before "\h"' => ['pattern' => '/^(?:\S)+\h\z/', 'unchecked' => '/^\S+\h\z/', 'witness' => "a\xA0"];
        yield '"\S" repeated before "\v"' => ['pattern' => '/^(?:\S)+\v\z/', 'unchecked' => '/^\S+\v\z/', 'witness' => "a\x85"];
        yield '"\S" repeated before "\R"' => ['pattern' => '/^(?:\S)+\R\z/', 'unchecked' => '/^\S+\R\z/', 'witness' => "a\x85"];
        yield 'an empty group between a lazy repeat and "\S"' => ['pattern' => '/^\v+?(?:)\S\z/', 'unchecked' => '/^\v+?\S\z/', 'witness' => "\x85\x85"];
        yield 'an empty group between a lazy repeat of "\S" and "\h"' => ['pattern' => '/^\S+?(?:)\h\z/', 'unchecked' => '/^\S+?\h\z/', 'witness' => "a\xA0"];
    }

    /**
     * Where "\s" takes the characters the two escapes share, under "u" or
     * "(*UCP)", or where a letter parts them, the engine reads the rewrite
     * as it reads the pattern on every subject over its letters, the JIT on
     * and off, and the optimizer takes the group out, whether or not the
     * options ask for every check.
     */
    #[Test]
    #[DataProvider('provideGroupsReadAsTheirBody')]
    public function test_a_group_around_a_repeat_the_engine_reads_as_its_body_goes(string $pattern, string $unchecked, string $letters): void
    {
        $this->assertSame([], self::subjectsReadApart($pattern, $unchecked, $letters), 'The subjects read apart.');

        $optimizer = new Optimizer(RegexParser::create(['cache' => null]));
        foreach ([true, false] as $verify) {
            $this->assertSame($unchecked, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verify))->optimized, \sprintf('verifyWithAutomata: %s', $verify ? 'true' : 'false'));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, unchecked: string, letters: string}>
     */
    public static function provideGroupsReadAsTheirBody(): iterable
    {
        yield '"\v" repeated before "\S" under u' => ['pattern' => '/^(?:\v)+\S\z/u', 'unchecked' => '/^\v+\S\z/u', 'letters' => "\u{85}a\n"];
        yield '"\S" repeated before "\h" under u' => ['pattern' => '/^(?:\S)+\h\z/u', 'unchecked' => '/^\S+\h\z/u', 'letters' => "a\u{A0} "];
        yield '"\S" repeated before "\h" under (*UCP)' => ['pattern' => '/(*UCP)^(?:\S)+\h\z/', 'unchecked' => '/(*UCP)^\S+\h\z/', 'letters' => "a\xA0 "];
        yield 'a letter between' => ['pattern' => '/^(?:\v)+a\S\z/', 'unchecked' => '/^\v+a\S\z/', 'letters' => "\x85a"];
    }

    /**
     * A rewrite of a pattern that holds such a repeat is left to the
     * automata whatever the options, and they refuse the pattern, read
     * wider than the engine reads it: "\h{0}" reads nothing, yet the
     * pattern stays as written, though the engine reads it as the rewrite,
     * the JIT on and off.
     */
    #[Test]
    #[DataProvider('provideRepeatsBeforeNothing')]
    public function test_a_rewrite_of_a_pattern_holding_a_repeat_beside_a_non_space_is_checked_whatever_the_options(string $pattern, string $unchecked, string $letters): void
    {
        $this->assertSame([], self::subjectsReadApart($pattern, $unchecked, $letters), 'The subjects read apart.');

        $this->assertSame($pattern, (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, unchecked: string, letters: string}>
     */
    public static function provideRepeatsBeforeNothing(): iterable
    {
        yield '"\S" repeated before "\h" read no time' => ['pattern' => '/\S+\h{0}/', 'unchecked' => '/\S+/', 'letters' => "a\xA0 "];
        yield '"\v" repeated before "\S" read no time' => ['pattern' => '/\v+\S{0}/', 'unchecked' => '/\v+/', 'letters' => "\x85a\n"];
    }

    /**
     * Under a locale a target names, the engine reads each pattern by the
     * tables of that locale: it tells it apart from the rewrite where the
     * tables leave the byte the two escapes share out of "\s", and reads
     * them alike where they hold it, as macOS's fr_FR.UTF-8 holds 0xA0 and
     * leaves out 0x85. The optimizer writes the rewrite in the second case
     * only, whether or not the options ask for every check; the Modernizer
     * keeps the group whatever locale it is given.
     */
    #[Test]
    #[DataProvider('provideGroupsUnderALocale')]
    public function test_a_group_beside_a_non_space_follows_the_tables_of_the_locale_a_target_names(string $pattern, string $unchecked, string $witness, int $byte, string $locale): void
    {
        $held = CharSet::fromRanges($this->requiresLocale($locale, $pattern)->bytesOf('s'))->contains($byte);

        $apart = new \ArrayObject();
        CharacterTables::under($locale, static function () use ($pattern, $unchecked, $witness, $apart): void {
            $apart[] = self::matchesOf($pattern, $witness) !== self::matchesOf($unchecked, $witness);
            $apart[] = self::matchesOf(PcreInterpreter::pattern($pattern), $witness) !== self::matchesOf(PcreInterpreter::pattern($unchecked), $witness);
        });
        $this->assertSame([!$held, !$held], $apart->getArrayCopy(), \sprintf('%s and %s on %s under %s.', $pattern, $unchecked, json_encode(bin2hex($witness)), $locale));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame($held, JitInAFreshProcess::matched($pattern, $witness, 0, $locale) === JitInAFreshProcess::matched($unchecked, $witness, 0, $locale));
        }

        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'locale' => $locale]));
        foreach ([true, false] as $verify) {
            $this->assertSame($held ? $unchecked : $pattern, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verify))->optimized, \sprintf('verifyWithAutomata: %s', $verify ? 'true' : 'false'));
        }

        $this->assertSame($pattern, self::modernized($pattern, $locale));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, unchecked: string, witness: string, byte: int, locale: string}>
     */
    public static function provideGroupsUnderALocale(): iterable
    {
        $groups = [
            '"\v" repeated before "\S"' => ['pattern' => '/^(?:\v)+\S\z/', 'unchecked' => '/^\v+\S\z/', 'witness' => "\x85\x85", 'byte' => 0x85],
            '"\h" repeated before "\S"' => ['pattern' => '/^(?:\h)+\S\z/', 'unchecked' => '/^\h+\S\z/', 'witness' => "\xA0\xA0", 'byte' => 0xA0],
            '"\S" repeated before "\h"' => ['pattern' => '/^(?:\S)+\h\z/', 'unchecked' => '/^\S+\h\z/', 'witness' => "a\xA0", 'byte' => 0xA0],
            '"\S" repeated before "\v"' => ['pattern' => '/^(?:\S)+\v\z/', 'unchecked' => '/^\S+\v\z/', 'witness' => "a\x85", 'byte' => 0x85],
            '"\S" repeated before "\R"' => ['pattern' => '/^(?:\S)+\R\z/', 'unchecked' => '/^\S+\R\z/', 'witness' => "a\x85", 'byte' => 0x85],
        ];
        foreach (['fr_FR.ISO8859-1', 'fr_FR.UTF-8'] as $locale) {
            foreach ($groups as $name => $group) {
                yield $name.' under '.$locale => $group + ['locale' => $locale];
            }
        }
    }

    /**
     * The Modernizer reads under the tables of any locale: it keeps each
     * group whose brackets decide such a repeat, at the end of which PCRE2
     * stops a lazy one too, and the witness tells the pattern apart from
     * the one without it, the JIT on and off.
     */
    #[Test]
    #[DataProvider('provideGroupsTheModernizerKeeps')]
    public function test_the_modernizer_keeps_a_group_whose_brackets_decide_a_repeat_beside_a_non_space(string $pattern, string $without, string $witness): void
    {
        // The ASCII options compile from PCRE2 10.43.
        $this->requiresCompile($pattern);
        $apart = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($pattern, $without, $witness, $apart): void {
            $apart[] = self::matchesOf($pattern, $witness) !== self::matchesOf($without, $witness);
            $apart[] = self::matchesOf(PcreInterpreter::pattern($pattern), $witness) !== self::matchesOf(PcreInterpreter::pattern($without), $witness);
        });
        $this->assertSame([true, true], $apart->getArrayCopy(), \sprintf('%s and %s write the same matches on %s.', $pattern, $without, json_encode(bin2hex($witness))));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matched($pattern, $witness), JitInAFreshProcess::matched($without, $witness));
        }

        foreach ([null, CharacterTables::BUILT_IN] as $locale) {
            $this->assertSame($pattern, self::modernized($pattern, $locale), (string) $locale);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, witness: string}>
     */
    public static function provideGroupsTheModernizerKeeps(): iterable
    {
        yield '"\v" repeated before "\S"' => ['pattern' => '/^(?:\v)+\S\z/', 'without' => '/^\v+\S\z/', 'witness' => "\x85\x85"];
        yield '"\h" repeated before "\S"' => ['pattern' => '/^(?:\h)+\S\z/', 'without' => '/^\h+\S\z/', 'witness' => "\xA0\xA0"];
        yield '"\S" repeated before "\h"' => ['pattern' => '/^(?:\S)+\h\z/', 'without' => '/^\S+\h\z/', 'witness' => "a\xA0"];
        yield '"\S" repeated before "\v"' => ['pattern' => '/^(?:\S)+\v\z/', 'without' => '/^\S+\v\z/', 'witness' => "a\x85"];
        yield '"\S" repeated before "\R"' => ['pattern' => '/^(?:\S)+\R\z/', 'without' => '/^\S+\R\z/', 'witness' => "a\x85"];
        yield 'an empty group between a lazy repeat and "\S"' => ['pattern' => '/^\v+?(?:)\S\z/', 'without' => '/^\v+?\S\z/', 'witness' => "\x85\x85"];
        yield 'a group a lazy repeat ends' => ['pattern' => '/^(?:\v+?)\S\z/', 'without' => '/^\v+?\S\z/', 'witness' => "\x85\x85"];
        // Both groups go at once: one of them alone decides nothing.
        yield 'a group in a group around "\v" repeated before "\S"' => ['pattern' => '/^(?:(?:\v))+\S\z/', 'without' => '/^\v+\S\z/', 'witness' => "\x85\x85"];
        // An ASCII option gives "\s" back to the tables under UCP.
        yield '"\S" repeated before "\h" under u and (?aS)' => ['pattern' => '/(?aS)^(?:\S)+\h\z/u', 'without' => '/(?aS)^\S+\h\z/u', 'witness' => "a\u{A0}"];
    }

    /**
     * Where the engine reads the group as its body, on every subject over
     * its letters, the JIT on and off, the Modernizer takes it out.
     */
    #[Test]
    #[DataProvider('provideGroupsReadAsTheirBody')]
    public function test_the_modernizer_takes_out_a_group_the_engine_reads_as_its_body(string $pattern, string $unchecked, string $letters): void
    {
        $this->assertSame([], self::subjectsReadApart($pattern, $unchecked, $letters), 'The subjects read apart.');

        $this->assertSame($unchecked, self::modernized($pattern, null));
    }

    private static function modernized(string $pattern, ?string $locale): string
    {
        return RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer(null === $locale ? null : PcreTarget::runtime()->withLocale($locale)))->accept(PatternPrinter::asWritten());
    }

    /**
     * The subjects over the letters, up to four of them, on which the two
     * patterns write other matches under C's tables, the JIT on or off.
     *
     * @return list<string>
     */
    private static function subjectsReadApart(string $pattern, string $other, string $letters): array
    {
        /** @var \ArrayObject<int, string> $apart */
        $apart = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($pattern, $other, $letters, $apart): void {
            foreach (self::subjects($letters, 4) as $subject) {
                if (self::matchesOf($pattern, $subject) !== self::matchesOf($other, $subject)
                    || self::matchesOf(PcreInterpreter::pattern($pattern), $subject) !== self::matchesOf(PcreInterpreter::pattern($other), $subject)) {
                    $apart[] = bin2hex($subject);
                }
            }
        });

        return array_values($apart->getArrayCopy());
    }

    /**
     * @return array<int|string, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, self::FLAGS) ? false : $matches;
    }

    /**
     * Every string over the letters, up to the length.
     *
     * @return list<string>
     */
    private static function subjects(string $letters, int $length): array
    {
        $all = [''];
        $layer = [''];
        for ($size = 1; $size <= $length; $size++) {
            $next = [];
            foreach ($layer as $prefix) {
                foreach (mb_str_split($letters, 1, mb_check_encoding($letters, 'UTF-8') ? 'UTF-8' : '8bit') as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            $all = [...$all, ...$next];
            $layer = $next;
        }

        return $all;
    }
}
