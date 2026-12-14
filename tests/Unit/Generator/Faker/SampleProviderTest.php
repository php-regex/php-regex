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

namespace PHPRegex\Tests\Unit\Generator\Faker;

use Faker\Factory;
use Faker\Generator;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\Faker\SampleProvider;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Faker provider gives the strings a pattern matches, and the near
 * misses it refuses, as formatters: drawn from Faker's own random source,
 * so a seeded Faker repeats them, and usable under unique().
 */
final class SampleProviderTest extends TestCase
{
    use PhpUnitForwardCompat;

    /**
     * Faker seeds the random source of the whole process: it is given
     * back to chance for the tests that follow.
     */
    protected function tearDown(): void
    {
        mt_srand();
    }

    #[Test]
    public function test_a_sample_is_a_string_the_pattern_matches(): void
    {
        $faker = self::faker(1);

        foreach (['/^[A-Z]{3}-\d{4}$/', '/^[a-z]+@[a-z]+\.(?:com|org)$/', '/^\p{Lu}\p{Ll}+$/u'] as $pattern) {
            $sample = self::sample($faker, $pattern);

            $this->assertSame(1, preg_match($pattern, $sample), var_export($sample, true));
        }
    }

    #[Test]
    public function test_a_sample_holds_the_length_asked_for(): void
    {
        $faker = self::faker(2);

        $sample = self::sample($faker, '/^\w+$/', 12, 12);
        $between = self::sample($faker, '/^[a-z]+$/', 3, 5);

        $this->assertSame(1, preg_match('/^\w+$/', $sample));
        $this->assertSame(12, \strlen($sample));
        $this->assertSame(1, preg_match('/^[a-z]+$/', $between));
        $this->assertContains(\strlen($between), [3, 4, 5]);
    }

    #[Test]
    public function test_a_near_miss_is_a_string_the_pattern_refuses(): void
    {
        $faker = self::faker(3);

        $nearMiss = self::nearMiss($faker, '/^\d{4}$/');
        $ofALength = self::nearMiss($faker, '/^\d{4}$/', 4, 4);

        $this->assertSame(0, preg_match('/^\d{4}$/', $nearMiss), var_export($nearMiss, true));
        $this->assertSame(0, preg_match('/^\d{4}$/', $ofALength), var_export($ofALength, true));
        $this->assertSame(4, \strlen($ofALength));
    }

    /**
     * The same seed, the same strings: Faker's seed is the only one.
     */
    #[Test]
    public function test_a_seeded_faker_repeats_its_strings(): void
    {
        $draw = static function (int $seed): array {
            $faker = self::faker($seed);

            return [
                self::sample($faker, '/^[a-z]{8}$/'),
                self::sample($faker, '/^[a-z]{8}$/'),
                self::nearMiss($faker, '/^[a-z]{8}$/'),
                self::sample($faker, '/^\d{3}-\d{4}$/', 8, 8),
            ];
        };

        $this->assertSame($draw(7), $draw(7));
        $this->assertNotSame($draw(7), $draw(8));
        $this->assertNotSame($draw(7)[0], $draw(7)[1], 'Two samples in a row are two draws.');

        // Seeded again, the same Faker starts again.
        $faker = self::faker(7);
        $first = self::sample($faker, '/^[a-z]{8}$/');
        $faker->seed(7);
        $this->assertSame($first, self::sample($faker, '/^[a-z]{8}$/'));
    }

    /**
     * A string takes one number of Faker's source, whatever the pattern
     * and the length: what Faker draws after it does not depend on them.
     */
    #[Test]
    public function test_a_string_takes_one_number_of_fakers_source(): void
    {
        $faker = self::faker(11);
        self::sample($faker, '/^\d$/');
        $after = $faker->numberBetween(0, 1000000);

        $faker->seed(11);
        self::sample($faker, '/^[a-z]+@[a-z]+\.(?:com|org)$/', 30, 30);
        $this->assertSame($after, $faker->numberBetween(0, 1000000));

        $faker->seed(11);
        self::nearMiss($faker, '/^(?:yes|no|maybe)$/');
        $this->assertSame($after, $faker->numberBetween(0, 1000000));

        $faker->seed(11);
        $faker->numberBetween(0, 1000000);
        $this->assertSame($after, $faker->numberBetween(0, 1000000), 'One number, as a formatter of Faker takes.');
    }

    /**
     * Oracle: "/^[a-c]\d$/" has thirty matches; twenty of them, no two
     * alike, are drawn under unique().
     */
    #[Test]
    public function test_the_strings_under_unique_are_no_two_alike(): void
    {
        $faker = self::faker(4);

        $samples = [];
        for ($draw = 0; $draw < 20; $draw++) {
            $sample = self::uniqueSample($faker, '/^[a-c]\d$/');
            $this->assertSame(1, preg_match('/^[a-c]\d$/', $sample));
            $samples[] = $sample;
        }

        $this->assertCount(20, array_unique($samples));
    }

    /**
     * A class gives any of its members, not the one generate() draws from
     * it first: a second string under unique() is another one. Oracle:
     * "/^[^a]$/" matches every character but "a".
     */
    #[Test]
    public function test_a_class_gives_another_member_under_unique(): void
    {
        $this->assertSame([1, 1, 0], [preg_match('/^[^a]$/', 'b'), preg_match('/^[^a]$/', '!'), preg_match('/^[^a]$/', 'a')]);

        foreach ([1, 2, 3, 4] as $seed) {
            $faker = self::faker($seed);
            $samples = [];
            for ($draw = 0; $draw < 12; $draw++) {
                $sample = self::uniqueSample($faker, '/^[^a]$/');
                $this->assertSame(1, preg_match('/^[^a]$/', $sample), var_export($sample, true));
                $samples[] = $sample;
            }

            $this->assertCount(12, array_unique($samples));
        }
    }

    /**
     * The provider reads a pattern once: the strings that follow of the
     * same pattern ask its parser nothing.
     */
    #[Test]
    public function test_the_provider_reads_a_pattern_once(): void
    {
        $parser = RegexParser::create();
        $faker = Factory::create();
        $faker->seed(5);
        $faker->addProvider(new SampleProvider($faker, $parser));

        $this->assertSame(1, preg_match('/^[a-z][a-z0-9_]{2,15}$/', self::sample($faker, '/^[a-z][a-z0-9_]{2,15}$/')));
        $asked = array_sum($parser->cacheStats());
        $this->assertGreaterThan(0, $asked);

        for ($draw = 0; $draw < 10; $draw++) {
            $this->assertSame(1, preg_match('/^[a-z][a-z0-9_]{2,15}$/', self::sample($faker, '/^[a-z][a-z0-9_]{2,15}$/')));
            $this->assertSame(0, preg_match('/^[a-z][a-z0-9_]{2,15}$/', self::nearMiss($faker, '/^[a-z][a-z0-9_]{2,15}$/')));
        }

        $this->assertSame($asked, array_sum($parser->cacheStats()));
    }

    /**
     * The provider is an object like any other: its two methods are called
     * on it too, where a call must be typed, and take what Faker drew.
     */
    #[Test]
    public function test_the_provider_is_called_as_an_object_too(): void
    {
        $faker = Factory::create();
        $provider = new SampleProvider($faker);

        $faker->seed(9);
        $sample = $provider->regexSample('/^[A-Z]{3}-\d{4}$/');
        $nearMiss = $provider->regexNearMiss('/^[A-Z]{3}-\d{4}$/', maxLength: 8);
        $faker->addProvider($provider);
        $faker->seed(9);

        $this->assertSame(1, preg_match('/^[A-Z]{3}-\d{4}$/', $sample));
        $this->assertSame(0, preg_match('/^[A-Z]{3}-\d{4}$/', $nearMiss));
        $this->assertLessThanOrEqual(8, \strlen($nearMiss));
        $this->assertSame($sample, self::sample($faker, '/^[A-Z]{3}-\d{4}$/'));
    }

    #[Test]
    public function test_a_pattern_that_does_not_parse_is_the_parsers_to_refuse(): void
    {
        $this->expectException(ParserException::class);

        self::sample(self::faker(1), '/(/');
    }

    #[Test]
    public function test_wrong_bounds_and_a_pattern_with_no_sample_are_the_generators_to_refuse(): void
    {
        $faker = self::faker(1);

        try {
            self::sample($faker, '/a+/', 5, 2);
            $this->fail('Wrong bounds were taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
        }

        $this->assertSame(0, preg_match('/a^b/', 'ab'));
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No sample matching /a^b/ was found');

        self::sample($faker, '/a^b/');
    }

    private static function faker(int $seed): Generator
    {
        $faker = Factory::create();
        $faker->seed($seed);
        $faker->addProvider(new SampleProvider($faker));

        return $faker;
    }

    /**
     * The formatter called by its name on Faker, as its users call it.
     */
    private static function sample(Generator $faker, string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        $sample = $faker->regexSample($regex, $minLength, $maxLength);
        self::assertIsString($sample);

        return $sample;
    }

    private static function nearMiss(Generator $faker, string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        $nearMiss = $faker->regexNearMiss($regex, $minLength, $maxLength);
        self::assertIsString($nearMiss);

        return $nearMiss;
    }

    private static function uniqueSample(Generator $faker, string $regex): string
    {
        $sample = $faker->unique()->regexSample($regex);
        self::assertIsString($sample);

        return $sample;
    }
}
