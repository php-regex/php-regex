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
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\RegexParser;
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
        yield 'a class of properties of none' => ['pattern' => '/[\P{Any}\P{Any}]*x/u'];
        yield 'a repeat of one' => ['pattern' => '/(?:[^\s\S]+)?x/'];
        yield 'a repeat of one, counted' => ['pattern' => '/(?:a[^\s\S]{2})?x/'];
        yield 'a property of none, counted' => ['pattern' => '/(?:\P{Any}{2})?x/u'];
        yield 'branches that each need one' => ['pattern' => '/(?:[^\s\S]|\d[^\d\D])*x/'];
        yield 'branches of a reset that each need one' => ['pattern' => '/(?|a([^\s\S])|b(*FAIL))?x/'];
        yield 'a verb that fails' => ['pattern' => '/(?:a(*F))?x/'];
        yield 'a lookahead that fails, after a letter' => ['pattern' => '/(?:a(?!))?x/'];
        yield 'a lookahead that fails, before a letter' => ['pattern' => '/(?:(?!)a)?x/'];
        yield 'a lookbehind that fails' => ['pattern' => '/(?:a(?<!))?x/'];
        yield 'a lookahead of what fails' => ['pattern' => '/(?:a(?=b(?!)))?x/'];
        yield 'a call of a group that needs one' => ['pattern' => '/(?(DEFINE)([^\s\S]))(?1)?x/'];
        yield 'calls of groups that call one another' => ['pattern' => '/(?(DEFINE)(a(?2)?(?3))(b(?1)?)(c(?2)(?1)[^\s\S]))(?:(?1)|(?1))?x/'];
    }

    /**
     * A branch, a turn or a call that may match has the item drawn: each
     * of the texts below is given.
     */
    #[Test]
    #[DataProvider('patternsOfMore')]
    public function test_an_optional_item_that_may_match_is_drawn(string $pattern, string $more): void
    {
        $this->assertSame(1, preg_match($pattern, $more, $matches));
        $this->assertSame($more, $matches[0], 'Oracle: the match is the whole text.');

        $samples = [];
        for ($seed = 1; $seed <= 40; $seed++) {
            $samples[] = (new SampleGenerator(seed: $seed))->generate($pattern);
        }

        $this->assertContains($more, $samples);
    }

    /**
     * @return iterable<string, array{pattern: string, more: string}>
     */
    public static function patternsOfMore(): iterable
    {
        yield 'one branch that needs a character no set holds' => ['pattern' => '/(?:b|a[^\s\S])?x/', 'more' => 'bx'];
        yield 'an item left out inside it' => ['pattern' => '/(?:b[^\s\S]*)?x/', 'more' => 'bx'];
        yield 'an item repeated no time inside it' => ['pattern' => '/(?:b(?:a(?!)){0})?x/', 'more' => 'bx'];
        // A letter past the first 256: beside "\P{Any}", the JIT of PCRE2
        // 10.44 finds none of those before it.
        yield 'a class of a property of none and a letter' => ['pattern' => '/[\P{Any}\x{100}]?x/u', 'more' => "\u{100}x"];
        yield 'a lookahead that refuses a letter' => ['pattern' => '/(?:b(?!b))?x/', 'more' => 'bx'];
        yield 'a call of a group that calls itself' => ['pattern' => '/(?(DEFINE)(b(?1)?))(?1)?x/', 'more' => 'bx'];
    }

    /**
     * A call visited with no pattern around it names no group: it is not
     * told to match nothing, and is refused once a turn is drawn.
     */
    #[Test]
    public function test_an_optional_call_visited_on_its_own_is_refused(): void
    {
        $call = RegexParser::create()->parse('/([^\s\S])(?1){0,3}/')->pattern->getChildren()[1];
        $this->assertInstanceOf(QuantifierNode::class, $call);

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Sample generation for subroutines is not supported.');
        for ($seed = 1; $seed <= 20; $seed++) {
            $this->assertSame('', $call->accept(new SampleGenerator(seed: $seed)));
        }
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
