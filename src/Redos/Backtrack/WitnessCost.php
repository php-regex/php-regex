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
     * The fewest steps the first pumps compared add, how many times as many
     * the next ones do, and what part of that growth those after keep, at
     * least (outpacesEveryRepeat()).
     */
    private const PACED_STEPS = 50;

    private const PACED_GROWTH = 4;

    private const KEPT_GROWTH = 0.85;

    /**
     * What stands for the pumps the steps were seen to double up to where
     * they were not.
     */
    private const NOT_SEEN = -1;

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
     * takes, no more than a part of those one question may ask for, a larger
     * one past all the pattern counts, and the most a longer text is run
     * for, to see that the cost goes on growing, its bytes included.
     */
    private const FIRST_LIMIT = 128;

    private const MAX_COUNTED_STEPS = 20_000;

    private const FEWEST_COUNTED_STEPS = 5_000;

    private const COUNTED_PART = 16;

    private const LONGER_PART = 4;

    /**
     * The match limit a text whose reads are counted is asked under before
     * one twice as high or more. Every text is asked for the most steps
     * counted before ten times as many.
     */
    private const ENDED_BY = 250_000;

    private const MAX_FURTHER_STEPS = 200_000;

    private const FURTHER_BYTES = 2_000;

    /**
     * How many of the next lengths a text is asked on where the attempt ends
     * within that part of the steps it was asked for.
     */
    private const NEXT_LENGTHS = 8;

    /**
     * The most bytes of a character under u.
     */
    private const WIDEST = 4;

    private const STOPPED_PART = 8;

    /**
     * How many lengths in a row an attempt past its checks may end soon on,
     * before no more of them are asked.
     */
    private const ENDED_LENGTHS = 2;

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
     * 5,000,000 bytes, and within the stack of the JIT on 500,001. And how
     * deep one is followed that may go no deeper on a longer text.
     */
    private const FLAT = 16;

    private const DEEP = 128;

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

    /**
     * The pumps PHP was last seen to give up on; 0 before it was.
     */
    private int $givenUpOn = 0;

    /**
     * What isLeftOpen() says.
     */
    private bool $isLeftOpen = false;

    /**
     * What mayGoOnDoubling() says.
     */
    private bool $mayGoOnDoubling = false;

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
     * @param EngineAnswers     $known          what the engine answered on the text, whoever asked and whatever
     *                                          budget the question drew on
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
        private readonly EngineAnswers $known = new EngineAnswers(),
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
        return new self($this->interpreted, $this->counted, $this->engine, $this->budget, $this->locale, $this->isTied, $this->weight->on($prefix.$pump.$suffix), $this->countsRuns, $this->isAlone, $this->turnsTheJitOff, $this->given, $this->jit, $this->lengths, $prefix, $pump, $suffix, $withoutMatches, $start, $this->known->about($prefix, $pump, $suffix, $withoutMatches));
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
     * Whether the steps are multiplied with each pump, as no attempt that
     * reads its text one way takes them: they pass 20,000 within a few
     * pumps, then what as many more pumps multiply them by at least, and PHP
     * gives up on 64 pumps, in the search it makes from the start of the
     * text. What bounds the run, "(?!.{10})", or its copies,
     * "(?:a|a){1,17}", stops a cost that only starts so.
     *
     * @param bool     $isBeside whether the lengths beside these are asked about too (goesOnDoubling())
     * @param int|null $full     the characters of the pumps every repeat that reads them outside a lookaround is
     *                           full on, where the model tells them; those of the whole pattern otherwise
     *                           (pumpsPastEveryRepeat())
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function doubles(bool $isBeside = false, ?int $full = null): bool
    {
        $this->mayGoOnDoubling = false;

        return $this->goesOnDoubling($isBeside, true, $full);
    }

    /**
     * Whether doubles(), where it says no, saw the steps multiplied on every
     * length asked all the same: repeats in a row could be what multiplies
     * them so far.
     */
    public function mayGoOnDoubling(): bool
    {
        return $this->mayGoOnDoubling;
    }

    /**
     * Whether the steps of a loop the model reads the pump in several ways
     * go on growing until PHP gives up: as doubles() says, or past every
     * count that may be asked for. A run before the loop, or after it,
     * multiplies the first counts by more than the next ones, and hides that
     * each pump multiplies them, "^\w*(?:aa|a)*.*!".
     *
     * A check that stops the texts of 32 pumps, or of 64, may let the others
     * by: "(?=.{1,64}@)" stops the longer ones, "(?=(?:.{4})*$)" three out
     * of four (longTexts()).
     *
     * @param bool     $isBeside whether the lengths beside these are asked about too, where the pattern
     *                           checks what it reads
     * @param bool     $isSeen   whether the steps must be seen to be multiplied, as doubles() asks
     * @param int|null $full     what doubles() is given
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function goesOnDoubling(bool $isBeside, bool $isSeen = false, ?int $full = null): bool
    {
        $isBeside = $isBeside && $this->checksTheText();
        // A check that stops the text does within its first steps.
        if (!$isBeside && $this->checksTheText() && !$this->isGivenUp(2 * self::MAX_PUMPS, intdiv(self::MAX_COUNTED_STEPS, self::COUNTED_GROWTH))) {
            return false;
        }

        foreach ($this->longTexts(self::MAX_PUMPS, $isBeside) as $pumps) {
            if (!$isBeside && !$this->isGivenUp(2 * self::MAX_PUMPS, self::MAX_COUNTED_STEPS)) {
                return false;
            }

            $many = self::least(0, $pumps, fn (int $asked): bool => $this->exhausts($asked, self::MAX_COUNTED_STEPS));
            $within = $this->keepsPace($many - 1);
            // Six loops keep the pace too, on the first characters past those
            // their items read at least: "a{8,}a*[ab]{5,}a{4,}c".
            $this->doubled = ($isSeen || null === $within) && !$this->passesTheBound($many) && !($isSeen && $this->outpacesEveryRepeat($many - 1, $full)) ? self::NOT_SEEN : $many - 1;
            if (self::NOT_SEEN === $this->doubled) {
                $goesOn = (null !== $within && $isSeen) || $this->goesOnFrom($many, $isBeside, $isSeen ? self::MAX_FURTHER_STEPS : self::MAX_LIMIT);
                $this->mayGoOnDoubling = $this->mayGoOnDoubling || $goesOn;
                if ($isSeen || !$goesOn) {
                    continue;
                }
            }

            foreach ($this->longTexts(max(2 * self::MAX_PUMPS, $many + self::MAX_PUMPS), $isBeside, $many, $within) as $most) {
                if ($this->goesOnUntilGivenUp($most, $many - 1, $within ?? $most)) {
                    return true;
                }

                if (!$isBeside || null === $within || $most > $within + self::LATER_PUMPS) {
                    break;
                }
            }
        }

        return false;
    }

    /**
     * Whether the steps go on doubling on one of the lengths beside the
     * first ones, or may: half of the budget is asked for that at most, and
     * the rest is left for other texts.
     */
    public function mayGoOnBeside(): bool
    {
        $goesOn = true;

        try {
            $this->budget->inPart(2, function () use (&$goesOn): void {
                $goesOn = $this->goesOnDoubling(true);
            });
        } catch (ModelLimitException) {
            // Half of the budget does not tell.
        }

        return $goesOn;
    }

    /**
     * The pumps the proof saw PHP give up on; 0 where it did on none.
     */
    public function givenUpOn(): int
    {
        return $this->givenUpOn;
    }

    /**
     * Whether the pattern counts what it reads somewhere an attempt on a
     * longer text may stop, or go on.
     */
    public function checksTheText(): bool
    {
        return $this->weight->checked > 0;
    }

    /**
     * Whether the proof saw PHP give up on so many pumps or fewer, and the
     * steps multiplied past every character a check of the text counts: none
     * stops the attempt on a longer text then.
     */
    public function costsPastTheChecks(int $pumps): bool
    {
        return $this->givenUpOn > 0 && $this->givenUpOn <= $pumps && $this->doubled >= $this->pumpsPastTheChecks();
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
     * Where they show a lower degree, they are counted again: more of them
     * where what stands beside the pumps takes most of those counted, fifty
     * characters read once before "[^b;]*[^b;]*;", then on texts past all
     * the pattern counts.
     *
     * @param int  $least        the lowest degree worth asking about: one below is not confirmed, and is 0 or 1
     * @param bool $isAskedAgain whether they may be counted again
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function degree(int $most, int $least = 2, bool $isAskedAgain = true): int
    {
        // Fewer where each step lasts long, for the questions that follow.
        $counted = min(self::MAX_COUNTED_STEPS, max(self::FEWEST_COUNTED_STEPS, intdiv($this->countable($this->pumpsFor(self::FURTHER_BYTES)), self::COUNTED_PART)));
        $degree = $this->degreeFrom(0, $most, $least, $counted);
        if ($degree >= $most || !$isAskedAgain) {
            return $degree;
        }

        if ($this->exhausts($most, $counted) && $this->exhausts(0, intdiv($counted, self::COUNTED_GROWTH))) {
            $degree = $this->degreeFrom(0, $most, $least, max($counted, min(intdiv(self::MAX_FURTHER_STEPS, 2), $this->countable($this->pumpsFor(self::FURTHER_BYTES)))));
        }

        $past = $this->pumpsPastTheCounts();
        // The loops after a run of a hundred characters go round past them,
        // where as many pumps may be counted: a larger part of what may be
        // asked, for the run costs steps itself, ".{100,}".
        $counted = min(self::MAX_COUNTED_STEPS, max($counted, intdiv($this->countable($past + $most), self::LONGER_PART)));
        if ($degree >= $most || $past <= self::COUNTS[0][0] || $this->exhausts($past, $counted)) {
            return $degree;
        }

        $isLeftOpen = $this->isLeftOpen;
        $expected = $this->expected;
        $further = $this->degreeFrom($past, $most, max($least, $degree + 1), $counted);
        if ($further > $degree) {
            $beyond = $this->expected;
            if ($degree > 1 && null !== $expected && null !== $beyond) {
                // On fewer, the text costs what was counted there.
                $this->expected = static fn (int $pumps): float => $pumps < $past ? $expected($pumps) : $beyond($pumps);
            }

            return $further;
        }

        $this->isLeftOpen = $isLeftOpen;
        $this->expected = $expected;

        return $degree;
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
                $this->doubled = $from;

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
     * Whether the attempt matches on 2,000 bytes: what it costs says nothing
     * of one that goes over the same pumps and fails.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function isMatched(): bool
    {
        $pumps = $this->pumpsFor(self::FURTHER_BYTES);
        // One a check stops ends on the first of these steps.
        foreach ([intdiv(self::MAX_COUNTED_STEPS, self::COUNTED_GROWTH), self::MAX_COUNTED_STEPS] as $limit) {
            $match = $this->ask($this->asRun, $this->start, $pumps, $limit, true);
            if (\PREG_BACKTRACK_LIMIT_ERROR !== $match->pcreError) {
                return true === $match->matched;
            }
        }

        return false;
    }

    /**
     * Whether PHP ends on the text within a few steps, whatever its length:
     * it rejects the ones of fewer than 5,000 bytes, for the code unit they
     * lack, and what counts the characters stops the attempt on the others.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function isNeverMade(): bool
    {
        $pumps = $this->pumpsFor(LastCodeUnit::ANCHORED_CAP);
        if (!$this->checksTheText() || $this->hasWiderTexts() || $this->pumpsPastTheCounts() >= $pumps || $this->isMade() || $this->isMadeOn($pumps - 1)) {
            return false;
        }

        for ($more = 0; $more <= self::NEXT_LENGTHS; $more++) {
            if ($this->exhausts($pumps + $more, self::FIRST_LIMIT) && $this->exhausts($pumps + $more, self::MAX_COUNTED_STEPS)) {
                return false;
            }
        }

        return true;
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
                $this->isLeftOpen = $this->isLeftOpen || $this->hasWiderTexts();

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
     * default, in the search it makes from its start. Its own attempt is
     * asked alone: one with every read counted takes more steps, and longer.
     *
     * @throws ModelLimitException when the budget runs out
     */
    public function givesUp(int $pumps): bool
    {
        $isGivenUp = $this->isMade()
            && $this->isGivenUp($pumps, WitnessCheck::BACKTRACK_LIMIT)
            && $this->isReached($pumps, WitnessCheck::BACKTRACK_LIMIT, true);
        if ($isGivenUp) {
            $this->givenUpOn = $pumps;
        }

        return $isGivenUp;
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
        $limit = (int) min($this->weight->bound()->steps($this->length($asked + self::NEXT_LENGTHS)), WitnessCheck::BACKTRACK_LIMIT);
        $most = min($limit, $this->countable($asked));
        $goesOn = $this->atLast(static fn (self $last): bool => self::holdsNear($asked, static fn (int $pumps, int $part): bool => $last->exhausts($pumps, intdiv($most, $part))));
        if (!$goesOn || $most === $limit) {
            return $goesOn;
        }

        // Where fewer may be counted, PHP is asked for all of them: its own
        // attempt takes no more steps than there are reads, and ends most
        // often on far fewer than the limit.
        $few = min($limit, self::MAX_COUNTED_STEPS);

        return $this->atLast(static fn (self $last): bool => self::holdsNear($asked, static fn (int $pumps, int $part): bool => $last->isGivenUp($pumps, intdiv($few, $part)) && $last->isGivenUp($pumps, intdiv($limit, $part))));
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
     * Whether a question about the text was left without an answer: it would
     * take more than the engine is asked for, or nothing was left for it.
     * PHP may pay for the text all the same.
     */
    public function isLeftOpen(): bool
    {
        return $this->isLeftOpen;
    }

    /**
     * The pumps nearest to those given on which the attempt takes more than
     * the steps counted: those pumps, and beside them the next lengths, then
     * the first ones past every character the pattern counts, and the most
     * of the fewer pumps, no fewer than those given. The first ones asked
     * are a few more than those known to be enough, where there are.
     *
     * @throws ModelLimitException when the budget runs out
     *
     * @return \Generator<int>
     */
    private function longTexts(int $pumps, bool $isBeside, int $least = 1, ?int $enough = null): \Generator
    {
        $lengths = [[$pumps]];
        if ($isBeside) {
            $past = $this->pumpsPastTheCounts() + self::MAX_PUMPS;
            $lengths = [null === $enough ? [] : range($enough + self::LATER_PUMPS, $enough), range($pumps, $pumps + self::NEXT_LENGTHS), $past > $pumps && $this->weight->reach <= self::LONGEST_MINIMUM ? range($past, $past + self::NEXT_LENGTHS) : [], $pumps > $least ? range($pumps - 1, $least) : []];
        }

        foreach ($lengths as $asked) {
            $ended = 0;
            foreach ($asked as $length) {
                // The check stops most of them at once.
                if (!$this->exhausts($length, self::FIRST_LIMIT)) {
                    continue;
                }

                if ($this->exhausts($length, self::MAX_COUNTED_STEPS)) {
                    yield $length;

                    break;
                }

                // It lets these by, and the attempt takes few steps.
                if (++$ended >= self::ENDED_LENGTHS) {
                    break;
                }
            }
        }
    }

    /**
     * Whether the steps keep the pace of the first ones, the pumps the
     * attempt passes the backtrack limit PHP sets by default on then; null
     * where they do not. They are counted on so few pumps, then on up to
     * four fewer, until they are eight times less: as many pumps more must
     * multiply them nearly as much again, where a power of the pumps grows
     * less and less.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function keepsPace(int $few): ?int
    {
        // Four fewer cannot take eight times less: a polynomial, most often.
        if ($few > self::LATER_PUMPS && $this->exhausts($few - self::LATER_PUMPS, intdiv(self::MAX_COUNTED_STEPS, self::COUNTED_GROWTH))) {
            return null;
        }

        $steps = $this->steps($few, self::MAX_COUNTED_STEPS, self::ABOUT);
        for ($apart = 1; null !== $steps && $apart <= min($few, self::LATER_PUMPS); $apart++) {
            $growth = $steps / ($this->steps($few - $apart, self::MAX_COUNTED_STEPS, self::ABOUT) ?? $steps);
            if ($growth >= self::COUNTED_GROWTH) {
                // Both counts may be over by a part of them.
                $more = (int) min(self::STEADY_GROWTH * $growth * $steps * (1 - 1 / self::ABOUT) ** 2, self::MAX_LIMIT);
                $within = static fn (int $limit): int => $few + (int) ceil($apart * log(2 * $limit / $steps, $more / $steps));
                if ($few >= $this->pumpsPastTheCounts()) {
                    return $this->exhausts($few + $apart, $more) ? $within(self::MAX_LIMIT) : null;
                }

                // Within the characters the pattern counts, the steps must
                // keep that pace, as no polynomial does, past those its
                // counts could take.
                $limit = max($more, (int) min($this->weight->bound()->steps(0), $this->weight->affordable(self::MAX_LIMIT, $this->bytes(2 * self::MAX_PUMPS))));

                return $this->exhausts($within($limit), $limit) ? $within(self::MAX_LIMIT) : null;
            }
        }

        return null;
    }

    /**
     * Whether the steps are multiplied as no repeats in a row multiply them,
     * each of which adds one to their degree at most.
     *
     * What some pumps add to the steps is compared with what as many before
     * them did, and as many after them do: a constant part of the steps, or
     * one of each character, counts for nothing. The steps of repeats grow
     * as the ways to share the text out among them. On a text that each of
     * them goes round on once more than it must, where that multiplies them
     * by four or more, the pumps after keep four fifths of that growth at
     * most. On a shorter one they may be multiplied by as much each time
     * another of them is full: such a text is made longer first.
     *
     * @param int      $few  the most pumps it takes few steps on
     * @param int|null $full what doubles() is given
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function outpacesEveryRepeat(int $few, ?int $full): bool
    {
        $fewest = $this->pumpsPastEveryRepeat($few, $full);
        $counted = $few < 2 + $fewest ? min(self::MAX_FURTHER_STEPS, $this->countable(2 + $fewest)) : self::MAX_COUNTED_STEPS;
        $few = max($few, 2 + $fewest);

        // Each count may be over by a part of it: the first growth is taken
        // for the highest it may be.
        $count = fn (int $pumps): ?int => $this->steps($pumps, $counted, self::ABOUT);
        $steps = $count($few);
        for ($apart = 1; null !== $steps && $apart <= min(intdiv($few - $fewest, 2), self::LATER_PUMPS); $apart++) {
            $fewer = ($count($few - $apart) ?? $steps) * (1 - 1 / self::ABOUT);
            $before = $fewer - ($count($few - 2 * $apart) ?? $fewer);
            $added = $steps - $fewer;
            if ($before >= self::PACED_STEPS && $added >= self::PACED_GROWTH * $before) {
                $most = $steps + self::KEPT_GROWTH * $added * $added / $before;

                return $most <= $this->countable($few + $apart) && $this->exhausts($few + $apart, (int) $most);
            }
        }

        return false;
    }

    /**
     * The pumps on which every repeat goes round once more than it must,
     * where two more are counted, or the few given. A lookaround of one
     * repeat at most that asks for more characters than the texts compared
     * hold says the same of all of them, or for so many that it cannot go
     * round once more: so do those the suffix holds.
     *
     * @param int|null $full what doubles() is given
     */
    private function pumpsPastEveryRepeat(int $few, ?int $full): int
    {
        [[, $body]] = $this->weight->full;
        $body = max(0, $body - $this->characters($this->prefix));
        $body = min($full ?? $body, $body);
        $after = $this->characters($this->suffix);

        $fewest = 0;
        do {
            $before = $fewest;
            $longest = $this->length(max($few, 2 + $before) + self::LATER_PUMPS);
            $looked = 0;
            foreach (\array_slice($this->weight->full, 1) as [$least, $length, $repeats]) {
                $looked += match (true) {
                    $repeats > 1 || $length <= $longest => $length,
                    default => $least > $longest ? 0 : $least,
                };
            }

            $fewest = (int) ceil(($body + ($looked > $after ? $looked : 0)) / $this->characters($this->pump));
        } while ($fewest > $before);

        return $fewest;
    }

    /**
     * Whether the attempt takes more steps than one that reads no text in
     * two ways could on so many pumps, or on a few more, where they may be
     * asked for: whatever multiplies the first counts by more than the next
     * ones, a run before the loop or after it, that bound holds it.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function passesTheBound(int $many): bool
    {
        if (!$this->weight->wholeBound()->countsEveryLoop()) {
            return false;
        }

        for ($more = 1; $more <= self::NEXT_LENGTHS; $more *= 2) {
            $limit = max(self::MAX_COUNTED_STEPS, (int) $this->weight->wholeBound()->steps($this->length($many + $more)));
            if ($limit > $this->weight->affordable(self::MAX_LIMIT, $this->bytes($many + $more))) {
                return false;
            }

            if ($this->exhausts($many + $more, $limit)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the steps, past the most counted on so many pumps, go on being
     * multiplied: they pass the backtrack limit PHP sets by default, or as
     * many as may be asked for, on the pumps that double them until then,
     * and a few more.
     *
     * @param int $most the most that may be asked for
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function goesOnFrom(int $many, bool $isBeside, int $most): bool
    {
        $limit = max(self::MAX_COUNTED_STEPS, $this->weight->affordable($most, $this->bytes($many + self::MAX_PUMPS)));
        $more = (int) ceil(log($limit / self::MAX_COUNTED_STEPS, 2)) + self::NEXT_LENGTHS;
        foreach ($this->longTexts($many + $more, $isBeside, $many) as $pumps) {
            return $this->exhausts($pumps, $limit);
        }

        return false;
    }

    /**
     * The degree the counts tell from so many pumps on (degree()).
     *
     * @param int $least   the lowest degree worth confirming
     * @param int $counted the most steps counted on one text
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function degreeFrom(int $past, int $most, int $least, int $counted): int
    {
        foreach (self::COUNTS as [$first, $apart]) {
            $first += $past;
            if (!$this->exhausts($first + $most * $apart, $counted)) {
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

        // What stands beside the pumps takes more than is counted.
        $this->isLeftOpen = [] === $counts;

        /** @var list<int> $differences the first count, the first difference, the first difference of these, and so on */
        $differences = [];
        for ($row = $counts; [] !== $row; $row = $next) {
            $differences[] = $row[0];
            $next = [];
            for ($at = 1; $at < \count($row); $at++) {
                $next[] = $row[$at] - $row[$at - 1];
            }
        }

        for ($degree = \count($differences) - 1; $degree >= max(2, $least); $degree--) {
            if ($differences[$degree] > 0 && $this->goesOn($differences, $degree, $first, $apart)) {
                return $degree;
            }
        }

        return min(1, \count($counts));
    }

    /**
     * Whether wider characters may make a text PCRE2 no longer looks for a
     * code unit in, of no more than a check lets by: 1,700 "€" are 5,100
     * bytes, and "(?=.{1,2000}$)" lets them by.
     */
    private function hasWiderTexts(): bool
    {
        return $this->weight->unicode && self::WIDEST * $this->weight->checked >= LastCodeUnit::ANCHORED_CAP;
    }

    /**
     * The steps the last question about a proof asks for: those PHP allows
     * by default. Where as many may last too long, fewer are asked for, but
     * only of a pattern whose steps were seen to be multiplied past what may
     * stop an attempt on a longer text.
     */
    private function lastLimit(int $pumps): int
    {
        $affordable = $this->affordable($pumps);

        return match (true) {
            WitnessCheck::BACKTRACK_LIMIT === $affordable, $this->doubled < $this->pumpsPastTheChecks() => WitnessCheck::BACKTRACK_LIMIT,
            // Four times as many of too few say no more.
            default => intdiv($affordable, self::LAST_TIMES),
        };
    }

    /**
     * Whether the attempt goes no deeper on a longer text: a few frames deep
     * on 2,000 bytes of the pump, for a loop that keeps nothing for a round,
     * or goes round a few times for as many; or as deep there as on half of
     * them, after the steps that take it to the end of both. "(\w+\s?)*"
     * goes one round deeper each time its steps are twice as many, whatever
     * the text. One that ends at once there tells nothing.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function isFlat(): bool
    {
        return $this->isFlat ??= $this->goesNoDeeper(intdiv(self::FURTHER_BYTES, max(1, \strlen($this->pump))) + 1);
    }

    /**
     * What isFlat() keeps.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function goesNoDeeper(int $pumps): bool
    {
        if (!$this->isGivenUp($pumps, PaidLength::AT_ONCE)) {
            return false;
        }

        $steps = self::STEPS_A_CHARACTER * $this->length($pumps);
        $isRead = $steps <= $this->affordable($pumps);
        $limit = $isRead ? $steps : $this->weight->affordable(self::MAX_COUNTED_STEPS, $this->bytes($pumps));
        $staysWithin = fn (int $depth, int $asked): bool => \PREG_RECURSION_LIMIT_ERROR !== $this->answer($this->asRun, $this->start, $asked, $limit, true, depth: $depth)->pcreError;
        if ($staysWithin(self::FLAT, $pumps)) {
            return true;
        }

        $few = intdiv($pumps, 2);
        if (!$isRead || !$this->isGivenUp($few, PaidLength::AT_ONCE) || !$staysWithin(self::DEEP, $few)) {
            return false;
        }

        $depth = 2 * self::FLAT;
        while (!$staysWithin($depth, $few)) {
            $depth *= 2;
        }

        return $staysWithin(self::least(intdiv($depth, 2), $depth, static fn (int $asked): bool => $staysWithin($asked, $few)), $pumps);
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

        // Without "(*NO_START_OPT)" PCRE2 rejects the text before the first
        // step, or makes the same attempt.
        if (!$underJit && $this->isKnownToGiveUp($pumps, $limit)) {
            $limit = 1;
        }

        $answer = self::answerOf($this->answer($regex.'A', $this->start, $pumps, $limit, true, 1, $underJit));

        return AttackAnswer::Ends === $answer ? $answer : self::sooner($answer, self::answerOf($this->answer($regex, $this->start, $pumps, 1, true, 1, $underJit)));
    }

    /**
     * Whether the attempt was asked for already, as PHP makes it, and
     * exhausted the match limit (isGivenUp()).
     */
    private function isKnownToGiveUp(int $pumps, int $limit): bool
    {
        return \PREG_BACKTRACK_LIMIT_ERROR === $this->known->of($this->asRun, self::run($this->start, $pumps), $limit)?->pcreError;
    }

    /**
     * What sets a run besides its pattern and its limit.
     */
    private static function run(int $offset, int $pumps, int $depth = WitnessCheck::RECURSION_LIMIT, bool $underJit = false): string
    {
        return $offset.' '.$pumps.' '.$depth.' '.(int) $underJit;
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
            $this->isLeftOpen = true;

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
     * "\w*(?!.{18,})(\w+)+!" takes fewer than PHP allows, on any length. A
     * text PHP makes no attempt on so soon is asked for them where it does
     * (isConfirmedOn()).
     *
     * @param int $within the pumps the steps are to pass that limit on at their pace: the text is
     *                    shorter, and so is each of its steps
     *
     * @throws ModelLimitException when the budget runs out, or has nothing left for that question
     */
    private function goesOnUntilGivenUp(int $pumps, int $fewer, int $within): bool
    {
        $last = $this->drawingOn($this->lengths[2] ?? $this->budget);
        $limit = $this->limitPast($pumps, $fewer);
        // More than the others may ask for is asked for apart, and of a text
        // PHP makes the attempt on.
        $isMore = $limit > $this->weight->affordable(self::MAX_LIMIT, $this->bytes($pumps));
        if ($isMore && !$this->isMade()) {
            return true;
        }

        if (!($isMore ? $last : $this)->isGivenUp($pumps, $limit) || !$this->isReached($pumps, $limit, true)) {
            return false;
        }

        $this->givenUpOn = $pumps;
        if ($limit >= $this->lastLimit($pumps) || !$this->isMade()) {
            return true;
        }

        // A check may stop the shorter text at once, "(?=(?:.{4})*$)".
        $asked = $within < $pumps && $last->isGivenUp($within, self::FIRST_LIMIT) ? $within : $pumps;
        if (!$last->isGivenUp($asked, $last->lastLimit($asked))) {
            return false;
        }

        $this->givenUpOn = $asked;

        return true;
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

            foreach ([self::FIRST_LIMIT, 4 * self::FIRST_LIMIT, self::MAX_COUNTED_STEPS] as $few) {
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
        $run = self::run($offset, $pumps, $depth, $underJit);
        $known = $this->known->of($regex, $run, $limit);
        if (null !== $known) {
            return $known;
        }

        // An attempt that ends does most often long before the limit, and a
        // question is charged for all of it.
        $few = match (true) {
            !$asRun && $limit >= 2 * self::ENDED_BY => self::ENDED_BY,
            $limit >= 10 * self::MAX_COUNTED_STEPS => self::MAX_COUNTED_STEPS,
            default => null,
        };
        if (null !== $few) {
            $soon = $this->answer($regex, $offset, $pumps, $few, $asRun, $attempts, $underJit, $depth);
            if (\PREG_BACKTRACK_LIMIT_ERROR !== $soon->pcreError) {
                return $soon;
            }
        }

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
        $this->known->keep($regex, $run, $limit, $match);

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
