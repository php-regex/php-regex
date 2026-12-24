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
use PHPRegex\Parser\RegexParser;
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
    }

    /**
     * Where no string is matched by both, or where the pattern cannot be
     * written as the JIT reads it, none is given, and the message says why.
     */
    #[Test]
    #[DataProvider('providePatternsWithNoSample')]
    public function test_a_sample_the_jit_refuses_or_may_is_not_given(string $pattern): void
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
        yield 'an atomic group last' => ['pattern' => '/(?<=(?>a{0,2}))b/'];
        yield 'a lookahead last' => ['pattern' => '/(?<=a{1,2}(?=b))b/'];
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
        } finally {
            if (false !== $jit) {
                ini_set('pcre.jit', $jit);
            }
        }

        $this->assertSame('b', $sample);
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/(?<!b?+)b/'), $sample), 'The interpreter matches it.');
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
    }

    /**
     * What a pattern is written as, and that the interpreter reads that one
     * as the JIT reads the pattern, on every string of up to five
     * characters of the few a lookbehind of them tells apart.
     */
    #[Test]
    #[DataProvider('provideLookbehinds')]
    public function test_the_pattern_written_is_matched_where_the_jit_matches(string $pattern, ?string $written): void
    {
        $this->requiresCompile($pattern);

        $this->assertSame($written, LookbehindsUnderTheJit::written($pattern, RegexParser::create()->parse($pattern)));

        if (null === $written || !self::runsTheJit()) {
            return;
        }

        foreach (self::strings() as $string) {
            $this->assertSame(
                self::matchedAt($pattern, $string),
                self::matchedAt(PcreInterpreter::pattern($written), $string),
                \sprintf('The JIT on the pattern, and the interpreter on the one written, given %s.', var_export($string, true)),
            );
        }
    }

    /**
     * @return iterable<string, array{pattern: string, written: string|null}>
     */
    public static function provideLookbehinds(): iterable
    {
        yield 'one length' => ['pattern' => '/(?<=a\b|bb)a/', 'written' => '/(?<=a\b|bb)a/'];
        yield 'a greedy repeat' => ['pattern' => '/(?<=a{1,2})a/', 'written' => '/(?<=a{1,2})a/'];
        yield 'a possessive repeat of one character' => ['pattern' => '/(?<=a{1,2}+)a/', 'written' => '/(?<=a{1,2})a/'];
        yield 'one that what follows ends' => ['pattern' => '/(?<=a{0,2}+b)a/', 'written' => '/(?<=a{0,2}+b)a/'];
        yield 'one that what follows may end' => ['pattern' => '/(?<=a{1,2}+b?)a/', 'written' => null];
        yield 'one past a repeat' => ['pattern' => '/(?<=b?a{1,2}+)a/', 'written' => '/(?<=b?a{1,2})a/'];
        yield 'one of a group' => ['pattern' => '/(?<=(?:a|b){1,2}+)a/', 'written' => null];
        yield 'one in a group' => ['pattern' => '/(?<!(b?+))b/', 'written' => '/(?<!(b?))b/'];
        yield 'one in a group a call runs too' => ['pattern' => '/(?<=(a{1,2}+))(?1)a/', 'written' => null];
        yield 'one in a group of its own beside a call' => ['pattern' => '/(?<=a{1,2}+)(a)(?1)/', 'written' => '/(?<=a{1,2})(a)(?1)/'];
        yield '"\R"' => ['pattern' => '/(?<=\R)\n/', 'written' => '/(?<=(?:\R|\r))\n/'];
        yield '"\R" past a repeat' => ['pattern' => '/(?<=.{0,2}\R)\n/', 'written' => null];
        yield '"\R" before what follows' => ['pattern' => '/(?<=\Ra)b/', 'written' => '/(?<=\Ra)b/'];
        yield '"\R" in a group a call runs too' => ['pattern' => '/(?<=(\R))(?1)\n/', 'written' => null];
        yield 'an atomic group' => ['pattern' => '/(?<=(?>a{1,2}))a/', 'written' => null];
        yield 'a word boundary last' => ['pattern' => '/(?<=a{1,2}\b)a/', 'written' => '/(?<=a{1,2}(?<=\w))a/'];
        yield 'no word boundary last' => ['pattern' => '/(?<=a?\B)b/', 'written' => '/(?<=a?(?<!\w))b/'];
        yield 'a word boundary that what follows may end' => ['pattern' => '/(?<=a\bb?)a/', 'written' => null];
        yield 'a word boundary first' => ['pattern' => '/(?<=\ba{1,2})b/', 'written' => '/(?<=\ba{1,2})b/'];
        yield 'the end of the subject' => ['pattern' => '/(?<=a{1,2}$)a/', 'written' => '/(?<=a{1,2}(?:))a/'];
        yield 'the very end of the subject' => ['pattern' => '/(?<!a{1,2}\z|b\Z)a/', 'written' => '/(?<!a{1,2}(?:)|b(?:)(?:))a/'];
        yield 'the end of the subject before what follows' => ['pattern' => '/(?<=a?$\n)a/', 'written' => null];
        yield 'a line start under "m"' => ['pattern' => '/(?<=^|b\n?)a/m', 'written' => '/(?<=\A|b\n?(?:))a/m'];
        yield 'a line start under "m" that what follows may end' => ['pattern' => '/(?<=^b?)a/m', 'written' => null];
        yield 'a line start that a call runs too' => ['pattern' => '/(?<=(^|b\n?))(?1)a/m', 'written' => null];
        yield 'a line start first' => ['pattern' => '/(?<=^a{1,2})b/', 'written' => '/(?<=^a{1,2})b/'];
        yield 'a lookahead' => ['pattern' => '/(?<=a{1,2}(?=b))b/', 'written' => null];
        yield 'a lookbehind of one length in it' => ['pattern' => '/(?<=(?<=a)b{1,2})b/', 'written' => '/(?<=(?<=a)b{1,2})b/'];
        yield 'one of several in it' => ['pattern' => '/(?<=(?<=a{1,2})b{1,2})b/', 'written' => null];
        yield 'a repeat that ends the last of several branches' => ['pattern' => '/(?<=a|bb?)b/', 'written' => '/(?<=a|bb?(?:))b/'];
        yield 'a reference to a group of one length' => ['pattern' => '/(a)(?<=\1a{2}\B|b)/', 'written' => '/(a)(?<=\1a{2}\B|b)/'];
        yield 'a call of a group of one length' => ['pattern' => '/(a)(?<=(?1)\b|b)-?/', 'written' => '/(a)(?<=(?1)\b|b)-?/'];
        yield 'a call of a group of several' => ['pattern' => '/(a{1,2})(?<=(?1))b/', 'written' => null];
        yield 'a possessive repeat of a reference to a group of one length' => ['pattern' => '/(a)(?<=\1{2}+[ab]\z)/', 'written' => '/(a)(?<=\1{2}+[ab]\z)/'];
        yield 'a possessive repeat of a reference to a group of several' => ['pattern' => '/(a{1,2})(?<=\1{1,2}+)b/', 'written' => null];
        yield 'a reference beside a repeat' => ['pattern' => '/(a)(?<=\1a?)b/', 'written' => '/(a)(?<=\1a?)b/'];
        yield 'a choice on a group' => ['pattern' => '/(a)?(?<=(?(1)a|b{1,2}))b/', 'written' => '/(a)?(?<=(?(1)a|b{1,2}))b/'];
        yield 'a comment' => ['pattern' => '/(?<=a{1,2}(?#c))b/', 'written' => '/(?<=a{1,2}(?#c))b/'];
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
