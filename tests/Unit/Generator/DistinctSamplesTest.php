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
use PHPRegex\Parser\Exception\ParserException;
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
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
        }

        // No text is added around a match to tell two samples apart.
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 3 different samples matching /a|b|c/ were found, 5 were asked for.');

        (new SampleGenerator(seed: 1))->generateDistinct('/a|b|c/', 5);
    }

    #[Test]
    public function test_a_single_sample_found_is_told_in_the_singular(): void
    {
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 1 sample matching /^abc$/ was found, 2 were asked for.');

        (new SampleGenerator(seed: 1))->generateDistinct('/^abc$/', 2);
    }

    /**
     * The search is bounded: thirty-two draws for each sample asked for,
     * and no more.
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

    #[Test]
    public function test_no_sample_is_asked_for_with_a_count_that_is_not_positive(): void
    {
        $this->assertSame([], (new SampleGenerator())->generateDistinct('/a+/', 0));
        $this->assertSame([], (new SampleGenerator())->generateDistinct('/a+/', -4));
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

        $this->expectException(ParserException::class);

        (new SampleGenerator())->generateDistinct('/(/', 0);
    }
}
