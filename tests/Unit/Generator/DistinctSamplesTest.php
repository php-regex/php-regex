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

use PHPRegex\Generator\AskedLength;
use PHPRegex\Generator\DistinctStrings;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\LengthPlan;
use PHPRegex\Generator\PreparedPattern;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\SamplesOfAList;
use PHPRegex\Generator\StringKind;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Several samples of one pattern, no two alike, as a data provider asks
 * for them: each one matched by the engine, in the order drawn. A pattern
 * that has fewer matches than asked for says how many were found.
 */
final class DistinctSamplesTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;

    #[Test]
    #[DataProvider('provideCounts')]
    public function test_the_samples_are_as_many_as_asked_and_no_two_alike(string $pattern, int $count): void
    {
        $samples = (new SampleGenerator(seed: 11))->generateDistinct($pattern, $count);

        $this->assertCount($count, $samples);
        $this->assertSame(range(0, $count - 1), array_keys($samples), 'A list.');
        $this->assertCount($count, array_unique($samples));
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample), var_export($sample, true));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, count: int}>
     */
    public static function provideCounts(): iterable
    {
        yield 'one' => ['pattern' => '/^\d{4}$/', 'count' => 1];
        yield 'a data set' => ['pattern' => '/^\d{4}$/', 'count' => 20];
        yield 'every match of a small pattern' => ['pattern' => '/^[a-c]$/', 'count' => 3];
        yield 'every match of two branches' => ['pattern' => '/^(?:yes|no)$/', 'count' => 2];
        yield 'many' => ['pattern' => '/^[a-z]+@[a-z]+\.(?:com|org)$/', 'count' => 200];
        yield 'under u' => ['pattern' => '/^\p{Lu}\p{Ll}{2,6}$/u', 'count' => 25];
    }

    /**
     * Strings that differ by their length alone are all found: optional
     * items drawn each on its own give lengths near the middle, and where a
     * length is asked, the nearest to a bound of it. Oracle: the engine
     * matches a run of "a" of each length named, and those are as many as
     * asked for.
     *
     * @param list<int> $lengths
     */
    #[Test]
    #[DataProvider('providePatternsWhoseMatchesDifferByTheirLength')]
    public function test_the_matches_of_every_length_are_found(string $pattern, array $lengths, int $min = 0, ?int $max = null): void
    {
        foreach ($lengths as $length) {
            $this->assertSame(1, preg_match($pattern, str_repeat('a', $length)));
        }

        for ($seed = 1; $seed <= 5; $seed++) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, \count($lengths), $min, $max);

            $found = array_map(strlen(...), $samples);
            sort($found);
            $this->assertSame($lengths, $found, \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, lengths: list<int>, min?: int, max?: int}>
     */
    public static function providePatternsWhoseMatchesDifferByTheirLength(): iterable
    {
        yield 'a hundred optional items' => ['pattern' => '/^'.str_repeat('a?', 100).'$/', 'lengths' => range(0, 100)];
        yield 'at a fewest near the most they hold' => ['pattern' => '/^'.str_repeat('a?', 250).'$/', 'lengths' => range(247, 250), 'min' => 247];
        yield 'at a most far below' => ['pattern' => '/^'.str_repeat('a?', 250).'$/', 'lengths' => range(0, 5), 'min' => 0, 'max' => 5];
        yield 'items of three characters' => ['pattern' => '/^'.str_repeat('(?:aaa)?', 30).'$/', 'lengths' => range(0, 90, 3)];
    }

    /**
     * A short sample of a long pattern costs what reading the pattern does,
     * and a draw that brings nothing new counts for that: the search ends
     * after fewer of them, however many samples were asked for. Oracle: the
     * six runs of "a" of that most are the samples there are.
     */
    #[Test]
    public function test_the_draws_of_a_long_pattern_end_the_search_sooner(): void
    {
        $pattern = '/^'.str_repeat('a?', 300).'$/';
        for ($length = 0; $length <= 5; $length++) {
            $this->assertSame(1, preg_match($pattern, str_repeat('a', $length)));
        }

        try {
            (new SampleGenerator(seed: 1))->generateDistinct($pattern, 5000, 0, 5);
            $this->fail('That many samples were drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(\sprintf('Only 6 different samples matching %s were found, 5000 were asked for: the last 1024 draws, each of a pattern of 604 bytes, brought nothing new.', $pattern), $exception->getMessage());
        }
    }

    /**
     * However long the pattern, the search is not ended by the draws after
     * which a list is drawn wider: "[^a]" gives "b" until then, and any
     * character it holds from then on. Oracle: the engine matches the
     * samples.
     */
    #[Test]
    #[DataProvider('provideBodiesDrawnWider')]
    public function test_a_list_of_a_very_long_pattern_is_drawn_wider_before_the_search_ends(string $body): void
    {
        $pattern = '/(?#'.str_repeat('x', 60000).')'.$body.'/';
        for ($seed = 1; $seed <= 5; $seed++) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, 5);

            foreach ($samples as $sample) {
                $this->assertSame(1, preg_match($pattern, $sample), var_export($sample, true));
            }
            $this->assertCount(5, array_unique($samples), \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * @return iterable<string, array{body: string}>
     */
    public static function provideBodiesDrawnWider(): iterable
    {
        yield 'a character but one' => ['body' => '^[^a]$'];
        yield 'two of them' => ['body' => '^[^a]{2}$'];
    }

    /**
     * How long a pattern is says nothing of how often it gives each of its
     * strings: "y" and the empty string come once in three draws here, each
     * of the others once in seventy-eight. Oracle: the engine matches the
     * twenty-eight strings.
     */
    #[Test]
    public function test_a_string_seldom_drawn_from_a_long_pattern_is_found(): void
    {
        $pattern = '/^(?:x[a-z]|y)?$(?#'.str_repeat('x', 2500).')/';
        $strings = ['', 'y', ...array_map(static fn (string $letter): string => 'x'.$letter, range('a', 'z'))];
        foreach ($strings as $string) {
            $this->assertSame(1, preg_match($pattern, $string));
        }
        sort($strings);

        foreach ([20, 1, 2, 3, 4, 5] as $seed) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, 28);

            sort($samples);
            $this->assertSame($strings, $samples, \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * A list draws near a length until the samples found hold what the
     * longest may, of four bytes a character: forty samples of a million
     * characters each would take a minute and more. The draws are counted
     * here, the same two samples given again and again, so that the list
     * stalls.
     */
    #[Test]
    #[DataProvider('provideBytesOfTheSamplesFound')]
    public function test_a_list_draws_near_a_length_until_its_samples_hold_what_the_longest_may(int $longer, bool $drawn): void
    {
        $this->assertSame(1, preg_match('/^a*$/', str_repeat('a', $longer)), 'Oracle.');
        $pattern = new PreparedPattern(RegexParser::create(['cache' => null])->parse('/^a*$/'));
        $found = new DistinctStrings('/^a*$/', 40, StringKind::Sample);
        $mosts = [];
        $samples = new SamplesOfAList(
            $pattern,
            new LengthPlan($pattern),
            $found,
            AskedLength::of($pattern, 0, 1048576),
            false,
            static function (?AskedLength $length) use (&$mosts, $longer): string {
                $mosts[] = $length?->most;

                return str_repeat('a', $longer - \count($mosts) % 2);
            },
            static fn (int $fewest, int $most): int => $most,
        );

        $found->draw($samples->next(...));

        $this->assertSame(2 * $longer - 1, $found->bytes(), 'Two samples, one a byte longer.');
        $this->assertSame($drawn, \in_array(1024, $mosts, true));
    }

    /**
     * @return iterable<string, array{longer: int, drawn: bool}>
     */
    public static function provideBytesOfTheSamplesFound(): iterable
    {
        yield 'short samples' => ['longer' => 1000, 'drawn' => true];
        yield 'a byte less than the longest sample' => ['longer' => 2_097_152, 'drawn' => true];
        yield 'a byte more' => ['longer' => 2_097_153, 'drawn' => false];
    }

    /**
     * What a long pattern has is still found whole: the search goes on for
     * eight times the draws its samples took.
     */
    #[Test]
    public function test_every_branch_of_a_long_pattern_is_found(): void
    {
        $words = array_map(static fn (int $word): string => 'word'.$word, range(1000, 1299));
        $pattern = '/^(?:'.implode('|', $words).')$/';
        foreach ($words as $word) {
            $this->assertSame(1, preg_match($pattern, $word), 'Oracle: '.$word);
        }

        for ($seed = 1; $seed <= 3; $seed++) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, 300);

            sort($samples);
            $this->assertSame($words, $samples, \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * The first is the sample generate() draws for the seed, and the
     * others go on from it: the same seed draws the same list.
     */
    #[Test]
    public function test_a_seed_draws_the_same_list(): void
    {
        $generator = new SampleGenerator(seed: 5);
        $samples = $generator->generateDistinct('/^[a-z]{3}-\d{2}$/', 10);

        $this->assertSame($samples, $generator->generateDistinct('/^[a-z]{3}-\d{2}$/', 10));
        $this->assertSame($samples, (new SampleGenerator(seed: 5))->generateDistinct('/^[a-z]{3}-\d{2}$/', 10));
        $this->assertSame($samples[0], (new SampleGenerator(seed: 5))->generate('/^[a-z]{3}-\d{2}$/'));
        $this->assertSame(\array_slice($samples, 0, 4), (new SampleGenerator(seed: 5))->generateDistinct('/^[a-z]{3}-\d{2}$/', 4), 'A shorter list is the start of a longer one.');
        $this->assertNotSame($samples, (new SampleGenerator(seed: 6))->generateDistinct('/^[a-z]{3}-\d{2}$/', 10));
    }

    #[Test]
    public function test_the_samples_hold_the_length_asked_for(): void
    {
        $samples = (new SampleGenerator(seed: 2))->generateDistinct('/^\w+$/', 12, minLength: 8, maxLength: 9);

        $this->assertCount(12, array_unique($samples));
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match('/^\w+$/', $sample));
            $this->assertContains(\strlen($sample), [8, 9]);
        }
    }

    /**
     * Oracle: "/^[a-c]$/" matches "a", "b" and "c" and no fourth string.
     */
    #[Test]
    public function test_fewer_matches_than_asked_for_says_how_many_were_found(): void
    {
        $this->assertSame([1, 1, 1, 0], [preg_match('/^[a-c]$/', 'a'), preg_match('/^[a-c]$/', 'b'), preg_match('/^[a-c]$/', 'c'), preg_match('/^[a-c]$/', 'd')]);

        try {
            (new SampleGenerator(seed: 1))->generateDistinct('/^[a-c]$/', 20);
            $this->fail('Twenty samples were drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('Only 3 different samples matching /^[a-c]$/ were found, 20 were asked for.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
            $this->assertSame('regex.generate.tooFew', $exception->errorCode->value);
        }

        // No text is added around a match to tell two samples apart.
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 3 different samples matching /a|b|c/ were found, 5 were asked for.');

        (new SampleGenerator(seed: 1))->generateDistinct('/a|b|c/', 5);
    }

    /**
     * Nothing says the most a repeat with no end holds: it is drawn as
     * generate() draws it, to three turns past its fewest, and a length
     * asked for is what gives the longer ones.
     */
    #[Test]
    public function test_a_list_with_no_most_holds_the_lengths_generate_draws(): void
    {
        $generator = new SampleGenerator(seed: 2);
        $longer = $generator->generateDistinct('/^a*$/', 40, 0, 39);
        foreach ($longer as $sample) {
            $this->assertSame(1, preg_match('/^a*$/', $sample), 'Oracle: '.$sample);
        }
        sort($longer);

        $this->assertSame(array_map(static fn (int $length): string => str_repeat('a', $length), range(0, 39)), $longer);

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('{^Only 4 different samples matching /\^a\*\$/ were found, 40 were asked for\.$}');
        $generator->generateDistinct('/^a*$/', 40);
    }

    #[Test]
    public function test_a_single_sample_found_is_told_in_the_singular(): void
    {
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 1 sample matching /^abc$/ was found, 2 were asked for.');

        (new SampleGenerator(seed: 1))->generateDistinct('/^abc$/', 2);
    }

    /**
     * The search is bounded twice: thirty-two draws for each sample asked
     * for, and no more.
     */
    #[Test]
    public function test_the_search_stops_after_thirty_two_draws_a_sample(): void
    {
        // Ten thousand matches, of which three hundred are asked for: found
        // long before the bound. Two matches, of which three are asked for:
        // the bound ends the search.
        $this->assertCount(300, (new SampleGenerator(seed: 3))->generateDistinct('/^\d{4}$/', 300));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 2 different samples matching /^(?:yes|no)$/ were found, 3 were asked for.');

        (new SampleGenerator(seed: 3))->generateDistinct('/^(?:yes|no)$/', 3);
    }

    /**
     * The other bound holds whatever the count: the search ends once draw
     * after draw brings nothing new, a number of draws that does not grow
     * with the count asked for. Oracle: "/^\d$/" matches the ten digits,
     * and each of them before a line break, which no sample holds.
     */
    #[Test]
    public function test_too_few_is_told_whatever_the_count(): void
    {
        $this->assertSame([1, 0], [preg_match('/^\d$/', '7'), preg_match('/^\d$/', '77')]);

        foreach ([20000, 1 << 40, \PHP_INT_MAX] as $count) {
            try {
                (new SampleGenerator(seed: 1))->generateDistinct('/^\d$/', $count);
                $this->fail('That many samples were drawn.');
            } catch (SampleGenerationException $exception) {
                $this->assertSame(\sprintf('Only 10 different samples matching /^\d$/ were found, %d were asked for.', $count), $exception->getMessage());
                $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
            }
        }
    }

    /**
     * A list of long samples that cannot be completed ends by what its
     * draws held, whatever the count asked for: once the draws in a row
     * that brought nothing new held 524,288 bytes, half of what the
     * longest sample holds. Thirty-two draws for each sample asked for
     * were 320 samples of 50,000 bytes for a count of ten, and 9,600 for
     * a count of three hundred. Oracle: each pattern matches the strings
     * named, and no other of their length.
     *
     * @param list<array{0: string, 1: string, 2: int}> $matched a start, a letter and how many times it follows
     */
    #[Test]
    #[DataProvider('provideLongListsThatCannotBeCompleted')]
    public function test_a_list_of_long_samples_ends_by_the_bytes_its_draws_held(string $pattern, int $count, int $min, ?int $max, array $matched, string $expected): void
    {
        foreach ($matched as [$start, $letter, $turns]) {
            $this->assertSame(1, preg_match($pattern, $start.str_repeat($letter, $turns)));
            $this->assertSame(0, preg_match($pattern, $start.str_repeat($letter, $turns - 1).'d'));
        }

        try {
            (new SampleGenerator(seed: 1))->generateDistinct($pattern, $count, $min, $max);
            $this->fail('More samples were drawn than the pattern matches.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame($expected, $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, count: int, min: int, max: int|null, matched: list<array{0: string, 1: string, 2: int}>, expected: string}>
     */
    public static function provideLongListsThatCannotBeCompleted(): iterable
    {
        foreach ([10, 40, 300] as $count) {
            yield \sprintf('one sample of 50,000 bytes, %d asked for', $count) => [
                'pattern' => '/^a+$/',
                'count' => $count,
                'min' => 50000,
                'max' => 50000,
                'matched' => [['', 'a', 50000]],
                'expected' => \sprintf('Only 1 sample matching /^a+$/ was found, %d were asked for: the last 11 draws, 550000 bytes in all, brought nothing new.', $count),
            ];
        }

        yield 'one sample of 60,000 bytes, a thousand asked for' => [
            'pattern' => '/^a{60000}$/',
            'count' => 1000,
            'min' => 0,
            'max' => null,
            'matched' => [['', 'a', 60000]],
            'expected' => 'Only 1 sample matching /^a{60000}$/ was found, 1000 were asked for: the last 9 draws, 540000 bytes in all, brought nothing new.',
        ];
        yield 'two samples of 20,001 bytes, ten asked for' => [
            'pattern' => '/^[ab]c{20000}$/',
            'count' => 10,
            'min' => 0,
            'max' => null,
            'matched' => [['a', 'c', 20000], ['b', 'c', 20000]],
            'expected' => 'Only 2 different samples matching /^[ab]c{20000}$/ were found, 10 were asked for: the last 27 draws, 540027 bytes in all, brought nothing new.',
        ];
        yield 'one sample of a million bytes, ten asked for' => [
            'pattern' => '/^a+$/',
            'count' => 10,
            'min' => 1000000,
            'max' => 1000000,
            'matched' => [['', 'a', 1000000]],
            'expected' => 'Only 1 sample matching /^a+$/ was found, 10 were asked for: the last draw, 1000000 bytes, brought nothing new.',
        ];
    }

    /**
     * A list of long samples that can be completed is: the bytes that end
     * a search are those of the draws that bring nothing new, in a row.
     */
    #[Test]
    public function test_a_list_of_long_samples_is_completed_where_the_pattern_has_them(): void
    {
        $pattern = '/^[ab]c{20000}$/';
        foreach ([1, 2, 3] as $seed) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, 2);

            $this->assertCount(2, array_unique($samples), \sprintf('Seed %d.', $seed));
            foreach ($samples as $sample) {
                $this->assertSame(1, preg_match($pattern, $sample));
            }
        }

        // Three samples of 300,000 bytes, no two alike: no draw brings nothing new.
        $pattern = '/^(?:[a-z]{30000}){10}$/';
        $samples = (new SampleGenerator(seed: 1))->generateDistinct($pattern, 3);
        $this->assertCount(3, array_unique($samples));
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample));
        }
    }

    /**
     * A list that asks for every long sample a pattern has finds them:
     * the last is met after many met before, and the draws that bring
     * nothing new may hold eight times the bytes of the samples found,
     * where the draws had something to choose. Two draws of 300,001
     * bytes ended a list of two that had found one, three times in
     * twenty seeds.
     * Oracle: the engine matches each string of the list, and refuses
     * the one named.
     *
     * @param list<int>    $seeds
     * @param list<string> $starts
     */
    #[Test]
    #[DataProvider('provideListsOfEveryLongSample')]
    public function test_a_list_of_every_long_sample_a_pattern_has_is_completed(string $pattern, array $seeds, array $starts, int $tail, string $refused): void
    {
        $expected = array_map(static fn (string $start): string => $start.str_repeat('c', $tail), $starts);
        foreach ($expected as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample));
        }
        $this->assertSame(0, preg_match($pattern, $refused.str_repeat('c', $tail)));

        foreach ($seeds as $seed) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, \count($expected));

            sort($samples);
            $this->assertSame($expected, $samples, \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, seeds: list<int>, starts: list<string>, tail: int, refused: string}>
     */
    public static function provideListsOfEveryLongSample(): iterable
    {
        yield 'the two of a set' => ['pattern' => '/^[ab](?:c{50000}){6}$/', 'seeds' => [9, 13, 17], 'starts' => ['a', 'b'], 'tail' => 300000, 'refused' => 'c'];
        yield 'the three of an alternation' => ['pattern' => '/^(?:x|y|z)(?:c{50000}){4}$/', 'seeds' => [2, 8, 15], 'starts' => ['x', 'y', 'z'], 'tail' => 200000, 'refused' => 'w'];
        yield 'the ten digits' => ['pattern' => '/^\d(?:c{50000}){2}$/', 'seeds' => [1, 3], 'starts' => ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], 'tail' => 100000, 'refused' => 'a'];
    }

    /**
     * A list of long samples draws wider before its bytes end it: eight
     * draws in a row that bring nothing new make a list draw wider, and
     * fewer of them do where they held 65,536 bytes, their share of the
     * bytes that end a search. A letter in either case under "i" is drawn
     * in one case until then, and six draws of 100,001 bytes held the
     * bytes that end the search. Oracle: the engine matches both strings.
     */
    #[Test]
    public function test_a_list_of_long_samples_draws_wider_before_its_bytes_end_it(): void
    {
        $pattern = '/^(?i:a)(?:c{50000}){2}$/';
        $tail = str_repeat('c', 100000);
        $this->assertSame([1, 1, 0], [preg_match($pattern, 'a'.$tail), preg_match($pattern, 'A'.$tail), preg_match($pattern, 'b'.$tail)]);

        foreach ([1, 2, 3] as $seed) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, 2);

            sort($samples);
            $this->assertSame(['A'.$tail, 'a'.$tail], $samples, \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * The draws in a row that bring nothing new may hold eight times the
     * bytes of the samples found, where that is more than 524,288 and
     * the draws had something to choose: the last samples of a list are
     * met after many that were met before, and twenty of the twenty-six
     * a pattern has were not all found while six draws of 100,001 bytes
     * ended the search. A search for nothing new so costs no more than
     * eight times what was found did. Oracle: the engine matches each
     * sample, a letter and the 100,000 "c".
     */
    #[Test]
    public function test_a_list_of_long_samples_may_bring_nothing_new_for_the_bytes_it_found(): void
    {
        $pattern = '/^[a-z](?:c{50000}){2}$/';

        $samples = (new SampleGenerator(seed: 1))->generateDistinct($pattern, 20);

        $this->assertCount(20, array_unique($samples));
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample));
            $this->assertSame(100001, \strlen($sample));
        }

        // Asked for more than a pattern has, a list ends once those draws held eight times what the three found do.
        $this->assertSame([1, 0], [preg_match('/^[a-c](?:c{50000}){2}$/', 'c'.str_repeat('c', 100000)), preg_match('/^[a-c](?:c{50000}){2}$/', 'd'.str_repeat('c', 100000))]);

        try {
            (new SampleGenerator(seed: 1))->generateDistinct('/^[a-c](?:c{50000}){2}$/', 4);
            $this->fail('More samples were drawn than the pattern matches.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('Only 3 different samples matching /^[a-c](?:c{50000}){2}$/ were found, 4 were asked for: the last 24 draws, 2400024 bytes in all, brought nothing new.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
        }
    }

    /**
     * The search does not end before every match of a pattern is drawn,
     * where they are as many as asked for: the last of them is drawn
     * after hundreds of draws that bring nothing new.
     */
    #[Test]
    #[DataProvider('provideEveryMatch')]
    public function test_every_match_of_a_pattern_is_found(string $pattern, int $count): void
    {
        foreach ([1, 2, 3] as $seed) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, $count);

            $this->assertCount($count, array_unique($samples), \sprintf('Seed %d.', $seed));
            foreach ($samples as $sample) {
                $this->assertSame(1, preg_match($pattern, $sample), var_export($sample, true));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, count: int}>
     */
    public static function provideEveryMatch(): iterable
    {
        yield 'a hundred lengths' => ['pattern' => '/^a{1,100}$/', 'count' => 100];
        yield 'two letters' => ['pattern' => '/^[a-z]{2}$/', 'count' => 676];
    }

    /**
     * A list that stalls draws wider: a class gives any of its members, a
     * letter either case under "i", an alternation each of its branches as
     * often as the others. The first entry stays the sample generate()
     * draws for the seed, and the engine matches every entry. Each row
     * asks for fewer strings than the pattern matches, of which the draws
     * of generate() reach fewer than asked.
     */
    #[Test]
    #[DataProvider('provideListsThatStall')]
    public function test_a_list_that_stalls_draws_wider(string $pattern, int $count): void
    {
        $this->requiresCompile($pattern);

        for ($seed = 1; $seed <= 30; $seed++) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, $count);

            $this->assertCount($count, array_unique($samples), \sprintf('Seed %d.', $seed));
            $this->assertSame($samples[0], (new SampleGenerator(seed: $seed))->generate($pattern), \sprintf('Seed %d.', $seed));
            foreach ($samples as $sample) {
                $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d drew %s.', $seed, var_export($sample, true)));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, count: int}>
     */
    public static function provideListsThatStall(): iterable
    {
        yield 'a negated class' => ['pattern' => '/^[^a]$/', 'count' => 2];
        yield 'a word character' => ['pattern' => '/^\w$/', 'count' => 5];
        yield 'a dot' => ['pattern' => '/^.$/', 'count' => 8];
        yield 'a white space' => ['pattern' => '/^\s$/', 'count' => 4];
        yield 'a letter under i' => ['pattern' => '/^a$/i', 'count' => 2];
        yield 'two words under i' => ['pattern' => '/^(?:yes|no)$/i', 'count' => 3];
        yield 'a class under i' => ['pattern' => '/^[a-c]$/i', 'count' => 6];
        yield 'a negated class, repeated' => ['pattern' => '/^[^,]+$/', 'count' => 5];
        yield 'a property' => ['pattern' => '/^\p{L}$/u', 'count' => 9];
        yield 'a named class' => ['pattern' => '/^[[:alpha:]]$/', 'count' => 9];
        yield 'branches in branches' => ['pattern' => '/^(?:a|(?:b|(?:c|(?:d|(?:e|(?:f|(?:g|h)))))))$/', 'count' => 8];
        yield 'a negated class of types' => ['pattern' => '#[^\w.-]#', 'count' => 5];
        yield 'a negated class of a type and characters' => ['pattern' => '{^[^,\s@]+$}', 'count' => 5];
        yield 'what is no word character' => ['pattern' => '/\W/', 'count' => 5];
        yield 'a word under i' => ['pattern' => '{^required\b}i', 'count' => 5];
        yield 'a grapheme cluster' => ['pattern' => '/^\X$/u', 'count' => 5];
        yield 'an extended class' => ['pattern' => '/^(?[ [a-f] - [c] ])$/', 'count' => 5];
    }

    /**
     * A list draws as generate() does again once its wider draws, and those
     * near a length, were refused a few times: "[^a]" gives "b" alone there,
     * the one character this pattern takes, and any other drawn wider.
     */
    #[Test]
    public function test_a_list_whose_wider_draws_are_refused_is_completed_without_them(): void
    {
        $pattern = '/^(?!.*[^b])[^a]{4,9}$/';
        $this->assertSame([0, 1, 1, 0, 0], array_map(static fn (string $subject): int|false => preg_match($pattern, $subject), ['bbb', 'bbbb', 'bbbbbbbbb', 'bbbbbbbbbb', 'bbbbc']));

        $samples = (new SampleGenerator(seed: 1))->generateDistinct($pattern, 6);
        sort($samples);

        $this->assertSame(['bbbb', 'bbbbb', 'bbbbbb', 'bbbbbbb', 'bbbbbbbb', 'bbbbbbbbb'], $samples);

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('{^Only 6 different samples matching .+ were found, 7 were asked for\.$}');
        (new SampleGenerator(seed: 1))->generateDistinct($pattern, 7);
    }

    /**
     * A lookbehind that asks for nothing at the start of a sample may be
     * given text all the same: a list drawn wider holds the samples with it.
     *
     * @param list<string> $expected every sample there is, in the order of their bytes
     */
    #[Test]
    #[DataProvider('provideOptionalLookbehinds')]
    public function test_the_samples_with_the_text_of_an_optional_lookbehind_are_found(string $pattern, array $expected): void
    {
        $this->requiresCompile($pattern);
        foreach ($expected as $subject) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject), json_encode($subject, \JSON_THROW_ON_ERROR));
        }

        $samples = (new SampleGenerator(seed: 1))->generateDistinct($pattern, \count($expected));
        sort($samples);

        $this->assertSame($expected, $samples);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: list<string>}>
     */
    public static function provideOptionalLookbehinds(): iterable
    {
        yield 'a class' => ['pattern' => '/(?<=[ab]?)c/', 'expected' => ['ac', 'bc', 'c']];
        yield 'possessive, which takes the match where it is empty' => ['pattern' => '/(?<=[ab]?+)a/', 'expected' => ['aa', 'ba']];
        yield 'a branch of nothing' => ['pattern' => '/(?<=x|yy|)z/', 'expected' => ['xz', 'yyz', 'z']];
        yield 'at the start alone' => ['pattern' => '/^(?<=x{0,20})[ab]/', 'expected' => ['a', 'b']];
    }

    /**
     * A possessive repeat takes the character after the lookbehind too,
     * unless it holds its most: two characters stand before the match.
     */
    #[Test]
    public function test_a_lookbehind_that_takes_the_match_where_it_is_short_has_a_sample(): void
    {
        $pattern = '/(?s)(?<=.{0,2}+)x/';
        $this->requiresCompile($pattern);
        $this->assertSame([0, 0, 1], array_map(static fn (string $subject): int|false => preg_match(PcreInterpreter::pattern($pattern), $subject), ['x', 'ax', 'aax']));

        foreach (range(1, 20) as $seed) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), (new SampleGenerator(seed: $seed))->generate($pattern)));
        }
    }

    /**
     * A class that holds the control character the generator delimits
     * its questions to the engine with is asked as any other, the
     * character written as its escape: the list holds every member, and
     * asked for one more, the message counts the four.
     */
    #[Test]
    public function test_a_class_that_holds_a_control_character_gives_each_of_its_members(): void
    {
        $pattern = "/^[\x01a-c]$/";

        for ($seed = 1; $seed <= 10; $seed++) {
            $samples = (new SampleGenerator(seed: $seed))->generateDistinct($pattern, 4);

            sort($samples);
            $this->assertSame(["\x01", 'a', 'b', 'c'], $samples, \sprintf('Seed %d.', $seed));
        }
        $this->assertSame([1, 0], [preg_match($pattern, "\x01"), preg_match($pattern, 'd')]);

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 4 different samples matching '.$pattern.' were found, 5 were asked for.');
        (new SampleGenerator(seed: 1))->generateDistinct($pattern, 5);
    }

    /**
     * A list that stalled says what was found, as before: wider draws add
     * no text around a match, and none the pattern does not match.
     * Oracle: "/^[a-c]$/i" matches the three letters in either case, and
     * no seventh string.
     */
    #[Test]
    public function test_a_list_drawn_wider_holds_what_the_pattern_matches(): void
    {
        $this->assertSame([1, 1, 0], [preg_match('/^[a-c]$/i', 'B'), preg_match('/^[a-c]$/i', 'c'), preg_match('/^[a-c]$/i', 'd')]);

        try {
            (new SampleGenerator(seed: 1))->generateDistinct('/^[a-c]$/i', 7);
            $this->fail('Seven samples were drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('Only 6 different samples matching /^[a-c]$/i were found, 7 were asked for.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
        }

        $longer = (new SampleGenerator(seed: 2))->generateDistinct('/^[^,]+$/', 40);
        $this->assertSame(\array_slice($longer, 0, 12), (new SampleGenerator(seed: 2))->generateDistinct('/^[^,]+$/', 12), 'A shorter list is the start of a longer one.');
        $this->assertSame($longer, (new SampleGenerator(seed: 2))->generateDistinct('/^[^,]+$/', 40), 'A seed draws the same list.');
    }

    /**
     * How long the samples are drawn once a list stalls comes from those
     * found, not from how many are asked for: a shorter list is the start of
     * a longer one there too. A run of one letter has one sample a length,
     * and a list longer than the first lengths it is drawn at finds others,
     * as one with few samples among those lengths does.
     */
    #[Test]
    #[DataProvider('providePatternsOfManyLengths')]
    public function test_the_lengths_of_a_list_do_not_depend_on_how_many_are_asked_for(string $pattern, int $fewest, int $most, int $longest): void
    {
        $longer = (new SampleGenerator(seed: 1))->generateDistinct($pattern, $longest, $fewest, $most);
        $this->assertCount($longest, array_unique($longer));
        foreach ($longer as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample));
            $this->assertGreaterThanOrEqual($fewest, mb_strlen($sample, 'UTF-8'));
            $this->assertLessThanOrEqual($most, mb_strlen($sample, 'UTF-8'));
        }

        foreach (array_filter([5, 40, 41], static fn (int $count): bool => $count < $longest) as $count) {
            $this->assertSame(\array_slice($longer, 0, $count), (new SampleGenerator(seed: 1))->generateDistinct($pattern, $count, $fewest, $most), $count.' samples.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, fewest: int, most: int, longest: int}>
     */
    public static function providePatternsOfManyLengths(): iterable
    {
        yield 'a run of one letter' => ['pattern' => '/^a*$/', 'fewest' => 0, 'most' => 1_000_000, 'longest' => 60];
        yield 'a run of two letters' => ['pattern' => '/^[ab]*$/', 'fewest' => 0, 'most' => 1_000_000, 'longest' => 60];
        yield 'a long run' => ['pattern' => '/^a{5000,}$/', 'fewest' => 0, 'most' => 1_000_000, 'longest' => 60];
        yield 'more samples than the first lengths' => ['pattern' => '/^a*$/', 'fewest' => 0, 'most' => 1_000_000, 'longest' => 1100];
        yield 'thirty-five letters a turn' => ['pattern' => '/^(?:'.str_repeat('foobar,', 5).')*$/', 'fewest' => 0, 'most' => 5000, 'longest' => 50];
        yield 'a turn longer than the first lengths' => ['pattern' => '/^(?:a{2000})*$/', 'fewest' => 0, 'most' => 100_000, 'longest' => 10];
        yield 'nothing, then a gap longer than the first lengths' => ['pattern' => '/^(?:a{2000}b*)?$/', 'fewest' => 0, 'most' => 3000, 'longest' => 41];
        yield 'characters of three bytes' => ['pattern' => '/^\x{20AC}+$/u', 'fewest' => 3000, 'most' => 4000, 'longest' => 130];
    }

    /**
     * No sample is asked for with a count of none; a negative count is
     * the caller's mistake, as a negative length is.
     */
    #[Test]
    public function test_the_count_is_none_or_more(): void
    {
        $this->assertSame([], (new SampleGenerator())->generateDistinct('/a+/', 0));

        try {
            (new SampleGenerator())->generateDistinct('/a+/', -4);
            $this->fail('A negative count was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('The count of samples of /a+/ cannot be negative: -4 was asked for.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateInvalidCount, $exception->errorCode);
            $this->assertSame('regex.generate.invalidCount', $exception->errorCode->value);
        }
    }

    /**
     * The pattern and the bounds are judged as generate() judges them,
     * whatever the count.
     */
    #[Test]
    public function test_the_pattern_and_the_bounds_are_judged_first(): void
    {
        try {
            (new SampleGenerator())->generateDistinct('/a+/', 0, minLength: 4, maxLength: 2);
            $this->fail('Wrong bounds were taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
        }

        try {
            (new SampleGenerator())->generateDistinct('/^abc$/', 3, minLength: 9);
            $this->fail('A length no match has was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringContainsString('its matches hold 3 bytes', $exception->getMessage());
        }

        // Of two arguments at fault, the first is told.
        try {
            (new SampleGenerator())->generateDistinct('/(/', -1, minLength: -1);
            $this->fail('A negative count was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidCount, $exception->errorCode);
        }

        $this->expectException(ParserException::class);

        (new SampleGenerator())->generateDistinct('/(/', 0);
    }
}
