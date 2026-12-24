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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Go's regexp and Rust's regex match in a time linear in the subject: they
 * keep no text to match again, never look around and never commit. What
 * PCRE says with one of those has no equivalent there and is refused, for
 * both, with the same words.
 */
final class LinearTimeRefusalTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;
    use PhpUnitForwardCompat;

    private const ENGINES = ['go' => 'Go regexp', 'rust' => 'Rust regex'];

    private const GROUP_SET_BY_AN_EMPTY_REPETITION = 'A capturing group in a repetition without bound that may match empty cannot be carried into %1$s: PCRE takes an empty repetition and the groups it sets, %1$s never does.';

    /**
     * The rows verified against a newer PCRE2 than the floor: "sc:" and the
     * four-letter script codes are read from PCRE2 10.40.
     */
    private const NEWER_RELEASES = ['10.40' => ['/\p{sc:Unknown}/u', '/\p{Zzzz}/u']];

    private const EMPTY_REPETITION_TAKEN_FIRST = 'A repetition without bound that may match empty before it tries a longer match cannot be carried into %1$s: PCRE takes the empty repetition and stops, %1$s goes on to the longer one.';

    #[Test]
    #[DataProvider('provideRefusals')]
    public function test_what_a_linear_time_engine_cannot_say_is_refused(string $dialect, string $pattern, string $message, int $offset, string $subject, ?string $match): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);
        // Oracle: PCRE compiles the pattern and finds what the row says,
        // nothing where a commitment decides the match.
        $found = preg_match($pattern, $subject, $matches);
        $this->assertNotFalse($found, 'Oracle: '.$pattern);
        $this->assertSame($match, 1 === $found ? $matches[0] : null, 'Oracle: '.$pattern);

        try {
            Regex::create(['cache' => null])->transpile($pattern, $dialect);
            $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
        } catch (TranspileException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($offset, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{dialect: string, pattern: string, message: string, offset: int, subject: string, match: ?string}>
     */
    public static function provideRefusals(): iterable
    {
        $refusals = [
            'a lookahead' => ['/a(?=b)/', 'Lookaheads are not supported in %s, which matches in linear time and never looks around. Match what it looks for too, and read the group before it, as "(a)b" for "a(?=b)".', 1, 'ab', 'a'],
            'a negative lookahead' => ['/a(?!b)/', 'Lookaheads are not supported in %s, which matches in linear time and never looks around.', 1, 'ac', 'a'],
            'a lookbehind' => ['/(?<=a)b/', 'Lookbehinds are not supported in %s, which matches in linear time and never looks around. Match what it looks for too, and read the group after it, as "a(b)" for "(?<=a)b".', 0, 'ab', 'b'],
            'a negative lookbehind' => ['/(?<!a)b/', 'Lookbehinds are not supported in %s, which matches in linear time and never looks around.', 0, 'cb', 'b'],
            'a backreference' => ['/(a)\1/', 'Backreferences are not supported in %s, which matches in linear time and keeps no text to match again. Write an alternative for each text the group may match, as "aa|bb" for "([ab])\1".', 3, 'aa', 'aa'],
            'a named backreference' => ['/(?<q>[\'"]).*?\k<q>/', 'Backreferences are not supported in %s, which matches in linear time and keeps no text to match again. Write an alternative for each text the group may match, as "aa|bb" for "([ab])\1".', 13, '"x"', '"x"'],
            'an atomic group that commits' => ['/(?>a|ab)c/', 'Atomic groups are not supported in %s, which never commits to what it matched: plain, this may go on to a later alternative. Write alternatives of which one at most matches from any place, as "a" for "a|ab".', 0, 'abc', null],
            'a possessive quantifier that commits' => ['/a++a/', 'Possessive quantifiers are not supported in %s, which never commits to what it matched: plain, this may give characters back to what follows. Write what follows so that it starts with none of them.', 0, 'aa', null],
            // The first commitment changes nothing: the one that does is named.
            'an atomic group that commits after a run that does not' => ['/^\d++x?\d*(?>a|ab)c/', 'Atomic groups are not supported in %s, which never commits to what it matched: plain, this may go on to a later alternative. Write alternatives of which one at most matches from any place, as "a" for "a|ab".', 10, '1abc', null],
            'a line break before a newline' => ['/^\R\n/', '\R is not supported in %s, which never commits to what it matched: plain, this may take a "\r" alone and leave its "\n" to what follows. Write what follows so that it does not start with "\n".', 1, "\r\n", null],
            'a match start reset' => ['/a\Kb/', '\K is not supported in %s. Capture what follows it and read the group, as "a(b)" for "a\Kb".', 1, 'ab', 'b'],
            'the end of the last match' => ['/\Ga/', '\G is not supported in %s. Where it opens the pattern, write the A flag instead, as "/a/A" for "/\Ga/".', 0, 'ab', 'a'],
            'a conditional' => ['/(a)?(?(1)b|c)/', 'Conditional subpatterns are not supported in %s. Write each case as an alternative, as "(?:(a)b|c)" for "(a)?(?(1)b|c)".', 4, 'c', 'c'],
            'a recursion' => ['/(a|b(?1))/', 'Subroutine calls are not supported in %s. Write the pattern of the group in place of the call, as "(a|b)(?:a|b)" for "(a|b)(?1)", unless the group calls itself.', 4, 'ba', 'ba'],
            'a verb' => ['/a(*SKIP)b/', 'PCRE verbs are not supported in %s.', 1, 'ab', 'ab'],
            'a branch reset' => ['/(?|(a)|(b))/', 'Branch reset groups are not supported in %s. Write "(?:(a)|(b))" for "(?|(a)|(b))", and read the group that matched.', 0, 'b', 'b'],
            'a callout' => ['/a(?C1)b/', 'Callouts are not supported in %s.', 1, 'ab', 'ab'],
            'a character but the newline' => ['/a\Nb/', 'Unsupported character type in %s: \N.', 1, 'axb', 'axb'],
            'a grapheme cluster' => ['/\X/u', 'Unsupported character type in %s: \X.', 0, 'é', 'é'],
            'a byte' => ['/a\Cb/', 'Unsupported character type in %s: \C.', 1, 'axb', 'axb'],
            'duplicate names' => ['/(?J)(?<a>x)|(?<a>y)/', 'The inline flags (?J) cannot be carried into %s.', 0, 'y', 'y'],
            // Under u PHP compiles with UCP: a word character is a letter of any script, in ASCII for both engines but for Rust's Unicode "\b", which reads other characters than PCRE's.
            'a word boundary under u' => ['/\bé/u', '%s reads \b otherwise than PCRE under u, which reads a word character with UCP, and has no lookaround to write it with: without u, both read it in ASCII.', 0, 'é', 'é'],
            'a POSIX class under u' => ['/[[:graph:]]/u', 'Under u no property holds what PCRE reads [:graph:] as, for %s to name: write the characters to match, as [!-~] for those of ASCII.', 1, 'é', 'é'],
            // PCRE2 reads them as any cased letter under /i from 10.45, as themselves before.
            'a case property under i' => ['/\p{Lu}/iu', 'A case property under /i cannot be carried into %s: PCRE2 reads \p{Lu}, \p{Ll} and \p{Lt} as any cased letter from 10.45 and as themselves before.', 0, 'A', 'A'],
            'a property in a class under i without u' => ['/[\p{L}a]/i', 'A class that holds a property under /i without u cannot be carried into %s: add u.', 0, 'b', 'b'],
            'a property PCRE alone names' => ['/\p{Xan}/u', 'Unsupported Unicode property in %s: Xan.', 0, '7', '7'],
            // The characters no script takes: neither engine compiles a pattern that names them.
            'the Unknown script' => ['/\p{sc:Unknown}/u', 'The script Unknown has no name in %s.', 0, "\u{378}", "\u{378}"],
            'the Unknown script by its code, bare' => ['/\p{Zzzz}/u', 'The script Unknown has no name in %s.', 0, "\u{378}", "\u{378}"],
            'the Unknown script, bare, negated in a class' => ['/[a\P{Unknown}]/u', 'The script Unknown has no name in %s.', 2, 'b', 'b'],
        ];

        foreach (self::ENGINES as $dialect => $engine) {
            foreach ($refusals as $name => [$pattern, $message, $offset, $subject, $match]) {
                yield $name.', for '.$dialect => ['dialect' => $dialect, 'pattern' => $pattern, 'message' => \sprintf($message, $engine), 'offset' => $offset, 'subject' => $subject, 'match' => $match];
            }
        }
    }

    /**
     * What the transpiler refuses for every target is refused for these
     * two in the same words: a byte that is no character, and a group
     * repeated no time that PCRE2 reads the start of the pattern from.
     */
    #[Test]
    #[DataProvider('provideRefusalsOfEveryTarget')]
    public function test_what_every_target_refuses_is_refused(string $dialect, string $pattern, string $message): void
    {
        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains($message);

        Regex::create(['cache' => null])->transpile($pattern, $dialect);
    }

    /**
     * @return iterable<string, array{dialect: string, pattern: string, message: string}>
     */
    public static function provideRefusalsOfEveryTarget(): iterable
    {
        foreach (array_keys(self::ENGINES) as $dialect) {
            yield 'a byte above ASCII, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/\xE9/', 'message' => 'A byte above 0x7F has no equivalent in this target, which reads characters, not bytes: without the u flag PCRE matches that byte alone. Add u.'];
            yield 'a multibyte character in a class, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/[é]/', 'message' => 'A multibyte character in a class has no equivalent in this target'];
            yield 'a zero repeat that moves the start, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x|.*){0}a/', 'message' => 'A group repeated no time that holds, in an alternative after its first'];
        }
    }

    /**
     * Under a repeat without bound, PCRE takes one repetition that matches
     * empty, with the groups it sets, and stops there. An engine that
     * simulates an automaton never takes an empty repetition: the groups
     * keep what the last repetition that took a character gave them.
     *
     * @param list<array{string, int}> $groups the groups preg_match() reports, each with its offset
     */
    #[Test]
    #[DataProvider('provideGroupsSetByAnEmptyRepetition')]
    public function test_a_group_an_empty_repetition_sets_is_refused(string $dialect, string $engine, string $pattern, string $subject, array $groups): void
    {
        // Oracle: the groups PCRE reports, each with its offset; Go 1.24 and
        // regex 1.13 report the group of the repetition before, "a" at 0 for
        // "(a?)+" on "a".
        $this->assertSame(1, preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame($groups, $matches);

        try {
            Regex::create(['cache' => null])->transpile($pattern, $dialect);
            $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
        } catch (TranspileException $e) {
            $this->assertSame(\sprintf(self::GROUP_SET_BY_AN_EMPTY_REPETITION, $engine), $e->getMessage());
            $this->assertSame(0, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{dialect: string, engine: string, pattern: string, subject: string, groups: list<array{string, int}>}>
     */
    public static function provideGroupsSetByAnEmptyRepetition(): iterable
    {
        foreach (self::ENGINES as $dialect => $engine) {
            yield 'an optional item in a group repeated, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(a?)+/', 'subject' => 'a', 'groups' => [['a', 0], ['', 1]]];
            yield 'a star in a group under a star, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(a*)*/', 'subject' => 'aa', 'groups' => [['aa', 0], ['', 2]]];
            yield 'a lowest count without bound, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(a?){2,}/', 'subject' => 'aa', 'groups' => [['aa', 0], ['', 2]]];
            yield 'a group inside the repeated one, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:(a?)b?)+/', 'subject' => 'ab', 'groups' => [['ab', 0], ['', 2]]];
            yield 'a group repeated a counted number of times inside the repeated one, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:(a?){2})*/', 'subject' => 'aa', 'groups' => [['aa', 0], ['', 2]]];
        }
    }

    /**
     * A repetition that tries empty first: PCRE takes it and stops, the
     * match ending where that repetition starts, and the engines go on to
     * the longer one. An empty branch ahead of one that takes a character
     * is tried first as well.
     */
    #[Test]
    #[DataProvider('provideEmptyRepetitionsTakenFirst')]
    public function test_a_repetition_that_tries_empty_first_is_refused(string $dialect, string $engine, string $pattern, string $subject, string $matched, int $offset = 0): void
    {
        // Oracle: what PCRE finds; Go 1.24 and regex 1.13 find "ba" with
        // "(?:a??b?)*" in "ba", and "xa" with "(?:x||a)*" in "xa".
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        $this->assertSame($matched, $matches[0]);

        try {
            Regex::create(['cache' => null])->transpile($pattern, $dialect);
            $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
        } catch (TranspileException $e) {
            $this->assertSame(\sprintf(self::EMPTY_REPETITION_TAKEN_FIRST, $engine), $e->getMessage());
            $this->assertSame($offset, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{dialect: string, engine: string, pattern: string, subject: string, matched: string, offset?: int}>
     */
    public static function provideEmptyRepetitionsTakenFirst(): iterable
    {
        foreach (self::ENGINES as $dialect => $engine) {
            yield 'a lazy item before an optional one, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:a??b?)*/', 'subject' => 'ba', 'matched' => 'b'];
            yield 'a lazy item alone, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:a??)*/', 'subject' => 'a', 'matched' => ''];
            yield 'a lowest count without bound, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:a??b?){2,}/', 'subject' => 'bba', 'matched' => 'bb'];
            yield 'an optional item under U, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:a?b?)*/U', 'subject' => 'ab', 'matched' => ''];
            yield 'a repeat after a character, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/x(?:a??b?)*/', 'subject' => 'xba', 'matched' => 'xb', 'offset' => 1];
            yield 'a lazy item before an assertion, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:-|a??\b)*/', 'subject' => '-a', 'matched' => '-'];
            yield 'an empty branch before a letter, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:x||a)*/', 'subject' => 'xa', 'matched' => 'x'];
            yield 'an empty branch before a sequence, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:x||ab)*/', 'subject' => 'xab', 'matched' => 'x'];
            yield 'an empty branch before an alternation, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:x||(?:a|b))*/', 'subject' => 'xa', 'matched' => 'x'];
            yield 'an empty branch before a counted repeat, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:x||a{1})*/', 'subject' => 'xa', 'matched' => 'x'];
            yield 'an empty branch before a group, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:x||(?:a))*/', 'subject' => 'xa', 'matched' => 'x'];
            yield 'an empty branch before a class, for '.$dialect => ['dialect' => $dialect, 'engine' => $engine, 'pattern' => '/(?:x||[a])*/', 'subject' => 'xa', 'matched' => 'x'];
        }
    }

    /**
     * Each item of a sequence is read once for whether it may match empty,
     * not once for every other item: a repeat of thousands of lazy items
     * before a "b" is refused in time.
     */
    #[Test]
    public function test_a_long_sequence_of_lazy_items_is_read_in_linear_time(): void
    {
        $pattern = static fn (int $items): string => '/(?:|'.str_repeat('a??', $items).'b)*/';
        // Oracle: PCRE compiles the pattern at the size timed, and takes the empty repetition first.
        $this->assertSame(1, preg_match($pattern(5000), 'aab', $matches));
        $this->assertSame('', $matches[0]);

        $regex = Regex::create(['cache' => null]);
        $refusal = null;
        $this->assertLinearTime(static function (int $items) use ($regex, $pattern, &$refusal): void {
            try {
                $regex->transpile($pattern($items), 'go');
            } catch (TranspileException $e) {
                $refusal = $e->getMessage();
            }
        }, 1250, 'Lazy items before a "b" under a repeat without bound');

        $this->assertSame(\sprintf(self::EMPTY_REPETITION_TAKEN_FIRST, 'Go regexp'), $refusal);
    }

    /**
     * A repetition with a bound, one that takes a character each time, and
     * one whose empty repetition sets no group and comes after the longer
     * one read alike in PCRE and in both engines: they are written. U swaps
     * greedy and lazy where it is in force, and no further.
     */
    #[Test]
    #[DataProvider('provideRepetitionsReadAlike')]
    public function test_a_repetition_both_read_alike_is_written(string $dialect, string $pattern, string $subject, string $matched, string $expected): void
    {
        // Oracle: what PCRE finds; Go 1.24 and regex 1.13 find the same.
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        $this->assertSame($matched, $matches[0]);

        $result = Regex::create(['cache' => null])->transpile($pattern, $dialect);

        $this->assertSame($expected, $result->pattern);
        $this->assertSame([], $result->warnings);
    }

    /**
     * @return iterable<string, array{dialect: string, pattern: string, subject: string, matched: string, expected: string}>
     */
    public static function provideRepetitionsReadAlike(): iterable
    {
        foreach (array_keys(self::ENGINES) as $dialect) {
            yield 'a group that takes a character, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(a|b)*c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(a|b)*c'];
            yield 'a repeat that takes a character under a star, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(a+)*b/', 'subject' => 'aab', 'matched' => 'aab', 'expected' => '(a+)*b'];
            yield 'a group repeated a counted number of times, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(a?){2}b/', 'subject' => 'ab', 'matched' => 'ab', 'expected' => '(a?){2}b'];
            yield 'a lazy item repeated up to a bound, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??b?){1,3}c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:a??b?){1,3}c'];
            yield 'an optional item without a group, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a?)*b/', 'subject' => 'aab', 'matched' => 'aab', 'expected' => '(?:a?)*b'];
            yield 'an empty branch after the longer one, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a|)+b/', 'subject' => 'aab', 'matched' => 'aab', 'expected' => '(?:a|)+b'];
            yield 'a group the empty repetition leaves alone, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:(a)|b?)+c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:(a)|b?)+c'];
            yield 'optional groups the empty repetition leaves alone, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:(a)?(b)?)+c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:(a)?(b)?)+c'];
            yield 'an optional item after U has ended, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?U:x)(?:a?)*b/', 'subject' => 'xaab', 'matched' => 'xaab', 'expected' => '(?:x)(?:a?)*b'];
            yield 'an optional item after a lazy one U governs, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?U:xa?)(?:a?)*b/', 'subject' => 'xaaab', 'matched' => 'xaaab', 'expected' => '(?:xa??)(?:a?)*b'];
            yield 'a lazy item U makes greedy, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??)*b/U', 'subject' => 'aab', 'matched' => 'aab', 'expected' => '(?:a?)*?b'];
            yield 'a lazy item before a class, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??[b])*c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:a??[b])*c'];
            yield 'a lazy item before a type, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??\d)*c/u', 'subject' => 'a1c', 'matched' => 'a1c', 'expected' => '(?:a??\p{Nd})*c'];
            yield 'a lazy item before a dot, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??.)*c/u', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:a??.)*c'];
            yield 'a lazy item before a character by its code, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??\x62)*c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:a??\x62)*c'];
            yield 'a lazy item before a property, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??\p{L})*1/u', 'subject' => 'ab1', 'matched' => 'ab1', 'expected' => '(?:a??\p{L})*1'];
            yield 'a lazy item before a control character, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??\cB)*c/', 'subject' => "a\x02c", 'matched' => "a\x02c", 'expected' => '(?:a??\x02)*c'];
            yield 'a lazy item in a branch that takes a character, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:a??b|)*c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:a??b|)*c'];
            yield 'a group in a branch that takes a character, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:(a?)b|)*c/', 'subject' => 'abc', 'matched' => 'abc', 'expected' => '(?:(a?)b|)*c'];
            yield 'a group repeated no time, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:(a?){0}b?)*c/', 'subject' => 'bc', 'matched' => 'bc', 'expected' => '(?:(a?){0}b?)*c'];
            yield 'a class of a range and a letter beside an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:[a-bc]|)*x/', 'subject' => 'abcx', 'matched' => 'abcx', 'expected' => '(?:[a-bc]|)*x'];
            yield 'an optional class of a range and a letter, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x?[a-bc]?)*y/', 'subject' => 'xaby', 'matched' => 'xaby', 'expected' => '(?:x?[a-bc]?)*y'];
            yield 'empty branches alone after one that takes a character, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||)*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||)*'];
            yield 'a sequence of assertions after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||\A\z)*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||\A\z)*'];
            yield 'an alternation of assertions after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||(?:\A|\z))*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||(?:\A|\z))*'];
            yield 'an item repeated no time after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||a{0})*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||a{0})*'];
            yield 'a repeated assertion after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||(?:\A)*)*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||(?:\A)*)*'];
            yield 'a group of an assertion after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||(?:\z))*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||(?:\z))*'];
            yield 'an anchor after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||^)*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||^)*'];
            yield 'an assertion after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||\z)*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||\z)*'];
            yield 'a comment after an empty branch, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x||(?#c))*/', 'subject' => 'xa', 'matched' => 'x', 'expected' => '(?:x||)*'];
            yield 'a lazy item in a lookahead left out, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?=(?:a??)*)?b/', 'subject' => 'b', 'matched' => 'b', 'expected' => 'b'];
        }
    }
}
