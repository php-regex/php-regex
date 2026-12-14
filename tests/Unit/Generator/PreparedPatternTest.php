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

use PHPRegex\Generator\PreparedPattern;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the generator reads of a pattern it reads once: the samples that
 * follow of the same pattern ask the parser nothing. It keeps that for the
 * last pattern alone, so a generator that lives long does not grow.
 */
final class PreparedPatternTest extends TestCase
{
    #[Test]
    public function test_the_samples_of_one_pattern_read_it_once(): void
    {
        $parser = RegexParser::create();
        $generator = new SampleGenerator($parser);
        $pattern = '/^[a-z][a-z0-9_]{2,15}$/';

        $this->assertSame(1, preg_match($pattern, $generator->generate($pattern)));
        $asked = array_sum($parser->cacheStats());

        for ($draw = 0; $draw < 20; $draw++) {
            $this->assertSame(1, preg_match($pattern, $generator->generate($pattern)));
        }

        $this->assertSame($asked, array_sum($parser->cacheStats()), 'The parser is asked for the first sample alone.');
    }

    #[Test]
    public function test_what_was_read_is_kept_for_the_last_pattern_alone(): void
    {
        $parser = RegexParser::create();
        $generator = new SampleGenerator($parser);

        $generator->generate('/a+b/');
        $generator->generate('/c+d/');
        $asked = array_sum($parser->cacheStats());

        $this->assertSame(1, preg_match('/a+b/', $generator->generate('/a+b/')));

        $this->assertGreaterThan($asked, array_sum($parser->cacheStats()), 'The first pattern is read again: the second one took its place.');
        $kept = (new \ReflectionProperty($generator, 'pattern'))->getValue($generator);
        $this->assertInstanceOf(PreparedPattern::class, $kept);
        $this->assertSame('/a+b/', $kept->regex);
    }

    /**
     * A tree visited on its own is read once too, while the same tree is
     * visited; another tree takes its place.
     */
    #[Test]
    public function test_a_tree_visited_on_its_own_is_kept_while_it_is_the_one_visited(): void
    {
        $parser = RegexParser::create(['cache' => null]);
        $generator = new SampleGenerator();
        $first = $parser->parse('/(a)\1/');
        $second = $parser->parse('/(b)\1/');

        $this->assertSame('aa', $first->accept($generator));
        $kept = (new \ReflectionProperty($generator, 'pattern'))->getValue($generator);
        $this->assertSame('aa', $first->accept($generator));
        $this->assertSame($kept, (new \ReflectionProperty($generator, 'pattern'))->getValue($generator));

        $this->assertSame('bb', $second->accept($generator));
        $this->assertNotSame($kept, (new \ReflectionProperty($generator, 'pattern'))->getValue($generator));
    }

    /**
     * A seed draws the same sample whether the pattern was kept, read
     * again after another one, or read by a new generator.
     */
    #[Test]
    public function test_a_seeded_generator_draws_the_same_sample_of_a_pattern_it_kept(): void
    {
        $generator = new SampleGenerator(seed: 5);
        $pattern = '/\w{2,8}@\w+\.(?:com|org)/';
        $first = $generator->generate($pattern);

        $this->assertSame(1, preg_match($pattern, $first));
        $this->assertSame($first, $generator->generate($pattern));
        $generator->generate('/[A-Z]{3}-\d{4}/');
        $this->assertSame($first, $generator->generate($pattern));
        $this->assertSame($first, (new SampleGenerator(seed: 5))->generate($pattern));
    }

    /**
     * Oracle: in "(?|(b)|(q))(c)" the two groups of the branch reset are
     * group 1 and "(c)" is group 2, as preg_match() numbers them.
     */
    #[Test]
    public function test_the_groups_take_the_numbers_pcre_gives_them(): void
    {
        $this->assertSame(1, preg_match('/(?|(b)|(q))(c)/', 'qc', $groups));
        $this->assertSame(['qc', 'q', 'c'], $groups);

        $tree = RegexParser::create(['cache' => null])->parse('/(?|(b)|(q))(?<last>c)(?1)(?&last)/');
        $prepared = new PreparedPattern($tree);

        $this->assertSame([1, 2], array_keys($prepared->groupsByNumber));
        $this->assertSame(['last' => [2]], $prepared->groupNumbersByName);
        $this->assertSame($prepared->groupsByNumber[2], $prepared->groupsByName['last']);
        $this->assertSame(2, $prepared->openedBefore(\PHP_INT_MAX));
        $this->assertSame(0, $prepared->openedBefore(0));
        $this->assertFalse($prepared->unicode);
        $this->assertNull($prepared->regex);

        $sequence = $tree->pattern;
        $this->assertInstanceOf(SequenceNode::class, $sequence);
        $calls = array_values(array_filter($sequence->children, static fn ($child): bool => $child instanceof SubroutineNode));
        $this->assertCount(2, $calls);
        $this->assertSame($prepared->groupsByNumber[1], $prepared->called($calls[0]));
        $this->assertSame($prepared->groupsByNumber[2], $prepared->called($calls[1]));
        $this->assertNotSame($prepared->called($calls[0]), $prepared->called($calls[1]));
        // A call counts what it runs, where its own length reads as unbounded from zero.
        $this->assertSame([0, null], $prepared->lengthRange($calls[0]));
        $this->assertSame(1, $prepared->minLength($calls[0]));
        // Inside another node a call counts none: the two groups alone.
        $this->assertSame(2, $prepared->minLength($sequence));
    }

    /**
     * Oracle: "\g{-1}" repeats the last group opened before it, "\g{+1}"
     * the next one opened after it, and a name every group that bears it.
     */
    #[Test]
    public function test_a_reference_names_the_groups_pcre_reads_it_as(): void
    {
        $this->assertSame(1, preg_match('/(a)(b)\g{-1}$/', 'abb'));
        $this->assertSame(0, preg_match('/(a)(b)\g{-1}$/', 'aba'));
        $this->assertSame(1, preg_match('/^(?:\g{+1}x|(a))+$/', 'aax'));
        $this->assertSame(1, preg_match('/(?J)(?:(?<n>a)|(?<n>b))\k<n>/', 'bb'));

        $parser = RegexParser::create(['cache' => null]);
        $tree = $parser->parse('/(a)(?<two>b)\1\g2\g{1}\g{-1}\g{+1}(c)\k<two>\k{two}/');
        $prepared = new PreparedPattern($tree);

        $numbers = [];
        foreach ($tree->pattern->getChildren() as $child) {
            if ($child instanceof BackrefNode) {
                $numbers[$child->ref] = $prepared->numbersReferenced($child);
                $this->assertSame([$prepared->groupsByNumber[$numbers[$child->ref][0]]], $prepared->groupsReferenced($child));
            }
        }
        $this->assertSame(['\1' => [1], '\g2' => [2], '\g{1}' => [1], '\g{-1}' => [2], '\g{+1}' => [3], '\k<two>' => [2], '\k{two}' => [2]], $numbers);

        // Two groups of one name: both numbers, and both groups.
        $named = $parser->parse('/(?J)(?<n>a)(?<n>b)\k<n>/');
        $prepared = new PreparedPattern($named);
        $reference = $named->pattern->getChildren()[3] ?? null;
        $this->assertInstanceOf(BackrefNode::class, $reference);
        $this->assertSame([1, 2], $prepared->numbersReferenced($reference));
        $this->assertSame(array_values($prepared->groupsByNumber), $prepared->groupsReferenced($reference));

        // Two groups of one number, in a branch reset: which one a number
        // names is known as the sample is drawn only.
        $reset = $parser->parse('/(?|(a)|(b))\1/');
        $prepared = new PreparedPattern($reset);
        $reference = $reset->pattern->getChildren()[1] ?? null;
        $this->assertInstanceOf(BackrefNode::class, $reference);
        $this->assertSame([1], $prepared->numbersReferenced($reference));
        $this->assertSame([], $prepared->groupsReferenced($reference));
    }

    /**
     * A pattern reads text around its match with a lookaround, a word
     * boundary or a substring scan, wherever one stands in it: a subject
     * it matches may then hold more than the match. Oracle: "a" is all
     * that "/a(?=b)/" matches in "ab", and it does not match "a" alone.
     */
    #[Test]
    #[DataProvider('provideTextAround')]
    public function test_a_pattern_says_whether_it_reads_text_around_its_match(string $pattern, bool $expected): void
    {
        $this->assertSame(1, preg_match('/a(?=b)/', 'ab', $match));
        $this->assertSame(['a'], $match);
        $this->assertSame(0, preg_match('/a(?=b)/', 'a'));

        // Read as PCRE2 10.47 reads it, whatever engine runs: a substring
        // scan is one from 10.45.
        $prepared = new PreparedPattern(RegexParser::create(['cache' => null, 'pcre_version' => '10.47'])->parse($pattern));

        $this->assertSame($expected, $prepared->readsAround());
        $this->assertSame($expected, $prepared->readsAround(), 'Judged once, answered the same.');
    }

    /**
     * @return iterable<string, array{pattern: string, expected: bool}>
     */
    public static function provideTextAround(): iterable
    {
        yield 'a lookahead' => ['pattern' => '/a(?=b)/', 'expected' => true];
        yield 'a word boundary' => ['pattern' => '/a\b/', 'expected' => true];
        yield 'no word boundary' => ['pattern' => '/a\Bb/', 'expected' => true];
        yield 'a lookbehind deep in groups' => ['pattern' => '/x(?:y(a(?<!b)))/', 'expected' => true];
        yield 'a substring scan' => ['pattern' => '/(a)(*scs:(1)a)/', 'expected' => true];
        yield 'anchors alone' => ['pattern' => '/^abc$/', 'expected' => false];
        yield 'groups that take their text' => ['pattern' => '/(?i:a)(?>b)(c|d)+\1/', 'expected' => false];
    }

    /**
     * Oracle: "(*UTF)" at the start reads the subject as UTF-8, so a dot
     * takes a whole character, as under "u".
     */
    #[Test]
    public function test_a_pattern_that_turns_utf_on_counts_characters(): void
    {
        $this->assertSame(1, preg_match('/(*UTF)^.$/', 'é'));
        $this->assertSame(0, preg_match('/^.$/', 'é'));

        $parser = RegexParser::create(['cache' => null]);

        $this->assertTrue((new PreparedPattern($parser->parse('/(*UTF)^.$/')))->unicode);
        $this->assertTrue((new PreparedPattern($parser->parse('/^.$/u')))->unicode);
        $this->assertFalse((new PreparedPattern($parser->parse('/^.$/')))->unicode);
    }

    #[Test]
    public function test_a_text_is_written_once_for_a_node_and_a_key(): void
    {
        $tree = RegexParser::create(['cache' => null])->parse('/ab/');
        $prepared = new PreparedPattern($tree);
        $written = 0;
        $write = static function () use (&$written): string {
            return 'text '.(++$written);
        };

        $this->assertSame('text 1', $prepared->text($tree->pattern, 'a', $write));
        $this->assertSame('text 1', $prepared->text($tree->pattern, 'a', $write));
        $this->assertSame('text 2', $prepared->text($tree->pattern, 'b', $write));
        $this->assertNull($prepared->text($tree, 'none', static fn (): ?string => null));
        $this->assertNull($prepared->text($tree, 'none', $write), 'A text that could not be written is not written again.');
        $this->assertSame(2, $written);
    }
}
