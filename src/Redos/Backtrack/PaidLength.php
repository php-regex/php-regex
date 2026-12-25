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

use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\NoRepetitions;

/**
 * The least repetitions of the pump PHP pays the text of a verdict from, at
 * the limits it sets by default: in the interpreter, and under the JIT.
 *
 * PCRE2 rejects a text shorter than the shortest match, and one without the
 * last code unit a match needs, which it looks for until the text is too
 * long for that (LastCodeUnit). Where these lengths stand is where a number
 * is looked for; the number itself is what the engine answers. It is asked
 * the pattern as PHP runs it on that very text, which must stop it at the
 * backtrack limit, a low one, and on the text one repetition shorter, which
 * must not. A loop that keeps something for each round may end at the
 * recursion limit, or at the end of the stack of the JIT, instead: PHP pays
 * nothing then, on a longer text either.
 *
 * The questions draw on budgets of their own (WitnessCost::paidLength()):
 * where one runs out, the number is not known, and the proof stands.
 *
 * @internal
 */
final class PaidLength
{
    /**
     * The repetitions that are "the first ones", and those a text that costs
     * from there on is asked on.
     */
    public const FIRST = 32;

    private const DOUBLED = 64;

    /**
     * The bytes a polynomial text costs something on.
     */
    private const SHOWN_BYTES = 2_000;

    /**
     * The steps within which PHP ends on a text it rejects, or a check of
     * the length stops: fewer than an attempt that costs takes.
     */
    private const AT_ONCE = 32;

    /**
     * The most steps asked on the first repetitions: an attempt out of room
     * later than that has cost something already.
     */
    private const SHOWN_STEPS = 50_000;

    /**
     * @param WitnessCost $cost     the cost on the text, for the questions to the interpreter
     * @param WitnessCost $underJit the same, for those to the JIT
     * @param bool        $doubles  whether the steps are multiplied with each pump, rather than grow as
     *                              a polynomial
     * @param int         $paidOn   pumps the attempt is known to cost that much on (WitnessCost::paidOn());
     *                              0 where PHP makes it within 2,000 bytes, on texts its steps were seen
     *                              to grow on
     */
    public function __construct(
        private readonly WitnessCost $cost,
        private readonly WitnessCost $underJit,
        private readonly bool $doubles,
        private readonly int $paidOn = 0,
    ) {}

    /**
     * 0 where the first repetitions show the cost.
     */
    public function inTheInterpreter(): int|NoRepetitions
    {
        $shown = $this->cost->pumpsFor(self::SHOWN_BYTES);

        return $this->least(0 === $this->paidOn ? [self::FIRST, $shown] : [
            $shown,
            ...$this->around(LastCodeUnit::ANCHORED_CAP),
            $this->paidOn - 1,
            $this->paidOn,
        ], false);
    }

    /**
     * @param int|NoRepetitions $interpreted the number of the interpreter: the shortest match is as
     *                                       long under the JIT, and what the JIT looks for is not
     */
    public function underTheJit(int|NoRepetitions $interpreted): int|NoRepetitions
    {
        if ($this->cost->turnsTheJitOff) {
            return $interpreted;
        }

        if (!$this->cost->asksTheJit()) {
            return NoRepetitions::NotAsked;
        }

        $from = \is_int($interpreted) ? max(self::FIRST, $interpreted) : $this->cost->pumpsFor(self::SHOWN_BYTES);

        return $this->least([$from - 1, $from, max($from, $this->cost->pumpsPastTheCounts()), ...$this->around(LastCodeUnit::JIT_CAP)], true);
    }

    /**
     * The least number PHP pays from, looked for between the first of the
     * lengths given that costs and the one before it.
     *
     * @param list<int> $lengths in repetitions
     */
    private function least(array $lengths, bool $underJit): int|NoRepetitions
    {
        sort($lengths);
        $few = null;

        try {
            foreach (array_unique($lengths) as $most) {
                if ($this->isPaidOn($most, $underJit)) {
                    if (null === $few && ($most <= self::FIRST || $this->isPaidOn(self::FIRST, $underJit))) {
                        return $this->fromTheFirst($underJit);
                    }

                    $least = WitnessCost::least($few ?? self::FIRST, $most, fn (int $pumps): bool => $this->isPaidOn($pumps, $underJit));

                    return $least <= self::FIRST ? $this->fromTheFirst($underJit) : $this->paidFrom($least, $underJit);
                }

                $few = $most;
            }
        } catch (ModelLimitException) {
            // The budget is spent.
        }

        return NoRepetitions::NotKnown;
    }

    /**
     * 0, where PHP pays for the first repetitions, and is not out of room on
     * those a polynomial costs something on.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function fromTheFirst(bool $underJit): int|NoRepetitions
    {
        $none = $this->endsOn(self::DOUBLED, $underJit, self::SHOWN_STEPS)[0];
        if ($this->doubles) {
            return (null === $none ? null : $this->endsOn(self::FIRST, $underJit, self::SHOWN_STEPS)[0]) ?? 0;
        }

        return $none ?? (NoRepetitions::StoppedByLimits === $this->endsOn($this->cost->pumpsFor(self::SHOWN_BYTES), $underJit, self::SHOWN_STEPS)[0] ? NoRepetitions::StoppedByLimits : 0);
    }

    /**
     * The number, where PHP is known to have room for the attempt there.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function paidFrom(int $pumps, bool $underJit): int|NoRepetitions
    {
        [$none, $tells] = $this->endsOn($pumps, $underJit);

        return $none ?? ($tells || $this->cost($underJit)->holdsNoMoreOnLongerTexts() ? $pumps : NoRepetitions::NotKnown);
    }

    /**
     * Whether PHP makes the attempt on so many pumps, and goes over the text
     * again and again.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function isPaidOn(int $pumps, bool $underJit): bool
    {
        $cost = $this->cost($underJit);
        if (AttackAnswer::Ends === $cost->answers($pumps, 1, $underJit)) {
            return false;
        }

        return 0 === $this->paidOn
            || ($cost->isSlowOn($pumps, $this->doubles) && AttackAnswer::Ends !== $cost->answers($pumps, self::fewOn($pumps), $underJit));
    }

    /**
     * Why PHP does not pay for the text it makes the attempt on, null where
     * it is stopped at the backtrack limit it was asked under, and whether
     * being stopped there tells that it has room for more.
     *
     * @throws ModelLimitException when the budget runs out
     *
     * @return array{NoRepetitions|null, bool}
     */
    private function endsOn(int $pumps, bool $underJit, int $most = WitnessCheck::BACKTRACK_LIMIT): array
    {
        $cost = $this->cost($underJit);
        $few = self::fewOn($pumps);
        [$limit, $tells] = $cost->roomLimit($pumps, $few, $this->doubles, $underJit);
        $limit = min($limit, $most);

        return [match ($cost->callAnswers($pumps, $limit, $underJit)) {
            AttackAnswer::OutOfRoom => $underJit || $cost->goesAsDeepAsPhp() ? NoRepetitions::StoppedByLimits : NoRepetitions::NotKnown,
            AttackAnswer::GivenUp => null,
            // A polynomial may cost fewer steps than that, each a long one.
            AttackAnswer::Ends => $this->doubles || $limit <= $few ? NoRepetitions::NotKnown : null,
        }, $tells];
    }

    private function cost(bool $underJit): WitnessCost
    {
        return $underJit ? $this->underJit : $this->cost;
    }

    /**
     * The steps an attempt that costs takes at least on so many pumps: the
     * JIT counts none for some of the characters a loop gives back.
     */
    private static function fewOn(int $pumps): int
    {
        return max(1, min(self::AT_ONCE, intdiv($pumps, 2)));
    }

    /**
     * The least repetitions of a text of so many bytes, with one less.
     *
     * @return list<int>
     */
    private function around(int $bytes): array
    {
        $pumps = $this->cost->pumpsFor($bytes);

        return [$pumps - 1, $pumps];
    }
}
