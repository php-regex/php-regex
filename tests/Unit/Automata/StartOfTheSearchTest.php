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

use PHPRegex\Automata\Transform\AssertedFirstCharacter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where PCRE2 knows the character a match starts with, it tries no other
 * start, which changes nothing but the time a search takes, unless a verb
 * that ends the search stands before the first character read: PCRE2 looks
 * for "a" in "/(*COMMIT)a/" and finds the one of "ba", and for no character
 * in "/(*COMMIT)x{0}a/", which gives up at the "b". How such a pattern is
 * written, an item repeated no time included, decides what it finds.
 */
final class StartOfTheSearchTest extends TestCase
{
    use PcreGates;

    /**
     * @param string $other another spelling of the pattern, which PCRE2 starts elsewhere
     */
    #[Test]
    #[DataProvider('providePatternsThatShowTheirStart')]
    public function test_a_verb_before_the_first_character_shows_where_the_search_starts(string $pattern, string $other, string $subject): void
    {
        $this->requiresPcre2For($pattern, ['10.44' => ['/(?:)(?<=(*COMMIT:c)x)(?=a)\w/']]);

        $this->assertNotSame(self::found($other, $subject), self::found($pattern, $subject), $pattern.' and '.$other);
        $this->assertNotSame(self::found(PcreInterpreter::pattern($other), $subject), self::found(PcreInterpreter::pattern($pattern), $subject), $pattern.' and '.$other.', without the JIT.');

        $parser = RegexParser::create(['cache' => null]);
        $this->assertTrue(AssertedFirstCharacter::startShows($parser->parse($pattern)), $pattern);
        $this->assertTrue(AssertedFirstCharacter::startShows($parser->parse($other)), $other);
    }

    /**
     * @return iterable<string, array{pattern: string, other: string, subject: string}>
     */
    public static function providePatternsThatShowTheirStart(): iterable
    {
        yield 'an item repeated no time after the verb' => ['pattern' => '/(*COMMIT)x{0}a/', 'other' => '/(*COMMIT)a/', 'subject' => 'ba'];
        yield 'an item repeated no time before the verb' => ['pattern' => '/x{0}(*COMMIT)a/', 'other' => '/(*COMMIT)a/', 'subject' => 'ba'];
        yield 'both cases as alternatives or as a class' => ['pattern' => '/(*COMMIT)(?:a|A)/', 'other' => '/(*COMMIT)[aA]/', 'subject' => 'ba'];
        yield 'a character a repeated DEFINE takes back' => ['pattern' => '/(*COMMIT)a(?(DEFINE)x){0}/', 'other' => '/(*COMMIT)a/', 'subject' => 'ba'];
        yield 'an empty group before a verb with a name' => ['pattern' => '/(?:)(*COMMIT:c)(?=a)\w/', 'other' => '/(*COMMIT:c)(?=a)\w/', 'subject' => 'ba'];
        yield 'a group repeated no time before a verb with a name' => ['pattern' => '/(?:x|y){0}(*COMMIT:c)(?=a)\w/', 'other' => '/(*COMMIT:c)(?=a)\w/', 'subject' => 'ba'];
        yield 'an empty group in the lookahead' => ['pattern' => '/(*COMMIT:c)(?=(?:)a)\w/', 'other' => '/(*COMMIT:c)(?=a)\w/', 'subject' => 'ba'];
        yield 'a verb in the lookahead' => ['pattern' => '/(?:)(?=(*COMMIT:c)a)\w/', 'other' => '/(?=(*COMMIT:c)a)\w/', 'subject' => 'ba'];
        yield 'a verb in a lookbehind' => ['pattern' => '/(?:)(?<=(*COMMIT:c)x)(?=a)\w/', 'other' => '/(?<=(*COMMIT:c)x)(?=a)\w/', 'subject' => 'qxa'];
        yield 'a skip in a lookahead that has read characters' => ['pattern' => '/(?=[ab]{2}(*SKIP)z|b)?y{0}a/', 'other' => '/(?=[ab]{2}(*SKIP)z|b)?a/', 'subject' => 'ba'];
        yield 'a verb in a group' => ['pattern' => '/((*COMMIT))x{0}a/', 'other' => '/((*COMMIT))a/', 'subject' => 'ba'];
        yield 'a verb in a group that may be skipped' => ['pattern' => '/(?:(*COMMIT))?x{0}a/', 'other' => '/(?:(*COMMIT))?a/', 'subject' => 'ba'];
        yield 'a verb in a script run' => ['pattern' => '/(*sr:(*COMMIT))x{0}a/', 'other' => '/(*sr:(*COMMIT))a/', 'subject' => 'ba'];
        yield 'a verb in an alternative' => ['pattern' => '/(?:|(*COMMIT))x{0}a/', 'other' => '/(?:|(*COMMIT))a/', 'subject' => 'ba'];
        yield 'a verb in a branch of a condition' => ['pattern' => '/(?(R)|(*COMMIT))x{0}a/', 'other' => '/(?(R)|(*COMMIT))a/', 'subject' => 'ba'];
        yield 'a verb after what reads nothing' => ['pattern' => '/(?!z)(?C1)(?#c)(?<=)(*:m)(*COMMIT)x{0}a/', 'other' => '/(?!z)(?C1)(?#c)(?<=)(*:m)(*COMMIT)a/', 'subject' => 'ba'];
        yield 'a verb after a caret one alternative holds' => ['pattern' => '/(?:^|)(*COMMIT)x{0}a/', 'other' => '/(?:^|)(*COMMIT)a/', 'subject' => 'ba'];
        yield 'a verb after a caret, an alternative without one' => ['pattern' => '/^(*COMMIT)x{0}a|a/', 'other' => '/^(*COMMIT)a|a/', 'subject' => 'ba'];
        yield 'a verb after \A in a branch of a condition' => ['pattern' => '/(?(?!z)\A(*COMMIT)|)x{0}a|a/', 'other' => '/(?(?!z)\A(*COMMIT)|)a|a/', 'subject' => 'ba'];
        yield 'a reference to one of two groups of a name' => ['pattern' => '/(?J)(?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x){0}a/', 'other' => '/(?J)(?=(?<n>b)|(?<n>c)|a)\k<n>a/', 'subject' => 'ba'];
        yield 'a reference to one of two groups of a name, under J' => ['pattern' => '/(?=(?<n>b)|(?<n>c)|a)(?:\k<n>)(?(DEFINE)x){0}a/J', 'other' => '/(?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x){0}a/J', 'subject' => 'ba'];
        yield 'the match accepted before a character PCRE2 looks for' => ['pattern' => '/(*ACCEPT)(?(DEFINE)x){0}a/', 'other' => '/(*ACCEPT)a/', 'subject' => 'b'];
    }

    /**
     * Without the JIT, PCRE2 asks for the character it looks for at the one
     * start a caret leaves too, and misses the match there.
     */
    #[Test]
    public function test_a_reference_to_a_shared_name_shows_behind_a_caret(): void
    {
        $pattern = '/(?J)^(?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x){0}a/';
        $other = '/(?J)^(?=(?<n>b)|(?<n>c)|a)\k<n>a/';
        $this->assertNull(self::found(PcreInterpreter::pattern($pattern), 'ba'), $pattern);
        $this->assertSame(['ba', 0], self::found(PcreInterpreter::pattern($other), 'ba'), $other);

        $parser = RegexParser::create(['cache' => null]);
        $this->assertTrue(AssertedFirstCharacter::startShows($parser->parse($pattern)), $pattern);
        $this->assertTrue(AssertedFirstCharacter::startShows($parser->parse($other)), $other);
    }

    /**
     * Everywhere else PCRE2 finds the same wherever it starts: after a
     * character of the pattern, where an anchor leaves one start, with a
     * verb that gives up one start only, or one whose effect stays inside a
     * negative lookaround, a condition, a call or an item that never runs.
     */
    #[Test]
    #[DataProvider('providePatternsThatHideTheirStart')]
    public function test_a_search_nothing_ends_before_the_first_character_shows_no_start(string $pattern): void
    {
        $other = str_replace('x{0}', '', $pattern);
        $this->assertNotSame($pattern, $other);
        foreach (['', 'a', 'b', 'z', 'ab', 'ba', 'bb', 'za', 'aba', 'baz', 'zab', 'abz', 'bza', 'baba', 'abzab'] as $subject) {
            $this->assertSame(self::found($other, $subject), self::found($pattern, $subject), $pattern.' on "'.$subject.'"');
            $this->assertSame(self::found(PcreInterpreter::pattern($other), $subject), self::found(PcreInterpreter::pattern($pattern), $subject), $pattern.' on "'.$subject.'", without the JIT.');
        }

        $this->assertFalse(AssertedFirstCharacter::startShows(RegexParser::create(['cache' => null])->parse($pattern)), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsThatHideTheirStart(): iterable
    {
        yield 'no verb' => ['pattern' => '/(?=[ab])x{0}a/'];
        yield 'after a character' => ['pattern' => '/a(*COMMIT)x{0}b/'];
        yield 'after a class' => ['pattern' => '/[ab](*COMMIT)x{0}b/'];
        yield 'after a character that may be skipped' => ['pattern' => '/z?(*COMMIT)x{0}a/'];
        yield 'after alternatives that read a character' => ['pattern' => '/(?:b|z)(*COMMIT)x{0}a/'];
        yield 'after a caret' => ['pattern' => '/^(*COMMIT)x{0}a/'];
        yield 'after a caret in a group' => ['pattern' => '/(?:^)(*COMMIT)x{0}a/'];
        yield 'after \A' => ['pattern' => '/\A(*COMMIT)x{0}a/'];
        yield 'before a caret' => ['pattern' => '/(*COMMIT)^x{0}a/'];
        yield 'a caret in each alternative' => ['pattern' => '/^(*COMMIT)x{0}a|(?:^|\A(*COMMIT))b/'];
        yield 'a caret in a lookahead' => ['pattern' => '/(?=^)(*COMMIT)x{0}a/'];
        yield 'a caret in each branch of a condition' => ['pattern' => '/(?(?=a)^(*COMMIT)|\G(*COMMIT))x{0}a/'];
        yield 'after \G' => ['pattern' => '/\G(*COMMIT)x{0}a/'];
        yield 'a skip' => ['pattern' => '/(*SKIP)x{0}a/'];
        yield 'a skip to a mark' => ['pattern' => '/(*:m)(*SKIP:m)x{0}a/'];
        yield 'a pruning' => ['pattern' => '/(*PRUNE)x{0}a/'];
        yield 'a then' => ['pattern' => '/(?:(*THEN)|z)x{0}a/'];
        yield 'in a negative lookahead' => ['pattern' => '/(?!(*COMMIT)z)x{0}a/'];
        yield 'in a negative lookbehind' => ['pattern' => '/(?<!(*COMMIT)z)x{0}a/'];
        yield 'in the lookahead of a condition' => ['pattern' => '/(?(?=[ab](*COMMIT)z)|)x{0}a/'];
        yield 'in a DEFINE' => ['pattern' => '/(?(DEFINE)(*COMMIT))x{0}a/'];
        yield 'in a call' => ['pattern' => '/(?1)?x{0}a(?:z((*COMMIT)b))?/'];
        yield 'in a group repeated no time' => ['pattern' => '/(?:(*COMMIT)){0}x{0}a/'];
        yield 'a reference to the one group of a name' => ['pattern' => '/(?=(?<n>b)|a)\k<n>(?(DEFINE)x)?x{0}a/'];
        yield 'a reference to a number, where names may be shared' => ['pattern' => '/(?J)(?=(b)|a)\1(?(DEFINE)x)?x{0}a/'];
        yield 'a reference to one of two groups of a name, after a character' => ['pattern' => '/(?J)[ab](?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x)?x{0}a/'];
        yield 'with every start tried' => ['pattern' => '/(*NO_START_OPT)(*COMMIT)x{0}a/'];
    }

    /**
     * Every item before the verb is read once, whatever it holds, and so is
     * every way to it that leaves one start to try.
     */
    #[Test]
    #[DataProvider('provideItemsBeforeAVerb')]
    public function test_a_verb_is_found_in_time_linear_in_what_stands_before_it(string $open, string $item, string $close): void
    {
        $parser = RegexParser::create(['cache' => null, 'max_pattern_length' => 200_000]);
        $find = static function (int $items) use ($parser, $open, $item, $close): \Closure {
            $regex = $parser->parse('/'.$open.str_repeat($item, $items).$close.'(*COMMIT)a/');

            return static function () use ($regex): void {
                AssertedFirstCharacter::startShows($regex);
            };
        };

        $seconds = CpuClock::leastInTurn(['short' => $find(250), 'long' => $find(4000)]);
        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.2f ms for 250 items, %.2f ms for 4,000.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
    }

    /**
     * @return iterable<string, array{open: string, item: string, close: string}>
     */
    public static function provideItemsBeforeAVerb(): iterable
    {
        yield 'groups that read nothing' => ['open' => '', 'item' => '(?:\b|(?!z))', 'close' => ''];
        yield 'alternatives that hold a caret' => ['open' => '(?:', 'item' => '\b(?:)^|', 'close' => '^)'];
        yield 'alternatives that hold another verb' => ['open' => '(?:', 'item' => '(*PRUNE)|', 'close' => '^)'];
    }

    /**
     * What the pattern finds and where, or null.
     *
     * @return array{string, int}|null
     */
    private static function found(string $pattern, string $subject): ?array
    {
        self::assertNotFalse(preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE), $pattern);

        return $match[0] ?? null;
    }
}
