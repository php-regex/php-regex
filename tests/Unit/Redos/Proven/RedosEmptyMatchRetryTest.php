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
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\ProofOutcome;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\WitnessCall;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Without $matches, PHP retries an empty match where it found it, anchored
 * and refusing an empty match at its start (PCRE2_NOTEMPTY_ATSTART |
 * PCRE2_ANCHORED). The proof tries the attempt start that way too. A
 * witness through a lookahead the model leaves undecided is asked of the
 * engine as that retry runs it: "(?:[^b]|b(?!c)|a)*" reads "b", then
 * each "a" in two ways, but no path of its attempt fails, and on "b" and
 * a run of "a" the retry, which only ever follows an empty match, matches
 * them all as the first attempt does.
 *
 * Each row carries its engine fact, measured in the same test: the steps
 * of the attempt with $matches, and of the search without them, in the
 * interpreter, auto-possession and start optimizations off. PHP 8.4.28,
 * PCRE2 10.49: "(?:[^b]|b(?!c)|a)*" takes 43 then 75 steps on "b", 16
 * then 32 "a" and "!", either call; "(?:[^b]|b(?!c)|a)*$" takes 447 then
 * 28 671 on 6 then 12 "a" and "bc".
 */
final class RedosEmptyMatchRetryTest extends TestCase
{
    private const MAX_STEPS = 10_000_000;

    /**
     * @param list<string> $tails
     */
    #[Test]
    #[DataProvider('provideLoopsWhoseAttemptCannotFail')]
    public function test_a_loop_whose_attempt_cannot_fail_is_not_proven_superlinear(string $pattern, string $lead, string $unit, array $tails): void
    {
        $counted = self::counted($pattern);
        foreach ($tails as $tail) {
            $short = $lead.str_repeat($unit, 16).$tail;
            $long = $lead.str_repeat($unit, 32).$tail;
            $this->assertSame(1, preg_match($counted.'A', $long, $matches), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($long)));
            $this->assertGreaterThanOrEqual(\strlen($long) - \strlen($tail), \strlen($matches[0]), \sprintf('Oracle: the first attempt of %s reads the run of %s.', $pattern, json_encode($long)));
            $this->assertSame(1, PcreAttemptSteps::searchUnderLimit($counted, $long, self::MAX_STEPS), \sprintf('Oracle: %s matches %s without $matches.', $pattern, json_encode($long)));

            $with = [PcreAttemptSteps::steps($counted.'A', $short), PcreAttemptSteps::steps($counted.'A', $long)];
            $without = [self::stepsWithoutMatches($counted, $short), self::stepsWithoutMatches($counted, $long)];
            $this->assertLessThan(5 * $with[0], 2 * $with[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 %s.', $pattern, $with[0], $with[1], json_encode($unit)));
            $this->assertLessThan(5 * $without[0], 2 * $without[1], \sprintf('Oracle: %s takes %d then %d steps without $matches on 16 then 32 %s.', $pattern, $without[0], $without[1], json_encode($unit)));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse(
            RedosProof::Proven === $analysis->proof && RedosComplexity::Linear !== $analysis->complexity,
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, unit: string, tails: list<string>}>
     */
    public static function provideLoopsWhoseAttemptCannotFail(): iterable
    {
        $tails = ['!', ''];

        yield 'a negative lookahead after one branch' => ['pattern' => '/(?:[^b]|b(?!c)|a)*/', 'lead' => 'b', 'unit' => 'a', 'tails' => $tails];
        yield 'a carriage return not before a newline' => ['pattern' => '/(?:\r(?!\n)|a|a)*/', 'lead' => "\r", 'unit' => 'a', 'tails' => $tails];
        // The parameter of a docblock tag, from the corpus: the run of
        // spaces is read once, after the name.
        yield 'a negative lookahead in a loop before optional parts' => ['pattern' => '/((?:(?![$.]|&(?=\$)).)*)(?:((?:\.\.\.)?(?:\$|&)[^\s]+)(?:(\s+)(.*))?)?/', 'lead' => '!$!', 'unit' => ' ', 'tails' => $tails];
    }

    /**
     * The same loops before an item that fails after the run: every way
     * through the loop is tried, and the exponential verdict stands, its
     * witness replayed by the engine.
     */
    #[Test]
    #[DataProvider('provideLoopsBeforeAnItemThatFails')]
    public function test_the_same_loop_before_an_item_that_fails_stays_exponential(string $pattern, string $unit, string $tail): void
    {
        $counted = self::counted($pattern).'A';
        $short = PcreAttemptSteps::steps($counted, str_repeat($unit, 6).$tail);
        $long = PcreAttemptSteps::steps($counted, str_repeat($unit, 12).$tail);
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps on 6 then 12 %s and %s.', $pattern, $short, $long, json_encode($unit), json_encode($tail)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');

        $confirmed = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$confirmed->proof, $confirmed->complexity], $pattern.' is "'.$confirmed->headline().'" when confirmed.');
        $this->assertTrue($confirmed->replayed, \sprintf('%s: the witness %s does not reproduce.', $pattern, $confirmed->witness?->render() ?? 'none'));
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string, tail: string}>
     */
    public static function provideLoopsBeforeAnItemThatFails(): iterable
    {
        yield 'the end, a lookahead in one branch' => ['pattern' => '/(?:[^b]|b(?!c)|a)*$/', 'unit' => 'a', 'tail' => 'bc'];
        yield 'a letter, a lookahead in one branch' => ['pattern' => '/(?:[^b]|b(?!c)|a)*x/', 'unit' => 'a', 'tail' => '!'];
        yield 'the very end, a lookahead in one branch' => ['pattern' => '/(?:[^b]|b(?!c)|a)*\z/', 'unit' => 'a', 'tail' => 'bc'];
        yield 'the end, a carriage return not before a newline' => ['pattern' => '/(?:\r(?!\n)|a|a)*$/', 'unit' => 'a', 'tail' => '!'];
        yield 'a letter, a carriage return not before a newline' => ['pattern' => '/(?:\r(?!\n)|a|a)*x/', 'unit' => 'a', 'tail' => '!'];
        yield 'the very end, a carriage return not before a newline' => ['pattern' => '/(?:\r(?!\n)|a|a)*\z/', 'unit' => 'a', 'tail' => '!'];
    }

    /**
     * The first attempt settles on the empty match at once, and the retry
     * refuses it: only the call without $matches pays for the loop, every
     * way through it, where a lookahead decides nothing on the way.
     */
    #[Test]
    #[DataProvider('provideRetriesThatFail')]
    public function test_a_retry_through_a_lookahead_that_fails_stays_exponential(string $pattern): void
    {
        $counted = self::counted($pattern);
        $with = PcreAttemptSteps::steps($counted.'A', str_repeat('a', 12).'!');
        $short = self::stepsWithoutMatches($counted, str_repeat('a', 6).'!');
        $long = self::stepsWithoutMatches($counted, str_repeat('a', 12).'!');
        $this->assertLessThan(16, $with, \sprintf('Oracle: %s settles on the empty match in %d steps with $matches.', $pattern, $with));
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps without $matches on 6 then 12 "a" and "!".', $pattern, $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(WitnessCall::WithoutMatches, $analysis->witness?->call, $pattern);

        $confirmed = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertTrue($confirmed->replayed, \sprintf('%s: the witness %s does not reproduce.', $pattern, $confirmed->witness?->render() ?? 'none'));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRetriesThatFail(): iterable
    {
        yield 'a lookahead in one branch of the loop' => ['pattern' => '/(?:|(?:a|a(?=a)|a)*$)/'];
        yield 'a lookahead in one branch, under a lazy optional group' => ['pattern' => '/(?:(?:a|a(?=a)|a)*$)??/'];
        yield 'a negative lookahead after the loop' => ['pattern' => '/(?:|(?:a|a)*(?!a)$)/'];
        yield 'a lookahead after the loop' => ['pattern' => '/(?:|(?:a|a)*(?=b)b$)/'];
    }

    /**
     * The engine is asked whether the retry gets to where the run starts in
     * the loop, past the lookahead before it. Where the run starts with the
     * retry, the retry would refuse the empty match that question ends at
     * once: the question reads the run before it ends the match, the retry
     * gets there past the empty branch, and the witness the model built,
     * the run from the start, stays.
     */
    #[Test]
    public function test_a_retry_whose_run_starts_with_it_keeps_its_witness(): void
    {
        $pattern = '/(?:|(?=a)(?:a|a)*$)/';
        $counted = self::counted($pattern);
        $short = self::stepsWithoutMatches($counted, str_repeat('aa', 3).'!');
        $long = self::stepsWithoutMatches($counted, str_repeat('aa', 6).'!');
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps without $matches on 3 then 6 "aa" and "!".', $pattern, $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame('"aa" x n . "!"', $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithoutMatches, $analysis->witness->call, $pattern);
    }

    /**
     * The retry stops at a lookahead before the loop, which fails on the
     * run: the loop is never tried, however many ways it reads the run.
     */
    #[Test]
    #[DataProvider('provideRetriesALookaheadStops')]
    public function test_a_retry_a_lookahead_stops_before_the_loop_is_not_proven_superlinear(string $pattern, string $unit): void
    {
        $counted = self::counted($pattern);
        $short = self::stepsWithoutMatches($counted, str_repeat($unit, 16).'!');
        $long = self::stepsWithoutMatches($counted, str_repeat($unit, 32).'!');
        $this->assertLessThan(5 * $short, 2 * $long, \sprintf('Oracle: %s takes %d then %d steps without $matches on 16 then 32 %s and "!".', $pattern, $short, $long, json_encode($unit)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse(
            RedosProof::Proven === $analysis->proof && RedosComplexity::Linear !== $analysis->complexity,
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string}>
     */
    public static function provideRetriesALookaheadStops(): iterable
    {
        yield 'a lookahead before the loop' => ['pattern' => '/(?:|(?=b)(?:a|a)*$)/', 'unit' => 'aa'];
        yield 'a negative lookahead before the loop' => ['pattern' => '/(?:|(?!a)(?:a|a)*$)/', 'unit' => 'aa'];
    }

    /**
     * The retry follows the first match of the search, and the call returns
     * after it: a witness whose retry starts after a character holds only
     * where every attempt before it fails. Here the search matches empty at
     * the subject's start, before the run is reached.
     */
    #[Test]
    #[DataProvider('provideRetriesAfterAnEarlierMatch')]
    public function test_a_retry_after_an_earlier_match_is_not_proven_superlinear(string $pattern, string $lead, string $unit, string $tail): void
    {
        $counted = self::counted($pattern);
        $short = $lead.str_repeat($unit, 16).$tail;
        $long = $lead.str_repeat($unit, 32).$tail;
        $this->assertSame(1, preg_match($counted, $long, $matches, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($long)));
        $this->assertSame(['', 0], $matches[0], \sprintf('Oracle: the first match of %s in %s is empty, at the start.', $pattern, json_encode($long)));
        $steps = [self::stepsWithoutMatches($counted, $short), self::stepsWithoutMatches($counted, $long)];
        $this->assertLessThan(5 * $steps[0], 2 * $steps[1], \sprintf('Oracle: %s takes %d then %d steps without $matches on 16 then 32 %s.', $pattern, $steps[0], $steps[1], json_encode($unit)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse(
            RedosProof::Proven === $analysis->proof && RedosComplexity::Linear !== $analysis->complexity,
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, unit: string, tail: string}>
     */
    public static function provideRetriesAfterAnEarlierMatch(): iterable
    {
        yield 'a lookbehind beside the empty branch' => ['pattern' => '/(?:|(?<=!)(?:a|a)*$)/', 'lead' => '!', 'unit' => 'aa', 'tail' => '!'];
        yield 'a lookbehind under a lazy optional group' => ['pattern' => '/(?:(?<=a)(?:a|a)*$)??/', 'lead' => 'a', 'unit' => 'aa', 'tail' => '!'];
        yield 'a lookbehind in a loop beside an empty branch' => ['pattern' => '/(?=a)(?:|(?:b*|(?<=a)a){1,}c)/', 'lead' => 'aa', 'unit' => 'b', 'tail' => '!c'];
        yield 'a word boundary refused beside the empty branch' => ['pattern' => '/(?:|\B(?:a|a)*$)/', 'lead' => '0', 'unit' => 'aa', 'tail' => '!'];
    }

    /**
     * Where every attempt before the run fails, the search reaches it: its
     * first match is the empty one there, and the retry pays for the loop.
     */
    #[Test]
    #[DataProvider('provideRetriesWhereTheFirstMatchIs')]
    public function test_a_retry_where_the_first_match_is_stays_exponential(string $pattern, string $lead): void
    {
        $counted = self::counted($pattern);
        $subject = $lead.str_repeat('a', 12).'!';
        $this->assertSame(1, preg_match($counted, $subject, $matches, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($subject)));
        $this->assertSame(['', \strlen($lead)], $matches[0], \sprintf('Oracle: the first match of %s in %s is empty, after %s.', $pattern, json_encode($subject), json_encode($lead)));
        $short = self::stepsWithoutMatches($counted, $lead.str_repeat('a', 6).'!');
        $long = self::stepsWithoutMatches($counted, $subject);
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps without $matches on 6 then 12 "a" and "!".', $pattern, $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(WitnessCall::WithoutMatches, $analysis->witness?->call, $pattern);

        $confirmed = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertTrue($confirmed->replayed, \sprintf('%s: the witness %s does not reproduce.', $pattern, $confirmed->witness?->render() ?? 'none'));
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string}>
     */
    public static function provideRetriesWhereTheFirstMatchIs(): iterable
    {
        yield 'a lookbehind before the empty branch' => ['pattern' => '/(?<=!)(?:|(?:a|a)*$)/', 'lead' => '!'];
        yield 'a lookbehind of a letter before the empty branch' => ['pattern' => '/(?<=a)(?:|(?:a|a)*$)/', 'lead' => 'a'];
        yield 'a word boundary refused before the empty branch' => ['pattern' => '/\B(?:|(?:a|a)*$)/', 'lead' => '0'];
        yield 'a lookbehind of two characters before the empty branch' => ['pattern' => '/(?<=!!)(?:|(?:a|a)*$)/', 'lead' => '!!'];
        yield 'a lookbehind of two characters of two bytes before the empty branch' => ['pattern' => '/(?<=éé)(?:|(?:a|a)*$)/u', 'lead' => 'éé'];
        // The loop reads a character before its run starts: the engine is
        // asked whether the retry, refusing the empty match, gets there.
        yield 'a lookbehind before the empty branch and a loop read twice at least' => ['pattern' => '/(?<=!!)(?:|(?:a|[ab]){2,}\Z)/', 'lead' => '!!'];
    }

    /**
     * Without the pattern, the engine cannot be asked: a retry after a
     * character is no witness, which an attempt after one, the first of the
     * search there, stays.
     */
    #[Test]
    public function test_unasked_a_retry_after_a_character_is_no_witness(): void
    {
        $pattern = '/(?:|\B(?:a|a)*$)/';
        $subject = '0'.str_repeat('a', 16).'!';
        $this->assertSame(1, preg_match(self::counted($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($subject)));
        $this->assertSame(['', 0], $matches[0], \sprintf('Oracle: the first match of %s in %s is empty, at the start.', $pattern, json_encode($subject)));

        $outcome = self::proveUnasked($pattern);
        $this->assertNull($outcome->result, $pattern);
        $this->assertInstanceOf(ModelLimitException::class, $outcome->limit, $pattern);
    }

    #[Test]
    public function test_unasked_an_attempt_after_a_character_stays_a_witness(): void
    {
        $pattern = '/\B(?:a|a)*$/';
        $counted = self::counted($pattern);
        $this->assertSame(0, preg_match($counted.'A', '0'.str_repeat('a', 12).'!'), \sprintf('Oracle: %s fails at the start of "0" . "a" x 12 . "!".', $pattern));
        $short = PcreAttemptSteps::steps($counted, '0'.str_repeat('a', 6).'!');
        $long = PcreAttemptSteps::steps($counted, '0'.str_repeat('a', 12).'!');
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps with $matches on 6 then 12 "a" after "0".', $pattern, $short, $long));

        $result = self::proveUnasked($pattern)->result;
        $this->assertSame(RedosComplexity::Exponential, $result?->complexity, $pattern);
        $this->assertSame('0', $result->prefix, $pattern);
        $this->assertFalse($result->withoutMatches, $pattern);
    }

    /**
     * The proof of the pattern's tree alone, the pattern itself not given.
     */
    private static function proveUnasked(string $pattern): ProofOutcome
    {
        $options = new RedosOptions();

        return (new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff))->prove(RegexParser::create()->parse($pattern));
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
