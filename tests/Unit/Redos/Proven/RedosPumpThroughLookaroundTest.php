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
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An exponential pump whose two paths cross a lookaround: the model does
 * not decide the lookaround, so it proves nothing alone. The witness it
 * builds is a candidate the engine settles: the search preg_match() runs on
 * it must take twice the steps a polynomial of the highest degree the
 * pattern could have would take, from the pumps that take 1,000 steps to a
 * few more. Only then is the verdict proven; where the engine stays flat,
 * the ambiguity stays without witness and the heuristics decide, as before.
 *
 * Engine, PHP 8.4 with PCRE2 10.49 (and 10.44), the interpreter, the start
 * optimizations off: the steps of one search on 4 then 8 units and "!".
 */
final class RedosPumpThroughLookaroundTest extends TestCase
{
    /**
     * The proof names the loop the attack pumps.
     *
     * @return iterable<string, array{pattern: string, unit: string, loop: string}>
     */
    public static function providePumpsTheEnginePays(): iterable
    {
        // 78 then 1,278 steps: the edge holds before each "a", once or twice.
        yield 'a start of word counted once or twice in a loop' => ['pattern' => '/(?: [[:<:]]{1,2}a)*b/', 'unit' => ' a', 'loop' => '(?: [[:<:]]{1,2}a)*'];
        // 94 then 1,534 steps: "(?=a)+" is "(?=a){1,2}".
        yield 'a lookahead repeated once or more in a loop' => ['pattern' => '/(?:(?=a)+a)*b/', 'unit' => 'a', 'loop' => '(?:(?=a)+a)*'];
        // 95 then 1,535 steps.
        yield 'an optional lookahead in a loop' => ['pattern' => '/(?:(?=a)?a)*b/', 'unit' => 'a', 'loop' => '(?:(?=a)?a)*'];
        // 126 then 2,046 steps.
        yield 'two lookaheads that hold at one place' => ['pattern' => '/(?:(?:(?=a)|(?=\w))a)*b/', 'unit' => 'a', 'loop' => '(?:(?:(?=a)|(?=\w))a)*'];
        // 50 then 770 steps: each "a" but the first is read by both branches.
        yield 'a branch behind a lookbehind' => ['pattern' => '/(?:(?<=a)a|a)*d/', 'unit' => 'a', 'loop' => '(?:(?<=a)a|a)*'];
        // 94 then 1,534 steps.
        yield 'two branches behind negative lookaheads the run satisfies' => ['pattern' => '/(?:a(?!b)|a(?!c))*d/', 'unit' => 'a', 'loop' => '(?:a(?!b)|a(?!c))*'];
        // 62 then 1,022 steps: the model's witness is no attempt it can pin
        // and ask about, the lookahead after the run failing on its suffix,
        // but the engine pays the cost of the whole search on it.
        yield 'a lookahead after each branch' => ['pattern' => '/(?:a(?=a)|a(?=a))*d/', 'unit' => 'a', 'loop' => '(?:a(?=a)|a(?=a))*'];
        // 63 then 1,023 steps: each "a" but the last is read by both branches.
        yield 'a branch before a lookahead the next character satisfies' => ['pattern' => '/^(?:\w(?=\w)|\w)*;/', 'unit' => 'a', 'loop' => '(?:\w(?=\w)|\w)*'];
    }

    #[Test]
    #[DataProvider('providePumpsTheEnginePays')]
    public function test_a_pump_through_a_lookaround_the_engine_pays_is_proven(string $pattern, string $unit, string $loop): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $short = PcreAttemptSteps::steps($counted, str_repeat($unit, 4).'!');
        $long = PcreAttemptSteps::steps($counted, str_repeat($unit, 8).'!');
        $this->assertGreaterThan(8 * $short, $long, 'Oracle: the engine goes exponential.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.': '.$analysis->headline());
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $pattern);
        $this->assertSame(RedosSeverity::Critical, $analysis->severity, $pattern);
        $this->assertSame($loop, $analysis->vulnerablePart, $pattern);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness, $pattern);
        $this->assertSame([], array_values(array_filter($analysis->abstractions, static fn (string $reason): bool => str_starts_with($reason, 'ambiguity without witness'))), $pattern);
        $this->assertFalse(@preg_match($pattern, $analysis->witness->build(40)), 'Oracle: PHP gives up on the witness.');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), $pattern);

        $confirmed = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed));

        $this->assertSame(RedosProof::Proven, $confirmed->proof, $pattern);
        $this->assertTrue($confirmed->replayed, $pattern.': the engine gives up on the witness.');
    }

    /**
     * The model reads the lookarounds as holding wherever the pump goes; the
     * engine does not, and stays flat on the witness the model builds, or
     * the model builds none. Nothing is proven, and the verdict the
     * heuristics give stands: no flip to safe on this path.
     *
     * @return iterable<string, array{pattern: string, unit: string}>
     */
    public static function providePumpsTheEngineDoesNotPay(): iterable
    {
        // 6 then 6 steps: the character after each "a" is another "a",
        // which neither lookahead accepts.
        yield 'two branches behind lookaheads the run never satisfies' => ['pattern' => '/(?:a(?=b)|a(?=c))*d/', 'unit' => 'a'];
        // 16 then 28 steps.
        yield 'one branch behind a lookahead the run never satisfies' => ['pattern' => '/(?:a(?=b)|a)*d/', 'unit' => 'a'];
        // 16 then 28 steps: the loop gives back the last "a", which the dot
        // reads, and the attempt matches.
        yield 'any character after the loop' => ['pattern' => '/(?:a(?=a)|a(?=a))*(?:.|$)/s', 'unit' => 'a'];
        // 13 then 25 steps: the model finds no suffix it rejects in the
        // order it tries the paths, so it builds no witness.
        yield 'an optional letter before the loop and a letter after it' => ['pattern' => '/a?(?:a(?=a)|a(?=a))*a/', 'unit' => 'a'];
        // 10 then 10 steps: more pumps than the engine is asked about, each
        // flat.
        yield 'six branches behind lookaheads the run never satisfies' => ['pattern' => '/(?:a(?=x)|a(?=y)|b(?=x)|b(?=y)|c(?=x)|c(?=y))*!/', 'unit' => 'a'];
    }

    #[Test]
    #[DataProvider('providePumpsTheEngineDoesNotPay')]
    public function test_a_pump_through_a_lookaround_the_engine_does_not_pay_stays_unwitnessed(string $pattern, string $unit): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $short = PcreAttemptSteps::steps($counted, str_repeat($unit, 4).'!');
        $long = PcreAttemptSteps::steps($counted, str_repeat($unit, 8).'!');
        $this->assertLessThan(3 * $short, $long, 'Oracle: no search grows faster than the text.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern);
        $this->assertSame(RedosSeverity::Critical, $analysis->severity, $pattern);
        $this->assertNull($analysis->witness, $pattern);
        $this->assertNotSame([], array_values(array_filter($analysis->abstractions, static fn (string $reason): bool => str_starts_with($reason, 'ambiguity without witness'))), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
    }

    #[Test]
    #[DataProvider('providePolynomialsOfAHighDegree')]
    public function test_a_polynomial_of_a_high_degree_is_not_taken_for_an_exponential(string $pattern, string $unit, int $units = 6): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, 'b'.str_repeat($unit, $units).'!c');
        $long = PcreAttemptSteps::steps($counted, 'b'.str_repeat($unit, $units + 12).'!c');
        $this->assertLessThan(3 ** 7, $long / $short, \sprintf('Oracle: %d -> %d steps on twelve more units, an exponential takes 4,096 times as many at least.', $short, $long));

        $this->assertNotSame(RedosComplexity::Exponential, (new RedosAnalyzer())->analyze($pattern)->complexity, $pattern);
    }

    /**
     * The lookahead refuses what stands after it, so the loop around it
     * reads each unit in one way; the loops after it cost a power of the
     * run each, more than eight times the steps on four units more.
     *
     * @return iterable<string, array{pattern: string, unit: string, units?: int}>
     */
    public static function providePolynomialsOfAHighDegree(): iterable
    {
        yield 'five loops of one letter' => ['pattern' => '/^b(?:(?:(?!a)a)*a)*a*a*a*a*a*c/', 'unit' => 'a'];
        yield 'four loops of two letters' => ['pattern' => '/^b(?:(?:(?!ab)ab)*ab)*(?:ab)*(?:ab)*(?:ab)*(?:ab)*c/', 'unit' => 'ab'];
        // Six loops that read six letters each at least cost nothing on 35.
        yield 'loops that each read a least length' => ['pattern' => '/^b(?:(?!a)a|(?!a)a)*a{6,}a{6,}a{6,}a{6,}a{6,}a{6,}c/', 'unit' => 'a', 'units' => 42];
        yield 'loops that each read a least length after a run' => ['pattern' => '/^b(?:(?!a)a|(?!a)a)*a{20}a*a{5,}a*a{5,}a*c/', 'unit' => 'a', 'units' => 34];
        // Six loops grow eight times on two units more, just past the twenty
        // letters they read at least, and less and less after that.
        yield 'six loops that keep the pace of an exponential at first' => ['pattern' => '/^b(?:(?=b)a|(?!a)a)*[ab]{5,}a*[ab]{5,}a{6,}[ab]*?a{4,}c/', 'unit' => 'a', 'units' => 26];
        // Each loop multiplies only once those before it are full.
        yield 'five loops filled one after the other' => ['pattern' => '/^b(?:(?:(?!a)a)*a)*a*a{8,}?a{8,}?a{4,}[ab]{5,}c/', 'unit' => 'a', 'units' => 32];
        yield 'five loops of letters and no other' => ['pattern' => '/^\w{3,}\w{3,}a*\w*c*$/', 'unit' => 'a'];
        // The copies cost a power of two up to 32 letters, and no more past
        // them.
        yield 'sixteen copies of two ways after the loop' => ['pattern' => '/^b(?:(?!a)a|(?!a)a)*(?:a|aa){0,15}(?:a|aa)?c/', 'unit' => 'a', 'units' => 32];
        // The lookahead costs a cube of the run each time, and never holds.
        yield 'loops in the lookahead' => ['pattern' => '/^b(?:(?:(?=a*a*a*b)a)*a)*c/', 'unit' => 'a'];
        // PCRE2 finds no "c" and stops at once, up to 5,000 bytes.
        yield 'a run without the last character' => ['pattern' => '/^b?.*(?<=a)(?:(?:(?<=b)a)*a)*c/', 'unit' => 'a'];
    }

    /**
     * A pump through a lookaround inside the body of another is read with
     * the body's own search, which the engine is not asked about: it stays
     * without witness, and the heuristics decide, though the engine pays
     * the cost, 63 then 1,023 steps on 4 then 8 "a" and "?".
     */
    #[Test]
    public function test_a_pump_through_a_lookaround_inside_another_stays_with_the_heuristics(): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)(?=(?:a(?=a)|a(?=a))*!)/');
        $this->assertGreaterThan(8 * PcreAttemptSteps::steps($counted, 'aaaa?'), PcreAttemptSteps::steps($counted, 'aaaaaaaa?'), 'Oracle: the engine goes exponential.');

        $analysis = (new RedosAnalyzer())->analyze('/(?=(?:a(?=a)|a(?=a))*!)/');

        $this->assertSame(RedosProof::Heuristic, $analysis->proof);
        $this->assertSame(RedosSeverity::Critical, $analysis->severity);
        $this->assertSame(['ambiguity without witness at offset 6'], $analysis->abstractions);
    }
}
