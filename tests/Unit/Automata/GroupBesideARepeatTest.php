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
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which brackets PCRE2 reads on its way from a repeated character to a
 * group it may skip: taking those out changes which repeats it makes
 * possessive, taking the others out changes nothing.
 */
final class GroupBesideARepeatTest extends TestCase
{
    use PcreGates;

    private const SUBJECTS = ['', 'a', 'aa', 'aaa', 'ab', 'aba', 'abab', 'ababa', 'abca', 'abcda', 'abda', 'aca', 'ada', 'acda', 'xaa', 'aax', 'ba', 'abaa', 'ababca'];

    /**
     * @param int $offset where the group starts in the pattern
     */
    #[Test]
    #[DataProvider('provideGroups')]
    public function test_a_group_decides_where_the_engine_reads_its_brackets(string $pattern, int $offset, string $without, ?string $toldApartOn, bool $decides): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the subject the engine tells the
        // two patterns apart on, or none of a set.
        if (null !== $toldApartOn) {
            $this->assertNotSame(preg_match($pattern, $toldApartOn), preg_match($without, $toldApartOn));
            $this->assertNotSame(preg_match(PcreInterpreter::pattern($pattern), $toldApartOn), preg_match(PcreInterpreter::pattern($without), $toldApartOn));
        } else {
            foreach (self::SUBJECTS as $subject) {
                $this->assertSame(preg_match($pattern, $subject, $with), preg_match($without, $subject, $bare), 'Oracle: '.$subject);
                $this->assertSame($with[0] ?? null, $bare[0] ?? null, 'Oracle: '.$subject);
                $this->assertSame(preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($without), $subject), 'Oracle, interpreter: '.$subject);
            }
        }

        $ast = RegexParser::create(['cache' => null])->parse($pattern);
        $group = self::groupAt($ast->pattern, $offset);
        $this->assertInstanceOf(GroupNode::class, $group);

        $this->assertSame($decides, AutoPossession::groupDecidesBesideARepeat($ast->pattern, $group, $ast->flags));
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int, without: string, toldApartOn: string|null, decides: bool}>
     */
    public static function provideGroups(): iterable
    {
        yield 'the group a possessive quantifier repeats, right after a repeat' => ['pattern' => '/a+(?:b)?+a/', 'offset' => 2, 'without' => '/a+b?+a/', 'toldApartOn' => 'aa', 'decides' => true];
        yield 'the same behind a letter' => ['pattern' => '/a+x(?:b)?+a/', 'offset' => 3, 'without' => '/a+xb?+a/', 'toldApartOn' => null, 'decides' => false];
        yield 'the group of a repeat, right before a possessive group' => ['pattern' => '/(?:a)+(?:b)?+a/', 'offset' => 0, 'without' => '/a+(?:b)?+a/', 'toldApartOn' => 'aa', 'decides' => true];
        yield 'the same with a letter between' => ['pattern' => '/(?:a)+x(?:b)?+a/', 'offset' => 0, 'without' => '/a+x(?:b)?+a/', 'toldApartOn' => null, 'decides' => false];
        // Taking the outer group out leaves a repeat of a group: no
        // repeat of one character is made, and "c?" reads no further back.
        yield 'a repeated group around a group' => ['pattern' => '/(?:(?:ab))+c?(?>(?:d)?)a/', 'offset' => 0, 'without' => '/(?:ab)+c?(?>(?:d)?)a/', 'toldApartOn' => null, 'decides' => false];
        yield 'a group counted, which makes no repeat PCRE2 could make possessive' => ['pattern' => '/(?:a){2}(?:b)?+a/', 'offset' => 0, 'without' => '/a{2}(?:b)?+a/', 'toldApartOn' => null, 'decides' => false];
        yield 'a group no repeat stands before' => ['pattern' => '/(?:c)x(?:b)?+a/', 'offset' => 0, 'without' => '/cx(?:b)?+a/', 'toldApartOn' => null, 'decides' => false];
    }

    /**
     * PCRE2 leaves a repeat that runs lazy as written: no brackets decide
     * it. Taking the group out reads alike, with and without the JIT, from
     * PCRE2 10.39 to 10.49, and neither reading keeps it. Under "U" the
     * repeats written greedy are the lazy ones.
     */
    #[Test]
    #[DataProvider('provideGroupsBesideALazyRepeat')]
    public function test_a_repeat_that_runs_lazy_decides_nothing(string $pattern, int $offset, string $without): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39, 10.40, 10.42 and 10.44.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $with), preg_match($without, $subject, $bare), 'Oracle: '.$subject);
            $this->assertSame($with[0] ?? null, $bare[0] ?? null, 'Oracle: '.$subject);
            $this->assertSame(preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($without), $subject), 'Oracle, interpreter: '.$subject);
        }

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($pattern, 'aaba'), JitInAFreshProcess::matches($without, 'aaba'), 'Oracle, JIT.');
        }

        $ast = RegexParser::create(['cache' => null])->parse($pattern);
        $group = self::groupAt($ast->pattern, $offset);
        $this->assertInstanceOf(GroupNode::class, $group);

        $this->assertFalse(AutoPossession::groupDecides($ast->pattern, $group, $ast->flags), 'Read whole.');
        $this->assertFalse(AutoPossession::groupDecidesBesideARepeat($ast->pattern, $group, $ast->flags), 'Read beside the repeat.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int, without: string}>
     */
    public static function provideGroupsBesideALazyRepeat(): iterable
    {
        yield 'a lazy repeat before a group repeated possessively' => ['pattern' => '/a+?(?:b)?+a/', 'offset' => 3, 'without' => '/a+?b?+a/'];
        yield 'a lazy repeat, no group the engine may skip' => ['pattern' => '/a+?(?:b)a/', 'offset' => 3, 'without' => '/a+?ba/'];
        yield 'a lazy repeat written as a group' => ['pattern' => '/(?:a)+?(?:b)?+a/', 'offset' => 0, 'without' => '/a+?(?:b)?+a/'];
        yield 'a lazy repeat before an atomic group' => ['pattern' => '/a*?(?>(?:b)?)a/', 'offset' => 6, 'without' => '/a*?(?>b?)a/'];
        yield 'a lazy repeat counted from two' => ['pattern' => '/a{2,}?(?:b)?+a/', 'offset' => 6, 'without' => '/a{2,}?b?+a/'];
        yield 'a repeat written greedy under U' => ['pattern' => '/a+(?:b)?+a/U', 'offset' => 2, 'without' => '/a+b?+a/U'];
        yield 'a lazy repeat before the atomic group of the next round' => ['pattern' => '/(?:(?>(?:)|b)a+?){2}/', 'offset' => 6, 'without' => '/(?:(?>|b)a+?){2}/'];
    }

    /**
     * A repeat that may run greedy counts, and both readings keep the
     * group: one written lazy under "U", or after an inline option that
     * sets it, which PCRE2 makes possessive as it does a greedy one; and,
     * read as before, any repeat where an inline option names "U", which
     * the reading does not follow, or where the pattern holds a call.
     */
    #[Test]
    #[DataProvider('provideGroupsBesideARepeatThatMayRunGreedy')]
    public function test_a_repeat_that_may_run_greedy_decides(string $pattern, int $offset, string $without, ?string $toldApartOn): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39, 10.40, 10.42 and 10.44.
        if (null !== $toldApartOn) {
            $this->assertNotSame(preg_match($pattern, $toldApartOn), preg_match($without, $toldApartOn));
            $this->assertNotSame(preg_match(PcreInterpreter::pattern($pattern), $toldApartOn), preg_match(PcreInterpreter::pattern($without), $toldApartOn));

            // A PHP of its own runs the JIT whatever the suite compiled before.
            if (self::runsTheJit()) {
                $this->assertNotSame(JitInAFreshProcess::matched($pattern, $toldApartOn), JitInAFreshProcess::matched($without, $toldApartOn), 'Oracle, JIT.');
            }
        }

        $ast = RegexParser::create(['cache' => null])->parse($pattern);
        $group = self::groupAt($ast->pattern, $offset);
        $this->assertInstanceOf(GroupNode::class, $group);

        $this->assertTrue(AutoPossession::groupDecides($ast->pattern, $group, $ast->flags), 'Read whole.');
        $this->assertTrue(AutoPossession::groupDecidesBesideARepeat($ast->pattern, $group, $ast->flags), 'Read beside the repeat.');

        if (null !== $toldApartOn) {
            // Without the JIT, everything above but the JIT oracle has run.
            $this->requiresJit($pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int, without: string, toldApartOn: string|null}>
     */
    public static function provideGroupsBesideARepeatThatMayRunGreedy(): iterable
    {
        yield 'a repeat written lazy under U' => ['pattern' => '/a+?(?:b)?+a/U', 'offset' => 3, 'without' => '/a+?b?+a/U', 'toldApartOn' => 'aa'];
        yield 'a repeat written lazy as a group under U' => ['pattern' => '/(?:a)+?(?:b)?+a/U', 'offset' => 0, 'without' => '/a+?(?:b)?+a/U', 'toldApartOn' => 'aa'];
        yield 'a repeat written lazy after an inline U' => ['pattern' => '/(?U)a+?(?:b)?+a/', 'offset' => 7, 'without' => '/(?U)a+?b?+a/', 'toldApartOn' => 'aa'];
        yield 'a repeat written lazy under U before the atomic group of the next round' => ['pattern' => '/(?:(?>(?:)|b)a+?){2}/U', 'offset' => 6, 'without' => '/(?:(?>|b)a+?){2}/U', 'toldApartOn' => 'aa'];
        yield 'a lazy repeat, an inline U elsewhere' => ['pattern' => '/(?U:x)?a+?(?:b)?+a/', 'offset' => 10, 'without' => '/(?U:x)?a+?b?+a/', 'toldApartOn' => null];
        yield 'a lazy repeat in a pattern that holds a call' => ['pattern' => '/a+?(?:b)?+a(c)(?1)/', 'offset' => 3, 'without' => '/a+?b?+a(c)(?1)/', 'toldApartOn' => null];
    }

    /**
     * A node built by hand may hold a quantifier whose count is not read:
     * it is taken to run its group again, so that the repeat inside it
     * stands before the atomic group that opens the next round.
     */
    #[Test]
    public function test_a_quantifier_whose_count_is_not_read_may_run_twice(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the engine reads "{two}" as
        // text, so that only a tree built by hand holds it as a quantifier;
        // counted twice, the group tells "aa" apart with and without the
        // brackets, and read once it does not.
        $this->assertSame(1, preg_match('/^a{two}$/', 'a{two}'));
        $this->assertSame([0, 1], [preg_match('/(?:(?>(?:b)?)a+){2}/', 'aa'), preg_match('/(?:(?>b?)a+){2}/', 'aa')]);
        $this->assertSame([1, 1], [preg_match('/(?:(?>(?:b)?)a+)?/', 'aa'), preg_match('/(?:(?>b?)a+)?/', 'aa')]);

        $inner = new GroupNode(new LiteralNode('b', 0, 0), GroupType::NonCapturing);
        $round = new GroupNode(new SequenceNode([
            new GroupNode(new QuantifierNode($inner, '?', QuantifierType::Greedy, 0, 0), GroupType::Atomic),
            new QuantifierNode(new LiteralNode('a', 0, 0), '+', QuantifierType::Greedy, 0, 0),
        ], 0, 0), GroupType::NonCapturing);

        $counted = new QuantifierNode($round, '{2}', QuantifierType::Greedy, 0, 0);
        $this->assertTrue(AutoPossession::groupDecidesBesideARepeat($counted, $inner, ''));

        $once = new QuantifierNode($round, '?', QuantifierType::Greedy, 0, 0);
        $this->assertFalse(AutoPossession::groupDecidesBesideARepeat($once, $inner, ''));

        $unread = new QuantifierNode($round, '{two}', QuantifierType::Greedy, 0, 0);
        $this->assertNull($unread->bounds);
        $this->assertTrue(AutoPossession::groupDecidesBesideARepeat($unread, $inner, ''));
    }

    private static function groupAt(NodeInterface $node, int $offset): ?GroupNode
    {
        if ($node instanceof GroupNode && $offset === $node->getStartPosition()) {
            return $node;
        }

        foreach ($node->getChildren() as $child) {
            $found = self::groupAt($child, $offset);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }
}
