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

namespace PHPRegex\Tests\Unit\NodeVisitor;

use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TestCaseGeneratorEdgeCasesTest extends TestCase
{
    #[Test]
    public function test_visit_assertion_returns_empty_cases(): void
    {
        $visitor = new TestCaseGenerator();
        $cases = (new AssertionNode('A', 0, 0))->accept($visitor);

        $this->assertSame([''], $cases['matching']);
        $this->assertSame([''], $cases['non_matching']);
    }

    #[Test]
    public function test_visit_char_class_empty_parts_returns_non_matching(): void
    {
        $visitor = new TestCaseGenerator();
        $emptyAlt = new AlternationNode([], 0, 0);
        $class = new CharClassNode($emptyAlt, false, 0, 0);

        $cases = $class->accept($visitor);

        $this->assertSame([], $cases['matching']);
        $this->assertSame(['a'], $cases['non_matching']);
    }

    #[Test]
    public function test_visit_range_with_non_literal_bounds_returns_defaults(): void
    {
        $visitor = new TestCaseGenerator();
        $range = new RangeNode(new CharTypeNode('d', 0, 0), new LiteralNode('z', 0, 0), 0, 0);

        $cases = $range->accept($visitor);

        $this->assertSame(['a'], $cases['matching']);
        $this->assertSame(['!'], $cases['non_matching']);
    }

    /**
     * A range that ends past ASCII is left by the character after its last
     * one, not by the first byte of that one and one more: "\xC4" alone is no
     * character, and ord() takes one byte from PHP 8.5 on.
     */
    #[Test]
    #[DataProvider('provideRanges')]
    public function test_visit_range_gives_the_character_after_the_last_one(string $pattern, string $last, string $after): void
    {
        $this->assertSame(1, preg_match($pattern, $last), 'Oracle: the range ends there.');
        $this->assertSame(0, preg_match($pattern, $after), 'Oracle: and holds no other.');

        $ranges = NodeFinder::findInstanceOf(RegexParser::create()->parse($pattern), RangeNode::class);
        $this->assertCount(1, $ranges);

        $this->assertSame([$after], $ranges[0]->accept(new TestCaseGenerator())['non_matching']);
    }

    /**
     * @return iterable<string, array{pattern: string, last: string, after: string}>
     */
    public static function provideRanges(): iterable
    {
        yield 'letters' => ['pattern' => '/[a-c]/', 'last' => 'c', 'after' => 'd'];
        yield 'a letter to a character of two bytes' => ['pattern' => '/[a-é]/u', 'last' => 'é', 'after' => 'ê'];
        yield 'characters of two bytes' => ['pattern' => '/[à-é]x?/u', 'last' => 'é', 'after' => 'ê'];
        yield 'to the last character of two bytes' => ['pattern' => "/[é-\u{7FF}]/u", 'last' => "\u{7FF}", 'after' => "\u{800}"];
        yield 'to the last one before the surrogates, which are no characters' => ['pattern' => "/[é-\u{D7FF}]/u", 'last' => "\u{D7FF}", 'after' => '!'];
        yield 'to the last character there is' => ['pattern' => "/[é-\u{10FFFF}]/u", 'last' => "\u{10FFFF}", 'after' => '!'];
        yield 'bytes' => ['pattern' => "/[a-\xC3]/", 'last' => "\xC3", 'after' => "\xC4"];
    }

    #[Test]
    public function test_quantifier_with_max_adds_non_matching_sample(): void
    {
        $visitor = new TestCaseGenerator();
        $node = new QuantifierNode(new LiteralNode('a', 0, 0), '{1,2}', QuantifierType::Greedy, 0, 0);

        $cases = $node->accept($visitor);

        $this->assertContains('aaa', $cases['non_matching']);
    }

    #[Test]
    public function test_parse_quantifier_range_variants(): void
    {
        $visitor = new TestCaseGenerator();
        $method = (new \ReflectionClass($visitor))->getMethod('parseQuantifierRange');

        $this->assertSame([0, null], $method->invoke($visitor, new QuantifierNode(new LiteralNode('a', 0, 1), '*', QuantifierType::Greedy, 0, 1)));
        $this->assertSame([1, null], $method->invoke($visitor, new QuantifierNode(new LiteralNode('a', 0, 1), '+', QuantifierType::Greedy, 0, 1)));
        $this->assertSame([0, 1], $method->invoke($visitor, new QuantifierNode(new LiteralNode('a', 0, 1), '?', QuantifierType::Greedy, 0, 1)));
        $this->assertSame([2, null], $method->invoke($visitor, new QuantifierNode(new LiteralNode('a', 0, 1), '{2,}', QuantifierType::Greedy, 0, 1)));
        $this->assertSame([2, 3], $method->invoke($visitor, new QuantifierNode(new LiteralNode('a', 0, 1), '{2,3}', QuantifierType::Greedy, 0, 1)));
        $this->assertSame([2, 2], $method->invoke($visitor, new QuantifierNode(new LiteralNode('a', 0, 1), '{2}', QuantifierType::Greedy, 0, 1)));
    }

    #[Test]
    public function test_generate_for_char_type_variants(): void
    {
        $visitor = new TestCaseGenerator();
        $method = (new \ReflectionClass($visitor))->getMethod('generateForCharType');

        $this->assertSame('a', $method->invoke($visitor, 'S'));
        $this->assertSame('a', $method->invoke($visitor, 'w'));
        $this->assertSame('!', $method->invoke($visitor, 'W'));
        $this->assertSame(' ', $method->invoke($visitor, 'h'));
        $this->assertSame('a', $method->invoke($visitor, 'H'));
        $this->assertSame("\n", $method->invoke($visitor, 'v'));
        $this->assertSame('a', $method->invoke($visitor, 'V'));
        $this->assertSame("\r\n", $method->invoke($visitor, 'R'));
    }
}
