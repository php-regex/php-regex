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

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 moves a possessive or atomic repeat of its any-character item to
 * the end of the subject in one step: the run it reads costs nothing, so a
 * loop before it that gives back one character at a time is linear, not
 * quadratic. The item is the dot under s, whatever the newline convention,
 * and "\p{Any}", both moved in one step by the JIT from PCRE2 10.34 only; a
 * class that matches every character compiles to it from 10.45, and was
 * read one character at a time before. The dot without s and "\N" never are
 * that item, nor is a group around it. Under u and i, PCRE2 adds the other
 * case of each character a class holds, never those a property matches: a
 * class whose ranges leave out U+0100 and hold U+0101 is that item, one
 * whose ranges leave out U+4E00, which has no other case, is not, though
 * "\p{L}" beside them matches it.
 *
 * Engine, the interpreter, "!" repeated then "!x", four times as long:
 * /\A.+[\s\S]*+x/ 0.06 then 0.22 ms on PCRE2 10.49 (PHP 8.4.28), 4.6 then
 * 73 ms on 10.44 (PHP 8.4 image), as on 10.39, 10.40 and 10.42;
 * /\A.+.*+x/s 0.05 then 0.21 ms on each of them; /\A.+.*+x/ 10 then 167 ms
 * on 10.49. The JIT reads the same: 0.01 then 0.04 ms, and 2.7 then 44 ms.
 */
final class RedosPossessiveAnyRunTest extends TestCase
{
    use PcreGates;

    /**
     * A run PCRE2 moves in one step costs the loop before it nothing: the
     * attempt is linear where the engine jumps, and stays quadratic on a
     * release that reads the run one character at a time. The oracle asks
     * for sixty-four times as long on sixteen times the subject, where a
     * linear attempt takes sixteen times as long and a quadratic one 256.
     *
     * Where the engine jumps, the attempt is timed on 8,000 words, 0.1 then
     * 1.7 ms for /\A.+.*+x/s on PCRE2 10.50. Below 5,000 characters PCRE2
     * looks for the "y" of the negative lookahead's row before it starts an
     * attempt, and starts none.
     */
    #[Test]
    #[DataProvider('provideRunsReadInOneStep')]
    public function test_a_run_of_any_character_read_in_one_step_costs_the_loop_before_it_nothing(string $pattern, string $pump, string $suffix, int $words, ?PcreFeature $from): void
    {
        $jumps = null === $from || PcreTarget::runtime()->supports($from);
        [$short, $long] = $jumps ? self::attemptSeconds($pattern, $pump, $suffix, 8000, 0.001) : self::attemptSeconds($pattern, $pump, $suffix, $words);
        $this->assertSame(!$jumps, $long >= 64 * $short, \sprintf('Oracle: %s on PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($jumps ? RedosComplexity::Linear : RedosComplexity::Polynomial, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($jumps ? null : 2, $analysis->degree, $pattern);
        $this->assertSame($jumps, $analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string, words: int, from: PcreFeature|null}>
     */
    public static function provideRunsReadInOneStep(): iterable
    {
        yield 'a possessive dot-star under s' => ['pattern' => '/\A.+.*+x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => null];
        yield 'a possessive dot-plus under s' => ['pattern' => '/\A.+.++x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => null];
        yield 'a possessive dot-star under s and u' => ['pattern' => '/\A.+.*+x/su', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => null];
        yield 'a possessive dot-star under (*CRLF)' => ['pattern' => '/(*CRLF)\A.+.*+x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => null];
        yield 'a possessive dot-star under (*ANY)' => ['pattern' => '/(*ANY)\A.+.*+x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => null];
        yield 'an atomic dot-star under s' => ['pattern' => '/\A.+(?>.*)x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => null];
        yield 'a possessive \p{Any}' => ['pattern' => '/\A.+\p{Any}*+x/', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => null];
        yield 'a negative lookahead read again at each step' => ['pattern' => '/\A.+(?!.*+x)y/s', 'pump' => '!', 'suffix' => '', 'words' => 8000, 'from' => null];
        yield 'a lookahead read again at each step' => ['pattern' => '/\A.+(?=.*+x)/s', 'pump' => '!', 'suffix' => '', 'words' => 8000, 'from' => null];
        yield 'a possessive [\s\S]' => ['pattern' => '/\A.+[\s\S]*+x/', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a possessive class of every byte' => ['pattern' => '/\A.+[\x00-\xff]*+x/', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'an atomic [\s\S]' => ['pattern' => '/\A.+(?>[\s\S]*)x/', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a possessive [\p{Any}] under u' => ['pattern' => '/\A.+[\p{Any}]*+x/u', 'pump' => '!', 'suffix' => '!x', 'words' => 250, 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a possessive [\h\H] under u' => ['pattern' => '/\A.+[\h\H]*+x/u', 'pump' => '!', 'suffix' => '!x', 'words' => 250, 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a possessive class under iu whose gap the other cases fill' => ['pattern' => '/\A.+[\x{0}-\x{FF}\x{101}-\x{10FFFF}]*+x/iu', 'pump' => '!', 'suffix' => '!x', 'words' => 250, 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
    }

    /**
     * A loop that tries the run at each iteration it gives back costs no
     * more than the same loop without it: /\A(?:a|.*+b)*c/s gives back the
     * "a" it read one at a time when "c" fails, and tries ".*+b" at each,
     * which PCRE2 moves to the end in one step on every release.
     *
     * The attempt is timed beside /\A(?:a|b)*c/s, which keeps as many
     * frames. PCRE2 keeps a frame for each iteration the loop may give
     * back, and 10.40 sets them up afresh at each attempt, where 10.42
     * keeps them in the match data: the loop alone may then grow faster
     * than its subject, as 0.195 then 5.395 ms on 8,000 then 32,000 "a"
     * did in the interpreter of PCRE2 10.40 on a shared runner. On 32,000
     * "a", the attempt takes 1.0 to 1.2 times as long as the loop alone on
     * PCRE2 10.39 to 10.49; with a run read one character at a time,
     * "[^\n]*+", 44 to 288 times as long.
     */
    #[Test]
    public function test_a_run_read_in_one_step_in_a_loop_costs_no_more_than_the_loop_alone(): void
    {
        $pattern = '/\A(?:a|.*+b)*c/s';
        $subject = str_repeat('a', 32000).'!c';
        $run = PcreInterpreter::pattern($pattern);
        $loop = PcreInterpreter::pattern('/\A(?:a|b)*c/s');
        // Each attempt gives back every "a" and fails: one stopped by a
        // limit of PCRE2 would time nothing.
        $this->assertSame(0, preg_match($run, $subject), preg_last_error_msg());
        $this->assertSame(0, preg_match($loop, $subject), preg_last_error_msg());
        $seconds = CpuClock::leastInTurn([
            'run' => static function () use ($run, $subject): void {
                @preg_match($run, $subject);
            },
            'loop' => static function () use ($loop, $subject): void {
                @preg_match($loop, $subject);
            },
        ]);
        $this->assertLessThan(8 * $seconds['loop'], $seconds['run'], \sprintf('Oracle: %s on PCRE2 %s, %.3f ms, the loop alone %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $seconds['run'], 1e3 * $seconds['loop']));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        $this->assertNull($analysis->degree, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * A run PCRE2 reads one character at a time keeps the cost the loops
     * give: the dot without s, "\N", a class of every character under u
     * that PCRE2 does not compile to its any-character item, a group around
     * the dot, a lookahead read again at each step, a bounded repeat read
     * as unbounded, which keeps the heuristics' verdict. Two loops before a
     * run PCRE2 moves in one step keep their own degree, not one more.
     *
     * The bounded repeat is timed on 250 then 4,000 "!", under its bound:
     * 0.05 then 11 ms in the interpreter of PCRE2 10.50. The repeat in a loop
     * is timed on 2,000 then 32,000 "a": each round of the loop costs as much
     * as the run it tries, up to some 2,000 of them, 0.3 then 22 ms on 500
     * then 8,000 on x86-64.
     */
    #[Test]
    #[DataProvider('provideRunsReadOneCharacterAtATime')]
    public function test_a_run_read_one_character_at_a_time_keeps_its_cost(string $pattern, string $pump, string $suffix, int $words, ?int $degree): void
    {
        [$short, $long] = self::attemptSeconds($pattern, $pump, $suffix, $words);
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: %s is linear on PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertFalse($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
        if (null === $degree) {
            $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');

            return;
        }

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $pattern);
        $this->assertSame($degree, $analysis->degree, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string, words: int, degree: int|null}>
     */
    public static function provideRunsReadOneCharacterAtATime(): iterable
    {
        yield 'a possessive dot-star without s' => ['pattern' => '/\A.+.*+x/', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'degree' => 2];
        yield 'a possessive \N-star under s' => ['pattern' => '/\A.+\N*+x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'degree' => 2];
        yield 'a possessive [\s\S] under u' => ['pattern' => '/\A.+[\s\S]*+x/u', 'pump' => '!', 'suffix' => '!x', 'words' => 250, 'degree' => 2];
        yield 'a possessive class under iu whose gap only a property fills' => ['pattern' => '/\A.+[\x{0}-\x{4DFF}\x{4E01}-\x{10FFFF}\p{L}]*+x/iu', 'pump' => '!', 'suffix' => '!x', 'words' => 250, 'degree' => 2];
        yield 'a possessive class under iu whose gap holds two cases it leaves out' => ['pattern' => '/\A.+[\x{0}-\x{FF}\x{102}-\x{10FFFF}\p{L}]*+x/iu', 'pump' => '!', 'suffix' => '!x', 'words' => 250, 'degree' => 2];
        yield 'a possessive [^\n]' => ['pattern' => '/\A.+[^\n]*+x/', 'pump' => '!', 'suffix' => '!x', 'words' => 500, 'degree' => 2];
        yield 'a possessive repeat of a group around the dot' => ['pattern' => '/\A.+(?:.)*+x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 60, 'degree' => 2];
        yield 'a possessive dot-star without s tried in a loop' => ['pattern' => '/\A(?:a|[^\n]*+b)*c/', 'pump' => 'a', 'suffix' => '!c', 'words' => 2000, 'degree' => 2];
        yield 'two loops before a possessive dot-star' => ['pattern' => '/\A.+.+.*+x/s', 'pump' => '!', 'suffix' => '!x', 'words' => 75, 'degree' => 2];
        yield 'a lookahead without s read again at each step' => ['pattern' => '/\A.+(?=[^\n]*+x)/', 'pump' => '!', 'suffix' => '', 'words' => 500, 'degree' => null];
        yield 'a bounded possessive dot without s' => ['pattern' => '/\A.+.{0,5000}+x/', 'pump' => '!', 'suffix' => '!x', 'words' => 250, 'degree' => null];
    }

    /**
     * A chain of loops that a run PCRE2 moves in one step ends has the
     * degree of its loops alone, and its witness repeats a word the last
     * loop reads: on "b" repeated, /\A[ab]+[ab]+(?:b+!|.*+)x/s goes through
     * three loops that read it, on "a" repeated through two and the run. The
     * step counter sees "b+" without auto-possession, and not the run: 186,
     * 1,371 then 10,741 steps on 10, 20 then 40 "b" and '"x', 102, 402 then
     * 1,602 on as many "a".
     */
    #[Test]
    public function test_a_chain_a_run_read_in_one_step_ends_is_witnessed_on_its_own_word(): void
    {
        $pattern = '/\A[ab]+[ab]+(?:b+!|.*+)x/s';
        $pinned = PcreAttemptSteps::pinned($pattern);
        // Twice the word: some eight times the steps where three loops read
        // it, some four times where two do.
        foreach (['b' => 6, 'a' => 3] as $word => $growth) {
            $short = PcreAttemptSteps::steps($pinned, str_repeat($word, 20).'"x');
            $long = PcreAttemptSteps::steps($pinned, str_repeat($word, 40).'"x');
            $this->assertGreaterThanOrEqual($growth * $short, $long, \sprintf('Oracle: %s on "%s" repeated, %d then %d steps.', $pattern, $word, $short, $long));
            $this->assertLessThan(($growth + 3) * $short, $long, \sprintf('Oracle: %s on "%s" repeated, %d then %d steps.', $pattern, $word, $short, $long));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $pattern);
        $this->assertSame(3, $analysis->degree, $pattern);
        $this->assertSame('b', $analysis->witness?->pump, $pattern);
    }

    /**
     * The loops are read again with the lookbehind the attempt crosses
     * before them taken to hold, and the run PCRE2 moves in one step adds
     * no degree there either: /(?<!a)(\w+)\w*(?:\(([0-9]+,?[0-9]*)\)|).*+/is
     * splits its digits in every way before the empty branch and ".*+"
     * match the rest, quadratic on "0(" then "0" repeated (0.3 then 70 ms
     * on 1,000 then 16,000 in the interpreter), and is degree 2, where ".*+"
     * read as a loop left the ambiguity of "(\w+)\w*" before it without a
     * witness, and the pattern to the heuristics.
     */
    #[Test]
    public function test_a_run_read_in_one_step_after_a_lookbehind_adds_no_degree(): void
    {
        $pattern = '/(?<!a)(\w+)\w*(?:\(([0-9]+,?[0-9]*)\)|).*+/is';
        [$short, $long] = self::searchSeconds($pattern, '0('.str_repeat('0', 1000), '0('.str_repeat('0', 16000));
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: %s on "0(" then "0" repeated, %.3f then %.3f ms.', $pattern, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $pattern);
        $this->assertSame(2, $analysis->degree, $pattern);
        $this->assertSame(['0(', '0'], [$analysis->witness?->prefix, $analysis->witness?->pump], $pattern);
    }

    /**
     * The target says whether a class of every character is the item PCRE2
     * moves in one step: from 10.45 it is, and on 10.44 the attempt stays
     * quadratic (measured on the PHP 8.4 image, and on 10.39 to 10.42). The
     * dot under s is that item on every release, and "\p{Any}" from 10.33,
     * but the JIT of 10.33 reads it one character at a time: 2.7 then 43 ms
     * for /\A.+.*+x/s on PHP 7.4.5, 0.01 then 0.04 ms on PHP 7.4.10 (10.34).
     *
     * The running engine is read first, its interpreter, then its JIT where
     * PHP has one, each with its own release: the interpreter of 10.33 moves
     * the dot under s and "\p{Any}" in one step where its JIT does not (on
     * PHP 7.4.5, 1,000 "!" then four times as many, 0.01 then 0.04 ms in the
     * interpreter, 0.18 then 2.7 ms with the JIT), and the verdict follows
     * the JIT. On the run, then sixteen times the run, an attempt that jumps
     * stays linear, one that reads the run one character at a time takes
     * 256 times as long. A run that jumps is read on 8,000 "!", one that
     * does not on 250. The targets are read apart: each says what its
     * release does, whichever runs here.
     *
     * @param ?PcreFeature        $interpreterFrom the release from which the interpreter jumps, none where every release does
     * @param array<string, bool> $targets         whether the run jumps, by the release targeted
     */
    #[Test]
    #[DataProvider('provideTargets')]
    public function test_the_target_says_which_run_is_read_in_one_step(string $pattern, PcreFeature $from, ?PcreFeature $interpreterFrom, array $targets): void
    {
        $jumps = PcreTarget::runtime()->supports($from);
        $interpreterJumps = null === $interpreterFrom || PcreTarget::runtime()->supports($interpreterFrom);
        [$short, $long] = self::runSeconds(PcreInterpreter::pattern($pattern), $interpreterJumps);
        $this->assertSame(!$interpreterJumps, $long >= 64 * $short, \sprintf('Oracle: %s with the interpreter of PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        // Spelled with another delimiter, the pattern is compiled here, with
        // the JIT, whatever the suite compiled before with it off.
        if (self::runsTheJit()) {
            $end = (int) strrpos($pattern, '/');
            [$short, $long] = self::runSeconds('~'.substr($pattern, 1, $end - 1).'~'.substr($pattern, $end + 1), $jumps);
            $this->assertSame(!$jumps, $long >= 64 * $short, \sprintf('Oracle: %s with the JIT of PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));
        }

        $this->assertSame($jumps, (new RedosAnalyzer())->analyze($pattern)->isProvenSafe(), $pattern.' on PCRE2 '.\PCRE_VERSION);

        foreach ($targets as $pcre => $targetJumps) {
            $analysis = Regex::create(['cache' => null, 'pcre_version' => $pcre])->redos($pattern);

            $this->assertSame(RedosProof::Proven, $analysis->proof, self::describe($pattern, $pcre, $analysis));
            $this->assertSame($targetJumps ? RedosComplexity::Linear : RedosComplexity::Polynomial, $analysis->complexity, self::describe($pattern, $pcre, $analysis));
            $this->assertSame($targetJumps, $analysis->isProvenSafe(), self::describe($pattern, $pcre, $analysis));
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, from: PcreFeature, interpreterFrom: ?PcreFeature, targets: array<string, bool>}>
     */
    public static function provideTargets(): iterable
    {
        yield '[\s\S]' => ['pattern' => '/\A.+[\s\S]*+x/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges, 'interpreterFrom' => PcreFeature::ClassesCompiledFromMergedRanges, 'targets' => ['10.44' => false, '10.45' => true]];
        yield 'an atomic [\s\S]' => ['pattern' => '/\A.+(?>[\s\S]*)x/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges, 'interpreterFrom' => PcreFeature::ClassesCompiledFromMergedRanges, 'targets' => ['10.44' => false, '10.45' => true]];
        yield 'the dot under s' => ['pattern' => '/\A.+.*+x/s', 'from' => PcreFeature::JitMovesAnyCharacterRunInOneStep, 'interpreterFrom' => null, 'targets' => ['10.33' => false, '10.34' => true, '10.44' => true]];
        yield '\p{Any}' => ['pattern' => '/\A.+\p{Any}*+x/', 'from' => PcreFeature::JitMovesAnyCharacterRunInOneStep, 'interpreterFrom' => PcreFeature::AnyPropertyMatchesAnyCharacter, 'targets' => ['10.33' => false, '10.34' => true]];
    }

    /**
     * The search reads the same run: retried at each "a", an attempt that
     * reads the rest of the subject one character at a time makes the
     * search quadratic, one that jumps keeps it linear. On 10.44 the
     * search of /a[\s\S]*+x/ takes 1.3 then 18 ms on 2,000 then 8,000 "a"
     * and an "x" in the interpreter; on 10.49, 0.05 then 0.21 ms. The JIT
     * of 10.33 reads /a.*+x/s one character at a time: 0.68 then 10.7 ms
     * on PHP 7.4.5, 0.02 then 0.08 ms on PHP 7.4.10 (10.34).
     */
    #[Test]
    #[DataProvider('provideSearches')]
    public function test_the_search_reads_a_run_of_any_character_as_the_target_does(string $pattern, ?PcreFeature $from, string $since): void
    {
        $jumps = null === $from || PcreTarget::runtime()->supports($from);
        [$short, $long] = self::searchSeconds($pattern, str_repeat('a', 1000).'x', str_repeat('a', 16000).'x', atLeast: $jumps ? 0.001 : 0.0004);
        $this->assertSame(!$jumps, $long >= 64 * $short, \sprintf('Oracle: the search of %s on PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame(!$jumps, $analysis->hasQuadraticSearch(), $pattern.' is "'.$analysis->headline().'".');

        foreach (['10.33', '10.34', '10.44', '10.45'] as $pcre) {
            $analysis = Regex::create(['cache' => null, 'pcre_version' => $pcre])->redos($pattern);
            $this->assertSame(version_compare($pcre, $since, '<'), $analysis->hasQuadraticSearch(), self::describe($pattern, $pcre, $analysis));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, from: PcreFeature|null, since: string}>
     */
    public static function provideSearches(): iterable
    {
        yield 'a possessive [\s\S]' => ['pattern' => '/a[\s\S]*+x/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges, 'since' => '10.45'];
        yield 'a possessive dot-star under s' => ['pattern' => '/a.*+x/s', 'from' => null, 'since' => '10.34'];
    }

    /**
     * The CPU time of the attempt on "!" repeated then "!x", the pattern as
     * given to the engine, then on sixteen times the run: 8,000 "!" where the
     * run is expected to jump, 250 where it is not.
     *
     * @return array{float, float}
     */
    private static function runSeconds(string $pattern, bool $jumps): array
    {
        $words = $jumps ? 8000 : 250;

        return self::searchSeconds($pattern, str_repeat('!', $words).'!x', str_repeat('!', 16 * $words).'!x', true, $jumps ? 0.001 : 0.0004);
    }

    /**
     * The CPU time of one attempt in the interpreter on the pump repeated
     * $words times, then sixteen times as often, as searchSeconds() reads it.
     *
     * @return array{float, float}
     */
    private static function attemptSeconds(string $pattern, string $pump, string $suffix, int $words, float $atLeast = 0.0004): array
    {
        $interpreted = PcreInterpreter::pattern($pattern);

        return self::searchSeconds($interpreted, str_repeat($pump, $words).$suffix, str_repeat($pump, 16 * $words).$suffix, atLeast: $atLeast);
    }

    /**
     * The CPU time of the search of the short subject, then of the long
     * one, each the least of three readings timed in turn: in the
     * interpreter, or the pattern as given where $asGiven says so. Each
     * reading holds as many searches in a row as last $atLeast seconds on
     * the short subject, four tenths of a millisecond where the search is to
     * be quadratic, whose long subject takes 256 times that; none stops on a
     * limit. Read so, /\A.+.*+x/s takes sixteen times as long on sixteen
     * times 8,000 "!", /\A.+.*+x/ 243 times on sixteen times 500, on PCRE2
     * 10.50.
     *
     * @return array{float, float}
     */
    private static function searchSeconds(string $pattern, string $short, string $long, bool $asGiven = false, float $atLeast = 0.0004): array
    {
        $interpreted = $asGiven || str_contains($pattern, PcreInterpreter::VERB) ? $pattern : PcreInterpreter::pattern($pattern);
        self::assertNotFalse(@preg_match($interpreted, $long), 'Oracle: '.$pattern.': '.preg_last_error_msg());
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($interpreted, $short): void {
                @preg_match($interpreted, $short);
            },
            'long' => static function () use ($interpreted, $long): void {
                @preg_match($interpreted, $long);
            },
        ], $atLeast);

        return [$seconds['short'], $seconds['long']];
    }

    private static function describe(string $pattern, string $pcre, RedosAnalysis $analysis): string
    {
        return \sprintf('%s for PCRE2 %s is "%s".', $pattern, $pcre, $analysis->headline());
    }
}
