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

use PHPRegex\Linter\LintSeverity;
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
 * An empty non-capturing or atomic group, "(?:)" or "(?>)", matches the
 * empty string and can go. Never "()", a placeholder idiom that numbers a
 * group; never a lookaround; never a "(?:)" that keeps an escape apart from
 * the digit after it ("(a)\1(?:)0" is not "(a)\10"), the form the library's
 * own printer writes.
 */
final class EmptyGroupRuleTest extends TestCase
{
    use PcreGates;

    private const ID = 'regex.lint.group.empty';

    private const LETTERS = ['', 'a', 'aa', 'aaa', 'ab', 'aba', 'aab', 'aaba', 'ax', 'axa', 'aaxa', 'axba', 'aaxba', 'aca', 'aaca', 'acba', 'ac', 'aac', 'b', 'ba', 'baa', 'baba', 'abab', 'c', 'x', 'xaa', 'aaaa', 'ababa', 'baab'];

    /**
     * One defect, one issue: the empty group is reported as empty, not
     * also as a redundant group.
     *
     * @param list<string> $issues
     */
    #[Test]
    #[DataProvider('provideEmptyGroups')]
    public function test_an_empty_group_is_reported(string $pattern, array $issues): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the group changes nothing.
        $this->assertSame(1, preg_match($pattern, 'ab', $matches));
        $this->assertSame(['ab'], $matches);
        $this->assertSame(1, preg_match('/ab/', 'ab'));

        $this->assertSame($issues, $this->issueIds($pattern));

        $violation = $this->violation($pattern);
        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame(LintSeverity::Warning, $violation->severity);
        // In both rows the empty group opens at offset 1.
        $this->assertSame(1, $violation->offset);
    }

    /**
     * @return iterable<string, array{pattern: string, issues: list<string>}>
     */
    public static function provideEmptyGroups(): iterable
    {
        yield 'non-capturing' => ['pattern' => '/a(?:)b/', 'issues' => [self::ID]];
        yield 'atomic' => ['pattern' => '/a(?>)b/', 'issues' => [self::ID]];
    }

    #[Test]
    #[DataProvider('provideEmptyGroupsThatMeanSomething')]
    public function test_an_empty_group_that_means_something_is_not_reported(string $pattern): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);

        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideEmptyGroupsThatMeanSomething(): iterable
    {
        yield 'empty capturing group, a placeholder' => ['pattern' => '/a()b/'];
        yield 'empty lookahead, its own rules' => ['pattern' => '/(?=)a/'];
        yield 'empty negative lookahead, its own rules' => ['pattern' => '/(?!)a/'];
    }

    /**
     * Taking the group out joins the escape and the digit into another
     * escape: the engine reads another pattern, or refuses it.
     */
    #[Test]
    #[DataProvider('provideSeparatingGroups')]
    public function test_an_empty_group_that_keeps_an_escape_from_a_digit_is_not_reported(string $pattern, string $subject): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49.
        $this->assertSame(1, preg_match($pattern, $subject), $pattern);
        $this->assertNotSame(1, @preg_match(str_replace('(?:)', '', $pattern), $subject), 'Without the group the subject no longer matches.');

        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideSeparatingGroups(): iterable
    {
        yield 'reference then digit' => ['pattern' => '/^(a)\1(?:)0$/', 'subject' => 'aa0'];
        yield '\g reference then digit' => ['pattern' => '/^(a)\g1(?:)0$/', 'subject' => 'aa0'];
        yield 'octal \0 then digit' => ['pattern' => '/^\0(?:)1$/', 'subject' => "\x001"];
        yield 'two-digit octal then digit' => ['pattern' => '/^\01(?:)7$/', 'subject' => "\x017"];
        yield 'one-digit hex then hex digit' => ['pattern' => '/^\xa(?:)b$/', 'subject' => "\nb"];
    }

    /**
     * Taking the group out writes a quantifier: "a{(?:)2}" reads "{2}"
     * literally, "a{2}" repeats the "a". "{,2}" is a quantifier since
     * PCRE2 10.43, and the braces allow spaces.
     */
    #[Test]
    #[DataProvider('provideGroupsInsideBraces')]
    public function test_an_empty_group_that_keeps_braces_from_a_quantifier_is_not_reported(string $pattern, string $subject): void
    {
        // "{,2}" and a count padded with spaces repeat only from PCRE2 10.43.
        $this->requiresPcre2For($pattern, [
            '10.43' => ['/^a{(?:),2}$/', '/^a{ (?:) 2 }$/'],
        ]);

        // Oracle, PHP 8.4.26 / PCRE2 10.49.
        $this->assertSame(1, preg_match($pattern, $subject), $pattern);
        $this->assertSame(0, preg_match(str_replace('(?:)', '', $pattern), $subject), 'Without the group the braces are a quantifier.');

        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideGroupsInsideBraces(): iterable
    {
        yield 'opening brace then count' => ['pattern' => '/^a{(?:)2}$/', 'subject' => 'a{2}'];
        yield 'lower bound then upper bound' => ['pattern' => '/^a{1,(?:)2}$/', 'subject' => 'a{1,2}'];
        yield 'opening brace then comma' => ['pattern' => '/^a{(?:),2}$/', 'subject' => 'a{,2}'];
        yield 'count then closing brace' => ['pattern' => '/^a{2(?:)}$/', 'subject' => 'a{2}'];
        yield 'spaces in the braces' => ['pattern' => '/^a{ (?:) 2 }$/', 'subject' => 'a{  2 }'];
    }

    /**
     * The group is the operand of a quantifier: taking it out hands the
     * quantifier to the item before it. A bounded repeat is left alone,
     * an unbounded one is quantifier.emptyRepeat's.
     */
    #[Test]
    #[DataProvider('provideQuantifiedEmptyGroups')]
    public function test_an_empty_group_under_a_quantifier_is_not_reported(string $pattern, string $without, string $subject): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the quantifier moves to the "a".
        $this->assertNotSame(preg_match($pattern, $subject), preg_match($without, $subject), $pattern);

        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideQuantifiedEmptyGroups(): iterable
    {
        yield 'optional' => ['pattern' => '/^a(?:)?$/', 'without' => '/^a?$/', 'subject' => ''];
        yield 'count' => ['pattern' => '/^a(?:){2}$/', 'without' => '/^a{2}$/', 'subject' => 'a'];
        yield 'atomic plus' => ['pattern' => '/^a(?>)+$/', 'without' => '/^a+$/', 'subject' => 'aa'];
    }

    /**
     * PCRE2 makes a character repeated before a possessive or atomic group
     * that may match nothing possessive, as if the group could not be
     * skipped, and an empty group decides it: entered, it stops the engine
     * from reading on. Each pattern finds "aa", with and without the JIT,
     * where the one without the empty group finds nothing.
     */
    #[Test]
    #[DataProvider('provideEmptyGroupsTheEngineReads')]
    public function test_an_empty_group_the_engine_reads_before_a_possessive_is_not_reported(string $pattern, string $without): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.34 and 10.39.
        $this->assertSame([1, 0], [preg_match($pattern, 'aa'), preg_match($without, 'aa')]);
        $this->assertSame([1, 0], [preg_match(PcreInterpreter::pattern($pattern), 'aa'), preg_match(PcreInterpreter::pattern($without), 'aa')]);

        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideEmptyGroupsTheEngineReads(): iterable
    {
        yield 'a first branch of an atomic group' => ['pattern' => '/a+(?>(?:)|b)a/', 'without' => '/a+(?>|b)a/'];
        yield 'a first branch of a possessive group' => ['pattern' => '/a+(?:(?:)|b)?+a/', 'without' => '/a+(?:|b)?+a/'];
        yield 'an empty atomic group before an optional one' => ['pattern' => '/a+(?>)(?:b)?+a/', 'without' => '/a+(?:b)?+a/'];
        // A counted group is compiled once per round: the repeat that ends
        // one round is read against the atomic group that opens the next.
        yield 'a first branch of the atomic group of the next round' => ['pattern' => '/(?:(?>(?:)|b)a+){2}/', 'without' => '/(?:(?>|b)a+){2}/'];
        // Under "U" the repeats written lazy run greedy.
        yield 'a first branch of an atomic group after a repeat written lazy under U' => ['pattern' => '/a+?(?>(?:)|b)a/U', 'without' => '/a+?(?>|b)a/U'];
        yield 'the same after an inline U' => ['pattern' => '/(?U)a+?(?>(?:)|b)a/', 'without' => '/(?U)a+?(?>|b)a/'];
    }

    /**
     * PCRE2 judges a repeated character against what stands after it, no
     * further than the first item that must take a character: an empty
     * group it never reaches on its way to a group it may skip decides
     * nothing, nor does one outside that group, nor one beside a repeat
     * that runs lazy, which it leaves as written. With and without it, each
     * pattern writes the same matches, with and without the JIT, and the
     * group is reported for PCRE2 10.50. For a release up to 10.42 it is
     * not in some of them, which its JIT may misread by their shape.
     *
     * @param non-empty-list<string> $subjects the first is one the pattern finds
     */
    #[Test]
    #[DataProvider('provideEmptyGroupsTheEngineDoesNotReadBesideARepeat')]
    public function test_an_empty_group_the_engine_does_not_read_beside_a_repeat_is_reported(string $pattern, int $offset, array $subjects): void
    {
        $without = substr_replace($pattern, '', $offset + 1, 4);

        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39, 10.40, 10.42 and 10.44.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($without, $subject), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $without, var_export($subject, true)));
            $this->assertSame(self::matched(PcreInterpreter::pattern($pattern), $subject), self::matched(PcreInterpreter::pattern($without), $subject), \sprintf('Oracle, interpreter: %s and %s differ on %s.', $pattern, $without, var_export($subject, true)));
        }

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subjects[0]), 'Oracle, JIT: the first subject is one the pattern finds.');
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($without, $subjects[0]), \sprintf('Oracle, JIT: %s and %s differ on %s.', $pattern, $without, var_export($subjects[0], true)));
        }

        $violation = $this->violation($pattern, ['pcre_version' => '10.50']);
        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame($offset, $violation->offset);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int, subjects: non-empty-list<string>}>
     */
    public static function provideEmptyGroupsTheEngineDoesNotReadBesideARepeat(): iterable
    {
        yield 'a first branch of an atomic group behind a letter' => ['pattern' => '/a+x(?>(?:)|b)a/', 'offset' => 6, 'subjects' => ['aaxa', ...self::LETTERS]];
        yield 'a first branch of a possessive group behind a letter' => ['pattern' => '/a+x(?:(?:)|b)?+a/', 'offset' => 6, 'subjects' => ['axa', ...self::LETTERS]];
        yield 'behind a letter in the atomic group the repeat is read against' => ['pattern' => '/a+(?>c(?:)|)a/', 'offset' => 6, 'subjects' => ['aaca', ...self::LETTERS]];
        yield 'the atomic group of the next round behind a letter' => ['pattern' => '/(?:c(?:(?>(?:)|b)a+)){2}/', 'offset' => 10, 'subjects' => ['caacaa', ...self::LETTERS, 'caca', 'cbacba']];
        // Between the repeat and the group the engine may skip, outside
        // that group: the engine has entered the group by the time it reads
        // the group's end, whatever it entered before.
        yield 'between the repeat and an atomic group' => ['pattern' => '/a+(?:)(?>(?:b)?)a/', 'offset' => 2, 'subjects' => ['aaba', ...self::LETTERS]];
        yield 'between the repeat and a possessive group' => ['pattern' => '/a+(?:)(?:b|c)?+a/', 'offset' => 2, 'subjects' => ['aaba', ...self::LETTERS]];
        yield 'a first branch of an atomic group after a lazy repeat' => ['pattern' => '/a+?(?>(?:)|b)a/', 'offset' => 6, 'subjects' => ['aa', ...self::LETTERS]];
        yield 'a first branch of an atomic group after a repeat written greedy under U' => ['pattern' => '/a+(?>(?:)|b)a/U', 'offset' => 5, 'subjects' => ['aa', ...self::LETTERS]];
    }

    /**
     * PCRE2's JIT misses matches of a repeat it makes possessive inside a
     * part a call runs, and how the whole pattern is written decides which:
     * an empty group outside that part decides it too, from PCRE2 10.44.
     * In a pattern whose calls run a repeat, no empty group is reported.
     *
     * @param string $subject one the two tell apart with the JIT
     */
    #[Test]
    #[DataProvider('provideEmptyGroupsWhereACallRunsARepeat')]
    public function test_an_empty_group_in_a_pattern_whose_calls_run_a_repeat_is_not_reported(string $pattern, string $without, string $subject): void
    {
        $this->requiresPcre2('10.44', $pattern);

        // Oracle, PCRE2 10.44 and 10.49; the interpreter finds the same in both.
        $this->assertSame(self::matched(PcreInterpreter::pattern($pattern), $subject), self::matched(PcreInterpreter::pattern($without), $subject));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subject), \sprintf('Oracle, JIT: %s finds nothing in "%s".', $pattern, $subject));
            $this->assertNotSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($without, $subject), \sprintf('Oracle, JIT: %s and %s write the same on "%s".', $pattern, $without, $subject));
        }

        $this->assertNull($this->violation($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($without);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideEmptyGroupsWhereACallRunsARepeat(): iterable
    {
        yield 'an empty atomic group before the group a call runs' => ['pattern' => '/(?>)(a+b)c(?1)d/', 'without' => '/(a+b)c(?1)d/', 'subject' => 'abcabcabd'];
        yield 'the same, called by name' => ['pattern' => '/(?>)(?<q>a+b)c(?&q)d/', 'without' => '/(?<q>a+b)c(?&q)d/', 'subject' => 'abcabcabd'];
        yield 'the same, a letter between' => ['pattern' => '/(?>)a?(a*b)c(?1)d/', 'without' => '/a?(a*b)c(?1)d/', 'subject' => 'abcabcabd'];
    }

    /**
     * PCRE2 reads the second alternative of a group repeated no time as the
     * item the pattern opens with, once it has passed over what stands
     * before it: an empty group there keeps the group repeated no time from
     * opening the pattern, and its removal moves where a match may start.
     * In a pattern holding such a group, no empty group is reported.
     */
    #[Test]
    #[DataProvider('provideEmptyGroupsWhereAZeroRepeatMovesTheStart')]
    public function test_an_empty_group_in_a_pattern_whose_zero_repeat_moves_the_start_is_not_reported(string $pattern, string $without): void
    {
        // Oracle, PCRE2 10.39, 10.44 and 10.49, with the JIT and without.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), 'ba'), \sprintf('Oracle, interpreter: %s finds nothing in "ba".', $pattern));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($without), 'ba'), \sprintf('Oracle, interpreter: %s finds something in "ba".', $without));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, 'ba'), \sprintf('Oracle, JIT: %s finds nothing in "ba".', $pattern));
            $this->assertSame(0, JitInAFreshProcess::matched($without, 'ba'), \sprintf('Oracle, JIT: %s finds something in "ba".', $without));
        }

        $this->assertNull($this->violation($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideEmptyGroupsWhereAZeroRepeatMovesTheStart(): iterable
    {
        yield 'before a dot repeated in a later alternative' => ['pattern' => '/(?:)(?:x|.*){0}a/', 'without' => '/(?:x|.*){0}a/'];
        yield 'before an anchor in a later alternative' => ['pattern' => '/(?:)(?:x|^){0}a/', 'without' => '/(?:x|^){0}a/'];
        yield 'an atomic one before a lookahead in a later alternative' => ['pattern' => '/(?>)(?:x|(?=b)){0}a/', 'without' => '/(?:x|(?=b)){0}a/'];
        yield 'inside the later alternative, before its anchor' => ['pattern' => '/(?:x|(?:)^){0}a/', 'without' => '/(?:x|^){0}a/'];
    }

    /**
     * An empty group stands between PCRE2 and the character a lookahead
     * asserts: without it the engine looks for that character, then for the
     * one the pattern requires past it, and finds nothing in "a". Where the
     * two are the same letter in one case, it finds it from 10.45 on.
     */
    #[Test]
    #[DataProvider('provideEmptyGroupsThatDecideTheCharacterLookedFor')]
    public function test_an_empty_group_that_decides_the_character_looked_for_is_left_alone(string $pattern, string $without, ?string $before): void
    {
        $found = null !== $before && PcreTarget::runtime()->pcreAtLeast($before) ? 1 : 0;
        $this->assertSame([1, $found], [preg_match($pattern, 'a'), preg_match($without, 'a')]);
        $this->assertSame([1, $found], [preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern($without), 'a')], 'without the JIT');

        foreach (['10.44' => '8.4', '10.45' => '8.5'] as $release => $php) {
            $target = ['cache' => null, 'php_version' => $php, 'pcre_version' => $release, 'runtime_pcre_validation' => false];
            $this->assertSame(null !== $before && version_compare($release, $before, '>='), \in_array(self::ID, $this->issueIds($pattern, $target), true), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, before: string|null}>
     */
    public static function provideEmptyGroupsThatDecideTheCharacterLookedFor(): iterable
    {
        yield 'before the lookahead, the other case' => ['pattern' => '/(?:)(?=a)b?A/i', 'without' => '/(?=a)b?A/i', 'before' => null];
        yield 'an atomic one before the lookahead, the same case' => ['pattern' => '/(?>)(?=a)b?a/', 'without' => '/(?=a)b?a/', 'before' => '10.45'];
        yield 'in the lookahead, the same case' => ['pattern' => '/(?=(?:)a)b?a/', 'without' => '/(?=a)b?a/', 'before' => '10.45'];
        yield 'before a lookahead on a condition repeated no time' => ['pattern' => '/(?:)(?=(?(R)x|y){0}a).?/', 'without' => '/(?=(?(R)x|y){0}a).?/', 'before' => null];
        yield 'before a lookahead on a group repeated no time, in brackets' => ['pattern' => '/(?:)(?=(?:(?:x|y){0})a).?/', 'without' => '/(?=(?:(?:x|y){0})a).?/', 'before' => null];
        yield 'before a condition whose second branch holds a lookahead' => ['pattern' => '/(?:)(?(R)x|(?=b)){0}a?/', 'without' => '/(?(R)x|(?=b)){0}a?/', 'before' => null];
        yield 'in the second alternative of a group repeated no time' => ['pattern' => '/(?=(?:x|(?:)y){0})a?/', 'without' => '/(?=(?:x|y){0})a?/', 'before' => null];
    }

    /**
     * What preg_match() answers, with the text and the offset of the match
     * and of each group.
     *
     * @return array{int|false, array<array-key, mixed>}
     */
    private static function matched(string $pattern, string $subject): array
    {
        $result = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);

        return [$result, $matches];
    }

    /**
     * @param array{cache?: null, php_version?: string, pcre_version?: string, runtime_pcre_validation?: bool} $target the options of the parser, none for the engine that runs
     *
     * @return list<string> the issue ids, sorted
     */
    private function issueIds(string $pattern, array $target = []): array
    {
        $ids = array_map(static fn (RuleViolation $issue): string => $issue->id, $this->lint($pattern, $target));
        sort($ids);

        return $ids;
    }

    /**
     * @param array{pcre_version?: string} $options those of the release asked for, the one that runs without them
     */
    private function violation(string $pattern, array $options = []): ?RuleViolation
    {
        foreach ($this->lint($pattern, $options) as $violation) {
            if (self::ID === $violation->id) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * @param array{cache?: null, php_version?: string, pcre_version?: string, runtime_pcre_validation?: bool} $target
     *
     * @return array<RuleViolation>
     */
    private function lint(string $pattern, array $target = []): array
    {
        $regex = Regex::create($target);
        $linter = [] === $target ? new PatternLinter() : new PatternLinter(target: RegexParser::create($target)->target());

        return $linter->analyze($regex->parse($pattern));
    }
}
