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

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\LanguageServer\Converter\DiagnosticConverter;
use PHPRegex\LanguageServer\Converter\PatternSpan;
use PHPRegex\LanguageServer\Converter\PositionConverter;
use PHPRegex\LanguageServer\Document\RegexOccurrence;
use PHPRegex\Linter\Rule\RuleViolation;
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
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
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
    use RunsRegexCli;
    use TemporaryProject;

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
     * group of the edge, the quantifier and the lookaround it repeats all
     * start on the first "[", so what is shown for the quantified item is
     * the edge and its quantifier. The lookaround ends where the edge does,
     * so the text between its end and the end of the quantifier is the
     * quantifier as written.
     */
    #[Test]
    public function test_a_quantified_edge_keeps_the_offsets_of_what_was_written(): void
    {
        $this->assertEquals(
            new SequenceNode([
                new LiteralNode('x', 0, 1),
                new GroupNode(
                    new SequenceNode([
                        new AssertionNode('b', 1, 1),
                        new QuantifierNode(
                            new GroupNode(new CharTypeNode('w', 3, 7), GroupType::LookbehindPositive, null, null, 1, 8),
                            '{2,3}',
                            QuantifierType::Lazy,
                            1,
                            14,
                        ),
                    ], 1, 14),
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
     * What a finding shows for the quantified item of an edge is the edge
     * and its quantifier, from the first "[" to the end of the quantifier.
     */
    #[Test]
    #[DataProvider('provideFindingsOnQuantifiedEdges')]
    public function test_a_finding_on_a_quantified_edge_shows_the_edge_and_its_quantifier(string $pattern, string $rule, int $offset, string $shown): void
    {
        $issues = array_values(array_filter(
            Regex::create(['cache' => null])->lint($pattern),
            static fn (RuleViolation $issue): bool => $rule === $issue->id,
        ));

        $this->assertCount(1, $issues, $pattern);
        $this->assertSame($offset, $issues[0]->offset, $pattern);
        $this->assertSame($offset + \strlen($shown), $issues[0]->end, $pattern);
        $this->assertSame($shown, substr($pattern, 1 + $offset, \strlen($shown)));
    }

    /**
     * @return iterable<string, array{pattern: string, rule: string, offset: int, shown: string}>
     */
    public static function provideFindingsOnQuantifiedEdges(): iterable
    {
        yield 'an edge the match may skip' => ['pattern' => '/[[:<:]]*a/', 'rule' => 'regex.lint.quantifier.assertion', 'offset' => 0, 'shown' => '[[:<:]]*'];
        yield 'after a letter' => ['pattern' => '/x[[:<:]]*a/', 'rule' => 'regex.lint.quantifier.assertion', 'offset' => 1, 'shown' => '[[:<:]]*'];
        yield 'a lazy quantifier' => ['pattern' => '/x[[:<:]]*?a/', 'rule' => 'regex.lint.quantifier.assertion', 'offset' => 1, 'shown' => '[[:<:]]*?'];
        yield 'a count that changes nothing' => ['pattern' => '/x[[:<:]]{2}a/', 'rule' => 'regex.lint.quantifier.assertion', 'offset' => 1, 'shown' => '[[:<:]]{2}'];
        yield 'the end of a word once' => ['pattern' => '/x[[:>:]]{1}y/', 'rule' => 'regex.lint.quantifier.useless', 'offset' => 1, 'shown' => '[[:>:]]{1}'];
        yield 'in a repeated group' => ['pattern' => '/([[:<:]]+)+a/', 'rule' => 'regex.lint.quantifier.assertion', 'offset' => 1, 'shown' => '[[:<:]]+'];
    }

    /**
     * The hotspot the ReDoS analysis places on a counted edge is the edge
     * and its count. The edge of "([ -~])(?:\1[[:<:]]{1,2}a)*b" holds
     * before each "a", once or twice, two ways through each iteration (79, 1,279
     * then 20,479 steps on " ", 4, 8 then 12 " a" and "!"), which the
     * heuristics find there: the reference, to a group of many texts, keeps
     * the pattern out of the proof, which would name the loop its attack pumps.
     */
    #[Test]
    public function test_a_hotspot_on_a_quantified_edge_is_the_edge_and_its_quantifier(): void
    {
        $hotspots = Regex::create(['cache' => null])->redos('/([ -~])(?:\1[[:<:]]{1,2}a)*b/')->hotspots;

        $this->assertNotSame([], $hotspots);
        $this->assertSame('[[:<:]]{1,2}', substr('([ -~])(?:\1[[:<:]]{1,2}a)*b', $hotspots[0]->start, $hotspots[0]->end - $hotspots[0]->start));
    }

    /**
     * A quantifier that lets the match skip the lookaround of an edge leaves
     * its boundary, so the pattern matches as with "\b" there: the finding
     * says so, and "\b" in place of what it shows matches what the pattern
     * matches. Neither other reading does everywhere: the pattern with the
     * edge removed, which the hint for a lookaround offers, or with the
     * edge required.
     *
     * @param 'removed'|'required' $unlike
     */
    #[Test]
    #[DataProvider('provideSkippableEdges')]
    public function test_the_hint_for_a_skippable_edge_names_what_the_pattern_matches(string $pattern, string $edge, string $side, string $unlike): void
    {
        $issues = array_values(array_filter(
            Regex::create(['cache' => null])->lint($pattern),
            static fn (RuleViolation $issue): bool => 'regex.lint.quantifier.assertion' === $issue->id,
        ));

        $this->assertCount(1, $issues, $pattern);
        $issue = $issues[0];
        $hint = (string) $issue->hint;
        $this->assertStringContainsString('"'.$edge.'"', $issue->message);
        $this->assertStringContainsString('its word boundary stays', $issue->message);
        $this->assertStringNotContainsString('constrains nothing', $issue->message);
        $this->assertStringContainsString('"\b"', $hint);
        $this->assertStringContainsString('the '.$side.' of a word', $hint);
        $this->assertStringNotContainsString('remove the assertion', $hint);

        $body = substr($pattern, 1, -1);
        $before = substr($body, 0, (int) $issue->offset);
        $after = substr($body, (int) $issue->end);
        $this->assertSame($edge, substr($body, (int) $issue->offset, 7));

        $other = '/'.$before.('required' === $unlike ? $edge : '').$after.'/';
        $differs = false;
        foreach (['ba', 'a', ' a', 'a b', 'a-', '-a', 'ab'] as $subject) {
            preg_match_all($pattern, $subject, $expected, \PREG_OFFSET_CAPTURE);
            preg_match_all('/'.$before.'\b'.$after.'/', $subject, $asBoundary, \PREG_OFFSET_CAPTURE);
            preg_match_all($other, $subject, $otherwise, \PREG_OFFSET_CAPTURE);

            $this->assertSame($expected, $asBoundary, \sprintf('%s and %s on %s.', $pattern, '/'.$before.'\b'.$after.'/', json_encode($subject)));
            $differs = $differs || $expected !== $otherwise;
        }

        $this->assertTrue($differs, \sprintf('%s and %s match the same.', $pattern, $other));
    }

    /**
     * @return iterable<string, array{pattern: string, edge: string, side: string, unlike: 'removed'|'required'}>
     */
    public static function provideSkippableEdges(): iterable
    {
        yield 'any number of starts' => ['pattern' => '/[[:<:]]*a/', 'edge' => '[[:<:]]', 'side' => 'start', 'unlike' => 'removed'];
        yield 'an optional start after a letter' => ['pattern' => '/b[[:<:]]?a/', 'edge' => '[[:<:]]', 'side' => 'start', 'unlike' => 'removed'];
        yield 'a lazy start' => ['pattern' => '/[[:<:]]*?a/', 'edge' => '[[:<:]]', 'side' => 'start', 'unlike' => 'removed'];
        yield 'a possessive start' => ['pattern' => '/[[:<:]]?+a/', 'edge' => '[[:<:]]', 'side' => 'start', 'unlike' => 'removed'];
        yield 'a start before no word character' => ['pattern' => '/a[[:<:]]*-/', 'edge' => '[[:<:]]', 'side' => 'start', 'unlike' => 'required'];
        yield 'an optional end' => ['pattern' => '/[[:>:]]?a/', 'edge' => '[[:>:]]', 'side' => 'end', 'unlike' => 'removed'];
        yield 'an optional end, required' => ['pattern' => '/[[:>:]]?a/', 'edge' => '[[:>:]]', 'side' => 'end', 'unlike' => 'required'];
        yield 'a counted end after no word character' => ['pattern' => '/-[[:>:]]{0,2}a/', 'edge' => '[[:>:]]', 'side' => 'end', 'unlike' => 'required'];
        yield 'any number of ends' => ['pattern' => '/a[[:>:]]*b/', 'edge' => '[[:>:]]', 'side' => 'end', 'unlike' => 'removed'];
    }

    /**
     * The match of "/[[:<:]]*a/" the hint must keep: none in "ba", where
     * the pattern without the edge finds the "a".
     */
    #[Test]
    public function test_the_boundary_of_a_skippable_edge_is_what_the_engine_keeps(): void
    {
        $this->assertSame(0, preg_match('/[[:<:]]*a/', 'ba'));
        $this->assertSame(0, preg_match('/\ba/', 'ba'));
        $this->assertSame(1, preg_match('/a/', 'ba', $found, \PREG_OFFSET_CAPTURE));
        $this->assertSame([['a', 1]], $found);

        $issues = Regex::create(['cache' => null])->lint('/[[:<:]]*a/');
        $this->assertCount(1, $issues);
        $this->assertSame('regex.lint.quantifier.assertion', $issues[0]->id);
        $this->assertSame('Quantifier "*" in "[[:<:]]*" at offset 0 lets the match skip the word character "[[:<:]]" looks for: its word boundary stays.', $issues[0]->message);
        $this->assertSame('The pattern matches as with "\b" here: write "\b", or remove the quantifier to require the start of a word.', $issues[0]->hint);
    }

    /**
     * A quantifier that asks for the lookaround of an edge once or more
     * changes nothing, as on any assertion: the pattern without it matches
     * the same. Judged for a release whose JIT no row is withheld for: up to
     * 10.40 the rule says nothing of "/a[[:>:]]{2,} b/", whose repeat is of a
     * shape the JIT may misread.
     */
    #[Test]
    #[DataProvider('provideRepeatedEdges')]
    public function test_the_hint_for_a_repeated_edge_leads_to_the_same_matches(string $pattern, string $without): void
    {
        foreach (['ba', 'a', ' a', 'a b', 'a-', '-a', 'ab'] as $subject) {
            preg_match_all($pattern, $subject, $expected, \PREG_OFFSET_CAPTURE);
            preg_match_all($without, $subject, $actual, \PREG_OFFSET_CAPTURE);

            $this->assertSame($expected, $actual, \sprintf('Oracle: %s and %s on %s.', $pattern, $without, json_encode($subject)));
        }

        $issues = array_values(array_filter(
            Regex::create(['cache' => null, 'pcre_version' => '10.50'])->lint($pattern),
            static fn (RuleViolation $issue): bool => 'regex.lint.quantifier.assertion' === $issue->id,
        ));

        $this->assertCount(1, $issues, $pattern);
        $this->assertSame('Remove the quantifier.', $issues[0]->hint);

        $body = substr($pattern, 1, -1);
        $this->assertSame($without, '/'.substr($body, 0, (int) $issues[0]->offset + 7).substr($body, (int) $issues[0]->end).'/');
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideRepeatedEdges(): iterable
    {
        yield 'one start or more' => ['pattern' => '/[[:<:]]+a/', 'without' => '/[[:<:]]a/'];
        yield 'two starts' => ['pattern' => '/b[[:<:]]{2}a/', 'without' => '/b[[:<:]]a/'];
        yield 'two ends or more' => ['pattern' => '/a[[:>:]]{2,} b/', 'without' => '/a[[:>:]] b/'];
        yield 'one end or more, lazy' => ['pattern' => '/a[[:>:]]+?-/', 'without' => '/a[[:>:]]-/'];
    }

    /**
     * The editor underlines the text the lint command reports: both place
     * the finding from where the rule says it starts to where it ends.
     */
    #[Test]
    public function test_the_editor_and_the_lint_command_place_a_finding_on_the_edge_and_its_quantifier(): void
    {
        $literal = "'/[[:<:]]*a/'";
        $line = 'preg_match('.$literal.', $s);';
        $content = "<?php\n\n".$line."\n";
        $at = (int) strpos($content, $literal);

        $issues = Regex::create(['cache' => null])->lint('/[[:<:]]*a/');
        $this->assertCount(1, $issues);

        $positions = new PositionConverter($content);
        $span = PatternSpan::of(new RegexOccurrence(
            pattern: '/[[:<:]]*a/',
            start: $positions->offsetToPosition($at),
            end: $positions->offsetToPosition($at + \strlen($literal)),
            byteOffset: $at,
            literal: $literal,
        ), $positions);
        $range = (new DiagnosticConverter())->convert($issues[0], $span)['range'];

        $this->assertSame(2, $range['start']['line']);
        $this->assertSame(2, $range['end']['line']);
        $this->assertSame('[[:<:]]*', substr($line, $range['start']['character'], $range['end']['character'] - $range['start']['character']));

        $this->enterProject(['code/a.php' => $content]);
        [, $stdout] = $this->runRegex(['lint', 'code', '--format=json', '--jobs=1', '--no-redos']);
        $result = JsonContract::asArray(JsonContract::asArray(JsonContract::decodeDocument($stdout)['results'] ?? null)[0] ?? null, $stdout);
        $reported = JsonContract::asArray(JsonContract::asArray($result['issues'] ?? null)[0] ?? null, $stdout);

        $this->assertSame('regex.lint.quantifier.assertion', $reported['issue_id'] ?? null);
        $this->assertSame(0, $reported['offset'] ?? null);
        $this->assertSame(8, $reported['end'] ?? null);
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
                        new AssertionNode('b', 0, 0),
                        new QuantifierNode(
                            new GroupNode(new CharTypeNode('w', 2, 6), GroupType::LookaheadPositive, null, null, 0, 7),
                            '*',
                            QuantifierType::Possessive,
                            0,
                            14,
                        ),
                    ], 0, 14),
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
                    null === $quantifier
                        ? new SequenceNode([
                            new AssertionNode('b', 1, 1),
                            new GroupNode(new CharTypeNode($type, 2, 6), GroupType::LookaheadPositive, null, null, 1, 6),
                        ], 1, 6)
                        : new SequenceNode([
                            new AssertionNode('b', 0, 0),
                            new QuantifierNode(new GroupNode(new CharTypeNode($type, 2, 6), GroupType::LookaheadPositive, null, null, 0, 7), $quantifier, QuantifierType::Greedy, 0, 8),
                        ], 0, 8),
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
     * A class that only looks like an edge, or like a POSIX class, is none
     * once printed either: the "\E", the empty quote or the space PCRE2
     * skips before the "]" is what keeps "[[:<:\E]" a class of three
     * characters, and no printer may drop it and leave "[[:<:]]".
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideClassesThatLookLikeAnEdge')]
    public function test_no_printer_writes_an_edge_for_a_class_that_is_none(string $pattern, array $subjects): void
    {
        $regex = Regex::create(['cache' => null]);
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: '.$pattern);

        $printed = [
            'as written' => $regex->parse($pattern)->accept(PatternPrinter::asWritten()),
            'by default' => $regex->parse($pattern)->accept(new PatternPrinter()),
            'normalized' => $regex->parse($pattern)->accept(PatternPrinter::normalized()),
            'pretty' => $regex->parse($pattern)->accept(PatternPrinter::pretty()),
            'formatted' => $regex->format($pattern)->pattern,
            'formatted on six columns' => $regex->format($pattern, 6)->pattern,
            'compacted' => $regex->compact($pattern)->pattern,
        ];

        foreach ($printed as $printer => $text) {
            $this->assertTrue(EngineProbe::compiles($text), \sprintf('%s, %s: %s', $pattern, $printer, json_encode($text)));

            foreach ($subjects as $subject) {
                preg_match_all($pattern, $subject, $expected, \PREG_OFFSET_CAPTURE);
                preg_match_all($text, $subject, $actual, \PREG_OFFSET_CAPTURE);

                $this->assertSame($expected, $actual, \sprintf('%s, %s: %s on %s.', $pattern, $printer, json_encode($text), json_encode($subject)));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideClassesThatLookLikeAnEdge(): iterable
    {
        $subjects = [':]a', 'a', 'ba', '<]a', '[]a', 'x]a', '.]a', '=]a', ' ]a', 'l]a'];

        yield 'the start of a word but for an end of quote' => ['pattern' => '/[[:<:\E]]*a/', 'subjects' => $subjects];
        yield 'the end of a word but for an end of quote' => ['pattern' => '/[[:>:\E]]a/', 'subjects' => $subjects];
        yield 'the start of a word but for an empty quote' => ['pattern' => '/[[:<:\Q\E]]a/', 'subjects' => $subjects];
        yield 'the start of a word but for a space under xx' => ['pattern' => '/(?xx)[[:<: ]]a/', 'subjects' => $subjects];
        yield 'under x' => ['pattern' => '/[[:<:\E]]a/x', 'subjects' => $subjects];
        yield 'a POSIX class but for an end of quote' => ['pattern' => '/[[:alpha:\E]]a/', 'subjects' => $subjects];
        yield 'negated' => ['pattern' => '/[^[:<:\E]]a/', 'subjects' => $subjects];
        yield 'after another member' => ['pattern' => '/[x[:<:\E]]a/', 'subjects' => $subjects];
        yield 'a range that ends on the colon' => ['pattern' => '/[[:+-:\E]]a/', 'subjects' => [...$subjects, '0]a']];
        yield 'a collating element but for an end of quote' => ['pattern' => '/[[.a.\E]]a/', 'subjects' => $subjects];
        yield 'an equivalence class but for an end of quote' => ['pattern' => '/[[=a=\E]]a/', 'subjects' => $subjects];
        yield 'a name that holds an escaped bracket' => ['pattern' => '/[[:\]:\E]]a/', 'subjects' => [...$subjects, ']]a']];
        yield 'a name that holds an escaped backslash' => ['pattern' => '/[[:\\\\:\E]]a/', 'subjects' => [...$subjects, '\\]a']];
        yield 'a name opened twice' => ['pattern' => '/[[:a[:b:\E]]a/', 'subjects' => [...$subjects, 'b]a']];
        // Between brackets PHP counts those of the body: a printer that
        // escapes one must leave the others balanced.
        yield 'between square brackets' => ['pattern' => '[[[:<:\E]]a]', 'subjects' => $subjects];
        yield 'between braces' => ['pattern' => '{[[:<:\E]]*a}', 'subjects' => $subjects];
        yield 'between parentheses' => ['pattern' => '([[:>:\E]]a)', 'subjects' => $subjects];
        yield 'a quoted square bracket between square brackets' => ['pattern' => '[[\Q[\E:<:](?#])a]', 'subjects' => [...$subjects, '[a', ':a', '<a']];
    }

    /**
     * What the engine finds with the class that is no edge: the three
     * characters ":]a" from the start, and nothing in "a", which the edge
     * would find.
     */
    #[Test]
    public function test_a_class_that_looks_like_an_edge_is_printed_as_the_class_the_engine_reads(): void
    {
        $this->assertSame(1, preg_match('/[[:<:\E]]*a/', ':]a', $found, \PREG_OFFSET_CAPTURE));
        $this->assertSame([[':]a', 0]], $found);
        $this->assertSame(0, preg_match('/[[:<:\E]]*a/', 'a'));
        $this->assertSame(1, preg_match('/[[:<:]]*a/', 'a'));

        $regex = Regex::create(['cache' => null]);
        $this->assertSame('/[[:<:\E]]*a/', $regex->parse('/[[:<:\E]]*a/')->accept(PatternPrinter::asWritten()));
        $this->assertSame('/[[:<:\E]]*a/', $regex->parse('/[[:<:\E]]*a/')->accept(new PatternPrinter()));
        $this->assertSame('/[\[:<:]]*a/', $regex->parse('/[[:<:\E]]*a/')->accept(PatternPrinter::normalized()));
        $this->assertSame('/[[:<:\E]]*a/', $regex->compact('/[[:<:\E]]*a/')->pattern);

        // A class that holds a POSIX class keeps its spelling: nothing is
        // added before its "]".
        $this->assertSame('/[[:alpha:]]a/', $regex->parse('/[[:alpha:]]a/')->accept(PatternPrinter::asWritten()));
        $this->assertSame('/[[:x]a/', $regex->parse('/[[:x]a/')->accept(PatternPrinter::asWritten()));
        $this->assertSame('/[[:]a/', $regex->parse('/[[:]a/')->accept(PatternPrinter::asWritten()));
    }

    /**
     * A class PCRE2 refuses for the POSIX name it reads there is printed
     * as it was written by the printers that promise the source: nothing
     * is put before its "]", which would make another pattern of it, one
     * that compiles.
     */
    #[Test]
    #[DataProvider('provideClassesRefusedForTheirPosixName')]
    public function test_a_class_refused_for_its_posix_name_is_printed_as_it_was_written(string $pattern): void
    {
        $regex = Regex::create(['cache' => null]);
        $this->assertStringContainsString('POSIX', (string) EngineProbe::warning($pattern), 'Oracle: '.$pattern);
        $this->assertFalse($regex->validate($pattern)->isValid, $pattern);

        $this->assertSame($pattern, $regex->parse($pattern)->accept(PatternPrinter::asWritten()));
        $this->assertSame($pattern, $regex->parse($pattern)->accept(new PatternPrinter()));
        $this->assertSame($pattern, $regex->compact($pattern)->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideClassesRefusedForTheirPosixName(): iterable
    {
        foreach (['/[[[:<:]]*a]/', '/[[[:<:]]]/', '/[x[:>:]]/', '/[^[[:<:]]]/', '/[x[:foo:]]/', '/[[.a.]]/', '/[x[=a=]]/', '/[[[:foo:]]/'] as $pattern) {
            yield $pattern => ['pattern' => $pattern];
        }
    }

    /**
     * The two parts of an edge spelled out hold "(", "?", ":", "=" and ")":
     * under a delimiter that is one of them the text would end the pattern,
     * so the printers that spell the edge out keep it as it was written
     * there. Under any other delimiter they spell it out.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideEdgesUnderDelimiters')]
    public function test_a_spelled_out_edge_never_ends_the_pattern(string $pattern, bool $kept, array $subjects): void
    {
        $regex = Regex::create(['cache' => null]);

        // PCRE2 reads the ASCII options from 10.43 on: an older engine
        // refuses an option written outside a comment, and so does the
        // library on it.
        $compiles = EngineProbe::compiles($pattern);
        if (version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '<') && preg_match('/^.(?:\(\*\w+\))*\(\?a/', $pattern)) {
            $this->assertFalse($compiles, 'Oracle: '.$pattern);
            $this->assertFalse($regex->validate($pattern)->isValid, $pattern);

            return;
        }

        $this->assertTrue($compiles, 'Oracle: '.$pattern);

        $printed = [
            'normalized' => $regex->parse($pattern)->accept(PatternPrinter::normalized()),
            'pretty' => $regex->parse($pattern)->accept(PatternPrinter::pretty()),
            'as written' => $regex->parse($pattern)->accept(PatternPrinter::asWritten()),
        ];
        $this->assertSame($pattern, $printed['as written']);
        $this->assertSame($kept, str_contains($printed['normalized'], '[[:'), $printed['normalized']);
        $this->assertSame($kept, str_contains($printed['pretty'], '[[:'), $printed['pretty']);

        foreach ($printed as $printer => $text) {
            $this->assertTrue(EngineProbe::compiles($text), \sprintf('%s, %s: %s', $pattern, $printer, json_encode($text)));

            foreach ($subjects as $subject) {
                preg_match_all($pattern, $subject, $expected, \PREG_OFFSET_CAPTURE);
                preg_match_all($text, $subject, $actual, \PREG_OFFSET_CAPTURE);

                $this->assertSame($expected, $actual, \sprintf('%s, %s: %s on %s.', $pattern, $printer, json_encode($text), json_encode($subject)));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, kept: bool, subjects: list<string>}>
     */
    public static function provideEdgesUnderDelimiters(): iterable
    {
        $subjects = ['a', 'ba', ' a', 'a b', 'ab', 'A', '-a-'];

        // Under Unicode properties with an ASCII option, the look is spelled
        // "\p{Xwd}", whose "}" ends a pattern "}" delimits.
        foreach (['?[[:<:]]?x', '?[[:>:]]?', '?[[:<:]]a[[:>:]]?', '=[[:<:]]*a=x', '=[[:<:]]=', '=a[[:>:]]{2}=', ')[[:<:]]*)x', ')[[:>:]])', ')[[:<:]]{2}a)i', ')a[[:>:]]?+)', '}(?aW)[[:<:]]a}u', '}(?#(?aW)[[:<:]]a}u', '}(*UCP)(?a)a[[:>:]]}'] as $pattern) {
            yield 'kept as written, '.$pattern => ['pattern' => $pattern, 'kept' => true, 'subjects' => $subjects];
        }

        foreach (['/[[:<:]]a/', '([[:>:]]*a)', '<[[:<:]]a[[:>:]]>', '<[[:<:]]*a[[:>:]]?>', '![[:<:]]a!', '>[[:<:]]a>', '{[[:<:]]a}', '[[[:<:]]a]', '#[[:>:]]#', '}[[:<:]]a}', '}[[:<:]]a}u', '{(?aW)[[:<:]]a}u'] as $pattern) {
            yield 'spelled out, '.$pattern => ['pattern' => $pattern, 'kept' => false, 'subjects' => $subjects];
        }
    }

    /**
     * A tree that repeats the whole edge, as a visitor may still build one,
     * is not what "[[:<:]]*" means: the printer writes the group of the
     * edge from its nodes there, so the text it writes reads back as the
     * tree it was given.
     */
    #[Test]
    public function test_a_repeat_of_the_whole_edge_is_printed_from_its_nodes(): void
    {
        $tree = new RegexNode(
            new SequenceNode([
                new QuantifierNode(
                    new GroupNode(
                        new SequenceNode([
                            new AssertionNode('b', 1, 1),
                            new GroupNode(new CharTypeNode('w', 2, 6), GroupType::LookaheadPositive, null, null, 1, 6),
                        ], 1, 6),
                        GroupType::NonCapturing,
                        null,
                        null,
                        0,
                        7,
                    ),
                    '*',
                    QuantifierType::Greedy,
                    0,
                    8,
                ),
                new LiteralNode('a', 8, 9),
            ], 0, 9),
            '',
            '/',
            0,
            9,
            '[[:<:]]*a',
        );

        foreach ([PatternPrinter::asWritten(), new PatternPrinter(), PatternPrinter::normalized(), PatternPrinter::pretty()] as $printer) {
            $this->assertSame('/(?:\b(?=\w))*a/', $tree->accept($printer));
        }

        // The tree finds the "a" of "ba", as its text does; the edge with a
        // quantifier after it finds none.
        $this->assertSame(1, preg_match('/(?:\b(?=\w))*a/', 'ba', $found, \PREG_OFFSET_CAPTURE));
        $this->assertSame([['a', 1]], $found);
        $this->assertSame(0, preg_match('/[[:<:]]*a/', 'ba'));

        $read = Regex::create(['cache' => null])->parse('/(?:\b(?=\w))*a/')->pattern;
        $this->assertInstanceOf(SequenceNode::class, $read);
        $this->assertInstanceOf(QuantifierNode::class, $read->children[0]);
        $this->assertInstanceOf(GroupNode::class, $read->children[0]->node);
        $this->assertSame(GroupType::NonCapturing, $read->children[0]->node->type);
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
     * An edge compiles to its "\b" and its lookaround, with no brackets of
     * its own around them: wherever it stands, a count or a run of edges is
     * too large one past the last PCRE2 compiles, which is where the two
     * parts spelled out are.
     *
     * @param \Closure(int): string $pattern
     */
    #[Test]
    #[DataProvider('provideSizesAtTheLimit')]
    public function test_an_edge_is_too_large_one_past_the_last_pcre_compiles(\Closure $pattern, int $last): void
    {
        foreach ([$last => true, $last + 1 => false] as $size => $compiles) {
            $written = $pattern($size);
            $shown = \sprintf('%s… of size %d', substr($written, 0, 24), $size);
            $warning = EngineProbe::warning($written);
            $spelled = str_replace(['[[:<:]]', '[[:>:]]'], ['\b(?=\w)', '\b(?<=\w)'], $written);

            $this->assertSame($compiles, null === $warning, 'Oracle: '.$shown);
            $this->assertSame($compiles, EngineProbe::compiles($spelled), 'Oracle, spelled out: '.$shown);

            $result = Regex::create(['cache' => null])->validate($written);
            $this->assertSame($compiles, $result->isValid, $shown);
            if (null !== $warning) {
                $this->assertSame(1, preg_match('/regular expression is too large at offset (\d+)$/', $warning, $refused), $warning);
                $this->assertSame(ErrorCode::PatternTooLarge, $result->errorCode, $shown);
                $this->assertSame((int) $refused[1], $result->offset, $shown);
            }

            foreach (['10.42', '10.44'] as $release) {
                $this->assertSame($compiles, Regex::create(['cache' => null, 'pcre_version' => $release])->validate($written)->isValid, $shown.' for PCRE2 '.$release);
            }
        }
    }

    /**
     * Each form with the largest count, or the longest run, PCRE2 compiles.
     *
     * @return iterable<string, array{pattern: \Closure(int): string, last: int}>
     */
    public static function provideSizesAtTheLimit(): iterable
    {
        $counted = [
            '/[[:<:]]{N}a/' => 9360,
            '/b[[:<:]]{N}a/' => 9360,
            '/[[:<:]]{N}/' => 9361,
            '/[[:<:]]{N}+a/' => 9360,
            '/[[:<:]]{N,}a/' => 9359,
            '/(?<=[[:<:]]{N})a/' => 9360,
            '/(?=[[:<:]]{N})a/' => 9360,
            '/[[:<:]]{N}ab/' => 9360,
            '/a|[[:<:]]{N}/' => 9360,
            '/([[:<:]]{N})a/' => 9359,
            '/[[:<:]]{N}[[:>:]]{N}a/' => 3854,
            '/(?:[[:<:]]){N}a/' => 4680,
            '/[[:>:]]{N}a/' => 6552,
            '/b[[:>:]]{N}a/' => 6552,
            '/[[:<:]]{N}a/u' => 7280,
        ];
        foreach ($counted as $template => $last) {
            yield 'a count, '.$template => ['pattern' => static fn (int $count): string => str_replace('N', (string) $count, $template), 'last' => $last];
        }

        $repeated = ['[[:<:]]' => 8191, '[[:<:]]*' => 7281, '[[:<:]]{2}' => 4368, '(?:[[:<:]])' => 4680];
        foreach ($repeated as $item => $last) {
            yield 'a run of '.$item => ['pattern' => static fn (int $times): string => '/'.str_repeat($item, $times).'/', 'last' => $last];
        }

        yield 'a run of [[:<:]] in UTF mode' => ['pattern' => static fn (int $times): string => '/'.str_repeat('[[:<:]]', $times).'/u', 'last' => 6552];
    }

    /**
     * Under "(?aW)", or "(?a)" for every ASCII option, with Unicode
     * properties on ("u", or "(*UCP)" at the start), PCRE2 keeps the "\b"
     * of an edge to ASCII and still looks at a word character of Unicode:
     * it writes "\p{Xwd}" for the look whatever the ASCII options say
     * (pcre2_compile.c). The tree holds the "\w" of the edge there, which
     * the option does not narrow: between an ASCII letter and a letter past
     * ASCII the edge finds a word that starts or ends, as PCRE2 does, and
     * the edge spelled out from the tree looks at "\p{Xwd}".
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideEdgesTheAsciiWordOptionReaches')]
    public function test_an_edge_under_the_ascii_word_option_looks_at_a_unicode_word_character_as_pcre_does(string $pattern, array $subjects): void
    {
        $regex = Regex::create(['cache' => null]);

        if (version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '<')) {
            // PCRE2 reads the ASCII options from 10.43 on.
            $this->assertFalse(EngineProbe::compiles($pattern), 'Oracle: '.$pattern);
            $this->assertFalse($regex->validate($pattern)->isValid, $pattern);

            return;
        }

        // PCRE2: "\b" and a look at the property, which is not a look at
        // the "\w" of the pattern here.
        $expected = self::matchesOfEach($pattern, $subjects);
        $this->assertSame($expected, self::matchesOfEach(str_replace(['[[:<:]]', '[[:>:]]'], ['\b(?=\p{Xwd})', '\b(?<=\p{Xwd})'], $pattern), $subjects), 'Oracle: '.$pattern);
        $narrowed = self::matchesOfEach(str_replace(['[[:<:]]', '[[:>:]]'], ['\b(?=\w)', '\b(?<=\w)'], $pattern), $subjects);
        $this->assertNotSame($expected, $narrowed, 'Oracle: '.$pattern);

        // The tree: "\b" and a look at the "\w" of the edge, and what is
        // spelled out from it matches as PCRE2 does.
        $tree = $regex->parse($pattern);
        $this->assertSame('w', self::wordOfFirstEdge($tree->pattern), $pattern);

        $spelled = $tree->accept(PatternPrinter::normalized());
        $this->assertStringNotContainsString('[[:', $spelled);
        $this->assertStringContainsString('\p{Xwd}', $spelled);
        $this->assertSame($expected, self::matchesOfEach($spelled, $subjects), \sprintf('%s spelled %s', $pattern, $spelled));
        $this->assertTrue($regex->validate($pattern)->isValid, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideEdgesTheAsciiWordOptionReaches(): iterable
    {
        $text = ['aé', 'éa', ' é', 'é ', 'é-', 'ée', '1é', 'é1', 'a', ' a', 'xé', 'xaé', 'aéa'];

        $patterns = [
            // The option, alone or with others, and the edges it reaches.
            '/(?aW)a[[:<:]]é/u', '/(?aW)é[[:>:]]a/u', '/(?aW)[[:<:]]/u', '/(?aW)[[:>:]]/u', '/(?a)[[:<:]]/u', '/(?a)[[:>:]]/u',
            '/(?aW)[[:<:]]{2}é/u', '/(?aW)é[[:>:]]+a/u', '/(?aWi)[[:<:]]/u', '/(?iaW)[[:<:]]/u', '/(?ai)[[:<:]]/u', '/(?aDaW)[[:<:]]/u', '/(?aWaD)[[:<:]]/u',
            // What does not turn it off.
            '/(?aW)(?^)[[:<:]]/u', '/(?^aW)[[:<:]]/u', '/(?aW)(?^aD)[[:>:]]/u', '/(?aW)(?-aD)[[:<:]]/u', '/(?aD)(?aW)[[:>:]]/u', '/(?a-aD)[[:<:]]/u', '/(?i-aD)(?aW)[[:<:]]/u',
            // The option holds to the end of the group it is set in, past "|".
            '/(?aW:[[:<:]])/u', '/(?:(?aW)x|[[:<:]]é)/u', '/(?|(?aW)x|[[:<:]]é)/u', '/(?aW)(?=[[:<:]]é)/u', '/(?aW)é(?<=[[:>:]])a/u', '/(?aW)(?<n>[[:<:]]é)/u', '/(?aW)(?>[[:<:]]é)/u',
            '/(?aW)((?-aW)x)?[[:<:]]é/u', '/(?aW)(?-aW:x)?[[:<:]]é/u', '/(?(?=a)(?aW)a|[[:<:]]é)/u', '/(?(?=x)(?aW)x|a[[:<:]]é)/u', '/(?aW)(?(DEFINE)(?-aW)x)[[:<:]]é/u',
            // A body read apart is read under the options around it.
            '/(?aW)(*pla:[[:<:]]é)/u', '/(?aW)(*napla:[[:<:]]é)/u', '/(?aW)(?*[[:<:]]é)/u', '/(?aW)(?<*é[[:>:]])/u',
            // What stands between the option and the edge changes nothing.
            '/(?aW)(?x: [[:<:]] é )/u', "/(?x) (?aW) # c\n [[:<:]]/u", '/(?aW)\Qa\E[[:<:]]é/u', '/(?aW)(?#c)[[:<:]]/u', '/(?aW)(?C1)[[:<:]]/u',
            // Unicode properties turned on at the start of the pattern. Each
            // of these matches a character: where the pattern, not the u flag,
            // asks for UTF, PHP steps over an empty match by one byte, and
            // the next attempt would start inside "é".
            '/(*UTF)(*UCP)(?aW)a[[:<:]]é/', '/(*UCP)(*UTF)(?aW)é[[:>:]]a/', '/(*LIMIT_MATCH=1000)(*UCP)(*UTF)(?a)a[[:<:]]é/',
        ];
        foreach ($patterns as $pattern) {
            yield $pattern => ['pattern' => $pattern, 'subjects' => $text];
        }

        // Without UTF the subject is read byte by byte.
        $bytes = ["a\xE9", "\xE9a", " \xE9", "\xE9 ", 'a', ' a', "x\xE9"];
        yield 'bytes under (*UCP), the start of a word' => ['pattern' => "/(*UCP)(?aW)a[[:<:]]\xE9/", 'subjects' => $bytes];
        yield 'bytes under (*UCP), the end of a word' => ['pattern' => '/(*UCP)(?a)[[:>:]]/', 'subjects' => $bytes];
    }

    /**
     * Everywhere else the two readings are one, and the tree's is the
     * engine's: under the other ASCII options, once "(?aW)" is turned off
     * or the group it was set in has ended, and without Unicode properties,
     * where "\w" and the look are ASCII both.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideEdgesTheAsciiWordOptionLeaves')]
    public function test_an_edge_the_ascii_word_option_does_not_reach_is_read_as_pcre_reads_it(string $pattern, array $subjects): void
    {
        $regex = Regex::create(['cache' => null]);

        if (str_contains($pattern, '(?a') && version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '<')) {
            // PCRE2 reads the ASCII options from 10.43 on.
            $this->assertFalse(EngineProbe::compiles($pattern), 'Oracle: '.$pattern);
            $this->assertFalse($regex->validate($pattern)->isValid, $pattern);

            return;
        }

        $expected = self::matchesOfEach($pattern, $subjects);
        $this->assertSame($expected, self::matchesOfEach(str_replace(['[[:<:]]', '[[:>:]]'], ['\b(?=\w)', '\b(?<=\w)'], $pattern), $subjects), 'Oracle: '.$pattern);

        $tree = $regex->parse($pattern);
        $this->assertSame('w', self::wordOfFirstEdge($tree->pattern), $pattern);

        $spelled = $tree->accept(PatternPrinter::normalized());
        $this->assertStringNotContainsString('[[:', $spelled);
        $this->assertSame($expected, self::matchesOfEach($spelled, $subjects), \sprintf('%s spelled %s', $pattern, $spelled));
        $this->assertTrue($regex->validate($pattern)->isValid, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideEdgesTheAsciiWordOptionLeaves(): iterable
    {
        $text = ['aé', 'éa', ' é', 'é ', 'é-', 'ée', '1é', 'é1', 'a', ' a', 'xé', 'xaé', 'aéa'];

        $patterns = [
            // The other ASCII options.
            '/(?aD)[[:<:]]/u', '/(?aS)[[:>:]]/u', '/(?aP)[[:<:]]/u', '/(?aT)[[:>:]]/u',
            // The option turned off again.
            '/(?aW)(?-aW)[[:<:]]/u', '/(?a)(?-a)[[:>:]]/u', '/(?aW)(?-a)[[:<:]]/u', '/(?a)(?-aW)[[:>:]]/u', '/(?aW-aW)[[:<:]]/u', '/(?a-aW)[[:<:]]/u', '/(?aW-a)[[:<:]]/u',
            // The option ended with its group.
            '/(?aW:x)|[[:<:]]é/u', '/(?:(?aW)x)|[[:<:]]é/u', '/(?=(?aW))[[:<:]]é/u', '/((?aW)x)?[[:<:]]é/u', '/(?aW)((?-aW)x|[[:<:]]é)/u',
            '/(?(?=a)(?aW)a|x)[[:<:]]é/u', '/(?(?=(?aW)a)a|x)[[:<:]]é/u', '/(*pla:(?aW))[[:<:]]é/u', '/(?(DEFINE)(?aW)x)[[:<:]]é/u',
            // No option at all, and UTF without Unicode properties. Where the
            // pattern asks for UTF, it matches a character (see above).
            '/a[[:<:]]é/u', '/(*UTF)(*UCP)[[:<:]]é/', '/(*UTF)(?aW)a[[:<:]]é/',
        ];
        foreach ($patterns as $pattern) {
            yield $pattern => ['pattern' => $pattern, 'subjects' => $text];
        }

        // Without UTF the subject is read byte by byte.
        $bytes = ["a\xE9", "\xE9a", " \xE9", "\xE9 ", 'a', ' a', "x\xE9"];
        yield 'bytes under (*UCP), no ASCII option' => ['pattern' => '/(*UCP)[[:<:]]/', 'subjects' => $bytes];
        yield 'bytes under (*UCP), another ASCII option' => ['pattern' => '/(*UCP)(?aD)[[:<:]]/', 'subjects' => $bytes];
        yield 'bytes, no Unicode properties' => ['pattern' => "/(?aW)a[[:<:]]\xE9/", 'subjects' => $bytes];
        yield 'bytes, no Unicode properties, the end of a word' => ['pattern' => '/(?a)[[:>:]]/', 'subjects' => $bytes];
    }

    /**
     * The solver reads the look of an edge as PCRE2 does: under "(?aW)" it
     * finds the subject of an edge between an ASCII letter and a letter
     * past ASCII, which PCRE2 matches.
     */
    #[Test]
    public function test_the_solver_finds_the_subject_pcre_matches_for_an_edge_under_the_ascii_word_option(): void
    {
        $solver = new LanguageSolver();

        foreach (['/(?aW)a[[:<:]]é/u' => 'aé', '/(?aW)é[[:>:]]a/u' => 'éa', '/(?a)a[[:<:]]é/u' => 'aé', '/(*UCP)(?aW)é[[:>:]]a/u' => 'éa'] as $pattern => $subject) {
            if (version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '<')) {
                // PCRE2 reads the ASCII options from 10.43 on.
                $this->assertFalse(EngineProbe::compiles($pattern), 'Oracle: '.$pattern);
                $this->assertFalse(Regex::create(['cache' => null])->validate($pattern)->isValid, $pattern);

                continue;
            }

            $this->assertSame(1, preg_match($pattern, $subject, $found, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern);
            $this->assertSame([[$subject, 0]], $found, 'Oracle: '.$pattern);

            $this->assertSame($subject, $solver->language($pattern)->shortestExample(), $pattern);
        }

        // Without the option the solver finds what PCRE2 matches.
        $this->assertSame(1, preg_match('/ [[:<:]]é/u', ' é'), 'Oracle');
        $this->assertSame(' é', $solver->language('/ [[:<:]]é/u')->shortestExample());

        // A "\w" the pattern writes is one the option narrows.
        if (version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '>=')) {
            $this->assertSame(0, preg_match('/(?aW)a\b(?=\w)é/u', 'aé'), 'Oracle');
            $this->assertNull($solver->language('/(?aW)a\b(?=\w)é/u')->shortestExample());
        }
    }

    /**
     * Under Unicode properties "\d", "\s" and "\w" compile to one unit
     * where the ASCII option of each reaches them, and to the three of a
     * property elsewhere; the look of an edge is a property whatever the
     * options say. A count is too large one past the last PCRE2 compiles,
     * the option set, turned off, or ended with its group.
     */
    #[Test]
    #[DataProvider('provideCountsUnderAsciiOptions')]
    public function test_under_an_ascii_option_a_count_is_too_large_where_pcre_says_so(string $template, int $last): void
    {
        foreach ([$last => true, $last + 1 => false] as $count => $compiles) {
            $pattern = str_replace('N', (string) $count, $template);
            $regex = Regex::create(['cache' => null]);

            if (version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '<')) {
                // PCRE2 reads the ASCII options from 10.43 on.
                $this->assertFalse(EngineProbe::compiles($pattern), 'Oracle: '.$pattern);
                $this->assertFalse($regex->validate($pattern)->isValid, $pattern);

                continue;
            }

            $warning = EngineProbe::warning($pattern);
            $this->assertSame($compiles, null === $warning, 'Oracle: '.$pattern);

            $result = $regex->validate($pattern);
            $this->assertSame($compiles, $result->isValid, $pattern);
            if (null !== $warning) {
                $this->assertSame(1, preg_match('/regular expression is too large at offset (\d+)$/', $warning, $refused), $warning);
                $this->assertSame(ErrorCode::PatternTooLarge, $result->errorCode, $pattern);
                $this->assertSame((int) $refused[1], $result->offset, $pattern);
            }

            // PCRE2 10.44 compiles each to the same size.
            $this->assertSame($compiles, Regex::create(['cache' => null, 'pcre_version' => '10.44'])->validate($pattern)->isValid, $pattern.' for PCRE2 10.44');

            // Without the options the size is the engine's too.
            $bare = str_replace(['(?aW)', '(?aD)', '(?aS)', '(?a)', '(?-aW)', '(?aW:'], ['', '', '', '', '', '(?:'], $pattern);
            $this->assertSame(EngineProbe::compiles($bare), $regex->validate($bare)->isValid, $bare);
        }
    }

    /**
     * Each form with the largest count PCRE2 compiles.
     *
     * @return iterable<string, array{template: string, last: int}>
     */
    public static function provideCountsUnderAsciiOptions(): iterable
    {
        // The look of an edge, whatever the options.
        yield 'the start of a word under (?aW)' => ['template' => '/(?aW)[[:<:]]{N}a/u', 'last' => 7280];
        yield 'the end of a word under (?a)' => ['template' => '/(?a)[[:>:]]{N}a/u', 'last' => 5460];
        yield 'the start of a word under (?aD)' => ['template' => '/(?aD)[[:<:]]{N}a/u', 'last' => 7280];
        yield 'the start of a word under (*UCP) and (?aW)' => ['template' => '/(*UCP)(?aW)[[:<:]]{N}a/', 'last' => 7280];
        // A written type, which its own option alone narrows.
        yield 'a written look at \w under (?aD)' => ['template' => '/(?aD)\b(?=\w){N}a/u', 'last' => 7280];
        yield 'a written look at \w under (?aW)' => ['template' => '/(?aW)\b(?=\w){N}a/u', 'last' => 9360];
        yield 'a written look at \w under (?a)' => ['template' => '/(?a)\b(?=\w){N}a/u', 'last' => 9360];
        yield 'a written look at \d under (?aD)' => ['template' => '/(?aD)(?=\d){N}a/u', 'last' => 9361];
        yield 'a written look at \s under (?aS)' => ['template' => '/(?aS)(?=\s){N}a/u', 'last' => 9361];
        yield 'a written look at \d under (?aW)' => ['template' => '/(?aW)(?=\d){N}a/u', 'last' => 7280];
        // The option turned off, ended with its group, or carried past "|".
        yield 'a written look at \w, (?aW) turned off' => ['template' => '/(?aW)(?-aW)\b(?=\w){N}a/u', 'last' => 7280];
        yield 'a written look at \w, (?aW) ended with its group' => ['template' => '/(?:(?aW)x)\b(?=\w){N}a/u', 'last' => 7279];
        yield 'a written look at \w, (?aW) carried past |' => ['template' => '/(?:(?aW)x|\b(?=\w){N}a)/u', 'last' => 9359];
        yield 'a written look at \w in a group of (?aW)' => ['template' => '/(?aW:\b(?=\w){N})a/u', 'last' => 9360];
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

    /**
     * Where the pattern matches in each subject, every match with its
     * offset.
     *
     * @param list<string> $subjects
     *
     * @return list<list<array{string, int}>>
     */
    private static function matchesOfEach(string $pattern, array $subjects): array
    {
        $found = [];
        foreach ($subjects as $subject) {
            preg_match_all($pattern, $subject, $all, \PREG_OFFSET_CAPTURE);
            $found[] = $all[0];
        }

        return $found;
    }

    /**
     * The character type the lookaround of the first edge holds, null for
     * anything else there.
     */
    private static function wordOfFirstEdge(NodeInterface $node): ?string
    {
        $edge = self::firstEdge($node);
        $look = $edge?->child instanceof SequenceNode ? $edge->child->children[1] ?? null : null;
        if ($look instanceof QuantifierNode) {
            $look = $look->node;
        }

        return $look instanceof GroupNode && $look->child instanceof CharTypeNode ? $look->child->value : null;
    }
}
