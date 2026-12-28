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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The hint of an empty alternative offers the quantifier that matches what
 * the alternation matches, in the order PCRE tries it: "?" for an empty
 * alternative written last, "??" for one written first, none for one
 * between two others. In a capturing group the quantifier goes inside the
 * group, which still captures "" where the empty alternative matched:
 * outside, the quantifier would leave the group unset. Under "U" the two
 * spellings swap, by the flags in effect where the quantifier is written:
 * a modifier, a standalone "(?U)" still holding there, or the outside of a
 * "(?U:...)" group. None where a "(?U)" or "(?-U)" inside the alternation
 * decides it by where the quantifier is written.
 */
final class EmptyAlternativeHintTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    private const LAST_IN_A_CAPTURING_GROUP = 'Write "?" inside the group if the empty string should be allowed, as in "(a?)" for "(a|)": outside, as in "(a)?", it leaves the group unset where it now captures "".';

    private const FIRST_IN_A_CAPTURING_GROUP = 'Write "??" inside the group if the empty string should be allowed, as in "(a??)" for "(|a)": outside, as in "(a)??", it leaves the group unset where it now captures "".';

    private const LAST_ELSEWHERE = 'Use a quantifier (e.g., "?") if the empty string should be allowed.';

    private const FIRST_ELSEWHERE = 'Use a lazy quantifier (e.g., "??") if the empty string should be allowed: it tries the empty string first, as the alternation does.';

    private const LAST_IN_A_CAPTURING_GROUP_UNDER_U = 'Under "U", write "??" inside the group if the empty string should be allowed, as in "(a??)" for "(a|)": outside, as in "(a)??", it leaves the group unset where it now captures "".';

    private const FIRST_IN_A_CAPTURING_GROUP_UNDER_U = 'Under "U", write "?" inside the group if the empty string should be allowed, as in "(a?)" for "(|a)": outside, as in "(a)?", it leaves the group unset where it now captures "".';

    private const LAST_ELSEWHERE_UNDER_U = 'Under "U", use a quantifier (e.g., "??") if the empty string should be allowed.';

    private const FIRST_ELSEWHERE_UNDER_U = 'Under "U", use a lazy quantifier (e.g., "?") if the empty string should be allowed: it tries the empty string first, as the alternation does.';

    /**
     * @param list<string> $subjects subjects both patterns read alike, captures included
     */
    #[Test]
    #[DataProvider('provideEmptyAlternatives')]
    public function test_the_hint_of_an_empty_alternative_offers_the_quantifier_that_keeps_the_match(string $pattern, string $hint, string $rewrite, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($rewrite, $subject), \sprintf('Oracle: %s reads %s as %s does.', $rewrite, json_encode($subject), $pattern));
        }

        $this->assertSame([$hint], self::hints($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, hint: string, rewrite: string, subjects: list<string>}>
     */
    public static function provideEmptyAlternatives(): iterable
    {
        yield 'last in a capturing group' => [
            'pattern' => '/(a|)b/',
            'hint' => self::LAST_IN_A_CAPTURING_GROUP,
            'rewrite' => '/(a?)b/',
            'subjects' => ['b', 'ab'],
        ];

        yield 'last of three in a capturing group' => [
            'pattern' => '/(a|b|)c/',
            'hint' => self::LAST_IN_A_CAPTURING_GROUP,
            'rewrite' => '/((?:a|b)?)c/',
            'subjects' => ['c', 'ac', 'bc'],
        ];

        yield 'last in a named group' => [
            'pattern' => '/(?<n>a|)b/',
            'hint' => self::LAST_IN_A_CAPTURING_GROUP,
            'rewrite' => '/(?<n>a?)b/',
            'subjects' => ['b', 'ab'],
        ];

        yield 'first in a capturing group' => [
            'pattern' => '/(|a)b/',
            'hint' => self::FIRST_IN_A_CAPTURING_GROUP,
            'rewrite' => '/(a??)b/',
            'subjects' => ['b', 'ab'],
        ];

        yield 'last in a group that captures nothing' => [
            'pattern' => '/(?:a|)/',
            'hint' => self::LAST_ELSEWHERE,
            'rewrite' => '/(?:a)?/',
            'subjects' => ['a', ''],
        ];

        yield 'first in a group that captures nothing' => [
            'pattern' => '/(?:|a)/',
            'hint' => self::FIRST_ELSEWHERE,
            'rewrite' => '/(?:a)??/',
            'subjects' => ['a', ''],
        ];

        yield 'last in the pattern' => [
            'pattern' => '/a|/',
            'hint' => self::LAST_ELSEWHERE,
            'rewrite' => '/a?/',
            'subjects' => ['a', 'b'],
        ];

        // Under "U" a plain quantifier is lazy and "??" greedy: each hint
        // names the other spelling.
        yield 'last in a capturing group under U' => [
            'pattern' => '/(a|)/U',
            'hint' => self::LAST_IN_A_CAPTURING_GROUP_UNDER_U,
            'rewrite' => '/(a??)/U',
            'subjects' => ['a', ''],
        ];

        yield 'first in a capturing group under U' => [
            'pattern' => '/(|a)/U',
            'hint' => self::FIRST_IN_A_CAPTURING_GROUP_UNDER_U,
            'rewrite' => '/(a?)/U',
            'subjects' => ['a', ''],
        ];

        yield 'last in a group that captures nothing under U' => [
            'pattern' => '/(?:a|)/U',
            'hint' => self::LAST_ELSEWHERE_UNDER_U,
            'rewrite' => '/(?:a)??/U',
            'subjects' => ['a', ''],
        ];

        yield 'first in a group that captures nothing under U' => [
            'pattern' => '/(?:|a)/U',
            'hint' => self::FIRST_ELSEWHERE_UNDER_U,
            'rewrite' => '/(?:a)?/U',
            'subjects' => ['a', ''],
        ];

        yield 'last in the pattern under U' => [
            'pattern' => '/a|/U',
            'hint' => self::LAST_ELSEWHERE_UNDER_U,
            'rewrite' => '/a??/U',
            'subjects' => ['a', 'b'],
        ];

        yield 'last in a capturing group after a standalone (?U)' => [
            'pattern' => '/(?U)(a|)/',
            'hint' => self::LAST_IN_A_CAPTURING_GROUP_UNDER_U,
            'rewrite' => '/(?U)(a??)/',
            'subjects' => ['a', ''],
        ];

        yield 'first in a capturing group after a standalone (?U)' => [
            'pattern' => '/(?U)(|a)/',
            'hint' => self::FIRST_IN_A_CAPTURING_GROUP_UNDER_U,
            'rewrite' => '/(?U)(a?)/',
            'subjects' => ['a', ''],
        ];

        yield 'last in a group that captures nothing after a standalone (?U)' => [
            'pattern' => '/(?U)(?:a|)/',
            'hint' => self::LAST_ELSEWHERE_UNDER_U,
            'rewrite' => '/(?U)(?:a)??/',
            'subjects' => ['a', ''],
        ];

        yield 'first in a group that captures nothing after a standalone (?U)' => [
            'pattern' => '/(?U)(?:|a)/',
            'hint' => self::FIRST_ELSEWHERE_UNDER_U,
            'rewrite' => '/(?U)(?:a)?/',
            'subjects' => ['a', ''],
        ];

        yield 'last in a capturing group after (?U) is turned off' => [
            'pattern' => '/(?U)(?-U)(a|)/',
            'hint' => self::LAST_IN_A_CAPTURING_GROUP,
            'rewrite' => '/(?U)(?-U)(a?)/',
            'subjects' => ['a', ''],
        ];

        // A group that sets its flags inside itself reads them there only:
        // the quantifier after it reads the ones outside.
        yield 'last in a group that sets U inside itself' => [
            'pattern' => '/(?U:a|)/',
            'hint' => self::LAST_ELSEWHERE,
            'rewrite' => '/(?U:a)?/',
            'subjects' => ['a', ''],
        ];

        yield 'last in a group that sets U inside itself, under U' => [
            'pattern' => '/(?U:a|)/U',
            'hint' => self::LAST_ELSEWHERE_UNDER_U,
            'rewrite' => '/(?U:a)??/U',
            'subjects' => ['a', ''],
        ];

        yield 'last in a group that turns U off, under U' => [
            'pattern' => '/(?-U:a|)/U',
            'hint' => self::LAST_ELSEWHERE_UNDER_U,
            'rewrite' => '/(?-U:a)??/U',
            'subjects' => ['a', ''],
        ];

        yield 'last in a capturing group that holds a group setting U, under U' => [
            'pattern' => '/((?U:a)|)/U',
            'hint' => self::LAST_IN_A_CAPTURING_GROUP_UNDER_U,
            'rewrite' => '/((?U:a)??)/U',
            'subjects' => ['a', ''],
        ];

        yield 'last in a group that sets U inside itself, after a standalone (?U)' => [
            'pattern' => '/(?U)(?U:a|)/',
            'hint' => self::LAST_ELSEWHERE_UNDER_U,
            'rewrite' => '/(?U)(?U:a)??/',
            'subjects' => ['a', ''],
        ];
    }

    #[Test]
    public function test_a_quantifier_outside_a_capturing_group_leaves_the_group_unset(): void
    {
        $this->assertSame(['b', ''], self::matched('/(a|)b/', 'b'));
        $this->assertSame(['b', null], self::matched('/(a)?b/', 'b'));
        $this->assertSame(['b', ''], self::matched('/(|a)b/', 'b'));
        $this->assertSame(['b', null], self::matched('/(a)??b/', 'b'));

        $this->assertSame(['', ''], self::matched('/(a|)/U', ''));
        $this->assertSame(['', null], self::matched('/(a)??/U', ''));
        $this->assertSame(['', ''], self::matched('/(?U)(|a)/', ''));
        $this->assertSame(['', null], self::matched('/(?U)(a)?/', ''));
    }

    #[Test]
    public function test_an_empty_alternative_between_two_others_offers_no_quantifier(): void
    {
        // Neither quantifier tries the empty string between the two others.
        $this->assertSame([''], self::matched('/(?:a||b)/', 'b'));
        $this->assertSame(['b'], self::matched('/(?:a|b)?/', 'b'));
        $this->assertSame(['a'], self::matched('/(?:a||b)/', 'a'));
        $this->assertSame([''], self::matched('/(?:a|b)??/', 'a'));

        $this->assertSame([null], self::hints('/(?:a||b)/'));
    }

    /**
     * PCRE2 makes a character repeated before a possessive or atomic group
     * possessive, or leaves it, by how the group may match nothing: an empty
     * alternative and an item the match may skip are read apart.
     *
     * @param array{int, int} $found whether the pattern, then the rewrite, finds "aa"
     */
    #[Test]
    #[DataProvider('provideGroupsAfterARepeat')]
    public function test_an_empty_alternative_that_decides_a_repeat_before_it_offers_no_quantifier(string $pattern, string $rewrite, array $found, ?string $hint): void
    {
        // An earlier pattern may have turned the JIT off: asked, it runs again.
        self::runsTheJit();

        // Oracle, PCRE2 10.35 to 10.50, with the JIT and without: one finds
        // "aa" and the other nothing, but for a group that gives back.
        foreach (['', '(*NO_JIT)'] as $option) {
            $this->assertSame($found, [preg_match('/'.$option.substr($pattern, 1), 'aa'), preg_match('/'.$option.substr($rewrite, 1), 'aa')], $option.$pattern);
        }

        $this->assertSame([$hint], self::hints($pattern));

        // Without the JIT, the interpreter alone has answered above.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, found: array{int, int}, hint: string|null}>
     */
    public static function provideGroupsAfterARepeat(): iterable
    {
        yield 'last in an atomic group' => ['pattern' => '/a+(?>9a|)a/', 'rewrite' => '/a+(?>(?:9a)?)a/', 'found' => [1, 0], 'hint' => null];
        yield 'first in an atomic group' => ['pattern' => '/a+(?>|9)a/', 'rewrite' => '/a+(?>9??)a/', 'found' => [0, 1], 'hint' => null];
        yield 'last in a capturing group skipped possessively' => ['pattern' => '/a+(9a|)?+a/', 'rewrite' => '/a+((?:9a)?)?+a/', 'found' => [1, 0], 'hint' => null];
        yield 'last in a group the match gives back' => ['pattern' => '/a+(?:9a|)a/', 'rewrite' => '/a+(?:9a)?a/', 'found' => [1, 1], 'hint' => self::LAST_ELSEWHERE];
    }

    /**
     * The repeat the hint writes is one PCRE2 makes possessive before such a
     * group: "?" on one character. On a group, or lazy, it gives back.
     */
    #[Test]
    #[DataProvider('provideAlternativesBeforeAGroupTheMatchMaySkip')]
    public function test_an_empty_alternative_before_a_group_the_match_may_skip_offers_no_repeat_it_would_not_give_back(string $pattern, string $rewrite, string $subject): void
    {
        // An earlier pattern may have turned the JIT off: asked, it runs again.
        self::runsTheJit();

        // Oracle, PCRE2 10.35 to 10.50, with the JIT and without.
        foreach (['', '(*NO_JIT)'] as $option) {
            $this->assertSame([1, 0], [preg_match('/'.$option.substr($pattern, 1), $subject), preg_match('/'.$option.substr($rewrite, 1), $subject)], $option.$pattern);
        }

        $this->assertSame([null], self::hints($pattern));

        // Without the JIT, the interpreter alone has answered above.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string}>
     */
    public static function provideAlternativesBeforeAGroupTheMatchMaySkip(): iterable
    {
        yield 'a digit in a capturing group' => ['pattern' => '/(\d|)(?:,)?+5/', 'rewrite' => '/(\d?)(?:,)?+5/', 'subject' => '5'];
        yield 'a letter' => ['pattern' => '/(?:a|)(?:b)?+a/', 'rewrite' => '/a?(?:b)?+a/', 'subject' => 'a'];
        yield 'before an atomic group' => ['pattern' => '/(?:a|)(?>(?:b)?)a/', 'rewrite' => '/a?(?>(?:b)?)a/', 'subject' => 'a'];
        yield 'past an item the match may skip' => ['pattern' => '/(?:a|)x?(?:b)?+a/', 'rewrite' => '/a?x?(?:b)?+a/', 'subject' => 'a'];
        yield 'one character of two' => ['pattern' => '/(?:a|5|)(?:b)?+5/', 'rewrite' => '/[a5]?(?:b)?+5/', 'subject' => '5'];
        yield 'a repeat of one character' => ['pattern' => '/(?:5+|)(?:b)?+5/', 'rewrite' => '/5*(?:b)?+5/', 'subject' => '5'];
        yield 'under U' => ['pattern' => '/(?:a|)(?:b)?+a/U', 'rewrite' => '/a??(?:b)?+a/U', 'subject' => 'a'];
        yield 'in a group the next round reads' => ['pattern' => '/(?:(?>(?:b)?)a(?:a|)){2}/', 'rewrite' => '/(?:(?>(?:b)?)aa?){2}/', 'subject' => 'aa'];
    }

    /**
     * @param list<string> $subjects subjects both patterns read alike
     */
    #[Test]
    #[DataProvider('provideAlternativesNoGroupDecides')]
    public function test_an_empty_alternative_no_skipped_group_decides_offers_its_quantifier(string $pattern, string $hint, string $rewrite, array $subjects): void
    {
        // An earlier pattern may have turned the JIT off: asked, it runs again.
        self::runsTheJit();

        foreach ($subjects as $subject) {
            foreach (['', '(*NO_JIT)'] as $option) {
                $this->assertSame(self::matched('/'.$option.substr($pattern, 1), $subject), self::matched('/'.$option.substr($rewrite, 1), $subject), \sprintf('Oracle: %s reads %s as %s does.', $option.$rewrite, json_encode($subject), $pattern));
            }
        }

        $this->assertSame([$hint], self::hints($pattern));

        // Without the JIT, the interpreter alone has answered above.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, hint: string, rewrite: string, subjects: list<string>}>
     */
    public static function provideAlternativesNoGroupDecides(): iterable
    {
        yield 'parted from the group by a character' => ['pattern' => '/(?:a|)x\d+(?:b)?+c/', 'hint' => self::LAST_ELSEWHERE, 'rewrite' => '/a?x\d+(?:b)?+c/', 'subjects' => ['x5c', 'ax5c', 'ax55bc']];
        yield 'after the group' => ['pattern' => '/5+(?:b)?+x(?:a|)a/', 'hint' => self::LAST_ELSEWHERE, 'rewrite' => '/5+(?:b)?+xa?a/', 'subjects' => ['5xa', '5bxaa']];
        yield 'the group written with its brackets' => ['pattern' => '/(?:ab|)(?:b)?+a/', 'hint' => self::LAST_ELSEWHERE, 'rewrite' => '/(?:ab)?(?:b)?+a/', 'subjects' => ['a', 'aba', 'abba']];
        yield 'a repeat before it' => ['pattern' => '/5+(?:ab|)(?:b)?+5/', 'hint' => self::LAST_ELSEWHERE, 'rewrite' => '/5+(?:ab)?(?:b)?+5/', 'subjects' => ['5ab5', '55ab5', '5abb5']];
        yield 'first, which runs lazy' => ['pattern' => '/(?:|a)(?:b)?+a/', 'hint' => self::FIRST_ELSEWHERE, 'rewrite' => '/a??(?:b)?+a/', 'subjects' => ['a', 'aa', 'aba']];
        yield 'first under U, which runs lazy' => ['pattern' => '/(?:|a)(?:b)?+a/U', 'hint' => self::FIRST_ELSEWHERE_UNDER_U, 'rewrite' => '/a?(?:b)?+a/U', 'subjects' => ['a', 'aa', 'aba']];
        yield 'in the group, with no repeat before it' => ['pattern' => '/a(?>9|)5+/', 'hint' => self::LAST_ELSEWHERE, 'rewrite' => '/a(?>9?)5+/', 'subjects' => ['a5', 'a95']];
    }

    /**
     * The groups the match may skip are read once for the pattern, whatever
     * the number of its empty alternatives.
     *
     * @param string $quantified the unit as the hint would write it
     */
    #[Test]
    #[DataProvider('provideManyEmptyAlternatives')]
    public function test_many_empty_alternatives_are_linted_in_linear_time(string $unit, string $quantified, string $tail, int $hintsPerUnit): void
    {
        // An earlier pattern may have turned the JIT off: asked, it runs again.
        self::runsTheJit();

        // Oracle: the engine reads the two alike, with the JIT and without.
        $found = 0;
        foreach (['', '(*NO_JIT)'] as $option) {
            foreach (['', 'x', 'xx', 'ax', 'axx', 'bxx', 'xbx', 'abxx', 'axax', 'abxabx', 'aabbx', 'xx5', 'axx5b', 'axax55', 'xax5bb', 'aaxbx', 'ab', '5'] as $subject) {
                $read = [preg_match('/'.$option.$unit.$unit.$tail.'/', $subject, $matches, \PREG_OFFSET_CAPTURE), $matches];
                $this->assertSame($read, [preg_match('/'.$option.$quantified.$quantified.$tail.'/', $subject, $matches, \PREG_OFFSET_CAPTURE), $matches], $option.$quantified.' on '.$subject);
                $found += (int) $read[0];
            }
        }
        $this->assertGreaterThan(0, $found);

        // Parsed before: only the reading of the rules is timed.
        $size = 1000;
        $tree = Regex::create(['cache' => null, 'pcre_version' => '10.44'])->parse('/'.str_repeat($unit, 4 * $size).$tail.'/');
        $linter = new PatternLinter(rules: ['alternation.empty' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false), target: new PcreTarget(\PHP_VERSION_ID, '10.44'));

        $this->assertLinearTime(static function () use ($tree, $linter): void {
            $linter->analyze($tree);
        }, $size, $unit.' before "'.$tail.'"');

        $findings = $linter->analyze($tree);
        $this->assertCount(4 * $size, $findings);
        $this->assertCount($hintsPerUnit * 4 * $size, array_filter($findings, static fn (RuleViolation $finding): bool => null !== $finding->hint));

        // Without the JIT, the interpreter alone has answered above.
        $this->requiresJit($unit);
    }

    /**
     * @return iterable<string, array{unit: string, quantified: string, tail: string, hintsPerUnit: int}>
     */
    public static function provideManyEmptyAlternatives(): iterable
    {
        // Nothing is lost there, as "x" ends the run: the rule reads the
        // group beside the alternative, and not what follows it.
        yield 'each before a group of its own' => ['unit' => '(?:a|)(?:b)?+x', 'quantified' => 'a?(?:b)?+x', 'tail' => '', 'hintsPerUnit' => 0];
        yield 'each parted from one group' => ['unit' => '(?:a|)x', 'quantified' => 'a?x', 'tail' => '5+(?:b)?+', 'hintsPerUnit' => 1];
    }

    #[Test]
    public function test_a_u_set_inside_the_alternation_offers_no_quantifier(): void
    {
        // Written after the atom, the quantifier reads the "(?U)" before it;
        // written around a new group, it does not: no spelling holds for both.
        $this->assertSame(['a', 'a'], self::matched('/((?U)a|)/', 'a'));
        $this->assertSame(['', ''], self::matched('/((?U)a?)/', 'a'));
        $this->assertSame(['a', 'a'], self::matched('/((?:(?U)a)?)/', 'a'));
        $this->assertSame(['a'], self::matched('/(?U)a|/', 'a'));
        $this->assertSame([''], self::matched('/(?U)a?/', 'a'));
        $this->assertSame([''], self::matched('/|(?U)a/', 'a'));
        $this->assertSame(['a'], self::matched('/(?U)a??/', 'a'));

        $this->assertSame([null], self::hints('/((?U)a|)/'));
        $this->assertSame([null], self::hints('/(|(?U)a)/'));
        $this->assertSame([null], self::hints('/(?U)a|/'));
        $this->assertSame([null], self::hints('/|(?U)a/'));
        $this->assertSame([null], self::hints('/((?-U)a|)/U'));

        // A "(?U)" already in effect changes nothing.
        $this->assertSame([self::LAST_IN_A_CAPTURING_GROUP_UNDER_U], self::hints('/((?U)a|)/U'));

        // After a group that captures nothing, the quantifier reads the
        // flags outside it, which the "(?U)" inside does not reach.
        $this->assertSame(['a'], self::matched('/(?:(?U)a|)/', 'a'));
        $this->assertSame(['a'], self::matched('/(?:(?U)a)?/', 'a'));
        $this->assertSame([self::LAST_ELSEWHERE], self::hints('/(?:(?U)a|)/'));

        // A "(?U)" inside a group of an alternative ends with that group.
        $this->assertSame(['b', 'b'], self::matched('/((?:(?U)b)|)/', 'b'));
        $this->assertSame(['b', 'b'], self::matched('/((?:(?U)b)?)/', 'b'));
        $this->assertSame([self::LAST_IN_A_CAPTURING_GROUP], self::hints('/((?:(?U)b)|)/'));
    }

    /**
     * The match and the captures, a group left unset null.
     *
     * @return array<int|string, string|null>
     */
    private static function matched(string $pattern, string $subject): array
    {
        self::assertSame(1, preg_match($pattern, $subject, $matches, \PREG_UNMATCHED_AS_NULL), $pattern);

        return $matches;
    }

    /**
     * The hints for PCRE2 10.44: up to 10.42 the JIT may misread some of
     * these patterns as they would read with the hint, and none is given.
     *
     * @return list<string|null>
     */
    private static function hints(string $pattern): array
    {
        $violations = array_filter(
            Regex::create(['cache' => null, 'pcre_version' => '10.44'])->lint($pattern),
            static fn (RuleViolation $violation): bool => 'regex.lint.alternation.empty' === $violation->id,
        );

        return array_values(array_map(static fn (RuleViolation $violation): ?string => $violation->hint, $violations));
    }
}
