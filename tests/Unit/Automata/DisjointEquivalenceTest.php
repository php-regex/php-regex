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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two patterns whose strings, matched whole, have none in common differ as
 * soon as either matches one: a string of each is a string of it alone.
 * "/[ab]*a[ab]{25}/" and "/[ab]*b[ab]{25}/" hold the "a" or the "b"
 * twenty-six characters from the end, and the DFA that tells which holds
 * more than the default limit of states; the product of their NFAs proves
 * them disjoint at once.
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

    #[Test]
    public function test_patterns_that_meet_past_the_dfa_limit_are_still_refused(): void
    {
        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));

        // Searched, both find a match in a string that holds an "a" and a
        // "b" with twenty-five characters after each: the strings meet, and no
        // string of either side alone is known.
        $subject = 'ab'.str_repeat('a', 25);
        $this->assertSame([1, 1], [preg_match(self::LEFT, $subject), preg_match(self::RIGHT, $subject)]);

        try {
            $solver->equivalent(self::LEFT, self::RIGHT, new SolverOptions(matchMode: MatchMode::Partial));
            self::fail('An answer was given past the DFA limit.');
        } catch (ComplexityException $exception) {
            $this->assertTrue($exception->isLimitReached(), $exception->getMessage());
        }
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
