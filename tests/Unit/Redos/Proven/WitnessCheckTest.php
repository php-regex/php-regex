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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\AttemptWeight;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\WitnessCheck;
use PHPRegex\Redos\Backtrack\WitnessCost;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the proof asks of the running engine about one attempt of a witness,
 * each answer beside the call of preg_match() it stands for: whether it
 * matches, gets to an item, or ends past a byte (WitnessCheck), and what it
 * costs as the pump is repeated, beside the steps counted on the same texts
 * (WitnessCost).
 */
final class WitnessCheckTest extends TestCase
{
    use InstalledLocales;

    #[Test]
    public function test_reaches_says_whether_the_match_of_the_attempt_ends_at_the_byte_or_past_it(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)a+/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the attempt after the "x" matches.');
        $this->assertSame(['aa', 1], $matches[0], 'Oracle: it matches "aa", from byte 1 to byte 3.');
        $this->assertSame(0, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)a+/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 0), 'Oracle: the attempt at the "x" fails.');

        $check = new WitnessCheck('/(?<=x)a+/', new Budget(250_000, 1));
        $this->assertTrue($check->reaches('xaa!', 1, 2, false));
        $this->assertTrue($check->reaches('xaa!', 1, 3, false));
        $this->assertFalse($check->reaches('xaa!', 1, 4, false));
        $this->assertFalse($check->reaches('xaa!', 0, 0, false));
    }

    #[Test]
    public function test_reaches_counts_from_where_a_match_ends_not_from_where_it_is_reported_to_start(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)a\Ka+/A', 'xaaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the attempt after the "x" matches.');
        $this->assertSame(['aa', 2], $matches[0], 'Oracle: it reports "aa" from byte 2, and ends at byte 4.');

        $check = new WitnessCheck('/(?<=x)a\Ka+/', new Budget(250_000, 1));
        $this->assertTrue($check->reaches('xaaa!', 1, 4, false));
        $this->assertFalse($check->reaches('xaaa!', 1, 5, false));
    }

    #[Test]
    public function test_reaches_asks_the_retry_where_the_witness_stands_for_it(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)(?<=x)(?:|a+)/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the attempt after the "x" matches.');
        $this->assertSame(['', 1], $matches[0], 'Oracle: it matches empty.');
        $this->assertSame(1, preg_match('/(*NOTEMPTY_ATSTART)(*NO_JIT)(*NO_START_OPT)(?<=x)(?:|a+)/A', 'xaa!', $matches, \PREG_OFFSET_CAPTURE, 1), 'Oracle: the retry after the "x" matches.');
        $this->assertSame(['aa', 1], $matches[0], 'Oracle: it refuses the empty match and takes "aa".');

        $check = new WitnessCheck('/(?<=x)(?:|a+)/', new Budget(250_000, 1));
        $this->assertFalse($check->reaches('xaa!', 1, 3, false));
        $this->assertTrue($check->reaches('xaa!', 1, 3, true));
    }

    /**
     * The pattern moves to no other delimiter and to no bracket pair: the
     * class holds the \x01 byte itself and the closer of each pair. The
     * engine is then not asked, and nothing is said to be reached.
     */
    #[Test]
    public function test_reaches_nothing_where_no_delimiter_is_left_for_the_verbs(): void
    {
        $pattern = "_a|[\x01#~%!@;,)}>[]_";
        $this->assertSame(1, preg_match($pattern, 'a'), 'Oracle: the pattern matches "a".');

        $check = new WitnessCheck($pattern, new Budget(250_000, 1));
        $this->assertNull($check->matches('a', 0, false));
        $this->assertFalse($check->reaches('a', 0, 0, false));
    }

    /**
     * The engine is asked with a group just before the item, which ends the
     * match where what follows is the rest of the subject, and sets the
     * mark "arrived": the attempt gets to the item only where the match
     * carries that mark. A match that ends where the head does another way
     * carries none.
     *
     * @param list<int> $rest
     */
    #[Test]
    #[DataProvider('provideArrivals')]
    public function test_arrives_where_the_match_carries_the_mark_of_the_group_before_the_item(string $pattern, string $head, array $rest, int $offset, int $item, string $asked, bool $arrives): void
    {
        $subject = $head.implode('', array_map(\chr(...), $rest));
        $this->assertSame(1, preg_match($asked, $subject, $matches, \PREG_OFFSET_CAPTURE, $offset), \sprintf('Oracle: %s matches %s.', $asked, json_encode($subject)));
        $this->assertSame(\strlen($head), $matches[0][1] + \strlen($matches[0][0]), \sprintf('Oracle: the match of %s ends where %s does.', $asked, json_encode($head)));
        $this->assertSame($arrives ? 'arrived' : null, $matches['MARK'] ?? null, \sprintf('Oracle: the mark %s leaves.', $asked));

        $this->assertSame($arrives, (new WitnessCheck($pattern, new Budget(250_000, 1)))->arrives($head, $rest, $offset, $item, false, false), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, head: string, rest: list<int>, offset: int, item: int, asked: string, arrives: bool}>
     */
    public static function provideArrivals(): iterable
    {
        yield 'the loop after a lookbehind' => ['pattern' => '/(?<=x)(?:a|a)*$/', 'head' => 'x', 'rest' => [0x61, 0x61, 0x61, 0x61, 0x21], 'offset' => 1, 'item' => 6, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?<=x)(?(?=\x{61}\x{61}\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$/A', 'arrives' => true];
        // The first branch matches the "a" before the second is tried.
        yield 'a branch before the item' => ['pattern' => '/a|(?=b)a/', 'head' => 'a', 'rest' => [], 'offset' => 0, 'item' => 7, 'asked' => '/(*NO_JIT)(*NO_START_OPT)a|(?=b)(?(?=\z)(*MARK:arrived)(*ACCEPT))a/A', 'arrives' => false];
        // The lookahead fails on the "!", and the empty branch matches.
        yield 'an empty branch beside a lookahead that fails' => ['pattern' => '/x(?:(?=a*$)(?:a|a)*$|)/', 'head' => 'x', 'rest' => [0x61, 0x61, 0x61, 0x61, 0x21], 'offset' => 0, 'item' => 11, 'asked' => '/(*NO_JIT)(*NO_START_OPT)x(?:(?=a*$)(?(?=\x{61}\x{61}\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$|)/A', 'arrives' => false];
        yield 'an empty branch beside a lookahead that holds' => ['pattern' => '/x(?:(?=a*$)(?:a|a)*$|)/', 'head' => 'x', 'rest' => [0x61, 0x61, 0x61, 0x61], 'offset' => 0, 'item' => 11, 'asked' => '/(*NO_JIT)(*NO_START_OPT)x(?:(?=a*$)(?(?=\x{61}\x{61}\x{61}\x{61}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$|)/A', 'arrives' => true];
        // Written inside a quote, the group would be read as characters:
        // "\E" ends the quote before it, and "\Q" opens it again after.
        yield 'an item after a quote' => ['pattern' => '/(?<=\Qx\E)(?:a|a)*$/', 'head' => 'x', 'rest' => [0x61, 0x61, 0x21], 'offset' => 1, 'item' => 10, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?<=\Qx\E)(?(?=\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$/A', 'arrives' => true];
        yield 'an item before a quote left open' => ['pattern' => '/(?<=x)a*\Qa$/', 'head' => 'x', 'rest' => [0x61, 0x61, 0x21], 'offset' => 1, 'item' => 6, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?<=x)(?(?=\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))a*\Qa$/A', 'arrives' => true];
        yield 'the first character of a quote' => ['pattern' => '/(?<=x)\Qa.\E+$/', 'head' => 'x', 'rest' => [0x61, 0x2E, 0x21], 'offset' => 1, 'item' => 8, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?<=x)\Q\E(?(?=\x{61}\x{2e}\x{21}\z)(*MARK:arrived)(*ACCEPT))\Qa.\E+$/A', 'arrives' => true];
        yield 'the last character of a quote, repeated' => ['pattern' => '/(?<=x)\Qa.\E+$/', 'head' => 'xa', 'rest' => [0x2E, 0x2E, 0x21], 'offset' => 1, 'item' => 9, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?<=x)\Qa\E(?(?=\x{2e}\x{2e}\x{21}\z)(*MARK:arrived)(*ACCEPT))\Q.\E+$/A', 'arrives' => true];
        yield 'a character of a quote left open' => ['pattern' => '/(?<=x)\Qa./', 'head' => 'xa', 'rest' => [0x2E, 0x21], 'offset' => 1, 'item' => 9, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?<=x)\Qa\E(?(?=\x{2e}\x{21}\z)(*MARK:arrived)(*ACCEPT))\Q./A', 'arrives' => true];
        // Neither a backslash that is escaped nor a comment opens a quote.
        yield 'an item after an escaped backslash and a "Q"' => ['pattern' => '/(?<=\\\\Q)(?:a|a)*$/', 'head' => '\\Q', 'rest' => [0x61, 0x61, 0x21], 'offset' => 2, 'item' => 8, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?<=\\\\Q)(?(?=\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$/A', 'arrives' => true];
        yield 'an item after a comment that holds "\Q"' => ['pattern' => '/(?#\Q)(?<=x)(?:a|a)*$/', 'head' => 'x', 'rest' => [0x61, 0x61, 0x21], 'offset' => 1, 'item' => 12, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?#\Q)(?<=x)(?(?=\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$/A', 'arrives' => true];
        // The lookahead asks for a quoted "b" the subject does not hold.
        yield 'an empty branch beside a quoted lookahead that fails' => ['pattern' => '/x(?:(?=\Qb\E)(?:a|a)*$|)/', 'head' => 'x', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 14, 'asked' => '/(*NO_JIT)(*NO_START_OPT)x(?:(?=\Qb\E)(?(?=\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$|)/A', 'arrives' => false];
    }

    /**
     * An item a quantifier repeats is got to once a round. Told where the
     * item ends, the engine is asked with the group in the quantifier's
     * reach, in a group of its own with the item after it: "a+" is asked
     * as "(?:<group>(?:a))+", and the attempt that read one "a" of the run
     * gets to the item again. Before the quantifier alone, the group is
     * read once, where the run starts.
     *
     * @param list<int> $rest
     */
    #[Test]
    #[DataProvider('provideArrivalsAtARound')]
    public function test_arrives_at_each_round_of_the_quantifier_on_the_item(string $pattern, string $head, array $rest, int $offset, int $item, int $end, string $asked, bool $arrives, bool $before): void
    {
        $subject = $head.implode('', array_map(\chr(...), $rest));
        $group = '(?(?='.implode('', array_map(static fn (int $character): string => \sprintf('\x{%x}', $character), $rest)).'\z)(*MARK:arrived)(*ACCEPT))';
        $asked = '/(*NO_JIT)(*NO_START_OPT)'.str_replace('<group>', $group, $asked).'/A';
        preg_match($asked, $subject, $matches, \PREG_OFFSET_CAPTURE, $offset);
        $this->assertSame(\PREG_NO_ERROR, preg_last_error(), \sprintf('Oracle: %s runs on %s.', $asked, json_encode($subject)));
        $this->assertSame($arrives ? ['arrived', \strlen($head)] : [null, null], [$matches['MARK'] ?? null, isset($matches['MARK']) ? $matches[0][1] + \strlen($matches[0][0]) : null], \sprintf('Oracle: the mark %s leaves, and where its match ends.', $asked));

        $check = new WitnessCheck($pattern, new Budget(250_000, 1));
        $this->assertSame($arrives, $check->arrives($head, $rest, $offset, $item, false, false, $end), $pattern);
        $this->assertSame($before, $check->arrives($head, $rest, $offset, $item, false, false), $pattern.', the group before the quantifier');
    }

    /**
     * @return iterable<string, array{pattern: string, head: string, rest: list<int>, offset: int, item: int, end: int, asked: string, arrives: bool, before: bool}>
     */
    public static function provideArrivalsAtARound(): iterable
    {
        yield 'the first round of a run' => ['pattern' => '/^(?=a)a+a+x/', 'head' => '', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 6, 'end' => 7, 'asked' => '^(?=a)(?:<group>(?:a))+a+x', 'arrives' => true, 'before' => true];
        yield 'the second round of a run' => ['pattern' => '/^(?=a)a+a+x/', 'head' => 'a', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 6, 'end' => 7, 'asked' => '^(?=a)(?:<group>(?:a))+a+x', 'arrives' => true, 'before' => false];
        yield 'a round past the ones the quantifier asks for' => ['pattern' => '/^(?=a)a{2,}a+x/', 'head' => 'aaa', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 6, 'end' => 7, 'asked' => '^(?=a)(?:<group>(?:a)){2,}a+x', 'arrives' => true, 'before' => false];
        yield 'a round of a lazy run' => ['pattern' => '/^(?=a)a+?a+x/', 'head' => 'aa', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 6, 'end' => 7, 'asked' => '^(?=a)(?:<group>(?:a))+?a+x', 'arrives' => true, 'before' => false];
        yield 'a round of a class' => ['pattern' => '/^(?=a)[^b]+a+x/', 'head' => 'aa', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 6, 'end' => 10, 'asked' => '^(?=a)(?:<group>(?:[^b]))+a+x', 'arrives' => true, 'before' => false];
        yield 'no round, the lookahead failing' => ['pattern' => '/^(?:(?=b)a+a+x|a*)/', 'head' => 'a', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 9, 'end' => 10, 'asked' => '^(?:(?=b)(?:<group>(?:a))+a+x|a*)', 'arrives' => false, 'before' => false];
        yield 'no round, the quantifier stopping short' => ['pattern' => '/^(?=a)a{1,2}x/', 'head' => 'aa', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 6, 'end' => 7, 'asked' => '^(?=a)(?:<group>(?:a)){1,2}x', 'arrives' => false, 'before' => false];
        // A quantifier after a quote repeats its last character.
        yield 'a round of a quoted character' => ['pattern' => '/^(?=a)\Qa\E+a+x/', 'head' => 'aa', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 8, 'end' => 9, 'asked' => '^(?=a)\Q\E(?:<group>\Qa\E)+a+x', 'arrives' => true, 'before' => false];
        yield 'a round of the last character of a quote' => ['pattern' => '/^(?=a)\Qa.\E+\.+x/', 'head' => 'a..', 'rest' => [0x2E, 0x2E, 0x21], 'offset' => 0, 'item' => 9, 'end' => 10, 'asked' => '^(?=a)\Qa\E(?:<group>\Q.\E)+\.+x', 'arrives' => true, 'before' => false];
        yield 'the first character of a quote in a loop' => ['pattern' => '/^(?=a)(?:\Qa.\E)+x/', 'head' => 'a.', 'rest' => [0x61, 0x2E, 0x21], 'offset' => 0, 'item' => 11, 'end' => 12, 'asked' => '^(?=a)(?:\Q\E(?:<group>\Qa\E)\Q.\E)+x', 'arrives' => true, 'before' => true];
        yield 'a character of a quote left open' => ['pattern' => '/^(?=a)\Qa./', 'head' => 'a', 'rest' => [0x2E, 0x21], 'offset' => 0, 'item' => 9, 'end' => 10, 'asked' => '^(?=a)\Qa\E(?:<group>\Q.\E)', 'arrives' => true, 'before' => true];
        yield 'a round of a run after a quote' => ['pattern' => '/^(?=\Qa\E)a+a+x/', 'head' => 'aa', 'rest' => [0x61, 0x61, 0x21], 'offset' => 0, 'item' => 10, 'end' => 11, 'asked' => '^(?=\Qa\E)(?:<group>(?:a))+a+x', 'arrives' => true, 'before' => false];
    }

    /**
     * The retry after an empty match refuses an empty match where it
     * starts: where the head ends there, the group reads the rest before
     * it ends the match, and the retry itself is asked. With the mark, it
     * got to the item past any empty success. "(?:(?=a*$)(?:a|a)*$|)"
     * fails at once: its lookahead fails on the "!", and the empty branch
     * is refused.
     *
     * @param array{string, int}|null $match
     */
    #[Test]
    #[DataProvider('provideRetriesWhoseHeadEndsAtTheirStart')]
    public function test_arrives_asks_the_retry_whose_head_ends_at_its_start(string $pattern, int $item, string $asked, int $found, ?array $match, ?string $mark, bool $arrives): void
    {
        $this->assertSame($found, preg_match($asked, 'aaaa!', $matches, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: whether %s matches "aaaa!".', $asked));
        $this->assertSame([$match, $mark], [$matches[0] ?? null, $matches['MARK'] ?? null], \sprintf('Oracle: what %s matches, and the mark it leaves.', $asked));

        $this->assertSame($arrives, (new WitnessCheck($pattern, new Budget(250_000, 1)))->arrives('', [0x61, 0x61, 0x61, 0x61, 0x21], 0, $item, false, true), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, item: int, asked: string, found: int, match: array{string, int}|null, mark: string|null, arrives: bool}>
     */
    public static function provideRetriesWhoseHeadEndsAtTheirStart(): iterable
    {
        $rest = '\x{61}\x{61}\x{61}\x{61}\x{21}';

        yield 'the loop before an empty branch' => ['pattern' => '/(?:(?=a)(?:a|a)*$|)/', 'item' => 8, 'asked' => '/(*NOTEMPTY_ATSTART)(*NO_JIT)(*NO_START_OPT)(?:(?=a)(?(?='.$rest.'\z)(*MARK:arrived)'.$rest.'(*ACCEPT))(?:a|a)*$|)/A', 'found' => 1, 'match' => ['aaaa!', 0], 'mark' => 'arrived', 'arrives' => true];
        yield 'the loop after an empty branch' => ['pattern' => '/(?:|(?=a)(?:a|a)*$)/', 'item' => 9, 'asked' => '/(*NOTEMPTY_ATSTART)(*NO_JIT)(*NO_START_OPT)(?:|(?=a)(?(?='.$rest.'\z)(*MARK:arrived)'.$rest.'(*ACCEPT))(?:a|a)*$)/A', 'found' => 1, 'match' => ['aaaa!', 0], 'mark' => 'arrived', 'arrives' => true];
        yield 'a run another branch reads' => ['pattern' => '/(?:(?<=!!)(?:\w|a)+$|a*)/m', 'item' => 10, 'asked' => '/(*NOTEMPTY_ATSTART)(*NO_JIT)(*NO_START_OPT)(?:(?<=!!)(?(?='.$rest.'\z)(*MARK:arrived)'.$rest.'(*ACCEPT))(?:\w|a)+$|a*)/mA', 'found' => 1, 'match' => ['aaaa', 0], 'mark' => null, 'arrives' => false];
        yield 'a lookahead beside an empty branch' => ['pattern' => '/(?:(?=a*$)(?:a|a)*$|)/', 'item' => 10, 'asked' => '/(*NOTEMPTY_ATSTART)(*NO_JIT)(*NO_START_OPT)(?:(?=a*$)(?(?='.$rest.'\z)(*MARK:arrived)'.$rest.'(*ACCEPT))(?:a|a)*$|)/A', 'found' => 0, 'match' => null, 'mark' => null, 'arrives' => false];
    }

    /**
     * A pattern that sets the mark "arrived" itself leaves no way to tell
     * the group's match from its own: the engine is not asked. Here the
     * first branch matches the "a" with that mark.
     */
    #[Test]
    public function test_arrives_says_nothing_where_the_pattern_sets_the_mark_of_the_group(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)(*:arrived)a|(?=b)(?(?=\z)(*MARK:arrived)(*ACCEPT))a/A', 'a', $matches, \PREG_OFFSET_CAPTURE), 'Oracle: the attempt matches.');
        $this->assertSame(['a', 0], $matches[0], 'Oracle: it matches the "a" through the first branch.');
        $this->assertSame('arrived', $matches['MARK'], 'Oracle: with the mark of the first branch.');

        $this->assertNull((new WitnessCheck('/(*:arrived)a|(?=b)a/', new Budget(250_000, 1)))->arrives('a', [], 0, 18, false, false));
    }

    /**
     * Past the budget the engine is not asked: whether the attempt gets to
     * the item stays unknown, as for a pattern it cannot be asked about.
     */
    #[Test]
    public function test_arrives_says_nothing_once_the_budget_is_spent(): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)(*NO_START_OPT)a(?:(?(?=aa\z)(*MARK:arrived)(*ACCEPT))(?:a))+/A', 'aaaa', $matches), 'Oracle: the attempt gets to the item.');
        $this->assertSame('arrived', $matches['MARK'] ?? null, 'Oracle: with the mark of the group.');

        $this->assertTrue((new WitnessCheck('/aa+/', new Budget(250_000, 1)))->arrives('aa', [0x61, 0x61], 0, 1, false, false, 2));
        $this->assertNull((new WitnessCheck('/aa+/', new Budget(1, 1)))->arrives('aa', [0x61, 0x61], 0, 1, false, false, 2));
    }

    /**
     * The group holds a colon, braces and "=": a pattern between one of
     * them would end inside it. The engine is asked with the pattern
     * between a delimiter its body does not hold, and not asked where the
     * body holds every one.
     *
     * @param list<int> $rest
     */
    #[Test]
    #[DataProvider('provideDelimitersTheGroupHolds')]
    public function test_arrives_moves_the_pattern_to_a_delimiter_the_group_does_not_hold(string $pattern, string $head, array $rest, int $offset, int $item, ?bool $arrives): void
    {
        $subject = $head.implode('', array_map(\chr(...), $rest));
        $this->assertSame(1, preg_match($pattern, $subject, $matches, 0, $offset), \sprintf('Oracle: %s compiles and matches %s.', $pattern, json_encode($subject)));

        $this->assertSame($arrives, (new WitnessCheck($pattern, new Budget(250_000, 1)))->arrives($head, $rest, $offset, $item, false, false), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, head: string, rest: list<int>, offset: int, item: int, arrives: bool|null}>
     */
    public static function provideDelimitersTheGroupHolds(): iterable
    {
        $rest = [0x61, 0x61, 0x61, 0x61, 0x21];

        yield 'colons' => ['pattern' => ':(?<=x)(a|a)*:', 'head' => 'x', 'rest' => $rest, 'offset' => 1, 'item' => 6, 'arrives' => true];
        yield 'closing braces' => ['pattern' => '}(?<=x)(?:a|a)*}', 'head' => 'x', 'rest' => $rest, 'offset' => 1, 'item' => 6, 'arrives' => true];
        yield 'equals signs' => ['pattern' => '=(?<!y)(?:a|a)*=', 'head' => 'x', 'rest' => $rest, 'offset' => 1, 'item' => 6, 'arrives' => true];
        // The braces pair: the group's are balanced.
        yield 'a pair of braces' => ['pattern' => '{(?<=x)(?:a|a)*}', 'head' => 'x', 'rest' => $rest, 'offset' => 1, 'item' => 6, 'arrives' => true];
        yield 'colons, the body holding every other delimiter' => ['pattern' => ":(?<=x)(a|a)*|[\x01#~%!@;,]:", 'head' => 'x', 'rest' => $rest, 'offset' => 1, 'item' => 6, 'arrives' => null];
    }

    /**
     * The engine is asked under the limits PHP sets by default, whatever
     * the ini says. Past the "x" of "(?<=x)(?:a|a)*$", the group ends the
     * match at once, which a backtrack or recursion limit of 2 leaves no
     * room for. The attempt of "(?:a|a)*(?=b)b|(?=a)(?:a|a)*$" tries the
     * lookahead after each way through 18 "a", 1,572,863 steps, before its
     * second branch gets to the loop: a backtrack limit of 100,000,000 lets
     * it get there, the default one gives up first, and there is no
     * arrival.
     */
    #[Test]
    public function test_arrives_is_asked_under_the_limits_php_sets_by_default(): void
    {
        $reached = '/(*NO_JIT)(*NO_START_OPT)(?<=x)(?(?=\x{61}\x{61}\x{61}\x{61}\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$/A';
        $exhausted = '/(*NO_JIT)(*NO_START_OPT)(?:a|a)*(?=b)b|(?=a)(?(?='.str_repeat('\x{61}', 18).'\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$/A';
        $run = str_repeat('a', 18);
        $previous = ['pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'), 'pcre.recursion_limit' => ini_get('pcre.recursion_limit')];
        $engine = [];
        $answers = [];

        try {
            foreach (['pcre.backtrack_limit', 'pcre.recursion_limit'] as $setting) {
                ini_set('pcre.backtrack_limit', '1000000');
                ini_set('pcre.recursion_limit', '100000');
                ini_set($setting, '2');
                $engine[$setting] = [@preg_match($reached, 'xaaaa!', $matches, 0, 1), preg_last_error()];
                $answers[$setting] = (new WitnessCheck('/(?<=x)(?:a|a)*$/', new Budget(250_000, 1)))->arrives('x', [0x61, 0x61, 0x61, 0x61, 0x21], 1, 6, false, false);
            }

            ini_set('pcre.recursion_limit', '100000');
            ini_set('pcre.backtrack_limit', '100000000');
            $engine['a higher backtrack limit'] = [@preg_match($exhausted, $run.'!', $matches), $matches['MARK'] ?? null, preg_last_error()];
            $answers['a higher backtrack limit'] = (new WitnessCheck('/(?:a|a)*(?=b)b|(?=a)(?:a|a)*$/', new Budget(250_000, 1)))->arrives('', [...array_fill(0, 18, 0x61), 0x21], 0, 20, false, false);
            ini_set('pcre.backtrack_limit', '1000000');
            $engine['the default limits'] = [@preg_match($reached, 'xaaaa!', $matches, 0, 1), @preg_match($exhausted, $run.'!'), preg_last_error()];
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous['pcre.backtrack_limit'] ? '1000000' : $previous['pcre.backtrack_limit']);
            ini_set('pcre.recursion_limit', false === $previous['pcre.recursion_limit'] ? '100000' : $previous['pcre.recursion_limit']);
        }

        $this->assertSame([
            'pcre.backtrack_limit' => [false, \PREG_BACKTRACK_LIMIT_ERROR],
            'pcre.recursion_limit' => [false, \PREG_RECURSION_LIMIT_ERROR],
            'a higher backtrack limit' => [1, 'arrived', \PREG_NO_ERROR],
            'the default limits' => [1, false, \PREG_BACKTRACK_LIMIT_ERROR],
        ], $engine, 'Oracle: what PHP answers on each group under each limit.');

        $this->assertSame(['pcre.backtrack_limit' => true, 'pcre.recursion_limit' => true, 'a higher backtrack limit' => false], $answers);
    }

    /**
     * Whether the item stands in a quote is asked of the engine on the empty
     * subject, under the same limits: twenty-four groups of two empty
     * branches before a "b" have it try 2^24 ways there, which a backtrack
     * limit of 100,000,000 lets it finish.
     */
    #[Test]
    public function test_arrives_asks_where_a_quote_runs_under_the_limits_php_sets_by_default(): void
    {
        $pattern = '/(?:|){24}b|\Qa\E(?:a|a)+$/';
        $limit = ini_get('pcre.backtrack_limit');
        $engine = [];
        $answers = [];

        try {
            foreach (['1000000', '100000000'] as $backtracks) {
                ini_set('pcre.backtrack_limit', $backtracks);
                $engine[] = [@preg_match(PcreInterpreter::pattern('/(*NO_START_OPT)(?:|){24}b|\Q(*X)a\E(?:a|a)+$/'), ''), preg_last_error()];
            }

            $asked = static function (string $backtracks) use ($pattern, &$answers): \Closure {
                return static function () use ($pattern, $backtracks, &$answers): void {
                    ini_set('pcre.backtrack_limit', $backtracks);
                    $answers[$backtracks] = (new WitnessCheck($pattern, new Budget(250_000, 1)))->arrives('', [0x61, 0x61, 0x21], 0, 13, false, false);
                };
            };
            $seconds = CpuClock::leastInTurn(['default' => $asked('1000000'), 'higher' => $asked('100000000')]);
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        $this->assertSame([[false, \PREG_BACKTRACK_LIMIT_ERROR], [0, \PREG_NO_ERROR]], $engine, 'Oracle: the default limit alone stops PHP on the empty subject.');
        $this->assertSame([1000000 => false, 100000000 => false], $answers);
        $this->assertLessThan(4 * $seconds['default'], $seconds['higher'], \sprintf('%.1f ms under the default limit, %.1f ms under a higher one', 1e3 * $seconds['default'], 1e3 * $seconds['higher']));
    }

    /**
     * PHP gives up on an attempt that exhausts the limits it sets by
     * default: one that would get to the item past them never gets there,
     * and there is no arrival. The first branch of
     * "(?:a|a)*(?=b)b|(?=a)(?:a|a)*$" tries the lookahead after each way
     * through 18 "a", 1,572,863 steps, before the second gets to the loop;
     * the first branch of "(?:a|b)*c|a*+(?:!|!)*$" goes 100,001 deep into
     * as many "a" before the second reads them.
     *
     * @param list<int> $rest
     */
    #[Test]
    #[DataProvider('provideAttemptsPastTheLimits')]
    public function test_arrives_nowhere_where_php_gives_up_before_the_item(string $pattern, string $head, array $rest, int $item, string $asked, string $setting, string $raised, int $error): void
    {
        $subject = $head.implode('', array_map(\chr(...), $rest));
        $previous = ['pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'), 'pcre.recursion_limit' => ini_get('pcre.recursion_limit')];

        try {
            ini_set('pcre.backtrack_limit', '1000000');
            ini_set('pcre.recursion_limit', '100000');
            $engine = [@preg_match($asked, $subject, $matches), preg_last_error()];
            ini_set($setting, $raised);
            $engine = [...$engine, @preg_match($asked, $subject, $matches), $matches['MARK'] ?? null];
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous['pcre.backtrack_limit'] ? '1000000' : $previous['pcre.backtrack_limit']);
            ini_set('pcre.recursion_limit', false === $previous['pcre.recursion_limit'] ? '100000' : $previous['pcre.recursion_limit']);
        }

        $this->assertSame([false, $error, 1, 'arrived'], $engine, \sprintf('Oracle: PHP gives up on %s under its default limits, and gets to the item past them.', $asked));

        $this->assertFalse((new WitnessCheck($pattern, new Budget(250_000, 1)))->arrives($head, $rest, 0, $item, false, false), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, head: string, rest: list<int>, item: int, asked: string, setting: string, raised: string, error: int}>
     */
    public static function provideAttemptsPastTheLimits(): iterable
    {
        yield 'the backtrack limit' => ['pattern' => '/(?:a|a)*(?=b)b|(?=a)(?:a|a)*$/', 'head' => '', 'rest' => [...array_fill(0, 18, 0x61), 0x21], 'item' => 20, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?:a|a)*(?=b)b|(?=a)(?(?='.str_repeat('\x{61}', 18).'\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:a|a)*$/A', 'setting' => 'pcre.backtrack_limit', 'raised' => '100000000', 'error' => \PREG_BACKTRACK_LIMIT_ERROR];
        yield 'the recursion limit' => ['pattern' => '/(?:a|b)*c|a*+(?:!|!)*$/', 'head' => str_repeat('a', 100_001), 'rest' => [0x21], 'item' => 13, 'asked' => '/(*NO_JIT)(*NO_START_OPT)(?:a|b)*c|a*+(?(?=\x{21}\z)(*MARK:arrived)(*ACCEPT))(?:!|!)*$/A', 'setting' => 'pcre.recursion_limit', 'raised' => '1000000', 'error' => \PREG_RECURSION_LIMIT_ERROR];
    }

    /**
     * Whether the attempt matches, and up to where, is asked under the
     * limits PHP sets by default as well, whatever the ini says. The
     * attempt of "(?<=x)a+" takes 3 steps, 3 deep, at each start of
     * "xaa!": a backtrack or recursion limit of 2 leaves it no room. The
     * attempt of "(?:a|a)*(?=b)b|a+" tries the lookahead after each way
     * through 18 "a", 1,572,863 steps, before its second branch matches
     * them: a backtrack limit of 100,000,000 lets it match, the default one
     * gives up, and the attempt is neither said to match nor to read the
     * run.
     */
    #[Test]
    public function test_matches_and_reaches_are_asked_under_the_limits_php_sets_by_default(): void
    {
        $pinned = '/(*NO_JIT)(*NO_START_OPT)(?<=x)a+/A';
        $exhausted = '/(*NO_JIT)(*NO_START_OPT)(?:a|a)*(?=b)b|a+/A';
        $run = str_repeat('a', 18);
        $previous = ['pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'), 'pcre.recursion_limit' => ini_get('pcre.recursion_limit')];
        $engine = [];
        $answers = [];

        try {
            foreach (['pcre.backtrack_limit', 'pcre.recursion_limit'] as $setting) {
                ini_set('pcre.backtrack_limit', '1000000');
                ini_set('pcre.recursion_limit', '100000');
                ini_set($setting, '2');
                $engine[$setting] = [@preg_match($pinned, 'xaa!', $matches, 0, 1), @preg_match($pinned, 'xaa!'), preg_last_error()];
                $check = new WitnessCheck('/(?<=x)a+/', new Budget(250_000, 1));
                $answers[$setting] = [$check->matches('xaa!', 1, false), $check->matches('xaa!', 0, false), $check->reaches('xaa!', 1, 3, false)];
            }

            ini_set('pcre.recursion_limit', '100000');
            ini_set('pcre.backtrack_limit', '100000000');
            $engine['a higher backtrack limit'] = [@preg_match($exhausted, $run.'!', $matches, \PREG_OFFSET_CAPTURE), preg_last_error(), $matches[0] ?? null];
            $check = new WitnessCheck('/(?:a|a)*(?=b)b|a+/', new Budget(250_000, 1));
            $answers['a higher backtrack limit'] = [$check->matches($run.'!', 0, false), $check->reaches($run.'!', 0, 18, false)];
            ini_set('pcre.backtrack_limit', '1000000');
            $engine['the default limits'] = [@preg_match($pinned, 'xaa!', $matches, 0, 1), @preg_match($pinned, 'xaa!'), @preg_match($exhausted, $run.'!'), preg_last_error()];
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous['pcre.backtrack_limit'] ? '1000000' : $previous['pcre.backtrack_limit']);
            ini_set('pcre.recursion_limit', false === $previous['pcre.recursion_limit'] ? '100000' : $previous['pcre.recursion_limit']);
        }

        $this->assertSame([
            'pcre.backtrack_limit' => [false, false, \PREG_BACKTRACK_LIMIT_ERROR],
            'pcre.recursion_limit' => [false, false, \PREG_RECURSION_LIMIT_ERROR],
            'a higher backtrack limit' => [1, \PREG_NO_ERROR, [$run, 0]],
            'the default limits' => [1, 0, false, \PREG_BACKTRACK_LIMIT_ERROR],
        ], $engine, 'Oracle: what PHP answers on each attempt under each limit.');

        $this->assertSame([
            'pcre.backtrack_limit' => [true, false, true],
            'pcre.recursion_limit' => [true, false, true],
            'a higher backtrack limit' => [null, false],
        ], $answers);
    }

    /**
     * Each attempt takes what it may last from the budget given, up to half
     * of what one analysis has: the other half is left for the cost. Past
     * it, the check says nothing more, and nothing is proven.
     */
    #[Test]
    #[DataProvider('provideAttemptsAsked')]
    public function test_attempts_are_asked_a_bounded_number_of_times(string $subject, ?bool $answer, int $asked, int $left): void
    {
        $exhausted = null === $answer;
        $this->assertSame($exhausted ? false : 0, @preg_match('/(*NO_JIT)(*NO_START_OPT)(?:a|a)+$/A', $subject), 'Oracle: '.($exhausted ? 'PHP gives up.' : 'the attempt fails.'));

        $budget = new Budget(250_000, 1);
        $check = new WitnessCheck('/(?:a|a)+$/', $budget);
        for ($attempt = 1; $attempt <= $asked; $attempt++) {
            $this->assertSame($answer, $check->matches($attempt.$subject, \strlen((string) $attempt), false));
        }

        // An attempt that matches at once.
        $matched = 0;
        while (true === $check->matches('b'.$matched.'a', 1 + \strlen((string) $matched), false)) {
            $matched++;
        }

        $this->assertSame($left, $matched);

        // What was answered once still is.
        $this->assertSame([$answer, true], [$check->matches('1'.$subject, 1, false), $check->matches('b0a', 2, false)]);

        // Half of the budget is left.
        $budget->step(125_000);
    }

    /**
     * @return iterable<string, array{subject: string, answer: bool|null, asked: int, left: int}>
     */
    public static function provideAttemptsAsked(): iterable
    {
        yield 'short attempts' => ['subject' => 'aab', 'answer' => false, 'asked' => 6_000, 'left' => 19_000];
        yield 'attempts PHP gives up on' => ['subject' => str_repeat('a', 30).'b', 'answer' => null, 'asked' => 15, 'left' => 13_177];
    }

    /**
     * A cost that doubles with each pump exhausts a match limit of 10,000
     * within 32 pumps, one of 80,000 four pumps later, and one of 640,000
     * four pumps later still. The first pumps the lowest limit is exhausted
     * on, and whether the two others are, are measured first.
     */
    #[Test]
    #[DataProvider('provideExponentialTexts')]
    public function test_doubles_where_the_attempt_takes_eight_times_as_many_steps_every_four_pumps(string $pattern, string $prefix, string $pump, string $suffix, bool $withoutMatches, ?int $first, bool $later, bool $doubles): void
    {
        $interpreted = substr_replace($pattern, '(*NO_JIT)(*NO_START_OPT)', 1, 0);
        $exhausted = null;
        for ($pumps = 1; $pumps <= 32 && null === $exhausted; $pumps++) {
            $exhausted = self::exhausts($interpreted, $prefix.str_repeat($pump, $pumps).$suffix, 10_000, $withoutMatches) ? $pumps : null;
        }

        $this->assertSame($first, $exhausted, \sprintf('Oracle: the first pumps %s exhausts a limit of 10,000 on.', $pattern));
        $from = $first ?? 0;
        $this->assertSame($later, null !== $first && self::exhausts($interpreted, $prefix.str_repeat($pump, $from + 4).$suffix, 80_000, $withoutMatches), \sprintf('Oracle: whether %s exhausts a limit of 80,000 four pumps later.', $pattern));
        $this->assertSame($doubles, $later && self::exhausts($interpreted, $prefix.str_repeat($pump, $from + 8).$suffix, 640_000, $withoutMatches), \sprintf('Oracle: whether %s exhausts a limit of 640,000 four pumps later still.', $pattern));

        $this->assertSame($doubles, self::cost($pattern)->on($prefix, $pump, $suffix, $withoutMatches, 0)->doubles(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string, withoutMatches: bool, first: int|null, later: bool, doubles: bool}>
     */
    public static function provideExponentialTexts(): iterable
    {
        yield 'a cost that doubles with each pump' => ['pattern' => '/(?:a|a)+$/', 'prefix' => '', 'pump' => 'aa', 'suffix' => '!', 'withoutMatches' => false, 'first' => 6, 'later' => true, 'doubles' => true];
        yield 'a cost four times as high with each pump' => ['pattern' => '/^(?:a|a)*$/', 'prefix' => '', 'pump' => 'aa', 'suffix' => '!', 'withoutMatches' => false, 'first' => 6, 'later' => true, 'doubles' => true];
        yield 'a cost a thousand times as high with each pump' => ['pattern' => '/^(?:a|a)*$/', 'prefix' => '', 'pump' => 'aaaaaaaaaa', 'suffix' => '!', 'withoutMatches' => false, 'first' => 2, 'later' => true, 'doubles' => true];
        yield 'an attempt that fails at once' => ['pattern' => '/^(?<=b(?=(?:aa|a)+c))./', 'prefix' => 'b', 'pump' => 'aaaa', 'suffix' => '!c', 'withoutMatches' => false, 'first' => null, 'later' => false, 'doubles' => false];
        // Four loops, the last made possessive: the cost grows as the cube of
        // the run.
        yield 'a cost that grows as a power of the run' => ['pattern' => '/^a*a*a*a*b!/', 'prefix' => '', 'pump' => 'aaaa', 'suffix' => '!', 'withoutMatches' => false, 'first' => 10, 'later' => false, 'doubles' => false];
        yield 'a cost that doubles up to nineteen characters' => ['pattern' => '/^(?!.{20})(?:a|a)*$/', 'prefix' => '', 'pump' => 'a', 'suffix' => '!', 'withoutMatches' => false, 'first' => 12, 'later' => true, 'doubles' => false];
        // 262,143 steps on seventeen "a" as on 64: PHP never gives up.
        yield 'a cost that doubles in seventeen copies at most' => ['pattern' => '/^(?:a|a){1,17}c/', 'prefix' => '', 'pump' => 'a', 'suffix' => '!', 'withoutMatches' => false, 'first' => 12, 'later' => true, 'doubles' => false];
        // The search matches empty at the start, and without $matches PHP
        // tries that start again, refusing an empty match there.
        yield 'an empty match, with $matches' => ['pattern' => '/(?:|(?:a|a)*$)/', 'prefix' => '', 'pump' => 'aa', 'suffix' => '!', 'withoutMatches' => false, 'first' => null, 'later' => false, 'doubles' => false];
        yield 'an empty match, without $matches' => ['pattern' => '/(?:|(?:a|a)*$)/', 'prefix' => '', 'pump' => 'aa', 'suffix' => '!', 'withoutMatches' => true, 'first' => 6, 'later' => true, 'doubles' => true];
    }

    /**
     * Four characters a pump: from two pumps to six, the sixth power of the
     * run takes over a hundred times as many steps, more than a cost that
     * doubles with each pump. What tells them apart is that it grows less
     * from each pump to the next.
     */
    #[Test]
    public function test_doubles_is_false_where_the_steps_grow_less_with_each_pump(): void
    {
        $pattern = '/^'.str_repeat('(?:a|b)*?', 6).'c/';
        $steps = [];
        foreach ([1, 2, 3, 4, 5] as $pumps) {
            $steps[] = PcreAttemptSteps::steps(substr_replace(PcreAttemptSteps::pinned($pattern), '(*NO_START_OPT)', 1, 0), str_repeat('aaaa', $pumps).'!');
        }

        $this->assertSame([924, 10_010, 54_264, 201_894, 592_020], $steps, 'Oracle: 11 times as many on two pumps as on one, then 5, 4 and 3 times as many.');

        $this->assertFalse(self::cost($pattern)->on('', 'aaaa', '!', false, 0)->doubles());
    }

    /**
     * The degree is the one the steps grow as: twice the pumps take about
     * two to the degree times as many. They are counted on 32 and 64 pumps
     * where the attempt ends within ten million steps there.
     *
     * @param array{int, int} $steps on so many pumps, then on twice as many
     */
    #[Test]
    #[DataProvider('providePolynomialTexts')]
    public function test_degree_is_the_one_the_steps_grow_as(string $pattern, string $countable, string $prefix, string $pump, string $suffix, int $most, int $pumps, array $steps, int $degree): void
    {
        $counted = substr_replace(PcreAttemptSteps::pinned($countable), '(*NO_START_OPT)', 1, 0);
        $this->assertSame($steps, [
            PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, $pumps).$suffix),
            PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 2 * $pumps).$suffix),
        ], \sprintf('Oracle: the steps of %s on %d then %d pumps.', $pattern, $pumps, 2 * $pumps));

        $this->assertSame($degree, self::cost($pattern, $countable)->on($prefix, $pump, $suffix, false, 0)->degree($most), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, countable: string, prefix: string, pump: string, suffix: string, most: int, pumps: int, steps: array{int, int}, degree: int}>
     */
    public static function providePolynomialTexts(): iterable
    {
        yield 'two runs in a lookahead' => ['pattern' => '/^(?=a*a*\z)\w+/s', 'countable' => '/^(?=a*a*\z)\w+/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '!', 'most' => 2, 'pumps' => 32, 'steps' => [563, 2147], 'degree' => 2];
        yield 'an attempt that fails at once' => ['pattern' => '/(?<!aa(?=a+a+x))./u', 'countable' => '/(?<!aa(?=a+a+x))./u', 'prefix' => 'aa', 'pump' => 'a', 'suffix' => '!x', 'most' => 2, 'pumps' => 32, 'steps' => [3, 3], 'degree' => 1];
        yield 'three runs of four characters a pump' => ['pattern' => '/^a*a*a*b!/', 'countable' => '/^a*a*a*b!/', 'prefix' => '', 'pump' => 'aaaa', 'suffix' => '!', 'most' => 3, 'pumps' => 8, 'steps' => [6546, 47906], 'degree' => 3];
        // The attempt fails at the end of the text: the runs before the "c"
        // cost the square of it, and what follows the "c" nothing.
        yield 'three runs, two of which the text reaches' => ['pattern' => '/^b+.+\w*c/s', 'countable' => '/^b+.+\w*c/s', 'prefix' => 'bc', 'pump' => 'b', 'suffix' => '', 'most' => 3, 'pumps' => 32, 'steps' => [562, 2146], 'degree' => 2];
        // PCRE2 reads the last run in one step from each place the lazy one
        // stops at: the steps of the pattern itself grow as the text.
        yield 'a possessive run, each character counted' => ['pattern' => '/^a.*?a.*+b/', 'countable' => '/^a.*?a(?:.)*+b/', 'prefix' => 'a', 'pump' => 'aa', 'suffix' => '!b', 'most' => 2, 'pumps' => 32, 'steps' => [2277, 8645], 'degree' => 2];
        yield 'two runs of five digits at most' => ['pattern' => '/^(?!\d{5})\d+\d*;/', 'countable' => '/^(?!\d{5})\d+\d*;/', 'prefix' => '', 'pump' => '0', 'suffix' => '!', 'most' => 2, 'pumps' => 32, 'steps' => [3, 3], 'degree' => 1];
        yield 'a run beside a bounded one' => ['pattern' => '/^a*a{1,8}b/', 'countable' => '/^a*a{1,8}b/', 'prefix' => '', 'pump' => 'a', 'suffix' => '!', 'most' => 2, 'pumps' => 32, 'steps' => [230, 486], 'degree' => 1];
    }

    /**
     * Sixty loops take 39,712 steps on three "a", every way to split them,
     * and more than are ever counted on four: what is counted tells three
     * loops, and the cost goes on growing so.
     */
    #[Test]
    public function test_degree_of_loops_by_the_dozen_is_three_at_least(): void
    {
        $pattern = '/^'.str_repeat('a*', 60).'b/';
        $counted = substr_replace(PcreAttemptSteps::pinned($pattern), '(*NO_START_OPT)', 1, 0);
        $steps = [];
        foreach ([0, 1, 2, 3] as $pumps) {
            $steps[] = PcreAttemptSteps::steps($counted, str_repeat('a', $pumps).'!');
        }

        $this->assertSame([2, 62, 1892, 39_712], $steps, 'Oracle: the steps on 0, 1, 2 and 3 "a".');

        $this->assertSame(3, self::cost($pattern)->on('', 'a', '!', false, 0)->degree(60));
    }

    /**
     * More steps on one pump than are ever counted: nothing is said of how
     * they grow.
     */
    #[Test]
    public function test_degree_says_nothing_of_a_text_that_is_long_already(): void
    {
        $prefix = str_repeat('a', 100);
        $this->assertTrue(self::exhausts(PcreAttemptSteps::counted('/^a*a*a*b!/'), $prefix.'a!', 20_000, false), 'Oracle: more than 20,000 steps on one pump.');

        $this->assertSame(0, self::cost('/^a*a*a*b!/')->on($prefix, 'a', '!', false, 0)->degree(3));
    }

    /**
     * The steps the attempt takes on the pumps where it first takes 1,000,
     * and on twelve pumps more, beside those a polynomial of the degree
     * could take there, once some pumps fill what its loops read at least.
     */
    #[Test]
    #[DataProvider('provideCostsBesideADegree')]
    public function test_outgrows_a_polynomial_of_the_degree_where_the_steps_do(string $pattern, int $degree, int $filled, bool $outgrows): void
    {
        $counted = '/(*NO_JIT)'.substr($pattern, 1);
        $pumps = $filled;
        do {
            $steps = PcreAttemptSteps::steps($counted, 'b'.str_repeat('a', ++$pumps).'!c');
        } while ($steps < 1_000);
        $later = PcreAttemptSteps::steps($counted, 'b'.str_repeat('a', $pumps + 12).'!c');
        $this->assertSame($outgrows, $later > 2 * $steps * (($pumps + 12 - $filled) / ($pumps - $filled)) ** $degree, \sprintf('Oracle: %d steps on %d pumps, %d on 12 more.', $steps, $pumps, $later));

        $this->assertSame($outgrows, self::cost($pattern)->on('b', 'a', '!c', false, 0)->outgrows($degree, $filled));
    }

    /**
     * @return iterable<string, array{pattern: string, degree: int, filled: int, outgrows: bool}>
     */
    public static function provideCostsBesideADegree(): iterable
    {
        yield 'an exponential' => ['pattern' => '/^b(?:a|a)*c/', 'degree' => 2, 'filled' => 0, 'outgrows' => true];
        yield 'an exponential, past the first pumps' => ['pattern' => '/^b(?:a|a)*c/', 'degree' => 2, 'filled' => 4, 'outgrows' => true];
        yield 'a polynomial of that degree' => ['pattern' => '/^b[ab]*?(?:a|b)*?(?:a|b)*?(?:a|b)*?c/', 'degree' => 4, 'filled' => 0, 'outgrows' => false];
        yield 'a polynomial of a higher degree' => ['pattern' => '/^b(?:a|b)*?(?:a|b)*?(?:a|b)*?(?:a|b)*?(?:a|b)*?c/', 'degree' => 1, 'filled' => 0, 'outgrows' => true];
        yield 'three loops that read four characters each at least' => ['pattern' => '/^ba{4,}?a{4,}?a{4,}?c/', 'degree' => 3, 'filled' => 12, 'outgrows' => false];
        yield 'fourteen copies that read each character two ways' => ['pattern' => '/^b(?:a|a){0,9}?(?:a|b)*?c/', 'degree' => 1, 'filled' => 9, 'outgrows' => false];
    }

    /**
     * Nothing is counted on a text whose 64 pumps take few steps.
     */
    #[Test]
    public function test_outgrows_asks_once_of_a_text_the_engine_reads_at_once(): void
    {
        $pattern = '/^b(?:a|e)*c/';
        $this->assertLessThan(200, PcreAttemptSteps::steps('/(*NO_JIT)'.substr($pattern, 1), 'b'.str_repeat('a', 64).'!c'), 'Oracle.');

        $this->assertFalse(self::cost($pattern, budget: new Budget(200, 1))->on('b', 'a', '!c', false, 0)->outgrows(2, 0));
    }

    /**
     * PCRE2 looks for the last code unit a match needs before it makes an
     * attempt, up to 5,000 bytes from the start of an anchored search and
     * 5,000,000 of another. One step is enough for a search that makes
     * none.
     */
    #[Test]
    #[DataProvider('provideTextsTriedLate')]
    public function test_the_attempt_is_made_once_the_engine_no_longer_looks_for_what_the_text_lacks(string $pattern, string $prefix, string $suffix, int $start, bool $made, ?int $from): void
    {
        $exhausts = static fn (int $pumps): bool => self::exhausts('/(*NO_JIT)'.substr($pattern, 1), $prefix.str_repeat('a', $pumps).$suffix, 1, false);
        $this->assertSame($made, $exhausts(2_000), 'Oracle: whether an attempt is made on 2,000 "a".');
        $this->assertSame([false, null !== $from], [null !== $from && $exhausts($from - 1), null !== $from && $exhausts($from)], 'Oracle: whether one is made on fewer pumps than those, and on those.');

        $cost = self::cost($pattern)->on($prefix, 'a', $suffix, false, $start);
        $this->assertSame($made, $cost->isMade());
        $this->assertSame(null === $from && !$made ? 1 : 2, $cost->degree(2), 'What the attempt costs, made or not.');
        $paidOn = $made ? 0 : $cost->paidOn(false);
        $this->assertSame($made ? 0 : $from, null === $paidOn ? null : $cost->paidLength(false, $paidOn)->inTheInterpreter(), 'The least pumps it costs from: the first ones where the attempt is made on them.');
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, suffix: string, start: int, made: bool, from: int|null}>
     */
    public static function provideTextsTriedLate(): iterable
    {
        yield 'a text that holds the character' => ['pattern' => '/^a+a+b/', 'prefix' => '', 'suffix' => '!b', 'start' => 0, 'made' => true, 'from' => null];
        yield 'an anchored search' => ['pattern' => '/^a+a+b/', 'prefix' => '', 'suffix' => '!', 'start' => 0, 'made' => false, 'from' => 4_999];
        yield 'an anchored search of a longer prefix' => ['pattern' => '/^xa+a+b/', 'prefix' => 'x', 'suffix' => '', 'start' => 0, 'made' => false, 'from' => 4_999];
        yield 'a search from each start' => ['pattern' => '/a+a+b/', 'prefix' => '', 'suffix' => '!', 'start' => 0, 'made' => false, 'from' => 4_999_999];
        yield 'a search whose first start is not the attempt' => ['pattern' => '/(?<=x)a+a+b/', 'prefix' => 'x', 'suffix' => '!', 'start' => 1, 'made' => false, 'from' => 4_999_999];
        yield 'a text no match starts in' => ['pattern' => '/[bc]a+/', 'prefix' => '', 'suffix' => '', 'start' => 0, 'made' => false, 'from' => null];
    }

    /**
     * PCRE2 looks for the character a match starts with first: the search
     * goes to the "x" and matches there, and the attempt at the start is
     * never made.
     */
    #[Test]
    public function test_an_attempt_is_not_made_where_the_engine_skips_its_start(): void
    {
        $text = str_repeat('a', 25).'!x';
        $this->assertSame([1, 0], [preg_match('/(*NO_JIT)(?!(?:a|a)*$)x/', $text), preg_match('/(*NO_JIT)(?!(?:a|a)*$)x/A', $text)], 'Oracle: neither gives up.');
        $this->assertFalse(@preg_match('/(*NO_JIT)(*NO_START_OPT)(?!(?:a|a)*$)x/A', $text), 'Oracle: the attempt at the start, made, gives up.');

        $cost = self::cost('/(?!(?:a|a)*$)x/')->on('', 'a', '!x', false, 0);
        $this->assertFalse($cost->isMade());
        $this->assertNull($cost->paidOn(true));
        $this->assertNull($cost->paidOn(false));
    }

    /**
     * The first branch matches from the lead on any text long enough to be
     * tried, for no match is shorter than 2,401 bytes: the search ends
     * there, before the attempt that costs.
     */
    #[Test]
    public function test_a_text_the_search_matches_before_the_attempt_is_paid_on_no_length(): void
    {
        $pattern = '/b(a{300})\1{7}|(?<=b)(?:a|a)*c(x{300})\2{7}/';
        $asked = '/(*NO_JIT)'.substr($pattern, 1);
        $text = static fn (int $pumps): string => 'b'.str_repeat('a', $pumps).'!';
        $this->assertSame([0, 1, 1], array_map(static fn (int $pumps): int|false => preg_match($asked, $text($pumps)), [2_399, 2_400, 65_536]), 'Oracle: no attempt costs in the search from the lead.');
        $this->assertTrue(self::exhausts($asked, $text(2_500), 1_000_000, false, 1), 'Oracle: the attempt after it does.');

        $cost = self::cost($pattern)->on('b', 'a', '!', false, 1);
        $this->assertFalse($cost->isMade());
        $this->assertNull($cost->paidOn(true));
    }

    /**
     * A length is told where the budget lasts to find it. Past it none is,
     * of a text tried late as of one tried from the first pumps on.
     */
    #[Test]
    #[DataProvider('provideTextsPhpGivesUpOn')]
    public function test_no_length_is_told_once_the_budget_is_spent(string $pattern, string $pump, string $suffix, int $least, int $paidOn): void
    {
        $asked = '/(*NO_JIT)'.substr($pattern, 1);
        $this->assertSame([0, false], [@preg_match($asked, str_repeat($pump, max(0, $least - 1)).$suffix), @preg_match($asked, str_repeat($pump, max(32, $least)).$suffix)], 'Oracle: PHP gives up from there on.');

        $told = static fn (int $steps): int|NoRepetitions => self::cost($pattern, budget: new Budget($steps, 1))->on('', $pump, $suffix, false, 0)->paidLength(true, $paidOn)->inTheInterpreter();
        $this->assertSame([$least, NoRepetitions::NotKnown], [$told(250_000), $told(1)]);
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, suffix: string, least: int, paidOn: int}>
     */
    public static function provideTextsPhpGivesUpOn(): iterable
    {
        yield 'from 5,000 bytes on' => ['pattern' => '/^(?:[^b]+)+b/', 'pump' => '!', 'suffix' => '', 'least' => 5_000, 'paidOn' => 5_000];
        yield 'from the first ones on' => ['pattern' => '/^(?:a|a)*b/', 'pump' => 'a', 'suffix' => '!b', 'least' => 0, 'paidOn' => 0];
    }

    /**
     * The attempt after a lead starts where the search gets to: "\G" holds
     * at the start of the search alone, and an attempt that costs there
     * costs nothing in the search from the first byte.
     */
    #[Test]
    #[DataProvider('provideAttemptsAfterALead')]
    public function test_an_attempt_the_search_never_gets_to_costs_nothing(string $pattern, bool $reached): void
    {
        $subject = 'x'.str_repeat('a', 24).'!';
        $verbs = '(*NO_JIT)(*NO_START_OPT)';
        $this->assertTrue(self::exhausts(substr_replace($pattern, $verbs, 1, 0), $subject, 80_000, false, 1), 'Oracle: a search from byte 1 costs more than 80,000 steps.');
        $this->assertSame($reached, self::exhausts(substr_replace($pattern, $verbs, 1, 0), $subject, 80_000, false), 'Oracle: whether the search from byte 0 does.');

        $this->assertSame($reached, self::cost($pattern)->on('x', 'a', '!', false, 1)->doubles());
    }

    /**
     * @return iterable<string, array{pattern: string, reached: bool}>
     */
    public static function provideAttemptsAfterALead(): iterable
    {
        yield 'after a lookbehind' => ['pattern' => '/(?<=x)(?:a|a)+$/', 'reached' => true];
        yield 'at the start of the search alone' => ['pattern' => '/\G(?:a|a)+$/', 'reached' => false];
    }

    /**
     * The attempt starts inside the pumps, past the prefix, which holds no
     * byte there: PHP 8.5 deprecates ord() of an empty text.
     */
    #[Test]
    public function test_an_attempt_that_starts_past_the_prefix_reads_no_byte_of_it(): void
    {
        $pattern = '/(?<=a)(?:a|a)+$/u';
        $this->assertTrue(self::exhausts('/(*NO_JIT)(*NO_START_OPT)(?<=a)(?:a|a)+$/u', str_repeat('a', 25).'!', 80_000, false), 'Oracle: the search costs more than 80,000 steps.');

        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $pattern);
        $cost = WitnessCost::of($pattern, $pattern, new PcreEngine(), new Budget(250_000, 1), 'C', weight: $weight);
        $deprecated = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecated): bool {
            $deprecated[] = $message;

            return true;
        }, \E_DEPRECATED);

        try {
            $this->assertTrue($cost?->on('', 'a', '!', false, 1)->doubles());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecated);
    }

    #[Test]
    #[DataProvider('provideBoundedCopies')]
    public function test_gives_up_where_php_does_at_its_default_limit(string $pattern, bool $givesUp): void
    {
        $this->assertSame($givesUp, self::exhausts(PcreInterpreter::pattern($pattern), str_repeat('a', 64).'!', 1_000_000, false), 'Oracle: whether PHP gives up on 64 "a" and a "!".');

        $this->assertSame($givesUp, self::cost($pattern)->on('', 'a', '!', false, 0)->givesUp(64));
    }

    /**
     * @return iterable<string, array{pattern: string, givesUp: bool}>
     */
    public static function provideBoundedCopies(): iterable
    {
        yield 'forty copies' => ['pattern' => '/^(?:a|a){1,40}$/', 'givesUp' => true];
        yield 'sixteen copies' => ['pattern' => '/^(?:a|a){1,16}$/', 'givesUp' => false];
        yield 'forty copies before a character the text lacks' => ['pattern' => '/^(?:a|a){1,40}b/', 'givesUp' => false];
    }

    /**
     * Each run takes the most steps it may last from the budget: past it,
     * no more is asked.
     */
    #[Test]
    public function test_runs_draw_on_the_budget_given(): void
    {
        foreach ([24, 25] as $pumps) {
            $this->assertTrue(self::exhausts('/(*NO_JIT)^(?:a|a)+$/', str_repeat('a', $pumps).'!', 1_000_000, false), 'Oracle: PHP gives up on '.$pumps.' "a" and a "!".');
        }

        $budget = new Budget(12_000, 1);
        $cost = self::cost('/^(?:a|a)+$/', budget: $budget)->on('', 'a', '!', false, 0);
        $this->assertTrue($cost->givesUp(24));
        // The same text is not asked about twice, another one is.
        $this->assertTrue($cost->givesUp(24));
        $this->expectException(ModelLimitException::class);
        $cost->givesUp(25);
    }

    #[Test]
    public function test_nothing_is_counted_where_no_delimiter_is_left_for_the_verbs(): void
    {
        $pattern = "_(?:a|a)+\$|[\x01#~%!@;,)}>[]_";
        $this->assertTrue(self::exhausts($pattern, str_repeat('aa', 32).'!', 1_000_000, false), 'Oracle: PHP gives up on 32 "aa" and a "!".');

        $this->assertNull(WitnessCost::of($pattern, $pattern, new PcreEngine(), new Budget(250_000, 1), 'C'));
    }

    /**
     * The engine is asked under the tables of the locale given: "\xE9" is a
     * word character under fr_FR.ISO8859-1, not under C.
     */
    #[Test]
    public function test_the_attempt_runs_under_the_tables_of_the_locale(): void
    {
        $pattern = '/^(?:\w|\xE9)+$/';
        $this->requiresLocale('fr_FR.ISO8859-1', $pattern);
        $subject = str_repeat("\xE9", 24).'!';
        $exhausted = [];
        foreach (['fr_FR.ISO8859-1', 'C'] as $locale) {
            CharacterTables::under($locale, static function () use ($pattern, $subject, $locale, &$exhausted): void {
                $exhausted[$locale] = self::exhausts(PcreInterpreter::pattern($pattern), $subject, 1_000_000, false);
            });
        }

        $this->assertSame(['fr_FR.ISO8859-1' => true, 'C' => false], $exhausted, 'Oracle: PHP gives up on 24 "\xE9" and a "!" under fr_FR.ISO8859-1 alone.');

        $this->assertTrue(self::cost($pattern, locale: 'fr_FR.ISO8859-1')->on('', "\xE9", '!', false, 0)->doubles());
        $this->assertFalse(self::cost($pattern)->on('', "\xE9", '!', false, 0)->doubles());
    }

    private static function cost(string $pattern, ?string $countable = null, string $locale = 'C', ?Budget $budget = null): WitnessCost
    {
        // What a step may last bounds how many are asked on a long text: the
        // analysis reads it from the pattern.
        $weight = AttemptWeight::of(RegexParser::create()->parse($pattern), $countable ?? $pattern);
        $cost = WitnessCost::of($pattern, $countable ?? $pattern, new PcreEngine(), $budget ?? new Budget(250_000, 1), $locale, weight: $weight);
        self::assertNotNull($cost);

        return $cost;
    }

    /**
     * Whether preg_match() gives up on the subject at the backtrack limit.
     */
    private static function exhausts(string $pattern, string $subject, int $limit, bool $withoutMatches, int $offset = 0): bool
    {
        $previous = ini_get('pcre.backtrack_limit');

        try {
            ini_set('pcre.backtrack_limit', (string) $limit);
            $result = $withoutMatches ? @preg_match($pattern, $subject) : @preg_match($pattern, $subject, $matches, 0, $offset);

            return false === $result && \PREG_BACKTRACK_LIMIT_ERROR === preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous ? '1000000' : $previous);
        }
    }
}
