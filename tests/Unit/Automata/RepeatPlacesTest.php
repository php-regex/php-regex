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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Transform\RepeatPlaces;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A repeat of a pattern is found again in its rewrite where both write alike
 * what stands before it: only then does the JIT reach the two the same way
 * (see JitEarlyFail).
 */
final class RepeatPlacesTest extends TestCase
{
    /**
     * @param string $subject one both match
     * @param bool   $found   whether the last repeat of the one is that of the other
     */
    #[Test]
    #[DataProvider('provideRewrites')]
    public function test_a_repeat_is_found_again_where_all_before_it_is_written_alike(string $pattern, string $rewrite, string $subject, bool $found): void
    {
        // Oracle: the engine finds the same text with both.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject, $written));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($rewrite), $subject, $rewritten));
        $this->assertSame($written[0], $rewritten[0]);

        $this->assertSame($found, self::lastRepeat($pattern) === self::lastRepeat($rewrite));
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, found: bool}>
     */
    public static function provideRewrites(): iterable
    {
        yield 'brackets taken out before it' => ['pattern' => '/x(?:ab)c\d+/', 'rewrite' => '/xabc\d+/', 'subject' => 'xabc1', 'found' => true];
        yield 'brackets taken out after it' => ['pattern' => '/x\d+(?:ab)/', 'rewrite' => '/x\d+ab/', 'subject' => 'x1ab', 'found' => true];
        yield 'a class written as a type' => ['pattern' => '/(?:19|1)[0-9]+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '19199', 'found' => true];
        yield 'a class of one character' => ['pattern' => '/[a]b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'found' => true];
        yield 'an escaped character' => ['pattern' => '/\x61b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'found' => true];
        yield 'a character past ASCII in brackets' => ['pattern' => '/(?:é)b+/u', 'rewrite' => '/éb+/u', 'subject' => 'éb', 'found' => true];
        yield 'bytes that make no character' => ['pattern' => "/(?:\xE9\xE8)b+/", 'rewrite' => "/\xE9\xE8b+/", 'subject' => "\xE9\xE8b", 'found' => true];
        yield 'a count of one' => ['pattern' => '/a{1}b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'found' => true];
        yield 'a comment' => ['pattern' => '/a(?#c)b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'found' => true];
        yield 'an alternative taken out before it' => ['pattern' => '/a|a|b+/', 'rewrite' => '/a|b+/', 'subject' => 'b', 'found' => false];
        yield 'an alternative taken out after it' => ['pattern' => '/b+|a|a/', 'rewrite' => '/b+|a/', 'subject' => 'b', 'found' => false];
        yield 'an alternative another repeat stands in' => ['pattern' => '/ab+|b+/', 'rewrite' => '/b+|ab/', 'subject' => 'b', 'found' => false];
        yield 'a capture taken out' => ['pattern' => '/(a)b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'found' => false];
        yield 'an item taken out before it' => ['pattern' => '/ax{0}b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'found' => false];
        yield 'a character past ASCII written otherwise' => ['pattern' => '/\x{E9}b+/u', 'rewrite' => '/éb+/u', 'subject' => 'éb', 'found' => false];
        yield 'another count' => ['pattern' => '/ab{1,2}/', 'rewrite' => '/ab{1,3}/', 'subject' => 'ab', 'found' => false];
        yield 'a repeat made possessive' => ['pattern' => '/ab+c/', 'rewrite' => '/ab++c/', 'subject' => 'abc', 'found' => false];
        yield 'another item repeated' => ['pattern' => '/a[bc]+/', 'rewrite' => '/a[bcd]+/', 'subject' => 'abc', 'found' => false];
    }

    /**
     * What tells how a repeat is misread is part of its mark, and one that
     * is not named has none.
     */
    #[Test]
    public function test_a_mark_holds_what_tells_the_repeat_apart(): void
    {
        // Oracle: the engine compiles the pattern.
        $this->assertSame(1, preg_match('/a+b+/', 'ab'));

        $tree = RegexParser::create(['cache' => null])->parse('/a+b+/');
        [$first, $second] = array_map(spl_object_id(...), NodeFinder::findInstanceOf($tree, QuantifierNode::class));

        $this->assertSame([], RepeatPlaces::of($tree, [], ''));
        $this->assertCount(2, RepeatPlaces::of($tree, [$first => 'x', $second => 'x'], ''));
        $this->assertSame([], array_intersect_key(RepeatPlaces::of($tree, [$second => 'x'], ''), RepeatPlaces::of($tree, [$second => 'y'], '')));
    }

    /**
     * @return array<string, true>
     */
    private static function lastRepeat(string $pattern): array
    {
        $tree = RegexParser::create(['cache' => null])->parse($pattern);
        $repeats = NodeFinder::findInstanceOf($tree, QuantifierNode::class);

        return RepeatPlaces::of($tree, [spl_object_id($repeats[\count($repeats) - 1]) => ''], '');
    }
}
