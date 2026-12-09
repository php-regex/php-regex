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
use PHPRegex\Redos\Backtrack\WitnessCheck;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the proof asks of the running engine about one attempt of a
 * witness, each answer beside the call of preg_match() it stands for.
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

        $check = new WitnessCheck('/(?<=x)a+/');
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

        $check = new WitnessCheck('/(?<=x)a\Ka+/');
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

        $check = new WitnessCheck('/(?<=x)(?:|a+)/');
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

        $check = new WitnessCheck($pattern);
        $this->assertNull($check->matches('a', 0, false));
        $this->assertFalse($check->reaches('a', 0, 0, false));
    }

    /**
     * An exponential cost is paid where the search preg_match() runs
     * exhausts a match limit of 10,000 within 32 pumps, and one of 80,000
     * four pumps later, as a cost that doubles with each pump does. The
     * first pumps it exhausts the lower limit on, and whether it exhausts
     * the higher one four pumps later, are measured first.
     */
    #[Test]
    #[DataProvider('provideExponentialWitnesses')]
    public function test_pays_an_exponential_cost_where_the_search_exhausts_the_limit_and_eight_times_it_four_pumps_later(string $pattern, string $prefix, string $pump, string $suffix, bool $withoutMatches, ?int $first, bool $later): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $exhausted = null;
        for ($pumps = 1; $pumps <= 32 && null === $exhausted; $pumps++) {
            $exhausted = self::exhausts($interpreted, $prefix.str_repeat($pump, $pumps).$suffix, 10_000, $withoutMatches) ? $pumps : null;
        }

        $this->assertSame($first, $exhausted, \sprintf('Oracle: the first pumps %s exhausts a limit of 10,000 on.', $pattern));
        $this->assertSame($later, null !== $first && self::exhausts($interpreted, $prefix.str_repeat($pump, $first + 4).$suffix, 80_000, $withoutMatches), \sprintf('Oracle: whether %s exhausts a limit of 80,000 four pumps later.', $pattern));

        $this->assertSame($later, (new WitnessCheck($pattern))->pays(RedosComplexity::Exponential, $prefix, $pump, $suffix, $withoutMatches), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string, withoutMatches: bool, first: int|null, later: bool}>
     */
    public static function provideExponentialWitnesses(): iterable
    {
        yield 'a cost that doubles with each pump' => ['pattern' => '/(?:a|a)+$/', 'prefix' => '', 'pump' => 'aa', 'suffix' => '!', 'withoutMatches' => false, 'first' => 6, 'later' => true];
        yield 'a search that fails at once' => ['pattern' => '/^(?<=b(?=(?:aa|a)+c))./', 'prefix' => 'b', 'pump' => 'aaaa', 'suffix' => '!c', 'withoutMatches' => false, 'first' => null, 'later' => false];
        // Four loops, the last made possessive: the cost grows as the cube of
        // the run.
        yield 'a cost that grows as a power of the run' => ['pattern' => '/^a*a*a*a*b!/', 'prefix' => '', 'pump' => 'aaaa', 'suffix' => '!', 'withoutMatches' => false, 'first' => 10, 'later' => false];
        // The search matches empty at the start, and without $matches PHP
        // tries that start again, refusing an empty match there.
        yield 'an empty match, with $matches' => ['pattern' => '/(?:|(?:a|a)*$)/', 'prefix' => '', 'pump' => 'aa', 'suffix' => '!', 'withoutMatches' => false, 'first' => null, 'later' => false];
        yield 'an empty match, without $matches' => ['pattern' => '/(?:|(?:a|a)*$)/', 'prefix' => '', 'pump' => 'aa', 'suffix' => '!', 'withoutMatches' => true, 'first' => 6, 'later' => true];
    }

    /**
     * A polynomial cost is paid where twice the pumps take three times as
     * many steps, counted with auto-possession off: on 16 pumps, or on the
     * most pumps, halved each time, whose steps stay within 20,000.
     *
     * @param array{int, int}|null $steps the steps of the pumps counted and of twice them; null
     *                                    when one pump already takes more than 20,000
     */
    #[Test]
    #[DataProvider('providePolynomialWitnesses')]
    public function test_pays_a_polynomial_cost_where_twice_the_pumps_take_three_times_as_many_steps(string $pattern, string $prefix, string $pump, string $suffix, int $pumps, ?array $steps, bool $pays): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        if (null === $steps) {
            $this->assertTrue(self::exhausts($counted, $prefix.$pump.$suffix, 20_000, false), \sprintf('Oracle: %s takes more than 20,000 steps on one pump.', $pattern));
        } else {
            $this->assertSame(16 !== $pumps, self::exhausts($counted, $prefix.str_repeat($pump, 2 * $pumps).$suffix, 20_000, false), \sprintf('Oracle: whether %s takes more than 20,000 steps on %d pumps.', $pattern, 2 * $pumps));
            $this->assertSame($steps, [PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, $pumps).$suffix), PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 2 * $pumps).$suffix)], \sprintf('Oracle: the steps of %s on %d then %d pumps.', $pattern, $pumps, 2 * $pumps));
        }

        $this->assertSame($pays, (new WitnessCheck($pattern))->pays(RedosComplexity::Polynomial, $prefix, $pump, $suffix, false), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string, pumps: int, steps: array{int, int}|null, pays: bool}>
     */
    public static function providePolynomialWitnesses(): iterable
    {
        yield 'two runs in a lookahead' => ['pattern' => '/^(?=a*a*\z)\w+/s', 'prefix' => '', 'pump' => 'a', 'suffix' => '!', 'pumps' => 16, 'steps' => [155, 563], 'pays' => true];
        yield 'a search that fails at once' => ['pattern' => '/(?<!aa(?=a+a+x))./u', 'prefix' => 'aa', 'pump' => 'a', 'suffix' => '!x', 'pumps' => 16, 'steps' => [3, 3], 'pays' => false];
        yield 'three runs, counted on 8 pumps' => ['pattern' => '/^a*a*a*b!/', 'prefix' => '', 'pump' => 'aaaa', 'suffix' => '!', 'pumps' => 8, 'steps' => [6546, 47906], 'pays' => true];
        yield 'three runs after a long prefix' => ['pattern' => '/^a*a*a*b!/', 'prefix' => str_repeat('a', 100), 'pump' => 'a', 'suffix' => '!', 'pumps' => 1, 'steps' => null, 'pays' => false];
    }

    /**
     * No delimiter is left for the verb that turns the JIT off: the engine
     * is not asked, and no cost is said to be paid, though PHP gives up.
     */
    #[Test]
    public function test_pays_nothing_where_no_delimiter_is_left_for_the_verbs(): void
    {
        $pattern = "_(?:a|a)+\$|[\x01#~%!@;,)}>[]_";
        $this->assertTrue(self::exhausts($pattern, str_repeat('aa', 32).'!', 1_000_000, false), 'Oracle: PHP gives up on 32 "aa" and a "!".');

        $this->assertFalse((new WitnessCheck($pattern))->pays(RedosComplexity::Exponential, '', 'aa', '!', false));
    }

    /**
     * The engine is asked under the tables of the locale given: "\xE9" is a
     * word character under fr_FR.ISO8859-1, not under C.
     */
    #[Test]
    public function test_pays_is_asked_under_the_tables_of_the_locale(): void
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

        $this->assertTrue((new WitnessCheck($pattern, locale: 'fr_FR.ISO8859-1'))->pays(RedosComplexity::Exponential, '', "\xE9", '!', false));
        $this->assertFalse((new WitnessCheck($pattern, locale: 'C'))->pays(RedosComplexity::Exponential, '', "\xE9", '!', false));
    }

    /**
     * Whether preg_match() gives up on the subject at the backtrack limit.
     */
    private static function exhausts(string $pattern, string $subject, int $limit, bool $withoutMatches): bool
    {
        $previous = ini_get('pcre.backtrack_limit');

        try {
            ini_set('pcre.backtrack_limit', (string) $limit);
            $result = $withoutMatches ? @preg_match($pattern, $subject) : @preg_match($pattern, $subject, $matches);

            return false === $result && \PREG_BACKTRACK_LIMIT_ERROR === preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous ? '1000000' : $previous);
        }
    }
}
