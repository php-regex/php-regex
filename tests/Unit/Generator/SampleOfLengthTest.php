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
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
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
    use LinearTimeAssertions;
    use PcreGates;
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
     * A most past the longest sample is that sample's length: "at most"
     * still holds, and the message of a length no match has names it.
     */
    #[Test]
    public function test_a_most_past_the_longest_sample_is_the_longest_sample(): void
    {
        $generator = new SampleGenerator(seed: 1);

        foreach ([1048577, \PHP_INT_MAX - 512, \PHP_INT_MAX - 511, \PHP_INT_MAX - 1, \PHP_INT_MAX] as $most) {
            $sample = $generator->generate('/^a+$/', 5, $most);

            $this->assertSame(1, preg_match('/^a{5,}$/', $sample), (string) $most);
            $this->assertSame($generator->generate('/^a+$/', 5, 1048576), $sample, (string) $most);
        }

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No sample of /^abc$/ holding 5 to 1048576 bytes can be drawn: its matches hold 3 bytes.');

        $generator->generate('/^abc$/', 5, \PHP_INT_MAX);
    }

    /**
     * Whatever integers are asked, the answer is a sample or the
     * generator's own exception: no length is counted in a number that is
     * no integer.
     */
    #[Test]
    #[DataProvider('provideLengthsAtTheEdges')]
    public function test_a_length_at_the_edge_of_the_integers_is_a_sample_or_a_refusal(string $pattern, int $min, ?int $max, ?string $code): void
    {
        $generator = new SampleGenerator(seed: 1);

        foreach (['generate', 'generateNearMiss'] as $method) {
            try {
                $drawn = 'generate' === $method ? $generator->generate($pattern, $min, $max) : $generator->generateNearMiss($pattern, $min, $max);
                $this->assertNull($code, $method.' drew '.json_encode($drawn));
                $this->assertSame('generate' === $method ? 1 : 0, preg_match($pattern, $drawn), $method);
                $this->assertGreaterThanOrEqual($min, \strlen($drawn), $method);
            } catch (SampleGenerationException $exception) {
                $this->assertSame($code, $exception->errorCode->value, $method.': '.$exception->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, min: int, max: int|null, code: string|null}>
     */
    public static function provideLengthsAtTheEdges(): iterable
    {
        yield 'the largest most' => ['pattern' => '/^a+$/', 'min' => 5, 'max' => \PHP_INT_MAX, 'code' => null];
        yield 'a most the division of which is no integer' => ['pattern' => '/^(?:ab)+$/', 'min' => 5, 'max' => \PHP_INT_MAX - 511, 'code' => null];
        yield 'the largest most, from nothing' => ['pattern' => '/^a+$/', 'min' => 0, 'max' => \PHP_INT_MAX, 'code' => null];
        yield 'the largest fewest and most' => ['pattern' => '/a+/', 'min' => \PHP_INT_MAX, 'max' => \PHP_INT_MAX, 'code' => 'regex.generate.invalidLength'];
        yield 'a fewest next to the largest' => ['pattern' => '/a+/', 'min' => \PHP_INT_MAX - 7, 'max' => \PHP_INT_MAX, 'code' => 'regex.generate.invalidLength'];
        yield 'the largest fewest, no most' => ['pattern' => '/a/', 'min' => \PHP_INT_MAX, 'max' => null, 'code' => 'regex.generate.invalidLength'];
        yield 'one past the longest sample' => ['pattern' => '/a+/', 'min' => 1048577, 'max' => 1048578, 'code' => 'regex.generate.invalidLength'];
    }

    /**
     * A repeat is drawn in time that follows its length: sixty-four times
     * the turns take about sixty-four times as long, where joining each turn
     * to a copy of the text before it took over four hundred, and thousands
     * on Linux. The character holds four bytes, so that a copy weighs more
     * beside the turn it is made for. The limit is four times the linear
     * one: on a busy machine one of the readings may take twice its time.
     */
    #[Test]
    public function test_a_long_repeat_is_drawn_in_time_that_follows_its_length(): void
    {
        $pattern = '/^\x{1F600}*$/u';
        // Oracle, PHP 8.4.29 / PCRE2 10.50: the pattern matches a run of
        // that character, and nothing else.
        $this->assertSame(1, preg_match($pattern, "\u{1F600}\u{1F600}"));
        $this->assertSame(0, preg_match($pattern, "\u{1F600}a"));

        $generator = new SampleGenerator(seed: 1);
        $sample = '';
        $seconds = CpuClock::leastInTurn([
            'short' => static function () use ($generator, $pattern): void {
                $generator->generate($pattern, 3750, 3750);
            },
            'long' => static function () use ($generator, $pattern, &$sample): void {
                $sample = $generator->generate($pattern, 240000, 240000);
            },
        ]);

        $this->assertSame(1, preg_match($pattern, $sample));
        $this->assertSame(240000, mb_strlen($sample, 'UTF-8'));
        $this->assertLessThan(256 * $seconds['short'], $seconds['long'], \sprintf('%.4f s for 3,750 turns, %.4f s for 240,000', $seconds['short'], $seconds['long']));
    }

    /**
     * A sequence is drawn in time that follows the items it holds, with the
     * references among them. The two below took over ten seconds of CPU
     * time where what the items after each one hold was added up again for
     * each.
     */
    #[Test]
    #[DataProvider('provideLongSequences')]
    public function test_a_long_sequence_is_drawn_in_time_that_follows_its_items(string $first, string $item, int $items): void
    {
        $pattern = static fn (int $times): string => '/^'.$first.str_repeat($item, $times).'$/';
        $sample = '';
        $this->assertLinearTime(static function (int $times) use ($pattern, &$sample): void {
            $sample = (new SampleGenerator(seed: 1))->generate($pattern($times), 1);
        }, intdiv($items, 4), $item);

        $this->assertNotSame('', $sample);
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern($items)), $sample));
    }

    /**
     * @return iterable<string, array{first: string, item: string, items: int}>
     */
    public static function provideLongSequences(): iterable
    {
        yield 'optional letters' => ['first' => '', 'item' => 'a?', 'items' => 9600];
        yield 'references to one group' => ['first' => '(a?)', 'item' => '\1b?', 'items' => 1600];
    }

    /**
     * Where a most is asked, the text a lookahead reads is drawn at its
     * fewest first: it lies over what follows, and counts in the sample.
     * Each row names a subject of the length the engine matches.
     */
    #[Test]
    #[DataProvider('provideLookaheadsUnderAMost')]
    public function test_the_text_a_lookahead_reads_is_kept_within_the_most(string $pattern, int $min, int $max, string $matched): void
    {
        $this->assertSame(1, preg_match($pattern, $matched), 'The engine matches the known subject.');
        $this->assertGreaterThanOrEqual($min, \strlen($matched));
        $this->assertLessThanOrEqual($max, \strlen($matched));

        for ($seed = 1; $seed <= 60; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern, $min, $max);

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('seed %d drew %s', $seed, $sample));
            $this->assertGreaterThanOrEqual($min, \strlen($sample), \sprintf('seed %d drew %s', $seed, $sample));
            $this->assertLessThanOrEqual($max, \strlen($sample), \sprintf('seed %d drew %s', $seed, $sample));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, min: int, max: int, matched: string}>
     */
    public static function provideLookaheadsUnderAMost(): iterable
    {
        yield 'a host name, read whole by a lookahead' => ['pattern' => '/^(?=(?:[a-z]{1,40}\.){1,40}com$).{1,253}$/', 'min' => 5, 'max' => 12, 'matched' => 'a.com'];
        yield 'a lookahead after the match' => ['pattern' => '/^\d(?=(?:[a-z]{1,40}\.){1,40}com$)/', 'min' => 6, 'max' => 12, 'matched' => '1a.com'];
        yield 'a lookahead of repeats in a repeat' => ['pattern' => '/x(?=(?:a{1,40}b){1,40}c)/', 'min' => 2, 'max' => 8, 'matched' => 'xabc'];
        yield 'a lookahead of branches in repeats, twice' => ['pattern' => '/x(?=(?:(?:a{1,3}|a{1,40}b){1,40}c){2})/', 'min' => 2, 'max' => 8, 'matched' => 'xacac'];
        yield 'a lookahead of branches, one with a lookahead of its own' => ['pattern' => '/x(?=(?:(?:a{1,3}|a{1,40}b){1,40}c|d\d{1,40}(?=ee)){2})/', 'min' => 2, 'max' => 8, 'matched' => 'xacac'];
    }

    /**
     * A length every draw is refused at is refused after a few draws, the
     * fewer the longer they are: the bytes drawn in all are bounded, where
     * thirty-two draws were made whatever they held. One sample that
     * matches is the unit; the refusal took thirty-two of them. Asked for
     * no most, each of the two samples given to the engine with text
     * around it is checked under a share of the backtrack limit, a few
     * steps for each start of 320,000 bytes, which the 20,000 turns pass:
     * the engine gives up on eight of them, where each was refused after
     * as many steps as its start took.
     */
    #[Test]
    public function test_a_long_refusal_takes_a_few_draws(): void
    {
        $generator = new SampleGenerator(seed: 1);
        $word = str_repeat('a', 16);
        $refused = static function () use ($generator, $word): string {
            try {
                return $generator->generate('/^(?:\Q'.$word.'\E)*(?<=b)$/', 320000);
            } catch (SampleGenerationException $exception) {
                return $exception->getMessage();
            }
        };

        // The interpreter refuses the sample with a space after it where
        // the sample starts, under the caller's limits, and gives up on it
        // at every start under its share.
        $padded = str_repeat($word, 20000).' ';
        $interpreted = PcreInterpreter::pattern('/^(?:\Q'.$word.'\E)*(?<=b)$/');
        $this->assertSame(0, preg_match($interpreted.'A', $padded));
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) intdiv(1048576, \strlen($padded) + 1));

        try {
            $gaveUp = @preg_match($interpreted, $padded);
            $error = preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertFalse($gaveUp);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);

        $this->assertSame('No sample matching /^(?:\Q'.$word.'\E)*(?<=b)$/ was found: the engine gave up checking 8 of the samples (Backtrack limit exhausted).', $refused());

        $seconds = CpuClock::leastInTurn([
            'drawn' => static function () use ($generator, $word): void {
                $generator->generate('/^(?:\Q'.$word.'\E)*$/', 320000, 320000);
            },
            'refused' => static function () use ($refused): void {
                $refused();
            },
        ]);

        $this->assertLessThan(12 * $seconds['drawn'], $seconds['refused'], \sprintf('%.3f s for a sample, %.3f s for the refusal', $seconds['drawn'], $seconds['refused']));
    }

    /**
     * The strings the engine is given for one sample are bounded in
     * bytes: once they held 524,288, half of what the longest sample
     * holds, no other is drawn, and a string the engine gave up on counts
     * twice, the next as long being given up on more often than not. One
     * sample of a million bytes is drawn where two were, the pattern
     * sharing its length in one way only, three of 100,000 bytes where
     * eight were. Oracle: the interpreter runs into a limit of its own on
     * a subject of each length.
     */
    #[Test]
    #[DataProvider('provideLongSamplesTheEngineGivesUpOn')]
    public function test_the_long_samples_the_engine_gives_up_on_are_few(string $pattern, int $length, string $start, string $turn, string $end, int $gaveUp): void
    {
        $subject = $start.str_repeat($turn, $length - \strlen($start) - \strlen($end)).$end;
        $this->assertSame($length, \strlen($subject));
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), $subject));
        $this->assertContains(preg_last_error(), [\PREG_RECURSION_LIMIT_ERROR, \PREG_BACKTRACK_LIMIT_ERROR]);

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, $length, $length);
            $this->fail('A sample the interpreter gives up on was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertMatchesRegularExpression(\sprintf('/^No sample matching %s was found: the engine gave up checking %d of the samples \((?:Recursion|Backtrack) limit exhausted\)\.$/', preg_quote($pattern, '/'), $gaveUp), $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, start: string, turn: string, end: string, gaveUp: int}>
     */
    public static function provideLongSamplesTheEngineGivesUpOn(): iterable
    {
        yield 'a group repeated a million times' => ['pattern' => '/^(a|b)+$/', 'length' => 1000000, 'start' => '', 'turn' => 'a', 'end' => '', 'gaveUp' => 1];
        yield 'a call repeated 100,000 times' => ['pattern' => '/^(?<x>\[(?:(?&x)|,)*\])$/', 'length' => 100000, 'start' => '[', 'turn' => ',', 'end' => ']', 'gaveUp' => 3];
    }

    /**
     * The texts drawn for a lookahead are given to the engine too, and
     * count: a lookahead no long sample satisfies ends the search once
     * the strings tried held 524,288 bytes, where each of thirty-two
     * draws drew the lookahead thirty-three times, a hundred megabytes in
     * all for a sample of 20,000 bytes. Oracle: the lookahead reads 128
     * bytes at most, so no subject of the length matches.
     */
    #[Test]
    #[DataProvider('provideLengthsALookaheadRefuses')]
    public function test_a_lookahead_no_long_sample_satisfies_ends_the_search_by_the_bytes_checked(int $length): void
    {
        $pattern = '/^(?=[^@]{1,64}@[^@]{1,63}$)[a-z]+@[a-z]+$/';
        $this->assertSame(1, preg_match($pattern, 'ab@cd'));
        $this->assertSame(0, preg_match($pattern, str_repeat('a', $length - 3).'@cd'));

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, $length, $length);
            $this->fail('A sample the lookahead refuses was drawn.');
        } catch (SampleGenerationException $exception) {
            $said = \sprintf('No sample matching %s and holding %d bytes was found: its matches hold 3 bytes or more, and a sample also holds the text its assertions read around a match. The search ended once ', $pattern, $length);
            $this->assertStringStartsWith($said, $exception->getMessage());
            $this->assertSame(1, preg_match('/ended once (\d+) strings were tried, (\d+) bytes in all\.$/', $exception->getMessage(), $counted), $exception->getMessage());
            // Half of the longest sample, and what one more draw gives the engine at most.
            $this->assertGreaterThanOrEqual(524288, (int) $counted[2]);
            $this->assertLessThan(524288 + 16 * ($length + 128), (int) $counted[2]);
            $this->assertLessThan(intdiv(2 * 524288, $length) + 16, (int) $counted[1]);
        }
    }

    /**
     * @return iterable<string, array{length: int}>
     */
    public static function provideLengthsALookaheadRefuses(): iterable
    {
        yield '2,000 bytes' => ['length' => 2000];
        yield '20,000 bytes' => ['length' => 20000];
    }

    /**
     * The draws refused are given again with text around them, and those
     * strings count too: past the first two draws, they end once the
     * strings tried held 524,288 bytes, where every draw was given nine
     * times again, 5,400,634 bytes for a fewest of 20,000. Oracle: the
     * possessive repeat takes the "c", so nothing matches.
     */
    #[Test]
    #[DataProvider('provideLengthsALookaheadRefuses')]
    public function test_the_draws_given_with_text_around_them_end_by_the_bytes_checked(int $length): void
    {
        $pattern = '/^[a-z]++c/';
        $this->assertSame(0, preg_match($pattern, 'abc'));
        $this->assertSame(0, preg_match($pattern, str_repeat('a', $length - 1).'c'));

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, $length);
            $this->fail('A sample the possessive repeat refuses was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringStartsWith(\sprintf('No sample matching %s and holding %d bytes or more was found: its matches hold 2 bytes or more, and none of that length was drawn. The search ended once ', $pattern, $length), $exception->getMessage());
            $this->assertSame(1, preg_match('/ended once (\d+) strings were tried, (\d+) bytes in all\.$/', $exception->getMessage(), $counted), $exception->getMessage());
            // Half of the longest sample, a draw more, and the eighteen
            // strings owed to the first two draws.
            $this->assertGreaterThanOrEqual(524288, (int) $counted[2]);
            $this->assertLessThan(524288 + 19 * ($length + 2), (int) $counted[2]);
        }
    }

    /**
     * A draw that holds more than twice the most asked is not the answer,
     * whatever the engine says of it: it is not checked. The pattern is
     * one drawn at random, whose draws under a most of eight characters
     * held thousands, each a check of seconds: the seed that draws them
     * answers in the time of a seed that draws none, where it took
     * hundreds of times that.
     */
    #[Test]
    public function test_a_draw_far_past_the_most_is_not_checked(): void
    {
        $pattern = '/(?>[a-zA-Z]{1,40}((?=a-{2}?a_{1,40}?)+\s\Za|\g1{1,40}?|(?(1)aa++\ba|[^a]{3,5}\B)*+\g1(?<!a|bc)){2,}?)/ixuU';
        $this->requiresCompile($pattern);
        $answered = static function (int $seed) use ($pattern): string {
            try {
                return (new SampleGenerator(seed: $seed))->generate($pattern, 2, 8);
            } catch (SampleGenerationException $exception) {
                return $exception->getMessage();
            }
        };

        $seconds = CpuClock::leastInTurn([
            'short draws' => static function () use ($answered): void {
                $answered(1);
            },
            'long draws' => static function () use ($answered): void {
                $answered(4);
            },
        ], 1);

        $this->assertLessThan(20 * $seconds['short draws'], $seconds['long draws'], \sprintf('%.3f s where the draws are short, %.3f s where they are long', $seconds['short draws'], $seconds['long draws']));
        foreach ([1, 4] as $seed) {
            $answer = $answered($seed);
            $this->assertTrue(
                (1 === preg_match($pattern, $answer) && mb_strlen($answer, 'UTF-8') >= 2 && mb_strlen($answer, 'UTF-8') <= 8)
                || str_starts_with($answer, 'No sample matching '.$pattern.' and holding 2 to 8 characters was found: '),
                \sprintf('seed %d answered %s', $seed, $answer),
            );
        }
    }

    /**
     * A recursion goes as deep as the length asks, and an extended
     * grapheme cluster takes the marks the length asks for. Each row names
     * a subject of the length the engine matches.
     */
    #[Test]
    #[DataProvider('provideLengthsAPartFollows')]
    public function test_a_recursion_and_a_cluster_follow_the_length(string $pattern, int $length, string $matched): void
    {
        $unicode = str_ends_with($pattern, 'u');
        $held = static fn (string $text): int => $unicode ? mb_strlen($text, 'UTF-8') : \strlen($text);
        $this->assertSame(1, preg_match($pattern, $matched), 'The engine matches the known subject.');
        $this->assertSame($length, $held($matched));

        for ($seed = 1; $seed <= 20; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern, $length, $length);

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('seed %d drew %s', $seed, $sample));
            $this->assertSame($length, $held($sample), \sprintf('seed %d drew %s', $seed, $sample));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, matched: string}>
     */
    public static function provideLengthsAPartFollows(): iterable
    {
        yield 'a recursion four deep' => ['pattern' => '/^(a(?1)?b)$/', 'length' => 8, 'matched' => 'aaaabbbb'];
        yield 'a recursion five deep' => ['pattern' => '/^(a(?1)?b)$/', 'length' => 10, 'matched' => 'aaaaabbbbb'];
        yield 'a recursion six deep' => ['pattern' => '/^(a(?1)?b)$/', 'length' => 12, 'matched' => 'aaaaaabbbbbb'];
        yield 'a recursion seven deep' => ['pattern' => '/^(a(?1)?b)$/', 'length' => 14, 'matched' => 'aaaaaaabbbbbbb'];
        yield 'a recursion of the whole pattern' => ['pattern' => '/\((?:[a-z]|(?R))*\)/', 'length' => 9, 'matched' => '((((a))))'];
        yield 'a cluster of a letter and a mark' => ['pattern' => '/^\X$/u', 'length' => 2, 'matched' => "e\u{301}"];
        yield 'a cluster between two characters' => ['pattern' => '/^.\X.$/u', 'length' => 4, 'matched' => "ae\u{301}b"];
    }

    /**
     * A length only a reference, or what follows an "(*ACCEPT)", reaches
     * is not found: the share of a group is not drawn for the references
     * that repeat it from inside another group or in a repeat, and no text
     * is added after a match that ended early. The message says what is
     * known, and nothing else. Each row names a subject of the length the
     * engine matches.
     */
    #[Test]
    #[DataProvider('provideLengthsNotFound')]
    public function test_a_length_only_a_reference_reaches_is_not_found(string $pattern, int $length, string $matched, string $expected): void
    {
        $this->assertSame(1, preg_match($pattern, $matched), 'The engine matches the known subject.');
        $this->assertSame($length, \strlen($matched));

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, $length, $length);
            $this->fail('A sample of the length is found: the row and the limit the documentation lists have had their day.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame($expected, $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, matched: string, expected: string}>
     */
    public static function provideLengthsNotFound(): iterable
    {
        yield 'a reference to a group inside the one before it' => ['pattern' => '/^((a+)b)\2$/', 'length' => 11, 'matched' => 'aaaaabaaaaa', 'expected' => 'No sample matching /^((a+)b)\2$/ and holding 11 bytes was found: its matches hold 3 bytes or more, and none of that length was drawn.'];
        yield 'a reference in a repeat' => ['pattern' => '/^(.+)\1+$/', 'length' => 7, 'matched' => 'aaaaaaa', 'expected' => 'No sample matching /^(.+)\1+$/ and holding 7 bytes was found: its matches hold 2 bytes or more, and none of that length was drawn.'];
        yield 'text after a match an accept ended' => ['pattern' => '/^(a(*ACCEPT)b)c$/', 'length' => 2, 'matched' => 'ac', 'expected' => 'No sample matching /^(a(*ACCEPT)b)c$/ and holding 2 bytes was found: its matches hold 1 byte or more, and none of that length was drawn.'];
        yield 'text after a match an accept in a named group ended' => ['pattern' => '/^(?<n>a(*ACCEPT)b)c(?&n)$/', 'length' => 3, 'matched' => 'acb', 'expected' => 'No sample matching /^(?<n>a(*ACCEPT)b)c(?&n)$/ and holding 3 bytes was found: its matches hold 1 byte or more, and none of that length was drawn.'];
    }

    /**
     * A repeat whose first turn may end the match, at an "(*ACCEPT)", is
     * counted from that turn: the one character it then holds is a length
     * the pattern has, not one below what three turns hold. Oracle: the
     * engine matches "a".
     */
    #[Test]
    public function test_a_repeat_an_accept_ends_is_counted_from_its_first_turn(): void
    {
        $pattern = '/^(?:a(*ACCEPT)b){3}$/';
        $this->assertSame(1, preg_match($pattern, 'a', $matches));
        $this->assertSame(['a'], $matches);

        $this->assertSame('a', (new SampleGenerator(seed: 1))->generate($pattern, 1, 1));
        $this->assertSame('a', (new SampleGenerator(seed: 1))->generate($pattern, 0, 1));
    }

    /**
     * A long sample is still drawn again with the text of its assertions
     * taken off the length: the first two draws give a match that holds
     * that text too many, the next two are asked the length less it, and
     * they are owed whatever the bytes the first two held, which alone
     * end a search of long strings no draw says anything of. Oracle: the
     * engine matches the string named, of the length asked for, and the
     * sample.
     */
    #[Test]
    #[DataProvider('provideLongSamplesWithTextAnAssertionAdds')]
    public function test_a_long_sample_is_drawn_again_less_the_text_an_assertion_adds(string $pattern, int $length, string $start, string $turn, string $end): void
    {
        $this->assertSame(1, preg_match($pattern, $start.str_repeat($turn, $length - \strlen($start) - \strlen($end)).$end));

        $sample = (new SampleGenerator(seed: 1))->generate($pattern, $length, $length);

        $this->assertSame($length, \strlen($sample));
        $this->assertSame(1, preg_match($pattern, $sample));
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, start: string, turn: string, end: string}>
     */
    public static function provideLongSamplesWithTextAnAssertionAdds(): iterable
    {
        yield 'the text a lookahead reads past the match' => ['pattern' => '/<svg(?=[^<>]++>)[^<>]+height="\d+"/', 'length' => 100000, 'start' => '<svg', 'turn' => 'a', 'end' => 'height="7">'];
        yield 'the character a word boundary reads' => ['pattern' => '/^ +\b/', 'length' => 300000, 'start' => '', 'turn' => ' ', 'end' => 'a'];
    }

    /**
     * A length is shared in two ways, and a long sample the engine gives
     * up on in one is still drawn in the other: what is to spare given to
     * the last part leaves a greedy dot before the words to walk back
     * through the whole subject, past the limit of the interpreter, and
     * given to the first part it is matched at once. The second way is
     * owed whatever the bytes the first held. Oracle: the interpreter
     * gives up on the first string named and matches the second, each of
     * the length asked for, and it matches the sample.
     */
    #[Test]
    #[DataProvider('provideLongSamplesTheEngineGivesUpOnInOneWay')]
    public function test_a_long_sample_the_engine_gives_up_on_in_one_way_is_drawn_in_the_other(string $pattern, int $length, string $start, string $end): void
    {
        $filling = str_repeat('a', $length - \strlen($start) - \strlen($end));
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), $start.$end.$filling));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $start.$filling.$end));

        $sample = (new SampleGenerator(seed: 1))->generate($pattern, $length, $length);

        $this->assertSame($length, \strlen($sample));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $sample));
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, start: string, end: string}>
     */
    public static function provideLongSamplesTheEngineGivesUpOnInOneWay(): iterable
    {
        yield 'words between two greedy dots, under the bytes a search may hold' => ['pattern' => '/(.*)(Debug|Info|Notice|Warning|Error|Critical|Alert|Emergency)(.*)/', 'length' => 300000, 'start' => '', 'end' => 'Debug'];
        yield 'a port after two greedy dots, past the bytes a search may hold' => ['pattern' => '/^.*:\/\/.*(@.*)?:42((\?.*|\/.*))?$/', 'length' => 600000, 'start' => '', 'end' => '://:42'];
    }

    /**
     * A word boundary at an end of the match reads a character past it,
     * which the sample holds: the draw gives that character as it gives
     * the text of a lookahead, and the length asked for is shared between
     * the match and it. The whole length went to the match, and the
     * character the boundary reads made the sample one too long. Oracle:
     * the engine matches the string named, of the length asked for, and
     * each sample.
     */
    #[Test]
    #[DataProvider('provideBoundariesAtAnEndOfTheMatch')]
    public function test_a_boundary_at_an_end_of_the_match_leaves_room_for_the_character_it_reads(string $pattern, int $length, string $matched): void
    {
        $this->assertSame(1, preg_match($pattern, $matched));
        $this->assertSame($length, \strlen($matched));

        for ($seed = 1; $seed <= 30; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern, $length, $length);

            $this->assertSame($length, \strlen($sample), \sprintf('Seed %d drew %s.', $seed, var_export($sample, true)));
            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d drew %s, which the engine refuses.', $seed, var_export($sample, true)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int, matched: string}>
     */
    public static function provideBoundariesAtAnEndOfTheMatch(): iterable
    {
        yield 'a boundary after spaces' => ['pattern' => '/^ {1,3}\b/', 'length' => 2, 'matched' => ' a'];
        yield 'a boundary after spaces, three in all' => ['pattern' => '/^ {1,3}\b/', 'length' => 3, 'matched' => '  a'];
        yield 'a boundary after hyphens' => ['pattern' => '/^-+\b/', 'length' => 2, 'matched' => '-a'];
        yield 'a boundary after spaces, under u' => ['pattern' => '/^ {1,3}\b/u', 'length' => 2, 'matched' => ' a'];
        yield 'a boundary before spaces' => ['pattern' => '/\b +$/', 'length' => 2, 'matched' => 'a '];
        yield 'no boundary after a letter, which a letter follows' => ['pattern' => '/^-a{1,3}\B/', 'length' => 3, 'matched' => '-aa'];
        yield 'no boundary before a letter, which a letter precedes' => ['pattern' => '/\Ba{1,3}-$/', 'length' => 3, 'matched' => 'aa-'];
        yield 'a count of spaces, which had the room' => ['pattern' => '/^ {2}\b/', 'length' => 3, 'matched' => '  a'];
        yield 'a lookahead, which had the room' => ['pattern' => '/^ {1,3}(?=\w)/', 'length' => 2, 'matched' => ' a'];
        yield 'a boundary at each end' => ['pattern' => '/\b-{1,3}\b/', 'length' => 3, 'matched' => 'a-a'];
    }

    /**
     * The character a boundary reads past an end of the match is added
     * where a length is asked for and the engine refuses the sample
     * without it: a sample the engine matches as it was drawn stays that
     * one, with or without a length. An empty branch makes the engine
     * match the letter alone, and the sample is the letter. Oracle: the
     * engine matches the string named, and each sample.
     *
     * @param list<string> $samples
     */
    #[Test]
    #[DataProvider('provideBoundariesTheSampleMatchesWithout')]
    public function test_a_sample_the_engine_matches_as_drawn_holds_no_character_for_a_boundary(string $pattern, string $letter, array $samples): void
    {
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $letter));

        for ($seed = 1; $seed <= 20; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);
            $this->assertContains($sample, $samples, \sprintf('Seed %d.', $seed));
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $sample));

            $this->assertSame($letter, (new SampleGenerator(seed: $seed))->generate($pattern, 1, 1), \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, letter: string, samples: list<string>}>
     */
    public static function provideBoundariesTheSampleMatchesWithout(): iterable
    {
        yield 'no boundary before a letter' => ['pattern' => '/\BA|/', 'letter' => 'A', 'samples' => ['', 'A']];
        yield 'no boundary after a letter' => ['pattern' => '/x\B|/', 'letter' => 'x', 'samples' => ['', 'x']];
    }

    /**
     * A known limit: a lookahead that only some turns of a repeat read
     * adds another count of characters at each draw, and what is taken
     * off the length after a draw that held too many is not what the
     * next draw adds. An exact length is then not found, where a range
     * of two lengths is. Oracle: the engine matches "123", three bytes.
     */
    #[Test]
    public function test_an_exact_length_is_not_found_where_a_lookahead_adds_text_in_some_turns_of_a_repeat(): void
    {
        $pattern = '/^(?:\d(?=\d)|\d$)+$/';
        $this->assertSame(1, preg_match($pattern, '123'));

        for ($seed = 1; $seed <= 10; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern, 3, 4);
            $this->assertContains(\strlen($sample), [3, 4]);
            $this->assertSame(1, preg_match($pattern, $sample), var_export($sample, true));

            try {
                (new SampleGenerator(seed: $seed))->generate($pattern, 3, 3);
                $this->fail('A sample of three bytes was drawn: the limit the documentation of the package names is gone.');
            } catch (SampleGenerationException $exception) {
                $this->assertSame('No sample matching /^(?:\d(?=\d)|\d$)+$/ and holding 3 bytes was found: its matches hold 1 byte or more, and a sample also holds the text its assertions read around a match.', $exception->getMessage());
            }
        }
    }

    /**
     * A known limit: under a length, the text of a lookahead is drawn at
     * its fewest, and the match alone takes what the length has to
     * spare. A match of one length before a lookahead that reads two to
     * five characters so has samples of one length, where the pattern
     * matches four. Oracle: the engine matches "xaaa", four bytes.
     */
    #[Test]
    public function test_a_length_is_not_found_where_only_the_text_of_a_lookahead_could_hold_it(): void
    {
        $pattern = '/^x(?=a{2,5})/';
        $this->assertSame(1, preg_match($pattern, 'xaaa'));

        for ($seed = 1; $seed <= 10; $seed++) {
            $this->assertSame('xaa', (new SampleGenerator(seed: $seed))->generate($pattern, 3, 6));
            // A match that takes what is to spare holds the length.
            $this->assertSame('xxaa', (new SampleGenerator(seed: $seed))->generate('/^x+(?=a{2,5})/', 4, 4));

            try {
                (new SampleGenerator(seed: $seed))->generate($pattern, 4, 4);
                $this->fail('A sample of four bytes was drawn: the limit the documentation of the package names is gone.');
            } catch (SampleGenerationException $exception) {
                $this->assertSame('No sample matching /^x(?=a{2,5})/ and holding 4 bytes was found: its matches hold 1 byte, and a sample also holds the text its assertions read around a match.', $exception->getMessage());
            }
        }
    }

    /**
     * No string of the length exists where the boundary needs a character
     * the length has no room for. Oracle: the engine refuses "a", a word
     * character at the end of the subject being a boundary.
     */
    #[Test]
    public function test_a_boundary_that_needs_a_character_the_length_has_no_room_for_is_refused(): void
    {
        $this->assertSame([0, 1], [preg_match('/^a{1,3}\B/', 'a'), preg_match('/^a{1,3}\B/', 'aa')]);
        $this->assertSame('aa', (new SampleGenerator(seed: 1))->generate('/^a{1,3}\B/', 2, 2));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No sample matching /^a{1,3}\B/ and holding 1 byte was found: its matches hold 1 to 3 bytes, and a sample also holds the text its assertions read around a match.');

        (new SampleGenerator(seed: 1))->generate('/^a{1,3}\B/', 1, 1);
    }

    /**
     * Under "u" a length counts characters and the longest sample is
     * counted in bytes, 1,048,576 of them whatever the unit: a fewest
     * within that number whose characters take more bytes than it is
     * refused before a sample is drawn where the pattern tells, as a
     * fewest past the number is. The pattern tells where its samples
     * hold the characters it writes and no other, none of one byte.
     */
    #[Test]
    public function test_characters_of_several_bytes_reach_the_longest_sample_sooner(): void
    {
        $generator = new SampleGenerator(seed: 1);
        $pattern = '/^(?:\Q'.str_repeat('é', 2048).'\E)+$/u';

        $sample = $generator->generate($pattern, 524288, 524288);
        $this->assertSame(1048576, \strlen($sample));
        $this->assertSame(1, preg_match($pattern, $sample));

        try {
            $generator->generate($pattern, 614400, 614400);
            $this->fail('A sample of 1,228,800 bytes was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('The fewest a sample of '.$pattern.' holds cannot pass the 1048576 bytes of the longest sample drawn: 614400 characters were asked for, 1228800 bytes or more.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
        }
    }

    /**
     * The most characters the longest sample holds are told by the
     * narrowest character the pattern writes: 524,288 of two bytes,
     * 349,525 of three. A fewest past that is refused by each entry
     * before a draw, with the code of a fewest past the longest sample;
     * a near miss is an edit of a sample, which may hold one character
     * fewer. Oracle: the engine matches the string named, whose
     * narrowest character takes the bytes counted.
     */
    #[Test]
    #[DataProvider('provideFewestTheLongestSampleCannotHold')]
    public function test_a_fewest_the_longest_sample_cannot_hold_is_refused_before_a_draw(string $pattern, string $matched, int $width, int $fewest): void
    {
        $this->assertSame(1, preg_match($pattern, $matched));
        $narrowest = \PHP_INT_MAX;
        foreach (mb_str_split($matched, 1, 'UTF-8') as $character) {
            $narrowest = min($narrowest, \strlen($character));
        }
        $this->assertSame($width, $narrowest);
        $bytes = $width * $fewest;
        $this->assertGreaterThan(1048576, $bytes);

        $generator = new SampleGenerator(seed: 1);
        $draws = [
            'sample' => static fn (): string => $generator->generate($pattern, $fewest, $fewest),
            'samples' => static fn (): array => $generator->generateDistinct($pattern, 2, $fewest),
            'near miss' => static fn (): string => $generator->generateNearMiss($pattern, $fewest + 1, $fewest + 1),
            'near misses' => static fn (): array => $generator->generateNearMisses($pattern, 2, $fewest + 1),
        ];
        foreach ($draws as $what => $draw) {
            $nearMiss = str_starts_with($what, 'near miss');

            try {
                $draw();
                $this->fail('A '.$what.' was drawn.');
            } catch (SampleGenerationException $exception) {
                $this->assertSame(\sprintf('The fewest a %s of %s holds cannot pass the 1048576 bytes of the longest sample drawn: %d characters were asked for, %d bytes or more.', $nearMiss ? 'near miss' : 'sample', $pattern, $fewest + ($nearMiss ? 1 : 0), $bytes), $exception->getMessage());
                $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
                $this->assertSame('regex.generate.invalidLength', $exception->errorCode->value);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string, width: int, fewest: int}>
     */
    public static function provideFewestTheLongestSampleCannotHold(): iterable
    {
        yield 'a letter of two bytes' => ['pattern' => '/^é+$/u', 'matched' => 'éé', 'width' => 2, 'fewest' => 524289];
        yield 'a letter of two bytes, far past' => ['pattern' => '/^é+$/u', 'matched' => 'éé', 'width' => 2, 'fewest' => 600000];
        yield 'characters of three bytes and of four' => ['pattern' => '/^(?:中|😀)+$/u', 'matched' => '中😀', 'width' => 3, 'fewest' => 349526];
        yield 'a word of two letters, in a group that is repeated' => ['pattern' => '/^(?<word>éà){2,}$/u', 'matched' => 'éàéà', 'width' => 2, 'fewest' => 524289];
    }

    /**
     * Where the pattern does not tell, the sample that would pass the
     * longest is refused as it is built, and the message names the
     * pattern and the length asked for, as those of a search do: a set, a
     * dot or a letter in either case may give a character of one byte,
     * and bytes are not characters without "u". Oracle: the engine
     * matches two of the character.
     */
    #[Test]
    #[DataProvider('provideLengthsRefusedAsTheSampleIsBuilt')]
    public function test_a_sample_that_would_pass_the_longest_names_the_pattern_and_the_length(string $pattern, int $fewest, string $holding): void
    {
        $this->assertSame(1, preg_match($pattern, 'éé'));

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, $fewest, $fewest);
            $this->fail('A sample was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(\sprintf('No sample matching %s and holding %s was built: it would pass 1048576 bytes.', $pattern, $holding), $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, fewest: int, holding: string}>
     */
    public static function provideLengthsRefusedAsTheSampleIsBuilt(): iterable
    {
        yield 'a letter in either case' => ['pattern' => '/^é+$/iu', 'fewest' => 600000, 'holding' => '600000 characters'];
        yield 'a letter in a group that ignores case' => ['pattern' => '/^(?i:é)+$/u', 'fewest' => 600000, 'holding' => '600000 characters'];
        yield 'a set of one letter' => ['pattern' => '/^[é]+$/u', 'fewest' => 600000, 'holding' => '600000 characters'];
        yield 'a letter written as its code' => ['pattern' => '/^\x{e9}+$/u', 'fewest' => 600000, 'holding' => '600000 characters'];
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
