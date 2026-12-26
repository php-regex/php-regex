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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2's interpreter starts an attempt again at each "(*SKIP:NAME)" whose
 * mark it does not find, and counts the steps of each start alone: no limit
 * of the caller ends such a search. The cases of a pattern that holds one
 * are checked under the steps its samples are, and a string the engine gives
 * up on is no case.
 */
final class TestCasesPastNamedSkipTest extends TestCase
{
    /**
     * Each choice doubles the attempts and the steps of each: a string
     * refused with two choices more took the interpreter sixteen times as
     * long, and one with fifteen choices never came back. Past the steps a
     * check is given, a choice more adds nothing. Oracle: the interpreter
     * refuses the string under the default limit, and gives up on it under
     * the steps given for thirteen choices, not for eleven.
     */
    #[Test]
    public function test_the_cases_cost_no_more_with_each_choice_before_the_skip(): void
    {
        $pattern = static fn (int $choices): string => '/(?:\w|\w){'.$choices.'}(*SKIP:n)[cd]/';
        foreach ([11 => 0, 13 => false] as $choices => $answer) {
            $refused = str_repeat('a', $choices + 1).'!';
            $this->assertSame(0, self::interpreted($pattern($choices), $refused, 1000000));
            $this->assertSame($answer, self::interpreted($pattern($choices), $refused, (int) sqrt(intdiv(134217728, \strlen($refused) + 1))));
        }

        $seconds = CpuClock::leastInTurn([
            'eleven' => static function () use ($pattern): void {
                self::cases($pattern(11));
            },
            'thirteen' => static function () use ($pattern): void {
                self::cases($pattern(13));
            },
        ], 1);

        $this->assertLessThan(4 * $seconds['eleven'], $seconds['thirteen']);
    }

    /**
     * The generators first ask the engine whether it compiles the pattern,
     * and nothing is matched then: in a match of the empty string, choices
     * that take no character would start the attempt again too. The pattern
     * meets the skip in the empty string alone, and refuses it: at its first
     * start under "A", where a skip starts nothing again, as without it.
     *
     * @param \Closure(string): void $generate
     */
    #[Test]
    #[DataProvider('provideGenerators')]
    public function test_a_pattern_is_compiled_without_an_attempt_started_again(\Closure $generate): void
    {
        $pattern = static fn (int $choices): string => '/xy{3,4}|xz|\A\z(?:|(?=)){'.$choices.'}(*SKIP:n)(*FAIL)/';
        foreach ([11, 13] as $choices) {
            $this->assertSame(0, self::interpreted($pattern($choices), '', 1000000));
            $this->assertSame(0, self::interpreted($pattern($choices).'A', '', 1000000));
            $this->assertSame(1, self::interpreted($pattern($choices), 'xyyy', 1000000));
        }

        $seconds = CpuClock::leastInTurn([
            'eleven' => static function () use ($generate, $pattern): void {
                $generate($pattern(11));
            },
            'thirteen' => static function () use ($generate, $pattern): void {
                $generate($pattern(13));
            },
        ], 1);

        $this->assertLessThan(4 * $seconds['eleven'], $seconds['thirteen']);
    }

    /**
     * @return iterable<string, array{generate: \Closure(string): void}>
     */
    public static function provideGenerators(): iterable
    {
        yield 'the cases' => ['generate' => static function (string $pattern): void {
            self::cases($pattern);
        }];
        yield 'a sample' => ['generate' => static function (string $pattern): void {
            (new SampleGenerator(seed: 1))->generate($pattern, 2, 5);
        }];
    }

    /**
     * The cases such a pattern had are still given: a long one matches at
     * its first start, which is asked alone under the caller's limits. Oracle:
     * the interpreter, under the default limit, matches the first string and
     * refuses the second.
     */
    #[Test]
    #[DataProvider('providePatternsWithCases')]
    public function test_a_pattern_that_skips_to_a_name_keeps_its_cases(string $pattern, string $matched, string $refused): void
    {
        $this->assertSame(1, self::interpreted($pattern, $matched, 1000000));
        $this->assertSame(0, self::interpreted($pattern, $refused, 1000000));

        $cases = self::cases($pattern);

        $this->assertContains($matched, $cases['matching']);
        $this->assertContains($refused, $cases['non_matching']);
        foreach ($cases['matching'] as $case) {
            $this->assertSame(1, self::interpreted($pattern, $case, 1000000), $case);
        }
        foreach ($cases['non_matching'] as $case) {
            $this->assertSame(0, self::interpreted($pattern, $case, 1000000), $case);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string, refused: string}>
     */
    public static function providePatternsWithCases(): iterable
    {
        yield 'ten choices' => ['pattern' => '/(?:\w|\w){10}(*SKIP:n)c/', 'matched' => 'aaaaaaaaaac', 'refused' => 'aaaaaaaaad'];
        yield 'the JIT turned off' => ['pattern' => '/(*NO_JIT)(?:\w|\w){10}(*SKIP:n)c/', 'matched' => 'aaaaaaaaaac', 'refused' => 'aaaaaaaaad'];
        yield 'a mark that is set' => ['pattern' => '/a(*:n)b(*SKIP:n)c/', 'matched' => 'abc', 'refused' => 'ac'];
        yield 'a match past an ignored skip' => ['pattern' => '/a(?:b(*SKIP:n)(*FAIL)|bc)/', 'matched' => 'abc', 'refused' => 'bc'];
        yield 'six thousand characters' => ['pattern' => '/(?:ab){3000}(*SKIP:n)c/', 'matched' => str_repeat('ab', 3000).'c', 'refused' => str_repeat('ab', 2999).'d'];
    }

    /**
     * What the interpreter answers under a backtrack limit, put back
     * before anything is asserted.
     */
    private static function interpreted(string $pattern, string $subject, int $backtrackLimit): int|false
    {
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) $backtrackLimit);

        try {
            return @preg_match(PcreInterpreter::pattern($pattern), $subject);
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }
    }

    /**
     * @return array{matching: array<string>, non_matching: array<string>}
     */
    private static function cases(string $pattern): array
    {
        return RegexParser::create()->parse($pattern)->accept(new TestCaseGenerator());
    }
}
