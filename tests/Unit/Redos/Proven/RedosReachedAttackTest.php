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

use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A pattern is proven slow on a text PHP pays that cost on: its search
 * starts at the first byte, and where an attempt before the slow one
 * matches the longer text, or a length written in the pattern stops the
 * slow one, the text costs no more however long it is.
 */
final class RedosReachedAttackTest extends TestCase
{
    use PcreGates;

    /**
     * The attack starts at the second byte, and the attempt at the first one
     * matches as soon as the text is long enough for it.
     */
    #[Test]
    #[DataProvider('provideExponentialLoopsNeverReached')]
    public function test_an_exponential_loop_the_search_matches_before_is_not_proven(string $pattern, string $suffix): void
    {
        $this->requiresCompile($pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        for ($pumps = 1; $pumps <= 64; $pumps++) {
            $this->assertNotFalse(PcreAttemptSteps::searchUnderLimit($counted, 'b'.str_repeat('a', $pumps).$suffix, 1_000_000), \sprintf('Oracle: PHP does not give up on %d "a".', $pumps));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline().' on '.($analysis->witness?->render() ?? 'no witness'));
        $this->assertFalse($analysis->isProvenSafe(), $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, suffix: string}>
     */
    public static function provideExponentialLoopsNeverReached(): iterable
    {
        yield 'sixteen letters matched first' => ['pattern' => '/ba{16}|(?<=b)(?:a|a)*c/', 'suffix' => '!'];
        yield 'twelve letters matched first' => ['pattern' => '/ba{12}|(?<=b)(?:a|a)*c/', 'suffix' => '!'];
        yield 'sixteen letters the first alternative looks at' => ['pattern' => '/b(?=a{16})|(?<=b)(?:a|a)*c/', 'suffix' => '!'];
        yield 'a loop counted through a lookaround' => ['pattern' => '/ba{16}|(?<=b)(?:(?!b)a|(?!c)a)*c/', 'suffix' => '!'];
    }

    /**
     * The same loop, where no attempt before it matches: PHP gives up.
     */
    #[Test]
    public function test_an_exponential_loop_the_search_gets_to_is_proven(): void
    {
        $pattern = '/ba{16}b|(?<=b)(?:a|a)*c/';
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $analysis->headline());
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreAttemptSteps::counted($pattern), $witness->build(32), 1_000_000), 'Oracle: PHP gives up on '.$witness->render());

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
    }

    /**
     * The verdict claims a power of n on every n: three times the text must
     * then take more steps, the match limit PHP sets aside.
     */
    #[Test]
    #[DataProvider('provideCostsThatStopGrowing')]
    public function test_a_cost_that_stops_growing_is_not_the_one_proven(string $pattern, string $prefix, string $pump, string $suffix, int $length): void
    {
        $this->requiresCompile($pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        [$few, $many] = array_map(static fn (int $times): int => PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, $times * $length).$suffix), [1, 3]);
        $this->assertLessThan(2 * $few, $many, 'Oracle: three times the text takes no more than twice the steps.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $witness = RedosProof::Proven === $analysis->proof ? $analysis->witness : null;
        if (null !== $witness) {
            // Another text may cost the degree proven.
            $texts = array_map(static fn (int $times): string => $witness->build($times * max($length, $witness->minRepetitions)), [1, 3]);
            $this->assertGreaterThan(2 * PcreAttemptSteps::steps($counted, $texts[0]), PcreAttemptSteps::steps($counted, $texts[1]), $analysis->headline().' on '.$witness->render());
        }

        $this->assertFalse($analysis->isProvenSafe(), $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string, length: int}>
     */
    public static function provideCostsThatStopGrowing(): iterable
    {
        yield 'three hundred characters matched first' => ['pattern' => '/^b(?=.{300})|(?<=b)a*a*c/s', 'prefix' => 'b', 'pump' => 'a', 'suffix' => '!b', 'length' => 1_000];
        yield 'two thousand characters at most' => ['pattern' => '/^(?=.{1,2048}$)https?:\/\/\w*\w*\/$/', 'prefix' => 'http://', 'pump' => '0', 'suffix' => '!', 'length' => 3_000];
        yield 'as many before the end' => ['pattern' => '/^(?=.{0,2500}$)\w+\s*\w*@\w+$/', 'prefix' => '', 'pump' => '0', 'suffix' => '!@', 'length' => 3_000];
        yield 'the most a repeat counts' => ['pattern' => '/^(?=.{0,65535}$)\w*\w*;$/s', 'prefix' => '', 'pump' => '0', 'suffix' => '!;', 'length' => 66_000];
        yield 'characters of two bytes, refused' => ['pattern' => '/^(?!.{1500})[é]*[é]*;$/su', 'prefix' => '', 'pump' => 'é', 'suffix' => '!;', 'length' => 1_600];
        yield 'characters of two bytes, at most' => ['pattern' => '/^(?=.{0,1500}$)[éà]*[éà]*;$/su', 'prefix' => '', 'pump' => 'à', 'suffix' => '!;', 'length' => 1_600];
        yield 'three thousand characters refused' => ['pattern' => '/^(?!.{3000})b+.+\w*c/s', 'prefix' => 'b', 'pump' => 'b', 'suffix' => '', 'length' => 5_000];
        yield 'a length counted by copies of a group' => ['pattern' => '/^(?!(?:.{50}){50})\w*\w*x/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '!x', 'length' => 2_600];
        yield 'a length counted by repeats in a row' => ['pattern' => '/^(?!.{900}.{900}.{900})\w*\w*x/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '!x', 'length' => 2_800];
        yield 'a length counted by calls of groups that call' => ['pattern' => '/(?(DEFINE)(?<a>(?&b){20})(?<b>(?&c){20})(?<c>.{10}))^(?!(?&a))\w*\w*x/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '!x', 'length' => 4_100];
        yield 'a length counted by numbered calls, the group written after' => ['pattern' => '/^(?!(?1){20})\w*\w*x|((?2){20}(.{10}))/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '!x', 'length' => 4_300];
        yield 'a length past the one the last character is looked for on' => ['pattern' => '/^(?!.{20000})b+.+\w*c/s', 'prefix' => 'b', 'pump' => 'b', 'suffix' => '', 'length' => 20_500];
        yield 'as many before the end, past that one' => ['pattern' => '/^(?=.{0,20000}$)b+.+\w*c/s', 'prefix' => '', 'pump' => 'b', 'suffix' => '', 'length' => 20_500];
        yield 'the length matched first' => ['pattern' => '/^.{2500}|^\w*\w*x/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '!x', 'length' => 2_600];
    }

    /**
     * PCRE2 looks for the "b" a match needs on 5,000 bytes, and its JIT on
     * 500,000: an attack a length written in the pattern stops between the
     * two costs in the interpreter alone. The JIT answers at once on each
     * text it is asked on, which does not tell that it does on all: its
     * number is not known, where it is told that there is none for the same
     * loop without the length, which runs out of its stack. PHP gives up on
     * both from 5,000 bytes on.
     */
    #[Test]
    public function test_a_text_tried_on_some_lengths_alone_costs_without_the_jit_alone(): void
    {
        $pattern = '/^(?=.{0,20000}$)(?:a|[^b])+b/s';
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, str_repeat('a', 10_000), 100_000), 'Oracle: ten thousand letters cost.');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, str_repeat('a', 30_000), 100_000), 'Oracle: three times as many do not.');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($pattern, str_repeat('a', 500_001), 100_000), 'Oracle: nor do those the JIT tries.');
        if (self::runsTheJit()) {
            $this->assertFalse(@preg_match('/^(?:a|[^b])+b/', str_repeat('a', 500_001)));
            $this->assertSame(\PREG_JIT_STACKLIMIT_ERROR, preg_last_error(), 'Oracle: without the length its stack ends first.');
        }

        foreach ([$pattern => NoRepetitions::NotKnown, '/^(?:a|[^b])+b/' => NoRepetitions::StoppedByLimits] as $asked => $none) {
            $interpreted = PcreInterpreter::pattern($asked);
            $this->assertSame(0, preg_match($interpreted, str_repeat('aa', 2_499)), 'Oracle: PHP answers at once on 4,998 bytes.');
            $this->assertFalse(@preg_match($interpreted, str_repeat('aa', 2_500)));
            $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: it gives up on 5,000.');

            $analysis = (new RedosAnalyzer())->analyze($asked);

            $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
            $this->assertSame('"aa" x n, n >= 2500'.match (true) {
                !self::runsTheJit() => ' (the JIT was not asked)',
                NoRepetitions::NotKnown === $none => ' (not known under the JIT)',
                default => ' without the JIT',
            }, $analysis->witness?->render());
            $this->assertSame([2_500, null], [$analysis->witness->minRepetitions, $analysis->witness->minRepetitionsUnderJit]);
            $this->assertSame([null, self::runsTheJit() ? $none : NoRepetitions::NotAsked], [$analysis->witness->noRepetitions, $analysis->witness->noRepetitionsUnderJit]);
            $this->assertFalse($analysis->isProvenSafe(), $analysis->headline());
        }
    }

    /**
     * A length the text is held to beside a loop that grows past it proves
     * the degree still.
     */
    #[Test]
    #[DataProvider('provideLengthsTheTextPasses')]
    public function test_a_length_the_attack_passes_keeps_its_degree(string $pattern, string $pump, string $suffix): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertGreaterThan(3 * PcreAttemptSteps::steps($counted, str_repeat($pump, 1_500).$suffix), PcreAttemptSteps::steps($counted, str_repeat($pump, 3_000).$suffix), 'Oracle: twice the text takes about four times the steps.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2], [$analysis->proof, $analysis->complexity, $analysis->degree], $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string}>
     */
    public static function provideLengthsTheTextPasses(): iterable
    {
        yield 'a length at least' => ['pattern' => '/^(?=.{1200})\w*\w*x/s', 'pump' => 'a', 'suffix' => '!x'];
        yield 'a bounded repeat after the loops' => ['pattern' => '/^\w*\w*;{1,30000}$/s', 'pump' => '0', 'suffix' => '!;'];
        yield 'a bounded repeat before them' => ['pattern' => '/^@{0,64}\w*\w*;$/', 'pump' => '0', 'suffix' => '!;'];
    }

    /**
     * The character a match starts with is not the one PCRE2 looks for after
     * it, though it is the same letter: an attempt pinned at its start does
     * not tell, for PCRE2 keeps no first character for an anchored pattern.
     */
    #[Test]
    #[DataProvider('provideRepeatedGroupsThatStartWithWhatTheyRequire')]
    public function test_the_witness_holds_what_the_search_looks_for_after_its_first_character(string $pattern, string $character): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $lacking = $character.str_repeat('00', 200);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted.'A', $lacking, 1_000), 'Oracle: the attempt pinned at the start costs more than 1,000 steps.');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $lacking, 1), 'Oracle: the search of PHP makes none.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial, 2], [$analysis->proof, $analysis->complexity, $analysis->degree], $analysis->headline());
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $attack = $analysis->witness->build(max(200, $analysis->witness->minRepetitions));
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $attack, 1_000), 'Oracle: the search costs more than 1,000 steps on '.$analysis->witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string, character: string}>
     */
    public static function provideRepeatedGroupsThatStartWithWhatTheyRequire(): iterable
    {
        yield 'a letter, twice or more' => ['pattern' => '/(?:x\d+\d[^b\n]*){2,}/', 'character' => 'x'];
        yield 'a quote, twice' => ['pattern' => '/(?:"[^"]*\w*){2}/', 'character' => '"'];
        yield 'a letter of two cases, under u' => ['pattern' => '/(?:x\d+\d[^b\n]*){3}/iu', 'character' => 'x'];
        yield 'an anchor in one branch' => ['pattern' => '/(?:<\d*\d*(?:$|;)?){2,}/', 'character' => '<'];
    }
}
