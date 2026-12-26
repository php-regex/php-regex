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

use PHPRegex\Redos\Backtrack\WitnessReplayer;
use PHPRegex\Redos\Confirmation;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\ConfirmationRunner;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 looks for the code unit a match requires before it tries an
 * anchored pattern only on a subject shorter than 5,000 code units: a
 * witness without that unit is rejected at once below, and backtracks
 * past it. The replay of such a witness goes past it too. The analysis
 * publishes a witness that holds the unit, which the engine backtracks on
 * whatever its length.
 *
 * Engine: PHP 8.4.26 / PCRE2 10.49, the interpreter ("(*NO_JIT)"),
 * pcre.backtrack_limit 100000 (the confirmation's default).
 */
final class RedosRequiredUnitCapReplayTest extends TestCase
{
    private const PATTERN = '#^<iframe(?:"[^"]*"|\'[^\']*\'|[^>])*>#i';

    private string|false $backtrackLimit = false;

    protected function setUp(): void
    {
        $this->backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '100000');
    }

    protected function tearDown(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }

    #[Test]
    public function test_engine_fact_the_witness_backtracks_only_past_the_anchored_cap(): void
    {
        // "<IFRAME" . "\"\"\"\"" x n . "!<iframe": 4,999 bytes at n = 1,246,
        // no ">" in it: rejected before any backtracking; 5,003 at 1,247.
        $witness = self::withoutTheUnit();
        $below = @preg_match(PcreInterpreter::pattern(self::PATTERN), $witness->build(1246));
        $past = @preg_match(PcreInterpreter::pattern(self::PATTERN), $witness->build(1247));
        $pastError = preg_last_error();

        // The witness the analysis publishes holds the ">": the engine
        // backtracks on it below the cap.
        $published = (new RedosAnalyzer())->analyze(self::PATTERN)->witness;
        $backtracked = $published instanceof RedosWitness ? @preg_match(PcreInterpreter::pattern(self::PATTERN), $published->build(32)) : null;
        $backtrackedError = preg_last_error();
        $this->limitsBack();

        $this->assertSame(0, $below);
        $this->assertFalse($past);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $pastError);
        $this->assertInstanceOf(RedosWitness::class, $published);
        $this->assertStringContainsString('>', $published->prefix.$published->pump.$published->suffix);
        $this->assertFalse($backtracked);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $backtrackedError);
    }

    #[Test]
    public function test_confirmed_replay_goes_past_the_required_code_unit_cap(): void
    {
        $analysis = (new RedosAnalyzer())->analyze(self::PATTERN, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $replayed = (new ConfirmationRunner())->confirm(self::PATTERN, new RedosAnalysis(RedosSeverity::Critical, 100, mode: RedosMode::Confirmed, complexity: RedosComplexity::Exponential, proof: RedosProof::Proven, witness: self::withoutTheUnit()), new ConfirmationOptions());
        $this->limitsBack();

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity);
        $this->assertTrue($analysis->replayed);
        $this->assertInstanceOf(Confirmation::class, $analysis->confirmation);
        $this->assertTrue($analysis->confirmation->confirmed);

        $this->assertTrue($replayed->confirmed);
        $this->assertGreaterThanOrEqual(5000, $replayed->samples[\count($replayed->samples) - 1]->inputLength);
    }

    /**
     * An unanchored pattern is looked for its required code unit up to
     * 5,000,000 code units: a witness without it is never backtracked on.
     * The replay weaves in the literal every match ends with, ahead of the
     * attack (PHP 8.4.27 / PCRE2 10.49, interpreter: '"' x 64 answers in
     * 0.01 ms, "!" . "a" x 20 runs into the backtrack limit).
     */
    #[Test]
    public function test_confirmed_replay_weaves_in_the_literal_every_match_ends_with(): void
    {
        $pattern = '/([\\d\\D]+)+!/';
        $quoted = @preg_match(PcreInterpreter::pattern($pattern), str_repeat('"', 64));
        $attacked = @preg_match(PcreInterpreter::pattern($pattern), '!'.str_repeat('a', 20));

        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->limitsBack();

        $this->assertSame(0, $quoted);
        $this->assertFalse($attacked);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity);
        $this->assertTrue($analysis->replayed);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertStringContainsString('!', $analysis->witness->build(1));
    }

    /**
     * A replay that runs out of work before the cap stops there: no sample
     * past it, the verdict not reproduced.
     */
    #[Test]
    public function test_replay_out_of_work_stops_before_the_cap(): void
    {
        $analysis = (new RedosAnalyzer())->analyze('/^(-?[a-z]+){1,7}\.json$/i', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low, new ConfirmationOptions(backtrackLimit: 50_000_000)));
        $this->limitsBack();

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertFalse($analysis->replayed);
        $confirmation = $analysis->confirmation;
        $this->assertInstanceOf(Confirmation::class, $confirmation);
        foreach ($confirmation->samples as $sample) {
            $this->assertLessThan(5000, $sample->inputLength);
        }
    }

    /**
     * The replay also runs the call without $matches, which PHP retries
     * after an empty match: it reproduces the same failure.
     */
    #[Test]
    public function test_replay_runs_the_call_without_matches(): void
    {
        [$confirmation] = (new WitnessReplayer())->replay(
            '/(a+)+$/',
            [new RedosWitness('', 'a', '!', false)],
            new ConfirmationOptions(),
            true,
        );
        $this->limitsBack();

        $this->assertTrue($confirmation->confirmed);
        $this->assertSame(Confirmation::WITHOUT_MATCHES, $confirmation->note);
    }

    /**
     * A witness of no known length has the one the replay fails on, put down
     * to the least PHP pays from: it tries nothing on a text shorter than
     * the shortest match. The number of the JIT, which the replay does not
     * ask, stays as it is.
     */
    #[Test]
    #[DataProvider('provideWitnessesWithoutALength')]
    public function test_a_replay_that_fails_gives_its_length_to_a_witness_without_one(string $pattern, RedosWitness $witness, int $least): void
    {
        $this->limitsBack();
        $answers = [];
        foreach ([max(1, $least) - 1, max(64, $least)] as $repetitions) {
            @preg_match(PcreInterpreter::pattern($pattern), $witness->build($repetitions));
            $answers[] = preg_last_error();
        }

        $this->assertSame([\PREG_NO_ERROR, \PREG_BACKTRACK_LIMIT_ERROR], $answers, 'Oracle: PHP gives up on '.$pattern.' from there on.');

        [$confirmation, $reproduced] = (new WitnessReplayer())->replay($pattern, [$witness], new ConfirmationOptions(), false);

        $this->assertTrue($confirmation->confirmed);
        $this->assertInstanceOf(RedosWitness::class, $reproduced);
        $this->assertSame([$least, null], [$reproduced->minRepetitions, $reproduced->noRepetitions], $reproduced->render());
        $this->assertSame([$witness->minRepetitionsUnderJit, $witness->noRepetitionsUnderJit], [$reproduced->minRepetitionsUnderJit, $reproduced->noRepetitionsUnderJit]);
        $this->assertSame([$witness->prefix, $witness->pump, $witness->suffix, $witness->call], [$reproduced->prefix, $reproduced->pump, $reproduced->suffix, $reproduced->call]);
    }

    /**
     * @return iterable<string, array{pattern: string, witness: RedosWitness, least: int}>
     */
    public static function provideWitnessesWithoutALength(): iterable
    {
        $of = static fn (string $pump, string $suffix, int|NoRepetitions $number, int|NoRepetitions $underJit): RedosWitness => new RedosWitness('', $pump, $suffix, false, minRepetitions: $number, minRepetitionsUnderJit: $underJit);
        yield 'the first repetitions' => ['pattern' => '/^(\s+)+;/', 'witness' => $of(' ', '!;', NoRepetitions::NotKnown, NoRepetitions::NotAsked), 'least' => 0];
        yield 'the length of the shortest match, within 64 repetitions' => ['pattern' => '/^(\s+)+;([a-z]{25})\2/', 'witness' => $of(' ', '!;', NoRepetitions::NotKnown, NoRepetitions::NotKnown), 'least' => 50];
        yield 'the length of the shortest match' => ['pattern' => '/^(\s+)+;([a-z]{300})\2{7}/', 'witness' => $of(' ', '!;', NoRepetitions::NotKnown, 2_400), 'least' => 2_400];
        yield 'the length PCRE2 looks for the last character on' => ['pattern' => '/^(?:[^b]+)+b/', 'witness' => $of('!', '', NoRepetitions::NotAsked, NoRepetitions::NotAsked), 'least' => 5_000];
        yield 'a text attacked from its second character' => ['pattern' => '/(?<=x)(?:a|a)+b/', 'witness' => new RedosWitness('x', 'a', '!b', false, minRepetitions: NoRepetitions::NotKnown, minRepetitionsUnderJit: NoRepetitions::NotAsked), 'least' => 0];
        yield 'one the proof gave' => ['pattern' => '/^(?:[^b]+)+b/', 'witness' => $of('!', '', 5_000, 500_001), 'least' => 5_000];
    }

    /**
     * PHP counts its limit afresh at each start of a search: where none of
     * them gets to it, two thousand may take nearly as many steps each. The
     * length is asked for where the text is attacked from, and no more is
     * asked than the replay may take.
     */
    #[Test]
    public function test_a_length_is_not_asked_of_every_start_of_a_text(): void
    {
        $this->limitsBack();
        $pump = str_repeat('a', 30);
        $pattern = '/(?:'.$pump.'|'.$pump.'){1,13}$/';
        $text = str_repeat($pump, 64).'!';
        foreach ([0, 1_000] as $start) {
            $steps = PcreAttemptSteps::steps(PcreAttemptSteps::pinned($pattern), $text, $start);
            $this->assertGreaterThan(10_000, $steps, 'Oracle: an attempt takes many steps from there.');
            $this->assertLessThan(1_000_000, $steps, 'Oracle: and PHP ends on it.');
        }

        $witness = new RedosWitness('', $pump, '!', false, minRepetitions: NoRepetitions::NotKnown, minRepetitionsUnderJit: NoRepetitions::NotAsked);
        $reproduced = $confirmation = null;
        $seconds = CpuClock::time(static function () use ($pattern, $witness, &$reproduced, &$confirmation): void {
            [$confirmation, $reproduced] = (new WitnessReplayer())->replay($pattern, [$witness], new ConfirmationOptions(backtrackLimit: 1_000), false);
        });

        $this->assertTrue($confirmation?->confirmed);
        $this->assertSame($witness, $reproduced, 'PHP ends on the text at its default limits.');
        $this->assertLessThan(0.5, $seconds, \sprintf('%.2f s.', $seconds));
    }

    /**
     * A replay under lower limits than those of PHP fails on a length where
     * PHP may be out of room before, or go deeper than the replay did: the
     * length is asked for under both limits PHP sets by default, whatever
     * the reason none was known.
     *
     * @param int $error the one PHP stops with at its default limits, from 2,500 repetitions on
     */
    #[Test]
    #[DataProvider('provideLengthsPhpIsAskedUnderItsOwnLimits')]
    public function test_a_replay_under_lower_limits_gives_a_length_php_pays_from_alone(string $pattern, NoRepetitions $none, int $error): void
    {
        $this->limitsBack();
        $recursionLimit = (string) ini_get('pcre.recursion_limit');
        $answers = [];
        foreach ([[2_499, '100000'], [2_500, '100000'], [2_500, '10000']] as [$repetitions, $limit]) {
            ini_set('pcre.recursion_limit', $limit);
            @preg_match(PcreInterpreter::pattern($pattern), str_repeat('aa', $repetitions));
            $answers[] = preg_last_error();
        }

        ini_set('pcre.recursion_limit', $recursionLimit);
        $this->assertSame([\PREG_NO_ERROR, $error, \PREG_RECURSION_LIMIT_ERROR], $answers, 'Oracle: PHP stops so at its default limits, and at its recursion limit under the one of a replay.');
        $witness = new RedosWitness('', 'aa', '', false, minRepetitions: $none, minRepetitionsUnderJit: NoRepetitions::NotAsked);

        [$confirmation, $reproduced] = (new WitnessReplayer())->replay($pattern, [$witness], new ConfirmationOptions(backtrackLimit: 1_000), false);

        $this->assertTrue($confirmation->confirmed);
        $this->assertInstanceOf(RedosWitness::class, $reproduced);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR === $error ? [2_500, null] : [null, $none], [$reproduced->minRepetitions, $reproduced->noRepetitions], $reproduced->render());
        $this->assertSame(\PREG_RECURSION_LIMIT_ERROR === $error, $witness === $reproduced, 'The witness is left as it is where PHP is out of room.');
    }

    /**
     * @return iterable<string, array{pattern: string, none: NoRepetitions, error: int}>
     */
    public static function provideLengthsPhpIsAskedUnderItsOwnLimits(): iterable
    {
        $groups = static fn (int $count): string => '/^'.str_repeat('(', $count).'a|[^b]'.str_repeat(')', $count).'+b/';
        yield 'a wide class read again at each round' => ['pattern' => '/^(?:(?=[^;\x{100}-\x{200}\p{L}\p{N}\p{Lu}]*)(?:a|[^b]))+b/su', 'none' => NoRepetitions::NotKnown, 'error' => \PREG_BACKTRACK_LIMIT_ERROR];
        yield 'ten groups, not asked before' => ['pattern' => $groups(10), 'none' => NoRepetitions::NotAsked, 'error' => \PREG_BACKTRACK_LIMIT_ERROR];
        yield 'twenty groups, asked before' => ['pattern' => $groups(20), 'none' => NoRepetitions::NotKnown, 'error' => \PREG_RECURSION_LIMIT_ERROR];
        yield 'twenty-one groups, asked before' => ['pattern' => $groups(21), 'none' => NoRepetitions::NotKnown, 'error' => \PREG_RECURSION_LIMIT_ERROR];
        yield 'twenty-one groups, not asked before' => ['pattern' => $groups(21), 'none' => NoRepetitions::NotAsked, 'error' => \PREG_RECURSION_LIMIT_ERROR];
    }

    /**
     * A confirmed analysis asks for the length under both of PHP's default
     * limits, or less deep where the pattern holds more groups than a deep
     * run has the memory for: 50 MB on three hundred, and no length is said.
     */
    #[Test]
    #[DataProvider('provideConfirmedLengths')]
    public function test_a_confirmed_analysis_asks_as_deep_as_its_memory_lets_it(string $pattern, ?int $least): void
    {
        $this->limitsBack();
        $answers = [];
        foreach ([2_499, 2_500] as $repetitions) {
            @preg_match(PcreInterpreter::pattern($pattern), str_repeat('aa', $repetitions));
            $answers[] = preg_last_error();
        }

        $this->assertSame([\PREG_NO_ERROR, \PREG_BACKTRACK_LIMIT_ERROR], $answers, 'Oracle: PHP gives up from 2,500 repetitions on.');

        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low, new ConfirmationOptions(backtrackLimit: 500)));

        $this->assertTrue($analysis->replayed);
        $this->assertSame(['', 'aa', '', $least], [$analysis->witness?->prefix, $analysis->witness?->pump, $analysis->witness?->suffix, $analysis->witness?->minRepetitions], (string) $analysis->witness?->render());
    }

    /**
     * @return iterable<string, array{pattern: string, least: int|null}>
     */
    public static function provideConfirmedLengths(): iterable
    {
        yield 'a wide class read again at each round' => ['pattern' => '/^(?:(?=[^;\x{100}-\x{200}\p{L}\p{N}\p{Lu}]*)(?:a|[^b]))+b/su', 'least' => 2_500];
        yield 'three hundred groups' => ['pattern' => '/^(?:a|[^b])+b'.str_repeat('()', 300).'/', 'least' => null];
    }

    /**
     * The proof may not know a length for a pattern whose first way through
     * the text it cannot tell the end of; the replay does, and the sentence
     * says it.
     */
    #[Test]
    public function test_a_confirmed_analysis_says_the_length_its_replay_failed_on(): void
    {
        $this->limitsBack();
        $pattern = '/^(([^\w]+?\h{0,20}){2,}\p{L}*?)+?[ab]{1,40}(?:\h{1,4}\n*|(?:[a-z]+.{1,4}[^\w]+)*?-*){1,40}([a-z]{300})\g{-1}{7}\z/';
        $answers = [];
        foreach ([1_201, 1_202] as $repetitions) {
            @preg_match(PcreInterpreter::pattern($pattern), str_repeat('!!', $repetitions));
            $answers[] = preg_last_error();
        }

        $this->assertSame([\PREG_NO_ERROR, \PREG_BACKTRACK_LIMIT_ERROR], $answers, 'Oracle: PHP gives up from 1,202 repetitions on.');

        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low, new ConfirmationOptions(recursionLimit: 100_000)));

        $this->assertTrue($analysis->replayed);
        $this->assertSame(['', '!!', '', 1_202], [$analysis->witness?->prefix, $analysis->witness?->pump, $analysis->witness?->suffix, $analysis->witness?->minRepetitions], (string) $analysis->witness?->render());
    }

    /**
     * The caller's limit, put back before the assertions: an assertion may
     * run a regex of its own, which the replay's limit would stop.
     */
    private function limitsBack(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }

    /**
     * The witness without the ">" PCRE2 requires.
     */
    private static function withoutTheUnit(): RedosWitness
    {
        return new RedosWitness('<IFRAME', '""""', '!<iframe', false);
    }
}
