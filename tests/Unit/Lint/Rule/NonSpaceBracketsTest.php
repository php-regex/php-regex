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
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of "\h" or "\v" possessive before "\S", and a repeat
 * of "\S" before "\h", "\v" or "\R", lazy ones too, as if they shared no
 * character, but never a repeat written as a group, and it stops a lazy
 * repeat at the end of a group. Under C's tables, which leave 0x85 and 0xA0
 * out of "\s", "/^(?:\v)+\S\z/" finds "\x85\x85" where "/^\v+\S\z/" finds
 * nothing, and "/^\v+?(?:)\S\z/" finds it where "/^\v+?\S\z/" does not. A
 * group whose brackets decide such a repeat is neither redundant nor empty
 * where "\S" may take a character of the other escape: without "u" or
 * "(*UCP)", or under an option that names "\s" ASCII, for a target that
 * names no locale but C, which may run under any, or one whose tables leave
 * the character out of "\s".
 *
 * Checked on PHP 8.4.28 with PCRE2 10.49, and in the php:8.1-cli to
 * php:8.4-cli images with PCRE2 10.39, 10.40, 10.42 and 10.44, the JIT on
 * and off, under C; on macOS under fr_FR.ISO8859-1, whose tables leave both
 * bytes out of "\s", and fr_FR.UTF-8, whose tables hold 0xA0 in it.
 */
final class NonSpaceBracketsTest extends TestCase
{
    use InstalledLocales;
    use LinearTimeAssertions;
    use PcreGates;

    private const FLAGS = \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL;

    /**
     * The witness tells the pattern apart from the one without the group,
     * the JIT on and off: a target that names no locale, or C, reports no
     * group.
     */
    #[Test]
    #[DataProvider('provideBracketsBesideANonSpace')]
    public function test_a_group_whose_brackets_decide_a_repeat_beside_a_non_space_is_not_reported(string $rule, string $pattern, string $group, string $without, string $witness): void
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
            $this->assertSame([], self::reported($rule, $pattern, $group, $locale), (string) $locale);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{rule: string, pattern: string, group: string, without: string, witness: string}>
     */
    public static function provideBracketsBesideANonSpace(): iterable
    {
        $redundant = 'regex.lint.group.redundant';
        $empty = 'regex.lint.group.empty';

        yield '"\v" repeated before "\S"' => ['rule' => $redundant, 'pattern' => '/^(?:\v)+\S\z/', 'group' => '(?:\v)', 'without' => '/^\v+\S\z/', 'witness' => "\x85\x85"];
        yield '"\h" repeated before "\S"' => ['rule' => $redundant, 'pattern' => '/^(?:\h)+\S\z/', 'group' => '(?:\h)', 'without' => '/^\h+\S\z/', 'witness' => "\xA0\xA0"];
        yield '"\S" repeated before "\h"' => ['rule' => $redundant, 'pattern' => '/^(?:\S)+\h\z/', 'group' => '(?:\S)', 'without' => '/^\S+\h\z/', 'witness' => "a\xA0"];
        yield '"\S" repeated before "\v"' => ['rule' => $redundant, 'pattern' => '/^(?:\S)+\v\z/', 'group' => '(?:\S)', 'without' => '/^\S+\v\z/', 'witness' => "a\x85"];
        yield '"\S" repeated before "\R"' => ['rule' => $redundant, 'pattern' => '/^(?:\S)+\R\z/', 'group' => '(?:\S)', 'without' => '/^\S+\R\z/', 'witness' => "a\x85"];
        yield 'a comment between a lazy repeat and "\h"' => ['rule' => $redundant, 'pattern' => '/^\S+?(?:(?#c))\h\z/', 'group' => '(?:(?#c))', 'without' => '/^\S+?(?#c)\h\z/', 'witness' => "a\xA0"];
        yield 'an empty group between a lazy repeat and "\S"' => ['rule' => $empty, 'pattern' => '/^\v+?(?:)\S\z/', 'group' => '(?:)', 'without' => '/^\v+?\S\z/', 'witness' => "\x85\x85"];
        yield 'an empty group between a lazy repeat of "\S" and "\h"' => ['rule' => $empty, 'pattern' => '/^\S+?(?:)\h\z/', 'group' => '(?:)', 'without' => '/^\S+?\h\z/', 'witness' => "a\xA0"];
        // An ASCII option gives "\s" back to the tables under UCP.
        yield '"\S" repeated before "\h" under u and (?aS)' => ['rule' => $redundant, 'pattern' => '/(?aS)^(?:\S)+\h\z/u', 'group' => '(?:\S)', 'without' => '/(?aS)^\S+\h\z/u', 'witness' => "a\u{A0}"];
    }

    /**
     * Where "\s" takes the characters the two escapes share, under "u" or
     * "(*UCP)", where a letter parts them, or where the engine reads the
     * repeat as written, the pattern writes the matches of the one without
     * the group on every subject over its letters, the JIT on and off, and
     * the group is reported.
     */
    #[Test]
    #[DataProvider('provideBracketsReadAsWritten')]
    public function test_a_group_the_engine_reads_as_its_body_is_reported(string $rule, string $pattern, string $group, string $without, string $letters): void
    {
        $alike = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($pattern, $without, $letters, $alike): void {
            foreach (self::subjects($letters, 4) as $subject) {
                $alike[] = self::matchesOf($pattern, $subject) === self::matchesOf($without, $subject);
                $alike[] = self::matchesOf(PcreInterpreter::pattern($pattern), $subject) === self::matchesOf(PcreInterpreter::pattern($without), $subject);
            }
        });
        $this->assertNotContains(false, $alike->getArrayCopy(), 'C\'s tables write the same matches.');

        $this->assertCount(1, self::reported($rule, $pattern, $group, null));
    }

    /**
     * @return iterable<string, array{rule: string, pattern: string, group: string, without: string, letters: string}>
     */
    public static function provideBracketsReadAsWritten(): iterable
    {
        $redundant = 'regex.lint.group.redundant';
        $empty = 'regex.lint.group.empty';

        yield '"\v" repeated before "\S" under u' => ['rule' => $redundant, 'pattern' => '/^(?:\v)+\S\z/u', 'group' => '(?:\v)', 'without' => '/^\v+\S\z/u', 'letters' => "\u{85}a\n"];
        yield '"\S" repeated before "\h" under u' => ['rule' => $redundant, 'pattern' => '/^(?:\S)+\h\z/u', 'group' => '(?:\S)', 'without' => '/^\S+\h\z/u', 'letters' => "a\u{A0} "];
        yield '"\S" repeated before "\h" under (*UCP)' => ['rule' => $redundant, 'pattern' => '/(*UCP)^(?:\S)+\h\z/', 'group' => '(?:\S)', 'without' => '/(*UCP)^\S+\h\z/', 'letters' => "a\xA0 "];
        yield 'a letter between' => ['rule' => $redundant, 'pattern' => '/^(?:\v)+a\S\z/', 'group' => '(?:\v)', 'without' => '/^\v+a\S\z/', 'letters' => "\x85a"];
        yield 'a letter between, in a group' => ['rule' => $redundant, 'pattern' => '/^(?:\v)+(?:a\S)\z/', 'group' => '(?:\v)', 'without' => '/^\v+(?:a\S)\z/', 'letters' => "\x85a"];
        yield 'an empty group after a lazy repeat of "\R"' => ['rule' => $empty, 'pattern' => '/^\R+?(?:)\S\z/', 'group' => '(?:)', 'without' => '/^\R+?\S\z/', 'letters' => "\x85\na"];
    }

    /**
     * Under a locale a target names, the engine reads each pattern by the
     * tables of that locale: it tells it apart from the one without the
     * group where the tables leave the byte the two escapes share out of
     * "\s", and reads them alike where they hold it, as macOS's fr_FR.UTF-8
     * holds 0xA0 and leaves out 0x85. The group is reported in the second
     * case only.
     */
    #[Test]
    #[DataProvider('provideBracketsUnderALocale')]
    public function test_a_group_beside_a_non_space_follows_the_tables_of_the_locale_a_target_names(string $pattern, string $group, string $without, string $witness, int $byte, string $locale): void
    {
        $held = CharSet::fromRanges($this->requiresLocale($locale, $pattern)->bytesOf('s'))->contains($byte);

        $apart = new \ArrayObject();
        CharacterTables::under($locale, static function () use ($pattern, $without, $witness, $apart): void {
            $apart[] = self::matchesOf($pattern, $witness) !== self::matchesOf($without, $witness);
            $apart[] = self::matchesOf(PcreInterpreter::pattern($pattern), $witness) !== self::matchesOf(PcreInterpreter::pattern($without), $witness);
        });
        $this->assertSame([!$held, !$held], $apart->getArrayCopy(), \sprintf('%s and %s on %s under %s.', $pattern, $without, json_encode(bin2hex($witness)), $locale));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame($held, JitInAFreshProcess::matched($pattern, $witness, 0, $locale) === JitInAFreshProcess::matched($without, $witness, 0, $locale));
        }

        $this->assertCount($held ? 1 : 0, self::reported('regex.lint.group.redundant', $pattern, $group, $locale));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string, witness: string, byte: int, locale: string}>
     */
    public static function provideBracketsUnderALocale(): iterable
    {
        $groups = [
            '"\v" repeated before "\S"' => ['pattern' => '/^(?:\v)+\S\z/', 'group' => '(?:\v)', 'without' => '/^\v+\S\z/', 'witness' => "\x85\x85", 'byte' => 0x85],
            '"\h" repeated before "\S"' => ['pattern' => '/^(?:\h)+\S\z/', 'group' => '(?:\h)', 'without' => '/^\h+\S\z/', 'witness' => "\xA0\xA0", 'byte' => 0xA0],
            '"\S" repeated before "\h"' => ['pattern' => '/^(?:\S)+\h\z/', 'group' => '(?:\S)', 'without' => '/^\S+\h\z/', 'witness' => "a\xA0", 'byte' => 0xA0],
            '"\S" repeated before "\v"' => ['pattern' => '/^(?:\S)+\v\z/', 'group' => '(?:\S)', 'without' => '/^\S+\v\z/', 'witness' => "a\x85", 'byte' => 0x85],
            '"\S" repeated before "\R"' => ['pattern' => '/^(?:\S)+\R\z/', 'group' => '(?:\S)', 'without' => '/^\S+\R\z/', 'witness' => "a\x85", 'byte' => 0x85],
        ];
        foreach (['fr_FR.ISO8859-1', 'fr_FR.UTF-8'] as $locale) {
            foreach ($groups as $name => $group) {
                yield $name.' under '.$locale => $group + ['locale' => $locale];
            }
        }
    }

    /**
     * The pattern is read beside "\S" once, whichever of its groups is asked
     * about: thousands of groups around "\S" before "\h" are linted in
     * linear time, whether or not a repeat beside it keeps them.
     */
    #[Test]
    #[DataProvider('provideManyGroupsBesideANonSpace')]
    public function test_many_groups_beside_a_non_space_are_linted_in_linear_time(string $tail, int $reported): void
    {
        // Parsed before: only the reading of the rules is timed.
        $tree = Regex::create(['cache' => null])->parse('/'.str_repeat('(?:\S)', 4 * 1000).$tail.'/');
        $linter = new PatternLinter(rules: ['group.redundant' => true, 'group.empty' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));

        $this->assertLinearTime(static function () use ($tree, $linter): void {
            $linter->analyze($tree);
        }, 1000, 'groups around "\S" before '.$tail);
        $this->assertCount($reported, $linter->analyze($tree));
    }

    /**
     * @return iterable<string, array{tail: string, reported: int}>
     */
    public static function provideManyGroupsBesideANonSpace(): iterable
    {
        yield '"\h"' => ['tail' => '\h', 'reported' => 4 * 1000];
        yield '"\S" repeated before "\h"' => ['tail' => '\S+\h', 'reported' => 0];
    }

    /**
     * The messages the rule gives about the group, for a target of the
     * locale, or of the running one when null.
     *
     * @return list<string>
     */
    private static function reported(string $rule, string $pattern, string $group, ?string $locale): array
    {
        $options = null === $locale ? ['cache' => null] : ['cache' => null, 'locale' => $locale];
        $messages = [];
        foreach (Regex::create($options)->lint($pattern) as $violation) {
            if ($rule === $violation->id && str_contains($violation->message, '"'.$group.'"')) {
                $messages[] = $violation->message;
            }
        }

        return $messages;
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
