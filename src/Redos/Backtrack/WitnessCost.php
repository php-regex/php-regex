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
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Bytes;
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
 * asked apart (isMade()), and so is whether the search it makes from the
 * start of the text gets there (isReached()), on the longest text the cost
 * is asked on: a longer one may match before, as "/ba{16}|(?<=b)(?:a|a)*c/"
 * does from sixteen letters on.
 *
 * Each run takes the most it may last from the budget of the analysis, for
 * what a step and a call weigh with this pattern (AttemptWeight): past it,
 * no more is asked. Nor is it where the attempt goes deeper than the frames
 * held at once allow: PCRE2 stopped, which tells neither what the attempt
 * costs nor that it ends. Either way what is not known is no verdict.
 *
 * @internal
 */
final class WitnessCost
{
    private const NO_START_OPT = '(*NO_START_OPT)';

    private const NOTEMPTY_AT_START = '(*NOTEMPTY_ATSTART)';

    private const NO_AUTO_POSSESS = '(*NO_AUTO_POSSESS)';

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
     * What two numbers of steps told apart are apart by at least.
     */
    private const MARGIN = 1.1;

    /**
     * The bytes past which no text is shorter than the shortest match PCRE2
     * keeps, which it keeps in 16 bits; those of the text that tells how
     * deep the attempt goes on one of 500,000 bytes or more, and of the one
     * that does where each step may read a long run.
     */
    private const LONGEST_MINIMUM = 65_536;

    private const PROBED_BYTES = 50_000;

    private const PROBED_RUN_BYTES = 5_000;

    /**
     * The steps within which an attempt that holds a frame for each round of
     * a loop shows it, and the frames PHP's JIT has room for in the 192 KB of
     * its stack: it takes 8 to 32 bytes for what is one in the interpreter
     * (PCRE2 10.39 and 10.50, on loops of twenty-one shapes), and 64 are
     * left it.
     */
    private const DESCENT_STEPS = 10_000;

    private const JIT_FRAMES = 3_000;

    /**
     * The attempt as PHP makes it, and the one whose every read is counted.
     */
    private readonly string $asRun;

    private readonly string $counting;

    /**
     * The degree the first counts grow as, and the most pumps they were seen
     * to double up to.
     */
    private int $degree = 1;

    private int $doubled = 0;

    /**
     * @var array<int, int|null> the steps of the attempt by the pumps it reads, null past the most
     *                           counted
     */
    private array $steps = [];

    /**
     * @var array<int, bool> whether the attempt takes more steps than one that reads the text once,
     *                       by the pumps it is asked on
     */
    private array $slow = [];

    /**
     * @param string $interpreted    the pattern as PHP runs it, in the interpreter
     * @param string $counted        the same, each read of a possessive repeat counted
     * @param bool   $isTied         whether a search makes its one attempt at the offset it is given
     * @param bool   $countsRuns     whether the counted pattern writes each character of a run apart
     * @param bool   $isAlone        whether an attempt pinned at an offset tells what the search does
     *                               there: not where "\G" or a verb such as "(*COMMIT)" may stand
     * @param bool   $turnsTheJitOff whether the pattern opens with "(*NO_JIT)": PHP never runs it
     *                               under the JIT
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
        private readonly AttemptWeight $weight,
        private readonly bool $countsRuns,
        private readonly bool $isAlone,
        private readonly bool $turnsTheJitOff,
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
     * @param string        $countable the pattern, each character a possessive repeat reads in a group
     *                                 of its own
     * @param string        $locale    the LC_CTYPE locale the pattern runs under
     * @param bool          $isTied    whether a search makes its one attempt at the offset it is given:
     *                                 with "\G" or the A modifier
     * @param AttemptWeight $weight    what a step of the pattern and a call to the engine cost
     */
    public static function of(string $pattern, string $countable, PcreEngine $engine, Budget $budget, string $locale, bool $isTied = false, AttemptWeight $weight = new AttemptWeight()): ?self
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

        $isAlone = !str_contains($pattern, '(*') && !str_contains($pattern, '\G');

        $turnsTheJitOff = \in_array('NO_JIT', StartOptions::items(NoJit::split($pattern)[1] ?? ''), true);

        return new self($prepared[0], substr_replace($prepared[1], self::NO_AUTO_POSSESS, 1, 0), $engine, $budget, $locale, $isTied, $weight, $pattern !== $countable, $isAlone, $turnsTheJitOff);
    }

    /**
     * The cost on a text, the pump repeated between the prefix and the
     * suffix.
     */
    public function on(string $prefix, string $pump, string $suffix, bool $withoutMatches, int $start): self
    {
        return new self($this->interpreted, $this->counted, $this->engine, $this->budget, $this->locale, $this->isTied, $this->weight, $this->countsRuns, $this->isAlone, $this->turnsTheJitOff, $prefix, $pump, $suffix, $withoutMatches, $start);
    }

    /**
     * Whether the steps are multiplied with each pump. They are counted on
     * the most pumps that take 20,000 at most, then on up to four fewer,
     * until they are eight times less: as many pumps more must multiply them
     * nearly as much again, where a power of the pumps grows less and less.
     * PHP gives up on 64 pumps then, in the search it makes from the start
     * of the text: what bounds the run, "(?!.{20})", or its copies,
     * "(?:a|a){1,17}", stops a cost that only starts so.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function doubles(): bool
    {
        $most = 2 * self::MAX_PUMPS;
        $many = self::MAX_PUMPS;
        if (!$this->exhausts($many, self::MAX_COUNTED_STEPS) || !$this->isGivenUp($most, self::MAX_COUNTED_STEPS)) {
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

                return $this->exhausts($few + $apart, $limit) && $this->goesOnUntilGivenUp($most, $few);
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
     * more pumps, then on 2,000 bytes, or past the most characters the
     * pattern counts: "(?!.{9})" and "(?=.{1,2048}$)" stop an attempt whose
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
        if (!$this->isGivenUp($most, self::MAX_COUNTED_STEPS)) {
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
                return $this->goesOnUntilGivenUp($most, $from);
            }
        }

        return false;
    }

    /**
     * Whether PHP makes the attempt on a text of 2,000 bytes, rather than
     * reject the text for what a match needs and it lacks.
     *
     * An attempt that costs more than what it reads exhausts the lowest
     * limit. It is asked pinned: a search that makes none there would go on
     * to the "x" of "!x" for "(?!(?:a|a)*$)x". The search is asked too:
     * PCRE2 looks for the code unit a match needs after the one it starts
     * with, which it does not keep for an anchored pattern. The "x" of
     * "x000" is not the second one "(?:x\d+\d[^b]*){2,}" needs.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function isMade(): bool
    {
        return '' !== $this->pump && $this->isMadeOn($this->pumpsFor(self::FURTHER_BYTES));
    }

    /**
     * The least pumps PHP makes the attempt on, of a text it makes it on
     * within 2,000 bytes; 0 where the first ones are enough. PCRE2 rejects a
     * text shorter than the shortest match, "(\s+)+;([a-z]{300})\2" on fewer
     * than 602 bytes, in the interpreter and under the JIT alike. Those of
     * the 2,000 bytes where the budget runs out first.
     */
    public function madeFrom(): int
    {
        $most = $this->pumpsFor(self::FURTHER_BYTES);

        try {
            return $most <= self::MAX_PUMPS || $this->isMadeOn(self::MAX_PUMPS) ? 0 : self::least(self::MAX_PUMPS, $most, $this->isMadeOn(...));
        } catch (ModelLimitException) {
            return $most;
        }
    }

    /**
     * The least pumps the text of a verdict proven on fewer costs something
     * on in the interpreter, at the limits PHP sets by default, then under
     * its JIT, for a text PHP makes no attempt on within 2,000 bytes; each
     * null where no such number is known. Null instead of both where PHP
     * pays that cost on no text.
     *
     * PCRE2 rejects a text shorter than the shortest match, and one without
     * the last code unit a match needs, which it looks for until the text is
     * too long for that: on 5,000 bytes for an anchored attempt, on
     * 5,000,000 for another, and on 500,001 under the JIT for both. The
     * attempt pinned on more bytes than a shortest match holds tells whether
     * that code unit is all the text lacks.
     *
     * The interpreter is then asked the least text, as PHP runs it: a check
     * of the length may stop the attempt there, "(?=.{1,2048}$)", and a loop
     * that holds a frame for each round goes past the recursion limit before
     * the cost shows. So does it past the stack of the JIT, which is not
     * asked: how deep the attempt goes is (pays()). A pattern that turns the
     * JIT off costs what it does in the interpreter.
     *
     * @param bool $doubles whether the steps are multiplied with each pump, rather than grow as a
     *                      polynomial
     *
     * @throws ModelLimitException when the budget runs out before a text is known to be tried
     *
     * @return array{int|null, int|null}|null
     */
    public function paidFrom(bool $doubles): ?array
    {
        if ($this->weight->reach > LastCodeUnit::CAP || !$this->startsOn(self::LONGEST_MINIMUM)) {
            return null;
        }

        $isLookedFor = true;
        $few = $this->pumpsFor(self::FURTHER_BYTES);
        $least = $this->pumpsFor(LastCodeUnit::CAP);
        foreach ([LastCodeUnit::ANCHORED_CAP, self::LONGEST_MINIMUM] as $bytes) {
            $pumps = $this->pumpsFor($bytes);
            if ($this->isMadeOn($pumps)) {
                // Tried on a text a byte short of the cap: it was too short.
                $isLookedFor = $pumps - 1 <= $few || !$this->isMadeOn($pumps - 1);
                $least = $isLookedFor ? $pumps : self::least($few, $pumps - 1, $this->isMadeOn(...));

                break;
            }

            $few = $pumps;
        }

        $underJit = $isLookedFor ? $this->pumpsFor(LastCodeUnit::JIT_CAP) : $least;
        $pays = $this->pays($least, WitnessCheck::RECURSION_LIMIT, $doubles);
        if (false === $pays || (null === $pays && !$this->isSlowOn($least, $doubles))) {
            $past = $this->pumpsPastTheCounts();
            if ($past <= $least || true !== $this->pays($past, WitnessCheck::RECURSION_LIMIT, $doubles)) {
                return null;
            }

            // Most checks of the length fail within a few steps: these are
            // asked first, and all it takes where they do not tell.
            $quick = self::least($least, $past, fn (int $pumps): bool => $this->isGivenUp($pumps, self::DESCENT_STEPS));
            $least = true === $this->pays($quick, WitnessCheck::RECURSION_LIMIT, $doubles)
                ? $quick
                : self::least($quick, $past, fn (int $pumps): bool => true === $this->pays($pumps, WitnessCheck::RECURSION_LIMIT, $doubles));
            $pays = true;
            $underJit = max($least, $underJit);
        }

        if (!$this->isReached(min($least, $this->probed(self::PROBED_BYTES)), self::COMPARED_STEPS)) {
            return null;
        }

        $interpreted = true === $pays ? $least : null;
        if ($this->turnsTheJitOff) {
            return [$interpreted, $interpreted];
        }

        return [$interpreted, true === $this->pays($underJit, self::JIT_FRAMES, $doubles) ? $underJit : null];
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
     * default, in the search it makes from its start.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function givesUp(int $pumps): bool
    {
        return $this->isMade()
            && $this->exhausts($pumps, self::MAX_COUNTED_STEPS)
            && $this->exhausts($pumps, WitnessCheck::BACKTRACK_LIMIT)
            && $this->isGivenUp($pumps, WitnessCheck::BACKTRACK_LIMIT)
            && $this->isReached($pumps, WitnessCheck::BACKTRACK_LIMIT, true);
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
        $this->degree = $degree;
        $polynomial = static function (int $pumps, float $share = 1.0) use ($differences, $degree, $first, $apart): float {
            $rounds = ($pumps - $first) / $apart;
            $steps = 0.0;
            $ways = 1.0;
            for ($order = 0; $order < $degree; $order++) {
                $steps += $ways * $differences[$order];
                $ways *= ($rounds - $order) / ($order + 1);
            }

            return max(1.0, $steps + $ways * $differences[$degree] * $share);
        };
        $limits = static fn (int $rounds): float => $polynomial($first + $rounds * $apart, 0.5);

        $rounds = 2 * $degree + 2;
        if ($limits($rounds) > self::MAX_FURTHER_STEPS) {
            $rounds = $degree + 2;
        }

        while ($limits($rounds + 1) <= self::MAX_COUNTED_STEPS) {
            $rounds++;
        }

        $limit = $limits($rounds);
        $pumps = $first + $rounds * $apart;
        if ($limit > self::MAX_FURTHER_STEPS || !$this->exhausts($pumps, (int) $limit)) {
            return false;
        }

        $further = max($pumps, $this->pumpsFor(self::FURTHER_BYTES), $this->pumpsPastTheCounts());

        // One count within what the checks count, below the others, is no
        // more than a term the steps on more pumps would lack.
        return ($first + $apart >= $this->pumpsPastTheChecks() || $this->growsPastTheCounts($polynomial, $pumps))
            && $this->exhausts($further, (int) $limit)
            && $this->isReached($further, (int) $limit);
    }

    /**
     * Whether the steps still grow as the polynomial of the first counts
     * where the text is past every character the pattern counts.
     *
     * A text within "(?!.{400})" tells nothing of a longer one, which that
     * check stops, whatever reads it before: "(?=((\w))*+)" takes more steps
     * the longer it is, as many times more as the text is longer. Two texts
     * past the counts tell, one twice the other: a polynomial of degree two
     * takes four times as many steps on the second, and what is read once,
     * or stops, twice as many, or up to three times where the counts read
     * less at the end of the text, "(?=.*.{1,400}-)". Where the first one
     * takes more than the polynomial, for what a check takes besides, longer
     * ones are asked.
     *
     * Where the second one takes more than a million, the steps are compared
     * with the most an attempt of a lower degree takes (isSlowerThan()).
     *
     * @param \Closure(int): float $polynomial the steps on so many pumps
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function growsPastTheCounts(\Closure $polynomial, int $pumps): bool
    {
        $past = $this->pumpsPastTheCounts();
        // From so many times the counts on, a step of the length that is
        // tried a character less at each end of the text adds at most this
        // to a text twice as long.
        $times = 1 << min(3, $this->degree - 1);
        $most = self::MARGIN * ((2 * $times - 1) / ($times - 1)) ** ($this->degree - 1);
        for ($asked = max($pumps, $times * $past); ($limit = self::MARGIN * $polynomial($asked)) * $most <= self::MAX_LIMIT; $asked *= 2) {
            if (!$this->exhausts($asked, (int) $limit)) {
                return $this->exhausts(2 * $asked, (int) ($limit * $most));
            }
        }

        for ($asked = max($pumps, $past); ($limit = $this->weight->bound->steps($this->length($asked), $this->degree - 1)) < self::MAX_LIMIT; $asked *= 2) {
            if (self::MARGIN * $limit < $polynomial($asked)) {
                return $this->isSlowerThan($limit, $asked);
            }
        }

        return false;
    }

    /**
     * Whether the attempt goes over the text again and again on so many
     * pumps, more than those its steps were counted on: a check of the
     * length may stop it within, or past, the lengths it counts.
     *
     * Past every character the pattern counts, all texts are alike: the
     * least of them is asked, or 64 pumps, which steps that double are known
     * to within. They are compared with the most an attempt takes that reads
     * no text in two ways. None is asked where the steps were counted past
     * the counts, or seen to grow there (growsPastTheCounts()).
     *
     * @param bool $doubles whether the steps are multiplied with each pump, rather than grow as a
     *                      polynomial
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function isSlowOn(int $pumps, bool $doubles): bool
    {
        $past = $this->pumpsPastTheChecks();
        if ($pumps >= $past && (!$doubles || $this->doubled >= $past)) {
            return true;
        }

        $asked = $doubles ? min($pumps, max($this->pumpsPastTheCounts(), 2 * self::MAX_PUMPS)) : $pumps;

        return $this->isSlowerThan($this->weight->bound->steps($this->length($asked), $doubles ? null : $this->degree - 1), $asked);
    }

    /**
     * Whether the attempt takes more steps than the bound, one below the
     * million PHP gives up at.
     */
    private function isSlowerThan(float $bound, int $pumps): bool
    {
        return $bound < self::MAX_LIMIT && ($this->slow[$pumps] ??= $this->exhausts($pumps, (int) $bound));
    }

    /**
     * Whether the attempt, as PHP runs it, goes over the text again and
     * again before it holds as many frames: false where it ends by itself,
     * null where it goes deeper, or is not known to go no deeper.
     *
     * Past what the pattern counts, an attempt goes as deep for each
     * character of a longer text: one of 50,000 bytes tells, with as many
     * frames in proportion, or one of 5,000 where a step may read a run
     * whole.
     *
     * @param int $frames the frames the engine has room for
     */
    private function pays(int $pumps, int $frames, bool $doubles): ?bool
    {
        $asked = min($pumps, $this->probed(self::PROBED_BYTES));
        if ($this->weight->affordable(self::DESCENT_STEPS, $this->bytes($asked)) < self::DESCENT_STEPS) {
            $asked = min($pumps, $this->probed(self::PROBED_RUN_BYTES));
        }

        $limit = max(self::DESCENT_STEPS, $this->weight->affordable($this->checked(), $this->bytes($asked)));
        $frames = max(1, (int) ($frames * ($asked / $pumps)));

        try {
            $error = $this->ask($this->asRun, $this->start, $asked, $limit, true, 1, $frames)->pcreError;

            return \PREG_RECURSION_LIMIT_ERROR === $error ? null : $this->isSlowOn($pumps, $doubles);
        } catch (ModelLimitException) {
            return null;
        }
    }

    /**
     * The steps a check of the length takes before it fails, at most; no more
     * than PHP gives up on.
     */
    private function checked(): int
    {
        return (int) min($this->weight->bound->steps(0), self::MAX_LIMIT);
    }

    /**
     * The least pumps past the counts with which a text of so many bytes
     * tells how deep the attempt goes on a longer one.
     */
    private function probed(int $bytes): int
    {
        return max($this->pumpsFor($bytes), $this->pumpsPastTheCounts());
    }

    /**
     * The least pumps that hold what the most given do, and the few given
     * do not.
     *
     * @param \Closure(int): bool $holds
     */
    private static function least(int $few, int $most, \Closure $holds): int
    {
        while ($most - $few > 1) {
            $pumps = intdiv($few + $most, 2);
            if ($holds($pumps)) {
                $most = $pumps;
            } else {
                $few = $pumps;
            }
        }

        return $most;
    }

    /**
     * The characters of the text of so many pumps.
     */
    private function length(int $pumps): int
    {
        return $this->characters($this->prefix) + $pumps * $this->characters($this->pump) + $this->characters($this->suffix);
    }

    /**
     * Whether PHP makes the attempt on so many pumps: pinned, and in a
     * search.
     */
    private function isMadeOn(int $pumps): bool
    {
        return $this->runs($this->counted.'A', $this->start, $pumps, 1)
            && $this->runs($this->counted, $this->start, $pumps, 1);
    }

    /**
     * Whether PHP gives up on the pumps in the search it makes from the
     * start of the text, at the backtrack limit it sets by default, the
     * steps known to be multiplied from the fewer pumps given on.
     *
     * A step may read a long run at once: as many are asked as such steps
     * leave time for, no fewer than are counted. Where the pumps stand
     * within the characters the pattern counts, they are more than its
     * counts could take besides: "(?:a|a){1,17}" reads seventeen in 131,072
     * ways, and is asked them all.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function goesOnUntilGivenUp(int $pumps, int $fewer): bool
    {
        $past = $this->pumpsPastTheChecks();
        $bound = match (true) {
            $fewer < $past && $pumps >= $past => $this->weight->bound->steps($this->length($pumps)),
            $fewer < $this->pumpsPastTheCounts() => $this->checked(),
            default => 0,
        };
        if ($bound > self::MAX_LIMIT) {
            return false;
        }

        $this->doubled = $fewer;
        $limit = max(self::MAX_COUNTED_STEPS, (int) $bound, $this->weight->affordable(self::MAX_LIMIT, $this->bytes($pumps)));

        return $this->isGivenUp($pumps, $limit) && $this->isReached($pumps, $limit, true);
    }

    /**
     * The least pumps that stand past every character the pattern counts.
     */
    private function pumpsPastTheCounts(): int
    {
        return $this->pumpsOf($this->weight->reach);
    }

    /**
     * The least pumps that stand past every character counted by what may
     * stop an attempt on a longer text.
     */
    private function pumpsPastTheChecks(): int
    {
        return $this->pumpsOf($this->weight->checked);
    }

    /**
     * The least pumps of so many characters.
     */
    private function pumpsOf(int $characters): int
    {
        $pump = max(1, $this->characters($this->pump));

        return intdiv($characters + $pump - 1, $pump);
    }

    private function bytes(int $pumps): int
    {
        return \strlen($this->prefix) + $pumps * \strlen($this->pump) + \strlen($this->suffix);
    }

    private function characters(string $text): int
    {
        return \count(Utf8::decode($text, $this->weight->unicode) ?? Bytes::split($text));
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
        return $this->runs($this->counting, $this->start, $pumps, $limit);
    }

    /**
     * Whether the attempt exhausts the match limit as PHP makes it, each run
     * of a possessive repeat read in one step.
     */
    private function isGivenUp(int $pumps, int $limit): bool
    {
        return $this->runs($this->asRun, $this->start, $pumps, $limit, true);
    }

    /**
     * Whether PHP makes the attempt pinned where it starts, with every
     * start-up optimization, on a text of so many bytes.
     */
    private function startsOn(int $bytes): bool
    {
        return $this->runs($this->counted.'A', $this->start, $this->pumpsFor($bytes), 1);
    }

    /**
     * Whether the search PHP makes from the start of the text gets to the
     * attempt, known to exhaust the limit: each attempt it makes before
     * fails. They are asked one by one, for most fail within a few steps.
     * Where one does not, or cannot be asked apart, the whole search is, and
     * one of its attempts exhausts the limit too. A search tied to its
     * offset makes the attempt first, given the byte it starts at.
     *
     * @param bool $asRun whether the attempt is known to as PHP makes it
     */
    private function isReached(int $pumps, int $limit, bool $asRun = false): bool
    {
        if (0 === $this->start || $this->isTied) {
            return true;
        }

        $search = substr_replace($asRun ? $this->interpreted : $this->counted, self::NO_START_OPT, 1, 0);
        $isAsked = $this->isAlone && !$this->withoutMatches;
        for ($offset = 0; $isAsked && $offset < $this->start; $offset++) {
            // Inside a character no attempt starts.
            if ($this->weight->unicode && 0x80 === (\ord($this->prefix[$offset] ?? "\0") & 0xC0)) {
                continue;
            }

            foreach ([self::FIRST_LIMIT, self::MAX_COUNTED_STEPS] as $few) {
                $matched = $this->ask($search.'A', $offset, $pumps, $few, $asRun)->matched;
                if (null !== $matched) {
                    break;
                }
            }

            if (true === $matched) {
                return false;
            }

            $isAsked = null !== $matched;
        }

        return $isAsked || $this->runs($search, 0, $pumps, $limit, $asRun, $this->start + 1);
    }

    /**
     * Whether an attempt of the search from the offset exhausts the match
     * limit.
     *
     * @param bool $asRun    whether the pattern runs as PHP runs it, rather than each read counted
     * @param int  $attempts how many attempts the search makes until one does, at most
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function runs(string $regex, int $offset, int $pumps, int $limit, bool $asRun = false, int $attempts = 1): bool
    {
        return \PREG_BACKTRACK_LIMIT_ERROR === $this->ask($regex, $offset, $pumps, $limit, $asRun, $attempts)->pcreError;
    }

    /**
     * What the engine answers on the text under the match limit.
     *
     * @param int|null $frames the recursion limit whose error is an answer; null where the attempt may
     *                         go as deep as the frames held at once allow, and is not known past it
     *
     * @throws ModelLimitException when the budget runs out, or the attempt goes too deep to say what
     *                             it costs
     */
    private function ask(string $regex, int $offset, int $pumps, int $limit, bool $asRun, int $attempts = 1, ?int $frames = null): PcreMatch
    {
        $bytes = $this->bytes($pumps);
        $this->budget->engineRun($limit, $attempts * $this->weight->times($bytes, $asRun, $asRun || !$this->countsRuns), $this->weight->call($bytes));
        $subject = $this->prefix.str_repeat($this->pump, $pumps).$this->suffix;
        $limits = new PcreLimits($limit, $this->weight->recursionLimit($frames ?? WitnessCheck::RECURSION_LIMIT));
        $match = new PcreMatch(null);
        CharacterTables::under($this->locale, function () use ($regex, $subject, $offset, $limits, &$match): void {
            // PHP takes an offset with $matches alone.
            $match = $this->withoutMatches && 0 === $offset ? $this->engine->test($regex, $subject, $limits) : $this->engine->match($regex, $subject, 0, $offset, $limits);
        });
        if (null === $frames && \PREG_RECURSION_LIMIT_ERROR === $match->pcreError) {
            throw ModelLimitException::budget('Frames');
        }

        return $match;
    }
}
