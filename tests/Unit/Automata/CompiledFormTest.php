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

use PHPRegex\Automata\Transform\CompiledForm;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rewrite the engine compiles as it compiles the pattern is read alike by
 * its JIT, whatever that JIT misreads.
 */
final class CompiledFormTest extends TestCase
{
    /**
     * @param string $subject one both match
     */
    #[Test]
    #[DataProvider('provideRewrites')]
    public function test_a_rewrite_has_the_form_of_the_pattern_where_the_engine_compiles_the_two_alike(string $pattern, string $rewrite, string $subject, bool $alike): void
    {
        // Oracle: the engine finds the same text with both.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject, $written));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($rewrite), $subject, $rewritten));
        $this->assertSame($written[0], $rewritten[0]);

        $this->assertSame($alike, self::form($pattern) === self::form($rewrite));
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, alike: bool}>
     */
    public static function provideRewrites(): iterable
    {
        yield 'a class written as a type' => ['pattern' => '/(?:19|1)[0-9]+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '19199', 'alike' => true];
        yield 'a class in another order' => ['pattern' => '/[x_a-c]+/', 'rewrite' => '/[_a-cx]+/', 'subject' => 'ax', 'alike' => true];
        yield 'a class of bytes in another order' => ['pattern' => "/[^x\xE9a]+/", 'rewrite' => "/[^\xE9ax]+/", 'subject' => 'b', 'alike' => true];
        yield 'a class of one character' => ['pattern' => '/[a]b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => true];
        yield 'a class of one character, counted' => ['pattern' => '/x[a]{2,}/', 'rewrite' => '/xa{2,}/', 'subject' => 'xaa', 'alike' => true];
        yield 'an escaped character' => ['pattern' => '/\x61b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => true];
        yield 'an escaped byte' => ['pattern' => "/\xC3\xA9b+/", 'rewrite' => '/\xC3\xA9b+/', 'subject' => "\xC3\xA9b", 'alike' => true];
        yield 'an escape a class needs no longer' => ['pattern' => '/[^\[]+\-/', 'rewrite' => '/[^[]+-/', 'subject' => 'a-', 'alike' => true];
        yield 'a count of one' => ['pattern' => '/a{1}b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => true];
        yield 'a comment' => ['pattern' => '/a(?#c)b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => true];
        yield 'the space x drops' => ['pattern' => '/a b+/x', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => true];
        yield 'a modifier nothing reads' => ['pattern' => '/ab+/m', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => true];
        yield 'a name written another way' => ['pattern' => '/(?P<n>a)b+/', 'rewrite' => '/(?<n>a)b+/', 'subject' => 'ab', 'alike' => true];
        yield 'a reference written another way' => ['pattern' => '/(a)b+\1/', 'rewrite' => '/(a)b+\g{1}/', 'subject' => 'aba', 'alike' => true];
        yield 'a choice of single characters written as a class' => ['pattern' => '/(#|@)b+/', 'rewrite' => '/([#@])b+/', 'subject' => '@b', 'alike' => true];

        yield 'a choice of single characters written as a class, before a prune' => ['pattern' => '/(#|@)b+(*PRUNE)/', 'rewrite' => '/([#@])b+(*PRUNE)/', 'subject' => '@b', 'alike' => false];
        yield 'a choice of single characters written as a class, under UTF' => ['pattern' => '/(#|@)b+/u', 'rewrite' => '/([#@])b+/u', 'subject' => '@b', 'alike' => false];
        yield 'brackets taken out' => ['pattern' => '/x(?:ab)c\d+/', 'rewrite' => '/xabc\d+/', 'subject' => 'xabc1', 'alike' => false];
        yield 'brackets taken out of a repeat' => ['pattern' => '/x(?:a)+/', 'rewrite' => '/xa+/', 'subject' => 'xa', 'alike' => false];
        yield 'a capture taken out' => ['pattern' => '/(a)b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => false];
        yield 'an item repeated no time taken out' => ['pattern' => '/ax{0}b+/', 'rewrite' => '/ab+/', 'subject' => 'ab', 'alike' => false];
        yield 'an alternative taken out' => ['pattern' => '/a|a|b+/', 'rewrite' => '/a|b+/', 'subject' => 'b', 'alike' => false];
        yield 'alternatives in another order' => ['pattern' => '/ab+|b+/', 'rewrite' => '/b+|ab+/', 'subject' => 'b', 'alike' => false];
        yield 'an alternative that ends further on' => ['pattern' => '/(?:a|b)c/', 'rewrite' => '/(?:a|bc)/', 'subject' => 'bc', 'alike' => false];
        yield 'another count' => ['pattern' => '/ab{1,2}/', 'rewrite' => '/ab{1,3}/', 'subject' => 'ab', 'alike' => false];
        yield 'a repeat made possessive' => ['pattern' => '/ab+c/', 'rewrite' => '/ab++c/', 'subject' => 'abc', 'alike' => false];
        yield 'another item repeated' => ['pattern' => '/a[bc]+/', 'rewrite' => '/a[bcd]+/', 'subject' => 'abc', 'alike' => false];
        // PCRE2 counts a type or a character apart, "\d\d" then "\d*", and a
        // class as one item.
        yield 'a counted class written as a type' => ['pattern' => '/a[0-9]{2,}/', 'rewrite' => '/a\d{2,}/', 'subject' => 'a12', 'alike' => false];
        yield 'a character written twice in a class' => ['pattern' => '/x[aa]+/', 'rewrite' => '/x[a]+/', 'subject' => 'xa', 'alike' => false];
        yield 'a letter written twice in a class, caselessly' => ['pattern' => '/x[aa]b+/i', 'rewrite' => '/x[a]b+/i', 'subject' => 'xAb', 'alike' => false];
        yield 'a letter refused twice' => ['pattern' => '/x[^aa]b+/', 'rewrite' => '/x[^a]b+/', 'subject' => 'xbb', 'alike' => false];
        yield 'a letter refused twice, counted' => ['pattern' => '/x[^aa]{2,}/', 'rewrite' => '/x[^a]{2,}/', 'subject' => 'xbb', 'alike' => false];
        yield 'a choice between a letter and itself' => ['pattern' => '/(a|a)b+/', 'rewrite' => '/(a)b+/', 'subject' => 'ab', 'alike' => false];
        // Past ASCII a set holds the first byte of a character only.
        yield 'a character past ASCII written another way' => ['pattern' => '/\x{E9}b+/u', 'rewrite' => '/éb+/u', 'subject' => 'éb', 'alike' => false];
    }

    /**
     * What stands in a group stands in one sequence with what follows it
     * once the group is gone, however the tree was built.
     */
    #[Test]
    public function test_a_sequence_in_a_sequence_is_read_as_one(): void
    {
        // Oracle: the engine compiles the pattern.
        $this->assertSame(1, preg_match('/ab+a/', 'aba'));

        $tree = self::tree('/ab+a/');
        $this->assertInstanceOf(SequenceNode::class, $tree->pattern);
        [$first, $repeat, $last] = $tree->pattern->children;
        $nested = new RegexNode(new SequenceNode([new SequenceNode([$first, $repeat], 0, 0), $last], 0, 0), '', '/', 0, 0);

        $this->assertSame(CompiledForm::of($tree, ''), CompiledForm::of($nested, ''));
    }

    private static function form(string $pattern): string
    {
        return CompiledForm::of(self::tree($pattern), '');
    }

    private static function tree(string $pattern): RegexNode
    {
        return RegexParser::create(['cache' => null])->parse($pattern);
    }
}
