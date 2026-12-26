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

use PHPRegex\Linter\Rule\RuleViolation;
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
     */
    #[Test]
    #[DataProvider('provideGroupsAfterARepeat')]
    public function test_an_empty_alternative_that_decides_a_repeat_before_it_offers_no_quantifier(string $pattern, string $rewrite, ?string $hint): void
    {
        // Oracle, PCRE2 10.35 to 10.50, with the JIT and without: one finds
        // "aa" and the other nothing, but for a group that gives back.
        foreach (['', '(*NO_JIT)'] as $option) {
            $found = [preg_match('/'.$option.substr($pattern, 1), 'aa'), preg_match('/'.$option.substr($rewrite, 1), 'aa')];
            $this->assertSame(null === $hint ? 1 : 2, array_sum($found), $option.$pattern);
        }

        $this->assertSame([$hint], self::hints($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, hint: string|null}>
     */
    public static function provideGroupsAfterARepeat(): iterable
    {
        yield 'last in an atomic group' => ['pattern' => '/a+(?>9a|)a/', 'rewrite' => '/a+(?>(?:9a)?)a/', 'hint' => null];
        yield 'first in an atomic group' => ['pattern' => '/a+(?>|9)a/', 'rewrite' => '/a+(?>9??)a/', 'hint' => null];
        yield 'last in a capturing group skipped possessively' => ['pattern' => '/a+(9a|)?+a/', 'rewrite' => '/a+((?:9a)?)?+a/', 'hint' => null];
        yield 'last in a group the match gives back' => ['pattern' => '/a+(?:9a|)a/', 'rewrite' => '/a+(?:9a)?a/', 'hint' => self::LAST_ELSEWHERE];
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
     * @return list<string|null>
     */
    private static function hints(string $pattern): array
    {
        $violations = array_filter(
            Regex::create(['cache' => null])->lint($pattern),
            static fn (RuleViolation $violation): bool => 'regex.lint.alternation.empty' === $violation->id,
        );

        return array_values(array_map(static fn (RuleViolation $violation): ?string => $violation->hint, $violations));
    }
}
