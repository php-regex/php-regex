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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What an attempt tries before it is over, and what it never does.
 *
 * An attempt that matches may have paid first. In ~^(.*?) *$~m a lazy loop
 * tries " *$" at each space of a run, reads the rest of the run, fails, and
 * reads one space more: on " " x n . "a" it matches, after n^2/2 steps. Only
 * what is tried before the loop reads on has to fail.
 *
 * Two loops that read the same characters cost n^2 where the first one is
 * left at many places and each run of the second fails far from there. In
 * "^.*'.*'" the first ".*" is left before a quote only, and the run after
 * another quote has just matched on that one: the attempt tries one run of
 * the second ".*" that fails, whatever the subject.
 *
 * PHP 8.4.29 / PCRE2 10.50, counted with "(*NO_AUTO_POSSESS)": 157, 565,
 * 2,149 and 8,389 steps on 16, 32, 64 and 128 spaces.
 */
final class RedosTriedBeforeTheEndTest extends TestCase
{
    #[Test]
    #[DataProvider('provideLazyLoopsThatMatchInTheEnd')]
    public function test_the_cost_paid_before_a_match_is_proven(string $pattern, int $degree): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $message);
        $this->assertSame($degree, $analysis->degree, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $this->assertSame(1, preg_match($pattern, $witness->build(20)), 'Oracle: '.$message);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(0.85 * 2 ** $degree, $long / $short, \sprintf('%s: %d -> %d steps.', $message, $short, $long));
        $this->assertLessThan(1.15 * 2 ** $degree, $long / $short, \sprintf('%s: %d -> %d steps.', $message, $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string, degree: int}>
     */
    public static function provideLazyLoopsThatMatchInTheEnd(): iterable
    {
        yield 'spaces before the end of the line' => ['pattern' => '~^(.*?) *$~m', 'degree' => 2];
        yield 'spaces on both sides' => ['pattern' => '/^(\s*)(.*?)(\s*)$/us', 'degree' => 2];
        yield 'three ways to go on, two of them loops' => ['pattern' => '/.*ORDER\s+BY\s+(.*?)(?:\s+LIMIT|\s*;|\s*$)/is', 'degree' => 2];
        yield 'two loops after the lazy one' => ['pattern' => '/^(.*?) * *$/s', 'degree' => 3];
        // Without the ">" every match needs, PCRE2 tries nothing: the text
        // that holds it is one the attempt matches.
        yield 'a character PCRE2 looks for first' => ['pattern' => '/<img ([^>]+?)[\/ ]*>/', 'degree' => 2];
        yield 'a letter PCRE2 looks for first' => ['pattern' => '/^.*?a*b/s', 'degree' => 2];
    }

    /**
     * Under m, "$" holds before a newline of the run: no text ends the
     * attempt after a run of newlines, and one does after a run of ">".
     */
    #[Test]
    public function test_the_word_of_another_step_of_the_loop_has_the_witness(): void
    {
        $pattern = '/^(<.*?>)([^\0]*)$/ms';
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(2, $analysis->degree, $message);
        $this->assertFalse($analysis->isLowerBound, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $this->assertSame(0, preg_match($pattern, $witness->build(20)), 'Oracle: '.$message);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(3.4, $long / $short, \sprintf('%s: %d -> %d steps.', $message, $short, $long));
        $this->assertLessThan(4.6, $long / $short, \sprintf('%s: %d -> %d steps.', $message, $short, $long));
    }

    /**
     * The loop tries the optional branch at each "a", with every way its
     * runs share the rest of them, gives it up for want of the last letter,
     * and matches. Each loop of the branch on the same letter is one more
     * degree. Where more of the loop's characters read a letter another one
     * reads than its runs, the degree is a floor.
     *
     * @param int<2, max> $degree
     */
    #[Test]
    #[DataProvider('provideBranchesALoopTriesAndGivesUp')]
    public function test_the_runs_of_a_branch_the_loop_gives_up_are_counted(string $pattern, int $degree, bool $isLowerBound): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $message);
        $this->assertSame($degree, $analysis->degree, $message);
        $this->assertSame($isLowerBound, $analysis->isLowerBound, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $this->assertSame(1, preg_match($pattern, $witness->build(20)), 'Oracle: '.$message);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(20));
        $long = PcreAttemptSteps::steps($counted, $witness->build(40));
        $this->assertGreaterThan(0.8 * 2 ** $degree, $long / $short, \sprintf('%s: %d -> %d steps.', $message, $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string, degree: int, isLowerBound: bool}>
     */
    public static function provideBranchesALoopTriesAndGivesUp(): iterable
    {
        yield 'one run' => ['pattern' => '/(?:a(?:a*c)?)+/', 'degree' => 2, 'isLowerBound' => false];
        yield 'two runs' => ['pattern' => '/(?:a(?:a*a*c)?)+/', 'degree' => 3, 'isLowerBound' => false];
        yield 'two runs before an assertion' => ['pattern' => '/(?:a(?:a*a*\Bb)?)+/', 'degree' => 3, 'isLowerBound' => false];
        yield 'one loop of two letters' => ['pattern' => '/(?:ab(?:(?:ab)*c)?)+/', 'degree' => 2, 'isLowerBound' => true];
        yield 'two loops of two letters' => ['pattern' => '/(?:ab(?:(?:ab)*(?:ab)*c)?)+/', 'degree' => 3, 'isLowerBound' => true];
        yield 'one loop of 32 characters' => ['pattern' => '/(?:'.self::word(32).'(?:(?:'.self::word(32).')*!)?)+/', 'degree' => 2, 'isLowerBound' => true];
    }

    /**
     * The places the loop around and the one inside read a character at are
     * paired, 64 of each at most: past that, nothing is proven.
     */
    #[Test]
    public function test_a_loop_of_many_characters_is_left_to_the_heuristics(): void
    {
        $word = self::word(33);
        $pattern = '/(?:'.$word.'(?:(?:'.$word.')*!)?)+/';
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, str_repeat($word, 20));
        $long = PcreAttemptSteps::steps($counted, str_repeat($word, 40));
        $this->assertGreaterThan(3.2, $long / $short, \sprintf('Oracle: %d -> %d steps.', $short, $long));

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze($pattern)->proof);
    }

    /**
     * Read on first, the loop reaches the end of the run in one go: what
     * follows is tried from there, and the attempt matches at once. Nor is
     * a match met before the loop reads on a cost.
     */
    #[Test]
    #[DataProvider('provideLoopsThatMatchAtOnce')]
    public function test_a_match_met_first_costs_nothing(string $pattern, string $run, string $breaker): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, str_repeat($run, 100).$breaker);
        $long = PcreAttemptSteps::steps($counted, str_repeat($run, 200).$breaker);
        $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->witness, $pattern.' is "'.$analysis->headline().'"');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, breaker: string}>
     */
    public static function provideLoopsThatMatchAtOnce(): iterable
    {
        yield 'greedy' => ['pattern' => '/^(.*) *$/s', 'run' => ' ', 'breaker' => 'a'];
        yield 'lazy, then a run any character ends' => ['pattern' => '/^.*? *./s', 'run' => ' ', 'breaker' => 'a'];
        yield 'lazy, then an optional run' => ['pattern' => '/^.*?(?: *a)?/s', 'run' => ' ', 'breaker' => 'b'];
    }

    /**
     * @param list<string> $attacks
     */
    #[Test]
    #[DataProvider('provideFastPatterns')]
    public function test_a_loop_left_again_only_where_the_run_before_matched_is_safe(string $pattern, string $prefix, array $attacks): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        foreach ($attacks as $pump) {
            foreach (['', '!', "\n", "\n!", 'x'] as $end) {
                $short = PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 100).$end);
                $long = PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 200).$end);
                $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps on "%s".', $pattern, $short, $long, addcslashes($pump, "\n")));
            }
        }

        $this->assertSame('safe (proven)', (new RedosAnalyzer())->analyze($pattern)->headline(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, attacks: list<string>}>
     */
    public static function provideFastPatterns(): iterable
    {
        yield 'a quote on each side' => ['pattern' => '/^(.*)\'(.*)\'(.*)/i', 'prefix' => '', 'attacks' => ["'", 'a', "a'"]];
        yield 'three fields' => ['pattern' => '/^field_block:.*:.*:(.*)/', 'prefix' => 'field_block:', 'attacks' => [':', 'a', 'a:']];
        yield 'two paragraphs' => ['pattern' => '/^<p>(.*?)<\/p>\s*<p>(.*?)<\/p>/', 'prefix' => '<p>', 'attacks' => ['</p><p>', '</p> ', '</p>', '<', 'a', '</p><p>a']];
        yield 'a separator of two letters' => ['pattern' => '/^.*ab.*b/', 'prefix' => '', 'attacks' => ['ab', 'a', 'b', 'aab']];
    }

    #[Test]
    #[DataProvider('provideSlowPatterns')]
    public function test_a_loop_left_while_the_run_before_goes_on_is_quadratic(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame('Polynomial backtracking, degree 2 (proven)', $analysis->headline(), $pattern);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(3.2, $long / $short, \sprintf('Oracle: %s on %s: %d -> %d steps.', $pattern, $witness->render(), $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSlowPatterns(): iterable
    {
        yield 'two quotes of two kinds' => ['pattern' => '/^.*\'.*"/'];
        yield 'a second separator that holds the first' => ['pattern' => '/^.*a.*ab/'];
        yield 'an end after the second quote' => ['pattern' => '/^.*\'.*\'x/'];
    }

    /**
     * As many characters, each once.
     */
    private static function word(int $length): string
    {
        return substr(implode('', [...range('a', 'z'), ...range(0, 9)]), 0, $length);
    }
}
