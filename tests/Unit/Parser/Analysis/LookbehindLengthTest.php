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

namespace PHPRegex\Tests\Unit\Parser\Analysis;

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Analysis\LookbehindLength;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\TestUtils\PcreMessageCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The length range of a lookbehind body, as PCRE measures it. Where PCRE2
 * reports a maximum (pcre2test 10.49 "Max lookbehind"), the row's maximum
 * is that value. The minimum decides, before PCRE2 10.43, whether a branch
 * has a fixed length.
 */
final class LookbehindLengthTest extends TestCase
{
    private const TARGET = ['php_version' => '8.4', 'pcre_version' => '10.44'];

    /**
     * @param array{0: int, 1: int|null} $expected
     */
    #[Test]
    #[DataProvider('provideBodies')]
    public function test_a_body_is_measured_as_pcre_measures_it(string $pattern, array $expected): void
    {
        [$regex, $lookbehind] = $this->lookbehind($pattern);

        $this->assertSame($expected, (new LookbehindLength(GroupIndex::of($regex->pattern), false, true))->of($lookbehind->child));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: array{0: int, 1: int|null}}>
     */
    public static function provideBodies(): iterable
    {
        yield 'a lookahead adds nothing' => ['pattern' => '/(?<=a(?=b))x/', 'expected' => [1, 1]];
        yield 'a repeated lookahead adds nothing' => ['pattern' => '/(?<=(?=a)+b)x/', 'expected' => [1, 1]];
        yield 'two empty alternatives' => ['pattern' => '/(?<=x(?:|))y/', 'expected' => [1, 1]];
        yield 'alternatives of two lengths' => ['pattern' => '/(?<=(?:a|bcd))x/', 'expected' => [1, 3]];
        yield 'both branches of a conditional' => ['pattern' => '/(?<=(?(1)ab|c))(x)/', 'expected' => [1, 2]];
        yield 'a DEFINE group adds nothing' => ['pattern' => '/(?<=(?(DEFINE)(a))b)x/', 'expected' => [1, 1]];
        yield 'a group repeated zero times' => ['pattern' => '/(?<=(?:a|bc){0}d)x/', 'expected' => [1, 1]];
        yield 'spaces inside the braces' => ['pattern' => '/(?<=a{1, 3})x/', 'expected' => [1, 3]];
        yield 'a possessive repeat' => ['pattern' => '/(?<=a{1,3}+)x/', 'expected' => [1, 3]];
        yield 'a forward relative call' => ['pattern' => '/(?<=(?+1)x)(ab)/', 'expected' => [3, 3]];
        yield 'a call runs the first group of a branch reset' => ['pattern' => '/(?<=(?1))(?|(a)|(bc))/', 'expected' => [1, 1]];
        yield 'a relative back reference' => ['pattern' => '/(ab)(?<=\g-1)x/', 'expected' => [2, 2]];
        yield 'a numbered back reference' => ['pattern' => '/(ab)(?<=\g{1})x/', 'expected' => [2, 2]];
        yield 'a group inside a script run' => ['pattern' => '/(*sr:(ab))(?<=\1)c/', 'expected' => [2, 2]];
        yield 'a script run is a group' => ['pattern' => '/(?<=(*sr:ab|cd))x/', 'expected' => [2, 2]];
        yield 'an accept ends the branch' => ['pattern' => '/(?<=a(*ACCEPT)b+)x/', 'expected' => [1, 1]];
        yield 'a fail ends the branch' => ['pattern' => '/(?<=a(*FAIL)bcd)x/', 'expected' => [1, 1]];
        yield 'a condition of one branch' => ['pattern' => '/(?<=(?(1)ab))(x)/', 'expected' => [2, 2]];
    }

    /**
     * Before PCRE2 10.43 a group of variable length has no fixed length
     * even repeated zero times, and a repeat of variable count has none
     * whatever it repeats: the measure ends there.
     */
    #[Test]
    #[DataProvider('provideUnfixedBefore1043')]
    public function test_an_item_of_no_fixed_length_ends_the_measure_before_variable_lengths(string $pattern): void
    {
        [$regex, $lookbehind] = $this->lookbehind($pattern);

        $this->assertTrue((new LookbehindLength(GroupIndex::of($regex->pattern), false, false))->branch($lookbehind->child)[1]);
        $this->assertFalse((new LookbehindLength(GroupIndex::of($regex->pattern), false, true))->branch($lookbehind->child)[1]);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideUnfixedBefore1043(): iterable
    {
        yield 'a group of two lengths repeated zero times' => ['pattern' => '/(?<=(?:a|bc){0}d)x/'];
        yield 'an empty group made optional' => ['pattern' => '/(?<=(?:)?)x/'];
        yield 'a lookbehind counted once or twice' => ['pattern' => '/(?<=(?<=a){1,2})x/'];
        yield 'a call to a group of two lengths' => ['pattern' => '/(?<=(?1))(a|bc)/'];
    }

    /**
     * A group measured once is not measured again: what it ended the
     * measure on holds for each call to it.
     */
    #[Test]
    public function test_a_group_measured_once_still_ends_the_measure_before_variable_lengths(): void
    {
        $regex = RegexParser::create(self::TARGET)->parse('/(?<=(?1))(?<=x(?1))(a(?:)?)/');
        $lookbehinds = NodeFinder::find($regex, static fn (NodeInterface $node): bool => $node instanceof GroupNode && GroupType::LookbehindPositive === $node->type);
        $this->assertCount(2, $lookbehinds);
        $measure = new LookbehindLength(GroupIndex::of($regex->pattern), false, false);

        foreach ($lookbehinds as $lookbehind) {
            $this->assertInstanceOf(GroupNode::class, $lookbehind);
            $this->assertTrue($measure->branch($lookbehind->child)[1], self::text($regex, $lookbehind));
        }
    }

    #[Test]
    #[DataProvider('provideUnbounded')]
    public function test_pcre_finds_no_bound(string $pattern): void
    {
        [$regex, $lookbehind] = $this->lookbehind($pattern);

        $this->assertNull((new LookbehindLength(GroupIndex::of($regex->pattern), false, true))->of($lookbehind->child)[1]);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideUnbounded(): iterable
    {
        yield 'an unbounded repeat' => ['pattern' => '/(?<=a+)x/'];
        // PCRE stops at the first alternative it cannot bound: a later
        // bounded one does not give the alternation a maximum.
        yield 'an unbounded alternative first' => ['pattern' => '/(?<=(?:a+|b))x/'];
        yield 'a grapheme cluster' => ['pattern' => '/(?<=\X)x/'];
        yield 'a call back into the group it measures' => ['pattern' => '/(?<=(a(?1)?))x/'];
        yield 'a back reference into a branch reset' => ['pattern' => '/(?|(a)|(bc))(?<=\1)x/'];
        yield 'a name two groups bear' => ['pattern' => '/(?J)(?<n>a)|(?<n>bc)(?<=\k<n>)x/'];
    }

    #[Test]
    public function test_a_call_into_a_group_being_measured_has_no_bound(): void
    {
        // The validator lists the groups a lookbehind sits in.
        [$regex, $lookbehind] = $this->lookbehind('/(a(?<=(?1)))/');
        $group = NodeFinder::findFirst($regex, static fn (NodeInterface $node): bool => $node instanceof GroupNode && GroupType::Capturing === $node->type);
        $this->assertInstanceOf(GroupNode::class, $group);
        $measure = new LookbehindLength(GroupIndex::of($regex->pattern), false, true);

        $this->assertNull($measure->of($lookbehind->child, [spl_object_id($group) => true])[1]);
    }

    #[Test]
    public function test_the_listeners_hear_what_the_measure_meets(): void
    {
        [$regex, $lookbehind] = $this->lookbehind('/(ab)(?<=(c)(?=d)\1)x/');
        $heard = [];
        $measure = new LookbehindLength(
            GroupIndex::of($regex->pattern),
            false,
            true,
            static function (GroupNode $node, array $expanding) use (&$heard): void {
                $heard[] = 'lookaround '.$node->type->name;
            },
            static function (NodeInterface $body) use (&$heard, $regex): void {
                $heard[] = 'body '.self::text($regex, $body);
            },
            static function (SubroutineNode|BackrefNode $node, array $groups) use (&$heard, $regex): void {
                $heard[] = 'reference '.($node instanceof BackrefNode ? $node->ref : $node->reference).' to '.implode(', ', array_map(static fn (GroupNode $group): string => self::text($regex, $group), $groups));
            },
        );

        $this->assertSame([3, 3], $measure->of($lookbehind->child));
        $this->assertSame(['body c', 'lookaround LookaheadPositive', 'reference \1 to (ab)', 'body ab'], $heard);
    }

    /**
     * pcre2test 10.33 "Max lookbehind": the longest branch measured to its
     * end, a group's too; none past an item of no bound.
     */
    #[Test]
    #[DataProvider('provideLongestBranches')]
    public function test_the_longest_branch_is_the_longest_measured_to_its_end(string $pattern, int $expected): void
    {
        [$regex, $lookbehind] = $this->lookbehind($pattern);
        $measure = new LookbehindLength(GroupIndex::of($regex->pattern), false, true);
        $measure->branch($lookbehind->child);

        $this->assertSame($expected, $measure->longestBranch());
    }

    /**
     * @return iterable<string, array{pattern: string, expected: int}>
     */
    public static function provideLongestBranches(): iterable
    {
        yield 'a group repeated zero times' => ['pattern' => '/(?<=(?:abc|xyz){0}d)x/', 'expected' => 3];
        yield 'nothing measured past an unbounded item' => ['pattern' => '/(?<=a+(?:bcde))x/', 'expected' => 0];
    }

    /**
     * "\C" in UTF-8 mode ends the measure where it stands, which PCRE
     * refuses there; an item of no bound before it ends the measure first.
     */
    #[Test]
    #[DataProvider('provideBackslashCInUtfMode')]
    public function test_backslash_c_in_utf_mode_ends_the_measure_where_it_stands(string $pattern, bool $endsOnIt): void
    {
        $this->assertFalse(@preg_match($pattern, 'x'), $pattern);
        $warning = PcreMessageCodes::read((string) PcreMessageCodes::warningOf($pattern));
        $this->assertSame($endsOnIt, str_starts_with($warning['message'], '\C is not allowed in a lookbehind'), $pattern);

        [$regex, $lookbehind] = $this->lookbehind($pattern);
        [$length, , , $singleByte] = (new LookbehindLength(GroupIndex::of($regex->pattern), true, true))->branch($lookbehind->child);

        $this->assertNull($length[1], $pattern);
        $this->assertSame($endsOnIt, $singleByte, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, endsOnIt: bool}>
     */
    public static function provideBackslashCInUtfMode(): iterable
    {
        yield 'between two letters' => ['pattern' => '/(*UTF)(?<=a\Cb)x/', 'endsOnIt' => true];
        yield 'after a repeat of no bound' => ['pattern' => '/(*UTF)(?<=a+\C)x/', 'endsOnIt' => false];
    }

    /**
     * Without UTF-8 mode "\C" is one byte long.
     */
    #[Test]
    public function test_backslash_c_without_utf_mode_is_one_byte_long(): void
    {
        $pattern = '/(?<=a\Cb)x/';
        $this->assertSame(1, preg_match($pattern, 'aZbx'));
        [$regex, $lookbehind] = $this->lookbehind($pattern);

        $this->assertSame([[3, 3], false, null, false], (new LookbehindLength(GroupIndex::of($regex->pattern), false, true))->branch($lookbehind->child));
    }

    /**
     * One measure walks 10,000 branches at most, whatever calls they hold;
     * past them a branch has no bound. A pattern PCRE compiles has at most
     * 2,001 branches measured for its lookbehinds, so never reaches it.
     */
    #[Test]
    public function test_one_measure_walks_ten_thousand_branches_at_most(): void
    {
        $pattern = '/(?<=ab)x/';
        $this->assertSame(0, preg_match($pattern, 'x'));
        $this->assertSame(1, preg_match($pattern, 'abx'));
        [$regex, $lookbehind] = $this->lookbehind($pattern);
        $measure = new LookbehindLength(GroupIndex::of($regex->pattern), false, true);

        $measured = [];
        for ($branch = 1; $branch <= 10000; $branch++) {
            $measured[] = $measure->branch($lookbehind->child);
        }

        $this->assertSame(array_fill(0, 10000, [[2, 2], false, null, false]), $measured);
        $this->assertSame([[0, null], false, null, false], $measure->branch($lookbehind->child));
        $this->assertSame(2, $measure->longestBranch());
    }

    /**
     * @return array{RegexNode, GroupNode}
     */
    private function lookbehind(string $pattern): array
    {
        $regex = RegexParser::create(self::TARGET)->parse($pattern);
        $lookbehind = NodeFinder::findFirst($regex, static fn (NodeInterface $node): bool => $node instanceof GroupNode && GroupType::LookbehindPositive === $node->type);
        $this->assertInstanceOf(GroupNode::class, $lookbehind);

        return [$regex, $lookbehind];
    }

    private static function text(RegexNode $regex, NodeInterface $node): string
    {
        return substr((string) $regex->source, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
    }
}
