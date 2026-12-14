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

namespace PHPRegex\Tests\Unit\Parser;

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "[[:<:]]" and "[[:>:]]", exactly, are the start and end of a word: PCRE2
 * reads them as "\b(?=\w)" and "\b(?<=\w)" (pcre2_compile.c, "the ugly
 * syntax"). They were read as a class holding "[:<:" followed by a literal
 * "]", which every analysis then got wrong.
 *
 * A quantifier written after one follows the lookaround of that text, so it
 * repeats the lookaround and the boundary stays: "[[:<:]]*a" is "\b(?=\w)*a",
 * which finds no "a" inside a word.
 */
final class PosixWordBoundaryTest extends TestCase
{
    #[Test]
    public function test_the_start_of_a_word_reads_as_a_boundary_before_a_word_character(): void
    {
        $pattern = Regex::create(['cache' => null])->parse('/[[:<:]]red/')->pattern;

        $this->assertInstanceOf(SequenceNode::class, $pattern);
        $group = $pattern->children[0];
        $this->assertInstanceOf(GroupNode::class, $group);
        $this->assertSame(GroupType::NonCapturing, $group->type);
        $this->assertInstanceOf(SequenceNode::class, $group->child);

        [$boundary, $lookaround] = $group->child->children;
        $this->assertInstanceOf(AssertionNode::class, $boundary);
        $this->assertSame('b', $boundary->value);
        $this->assertInstanceOf(GroupNode::class, $lookaround);
        $this->assertSame(GroupType::LookaheadPositive, $lookaround->type);
        $this->assertInstanceOf(CharTypeNode::class, $lookaround->child);
        $this->assertSame('w', $lookaround->child->value);
    }

    #[Test]
    public function test_the_end_of_a_word_reads_as_a_boundary_after_a_word_character(): void
    {
        $pattern = Regex::create(['cache' => null])->parse('/red[[:>:]]/')->pattern;

        $this->assertInstanceOf(SequenceNode::class, $pattern);
        $group = $pattern->children[3];
        $this->assertInstanceOf(GroupNode::class, $group);
        $this->assertInstanceOf(SequenceNode::class, $group->child);
        $lookaround = $group->child->children[1];
        $this->assertInstanceOf(GroupNode::class, $lookaround);
        $this->assertSame(GroupType::LookbehindPositive, $lookaround->type);
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_analyses_follow_what_php_matches(string $pattern, array $subjects): void
    {
        $regex = Regex::create(['cache' => null]);
        $this->assertTrue($regex->validate($pattern)->isValid, $pattern);

        // Compiled back as written.
        $this->assertSame($pattern, $regex->parse($pattern)->accept(new PatternPrinter()));

        $optimized = $regex->optimize($pattern)->optimized;
        [$min, $max] = $regex->parse($pattern)->accept(new LengthRangeCalculator());
        foreach ($subjects as $subject) {
            preg_match($pattern, $subject, $expected);
            preg_match($optimized, $subject, $actual);
            $this->assertSame($expected, $actual, \sprintf('%s optimized into %s', $pattern, $optimized));

            if ([] !== $expected) {
                $length = str_ends_with($pattern, 'u') ? mb_strlen($expected[0], 'UTF-8') : \strlen($expected[0]);
                $this->assertGreaterThanOrEqual($min, $length);
                $this->assertLessThanOrEqual($max ?? \PHP_INT_MAX, $length);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function providePatterns(): iterable
    {
        yield 'a whole word' => ['pattern' => '/[[:<:]]red[[:>:]]/', 'subjects' => ['little red riding hood', 'bred', 'reds']];
        yield 'repeated start of a word' => ['pattern' => '/[[:<:]]+red/', 'subjects' => ['little red riding hood', 'bred']];
        yield 'counted start of a word' => ['pattern' => '/[[:<:]]{2}red/', 'subjects' => ['a red', 'bred']];
        yield 'in UTF mode' => ['pattern' => '/[[:<:]]été[[:>:]]/u', 'subjects' => ['un été chaud', 'étés']];
    }

    #[Test]
    public function test_a_word_start_leaves_the_literal_prefix_alone(): void
    {
        $set = Regex::create(['cache' => null])->literals('/[[:<:]]red[[:>:]]/')->literalSet;

        $this->assertSame(['red'], $set->prefixes);
    }

    /**
     * The quantifier is on the lookaround, inside the edge, and the boundary
     * before it is repeated by nothing.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideQuantifiedEdges')]
    public function test_a_quantifier_after_an_edge_repeats_its_lookaround(string $pattern, string $quantifier, QuantifierType $type, array $subjects): void
    {
        $edge = self::firstEdge(Regex::create(['cache' => null])->parse($pattern)->pattern);

        $this->assertInstanceOf(GroupNode::class, $edge, $pattern);
        $this->assertInstanceOf(SequenceNode::class, $edge->child);
        $this->assertCount(2, $edge->child->children);
        [$boundary, $repeat] = $edge->child->children;
        $this->assertInstanceOf(AssertionNode::class, $boundary);
        $this->assertSame('b', $boundary->value);
        $this->assertInstanceOf(QuantifierNode::class, $repeat, $pattern);
        $this->assertSame($quantifier, $repeat->quantifier);
        $this->assertSame($type, $repeat->type);
        $this->assertInstanceOf(GroupNode::class, $repeat->node);
        $this->assertSame(str_contains($pattern, '[[:<:]]') ? GroupType::LookaheadPositive : GroupType::LookbehindPositive, $repeat->node->type);
        $this->assertInstanceOf(CharTypeNode::class, $repeat->node->child);
        $this->assertSame('w', $repeat->node->child->value);
    }

    /**
     * What PCRE2 finds with the edge, it finds with the two parts of the
     * edge spelled out, and with the tree written with no memory of the
     * source: the tree says what the engine does.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideQuantifiedEdges')]
    public function test_the_tree_of_a_quantified_edge_matches_what_pcre_matches(string $pattern, string $quantifier, QuantifierType $type, array $subjects): void
    {
        $spelled = str_replace(['[[:<:]]', '[[:>:]]'], ['\b(?=\w)', '\b(?<=\w)'], $pattern);
        $written = Regex::create(['cache' => null])->parse($pattern)->accept(PatternPrinter::normalized());

        $this->assertStringNotContainsString('[[:', $written);
        $this->assertTrue(EngineProbe::compiles($pattern), $pattern);
        $this->assertTrue(EngineProbe::compiles($spelled), $spelled);
        $this->assertTrue(EngineProbe::compiles($written), $written);

        foreach ($subjects as $subject) {
            preg_match($pattern, $subject, $expected, \PREG_OFFSET_CAPTURE);
            preg_match($spelled, $subject, $asSpelled, \PREG_OFFSET_CAPTURE);
            preg_match($written, $subject, $asWritten, \PREG_OFFSET_CAPTURE);

            $this->assertSame($expected, $asSpelled, \sprintf('Oracle: %s spelled %s, on %s.', $pattern, $spelled, json_encode($subject)));
            $this->assertSame($expected, $asWritten, \sprintf('%s read as %s, on %s.', $pattern, $written, json_encode($subject)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, quantifier: string, type: QuantifierType, subjects: list<string>}>
     */
    public static function provideQuantifiedEdges(): iterable
    {
        $forms = [
            '*' => ['*', QuantifierType::Greedy],
            '+' => ['+', QuantifierType::Greedy],
            '?' => ['?', QuantifierType::Greedy],
            '{0}' => ['{0}', QuantifierType::Greedy],
            '{1}' => ['{1}', QuantifierType::Greedy],
            '{2}' => ['{2}', QuantifierType::Greedy],
            '{0,3}' => ['{0,3}', QuantifierType::Greedy],
            '{1,3}' => ['{1,3}', QuantifierType::Greedy],
            '{0,}' => ['{0,}', QuantifierType::Greedy],
            '{2,}' => ['{2,}', QuantifierType::Greedy],
            '*?' => ['*', QuantifierType::Lazy],
            '+?' => ['+', QuantifierType::Lazy],
            '??' => ['?', QuantifierType::Lazy],
            '{0}?' => ['{0}', QuantifierType::Lazy],
            '{0,3}?' => ['{0,3}', QuantifierType::Lazy],
            '*+' => ['*', QuantifierType::Possessive],
            '++' => ['+', QuantifierType::Possessive],
            '?+' => ['?', QuantifierType::Possessive],
            '{0}+' => ['{0}', QuantifierType::Possessive],
            '{2}+' => ['{2}', QuantifierType::Possessive],
            '{0,3}+' => ['{0,3}', QuantifierType::Possessive],
        ];

        // "ba", "_a" and "1a" hold an "a" no word starts with, "ab" and
        // "ab cb" a "b" no word ends before.
        foreach ($forms as $form => [$quantifier, $type]) {
            yield 'the start of a word, '.$form => ['pattern' => '/[[:<:]]'.$form.'a/', 'quantifier' => $quantifier, 'type' => $type, 'subjects' => ['', 'a', 'ba', ' a', 'b a', '_a', '1a', 'ab', "a\n"]];
            yield 'the end of a word, '.$form => ['pattern' => '/[[:>:]]'.$form.'b/', 'quantifier' => $quantifier, 'type' => $type, 'subjects' => ['', 'b', 'ab', 'abc', 'a b', ' b', 'b ', 'ab cb']];
        }

        $greedy = ['quantifier' => '*', 'type' => QuantifierType::Greedy];
        $possessive = ['quantifier' => '*', 'type' => QuantifierType::Possessive];
        $lazy = ['quantifier' => '*', 'type' => QuantifierType::Lazy];
        $starts = ['', 'a', 'ba', ' a', 'b a', '_a', 'ab'];

        // Where the edge stands.
        yield 'after a letter' => ['pattern' => '/b[[:<:]]*a/', ...$greedy, 'subjects' => ['ba', 'b a', 'a', 'bba']];
        yield 'before a space' => ['pattern' => '/a[[:>:]]? b/', 'quantifier' => '?', 'type' => QuantifierType::Greedy, 'subjects' => ['a b', 'ab', 'aa b']];
        yield 'before a letter' => ['pattern' => '/a[[:>:]]*b/', ...$greedy, 'subjects' => ['ab', 'a b', 'aab']];
        yield 'alone' => ['pattern' => '/[[:<:]]*/', ...$greedy, 'subjects' => ['', 'a', ' a', ' ']];
        yield 'in a capturing group' => ['pattern' => '/([[:<:]]*)a/', ...$greedy, 'subjects' => $starts];
        yield 'in a group that does not capture' => ['pattern' => '/(?:[[:<:]]*)a/', ...$greedy, 'subjects' => $starts];
        yield 'in an atomic group' => ['pattern' => '/(?>[[:<:]]*a)/', ...$greedy, 'subjects' => $starts];
        yield 'in an alternative' => ['pattern' => '/x|[[:<:]]*a/', ...$greedy, 'subjects' => [...$starts, 'xa', 'bx']];
        yield 'in the alternative of a group' => ['pattern' => '/(?:x|[[:<:]]*)a/', ...$greedy, 'subjects' => [...$starts, 'xa', 'bxa']];
        yield 'in a lookahead' => ['pattern' => '/(?=[[:<:]]?a)a/', 'quantifier' => '?', 'type' => QuantifierType::Greedy, 'subjects' => $starts];
        yield 'in a lookbehind' => ['pattern' => '/(?<=[[:<:]]*)a/', ...$greedy, 'subjects' => $starts];
        yield 'in a negative lookbehind' => ['pattern' => '/(?<![[:<:]]*a)b/', ...$greedy, 'subjects' => ['b', 'ab', 'aab', ' ab', 'cb']];
        yield 'before the end of a word' => ['pattern' => '/[[:<:]]*a[[:>:]]/', ...$greedy, 'subjects' => ['a', 'ba', 'ab', ' a ', 'b a b']];
        yield 'with a caseless letter' => ['pattern' => '/[[:<:]]*a/i', ...$greedy, 'subjects' => ['A', 'bA', ' A']];
        yield 'in UTF mode' => ['pattern' => '/[[:<:]]*é/u', ...$greedy, 'subjects' => ['é', 'bé', ' é', 'éb']];
        yield 'under another delimiter' => ['pattern' => '#[[:<:]]*a#', ...$greedy, 'subjects' => $starts];

        // What PCRE2 skips between the edge and its quantifier, and between
        // the quantifier and the mark that makes it lazy or possessive.
        yield 'past white space under x' => ['pattern' => '/[[:<:]] *a/x', ...$greedy, 'subjects' => $starts];
        yield 'past a line break under x' => ['pattern' => "/[[:<:]]\n*a/x", ...$greedy, 'subjects' => $starts];
        yield 'past a line comment under x' => ['pattern' => "/[[:<:]] # c\n *a/x", ...$greedy, 'subjects' => $starts];
        yield 'past white space under an inline x' => ['pattern' => '/(?x) [[:<:]] * a/', ...$greedy, 'subjects' => $starts];
        yield 'past a comment' => ['pattern' => '/[[:<:]](?#c)*a/', ...$greedy, 'subjects' => $starts];
        yield 'past two comments' => ['pattern' => '/[[:<:]](?#one)(?#two)*a/', ...$greedy, 'subjects' => $starts];
        yield 'past the end of no quote' => ['pattern' => '/[[:<:]]\E*a/', ...$greedy, 'subjects' => $starts];
        yield 'past an empty quote' => ['pattern' => '/[[:<:]]\Q\E*a/', ...$greedy, 'subjects' => $starts];
        yield 'a possessive mark past white space under x' => ['pattern' => '/[[:<:]]* +a/x', ...$possessive, 'subjects' => $starts];
        yield 'a possessive mark past a comment' => ['pattern' => '/[[:<:]]*(?#c)+a/', ...$possessive, 'subjects' => $starts];
        yield 'a possessive mark past a line comment under x' => ['pattern' => "/[[:<:]]* # c\n +a/x", ...$possessive, 'subjects' => $starts];
        yield 'a possessive mark past the end of no quote' => ['pattern' => '/[[:<:]]*\E+a/', ...$possessive, 'subjects' => $starts];
        yield 'a lazy mark past white space under x' => ['pattern' => '/[[:<:]] * ?a/x', ...$lazy, 'subjects' => $starts];
        yield 'a lazy mark past a comment' => ['pattern' => '/[[:<:]]*(?#c)?a/', ...$lazy, 'subjects' => $starts];
    }

    /**
     * The edge and its quantifier still stand where they were written: the
     * group of the edge from the first "[" to the last character of the
     * quantifier, and what it holds inside it, in order, as with no
     * quantifier. The lookaround ends where the edge does, so the text
     * between its end and the end of the quantifier is the quantifier as
     * written.
     */
    #[Test]
    public function test_a_quantified_edge_keeps_the_offsets_of_what_was_written(): void
    {
        $this->assertEquals(
            new SequenceNode([
                new LiteralNode('x', 0, 1),
                new GroupNode(
                    new SequenceNode([
                        new AssertionNode('b', 2, 2),
                        new QuantifierNode(
                            new GroupNode(new CharTypeNode('w', 3, 7), GroupType::LookbehindPositive, null, null, 2, 8),
                            '{2,3}',
                            QuantifierType::Lazy,
                            2,
                            14,
                        ),
                    ], 2, 14),
                    GroupType::NonCapturing,
                    null,
                    null,
                    1,
                    14,
                ),
                new LiteralNode('y', 14, 15),
            ], 0, 15),
            Regex::create(['cache' => null])->parse('/x[[:>:]]{2,3}?y/')->pattern,
        );
    }

    /**
     * A comment PCRE2 skips on the way to the quantifier follows the edge,
     * as it follows any other item the quantifier after it repeats.
     */
    #[Test]
    public function test_a_comment_before_the_quantifier_follows_the_edge(): void
    {
        $this->assertEquals(
            new SequenceNode([
                new GroupNode(
                    new SequenceNode([
                        new AssertionNode('b', 1, 1),
                        new QuantifierNode(
                            new GroupNode(new CharTypeNode('w', 2, 6), GroupType::LookaheadPositive, null, null, 1, 7),
                            '*',
                            QuantifierType::Possessive,
                            1,
                            14,
                        ),
                    ], 1, 14),
                    GroupType::NonCapturing,
                    null,
                    null,
                    0,
                    14,
                ),
                new CommentNode('c', 7, 12),
                new LiteralNode('a', 14, 15),
            ], 0, 15),
            Regex::create(['cache' => null])->parse('/[[:<:]](?#c)*+a/')->pattern,
        );
    }

    /**
     * An edge no quantifier follows reads as it did, and a quantifier after
     * the group around one repeats the group.
     */
    #[Test]
    public function test_an_edge_no_quantifier_follows_keeps_its_tree(): void
    {
        $regex = Regex::create(['cache' => null]);
        $edge = static fn (int $start): GroupNode => new GroupNode(
            new SequenceNode([
                new AssertionNode('b', $start + 1, $start + 1),
                new GroupNode(new CharTypeNode('w', $start + 2, $start + 6), GroupType::LookaheadPositive, null, null, $start + 1, $start + 6),
            ], $start + 1, $start + 6),
            GroupType::NonCapturing,
            null,
            null,
            $start,
            $start + 7,
        );

        $this->assertEquals(
            new SequenceNode([new LiteralNode('x', 0, 1), $edge(1), new LiteralNode('y', 8, 9)], 0, 9),
            $regex->parse('/x[[:<:]]y/')->pattern,
        );

        $this->assertSame(1, preg_match('/([[:<:]])*a/', 'ba', $found, \PREG_OFFSET_CAPTURE));
        $this->assertSame(1, $found[0][1]);
        $this->assertEquals(
            new SequenceNode([
                new QuantifierNode(new GroupNode($edge(1), GroupType::Capturing, null, null, 0, 9), '*', QuantifierType::Greedy, 0, 10),
                new LiteralNode('a', 10, 11),
            ], 0, 11),
            $regex->parse('/([[:<:]])*a/')->pattern,
        );
    }

    /**
     * Every printer that keeps the source text writes the edge and its
     * quantifier as they were written.
     */
    #[Test]
    #[DataProvider('provideWrittenForms')]
    public function test_a_quantified_edge_is_written_as_it_was(string $pattern, string $written, string $formatted, string $compacted): void
    {
        $regex = Regex::create(['cache' => null]);

        $this->assertSame($written, $regex->parse($pattern)->accept(PatternPrinter::asWritten()));
        $this->assertSame($written, $regex->parse($pattern)->accept(new PatternPrinter()));
        $this->assertSame($formatted, $regex->format($pattern)->pattern);
        $this->assertSame($compacted, $regex->compact($pattern)->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, written: string, formatted: string, compacted: string}>
     */
    public static function provideWrittenForms(): iterable
    {
        foreach (['/[[:<:]]*a/', '/[[:<:]]+a/', '/[[:<:]]{0}a/', '/[[:>:]]{0,3}?b/', '/x[[:>:]]{2,3}?y/', '/[[:<:]]?+a/', '/[[:<:]]*/', '#[[:<:]]*a#', '/[[:<:]]*[[:>:]]?a/'] as $pattern) {
            yield 'kept, '.$pattern => ['pattern' => $pattern, 'written' => $pattern, 'formatted' => $pattern, 'compacted' => $pattern];
        }

        yield 'a comment after the quantifier' => ['pattern' => '/[[:<:]]*(?#c)/', 'written' => '/[[:<:]]*(?#c)/', 'formatted' => '/[[:<:]]*(?#c)/', 'compacted' => '/[[:<:]]*/'];
        yield 'white space before the quantifier' => ['pattern' => '/[[:<:]] *a/x', 'written' => '/[[:<:]]*a/x', 'formatted' => '/[[:<:]] *a/x', 'compacted' => '/[[:<:]]*a/'];
        yield 'white space before the possessive mark' => ['pattern' => '/[[:<:]]* +a/x', 'written' => '/[[:<:]]*+a/x', 'formatted' => '/[[:<:]]* +a/x', 'compacted' => '/[[:<:]]*+a/'];
        yield 'a line comment before the quantifier' => ['pattern' => "/[[:<:]] # c\n *a/x", 'written' => "/[[:<:]]*# c\na/x", 'formatted' => "/\n    [[:<:]]*  # c\n    a\n/x", 'compacted' => '/[[:<:]]*a/'];
        yield 'a comment before the quantifier' => ['pattern' => '/[[:<:]](?#c)*a/', 'written' => '/[[:<:]]*(?#c)a/', 'formatted' => '/[[:<:]](?#c)*a/', 'compacted' => '/[[:<:]]*a/'];
        yield 'a comment before the possessive mark' => ['pattern' => '/[[:<:]]*(?#c)+a/', 'written' => '/[[:<:]]*+(?#c)a/', 'formatted' => '/[[:<:]]*(?#c)+a/', 'compacted' => '/[[:<:]]*+a/'];
        yield 'the end of no quote before the quantifier' => ['pattern' => '/[[:<:]]\E*a/', 'written' => '/[[:<:]]*a/', 'formatted' => '/[[:<:]]\E*a/', 'compacted' => '/[[:<:]]*a/'];
        yield 'a count under x' => ['pattern' => '/[[:<:]] {2} a/x', 'written' => '/[[:<:]]{2} a/x', 'formatted' => '/[[:<:]] {2} a/x', 'compacted' => '/[[:<:]]{2}a/'];
        yield 'in a lookbehind' => ['pattern' => '/(?<=[[:<:]]*)a/', 'written' => '/(?<=[[:<:]]*)a/', 'formatted' => "/\n    (?<=\n        [[:<:]]*\n    )\n    a\n/x", 'compacted' => '/(?<=[[:<:]]*)a/'];
        yield 'in the alternative of a group' => ['pattern' => '/(?:x|[[:<:]]*)a/', 'written' => '/(?:x|[[:<:]]*)a/', 'formatted' => "/\n    (?:\n        x\n      | [[:<:]]*\n    )\n    a\n/x", 'compacted' => '/(?:x|[[:<:]]*)a/'];
    }

    /**
     * The printer writes an edge where the tree still says what the edge
     * says. A tree rewritten since, "\d" where the edge looks for "\w", is
     * printed from its nodes: the source text there would say something
     * else.
     */
    #[Test]
    public function test_a_rewritten_edge_is_printed_from_its_nodes(): void
    {
        $edge = static fn (string $type, ?string $quantifier): RegexNode => new RegexNode(
            new SequenceNode([
                new GroupNode(
                    new SequenceNode([
                        new AssertionNode('b', 1, 1),
                        null === $quantifier
                            ? new GroupNode(new CharTypeNode($type, 2, 6), GroupType::LookaheadPositive, null, null, 1, 6)
                            : new QuantifierNode(new GroupNode(new CharTypeNode($type, 2, 6), GroupType::LookaheadPositive, null, null, 1, 7), $quantifier, QuantifierType::Greedy, 1, 8),
                    ], 1, null === $quantifier ? 6 : 8),
                    GroupType::NonCapturing,
                    null,
                    null,
                    0,
                    null === $quantifier ? 7 : 8,
                ),
                new LiteralNode('a', null === $quantifier ? 7 : 8, null === $quantifier ? 8 : 9),
            ], 0, null === $quantifier ? 8 : 9),
            '',
            '/',
            0,
            null === $quantifier ? 8 : 9,
            '[[:<:]]'.($quantifier ?? '').'a',
        );

        $regex = Regex::create(['cache' => null]);
        $this->assertEquals($regex->parse('/[[:<:]]a/'), $edge('w', null));
        $this->assertEquals($regex->parse('/[[:<:]]*a/'), $edge('w', '*'));

        $this->assertSame('/[[:<:]]a/', $edge('w', null)->accept(PatternPrinter::asWritten()));
        $this->assertSame('/[[:<:]]*a/', $edge('w', '*')->accept(PatternPrinter::asWritten()));
        $this->assertSame('/(?:\b(?=\d))a/', $edge('d', null)->accept(PatternPrinter::asWritten()));
        $this->assertSame('/(?:\b(?=\d)*)a/', $edge('d', '*')->accept(PatternPrinter::asWritten()));
        $this->assertSame('/(?:\b(?=\d)*)a/', $edge('d', '*')->accept(new PatternPrinter()));

        // What the printed text means to PCRE2 is what the rewritten tree
        // says, a digit ahead where "a" follows, which nothing matches, and
        // not the edge.
        $this->assertSame(0, preg_match('/(?:\b(?=\d))a/', 'a'));
        $this->assertSame(1, preg_match('/[[:<:]]a/', 'a'));
    }

    /**
     * PCRE2 takes one quantifier after an edge: a second one, the lone "+"
     * or "?" that makes the first possessive or lazy aside, repeats nothing,
     * and is refused where PCRE2 refuses it.
     */
    #[Test]
    #[DataProvider('provideSecondQuantifiers')]
    public function test_a_second_quantifier_after_an_edge_is_refused_where_pcre_refuses_it(string $pattern): void
    {
        $warning = EngineProbe::warning($pattern);
        $this->assertNotNull($warning, $pattern);
        $this->assertSame(1, preg_match('/quantifier does not follow a repeatable item at offset (\d+)$/', $warning, $refused), $warning);

        $result = Regex::create(['cache' => null])->validate($pattern);
        $this->assertFalse($result->isValid, $pattern);
        $this->assertSame(ErrorCode::QuantifierNothingToRepeat, $result->errorCode);
        $this->assertSame((int) $refused[1], $result->offset, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSecondQuantifiers(): iterable
    {
        foreach (['**', '*{2}', '+*', '+{2}', '?{2}', '{2}*', '{2}{3}', '??+', '*+?', '*??', '{0}+*'] as $quantifiers) {
            yield 'the start of a word, '.$quantifiers => ['pattern' => '/[[:<:]]'.$quantifiers.'a/'];
            yield 'the end of a word, '.$quantifiers => ['pattern' => '/[[:>:]]'.$quantifiers.'b/'];
        }

        yield 'past a comment' => ['pattern' => '/[[:<:]]*(?#c)*a/'];
        yield 'past a comment, after a possessive quantifier' => ['pattern' => '/[[:<:]]*+(?#c)+a/'];
        yield 'past white space under x' => ['pattern' => '/[[:<:]] * *a/x'];
        yield 'past a callout' => ['pattern' => '/[[:<:]](?C1)*a/'];
    }

    /**
     * In a lookbehind PCRE2 takes a repeated start of a word, whose
     * lookahead reads nothing behind, and refuses the end of a word repeated
     * with no upper count, whose lookbehind it cannot bound. The end of a
     * word that may be skipped is a lookbehind of two lengths, which PCRE2
     * takes from 10.43.
     */
    #[Test]
    #[DataProvider('provideEdgesInLookbehinds')]
    public function test_a_quantified_edge_in_a_lookbehind_is_valid_where_pcre_compiles_it(string $pattern, ?string $since): void
    {
        $compiles = EngineProbe::compiles($pattern);
        $this->assertSame(null !== $since && version_compare(explode(' ', \PCRE_VERSION)[0], $since, '>='), $compiles, 'Oracle: '.$pattern);
        $this->assertSame($compiles, Regex::create(['cache' => null])->validate($pattern)->isValid, $pattern);

        foreach (['10.42', '10.44'] as $release) {
            $valid = Regex::create(['cache' => null, 'pcre_version' => $release])->validate($pattern)->isValid;
            $this->assertSame(null !== $since && version_compare($release, $since, '>='), $valid, $pattern.' for PCRE2 '.$release);
        }
    }

    /**
     * Each pattern with the first PCRE2 release that compiles it, null where
     * none does.
     *
     * @return iterable<string, array{pattern: string, since: ?string}>
     */
    public static function provideEdgesInLookbehinds(): iterable
    {
        foreach (['/(?<=[[:<:]]*)a/', '/(?<=[[:<:]]+)a/', '/(?<=[[:<:]]?)a/', '/(?<=[[:<:]]{0})a/', '/(?<=[[:<:]]{2})a/', '/(?<=[[:<:]]{0,3})a/', '/(?<![[:<:]]*a)b/', '/(?<=[[:>:]]{0})b/', '/(?<=[[:>:]]{2})b/'] as $pattern) {
            yield 'compiled, '.$pattern => ['pattern' => $pattern, 'since' => '10.32'];
        }

        foreach (['/(?<=[[:>:]]?)b/', '/(?<=[[:>:]]{0,3})b/', '/(?<=x|[[:>:]]?)b/'] as $pattern) {
            yield 'compiled from 10.43, '.$pattern => ['pattern' => $pattern, 'since' => '10.43'];
        }

        foreach (['/(?<=[[:>:]]*)b/', '/(?<=[[:>:]]+)b/', '/(?<=[[:>:]]*+)b/', '/(?<=[[:>:]]*?)b/', '/(?<=a[[:>:]]*)b/', '/(?<![[:>:]]*)b/'] as $pattern) {
            yield 'refused, '.$pattern => ['pattern' => $pattern, 'since' => null];
        }
    }

    /**
     * A count repeats the lookaround, the boundary before it is compiled
     * once: the pattern is too large where PCRE2 says so, which is where
     * the lookaround repeated that many times is.
     */
    #[Test]
    #[DataProvider('provideLargeCounts')]
    public function test_a_count_after_an_edge_is_too_large_where_pcre_says_so(string $pattern): void
    {
        $warning = EngineProbe::warning($pattern);
        $spelled = str_replace(['[[:<:]]', '[[:>:]]'], ['\b(?=\w)', '\b(?<=\w)'], $pattern);
        $this->assertSame(null === $warning, EngineProbe::compiles($spelled), 'Oracle: '.$pattern.' spelled '.$spelled);

        $result = Regex::create(['cache' => null])->validate($pattern);
        $this->assertSame(null === $warning, $result->isValid, $pattern);

        if (null !== $warning) {
            $this->assertSame(1, preg_match('/regular expression is too large at offset (\d+)$/', $warning, $refused), $warning);
            $this->assertSame(ErrorCode::PatternTooLarge, $result->errorCode);
            $this->assertSame((int) $refused[1], $result->offset, $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLargeCounts(): iterable
    {
        foreach (['{1000}', '{5000}', '{9000}', '{10000}', '{65535}', '{0,65535}', '{65535,}'] as $count) {
            yield 'the start of a word, '.$count => ['pattern' => '/[[:<:]]'.$count.'a/'];
            yield 'the end of a word, '.$count => ['pattern' => '/[[:>:]]'.$count.'a/'];
        }

        yield 'a count of a count' => ['pattern' => '/(?:[[:<:]]{100}){100}a/'];
        yield 'a count of an edge that may be skipped' => ['pattern' => '/(?:[[:<:]]?x){20000}a/'];
    }

    /**
     * In a class the seven characters are no edge: PCRE2 reads a POSIX name
     * it does not know, whatever follows.
     */
    #[Test]
    public function test_in_a_class_an_edge_is_an_unknown_posix_name(): void
    {
        $this->assertStringContainsString('unknown POSIX class name', (string) EngineProbe::warning('/[[[:<:]]*a]/'));

        $result = Regex::create(['cache' => null])->validate('/[[[:<:]]*a]/');
        $this->assertFalse($result->isValid);
        $this->assertSame(ErrorCode::PosixInvalid, $result->errorCode);
    }

    /**
     * The first word edge of a tree: the group that holds "\b", then a
     * lookaround, repeated or not.
     */
    private static function firstEdge(NodeInterface $node): ?GroupNode
    {
        if ($node instanceof GroupNode && GroupType::NonCapturing === $node->type
            && $node->child instanceof SequenceNode && ($node->child->children[0] ?? null) instanceof AssertionNode) {
            return $node;
        }

        foreach ($node->getChildren() as $child) {
            $edge = self::firstEdge($child);
            if (null !== $edge) {
                return $edge;
            }
        }

        return null;
    }
}
