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
 * outside, the quantifier would leave the group unset.
 */
final class EmptyAlternativeHintTest extends TestCase
{
    private const LAST_IN_A_CAPTURING_GROUP = 'Write "?" inside the group if the empty string should be allowed, as in "(a?)" for "(a|)": outside, as in "(a)?", it leaves the group unset where it now captures "".';

    private const FIRST_IN_A_CAPTURING_GROUP = 'Write "??" inside the group if the empty string should be allowed, as in "(a??)" for "(|a)": outside, as in "(a)??", it leaves the group unset where it now captures "".';

    private const LAST_ELSEWHERE = 'Use a quantifier (e.g., "?") if the empty string should be allowed.';

    private const FIRST_ELSEWHERE = 'Use a lazy quantifier (e.g., "??") if the empty string should be allowed: it tries the empty string first, as the alternation does.';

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
    }

    #[Test]
    public function test_a_quantifier_outside_a_capturing_group_leaves_the_group_unset(): void
    {
        $this->assertSame(['b', ''], self::matched('/(a|)b/', 'b'));
        $this->assertSame(['b', null], self::matched('/(a)?b/', 'b'));
        $this->assertSame(['b', ''], self::matched('/(|a)b/', 'b'));
        $this->assertSame(['b', null], self::matched('/(a)??b/', 'b'));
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
