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
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\WitnessCost;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What an attempt costs the running engine as the pump of a text is
 * repeated, each answer beside the steps counted on the same texts.
 */
final class WitnessCostTest extends TestCase
{
    use InstalledLocales;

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
        $bytes = $made ? null : $cost->madeFrom();
        $this->assertSame($from, null === $bytes ? null : $cost->pumpsFor($bytes));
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
        $this->assertNull($cost->madeFrom());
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
        $this->assertTrue(self::exhausts('/(*NO_JIT)^(?:a|a)+$/', str_repeat('a', 24).'!', 1_000_000, false), 'Oracle: PHP gives up on 24 "a" and a "!".');

        $budget = new Budget(20_000, 1);
        $cost = self::cost('/^(?:a|a)+$/', budget: $budget)->on('', 'a', '!', false, 0);
        $this->assertTrue($cost->givesUp(24));
        $this->expectException(ModelLimitException::class);
        $cost->givesUp(24);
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
        $cost = WitnessCost::of($pattern, $countable ?? $pattern, new PcreEngine(), $budget ?? new Budget(250_000, 1), $locale);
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
