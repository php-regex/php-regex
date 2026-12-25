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
     * The part of the steps a count of them may be over by, where what is
     * asked is how many times as many another text takes.
     */
    private const ABOUT = 64;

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
     * takes, no more than a part of those one question may ask for, and the
     * most a longer text is run for, to see that the cost goes on growing,
     * its bytes included.
     */
    private const FIRST_LIMIT = 128;

    private const MAX_COUNTED_STEPS = 20_000;

    private const FEWEST_COUNTED_STEPS = 5_000;

    private const COUNTED_PART = 16;

    private const MAX_FURTHER_STEPS = 200_000;

    private const FURTHER_BYTES = 2_000;

    /**
     * How many of the next lengths a text is asked on where the attempt ends
     * within that part of the steps it was asked for.
     */
    private const NEXT_LENGTHS = 8;

    private const STOPPED_PART = 8;

    /**
     * How many times as many steps the last question about a text may take
     * as another one.
     */
    private const LAST_TIMES = 4;

    /**
     * The steps for each character of the text within which an attempt gets
     * to the end of it the first time.
     */
    private const STEPS_A_CHARACTER = 4;

    /**
     * How deep an attempt that keeps nothing for a round goes on 2,000 bytes.
     * One that goes no deeper there stays within the recursion limit on
     * 5,000,000 bytes, and within the stack of the JIT on 500,001.
     */
    private const FLAT = 16;

    /**
     * The bytes past which no text is shorter than the shortest match PCRE2
     * keeps, which it keeps in 16 bits; and those of the longest text the
     * attempts of a search before the one that costs are asked on.
     */
    private const LONGEST_MINIMUM = 65_536;

    private const PROBED_BYTES = 50_000;

    /**
     * The attempt as PHP makes it, and the one whose every read is counted.
     */
    private readonly string $asRun;

    private readonly string $counting;

    /**
     * @var (\Closure(int): float)|null the steps the degree of a polynomial takes at least, by the
     *                                  pumps
     */
    private ?\Closure $expected = null;

    /**
     * The most pumps the steps were seen to double up to.
     */
    private int $doubled = 0;

    private ?bool $isFlat = null;

    /**
     * @var array<string, int|null> the steps of the attempt by the pumps it reads and the most
     *                              counted, null past these
     */
    private array $steps = [];

    /**
     * @var array<string, AttackAnswer> what PHP answered, by the pumps, the limit and the engine, and
     *                                  the counted attempt, by the pumps and the part of its steps
     */
    private array $answers = [];

    /**
     * @param string            $interpreted    the pattern as PHP runs it, in the interpreter
     * @param string            $counted        the same, each read of a possessive repeat counted
     * @param bool              $isTied         whether a search makes its one attempt at the offset it is given
     * @param bool              $countsRuns     whether the counted pattern writes each character of a run apart
     * @param bool              $isAlone        whether an attempt pinned at an offset tells what the search does
     *                                          there: not where "\G" or a verb such as "(*COMMIT)" may stand
     * @param bool              $turnsTheJitOff whether the pattern opens with "(*NO_JIT)": PHP never runs it
     *                                          under the JIT
     * @param string            $given          the pattern as PHP is given it, for the JIT
     * @param list<Budget>|null $lengths        what the questions about the least length draw on, those to the
     *                                          interpreter and those to the JIT, then the last one about
     *                                          the proof
     * @param string            $prefix         the text: a prefix, a pump repeated, a suffix
     * @param bool              $withoutMatches whether preg_match() is called without $matches, and makes the
     *                                          attempt again after an empty match, refusing one there
     * @param int               $start          the byte the attempt starts at
     */
    private function __construct(
        private readonly string $interpreted,
        private readonly string $counted,
        private readonly PcreEngine $engine,
        private Budget $budget,
        private readonly string $locale,
        private readonly bool $isTied,
        private readonly AttemptWeight $weight,
        private readonly bool $countsRuns,
        private readonly bool $isAlone,
        public readonly bool $turnsTheJitOff,
        private readonly string $given,
        private readonly ?PcreEngine $jit = null,
        private readonly ?array $lengths = null,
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
     * @param string            $countable the pattern, each character a possessive repeat reads in a group
     *                                     of its own
     * @param string            $locale    the LC_CTYPE locale the pattern runs under
     * @param bool              $isTied    whether a search makes its one attempt at the offset it is given:
     *                                     with "\G" or the A modifier
     * @param AttemptWeight     $weight    what a step of the pattern and a call to the engine cost
     * @param PcreEngine|null   $jit       the engine under the JIT; null where it is not to be asked
     * @param list<Budget>|null $lengths   what the questions about the least length that costs draw on,
     *                                     apart from the proof, those to the interpreter and those to the
     *                                     JIT, then the last one about the proof; the budget given when
     *                                     null
     */
    public static function of(string $pattern, string $countable, PcreEngine $engine, Budget $budget, string $locale, bool $isTied = false, AttemptWeight $weight = new AttemptWeight(), ?PcreEngine $jit = null, ?array $lengths = null): ?self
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

        return new self($prepared[0], substr_replace($prepared[1], self::NO_AUTO_POSSESS, 1, 0), $engine, $budget, $locale, $isTied, $weight, $pattern !== $countable, $isAlone, $turnsTheJitOff, ltrim(WitnessCheck::withoutLimits($pattern)), $jit, $lengths);
    }

    /**
     * The cost on a text, the pump repeated between the prefix and the
     * suffix.
     */
    public function on(string $prefix, string $pump, string $suffix, bool $withoutMatches, int $start): self
    {
        return new self($this->interpreted, $this->counted, $this->engine, $this->budget, $this->locale, $this->isTied, $this->weight, $this->countsRuns, $this->isAlone, $this->turnsTheJitOff, $this->given, $this->jit, $this->lengths, $prefix, $pump, $suffix, $withoutMatches, $start);
    }

    /**
     * The least length PHP pays the text from, asked on a budget of its own:
     * what it takes is not taken from the proof.
     *
     * @param bool $doubles whether the steps are multiplied with each pump, rather than grow as a
     *                      polynomial
     * @param int  $paidOn  the pumps PHP is known to pay on (paidOn()); 0 for a text it makes the
     *                      attempt on within 2,000 bytes
     */
    public function paidLength(bool $doubles, int $paidOn = 0): PaidLength
    {
        [$interpreted, $underJit] = $this->lengths ?? [$this->budget, $this->budget];

        return new PaidLength($this->drawingOn($interpreted), $this->drawingOn($underJit), $doubles, $paidOn);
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

        $steps = $this->steps($few, self::MAX_COUNTED_STEPS, self::ABOUT);
        for ($apart = 1; null !== $steps && $apart <= min($few, self::LATER_PUMPS); $apart++) {
            $growth = $steps / ($this->steps($few - $apart, self::MAX_COUNTED_STEPS, self::ABOUT) ?? $steps);
            if ($growth >= self::COUNTED_GROWTH) {
                $more = (int) min(self::STEADY_GROWTH * $growth * $steps, self::MAX_LIMIT);
                $within = static fn (int $limit): int => min($most, $few + (int) ceil($apart * log(2 * $limit / $steps, $more / $steps)));
                if ($few >= $this->pumpsPastTheCounts()) {
                    return $this->exhausts($few + $apart, $more) && $this->goesOnUntilGivenUp($most, $few, $within(self::MAX_LIMIT));
                }

                // Within the characters the pattern counts, the steps must
                // keep that pace, as no polynomial does, past those its
                // counts could take.
                $limit = max($more, (int) min($this->weight->bound()->steps(0), $this->weight->affordable(self::MAX_LIMIT, $this->bytes($most))));

                return $this->exhausts($within($limit), $limit) && $this->goesOnUntilGivenUp($most, $few, $within(self::MAX_LIMIT));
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
        // Fewer where each step lasts long, for the questions that follow.
        $counted = min(self::MAX_COUNTED_STEPS, max(self::FEWEST_COUNTED_STEPS, intdiv($this->countable($this->pumpsFor(self::FURTHER_BYTES)), self::COUNTED_PART)));
        foreach (self::COUNTS as [$first, $apart]) {
            if (null !== $this->steps($first + $most * $apart, $counted)) {
                break;
            }
        }

        $counts = [];
        for ($count = 0; $count <= $most; $count++) {
            $steps = $this->steps($first + $count * $apart, $counted);
            if (null === $steps) {
                if ([] !== $counts) {
                    $counts[] = $counted + 1;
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
                return $this->goesOnUntilGivenUp($most, $from, $most);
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
     * Pumps the attempt costs that much on, of a text PHP makes no attempt
     * on within 2,000 bytes; null where it costs it on none.
     *
     * PCRE2 rejects a text shorter than the shortest match, and one without
     * the last code unit a match needs, which it looks for until the text is
     * too long for that. The attempt pinned on more bytes than a shortest
     * match holds tells whether that code unit is all the text lacks. A
     * check of the length may stop the attempt there, "(?=.{1,2048}$)", or
     * let it go on within the lengths it counts, or past them. What PHP pays
     * at its default limits, and from which length on, is asked apart
     * (PaidLength).
     *
     * @param bool $doubles whether the steps are multiplied with each pump, rather than grow as a
     *                      polynomial
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function paidOn(bool $doubles): ?int
    {
        if ($this->weight->reach > LastCodeUnit::CAP || !$this->startsOn(self::LONGEST_MINIMUM)) {
            return null;
        }

        $few = $this->pumpsFor(self::FURTHER_BYTES);
        $paid = $this->pumpsFor(LastCodeUnit::CAP);
        foreach ([LastCodeUnit::ANCHORED_CAP, self::LONGEST_MINIMUM] as $bytes) {
            $pumps = $this->pumpsFor($bytes);
            if ($this->isMadeOn($pumps)) {
                $paid = $pumps;
                if (!$this->isSlowOn($paid, $doubles)) {
                    // A check may let a text by that is no longer than the
                    // shortest match by much.
                    $paid = self::least($few, $paid, $this->isMadeOn(...));
                }

                break;
            }

            $few = $pumps;
        }

        if (!$this->isSlowOn($paid, $doubles)) {
            $past = $this->pumpsPastTheCounts();
            if ($past <= $paid || !$this->isSlowOn($past, $doubles)) {
                return null;
            }

            $paid = $past;
        }

        return $this->isReached(min($paid, max($this->pumpsFor(self::PROBED_BYTES), $this->pumpsPastTheCounts())), self::COMPARED_STEPS) ? $paid : null;
    }

    /**
     * What the attempt ends as on so many pumps, on the pattern as PHP runs
     * it, where a search makes it. It is asked pinned, for a search whose
     * attempt ends goes on to all the others; and a search is asked for one
     * step, which tells whether PCRE2 makes the attempt there, or rejects
     * the text for what a match needs and it lacks.
     *
     * The JIT does not read the option that refuses an empty match: the
     * whole call is asked where the attempt runs under it, for a few steps
     * at least, which the attempts before it take.
     *
     * @throws ModelLimitException when the budget runs out, or the engine answers none of the three
     */
    public function answers(int $pumps, int $limit, bool $underJit): AttackAnswer
    {
        return $this->answers[$pumps.' '.$limit.' '.(int) $underJit] ??= $this->asked($pumps, $limit, $underJit);
    }

    /**
     * What the call that pays ends as, the search PHP makes from the start
     * of the text: the attempts before that one must end, within a few steps
     * where more cannot be asked of each.
     *
     * @throws ModelLimitException when the budget runs out, or the engine answers none of the three
     */
    public function callAnswers(int $pumps, int $limit, bool $underJit): AttackAnswer
    {
        $answer = $this->answers($pumps, $limit, $underJit);
        if (AttackAnswer::Ends === $answer || 0 === $this->start || $this->isTied) {
            return $answer;
        }

        $each = max(self::FIRST_LIMIT, intdiv($this->weight->affordable(WitnessCheck::BACKTRACK_LIMIT, $this->bytes($pumps), $underJit), $this->start + 1));

        return self::sooner($answer, $this->searches($pumps, min($limit, $each), $underJit));
    }

    /**
     * The backtrack limit PHP sets by default, or a lower one where its
     * steps may last too long to ask as many on so many pumps: the last
     * question about a text may take more than the others.
     */
    public function affordable(int $pumps, bool $underJit = false): int
    {
        return min(WitnessCheck::BACKTRACK_LIMIT, self::LAST_TIMES * $this->weight->affordable(WitnessCheck::BACKTRACK_LIMIT, $this->bytes($pumps), $underJit));
    }

    /**
     * Whether the JIT may be asked, and PHP lets it be turned on.
     */
    public function asksTheJit(): bool
    {
        return null !== $this->jit && !PcreEngine::limitsWereNotSet($this->jit->match('/^/', '', 0, 0, new PcreLimits(self::FIRST_LIMIT, WitnessCheck::RECURSION_LIMIT)));
    }

    /**
     * Whether PHP pays for the text on so many pumps, at the limits it sets
     * by default: it gives up on one whose steps are multiplied, and has
     * room for the attempt on the others.
     *
     * @param bool $doubles whether the steps are multiplied with each pump, rather than grow as a
     *                      polynomial
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function isPaid(int $pumps, bool $doubles, bool $underJit): bool
    {
        return $doubles
            ? $this->hasRoomOn($pumps, $underJit) && AttackAnswer::GivenUp === $this->callAnswers($pumps, $this->affordable($pumps, $underJit), $underJit)
            : $this->outlasts($pumps) && $this->hasRoomOn($pumps, $underJit);
    }

    /**
     * Whether PHP is seen to have room for the attempt on so many pumps.
     *
     * What it keeps for each round of a loop leaves it none before it gets
     * to the end of the text the first time, or does not: where its steps
     * may last too long to take it there, it is not seen. One that keeps
     * nothing for a round needs no more on a longer text; the JIT may keep
     * something the interpreter does not, for "\R*" on some releases, and
     * counts no step for it: it is out of room at once then.
     *
     * @param int $most the steps it is asked for at most
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function hasRoomOn(int $pumps, bool $underJit, int $most = WitnessCheck::BACKTRACK_LIMIT): bool
    {
        if ($this->isFlat()) {
            return !$underJit || AttackAnswer::OutOfRoom !== $this->answers($pumps, PaidLength::AT_ONCE, true);
        }

        $limit = min($most, $this->affordable($pumps, $underJit));

        return $limit >= min($most, self::STEPS_A_CHARACTER * $this->length($pumps))
            && AttackAnswer::OutOfRoom !== $this->callAnswers($pumps, $limit, $underJit);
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
     * Whether the attempt goes over the text again and again on so many
     * pumps, more than those its steps were counted on: a check of the
     * length may stop it within, or past, the lengths it counts.
     *
     * A polynomial text is asked for the steps its degree takes there, or
     * the most PHP allows by default. One whose steps were not seen to
     * double past the checks must take more than an attempt that reads no
     * text in two ways, or as many as that: a check may stop the loop, and a
     * quadratic read stand before it,
     * "(?:\w*\w*!)?(?=.{1,1000}$)(?:a|[^b])+b".
     *
     * @param bool $doubles whether the steps are multiplied with each pump, rather than grow as a
     *                      polynomial
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function isSlowOn(int $pumps, bool $doubles): bool
    {
        if (!$doubles) {
            return self::holdsNear($pumps, $this->outlasts(...));
        }

        if ($this->doubled >= $this->pumpsPastTheChecks()) {
            return true;
        }

        $asked = min($pumps, max($this->pumpsPastTheCounts(), 2 * self::MAX_PUMPS));
        $limit = (int) min($this->weight->bound()->steps($this->length($asked)), WitnessCheck::BACKTRACK_LIMIT);

        return $limit <= $this->affordable($asked) && $this->atLast(static fn (self $last): bool => $last->exhausts($asked, $limit));
    }

    /**
     * The least pumps that hold what the most given do, and the few given
     * do not.
     *
     * @param \Closure(int): bool $holds
     */
    public static function least(int $few, int $most, \Closure $holds): int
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
     * The least pumps that stand past every character the pattern counts.
     */
    public function pumpsPastTheCounts(): int
    {
        return $this->pumpsOf($this->weight->reach);
    }

    /**
     * The least pumps that stand past every character counted by what may
     * stop an attempt on a longer text.
     */
    public function pumpsPastTheChecks(): int
    {
        return $this->pumpsOf($this->weight->checked);
    }

    /**
     * Whether PHP does not end on so many pumps, or on one of the next
     * lengths, on a text whose steps are multiplied: a call that ends within
     * its default limits is no attack, whatever is read in the pattern.
     */
    public function isConfirmedOn(int $pumps): bool
    {
        return $this->atLast(static fn (self $last): bool => self::holdsNear($pumps, static fn (int $asked, int $part): bool => AttackAnswer::Ends !== $last->answers($asked, intdiv($last->lastLimit($asked), $part), false)));
    }

    /**
     * The steps the last question about a proof asks for: those PHP allows
     * by default. Where as many may last too long, fewer are asked for, but
     * only of a pattern whose steps were seen to be multiplied past what may
     * stop an attempt on a longer text.
     */
    private function lastLimit(int $pumps): int
    {
        return $this->doubled < $this->pumpsPastTheChecks() ? WitnessCheck::BACKTRACK_LIMIT : $this->affordable($pumps);
    }

    /**
     * Whether the attempt goes a few frames deep on 2,000 bytes of the pump,
     * and no more: it keeps nothing for a round of a loop, or a loop goes
     * round a few times for as many. One that ends at once there tells
     * nothing.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function isFlat(): bool
    {
        $pumps = intdiv(self::FURTHER_BYTES, max(1, \strlen($this->pump))) + 1;
        $limit = $this->weight->affordable(self::MAX_COUNTED_STEPS, $this->bytes($pumps));

        return $this->isFlat ??= $this->isGivenUp($pumps, PaidLength::AT_ONCE)
            && \PREG_RECURSION_LIMIT_ERROR !== $this->answer($this->asRun, $this->start, $pumps, $limit, true, depth: self::FLAT)->pcreError;
    }

    /**
     * What answers() keeps.
     *
     * @throws ModelLimitException when the budget runs out, or the engine answers none of the three
     */
    private function asked(int $pumps, int $limit, bool $underJit): AttackAnswer
    {
        $regex = $underJit ? $this->given : $this->interpreted;
        if ($this->withoutMatches && $this->start > 0) {
            if ($underJit) {
                return $this->searches($pumps, max($limit, self::FIRST_LIMIT), true);
            }

            $regex = substr_replace($regex, self::NOTEMPTY_AT_START, 1, 0);
        }

        $answer = self::answerOf($this->answer($regex.'A', $this->start, $pumps, $limit, true, 1, $underJit));

        return AttackAnswer::Ends === $answer ? $answer : self::sooner($answer, self::answerOf($this->answer($regex, $this->start, $pumps, 1, true, 1, $underJit)));
    }

    /**
     * What the last question about a proof tells, on a budget apart: not
     * that it holds, where nothing is left for it.
     *
     * @param \Closure(self): bool $asks
     */
    private function atLast(\Closure $asks): bool
    {
        try {
            return $asks($this->drawingOn($this->lengths[2] ?? $this->budget));
        } catch (ModelLimitException) {
            return false;
        }
    }

    private function drawingOn(Budget $budget): self
    {
        $cost = clone $this;
        $cost->budget = $budget;

        return $cost;
    }

    /**
     * What the search PHP makes from the start of the text ends as.
     *
     * @throws ModelLimitException when the budget runs out, or the engine answers none of the three
     */
    private function searches(int $pumps, int $limit, bool $underJit): AttackAnswer
    {
        return self::answerOf($this->answer($underJit ? $this->given : $this->interpreted, 0, $pumps, $limit, true, $this->start + 1, $underJit));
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
        $expected = $this->expected = static function (int $pumps) use ($differences, $degree, $first, $apart): float {
            $rounds = ($pumps - $first) / $apart;
            $steps = 0.0;
            $ways = 1.0;
            for ($order = 0; $order < $degree; $order++) {
                $steps += $ways * $differences[$order];
                $ways *= ($rounds - $order) / ($order + 1);
            }

            return max(1.0, $steps + $ways * $differences[$degree] / 2);
        };
        $limits = static fn (int $rounds): float => $expected($first + $rounds * $apart);

        $rounds = 2 * $degree + 2;
        if ($limits($rounds) > self::MAX_FURTHER_STEPS) {
            $rounds = $degree + 2;
        }

        while ($limits($rounds + 1) <= self::MAX_COUNTED_STEPS) {
            $rounds++;
        }

        $limit = $limits($rounds);
        $pumps = $first + $rounds * $apart;
        // Whether that text stands past all the pattern counts, none of
        // which may stop an attempt on a longer one.
        $isFree = 0 === $this->weight->checked && $this->pumpsPastTheCounts() <= $pumps;
        if ($limit > self::MAX_FURTHER_STEPS || (!$isFree && !$this->exhausts($pumps, (int) $limit))) {
            return false;
        }

        // Then the least pumps past the counts that the degree takes twice
        // as many on as are asked: twice as many as there, or the most PHP
        // allows by default.
        $further = max($pumps, $this->pumpsFor(self::FURTHER_BYTES), $this->pumpsPastTheCounts());
        $most = min($this->expectedOn($further), $isFree ? max(2 * (int) $limit, self::COUNTED_PART * $this->length($further)) : \PHP_INT_MAX);
        $further = max($this->pumpsPastTheCounts(), self::least($pumps, $further, static fn (int $asked): bool => $expected($asked) >= 2 * $most));

        while (self::holdsNear($further, fn (int $asked, int $part): bool => $this->exhausts($asked, intdiv(min($most, $this->expectedOn($asked)), $part)))) {
            $asked = min($most, $this->expectedOn($further));
            if ($isFree || $asked >= $this->countable($further) || !$this->exhausts(intdiv($further, 2), $asked)) {
                return $this->isReached($further, $most);
            }

            // Half the text takes as many: a check that counts may take them
            // on any text, and a longer one tells whether they grow.
            $further *= 2;
            $most = $this->expectedOn($further);
        }

        return false;
    }

    /**
     * The steps the degree takes at least on so many pumps, or the most PHP
     * allows by default.
     */
    private function expectedOn(int $pumps): int
    {
        return (int) min(null === $this->expected ? 1 : ($this->expected)($pumps), $this->countable($pumps));
    }

    /**
     * Whether an attempt goes on past the steps its degree takes on so many
     * pumps, or a part of them, each read counted.
     *
     * @throws ModelLimitException when the budget runs out, or the engine answers none of the three
     */
    private function outlasts(int $pumps, int $part = 1): bool
    {
        return AttackAnswer::Ends !== ($this->answers[$pumps.' / '.$part] ??= self::answerOf($this->answer($this->counting, $this->start, $pumps, intdiv($this->expectedOn($pumps), $part), false)));
    }

    /**
     * The most steps, each read counted, one question may ask for on so many
     * pumps.
     */
    private function countable(int $pumps): int
    {
        return $this->weight->affordable(self::MAX_LIMIT, $this->bytes($pumps), false, false, !$this->countsRuns);
    }

    /**
     * Whether the attempt passes the limit on so many pumps, or on one of
     * the next lengths where it stops at once on that one: a pattern that
     * counts its text by fives, "(?=(?:.{5})*$)", stops it on four out of
     * five. A part of the limit tells whether it does.
     *
     * @param \Closure(int, int): bool $passes whether so many pumps pass the limit divided by so many
     */
    private static function holdsNear(int $pumps, \Closure $passes): bool
    {
        if ($passes($pumps, 1)) {
            return true;
        }

        for ($more = 0; $more <= self::NEXT_LENGTHS; $more++) {
            if ($passes($pumps + $more, self::STOPPED_PART)) {
                return $more > 0 && $passes($pumps + $more, 1);
            }
        }

        return false;
    }

    /**
     * @throws ModelLimitException when the engine answers none of the three
     */
    private static function answerOf(PcreMatch $match): AttackAnswer
    {
        return match ($match->pcreError) {
            \PREG_NO_ERROR => AttackAnswer::Ends,
            \PREG_BACKTRACK_LIMIT_ERROR => AttackAnswer::GivenUp,
            \PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR => AttackAnswer::OutOfRoom,
            default => throw ModelLimitException::budget('Answers'),
        };
    }

    /**
     * What a call ends as that both answers are of: at once where either
     * does, and out of room before the backtrack limit.
     */
    private static function sooner(AttackAnswer $one, AttackAnswer $other): AttackAnswer
    {
        return match (true) {
            \in_array(AttackAnswer::Ends, [$one, $other], true) => AttackAnswer::Ends,
            \in_array(AttackAnswer::OutOfRoom, [$one, $other], true) => AttackAnswer::OutOfRoom,
            default => AttackAnswer::GivenUp,
        };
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
     * steps known to be multiplied from the fewer pumps given on. Where it
     * was asked for fewer steps than that, the last question asks for them:
     * "\w*(?!.{20,})(\w+)+!" takes fewer than PHP allows, on any length. A
     * text PHP makes no attempt on so soon is asked for them where it does
     * (isConfirmedOn()).
     *
     * @param int $within the pumps the steps are to pass that limit on at their pace: the text is
     *                    shorter, and so is each of its steps
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function goesOnUntilGivenUp(int $pumps, int $fewer, int $within): bool
    {
        $this->doubled = $fewer;
        $limit = $this->limitPast($pumps, $fewer);

        return $this->isGivenUp($pumps, $limit) && $this->isReached($pumps, $limit, true)
            && ($limit >= $this->lastLimit($pumps) || !$this->isMade() || $this->atLast(static fn (self $last): bool => $last->isGivenUp($within, $last->lastLimit($within))));
    }

    /**
     * The backtrack limit PHP sets by default, or a lower one where a step
     * may read a long run at once: as many as such steps leave time for, no
     * fewer than are counted. Where the fewer pumps stand within the
     * characters the pattern counts, it is more than its counts could take
     * besides: "(?:a|a){1,17}" reads seventeen in 131,072 ways, and ends.
     */
    private function limitPast(int $pumps, int $fewer): int
    {
        return max(
            self::MAX_COUNTED_STEPS,
            $this->weight->affordable(self::MAX_LIMIT, $this->bytes($pumps)),
            $fewer < $this->pumpsPastTheCounts() ? (int) min($this->weight->bound()->steps(0), self::MAX_LIMIT) : 0,
        );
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
     * past the most given.
     *
     * @param int $part the part of them the answer may be more by; none of them when 0
     */
    private function steps(int $pumps, int $most = self::MAX_COUNTED_STEPS, int $part = 0): ?int
    {
        $asked = $pumps.' '.$most;
        if (\array_key_exists($asked, $this->steps)) {
            return $this->steps[$asked];
        }

        $low = 0;
        $high = self::FIRST_LIMIT;
        while ($this->exhausts($pumps, $high)) {
            if ($most === $high) {
                return $this->steps[$asked] = null;
            }

            $low = $high;
            $high = min(2 * $high, $most);
        }

        while ($high - $low > max(1, 0 === $part ? 0 : intdiv($high, $part))) {
            $limit = intdiv($low + $high, 2);
            if ($this->exhausts($pumps, $limit)) {
                $low = $limit;
            } else {
                $high = $limit;
            }
        }

        return 0 === $part ? $this->steps[$asked] = $high : $high;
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
     * @param bool $underJit whether the JIT is asked, rather than the interpreter
     * @param int  $depth    how deep the attempt may go at most
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function answer(string $regex, int $offset, int $pumps, int $limit, bool $asRun, int $attempts = 1, bool $underJit = false, int $depth = WitnessCheck::RECURSION_LIMIT): PcreMatch
    {
        $engine = ($underJit ? $this->jit : null) ?? $this->engine;
        $bytes = $this->bytes($pumps);
        $this->budget->engineRun(
            $limit,
            $attempts * $this->weight->times($bytes, $asRun, $asRun || !$this->countsRuns, $underJit),
            $this->weight->call($bytes, $attempts, $limit, $asRun || !$this->countsRuns) + ($underJit ? $attempts * $this->weight->underJit($bytes) : 0),
        );
        $subject = $this->prefix.str_repeat($this->pump, $pumps).$this->suffix;
        $limits = new PcreLimits($limit, $this->weight->recursionLimit($depth));
        $match = new PcreMatch(null);
        CharacterTables::under($this->locale, function () use ($engine, $regex, $subject, $offset, $limits, &$match): void {
            // PHP takes an offset with $matches alone.
            $match = $this->withoutMatches && 0 === $offset ? $engine->test($regex, $subject, $limits) : $engine->match($regex, $subject, 0, $offset, $limits);
        });

        return $match;
    }

    /**
     * The same, of an attempt that may not go deeper than the frames held at
     * once allow: past them it is not known what it costs.
     *
     * @throws ModelLimitException when the budget runs out, or the attempt goes that deep
     */
    private function ask(string $regex, int $offset, int $pumps, int $limit, bool $asRun, int $attempts = 1): PcreMatch
    {
        $match = $this->answer($regex, $offset, $pumps, $limit, $asRun, $attempts);
        if (\PREG_RECURSION_LIMIT_ERROR === $match->pcreError) {
            throw ModelLimitException::budget('Frames');
        }

        return $match;
    }
}
