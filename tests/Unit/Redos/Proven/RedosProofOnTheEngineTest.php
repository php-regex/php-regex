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
use PHPRegex\Redos\Backtrack\AttackAnswer;
use PHPRegex\Redos\Backtrack\AttemptWeight;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\PayingWitness;
use PHPRegex\Redos\Backtrack\WitnessCost;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosConfidence;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Redos\WitnessCall;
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
        yield 'a loop on its last seventeen characters, in less than a million steps' => ['pattern' => '/^\w*(?!.{18,})(\w+)+!/s', 'pump' => '0', 'suffix' => ''];
        yield 'the same, before a "!"' => ['pattern' => '/^\w*(?!.{18,})(\w+)+!/s', 'pump' => '0', 'suffix' => '"!'];
        yield 'the same, of three loops in a loop' => ['pattern' => '/^\w*(?!.{18,})(?:a*b*c*)*!/s', 'pump' => 'a', 'suffix' => ''];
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
        yield 'forty characters at most, where longer texts take their time in a lookbehind' => ['pattern' => '/^(?:.{255}(?<=(?:[^b]{1,60}){1,2}!)|)(?=.{1,40}$)(\w+)+!/s', 'repetitions' => 32, 'release' => '10.43'];
        yield 'forty characters at most, on a part of the pump' => ['pattern' => '/^(?:.{255}(?<=(?:[^b]{1,60}){1,2}!)|)(?=.{1,40}$)(?:a|b|ab)*?;/s', 'repetitions' => 17, 'release' => '10.43'];
    }

    /**
     * The growth of these is not seen on a few repetitions counted within
     * 20,000 steps: a run before or after the loop multiplies the first ones
     * by more than it does the next, each repetition multiplies them by
     * hundreds, or a check of the length stops the text of 32 or of 64. A
     * pattern matches the text the model refuses, or looks past the loop for
     * a character that stands before the attack.
     */
    #[Test]
    #[DataProvider('provideAttacksCountedApart')]
    public function test_an_attack_whose_growth_is_hard_to_count_stays_proven(string $pattern, string $prefix, string $pump, int $repetitions, string $suffix): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($interpreted, $prefix.str_repeat($pump, $repetitions).$suffix, self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on '.$repetitions.' repetitions of '.$pattern);

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline().' on '.($analysis->witness?->render() ?? 'no witness'));
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertContains($analysis->witness->minRepetitions, [0, $repetitions]);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($interpreted, $analysis->witness->build($repetitions), self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on '.$repetitions.' repetitions of the witness too');
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, repetitions: int, suffix: string}>
     */
    public static function provideAttacksCountedApart(): iterable
    {
        yield 'a run, a loop, then a run' => ['pattern' => '/^\w*(?:aa|a)*.*!/s', 'prefix' => '', 'pump' => 'aaaa', 'repetitions' => 1_250, 'suffix' => ''];
        yield 'a run of one or more, a loop, then a run' => ['pattern' => '/^\w+(?:aa|a)*.*!/s', 'prefix' => '0', 'pump' => 'aaaa', 'repetitions' => 1_250, 'suffix' => ''];
        yield 'a run, a loop, then a run of fewer characters' => ['pattern' => '/^[^b]*(?:aa|a)*\w*b/s', 'prefix' => '', 'pump' => 'aaaa', 'repetitions' => 1_250, 'suffix' => ''];
        yield 'a run of one or more, a loop, then another run' => ['pattern' => '/^[^b]+(?:aa|a)*[^;]*b/s', 'prefix' => '!', 'pump' => 'aaaa', 'repetitions' => 1_250, 'suffix' => ''];
        yield 'a loop, then a run' => ['pattern' => '/^(?:aa|aaa)+.*!/s', 'prefix' => '', 'pump' => 'aaaaaaa', 'repetitions' => 715, 'suffix' => ''];
        yield 'a hundred characters read once, before the loop' => ['pattern' => '/^[ab]{1,100}+(?:a|[a-z])+$/', 'prefix' => 'a', 'pump' => 'aaaaaaaaa', 'repetitions' => 64, 'suffix' => '!'];
        yield 'two runs, a loop, then two runs' => ['pattern' => '/^\w+\w+(?:aa|aaa)+\w+\w*!/s', 'prefix' => '00', 'pump' => 'aaaaaaa', 'repetitions' => 64, 'suffix' => '"!'];
        yield 'a check that lets sixty-four characters by' => ['pattern' => '/^(?=.{1,64}@)(?:[a-z0-9]+-?)+@\w+$/', 'prefix' => '', 'pump' => '0', 'repetitions' => 32, 'suffix' => '!@'];
        yield 'the same, for a pump of three characters' => ['pattern' => '/^(?=.{8,64}$)(\w+\s?)*$/', 'prefix' => '0', 'pump' => ' 00', 'repetitions' => 17, 'suffix' => '!'];
        yield 'a text counted by fours' => ['pattern' => '/^(?=(?:.{4})*$)([A-Za-z0-9+\/]+)*={0,2}$/', 'prefix' => '', 'pump' => '+', 'repetitions' => 19, 'suffix' => '!'];
        yield 'an atomic group in two loops' => ['pattern' => '/^(?:(?>a|b|ab)+)+x+(?:(?>x|xy)|xx)x+c/', 'prefix' => '', 'pump' => 'a', 'repetitions' => 32, 'suffix' => '!c'];
        yield 'the same, before two other loops' => ['pattern' => '/^(?:(?>a|b|ab)+)+,x*(?:(?>x|xy)|x[xy])x*c/', 'prefix' => '', 'pump' => 'a', 'repetitions' => 32, 'suffix' => '!c'];
        yield 'fifty characters at most, two of them read in two ways' => ['pattern' => '/^(?=.{1,50}$)(?:a|b|ab)*?;/s', 'prefix' => 'a', 'pump' => 'ab', 'repetitions' => 17, 'suffix' => '!;'];
        yield 'fewer than fifty characters, from any start' => ['pattern' => '/(?!.{50})(?:a|b|ab)*?;/s', 'prefix' => 'a', 'pump' => 'ab', 'repetitions' => 17, 'suffix' => '!;'];
        yield 'nineteen characters at most, and a line break the check does not count' => ['pattern' => '/^(?!.{20})(?:a*b*c*)*!/', 'prefix' => '', 'pump' => 'a', 'repetitions' => 19, 'suffix' => "\n!"];
        yield 'the same, from any start' => ['pattern' => '/x(?!.{20,})(\w+)+!/', 'prefix' => 'x', 'pump' => '0', 'repetitions' => 19, 'suffix' => "\n!"];
        yield 'nineteen characters at most after any others, all of the loop' => ['pattern' => '/^\w*(?!.{20})(?:a*b*c*)*!/s', 'prefix' => '', 'pump' => 'a', 'repetitions' => 5_000, 'suffix' => ''];
        yield 'the same, for a loop of words' => ['pattern' => '/^\w*(?!.{20,})(\w+)+!/s', 'prefix' => '', 'pump' => '0', 'repetitions' => 5_000, 'suffix' => ''];
        yield 'twenty rounds at most, before forty characters read behind' => ['pattern' => '/^(?:[a-z]|a){10,20}(?<=\S{40});/', 'prefix' => '', 'pump' => 'a', 'repetitions' => 64, 'suffix' => '!;'];
        yield 'thirty rounds at most, before two hundred characters looked for' => ['pattern' => '/^(?:.|a){5,30}(?!\S{200})bb/su', 'prefix' => '', 'pump' => 'a', 'repetitions' => 64, 'suffix' => '!b'];
        yield 'twenty rounds at most, before a loop of forty characters' => ['pattern' => '/(?![ab]{255,})(?:a|\w){10,20}(?=(?:[^b]{40})*\z)/i', 'prefix' => '', 'pump' => 'A', 'repetitions' => 32, 'suffix' => '!'];
        yield 'as many characters read behind as attempts that fail' => ['pattern' => '/(?!(?:\r\n|[^;]){0,65}$)(?<=[^;]{255})(.+)+;/s', 'prefix' => str_repeat('!', 255).';', 'pump' => '!', 'repetitions' => 64, 'suffix' => ''];
        yield 'a loop past the characters the model goes round' => ['pattern' => '/^x?(?:\r\n|[^;]){3,}+(?:a|\S)+?((?:\r\n|[^;])*)+x{3}/si', 'prefix' => '!!!;', 'pump' => 'A', 'repetitions' => 32, 'suffix' => '!x'];
        yield 'a loop of "a" beside one of "b" that ends' => ['pattern' => '/(?:[^;]*b|(?!.+$))(?:[ab]*a*a*)*(?=[ab]{3,1000})b/s', 'prefix' => 'b', 'pump' => 'a', 'repetitions' => 32, 'suffix' => ''];
        yield 'a loop past a verb forty characters are read behind' => ['pattern' => '/^(?:(?<=.{40})(*PRUNE))?\w*((?:aa|a)+)*b/s', 'prefix' => '', 'pump' => 'a', 'repetitions' => 64, 'suffix' => '!b'];
        yield 'a verb that stops the search past the first characters' => ['pattern' => '/(?:(?<=.{5})(*COMMIT))?(?<!a{255})(?:\S*[^;]*[ab]*)*b/s', 'prefix' => 'b', 'pump' => '!', 'repetitions' => 32, 'suffix' => ''];
        yield 'a check of fifty characters in the loop' => ['pattern' => '/^(?:(?=.{50})[ab]|\w)*;/', 'prefix' => '', 'pump' => 'aa', 'repetitions' => 64, 'suffix' => '!;'];
        yield 'a text the pattern matches where it is long enough' => ['pattern' => '/^(?=.{6,})([^;]*)+;/', 'prefix' => '', 'pump' => '!', 'repetitions' => 5_000, 'suffix' => ''];
        yield 'a text the pattern matches where the loop is followed by a "c"' => ['pattern' => '/^(?=([bc][bc]){3})(([bc]*))*c/i', 'prefix' => 'C', 'pump' => 'B', 'repetitions' => 32, 'suffix' => ''];
        yield 'a character the check finds before the loop' => ['pattern' => '/^(?=.{1,64}@)([^;]*)+;/', 'prefix' => '!@', 'pump' => '!', 'repetitions' => 4_998, 'suffix' => ''];
        yield 'a loop of labels, and bounded runs in it' => ['pattern' => '/^(((?!-))(xn--|_)?[a-z0-9-]{0,61}[a-z0-9]{1,1}\.)*(xn--)?([a-z0-9][a-z0-9\-]{0,60}|[a-z0-9-]{1,30}\.[a-z]{2,})$/', 'prefix' => '', 'pump' => 'xn--0.xn--0.', 'repetitions' => 32, 'suffix' => ''];
        yield 'a loop of quotes among a dozen repeats' => ['pattern' => '/(msgctxt\\s+"(.*?(?<!\\\\))")?\\s+msgid\\s+((?:".*(?<!\\\\)"\\s*)+)\\s+msgstr\\s+((?:".*(?<!\\\\)"\\s*)+)/', 'prefix' => ' msgid "', 'pump' => '""""', 'repetitions' => 32, 'suffix' => '!msgstr'];
        yield 'a check of sixty characters before the loop' => ['pattern' => '/^(?=(?:\r\n|[^;]){60})(?:\w|(?:aa|a))+?b/si', 'prefix' => '', 'pump' => 'aa', 'repetitions' => 64, 'suffix' => '!b'];
    }

    /**
     * The loops after a check of thirty characters go round past those: on
     * fewer, each repetition of the text adds less than their degree says.
     * Those after a run of fifty are counted on the characters past it.
     */
    #[Test]
    #[DataProvider('providePolynomialsPastACount')]
    public function test_a_degree_is_counted_past_the_characters_a_check_counts(string $pattern, string $lead, string $pump, string $suffix, int $degree): void
    {
        $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree('/(*NO_START_OPT)'.substr($pattern, 1), $lead, $pump, $suffix, 100), 0.3, 'Oracle: '.$pattern.' costs that power of the text.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, $degree, false], [$analysis->proof, $analysis->complexity, $analysis->degree, $analysis->isLowerBound], $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, suffix: string, degree: int}>
     */
    public static function providePolynomialsPastACount(): iterable
    {
        yield 'two loops' => ['pattern' => '/^(?:b|(?=.{30}))[^<>]+.*>/s', 'lead' => '', 'pump' => 'b', 'suffix' => '', 'degree' => 2];
        yield 'three loops, the check after the first' => ['pattern' => '/^\w*(?:b|(?=.{30}))[^<>]+.*>/s', 'lead' => '', 'pump' => 'b', 'suffix' => '', 'degree' => 3];
        yield 'three loops, before a character the text holds' => ['pattern' => '/^\w*(?:|(?=.{30}))[^b;]*[^b;]*;/s', 'lead' => '', 'pump' => '0', 'suffix' => '!b;', 'degree' => 3];
        yield 'three loops, fifty characters read at once between them' => ['pattern' => '/^\w*(?>.{50})[^<>]+.*>/s', 'lead' => str_repeat('0', 50), 'pump' => '0', 'suffix' => '', 'degree' => 3];
        yield 'three loops, thirty characters or more in the second' => ['pattern' => '/^\w*.{30,}\d*!/s', 'lead' => str_repeat('0', 30), 'pump' => '0', 'suffix' => '', 'degree' => 3];
    }

    /**
     * PHP pays for these where it may not be asked to: a million steps of a
     * pattern that counts thousands of characters last too long, and so do
     * those of a text that starts with a thousand of them. The verdict is
     * the one the structure of the pattern gives, and says that PHP was not
     * seen to pay: a polynomial, or none, would take a question without an
     * answer for one.
     */
    #[Test]
    #[DataProvider('provideAttacksNotConfirmed')]
    public function test_a_verdict_php_could_not_be_asked_about_is_the_one_of_the_pattern(string $pattern, string $text, RedosComplexity $complexity, ?int $degree): void
    {
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $text, self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on '.$pattern.' at its default limits.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, $complexity, $degree, RedosConfidence::Medium], [$analysis->proof, $analysis->complexity, $analysis->degree, $analysis->confidence], $analysis->headline());
        $this->assertContains('PHP not seen to give up on the witness', $analysis->abstractions);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertSame([NoRepetitions::NotKnown, NoRepetitions::NotKnown], [$analysis->witness->noRepetitions, $analysis->witness->noRepetitionsUnderJit], $analysis->witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string, text: string, complexity: RedosComplexity, degree: int|null}>
     */
    public static function provideAttacksNotConfirmed(): iterable
    {
        yield 'a run of a thousand characters before the loop' => ['pattern' => '/^(?=.{1000})[^<>]+.*>/s', 'text' => str_repeat('!', 5_000), 'complexity' => RedosComplexity::Polynomial, 'degree' => 2];
        yield 'a group of a thousand and a half before the loop' => ['pattern' => '/(?>x{1500}!)?([^;]*)+;/i', 'text' => str_repeat('!', 5_000_000), 'complexity' => RedosComplexity::Exponential, 'degree' => null];
        yield 'a text counted by threes, on five thousand bytes' => ['pattern' => '/^(?=(?:.{3})*$)([^;]*)+;/', 'text' => str_repeat('!', 5_001), 'complexity' => RedosComplexity::Exponential, 'degree' => null];
        yield 'a check that lets wide characters by, enough of them' => ['pattern' => '/^(?=.{1,2000}$)([^;]*)+;/u', 'text' => str_repeat("\u{20AC}", 1_700), 'complexity' => RedosComplexity::Exponential, 'degree' => null];
    }

    /**
     * What stands after the repetitions costs half of the steps that are
     * counted by itself, or the last run costs nothing before a hundred
     * characters are there: the degree is counted on more steps.
     */
    #[Test]
    #[DataProvider('provideTextsThatCostBeforeTheyAreRepeated')]
    public function test_a_text_that_costs_before_it_is_repeated_keeps_its_degree(string $pattern, string $text, int $degree): void
    {
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $text, self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on '.$pattern.' at its default limits.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, $degree, false], [$analysis->proof, $analysis->complexity, $analysis->degree, $analysis->isLowerBound], $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, text: string, degree: int}>
     */
    public static function provideTextsThatCostBeforeTheyAreRepeated(): iterable
    {
        yield 'fifty characters read once between three runs' => ['pattern' => '/^\w*(?>.{50})[^b;]*[^b;]*;/s', 'text' => str_repeat('0', 2_040).str_repeat('!', 50).'b;', 'degree' => 3];
        yield 'sixty of them' => ['pattern' => '/^\w*(?>.{60})[^b;]*[^b;]*;/s', 'text' => str_repeat('0', 2_040).str_repeat('!', 60).'b;', 'degree' => 3];
        yield 'a last run of a hundred characters or more' => ['pattern' => '/^\w*\w*.{100,}!/', 'text' => str_repeat('0', 500)."\n!", 'degree' => 3];
        yield 'the same after a run of anything else' => ['pattern' => '/^[^<>]+.*.{100,}>/', 'text' => str_repeat('!', 500)."\n>", 'degree' => 3];
    }

    /**
     * The steps are multiplied on every length the engine is asked for, and
     * so many characters are read before the loop, or looked for, that
     * repeats in a row could multiply the first ones as much: "degree 2 or
     * more" would say less than the pattern does.
     */
    #[Test]
    #[DataProvider('provideAttacksThatRepeatsCouldExplain')]
    public function test_an_attack_that_repeats_could_explain_is_not_published_as_a_polynomial(string $pattern, string $text): void
    {
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $text, self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on '.$pattern.' at its default limits.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosComplexity::Polynomial, $analysis->complexity, $analysis->headline());
        $this->assertSame(RedosSeverity::Critical, $analysis->severity);
    }

    /**
     * @return iterable<string, array{pattern: string, text: string}>
     */
    public static function provideAttacksThatRepeatsCouldExplain(): iterable
    {
        yield 'forty characters or more before the loop' => ['pattern' => '/^x?(?:\w{40,300}\R*[ab]*(?:aa|a)*|(?!(?:aa|a){30,1000}))(?:b|;)/', 'text' => str_repeat('0', 40).str_repeat('a', 128).'!b'];
        yield 'forty blanks looked for behind each character' => ['pattern' => '/(?<=\S{200})(?:(?<!\s{40})[a-z]|a)+.*é*x{3}/sui', 'text' => str_repeat('!', 200).str_repeat('a', 64).'!x'];
        // Nothing is left to ask with before the steps are seen to double.
        yield 'the same, before three letters alone' => ['pattern' => '/(?<=\S{200})(?:(?<!\s{40})[a-z]|a)+.*x{3}/s', 'text' => str_repeat('!', 200).str_repeat('a', 64).'!x'];
    }

    /**
     * The bounded repeats past the last loop are left in as many places as
     * they have counts, for each place the loops are left in: steps past
     * what the loops alone could take are no doubling.
     */
    #[Test]
    #[DataProvider('providePolynomialsBeforeBoundedRepeats')]
    public function test_the_bounded_repeats_past_the_loops_do_not_make_them_exponential(string $pattern, string $pump): void
    {
        $this->assertLessThan(4.5, PcreAttemptSteps::degree($pattern, '', $pump, '!'), 'Oracle: twice the pumps take twenty times the steps at most.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $analysis->headline());
        $this->assertSame(RedosProof::Proven, $analysis->proof);
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string}>
     */
    public static function providePolynomialsBeforeBoundedRepeats(): iterable
    {
        yield 'two runs of a letter' => ['pattern' => '/^a*a*\w{0,60}[ab]{0,20}(?!.)/', 'pump' => 'a'];
        yield 'two runs of blanks' => ['pattern' => '/^\s*\s*.{0,80}\s{0,20}(?=;)/', 'pump' => ' '];
        yield 'a run of word characters and one of digits' => ['pattern' => '/^\w*\d*\w{0,63}[a-z\d]{0,20}(?=@)/', 'pump' => '0'];
    }

    /**
     * Four texts at most are asked for of the pumps the model says nothing
     * of: those of a harmless loop may be all of them, and "degree 2 or
     * more" would say less than the loop after it does.
     */
    #[Test]
    public function test_a_loop_the_engine_was_not_asked_about_leaves_no_polynomial(): void
    {
        $pattern = '/^\s*\s*-(?>a|b|ab)+,(?:(?>x|y|xy)+)+;/';
        $this->assertTrue(PcreAttemptSteps::isExponential($pattern, '-a,', 'x', '!;'), 'Oracle: each "x" multiplies the steps.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosComplexity::Polynomial, $analysis->complexity, $analysis->headline());
    }

    /**
     * PHP looks for a match that is not empty after an empty one where it is
     * given no $matches: what it answers with them says nothing of the same
     * text without.
     */
    #[Test]
    public function test_what_php_answers_with_matches_is_not_what_it_answers_without(): void
    {
        $pattern = '/^(?:(?=x)|x)+(?:(?:(?>x|y|xy)+)+[^x])??/';
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), str_repeat('x', 24), $matches), 'Oracle: with $matches PHP keeps the empty match.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), str_repeat('x', 24), self::BACKTRACK_LIMIT), 'Oracle: without them it goes on, and gives up.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $analysis->headline());
        $this->assertSame(WitnessCall::WithoutMatches, $analysis->witness?->call);
    }

    /**
     * The text of the loop is one a lookaround of the pattern refuses, "00"
     * for a letter before a "b": its steps stop multiplying, which says
     * nothing of the texts the lookaround lets through. The loops before cost
     * a polynomial, and "degree 2 or more" would say less than the pattern
     * does.
     */
    #[Test]
    #[DataProvider('provideAttacksALookaroundHides')]
    public function test_an_attack_a_lookaround_hides_is_not_published_as_a_polynomial(string $pattern, string $text): void
    {
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $text, self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on '.$pattern.' at its default limits.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosComplexity::Polynomial, $analysis->complexity, $analysis->headline());
        $this->assertSame(RedosSeverity::Critical, $analysis->severity);
    }

    /**
     * @return iterable<string, array{pattern: string, text: string}>
     */
    public static function provideAttacksALookaroundHides(): iterable
    {
        yield 'a letter before a "b", after a run' => ['pattern' => '/^[^;]*(?:\w(?=b)|.)*;/', 'text' => ';'.str_repeat('b', 24)];
        yield 'one or two characters before a "b", after two runs' => ['pattern' => '/^\S*[^;]*(?:\w(?=.?b)|.)*;/', 'text' => ';'.str_repeat('b', 24)];
        yield 'a "b" the loop may look for, or not' => ['pattern' => '/^[^;]*(?:(?=b)?.)*;/', 'text' => ';'.str_repeat('b', 24)];
        yield 'sixteen characters without a blank at the start' => ['pattern' => '/^(?=\S{16})(?:\r\n|[^;])*a*bb/s', 'text' => str_repeat('!', 16).str_repeat("\r\n", 24).'!b'];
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

    /**
     * A question takes from the budget once, whichever part of the proof
     * asks it: a million steps, asked for the verdict, are not asked again
     * for the least length, nor for fewer of them.
     */
    #[Test]
    public function test_a_question_asked_again_takes_nothing_of_the_budget(): void
    {
        $pattern = '/^(?:a|[^b])+b/s';
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), str_repeat('aa', 2_500), self::BACKTRACK_LIMIT), 'Oracle: PHP gives up on it.');

        // Enough for the million steps once.
        $cost = WitnessCost::of($pattern, $pattern, new PcreEngine(), new Budget(10_000, 1), 'C', weight: new AttemptWeight())?->on('', 'aa', '', false, 0);
        $this->assertInstanceOf(WitnessCost::class, $cost);

        $this->assertSame([true, true, AttackAnswer::GivenUp], [$cost->isConfirmedOn(2_500), $cost->isConfirmedOn(2_500), $cost->answers(2_500, 500_000, false)]);
    }
}
