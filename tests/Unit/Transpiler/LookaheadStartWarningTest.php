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

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Transpiler\Target\MissedStart;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where a pattern sets no first character of its own, PCRE2 starts a match
 * at the one a lookahead opening it asserts, and looks for the character
 * the pattern requires past that one: "/(?=a)b?A/i" finds nothing in "a",
 * whose one letter is both. JavaScript and Python start a match anywhere
 * and find it: the pattern is written, with a warning that names the
 * lookahead. The same warning says where PCRE2 reads the wrong character
 * in the lookahead, as in "/(?=(?:x|y){0})a?/", which matches from a "y"
 * alone.
 *
 * "(*NO_START_OPT)" has PCRE2 start a match anywhere, as the targets do.
 * The rows were measured on PCRE2 10.35, 10.39, 10.40, 10.42, 10.44 and
 * 10.50, with the JIT and without.
 */
final class LookaheadStartWarningTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    #[Test]
    #[DataProvider('provideMatchesEveryReleaseMisses')]
    public function test_a_match_every_release_misses_is_warned_of(string $pattern, string $subject, string $lookahead, int $at, ?string $required): void
    {
        $this->assertSame([0, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject));

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            foreach (['javascript', 'python'] as $dialect) {
                $this->assertSame([self::warning($lookahead, $at, $required)], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, lookahead: string, at: int, required: string|null}>
     */
    public static function provideMatchesEveryReleaseMisses(): iterable
    {
        yield 'the letter in the other case' => ['pattern' => '/(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'the letter in the other case, under u' => ['pattern' => '/(?=a)b?A/iu', 'subject' => 'éa', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'under A, behind an item of any length' => ['pattern' => '/(?=a)b?A/iA', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'a letter repeated in the lookahead' => ['pattern' => '/(?=a+)b?A/i', 'subject' => 'xa', 'lookahead' => '(?=a+)', 'at' => 0, 'required' => 'A'];
        yield 'a class of both cases' => ['pattern' => '/(?=[aA])b?[Aa]/', 'subject' => 'A', 'lookahead' => '(?=[aA])', 'at' => 0, 'required' => 'A'];
        yield 'behind a boundary and a lookbehind' => ['pattern' => '/\b(?<!x)(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 8, 'required' => 'A'];
        yield 'behind a negative lookahead' => ['pattern' => '/(?!b)(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 5, 'required' => 'A'];
        yield 'behind a negative lookahead of several characters' => ['pattern' => '/(?!b|(y)|x+)(?=a)b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 12, 'required' => 'A'];
        yield 'behind an option and a comment' => ['pattern' => '/(?s)(?#c)(?=a)b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 9, 'required' => 'A'];
        yield 'before a letter of three cases' => ['pattern' => '/(?=a)k?A/iu', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'in a group, in a lookahead' => ['pattern' => '/((?=(?=a)))b?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 4, 'required' => 'A'];
        yield 'in each alternative' => ['pattern' => '/(?=a)b?A|(?=a)c?A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before an alternation that ends with the letter' => ['pattern' => '/(?=a)(?:c|b?)A/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'before a letter that may end the match' => ['pattern' => '/(?=a)b?Ac?/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];
        yield 'where the lookahead may read the letter twice' => ['pattern' => '/(?=a?a)b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a?a)', 'at' => 0, 'required' => 'A'];
        yield 'in a group repeated without bound' => ['pattern' => '/^(?:(?=a))+b?[Aa]/', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 4, 'required' => 'A'];
        yield 'before the end' => ['pattern' => '/(?=a)b?A$/i', 'subject' => 'a', 'lookahead' => '(?=a)', 'at' => 0, 'required' => 'A'];

        yield 'an alternative past a repeat of no copies' => ['pattern' => '/(?=(?:x|y){0})a?/', 'subject' => 'a', 'lookahead' => '(?=(?:x|y){0})', 'at' => 0, 'required' => null];
        yield 'an alternative past a repeat of no copies, before a letter' => ['pattern' => '/(?=(?:x|y){0}a)\w?/', 'subject' => 'a', 'lookahead' => '(?=(?:x|y){0}a)', 'at' => 0, 'required' => null];
        yield 'a character of two bytes' => ['pattern' => '/(?=(?:x|é){0})a?/u', 'subject' => 'a', 'lookahead' => '(?=(?:x|é){0})', 'at' => 0, 'required' => null];
        yield 'a character of three bytes' => ['pattern' => '/(?=(?:x|漢){0})a?/u', 'subject' => 'a', 'lookahead' => '(?=(?:x|漢){0})', 'at' => 0, 'required' => null];
        yield 'a character of four bytes' => ['pattern' => '/(?=(?:x|😀){0})a?/u', 'subject' => 'a', 'lookahead' => '(?=(?:x|😀){0})', 'at' => 0, 'required' => null];
        yield 'the capital, then either case' => ['pattern' => '/(?=A|[Aa])\w/', 'subject' => 'a', 'lookahead' => '(?=A|[Aa])', 'at' => 0, 'required' => null];
    }

    /**
     * From PCRE2 10.45 the asserted character is left out when the pattern
     * requires the same value.
     */
    #[Test]
    #[DataProvider('provideMatchesMissedBefore1045')]
    public function test_a_match_missed_before_pcre2_10_45_is_warned_of_for_those_releases(string $pattern, string $subject, string $lookahead, string $required): void
    {
        $this->assertSame([PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, 1], self::startedByTheLookaheadAndAnywhere($pattern, $subject));

        foreach (['javascript', 'python'] as $dialect) {
            $this->assertSame([self::warning($lookahead, 0, $required)], self::warningsFor($pattern, $dialect, '10.44'), $dialect);
            $this->assertSame([], self::warningsFor($pattern, $dialect, '10.45'), $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, lookahead: string, required: string}>
     */
    public static function provideMatchesMissedBefore1045(): iterable
    {
        yield 'the letter again' => ['pattern' => '/(?=a)b?a/', 'subject' => 'a', 'lookahead' => '(?=a)', 'required' => 'a'];
        yield 'the letter again, caseless' => ['pattern' => '/(?=a)b?a/i', 'subject' => 'A', 'lookahead' => '(?=a)', 'required' => 'a'];
        yield 'under A, behind items of no length or one' => ['pattern' => '/(?=a)(?:b|)a/A', 'subject' => 'a', 'lookahead' => '(?=a)', 'required' => 'a'];
        yield 'a digit' => ['pattern' => '/(?=1)[+-]?1/', 'subject' => '1', 'lookahead' => '(?=1)', 'required' => '1'];
        yield 'a tab' => ['pattern' => '/(?=\t) *\x09/', 'subject' => "\t", 'lookahead' => '(?=\t)', 'required' => '\x09'];
    }

    /**
     * The JIT looks for what a match may start with on its own in some
     * patterns, and finds what the interpreter misses.
     */
    #[Test]
    public function test_a_match_the_interpreter_alone_misses_is_warned_of(): void
    {
        $pattern = '/(?=(?:x|y){0}a)[ab]/';
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern('/(*NO_START_OPT)'.substr($pattern, 1)), 'a')]);
        if (self::runsTheJit()) {
            $this->assertSame(1, preg_match($pattern, 'a'));
        }

        $this->assertSame([self::warning('(?=(?:x|y){0}a)', 0, null)], self::warningsFor($pattern, 'javascript', '10.50'));
    }

    /**
     * PCRE2 looks for the first byte of the character asserted and for the
     * last one of the character required, which one character holds both.
     */
    #[Test]
    public function test_a_character_of_several_bytes_is_found_where_it_is_asserted(): void
    {
        foreach (['é', '漢', '😀'] as $character) {
            $pattern = '/(?='.$character.')b?'.$character.'/u';
            $this->assertSame([1, 1], self::startedByTheLookaheadAndAnywhere($pattern, $character));

            foreach (['10.39', '10.50'] as $release) {
                $this->assertSame([], self::warningsFor($pattern, 'javascript', $release), $pattern.' '.$release);
            }
        }
    }

    /**
     * Python alone carries a condition, which requires a letter where both
     * its branches do.
     */
    #[Test]
    #[DataProvider('provideConditions')]
    public function test_a_letter_a_condition_requires_is_read_in_both_branches(string $pattern, ?string $required): void
    {
        $missed = array_filter(self::words(), static function (string $subject) use ($pattern): bool {
            [$byTheLookahead, $anywhere] = self::startedByTheLookaheadAndAnywhere($pattern, $subject);

            return $byTheLookahead !== $anywhere;
        });
        $this->assertSame(null !== $required, \in_array('a', $missed, true));
        $this->assertSame(null === $required, [] === $missed);

        $this->assertSame(null === $required ? [] : [self::warning('(?=a)', 0, $required)], self::warningsFor($pattern, 'python', '10.50'));
    }

    /**
     * @return iterable<string, array{pattern: string, required: string|null}>
     */
    public static function provideConditions(): iterable
    {
        yield 'the letter in both branches' => ['pattern' => '/(?=a)(b)?(?(1)A|A)/i', 'required' => 'A'];
        yield 'the letter in one branch' => ['pattern' => '/(?=a)(b)?(?(1)c|A)/i', 'required' => null];
        yield 'one branch alone' => ['pattern' => '/(?=a)(b)?(?(1)A)/i', 'required' => null];
    }

    /**
     * PCRE2 finds every match of these, whatever it looks for first.
     */
    #[Test]
    #[DataProvider('provideMatchesNoReleaseMisses')]
    public function test_a_match_no_release_misses_is_not_warned_of(string $pattern): void
    {
        foreach (self::words() as $subject) {
            [$byTheLookahead, $anywhere] = self::startedByTheLookaheadAndAnywhere($pattern, $subject);
            $this->assertSame($anywhere, $byTheLookahead, $subject);
        }

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            foreach (['javascript', 'python'] as $dialect) {
                $this->assertSame([], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideMatchesNoReleaseMisses(): iterable
    {
        yield 'the pattern opens with a letter of its own' => ['pattern' => '/(?=a)A/i'];
        yield 'an item takes the asserted letter first' => ['pattern' => '/(?=a)\wx?A/i'];
        yield 'the letter required is another' => ['pattern' => '/(?=a)b?Ab/i'];
        yield 'the lookahead holds the letter further on' => ['pattern' => '/(?=ab*a)b?A\w/i'];
        yield 'no letter is required' => ['pattern' => '/(?=a)b?\w/'];
        yield 'the letter is required in the other case alone' => ['pattern' => '/(?=a)b?\wA/'];
        yield 'the letter may be left out' => ['pattern' => '/(?=a)b?A?/i'];
        yield 'an item before the lookahead' => ['pattern' => '/x?(?=a)b?A/i'];
        yield 'a lookahead on either of two letters' => ['pattern' => '/(?=a|b)b?A/i'];
        yield 'a lookahead on a letter it may skip' => ['pattern' => '/(?=b?a)b?A/i'];
        yield 'a negative lookahead' => ['pattern' => '/(?!a)b?A/i'];
        yield 'a negative lookahead that takes the letter' => ['pattern' => '/(?!b|(a)|x+)(?=a)b?[Aa]/'];
        yield 'a negative lookahead that always fails' => ['pattern' => '/(?!x?)(?=a)b?A/i'];
        yield 'a group of two copies, which opens with the letter' => ['pattern' => '/(?=a)(?:ab?){2}/'];
        yield 'a lookahead that may be skipped' => ['pattern' => '/(?:(?=a))?b?A/i'];
        yield 'an alternative without a lookahead' => ['pattern' => '/(?=a)b?A|b/i'];
        yield 'either case in one order' => ['pattern' => '/(?=[Aa]|A)\w/'];
        yield 'where the lookahead may read the letter twice, in the case required' => ['pattern' => '/(?=a?a)b?[aA]/'];
        yield 'where the lookahead reads either of two letters' => ['pattern' => '/(?=b?a)b?[Aa]/'];
        yield 'one alternative repeated no time' => ['pattern' => '/(?=(?:x){0}a)\w/'];
        yield 'the start of the subject' => ['pattern' => '/^(?=a)b?A/i'];
    }

    /**
     * The analysis reads each item of the pattern a few times, whatever the
     * groups it stands in.
     */
    #[Test]
    public function test_the_cost_stays_linear_in_the_pattern(): void
    {
        $parser = RegexParser::create(['cache' => null, 'max_pattern_length' => 1_000_000]);
        $shapes = [
            'groups one in the other' => static fn (int $n): string => '/(?=a)'.str_repeat(str_repeat('(?:', 200).'b?'.str_repeat(')+', 200), intdiv($n, 200)).'A/i',
            'lookaheads one in the other' => static fn (int $n): string => '/'.str_repeat(str_repeat('(?=', 200).'a'.str_repeat(')', 200), intdiv($n, 200)).'b?A/i',
            'lookaheads in a row' => static fn (int $n): string => '/'.str_repeat('(?=a)', $n).'b?A/i',
            'alternatives' => static fn (int $n): string => '/(?='.str_repeat('a|', $n).'a)b?A/i',
            'repeats of no copies' => static fn (int $n): string => '/(?='.str_repeat('(?:x|y){0}', $n).')a?/',
        ];
        foreach ($shapes as $name => $shape) {
            $regex = $parser->parse($shape(4_000));
            $missed = null;
            $this->assertLinearTime(static function () use ($regex, &$missed): void {
                $missed = MissedStart::of($regex, null);
            }, 1_000, $name);

            $this->assertNotNull($missed, $name);
        }
    }

    /**
     * What preg_match() finds as it is and under "(*NO_START_OPT)", by the
     * JIT, where it runs, and by the interpreter, which agree here.
     *
     * @return array{int|false, int|false}
     */
    private static function startedByTheLookaheadAndAnywhere(string $pattern, string $subject): array
    {
        $anywhere = $pattern[0].'(*NO_START_OPT)'.substr($pattern, 1);
        $interpreted = [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($anywhere), $subject)];
        self::assertSame($interpreted, [preg_match($pattern, $subject), preg_match($anywhere, $subject)]);

        return $interpreted;
    }

    /**
     * @return array<int, string>
     */
    private static function warningsFor(string $pattern, string $dialect, string $release): array
    {
        return (new Transpiler(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->transpile($pattern, $dialect)->warnings;
    }

    private static function warning(string $lookahead, int $at, ?string $required): string
    {
        return (null === $required
            ? \sprintf('PCRE2 starts a match only at a character it reads in "%s" at offset %d, and this target starts one anywhere: it finds a match PCRE2 may miss, one that starts at another character.', $lookahead, $at)
            : \sprintf('PCRE2 starts a match only at the character "%s" at offset %d asserts, and looks past it for the "%s" the pattern requires, and this target does neither: it finds a match PCRE2 may miss, one where a single character is both.', $lookahead, $at, $required))
            .' PCRE2 finds it too in a pattern that opens with "(*NO_START_OPT)".';
    }

    /**
     * @return list<string> the texts of at most three of the letters the patterns read
     */
    private static function words(): array
    {
        $words = $longest = [''];
        for ($length = 1; $length <= 3; $length++) {
            $longer = [];
            foreach ($longest as $word) {
                array_push($longer, $word.'a', $word.'A', $word.'b', $word.'x', $word.'y');
            }

            $words = [...$words, ...$longest = $longer];
        }

        return $words;
    }
}
