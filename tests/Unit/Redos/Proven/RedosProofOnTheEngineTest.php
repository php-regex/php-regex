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

use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Redos\Backtrack\AttemptWeight;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\PayingWitness;
use PHPRegex\Redos\Backtrack\WitnessCost;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGateLimits;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An exponential attack is proven on the text it is published with: PHP is
 * asked that very text, at the backtrack limit it sets by default, and one
 * that ends is no attack, whatever is read in the pattern.
 */
final class RedosProofOnTheEngineTest extends TestCase
{
    use PcreGates;

    private const BACKTRACK_LIMIT = 1_000_000;

    /**
     * @param value-of<PcreGateLimits::KNOWN_RELEASES>|null $release the release of PCRE2 the pattern compiles from
     */
    #[Test]
    #[DataProvider('provideAttemptsPhpEnds')]
    public function test_an_attempt_php_ends_on_the_text_of_the_proof_is_no_attack(string $pattern, string $pump, string $suffix = '', ?string $release = null): void
    {
        if (null !== $release) {
            $this->requiresPcre2($release, 'a lookbehind of several lengths');
        }

        $interpreted = PcreInterpreter::pattern($pattern);
        foreach ([1, 8, 30, 64, 200, 1_000, 1_249, 1_250, 2_499, 2_500, 5_000, 10_000] as $repetitions) {
            $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($interpreted, str_repeat($pump, $repetitions).$suffix, self::BACKTRACK_LIMIT), 'Oracle: PHP answers on '.$repetitions.' repetitions of '.$pattern);
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $analysis->headline().' on '.($analysis->witness?->render() ?? 'no witness'));
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix?: string, release?: value-of<PcreGateLimits::KNOWN_RELEASES>}>
     */
    public static function provideAttemptsPhpEnds(): iterable
    {
        yield 'an item that reads two characters, in a check of the length' => ['pattern' => '/^(?=\X{1,2000}$)(?:\r\n|[^;])+;/', 'pump' => "\r\n\r\n"];
        yield 'the same, of a hundred and forty' => ['pattern' => '/^(?=\X{1,140}$)(?:\r\n|[^;])+;/', 'pump' => "\r\n\r\n"];
        yield 'a line break, in a check of the length' => ['pattern' => '/^(?=\R{1,1500}$)(?:\r\n|[^;])+;/', 'pump' => "\r\n\r\n"];
        yield 'a lookbehind of several lengths before a check' => ['pattern' => '/^(?:.{250}(?<=[^b]{1,250}!)|)(?=.{1,400}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => '', 'release' => '10.43'];
        yield 'one that counts a count' => ['pattern' => '/^(?:.{255}(?<=(?:[^b]{1,60}){1,2}!)|)(?=.{1,1000}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'suffix' => '', 'release' => '10.43'];
        yield 'a verb past the last loop' => ['pattern' => '/^(?:a|[^b])+(?:(?<=.{255})(*COMMIT))?b/s', 'pump' => 'aa'];
        yield 'the same in a branch' => ['pattern' => '/^(?:a|[^b])+(?:(?<=.{255})(*COMMIT)|)b/s', 'pump' => 'aa'];
        yield 'another verb' => ['pattern' => '/^(?:a|[^b])+(?:(?<=.{255})(*PRUNE)|)b/s', 'pump' => 'aa'];
        yield 'a loop on its last nineteen characters, in less than a million steps' => ['pattern' => '/^\w*(?!.{20,})(\w+)+!/s', 'pump' => '0', 'suffix' => '"!'];
        yield 'the same, of three loops in a loop' => ['pattern' => '/^\w*(?!.{20,})(?:a*b*c*)*!/s', 'pump' => 'a', 'suffix' => '"!'];
    }

    /**
     * The same loops with nothing to stop them, or a check that lets them
     * take the time first.
     *
     * @param value-of<PcreGateLimits::KNOWN_RELEASES>|null $release the release of PCRE2 the pattern compiles from
     */
    #[Test]
    #[DataProvider('provideAttacksPhpPays')]
    public function test_an_attempt_php_gives_up_on_stays_proven(string $pattern, int $repetitions, ?string $release = null): void
    {
        if (null !== $release) {
            $this->requiresPcre2($release, 'a lookbehind of several lengths');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness, $analysis->headline());
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $analysis->witness->build($repetitions), self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on '.$repetitions.' repetitions of '.$pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertContains($analysis->witness->minRepetitions, [0, $repetitions]);
    }

    /**
     * @return iterable<string, array{pattern: string, repetitions: int, release?: value-of<PcreGateLimits::KNOWN_RELEASES>}>
     */
    public static function provideAttacksPhpPays(): iterable
    {
        yield 'no check' => ['pattern' => '/^(?:a|[^b])+b/s', 'repetitions' => 2_500];
        yield 'a check that stops the longer texts' => ['pattern' => '/^(?=.{0,8000}$)(?:a|[^b])+b/s', 'repetitions' => 2_500];
        yield 'a check of an item that reads two characters' => ['pattern' => '/^(?=\X{1,8000}$)(?:\r\n|[^;])+;/', 'repetitions' => 1_250];
        yield 'a text counted by threes' => ['pattern' => '/^(?=(?:.{3})*$)(?:a|a)+b/s', 'repetitions' => 64];
        yield 'a check that takes the time by itself' => ['pattern' => '/^(?=(?:\R|.){1,40}$)(?:\r\n|[^;])+;/s', 'repetitions' => 1_250];
        yield 'a check of a thousand characters after the loop' => ['pattern' => '/^(?:a|a)*(?=.{1000,});/', 'repetitions' => 64];
        yield 'a check of a thousand characters or none, before the loop' => ['pattern' => '/^(?=[^;]{1000}|)(\w+)+!/s', 'repetitions' => 64];
        yield 'a check of three hundred characters past any others' => ['pattern' => '/^\w*(?=.*.{300}-|)(?:\w|\d)*;/s', 'repetitions' => 64];
        yield 'a check of as many or more, before the loop' => ['pattern' => '/^\w*(?=.{300,})(?:a|a)*;/s', 'repetitions' => 64];
        yield 'an atomic group of a thousand characters, before the loop' => ['pattern' => '/^\w*(?>.{1000})(\w+)+!/s', 'repetitions' => 64];
        yield 'steps too long for a million of them' => ['pattern' => '/^(?:.{255}(?<=[^b]{1,250}!)|)(?:a|[^b])+b/s', 'repetitions' => 2_500, 'release' => '10.43'];
    }

    /**
     * The last question is PHP's, at the limits it sets by default, on the
     * text of the proof: with nothing read in the pattern, a text it ends on
     * is no attack. One the pattern counts by fives may end on a length, and
     * give up on one of the next.
     *
     * @param value-of<PcreGateLimits::KNOWN_RELEASES>|null $release the release of PCRE2 the pattern compiles from
     */
    #[Test]
    #[DataProvider('provideTextsOfAProof')]
    public function test_the_last_word_on_a_proof_is_the_one_of_php(string $pattern, string $pump, int $repetitions, bool $isPaid, ?string $release = null): void
    {
        if (null !== $release) {
            $this->requiresPcre2($release, 'a lookbehind of several lengths');
        }

        $answers = array_map(static fn (int $more): int|false => PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), str_repeat($pump, $repetitions + $more), self::BACKTRACK_LIMIT), range(0, 8));
        $this->assertSame($isPaid, \in_array(false, $answers, true), 'Oracle: '.json_encode($answers).' on '.$repetitions.' repetitions and the next ones.');

        $cost = WitnessCost::of($pattern, $pattern, new PcreEngine(), new Budget(250_000, 1), 'C', weight: new AttemptWeight());
        $this->assertInstanceOf(WitnessCost::class, $cost);

        $this->assertSame($isPaid, $cost->on('', $pump, '', false, 0)->isConfirmedOn($repetitions));

        $bytes = array_map('ord', str_split($pump));
        $published = (new PayingWitness($cost, false, null))->of(['complexity' => RedosComplexity::Exponential, 'degree' => null, 'before' => 0, 'prefix' => [], 'pump' => $bytes, 'suffix' => [], 'alternatives' => [], 'published' => [], 'withoutMatches' => false, 'approximated' => false, 'abstracted' => false, 'unwitnessed' => null, 'offset' => 0, 'state' => 0, 'abandoned' => null, 'loop' => null], null);
        $this->assertTrue($isPaid || null === $published, 'No attack is published on a text PHP ends on.');
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, repetitions: int, isPaid: bool, release?: value-of<PcreGateLimits::KNOWN_RELEASES>}>
     */
    public static function provideTextsOfAProof(): iterable
    {
        yield 'an item that reads two characters, in a check of the length' => ['pattern' => '/^(?=\X{1,2000}$)(?:\r\n|[^;])+;/', 'pump' => "\r\n\r\n", 'repetitions' => 1_250, 'isPaid' => false];
        yield 'a lookbehind of several lengths before a check' => ['pattern' => '/^(?:.{250}(?<=[^b]{1,250}!)|)(?=.{1,400}$)(?:a|[^b])+b/s', 'pump' => 'aa', 'repetitions' => 2_500, 'isPaid' => false, 'release' => '10.43'];
        yield 'a verb past the last loop' => ['pattern' => '/^(?:a|[^b])+(?:(?<=.{255})(*COMMIT))?b/s', 'pump' => 'aa', 'repetitions' => 2_500, 'isPaid' => false];
        yield 'nothing that stops the loop' => ['pattern' => '/^(?:a|[^b])+b/s', 'pump' => 'aa', 'repetitions' => 2_500, 'isPaid' => true];
        yield 'a text counted by fives, on one of them' => ['pattern' => '/^(?=(?:.{5})*$)(?:a|[^b])+b/s', 'pump' => 'aa', 'repetitions' => 2_500, 'isPaid' => true];
        yield 'a text counted by fives, on the first length past one' => ['pattern' => '/^(?=(?:.{5})*$)(?:a|[^b])+b/s', 'pump' => 'aa', 'repetitions' => 2_501, 'isPaid' => true];
    }

    /**
     * A question the budget has nothing left for confirms no proof, and the
     * other texts of the pattern are asked about.
     */
    #[Test]
    public function test_a_question_past_the_budget_confirms_nothing(): void
    {
        $pattern = '/^(?:a|[^b])+b/s';
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), str_repeat('aa', 2_500), self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on it.');

        $confirmed = array_map(static fn (int $units): ?bool => WitnessCost::of($pattern, $pattern, new PcreEngine(), new Budget($units, 1), 'C', weight: new AttemptWeight())?->on('', 'aa', '', false, 0)->isConfirmedOn(2_500), [250_000, 100]);

        $this->assertSame([true, false], $confirmed);
    }
}
