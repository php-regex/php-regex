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

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lookaround inside a loop that nothing after it can make fail. Where
 * the lookaround fails, the engine leaves the branch, tries the next one,
 * and at worst leaves the loop where the round started: the success after
 * the loop holds there. Where it holds, the success after the loop holds
 * after every later round. "(?:[^b]|b(?!c)|a)*" reads "b", then each "a"
 * in two ways, but no path of its attempt fails, and it reads the run once,
 * as "(?:[^b]|b|a)*" does.
 *
 * Each row carries its engine fact, measured in the same test: the steps
 * of the attempt with $matches, and of the search without them, in the
 * interpreter, auto-possession and start optimizations off. PHP 8.4.28,
 * PCRE2 10.49: "(?:[^b]|b(?!c)|a)*" takes 43 then 75 steps on "b", 16
 * then 32 "a" and "!", either call; "(?:a|a(?!c))*$" takes 319 then
 * 20,479 on 6 then 12 "a" and "!".
 */
final class RedosLookaroundEndsLoopTest extends TestCase
{
    private const MAX_STEPS = 10_000_000;

    /**
     * @param list<string> $tails
     */
    #[Test]
    #[DataProvider('provideLoopsALookaroundOnlyEndsEarlier')]
    public function test_a_loop_a_lookaround_only_ends_earlier_is_proven_safe(string $pattern, string $lead, string $unit, array $tails): void
    {
        $counted = self::counted($pattern);
        foreach ($tails as $tail) {
            $short = $lead.str_repeat($unit, 16).$tail;
            $long = $lead.str_repeat($unit, 32).$tail;
            $this->assertSame(1, preg_match($pattern.'A', $long, $matches), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($long)));
            $this->assertGreaterThanOrEqual(\strlen($long) - \strlen($tail), \strlen($matches[0]), \sprintf('Oracle: the first attempt of %s reads the run of %s.', $pattern, json_encode($long)));
            $this->assertSame(1, PcreAttemptSteps::searchUnderLimit($counted, $long, self::MAX_STEPS), \sprintf('Oracle: %s matches %s without $matches.', $pattern, json_encode($long)));

            $with = [PcreAttemptSteps::steps($counted.'A', $short), PcreAttemptSteps::steps($counted.'A', $long)];
            $without = [self::stepsWithoutMatches($counted, $short), self::stepsWithoutMatches($counted, $long)];
            $this->assertLessThan(5 * $with[0], 2 * $with[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 %s.', $pattern, $with[0], $with[1], json_encode($unit)));
            $this->assertLessThan(5 * $without[0], 2 * $without[1], \sprintf('Oracle: %s takes %d then %d steps without $matches on 16 then 32 %s.', $pattern, $without[0], $without[1], json_encode($unit)));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosSeverity::Safe, $analysis->severity, $pattern);
        $this->assertFalse($analysis->hasQuadraticSearch(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, unit: string, tails: list<string>}>
     */
    public static function provideLoopsALookaroundOnlyEndsEarlier(): iterable
    {
        yield 'a negative lookahead after one branch' => ['pattern' => '/(?:[^b]|b(?!c)|a)*/', 'lead' => 'b', 'unit' => 'a', 'tails' => ['!', '', 'bc']];
        yield 'a carriage return not before a newline' => ['pattern' => '/(?:\r(?!\n)|a|a)*/', 'lead' => "\r", 'unit' => 'a', 'tails' => ['!', '', "\r\n"]];
        yield 'a negative lookahead after the second branch' => ['pattern' => '/(?:a|a(?!c))*/', 'lead' => '', 'unit' => 'a', 'tails' => ['!', '', 'c']];
        yield 'a lookahead after one branch' => ['pattern' => '/(?:[^b]|b(?=a)|a)*/', 'lead' => 'b', 'unit' => 'a', 'tails' => ['!', '', 'b']];
        yield 'a lookahead before the loop' => ['pattern' => '/(?!y)(?:a|a)*/', 'lead' => '', 'unit' => 'a', 'tails' => ['!', '', 'y']];
        yield 'a lookahead before one branch' => ['pattern' => '/(?:(?=a)a|a)*/', 'lead' => '', 'unit' => 'a', 'tails' => ['!', '']];
        yield 'a lookahead after the first branch' => ['pattern' => '/(?:a(?=a)|a)*/', 'lead' => '', 'unit' => 'a', 'tails' => ['!', '']];
        yield 'a lookbehind after the second branch' => ['pattern' => '/(?:a|a(?<=a))*/', 'lead' => '', 'unit' => 'a', 'tails' => ['!', '']];
        yield 'a loop of one round at least' => ['pattern' => '/(?:a|a(?!c))+/', 'lead' => '', 'unit' => 'a', 'tails' => ['!', '', 'c']];
        yield 'an optional letter after the loop' => ['pattern' => '/(?:a|a(?!c))*b?/', 'lead' => '', 'unit' => 'a', 'tails' => ['!', '', 'c']];
    }

    /**
     * The same loops before an item that fails after the run: every way
     * through the loop is tried, and the verdict stays exponential, or the
     * heuristics decide, as before.
     */
    #[Test]
    #[DataProvider('provideLoopsBeforeAnItemThatFails')]
    public function test_the_same_loop_before_an_item_that_fails_is_not_proven_safe(string $pattern, string $lead, string $unit, string $tail, RedosProof $proof): void
    {
        $counted = self::counted($pattern).'A';
        $short = PcreAttemptSteps::steps($counted, $lead.str_repeat($unit, 6).$tail);
        $long = PcreAttemptSteps::steps($counted, $lead.str_repeat($unit, 12).$tail);
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps on 6 then 12 %s and %s.', $pattern, $short, $long, json_encode($unit), json_encode($tail)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($proof, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        if (RedosProof::Proven === $proof) {
            $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, unit: string, tail: string, proof: RedosProof}>
     */
    public static function provideLoopsBeforeAnItemThatFails(): iterable
    {
        yield 'the end, a lookahead in one branch' => ['pattern' => '/(?:[^b]|b(?=a)|a)*$/', 'lead' => '', 'unit' => 'a', 'tail' => 'b!', 'proof' => RedosProof::Proven];
        yield 'a letter, a lookahead in one branch' => ['pattern' => '/(?:[^b]|b(?=a)|a)*x/', 'lead' => '', 'unit' => 'a', 'tail' => '!', 'proof' => RedosProof::Proven];
        yield 'the very end, a lookahead in one branch' => ['pattern' => '/(?:[^b]|b(?=a)|a)*\z/', 'lead' => '', 'unit' => 'a', 'tail' => 'b!', 'proof' => RedosProof::Proven];
        // The pump runs through the lookahead, which the model leaves
        // undecided: the engine gives up on the witness, which proves it.
        yield 'the end, a negative lookahead after the second branch' => ['pattern' => '/(?:a|a(?!c))*$/', 'lead' => '', 'unit' => 'a', 'tail' => '!', 'proof' => RedosProof::Proven];
        yield 'a letter, a negative lookahead after the second branch' => ['pattern' => '/(?:a|a(?!c))*x/', 'lead' => '', 'unit' => 'a', 'tail' => '!', 'proof' => RedosProof::Proven];
        yield 'the very end, a negative lookahead after the second branch' => ['pattern' => '/(?:a|a(?!c))*\z/', 'lead' => '', 'unit' => 'a', 'tail' => '!', 'proof' => RedosProof::Proven];
        yield 'the end, a lookahead before the loop' => ['pattern' => '/(?!y)(?:a|a)*$/', 'lead' => '', 'unit' => 'a', 'tail' => '!', 'proof' => RedosProof::Proven];
        yield 'the end, a lookahead after each branch' => ['pattern' => '/(?:a(?=a)|a(?=a))*$/', 'lead' => '', 'unit' => 'a', 'tail' => '!', 'proof' => RedosProof::Proven];
        // Two lookaheads stand between an "a" and the success: the one
        // after the branch may hold and the one after the loop fail.
        yield 'a negative lookahead, a lookahead after each branch' => ['pattern' => '/(?:a(?=a)|a(?=a))*(?!a)/', 'lead' => '', 'unit' => 'a', 'tail' => '!', 'proof' => RedosProof::Proven];
        // The atomic group commits to "\K", whose empty match the option
        // refuses: no way out of the loop succeeds.
        yield 'an atomic group after the loop under (*NOTEMPTY)' => ['pattern' => '/(*NOTEMPTY)(?!y)(?:a|a)*(?>\K|)/', 'lead' => '', 'unit' => 'a', 'tail' => '', 'proof' => RedosProof::Heuristic];
    }

    /**
     * A lookaround after the loop, which its way out must cross: where it
     * fails after every round, every way through the loop is tried.
     */
    #[Test]
    #[DataProvider('provideLoopsWhoseExitNeedsTheLookaround')]
    public function test_a_loop_whose_exit_needs_the_lookaround_keeps_its_verdict(string $pattern, string $tail, RedosComplexity $complexity, RedosProof $proof): void
    {
        $counted = self::counted($pattern).'A';
        $short = PcreAttemptSteps::steps($counted, str_repeat('a', 6).$tail);
        $long = PcreAttemptSteps::steps($counted, str_repeat('a', 12).$tail);
        $engine = $long >= 16 * $short ? RedosComplexity::Exponential : RedosComplexity::Linear;
        $this->assertSame($complexity, $engine, \sprintf('Oracle: %s takes %d then %d steps on 6 then 12 "a" and %s.', $pattern, $short, $long, json_encode($tail)));
        if (RedosComplexity::Linear === $complexity) {
            $this->assertLessThan(5 * $short, 2 * $long, \sprintf('Oracle: %s is not linear.', $pattern));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame($proof, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        if (RedosProof::Proven === $proof) {
            $this->assertSame($complexity, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, tail: string, complexity: RedosComplexity, proof: RedosProof}>
     */
    public static function provideLoopsWhoseExitNeedsTheLookaround(): iterable
    {
        yield 'a lookahead after the loop' => ['pattern' => '/(?:a|a)*(?=b)/', 'tail' => '!', 'complexity' => RedosComplexity::Exponential, 'proof' => RedosProof::Proven];
        yield 'a lookahead after a loop holding one' => ['pattern' => '/(?:a|a(?!c))*(?=b)/', 'tail' => '!', 'complexity' => RedosComplexity::Exponential, 'proof' => RedosProof::Proven];
        yield 'a lookahead before and after the loop' => ['pattern' => '/(?!y)(?:a|a)*(?=b)/', 'tail' => '!', 'complexity' => RedosComplexity::Exponential, 'proof' => RedosProof::Proven];
        // The loop reads every "a" before it tries its way out, and the
        // lookahead holds there.
        yield 'a negative lookahead after the loop' => ['pattern' => '/(?:a|a)*(?!a)/', 'tail' => '!', 'complexity' => RedosComplexity::Linear, 'proof' => RedosProof::Heuristic];
    }

    /**
     * Exponential verdicts the engine does not bear out: a success is sure
     * after each character of the word pumped, past no lookaround or past
     * the one every way on crosses, and the attempt on the old witness is
     * linear (11, 17 then 29 steps on 6, 12 then 24 "c" for the first).
     */
    #[Test]
    #[DataProvider('provideWithdrawnExponentialVerdicts')]
    public function test_an_exponential_verdict_the_engine_does_not_bear_out_is_withdrawn(string $pattern, string $prefix, string $pump, string $suffix): void
    {
        $counted = self::counted($pattern).'A';
        $steps = [];
        foreach ([6, 12, 24] as $count) {
            $steps[] = PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, $count).$suffix);
        }

        $this->assertLessThan(5 * $steps[1], 2 * $steps[2], \sprintf('Oracle: %s takes %s steps on 6, 12 then 24 %s.', $pattern, implode(', ', $steps), json_encode($pump)));
        $this->assertLessThan(5 * $steps[0], 2 * $steps[1], \sprintf('Oracle: %s takes %s steps on 6, 12 then 24 %s.', $pattern, implode(', ', $steps), json_encode($pump)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string}>
     */
    public static function provideWithdrawnExponentialVerdicts(): iterable
    {
        yield 'two rounds at least, then a success sure' => ['pattern' => '/\w(?:\w+ |a(?![^b])|c+){2,}(?:b|)/', 'prefix' => '0a', 'pump' => 'c', 'suffix' => '!b'];
        yield 'a first round that needs a space ahead' => ['pattern' => '/^(?:c.?|\n|[^\n]+(?= ))+/', 'prefix' => '!', 'pump' => 'cc', 'suffix' => '!'];
    }

    /**
     * A success the end of the subject refuses is not read as sure: "^"
     * under m after a newline holds before a character only. The engine
     * fails there on the last newline alone and is linear, but the
     * heuristics decide.
     */
    #[Test]
    public function test_a_success_the_end_refuses_is_left_to_the_heuristics(): void
    {
        $pattern = '/(?!y)(?:\n|\n)*^/m';
        $counted = self::counted($pattern).'A';
        foreach (['', '!'] as $tail) {
            $short = PcreAttemptSteps::steps($counted, str_repeat("\n", 16).$tail);
            $long = PcreAttemptSteps::steps($counted, str_repeat("\n", 32).$tail);
            $this->assertLessThan(5 * $short, 2 * $long, \sprintf('Oracle: %s takes %d then %d steps on 16 then 32 newlines and %s.', $pattern, $short, $long, json_encode($tail)));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * The pattern run by the interpreter with its steps counted, no start
     * optimization answering for the attempt.
     */
    private static function counted(string $pattern): string
    {
        return PcreAttemptSteps::counted($pattern[0].'(*NO_START_OPT)'.substr($pattern, 1));
    }

    /**
     * The smallest backtrack limit under which preg_match() without
     * $matches finishes its search, the retry after an empty match
     * included.
     */
    private static function stepsWithoutMatches(string $pattern, string $subject): int
    {
        $low = 1;
        $high = self::MAX_STEPS;
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if (false === PcreAttemptSteps::searchUnderLimit($pattern, $subject, $middle)) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
