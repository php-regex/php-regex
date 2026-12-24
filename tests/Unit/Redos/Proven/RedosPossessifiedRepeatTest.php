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

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of one character possessive when what comes next
 * cannot start with that character. Before an atomic group, or a bounded
 * possessive repeat of a group, that may match nothing, it reads that group
 * as if it could not be skipped, through an alternative before the last
 * one or a group repeated inside it: "\n*" before "(?:y)?+" never gives a
 * newline back, though "[\s\S]" after the group needs one. A sure success
 * the model reads through that newline is not the engine's, and the loop
 * before it doubles the engine's steps with each newline.
 *
 * Engine: PHP 8.4.28 / PCRE2 10.49, the interpreter, pcre.backtrack_limit
 * 1000000, on 26 newlines. Such a group is kept with every way through it
 * where a repeat of one character may stand right before it: no proof then
 * rests on a success read through it.
 */
final class RedosPossessifiedRepeatTest extends TestCase
{
    private string|false $backtrackLimit = false;

    protected function setUp(): void
    {
        $this->backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000000');
    }

    protected function tearDown(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }

    #[Test]
    #[DataProvider('provideGroupsARepeatIsMadePossessiveBefore')]
    public function test_a_repeat_made_possessive_before_a_group_gives_no_success_back(string $pattern): void
    {
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), str_repeat("\n", 26)), 'Oracle: '.$pattern.' on 26 newlines.');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: '.$pattern.' on 26 newlines.');
        $written = '/(*NO_JIT)(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        $this->assertSame(1, preg_match($written, str_repeat("\n", 26)), 'Oracle: '.$pattern.' matches without auto-possession.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideGroupsARepeatIsMadePossessiveBefore(): iterable
    {
        yield 'a possessive optional group' => ['pattern' => '/^(?:\n|\n)+\n*(?:y)?+[\s\S]/'];
        yield 'a bounded possessive repeat of a group' => ['pattern' => '/^(?:\n|\n)+\n*(?:y|z){0,3}+[\s\S]/'];
        yield 'an atomic group around a repeated group' => ['pattern' => '/^(?:\n|\n)+\n*(?>(?:y|z)*)[\s\S]/'];
        yield 'an atomic group whose first alternative is empty' => ['pattern' => '/^(?:\n|\n)+\n*(?>|y)[\s\S]/'];
        yield 'an atomic group whose first alternative always matches' => ['pattern' => '/^(?:\n|\n)+\n*(?>[^\n]*|y)[\s\S]/'];
        yield 'the repeat in a group of its own' => ['pattern' => '/^(?:\n|\n)+(?:\n*)(?>(?:y|z)*)[\s\S]/'];
        yield 'the repeat captured' => ['pattern' => '/^(?:\n|\n)+(\n*)(?>(?:y|z)*)[\s\S]/'];
        yield 'an optional character between' => ['pattern' => '/^(?:\n|\n)+\n*y?(?>(?:y|z)*)[\s\S]/'];
        yield 'the group in a later alternative' => ['pattern' => '/^(?:\n|\n)+\n*(?:q|(?>(?:y|z)*))[\s\S]/'];
        yield 'the group in a group of its own' => ['pattern' => '/^(?:\n|\n)+\n*(?:(?>(?:y|z)*))[\s\S]/'];
    }

    /**
     * A bounded repeat past the cutoff is read as unbounded. Possessive, or
     * alone in an atomic group, it would read every character of the set
     * and leave nothing to what follows, where the engine stops at the
     * bound: after as many "!", the loop reads the run of "a" and fails on
     * the last "!" every way it splits it. Such a run is kept with every way
     * through it.
     */
    #[Test]
    #[DataProvider('providePossessiveRunsPastTheCutoff')]
    public function test_a_possessive_run_read_as_unbounded_is_kept_whole(string $pattern, int $offset): void
    {
        $subject = 'x'.str_repeat('!', 200).str_repeat('a', 30).'!';
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: '.$pattern.' on '.$subject.'.');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: '.$pattern.' on '.$subject.'.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
        $this->assertContains('atomic group at offset '.$offset.' over-approximated', $analysis->abstractions, $pattern.' keeps its run whole.');
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function providePossessiveRunsPastTheCutoff(): iterable
    {
        yield 'a possessive run' => ['pattern' => '/x.{0,200}+\b(?:a|a)+$/', 'offset' => 1];
        yield 'a run alone in an atomic group' => ['pattern' => '/x(?>.{0,200})\b(?:a|a)+$/', 'offset' => 4];
    }

    /**
     * A bound of 64 or less is read as written where the unbounded reading
     * leaves the loop without a witness: the run reads twenty characters of
     * the text, "x!" and a run of "a" costs three steps, however long, and
     * the text proven fills the run first.
     */
    #[Test]
    #[DataProvider('providePossessiveRunsReadAsWritten')]
    public function test_a_possessive_run_of_a_short_bound_is_read_as_written(string $pattern): void
    {
        $counted = PcreAttemptSteps::pinned($pattern);
        $this->assertLessThan(5, PcreAttemptSteps::steps($counted, 'x!'.str_repeat('a', 60).'!'), 'Oracle: '.$pattern.' reads the start of the run of "a".');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);
        $steps = [PcreAttemptSteps::steps($counted, $witness->build(4)), PcreAttemptSteps::steps($counted, $witness->build(8))];
        $this->assertGreaterThan(100 * $steps[0], $steps[1], \sprintf('Oracle: %s takes %d then %d steps on 4 then 8 pumps of %s.', $pattern, $steps[0], $steps[1], $witness->render()));

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame([], $analysis->abstractions);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePossessiveRunsReadAsWritten(): iterable
    {
        yield 'a possessive run' => ['pattern' => '/x.{0,20}+\b(?:a|a)+$/'];
        yield 'a run alone in an atomic group' => ['pattern' => '/x(?>.{0,20})\b(?:a|a)+$/'];
    }

    /**
     * PCRE2 does not read into a lookaround it may skip: the repeat before
     * one is left as written, gives a character back, and the first attempt
     * matches the run.
     */
    #[Test]
    #[DataProvider('provideLookaroundsTheEngineMaySkip')]
    public function test_a_repeat_before_a_lookaround_the_engine_may_skip_is_left_as_written(string $pattern): void
    {
        $subject = str_repeat('a', 64).'!';
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject, $match), 'Oracle: '.$pattern.' matches the run.');
        $this->assertSame(0, strpos($subject, $match[0]), 'Oracle: '.$pattern.' matches at the start of the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaroundsTheEngineMaySkip(): iterable
    {
        yield 'a lookahead' => ['pattern' => '/a*(?=b)?+a/'];
        yield 'a lookahead in an atomic group' => ['pattern' => '/a*(?>b|(?=b)?)a/'];
        yield 'a lookahead repeated without bound, in an atomic group' => ['pattern' => '/a*(?>b|(?=b)*)a/'];
        yield 'a lookbehind' => ['pattern' => '/a*(?<=b)?+a/'];
    }

    /**
     * Where no repeat of one character comes right before it, or the group
     * is one repeat of one character itself, PCRE2 reads the group as it
     * is, and the success after it stays sure: the newline the loop gives
     * back is read by "[\s\S]".
     */
    #[Test]
    #[DataProvider('provideGroupsReadAsWritten')]
    public function test_a_group_no_repeat_is_made_possessive_before_keeps_its_sure_success(string $pattern): void
    {
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), str_repeat("\n", 26)), 'Oracle: '.$pattern.' on 26 newlines.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideGroupsReadAsWritten(): iterable
    {
        yield 'no repeat before the group' => ['pattern' => '/^(?:\n|\n)+(?>(?:y|z)*)[\s\S]/'];
        yield 'a repeat of one character in the group' => ['pattern' => '/^(?:\n|\n)+\n*(?>y*)[\s\S]/'];
        yield 'the repeat in a group repeated itself' => ['pattern' => '/^(?:\n|\n)+(?:\n*)+(?>(?:y|z)*)[\s\S]/'];
        yield 'an unbounded possessive repeat of a group' => ['pattern' => '/^(?:\n|\n)+\n*(?:y|z)*+[\s\S]/'];
        yield 'a character that must be read between' => ['pattern' => '/^(?:\n|\n)+\n*\n(?>(?:y|z)*)[\s\S]/'];
    }
}
