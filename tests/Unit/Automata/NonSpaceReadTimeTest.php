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
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of "\S" possessive beside "\h", "\v" or "\R", and
 * one of them beside "\S", as if they shared no character, which C's tables
 * belie. Each check that looks for such a repeat reads a long pattern in
 * linear time: reading again, for each repeat, what stands after it, or
 * the options the pattern opens with for each group, took the square of
 * its length.
 */
final class NonSpaceReadTimeTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * A long run of repeats, each beside the next and the last beside the
     * escape that ends the run, is read once.
     */
    #[Test]
    #[DataProvider('provideLongRunsOfRepeats')]
    public function test_a_long_run_of_repeats_beside_a_non_space_is_read_in_linear_time(string $unit, string $last, string $witness): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the repeats made possessive
        // find nothing in the witness, which they find as written, with and
        // without the JIT.
        $pattern = '/'.str_repeat($unit, 3).$last.'/';
        $asWritten = '/(*NO_AUTO_POSSESS)'.str_repeat($unit, 3).$last.'/';
        $this->assertSame([0, 1], [preg_match($pattern, $witness), preg_match($asWritten, $witness)], 'Oracle');
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), $witness), preg_match(PcreInterpreter::pattern($asWritten), $witness)], 'Oracle, interpreter');

        // Parsed before: only the search is timed.
        $regex = RegexParser::create(['cache' => null])->parse('/'.str_repeat($unit, 4 * 1000).$last.'/');
        $target = new PcreTarget(\PHP_VERSION_ID, \PCRE_VERSION, CharacterTables::BUILT_IN);
        $found = null;
        $this->assertLinearTime(static function () use ($regex, $target, &$found): void {
            $found = AutoPossession::repeatMadePossessiveBesideNonSpace($regex, $target);
        }, 1000, $unit.' before '.$last);

        $this->assertInstanceOf(QuantifierNode::class, $found);
        $this->assertSame(0, $found->getStartPosition());
    }

    /**
     * @return iterable<string, array{unit: string, last: string, witness: string}>
     */
    public static function provideLongRunsOfRepeats(): iterable
    {
        yield '"\S" made optional, before "\h"' => ['unit' => '\S?', 'last' => '\h', 'witness' => "\xA0"];
        yield '"\h" made optional, before "\S"' => ['unit' => '\h?', 'last' => '\S', 'witness' => "\xA0"];
        yield '"\v" repeated, before "\S"' => ['unit' => '\v*', 'last' => '\S', 'witness' => "\x85"];
    }

    /**
     * The repeats of groups the brackets of the pattern decide are read
     * once, each group taken out.
     */
    #[Test]
    public function test_a_long_run_of_repeated_groups_beside_a_non_space_is_read_in_linear_time(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the groups find "\x85", which
        // their bodies find nothing in, with and without the JIT.
        $grouped = '/^(?:\v)?(?:\v)?\S\z/';
        $bare = '/^\v?\v?\S\z/';
        $this->assertSame([1, 0], [preg_match($grouped, "\x85"), preg_match($bare, "\x85")], 'Oracle');
        $this->assertSame([1, 0], [preg_match(PcreInterpreter::pattern($grouped), "\x85"), preg_match(PcreInterpreter::pattern($bare), "\x85")], 'Oracle, interpreter');

        $regex = RegexParser::create(['cache' => null])->parse('/^'.str_repeat('(?:\v)?', 4 * 1000).'\S\z/');
        $decides = false;
        $this->assertLinearTime(static function () use ($regex, &$decides): void {
            $decides = AutoPossession::bracketsDecideBesideNonSpace($regex->pattern, $regex->flags, (string) $regex->source, null);
        }, 1000, '(?:\v)? before \S');

        $this->assertTrue($decides);
    }

    /**
     * The lint asks it for each group of the pattern: the options the
     * pattern opens with are read once, not once a group.
     */
    #[Test]
    public function test_the_brackets_of_each_group_are_judged_in_linear_time(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the options leave the group
        // finding "\x85\x85", which its body finds nothing in, with and
        // without the JIT.
        $grouped = '/(*LF)(*LF)(*LF)^(?:\v)+\S\z/';
        $bare = '/(*LF)(*LF)(*LF)^\v+\S\z/';
        $this->assertSame([1, 0], [preg_match($grouped, "\x85\x85"), preg_match($bare, "\x85\x85")], 'Oracle');
        $this->assertSame([1, 0], [preg_match(PcreInterpreter::pattern($grouped), "\x85\x85"), preg_match(PcreInterpreter::pattern($bare), "\x85\x85")], 'Oracle, interpreter');

        $regex = RegexParser::create(['cache' => null])->parse('/'.str_repeat('(*LF)', 4 * 2000).str_repeat('(?:)', 4 * 2000).'^(?:\v)+\S\z/');
        $groups = array_values(array_filter(self::nodes($regex->pattern), static fn (NodeInterface $node): bool => $node instanceof GroupNode));
        $this->assertCount(4 * 2000 + 1, $groups);
        $decided = [];
        $this->assertLinearTime(static function () use ($regex, $groups, &$decided): void {
            $decided = array_count_values(array_map(static fn (GroupNode $group): string => AutoPossession::bracketsDecideBesideNonSpace($regex->pattern, $regex->flags, (string) $regex->source, null) ? 'decides' : 'does not', $groups));
        }, 2000, '(*LF) and (?:)');

        $this->assertSame(['decides' => 4 * 2000 + 1], $decided);
    }

    /**
     * The answer kept for a pattern holds for the flags, the locale and the
     * source it was asked with: the same tree asked under "u", or with
     * "(*UCP)" opening its source, where "\s" takes U+0085, gets its own,
     * and the first answer still stands when asked again.
     */
    #[Test]
    public function test_an_answer_kept_for_a_pattern_holds_for_the_flags_and_the_source_it_was_asked_with(): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: the group finds "\x85\x85",
        // which its body finds nothing in; under "u" or "(*UCP)" the two
        // find the same, with and without the JIT.
        foreach (['' => ["\x85\x85" => [1, 0]], 'u' => ["\u{85}\u{85}" => [0, 0], "\u{85}a" => [1, 1]], '(*UCP)' => ["\x85\x85" => [0, 0], "\x85a" => [1, 1]]] as $setting => $found) {
            $flags = 'u' === $setting ? 'u' : '';
            $options = 'u' === $setting ? '' : $setting;
            foreach ($found as $subject => $expected) {
                foreach ([static fn (string $pattern): string => $pattern, PcreInterpreter::pattern(...)] as $engine) {
                    $this->assertSame($expected, [preg_match($engine('/'.$options.'^(?:\v)+\S\z/'.$flags), $subject), preg_match($engine('/'.$options.'^\v+\S\z/'.$flags), $subject)], 'Oracle: '.$setting.' '.bin2hex($subject));
                }
            }
        }

        $regex = RegexParser::create(['cache' => null])->parse('/^(?:\v)+\S\z/');
        $source = (string) $regex->source;
        $this->assertTrue(AutoPossession::bracketsDecideBesideNonSpace($regex->pattern, '', $source, null));
        $this->assertFalse(AutoPossession::bracketsDecideBesideNonSpace($regex->pattern, 'u', $source, null), 'Under "u"');
        $this->assertFalse(AutoPossession::bracketsDecideBesideNonSpace($regex->pattern, '', '(*UCP)'.$source, null), 'Under "(*UCP)"');
        $this->assertTrue(AutoPossession::bracketsDecideBesideNonSpace($regex->pattern, '', $source, CharacterTables::BUILT_IN), 'Asked again');
    }

    /**
     * A part spliced into a larger pattern is read once against what may
     * stand around it: a run of items before a letter, then a run of items
     * after it, the letter keeping each item after it from the start of
     * the part, and the last item keeping each before it from its end.
     *
     * @param list<string> $subjects the subjects the oracle reads
     */
    #[Test]
    #[DataProvider('provideLongPartsSpliced')]
    public function test_a_long_part_is_read_in_linear_time_where_spliced(string $lead, string $tail, string $end, int $size, array $subjects): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: spliced after "\S+" and before
        // "\h", the part finds what it finds with each run written as a
        // group, with and without the JIT.
        $small = '/\S+(?:'.self::part($lead, $tail, $end, 3, false).')\h/';
        $grouped = '/\S+(?:'.self::part($lead, $tail, $end, 3, true).')\h/';
        foreach ($subjects as $subject) {
            preg_match($small, $subject, $bare);
            preg_match($grouped, $subject, $asWritten);
            preg_match(PcreInterpreter::pattern($small), $subject, $interpreted);
            $this->assertNotSame([], $bare, 'Oracle: '.$subject);
            $this->assertSame([$bare, $bare], [$asWritten, $interpreted], 'Oracle: '.$subject);
        }

        $regex = RegexParser::create(['cache' => null])->parse('/'.self::part($lead, $tail, $end, 4 * $size, false).'/');
        $target = new PcreTarget(\PHP_VERSION_ID, \PCRE_VERSION, CharacterTables::BUILT_IN);
        $meets = true;
        $this->assertLinearTime(static function () use ($regex, $target, &$meets): void {
            $meets = AutoPossession::meetsNonSpaceWhereSpliced($regex, $target);
        }, $size, $lead.'a'.$tail.$end);

        $this->assertFalse($meets);
    }

    /**
     * @return iterable<string, array{lead: string, tail: string, end: string, size: int, subjects: list<string>}>
     */
    public static function provideLongPartsSpliced(): iterable
    {
        yield 'optional "\h" between two letters' => ['lead' => '', 'tail' => '\h?', 'end' => 'b', 'size' => 1000, 'subjects' => ["xab\xA0", "xa\xA0b\xA0", "xa\xA0\xA0\xA0b\xA0"]];
        yield '"\h" after a letter optional spaces lead' => ['lead' => '\s?', 'tail' => '\h', 'end' => '', 'size' => 500, 'subjects' => ["xa\xA0\xA0\xA0\xA0", "x\x0Ca\xA0\xA0\xA0\xA0"]];
    }

    /**
     * The lead repeated, the letter "a", the tail repeated, then the end;
     * each run as a group of its own where asked.
     */
    private static function part(string $lead, string $tail, string $end, int $times, bool $grouped): string
    {
        $run = static fn (string $unit): string => '' === $unit || !$grouped ? str_repeat($unit, $times) : '(?:'.str_repeat($unit, $times).')';

        return $run($lead).'a'.$run($tail).$end;
    }

    /**
     * @return list<NodeInterface>
     */
    private static function nodes(NodeInterface $root): array
    {
        $nodes = [];
        $pending = [$root];
        while (null !== $node = array_pop($pending)) {
            $nodes[] = $node;
            array_push($pending, ...$node->getChildren());
        }

        return $nodes;
    }
}
