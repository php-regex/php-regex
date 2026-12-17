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
use PHPRegex\Generator\MersenneTwister;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A seeded sample is the same on every PHP the generator runs on: the
 * twister draws what PHP's own Mersenne Twister draws for the seed, without
 * touching the process's mt_rand() state.
 */
final class MersenneTwisterTest extends TestCase
{
    protected function tearDown(): void
    {
        mt_srand();
    }

    #[Test]
    #[DataProvider('provideDraws')]
    public function test_draws_what_mt_rand_draws_for_the_seed(int $seed, int $min, int $max): void
    {
        $twister = new MersenneTwister($seed);
        $drawn = [];
        for ($i = 0; $i < 1500; $i++) {
            $drawn[] = $twister->between($min, $max);
        }

        mt_srand($seed, \MT_RAND_MT19937);
        $expected = [];
        for ($i = 0; $i < 1500; $i++) {
            $expected[] = mt_rand($min, $max);
        }

        $this->assertSame($expected, $drawn);
    }

    /**
     * @return iterable<string, array{seed: int, min: int, max: int}>
     */
    public static function provideDraws(): iterable
    {
        yield 'coin' => ['seed' => 42, 'min' => 0, 'max' => 1];
        yield 'power of two' => ['seed' => 7, 'min' => 0, 'max' => 255];
        yield 'odd range' => ['seed' => 123456, 'min' => 0, 'max' => 9];
        yield 'code points' => ['seed' => 99, 'min' => 0x20, 'max' => 0x10FFFF];
        yield 'negative bounds' => ['seed' => 1, 'min' => -5, 'max' => 5];
        yield 'zero seed' => ['seed' => 0, 'min' => 3, 'max' => 3];
        yield 'negative seed' => ['seed' => -1, 'min' => 0, 'max' => 1000];
        // A number past 32 bits is no integer on a 32-bit PHP.
        if (8 === \PHP_INT_SIZE) {
            yield 'seed past 32 bits' => ['seed' => 0x1_0000_0005, 'min' => 0, 'max' => 1000];
            yield 'full 32-bit range' => ['seed' => 5, 'min' => 0, 'max' => 0xFFFFFFFF];
        }
    }

    /**
     * A PHP whose integers hold 32 bits cannot hold a word of the twister:
     * there, the process's own twister is seeded and drawn instead, which
     * draws the same numbers. The host path is asked for here, on any PHP.
     */
    #[Test]
    #[DataProvider('provideDraws')]
    public function test_the_hosts_twister_draws_what_mt_rand_draws_for_the_seed(int $seed, int $min, int $max): void
    {
        $twister = new MersenneTwister($seed, engine: MersenneTwister::HOST);
        $drawn = [];
        for ($i = 0; $i < 300; $i++) {
            $drawn[] = $twister->between($min, $max);
        }

        mt_srand($seed, \MT_RAND_MT19937);
        $expected = [];
        for ($i = 0; $i < 300; $i++) {
            $expected[] = mt_rand($min, $max);
        }

        $this->assertSame($expected, $drawn);
    }

    /**
     * PHP 8.2's randomizer over its Mt19937 engine draws the same numbers
     * too, from an engine of its own: the path a 32-bit PHP takes when it
     * has one, asked for here on any PHP.
     */
    #[Test]
    #[DataProvider('provideDraws')]
    #[RequiresPhp('>= 8.2.0')]
    public function test_the_randomizers_engine_draws_what_mt_rand_draws_for_the_seed(int $seed, int $min, int $max): void
    {
        $twister = new MersenneTwister($seed, engine: MersenneTwister::RANDOMIZER);
        $drawn = [];
        for ($i = 0; $i < 300; $i++) {
            $drawn[] = $twister->between($min, $max);
        }

        mt_srand($seed, \MT_RAND_MT19937);
        $expected = [];
        for ($i = 0; $i < 300; $i++) {
            $expected[] = mt_rand($min, $max);
        }

        $this->assertSame($expected, $drawn);
    }

    #[Test]
    #[RequiresPhp('>= 8.2.0')]
    public function test_the_randomizers_engine_leaves_the_processes_sequence_alone(): void
    {
        mt_srand(2026, \MT_RAND_MT19937);
        $first = mt_rand(0, 1000);
        mt_srand(2026, \MT_RAND_MT19937);
        $twister = new MersenneTwister(99, engine: MersenneTwister::RANDOMIZER);
        $twister->between(0, 1000);
        $twister->between(0, 1000);

        $this->assertSame($first, mt_rand(0, 1000), 'The process draws its own first number: the randomizer took none of it.');
    }

    #[Test]
    #[RequiresPhp('>= 8.2.0')]
    public function test_the_randomizers_engine_refuses_a_span_past_32_bits_too(): void
    {
        if (\PHP_INT_SIZE < 8) {
            $this->assertLessThan(2 ** 32, (float) \PHP_INT_MAX - (float) \PHP_INT_MIN, 'No two integers of this PHP span past 32 bits: nothing to refuse.');

            return;
        }
        $this->expectException(SampleGenerationException::class);

        (new MersenneTwister(1, engine: MersenneTwister::RANDOMIZER))->between(0, 0x1_0000_0000);
    }

    /**
     * The own engine holds 32-bit words: a PHP whose integers cannot is
     * refused it rather than handed a float where a word should be.
     */
    #[Test]
    public function test_the_own_engine_is_refused_where_an_integer_cannot_hold_a_word(): void
    {
        if (\PHP_INT_SIZE < 8) {
            $this->expectException(\LogicException::class);
        }

        $drawn = (new MersenneTwister(42, engine: MersenneTwister::OWN))->between(0, 1000);

        mt_srand(42, \MT_RAND_MT19937);
        $this->assertSame(mt_rand(0, 1000), $drawn, 'Where an integer holds a word, the own engine draws.');
    }

    #[Test]
    public function test_an_unknown_engine_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        new MersenneTwister(1, engine: 'dice');
    }

    #[Test]
    public function test_the_own_twister_leaves_the_processes_sequence_alone(): void
    {
        // Where an integer cannot hold a word, the own engine is refused
        // before it could draw.
        if (\PHP_INT_SIZE < 8) {
            $this->expectException(\LogicException::class);
        }
        mt_srand(2026, \MT_RAND_MT19937);
        $first = mt_rand(0, 1000);
        mt_srand(2026, \MT_RAND_MT19937);
        $twister = new MersenneTwister(99, engine: MersenneTwister::OWN);
        $twister->between(0, 1000);
        $twister->between(0, 1000);

        $this->assertSame($first, mt_rand(0, 1000), 'The process draws its own first number: the twister took none of it.');
    }

    #[Test]
    public function test_the_hosts_twister_is_the_processes_sequence(): void
    {
        $twister = new MersenneTwister(99, engine: MersenneTwister::HOST);
        $twister->between(0, 1000);
        mt_srand(99, \MT_RAND_MT19937);
        mt_rand(0, 1000);
        $expected = mt_rand(0, 1000);
        mt_srand(99, \MT_RAND_MT19937);
        $twister->between(0, 1000);

        $this->assertSame($expected, mt_rand(0, 1000), 'The host path draws from the process: the process is one draw further.');
    }

    /**
     * The samples never draw among more than 2^32 values (a count, a code
     * point, an alternative): a wider span is refused rather than drawn
     * with a bias.
     */
    #[Test]
    public function test_a_span_past_32_bits_is_refused(): void
    {
        // A number past 32 bits is no integer on a 32-bit PHP: the span
        // cannot be asked for there, and the twister has nothing to refuse.
        if (\PHP_INT_SIZE < 8) {
            $this->assertLessThan(2 ** 32, (float) \PHP_INT_MAX - (float) \PHP_INT_MIN, 'No two integers of this PHP span past 32 bits: nothing to refuse.');

            return;
        }
        $this->expectException(SampleGenerationException::class);

        (new MersenneTwister(1))->between(0, 0x1_0000_0000);
    }

    /**
     * A twister started again draws what its seed draws from the start,
     * past a reload of its words too, and leaves the one it came from
     * where it stood. The host path seeds the process again.
     */
    #[Test]
    #[DataProvider('provideEnginesOfAnyPhp')]
    public function test_a_twister_started_again_draws_its_seed_from_the_start(string $engine): void
    {
        // Where an integer cannot hold a word, the own engine is refused
        // before it could draw.
        if (MersenneTwister::OWN === $engine && \PHP_INT_SIZE < 8) {
            $this->expectException(\LogicException::class);
        }
        $twister = new MersenneTwister(2026, engine: $engine);
        for ($i = 0; $i < 700; $i++) {
            $twister->between(0, 1000);
        }

        $again = $twister->again();
        $drawn = [];
        for ($i = 0; $i < 1300; $i++) {
            $drawn[] = $again->between(0, 1000);
        }

        mt_srand(2026, \MT_RAND_MT19937);
        $expected = [];
        for ($i = 0; $i < 1300; $i++) {
            $expected[] = mt_rand(0, 1000);
        }

        $this->assertNotSame($twister, $again);
        $this->assertSame($expected, $drawn);
        $this->assertSame($expected[0], $again->again()->between(0, 1000), 'Started again once more, it draws the first number again.');
    }

    /**
     * @return iterable<string, array{engine: string}>
     */
    public static function provideEnginesOfAnyPhp(): iterable
    {
        yield 'own' => ['engine' => MersenneTwister::OWN];
        yield 'host' => ['engine' => MersenneTwister::HOST];
    }

    /**
     * The twister it came from goes on from where it stood: the words of
     * its seed are copied, not shared with it.
     */
    #[Test]
    public function test_the_twister_started_again_leaves_the_first_where_it_stood(): void
    {
        // Where an integer cannot hold a word, the own engine is refused
        // before it could draw.
        if (\PHP_INT_SIZE < 8) {
            $this->expectException(\LogicException::class);
        }
        $twister = new MersenneTwister(7, engine: MersenneTwister::OWN);
        $untouched = new MersenneTwister(7, engine: MersenneTwister::OWN);
        $twister->between(0, 1000);
        $untouched->between(0, 1000);

        $again = $twister->again();
        for ($i = 0; $i < 700; $i++) {
            $again->between(0, 1000);
        }

        for ($i = 0; $i < 700; $i++) {
            $this->assertSame($untouched->between(0, 1000), $twister->between(0, 1000));
        }
    }

    #[Test]
    #[RequiresPhp('>= 8.2.0')]
    public function test_the_randomizers_engine_started_again_draws_its_seed_from_the_start(): void
    {
        $twister = new MersenneTwister(2026, engine: MersenneTwister::RANDOMIZER);
        $first = $twister->between(0, 1000);
        $twister->between(0, 1000);

        $this->assertSame($first, $twister->again()->between(0, 1000));
    }

    /**
     * A twister built with no seed has none to start again from: another
     * random one is given.
     */
    #[Test]
    public function test_an_unseeded_twister_started_again_draws_within_the_bounds(): void
    {
        $again = (new MersenneTwister())->again();
        for ($i = 0; $i < 100; $i++) {
            $drawn = $again->between(10, 20);
            $this->assertGreaterThanOrEqual(10, $drawn);
            $this->assertLessThanOrEqual(20, $drawn);
        }
    }

    #[Test]
    public function test_an_unseeded_twister_draws_within_the_bounds(): void
    {
        $twister = new MersenneTwister();
        for ($i = 0; $i < 100; $i++) {
            $drawn = $twister->between(10, 20);
            $this->assertGreaterThanOrEqual(10, $drawn);
            $this->assertLessThanOrEqual(20, $drawn);
        }
    }
}
