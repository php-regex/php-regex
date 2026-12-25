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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A non-capturing group around one atom goes, unless taking it out
 * changes the pattern: it keeps braces from reading as a quantifier, or a
 * quantifier repeats it and would then repeat something else than one
 * character.
 */
final class RedundantGroupRuleTest extends TestCase
{
    use PcreGates;

    private const ID = 'regex.lint.group.redundant';

    #[Test]
    public function test_a_group_around_one_atom_is_reported(): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the group changes nothing.
        $this->assertSame(1, preg_match('/^x(?:a)y$/', 'xay'));
        $this->assertSame(1, preg_match('/^xay$/', 'xay'));

        $this->assertInstanceOf(RuleViolation::class, $this->violation('/x(?:a)y/'));
    }

    /**
     * A quantifier repeats one character with or without the group around
     * it: "(?:a)+" is "a+".
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideQuantifiedGroupsAroundOneCharacter')]
    public function test_a_quantified_group_around_one_character_is_reported(string $pattern, string $without, array $subjects): void
    {
        // "{,2}" repeats only from PCRE2 10.43.
        if ('/^(?:\N){,2}$/' === $pattern) {
            $this->requiresPcre2('10.43', $pattern);
        }

        // Oracle, PHP 8.4.26 / PCRE2 10.49: the two patterns match the same text.
        foreach ($subjects as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $withGroup), preg_match($without, $subject, $withoutGroup), var_export($subject, true));
            $this->assertSame($withGroup, $withoutGroup);
        }

        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subjects: list<string>}>
     */
    public static function provideQuantifiedGroupsAroundOneCharacter(): iterable
    {
        yield 'letter under a plus' => ['pattern' => '/x(?:a)+/', 'without' => '/xa+/', 'subjects' => ['x', 'xa', 'xaa']];
        yield 'escaped dollar, optional' => ['pattern' => '/(?:\$)?1/', 'without' => '/\$?1/', 'subjects' => ['1', '$1', '$$1']];
        yield 'lazy dot' => ['pattern' => '/<(?:.)*?>/', 'without' => '/<.*?>/', 'subjects' => ['<a><b>', '<>']];
        yield 'shorthand count' => ['pattern' => '/(?:\d){2}/', 'without' => '/\d{2}/', 'subjects' => ['1', '12', '123']];
        yield 'multibyte letter under u' => ['pattern' => '/^(?:é)+$/u', 'without' => '/^é+$/u', 'subjects' => ['é', 'éé']];
        // A count after "\N" repeats it: "\N{2}" is "(?:\N){2}".
        yield 'match-anything escape under a count' => ['pattern' => '/^(?:\N){2}$/', 'without' => '/^\N{2}$/', 'subjects' => ['a', 'ab', 'abc', "a\n"]];
        yield 'match-anything escape under a count with no lower bound' => ['pattern' => '/^(?:\N){,2}$/', 'without' => '/^\N{,2}$/', 'subjects' => ['', 'a', 'ab', 'abc']];
    }

    /**
     * @param string $without the pattern with the group taken out
     */
    #[Test]
    #[DataProvider('provideGroupsThatCannotGo')]
    public function test_a_group_whose_removal_changes_the_pattern_is_not_reported(string $pattern, string $without, string $subject): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the two patterns disagree on the subject.
        $this->assertNotSame(@preg_match($pattern, $subject), @preg_match($without, $subject), $pattern);

        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideGroupsThatCannotGo(): iterable
    {
        // The group keeps the braces from reading as a quantifier.
        yield 'digit after an opening brace' => ['pattern' => '/^a{(?:2)}$/', 'without' => '/^a{2}$/', 'subject' => 'a{2}'];
        yield 'opening brace before a digit' => ['pattern' => '/^a(?:{)2}$/', 'without' => '/^a{2}$/', 'subject' => 'a{2}'];
        yield 'closing brace after a count' => ['pattern' => '/^a{2(?:})$/', 'without' => '/^a{2}$/', 'subject' => 'a{2}'];
        // "\N{U+41}" is the code point under u, and does not compile
        // without it, nor does "\N{x}": the group keeps "\N" apart from the
        // braces, which read as literal text.
        yield 'code point braces after the match-anything escape under u' => ['pattern' => '/^(?:\N){U+41}$/u', 'without' => '/^\N{U+41}$/u', 'subject' => 'A'];
        yield 'code point braces after the match-anything escape without u' => ['pattern' => '/^(?:\N){U+41}$/', 'without' => '/^\N{U+41}$/', 'subject' => 'B{U+41}'];
        yield 'name braces after the match-anything escape' => ['pattern' => '/^(?:\N){x}$/', 'without' => '/^\N{x}$/', 'subject' => 'B{x}'];
        // Under a quantifier the group is the operand: without it the
        // quantifier repeats the last quoted character or byte, or an item
        // it cannot repeat at all.
        yield 'quoted run under a plus' => ['pattern' => '/^(?:\Qab\E)+$/', 'without' => '/^\Qab\E+$/', 'subject' => 'abb'];
        yield 'comment under a plus' => ['pattern' => '/^x(?:(?#c))+$/', 'without' => '/^x(?#c)+$/', 'subject' => 'xx'];
        yield 'anchor under a plus' => ['pattern' => '/(?:^)+a/', 'without' => '/^+a/', 'subject' => 'a'];
        yield 'keep under a plus' => ['pattern' => '/(?:\K)+a/', 'without' => '/\K+a/', 'subject' => 'a'];
        // Without u the letter is two bytes, and the plus would repeat the second.
        yield 'multibyte letter without u' => ['pattern' => '/^(?:é)+$/', 'without' => '/^é+$/', 'subject' => 'éé'];
    }

    /**
     * PCRE2 makes a character repeated before a possessive or atomic group
     * that may match nothing possessive, as if the group could not be
     * skipped, and the brackets decide which: a repeat written as a group is
     * never made possessive, a letter repeated possessively is skipped as it
     * should be. The engine tells each pattern apart from the one without
     * the group on "aa", with and without the JIT, and no group is reported.
     */
    #[Test]
    #[DataProvider('provideBracketsTheEngineReads')]
    public function test_a_group_whose_brackets_decide_a_possessive_is_not_reported(string $pattern, string $group, string $without): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.34 and 10.39.
        $this->assertNotSame(preg_match($pattern, 'aa'), preg_match($without, 'aa'));
        $this->assertNotSame(preg_match(PcreInterpreter::pattern($pattern), 'aa'), preg_match(PcreInterpreter::pattern($without), 'aa'));

        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create()->parse($pattern));
        $reported = array_filter($issues, static fn (RuleViolation $violation): bool => self::ID === $violation->id && str_contains($violation->message, '"'.$group.'"'));

        $this->assertSame([], $reported);
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, without: string}>
     */
    public static function provideBracketsTheEngineReads(): iterable
    {
        yield 'an optional group repeated possessively' => ['pattern' => '/a+(?:b)?+a/', 'group' => '(?:b)', 'without' => '/a+b?+a/'];
        yield 'an optional group in an atomic group' => ['pattern' => '/a+(?>(?:b)?)a/', 'group' => '(?:b)', 'without' => '/a+(?>b?)a/'];
        yield 'an optional group before an optional letter in an atomic group' => ['pattern' => '/a+(?>(?:b)?c?)a/', 'group' => '(?:b)', 'without' => '/a+(?>b?c?)a/'];
        yield 'a repeat written as a group' => ['pattern' => '/(?:a)+(?:b)?+a/', 'group' => '(?:a)', 'without' => '/a+(?:b)?+a/'];
    }

    /**
     * The JIT reads a group repeated no time that a lookahead opens on as
     * the item the pattern opens with, and the brackets of another group,
     * repeated no time or once at most, decide what it finds: "(?:x){0}" and
     * "x{0}" differ there, and so do "(?:a)?" and "a?". No such group is
     * reported.
     */
    #[Test]
    #[DataProvider('provideBracketsRepeatedNoTime')]
    public function test_the_brackets_of_a_group_repeated_no_time_beside_a_lookahead_are_not_reported(string $pattern, string $without): void
    {
        $this->assertSame(preg_match(PcreInterpreter::pattern($without), 'aa'), preg_match(PcreInterpreter::pattern($pattern), 'aa'), 'without the JIT');

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame([0, 1], [JitInAFreshProcess::matched($pattern, 'aa'), JitInAFreshProcess::matched($without, 'aa')]);
        }

        $this->assertNull($this->violation($pattern));
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideBracketsRepeatedNoTime(): iterable
    {
        yield 'after the lookahead' => ['pattern' => '/(?=(?:a|b){0}a)(?:x){0}a/', 'without' => '/(?=(?:a|b){0}a)x{0}a/'];
        yield 'before the lookahead' => ['pattern' => '/(?:x){0}(?=(?:a|b){0}a)a/', 'without' => '/x{0}(?=(?:a|b){0}a)a/'];
        yield 'before a class of both cases' => ['pattern' => '/(?=(?:a|b){0}(?i:a))(?:x){0}[aA]/', 'without' => '/(?=(?:a|b){0}(?i:a))x{0}[aA]/'];
        yield 'an optional character, after the lookahead' => ['pattern' => '/(?=(?:x|y){0}[ab])(?:a)?a/', 'without' => '/(?=(?:x|y){0}[ab])a?a/'];
        yield 'an optional character, after a lookahead on a condition' => ['pattern' => '/(?=(?(R)x|y){0}[ab])(?:a)?a/', 'without' => '/(?=(?(R)x|y){0}[ab])a?a/'];
    }

    /**
     * PCRE2 stops at the brackets where it looks for the character a
     * lookahead asserts, and passes over what they hold: any group may
     * decide, not only one repeated no time. Before 10.45 the character the
     * pattern requires again counts too.
     *
     * @param string|null $before the first PCRE2 that finds the same without the group, null where none does
     */
    #[Test]
    #[DataProvider('provideBracketsBeforeAnAssertedCharacter')]
    public function test_the_brackets_that_decide_the_character_looked_for_are_not_reported(string $pattern, string $without, string $subject, ?string $before): void
    {
        $found = null !== $before && PcreTarget::runtime()->pcreAtLeast($before) ? 1 : 0;
        $this->assertSame([1, $found], [preg_match($pattern, $subject), preg_match($without, $subject)]);
        $this->assertSame([1, $found], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($without), $subject)], 'without the JIT');

        foreach (['10.44', '10.45', '10.50'] as $release) {
            $reported = null !== $before && version_compare($release, $before, '>=');
            $this->assertSame($reported, null !== $this->violation($pattern, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, before: string|null}>
     */
    public static function provideBracketsBeforeAnAssertedCharacter(): iterable
    {
        yield 'a word boundary before the lookahead, the other case' => ['pattern' => '/(?:\b)(?=a)b?A/i', 'without' => '/\b(?=a)b?A/i', 'subject' => 'a', 'before' => null];
        yield 'a word boundary before the lookahead, the same case' => ['pattern' => '/(?:\b)(?=a)b?a/', 'without' => '/\b(?=a)b?a/', 'subject' => 'a', 'before' => '10.45'];
        yield 'a word boundary before a group repeated no time' => ['pattern' => '/(?=(?:\b)(?:x|y){0}a).?/', 'without' => '/(?=\b(?:x|y){0}a).?/', 'subject' => 'a', 'before' => null];
        yield 'a class of both cases, an alternative of the lookahead' => ['pattern' => '/(?=a|(?:[aA])).?/', 'without' => '/(?=a|[aA]).?/', 'subject' => 'A', 'before' => null];
        yield 'a comment before the lookahead, the other case' => ['pattern' => '/(?:(?#c))(?=a)b?A/i', 'without' => '/(?#c)(?=a)b?A/i', 'subject' => 'a', 'before' => null];
    }

    /**
     * A lookahead that decides nothing beside the group leaves it reported:
     * one that asserts no single character, one the pattern does not open
     * on, or one whose character the pattern requires nowhere else.
     */
    #[Test]
    #[DataProvider('provideGroupsBesideALookaheadThatDecidesNothing')]
    public function test_a_group_beside_a_lookahead_that_decides_nothing_is_still_reported(string $pattern, string $without): void
    {
        foreach (['', 'a', 'b', 'c', '1', 'ab', 'abc', 'bc1', 'a1c', 'ba', 'xabc1', 'ABC1'] as $subject) {
            $this->assertSame(preg_match($without, $subject), preg_match($pattern, $subject), $pattern.' on "'.$subject.'"');
            $this->assertSame(preg_match(PcreInterpreter::pattern($without), $subject), preg_match(PcreInterpreter::pattern($pattern), $subject), $pattern.' on "'.$subject.'", without the JIT');
        }

        foreach (['10.44', '10.45', '10.50'] as $release) {
            $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideGroupsBesideALookaheadThatDecidesNothing(): iterable
    {
        yield 'a lookahead on a class, after an anchor' => ['pattern' => '/^(?=.*\d)(?:a)b/', 'without' => '/^(?=.*\d)ab/'];
        yield 'a lookahead on a class further on, under i' => ['pattern' => '/^(?=.*[0-9])(?=.*[a-z])(?:a)bc/i', 'without' => '/^(?=.*[0-9])(?=.*[a-z])abc/i'];
        yield 'a lookahead on a character the pattern does not require' => ['pattern' => '/(?=a)(?:\w)c?/', 'without' => '/(?=a)\wc?/'];
        yield 'a character before the lookahead' => ['pattern' => '/(?:b)(?=c)c/', 'without' => '/b(?=c)c/'];
        yield 'a lookahead on a character past a dot repeated, the other case required' => ['pattern' => '/^(?=.*x)(?:b)?X/i', 'without' => '/^(?=.*x)b?X/i'];
        yield 'a group repeated no time before no lookahead' => ['pattern' => '/(?:x|y){0}(?:a)b/', 'without' => '/(?:x|y){0}ab/'];
    }

    /**
     * The group around the optional letter goes there: the repeat before it
     * is written as a group, which PCRE2 never makes possessive, and the
     * engine finds "aa" with or without it.
     */
    #[Test]
    public function test_a_group_after_a_repeat_written_as_a_group_is_still_reported(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49.
        $this->assertSame([1, 1], [preg_match('/(?:a)+(?:b)?+a/', 'aa'), preg_match('/(?:a)+b?+a/', 'aa')]);

        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create()->parse('/(?:a)+(?:b)?+a/'));
        $messages = array_map(static fn (RuleViolation $violation): string => $violation->message, array_filter($issues, static fn (RuleViolation $violation): bool => self::ID === $violation->id));

        $this->assertSame(['Redundant non-capturing group "(?:b)" at offset 6; it can be removed without changing behavior.'], array_values($messages));
    }

    /**
     * Where no possessive or atomic group that may match nothing stands,
     * the brackets decide nothing, and the group is reported.
     */
    #[Test]
    public function test_a_group_before_a_greedy_optional_group_is_still_reported(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the two match alike.
        $this->assertSame([1, 1], [preg_match('/(?:a)+(?:b)?a/', 'aa'), preg_match('/a+(?:b)?a/', 'aa')]);

        $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?:a)+(?:b)?a/'));
    }

    /**
     * Each pattern is read on its own: one linted after a pattern whose
     * brackets decide a possessive, by the same facade, is judged by its
     * own.
     */
    #[Test]
    public function test_the_brackets_of_one_pattern_decide_nothing_for_the_next(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49.
        $this->assertSame([0, 1], [preg_match('/a+(?:b)?+a/', 'aa'), preg_match('/a+b?+a/', 'aa')]);
        $this->assertSame([1, 1], [preg_match('/a+(?:b)?a/', 'aa'), preg_match('/a+b?a/', 'aa')]);

        $regex = Regex::create(['cache' => null]);
        $reported = [];
        foreach (['/a+(?:b)?+a/', '/a+(?:b)?a/', '/a+(?:b)?+a/'] as $pattern) {
            $reported[] = \count(array_filter($regex->lint($pattern), static fn (RuleViolation $violation): bool => self::ID === $violation->id));
        }

        $this->assertSame([0, 1, 0], $reported);
    }

    #[Test]
    public function test_two_redundant_groups_produce_distinct_messages(): void
    {
        $pattern = "/^(?:['\"])?[a-zA-Z0-9_.]+(?:['\"])?$/";

        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create()->parse($pattern));

        $violations = array_values(array_filter(
            $issues,
            static fn (RuleViolation $v): bool => self::ID === $v->id,
        ));

        $this->assertCount(2, $violations, 'Expected two redundant-group violations for '.$pattern);
        $this->assertNotSame($violations[0]->message, $violations[1]->message, 'The two warnings should have distinct messages so the reader knows which group each one refers to.');
    }

    /**
     * @param string|null $release the PCRE2 the pattern is judged for, the running one when none is given
     */
    private function violation(string $pattern, ?string $release = null): ?RuleViolation
    {
        $parser = RegexParser::create(null === $release ? [] : ['cache' => null, 'php_version' => '8.5', 'pcre_version' => $release, 'runtime_pcre_validation' => false]);
        $linter = new PatternLinter(target: $parser->target());
        $issues = $linter->analyze($parser->parse($pattern));

        foreach ($issues as $violation) {
            if (self::ID === $violation->id) {
                return $violation;
            }
        }

        return null;
    }
}
