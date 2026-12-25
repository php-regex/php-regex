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

namespace PHPRegex\Tests\Unit\Cli;

use PHPRegex\Cli\Command\RedosArguments;
use PHPRegex\Cli\Command\RedosInput;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The input built for a pattern is one its witness costs on, within 64 KiB:
 * a quadratic attempt on five million bytes does not end. Where the attack
 * needs more, the length it needs is said, and it is not run.
 */
final class RedosGeneratedInputTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideAttacksThatNeedALongText')]
    public function test_an_attack_that_needs_a_long_text_is_not_run_and_its_length_is_said(string $pattern): void
    {
        $regex = Regex::create();
        $witness = $regex->redos($pattern)->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $this->assertNotNull($witness->minRepetitions, $witness->render());
        $counted = PcreAttemptSteps::counted($pattern);
        $least = $witness->build($witness->minRepetitions);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $least, 1_000), 'Oracle: the attack costs on it.');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $witness->build($witness->minRepetitions - 1), 1_000), 'Oracle: and nothing on one repetition less.');

        $input = RedosInput::from(new RedosArguments($pattern), $regex);

        $this->assertInstanceOf(RedosInput::class, $input, $pattern);
        $this->assertLessThanOrEqual(64 * 1024, \strlen($input->subject));
        $this->assertSame('default', $input->source);
        $this->assertSame('a!', $input->subject);
        $this->assertSame('The attack needs an input of '.\strlen($least).' bytes, too long to run here; using default.', $input->note);
        $this->assertNull(RedosInput::forAnalysis($regex->redos($pattern), ''));
    }

    /**
     * PHP refuses the pattern, and no input is built for it.
     */
    #[Test]
    #[DataProvider('providePatternsWithoutDelimiters')]
    public function test_a_pattern_without_delimiters_runs_on_the_default_input(string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, 'color'), 'Oracle: PHP refuses '.$pattern.'.');

        $input = RedosInput::from(new RedosArguments($pattern), Regex::create());

        $this->assertInstanceOf(RedosInput::class, $input);
        $this->assertSame(['a!', 'default', 'Auto input unavailable; using default.'], [$input->subject, $input->source, $input->note]);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsWithoutDelimiters(): iterable
    {
        yield 'none' => ['pattern' => 'color'];
        yield 'one that is never closed' => ['pattern' => '/color'];
    }

    /**
     * Under the JIT, PHP's default, PCRE2 looks for the last character on a
     * tenth of that: the length said is the one the run needs.
     */
    #[Test]
    #[DataProvider('provideAttacksThatNeedALongText')]
    public function test_the_length_said_under_the_jit_is_the_one_the_jit_needs(string $pattern): void
    {
        $regex = Regex::create();
        $witness = $regex->redos($pattern)->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        // Where no JIT runs, none is asked, and the length without it is told.
        $least = $witness->minRepetitionsUnderJit ?? $witness->minRepetitions;
        $this->assertNotNull($least, $witness->render());
        $this->assertSame(self::runsTheJit(), null !== $witness->minRepetitionsUnderJit, $witness->render());
        $attack = $witness->build($least);
        if (self::runsTheJit()) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit($pattern, $attack, 300), 'Oracle: the attack costs on it.');
            $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($pattern, $witness->build($least - 1), 300), 'Oracle: and nothing on one repetition less.');
        }

        $input = RedosInput::from(new RedosArguments($pattern), $regex, true);

        $this->assertInstanceOf(RedosInput::class, $input, $pattern);
        $this->assertSame(['default', 'a!'], [$input->source, $input->subject]);
        $this->assertSame('The attack needs an input of '.\strlen($attack).' bytes'.(self::runsTheJit() ? '' : ' without the JIT').', too long to run here; using default.', $input->note);
    }

    /**
     * An anchored search costs from 5,000 bytes on in the interpreter, and
     * from 500,001 under the JIT, where a run on the first says nothing.
     */
    #[Test]
    public function test_a_run_under_the_jit_says_from_when_an_anchored_attack_costs(): void
    {
        $pattern = '/^color\s*:\s*[^;]+;/';
        $regex = Regex::create();
        $interpreted = RedosInput::from(new RedosArguments($pattern), $regex);
        $this->assertInstanceOf(RedosInput::class, $interpreted);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreAttemptSteps::counted($pattern), $interpreted->subject, 1_000), 'Oracle: the interpreter pays for it.');
        if (self::runsTheJit()) {
            $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($pattern, $interpreted->subject, 300), 'Oracle: the JIT does not.');
        }

        $this->assertNull($interpreted->note);
        $compiled = RedosInput::from(new RedosArguments($pattern), $regex, true);
        $this->assertInstanceOf(RedosInput::class, $compiled);
        $this->assertSame(['auto', $interpreted->subject], [$compiled->source, $compiled->subject]);
        $this->assertSame(self::runsTheJit() ? 'The JIT tries this attack from 500001 bytes on: --jit 0 shows what this input costs without it.' : 'The JIT was not asked from which length the attack costs: --jit 0 shows what this input costs without it.', $compiled->note);
        $loop = '/^(?:a|a)*c/';
        $short = RedosInput::from(new RedosArguments($loop), $regex, true);
        $this->assertInstanceOf(RedosInput::class, $short);
        foreach (self::runsTheJit() ? [$loop, PcreInterpreter::pattern($loop)] : [PcreInterpreter::pattern($loop)] as $asked) {
            $this->assertFalse(@preg_match($asked, $short->subject));
            $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: '.$asked.' gives up on it at PHP\'s default limits.');
        }
        $this->assertSame(['auto', null], [$short->source, $short->note], 'An attack that costs at once needs no note.');
    }

    /**
     * The JIT that runs here is not the one of another release: its answers
     * are not asked for, and the note says so, or of which engine it speaks.
     */
    #[Test]
    #[DataProvider('provideAttacksTheJitIsNotAskedOn')]
    public function test_a_run_under_a_jit_that_was_not_asked_says_so(string $pattern, string $pump, int $least, int $error, string $source, int $length, ?string $note): void
    {
        $witness = Regex::create()->redos($pattern)->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertSame($pump, $witness->pump);
        if ($least > 1) {
            $this->assertSame(0, preg_match($interpreted, $witness->build($least - 1)), 'Oracle: nothing on one repetition less.');
        }
        ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertFalse(@preg_match($interpreted, $witness->build(max(20, $least))));
            $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: a thousand steps on those.');
            ini_set('pcre.backtrack_limit', '1000000');
            if (\PREG_RECURSION_LIMIT_ERROR === $error) {
                $this->assertFalse(@preg_match($interpreted, $witness->build($least)));
                $this->assertSame($error, preg_last_error(), 'Oracle: PHP runs out of room first.');
            }
        } finally {
            ini_restore('pcre.backtrack_limit');
        }

        $input = RedosInput::from(new RedosArguments($pattern), Regex::create(['pcre_version' => '10.38']), true);

        $this->assertInstanceOf(RedosInput::class, $input);
        $this->assertSame([$source, $length, $note], [$input->source, \strlen($input->subject), $input->note]);
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, least: int, error: int, source: string, length: int, note: string|null}>
     */
    public static function provideAttacksTheJitIsNotAskedOn(): iterable
    {
        yield 'one that costs from 5,000 bytes on' => ['pattern' => '/^<[\w-]+[^>]*>/', 'pump' => '-', 'least' => 4_999, 'error' => \PREG_BACKTRACK_LIMIT_ERROR, 'source' => 'auto', 'length' => 5_000, 'note' => 'The JIT was not asked from which length the attack costs: --jit 0 shows what this input costs without it.'];
        yield 'one that costs from the first repetitions on' => ['pattern' => '/^(?:a|a)*c/', 'pump' => 'aa', 'least' => 0, 'error' => \PREG_BACKTRACK_LIMIT_ERROR, 'source' => 'auto', 'length' => 66, 'note' => null];
        yield 'one too long to run' => ['pattern' => '/<[\w-]+[^>]*>/', 'pump' => '-', 'least' => 4_999_999, 'error' => \PREG_BACKTRACK_LIMIT_ERROR, 'source' => 'default', 'length' => 2, 'note' => 'The attack needs an input of 5000000 bytes without the JIT, too long to run here; using default.'];
        yield 'one the limits stop on every length' => ['pattern' => '/(?:.|\s)*?;/s', 'pump' => '  ', 'least' => 2_500_000, 'error' => \PREG_RECURSION_LIMIT_ERROR, 'source' => 'default', 'length' => 2, 'note' => 'PHP\'s default limits stop the attack without the JIT on every length; using default.'];
    }

    /**
     * An attack of no known length is not run on one that may cost nothing.
     */
    #[Test]
    public function test_an_attack_of_no_known_length_is_not_run(): void
    {
        $pattern = '/^(([^\w]+?\h{0,20}){2,}\p{L}*?)+?[ab]{1,40}(?:\h{1,4}\n*|(?:[a-z]+.{1,4}[^\w]+)*?-*){1,40}([a-z]{300})\g{-1}{7}\z/';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), str_repeat('!!', 1_000)), 'Oracle: a thousand repetitions cost nothing.');
        $regex = Regex::create();
        $this->assertSame(NoRepetitions::NotKnown, $regex->redos($pattern)->witness?->noRepetitions);

        foreach ([true, false] as $underJit) {
            $input = RedosInput::from(new RedosArguments($pattern), $regex, $underJit);

            $this->assertInstanceOf(RedosInput::class, $input);
            $this->assertSame(['default', 'a!', 'No input is known to show the attack without the JIT; using default.'], [$input->source, $input->subject, $input->note]);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideAttacksThatNeedALongText(): iterable
    {
        yield 'what stands in parentheses' => ['pattern' => '/\(\s*[^)]*\)/'];
        yield 'a word before a letter' => ['pattern' => '/b[^c]*\w*c/s'];
        yield 'a quoted string' => ['pattern' => '/"[^"]*\w*"/'];
        yield 'what stands in brackets' => ['pattern' => '/\[[^\]]*\w*\]/'];
        yield 'a tag that ends in spaces' => ['pattern' => '/<a[^>]*\s*>/'];
        yield 'the link of a tag' => ['pattern' => '/<a[^>]*href=[^>]*>/'];
        yield 'a variable of a template' => ['pattern' => '/\$\{\s*(\w+)[^}]*\}/'];
    }

    /**
     * A witness that costs from 5,000 bytes on is run on as many.
     */
    #[Test]
    public function test_an_attack_that_needs_a_text_within_the_limit_is_run_on_it(): void
    {
        $pattern = '/^\(\s*[^)]*\)/';
        $input = RedosInput::from(new RedosArguments($pattern), Regex::create());

        $this->assertInstanceOf(RedosInput::class, $input);
        $this->assertSame('auto', $input->source);
        $this->assertNull($input->note);
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $input->subject, 1_000), 'Oracle: the attack costs on it.');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, substr($input->subject, 0, -1), 1_000), 'Oracle: and nothing on a byte less.');
        $this->assertSame(5_000, \strlen($input->subject));
    }

    /**
     * A thousand repetitions of a pump of 66 bytes weigh more than the
     * limit: as many as fit are built, which still cost.
     */
    #[Test]
    #[DataProvider('provideLongPumps')]
    public function test_a_long_pump_is_repeated_as_many_times_as_fit(string $pattern, int $pump): void
    {
        $regex = Regex::create();
        $analysis = $regex->redos($pattern);
        $this->assertSame($pump, \strlen($analysis->witness->pump ?? ''), $analysis->headline());

        $input = RedosInput::forAnalysis($analysis, '');

        $this->assertNotNull($input);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreAttemptSteps::counted($pattern), $input, 1_000), 'Oracle: the attack costs on it.');
        $this->assertLessThanOrEqual(64 * 1024, \strlen($input));
        $this->assertGreaterThan(64 * 1024 - 2 * $pump, \strlen($input), 'No repetition that fits is left out.');
        $this->assertSame([$input, 'auto', null], self::built($pattern, $regex));
    }

    /**
     * @return iterable<string, array{pattern: string, pump: int}>
     */
    public static function provideLongPumps(): iterable
    {
        $word = str_repeat('a', 65).'b';
        yield 'sixty-six bytes, a square' => ['pattern' => '/^(?:'.$word.')*(?:'.$word.')*$/', 'pump' => 66];
        $word = str_repeat('a', 299).'b';
        yield 'three hundred bytes, a square' => ['pattern' => '/^(?:'.$word.')*(?:'.$word.')*$/', 'pump' => 300];
    }

    /**
     * @return array{string, string, string|null}|null
     */
    private static function built(string $pattern, Regex $regex): ?array
    {
        $input = RedosInput::from(new RedosArguments($pattern), $regex);

        return $input instanceof RedosInput ? [$input->value, $input->source, $input->note] : null;
    }
}
