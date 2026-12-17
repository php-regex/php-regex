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

use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A seed makes the samples reproducible: given to the constructor, it locks
 * the random source of the instance, and each sample drawn on it starts
 * again from the seed.
 */
final class SampleGeneratorSeedTest extends TestCase
{
    #[Test]
    #[DataProvider('provideSeededPatterns')]
    public function test_two_instances_given_one_seed_draw_one_sample(string $pattern, int $seed): void
    {
        $this->assertSame((new SampleGenerator(seed: $seed))->generate($pattern), (new SampleGenerator(seed: $seed))->generate($pattern));
        $tree = RegexParser::create(['cache' => null])->parse($pattern);
        $this->assertSame($tree->accept(new SampleGenerator(seed: $seed)), $tree->accept(new SampleGenerator(seed: $seed)));
    }

    #[Test]
    #[DataProvider('provideSeededPatterns')]
    public function test_every_sample_on_one_seeded_instance_restarts_from_the_seed(string $pattern, int $seed): void
    {
        $set = new SampleGenerator(seed: $seed);
        $first = $set->generate($pattern);

        $this->assertSame($first, $set->generate($pattern));
        $this->assertSame($first, $set->generate($pattern));

        $tree = RegexParser::create(['cache' => null])->parse($pattern);
        $drawn = $tree->accept($set);
        $this->assertSame($drawn, $tree->accept($set));
    }

    #[Test]
    #[DataProvider('provideSeededPatterns')]
    public function test_a_constructor_seed_restarts_every_sample_too(string $pattern, int $seed): void
    {
        $generator = new SampleGenerator(seed: $seed);
        $first = $generator->generate($pattern);

        $this->assertSame($first, $generator->generate($pattern));
        $this->assertSame(1, preg_match($pattern, $first));
    }

    /**
     * The parser comes first, as every service of the library takes it, then
     * the repetition cap and the seed; generate() takes the pattern, then
     * the lengths a sample may hold.
     */
    #[Test]
    public function test_the_parser_comes_first_then_the_repetition_cap_and_the_seed(): void
    {
        $parameters = (new \ReflectionMethod(SampleGenerator::class, '__construct'))->getParameters();

        $this->assertSame(['parser', 'maxRepetition', 'seed'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $parameters));
        $this->assertNull($parameters[0]->getDefaultValue());
        $this->assertSame(3, $parameters[1]->getDefaultValue());
        $this->assertNull($parameters[2]->getDefaultValue());
        $this->assertSame(['regex', 'minLength', 'maxLength'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), (new \ReflectionMethod(SampleGenerator::class, 'generate'))->getParameters()));
        $this->assertSame((new SampleGenerator(seed: 42))->generate('/[a-z]{5}\d+/'), (new SampleGenerator(RegexParser::create(), 3, 42))->generate('/[a-z]{5}\d+/'));
    }

    /**
     * The seed is the constructor's: an instance draws with one random
     * source all its life.
     */
    #[Test]
    public function test_the_seed_is_set_by_the_constructor_alone(): void
    {
        $class = new \ReflectionClass(SampleGenerator::class);

        $this->assertFalse($class->hasMethod('setSeed'));
        $this->assertFalse($class->hasMethod('resetSeed'));
    }

    /**
     * Another seed is another generator: the one seeded again keeps what
     * the first read of its pattern, and the first keeps its seed.
     */
    #[Test]
    public function test_a_generator_seeded_again_is_another_one_that_keeps_what_was_read(): void
    {
        $parser = RegexParser::create();
        $first = new SampleGenerator($parser, seed: 1);
        $sample = $first->generate('/[a-z]{8}\d+/');
        $asked = array_sum($parser->cacheStats());

        $second = $first->seededWith(2);

        $this->assertNotSame($first, $second);
        $this->assertSame((new SampleGenerator(seed: 2))->generate('/[a-z]{8}\d+/'), $second->generate('/[a-z]{8}\d+/'));
        $this->assertSame($asked, array_sum($parser->cacheStats()), 'The pattern is not read again.');
        $this->assertSame($sample, $first->generate('/[a-z]{8}\d+/'), 'The first keeps its seed.');
        $this->assertSame(1, preg_match('/[a-z]{8}\d+/', $second->generate('/[a-z]{8}\d+/')));
    }

    /**
     * A sample the engine refuses is drawn again, and on a seeded instance
     * each new draw goes on from the last one: "/(?>a|ab)c/" matches "ac"
     * alone, "/(?:(a)|b)\1/" "aa" alone, so a draw that starts with the
     * other branch must not be drawn again.
     */
    #[Test]
    #[DataProvider('provideRetriedPatterns')]
    public function test_a_seeded_instance_draws_a_new_sample_on_each_retry(string $pattern, string $match): void
    {
        $this->assertSame(1, preg_match($pattern, $match));

        for ($seed = 1; $seed <= 40; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame($match, $sample, 'seed '.$seed);
            $this->assertSame($sample, (new SampleGenerator(seed: $seed))->generate($pattern), 'seed '.$seed);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, match: string}>
     */
    public static function provideRetriedPatterns(): iterable
    {
        yield 'an atomic choice' => ['pattern' => '/^(?>a|ab)c$/', 'match' => 'ac'];
        yield 'a reference to a group a branch skips' => ['pattern' => '/^(?:(a)|b)\1$/', 'match' => 'aa'];
    }

    /**
     * @return iterable<string, array{pattern: string, seed: int}>
     */
    public static function provideSeededPatterns(): iterable
    {
        yield 'a code, seed 42' => ['pattern' => '/[A-Z]{3}-\d{4}/', 'seed' => 42];
        yield 'an alternation repeated, seed 1' => ['pattern' => '/(?:a|b|c)+\d*/', 'seed' => 1];
        yield 'an address, seed 7' => ['pattern' => '/\w{2,8}@\w+\.(?:com|org)/', 'seed' => 7];
        yield 'a backreference, seed 3' => ['pattern' => '/(\d{2,5})-\1/', 'seed' => 3];
    }
}
