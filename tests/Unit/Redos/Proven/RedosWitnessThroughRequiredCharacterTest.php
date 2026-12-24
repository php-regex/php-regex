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

use PHPRegex\Cli\Command\RedosArguments;
use PHPRegex\Cli\Command\RedosInput;
use PHPRegex\Linter\RedosFinding;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Redos\Backtrack\WitnessReplayer;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 looks for the last code unit a match needs, after the one the match
 * starts with, before it tries the pattern: it tries nothing on a subject
 * without it. Where that character ends the match wherever it stands after
 * the loop, the way into the loop has to read it: a doubled quote for a
 * quoted string.
 *
 * It looks on a subject under 5,000 code units, 5,000,000 where the match may
 * start anywhere: "/<[\w-]+[^>]*>/" costs nothing on "<" . "-" x n until
 * then, and no text that holds the ">" is slow. The witness says from which n
 * on it is an attack.
 */
final class RedosWitnessThroughRequiredCharacterTest extends TestCase
{
    #[Test]
    #[DataProvider('provideLoopsThatReadTheCharacterInPairs')]
    public function test_the_way_into_the_loop_reads_the_required_character(string $pattern, string $prefix, string $idle): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $this->assertSame($prefix, $witness->prefix, $message);

        // PHP gives up on the witness at its default limits, and fails at
        // once on the same run after the first character alone.
        $gaveUp = @preg_match(PcreInterpreter::pattern($pattern), $witness->build(40));
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$gaveUp, preg_last_error()], 'Oracle: '.$message);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $idle.str_repeat($witness->pump, 40)), 'Oracle: '.$message);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, idle: string}>
     */
    public static function provideLoopsThatReadTheCharacterInPairs(): iterable
    {
        yield 'a quoted string, quotes doubled' => ['pattern' => '/"(?:[^"]|""|\\\\.)*"/s', 'prefix' => '"""', 'idle' => '"'];
        yield 'letters' => ['pattern' => '/a(?:[^b]|bb|c)*b/', 'prefix' => 'abb', 'idle' => 'a'];
        yield 'letters of either case' => ['pattern' => '/a(?:[^b]|bb|c)*b/i', 'prefix' => 'ABB', 'idle' => 'a'];
    }

    #[Test]
    #[DataProvider('provideTextsPastTheCap')]
    public function test_a_text_without_the_last_code_unit_says_from_when_it_costs(string $pattern, string $rendered, int $minRepetitions): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);

        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $witness->build($minRepetitions - 1), 1_000), 'Oracle: '.$pattern.' stops at once, one repetition short.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $witness->build($minRepetitions), 1_000), 'Oracle: '.$pattern.' is tried from there on.');

        $this->assertSame($rendered, $witness->render());
        $this->assertSame($minRepetitions, $witness->minRepetitions);
        $this->assertSame($minRepetitions, $witness->toArray()['min_repetitions']);
        $this->assertSame('Attack: '.str_replace('<', '\x3C', $rendered), RedosFinding::details($analysis, null)[1]);
        $this->assertFalse($analysis->isSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, rendered: string, minRepetitions: int}>
     */
    public static function provideTextsPastTheCap(): iterable
    {
        yield 'a tag, anywhere' => ['pattern' => '/<[\w-]+[^>]*>/', 'rendered' => '"<" . "-" x n, n >= 4999999', 'minRepetitions' => 4_999_999];
        yield 'a rule, with a text after the spaces' => ['pattern' => '/@media[\s]+([^\{]*)\{/i', 'rendered' => '"@MEDIA" . " " x n . "!@media", n >= 4999987', 'minRepetitions' => 4_999_987];
        yield 'a tag, at the start' => ['pattern' => '/^<[\w-]+[^>]*>/', 'rendered' => '"<" . "-" x n, n >= 4999', 'minRepetitions' => 4_999];
        yield 'an exponential loop, at the start' => ['pattern' => '/^(?:a|[^b])+b/', 'rendered' => '"aa" x n, n >= 2500', 'minRepetitions' => 2_500];
        // The attempt starts after the "0": it counts the length from there.
        yield 'a match that looks at the character before it' => ['pattern' => '/\b\n[^x]+(a*)x/i', 'rendered' => '"0\n" . "A" x n, n >= 4999999', 'minRepetitions' => 4_999_999];
    }

    /**
     * The input the command line builds costs what the verdict says: it
     * holds the pumps from which the text does. Shown whole by "debug", one
     * of 5,000,000 bytes is no input to read: the attack above it says it.
     */
    #[Test]
    public function test_the_input_built_for_a_pattern_costs_what_its_witness_does(): void
    {
        foreach (['/<[\w-]+[^>]*>/' => 5_000_000, '/^<[\w-]+[^>]*>/' => 5_000, '/^(?:a|[^b])+b/' => 5_000] as $pattern => $bytes) {
            $input = RedosInput::from(new RedosArguments($pattern), Regex::create());
            $this->assertInstanceOf(RedosInput::class, $input, $pattern);
            $this->assertSame('auto', $input->source);
            $this->assertSame($bytes, \strlen($input->subject), $pattern);
            $counted = PcreAttemptSteps::counted($pattern);
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $input->subject, 1_000), 'Oracle: '.$pattern.' is tried on it.');
            $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, substr($input->subject, 0, -1), 1_000), 'Oracle: '.$pattern.' stops at once on a byte less.');

            $shown = RedosInput::forAnalysis((new RedosAnalyzer())->analyze($pattern), '');
            $this->assertSame($bytes > 5_000 ? null : $input->subject, $shown, $pattern);
        }
    }

    /**
     * Two frames for each of 5,000 letters go past the recursion limit a
     * replay sets, a tenth of PHP's, before they reach its backtrack limit:
     * PHP fails on either.
     */
    #[Test]
    public function test_a_replay_from_the_least_length_counts_the_recursion_limit(): void
    {
        $pattern = '/^(?:a|[^b])+b/';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 4_999)), 'Oracle: it stops at once on a byte less.');
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 5_000)));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: PHP gives up at its default limits.');

        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));

        $this->assertTrue($analysis->replayed);
        $sample = $analysis->confirmation?->samples[0];
        $this->assertSame([5_000, \PREG_RECURSION_LIMIT_ERROR], [$sample?->inputLength, $sample?->pregErrorCode]);
        $this->assertSame(['Attack: "aa" x n, n >= 2500', 'Replayed on PCRE2 '.$analysis->pcreVersion.': preg_match fails from length 5000 (recursion_limit 10000, JIT off).'], RedosVerdict::evidence($analysis));

        // A text the replay finds past the cap says so too.
        [$confirmation, $reproduced] = (new WitnessReplayer())->replay($pattern, [new RedosWitness('', 'aaa', '', false)], new ConfirmationOptions(), false);
        $this->assertTrue($confirmation->confirmed);
        $this->assertSame(1_667, $reproduced?->minRepetitions);
    }

    /**
     * The match starts where the search does, after a character it looks at:
     * the text costs a search from the offset 1, and one from the start
     * nothing, however long it is.
     */
    #[Test]
    public function test_a_text_for_a_search_from_an_offset_names_no_least_length(): void
    {
        $pattern = '/\G\b<(a|a)*b/';
        $witness = (new RedosAnalyzer())->analyze($pattern)->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);

        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $witness->build(2_500_000), 1_000), 'Oracle: a search from the start ends at once.');
        $this->assertGreaterThan(1_000, PcreAttemptSteps::steps($counted, $witness->build(10), 1), 'Oracle: one from the offset 1 does not.');

        $this->assertSame('"0\x3C" . "aa" x n . "!b"', str_replace('<', '\x3C', $witness->render()));
        $this->assertSame(0, $witness->minRepetitions);
    }

    #[Test]
    #[DataProvider('provideTextsThatCostAtOnce')]
    public function test_any_other_text_costs_from_the_first_repetitions(string $pattern): void
    {
        $witness = (new RedosAnalyzer())->analyze($pattern)->witness;

        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $this->assertSame(0, $witness->minRepetitions, $pattern);
        $this->assertStringNotContainsString(', n >=', $witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideTextsThatCostAtOnce(): iterable
    {
        yield 'no code unit required' => ['pattern' => '/(a+)+$/'];
        yield 'the code unit in the text' => ['pattern' => '/^a*a*b/'];
        yield 'an attempt that matches in the end' => ['pattern' => '/<img ([^>]+?)[\/ ]*>/'];
    }
}
