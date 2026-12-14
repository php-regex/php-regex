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
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A sample of the length asked for: the fewest and the most characters it
 * holds, counted as PCRE counts them, characters under "u" and bytes
 * otherwise. The pattern decides what its matches can hold: a length none
 * of them has is refused, never reached by adding text.
 */
final class SampleOfLengthTest extends TestCase
{
    use PhpUnitForwardCompat;

    #[Test]
    #[DataProvider('provideLengths')]
    public function test_a_sample_holds_the_length_asked_for(string $pattern, int $min, ?int $max): void
    {
        $unicode = str_contains(substr($pattern, (int) strrpos($pattern, $pattern[0])), 'u');
        for ($seed = 1; $seed <= 12; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern, $min, $max);
            $length = $unicode ? mb_strlen($sample, 'UTF-8') : \strlen($sample);

            // The oracle: the engine matches it, and it holds the length.
            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d drew %s.', $seed, var_export($sample, true)));
            $this->assertGreaterThanOrEqual($min, $length, \sprintf('Seed %d drew %s.', $seed, var_export($sample, true)));
            $this->assertLessThanOrEqual($max ?? \PHP_INT_MAX, $length, \sprintf('Seed %d drew %s.', $seed, var_export($sample, true)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, min: int, max: int|null}>
     */
    public static function provideLengths(): iterable
    {
        yield 'the edge of a rule' => ['pattern' => '/^[a-z][a-z0-9_]{2,15}$/', 'min' => 16, 'max' => 16];
        yield 'its other edge' => ['pattern' => '/^[a-z][a-z0-9_]{2,15}$/', 'min' => 3, 'max' => 3];
        yield 'an open repeat, a length alone' => ['pattern' => '/^\w+$/', 'min' => 16, 'max' => 16];
        yield 'between two lengths' => ['pattern' => '/^\w+$/', 'min' => 10, 'max' => 20];
        yield 'the fewest alone' => ['pattern' => '/^a+b*$/', 'min' => 50, 'max' => null];
        yield 'the most alone' => ['pattern' => '/^\w*$/', 'min' => 0, 'max' => 2];
        yield 'nothing' => ['pattern' => '/^\d*$/', 'min' => 0, 'max' => 0];
        yield 'several parts' => ['pattern' => '/^[a-z]+@[a-z]+\.(?:com|org)$/', 'min' => 24, 'max' => 24];
        yield 'the long branch' => ['pattern' => '/^(?:ab|abcdef|x{2,})$/', 'min' => 6, 'max' => 6];
        yield 'the short branch' => ['pattern' => '/^(?:ab|abcdef|x{2,})$/', 'min' => 2, 'max' => 2];
        yield 'a branch that repeats alone' => ['pattern' => '/^(?:ab|abcdef|x{2,})$/', 'min' => 9, 'max' => 9];
        yield 'a repeated group' => ['pattern' => '/^(?:[a-z]{2,4}-){2,5}end$/', 'min' => 20, 'max' => 20];
        yield 'a repeat of a repeat' => ['pattern' => '/^(?:\d+,)*\d+$/', 'min' => 31, 'max' => 31];
        yield 'a reference to what stands before' => ['pattern' => '/^([\'"])\w+\1$/', 'min' => 16, 'max' => 16];
        yield 'a reference that doubles its group' => ['pattern' => '/^(\w+)@\1$/', 'min' => 17, 'max' => 17];
        yield 'two references to one group' => ['pattern' => '/^(?<w>[a-z]+) \k<w> \k<w>$/', 'min' => 20, 'max' => 20];
        yield 'a call' => ['pattern' => '/^([a-f]+)-(?1)$/', 'min' => 12, 'max' => 12];
        yield 'an optional part' => ['pattern' => '/^https?:\/\/[a-z]+(?:\.[a-z]+)+(?:\/\w*)?$/', 'min' => 40, 'max' => 40];
        yield 'a condition' => ['pattern' => '/^(<)?\w+(?(1)>)$/', 'min' => 9, 'max' => 9];
        yield 'a lookahead on the whole' => ['pattern' => '/^(?=.*\d)[a-z0-9]{8,}$/', 'min' => 12, 'max' => 12];
        yield 'no anchor' => ['pattern' => '/\d{2,4}-[A-Z]+/', 'min' => 11, 'max' => 11];
        yield 'characters under u' => ['pattern' => '/^\p{Lu}\p{Ll}+$/u', 'min' => 7, 'max' => 7];
        yield 'characters of two and three bytes' => ['pattern' => '/^[é-ü€]{2,}$/u', 'min' => 9, 'max' => 9];
        yield 'bytes without u' => ['pattern' => '/^[a-z\x80-\xFF]+$/', 'min' => 7, 'max' => 7];
        yield 'a literal of several bytes without u' => ['pattern' => '/^(?:é)+$/', 'min' => 8, 'max' => 8];
        yield 'a long one' => ['pattern' => '/^[a-z ]+$/', 'min' => 5000, 'max' => 5000];
        yield 'an empty pattern' => ['pattern' => '//', 'min' => 0, 'max' => 0];
        yield 'a reference to a group of two' => ['pattern' => '/^(..)\1$/', 'min' => 4, 'max' => 4];
        yield 'a branch reset' => ['pattern' => '/^(?|(a+)|(b+))-\1$/', 'min' => 9, 'max' => 9];
        yield 'a recursion' => ['pattern' => '/^(\((?:[a-z]|(?1))*\))$/', 'min' => 10, 'max' => 10];
        yield 'a negated class' => ['pattern' => '/^[^,]+,[^,]+$/', 'min' => 9, 'max' => 9];
        yield 'a POSIX class' => ['pattern' => '/^[[:alpha:]]{3,}$/', 'min' => 8, 'max' => 8];
        yield 'a combining mark' => ['pattern' => '/^(?:e\x{301})+$/u', 'min' => 4, 'max' => 4];
        yield 'caseless' => ['pattern' => '/^[a-z]+$/i', 'min' => 5, 'max' => 5];
        yield 'extended' => ['pattern' => '/^ a+ b $/x', 'min' => 6, 'max' => 6];
        yield 'a dot that takes a newline' => ['pattern' => '/^.+$/s', 'min' => 7, 'max' => 7];
        yield 'lines' => ['pattern' => '/^\w+$/m', 'min' => 6, 'max' => 8];
        yield 'text a lookahead reads after the match' => ['pattern' => '/@var \w+(?=\s)/', 'min' => 9, 'max' => 9];
        yield 'text read on both sides of the match' => ['pattern' => '/(?<=\{)\w*(?=\})/', 'min' => 3, 'max' => 3];
        yield 'a branch chosen by what follows it' => ['pattern' => '/(?:And|Or)(?=[A-Z])/', 'min' => 3, 'max' => 3];
        yield 'more than the match holds, with the text a lookahead reads' => ['pattern' => '/a(?=b)/', 'min' => 2, 'max' => 2];
        yield 'the same, the lookahead inside a group' => ['pattern' => '/x(a(?=b))/', 'min' => 3, 'max' => 3];
        yield 'an optional part too long for what is left' => ['pattern' => '/^[a-z]+(?:;topicName=[a-z]+)?$/', 'min' => 11, 'max' => 11];
        yield 'one part alone can take what is left' => ['pattern' => '/^\((\d+)\)(?:\([\da-f]{32}\))? : (?:eval|runtime-created function)$/', 'min' => 29, 'max' => 29];
    }

    /**
     * Oracle: "/^.{3}$/u" matches the three characters of "éàü", and
     * without "u" refuses its six bytes: a length is counted as the
     * pattern counts it.
     */
    #[Test]
    public function test_a_length_is_counted_as_the_pattern_counts(): void
    {
        $this->assertSame(1, preg_match('/^.{3}$/u', 'éàü'));
        $this->assertSame(0, preg_match('/^.{3}$/', 'éàü'));

        $characters = (new SampleGenerator(seed: 3))->generate('/^[à-ü]+$/u', 4, 4);
        $bytes = (new SampleGenerator(seed: 3))->generate('/^(?:é|à)+$/', 4, 4);

        $this->assertSame(1, preg_match('/^[à-ü]+$/u', $characters));
        $this->assertSame(4, mb_strlen($characters, 'UTF-8'));
        $this->assertSame(8, \strlen($characters));
        $this->assertSame(1, preg_match('/^(?:é|à)+$/', $bytes));
        $this->assertSame(4, \strlen($bytes));
    }

    /**
     * No length asked for draws what was drawn before lengths could be
     * asked: a seed keeps its sample.
     */
    #[Test]
    public function test_no_length_asked_for_draws_the_sample_of_the_seed(): void
    {
        foreach (['/[a-z]{5}\d+/', '/^(\w+)@\1$/', '/(?:a|bc)+x?/'] as $pattern) {
            $sample = (new SampleGenerator(seed: 42))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample));
            $this->assertSame($sample, (new SampleGenerator(seed: 42))->generate($pattern, 0, null));
            $this->assertSame($sample, (new SampleGenerator(seed: 42))->generate($pattern, minLength: 0));
        }
    }

    #[Test]
    public function test_a_seed_draws_the_same_sample_of_a_length(): void
    {
        $generator = new SampleGenerator(seed: 7);
        $first = $generator->generate('/^[a-z]+@[a-z]+\.(?:com|org)$/', minLength: 12, maxLength: 30);

        $this->assertSame(1, preg_match('/^[a-z]+@[a-z]+\.(?:com|org)$/', $first));
        $this->assertSame($first, $generator->generate('/^[a-z]+@[a-z]+\.(?:com|org)$/', minLength: 12, maxLength: 30));
        $this->assertSame($first, (new SampleGenerator(seed: 7))->generate('/^[a-z]+@[a-z]+\.(?:com|org)$/', 12, 30));
    }

    /**
     * The repetition cap bounds a repeat nothing is asked of; a length
     * asked for goes past it.
     */
    #[Test]
    public function test_a_length_goes_past_the_repetition_cap(): void
    {
        $generator = new SampleGenerator(RegexParser::create(), maxRepetition: 1, seed: 1);

        $this->assertLessThanOrEqual(2, \strlen($generator->generate('/^a+$/')));
        $this->assertSame(str_repeat('a', 40), $generator->generate('/^a+$/', minLength: 40, maxLength: 40));
    }

    /**
     * Oracle: "/^abc$/" matches "abc" alone, so no subject of five
     * characters or of two matches it.
     *
     * @param non-empty-string $expected
     */
    #[Test]
    #[DataProvider('provideLengthsNoMatchHas')]
    public function test_a_length_no_match_has_is_refused(string $pattern, int $min, ?int $max, string $expected): void
    {
        $this->assertSame(1, preg_match('/^abc$/', 'abc'));
        $this->assertSame(0, preg_match('/^abc$/', 'abcab'));
        $this->assertSame(0, preg_match('/^abc$/', 'ab'));

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, $min, $max);
            $this->fail('A sample was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringContainsString($expected, $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, min: int, max: int|null, expected: non-empty-string}>
     */
    public static function provideLengthsNoMatchHas(): iterable
    {
        yield 'longer than every match' => ['pattern' => '/^abc$/', 'min' => 5, 'max' => null, 'expected' => 'No sample of /^abc$/ holding 5 bytes or more can be drawn: its matches hold 3 bytes.'];
        yield 'shorter than every match' => ['pattern' => '/^abc$/', 'min' => 0, 'max' => 2, 'expected' => 'No sample of /^abc$/ holding 0 to 2 bytes can be drawn: its matches hold 3 bytes.'];
        yield 'characters under u' => ['pattern' => '/^.{3}$/u', 'min' => 4, 'max' => 4, 'expected' => 'holding 4 characters can be drawn: its matches hold 3 characters.'];
        yield 'no text is added around a match' => ['pattern' => '/\d{3}/', 'min' => 5, 'max' => 9, 'expected' => 'its matches hold 3 bytes.'];
        yield 'an open pattern' => ['pattern' => '/^\w{4,}$/', 'min' => 1, 'max' => 3, 'expected' => 'its matches hold 4 bytes or more.'];
        yield 'an empty pattern' => ['pattern' => '//', 'min' => 1, 'max' => null, 'expected' => 'its matches hold 0 bytes.'];
        yield 'a length between two the matches have' => ['pattern' => '/^(?:ab|abcdef)$/', 'min' => 4, 'max' => 4, 'expected' => 'No sample matching /^(?:ab|abcdef)$/ and holding 4 bytes was found: its matches hold 2 to 6 bytes, and none of that length was drawn.'];
        yield 'a reference that doubles its group, an odd rest' => ['pattern' => '/^(\w+)@\1$/', 'min' => 16, 'max' => 16, 'expected' => 'No sample matching /^(\w+)@\1$/ and holding 16 bytes was found: its matches hold 3 bytes or more, and none of that length was drawn.'];
        yield 'a reference counted as its group, too short' => ['pattern' => '/^(..)\1$/', 'min' => 2, 'max' => 2, 'expected' => 'No sample of /^(..)\1$/ holding 2 bytes can be drawn: its matches hold 4 bytes.'];
        yield 'a reference counted as its group, too long' => ['pattern' => '/^(..)\1$/', 'min' => 5, 'max' => null, 'expected' => 'No sample of /^(..)\1$/ holding 5 bytes or more can be drawn: its matches hold 4 bytes.'];
        yield 'a call counted as what it runs' => ['pattern' => '/^(ab)(?1)$/', 'min' => 3, 'max' => 3, 'expected' => 'No sample of /^(ab)(?1)$/ holding 3 bytes can be drawn: its matches hold 4 bytes.'];
        yield 'an assertion that asks for more' => ['pattern' => '/^(?=\w{10})\w+$/', 'min' => 0, 'max' => 5, 'expected' => 'No sample matching /^(?=\w{10})\w+$/ and holding 0 to 5 bytes was found: its matches hold 1 byte or more, and a sample also holds the text its assertions read around a match.'];
        yield 'a word boundary, for which no text is added' => ['pattern' => '/a\b/', 'min' => 2, 'max' => null, 'expected' => 'No sample matching /a\b/ and holding 2 bytes or more was found: its matches hold 1 byte, and a sample also holds the text its assertions read around a match.'];
        yield 'a lookahead alone, whose sample holds what it reads' => ['pattern' => '/(?=abc)/', 'min' => 0, 'max' => 0, 'expected' => 'No sample matching /(?=abc)/ and holding 0 bytes was found: its matches hold 0 bytes, and a sample also holds the text its assertions read around a match.'];
        yield 'a lookahead after the match' => ['pattern' => '/a(?=b)/', 'min' => 1, 'max' => 1, 'expected' => 'No sample matching /a(?=b)/ and holding 1 byte was found: its matches hold 1 byte, and a sample also holds the text its assertions read around a match.'];
        yield 'shorter than the match of a pattern that reads around it' => ['pattern' => '/ab(?=c)/', 'min' => 0, 'max' => 1, 'expected' => 'No sample of /ab(?=c)/ holding 0 to 1 byte can be drawn: its matches hold 2 bytes, and a sample also holds the text its assertions read around a match.'];
    }

    /**
     * The length is the sample's: the match, and the text an assertion
     * reads around it. Oracle: "/a(?=b)/" matches "a" in "ab" and nothing
     * in "a"; "/(?<=x)a/" matches "a" in "xa".
     */
    #[Test]
    public function test_the_length_is_that_of_the_sample_not_of_the_match(): void
    {
        $this->assertSame([1, 0], [preg_match('/a(?=b)/', 'ab', $matches), preg_match('/a(?=b)/', 'a')]);
        $this->assertSame(['a'], $matches);
        $this->assertSame(1, preg_match('/(?<=x)a/', 'xa'));

        $this->assertSame('ab', (new SampleGenerator(seed: 1))->generate('/a(?=b)/', 2, 2));
        $this->assertSame('xa', (new SampleGenerator(seed: 1))->generate('/(?<=x)a/', 2, 2));
        $this->assertSame('abc', (new SampleGenerator(seed: 1))->generate('/(?=abc)/', 3, 3));
    }

    /**
     * What a failure says of the lengths of the matches is true of every
     * match: a sample the engine matches holds no fewer characters than
     * the fewest named, and no more than the most where the pattern reads
     * nothing around its match.
     *
     * @param array{0: int, 1: int|null} $range the lengths the matches hold, null for no most
     */
    #[Test]
    #[DataProvider('providePatternsAndTheLengthsOfTheirMatches')]
    public function test_the_lengths_named_hold_every_match(string $pattern, array $range, string $named): void
    {
        for ($seed = 1; $seed <= 12; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample, $matches), var_export($sample, true));
            $this->assertGreaterThanOrEqual($range[0], \strlen($matches[0]), var_export($sample, true));
            $this->assertLessThanOrEqual($range[1] ?? \PHP_INT_MAX, \strlen($matches[0]), var_export($sample, true));
        }

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, 0, $range[0] - 1);
            $this->fail('A sample shorter than every match was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringContainsString(': its matches hold '.$named, $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{pattern: string, range: array{0: int, 1: int|null}, named: non-empty-string}>
     */
    public static function providePatternsAndTheLengthsOfTheirMatches(): iterable
    {
        yield 'a reference to a group of two' => ['pattern' => '/^(..)\1$/', 'range' => [4, 4], 'named' => '4 bytes.'];
        yield 'a reference to an open group' => ['pattern' => '/^(\w+)@\1$/', 'range' => [3, null], 'named' => '3 bytes or more.'];
        yield 'a reference by name' => ['pattern' => '/^(?<q>[\'"])x\k<q>$/', 'range' => [3, 3], 'named' => '3 bytes.'];
        yield 'a relative reference' => ['pattern' => '/^(a)(bc)\g{-1}$/', 'range' => [5, 5], 'named' => '5 bytes.'];
        yield 'a reference to one of two branches' => ['pattern' => '/^(a|bcd)-\1$/', 'range' => [3, 7], 'named' => '3 to 7 bytes.'];
        yield 'a call' => ['pattern' => '/^(\d\d)-(?1)$/', 'range' => [5, 5], 'named' => '5 bytes.'];
        yield 'a group in a branch reset, whose reference is not counted' => ['pattern' => '/^(?|(ab)|(cde))\1$/', 'range' => [2, null], 'named' => '2 bytes or more.'];
        yield 'a reference to the group that holds it' => ['pattern' => '/^(a\1?b)+$/', 'range' => [2, null], 'named' => '2 bytes or more.'];
    }

    /**
     * The bounds are the caller's: a wrong one is the caller's mistake,
     * told apart from a pattern that has no sample.
     *
     * @param non-empty-string $expected
     */
    #[Test]
    #[DataProvider('provideWrongBounds')]
    public function test_wrong_bounds_are_the_callers_mistake(int $min, ?int $max, string $expected): void
    {
        try {
            (new SampleGenerator())->generate('/a+/', $min, $max);
            $this->fail('A sample was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame($expected, $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
            $this->assertSame('regex.generate.invalidLength', $exception->errorCode->value);
        }
    }

    /**
     * @return iterable<string, array{min: int, max: int|null, expected: non-empty-string}>
     */
    public static function provideWrongBounds(): iterable
    {
        yield 'a negative fewest' => ['min' => -1, 'max' => null, 'expected' => 'The fewest a sample of /a+/ holds cannot be negative: -1 was asked for.'];
        yield 'a negative most' => ['min' => 0, 'max' => -2, 'expected' => 'The most a sample of /a+/ holds cannot be negative: -2 was asked for.'];
        yield 'both negative' => ['min' => -3, 'max' => -2, 'expected' => 'The fewest a sample of /a+/ holds cannot be negative: -3 was asked for.'];
        yield 'the most below the fewest' => ['min' => 5, 'max' => 3, 'expected' => 'The most a sample of /a+/ holds cannot be below the fewest: 5 to 3 was asked for.'];
        yield 'the fewest past the longest sample' => ['min' => 1048577, 'max' => null, 'expected' => 'The fewest a sample of /a+/ holds cannot pass 1048576, the bytes of the longest sample drawn: 1048577 was asked for.'];
        yield 'the fewest past it, the most too' => ['min' => \PHP_INT_MAX, 'max' => \PHP_INT_MAX, 'expected' => 'The fewest a sample of /a+/ holds cannot pass 1048576, the bytes of the longest sample drawn: '.\PHP_INT_MAX.' was asked for.'];
    }

    /**
     * The longest sample drawn holds 1,048,576 bytes: the fewest asked
     * for may be that, and the most may be any number past it. The word
     * repeated is long, so that the sample takes few turns to build.
     */
    #[Test]
    public function test_the_lengths_reach_the_longest_sample_drawn(): void
    {
        $generator = new SampleGenerator(seed: 1);
        $pattern = '/^(?:\Q'.str_repeat('a', 4096).'\E)+$/';

        foreach ([null, 1048576, 1048577, \PHP_INT_MAX] as $most) {
            $sample = $generator->generate($pattern, 1048576, $most);

            $this->assertSame(1048576, \strlen($sample), var_export($most, true));
            $this->assertSame(1, preg_match($pattern, $sample), var_export($most, true));
        }

        $this->assertSame(3, \strlen($generator->generate('/^a{3}$/', 0, \PHP_INT_MAX)));
        $this->assertGreaterThanOrEqual(20, \strlen($generator->generate('/^a+$/', 20, \PHP_INT_MAX)));
        $this->assertSame($generator->generate('/^\w+$/', 20), $generator->generate('/^\w+$/', 20, \PHP_INT_MAX));
    }

    /**
     * Under "u" a length counts characters and the longest sample is
     * counted in bytes: a length within the bound whose characters take
     * more bytes than it is refused as the sample is built.
     */
    #[Test]
    public function test_characters_of_several_bytes_reach_the_longest_sample_sooner(): void
    {
        $generator = new SampleGenerator(seed: 1);
        $pattern = '/^(?:\Q'.str_repeat('é', 2048).'\E)+$/u';

        $sample = $generator->generate($pattern, 524288, 524288);
        $this->assertSame(1048576, \strlen($sample));
        $this->assertSame(1, preg_match($pattern, $sample));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No sample was built: it would pass 1048576 bytes.');

        $generator->generate($pattern, 614400, 614400);
    }

    /**
     * The bounds are judged before the pattern: a wrong one is told even
     * of a pattern that does not parse.
     */
    #[Test]
    public function test_wrong_bounds_are_told_before_the_pattern_is_read(): void
    {
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('The fewest a sample of /(/ holds cannot be negative: -3 was asked for.');

        (new SampleGenerator())->generate('/(/', -3);
    }

    /**
     * The parameters keep their names and their order: they are named in
     * calls.
     */
    #[Test]
    public function test_the_lengths_are_named_after_the_pattern(): void
    {
        foreach (['generate' => ['regex', 'minLength', 'maxLength'], 'generateDistinct' => ['regex', 'count', 'minLength', 'maxLength'], 'generateNearMiss' => ['regex', 'minLength', 'maxLength'], 'generateNearMisses' => ['regex', 'count', 'minLength', 'maxLength']] as $method => $names) {
            $parameters = (new \ReflectionMethod(SampleGenerator::class, $method))->getParameters();

            $this->assertSame($names, array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $parameters));
            $this->assertSame(0, $parameters[\count($parameters) - 2]->getDefaultValue());
            $this->assertNull($parameters[\count($parameters) - 1]->getDefaultValue());
        }
    }
}
