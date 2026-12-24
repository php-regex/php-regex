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
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ResourceLimitException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The generator package stands alone: SampleGenerator::generate() checks
 * its sample against the running engine, as the facade's generate() does,
 * without the facade.
 *
 * The check is made by PCRE2's interpreter, never by its JIT: the last
 * three tests pin the cases where preg_match(), called as PHP calls it by
 * default, answers otherwise for a sample the interpreter matches or a
 * near miss it refuses.
 */
final class VerifiedSampleTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * Oracle: preg_match('/(?!^)a/', 'a') is 0 and 'aa' is 1. The tree
     * alone draws "a"; the engine asks for text before it.
     */
    #[Test]
    public function test_a_sample_the_tree_alone_gets_wrong_is_checked_by_the_engine(): void
    {
        $parser = RegexParser::create();
        $this->assertSame('a', $parser->parse('/(?!^)a/')->accept(new SampleGenerator()));
        $this->assertSame(0, preg_match('/(?!^)a/', 'a'));

        $this->assertSame(1, preg_match('/(?!^)a/', (new SampleGenerator())->generate('/(?!^)a/')));
    }

    #[Test]
    #[DataProvider('provideMatched')]
    public function test_the_sample_is_one_the_engine_matches(string $pattern): void
    {
        $generator = new SampleGenerator();
        for ($draw = 0; $draw < 20; $draw++) {
            $this->assertSame(1, preg_match($pattern, $generator->generate($pattern)), $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideMatched(): iterable
    {
        yield 'word boundaries' => ['pattern' => '/\bword\b/'];
        yield 'condition with one valid branch' => ['pattern' => '/(?(?<!foo)cat|bar)/'];
        yield 'backreference' => ['pattern' => '/(a|b)\1/'];
        yield 'star delimiter' => ['pattern' => '*b\*c*'];
        // The class holds every delimiter the generator would test it
        // between: it falls back to "!", which the class matches.
        yield 'a class written with every delimiter' => ['pattern' => '/[^\/~#%@;a-zA-Z0-9]/'];
    }

    /**
     * A negated class draws the first usual character it holds, "b" for
     * "[^a]", which the word boundary after it refuses at every draw: the
     * draws are made again wider, the class giving any of the printable
     * characters it holds. A class the first draws fit still gives its
     * first character.
     */
    #[Test]
    #[DataProvider('provideClassesEveryFirstDrawRefuses')]
    public function test_a_class_whose_first_character_is_refused_gives_another(string $pattern, string $matched, string $refused): void
    {
        $this->assertSame(1, preg_match($pattern, $matched));
        $this->assertSame(0, preg_match($pattern, $refused));

        for ($seed = 1; $seed <= 8; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d gave %s.', $seed, json_encode($sample)));
            $this->assertSame('b', (new SampleGenerator(seed: $seed))->generate('/^[^a]$/'));
        }

        foreach ((new SampleGenerator(seed: 1))->generateDistinct($pattern, 3) as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample), json_encode($sample) ?: '');
        }
    }

    /**
     * Draws the bytes of their strings ended are not made again wider: the
     * failure says how many were tried. Oracle: the possessive repeat
     * takes the "c", so nothing matches.
     */
    #[Test]
    public function test_draws_their_bytes_ended_are_not_made_again_wider(): void
    {
        $pattern = '/^[a-z]++c/';
        $this->assertSame(0, preg_match($pattern, str_repeat('a', 1999).'c'));

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, 2000);
            self::fail('A sample the possessive repeat refuses was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertMatchesRegularExpression('/ The search ended once \d+ strings were tried, \d+ bytes in all\.$/', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string, refused: string}>
     */
    public static function provideClassesEveryFirstDrawRefuses(): iterable
    {
        yield 'a boundary at the end' => ['pattern' => '/^[^a]\B$/', 'matched' => '!', 'refused' => 'b'];
        yield 'a boundary at the end, under u' => ['pattern' => '/^[^a]\B$/u', 'matched' => '!', 'refused' => 'b'];
    }

    #[Test]
    public function test_a_pattern_nothing_matches_has_no_sample(): void
    {
        try {
            (new SampleGenerator())->generate('/a+(*FAIL)/');
            self::fail('A sample was given for a pattern nothing matches.');
        } catch (SampleGenerationException $e) {
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);
            $this->assertSame('No sample matching /a+(*FAIL)/ was found: the pattern may match nothing, or its assertions ask for more than the samples give.', $e->getMessage());
        }
    }

    /**
     * Each check runs to the backtrack limit; eight samples the engine gave
     * up on end the search, and none is padded.
     */
    #[Test]
    public function test_the_samples_the_engine_gave_up_on_are_named(): void
    {
        try {
            (new SampleGenerator())->generate('/(?:\w|\w){25}\z!/');
            self::fail('A sample was given for a pattern nothing matches.');
        } catch (SampleGenerationException $e) {
            $this->assertSame('No sample matching /(?:\w|\w){25}\z!/ was found: the engine gave up checking 8 of the samples (Backtrack limit exhausted).', $e->getMessage());
        }
    }

    /**
     * The checks of a text against an assertion count with the checks of
     * the samples: eight the engine gave up on end the search, where every
     * one of the hundreds made ran to the backtrack limit. Oracle: the
     * interpreter gives up on the pattern read over a text it drew, the
     * lookahead's put after what follows it.
     */
    #[Test]
    public function test_the_checks_of_an_assertion_the_engine_gave_up_on_end_the_search(): void
    {
        $this->assertFalse(@preg_match('/(*NO_JIT)\A(?:(?=(?:a+)+b)a{30}c)/', str_repeat('a', 30).'caab'));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());

        try {
            (new SampleGenerator(seed: 1))->generate('/(?=(?:a+)+b)a{30}c/');
            self::fail('A sample was given for a pattern nothing matches.');
        } catch (SampleGenerationException $e) {
            $this->assertSame('No sample matching /(?=(?:a+)+b)a{30}c/ was found: the engine gave up checking 8 of the samples (Backtrack limit exhausted).', $e->getMessage());
        }

        // The visit of the tree alone checks the same parts, and ends the
        // same way: it has no pattern to name.
        try {
            RegexParser::create()->parse('/(?=(?:a+)+b)a{30}c/')->accept(new SampleGenerator(seed: 1));
            self::fail('A sample was built from a tree whose parts the engine gave up checking.');
        } catch (SampleGenerationException $e) {
            $this->assertSame('No sample was built: the engine gave up checking 8 of its parts (Backtrack limit exhausted).', $e->getMessage());
        }
    }

    /**
     * A long sample of a group that is repeated passes the stack of the
     * JIT: preg_match() answers false for it, where the interpreter that
     * checked it answers 1. Oracle: the interpreter in this process, the
     * JIT in a PHP of its own.
     */
    #[Test]
    public function test_a_long_sample_the_interpreter_matches_may_pass_the_stack_of_the_jit(): void
    {
        $sample = (new SampleGenerator(seed: 1))->generate('/^(a|b)+$/', 8000, 8000);

        $this->assertSame(8000, \strlen($sample));
        $this->assertSame(1, preg_match('/(*NO_JIT)^(a|b)+$/', $sample), 'The interpreter matches the sample.');

        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched('/^(a|b)+$/', substr($sample, 0, 64)), 'Oracle, JIT: a short sample is matched.');
            $this->assertFalse(JitInAFreshProcess::matched('/^(a|b)+$/', $sample), 'Oracle, JIT: the long sample exhausts its stack.');
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('What preg_match() answers for a long sample');
    }

    /**
     * From PCRE2 10.43 a lookbehind takes several lengths, and the JIT
     * does not hold a possessive repeat, an atomic group or "\R" at its
     * end as the interpreter does: it refuses a sample the interpreter
     * matches, and matches a near miss the interpreter refuses. Those are
     * given where the pattern turns the JIT off, and to no pattern the JIT
     * runs. The cases of TestCaseGenerator hold the same. Oracle: the
     * interpreter in this process, the JIT in a PHP of its own.
     */
    #[Test]
    public function test_the_jit_reads_a_lookbehind_of_several_lengths_otherwise(): void
    {
        $refused = '/^\r(?<!\R)\n$/';
        $taken = '/^.(?<=.{1,2}+).?$/s';
        $this->requiresCompile($taken);

        $sample = (new SampleGenerator(seed: 1))->generate(PcreInterpreter::pattern($refused));
        $nearMiss = (new SampleGenerator(seed: 1))->generateNearMiss(PcreInterpreter::pattern($taken), 2, 2);
        $parser = RegexParser::create();
        $matching = $parser->parse(PcreInterpreter::pattern($refused))->accept(new TestCaseGenerator())['matching'];
        $nonMatching = $parser->parse(PcreInterpreter::pattern($taken))->accept(new TestCaseGenerator())['non_matching'];

        $this->assertSame("\r\n", $sample);
        $this->assertSame(1, preg_match('/(*NO_JIT)^\r(?<!\R)\n$/', $sample), 'The interpreter matches the sample.');
        $this->assertSame(2, \strlen($nearMiss));
        $this->assertSame(0, preg_match('/(*NO_JIT)^.(?<=.{1,2}+).?$/s', $nearMiss), 'The interpreter refuses the near miss.');
        $this->assertSame(["\r\n"], $matching);
        $this->assertSame('a ', $nonMatching[0]);
        $this->assertSame(0, preg_match('/(*NO_JIT)^.(?<=.{1,2}+).?$/s', $nonMatching[0]), 'The interpreter refuses the case.');

        if (self::runsTheJit()) {
            $this->assertSame(0, JitInAFreshProcess::matched($refused, $sample), 'Oracle, JIT: the sample is refused.');
            $this->assertSame(1, JitInAFreshProcess::matched($taken, $nearMiss), 'Oracle, JIT: the near miss is matched.');
            $this->assertSame(1, JitInAFreshProcess::matched($taken, $nonMatching[0]), 'Oracle, JIT: the non-matching case is matched.');

            $this->assertSame([], $parser->parse($refused)->accept(new TestCaseGenerator())['matching']);
            $this->assertNotContains('a ', $parser->parse($taken)->accept(new TestCaseGenerator())['non_matching']);
            foreach ([
                'No sample matching' => static fn (): string => (new SampleGenerator(seed: 1))->generate($refused),
                'No near miss of' => static fn (): string => (new SampleGenerator(seed: 1))->generateNearMiss($taken, 2, 2),
            ] as $none => $draw) {
                try {
                    $this->fail(\sprintf('%s was expected, and %s was given.', $none, var_export($draw(), true)));
                } catch (SampleGenerationException $e) {
                    $this->assertStringStartsWith($none, $e->getMessage());
                }
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('What preg_match() answers for a lookbehind of several lengths');
    }

    /**
     * From PCRE2 10.44, preg_match() given no $matches answers false, with
     * an internal error, for a sample of a recursion that may match
     * nothing, where the call that asks for the groups answers 1 as the
     * check of the sample does: the reverse of a "\K" that moves the start
     * of the match past its end. PCRE2 10.42 answers 1 to both, whatever
     * the PHP. Oracle: both calls, in this process.
     */
    #[Test]
    public function test_a_recursion_that_matches_nothing_is_an_error_without_the_groups(): void
    {
        $sample = (new SampleGenerator(seed: 3))->generate('/^(?R)??a*$/');

        $this->assertSame('', $sample);
        $this->assertSame(1, preg_match('/^(?R)??a*$/', $sample, $groups), 'Asked for the groups, the engine matches the sample.');
        $this->assertSame([''], $groups);

        $this->requiresPcre2('10.44', 'What preg_match() answers without $matches for a recursion that matches nothing');
        $this->assertFalse(@preg_match('/^(?R)??a*$/', $sample));
        $this->assertSame(\PREG_INTERNAL_ERROR, preg_last_error());
    }

    /**
     * A call that runs the group it stands in before any character is read
     * has PCRE2's interpreter end the match with an error, which is no
     * answer: eight of them end the search, and the message says so.
     */
    #[Test]
    #[DataProvider('providePatternsThatCallThemselvesAtOnce')]
    public function test_a_recursion_that_reads_nothing_first_has_no_sample(string $pattern): void
    {
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), 'a'));
        $this->assertSame(\PREG_INTERNAL_ERROR, preg_last_error());

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No sample matching '.$pattern.' was found: the engine gave up checking 8 of the samples (Internal error).');

        (new SampleGenerator(seed: 1))->generate($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsThatCallThemselvesAtOnce(): iterable
    {
        yield 'anchored' => ['pattern' => '/^((?1)b|a)$/'];
        yield 'after a boundary, at any start' => ['pattern' => '/\b((?1)|a)/'];
    }

    #[Test]
    public function test_a_pattern_the_parser_judges_invalid_has_no_sample(): void
    {
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No sample matching /a\j/ can be drawn: ');

        (new SampleGenerator())->generate('/a\j/');
    }

    #[Test]
    public function test_the_parser_given_judges_the_pattern(): void
    {
        $parser = RegexParser::create();

        $this->assertSame(1, preg_match('/\d{3}-[A-Z]{2}/', (new SampleGenerator(parser: $parser))->generate('/\d{3}-[A-Z]{2}/')));
    }

    /**
     * The generator reads every pattern with the parser it was built with,
     * its limits and its target included.
     */
    #[Test]
    public function test_the_parser_the_generator_is_built_with_reads_every_pattern(): void
    {
        $this->assertSame('abcdef', (new SampleGenerator())->generate('/abcdef/'));

        $generator = new SampleGenerator(parser: RegexParser::create(['cache' => null, 'max_pattern_length' => 5]));

        try {
            $generator->generate('/abcdef/');
            $this->fail('The parser the generator was built with was not asked.');
        } catch (ResourceLimitException $e) {
            $this->assertStringContainsString('5', $e->getMessage());
        }

        $this->expectException(ResourceLimitException::class);

        $generator->generate('/ghijkl/');
    }

    #[Test]
    public function test_a_seed_makes_the_checked_sample_reproducible(): void
    {
        $generator = new SampleGenerator(seed: 42);
        $first = $generator->generate('/[A-Z]{3}-\d{4}/');
        $generator = new SampleGenerator(seed: 42);

        $this->assertSame($first, $generator->generate('/[A-Z]{3}-\d{4}/'));
    }
}
