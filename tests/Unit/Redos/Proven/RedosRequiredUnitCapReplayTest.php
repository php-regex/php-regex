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
        yield 'one the proof gave' => ['pattern' => '/^(?:[^b]+)+b/', 'witness' => $of('!', '', 5_000, 500_001), 'least' => 5_000];
    }

    /**
     * A replay under a lower backtrack limit than the one of PHP fails where
     * PHP is out of room before: no length is said for it, whatever the
     * reason none was known.
     */
    #[Test]
    #[DataProvider('provideRepetitionsPhpHasNoRoomFor')]
    public function test_a_replay_under_a_lower_limit_gives_no_length_php_pays_from(int $groups, NoRepetitions $none): void
    {
        $this->limitsBack();
        $pattern = '/^'.str_repeat('(', $groups).'a|[^b]'.str_repeat(')', $groups).'+b/';
        $this->assertSame(0, @preg_match(PcreInterpreter::pattern($pattern), str_repeat('aa', 2_499)));
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), str_repeat('aa', 2_500)));
        $this->assertSame(\PREG_RECURSION_LIMIT_ERROR, preg_last_error(), 'Oracle: PHP stops at its recursion limit first.');
        $witness = new RedosWitness('', 'aa', '', false, minRepetitions: $none, minRepetitionsUnderJit: NoRepetitions::NotAsked);

        [$confirmation, $reproduced] = (new WitnessReplayer())->replay($pattern, [$witness], new ConfirmationOptions(backtrackLimit: 1_000), false);

        $this->assertTrue($confirmation->confirmed);
        $this->assertSame($witness, $reproduced);
    }

    /**
     * @return iterable<string, array{groups: int, none: NoRepetitions}>
     */
    public static function provideRepetitionsPhpHasNoRoomFor(): iterable
    {
        yield 'twenty groups, asked before' => ['groups' => 20, 'none' => NoRepetitions::NotKnown];
        yield 'twenty-one groups, asked before' => ['groups' => 21, 'none' => NoRepetitions::NotKnown];
        yield 'twenty-one groups, not asked before' => ['groups' => 21, 'none' => NoRepetitions::NotAsked];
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
