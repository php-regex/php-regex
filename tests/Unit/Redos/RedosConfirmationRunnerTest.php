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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\ConfirmationRunner;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RedosConfirmationRunnerTest extends TestCase
{
    use PcreGates;

    /**
     * Oracle: without the JIT, "^(a+)+$" over twenty-one "a" and a "!" fails
     * with no error under a billion backtracks, and takes tens of
     * milliseconds doing so: far past the one millisecond allowed here. The
     * run stops at the first length, before the longer one.
     */
    #[Test]
    public function test_a_run_slower_than_the_timeout_stops_timed_out_without_confirming(): void
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '1000000000');

        try {
            $oracle = preg_match('/(*NO_JIT)^(a+)+$/', str_repeat('a', 21).'!');
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }
        $this->assertSame(0, $oracle, 'The oracle matches, or gives up.');

        $confirmation = (new ConfirmationRunner())->confirm(
            '/^(a+)+$/',
            new RedosAnalysis(RedosSeverity::High, 8),
            new ConfirmationOptions(
                minInputLength: 22,
                maxInputLength: 23,
                steps: 2,
                iterations: 3,
                timeoutMs: 1.0,
                backtrackLimit: 1_000_000_000,
                recursionLimit: 1_000_000,
            ),
        );

        $this->assertTrue($confirmation->timedOut);
        $this->assertFalse($confirmation->confirmed);
        $this->assertNull($confirmation->evidence);
        $this->assertNull($confirmation->error);
        $this->assertCount(1, $confirmation->samples);
        $this->assertSame(22, $confirmation->samples[0]->inputLength);
        $this->assertGreaterThan(1.0, $confirmation->samples[0]->durationMs);
        $this->assertNull($confirmation->samples[0]->pregErrorCode);
    }

    /**
     * PCRE2 looks for the character every match requires before it tries
     * the pattern, and rejects a subject without it at once: the runs end
     * with it, after the character that fails the match. Oracle (JIT off,
     * the backtrack limit of the options): fifty letters then "!" are
     * rejected without an error, and give up at the limit with the ":"
     * after them, anchored or not.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsRequiringACharacter(): iterable
    {
        yield 'anchored, a colon before a reference' => ['pattern' => '/^(\d*)\1(?:\w+\s?)+:\1/'];
        yield 'unanchored, a colon before a reference' => ['pattern' => '/(\d*)\1(?:\w+\s?)+:\1/'];
    }

    #[Test]
    #[DataProvider('providePatternsRequiringACharacter')]
    public function test_a_run_holds_the_character_every_match_requires(string $pattern): void
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '100000');

        try {
            $without = @preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 50).'!');
            $withoutError = preg_last_error();
            $with = @preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 50).'!:');
            $withError = preg_last_error();
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }
        $this->assertSame([0, \PREG_NO_ERROR], [$without, $withoutError], 'Oracle: rejected at once without the colon.');
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$with, $withError], 'Oracle: gives up with it.');

        $confirmation = (new ConfirmationRunner())->confirm($pattern, new RedosAnalysis(RedosSeverity::Critical, 10));

        $this->assertTrue($confirmation->confirmed);
        $this->assertSame('backtrack_limit', $confirmation->evidence);

        $analysis = Regex::create(['cache' => null])->redos($pattern, new RedosOptions(RedosMode::Confirmed));

        $this->assertSame(RedosProof::Heuristic, $analysis->proof);
        $this->assertTrue($analysis->isConfirmed());
    }

    /**
     * A loop whose set starts at a control character is run on a printable
     * byte it reads, not on an "a" it leaves out: "\s" starts at the tab,
     * "\W" at NUL, and both read the space. A reference beside the loop puts
     * the pattern out of the model. A set of control characters alone,
     * "\R" and "\n", is run on its lowest byte, the newline. Oracle (JIT
     * off, the backtrack limit of the options): fifty "a" then "!" are
     * rejected without an error; fifty bytes of the set then a byte outside
     * it give up at the limit.
     *
     * @return iterable<string, array{pattern: string, run: string, end: string}>
     */
    public static function provideLoopsOverSetsStartingWithAControl(): iterable
    {
        yield 'nested runs of white space before a reference' => ['pattern' => '/^(\s+)+\1$/', 'run' => ' ', 'end' => '!'];
        yield 'nested runs of non-word characters before a reference' => ['pattern' => '/^(\W+)+\1a/', 'run' => ' ', 'end' => '0a'];
        yield 'a loop over line breaks alone' => ['pattern' => '/^(\d*)\1(?:\R|\n)*x/', 'run' => "\n", 'end' => '!x'];
    }

    #[Test]
    #[DataProvider('provideLoopsOverSetsStartingWithAControl')]
    public function test_a_run_repeats_a_byte_the_loop_reads(string $pattern, string $run, string $end): void
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '100000');

        try {
            $onLetters = @preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 50).'!');
            $onLettersError = preg_last_error();
            $onTheSet = @preg_match(PcreInterpreter::pattern($pattern), str_repeat($run, 50).$end);
            $onTheSetError = preg_last_error();
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }
        $this->assertSame([0, \PREG_NO_ERROR], [$onLetters, $onLettersError], 'Oracle: rejected at once on letters.');
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$onTheSet, $onTheSetError], 'Oracle: gives up on the set.');

        $analysis = Regex::create(['cache' => null])->redos($pattern, new RedosOptions(RedosMode::Confirmed));

        $this->assertSame(RedosProof::Heuristic, $analysis->proof);
        $this->assertTrue($analysis->isConfirmed(), $pattern.' is not confirmed.');
        $this->assertSame('backtrack_limit', $analysis->confirmation?->evidence);
    }

    /**
     * A run never holds more bytes than the length asked for: the character
     * every match requires is added only where a letter and the character
     * that fails the match still fit before it, and one byte holds the
     * letter alone. Oracle (JIT off, a backtrack limit of 100): twelve
     * letters then "!" are rejected without an error, and give up at the
     * limit with the ":" after them ("é" under u): the character is the
     * one every match requires.
     *
     * @return iterable<string, array{pattern: string, length: int, subject: string}>
     */
    public static function provideShortRuns(): iterable
    {
        yield 'one byte' => ['pattern' => '/^(\d*)\1(?:\w+\s?)+:\1/', 'length' => 1, 'subject' => 'a'];
        yield 'two bytes, no room for the colon' => ['pattern' => '/^(\d*)\1(?:\w+\s?)+:\1/', 'length' => 2, 'subject' => 'a!'];
        yield 'three bytes, the colon last' => ['pattern' => '/^(\d*)\1(?:\w+\s?)+:\1/', 'length' => 3, 'subject' => 'a!:'];
        yield 'three bytes, no room for a character of two' => ['pattern' => '/^(\d*)\1(?:\w+\s?)+é\1/u', 'length' => 3, 'subject' => 'aa!'];
        yield 'four bytes, a character of two last' => ['pattern' => '/^(\d*)\1(?:\w+\s?)+é\1/u', 'length' => 4, 'subject' => 'a!é'];
    }

    #[Test]
    #[DataProvider('provideShortRuns')]
    public function test_a_run_holds_no_more_bytes_than_its_length(string $pattern, int $length, string $subject): void
    {
        $required = str_ends_with($pattern, 'u') ? 'é' : ':';
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '100');

        try {
            $without = [@preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 12).'!'), preg_last_error()];
            $with = [@preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 12).'!'.$required), preg_last_error()];
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }
        $this->assertSame([0, \PREG_NO_ERROR], $without, 'Oracle: rejected at once without the character.');
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], $with, 'Oracle: tried with it.');

        $confirmation = (new ConfirmationRunner())->confirm(
            $pattern,
            new RedosAnalysis(RedosSeverity::Critical, 10),
            new ConfirmationOptions(minInputLength: $length, maxInputLength: $length, steps: 1, iterations: 1),
        );

        $this->assertCount(1, $confirmation->samples);
        $this->assertSame($subject, $confirmation->samples[0]->inputPreview);
        $this->assertSame(\strlen($subject), $confirmation->samples[0]->inputLength);
        $this->assertLessThanOrEqual($length, $confirmation->samples[0]->inputLength);
    }

    /**
     * A pattern holding "(*SKIP:NAME)" is replayed under the JIT, as PHP
     * runs it by default, and its confirmation says so. Oracle (JIT on, the
     * backtrack limit of the options): "(?:a|a)+" before a skip to a name no
     * mark sets gives up at the limit on fifty letters then "!", in well
     * under a millisecond.
     */
    #[Test]
    public function test_a_pattern_skipping_to_a_name_is_replayed_under_the_jit(): void
    {
        $pattern = '/(?:a|a)+(*SKIP:x)$/';
        if (true !== \constant('PCRE_JIT_SUPPORT')) {
            $this->assertSame(RedosSeverity::Critical, Regex::create(['cache' => null])->redos($pattern)->severity, 'A PCRE built without the JIT runs the pattern as it is.');

            return;
        }

        $limit = (string) \ini_get('pcre.backtrack_limit');
        $jit = (string) \ini_get('pcre.jit');
        \ini_set('pcre.backtrack_limit', '100000');
        \ini_set('pcre.jit', '1');

        try {
            $oracle = @preg_match("\f".$pattern, str_repeat('a', 50).'!');
            $oracleError = preg_last_error();
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
            \ini_set('pcre.jit', $jit);
        }
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$oracle, $oracleError], 'Oracle: the JIT gives up at the limit.');

        $start = hrtime(true);
        $confirmation = (new ConfirmationRunner())->confirm($pattern, new RedosAnalysis(RedosSeverity::Critical, 10));
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertTrue($confirmation->confirmed);
        $this->assertSame('backtrack_limit', $confirmation->evidence);
        $this->assertSame('1', $confirmation->jitSetting);
        $this->assertLessThan(5.0, $seconds);
        $this->assertSame($jit, (string) \ini_get('pcre.jit'), 'The ini is left as it was found.');
    }

    /**
     * A pattern that opens with "(*NO_JIT)" never runs under the JIT, its
     * "(*SKIP:NAME)" included: it is replayed without it, and its
     * confirmation says so. Oracle: the interpreter ends an anchored
     * attempt at a skip to a name no mark sets, in a few steps on fifty
     * letters as on eight, where the JIT, which ignores that skip, gives up
     * at the limit. Unanchored, the interpreter gives up too: it starts the
     * attempt again for each such skip it meets, each start counted alone,
     * so that a limit of 100,000 steps lets one take 40 seconds. The run is
     * given 10,000 at most, which the confirmation reports.
     */
    #[Test]
    #[DataProvider('provideSkipsToANameWithTheJitTurnedOff')]
    public function test_a_pattern_that_turns_the_jit_off_and_skips_to_a_name_is_replayed_without_it(string $pattern, bool $givesUp): void
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '10000');

        try {
            $oracle = @preg_match($pattern, str_repeat('a', 50).'!');
            $oracleError = preg_last_error();
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }
        $this->assertSame($givesUp ? [false, \PREG_BACKTRACK_LIMIT_ERROR] : [0, \PREG_NO_ERROR], [$oracle, $oracleError], 'Oracle: the interpreter.');

        $confirmation = (new ConfirmationRunner())->confirm($pattern, new RedosAnalysis(RedosSeverity::Critical, 10));

        $this->assertSame([$givesUp, '0', 10000], [$confirmation->confirmed, $confirmation->jitSetting, $confirmation->backtrackLimit]);
        $this->assertSame($givesUp ? 'backtrack_limit' : null, $confirmation->evidence);
    }

    /**
     * @return iterable<string, array{pattern: string, givesUp: bool}>
     */
    public static function provideSkipsToANameWithTheJitTurnedOff(): iterable
    {
        yield 'anchored' => ['pattern' => '/(*NO_JIT)^(?:a|a)+(*SKIP:x)$/', 'givesUp' => false];
        yield 'anchored, after another option' => ['pattern' => '/(*UTF)(*NO_JIT)^(?:a|a)+(*SKIP:x)$/', 'givesUp' => false];
        yield 'unanchored' => ['pattern' => '/(*NO_JIT)(?:a|a)+(*SKIP:x)$/', 'givesUp' => true];
    }

    /**
     * A pattern holding "(*SKIP:NAME)" and a call that returns groups is
     * replayed without the JIT where the running PCRE2 is 10.47 to 10.49,
     * whose JIT writes out of bounds on a possessive group such a call
     * returns (advisory GHSA-xp6h-2mfg-88g9), and its confirmation says
     * so. Oracle (10,000 steps, the most of a run without the JIT): the
     * interpreter gives up at the limit on fifty letters then "!", and the JIT brings
     * PHP down on "(a(?R(1)))*+b".
     */
    #[Test]
    public function test_a_pattern_skipping_to_a_name_that_holds_a_call_returning_groups_is_replayed_without_the_jit_of_pcre2_10_47_to_10_49(): void
    {
        $pattern = '/(?:a|a)+(*SKIP:x)$(?(DEFINE)(c(?1(1))))/';
        $this->requiresPcre2('10.47', $pattern);

        $running = PcreTarget::runtime();
        $writesOutOfBounds = !$running->pcreAtLeast('10.50');
        if ($writesOutOfBounds && self::runsTheJit()) {
            $this->assertFalse(JitInAFreshProcess::answers('/(a(?R(1)))*+b/', 'aaab'), 'Oracle: the JIT brings PHP down.');
        }

        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '10000');

        try {
            $oracle = @preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 50).'!');
            $oracleError = preg_last_error();
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$oracle, $oracleError], 'Oracle: the interpreter gives up at the limit.');

        $confirmation = (new ConfirmationRunner())->confirm($pattern, new RedosAnalysis(RedosSeverity::Critical, 10));

        $this->assertTrue($confirmation->confirmed);
        $this->assertSame('backtrack_limit', $confirmation->evidence);
        $this->assertSame($writesOutOfBounds ? '0' : '1', $confirmation->jitSetting);

        // The JIT oracle needs a PCRE2 whose JIT faults, the JIT on.
        $this->requiresJit($pattern);
    }

    /**
     * A pattern holding "(*SKIP:NAME)" and a back reference repeated with a
     * possessive count range is replayed without the JIT where the running
     * PCRE2 is 10.48 or 10.49, whose JIT may leave out the room for the
     * count and write past its memory (advisory GHSA-q9x7-hgmq-fm6m), and
     * its confirmation says so. Oracle (10,000 steps, the most of a run
     * without the JIT): the interpreter gives up at the limit on fifty
     * letters then "!", and the JIT of those releases brings PHP down on
     * "(a+)\1{2,}+" before a byte of zero and "a", read without case.
     */
    #[Test]
    public function test_a_pattern_skipping_to_a_name_that_holds_a_possessive_reference_range_is_replayed_without_the_jit_of_pcre2_10_48_and_10_49(): void
    {
        $pattern = '/(?:a|a)+(*SKIP:x)$(?(DEFINE)(b)\1{2,}+)/';

        $running = PcreTarget::runtime();
        $writesOutOfBounds = $running->pcreAtLeast('10.48') && !$running->pcreAtLeast('10.50');
        if ($writesOutOfBounds && self::runsTheJit()) {
            $this->assertFalse(JitInAFreshProcess::answers('/(*NO_START_OPT)(a+)\1{2,}+\x00a/iu', 'aaab'), 'Oracle: the JIT brings PHP down.');
        }

        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '10000');

        try {
            $oracle = @preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 50).'!');
            $oracleError = preg_last_error();
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$oracle, $oracleError], 'Oracle: the interpreter gives up at the limit.');

        $confirmation = (new ConfirmationRunner())->confirm($pattern, new RedosAnalysis(RedosSeverity::Critical, 10));

        $this->assertTrue($confirmation->confirmed);
        $this->assertSame('backtrack_limit', $confirmation->evidence);
        $this->assertSame($writesOutOfBounds ? '0' : '1', $confirmation->jitSetting);

        // The JIT oracle needs a PCRE2 whose JIT faults, the JIT on.
        $this->requiresJit($pattern);
    }

    /**
     * A pattern without delimiters confirms nothing: its flags read as none,
     * and each run reports the compile error PHP gives (preg_match('abc', '')
     * is false, preg_last_error() 1).
     */
    #[Test]
    public function test_a_pattern_without_delimiters_runs_with_no_flags_and_confirms_nothing(): void
    {
        $confirmation = (new ConfirmationRunner())->confirm(
            'abc',
            new RedosAnalysis(RedosSeverity::High, 8),
            new ConfirmationOptions(minInputLength: 2, maxInputLength: 3, steps: 2, iterations: 1, timeoutMs: 10_000.0),
        );

        // A wide timeout: under load, a narrow one stops the run after the
        // first sample.
        $this->assertFalse($confirmation->confirmed);
        $this->assertCount(2, $confirmation->samples);
        $this->assertSame(\PREG_INTERNAL_ERROR, $confirmation->samples[0]->pregErrorCode);
    }
}
