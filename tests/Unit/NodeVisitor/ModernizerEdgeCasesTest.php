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

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ModernizerEdgeCasesTest extends TestCase
{
    use PcreGates;

    /**
     * PCRE2 makes a character repeated before a possessive or atomic group
     * that may match nothing possessive, as if the group could not be
     * skipped, and the brackets decide which: a group they decide stays,
     * and the modernized pattern matches "aa" as the pattern does, with and
     * without the JIT, where the one without the group does not.
     */
    #[Test]
    #[DataProvider('provideGroupsWhoseBracketsDecideAPossessive')]
    public function test_a_group_whose_brackets_decide_a_possessive_stays(string $pattern, string $expected, string $unwrapped): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.34 and 10.39.
        $this->assertNotSame(preg_match($pattern, 'aa'), preg_match($unwrapped, 'aa'));
        $this->assertNotSame(preg_match(PcreInterpreter::pattern($pattern), 'aa'), preg_match(PcreInterpreter::pattern($unwrapped), 'aa'));
        $this->assertSame(preg_match($pattern, 'aa'), preg_match($expected, 'aa'));

        $modernized = RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer());

        $this->assertSame($expected, $modernized->accept(PatternPrinter::asWritten()));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, unwrapped: string}>
     */
    public static function provideGroupsWhoseBracketsDecideAPossessive(): iterable
    {
        yield 'an optional group repeated possessively' => ['pattern' => '/a+(?:b)?+a/', 'expected' => '/a+(?:b)?+a/', 'unwrapped' => '/a+b?+a/'];
        yield 'an optional group in an atomic group' => ['pattern' => '/a+(?>(?:b)?)a/', 'expected' => '/a+(?>(?:b)?)a/', 'unwrapped' => '/a+(?>b?)a/'];
        yield 'an empty group in an atomic group' => ['pattern' => '/a+(?>(?:)|b)a/', 'expected' => '/a+(?>(?:)|b)a/', 'unwrapped' => '/a+(?>|b)a/'];
        // The group around the repeat goes there: PCRE2 never makes a repeat
        // written as a group possessive, and the letter repeated possessively
        // is skipped as it should be.
        yield 'a repeat written as a group' => ['pattern' => '/(?:a)+(?:b)?+a/', 'expected' => '/(?:a)+b?+a/', 'unwrapped' => '/a+(?:b)?+a/'];
        // Each of the groups would go alone, a repeat of a group left; all
        // of them gone, the letter is repeated: one stays.
        yield 'a repeat written as two groups' => ['pattern' => '/(?:(?:a))+(?:b|c)?+a/', 'expected' => '/(?:a)+(?:b|c)?+a/', 'unwrapped' => '/a+(?:b|c)?+a/'];
        yield 'a repeat written as three groups' => ['pattern' => '/(?:(?:(?:a)))*(?:b|c)?+a/', 'expected' => '/(?:a)*(?:b|c)?+a/', 'unwrapped' => '/a*(?:b|c)?+a/'];
        yield 'a group in a group repeated possessively' => ['pattern' => '/a+(?:(?:b))?+a/', 'expected' => '/a+(?:(?:b))?+a/', 'unwrapped' => '/a+b?+a/'];
        // Under "U" the repeats written lazy run greedy.
        yield 'an optional group repeated possessively after a repeat written lazy under U' => ['pattern' => '/a+?(?:b)?+a/U', 'expected' => '/a+?(?:b)?+a/U', 'unwrapped' => '/a+?b?+a/U'];
        yield 'the same after an inline U' => ['pattern' => '/(?U)a+?(?:b)?+a/', 'expected' => '/(?U)a+?(?:b)?+a/', 'unwrapped' => '/(?U)a+?b?+a/'];
    }

    /**
     * PCRE2 judges a repeated character against what stands after it, no
     * further than the first item that must take a character: the brackets
     * it never reads on its way to a group it may skip go, as do those
     * outside that group and those beside a repeat that runs lazy, which
     * it leaves as written, and the modernized pattern writes the same
     * matches, with and without the JIT. The target is PCRE2 10.44, whose
     * JIT reads an atomic group with an empty last branch as its
     * interpreter does.
     *
     * @param non-empty-list<string> $subjects the first is one the pattern finds
     */
    #[Test]
    #[DataProvider('provideGroupsTheEngineDoesNotReadBesideARepeat')]
    public function test_a_group_the_engine_does_not_read_beside_a_repeat_goes(string $pattern, string $expected, array $subjects): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39, 10.40, 10.42 and 10.44.
        foreach ($subjects as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $with, \PREG_OFFSET_CAPTURE), preg_match($expected, $subject, $bare, \PREG_OFFSET_CAPTURE), $subject);
            $this->assertSame($with, $bare, $subject);
            $this->assertSame(preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($expected), $subject), $subject);
        }

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subjects[0]), 'Oracle, JIT.');
            $this->assertSame(JitInAFreshProcess::matches($pattern, $subjects[0]), JitInAFreshProcess::matches($expected, $subjects[0]), 'Oracle, JIT.');
        }

        $modernized = RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer(new PcreTarget(80400, '10.44')));

        $this->assertSame($expected, $modernized->accept(PatternPrinter::asWritten()));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>}>
     */
    public static function provideGroupsTheEngineDoesNotReadBesideARepeat(): iterable
    {
        $letters = ['', 'a', 'aa', 'aaa', 'ab', 'aba', 'aab', 'aaba', 'ax', 'axa', 'aaxa', 'axba', 'aaxba', 'aca', 'aaca', 'acba', 'ac', 'aac', 'b', 'ba', 'baa', 'baba', 'c', 'x', 'xaa', 'caca', 'cbacba'];

        yield 'a group repeated possessively behind a letter' => ['pattern' => '/a+x(?:b)?+a/', 'expected' => '/a+xb?+a/', 'subjects' => ['aaxba', ...$letters]];
        yield 'a repeat written as a group, a letter between it and the group' => ['pattern' => '/(?:a)+x(?:b)?+a/', 'expected' => '/a+xb?+a/', 'subjects' => ['aaxa', ...$letters]];
        yield 'a group behind a letter in the atomic group' => ['pattern' => '/a+(?>c(?:b)?|)a/', 'expected' => '/a+(?>cb?|)a/', 'subjects' => ['aacba', ...$letters]];
        yield 'an empty group behind a letter' => ['pattern' => '/a+x(?>(?:)|b)a/', 'expected' => '/a+x(?>|b)a/', 'subjects' => ['aaxa', ...$letters]];
        yield 'the atomic group of the next round behind a letter' => ['pattern' => '/(?:c(?:(?>(?:b)?)a+)){2}/', 'expected' => '/(?:c(?>b?)a+){2}/', 'subjects' => ['cbaacaa', ...$letters, 'cacaa', 'caacaa']];
        yield 'a group far before a possessive repeat of a group' => [
            'pattern' => '/(?:\\\\)?define [a-z]++ (?:,x)*+ /',
            'expected' => '/\\\\?define [a-z]++ (?:,x)*+ /',
            'subjects' => ['\\define ab ,x ', 'define a ,x,x ', '\\\\define a  ', 'xdefine z ', 'define  ', 'define a,x ', '\\define', ''],
        ];
        // Outside the group the engine may skip: it has entered that group
        // by the time it reads the group's end.
        yield 'an empty group between the repeat and an atomic group' => ['pattern' => '/a+(?:)(?>(?:b)?)a/', 'expected' => '/a+(?>(?:b)?)a/', 'subjects' => ['aaba', ...$letters]];
        // PCRE2 leaves a repeat that runs lazy as written: under "U" the
        // repeats written greedy run lazy.
        yield 'a group repeated possessively after a lazy repeat' => ['pattern' => '/a+?(?:b)?+a/', 'expected' => '/a+?b?+a/', 'subjects' => ['aaba', ...$letters]];
        yield 'a lazy repeat written as a group' => ['pattern' => '/(?:a)+?(?:b)?+a/', 'expected' => '/a+?b?+a/', 'subjects' => ['aa', ...$letters]];
        yield 'an empty group after a lazy repeat' => ['pattern' => '/a+?(?>(?:)|b)a/', 'expected' => '/a+?(?>|b)a/', 'subjects' => ['aa', ...$letters]];
        yield 'a group repeated possessively after a repeat written greedy under U' => ['pattern' => '/a+(?:b)?+a/U', 'expected' => '/a+b?+a/U', 'subjects' => ['aa', ...$letters]];
    }

    /**
     * Where the pattern holds no group PCRE2 may skip, the groups around a
     * repeated character all go, as they do around one repeated after such
     * a group: written either way, it matches alike.
     */
    #[Test]
    #[DataProvider('provideGroupsAroundARepeatThatGo')]
    public function test_the_groups_around_a_repeat_no_group_follows_go(string $pattern, string $expected): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39 to 10.44.
        foreach (['', 'a', 'aa', 'ab', 'aab', 'b', 'ba', 'baa', 'ca', 'caab', 'cb', 'bab'] as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $with), preg_match($expected, $subject, $bare), $subject);
            $this->assertSame($with, $bare, $subject);
            $this->assertSame(preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($expected), $subject), $subject);
        }

        // The JIT of 10.35 to 10.37 may misread "/(?:b|c)?+a+/", which stays
        // for those releases.
        $modernized = RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer(new PcreTarget(80400, '10.44')));

        $this->assertSame($expected, $modernized->accept(PatternPrinter::asWritten()));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideGroupsAroundARepeatThatGo(): iterable
    {
        yield 'two groups, no group the engine may skip' => ['pattern' => '/(?:(?:a))+b/', 'expected' => '/a+b/'];
        yield 'a group repeated after a group the engine may skip' => ['pattern' => '/(?:b|c)?+(?:a)+/', 'expected' => '/(?:b|c)?+a+/'];
    }

    #[Test]
    public function test_char_class_multiple_literals_builds_alternation(): void
    {
        $visitor = new Modernizer();
        $expression = new AlternationNode([
            new LiteralNode('a', 0, 0),
            new LiteralNode('b', 0, 0),
        ], 0, 0);
        $charClass = new CharClassNode($expression, false, 0, 0);

        $modernized = $charClass->accept($visitor);

        $this->assertInstanceOf(CharClassNode::class, $modernized);
        $this->assertInstanceOf(AlternationNode::class, $modernized->expression);
    }

    #[Test]
    public function test_preserves_literal_with_custom_delimiter(): void
    {
        $visitor = new Modernizer();
        $regex = new RegexNode(new LiteralNode('\\a', 0, 0), '', '#', 0, 0);

        $modernized = $regex->accept($visitor);

        $this->assertInstanceOf(RegexNode::class, $modernized);
        $this->assertInstanceOf(LiteralNode::class, $modernized->pattern);
        $this->assertSame($regex->pattern, $modernized->pattern);
        // The backslash stays a character to match, whatever the printer spells.
        foreach ([PatternPrinter::asWritten(), PatternPrinter::normalized()] as $printer) {
            $printed = $modernized->accept($printer);
            $this->assertSame(1, preg_match($printed, '\\a'), $printed);
            $this->assertSame(0, preg_match($printed, 'a'), $printed);
        }
    }
}
