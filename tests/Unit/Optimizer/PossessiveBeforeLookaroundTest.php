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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lookaround reads nothing, yet it looks at the characters a repetition
 * before it would give back: "a+(?!b)" matches "a" in "aab", where
 * "a++(?!b)" matches nothing. Under the possessive option, a repetition
 * followed by a lookaround is made possessive only where the lookaround
 * cannot hold where the repetition gave back while it failed where the
 * repetition ended: a lookahead whose body cannot start with a character
 * the repetition gives back, or a negative lookahead or a lookbehind
 * followed by such a character. Elsewhere it is kept as written, and the
 * other rewrites of the pattern still apply.
 */
final class PossessiveBeforeLookaroundTest extends TestCase
{
    use PcreGates;

    /**
     * The rows that hold from a PCRE2 newer than the floor: the scan
     * substring assertion comes with 10.45.
     */
    private const NEWER_RELEASES = ['10.45' => ['/^(aac)(*scs:(1)(a+b?))(?=\\2ac)/', '/(ab)(*scs:(1)(a+b))(?=.c)/', '/^(aac)(*scs:(1)(a+b?))(?=\\2ac)[0-9]/']];

    private const SUBJECTS = ['aab', 'aac', 'ab', 'a.b', 'a-', 'ab.c', 'b', '', 'x.y.', 'abc.', "x \ny", "x \nz", 'a_b', 'a__b', 'ab_'];

    /**
     * The characters of the subjects a rewrite is run on, every string of
     * them up to four long.
     */
    private const ALPHABET = ['a', 'b', 'c', 'x', '1'];

    #[Test]
    public function test_a_possessive_repetition_before_a_lookahead_matches_less(): void
    {
        $this->assertSame(1, preg_match('/a+(?!b)/', 'aab'), 'Oracle: the repetition gives an "a" back.');
        $this->assertSame(0, preg_match('/a++(?!b)/', 'aab'), 'Oracle: the possessive one does not.');
    }

    /**
     * Where the repetition gave back, the character after it is one it
     * matched: a lookahead whose body cannot start with it fails there, and
     * so does a character after a negative lookahead or a lookbehind, which
     * may hold there and not where the repetition ended.
     */
    #[Test]
    #[DataProvider('provideRepetitionsMadePossessiveBeforeALookaround')]
    public function test_a_repetition_before_a_lookaround_is_made_possessive_where_proven(string $pattern, string $optimized): void
    {
        $this->requiresCompile($pattern);

        foreach (self::subjects() as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $optimized, $subject));
            $this->assertSame(self::matched(self::interpreted($pattern), $subject), self::matched(self::interpreted($optimized), $subject), \sprintf('Oracle: %s and %s differ on "%s" without the JIT.', $pattern, $optimized, $subject));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
        $this->assertTrue($result->proven);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function provideRepetitionsMadePossessiveBeforeALookaround(): iterable
    {
        yield 'a lookahead on another character' => ['pattern' => '/a+(?=b)/', 'optimized' => '/a++(?=b)/'];
        yield 'a lookahead on a class' => ['pattern' => '/[0-9]+(?=[a-z])/', 'optimized' => '/\d++(?=[a-z])/'];
        yield 'a lookahead that may read nothing' => ['pattern' => '/a+(?=b?)/', 'optimized' => '/a++(?=b?)/'];
        yield 'a lookahead of the end of the subject' => ['pattern' => '/a+(?=$)/', 'optimized' => '/a++(?=$)/'];
        yield 'a lookahead, then what it reads' => ['pattern' => '/x+(?=a)[ab]/', 'optimized' => '/x++(?=a)[ab]/'];
        yield 'two lookaheads' => ['pattern' => '/a+(?=b)(?=[bc])/', 'optimized' => '/a++(?=b)(?=[bc])/'];
        yield 'a lookahead in a lookahead' => ['pattern' => '/a+(?=(?=b)b)/', 'optimized' => '/a++(?=(?=b)b)/'];
        yield 'a non-atomic lookahead on another character' => ['pattern' => '/a+(*napla:b)/', 'optimized' => '/a++(*napla:b)/'];
        yield 'a negative lookahead, then another character' => ['pattern' => '/a+(?!b)c/', 'optimized' => '/a++(?!b)c/'];
        yield 'a lookbehind, then another character' => ['pattern' => '/[ab]+(?<=a)c/', 'optimized' => '/[ab]++(?<=a)c/'];
        yield 'a negative lookbehind, then another character' => ['pattern' => '/a+(?<!aa)b/', 'optimized' => '/a++(?<!aa)b/'];
        yield 'a lookahead that may read nothing and a negative one, then another character' => ['pattern' => '/a+(?=b?)(?!c)b/', 'optimized' => '/a++(?=b?)(?!c)b/'];
        yield 'a lookahead past the group the repetition ends' => ['pattern' => '/(a+)(?=b)/', 'optimized' => '/(a++)(?=b)/'];
        yield 'a lookahead past an item that may match nothing' => ['pattern' => '/(a+b?)(?=c)/', 'optimized' => '/(a++b?)(?=c)/'];
        yield 'a lookahead past the branch the repetition ends' => ['pattern' => '/(?:x|a+)(?=b)/', 'optimized' => '/(?:x|a++)(?=b)/'];
        // Each repetition is read on its own: one that passed a negative
        // lookahead, or one that reached the end, says nothing of the next.
        yield 'a negative lookahead, then a repetition that ends the pattern' => ['pattern' => '/a+(?!b)cx+/', 'optimized' => '/a++(?!b)cx++/'];
        yield 'a negative lookahead, then a branch that ends the pattern' => ['pattern' => '/a+(?!b)c|x+/', 'optimized' => '/a++(?!b)c|x++/'];
        yield 'a branch that ends the pattern, then a negative lookahead' => ['pattern' => '/x+|a+(?!b)c/', 'optimized' => '/x++|a++(?!b)c/'];
    }

    /**
     * A lookahead whose body may start with a character the repetition
     * gives back, or a negative lookahead or a lookbehind before the end of
     * the pattern, holds where the repetition gave back while it failed
     * where the repetition ended: the repetition stays greedy.
     */
    #[Test]
    #[DataProvider('provideLookaroundsThatReadWhatTheRepetitionGivesBack')]
    public function test_a_repetition_before_a_lookaround_that_holds_where_it_gave_back_stays_greedy(string $pattern, string $possessive, string $subject): void
    {
        $this->assertNotSame(self::matched($pattern, $subject), self::matched($possessive, $subject), \sprintf('Oracle: %s and %s match alike on "%s".', $pattern, $possessive, $subject));

        $this->assertSame($pattern, self::rewrite($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, possessive: string, subject: string}>
     */
    public static function provideLookaroundsThatReadWhatTheRepetitionGivesBack(): iterable
    {
        yield 'a lookahead on the character it repeats' => ['pattern' => '/a+(?=a)/', 'possessive' => '/a++(?=a)/', 'subject' => 'aa'];
        yield 'a lookahead on a class of it' => ['pattern' => '/a+(?=[ab])/', 'possessive' => '/a++(?=[ab])/', 'subject' => 'aa'];
        yield 'a non-atomic lookahead on the character it repeats' => ['pattern' => '/a+(?*a)/', 'possessive' => '/a++(?*a)/', 'subject' => 'aa'];
        yield 'a lookahead in a lookahead on the character it repeats' => ['pattern' => '/a+(?=(?=a))/', 'possessive' => '/a++(?=(?=a))/', 'subject' => 'aa'];
        yield 'a lookahead that may read nothing, then a negative one and the end' => ['pattern' => '/a+(?=b?)(?!c)/', 'possessive' => '/a++(?=b?)(?!c)/', 'subject' => 'aac'];
        yield 'a negative lookahead in a lookahead, then the end' => ['pattern' => '/a+(?=(?!b))/', 'possessive' => '/a++(?=(?!b))/', 'subject' => 'aab'];
        yield 'a negative lookahead, then the character it repeats' => ['pattern' => '/a+(?!b)a/', 'possessive' => '/a++(?!b)a/', 'subject' => 'aa'];
        yield 'a lookbehind, then the end' => ['pattern' => '/[ab]+(?<=a)/', 'possessive' => '/[ab]++(?<=a)/', 'subject' => 'ab'];
        yield 'a non-atomic lookbehind, then the end' => ['pattern' => '/[ab]+(?<*a)/', 'possessive' => '/[ab]++(?<*a)/', 'subject' => 'ab'];
        yield 'a negative lookbehind, then the end of a group' => ['pattern' => '/(?:a+(?<!aa))/', 'possessive' => '/(?:a++(?<!aa))/', 'subject' => 'aa'];
        yield 'a negative lookahead, then the end of an atomic group' => ['pattern' => '/(?>a+(?!b))c?/', 'possessive' => '/(?>a++(?!b))c?/', 'subject' => 'aab'];
        yield 'a negative lookahead, then the end of a lookahead' => ['pattern' => '/(?=a+(?!b))a/', 'possessive' => '/(?=a++(?!b))a/', 'subject' => 'aab'];
        yield 'a negative lookahead, then the end of a non-atomic lookahead that ends a negative one' => ['pattern' => '/(?!x(?*b+(?!a)))[bx]/', 'possessive' => '/(?!x(?*b++(?!a)))[bx]/', 'subject' => 'xbba'];
    }

    /**
     * The lookaround may stand past the end of the group the repetition
     * ends, after items that may match nothing: "(a+b?)(?!c)" matches "a"
     * in "aac", where "(a++b?)(?!c)" matches nothing.
     */
    #[Test]
    #[DataProvider('provideRepetitionsEndingAGroupBeforeALookaround')]
    public function test_a_repetition_ending_a_group_before_a_lookaround_stays_greedy(string $pattern, string $possessive, string $subject): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);

        $this->assertNotSame(self::matched($pattern, $subject), self::matched($possessive, $subject), \sprintf('Oracle: %s and %s match alike on "%s".', $pattern, $possessive, $subject));

        $this->assertSame($pattern, self::rewrite($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, possessive: string, subject: string}>
     */
    public static function provideRepetitionsEndingAGroupBeforeALookaround(): iterable
    {
        yield 'a capturing group' => ['pattern' => '/(a+b?)(?!c)/', 'possessive' => '/(a++b?)(?!c)/', 'subject' => 'aac'];
        yield 'a branch of an alternation' => ['pattern' => '/(?:x|a+b?)(?!c)/', 'possessive' => '/(?:x|a++b?)(?!c)/', 'subject' => 'aac'];
        yield 'a repeated group' => ['pattern' => '/(?:a+b?)+(?!c)/', 'possessive' => '/(?:a++b?)+(?!c)/', 'subject' => 'aac'];
        yield 'an optional item after the group' => ['pattern' => '/(a+b?)x?(?!c)/', 'possessive' => '/(a++b?)x?(?!c)/', 'subject' => 'aac'];
        yield 'a lookbehind' => ['pattern' => '/(a+b?)(?<!aa)/', 'possessive' => '/(a++b?)(?<!aa)/', 'subject' => 'aa'];
        yield 'a repetition after an item of its group' => ['pattern' => '/(xa+b?)(?!c)/', 'possessive' => '/(xa++b?)(?!c)/', 'subject' => 'xaac'];
        yield 'a group after an atomic one in a group' => ['pattern' => '/((?>y)(a+b?))(?!c)/', 'possessive' => '/((?>y)(a++b?))(?!c)/', 'subject' => 'yaac'];
        // What follows a scan substring backtracks into it: the lookahead
        // has it give back an "a" of group 2.
        yield 'a scan substring' => ['pattern' => '/^(aac)(*scs:(1)(a+b?))(?=\\2ac)/', 'possessive' => '/^(aac)(*scs:(1)(a++b?))(?=\\2ac)/', 'subject' => 'aacaac'];
    }

    /**
     * A repetition is made possessive where no lookaround may follow it
     * before a character it never gives back: past such a character its
     * group reads, at the end of the pattern, or at the end of an atomic
     * group or a lookaround, which nothing after it backtracks into.
     */
    #[Test]
    #[DataProvider('provideRepetitionsNoLookaroundFollows')]
    public function test_a_repetition_no_lookaround_follows_is_made_possessive(string $pattern, string $possessive): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);

        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($possessive, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $possessive, $subject));
        }

        $this->assertSame($possessive, self::rewrite($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, possessive: string}>
     */
    public static function provideRepetitionsNoLookaroundFollows(): iterable
    {
        yield 'a character its group reads' => ['pattern' => '/(a+b)(?!c)/', 'possessive' => '/(a++b)(?!c)/'];
        yield 'the end of the pattern' => ['pattern' => '/a+b?/', 'possessive' => '/a++b?/'];
        yield 'the end of an atomic group' => ['pattern' => '/(?>a+b?)(?!c)/', 'possessive' => '/(?>a++b?)(?!c)/'];
        yield 'the end of a lookahead' => ['pattern' => '/(?=a+b?)(?!c)/', 'possessive' => '/(?=a++b?)(?!c)/'];
        yield 'a character a scan substring reads' => ['pattern' => '/(ab)(*scs:(1)(a+b))(?=.c)/', 'possessive' => '/(ab)(*scs:(1)(a++b))(?=.c)/'];
    }

    #[Test]
    #[DataProvider('provideRepetitionsBeforeALookaround')]
    public function test_a_repetition_before_a_lookaround_stays_greedy(string $pattern, string $optimized): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);

        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $optimized, $subject));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.50'])))->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function provideRepetitionsBeforeALookaround(): iterable
    {
        yield 'a negative lookahead' => ['pattern' => '/a+(?!b)/', 'optimized' => '/a+(?!b)/'];
        yield 'a negative lookahead on the class it repeats' => ['pattern' => '/[a-z.-]*(?![a-z.])/', 'optimized' => '/[a-z.-]*(?![a-z.])/'];
        yield 'a negative lookahead on another letter' => ['pattern' => '/[a-z.-]*(?!b)/', 'optimized' => '/[a-z.-]*(?!b)/'];
        yield 'a negative lookbehind' => ['pattern' => '/[a-z.-]*(?<!b)/', 'optimized' => '/[a-z.-]*(?<!b)/'];
        yield 'a lookahead in a group' => ['pattern' => '/[a-z.-]*(?:(?!b))/', 'optimized' => '/[a-z.-]*(?!b)/'];
        yield 'a lookahead that left the other rewrites undone' => ['pattern' => '/x\s+(?!y)/s', 'optimized' => '/x\s+(?!y)/'];
        // The repeat that ends the pattern, which no lookaround follows, is made possessive.
        yield 'a lookahead at the end of a loop body' => ['pattern' => '/^[a-z](?:[a-z0-9_](?!__))*[a-z0-9]+$/', 'optimized' => '/^[a-z](?:[a-z0-9_](?!__))*[a-z0-9]++$/'];
        yield 'a lookahead past the group the repetition ends' => ['pattern' => '/(a+b?)(?!c)/s', 'optimized' => '/(a+b?)(?!c)/'];
        yield 'a lookahead past a scan substring' => ['pattern' => '/^(aac)(*scs:(1)(a+b?))(?=\\2ac)[0-9]/', 'optimized' => '/^(aac)(*scs:(1)(a+b?))(?=\\2ac)\\d/'];
        yield 'a lookahead in a pattern that holds a word boundary' => ['pattern' => '/\\ba+(?=b)/', 'optimized' => '/\\ba++(?=b)/'];
        // The check of the result reads no "\K" and no reference: the
        // rewrite offered is not proven.
        yield 'a lookahead in a pattern that resets the match start' => ['pattern' => '/x\\Ka+(?=b)/', 'optimized' => '/x\\Ka+(?=b)/'];
        yield 'a lookahead in a pattern that holds a reference' => ['pattern' => '/(b)a+(?=b)\\1/', 'optimized' => '/(b)a+(?=b)\\1/'];
        yield 'a lookahead in a pattern that holds an atomic group' => ['pattern' => '/(?>x)a+(?=b)/', 'optimized' => '/(?>x)a++(?=b)/'];
    }

    private static function rewrite(string $pattern): string
    {
        return Regex::create(['cache' => null])->parse($pattern)->accept(new Rewriter(possessive: true))->accept(new PatternPrinter());
    }

    /**
     * The pattern as PCRE2's interpreter runs it, whatever pcre.jit says.
     */
    private static function interpreted(string $pattern): string
    {
        return $pattern[0].'(*NO_JIT)'.substr($pattern, 1);
    }

    /**
     * Every string of the alphabet up to four long, and the subjects the
     * other rows are run on.
     *
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = [''];
        for ($from = 0, $length = 1; $length <= 4; $length++) {
            $to = \count($subjects);
            for ($i = $from; $i < $to; $i++) {
                foreach (self::ALPHABET as $character) {
                    $subjects[] = $subjects[$i].$character;
                }
            }
            $from = $to;
        }

        return [...$subjects, ...self::SUBJECTS];
    }

    /**
     * What preg_match() answers, with the text and the offset of the match
     * and of each group.
     *
     * @return array{int|false, array<array-key, mixed>}
     */
    private static function matched(string $pattern, string $subject): array
    {
        $result = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);

        return [$result, $matches];
    }
}
