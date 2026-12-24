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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * Counts what the attempt on a text costs the running engine as the pump is
 * repeated.
 *
 * The count is PCRE2's match limit, the least one the attempt ends under, in
 * the interpreter. PCRE2 reads the run of a possessive repeat of one
 * character in one step, whatever its length, and makes possessive by itself
 * most repeats what follows cannot read into. The steps are counted without
 * that, on the pattern with each such character in a group of its own
 * (SearchCostProver::countable()): they grow with the time the attempt
 * takes, and the limit bounds that time. The attempt is pinned where it
 * starts, with the "A" modifier, for PCRE2 counts the limit afresh at each
 * start of a search, and runs with "(*NO_START_OPT)", so that a text too
 * short for a match costs what it reads. Whether PHP makes the attempt is
 * asked apart (isMade()).
 *
 * Each run takes the most it may last from the budget of the analysis: past
 * it, no more is asked.
 *
 * @internal
 */
final class WitnessCost
{
    private const NO_START_OPT = '(*NO_START_OPT)';

    private const NOTEMPTY_AT_START = '(*NOTEMPTY_ATSTART)';

    private const NO_AUTO_POSSESS = '(*NO_AUTO_POSSESS)';

    /**
     * How many bytes a step of the engine may read in the time of one that
     * reads a character: a reference compared at once, then the run of a
     * possessive repeat, in the pattern as it is.
     */
    private const COMPARED_BYTES = 1_024;

    private const RUN_BYTES = 128;

    /**
     * The pumps within which an exponential text takes more steps than are
     * counted, the pumps from one count to the next at most, how many times
     * as many steps the second takes, and what part of that growth the pumps
     * after it keep, at least.
     */
    private const MAX_PUMPS = 32;

    private const LATER_PUMPS = 4;

    private const COUNTED_GROWTH = 8;

    private const STEADY_GROWTH = 0.7;

    /**
     * The steps of the first count outgrows() compares with others, at
     * least, and the highest match limit a cost is asked to exhaust.
     */
    private const COMPARED_STEPS = 1_000;

    private const MAX_LIMIT = 1_000_000;

    /**
     * The pumps a polynomial text is counted on: those of the first count,
     * and those from one count to the next, the longest texts first. Twelve
     * pumps apart, loops that read two, three, four or six pumps a round
     * are counted at one place of their round.
     */
    private const COUNTS = [[16, 12], [16, 6], [8, 6], [4, 6], [8, 3], [4, 2], [2, 2], [1, 1], [0, 1]];

    /**
     * The match limit the counts of one text start from, the most steps one
     * takes, and the most a longer text is run for, to see that the cost
     * goes on growing, its bytes included.
     */
    private const FIRST_LIMIT = 128;

    private const MAX_COUNTED_STEPS = 20_000;

    private const MAX_FURTHER_STEPS = 200_000;

    private const FURTHER_BYTES = 2_000;

    /**
     * The attempt as PHP makes it, and the one whose every read is counted.
     */
    private readonly string $asRun;

    private readonly string $counting;

    /**
     * @var array<int, int|null> the steps of the attempt by the pumps it reads, null past the most
     *                           counted
     */
    private array $steps = [];

    /**
     * @param string $interpreted    the pattern as PHP runs it, in the interpreter
     * @param string $counted        the same, each read of a possessive repeat counted
     * @param bool   $isTied         whether a search makes its one attempt at the offset it is given
     * @param string $prefix         the text: a prefix, a pump repeated, a suffix
     * @param bool   $withoutMatches whether preg_match() is called without $matches, and makes the
     *                               attempt again after an empty match, refusing one there
     * @param int    $start          the byte the attempt starts at
     */
    private function __construct(
        private readonly string $interpreted,
        private readonly string $counted,
        private readonly PcreEngine $engine,
        private readonly Budget $budget,
        private readonly string $locale,
        private readonly bool $isTied,
        private readonly string $prefix = '',
        private readonly string $pump = '',
        private readonly string $suffix = '',
        private readonly bool $withoutMatches = false,
        private readonly int $start = 0,
    ) {
        $verbs = ($withoutMatches && $start > 0 ? self::NOTEMPTY_AT_START : '').self::NO_START_OPT;
        $this->asRun = substr_replace($interpreted, $verbs, 1, 0).'A';
        $this->counting = substr_replace($counted, $verbs, 1, 0).'A';
    }

    /**
     * Null where the engine cannot be asked: no delimiter is left for the
     * verbs, ini_set() is disabled or refuses a limit, or the machine cannot
     * set the locale.
     *
     * @param string $countable the pattern, each character a possessive repeat reads in a group of
     *                          its own
     * @param string $locale    the LC_CTYPE locale the pattern runs under
     * @param bool   $isTied    whether a search makes its one attempt at the offset it is given: with
     *                          "\G" or the A modifier
     */
    public static function of(string $pattern, string $countable, PcreEngine $engine, Budget $budget, string $locale, bool $isTied = false): ?self
    {
        $prepared = [];
        foreach ([$pattern, $countable] as $asked) {
            $interpreted = $engine->prepare(WitnessCheck::withoutLimits($asked));
            if (NoJit::VERB !== substr($interpreted, 1, \strlen(NoJit::VERB))) {
                return null;
            }

            $prepared[] = $interpreted;
        }

        if (PcreEngine::limitsWereNotSet($engine->match('/^/', '', 0, 0, new PcreLimits(self::FIRST_LIMIT, WitnessCheck::RECURSION_LIMIT)))) {
            return null;
        }

        try {
            CharacterTables::under($locale, static function (): void {});
        } catch (InvalidRegexOptionException) {
            return null;
        }

        return new self($prepared[0], substr_replace($prepared[1], self::NO_AUTO_POSSESS, 1, 0), $engine, $budget, $locale, $isTied);
    }

    /**
     * The cost on a text, the pump repeated between the prefix and the
     * suffix.
     */
    public function on(string $prefix, string $pump, string $suffix, bool $withoutMatches, int $start): self
    {
        return new self($this->interpreted, $this->counted, $this->engine, $this->budget, $this->locale, $this->isTied, $prefix, $pump, $suffix, $withoutMatches, $start);
    }

    /**
     * Whether the steps are multiplied with each pump. They are counted on
     * the most pumps that take 20,000 at most, then on up to four fewer,
     * until they are eight times less: as many pumps more must multiply them
     * nearly as much again, where a power of the pumps grows less and less.
     * PHP gives up on 64 pumps then: what bounds the run, "(?!.{20})", or
     * its copies, "(?:a|a){1,17}", stops a cost that only starts so.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function doubles(): bool
    {
        $most = 2 * self::MAX_PUMPS;
        $many = self::MAX_PUMPS;
        if (!$this->exhausts($many, self::MAX_COUNTED_STEPS) || !$this->runs($this->asRun, $this->start, $most, self::MAX_COUNTED_STEPS, self::RUN_BYTES)) {
            return false;
        }

        $few = 0;
        while ($many - $few > 1) {
            $pumps = intdiv($few + $many, 2);
            if ($this->exhausts($pumps, self::MAX_COUNTED_STEPS)) {
                $many = $pumps;
            } else {
                $few = $pumps;
            }
        }

        $steps = $this->steps($few);
        for ($apart = 1; null !== $steps && $apart <= min($few, self::LATER_PUMPS); $apart++) {
            $growth = $steps / ($this->steps($few - $apart) ?? $steps);
            if ($growth >= self::COUNTED_GROWTH) {
                $limit = (int) min(self::STEADY_GROWTH * $growth * $steps, self::MAX_LIMIT);

                return $this->exhausts($few + $apart, $limit) && $this->runs($this->asRun, $this->start, $most, self::MAX_LIMIT, self::RUN_BYTES) && $this->isReached($few, $steps);
            }
        }

        return false;
    }

    /**
     * The degree of the polynomial the steps grow as, the most given at
     * most; 0 or 1 where they grow no faster than the text.
     *
     * The steps are counted on one text more than the degree, at even
     * pumps: the differences between them, then between these, and so on,
     * are nought past the degree of a polynomial, and the last one that is
     * not gives it. The steps must then still pass half of what it adds on
     * more pumps, then on 2,000 bytes: "(?!.{9})" stops an attempt whose
     * first pumps cost more and more.
     *
     * Dozens of loops pass the most counted within a few pumps. The first
     * text that does takes one step more at least, and the last count only
     * adds to the one difference it is in, the degree of that being the
     * highest told.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function degree(int $most): int
    {
        foreach (self::COUNTS as [$first, $apart]) {
            if (null !== $this->steps($first + $most * $apart)) {
                break;
            }
        }

        $counts = [];
        for ($count = 0; $count <= $most; $count++) {
            $steps = $this->steps($first + $count * $apart);
            if (null === $steps) {
                if ([] !== $counts) {
                    $counts[] = self::MAX_COUNTED_STEPS + 1;
                }

                break;
            }

            $counts[] = $steps;
        }

        /** @var list<int> $differences the first count, the first difference, the first difference of these, and so on */
        $differences = [];
        for ($row = $counts; [] !== $row; $row = $next) {
            $differences[] = $row[0];
            $next = [];
            for ($at = 1; $at < \count($row); $at++) {
                $next[] = $row[$at] - $row[$at - 1];
            }
        }

        for ($degree = \count($differences) - 1; $degree > 1; $degree--) {
            if ($differences[$degree] > 0 && $this->goesOn($differences, $degree, $first, $apart)) {
                return $degree;
            }
        }

        return min(1, \count($counts));
    }

    /**
     * Whether the steps grow with the pumps more than those of a polynomial
     * of the degree could: once f pumps fill what its loops read at least,
     * and whatever stands outside them, they are at most
     * ((q - f) / (p - f))^degree times as many on q pumps as on p, and twice
     * that is asked. PHP gives up on 64 pumps then.
     *
     * @param int $filled the most pumps read before every loop went round once
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function outgrows(int $degree, int $filled): bool
    {
        $most = 2 * self::MAX_PUMPS;
        if (!$this->runs($this->asRun, $this->start, $most, self::MAX_COUNTED_STEPS, self::RUN_BYTES)) {
            return false;
        }

        $from = $filled;
        do {
            $steps = ++$from > $most ? null : $this->steps($from);
        } while (null !== $steps && $steps < self::COMPARED_STEPS);

        for ($pumps = $from + self::LATER_PUMPS; null !== $steps && $pumps <= $most; $pumps += self::LATER_PUMPS) {
            $limit = 2 * $steps * (($pumps - $filled) / ($from - $filled)) ** $degree;
            if ($limit > self::MAX_LIMIT) {
                return false;
            }

            if ($this->exhausts($pumps, (int) $limit)) {
                return $this->runs($this->asRun, $this->start, $most, self::MAX_LIMIT, self::RUN_BYTES) && $this->isReached($from, $steps);
            }
        }

        return false;
    }

    /**
     * Whether PHP makes the attempt on a text of 2,000 bytes, rather than
     * reject the text for what a match needs and it lacks.
     *
     * An attempt that costs more than what it reads exhausts the lowest
     * limit. It is pinned: a search that makes none there would go on to the
     * "x" of "!x" for "(?!(?:a|a)*$)x".
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function isMade(): bool
    {
        return '' !== $this->pump && $this->startsOn(self::FURTHER_BYTES);
    }

    /**
     * The bytes, counted from where the attempt starts, from which PHP makes
     * one it does not on fewer (pumpsFor()); null when it never does. PCRE2
     * looks for the last code unit a match needs first, until the subject is
     * too long for that (LastCodeUnit::CAP): sooner for an anchored search,
     * and for the pinned attempt, which tells whether that code unit alone
     * is missing.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function madeFrom(): ?int
    {
        if (!$this->startsOn(LastCodeUnit::ANCHORED_CAP)) {
            return null;
        }

        foreach ([LastCodeUnit::ANCHORED_CAP, LastCodeUnit::CAP] as $bytes) {
            if ($this->runs($this->counted, $this->start, $this->pumpsFor($bytes), 1, self::COMPARED_BYTES)) {
                return $bytes;
            }
        }

        return null;
    }

    /**
     * The least pumps with which so many bytes stand from where the attempt
     * starts on.
     */
    public function pumpsFor(int $bytes): int
    {
        return LastCodeUnit::repetitionsFor($bytes + $this->start, $this->prefix, $this->pump, $this->suffix);
    }

    /**
     * Whether PHP gives up on the text, at the backtrack limit it sets by
     * default.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function givesUp(int $pumps): bool
    {
        return $this->isMade()
            && $this->exhausts($pumps, self::MAX_COUNTED_STEPS)
            && $this->exhausts($pumps, WitnessCheck::BACKTRACK_LIMIT)
            && $this->runs($this->asRun, $this->start, $pumps, WitnessCheck::BACKTRACK_LIMIT, self::RUN_BYTES);
    }

    /**
     * Whether the steps on longer texts pass what the polynomial of a lower
     * degree through the first counts takes there, with half of what the
     * degree adds to it.
     *
     * @param list<int> $differences
     */
    private function goesOn(array $differences, int $degree, int $first, int $apart): bool
    {
        $limits = static function (int $rounds) use ($differences, $degree): float {
            $steps = 0.0;
            $ways = 1.0;
            for ($order = 0; $order < $degree; $order++) {
                $steps += $ways * $differences[$order];
                $ways *= ($rounds - $order) / ($order + 1);
            }

            return max(1.0, $steps + $ways * $differences[$degree] / 2);
        };

        $rounds = 2 * $degree + 2;
        if ($limits($rounds) > self::MAX_FURTHER_STEPS) {
            $rounds = $degree + 2;
        }

        while ($limits($rounds + 1) <= self::MAX_COUNTED_STEPS) {
            $rounds++;
        }

        $limit = $limits($rounds);
        $pumps = $first + $rounds * $apart;

        return $limit <= self::MAX_FURTHER_STEPS
            && $this->exhausts($pumps, (int) $limit)
            && $this->exhausts(max($pumps, $this->pumpsFor(self::FURTHER_BYTES)), (int) $limit)
            && $this->isReached($pumps, (int) $limit);
    }

    /**
     * The steps of the attempt: the lowest match limit it ends under; null
     * past the most counted.
     */
    private function steps(int $pumps): ?int
    {
        if (\array_key_exists($pumps, $this->steps)) {
            return $this->steps[$pumps];
        }

        $low = 0;
        $high = self::FIRST_LIMIT;
        while ($this->exhausts($pumps, $high)) {
            if (self::MAX_COUNTED_STEPS === $high) {
                return $this->steps[$pumps] = null;
            }

            $low = $high;
            $high = min(2 * $high, self::MAX_COUNTED_STEPS);
        }

        while ($high - $low > 1) {
            $limit = intdiv($low + $high, 2);
            if ($this->exhausts($pumps, $limit)) {
                $low = $limit;
            } else {
                $high = $limit;
            }
        }

        return $this->steps[$pumps] = $high;
    }

    /**
     * Whether the attempt, every read counted, exhausts the match limit.
     */
    private function exhausts(int $pumps, int $limit): bool
    {
        return $this->runs($this->counting, $this->start, $pumps, $limit, self::COMPARED_BYTES);
    }

    /**
     * Whether PHP makes the attempt pinned where it starts, with every
     * start-up optimization, on a text of so many bytes.
     */
    private function startsOn(int $bytes): bool
    {
        return $this->runs($this->counted.'A', $this->start, $this->pumpsFor($bytes), 1, self::COMPARED_BYTES);
    }

    /**
     * Whether the search gets to the attempt, where it makes others before:
     * one of its attempts exhausts the limit the attempt does. A search tied
     * to its offset makes it first, given the byte it starts at.
     */
    private function isReached(int $pumps, int $limit): bool
    {
        return 0 === $this->start || $this->isTied || $this->runs(substr_replace($this->counted, self::NO_START_OPT, 1, 0), 0, $pumps, max(1, $limit - 1), self::COMPARED_BYTES);
    }

    /**
     * Whether an attempt of the search from the offset exhausts the match
     * limit.
     *
     * @param int $bytes how many a step may read in the time of one that reads a character
     */
    private function runs(string $regex, int $offset, int $pumps, int $limit, int $bytes): bool
    {
        $subject = $this->prefix.str_repeat($this->pump, $pumps).$this->suffix;
        $this->budget->engineRun($limit, 1 + intdiv(\strlen($subject), $bytes));
        $limits = new PcreLimits($limit, WitnessCheck::RECURSION_LIMIT);
        $exhausted = false;
        CharacterTables::under($this->locale, function () use ($regex, $subject, $offset, $limits, &$exhausted): void {
            // PHP takes an offset with $matches alone.
            $match = $this->withoutMatches && 0 === $offset ? $this->engine->test($regex, $subject, $limits) : $this->engine->match($regex, $subject, 0, $offset, $limits);
            $exhausted = \PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError;
        });

        return $exhausted;
    }
}
