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
use PHPRegex\Generator\LookbehindsUnderTheJit;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * From PCRE2 10.43 a lookbehind may match texts of several lengths. The JIT
 * matches such a one as if the subject ended where it stands, and the
 * interpreter reads on past that place: the two answer otherwise where the
 * lookbehind looks at its end. The generator asks the interpreter alone, and
 * what it gives is matched, or refused, by both.
 */
final class LookbehindsUnderTheJitTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * What the two answer where they differ, on every release that compiles
     * the pattern: the fact the generator is built on.
     */
    #[Test]
    #[DataProvider('provideStringsTheTwoAnswerApart')]
    public function test_the_jit_and_the_interpreter_answer_apart(string $pattern, string $subject, int $interpreter): void
    {
        $this->requiresCompile($pattern);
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
        yield '"\R" last' => ['pattern' => '/(?<=\R)\n/', 'subject' => "\r\n", 'interpreter' => 0];
        yield 'a possessive repeat last' => ['pattern' => '/(?<=a{1,2}+)a/', 'subject' => 'aa', 'interpreter' => 0];
        yield 'the same in a negative lookbehind' => ['pattern' => '/(?<!b?+)b/', 'subject' => 'b', 'interpreter' => 1];
        yield 'an atomic group last' => ['pattern' => '/(?<=(?>a{1,2}))a/', 'subject' => 'aa', 'interpreter' => 0];
        yield 'a word boundary last' => ['pattern' => '/(?<=a{1,2}\b)a/', 'subject' => 'aa', 'interpreter' => 0];
        yield 'the end of the subject last' => ['pattern' => '/(?<=a{1,2}$)a/', 'subject' => 'aa', 'interpreter' => 0];
        yield 'a lookahead last' => ['pattern' => '/(?<=a{1,2}(?=b))b/', 'subject' => 'ab', 'interpreter' => 1];
        yield 'a branch of one length beside another' => ['pattern' => '/(?<=a\b|b{1,2})a/', 'subject' => 'aa', 'interpreter' => 0];
    }

    /**
     * No string the two answer apart is given: a sample is matched and a
     * near miss refused by both. Oracle: preg_match() with the JIT, and the
     * interpreter.
     */
    #[Test]
    #[DataProvider('providePatternsWithBoth')]
    public function test_a_sample_and_a_near_miss_are_what_the_jit_answers_too(string $pattern, int $nearMisses = 8): void
    {
        $this->requiresCompile($pattern);

        for ($seed = 1; $seed <= 12; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            foreach ([1 => [$generator->generate($pattern)], 0 => $generator->generateNearMisses($pattern, $nearMisses)] as $answer => $strings) {
                foreach ($strings as $string) {
                    if (self::runsTheJit()) {
                        $this->assertSame($answer, preg_match($pattern, $string), \sprintf('Seed %d drew %s: the JIT.', $seed, var_export($string, true)));
                    }
                    $this->assertSame($answer, preg_match(PcreInterpreter::pattern($pattern), $string), \sprintf('Seed %d drew %s: the interpreter.', $seed, var_export($string, true)));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, nearMisses?: int}>
     */
    public static function providePatternsWithBoth(): iterable
    {
        yield '"\R" last' => ['pattern' => '/(?<=\R)\n/'];
        yield '"\R" last, in a negative lookbehind' => ['pattern' => '/^.(?<!\R)\n?$/s'];
        yield 'a possessive repeat last' => ['pattern' => '/(?<=a{1,2}+)a?b/'];
        yield 'a possessive repeat before what follows' => ['pattern' => '/(?<=a?+b)c/'];
        yield 'a possessive repeat last, between anchors' => ['pattern' => '/^.(?<=.{1,2}+).?$/s', 'nearMisses' => 1];
        yield 'under the "A" modifier' => ['pattern' => '/a{1,2}(?<=a{1,2}+)a?b/A'];
        yield 'a group a call runs too' => ['pattern' => '/(?<=(a{1,2}))(?1)b/'];
        yield 'beside a skip to a name' => ['pattern' => '/^(?:a(*SKIP:n)b|ac(?<=c{1,2}+)c?)$/'];
        yield 'a word boundary last' => ['pattern' => '/^\w-?(?<=\w{1,2}\b|-)b$/', 'nearMisses' => 4];
        yield 'a line start, under "m"' => ['pattern' => '/(?<=^|,\s{0,2})b/m'];
        yield 'a repeat that gives back' => ['pattern' => '/(?<=a{1,2})b/'];
        yield 'a branch of each length' => ['pattern' => '/(?<=^|-|\bab)c/'];
        yield 'a repeat that ends the last branch' => ['pattern' => '/(?<=a|bb?)b/'];
        yield 'an atomic group last, or nothing' => ['pattern' => '/(?<=(?>a{0,2}))b/'];
        yield 'a lookahead first' => ['pattern' => '/(?<=(?=a)\w{1,3})b/'];
        yield 'a negative lookahead first' => ['pattern' => '/(?<=(?!foo)\w{1,5}) x/'];
        yield 'an atomic group first' => ['pattern' => '/(?<=(?>a|b)c{1,2})d/'];
        yield 'a line end before what follows' => ['pattern' => '/(?<=^\w{1,3}$\n)x/m'];
        yield 'a word boundary before what follows' => ['pattern' => '/(?<=\w\b.?)x/s'];
        yield 'a line of an indented list' => ['pattern' => '/(?<=^\s{0,4}(?!#)\S{1,9}: )v/m'];
        yield 'a branch that asks for no lookbehind' => ['pattern' => '/foo|(?<=(?>a|ab))c/'];
        yield 'another between anchors' => ['pattern' => '/^foo$|(?<=(?>\r\n|\n))x/'];
        yield 'another beside a negative one' => ['pattern' => '/(?:foo|(?<!(?>https?:))bar)/'];
        yield 'an atomic group of line ends' => ['pattern' => '/(?<=(?>\r\n|\n|\r))\w+/'];
        yield 'an atomic group in a negative lookbehind' => ['pattern' => '/(?<!(?>https?:))\/\/\w+/'];
        yield 'a call of a group of several lengths' => ['pattern' => '/(?(DEFINE)(?<w>ab?))(?<=(?&w))c/'];
        yield 'a line start, then a repeat' => ['pattern' => '/(?<=^\s?)a/m'];
        yield 'line ends repeated' => ['pattern' => '/(?<=\R{1,2})\w/'];
        yield 'an end of a word past a repeat' => ['pattern' => '/(?<=a?[[:>:]]) /'];
        yield 'one inside another' => ['pattern' => '/(?<=(?<=(?>a|ab)c?)d{1,2}+)e/'];
        yield 'after characters of three bytes' => ['pattern' => '/^€(?<=€{1,2}+)€?$/u'];
        yield 'one that calls a group with another in it' => ['pattern' => '/(?<=(?<g>(?<=a?+b)c{1,2}+))d(?<=(?&g)d)/'];
        yield 'one a condition asks' => ['pattern' => '/(?(?<=\w{1,2})a|b)/'];
        yield 'one that reads its own group' => ['pattern' => '/(?<=\b(\w)\1{1,2}+)x/'];
        yield 'characters of several bytes' => ['pattern' => '/(?<=\bé{1,2}+)à/u'];
        yield 'one written under each option' => ['pattern' => '/(?i)(?<=(?>A|AB)(?x) c ? )(?s)./'];
        yield 'beside a skip that moves the search' => ['pattern' => '/^(?:a(*MARK:n)b(*SKIP:n)c|ab(?<=(?>a|ab)b?))$/'];
        yield 'beside a verb that ends the search in a lookahead' => ['pattern' => '/(?=(*COMMIT)a)(?:a)|(?<=b{1,2}+)c/'];
        yield 'past a verb in a group that runs in itself' => ['pattern' => '/^(b(?:(?1)(*PRUNE)(?1)|b))(?<=b{1,4}+)/'];
        yield 'where the match may not be empty' => ['pattern' => '/(*NOTEMPTY)^(?:(?<=(?!b)x?)[bc]|db)$/'];
        yield 'where it may not at the start' => ['pattern' => '/(*NOTEMPTY_ATSTART)^(?<!x{1,2}+)a$/'];
        yield 'beside a character that would delimit it' => ['pattern' => "/^(?<!\\d{1,2}+)[\x01-\x08]b$/"];
    }

    /**
     * An option a pattern opens with is said of its match, not of the
     * lookbehind asked alone, whose match is empty at the start: the string
     * both match is given. Oracle: the two of them.
     */
    #[Test]
    #[DataProvider('providePatternsThatRefuseTheEmptyMatch')]
    public function test_a_pattern_that_refuses_the_empty_match_keeps_the_sample_both_match(string $pattern): void
    {
        $this->requiresCompile($pattern);
        $this->assertSame([1, 1], [preg_match($pattern, 'a'), preg_match(PcreInterpreter::pattern($pattern), 'a')]);

        $this->assertSame('a', (new SampleGenerator(seed: 1))->generate($pattern));
        $this->assertContains('a', RegexParser::create()->parse($pattern)->accept(new TestCaseGenerator())['matching']);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsThatRefuseTheEmptyMatch(): iterable
    {
        yield 'no line end before' => ['pattern' => '/(*NOTEMPTY)^(?<!\R)a$/'];
        yield 'no repeat before' => ['pattern' => '/(*NOTEMPTY)^(?<!x{1,2}+)a/'];
        yield 'at the start alone' => ['pattern' => '/(*NOTEMPTY_ATSTART)^(?<!x{1,2}+)a/'];
        yield 'beside another option' => ['pattern' => '/(*UCP)(*NOTEMPTY)(*BSR_ANYCRLF)^(?<!\R)a$/'];
    }

    /**
     * A lookbehind that calls a group is asked with the whole pattern beside
     * it: where that is too long for the engine, which compiles the pattern
     * itself, nothing tells how the JIT reads it.
     */
    #[Test]
    public function test_a_lookbehind_too_long_to_be_asked_alone_is_not_told(): void
    {
        $pattern = '/(?<=(?1)?c)x(b){0}'.str_repeat('z', 32_740).'/';
        $this->requiresCompile($pattern);
        $this->assertSame(1, preg_match($pattern, 'bcx'.str_repeat('z', 32_740)), 'Oracle.');

        $this->assertFalse(LookbehindsUnderTheJit::of(RegexParser::create()->parse($pattern), new PcreEngine())?->areTold());
        $this->assertTrue(LookbehindsUnderTheJit::of(RegexParser::create()->parse('/(?<=(?1)?c)x(b){0}z/'), new PcreEngine())?->areTold());
    }

    /**
     * A non-atomic lookbehind may be entered again with another length, which
     * the JIT did wrong up to PCRE2 10.47 (its change log, 10.48, item 20):
     * whatever it holds, nothing tells what the JIT makes of it there. The
     * release is that of the running engine, some builds of which have the
     * correction before.
     */
    #[Test]
    #[DataProvider('provideNonAtomicLookbehinds')]
    public function test_a_non_atomic_lookbehind_of_several_lengths_is_told_from_the_release_that_reads_it_right(string $pattern, string $refused): void
    {
        $this->requiresCompile($pattern);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $refused), 'The interpreter.');

        if (self::runsTheJit() && !PcreTarget::runtime()->supports(PcreFeature::JitReadsANonAtomicLookbehindEnteredAgain)) {
            $this->expectException(SampleGenerationException::class);
            $this->expectExceptionMessageMatches('/^No sample matching .* can be drawn: .* before PCRE2 10\.48, .*\.$/D');
            (new SampleGenerator(seed: 1))->generateNearMisses($pattern, 40);
        }

        $this->assertSame(0, preg_match($pattern, $refused), 'The engine as it runs.');
        $nearMisses = (new SampleGenerator(seed: 1))->generateNearMisses($pattern, 40);
        $this->assertContains($refused, $nearMisses);
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(0, preg_match($pattern, $nearMiss), 'The engine as it runs refuses '.$nearMiss.'.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, refused: string}>
     */
    public static function provideNonAtomicLookbehinds(): iterable
    {
        yield 'an optional letter' => ['pattern' => '/^a(?<*a?)$/', 'refused' => 'aa'];
        yield 'a repeat, by its name' => ['pattern' => '/^a(*naplb:a{0,2})$/', 'refused' => 'aa'];
        yield 'two optional letters' => ['pattern' => '/^a(*non_atomic_positive_lookbehind:a?b?)$/', 'refused' => 'aa'];
        yield 'an optional character, as few as it can' => ['pattern' => '/^a(?<*.??)$/', 'refused' => 'aa'];
    }

    /**
     * Where no string is matched by both, none is given, and the message
     * says why.
     */
    #[Test]
    #[DataProvider('providePatternsWithNoSample')]
    public function test_a_sample_the_jit_refuses_is_not_given(string $pattern): void
    {
        $this->requiresCompile($pattern);
        $this->requiresJit('The answer of the JIT');

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/^No sample matching .* was found: .* The JIT refuses, or may refuse, \d+ of the strings, which the interpreter matches\.$/Ds');

        (new SampleGenerator(seed: 1))->generate($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsWithNoSample(): iterable
    {
        yield 'a lookbehind that holds at every place under the JIT' => ['pattern' => '/(?<!b?+)b/'];
        yield 'a lookahead last' => ['pattern' => '/(?<=a{1,2}(?=b))b/'];
    }

    /**
     * Where the lookbehind holds by more than the place it stands at,
     * nothing tells what the JIT makes of it: no string is drawn, for a
     * sample, a near miss or a case.
     */
    #[Test]
    #[DataProvider('provideLookbehindsNothingTells')]
    public function test_a_lookbehind_nothing_tells_the_answer_for_gives_no_string(string $pattern): void
    {
        $this->requiresCompile($pattern);
        $this->requiresJit('The answer of the JIT');

        $messages = [];
        foreach (['generate', 'generateNearMiss'] as $method) {
            try {
                (new SampleGenerator(seed: 1))->$method($pattern);
            } catch (SampleGenerationException $exception) {
                $messages[] = $exception->getMessage();
            }
        }

        $message = \sprintf('No sample matching %s can be drawn: the JIT, which preg_match() runs, may read a lookbehind of several lengths otherwise than the interpreter of PCRE2, which checks the samples, and nothing tells how where that lookbehind holds a verb, shares a captured group with the rest of the pattern or, before PCRE2 10.48, is a non-atomic one.', $pattern);
        $this->assertSame([$message, $message], $messages);
        $this->assertSame(['matching' => [], 'non_matching' => []], RegexParser::create()->parse($pattern)->accept(new TestCaseGenerator()));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookbehindsNothingTells(): iterable
    {
        yield 'it reads a group taken before it' => ['pattern' => '/(a|b)(?<=\1{1,2}+)c/'];
        yield 'a group taken in it is read past it' => ['pattern' => '/(?<=(a|b)c?+)\1/'];
        yield 'it calls a group that reads another' => ['pattern' => '/(a|b)(\1c?)(?<=(?2))d/'];
        yield 'it reads its own group, in a repeat' => ['pattern' => '/^(?:(?<=^|(a)|\1b?+)[ab])+$/'];
        yield 'it holds a verb' => ['pattern' => '/(?<=a(*COMMIT)b?+)c/'];
        yield 'a substring scan reads a group in it' => ['pattern' => '/(?<=(a){1,2}+)(*scs:(1)a)a/'];
    }

    /**
     * Each place of a string is asked for: a string past what that may cost
     * is refused, as one the JIT may refuse.
     */
    #[Test]
    public function test_a_string_too_long_to_ask_for_each_of_its_places_is_not_given(): void
    {
        $this->requiresCompile('/^b+a(?<=(?>a|ab))c$/');
        $this->requiresJit('The answer of the JIT');

        $given = (new SampleGenerator(seed: 1))->generate('/^b+a(?<=(?>a|ab))c$/', 1500);
        $this->assertGreaterThanOrEqual(1500, \strlen($given));
        $this->assertSame([1, 1], [preg_match('/^b+a(?<=(?>a|ab))c$/', $given), preg_match(PcreInterpreter::pattern('/^b+a(?<=(?>a|ab))c$/'), $given)]);

        $cases = static fn (int $length): array => RegexParser::create()->parse('/^a{'.$length.'}(?<=(?>a|ab))$/')->accept(new TestCaseGenerator())['matching'];
        $this->assertSame([str_repeat('a', 1500)], $cases(1500));
        $this->assertSame([], $cases(40000));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/ The JIT refuses, or may refuse, \d+ of the strings/');

        (new SampleGenerator(seed: 1))->generate('/^b+a(?<=(?>a|ab))c$/', 40000);
    }

    /**
     * So is an edit: the JIT matches all of these, which the interpreter
     * refuses, and asking for the places of a few tells it.
     */
    #[Test]
    public function test_the_places_of_the_edits_are_asked_for_up_to_the_bytes_a_search_reads(): void
    {
        $pattern = '/^x{4000}$|^.(?<=.{1,2}+)/s';
        $this->requiresCompile($pattern);
        $this->requiresJit('The answer of the JIT');
        $this->assertSame([1, 0], [preg_match($pattern, str_repeat('x', 3999)), preg_match(PcreInterpreter::pattern($pattern), str_repeat('x', 3999))]);

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/^No near miss of .* was found: .* would read more than 1073741824 bytes\.$/D');

        (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 4000);
    }

    /**
     * With no JIT to answer otherwise, the interpreter alone does: the
     * strings are the ones it matches and refuses.
     */
    #[Test]
    public function test_a_pattern_that_turns_the_jit_off_is_judged_by_the_interpreter_alone(): void
    {
        $this->requiresCompile('/(*NO_JIT)(?<!b?+)b/');
        $this->assertSame(1, preg_match('/(*NO_JIT)(?<!b?+)b/', 'b'), 'The interpreter matches it.');
        $this->assertSame(0, preg_match('/(*NO_JIT)^a(?<=a{1,2}+)a?$/', 'aa'), 'The interpreter refuses it.');

        $this->assertSame('b', (new SampleGenerator(seed: 1))->generate('/(*NO_JIT)(?<!b?+)b/'));
        $this->assertContains('aa', (new SampleGenerator(seed: 1))->generateNearMisses('/(*NO_JIT)^a(?<=a{1,2}+)a?$/', 60));
    }

    #[Test]
    public function test_with_the_jit_off_the_interpreter_alone_judges(): void
    {
        $this->requiresCompile('/(?<!b?+)b/');
        $jit = \ini_get('pcre.jit');
        if (false !== $jit) {
            ini_set('pcre.jit', '0');
        }

        try {
            $sample = (new SampleGenerator(seed: 1))->generate('/(?<!b?+)b/');
            $nearMisses = (new SampleGenerator(seed: 1))->generateNearMisses('/^a(?<=a{1,2}+)a?$/', 60);
            $cases = RegexParser::create()->parse('/(?<!b?+)b/')->accept(new TestCaseGenerator())['matching'];
        } finally {
            if (false !== $jit) {
                ini_set('pcre.jit', $jit);
            }
        }

        $this->assertSame('b', $sample);
        $this->assertContains('b', $cases);
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/(?<!b?+)b/'), 'b'), 'The interpreter matches it.');
        $this->assertContains('aa', $nearMisses);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern('/^a(?<=a{1,2}+)a?$/'), 'aa'), 'The interpreter refuses it.');
    }

    /**
     * The setting may change between two calls of one generator: each call
     * answers for the one in force. "b" is what the interpreter matches and
     * the JIT refuses.
     */
    #[Test]
    #[DataProvider('provideSettingsInTurn')]
    public function test_a_generator_answers_for_the_jit_setting_of_each_call(string $first, string $second): void
    {
        $this->requiresCompile('/(?<!b?+)b/');
        $this->requiresJit('The answer of the JIT');
        $this->assertSame(0, preg_match('/(?<!b?+)b/', 'b'), 'The JIT refuses it.');
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/(?<!b?+)b/'), 'b'), 'The interpreter matches it.');

        $generator = new SampleGenerator(seed: 1);
        $jit = (string) \ini_get('pcre.jit');
        $given = [];

        try {
            foreach ([$first, $second] as $setting) {
                ini_set('pcre.jit', $setting);

                try {
                    $given[$setting] = $generator->generate('/(?<!b?+)b/');
                } catch (SampleGenerationException) {
                    $given[$setting] = null;
                }
            }
        } finally {
            ini_set('pcre.jit', $jit);
        }

        $this->assertSame([$first => '1' === $first ? null : 'b', $second => '1' === $second ? null : 'b'], $given);
    }

    /**
     * @return iterable<string, array{first: string, second: string}>
     */
    public static function provideSettingsInTurn(): iterable
    {
        yield 'off, then on' => ['first' => '0', 'second' => '1'];
        yield 'on, then off' => ['first' => '1', 'second' => '0'];
    }

    /**
     * Where ini_get() is disabled, nothing tells whether the JIT runs: it is
     * taken to, as it does by default, and no string it may refuse is given.
     */
    #[Test]
    public function test_a_lookbehind_is_read_where_the_settings_cannot_be(): void
    {
        $this->requiresCompile('/(?<!b?+)b/');
        $this->assertSame(1, preg_match('/(?<=a)b/', 'ab'), 'What the generator gives is a match.');

        $code = 'require '.var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true).';'
            .'echo (new \PHPRegex\Generator\SampleGenerator(seed: 1))->generate("/(?<=a)b/"), " ";'
            .'try { echo (new \PHPRegex\Generator\SampleGenerator(seed: 1))->generate("/(?<!b?+)b/"); }'
            .'catch (\PHPRegex\Generator\Exception\SampleGenerationException) { echo "none"; }';
        $process = proc_open([\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'disable_functions=ini_get', '-r', $code], ProcessPipes::descriptors(), $pipes);
        $this->assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors.$output);
        $this->assertSame('ab none', $output);
    }

    /**
     * The cases of a pattern are what both answer.
     */
    #[Test]
    #[DataProvider('providePatternsWithCases')]
    public function test_the_cases_of_a_pattern_are_what_the_jit_answers_too(string $pattern): void
    {
        $this->requiresCompile($pattern);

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
        yield 'a possessive repeat last' => ['pattern' => '/^.(?<=.{1,2}+).?$/s'];
        yield 'a possessive repeat of a letter' => ['pattern' => '/^a(?<=a{1,2}+)[ab]?$/'];
        yield '"\R" last, in a negative lookbehind' => ['pattern' => '/^.(?<!\R)\n?$/s'];
        yield 'a lookahead first' => ['pattern' => '/(?<=(?=a)\w{1,3})b/'];
        yield 'a branch that asks for no lookbehind' => ['pattern' => '/foo|(?<=(?>a|ab))c/'];
        yield 'an atomic group in a negative lookbehind' => ['pattern' => '/(?<!(?>https?:))\/\/\w+/'];
        yield 'a line start, then a repeat' => ['pattern' => '/(?<=^\s?)a/m'];
        yield 'beside a skip to a name' => ['pattern' => '/^(?:a(*SKIP:n)b|ac(?<=c{1,2}+)c?)$/'];
    }

    /**
     * The pattern the interpreter reads a text with answers as the JIT does
     * on the one given, on every string of up to five characters of the few
     * a lookbehind of them tells apart.
     *
     * @param bool|null $told whether what the JIT makes of the lookbehinds is told; null where both read them alike
     */
    #[Test]
    #[DataProvider('provideLookbehinds')]
    public function test_a_text_is_matched_by_the_pattern_read_for_it_where_the_jit_matches(string $pattern, ?bool $told): void
    {
        $this->requiresCompile($pattern);

        $engine = new PcreEngine();
        $lookbehinds = LookbehindsUnderTheJit::of(RegexParser::create()->parse($pattern), $engine);
        $this->assertSame($told, $lookbehinds?->areTold());

        foreach (self::strings() as $string) {
            $read = null === $lookbehinds ? $pattern : $lookbehinds->on($string);
            $this->assertSame(false !== $told, null !== $read);
            if (null === $read || !self::runsTheJit()) {
                continue;
            }

            $this->assertSame(
                self::matchedAt($pattern, $string),
                self::matchedAt(PcreInterpreter::pattern($read), $string),
                \sprintf('The JIT on the pattern, and the interpreter on %s, given %s.', $read, var_export($string, true)),
            );
        }
    }

    /**
     * @return iterable<string, array{pattern: string, told: bool|null}>
     */
    public static function provideLookbehinds(): iterable
    {
        yield 'one length' => ['pattern' => '/(?<=a\b|bb)a/', 'told' => null];
        yield 'a greedy repeat' => ['pattern' => '/(?<=a{1,2})a/', 'told' => null];
        yield 'a possessive repeat' => ['pattern' => '/(?<=a{1,2}+)a/', 'told' => true];
        yield 'one that what follows ends' => ['pattern' => '/(?<=a{0,2}+b)a/', 'told' => true];
        yield 'one that what follows may end' => ['pattern' => '/(?<=a{1,2}+b?)a/', 'told' => true];
        yield 'one past a repeat' => ['pattern' => '/(?<=b?a{1,2}+)a/', 'told' => true];
        yield 'one of a group' => ['pattern' => '/(?<=(?:a|b){1,2}+)a/', 'told' => true];
        yield 'one in a group' => ['pattern' => '/(?<!(b?+))b/', 'told' => true];
        yield 'one in a group a call runs too' => ['pattern' => '/(?<=(a{1,2}+))(?1)a/', 'told' => true];
        yield 'one in a group of its own beside a call' => ['pattern' => '/(?<=a{1,2}+)(a)(?1)/', 'told' => true];
        yield '"\R"' => ['pattern' => '/(?<=\R)\n/', 'told' => true];
        yield '"\R" past a repeat' => ['pattern' => '/(?<=.{0,2}\R)\n/', 'told' => true];
        yield '"\R" before what follows' => ['pattern' => '/(?<=\Ra)b/', 'told' => true];
        yield '"\R" in a group a call runs too' => ['pattern' => '/(?<=(\R))(?1)\n/', 'told' => true];
        yield 'an atomic group' => ['pattern' => '/(?<=(?>a{1,2}))a/', 'told' => true];
        yield 'a word boundary last' => ['pattern' => '/(?<=a{1,2}\b)a/', 'told' => true];
        yield 'no word boundary last' => ['pattern' => '/(?<=a?\B)b/', 'told' => true];
        yield 'a word boundary that what follows may end' => ['pattern' => '/(?<=a\bb?)a/', 'told' => true];
        yield 'a word boundary first' => ['pattern' => '/(?<=\ba{1,2})b/', 'told' => true];
        yield 'the end of the subject' => ['pattern' => '/(?<=a{1,2}$)a/', 'told' => true];
        yield 'the very end of the subject' => ['pattern' => '/(?<!a{1,2}\z|b\Z)a/', 'told' => true];
        yield 'the end of the subject before what follows' => ['pattern' => '/(?<=a?$\n)a/', 'told' => true];
        yield 'a line start under "m"' => ['pattern' => '/(?<=^|b\n?)a/m', 'told' => true];
        yield 'a line start under "m" that what follows may end' => ['pattern' => '/(?<=^b?)a/m', 'told' => true];
        yield 'a line start that a call runs too' => ['pattern' => '/(?<=(^|b\n?))(?1)a/m', 'told' => true];
        yield 'a line start first' => ['pattern' => '/(?<=^a{1,2})b/', 'told' => true];
        yield 'where the search starts' => ['pattern' => '/a|(?<=\Ga?+)b/', 'told' => true];
        yield 'a lookahead' => ['pattern' => '/(?<=a{1,2}(?=b))b/', 'told' => true];
        yield 'a lookbehind of one length in it' => ['pattern' => '/(?<=(?<=a)b{1,2})b/', 'told' => true];
        yield 'one of several in it' => ['pattern' => '/(?<=(?<=a{1,2}+)b{1,2})b/', 'told' => true];
        yield 'one in it, in a group a call past it runs' => ['pattern' => '/(?<=(b{0,2}(?<!b{0,2}$)|a))(?1)a/', 'told' => true];
        yield 'one of several in it, in a group read past it' => ['pattern' => '/(?<=(?<=a{1,2}+(b?))b{1,2})b\1/', 'told' => false];
        yield 'a repeat that ends the last of several branches' => ['pattern' => '/(?<=a|bb?)b/', 'told' => true];
        yield 'a reference to a group of one length' => ['pattern' => '/(a)(?<=\1a{2}\B|b)/', 'told' => null];
        yield 'a call of a group of one length' => ['pattern' => '/(a)(?<=(?1)\b|b)-?/', 'told' => null];
        yield 'a call of a group of several' => ['pattern' => '/(a{1,2})(?<=(?1))b/', 'told' => true];
        yield 'a relative call' => ['pattern' => '/(b)(a{1,2})(?<=(?-1)b?)b/', 'told' => true];
        yield 'a call of a group with a lookbehind in it' => ['pattern' => '/((?<=a{1,2}+)b)(?<=a(?1)?)b/', 'told' => true];
        yield 'a call of a group with a lookbehind in it that calls another' => ['pattern' => '/((?<=(?2)a?+)b)(a)?(?<=(?1)b?+)/', 'told' => false];
        yield 'a possessive repeat of a reference to a group of one length' => ['pattern' => '/(a)(?<=\1{2}+[ab]\z)/', 'told' => null];
        yield 'a possessive repeat of a reference to a group of several' => ['pattern' => '/(a{1,2})(?<=\1{1,2}+)b/', 'told' => false];
        yield 'a reference beside a repeat' => ['pattern' => '/(a)(?<=\1a?)b/', 'told' => null];
        yield 'a reference to a group of its own' => ['pattern' => '/(b)?(?<=\b(a|b)\2?+)a/', 'told' => true];
        yield 'a reference to a group of its own, in a repeat' => ['pattern' => '/(?:(?<=^|\b(a|b)\1?+)a)+/', 'told' => false];
        yield 'a choice on a group' => ['pattern' => '/(a)?(?<=(?(1)a|b{1,2}))b/', 'told' => null];
        yield 'a comment' => ['pattern' => '/(?<=a{1,2}(?#c))b/', 'told' => null];
        yield 'a condition' => ['pattern' => '/(?(?<=a{1,2})a|b)/', 'told' => true];
        yield 'options set before it' => ['pattern' => '/(?i)a(?:(?s)b|(?<=(?>A|AB).?)b)/', 'told' => true];
        yield 'a percent sign' => ['pattern' => '/(?<=a{1,2}+%?)a/', 'told' => true];
        yield 'a verb' => ['pattern' => '/(?<=a(*PRUNE)b?+)a/', 'told' => false];
        yield 'a recursion test' => ['pattern' => '/(?<=(?(R)a|b?+))a/', 'told' => false];
        yield 'the character that delimits the lookbehind asked alone' => ['pattern' => "/(?<=a{1,2}+)a|\x01/", 'told' => true];
        yield 'each of those that may' => ['pattern' => "/(?<=a{1,2}+)a|[\x01#~@;,]/", 'told' => false];
        yield 'one length beside each of them' => ['pattern' => "/(?<=a)[\x01#~@;,]?b/", 'told' => null];
        yield 'a percent sign under another delimiter' => ['pattern' => "/(?<=a{1,2}+%?)a|\x01/", 'told' => true];
        yield 'a match that may not be empty' => ['pattern' => '/(*NOTEMPTY)^(?<=a{0,1}+)a/', 'told' => true];
        yield 'one that may not be empty at the start' => ['pattern' => '/(*NOTEMPTY_ATSTART)(?<!a{1,2}+)a/', 'told' => true];
        yield 'one that may not be empty, past a call' => ['pattern' => '/(*NOTEMPTY)(?<!(?1)b?+)(a{0,2})b/', 'told' => true];
        yield 'line ends the pattern names' => ['pattern' => '/(*CR)(?<=^a?)a/m', 'told' => true];
        yield 'the line ends "\R" matches' => ['pattern' => '/(*BSR_ANYCRLF)(*ANYCRLF)(?<=\R)\n?$/', 'told' => true];
        yield 'a repeat kept from giving nothing back' => ['pattern' => '/(*NO_AUTO_POSSESS)(?<=a{1,2}+b?)a/', 'told' => true];
        yield 'a non-atomic lookbehind whose branches have a length each' => ['pattern' => '/(?<*a|ab)a/', 'told' => null];
        yield 'one of several lengths' => ['pattern' => '/(?<*a{1,2})a/', 'told' => PcreTarget::runtime()->supports(PcreFeature::JitReadsANonAtomicLookbehindEnteredAgain) ? null : false];
        yield 'a scan of a group before it' => ['pattern' => '/(a)a(?<=(*scs:(1)a)(a){1,2}+)a/', 'told' => false];
        yield 'a scan of a group it holds' => ['pattern' => '/(?<=(a){1,2}+)(*scs:(1)a)a/', 'told' => false];
        yield 'a scan of another group' => ['pattern' => '/(b)(*scs:(1)b)(?<=a?+b)a/', 'told' => true];
        yield 'a call beside a scan' => ['pattern' => '/(b)(*scs:(1)b)(?<=(?1)b?+)a/', 'told' => false];
        yield 'one read as another is' => ['pattern' => '/(?<=a{1,2}+)a|(?<=a{1,2}+)b/', 'told' => true];
        yield 'one that looks at its end' => ['pattern' => '/(?<*a{1,2}+)a/', 'told' => PcreTarget::runtime()->supports(PcreFeature::JitReadsANonAtomicLookbehindEnteredAgain)];
        yield 'a verb that fails' => ['pattern' => '/(?<=a?+(*F)|b)a/', 'told' => true];
    }

    /**
     * Nor is it told on a text the engine gives up on, nor on one that needs
     * more places written than PCRE2 compiles.
     */
    #[Test]
    #[DataProvider('provideTextsNothingTells')]
    public function test_a_text_nothing_tells_the_answer_for_is_not_read(string $pattern, string $text, string $shorter): void
    {
        $this->requiresCompile($pattern);

        $lookbehinds = LookbehindsUnderTheJit::of(RegexParser::create()->parse($pattern), new PcreEngine());

        $this->assertInstanceOf(LookbehindsUnderTheJit::class, $lookbehinds);
        $this->assertTrue($lookbehinds->areTold());
        $this->assertNull($lookbehinds->on($text));
        $this->assertNotNull($lookbehinds->on($shorter));
    }

    /**
     * @return iterable<string, array{pattern: string, text: string, shorter: string}>
     */
    public static function provideTextsNothingTells(): iterable
    {
        yield 'a search past the backtrack limit' => ['pattern' => '/(?<=(?=(?:a|aa)+b)a{1,40}+)c/', 'text' => str_repeat('a', 40), 'shorter' => str_repeat('a', 8)];
        yield 'thousands of places' => ['pattern' => '/(?<=(?>a|ab))c/', 'text' => str_repeat('ab', 3000), 'shorter' => str_repeat('ab', 300)];
    }

    /**
     * The groups the lookbehinds of a pattern call are told once for all of
     * them: told for each pair of lookbehinds, they cost the cube of the
     * pattern. Oracle: each lookbehind holds past "aa".
     */
    #[Test]
    public function test_the_lookbehinds_that_call_a_group_read_the_groups_called_once(): void
    {
        $pattern = static fn (int $size): string => '/^(a{1,2}+)'.str_repeat('(?<=(?1))', $size).'a/';
        $this->requiresCompile($pattern(200));
        $this->assertSame(1, preg_match($pattern(200), 'aaa'));

        $this->assertLinearTime(function (int $size) use ($pattern): void {
            $this->assertMatchesRegularExpression('/^aaa/', (new SampleGenerator(seed: 1))->generate($pattern($size)));
        }, 50, 'lookbehinds that call a group');
    }

    /**
     * @return iterable<string>
     */
    private static function strings(): iterable
    {
        foreach ([['a', 'b'], ['a', "\r", "\n"]] as $characters) {
            $strings = [''];
            for ($length = 0; $length < 5; $length++) {
                $longer = [];
                foreach ($strings as $string) {
                    yield $string;
                    foreach ($characters as $character) {
                        $longer[] = $string.$character;
                    }
                }
                $strings = $longer;
            }
        }
    }

    private static function matchedAt(string $pattern, string $string): ?int
    {
        return 1 === preg_match($pattern, $string, $matches, \PREG_OFFSET_CAPTURE) ? $matches[0][1] : null;
    }
}
