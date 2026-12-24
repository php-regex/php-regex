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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A sample is the match and the text an assertion reads around it. An
 * optional item no text matches, as a set that holds no character, takes no
 * turn: a character drawn for it would stand outside the match.
 */
final class SampleOfWhatMatchesNothingTest extends TestCase
{
    #[Test]
    #[DataProvider('patterns')]
    public function test_an_optional_item_that_matches_nothing_adds_no_text(string $pattern): void
    {
        for ($seed = 1; $seed <= 20; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample, $matches), 'Oracle: '.$pattern.' matches '.$sample.'.');
            $this->assertSame($matches[0], $sample, 'The match is the whole sample.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function patterns(): iterable
    {
        yield 'a class of no character, repeated' => ['pattern' => '/[^\p{Any}]*+x/u'];
        yield 'a class that says so twice' => ['pattern' => '/[^\p{Any}\x34\p{Any}]*cat/u'];
        yield 'a class of bytes, up to three' => ['pattern' => '/[^\D\d]{0,3}x/'];
        yield 'a property of none' => ['pattern' => '/\P{Any}?x/u'];
        yield 'a group of a class of no character' => ['pattern' => '/([^\s\S])?x/'];
        yield 'a sequence that needs one' => ['pattern' => '/(?:a[^\s\S]b)*x/'];
    }

    #[Test]
    public function test_no_turn_of_it_makes_up_a_length(): void
    {
        $this->assertSame(1, preg_match('/[^\s\S]*x/', 'xxx', $matches), 'Oracle: the match is one character long.');
        $this->assertSame('x', $matches[0]);

        $this->expectException(SampleGenerationException::class);
        (new SampleGenerator(seed: 1))->generate('/[^\s\S]*x/', 3);
    }
}
