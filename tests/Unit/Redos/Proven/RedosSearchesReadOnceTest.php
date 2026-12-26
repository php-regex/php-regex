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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the lookarounds of a pattern write is counted once, not for each of
 * them, and what a wide class reads next to a word character is read once,
 * not for each place the attempt gets to it from.
 */
final class RedosSearchesReadOnceTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * @param \Closure(int): string $write the pattern of a size
     */
    #[Test]
    #[DataProvider('providePatternsThatHoldManySearches')]
    public function test_a_search_or_a_class_met_many_times_is_read_once(\Closure $write, int $size, string $subject, int $matches, RedosProof $proof): void
    {
        foreach ([$size, 4 * $size] as $count) {
            $this->assertSame($matches, preg_match(PcreInterpreter::pattern($write($count)), $subject), 'Oracle: the engine answers at once.');
        }

        $analyzer = new RedosAnalyzer();
        $this->assertLinearTime(static function (int $size) use ($analyzer, $write, $proof): void {
            $analysis = $analyzer->analyze($write($size));
            self::assertSame($proof, $analysis->proof, $analysis->headline());
        }, $size, 'The analysis of a pattern that holds as many');
    }

    /**
     * @return iterable<string, array{write: \Closure(int): string, size: int, subject: string, matches: int, proof: RedosProof}>
     */
    public static function providePatternsThatHoldManySearches(): iterable
    {
        yield 'a lookahead in another, copied' => [
            'write' => static fn (int $size): string => '/(?:(?=(?!))){'.$size.'}/',
            'size' => 1_000,
            'subject' => 'a',
            'matches' => 0,
            'proof' => RedosProof::Proven,
        ];
        yield 'a wide class next to a word boundary' => [
            'write' => static fn (int $size): string => '/^(?:'.str_repeat('\b', 20).'a|a)*(?=[^b])b'.str_repeat('[^\p{L&}\p{L}\p{L&}\p{Xan}\x{212A}]*?', $size).'/su',
            'size' => 15,
            'subject' => 'aab!!',
            'matches' => 0,
            'proof' => RedosProof::Heuristic,
        ];
    }
}
