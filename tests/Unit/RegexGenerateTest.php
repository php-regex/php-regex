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

namespace PHPRegex\Tests\Unit;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ResourceLimitException;
use PHPRegex\Parser\Exception\SyntaxErrorException;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * generate() gives a sample the running engine matches, or says it found
 * none: a pattern no subject matches, or one whose assertions the samples
 * miss, never yields a string that does not match.
 */
final class RegexGenerateTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;

    #[Test]
    #[DataProvider('provideUnmatchable')]
    public function test_no_sample_is_given_for_a_pattern_the_samples_miss(string $pattern): void
    {
        $this->assertNotSame(1, @preg_match($pattern, 'ab'));

        try {
            Regex::create(['cache' => null])->generate($pattern);
            self::fail(\sprintf('A sample was given for %s.', $pattern));
        } catch (SampleGenerationException $e) {
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);
            $this->assertStringContainsString($pattern, $e->getMessage());
        }
    }

    /**
     * The facade hands the pattern to the generator package, which checks
     * the samples on its own: both say the same.
     */
    #[Test]
    public function test_the_facade_says_what_the_generator_says(): void
    {
        $messages = [];
        foreach ([static fn (string $p): string => Regex::create(['cache' => null])->generate($p), static fn (string $p): string => (new SampleGenerator())->generate($p)] as $generate) {
            try {
                $generate('/a(?!)b/');
                self::fail('A sample was given for a pattern nothing matches.');
            } catch (SampleGenerationException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame($messages[0], $messages[1]);
    }

    #[Test]
    public function test_a_pattern_the_engine_answers_on_is_said_to_match_nothing(): void
    {
        try {
            Regex::create(['cache' => null])->generate('/a+(*FAIL)/');
            self::fail('A sample was given for a pattern nothing matches.');
        } catch (SampleGenerationException $e) {
            $this->assertSame('No sample matching /a+(*FAIL)/ was found: the pattern may match nothing, or its assertions ask for more than the samples give.', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideUnmatchable(): iterable
    {
        yield 'failing verb' => ['pattern' => '/a+(*FAIL)/'];
        yield 'anchor inside' => ['pattern' => '/a^b/'];
        yield 'assertions that exclude each other' => ['pattern' => '/(?=a)(?=b)/'];
        // It compiles, but a match fails with an error the engine raises.
        yield 'recursion at the same position' => ['pattern' => '/(?=\\w)(?R)/'];
        yield 'empty negative lookahead' => ['pattern' => '/a(?!)b/'];
        // The delimiter is a character "(*NO_JIT)" holds: still checked.
        yield 'underscore delimiter' => ['pattern' => '_a(?!)_'];
        yield 'star delimiter' => ['pattern' => '*a(?!)*'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideJitCrashes(): iterable
    {
        yield 'smallest known crash' => ['/(?|(\\*)(*napla:(.+))|()(?=\\S_(\\2?)))+_/'];
        yield 'branch reset with lookaheads and references' => ['/^(?|(\\*)(*napla:\\S*_(\\2?+.+))|(\\w)(?=\\S*_(\\2?+\\1)))+_\\2$/'];
    }

    #[Test]
    public function test_a_sample_past_a_mebibyte_is_not_built(): void
    {
        $regex = Regex::create(['cache' => null]);

        $this->assertSame(65535, \strlen($regex->generate('/^a{65535}$/')));

        foreach (['/(a{2000}){1000}/', "/(?1){3918}(((((0(\\k'R'))))(?J)(?'R'(?'R'\\3){99})))/"] as $pattern) {
            try {
                $regex->generate($pattern);
                self::fail(\sprintf('A sample was built for %s.', $pattern));
            } catch (SampleGenerationException $e) {
                $this->assertStringContainsString('1048576 bytes', $e->getMessage());
            }
        }
    }

    /**
     * The JIT of PCRE2 10.49 crashes PHP on this pattern for some samples,
     * "*a_cb2a1_a_1!_a_Z1a!_Z_Z" among them; the interpreter gives the same
     * answers without crashing. One sample in ten to fifteen crashes it, and
     * a call checks six or more: checked with the JIT, sixteen calls would
     * crash PHP 998 times in 1000.
     */
    #[Test]
    #[DataProvider('provideJitCrashes')]
    public function test_samples_are_checked_without_the_jit(string $pattern): void
    {
        $regex = Regex::create(['cache' => null]);

        for ($try = 0; $try < 16; $try++) {
            try {
                $this->assertSame(1, preg_match('/(*NO_JIT)'.substr($pattern, 1), $regex->generate($pattern)));
            } catch (SampleGenerationException $e) {
                $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);
            }
        }
    }

    #[Test]
    public function test_a_sample_the_engine_could_not_check_is_not_given(): void
    {
        // Past its depth limit the engine gives no answer on a sample 500
        // characters deep: the sample is unchecked, and none is given.
        $regex = Regex::create(['cache' => null]);
        $limit = \ini_get('pcre.recursion_limit');
        ini_set('pcre.recursion_limit', '50');
        $sample = null;
        $refused = null;

        try {
            $sample = $regex->generate('/^(?:\\w|\\d){500}$/');
        } catch (SampleGenerationException $e) {
            $refused = $e;
        } finally {
            ini_set('pcre.recursion_limit', false === $limit ? '100000' : $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertNull($sample, 'A sample the engine could not check was given.');
        $this->assertInstanceOf(SampleGenerationException::class, $refused);
        $this->assertSame(ErrorCode::GenerateNoMatch, $refused->errorCode);
        $this->assertStringContainsString('the engine gave up checking 8 of the samples (Recursion limit exhausted).', $refused->getMessage());
    }

    /**
     * A sample the engine gave up on is not checked again with text around
     * it, which the engine gives up on as well, and eight of them end the
     * search: a sample that matches is found quickly, one it gives up on is
     * a costly miss. Each check here runs to the backtrack limit, two ways
     * at each of 25 characters; the 288 padded ones took ten seconds.
     */
    #[Test]
    public function test_a_sample_the_engine_gave_up_on_is_not_padded(): void
    {
        $seconds = CpuClock::time(function (): void {
            try {
                Regex::create(['cache' => null])->generate('/(?:\\w|\\w){25}\\z!/');
                self::fail('A sample was given for a pattern nothing matches.');
            } catch (SampleGenerationException $e) {
                $this->assertStringEndsWith('the engine gave up checking 8 of the samples (Backtrack limit exhausted).', $e->getMessage());
            }
        });

        $this->assertLessThan(4.0, $seconds);
    }

    #[Test]
    public function test_a_condition_with_one_valid_branch_is_found(): void
    {
        // Each try takes a branch at random, and one of two holds: over 400
        // calls, thirty-two tries each, none gives up.
        $regex = Regex::create(['cache' => null]);
        for ($call = 0; $call < 400; $call++) {
            $this->assertSame(1, preg_match('/(?(?<!foo)cat|bar)/', $regex->generate('/(?(?<!foo)cat|bar)/')));
        }
    }

    /**
     * Oracle: from 10.45 PCRE2 refuses the pattern as too large, counting a
     * class the library counts at its floor (one of every character past
     * 255 and a property, whose map may hold every byte); the library
     * judges the pattern valid, and reads it. Nothing checks a sample of
     * it, and none is given.
     */
    #[Test]
    public function test_a_pattern_this_php_cannot_compile_gets_no_sample(): void
    {
        $pattern = self::tooLargeForTheEngine();
        $this->requiresPcre2('10.45', $pattern);
        $this->assertFalse(@preg_match($pattern, ''));

        $regex = Regex::create(['cache' => null]);
        foreach ([static fn (): string => $regex->generate($pattern), static fn (): string => $regex->generate($pattern, 1900), static fn (): array => $regex->generateDistinct($pattern, 1)] as $draw) {
            try {
                $draw();
                $this->fail('A sample was drawn.');
            } catch (SampleGenerationException $exception) {
                $this->assertStringEndsWith('can be drawn: PCRE2 '.PcreTarget::runtime()->pcreVersion.', which runs, does not compile it, and nothing else tells what it matches.', $exception->getMessage());
                // The code of a pattern PHP refuses to compile, as validate() gives it.
                $this->assertSame(ErrorCode::PcreRuntime, $exception->errorCode);
            }
        }
    }

    /**
     * PCRE refuses "\j", and so does the library: no sample is drawn for a
     * pattern it judges invalid.
     */
    #[Test]
    #[DataProvider('provideInvalid')]
    public function test_a_pattern_the_library_judges_invalid_gets_no_sample(string $pattern, string $message): void
    {
        $this->assertFalse(@preg_match($pattern, ''));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains($message);

        Regex::create(['cache' => null])->generate($pattern);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalid(): iterable
    {
        yield 'unknown escape' => ['/a\\j/', 'Unrecognized escape sequence'];
    }

    #[Test]
    public function test_a_sample_the_engine_matches_is_given(): void
    {
        $regex = Regex::create(['cache' => null]);

        // "_" and "*" are delimiters "(*NO_JIT)" holds.
        foreach (['/\d{3}-[A-Z]{2}/', '/^(?:foo|bar)\b/', '/\bword\b/', '_a+_', '*b\*c*'] as $pattern) {
            $this->assertSame(1, preg_match($pattern, $regex->generate($pattern)), $pattern);
        }
    }

    /**
     * A pattern that does not parse is refused by the parser, with its own
     * exception; one that parses but no engine would compile has no sample.
     */
    #[Test]
    public function test_a_pattern_that_does_not_parse_throws_the_parsers_exception(): void
    {
        try {
            Regex::create()->generate('/(/');
            $this->fail('A pattern that does not parse has no sample.');
        } catch (SyntaxErrorException $exception) {
            $this->assertSame(ErrorCode::GroupUnclosed, $exception->errorCode);
        }

        $this->expectException(SampleGenerationException::class);
        Regex::create()->generate('/(?1)a/');
    }

    /**
     * The lengths bound the sample, counted as the pattern counts them: in
     * characters under "u", in bytes otherwise.
     */
    #[Test]
    public function test_a_sample_holds_the_length_asked_for(): void
    {
        $regex = Regex::create(['cache' => null]);

        $sample = $regex->generate('/^\w+$/', 12, 12);
        $short = $regex->generate('/^[a-z]*$/', maxLength: 2);
        $letters = $regex->generate('/^\p{Lu}+$/u', 5, 5);

        $this->assertSame(1, preg_match('/^\w+$/', $sample));
        $this->assertSame(12, \strlen($sample));
        $this->assertSame(1, preg_match('/^[a-z]*$/', $short));
        $this->assertLessThanOrEqual(2, \strlen($short));
        $this->assertSame(1, preg_match('/^\p{Lu}+$/u', $letters));
        $this->assertSame(5, mb_strlen($letters, 'UTF-8'));

        try {
            $regex->generate('/a+/', 5, 2);
            $this->fail('Wrong lengths were taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
            $this->assertSame('The most a sample of /a+/ holds cannot be below the fewest: 5 to 2 was asked for.', $exception->getMessage());
        }
    }

    /**
     * Oracle: "/^(?:a|b|c)$/" matches three strings and no other.
     */
    #[Test]
    public function test_distinct_samples_are_no_two_alike(): void
    {
        $regex = Regex::create(['cache' => null]);

        $samples = $regex->generateDistinct('/^\d{2}$/', 10);
        $bounded = $regex->generateDistinct('/^[a-z]+$/', 4, 3, 3);

        $this->assertCount(10, $samples);
        $this->assertSame($samples, array_values(array_unique($samples)));
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match('/^\d{2}$/', $sample));
        }
        $this->assertCount(4, array_unique($bounded));
        foreach ($bounded as $sample) {
            $this->assertSame(1, preg_match('/^[a-z]{3}$/', $sample));
        }
        $this->assertSame([], $regex->generateDistinct('/^\d{2}$/', 0));

        foreach (['a', 'b', 'c'] as $only) {
            $this->assertSame(1, preg_match('/^(?:a|b|c)$/', $only));
        }
        $this->assertSame(0, preg_match('/^(?:a|b|c)$/', 'd'));

        try {
            $regex->generateDistinct('/^\d{2}$/', -1);
            $this->fail('A negative count was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidCount, $exception->errorCode);
        }

        try {
            $regex->generateDistinct('/^(?:a|b|c)$/', 5);
            $this->fail('Five samples were drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('Only 3 different samples matching /^(?:a|b|c)$/ were found, 5 were asked for.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
        }
    }

    /**
     * Oracle: "/.*\/s" matches every string, so it has no near miss.
     */
    #[Test]
    public function test_a_near_miss_is_a_string_the_pattern_refuses(): void
    {
        $regex = Regex::create(['cache' => null]);

        $nearMiss = $regex->generateNearMiss('/^[A-Z]{3}-\d{4}$/');
        $ofALength = $regex->generateNearMiss('/^[A-Z]{3}-\d{4}$/', 8, 8);

        $this->assertSame(0, preg_match('/^[A-Z]{3}-\d{4}$/', $nearMiss), var_export($nearMiss, true));
        $this->assertSame(0, preg_match('/^[A-Z]{3}-\d{4}$/', $ofALength), var_export($ofALength, true));
        $this->assertSame(8, \strlen($ofALength));

        $this->assertSame(1, preg_match('/.*/s', "\n"));

        try {
            $regex->generateNearMiss('/.*/s');
            $this->fail('A near miss was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringContainsString('No near miss of /.*/s was found: it matches every string', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * Oracle: "/^(?:a|b)$/" matches "a" and "b"; one edit away, it
     * refuses a handful of strings and not four hundred.
     */
    #[Test]
    public function test_near_misses_are_no_two_alike(): void
    {
        $regex = Regex::create(['cache' => null]);

        $nearMisses = $regex->generateNearMisses('/^[A-Z]{3}-\d{4}$/', 10);
        $bounded = $regex->generateNearMisses('/^[A-Z]{3}-\d{4}$/', 4, 9, 9);

        $this->assertCount(10, $nearMisses);
        $this->assertSame($nearMisses, array_values(array_unique($nearMisses)));
        foreach ([...$nearMisses, ...$bounded] as $nearMiss) {
            $this->assertSame(0, preg_match('/^[A-Z]{3}-\d{4}$/', $nearMiss), var_export($nearMiss, true));
        }
        $this->assertCount(4, array_unique($bounded));
        $this->assertSame([9, 9, 9, 9], array_map(strlen(...), $bounded));
        $this->assertSame([], $regex->generateNearMisses('/^[A-Z]{3}-\d{4}$/', 0));

        try {
            $regex->generateNearMisses('/^[A-Z]{3}-\d{4}$/', -1);
            $this->fail('A negative count was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidCount, $exception->errorCode);
        }

        $this->assertSame([1, 1, 0], [preg_match('/^(?:a|b)$/', 'a'), preg_match('/^(?:a|b)$/', 'b'), preg_match('/^(?:a|b)$/', 'ab')]);

        try {
            $regex->generateNearMisses('/^(?:a|b)$/', 400, 0, 1);
            $this->fail('Four hundred near misses were drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringEndsWith('of /^(?:a|b)$/ were found, 400 were asked for.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
        }
    }

    /**
     * Each entry point reads the pattern with the parser of the instance,
     * for its target: a limit set on the instance stops all three, and so
     * does a target that has no such syntax, as PCRE2 10.44 has no
     * "(?[...])".
     *
     * @param \Closure(Regex, string): mixed $draw
     */
    #[Test]
    #[DataProvider('provideEntryPoints')]
    public function test_every_entry_point_reads_the_pattern_as_the_instance_does(\Closure $draw): void
    {
        try {
            $draw(Regex::create(['cache' => null, 'max_pattern_length' => 8]), '/^[a-z]{3}$/');
            $this->fail('The limit of the instance was not applied.');
        } catch (ResourceLimitException $exception) {
            $this->assertStringContainsString('exceeds the maximum length of 8 bytes', $exception->getMessage());
        }

        $this->expectException(SyntaxErrorException::class);

        $draw(Regex::create(['cache' => null, 'pcre_version' => '10.44']), '/(?[ [ab] - [a] ])/');
    }

    /**
     * @return iterable<string, array{draw: \Closure(Regex, string): mixed}>
     */
    public static function provideEntryPoints(): iterable
    {
        yield 'generate()' => ['draw' => static fn (Regex $regex, string $pattern): string => $regex->generate($pattern)];
        yield 'generateDistinct()' => ['draw' => static fn (Regex $regex, string $pattern): array => $regex->generateDistinct($pattern, 2)];
        yield 'generateNearMiss()' => ['draw' => static fn (Regex $regex, string $pattern): string => $regex->generateNearMiss($pattern)];
        yield 'generateNearMisses()' => ['draw' => static fn (Regex $regex, string $pattern): array => $regex->generateNearMisses($pattern, 2)];
    }

    /**
     * Too large on every PCRE2 release, judged valid by the library.
     */
    private static function tooLargeForTheEngine(): string
    {
        return '/(?:a[\\x{100}-\\x{10FFFF}\\pL]{0}){1900}/u';
    }
}
