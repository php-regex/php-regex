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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two patterns whose strings, matched whole, have none in common differ as
 * soon as either matches one: a string of each is a string of it alone.
 * "/[ab]*a[ab]{25}/" and "/[ab]*b[ab]{25}/" hold the "a" or the "b"
 * twenty-six characters from the end, and the DFA that tells which holds
 * more than the default limit of states; the least string of each, which the
 * other does not match, answers at once, and is the least that tells them
 * apart, as no string of its side comes before it.
 */
final class DisjointEquivalenceTest extends TestCase
{
    private const LEFT = '/[ab]*a[ab]{25}/';

    private const RIGHT = '/[ab]*b[ab]{25}/';

    #[Test]
    public function test_disjoint_patterns_past_the_dfa_limit_differ_by_a_string_of_each(): void
    {
        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $result = $solver->equivalent(self::LEFT, self::RIGHT);

        $this->assertFalse($result->isEquivalent);
        $this->assertNotNull($result->leftOnlyExample);
        $this->assertNotNull($result->rightOnlyExample);
        $this->assertSame('a'.str_repeat('a', 25), $result->leftOnlyExample);
        $this->assertSame('b'.str_repeat('a', 25), $result->rightOnlyExample);

        // Oracle: each string is matched whole by its side alone.
        $whole = static fn (string $pattern, string $subject): int|false => preg_match('/\A(?:'.substr($pattern, 1, -1).')\z/', $subject);
        $this->assertSame([1, 0], [$whole(self::LEFT, $result->leftOnlyExample), $whole(self::RIGHT, $result->leftOnlyExample)]);
        $this->assertSame([0, 1], [$whole(self::LEFT, $result->rightOnlyExample), $whole(self::RIGHT, $result->rightOnlyExample)]);
    }

    /**
     * The least string of a side answers before a DFA is built, whether its
     * states pass the limit, only the pairs of them do, or neither: a limit
     * of a hundred is enough.
     */
    #[Test]
    #[DataProvider('provideDistances')]
    public function test_a_short_string_that_tells_two_patterns_apart_is_found_before_the_limit(int $distance): void
    {
        $left = '/(a|b)*a(a|b){'.$distance.'}/';
        $right = '/(a|b)*b(a|b){'.$distance.'}/';
        $leftOnly = str_repeat('a', $distance + 1);
        $rightOnly = 'b'.str_repeat('a', $distance);
        $whole = static fn (string $pattern, string $subject): int|false => preg_match('/\A(?:'.substr($pattern, 1, -1).')\z/', $subject);
        $this->assertSame([1, 0], [$whole($left, $leftOnly), $whole($right, $leftOnly)]);
        $this->assertSame([0, 1], [$whole($left, $rightOnly), $whole($right, $rightOnly)]);

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        foreach ([new SolverOptions(), new SolverOptions(maxDfaStates: 100)] as $options) {
            $result = $solver->equivalent($left, $right, $options);
            $this->assertSame([false, $leftOnly, $rightOnly], [$result->isEquivalent, $result->leftOnlyExample, $result->rightOnlyExample]);

            $subset = $solver->subsetOf($left, $right, $options);
            $this->assertSame([false, $leftOnly], [$subset->isSubset, $subset->counterExample]);
        }
    }

    /**
     * @return iterable<string, array{distance: int}>
     */
    public static function provideDistances(): iterable
    {
        yield 'within every limit' => ['distance' => 11];
        yield 'more pairs of states than the limit' => ['distance' => 12];
        yield 'more states than the limit' => ['distance' => 13];
    }

    /**
     * Searched, both find a match in a string that holds an "a" and a "b"
     * with twenty-five characters after each: their strings meet, and the
     * least of each is still one of it alone.
     */
    #[Test]
    public function test_patterns_that_meet_past_the_dfa_limit_differ_by_their_least_strings(): void
    {
        $meeting = 'ab'.str_repeat('a', 25);
        $this->assertSame([1, 1], [preg_match(self::LEFT, $meeting), preg_match(self::RIGHT, $meeting)]);

        $result = (new LanguageSolver(RegexParser::create(['cache' => null])))->equivalent(self::LEFT, self::RIGHT, new SolverOptions(matchMode: MatchMode::Partial));

        $this->assertFalse($result->isEquivalent);
        $this->assertSame(['a'.str_repeat('a', 25), 'b'.str_repeat('a', 25)], [$result->leftOnlyExample, $result->rightOnlyExample]);
        $this->assertSame([1, 0], [preg_match(self::LEFT, 'a'.str_repeat('a', 25)), preg_match(self::RIGHT, 'a'.str_repeat('a', 25))]);
        $this->assertSame([0, 1], [preg_match(self::LEFT, 'b'.str_repeat('a', 25)), preg_match(self::RIGHT, 'b'.str_repeat('a', 25))]);
    }

    #[Test]
    #[DataProvider('providePatternsThatShareTheirLeastString')]
    public function test_patterns_that_share_their_least_string_past_the_limit_are_still_refused(string $left, string $right): void
    {
        $least = str_repeat('a', 26);
        $this->assertSame([1, 1], [preg_match($left, $least), preg_match($right, $least)]);

        try {
            (new LanguageSolver(RegexParser::create(['cache' => null])))->equivalent($left, $right);
            self::fail('An answer was given past the DFA limit.');
        } catch (ComplexityException $exception) {
            $this->assertTrue($exception->isLimitReached(), $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{left: string, right: string}>
     */
    public static function providePatternsThatShareTheirLeastString(): iterable
    {
        yield 'two spellings of one language' => ['left' => self::LEFT, 'right' => '/(?:a|b)*a[ab]{25}/'];
        yield 'one language in the other' => ['left' => self::LEFT, 'right' => '/[ab]*a[ab]{25}|[ab]*b[ab]{26}/'];
    }

    #[Test]
    public function test_disjoint_patterns_whose_product_passes_the_limits_too_are_refused(): void
    {
        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));

        try {
            $solver->equivalent(self::LEFT, self::RIGHT, new SolverOptions(maxDfaStates: 2));
            self::fail('An answer was given past the limits of the product.');
        } catch (ComplexityException $exception) {
            $this->assertTrue($exception->isLimitReached(), $exception->getMessage());
        }
    }
}
