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

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A repeat PCRE2 makes possessive before a group it may skip is named where
 * it may have to give back: what follows it may start with a character it
 * takes, or is not read. What follows the group where it stands is not all
 * the repeat may give back to: a call runs the part that holds it before
 * what follows the call, and the end of a conditional is not read.
 */
final class RepeatBesideSkippableGroupTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * Before PCRE2 10.44 the interpreter finds "xaa" in "yxaa" as written
     * too, where the JIT finds "yxaa": in 10.40 and 10.42, no longer in
     * 10.44 and 10.49.
     */
    private const NEWER_RELEASES = ['10.44' => ['/xa+(?:b)?+|y(?R)a/']];

    /**
     * @param list<string>         $subjects  the subjects the oracle reads
     * @param bool                 $toldApart whether the engine finds another match in one of them as written
     * @param array{int, int}|null $named     where the repeat and the group named start
     */
    #[Test]
    #[DataProvider('provideRepeats')]
    public function test_a_repeat_that_may_give_back_is_named(string $pattern, array $subjects, bool $toldApart, ?array $named): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);

        // Oracle, PHP 8.4.28 / PCRE2 10.49: with and without
        // "(*NO_AUTO_POSSESS)", with and without the JIT.
        $asWritten = $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        $differ = [];
        foreach ($subjects as $subject) {
            preg_match($pattern, $subject, $made, \PREG_OFFSET_CAPTURE);
            preg_match($asWritten, $subject, $written, \PREG_OFFSET_CAPTURE);
            preg_match(PcreInterpreter::pattern($pattern), $subject, $interpreted, \PREG_OFFSET_CAPTURE);
            preg_match(PcreInterpreter::pattern($asWritten), $subject, $interpretedAsWritten, \PREG_OFFSET_CAPTURE);
            $this->assertSame([$made, $written], [$interpreted, $interpretedAsWritten], 'Oracle, interpreter: '.$subject);
            $differ[] = $made !== $written;
        }
        $this->assertSame($toldApart, \in_array(true, $differ, true));

        $read = AutoPossession::repeatBesideSkippableGroup(RegexParser::create(['cache' => null])->parse($pattern), [QuantifierType::Greedy]);

        $this->assertSame($named, null === $read ? null : [$read[0]->getStartPosition(), $read[1]->getStartPosition()]);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>, toldApart: bool, named: array{int, int}|null}>
     */
    public static function provideRepeats(): iterable
    {
        yield 'a group a call runs, before the letter' => ['pattern' => '/(a+(?:b)?+)c(?1)a/', 'subjects' => ['acaa'], 'toldApart' => true, 'named' => [1, 3]];
        yield 'the pattern a call runs whole, before the letter' => ['pattern' => '/xa+(?:b)?+|y(?R)a/', 'subjects' => ['yxaa'], 'toldApart' => true, 'named' => [1, 3]];
        yield 'the same group run where it stands alone' => ['pattern' => '/(a+(?:b)?+)c/', 'subjects' => ['', 'a', 'aa', 'aaa', 'ac', 'aac', 'aaac', 'abc', 'aabc', 'abac', 'acaa'], 'toldApart' => false, 'named' => null];
        yield 'the next round of a counted group that starts with a lookahead, which is not read' => ['pattern' => '/(?:(?!x)a+(?:b)?+){2}c/', 'subjects' => ['ac', 'aac', 'aaac', 'abac'], 'toldApart' => true, 'named' => [8, 10]];
        yield 'a branch of a conditional, which is not read past its end' => ['pattern' => '/(?(?=x)xa+|y)(?:b)?+a/', 'subjects' => ['xaa'], 'toldApart' => true, 'named' => [8, 13]];
        yield 'no group the engine may skip, the group not being possessive' => ['pattern' => '/a+(?:b)?a/', 'subjects' => ['', 'a', 'aa', 'aba', 'aaba', 'ab', 'aab'], 'toldApart' => false, 'named' => null];
        // The group stands after "x" in the part read after the repeat, and
        // in the next round, read once already.
        yield 'a group after a character, in the next round too' => ['pattern' => '/(?:a+(?:x(?:b)?+)?)+/', 'subjects' => ['a', 'aa', 'ax', 'axb', 'axba', 'aaxbaxa', 'axbb'], 'toldApart' => false, 'named' => null];
        // Where the group stands: under a group read after the repeat, at
        // its start, beside other groups, or after a part that holds none.
        yield 'a group under a group read after the repeat' => ['pattern' => '/a+(?:(?:b)?+|c)a/', 'subjects' => ['aa', 'aaa', 'aca', 'aacca'], 'toldApart' => true, 'named' => [0, 5]];
        yield 'a group at the start of the group that follows' => ['pattern' => '/a+(?:(?:b)?+a)c/', 'subjects' => ['aac', 'aaac', 'abac'], 'toldApart' => true, 'named' => [0, 5]];
        yield 'the first of three groups beside the repeat' => ['pattern' => '/a+(?:(?:b)?+(?:c)?+(?:d)?+)a/', 'subjects' => ['aa', 'aaa', 'aca', 'aabcda'], 'toldApart' => true, 'named' => [0, 5]];
        yield 'a group after a part that holds none' => ['pattern' => '/a+c?(?:b)?+a/', 'subjects' => ['aa', 'aaa', 'aca', 'aacba'], 'toldApart' => true, 'named' => [0, 4]];
        yield 'a branch of an alternation, read past its end' => ['pattern' => '/(?:a+(?:b)?+|x)a/', 'subjects' => ['aa', 'aaa', 'xa', 'aaba'], 'toldApart' => true, 'named' => [3, 5]];
        // What follows the group, read up to the first item that cannot
        // match nothing: past a repeat or an alternation that may.
        yield 'a repeat of what may match nothing, read past' => ['pattern' => '/a+(?:b)?+(?:c?)+a/', 'subjects' => ['aa', 'aaa', 'aca', 'aaca'], 'toldApart' => true, 'named' => [0, 2]];
        yield 'an alternation that may match nothing, read past' => ['pattern' => '/a+(?:b)?+(?:c|)a/', 'subjects' => ['aa', 'aaa', 'aca', 'aaca'], 'toldApart' => true, 'named' => [0, 2]];
        yield 'a repeat that matches once at least' => ['pattern' => '/a+(?:b)?+c+a/', 'subjects' => ['aca', 'aaca', 'acca', 'aa'], 'toldApart' => false, 'named' => null];
        yield 'an alternation of characters' => ['pattern' => '/a+(?:b)?+(?:c|d)a/', 'subjects' => ['aca', 'aada', 'aa', 'abca'], 'toldApart' => false, 'named' => null];
        yield 'a sequence in a group' => ['pattern' => '/a+(?:b)?+(?:cd)a/', 'subjects' => ['acda', 'aacda', 'aa'], 'toldApart' => false, 'named' => null];
        yield 'an empty group' => ['pattern' => '/a+(?:b)?+(?:)c/', 'subjects' => ['ac', 'aac', 'abc'], 'toldApart' => false, 'named' => null];
        yield 'a comment' => ['pattern' => '/a+(?:b)?+(?#x)c/', 'subjects' => ['ac', 'aac', 'abc'], 'toldApart' => false, 'named' => null];
        // "$" holds before a line end alone, "\z" before no character.
        yield 'a dollar, then a letter' => ['pattern' => '/a+(?:b)?+$a/', 'subjects' => ['a', 'aa', "aa\n", 'aaa'], 'toldApart' => false, 'named' => null];
        yield 'the very end, then a letter' => ['pattern' => '/a+(?:b)?+\za/', 'subjects' => ['a', 'aa', 'aaa'], 'toldApart' => false, 'named' => null];
        // What is not read may start with what the repeat takes.
        yield 'a repeat of a lookahead, which is not read' => ['pattern' => '/a+(?:b)?+(?:(?=a))?c/', 'subjects' => ['ac', 'aac', 'abc'], 'toldApart' => false, 'named' => [0, 2]];
    }

    /**
     * "$" holds before a line end alone: a repeat of a byte some newline
     * convention ends a line with may have to give it back to "$" and what
     * follows, a repeat of any other byte never does. The bytes are read
     * whatever the mode: the first byte of a character that ends a line
     * under "u" counts as well. The group's own letter is left out, as the
     * repeat may give it back to the group.
     */
    #[Test]
    public function test_a_repeat_before_a_dollar_is_named_where_a_line_may_end_with_what_it_takes(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the bytes, and the first bytes
        // of the characters under "u", before which "$" holds under some
        // newline convention, with and without the JIT.
        $ends = [];
        foreach (['(*ANY)', '(*NUL)'] as $newline) {
            for ($byte = 0; $byte <= 0xFF; $byte++) {
                $pattern = \sprintf('/%s\x%02X+(?:z)?+$\x%02X/', $newline, $byte, $byte);
                if ($this->findsAnotherMatchAsWritten($pattern, \chr($byte).\chr($byte))) {
                    $ends[$byte] = true;
                }
            }
        }

        $parser = RegexParser::create(['cache' => null]);
        foreach ([...range(0x80, 0xFF), ...range(0x2000, 0x206F)] as $codePoint) {
            $pattern = \sprintf('/(*ANY)\x{%X}+(?:z)?+$\x{%X}/u', $codePoint, $codePoint);
            if ($this->findsAnotherMatchAsWritten($pattern, mb_chr($codePoint, 'UTF-8').mb_chr($codePoint, 'UTF-8'))) {
                $ends[\ord(mb_chr($codePoint, 'UTF-8')[0])] = true;
                $this->assertNotNull(AutoPossession::repeatBesideSkippableGroup($parser->parse($pattern), [QuantifierType::Greedy]), $pattern);
            }
        }
        ksort($ends);
        $this->assertSame([0x00, 0x0A, 0x0B, 0x0C, 0x0D, 0x85, 0xC2, 0xE2], array_keys($ends));

        $named = [];
        for ($byte = 0; $byte <= 0xFF; $byte++) {
            $pattern = \sprintf('/(*ANY)\x%02X+(?:z)?+$\x%02X/', $byte, $byte);
            if ('z' !== \chr($byte) && null !== AutoPossession::repeatBesideSkippableGroup($parser->parse($pattern), [QuantifierType::Greedy])) {
                $named[] = $byte;
            }
        }
        $this->assertSame(array_keys($ends), $named);
    }

    /**
     * Each repeat is read once against the groups the engine reaches from
     * it: a long sequence where no repeat has anything to give back, or
     * none stands beside a group, is read in linear time, where reading
     * each repeat against each group took the cube of its length.
     *
     * @param list<string> $subjects the subjects the oracle reads
     */
    #[Test]
    #[DataProvider('provideLongSequences')]
    public function test_a_long_sequence_of_repeats_is_read_in_linear_time(string $unit, array $subjects, string $lead = '', int $size = 250): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: no repeat finds another match
        // as written, with and without the JIT.
        $pattern = '/'.$lead.str_repeat($unit, 3).'/';
        $asWritten = '/(*NO_AUTO_POSSESS)'.$lead.str_repeat($unit, 3).'/';
        foreach ($subjects as $subject) {
            preg_match($pattern, $subject, $made, \PREG_OFFSET_CAPTURE);
            preg_match($asWritten, $subject, $written, \PREG_OFFSET_CAPTURE);
            preg_match(PcreInterpreter::pattern($pattern), $subject, $interpreted, \PREG_OFFSET_CAPTURE);
            preg_match(PcreInterpreter::pattern($asWritten), $subject, $interpretedAsWritten, \PREG_OFFSET_CAPTURE);
            $this->assertSame([$made, $made], [$written, $interpreted], 'Oracle: '.$subject);
            $this->assertSame($written, $interpretedAsWritten, 'Oracle, interpreter: '.$subject);
        }

        // Parsed before: only the search is timed.
        $regex = RegexParser::create(['cache' => null])->parse('/'.$lead.str_repeat($unit, 4 * $size).'/');
        $read = false;
        $this->assertLinearTime(static function () use ($regex, &$read): void {
            $read = AutoPossession::repeatBesideSkippableGroup($regex, [QuantifierType::Greedy]);
        }, $size, $unit.' read against the groups beside its repeats');

        $this->assertNull($read);
    }

    /**
     * Whether the brackets of a group decide what a repeat is made is read
     * once for every repeat and every group beside it.
     */
    #[Test]
    public function test_the_brackets_of_a_group_are_judged_against_a_long_sequence_in_linear_time(): void
    {
        // Oracle: no repeat stands before "(?:b)", and the pattern finds
        // the same with and without its brackets.
        $tail = str_repeat('a?(?:d)?+c', 3);
        foreach (['bcaccac', 'cacdcac', 'caddccc', 'bcccc', 'bbcadcc'] as $subject) {
            foreach ([static fn (string $pattern): string => $pattern, PcreInterpreter::pattern(...)] as $engine) {
                preg_match($engine('/(?:b)?+c'.$tail.'/'), $subject, $grouped, \PREG_OFFSET_CAPTURE);
                preg_match($engine('/b?+c'.$tail.'/'), $subject, $bare, \PREG_OFFSET_CAPTURE);
                $this->assertSame($grouped, $bare, 'Oracle: '.$subject);
            }
        }

        $regex = RegexParser::create(['cache' => null])->parse('/(?:b)?+c'.str_repeat('a?(?:d)?+c', 4 * 1000).'/');
        $this->assertInstanceOf(SequenceNode::class, $regex->pattern);
        $first = $regex->pattern->children[0];
        $this->assertInstanceOf(QuantifierNode::class, $first);
        $group = $first->node;
        $this->assertInstanceOf(GroupNode::class, $group);

        $decides = true;
        $this->assertLinearTime(static function () use ($regex, $group, &$decides): void {
            $decides = AutoPossession::groupDecidesBesideARepeat($regex->pattern, $group, '');
        }, 1000, '(?:b) read against a?(?:d)?+c');

        $this->assertFalse($decides);
    }

    /**
     * @return iterable<string, array{unit: string, subjects: list<string>, lead?: string, size?: int}>
     */
    public static function provideLongSequences(): iterable
    {
        yield 'repeats with nothing to give back, each beside a group' => ['unit' => 'a+(?:b)?+c', 'subjects' => ['', 'ac', 'aac', 'abc', 'aabc', 'acacac', 'aabcacabc', 'aacaabcac']];
        yield 'repeats that may give back, beside no group' => ['unit' => 'a+a(?:b)?+', 'subjects' => ['', 'aa', 'aaa', 'aab', 'aaba', 'aabaab', 'aaaaaa', 'aabaaaaab']];
        yield 'repeats that may match nothing, after the one group' => ['unit' => 'a?', 'subjects' => ['', 'a', 'ba', 'baaa', 'aaaaa', 'bbaa'], 'lead' => '(?:b)?+', 'size' => 2000];
        yield 'repeats in groups that may run again, after the one group' => ['unit' => '(?:a?)*', 'subjects' => ['', 'a', 'ba', 'baaa', 'aaaaa', 'bbaa'], 'lead' => '(?:b)?+', 'size' => 2000];
    }

    /**
     * Whether the engine finds another match in the subject as the pattern
     * is written, under "(*NO_AUTO_POSSESS)": the interpreter finds what
     * the JIT finds, either way.
     */
    private function findsAnotherMatchAsWritten(string $pattern, string $subject): bool
    {
        $asWritten = $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        preg_match($pattern, $subject, $made, \PREG_OFFSET_CAPTURE);
        preg_match($asWritten, $subject, $written, \PREG_OFFSET_CAPTURE);
        preg_match(PcreInterpreter::pattern($pattern), $subject, $interpreted, \PREG_OFFSET_CAPTURE);
        preg_match(PcreInterpreter::pattern($asWritten), $subject, $interpretedAsWritten, \PREG_OFFSET_CAPTURE);
        $this->assertSame([$made, $written], [$interpreted, $interpretedAsWritten], 'Oracle, interpreter: '.$pattern);

        return $made !== $written;
    }
}
