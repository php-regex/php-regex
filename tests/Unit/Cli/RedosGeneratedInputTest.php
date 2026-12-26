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
use PHPRegex\Redos\RedosConfidence;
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

        $text = $witness->build(max(20, $least));

        try {
            ini_set('pcre.backtrack_limit', '1000');
            $answer = [@preg_match($interpreted, $text), preg_last_error()];
        } finally {
            ini_restore('pcre.backtrack_limit');
        }

        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], $answer, 'Oracle: a thousand steps on those.');
        if (\PREG_RECURSION_LIMIT_ERROR === $error) {
            // The search of a quadratic attack does not end at the default limit.
            $this->assertSame([false, $error], [@preg_match($interpreted, $text), preg_last_error()], 'Oracle: PHP runs out of room first.');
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
        yield 'one PHP has no room for' => ['pattern' => '/(?:.|\s)*?;/s', 'pump' => '  ', 'least' => 2_500_000, 'error' => \PREG_RECURSION_LIMIT_ERROR, 'source' => 'default', 'length' => 2, 'note' => 'No input is known to show the attack; using default.'];
    }

    /**
     * The interpreter and the JIT have each a number or none: under the JIT
     * the note gives the one of the engine that runs, or the other's, and
     * says which. A run without it is told of the interpreter's alone.
     */
    #[Test]
    #[DataProvider('provideNumbersOfEachEngine')]
    public function test_the_note_gives_the_length_known_for_either_engine(string $pattern, int $pump, ?int $interpreted, ?int $underJit, string $interpretedNote, ?string $underJitNote): void
    {
        $answer = static function (string $asked, int $repetitions) use ($pump): int {
            @preg_match($asked, str_repeat('!', $pump * $repetitions));

            return preg_last_error();
        };
        $engines = self::runsTheJit() ? [[PcreInterpreter::pattern($pattern), $interpreted], [$pattern, $underJit]] : [[PcreInterpreter::pattern($pattern), $interpreted]];
        foreach ($engines as [$asked, $least]) {
            if (null === $least) {
                $this->assertContains($answer($asked, intdiv(5_000_100, $pump)), [\PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR], 'Oracle: '.$asked.' runs out of room on five million bytes.');
            } else {
                $this->assertSame([\PREG_NO_ERROR, \PREG_BACKTRACK_LIMIT_ERROR], [$answer($asked, $least - 1), $answer($asked, $least)], 'Oracle: PHP gives up on '.$asked.' from there on.');
            }
        }

        $regex = Regex::create();
        $witness = $regex->redos($pattern)->witness;
        $this->assertSame([$interpreted, self::runsTheJit() ? $underJit : null], [$witness?->minRepetitions, $witness?->minRepetitionsUnderJit], (string) $witness?->render());

        $notes = [];
        foreach ([false, true] as $runsUnderJit) {
            $input = RedosInput::from(new RedosArguments($pattern), $regex, $runsUnderJit);
            $notes[] = $input instanceof RedosInput ? $input->source.': '.($input->note ?? '') : 'none';
        }

        $this->assertSame(self::runsTheJit() ? [$interpretedNote, $underJitNote] : [null === $interpreted ? 'default: No input is known to show the attack; using default.' : $interpretedNote], self::runsTheJit() ? $notes : [$notes[0]]);
    }

    /**
     * @return iterable<string, array{pattern: string, pump: int, interpreted: int|null, underJit: int|null, interpretedNote: string, underJitNote: string}>
     */
    public static function provideNumbersOfEachEngine(): iterable
    {
        yield 'a number each' => ['pattern' => '/^(?:!!|!)+([^!]{300})\1{29}/', 'pump' => 4, 'interpreted' => 2_251, 'underJit' => 2_251, 'interpretedNote' => 'auto: ', 'underJitNote' => 'auto: '];
        yield 'the interpreter alone' => ['pattern' => '/^(?:!|[^b])+b/', 'pump' => 2, 'interpreted' => 2_500, 'underJit' => null, 'interpretedNote' => 'auto: ', 'underJitNote' => 'auto: From which length the attack costs under the JIT is not known: --jit 0 shows what this input costs without it.'];
        yield 'the JIT alone' => ['pattern' => '/(?:[^;]{90}(?:[^;]|[^;]))*[^;]{0,99};/', 'pump' => 91, 'interpreted' => null, 'underJit' => 5_495, 'interpretedNote' => 'default: No input is known to show the attack; using default.', 'underJitNote' => 'default: The attack needs an input of 500045 bytes, too long to run here; using default.'];
        yield 'neither' => ['pattern' => '/(?:[^;]|\W)*?;/s', 'pump' => 2, 'interpreted' => null, 'underJit' => null, 'interpretedNote' => 'default: No input is known to show the attack; using default.', 'underJitNote' => 'default: No input is known to show the attack; using default.'];
    }

    /**
     * A length known for the JIT alone is built for a run under it, and not
     * for one without.
     */
    #[Test]
    public function test_an_input_only_the_jit_pays_for_is_built_for_a_run_under_it(): void
    {
        $analysis = Regex::create()->redos('/^(?:a|a)*c/')->withConfirmation(null, RedosConfidence::Medium, new RedosWitness('', 'aa', '', false, minRepetitions: NoRepetitions::NotKnown, minRepetitionsUnderJit: 2_500), null);

        $this->assertSame([null, str_repeat('aa', 2_500)], [RedosInput::forAnalysis($analysis, ''), RedosInput::forAnalysis($analysis, '', true)]);
    }

    /**
     * An attack of no known length is not run on one that may cost nothing.
     */
    #[Test]
    public function test_an_attack_of_no_known_length_is_not_run(): void
    {
        $pattern = '/(?:.|\s)*?;/s';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), str_repeat('  ', 1_000)), 'Oracle: a thousand repetitions cost nothing.');
        $regex = Regex::create();
        $this->assertSame(NoRepetitions::NotKnown, $regex->redos($pattern)->witness?->noRepetitions);

        foreach ([true, false] as $underJit) {
            $input = RedosInput::from(new RedosArguments($pattern), $regex, $underJit);

            $this->assertInstanceOf(RedosInput::class, $input);
            $this->assertSame(['default', 'a!', 'No input is known to show the attack; using default.'], [$input->source, $input->subject, $input->note]);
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
