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

use PHPRegex\Automata\Transform\JitEarlyFail;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.35 to 10.42 keeps where the last run of a repeated
 * character ended, and takes a later try that reaches the repeat before
 * that place to fail there. It is wrong where the later try starts the
 * repeat earlier: "/(?:19|1)\d+99/" finds nothing in "1999", which the
 * interpreter, and the JIT from 10.43, find.
 */
final class JitEarlyFailTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * @param string $subject one the JIT of 10.35 to 10.42 reads otherwise than the interpreter
     */
    #[Test]
    #[DataProvider('providePatternsARepeatIsMisreadIn')]
    public function test_a_repeat_a_later_try_may_start_earlier_is_misread(string $pattern, string $subject): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);

        // Oracle: the JIT parts from the interpreter before 10.43 only.
        if (self::runsTheJit()) {
            $this->assertSame(
                !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $read !== JitInAFreshProcess::matches($pattern, $subject),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $this->assertSame(1, JitEarlyFail::misreadRepeats(self::tree($pattern)));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function providePatternsARepeatIsMisreadIn(): iterable
    {
        yield 'after a longer alternative, then a shorter one' => ['pattern' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'the group captures' => ['pattern' => '/(19|1)\d+99/', 'subject' => '1999'];
        yield 'the group is named' => ['pattern' => '/(?<year>19|1)\d+99/', 'subject' => '1999'];
        yield 'the group resets its numbers' => ['pattern' => '/(?|19|1)\d+99/', 'subject' => '1999'];
        yield 'the group is counted once' => ['pattern' => '/(?:19|1){1}\d+99/', 'subject' => '1999'];
        yield 'the group a group holds' => ['pattern' => '/((?:19|1))\d+99/', 'subject' => '1999'];
        yield 'the repeat stands in a group' => ['pattern' => '/(?:19|1)(\d+)99/', 'subject' => '1999'];
        yield 'an alternative is empty' => ['pattern' => '/(b|)b*b/', 'subject' => 'b'];
        yield 'an alternative is an anchor' => ['pattern' => '/(?:b|^)x*b/', 'subject' => 'b'];
        yield 'the shorter alternative starts further on' => ['pattern' => '/(?:abac|b)a*c.d/', 'subject' => 'abaccd'];
        yield 'an atomic group, two characters apart' => ['pattern' => '/(?>abac|b)a*c.d/', 'subject' => 'abaccd'];
        yield 'the repeat is lazy' => ['pattern' => '/(?:19|1)\d+?99/', 'subject' => '1999'];
        yield 'the repeat is possessive' => ['pattern' => '/(a|)b*+a/', 'subject' => 'a'];
        yield 'a count from one' => ['pattern' => '/(?:19|1)\d{1,}99/', 'subject' => '1999'];
        yield 'a class' => ['pattern' => '/(?:19|1)[0-9]+99/', 'subject' => '1999'];
        yield 'a dot' => ['pattern' => '/(?:19|1).+99/', 'subject' => '1999'];
        yield 'any character' => ['pattern' => '/(?:19|1)[\s\S]+99/', 'subject' => '1999'];
        yield 'under u' => ['pattern' => '/(?:é|^)x*é/u', 'subject' => 'é'];
        yield 'in bytes' => ['pattern' => '/(?:é|^)x*é/', 'subject' => 'é'];
        yield 'under i' => ['pattern' => '/(?:b|^)X*b/i', 'subject' => 'b'];
        yield 'an assertion comes first' => ['pattern' => '/\b(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a character comes first' => ['pattern' => '/x(?:19|1)\d+99/', 'subject' => 'x1999'];
        yield 'an empty group between' => ['pattern' => '/(?:19|1)(?:)\d+99/', 'subject' => '1999'];
        yield 'a start of line' => ['pattern' => '/^(?:19|1)\d+99/m', 'subject' => '1999'];
        yield 'a start of line set inside' => ['pattern' => '/(?m)^(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'an empty group before the anchor' => ['pattern' => '/(?:)^(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'no auto-possession' => ['pattern' => '/(*NO_AUTO_POSSESS)(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'another newline' => ['pattern' => '/(*CRLF)(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'four groups deep' => ['pattern' => '/((((?:19|1)\d+)))99/', 'subject' => '1999'];
        yield 'an alternative left once it matched' => ['pattern' => '/(?>9+1|9)91/', 'subject' => '9991'];
        yield 'a character read once between' => ['pattern' => '/(?:19|1)\d{1}\d+99/', 'subject' => '19199'];
        yield 'a lazy repeat in a group counted possessively' => ['pattern' => '/(?:9+?){2}+1/', 'subject' => '9991'];
        yield 'a lazy repeat in an atomic group' => ['pattern' => '/(?>9+?)1/', 'subject' => '991'];
        yield 'under U, a greedy spelling in an atomic group' => ['pattern' => '/(?>9+)1/U', 'subject' => '991'];
    }

    /**
     * Beside the patterns above, what makes the JIT of 10.35 to 10.42 read
     * a pattern as the interpreter does.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('providePatternsNoRepeatIsMisreadIn')]
    public function test_a_repeat_every_try_starts_no_earlier_is_read_right(string $pattern, array $subjects): void
    {
        // Oracle, PCRE2 10.35, 10.39, 10.40, 10.42, 10.43, 10.44 and 10.50:
        // the JIT finds what the interpreter finds.
        if (self::runsTheJit()) {
            foreach ($subjects as $subject) {
                $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), JitInAFreshProcess::matches($pattern, $subject), $subject);
            }
        }

        $this->assertSame(0, JitEarlyFail::misreadRepeats(self::tree($pattern)));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function providePatternsNoRepeatIsMisreadIn(): iterable
    {
        yield 'a group is repeated' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'subjects' => ['1999', '19999']];
        yield 'a repeat of a repeat' => ['pattern' => '/(?:b|^)(?:x*)+b/', 'subjects' => ['b', 'bb']];
        yield 'a group repeated no time between' => ['pattern' => '/(b(?:x){0}|)b*b/', 'subjects' => ['b', 'bb']];
        yield 'the shorter alternative comes first' => ['pattern' => '/(?:1|19)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'the empty alternative comes first' => ['pattern' => '/(?:^|b)x*b/', 'subjects' => ['b', 'bb']];
        yield 'alternatives of one length' => ['pattern' => '/(?:99|19)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'one character apart in an atomic group' => ['pattern' => '/(?>19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'a count from two' => ['pattern' => '/(?:19|1)\d{2,}99/', 'subjects' => ['19999', '199']];
        yield 'a count with an end' => ['pattern' => '/(?:19|1)\d{1,9}99/', 'subjects' => ['1999', '19999']];
        yield 'an optional character' => ['pattern' => '/(?:19|1)\d?99/', 'subjects' => ['1999', '199']];
        yield 'grapheme clusters' => ['pattern' => '/(?:19|1)\X+99/', 'subjects' => ['1999', '19999']];
        yield 'a grapheme cluster between' => ['pattern' => '/(?:19|1)\X\d+99/', 'subjects' => ['1999', '19199']];
        yield 'a line break' => ['pattern' => '/(?:b|^)\R*b/', 'subjects' => ['b', "b\nb"]];
        yield 'a repeated reference between' => ['pattern' => '/(?:19|1)\1*\d+99(x)?/', 'subjects' => ['1999', '19999']];
        yield 'a callout in a pattern whose group captures' => ['pattern' => '/(19|1)\d+99(?C1)/', 'subjects' => ['1999', '19999']];
        yield 'an alternative that sets an option only comes first' => ['pattern' => '/(?:(?i)(?#c)|b)b*b/', 'subjects' => ['b', 'bb']];
        yield 'an optional group' => ['pattern' => '/(?:19|1)?\d+99/', 'subjects' => ['1999', '199']];
        yield 'an optional character between' => ['pattern' => '/(?:19|1)a?\d+99/', 'subjects' => ['1999', '19999']];
        yield 'a repeat between' => ['pattern' => '/9*(?:19|1)\d+99/', 'subjects' => ['1999', '91999']];
        yield 'a lookahead between' => ['pattern' => '/(?:19|1)(?=\d)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'a match starts at the start of the subject' => ['pattern' => '/^(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'the anchor stands in a group' => ['pattern' => '/(?i:^(?:19|1)\d+99)/', 'subjects' => ['1999', '19999']];
        yield 'every alternative is anchored' => ['pattern' => '/\A(?:19|1)\d+99|(^x)/', 'subjects' => ['1999', 'x']];
        yield 'under A' => ['pattern' => '/(?:19|1)\d+99/A', 'subjects' => ['1999', '19999']];
        yield 'm turned off before the anchor' => ['pattern' => '/(?-m)^(?:19|1)\d+99/m', 'subjects' => ['1999', "\n1999"]];
        yield 'without the JIT' => ['pattern' => '/(*NO_JIT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'without the start optimizations' => ['pattern' => '/(*NO_START_OPT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'the group is read again by a reference' => ['pattern' => '/(19|1)\d+99\1?/', 'subjects' => ['1999', '19999']];
        yield 'the group is asked by its number, after relative references' => ['pattern' => '/(19|1)\d+99(x)?\g{-1}?\g{-1}?(?(1)z|)/', 'subjects' => ['1999z', '19999z']];
        yield 'the group is read again by its name' => ['pattern' => '/(?<year>19|1)\d+99\k<year>?/', 'subjects' => ['1999', '19999']];
        yield 'the group is asked by a condition' => ['pattern' => '/(19|1)\d+99(?(1)|x)/', 'subjects' => ['1999', '19999']];
        yield 'five groups deep' => ['pattern' => '/(((((?:19|1)\d+))))99/', 'subjects' => ['1999', '19999']];
        yield 'the last alternative of an atomic group' => ['pattern' => '/(?>1|9*..+)9/', 'subjects' => ['119', '9919']];
        yield 'a greedy repeat alone in an atomic group' => ['pattern' => '/(?>9+)1/', 'subjects' => ['991', '919']];
    }

    /**
     * An edit asks what the item it takes out keeps apart: the brackets, or
     * the item repeated no time, after which the JIT remembers no repeat.
     */
    #[Test]
    #[DataProvider('provideItemsThatStay')]
    public function test_an_item_the_jit_would_misread_a_repeat_without_stays(string $pattern, string $without, string $item, string $subject, bool $stays): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($without), $subject));

        // Oracle: the JIT reads the pattern right, and the one without the
        // item otherwise before 10.43 where the item stays.
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(
                $stays && !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $read !== JitInAFreshProcess::matches($without, $subject),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $offset = strpos($pattern, $item);
        $this->assertIsInt($offset);
        $tree = self::tree($pattern);
        $this->assertSame($stays, JitEarlyFail::ofEdits($tree->pattern, $tree->flags)->needsTheItemAt($offset - 1));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, item: string, subject: string, stays: bool}>
     */
    public static function provideItemsThatStay(): iterable
    {
        yield 'the brackets of the repeat' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'without' => '/(?:19|1)\d+99/', 'item' => '(?:\d)', 'subject' => '1999', 'stays' => true];
        yield 'a repeat of a repeat' => ['pattern' => '/(?:b|^)(?:x*)+b/', 'without' => '/(?:b|^)x*b/', 'item' => '(?:x*)', 'subject' => 'b', 'stays' => true];
        yield 'an optional character, twice or more' => ['pattern' => '/(?:b|^)(?:x?){2,}b/', 'without' => '/(?:b|^)x*b/', 'item' => '(?:x?)', 'subject' => 'b', 'stays' => true];
        yield 'a choice of characters' => ['pattern' => '/(?:19|1)(?:.|\n)+99/', 'without' => '/(?:19|1)[\s\S]+99/', 'item' => '(?:.', 'subject' => '1999', 'stays' => true];
        yield 'an item repeated no time' => ['pattern' => '/(b(?:x){0}|)b*b/', 'without' => '/(b|)b*b/', 'item' => '(?:x)', 'subject' => 'b', 'stays' => true];
        yield 'an item repeated no time before digits, once or twice' => ['pattern' => '/(?:19|1)(?:x){0}(?:\d+){1,2}99/', 'without' => '/(?:19|1)(?:\d+){1,2}99/', 'item' => '(?:x)', 'subject' => '1999', 'stays' => true];
        yield 'an item repeated no time before a repeat of a repeat, twice or more' => ['pattern' => '/(?:b|^)(?:x){0}(?:x*){2,}b/', 'without' => '/(?:b|^)(?:x*){2,}b/', 'item' => '(?:x)', 'subject' => 'b', 'stays' => true];
        yield 'an assertion the match may skip' => ['pattern' => '/(?:b|^)(?=x)?y*b/', 'without' => '/(?:b|^)y*b/', 'item' => '(?=x)', 'subject' => 'b', 'stays' => true];
        yield 'brackets five groups deep' => ['pattern' => '/(?:19|1)(((((?:9)))))\d+99/', 'without' => '/(?:19|1)((((9))))\d+99/', 'item' => '(?:9)', 'subject' => '19999', 'stays' => true];
        yield 'a choice of characters five groups deep' => ['pattern' => '/(?:19|1)(((((?:.|\n)))))\d+99/', 'without' => '/(?:19|1)(((([\s\S]))))\d+99/', 'item' => '(?:.', 'subject' => '19199', 'stays' => true];
        yield 'an empty group five groups deep' => ['pattern' => '/(?:19|1)(((((?:)))))\d+99/', 'without' => '/(?:19|1)(((())))\d+99/', 'item' => '(?:)', 'subject' => '1999', 'stays' => true];
        yield 'brackets in brackets' => ['pattern' => '/(?:19|1)(?:(?:\d))+99/', 'without' => '/(?:19|1)\d+99/', 'item' => '(?:(?:', 'subject' => '1999', 'stays' => true];
        yield 'an item repeated no time after a group of two lengths, repeated' => ['pattern' => '/(?:19|1)(?:9|99)*(?:x){0}\d+99/', 'without' => '/(?:19|1)(?:9|99)*\d+99/', 'item' => '(?:x)', 'subject' => '1999', 'stays' => false];
        yield 'an item repeated no time after a group of two lengths, five groups deep' => ['pattern' => '/(?:19|1)(((((?:9|99)))))(?:x){0}\d+99/', 'without' => '/(?:19|1)(((((?:9|99)))))\d+99/', 'item' => '(?:x)', 'subject' => '19199', 'stays' => false];
        yield 'a repeat of a repeat before an atomic group' => ['pattern' => '/(?:x*)+(?>9*..+|1)9/', 'without' => '/x*(?>9*..+|1)9/', 'item' => '(?:x*)', 'subject' => '119', 'stays' => true];
        yield 'a reference to an empty group' => ['pattern' => '/()(?:19|1)\1\d+99/', 'without' => '/()(?:19|1)\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => true];
        yield 'a repeated reference to an empty group' => ['pattern' => '/()(?:19|1)\1+\d+99/', 'without' => '/()(?:19|1)\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => true];
        yield 'a reference after the repeat, to a group before it' => ['pattern' => '/(\b)(?:19|1)\d+99\1/', 'without' => '/(\b)(?:19|1)\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => true];
        yield 'the first of two references to a group' => ['pattern' => '/()(?:19|1)\1\1\d+99/', 'without' => '/()(?:19|1)\1\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => false];
        yield 'a reference to a group a condition reads too' => ['pattern' => '/(\b)(?:19|1)\d+99\1(?(1)|x)/', 'without' => '/(\b)(?:19|1)\d+99(?(1)|x)/', 'item' => '\1', 'subject' => '1999', 'stays' => false];
        yield 'brackets after the repeat' => ['pattern' => '/(?:1|19)(?:\d)+99(?:9)?/', 'without' => '/(?:1|19)\d+99(?:9)?/', 'item' => '(?:\d)', 'subject' => '1999', 'stays' => false];
        yield 'brackets the match starts before' => ['pattern' => '/(?:9)*(?:19|1)\d+99/', 'without' => '/9*(?:19|1)\d+99/', 'item' => '(?:9)', 'subject' => '1999', 'stays' => false];
        yield 'optional brackets, which leave the repeat after them alone' => ['pattern' => '/(?:19|1)(?:a)?\d+99/', 'without' => '/(?:19|1)a?\d+99/', 'item' => '(?:a)', 'subject' => '1999', 'stays' => false];
    }

    /**
     * One of two items is enough to keep the JIT from remembering the
     * repeat: the one next to it stays, and the other may go.
     */
    #[Test]
    public function test_of_two_items_the_one_next_to_the_repeat_stays(): void
    {
        $pattern = '/(?:19|1)(?:x){0}(?:\d)+99/';

        // Oracle, PCRE2 10.35 to 10.50: either alone keeps the match.
        $kept = [$pattern, '/(?:19|1)(?:\d)+99/', '/(?:19|1)(?:x){0}\d+99/'];
        foreach ([...$kept, '/(?:19|1)\d+99/'] as $read) {
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern($read), '1999'), $read);
        }
        if (self::runsTheJit()) {
            foreach ($kept as $read) {
                $this->assertSame([['1999', 0]], JitInAFreshProcess::matches($read, '1999'), $read);
            }
            $this->assertSame(!PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace), [] === JitInAFreshProcess::matches('/(?:19|1)\d+99/', '1999'));
        }

        $tree = self::tree($pattern);
        $edits = JitEarlyFail::ofEdits($tree->pattern, $tree->flags);
        $this->assertFalse($edits->needsTheItemAt((int) strpos($pattern, '(?:x)') - 1));
        $this->assertTrue($edits->needsTheItemAt((int) strpos($pattern, '(?:\d)') - 1));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * What a rule says to take out for a reason of its own, a group that
     * captures nothing, is read with the pattern without it.
     */
    #[Test]
    #[DataProvider('provideCapturesToTakeOut')]
    public function test_a_capture_that_keeps_a_repeat_from_being_remembered_is_told(string $pattern, string $without, string $subject, bool $keeps): void
    {
        // Oracle: the interpreter finds the same text with and without the
        // group, and so does the JIT, but before 10.43 where the group keeps
        // the match.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $other = self::matchesOf(PcreInterpreter::pattern($without), $subject);
        $this->assertIsArray($read);
        $this->assertIsArray($other);
        $this->assertSame($read[0] ?? null, $other[0] ?? null);
        if (self::runsTheJit()) {
            $found = JitInAFreshProcess::matches($pattern, $subject)[0] ?? null;
            $this->assertSame(
                $keeps && !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $found !== (JitInAFreshProcess::matches($without, $subject)[0] ?? null),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $tree = self::tree($pattern);
        $captures = NodeFinder::findInstanceOf($tree, GroupNode::class);
        $capture = array_values(array_filter($captures, static fn (GroupNode $group): bool => GroupType::Capturing === $group->type))[0];
        $written = JitEarlyFail::ofEdits($tree->pattern, $tree->flags);
        $this->assertSame($keeps, JitEarlyFail::ofEdits($tree->pattern, $tree->flags, [$capture])->misreadsMoreThan($written));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, keeps: bool}>
     */
    public static function provideCapturesToTakeOut(): iterable
    {
        yield 'before a repeat after two lengths' => ['pattern' => '/(?:19|1)(9??)\d+99/', 'without' => '/(?:19|1)\d+99/', 'subject' => '1999', 'keeps' => true];
        yield 'before a repeat after the shorter alternative' => ['pattern' => '/(?:1|19)(9??)\d+99/', 'without' => '/(?:1|19)\d+99/', 'subject' => '1999', 'keeps' => false];
        yield 'holding the repeat that loses the match' => ['pattern' => '/(?:19|1)([0-9]*?)\d+99/', 'without' => '/(?:19|1)\d+99/', 'subject' => '1999', 'keeps' => false];
        yield 'after the repeat' => ['pattern' => '/(?:1|19)\d+(9??)99/', 'without' => '/(?:1|19)\d+99/', 'subject' => '1999', 'keeps' => false];
    }

    /**
     * "\d?" before "\d*" may match nothing already; the JIT remembers the
     * first repeat of a pattern that way and not the ones after it.
     */
    #[Test]
    #[DataProvider('provideRunsBeforeARepeat')]
    public function test_a_run_before_a_repeat_may_keep_the_match(string $pattern, string $without, string $subject, int $offset, bool $keeps): void
    {
        // Oracle: the interpreter reads the two alike, and the JIT reads the
        // shorter one otherwise before 10.43 where the run keeps the match.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($without), $subject));
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(
                $keeps && !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $read !== JitInAFreshProcess::matches($without, $subject),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $tree = self::tree($pattern);
        $this->assertSame($keeps, JitEarlyFail::ofEdits($tree->pattern, $tree->flags)->needsTheRunAt($offset));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, offset: int, keeps: bool}>
     */
    public static function provideRunsBeforeARepeat(): iterable
    {
        yield 'an optional digit' => ['pattern' => '/(?:19|1)\d?\d*99/', 'without' => '/(?:19|1)\d*99/', 'subject' => '199', 'offset' => 8, 'keeps' => true];
        yield 'one digit or two' => ['pattern' => '/(?:19|1)\d{1,2}\d*99/', 'without' => '/(?:19|1)\d\d*99/', 'subject' => '1999', 'offset' => 8, 'keeps' => true];
        yield 'two digits or three, counted still' => ['pattern' => '/(?:19|1)\d{2,3}\d*99/', 'without' => '/(?:19|1)\d{2}\d*99/', 'subject' => '19999', 'offset' => 8, 'keeps' => false];
        yield 'an optional group' => ['pattern' => '/(?:19|1)(?:\d)?\d*99/', 'without' => '/(?:19|1)\d*99/', 'subject' => '199', 'offset' => 8, 'keeps' => true];
        yield 'an optional group that looks ahead' => ['pattern' => '/(?:19|1)(?:\d(?!x))?\d*99/', 'without' => '/(?:19|1)\d*99/', 'subject' => '199', 'offset' => 8, 'keeps' => true];
        yield 'a repeated group, once' => ['pattern' => '/(?:19|1)(?:\d)+\d*99/', 'without' => '/(?:19|1)(?:\d)\d*99/', 'subject' => '1999', 'offset' => 8, 'keeps' => true];
        yield 'a group counted from two, twice' => ['pattern' => '/(?:19|1)(?:\d){2,3}\d*99/', 'without' => '/(?:19|1)(?:\d){2}\d*99/', 'subject' => '19199', 'offset' => 8, 'keeps' => true];
        yield 'a lazy repeat before one in an atomic group' => ['pattern' => '/(?>9*?9+?)1/', 'without' => '/(?>9+?)1/', 'subject' => '991', 'offset' => 3, 'keeps' => true];
        yield 'a group repeated lazily before one in an atomic group' => ['pattern' => '/(?>(?:9)*?9+?)1/', 'without' => '/(?>9+?)1/', 'subject' => '991', 'offset' => 3, 'keeps' => true];
        yield 'after alternatives of one length' => ['pattern' => '/(?:19|99)\d?\d*99/', 'without' => '/(?:19|99)\d*99/', 'subject' => '1999', 'offset' => 9, 'keeps' => false];
    }

    #[Test]
    public function test_a_rewrite_misses_more_for_a_target_before_10_43_only(): void
    {
        // Oracle: the interpreter finds "1999" with both, and the JIT with
        // the rewrite from 10.43 only.
        foreach (['/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/'] as $read) {
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern($read), '1999'), $read);
        }
        if (self::runsTheJit()) {
            $this->assertSame([['1999', 0]], JitInAFreshProcess::matches('/(?:19|1)(?:\d)+99/', '1999'));
            $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace), [['1999', 0]] === JitInAFreshProcess::matches('/(?:19|1)\d+99/', '1999'));
        }

        foreach (['10.33', '10.35', '10.39', '10.40', '10.42'] as $release) {
            $this->assertTrue(JitEarlyFail::mayMisread(new PcreTarget(80400, $release)), $release);
        }
        foreach (['10.43', '10.44', '10.50'] as $release) {
            $this->assertFalse(JitEarlyFail::mayMisread(new PcreTarget(80400, $release)), $release);
        }
        $this->assertTrue(JitEarlyFail::mayMisread(null), 'The release unknown.');

        $rewrite = self::tree('/(?:19|1)\d+99/');
        $this->assertTrue(JitEarlyFail::misreadsMoreIn($rewrite, self::tree('/(?:19|1)(?:\d)+99/')));
        // A pattern that loses the match as written loses no more.
        $this->assertFalse(JitEarlyFail::misreadsMoreIn($rewrite, self::tree('/(?:19|1)[0-9]+99/')));
        $this->assertFalse(JitEarlyFail::misreadsMoreIn(self::tree('/(?:19|1)(?:\d)+99/'), $rewrite));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)(?:\d)+99/');
    }

    #[Test]
    #[DataProvider('provideWidePatterns')]
    public function test_reading_a_wide_pattern_takes_linear_time(string $start, string $unit, string $end): void
    {
        $this->assertLinearTime(static function (int $units) use ($start, $unit, $end): void {
            $tree = RegexParser::create(['cache' => null, 'max_pattern_length' => 1_000_000])->parse($start.str_repeat($unit, $units).$end);
            JitEarlyFail::misreadRepeats($tree);
            JitEarlyFail::ofEdits($tree->pattern, $tree->flags);
        }, 1_000, $start.$unit.$end);
    }

    /**
     * @return iterable<string, array{start: string, unit: string, end: string}>
     */
    public static function provideWidePatterns(): iterable
    {
        yield 'alternatives that each hold a misread repeat' => ['start' => '/x', 'unit' => '|(?:19|1)(?:\d)+99', 'end' => '/'];
        yield 'items repeated no time' => ['start' => '/(?:b|^)', 'unit' => '(?:x){0}', 'end' => 'x*b/'];
        yield 'copies of a group' => ['start' => '/(?:', 'unit' => '(?:19|1)', 'end' => '){9}\d+99/'];
        yield 'references to an empty group' => ['start' => '/()(?:19|1)', 'unit' => '\g{-1}', 'end' => '\d+99/'];
        yield 'empty groups, each referred to' => ['start' => '/(?:19|1)', 'unit' => '(\b)\g{-1}', 'end' => '\d+99/'];
        yield 'references to a number many groups share' => ['start' => '/(?|', 'unit' => '()\g{-1}|', 'end' => 'x)\d+/'];
        yield 'references to one name' => ['start' => '/(?<n>19|1)\d+', 'unit' => '\k<n>', 'end' => '/'];
        yield 'groups that share a name, each referred to' => ['start' => '/(?J)x', 'unit' => '|(?<n>19|1)\d+\k<n>', 'end' => '/'];
    }

    private static function tree(string $pattern): RegexNode
    {
        return RegexParser::create(['cache' => null])->parse($pattern);
    }

    /**
     * The matches, offsets with them and unset groups as null, or false
     * when the pattern does not compile.
     *
     * @return array<array-key, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
