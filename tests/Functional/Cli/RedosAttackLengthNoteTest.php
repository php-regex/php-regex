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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\Command\RedosCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Output;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "regex redos" says from which length an attack costs where the input it
 * builds is shorter: the length for the engine the run uses, and none where
 * no run showed one.
 */
final class RedosAttackLengthNoteTest extends TestCase
{
    use PcreGates;

    /**
     * A pattern that opens with "(*NO_JIT)" runs in the interpreter whatever
     * "--jit" says, and its lengths are those of the interpreter.
     */
    #[Test]
    #[DataProvider('providePatternsRunWithoutTheJit')]
    public function test_a_pattern_that_turns_the_jit_off_is_run_and_told_as_the_interpreter_does(string $pattern, int $least, string $attack, string $source, ?string $note): void
    {
        // Each run of a repeat counted, for PCRE2 may read one in a step.
        $counted = str_replace('(*NO_JIT)', '(*NO_JIT)(*NO_AUTO_POSSESS)', $pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, str_pad($attack, $least - 1, $attack[-1]), 1_000), 'Oracle: '.$pattern.' stops at once on a byte less.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, str_pad($attack, $least, $attack[-1]), 1_000), 'Oracle: it is tried from there on.');
        foreach (['1', '0'] as $jit) {
            $input = $this->inputOf($pattern, $jit);

            $this->assertSame([$source, $note], [$input['source'] ?? null, $input['note'] ?? null], '--jit '.$jit);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, least: int, attack: string, source: string, note: string|null}>
     */
    public static function providePatternsRunWithoutTheJit(): iterable
    {
        yield 'at the start' => ['pattern' => '/(*NO_JIT)^color\s*:\s*[^;]+;/', 'least' => 5_000, 'attack' => 'color: ', 'source' => 'auto', 'note' => null];
        yield 'from any start' => ['pattern' => '/(*NO_JIT)<[\w-]+[^>]*>/', 'least' => 5_000_000, 'attack' => '<-', 'source' => 'default', 'note' => 'The attack needs an input of 5000000 bytes, too long to run here; using default.'];
        yield 'after another option' => ['pattern' => '/(*ANYCRLF)(*NO_JIT)^<[\w-]+[^>]*>/', 'least' => 5_000, 'attack' => '<-', 'source' => 'auto', 'note' => null];
    }

    /**
     * The JIT looks for the last character on 500,000 bytes, and has no room
     * for a round of the loop for each of 500,001.
     */
    #[Test]
    public function test_an_attack_the_jit_has_no_room_for_says_what_shows_its_cost(): void
    {
        $pattern = '/^(?:a|[^b])+b/';
        $this->assertFalse(@preg_match('/(*NO_JIT)^(?:a|[^b])+b/', str_repeat('a', 5_000)));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: the interpreter gives up on 5,000 bytes.');
        if (self::runsTheJit()) {
            foreach ([5_000 => \PREG_NO_ERROR, 500_000 => \PREG_NO_ERROR, 500_001 => \PREG_JIT_STACKLIMIT_ERROR, 1_000_000 => \PREG_JIT_STACKLIMIT_ERROR] as $bytes => $error) {
                $this->assertSame(\PREG_NO_ERROR === $error ? 0 : false, @preg_match($pattern, str_repeat('a', $bytes)));
                $this->assertSame($error, preg_last_error(), 'Oracle: the JIT does on none, '.$bytes.' bytes.');
            }
        }

        $compiled = $this->inputOf($pattern, '1');
        $this->assertSame(['auto', 5_000, 'From which length the attack costs under the JIT is not known: --jit 0 shows what this input costs without it.'], [$compiled['source'] ?? null, $compiled['final_length'] ?? null, $compiled['note'] ?? null]);
        $interpreted = $this->inputOf($pattern, '0');
        $this->assertSame(['auto', 5_000, null], [$interpreted['source'] ?? null, $interpreted['final_length'] ?? null, $interpreted['note'] ?? null]);
    }

    /**
     * The JIT is asked on 500,040 bytes, and answers for the first steps
     * alone: whether its stack holds the twelve thousand rounds of the loop
     * is not known, and is not said to be otherwise.
     */
    #[Test]
    public function test_an_attack_of_no_known_length_under_the_jit_says_so(): void
    {
        $pattern = '/^(?:[^;]{40})+[^;]+;/';
        $answers = static fn (string $asked, int ...$rounds): array => array_map(static fn (int $repeated): int|false => PcreAttemptSteps::searchUnderLimit($asked, str_repeat('!', 40 * $repeated), 64), $rounds);
        $this->assertSame([0, false], $answers('/(*NO_JIT)^(?:[^;]{40})+[^;]+;/', 124, 125), 'Oracle: the interpreter pays from 5,000 bytes on.');
        if (self::runsTheJit()) {
            $this->assertSame([0, 0, false], $answers($pattern, 125, 12_500, 12_501), 'Oracle: the JIT does not on 500,000.');
        }

        $compiled = $this->inputOf($pattern, '1');
        $this->assertSame(['auto', 40_000, 'From which length the attack costs under the JIT is not known: --jit 0 shows what this input costs without it.'], [$compiled['source'] ?? null, $compiled['final_length'] ?? null, $compiled['note'] ?? null]);
        $interpreted = $this->inputOf($pattern, '0');
        $this->assertSame(['auto', 40_000, null], [$interpreted['source'] ?? null, $interpreted['final_length'] ?? null, $interpreted['note'] ?? null]);
    }

    /**
     * From 5,000,000 bytes on, the length the interpreter needs, the loop
     * goes past the recursion limit first.
     */
    #[Test]
    public function test_an_attack_the_default_limits_stop_is_not_run_and_no_length_is_said(): void
    {
        $pattern = '/(?:.|\s)*?;/s';
        $this->assertSame(0, preg_match('/(*NO_JIT)(?:.|\s)*?;/s', str_repeat(' ', 4_999_999)), 'Oracle: the interpreter stops at once.');
        $this->assertFalse(@preg_match('/(*NO_JIT)(?:.|\s)*?;/s', str_repeat(' ', 5_000_000)));
        $this->assertSame(\PREG_RECURSION_LIMIT_ERROR, preg_last_error(), 'Oracle: then at its recursion limit.');
        if (self::runsTheJit()) {
            $this->assertSame(0, preg_match($pattern, str_repeat(' ', 500_000)), 'Oracle: the JIT stops at once.');
            $this->assertFalse(@preg_match($pattern, str_repeat(' ', 500_001)));
            $this->assertSame(\PREG_JIT_STACKLIMIT_ERROR, preg_last_error(), 'Oracle: then at the end of its stack.');
        }

        foreach (['1', '0'] as $jit) {
            $input = $this->inputOf($pattern, $jit);

            $this->assertSame(['default', 'No input is known to show the attack; using default.'], [$input['source'] ?? null, $input['note'] ?? null], '--jit '.$jit);
        }
    }

    /**
     * "--jit 0" turns the JIT off for the analysis too: a length known under
     * the JIT alone is not asked for, and no input is known to show the
     * attack without it.
     */
    #[Test]
    public function test_a_length_known_under_the_jit_alone_is_said_of_a_run_under_it(): void
    {
        $pattern = '/(?:[^;]{90}(?:[^;]|[^;]))*[^;]{0,99};/';
        $this->assertFalse(@preg_match('/(*NO_JIT)(?:[^;]{90}(?:[^;]|[^;]))*[^;]{0,99};/', str_repeat('!', 5_000_100)));
        $this->assertSame(\PREG_RECURSION_LIMIT_ERROR, preg_last_error(), 'Oracle: the interpreter runs out of room on five million bytes.');
        $underJit = 'No input is known to show the attack; using default.';
        // "--jit 1" turns the JIT on for the run where the setting is off.
        $setting = ini_get('pcre.jit');
        if (false !== $setting) {
            try {
                ini_set('pcre.jit', '1');
                $answers = array_map(static fn (int $repetitions): array => [@preg_match($pattern, str_repeat('!', 91 * $repetitions)), preg_last_error()], [5_494, 5_495]);
            } finally {
                ini_set('pcre.jit', $setting);
            }

            $this->assertSame([[0, \PREG_NO_ERROR], [false, \PREG_BACKTRACK_LIMIT_ERROR]], $answers, 'Oracle: the JIT stops at once on 5,494 repetitions, and gives up on 5,495.');
            $underJit = 'The attack needs an input of 500045 bytes, too long to run here; using default.';
        }

        foreach (['1' => $underJit, '0' => 'No input is known to show the attack; using default.'] as $jit => $note) {
            $input = $this->inputOf($pattern, (string) $jit);

            $this->assertSame(['default', $note], [$input['source'] ?? null, $input['note'] ?? null], '--jit '.$jit);
        }
    }

    /**
     * A thousand repetitions cost under both engines, with as many steps as
     * characters at least: the input shows the attack, and nothing is said
     * of the length the JIT needs, which was not asked.
     */
    #[Test]
    public function test_an_attack_that_grows_from_the_first_repetitions_carries_no_note(): void
    {
        $pattern = '/^\w*\w*!/';
        $text = str_repeat('0', 1_000).'"!';
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit('/(*NO_JIT)^\w*\w*!/', $text, 1_000), 'Oracle: the interpreter takes a thousand steps.');
        if (self::runsTheJit()) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit($pattern, $text, 1_000), 'Oracle: so does the JIT.');
        }

        foreach (['1', '0'] as $jit) {
            $input = $this->inputOf($pattern, $jit);

            $this->assertSame(['auto', 1_002, null], [$input['source'] ?? null, $input['final_length'] ?? null, $input['note'] ?? null], '--jit '.$jit);
        }
    }

    /**
     * What the JSON of the command says of the input it built.
     *
     * @return array<mixed>
     */
    private function inputOf(string $pattern, string $jit): array
    {
        $level = ob_get_level();
        ob_start();

        try {
            $exitCode = (new RedosCommand())->run(new Input('redos', [$pattern, '--jit', $jit, '--iterations', '1', '--warmup', '0', '--format', 'json'], new GlobalOptions(false, false, false, true, null, null), []), new Output(false, false));
            $buffer = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $this->assertSame(0, $exitCode, $buffer);
        $document = json_decode($buffer, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $input = $document['input'] ?? null;
        $this->assertIsArray($input, $buffer);

        return $input;
    }
}
