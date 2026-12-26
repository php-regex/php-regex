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
use PHPRegex\Tests\Support\JitInAFreshProcess;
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
 * start alone. The two do not pass over the same starts, and one may so
 * miss the "(*SKIP)" or the "(*COMMIT)" of a lookahead the other meets; and
 * they end different calls where a verb is met in a group that runs in
 * itself. The generator asks the interpreter alone, and what it gives is
 * matched, or refused, by both.
 *
 * PHP keeps a pattern it compiled while the JIT was off, and runs it without
 * the JIT from then on: the space before a pattern the JIT is asked about
 * gives it a compilation of its own.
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
            $this->assertSame(1 - $interpreter, JitInAFreshProcess::matched($pattern, $subject), 'The JIT.');
        }

        $this->assertSame($interpreter, preg_match(PcreInterpreter::pattern($pattern), $subject), 'The interpreter.');
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, interpreter: int}>
     */
    public static function provideStringsTheTwoAnswerApart(): iterable
    {
        yield 'an empty string tried twice' => ['pattern' => '/(?(?!(*SKIP:n)a|)b)/', 'subject' => '', 'interpreter' => 1];
        yield 'first in an atomic group, past a repeat' => ['pattern' => '/^a?(?>(*SKIP:n)|c)(?:a(*SKIP:n)b|a)$/', 'subject' => 'a', 'interpreter' => 0];
        yield 'a mark no part of the pattern sets, under "^"' => ['pattern' => '/^(?:a(*SKIP:n)b|ac)/', 'subject' => 'ac', 'interpreter' => 0];
        yield 'the same under the "A" modifier' => ['pattern' => '/(?:a(*SKIP:n)b|ac)/A', 'subject' => 'ac', 'interpreter' => 0];
        yield 'in a negative lookahead' => ['pattern' => '/^(?!a(*SKIP:n)b|ac)a/', 'subject' => 'ad', 'interpreter' => 0];
        yield 'a mark another branch sets' => ['pattern' => '/^(?:x(*:n)|a)(?:(*SKIP:n)b|c)/', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a name in another case' => ['pattern' => '/^(*:N)(?:a(*SKIP:n)b|ac)/i', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a skip whose mark is set, before a verb that ends the search' => ['pattern' => '/a(*:m)a(*SKIP:m)(*SKIP:n)b|aa(*COMMIT)z|a[cd]/', 'subject' => 'aac', 'interpreter' => 0];
        yield 'a skip under the "A" modifier' => ['pattern' => '/a(*SKIP)b|c/A', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a skip whose mark is set, under the "A" modifier' => ['pattern' => '/a(*:n)(*SKIP:n)b|c/A', 'subject' => 'ac', 'interpreter' => 0];
        yield 'a skip whose mark is set, met before one whose mark is not' => ['pattern' => '/(?:a(*:m)a(*SKIP:m)(*SKIP:n)b|aad)/', 'subject' => 'aad', 'interpreter' => 1];
        yield 'in the lookahead a condition asks' => ['pattern' => '/^(?(?=a(*SKIP:n)b|ac)a[bc]|a[^bc])$/', 'subject' => 'ad', 'interpreter' => 0];
        yield 'before a call of the group it stands in' => ['pattern' => '/^(a(*SKIP:n)b|a[^b])(?1)$/', 'subject' => 'acab', 'interpreter' => 0];
        yield 'a mark the lookahead around it sets' => ['pattern' => '/^(?!a(*:n)(?!(*SKIP:n)c))\w+$/', 'subject' => 'ab', 'interpreter' => 1];
        yield 'a call of the whole pattern, under the "A" modifier' => ['pattern' => '/a|c(*SKIP)\w(?R)/A', 'subject' => 'ca', 'interpreter' => 0];
        yield 'a verb that ends the search, past the start the JIT goes to' => ['pattern' => '/(*SKIP:n)(*COMMIT)c(?!(?<=.c)(?:(*SKIP:n)b|a))a/', 'subject' => 'xca', 'interpreter' => 0];
        yield 'a skip with no name in a lookahead' => ['pattern' => '/(?=x.(*SKIP)c|a)(?:ab)|c/', 'subject' => 'xab', 'interpreter' => 0];
        yield 'a verb that ends the search in a lookahead' => ['pattern' => '/(?=(*COMMIT)a)(?:a)|c/', 'subject' => 'ba', 'interpreter' => 0];
        yield 'a skip with no name in a group that runs in itself' => ['pattern' => '/^(b(?:(?1)(*SKIP)(?1)|b))/', 'subject' => 'bbbb', 'interpreter' => 0];
        yield 'the same with a verb that ends the attempt' => ['pattern' => '/^(b(?:(?1)(*PRUNE)(?1)|b))/', 'subject' => 'bbbb', 'interpreter' => 0];
        yield 'a match the end of another call gives' => ['pattern' => '/^(a(?1)(*SKIP)a?a|)b/', 'subject' => 'aab', 'interpreter' => 1];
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
                    $this->assertSame(0, preg_match(' '.$pattern, $nearMiss), \sprintf('Seed %d drew %s, which the JIT matches.', $seed, var_export($nearMiss, true)));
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
        yield 'in the lookahead a condition asks' => ['pattern' => '/^(?(?=a(*SKIP:n)b|ac)a[bc]|a[^bc])$/'];
        yield 'before a call of the group it stands in' => ['pattern' => '/^(a(*SKIP:n)b|a[^b])(?1)$/'];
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
        yield 'a call of the whole pattern, under the "A" modifier' => ['pattern' => '/a|c(*SKIP)\w(?R)/A'];
        yield 'the same call made of a group' => ['pattern' => '/(a|c(*SKIP)\w(?1))/A'];
        yield 'the first character known past a skip and a verb that ends the search' => ['pattern' => '/(*COMMIT)(*SKIP:n)b/'];
        yield 'a verb that ends the search between two skips' => ['pattern' => '/(*SKIP:n)(*COMMIT)c(?!(?<=.c)(?:(*SKIP:n)b|a))a/'];
        yield 'a skip with no name past a call of the whole pattern' => ['pattern' => '/(b(?R)|)(*SKIP)b/', 'count' => 20];
        yield 'the same, a comment last' => ['pattern' => '/(b(?R)|)(*SKIP)b # last/x', 'count' => 20];
        yield 'a skip with no name in a group that runs in itself' => ['pattern' => '/^(b(?:(?1)(*SKIP)(?1)|b))/'];
        yield 'a verb that ends the attempt in a group that runs in itself' => ['pattern' => '/^(b(?:(?1)(*PRUNE)(?1)|b))/'];
        yield 'a verb that ends the search in a group that runs in itself' => ['pattern' => '/^(b(?:(?1)(*COMMIT)(?1)|b))/'];
        yield 'a skip with no name beside one that is passed over, in a call' => ['pattern' => '/(?1)(\w(?R)|(*SKIP:n)(*SKIP))\w/', 'count' => 20];
        yield 'a skip with no name in a lookahead' => ['pattern' => '/(?=x.(*SKIP)c|a)(?:ab)|c/'];
        yield 'the same before the character it reads' => ['pattern' => '/b(?=b?(*SKIP)a)ba/'];
        yield 'a verb that ends the search in a lookahead' => ['pattern' => '/(?=(*COMMIT)a)(?:a)|c/'];
        yield 'in a lookbehind' => ['pattern' => '/(?<=x(*SKIP:n)|y)(?:a(*SKIP:n)b|ac)/'];
        yield 'beside a skip with no name in a lookbehind' => ['pattern' => '/(?<=x(*SKIP)|y)(?:a(*SKIP:n)b|ac)/'];
        yield 'first in an atomic group, past a repeat' => ['pattern' => '/^a?(?>(*SKIP:n)|c)(?:a(*SKIP:n)b|a)$/'];
        yield 'beside a "(*THEN)"' => ['pattern' => '/^(?:a(*SKIP:n)b|a(*THEN)c|a[c-e])$/'];
    }

    #[Test]
    #[DataProvider('providePatternsTheParserRefuses')]
    public function test_a_pattern_the_parser_refuses_is_not_said_to_be_read_alike(string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, ''), 'PCRE refuses it.');

        $skips = PatternUnderTheJit::of($pattern, RegexParser::create(), new PcreEngine())?->on('a');

        $this->assertInstanceOf(SkipsUnderTheJit::class, $skips);
        $this->assertNull($skips->atStart);
        $this->assertNull($skips->settled);
        $this->assertNull($skips->pattern);
        $this->assertFalse($skips->exact);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsTheParserRefuses(): iterable
    {
        yield 'a group left open' => ['pattern' => '/a(*SKIP:n)(/'];
        yield 'a group closed twice' => ['pattern' => '/a(*SKIP:n)b)/'];
    }

    /**
     * "(?(R)", which writes a skip the JIT passes over, asks for a group of
     * that name where there is one: nothing tells what the JIT makes of a
     * string that met the skip.
     */
    #[Test]
    public function test_a_group_named_r_leaves_the_samples_that_met_no_skip(): void
    {
        $pattern = '/^(?<R>b)?(?:a(*SKIP:n)b|ac)$/';
        $sample = (new SampleGenerator(seed: 1))->generate($pattern);

        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $sample), 'The interpreter matches it.');
        if (self::runsTheJit()) {
            $this->assertSame(1, preg_match(' '.$pattern, $sample), 'The JIT matches it.');
        }

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/ The JIT matches, or may match, \d+ of the strings, which the interpreter refuses\.$/D');

        (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
    }

    /**
     * @param list<string> $matched the strings both match, of those the test asks for
     */
    #[Test]
    #[DataProvider('providePatternsBothReadAlike')]
    public function test_a_pattern_both_read_alike_is_asked_once(string $pattern, array $matched): void
    {
        foreach (['', 'a', 'b', 'aa', 'ab', 'ac', 'ad', 'aab', 'aac', 'bab', 'bac', '(', 'S', '(*SKIP:n)'] as $subject) {
            $answer = \in_array($subject, $matched, true) ? 1 : 0;
            $this->assertSame($answer, preg_match(PcreInterpreter::pattern($pattern), $subject), \sprintf('The interpreter on %s.', var_export($subject, true)));
            if (self::runsTheJit()) {
                $this->assertSame($answer, preg_match(' '.$pattern, $subject), \sprintf('The JIT on %s.', var_export($subject, true)));
            }
        }

        $this->assertNull(PatternUnderTheJit::of($pattern, RegexParser::create(), new PcreEngine()));
    }

    /**
     * @return iterable<string, array{pattern: string, matched: list<string>}>
     */
    public static function providePatternsBothReadAlike(): iterable
    {
        yield 'no skip' => ['pattern' => '/^a(*COMMIT)b|ac/', 'matched' => ['ab', 'bac']];
        yield 'a skip with no name' => ['pattern' => '/^(?:a(*SKIP)b|ac)/', 'matched' => ['ab']];
        yield 'a skip with an empty name' => ['pattern' => '/^(?:a(*SKIP:)b|ac)/', 'matched' => ['ab']];
        yield 'a skip with no name and no anchor' => ['pattern' => '/(?:a(*SKIP)b|c)/', 'matched' => ['ab', 'ac', 'aab', 'aac', 'bab', 'bac']];
        yield 'a skip with no name in a negative lookahead, under the "A" modifier' => ['pattern' => '/(?!a(*SKIP)b|ac)a/A', 'matched' => ['a', 'aa', 'ac', 'ad', 'aab', 'aac']];
        yield 'a verb that ends the search in a negative lookahead' => ['pattern' => '/a(?!(*COMMIT)b)/', 'matched' => ['a', 'aa', 'ac', 'ad', 'aab', 'aac', 'bac']];
        yield 'a verb that ends the attempt in a lookahead' => ['pattern' => '/a(?=(*PRUNE)b|c)/', 'matched' => ['ab', 'aab', 'bab']];
        yield 'a skip with no name in a group called past its end' => ['pattern' => '/^(a(*SKIP)b|ac)(?1)?$/', 'matched' => ['ab']];
        yield 'one a class spells' => ['pattern' => '/^[(*SKIP:n)]/', 'matched' => ['(', 'S', '(*SKIP:n)']];
        yield 'one a quote spells' => ['pattern' => '/^\Q(*SKIP:n)\E/', 'matched' => ['(*SKIP:n)']];
    }

    /**
     * The interpreter and the JIT do not pass over the same starts. A verb
     * the lookahead holds ends the search of the JIT at a start where the
     * interpreter knows that no match begins: the pattern it is asked for
     * instead says so of every start.
     */
    #[Test]
    #[DataProvider('providePatternsSearchedFromAStartWithNoMatch')]
    public function test_what_the_interpreter_answers_where_it_stops_at_no_verb_is_what_the_jit_does(string $pattern, string $subject): void
    {
        if (self::runsTheJit()) {
            $this->assertSame(0, JitInAFreshProcess::matched($pattern, $subject));
        }

        $settled = PatternUnderTheJit::of($pattern, RegexParser::create(), new PcreEngine())?->on($subject)?->settled;
        $this->assertNotNull($settled);
        $this->assertNotSame(1, preg_match(PcreInterpreter::pattern($settled), $subject));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($settled), 'aa'));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function providePatternsSearchedFromAStartWithNoMatch(): iterable
    {
        yield 'a verb that ends the search' => ['pattern' => '/((?=(*COMMIT)a)b|a)a/', 'subject' => 'caa'];
        yield 'a comment last' => ['pattern' => '/((?=(*COMMIT)a)b|a)a # last/x', 'subject' => 'caa'];
    }

    /**
     * preg_match() runs a pattern that opens with "(*NO_JIT)" with the
     * interpreter: what the JIT would answer takes nothing from it.
     */
    #[Test]
    #[DataProvider('providePatternsTheJitDoesNotRun')]
    public function test_a_pattern_the_jit_does_not_run_keeps_its_near_misses(string $pattern, string $refused): void
    {
        $this->assertSame(0, preg_match($pattern, $refused));

        $this->assertNull(PatternUnderTheJit::of($pattern, RegexParser::create(), new PcreEngine()));
        for ($seed = 1; $seed <= 3; $seed++) {
            $this->assertSame(0, preg_match($pattern, (new SampleGenerator(seed: $seed))->generateNearMiss($pattern)), 'Seed '.$seed);
        }
        $this->assertNotSame([], RegexParser::create()->parse($pattern)->accept(new TestCaseGenerator())['non_matching']);
    }

    /**
     * @return iterable<string, array{pattern: string, refused: string}>
     */
    public static function providePatternsTheJitDoesNotRun(): iterable
    {
        yield 'a group named "R"' => ['pattern' => '/(*NO_JIT)^(?<R>a)(?:(*SKIP:n)b|c)$/', 'refused' => 'ac'];
        yield 'a skip that ends each string but one kind' => ['pattern' => '/(*NO_JIT)^(?:[ab](*SKIP:n)(*FAIL)|[^c]*|c(*SKIP:n)(*FAIL))/', 'refused' => 'a'];
        yield 'after another option' => ['pattern' => '/(*UTF)(*NO_JIT)a(*SKIP)b|c/A', 'refused' => 'ac'];
    }

    /**
     * Under the "A" modifier, a skip that moves the search may take the JIT
     * to any start: where none was met, the first start alone is asked, and
     * the length of the string is no limit.
     */
    #[Test]
    #[DataProvider('providePatternsWithALongNearMiss')]
    public function test_a_long_near_miss_is_given_where_no_skip_moved_the_search(string $pattern): void
    {
        $nearMiss = (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 40_000, 40_000);

        $this->assertSame(40_000, \strlen($nearMiss));
        if (self::runsTheJit()) {
            $this->assertSame(0, preg_match(' '.$pattern, $nearMiss));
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
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, 'a'), 'The JIT matches it.');
        }

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/^No near miss of .* was found: .* The JIT matches, or may match, \d+ of the strings, which the interpreter refuses\.$/Ds');

        (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
    }

    /**
     * The interpreter starts the attempt again where a skip found no mark,
     * on an empty string too, which it then matches: the first attempt,
     * which fails, is not its answer.
     */
    #[Test]
    public function test_an_empty_string_the_interpreter_tries_twice_is_no_near_miss(): void
    {
        $pattern = '/(?(?!(*SKIP:n)a|)b)/';
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), ''));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern).'A', ''));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/ was found: it matches every string that was tried\.$/D');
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
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, 'ac'), 'The JIT matches it.');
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
                $this->assertSame(1, preg_match(' '.$pattern, $sample), \sprintf('Seed %d drew %s, which the JIT refuses.', $seed, var_export($sample, true)));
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
        yield 'a mark the lookahead around it sets' => ['pattern' => '/^(?!a(*:n)(?!(*SKIP:n)c))\w+$/'];
        yield 'a skip with no name in a group that runs in itself' => ['pattern' => '/^(a(?1)(*SKIP)a?a|)b/'];
        yield 'a verb that ends the attempt in a group that runs in itself' => ['pattern' => '/^(a(?1)(*PRUNE)a?a|)b/'];
        yield 'a skip with no name past a call of the whole pattern' => ['pattern' => '/(b(?R)|)(*SKIP)b/'];
        yield 'the same, a comment last' => ['pattern' => '/(b(?R)|)(*SKIP)b # last/x'];
        yield 'the same, a quote last' => ['pattern' => '/(b(?R)|)(*SKIP)\Qb/'];
        yield 'a skip with no name in a lookahead' => ['pattern' => '/b(?=b?(*SKIP)a)ba/'];
        yield 'a verb that ends the search in a lookahead, past the start' => ['pattern' => '/(?<=x)(?=(*COMMIT)a)ab?/'];
        yield 'beside a skip with no name in a lookbehind' => ['pattern' => '/(?<=x(*SKIP)|y)(?:a(*SKIP:n)b|ac)/'];
        yield 'beside a "(*THEN)"' => ['pattern' => '/^(?:a(*SKIP:n)b|a(*THEN)c|a[c-e])$/'];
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
            $this->assertSame(1, preg_match(' '.$pattern, 'ac'), 'The JIT.');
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
                    $this->assertSame($answer, preg_match(' '.$pattern, $subject), \sprintf('The JIT on %s.', var_export($subject, true)));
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
        yield 'a call of the whole pattern, under the "A" modifier' => ['pattern' => '/a|c(*SKIP)\w(?R)/A'];
        yield 'a skip with no name in a lookahead' => ['pattern' => '/b(?=b?(*SKIP)a)ba/'];
        yield 'a verb that ends the search in a lookahead' => ['pattern' => '/(?=(*COMMIT)a)(?:a)|c/'];
        yield 'a skip with no name in a group that runs in itself' => ['pattern' => '/^(a(?1)(*SKIP)a?a|)b/'];
        yield 'a skip with no name beside one that is passed over, in a call' => ['pattern' => '/(?1)(\w(?R)|(*SKIP:n)(*SKIP))\w/'];
        yield 'a mark the lookahead around it sets' => ['pattern' => '/^(?!a(*:n)(?!(*SKIP:n)c))\w+$/'];
    }
}
