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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\PatternUnderTheJit;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\SkipsUnderTheJit;
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2's interpreter and its JIT read "(*SKIP:NAME)" otherwise where no
 * "(*MARK:NAME)" was met before it. The JIT passes over the skip. The
 * interpreter starts the attempt again without it, and an anchored pattern
 * has no second attempt: it fails. Under the "A" modifier, the JIT goes on
 * from where a skip moves the search, and the interpreter tries the first
 * start alone. The generator asks the interpreter alone, and what it gives
 * is matched, or refused, by both.
 */
final class SkipsUnderTheJitTest extends TestCase
{
    use PcreGates;

    use PhpUnitForwardCompat;

    /**
     * What the two answer where they differ, on every release PHP bundles:
     * the fact the generator is built on.
     */
    #[Test]
    #[DataProvider('provideStringsTheTwoAnswerApart')]
    public function test_the_jit_and_the_interpreter_answer_apart(string $pattern, string $subject, int $interpreter): void
    {
        if (self::runsTheJit()) {
            $this->assertSame(1 - $interpreter, preg_match($pattern, $subject), 'The JIT.');
        }

        $this->assertSame($interpreter, preg_match(PcreInterpreter::pattern($pattern), $subject), 'The interpreter.');
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, interpreter: int}>
     */
    public static function provideStringsTheTwoAnswerApart(): iterable
    {
        yield 'a mark no part of the pattern sets, under "^"' => ['pattern' => '/^(?:a(*SKIP:n)b|ac)/', 'subject' => 'ac', 'interpreter' => 0];
        yield 'the same under the "A" modifier' => ['pattern' => '/(?:a(*SKIP:n)b|ac)/A', 'subject' => 'ac', 'interpreter' => 0];
        yield 'in a negative lookahead' => ['pattern' => '/^(?!a(*SKIP:n)b|ac)a/', 'subject' => 'ad', 'interpreter' => 0];
        yield 'a mark another branch sets' => ['pattern' => '/^(?:x(*:n)|a)(?:(*SKIP:n)b|c)/', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a name in another case' => ['pattern' => '/^(*:N)(?:a(*SKIP:n)b|ac)/i', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a skip whose mark is set, before a verb that ends the search' => ['pattern' => '/a(*:m)a(*SKIP:m)(*SKIP:n)b|aa(*COMMIT)z|a[cd]/', 'subject' => 'aac', 'interpreter' => 0];
        yield 'a skip under the "A" modifier' => ['pattern' => '/a(*SKIP)b|c/A', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a skip whose mark is set, under the "A" modifier' => ['pattern' => '/a(*:n)(*SKIP:n)b|c/A', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a skip whose mark is set, met before one whose mark is not' => ['pattern' => '/(?:a(*:m)a(*SKIP:m)(*SKIP:n)b|aad)/', 'subject' => 'aad', 'interpreter' => 1];
    }

    /**
     * A near miss is refused by both. Oracle: preg_match() with the JIT, and
     * the interpreter.
     */
    #[Test]
    #[DataProvider('providePatternsWithANearMiss')]
    public function test_a_near_miss_is_refused_by_the_jit_too(string $pattern, int $count = 120): void
    {
        for ($seed = 1; $seed <= 3; $seed++) {
            foreach ((new SampleGenerator(seed: $seed))->generateNearMisses($pattern, $count) as $nearMiss) {
                if (self::runsTheJit()) {
                    $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew %s, which the JIT matches.', $seed, var_export($nearMiss, true)));
                }
                $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $nearMiss), \sprintf('Seed %d drew %s, which the interpreter matches.', $seed, var_export($nearMiss, true)));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, count?: int}>
     */
    public static function providePatternsWithANearMiss(): iterable
    {
        yield 'under "^"' => ['pattern' => '/^(?:a(*SKIP:n)b|ac)/'];
        yield 'under the "A" modifier' => ['pattern' => '/(?:a(*SKIP:n)b|ac)/A'];
        yield 'after "\G"' => ['pattern' => '/\G(?:a(*SKIP:n)b|ac)/'];
        yield 'after a repeat' => ['pattern' => '/^\w+?(*SKIP:n)c/'];
        yield 'in a negative lookahead' => ['pattern' => '/^(?!a(*SKIP:n)b|ac)[a-d]{2}$/'];
        yield 'in the lookahead a condition asks' => ['pattern' => '/^(?(?=a(*SKIP:n)b|ac)a[bc]|a[de])$/', 'count' => 3];
        yield 'in a group a call runs' => ['pattern' => '/^(a(*SKIP:n)b|ac)(?1)$/'];
        yield 'a mark another branch sets' => ['pattern' => '/^(?:x(*:n)|a)(?:(*SKIP:n)b|c)$/'];
        yield 'a mark set before the skip' => ['pattern' => '/^(*:n)(?:a(*SKIP:n)b|ac)$/'];
        yield 'a mark set, and a verb that ends the search' => ['pattern' => '/a(*:m)a(*SKIP:m)(*SKIP:n)b|aa(*COMMIT)z|a[cd]/'];
        yield 'no anchor' => ['pattern' => '/(?:a(*SKIP:n)b|ac)/'];
        yield 'a skip that names no mark beside it' => ['pattern' => '/^(?:a(*SKIP:n)b|a(*SKIP)c|ad)/'];
        yield 'a skip with no name under the "A" modifier' => ['pattern' => '/a(*SKIP)b|c/A'];
        yield 'a skip whose mark is set under the "A" modifier' => ['pattern' => '/a(*:n)(*SKIP:n)b|c/A'];
        yield 'under the "A" modifier, a verb that ends the search past the skip' => ['pattern' => '/a(*SKIP)b|c(*COMMIT)e|cd/iA'];
        yield 'under the "A" modifier, delimited by "|"' => ['pattern' => '|a(*SKIP)[bd]|A'];
        yield 'under the "A" modifier, a comment last' => ['pattern' => '/a (*SKIP) b | c # last/xA'];
        yield 'under the "A" modifier, a quote last' => ['pattern' => '/a(*SKIP)b|\Qc/A'];
        yield 'delimited by "?"' => ['pattern' => '?^(a(*SKIP:n)b|ac)$?'];
        yield 'under x, a comment that spells one' => ['pattern' => "/^(?:a (*SKIP:n) b # (*SKIP:n)\n | ac )\$/x"];
    }

    public function test_a_pattern_the_parser_refuses_is_not_said_to_be_read_alike(): void
    {
        $skips = PatternUnderTheJit::of('/a(*SKIP:n)(/', RegexParser::create(), new PcreEngine())?->on('a');

        $this->assertInstanceOf(SkipsUnderTheJit::class, $skips);
        $this->assertNull($skips->pattern);
        $this->assertFalse($skips->exact);
    }

    /**
     * "(?(R)", which writes a skip the JIT passes over, asks for a group of
     * that name where there is one: nothing tells what the JIT makes of a
     * string that met the skip.
     */
    public function test_a_group_named_r_leaves_the_samples_that_met_no_skip(): void
    {
        $pattern = '/^(?<R>b)?(?:a(*SKIP:n)b|ac)$/';
        $sample = (new SampleGenerator(seed: 1))->generate($pattern);

        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $sample), 'The interpreter matches it.');
        if (self::runsTheJit()) {
            $this->assertSame(1, preg_match($pattern, $sample), 'The JIT matches it.');
        }

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/ The JIT matches, or may match, \d+ of the strings, which the interpreter refuses\.$/D');

        (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
    }

    #[DataProvider('providePatternsBothReadAlike')]
    public function test_a_pattern_both_read_alike_is_asked_once(string $pattern): void
    {
        $this->assertNull(PatternUnderTheJit::of($pattern, RegexParser::create(), new PcreEngine()));
        foreach (['', 'a', 'b', 'aa', 'ab', 'ac', 'ad', 'aab', 'aac', 'bab', 'bac', '(', 'S', '(*SKIP:n)'] as $subject) {
            $interpreter = preg_match(PcreInterpreter::pattern($pattern), $subject);
            if (self::runsTheJit()) {
                $this->assertSame($interpreter, preg_match($pattern, $subject), \sprintf('The JIT on %s.', var_export($subject, true)));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsBothReadAlike(): iterable
    {
        yield 'no skip' => ['pattern' => '/^a(*COMMIT)b|ac/'];
        yield 'a skip with no name' => ['pattern' => '/^(?:a(*SKIP)b|ac)/'];
        yield 'a skip with an empty name' => ['pattern' => '/^(?:a(*SKIP:)b|ac)/'];
        yield 'a skip with no name in a negative lookahead, under the "A" modifier' => ['pattern' => '/(?!a(*SKIP)b|ac)a/A'];
        yield 'one a class spells' => ['pattern' => '/^[(*SKIP:n)]/'];
        yield 'one a quote spells' => ['pattern' => '/^\Q(*SKIP:n)\E/'];
    }

    /**
     * Under the "A" modifier, a skip that moves the search may take the JIT
     * to any start: where none was met, the first start alone is asked, and
     * the length of the string is no limit.
     */
    #[DataProvider('providePatternsWithALongNearMiss')]
    public function test_a_long_near_miss_is_given_where_no_skip_moved_the_search(string $pattern): void
    {
        $nearMiss = (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 40_000, 40_000);

        $this->assertSame(40_000, \strlen($nearMiss));
        if (self::runsTheJit()) {
            $this->assertSame(0, preg_match($pattern, $nearMiss));
        }
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $nearMiss));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsWithALongNearMiss(): iterable
    {
        yield 'a skip after a repeat' => ['pattern' => '/[a-z]+(*SKIP)\d/A'];
        yield 'a skip in a repeat' => ['pattern' => '/(?:a(*SKIP)b|c)+/A'];
        yield 'a skip whose mark is set' => ['pattern' => '/(?:a(*:n)(*SKIP:n)b|c)+/A'];
    }

    /**
     * A pattern whose near misses the JIT matches gets none in their place.
     * Each string that is one edit from "a" or "b" and refused by the
     * interpreter, "" and those that start otherwise aside, is matched.
     */
    #[Test]
    public function test_the_edits_the_jit_matches_are_passed_over(): void
    {
        $pattern = '/^(?:[ab](*SKIP:n)(*FAIL)|[^c]*|c(*SKIP:n)(*FAIL))/';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), 'a'), 'The interpreter refuses it.');
        if (self::runsTheJit()) {
            $this->assertSame(1, preg_match($pattern, 'a'), 'The JIT matches it.');
        }

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/^No near miss of .* was found: .* The JIT matches, or may match, \d+ of the strings, which the interpreter refuses\.$/Ds');

        (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
    }

    /**
     * "(?(R)" asks for the group named "R" where there is one, and no call
     * can be told from it: a near miss the JIT may match is not given. A
     * sample no skip was met for still is.
     */
    #[Test]
    public function test_a_group_named_as_the_condition_of_a_call_leaves_no_near_miss(): void
    {
        $pattern = '/^(?<R>a)(?:(*SKIP:n)b|c)$/';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), 'ac'), 'The interpreter refuses it.');
        if (self::runsTheJit()) {
            $this->assertSame(1, preg_match($pattern, 'ac'), 'The JIT matches it.');
        }
        $this->assertSame('ab', (new SampleGenerator(seed: 1))->generate($pattern));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/ The JIT matches, or may match, \d+ of the strings, which the interpreter refuses\.$/D');

        (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
    }

    /**
     * A sample is matched by both: the interpreter alone matches "aad",
     * which the third branch gives. Oracle: preg_match() with the JIT, and
     * the interpreter.
     */
    #[Test]
    #[DataProvider('providePatternsWithASample')]
    public function test_a_sample_is_matched_by_the_jit_too(string $pattern): void
    {
        for ($seed = 1; $seed <= 60; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            if (self::runsTheJit()) {
                $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d drew %s, which the JIT refuses.', $seed, var_export($sample, true)));
            }
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $sample), \sprintf('Seed %d drew %s, which the interpreter refuses.', $seed, var_export($sample, true)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsWithASample(): iterable
    {
        yield 'two skips, the mark of the first set' => ['pattern' => '/(?:a(*:m)a(*SKIP:m)(*SKIP:n)b|aad)/'];
        yield 'the second in a branch' => ['pattern' => '/(*:m)a(*SKIP:m)(?:a(*SKIP:n)b|c)|aad/'];
        yield 'a skip alone' => ['pattern' => '/(?:a(*SKIP:n)b|ac)/'];
        yield 'a skip under "^"' => ['pattern' => '/^(?:a(*SKIP:n)b|ac)/'];
        yield 'a mark another branch sets' => ['pattern' => '/^(?:x(*:n)|a)(?:(*SKIP:n)b|c)$/'];
    }

    /**
     * What a skip whose mark is never set leaves to match is still found:
     * both engines match "ac", the interpreter once it started again.
     */
    #[Test]
    public function test_a_sample_past_a_skip_that_finds_no_mark_is_still_given(): void
    {
        $pattern = '/a(*SKIP:n)(*FAIL)|ac/';
        if (self::runsTheJit()) {
            $this->assertSame(1, preg_match($pattern, 'ac'), 'The JIT.');
        }
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), 'ac'), 'The interpreter.');

        for ($seed = 1; $seed <= 10; $seed++) {
            $this->assertSame('ac', (new SampleGenerator(seed: $seed))->generate($pattern));
        }
    }

    /**
     * The cases of a pattern are what both answer, those the heuristics
     * build with the others.
     */
    #[Test]
    #[DataProvider('providePatternsWithCases')]
    public function test_the_cases_of_a_pattern_are_what_the_jit_answers_too(string $pattern): void
    {
        $cases = RegexParser::create()->parse($pattern)->accept(new TestCaseGenerator());

        $answers = [1 => $cases['matching'], 0 => $cases['non_matching']];
        $this->assertNotSame([], $answers[1]);
        $this->assertNotSame([], $answers[0]);
        foreach ($answers as $answer => $subjects) {
            foreach ($subjects as $subject) {
                if (self::runsTheJit()) {
                    $this->assertSame($answer, preg_match($pattern, $subject), \sprintf('The JIT on %s.', var_export($subject, true)));
                }
                $this->assertSame($answer, preg_match(PcreInterpreter::pattern($pattern), $subject), \sprintf('The interpreter on %s.', var_export($subject, true)));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsWithCases(): iterable
    {
        yield 'under "^"' => ['pattern' => '/^(?:a(*SKIP:n)b|ac)/'];
        yield 'a literal and a class' => ['pattern' => '/^(?:a(*SKIP:n)b|[a-c]{2})/'];
        yield 'a character the heuristics change' => ['pattern' => '/^(?:ab|a(*SKIP:n)b|a.?)$/'];
        yield 'two skips, the mark of the first set' => ['pattern' => '/(?:aad|a(*:m)a(*SKIP:m)(*SKIP:n)b)/'];
        yield 'a skip under the "A" modifier' => ['pattern' => '/(?:a(*SKIP)b|c|bc?)/A'];
        yield 'a skip whose mark is set, under the "A" modifier' => ['pattern' => '/(?:a(*:n)(*SKIP:n)b|c)/A'];
        yield 'a match the mark of a skip ends' => ['pattern' => '/(?:a(*:m)a(*SKIP:m)(*SKIP:n)b|aad)/'];
    }
}
