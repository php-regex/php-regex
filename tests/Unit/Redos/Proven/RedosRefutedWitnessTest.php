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
 * A proven exponential verdict comes with a witness the engine, as PHP
 * runs the pattern, does blow up on. Where the search never gets to the
 * attempt the model read, the witness is refuted, and the claim goes back
 * to the heuristics: never to a proof of any class.
 *
 * Each row carries its engine fact, measured in the same test: the steps
 * of the pinned attempt the model read, and of the search as preg_match()
 * runs it, with and without $matches, in the interpreter, auto-possession
 * and start optimizations off. PHP 8.4.28, PCRE2 10.49:
 * "(?:\B(?:a|a)*$|b?)" on "0", 32 "a" and "!" matches empty at the start
 * in 3 steps, where its attempt after the "0" takes 257 steps on 6 "a"
 * and 16,385 on 12.
 */
final class RedosRefutedWitnessTest extends TestCase
{
    private const MAX_STEPS = 10_000_000;

    /**
     * The attempt the model read starts after a character, and the search
     * gets there only where the attempt at that character fails. Here it
     * matches, by a later branch that never reads the run, and the call
     * returns: the loop is never tried.
     *
     * @param array{int, int, int} $growth the pumps of two runs of the attempt after the lead, and
     *                                     how many times the steps of the first the second takes
     */
    #[Test]
    #[DataProvider('provideAttemptsAfterAnEarlierMatch')]
    public function test_an_attempt_after_an_earlier_match_is_not_proven_superlinear(string $pattern, string $lead, string $unit, string $tail, string $first, array $growth): void
    {
        $counted = self::counted($pattern);
        $offset = \strlen($lead);
        [$few, $more, $factor] = $growth;
        $steps = [
            PcreAttemptSteps::steps($counted.'A', $lead.str_repeat($unit, $few).$tail, $offset),
            PcreAttemptSteps::steps($counted.'A', $lead.str_repeat($unit, $more).$tail, $offset),
        ];
        $this->assertGreaterThanOrEqual($factor * $steps[0], $steps[1], \sprintf('Oracle: the attempt of %s after %s takes %d then %d steps on %d then %d %s.', $pattern, json_encode($lead), $steps[0], $steps[1], $few, $more, json_encode($unit)));

        $short = $lead.str_repeat($unit, 16).$tail;
        $long = $lead.str_repeat($unit, 32).$tail;
        $this->assertSame(1, preg_match($counted, $long, $matches, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($long)));
        $this->assertSame([$first, 0], $matches[0], \sprintf('Oracle: the first match of %s in %s is %s, at the start.', $pattern, json_encode($long), json_encode($first)));

        $with = [self::searchSteps($counted, $short, true), self::searchSteps($counted, $long, true)];
        $without = [self::searchSteps($counted, $short, false), self::searchSteps($counted, $long, false)];
        $this->assertLessThan(5 * $with[0], 2 * $with[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 %s.', $pattern, $with[0], $with[1], json_encode($unit)));
        $this->assertLessThan(5 * $without[0], 2 * $without[1], \sprintf('Oracle: %s takes %d then %d steps without $matches on 16 then 32 %s.', $pattern, $without[0], $without[1], json_encode($unit)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(
            RedosProof::Proven,
            $analysis->proof,
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, unit: string, tail: string, first: string, growth: array{int, int, int}}>
     */
    public static function provideAttemptsAfterAnEarlierMatch(): iterable
    {
        // The steps double with each "a": 257 on 6, 16,385 on 12.
        $doubling = [3, 6, 16];
        // The steps grow as the square of the run: 123 on 16, 499 on 32.
        $squaring = [16, 32, 3];

        yield 'a word boundary refused, beside an optional letter' => ['pattern' => '/(?:\B(?:a|a)*$|b?)/', 'lead' => '0', 'unit' => 'aa', 'tail' => '!', 'first' => '', 'growth' => $doubling];
        yield 'a word boundary refused, beside a run of letters' => ['pattern' => '/(?:\B(?:a|a)+$|b*)/', 'lead' => '0', 'unit' => 'aa', 'tail' => '!', 'first' => '', 'growth' => $doubling];
        yield 'a word boundary refused, beside any character' => ['pattern' => '/(?:\B(?:a|a)*$|.)/', 'lead' => '0', 'unit' => 'aa', 'tail' => '!', 'first' => '0', 'growth' => $doubling];
        yield 'a lookbehind, beside the character it asks for' => ['pattern' => '/(?:(?<=!)(?:a|a)*$|!)/', 'lead' => '!', 'unit' => 'aa', 'tail' => '!', 'first' => '!', 'growth' => $doubling];
        yield 'a lookbehind of a digit, beside a digit' => ['pattern' => '/(?:(?<=\d)(?:a|a)+$|\d)/', 'lead' => '0', 'unit' => 'aa', 'tail' => '!', 'first' => '0', 'growth' => $doubling];
        yield 'two runs after a word boundary refused, beside any character' => ['pattern' => '/(?:\B\w+\w+!|.)/', 'lead' => '0', 'unit' => '0', 'tail' => '', 'first' => '0', 'growth' => $squaring];
        yield 'two runs after a word boundary refused, beside an optional letter' => ['pattern' => '/(?:\Ba+a+!|b?)/', 'lead' => '0', 'unit' => 'a', 'tail' => '', 'first' => '', 'growth' => $squaring];
        yield 'two runs after a lookbehind, beside the character it asks for' => ['pattern' => '/(?:(?<=x)a+a+!|x)/', 'lead' => 'x', 'unit' => 'a', 'tail' => '"!', 'first' => 'x', 'growth' => $squaring];
    }

    /**
     * Where the attempt at the character before fails, the search reaches
     * the one after it, the first that reads the run: the verdict stands,
     * its witness replayed by the engine.
     */
    #[Test]
    #[DataProvider('provideAttemptsAfterACharacterTheSearchReaches')]
    public function test_an_attempt_after_a_character_the_search_reaches_stays_exponential(string $pattern, string $witness, string $lead, string $unit, string $tail): void
    {
        $counted = self::counted($pattern);
        $this->assertSame(0, preg_match($counted.'A', $lead.str_repeat($unit, 6).$tail), \sprintf('Oracle: the attempt of %s at the start of %s fails.', $pattern, json_encode($lead.str_repeat($unit, 6).$tail)));
        $short = self::searchSteps($counted, $lead.str_repeat($unit, 3).$tail, true);
        $long = self::searchSteps($counted, $lead.str_repeat($unit, 6).$tail, true);
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps with $matches on 3 then 6 %s after %s.', $pattern, $short, $long, json_encode($unit), json_encode($lead)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithMatches, $analysis->witness->call, $pattern);

        $confirmed = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertTrue($confirmed->replayed, \sprintf('%s: the witness %s does not reproduce.', $pattern, $confirmed->witness?->render() ?? 'none'));
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, lead: string, unit: string, tail: string}>
     */
    public static function provideAttemptsAfterACharacterTheSearchReaches(): iterable
    {
        yield 'a word boundary refused' => ['pattern' => '/\B(?:a|a)*$/', 'witness' => '"0" . "aa" x n . "!"', 'lead' => '0', 'unit' => 'aa', 'tail' => '!'];
        yield 'a lookbehind' => ['pattern' => '/(?<=!)(?:a|a)*$/', 'witness' => '"!" . "aa" x n . "!"', 'lead' => '!', 'unit' => 'aa', 'tail' => '!'];
        yield 'a word boundary refused, beside a letter the subject does not start with' => ['pattern' => '/(?:\B(?:a|a)*$|b)/', 'witness' => '"0" . "aa" x n . "!b"', 'lead' => '0', 'unit' => 'aa', 'tail' => '!b'];
        yield 'a lookbehind, beside a letter the subject does not start with' => ['pattern' => '/(?:(?<=!)(?:a|a)*$|b)/', 'witness' => '"!" . "aa" x n . "!b"', 'lead' => '!', 'unit' => 'aa', 'tail' => '!b'];
        // The engine is asked whether the attempt gets to the loop on the
        // witness, written as code points under "u".
        yield 'a lookbehind of a letter past ASCII' => ['pattern' => '/(?<=é)(?:é|é)*$/u', 'witness' => '"\u{E9}" . "\u{E9}\u{E9}" x n . "!"', 'lead' => 'é', 'unit' => 'éé', 'tail' => '!'];
        // The engine is asked with the group between two quotes: written
        // inside one, it would be read as characters.
        yield 'a lookbehind before a loop of quoted letters' => ['pattern' => '/(?<=!)(?:\Qa\E|\Qa\E)*$/', 'witness' => '"!" . "aa" x n . "!"', 'lead' => '!', 'unit' => 'aa', 'tail' => '!'];
        // The brace of "\x{61}" would close the pattern: the engine is asked
        // with the pattern between a delimiter its body does not hold.
        yield 'a lookbehind, the pattern between braces' => ['pattern' => '}(?<=!)(?:a|a)*$}', 'witness' => '"!" . "aa" x n . "!"', 'lead' => '!', 'unit' => 'aa', 'tail' => '!'];
    }

    /**
     * The same where the attempt reads two runs one after the other: the
     * search pays the square of the run from the character after the lead.
     */
    #[Test]
    #[DataProvider('provideQuadraticAttemptsAfterACharacterTheSearchReaches')]
    public function test_an_attempt_after_a_character_the_search_reaches_stays_polynomial(string $pattern, string $witness, string $lead, string $unit, string $tail): void
    {
        $counted = self::counted($pattern);
        $this->assertSame(0, preg_match($counted.'A', $lead.str_repeat($unit, 32).$tail), \sprintf('Oracle: the attempt of %s at the start of %s fails.', $pattern, json_encode($lead.str_repeat($unit, 32).$tail)));
        $short = self::searchSteps($counted, $lead.str_repeat($unit, 16).$tail, true);
        $long = self::searchSteps($counted, $lead.str_repeat($unit, 32).$tail, true);
        $this->assertGreaterThanOrEqual(3 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 %s after %s.', $pattern, $short, $long, json_encode($unit), json_encode($lead)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2], [$analysis->proof, $analysis->complexity, $analysis->degree], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithMatches, $analysis->witness->call, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, lead: string, unit: string, tail: string}>
     */
    public static function provideQuadraticAttemptsAfterACharacterTheSearchReaches(): iterable
    {
        yield 'a word boundary refused' => ['pattern' => '/\Ba+a+!/', 'witness' => '"0" . "a" x n . "\"!"', 'lead' => '0', 'unit' => 'a', 'tail' => '"!'];
        yield 'a lookbehind' => ['pattern' => '/(?<=x)a+a+!/', 'witness' => '"x" . "a" x n . "\"!"', 'lead' => 'x', 'unit' => 'a', 'tail' => '"!'];
        // What the pattern accepts after the run is the end of the subject:
        // the match that shows the lookbehind held ends where the run does.
        yield 'a lookbehind, the run up to the end' => ['pattern' => '/(?<=x)a+a+$/', 'witness' => '"x" . "a" x n . "!"', 'lead' => 'x', 'unit' => 'a', 'tail' => '!'];
    }

    /**
     * The way to the loop crosses a lookaround, which must hold for the
     * attempt to get there. Here the attempt leaves that way untried: it
     * matches by another one, without reading the run, wherever the
     * witness stands.
     *
     * @param list<array{string, string, string}> $subjects what leads the run, its unit and what follows it
     */
    #[Test]
    #[DataProvider('provideWaysToTheLoopTheAttemptLeaves')]
    public function test_a_way_to_the_loop_the_attempt_leaves_is_not_proven_superlinear(string $pattern, array $subjects): void
    {
        $counted = self::counted($pattern);
        foreach ($subjects as [$lead, $unit, $tail]) {
            $short = $lead.str_repeat($unit, 16).$tail;
            $long = $lead.str_repeat($unit, 32).$tail;
            $this->assertSame(1, preg_match($counted, $long, $matches, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($long)));
            $this->assertLessThanOrEqual(\strlen($lead.$unit), $matches[0][1] + \strlen($matches[0][0]), \sprintf('Oracle: the first match of %s in %s ends before the run does.', $pattern, json_encode($long)));

            $with = [self::searchSteps($counted, $short, true), self::searchSteps($counted, $long, true)];
            $without = [self::searchSteps($counted, $short, false), self::searchSteps($counted, $long, false)];
            $this->assertLessThan(5 * $with[0], 2 * $with[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 %s after %s.', $pattern, $with[0], $with[1], json_encode($unit), json_encode($lead)));
            $this->assertLessThan(5 * $without[0], 2 * $without[1], \sprintf('Oracle: %s takes %d then %d steps without $matches on 16 then 32 %s after %s.', $pattern, $without[0], $without[1], json_encode($unit), json_encode($lead)));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(
            RedosProof::Proven,
            $analysis->proof,
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<array{string, string, string}>}>
     */
    public static function provideWaysToTheLoopTheAttemptLeaves(): iterable
    {
        yield 'a lookbehind under an optional group' => ['pattern' => '/(?:(?<=a)(?:a|a)*$)?/', 'subjects' => [['', 'aa', '!'], ['a', 'aa', '!']]];
        yield 'a lookbehind beside an optional letter' => ['pattern' => '/(?:(?<=!)(?:a|a)*$|b?)/', 'subjects' => [['', 'aa', '!'], ['!', 'aa', '!']]];
        yield 'a lookahead under an optional group' => ['pattern' => '/(?:(?=b)(?:a|a)*$)?/', 'subjects' => [['', 'aa', '!'], ['', 'aa', 'b']]];
        yield 'two runs after a lookbehind, under an optional group' => ['pattern' => '/(?:(?<=x)a+a+!)?/', 'subjects' => [['', 'a', ''], ['x', 'a', '']]];
        yield 'two runs after a lookbehind, beside an optional letter' => ['pattern' => '/(?:(?<=!)a+a+!|b?)/', 'subjects' => [['', 'a', ''], ['!', 'a', '']]];
        yield 'two runs to the end after a lookbehind, under an optional group' => ['pattern' => '/(?:(?<=a)a*a*$)?/', 'subjects' => [['', 'a', '!']]];
        yield 'two runs after a lookbehind, beside the character it asks for' => ['pattern' => '/(?:(?<=x)\w+\w+!|x)/', 'subjects' => [['', 'x', '"!']]];
        // The lookahead fails on the "!", and the empty branch ends the match
        // where the run starts: no arrival at the loop.
        yield 'a lookahead beside an empty branch, after a letter' => ['pattern' => '/x(?:(?=a*$)(?:a|a)*$|)/', 'subjects' => [['x', 'aa', '!']]];
        // The same at the start of the subject: the retry after the empty
        // match refuses it, and fails at once on the lookahead.
        yield 'a lookahead beside an empty branch' => ['pattern' => '/(?:(?=a*$)(?:a|a)*$|)/', 'subjects' => [['', 'aa', '!']]];
    }

    /**
     * The way to the loop crosses a lookaround, and another way reads the
     * run: the attempt matches up to the end of two pumps, past it, without
     * the lookarounds on the way to the loop ever holding. Here no subject
     * makes the search blow up, with or without $matches: the lookbehind
     * holds only after a character the attempt at the start of the subject
     * matches on, the run of the other way included.
     *
     * @param list<array{string, string, string}> $subjects what leads the run, its unit and what follows it
     */
    #[Test]
    #[DataProvider('provideRunsAnotherWayReads')]
    public function test_a_run_another_way_reads_is_not_proven_superlinear(string $pattern, array $subjects): void
    {
        $counted = self::counted($pattern);
        foreach ($subjects as [$lead, $unit, $tail]) {
            $short = $lead.str_repeat($unit, 16).$tail;
            $long = $lead.str_repeat($unit, 32).$tail;
            $with = [self::searchSteps($counted, $short, true), self::searchSteps($counted, $long, true)];
            $without = [self::searchSteps($counted, $short, false), self::searchSteps($counted, $long, false)];
            $this->assertLessThan(5 * $with[0], 2 * $with[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 %s after %s.', $pattern, $with[0], $with[1], json_encode($unit), json_encode($lead)));
            $this->assertLessThan(5 * $without[0], 2 * $without[1], \sprintf('Oracle: %s takes %d then %d steps without $matches on 16 then 32 %s after %s.', $pattern, $without[0], $without[1], json_encode($unit), json_encode($lead)));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(
            RedosProof::Proven,
            $analysis->proof,
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<array{string, string, string}>}>
     */
    public static function provideRunsAnotherWayReads(): iterable
    {
        yield 'a lookbehind in a branch beside a run of the same letters' => ['pattern' => '/(?:(?<=!!)(?:\w|a)+$|a*)/m', 'subjects' => [['', 'aa', '!'], ['!!', 'aa', '!']]];
        yield 'a lookbehind in an optional group before a run of the same letters' => ['pattern' => '/(?:(?<=!!)(?:\w|a)+c)?a*/', 'subjects' => [['', 'aa', ''], ['!!', 'aa', '']]];
        yield 'a lookbehind of a newline in a branch beside a run of the same letters' => ['pattern' => '/(?:(?<=\n)(?:a|aa){0,}\!|a*)/x', 'subjects' => [['', 'aaa', ''], ["\n", 'aaa', '']]];
        // The engine is asked with the pattern between a delimiter the group
        // it writes before the loop does not hold.
        yield 'a lookbehind in a branch beside a run of the same letters, between colons' => ['pattern' => ':((?<=!!)(\w|a)+$|a*):m', 'subjects' => [['', 'aa', '!'], ['!!', 'aa', '!']]];
        yield 'a lookbehind in a branch beside a run of the same letters, between closing braces' => ['pattern' => '}(?:(?<=!!)(?:\w|a)+$|a*)}m', 'subjects' => [['', 'aa', '!'], ['!!', 'aa', '!']]];
        // Quoted text is what it reads as: the engine is asked with the group
        // outside the quotes, wherever they stand and where the last one is
        // left open.
        yield 'a quoted lookbehind in a branch beside a run of the same letters' => ['pattern' => '/(?:(?<=\Q!!\E)(?:\w|a)+$|a*)/m', 'subjects' => [['', 'aa', '!'], ['!!', 'aa', '!']]];
        yield 'a lookahead of a letter no run holds' => ['pattern' => '/(?:(?=b)(?:a|a)+$|a*)/', 'subjects' => [['', 'aa', '!'], ['b', 'aa', '!'], ['', 'aa', 'b']]];
        yield 'a quoted lookahead of a letter no run holds' => ['pattern' => '/(?:(?=\Qb\E)(?:a|a)+$|a*)/', 'subjects' => [['', 'aa', '!'], ['b', 'aa', '!'], ['', 'aa', 'b']]];
        yield 'a lookahead of a letter no run holds, before quoted letters' => ['pattern' => '/(?:(?=b)(?:\Qa\E|\Qa\E)+$|a*)/', 'subjects' => [['', 'aa', '!'], ['b', 'aa', '!'], ['', 'aa', 'b']]];
        yield 'a lookahead of a letter no run holds, a quote left open at the end' => ['pattern' => '/(?:(?=b)(?:a|a)+$|a*)\Q/', 'subjects' => [['', 'aa', '!'], ['b', 'aa', '!'], ['', 'aa', 'b']]];
        // Two runs one after the other, whose attempt never gets to the
        // first: no subject makes it pay the square of the run.
        yield 'two runs after a lookahead of a letter they do not hold' => ['pattern' => '/(?:(?=b)a*a*x|a*)/', 'subjects' => [['', 'a', ''], ['b', 'a', ''], ['', 'a', 'x'], ['', 'a', 'b']]];
        yield 'two runs after a lookahead of a letter they do not hold, at the start' => ['pattern' => '/^(?:(?=b)a*a*x|a*)/', 'subjects' => [['', 'a', ''], ['b', 'a', ''], ['', 'a', 'x'], ['', 'a', 'b']]];
        yield 'two runs after a quoted lookahead of a letter they do not hold' => ['pattern' => '/^(?:(?=\Qb\E)a*a*x|a*)/', 'subjects' => [['', 'a', ''], ['b', 'a', ''], ['', 'a', 'x'], ['', 'a', 'b']]];
        yield 'two runs after a lookbehind of another letter than the one before' => ['pattern' => '/x(?:(?<=\!)a*a*x|a*)/', 'subjects' => [['x', 'a', ''], ['!x', 'a', ''], ['x!', 'a', ''], ['x', 'a', 'x']]];
        yield 'three runs after a lookahead of the letter that follows a quoted one' => ['pattern' => '/^(?:(?=b)\Qab\E*b*b*x|[ab]*)/', 'subjects' => [['a', 'b', ''], ['', 'b', ''], ['', 'a', ''], ['b', 'a', '']]];
    }

    /**
     * The third branch eats the line with a possessive run before its loop
     * reads a character, so the attempt never gets to that loop; the second
     * branch reads the digits of the run, and the attempt matches up to the
     * end of two pumps through it. The witness the model built takes linear
     * steps (271 then 463 on 16 then 32 pumps), and the search after "xx"
     * quadratic ones (11,354 then 34,618): no subject makes the loop
     * exponential.
     */
    #[Test]
    public function test_a_loop_the_attempt_never_gets_to_is_not_proven_exponential(): void
    {
        $pattern = '/(?|(?:\s*?(?!x{0,2}b{1,})(?:[[:alpha:]]\d*|\S*\w??\W++)?|(?>\sa{2,})+?x*(?:x)*?){1,}\b|(\W*){0,}[[:xdigit:]]{1,}+|(?:.+(?!\w{1,}+\w)){1,}+((?:[^b]{2,}?|[ab]?+\d{2,}?){2,}(?<=\w)))?x{2,2}+/ux';
        $counted = self::counted($pattern);
        foreach (['000', 'xx000'] as $lead) {
            $steps = [self::searchSteps($counted, $lead.str_repeat('0000', 16).'!x', true), self::searchSteps($counted, $lead.str_repeat('0000', 32).'!x', true)];
            $this->assertLessThan(4 * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps on %s, 16 then 32 "0000" and "!x".', $pattern, $steps[0], $steps[1], json_encode($lead)));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(
            [RedosProof::Proven, RedosComplexity::Exponential],
            [$analysis->proof, $analysis->complexity],
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * PHP gives up on an attempt that exhausts the limits it sets by
     * default, and an attempt it gives up on before the loop never gets
     * there. On two pumps of 20 "a" and a "!", the first lookahead fails
     * after each way through the six runs, 2,443,520 steps, past the
     * 1,000,000 PHP allows: the loop after it is never read. The second
     * lookahead leaves the loop only runs of tens up to the end, which it
     * matches at once.
     */
    #[Test]
    public function test_a_loop_php_gives_up_before_is_not_proven_exponential(): void
    {
        $pattern = '/(?=a*a*a*a*a*a*(?:$|b))(?=(?:a{10})*$)(?:a{10}|a{10})*$/';
        $subject = str_repeat('a', 40).'!';
        $previous = ['pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'), 'pcre.recursion_limit' => ini_get('pcre.recursion_limit')];

        try {
            ini_set('pcre.backtrack_limit', '1000000');
            ini_set('pcre.recursion_limit', '100000');
            $engine = [@preg_match($pattern, $subject), preg_last_error()];
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous['pcre.backtrack_limit'] ? '1000000' : $previous['pcre.backtrack_limit']);
            ini_set('pcre.recursion_limit', false === $previous['pcre.recursion_limit'] ? '100000' : $previous['pcre.recursion_limit']);
        }

        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], $engine, \sprintf('Oracle: PHP gives up on %s under its default limits.', json_encode($subject)));
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit('/(*NO_JIT)(*NO_START_OPT)(?=a*a*a*a*a*a*(?:$|b))(?=(?:a{10})*$)(*ACCEPT)(?:a{10}|a{10})*$/A', $subject, 10_000_000), 'Oracle: past those limits, the attempt at the start never gets to the loop.');
        $counted = self::counted($pattern);
        foreach (['', 'a', 'b'] as $tail) {
            $steps = [self::searchSteps($counted, str_repeat('a', 40).$tail, true), self::searchSteps($counted, str_repeat('a', 80).$tail, true)];
            $this->assertLessThan(3 * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps on 40 then 80 "a" and %s.', $pattern, $steps[0], $steps[1], json_encode($tail)));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(
            [RedosProof::Proven, RedosComplexity::Exponential],
            [$analysis->proof, $analysis->complexity],
            \sprintf('%s is "%s" with the witness %s.', $pattern, $analysis->headline(), $analysis->witness?->render() ?? 'none'),
        );
    }

    /**
     * Without the second lookahead, PHP gives up before the loop on the "!"
     * alone. One "a" past the tens, the first lookahead holds at the end of
     * the subject and the loop fails there, after every way to split the
     * run: the witness is the one that starts with that "a".
     */
    #[Test]
    public function test_a_loop_php_gives_up_before_on_one_suffix_is_proven_exponential_on_another(): void
    {
        $pattern = '/(?=a*a*a*a*a*a*(?:$|b))(?:a{10}|a{10})*$/';
        $counted = self::counted($pattern);
        $steps = [self::searchSteps($counted, 'a'.str_repeat('a', 60), true), self::searchSteps($counted, 'a'.str_repeat('a', 120), true)];
        $this->assertGreaterThanOrEqual(16 * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps on 61 then 121 "a".', $pattern, $steps[0], $steps[1]));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame('"a" . "aaaaaaaaaaaaaaaaaaaa" x n', $analysis->witness?->render(), $pattern);
    }

    /**
     * Where the attempt does take the way to the loop, it pays for the run
     * before it settles on the match another way gives: the verdict
     * stands. "(?:\b(?:a|a)*$)?" matches empty at the start of 6 "aa"
     * and "!" after 16,385 steps.
     *
     * @param array{int, int, int} $growth the pumps of two runs of the search, and how many times
     *                                     the steps of the first the second takes
     */
    #[Test]
    #[DataProvider('provideLoopsReadBeforeAnotherWayMatches')]
    public function test_a_loop_read_before_another_way_matches_stays_proven(string $pattern, RedosComplexity $complexity, string $witness, string $lead, string $unit, string $tail, array $growth): void
    {
        $counted = self::counted($pattern);
        [$few, $more, $factor] = $growth;
        $this->assertSame(1, preg_match($counted, $lead.str_repeat($unit, $more).$tail), \sprintf('Oracle: %s matches %s.', $pattern, json_encode($lead.str_repeat($unit, $more).$tail)));
        $steps = [
            self::searchSteps($counted, $lead.str_repeat($unit, $few).$tail, true),
            self::searchSteps($counted, $lead.str_repeat($unit, $more).$tail, true),
        ];
        $this->assertGreaterThanOrEqual($factor * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on %d then %d %s.', $pattern, $steps[0], $steps[1], $few, $more, json_encode($unit)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, $complexity], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithMatches, $analysis->witness->call, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, complexity: RedosComplexity, witness: string, lead: string, unit: string, tail: string, growth: array{int, int, int}}>
     */
    public static function provideLoopsReadBeforeAnotherWayMatches(): iterable
    {
        $doubling = [3, 6, 16];
        $squaring = [16, 32, 3];

        yield 'a word boundary under an optional group' => ['pattern' => '/(?:\b(?:a|a)*$)?/', 'complexity' => RedosComplexity::Exponential, 'witness' => '"aa" x n . "!"', 'lead' => '', 'unit' => 'aa', 'tail' => '!', 'growth' => $doubling];
        yield 'a lookbehind of the letter before it, under an optional group' => ['pattern' => '/x(?:(?<=x)(?:a|a)*$)?/', 'complexity' => RedosComplexity::Exponential, 'witness' => '"x" . "aa" x n . "!"', 'lead' => 'x', 'unit' => 'aa', 'tail' => '!', 'growth' => $doubling];
        yield 'a quoted lookahead of the letter the run holds' => ['pattern' => '/(?:(?=\Qa\E)(?:a|a)+$|a*)/', 'complexity' => RedosComplexity::Exponential, 'witness' => '"aa" x n . "!"', 'lead' => '', 'unit' => 'aa', 'tail' => '!', 'growth' => $doubling];
        yield 'a lookahead of the letter the run holds, before quoted letters' => ['pattern' => '/(?:(?=a)(?:\Qa\E|\Qa\E)+$|a*)/', 'complexity' => RedosComplexity::Exponential, 'witness' => '"aa" x n . "!"', 'lead' => '', 'unit' => 'aa', 'tail' => '!', 'growth' => $doubling];
        // Where the pump starts the subject, the lookbehind holds one "b"
        // later: the attempt gets to the loop on the pump after.
        yield 'a lookbehind that holds one letter into the run' => ['pattern' => '/^(?:b?(?<=b)(?:b|b)*x|b*)/', 'complexity' => RedosComplexity::Exponential, 'witness' => '"bb" x n', 'lead' => '', 'unit' => 'bb', 'tail' => '', 'growth' => $doubling];
        yield 'two runs after a word boundary, under an optional group' => ['pattern' => '/(?:\ba*a*!)?/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" x n', 'lead' => '', 'unit' => 'a', 'tail' => '', 'growth' => $squaring];
        yield 'two runs after a lookbehind of the letter before them, under an optional group' => ['pattern' => '/x(?:(?<=x)a+a+$)?/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"x" . "a" x n . "!"', 'lead' => 'x', 'unit' => 'a', 'tail' => '!', 'growth' => $squaring];
        // The same shapes as the runs an attempt never gets to, where the
        // lookaround asks for what the subject holds.
        yield 'two runs after a lookahead of the letter they hold' => ['pattern' => '/^(?:(?=a)a*a*x|a*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" x n', 'lead' => '', 'unit' => 'a', 'tail' => '', 'growth' => $squaring];
        yield 'two runs after a quoted lookahead of the letter they hold' => ['pattern' => '/^(?:(?=\Qa\E)a*a*x|a*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" x n', 'lead' => '', 'unit' => 'a', 'tail' => '', 'growth' => $squaring];
        yield 'two runs after a lookbehind of the letter before them, beside a run' => ['pattern' => '/x(?:(?<=x)a*a*x|a*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"x" . "a" x n', 'lead' => 'x', 'unit' => 'a', 'tail' => '', 'growth' => $squaring];
        // The witness starts its run inside the first loop, past the letters
        // its quantifier asks for first.
        yield 'two runs of one letter or more after a lookahead of it' => ['pattern' => '/^(?:(?=a)a+a+x|a*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" x n', 'lead' => '', 'unit' => 'a', 'tail' => '', 'growth' => $squaring];
        yield 'two runs of two letters or more after a lookahead of one' => ['pattern' => '/^(?:(?=a)a{2,}a{2,}x|a*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" . "aa" x n', 'lead' => 'a', 'unit' => 'aa', 'tail' => '', 'growth' => $squaring];
        yield 'two runs of two letters after a lookahead of the first' => ['pattern' => '/^(?:(?=a)(?:ab)*(?:ab)*x|[ab]*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"ab" x n', 'lead' => '', 'unit' => 'ab', 'tail' => '', 'growth' => $squaring];
        yield 'two runs after a lookbehind that holds two letters into the run' => ['pattern' => '/^(?:(?:bb)?(?<=bb)b*b*x|b*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"b" x n', 'lead' => '', 'unit' => 'b', 'tail' => '', 'growth' => $squaring];
    }

    /**
     * The lookahead before the loop asks for a character past the run,
     * which no suffix the model found holds: the attempt gets to the loop
     * on none of them. Led by the character the lookahead asks for, one
     * does, and the loop pays for the run before another way matches or the
     * search fails: the verdict stands on it. "^(?:(?=a*x)a*a*b|a*)" takes
     * 21 then 37 steps on 16 then 32 "a", 158 then 566 followed by an "x".
     *
     * @param array{int, int, int} $growth the pumps of two runs of the search, and how many times
     *                                     the steps of the first the second takes
     */
    #[Test]
    #[DataProvider('provideLoopsOnlyTheWordOfALookaheadGetsTo')]
    public function test_a_suffix_led_by_what_a_lookahead_asks_for_is_tried_where_no_other_gets_to_the_loop(string $pattern, RedosComplexity $complexity, string $witness, string $unit, string $own, string $led, array $growth): void
    {
        $counted = self::counted($pattern);
        $other = [self::searchSteps($counted, str_repeat($unit, 16).$own, true), self::searchSteps($counted, str_repeat($unit, 32).$own, true)];
        $this->assertLessThan(5 * $other[0], 2 * $other[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 %s and %s.', $pattern, $other[0], $other[1], json_encode($unit), json_encode($own)));
        [$few, $more, $factor] = $growth;
        $steps = [self::searchSteps($counted, str_repeat($unit, $few).$led, true), self::searchSteps($counted, str_repeat($unit, $more).$led, true)];
        $this->assertGreaterThanOrEqual($factor * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on %d then %d %s and %s.', $pattern, $steps[0], $steps[1], $few, $more, json_encode($unit), json_encode($led)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, $complexity], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithMatches, $analysis->witness->call, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, complexity: RedosComplexity, witness: string, unit: string, own: string, led: string, growth: array{int, int, int}}>
     */
    public static function provideLoopsOnlyTheWordOfALookaheadGetsTo(): iterable
    {
        $doubling = [3, 6, 16];
        $squaring = [16, 32, 3];

        yield 'two runs beside a run' => ['pattern' => '/^(?:(?=a*x)a*a*b|a*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" x n . "x"', 'unit' => 'a', 'own' => '', 'led' => 'x', 'growth' => $squaring];
        yield 'a loop that reads its letter two ways beside a run' => ['pattern' => '/^(?:(?=a*x)(?:a|a)*b|a*)/', 'complexity' => RedosComplexity::Exponential, 'witness' => '"aa" x n . "x"', 'unit' => 'aa', 'own' => '', 'led' => 'x', 'growth' => $doubling];
        yield 'two runs whose attempt fails on every way' => ['pattern' => '/a?(?=a*x)[ab]+a*x{0,3}\z/m', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" x n . "x!"', 'unit' => 'a', 'own' => '!', 'led' => 'x!', 'growth' => $squaring];
        // The attempt gets to the loop of the last branch on the word of its
        // own lookahead alone, the eighth.
        yield 'two runs in the last of eight branches' => ['pattern' => '/^(?:(?=a*b)a*a*!|(?=a*c)a*a*!|(?=a*d)a*a*!|(?=a*e)a*a*!|(?=a*f)a*a*!|(?=a*g)a*a*!|(?=a*h)a*a*!|(?=a*i)a*a*!|a*)/', 'complexity' => RedosComplexity::Polynomial, 'witness' => '"a" x n . "i"', 'unit' => 'a', 'own' => '', 'led' => 'i', 'growth' => [64, 128, 3]];
    }

    /**
     * The model says the attempt fails on the end of the subject and on a
     * "!" after the run. At the end, the negative lookahead before the loop
     * fails, and the attempt never gets there; the "!" makes it hold: the
     * verdict stands on that suffix.
     */
    #[Test]
    public function test_the_other_suffixes_of_the_model_are_tried_where_the_first_never_gets_to_the_loop(): void
    {
        $pattern = '/^(?:(?![ab]*$)(?:a|a)*b|a*)/';
        $counted = self::counted($pattern);
        $end = [self::searchSteps($counted, str_repeat('aa', 16), true), self::searchSteps($counted, str_repeat('aa', 32), true)];
        $this->assertLessThan(5 * $end[0], 2 * $end[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 "aa".', $pattern, $end[0], $end[1]));
        $other = [self::searchSteps($counted, str_repeat('aa', 3).'!', true), self::searchSteps($counted, str_repeat('aa', 6).'!', true)];
        $this->assertGreaterThanOrEqual(16 * $other[0], $other[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 3 then 6 "aa" and a "!".', $pattern, $other[0], $other[1]));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame('"aa" x n . "!"', $analysis->witness?->render(), $pattern);
    }

    /**
     * The attempt fails on every suffix the model found without getting to
     * the loop: the lookahead before it asks for a "c", which none of them
     * holds. Followed by the "c" the negative lookahead after the loop
     * refuses, the suffix gets the attempt to the loop and fails it there:
     * the witness stands on it, and replays. "(?=.*c)(?:a|a)*(?!c)[^a]"
     * takes 36 then 68 steps on 16 then 32 "aa" and a "!", and 386 then
     * 24,578 on 3 then 6 "aa" and a "c".
     */
    #[Test]
    #[DataProvider('provideLoopsOnlyARefutedSuffixGetsTo')]
    public function test_a_suffix_a_negative_lookahead_refuses_is_tried_where_no_other_gets_to_the_loop(string $pattern, string $witness, string $tail): void
    {
        $counted = self::counted($pattern);
        $other = [self::searchSteps($counted, str_repeat('aa', 16).'!', true), self::searchSteps($counted, str_repeat('aa', 32).'!', true)];
        $this->assertLessThan(5 * $other[0], 2 * $other[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 16 then 32 "aa" and a "!".', $pattern, $other[0], $other[1]));
        $refuted = [self::searchSteps($counted, str_repeat('aa', 3).$tail, true), self::searchSteps($counted, str_repeat('aa', 6).$tail, true)];
        $this->assertGreaterThanOrEqual(16 * $refuted[0], $refuted[1], \sprintf('Oracle: %s takes %d then %d steps with $matches on 3 then 6 "aa" and %s.', $pattern, $refuted[0], $refuted[1], json_encode($tail)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithMatches, $analysis->witness->call, $pattern);

        $confirmed = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertTrue($confirmed->replayed, \sprintf('%s: the witness %s does not reproduce.', $pattern, $confirmed->witness?->render() ?? 'none'));
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, tail: string}>
     */
    public static function provideLoopsOnlyARefutedSuffixGetsTo(): iterable
    {
        yield 'a class after the negative lookahead' => ['pattern' => '/(?=.*c)(?:a|a)*(?!c)[^a]/', 'witness' => '"aa" x n . "c"', 'tail' => 'c'];
        // The "!" PCRE2 requires in every match follows the "c".
        yield 'a character after the negative lookahead' => ['pattern' => '/(?=.*c)(?:a|a)*(?!c)!/', 'witness' => '"aa" x n . "c!"', 'tail' => 'c!'];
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
     * The smallest backtrack limit under which preg_match() finishes its
     * search, called with $matches or without: without, the retry after an
     * empty match included. A search that does not finish under the highest
     * limit fails the test: its steps were never counted. The ini value is
     * restored whatever happens.
     */
    private static function searchSteps(string $pattern, string $subject, bool $withMatches): int
    {
        $previous = ini_get('pcre.backtrack_limit');

        try {
            ini_set('pcre.backtrack_limit', (string) self::MAX_STEPS);
            self::assertTrue(self::finishes($pattern, $subject, $withMatches), \sprintf('%s does not finish within %d steps on %s, %s $matches.', $pattern, self::MAX_STEPS, json_encode($subject), $withMatches ? 'with' : 'without'));

            $low = 1;
            $high = self::MAX_STEPS;
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                ini_set('pcre.backtrack_limit', (string) $middle);
                if (!self::finishes($pattern, $subject, $withMatches)) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }

            return $low;
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous ? '1000000' : $previous);
        }
    }

    /**
     * Whether preg_match() finishes its search under the current
     * pcre.backtrack_limit, called with $matches or without: PHP retries an
     * empty match only without.
     *
     * @phpstan-impure the answer moves with the ini value
     */
    private static function finishes(string $pattern, string $subject, bool $withMatches): bool
    {
        return false !== ($withMatches ? @preg_match($pattern, $subject, $matches) : @preg_match($pattern, $subject));
    }
}
