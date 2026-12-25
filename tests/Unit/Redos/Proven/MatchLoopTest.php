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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\ItemAutomaton;
use PHPRegex\Redos\Backtrack\MatchLoop;
use PHPRegex\Redos\Backtrack\PnfaBuilder;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The loop of every match followed on a run of "a". The engine makes the
 * same calls: the number of matches it finds on twelve "a" is the oracle.
 */
final class MatchLoopTest extends TestCase
{
    private const LENGTH = 12;

    /**
     * PHP's own loop: a call that reads to the end of the run pays it, by
     * its retry after an empty match where the pattern allows one.
     *
     * @param array<int, bool>|null $pays
     */
    #[Test]
    #[DataProvider('provideLoopsThatRetry')]
    public function test_follow_reads_the_calls_of_a_loop_that_retries(string $pattern, int $matches, ?array $pays): void
    {
        $this->assertSame($matches, preg_match_all(PcreInterpreter::pattern($pattern), str_repeat('a', self::LENGTH)), 'Oracle: '.$pattern);

        [$loop, $class] = self::loop($pattern, null);
        $followed = $loop->follow([], [$class]);
        $this->assertSame($pays, $followed['pays'] ?? null, $pattern);
        if (null !== $pays) {
            // An attempt that reads on is left alive at the end of the run.
            $this->assertSame([] !== $pays, [] !== ($followed['left'] ?? []), $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matches: int, pays: array<int, bool>|null}>
     */
    public static function provideLoopsThatRetry(): iterable
    {
        yield 'each match is one character' => ['pattern' => '/a(?:a+b)?/', 'matches' => 12, 'pays' => [0 => false]];
        yield 'each match is empty, its retry fails' => ['pattern' => '/(?:a+b)?/', 'matches' => 13, 'pays' => [0 => true]];
        yield 'each call matches before it reads on' => ['pattern' => '/a|a+b/', 'matches' => 12, 'pays' => []];
        yield 'the first match takes the run' => ['pattern' => '/a+/', 'matches' => 1, 'pays' => null];
    }

    /**
     * A loop that calls preg_match() itself goes one byte on after an empty
     * match, and stops where that byte is inside a character. After a match
     * "\K" may leave empty it goes on two ways, which are not followed.
     *
     * @param array<int, bool>|null $pays
     */
    #[Test]
    #[DataProvider('provideLoopsWithNoRetry')]
    public function test_follow_reads_the_calls_of_a_loop_with_no_retry(string $pattern, bool $steps, ?array $pays): void
    {
        [$loop, $class] = self::loop($pattern, $steps);
        $this->assertSame($steps, $loop->stepsPast($class), $pattern);
        $this->assertSame($pays, $loop->follow([], [$class])['pays'] ?? null, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, steps: bool, pays: array<int, bool>|null}>
     */
    public static function provideLoopsWithNoRetry(): iterable
    {
        yield 'one byte on after an empty match' => ['pattern' => '/(?:a+b)?/', 'steps' => true, 'pays' => [0 => false]];
        yield 'an empty match before a character of several bytes' => ['pattern' => '/(?:a+b)?/', 'steps' => false, 'pays' => null];
        yield 'a match that reads, before such a character' => ['pattern' => '/a(?:a+b)?/', 'steps' => false, 'pays' => [0 => false]];
        yield 'a match that may be left empty' => ['pattern' => '/a\K(?:a+b)?/', 'steps' => true, 'pays' => null];
    }

    /**
     * The loop of the pattern from the subject's start, with the class of
     * "a".
     *
     * @param bool|null $steps whether a loop with no retry goes past an "a"; null for PHP's own loop
     *
     * @return array{MatchLoop, int}
     */
    private static function loop(string $pattern, ?bool $steps): array
    {
        $budget = new Budget(250_000, 2_000);
        [$pnfa] = (new PnfaBuilder(RegexParser::create()->parse($pattern), $budget, 64))->build();
        $automaton = new ItemAutomaton($pnfa, $budget, [ItemAutomaton::CONTEXT_START]);
        $graph = [];
        for ($item = 0; $item < $automaton->count(); $item++) {
            if (!$automaton->isFinal($item)) {
                $graph[$item] = array_values(array_filter($automaton->successors[$item], static fn (int $next): bool => !$automaton->isFinal($next)));
            }
        }

        $items = $automaton->initials[0]['items'];
        $starts = array_fill(0, $automaton->classCount(), $items);
        $class = $automaton->classOf(0x61);
        $steppable = null === $steps ? null : ($steps ? [$class => true] : []);

        return [new MatchLoop($automaton, $budget, $graph, $items, $starts, $starts, null, true, $steppable, str_contains($pattern, '\K')), $class];
    }
}
