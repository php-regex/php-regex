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
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A sample or a near miss asked for a fewest and no most is searched in a
 * time of the order of one asked for a most, as one asked for no length
 * is: the strings checked past the first draws, and every draw with text
 * around it, are given a share of the backtrack limit spread over the
 * starts of the string.
 */
final class SampleWithAFewestTest extends TestCase
{
    use PcreGates;

    /**
     * A pattern built by a fuzzer, of nested possessive repeats, a
     * reference in the group it names and a condition, which the engine
     * searches long. Asked for five characters or more, the sample took
     * 6.0 s to refuse at seed 2, 5.6 s at seed 4 and 50.3 s at seed 5, the
     * near miss 3.9 s at seed 6 and 36.6 s at seed 3; either is now refused
     * in a few tenths of a second at most, as one asked for five to eight
     * characters is in a few hundredths. The sample is refused as one the
     * engine gave up on, the near miss as no sample one edit away was found.
     */
    private const SLOW_TO_REFUSE = '/(?>[a-zA-Z]{1,40}((?=a-{2}?a_{1,40}?)+\s\Za|\g1{1,40}?|(?(1)aa++\ba|[^a]{3,5}\B)*+\g1(?<!a|bc)){2,}?)/ixuU';

    #[Test]
    #[DataProvider('provideSlowRefusals')]
    public function test_a_refusal_with_a_fewest_costs_what_one_under_a_most_costs(string $what, int $seed): void
    {
        // The engine reads the pattern, and refuses a short subject of the
        // letters it starts with without an error.
        $this->requiresCompile(self::SLOW_TO_REFUSE);
        $this->assertSame(0, preg_match(self::SLOW_TO_REFUSE, str_repeat('ab', 50)));
        $this->assertSame(\PREG_NO_ERROR, preg_last_error());

        $generator = new SampleGenerator(seed: $seed);
        $refusal = static function (?int $maxLength) use ($generator, $what): string {
            try {
                return 'Given: '.('sample' === $what ? $generator->generate(self::SLOW_TO_REFUSE, 5, $maxLength) : $generator->generateNearMiss(self::SLOW_TO_REFUSE, 5, $maxLength));
            } catch (SampleGenerationException $exception) {
                return $exception->getMessage();
            }
        };

        $this->assertMatchesRegularExpression('sample' === $what
            ? '/^'.preg_quote('No sample matching '.self::SLOW_TO_REFUSE.' was found: the engine gave up checking ', '/').'[1-8] of the samples \(Backtrack limit exhausted\)\.$/'
            : '/^'.preg_quote('No near miss of '.self::SLOW_TO_REFUSE.' holding 5 characters or more was found: it is one edit away from a sample, and no sample holding 4 characters or more was found.', '/').'$/', $refusal(null));

        $seconds = CpuClock::leastInTurn([
            'most' => static function () use ($refusal): void {
                $refusal(8);
            },
            'fewest' => static function () use ($refusal): void {
                $refusal(null);
            },
        ]);

        $this->assertLessThan(40 * $seconds['most'], $seconds['fewest'], \sprintf('%.3f s for a refusal of five to eight characters, %.3f s for one of five or more', $seconds['most'], $seconds['fewest']));
    }

    /**
     * @return iterable<string, array{what: string, seed: int}>
     */
    public static function provideSlowRefusals(): iterable
    {
        yield 'a sample' => ['what' => 'sample', 'seed' => 2];
        yield 'a sample, at another seed' => ['what' => 'sample', 'seed' => 4];
        yield 'a near miss' => ['what' => 'near miss', 'seed' => 6];
    }
}
