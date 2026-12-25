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
 * the pattern as PHP runs it on the text one repetition shorter, which must
 * end at once, and on that very text, which PHP must pay for
 * (WitnessCost::isPaid()). Whatever is not seen so is not known.
 *
 * The questions draw on budgets of their own (WitnessCost::paidLength()):
 * where one runs out, the number is not known, and the proof stands.
 *
 * @internal
 */
final class PaidLength
{
    /**
     * The repetitions that are "the first ones".
     */
    public const FIRST = 32;

    /**
     * The steps within which PHP ends on a text it rejects, or a check of
     * the length stops: fewer than an attempt that costs takes.
     */
    public const AT_ONCE = 32;

    /**
     * Those a text that costs from the first ones on is asked on.
     */
    private const DOUBLED = 64;

    /**
     * The bytes a polynomial text costs something on, and the steps within
     * which it would run out of room before that.
     */
    private const SHOWN_BYTES = 2_000;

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

        return $this->least(0 === $this->paidOn ? [$shown] : [$shown, ...$this->around(LastCodeUnit::ANCHORED_CAP), $this->paidOn - 1, $this->paidOn], false);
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
     * lengths given that it does not end on at once and the one before it.
     *
     * A polynomial text PHP makes no attempt on within 2,000 bytes costs
     * nothing on the first repetitions, few as they are where the pump is
     * long.
     *
     * @param list<int> $lengths in repetitions
     */
    private function least(array $lengths, bool $underJit): int|NoRepetitions
    {
        $cost = $underJit ? $this->underJit : $this->cost;
        $first = $this->doubles || 0 === $this->paidOn ? self::FIRST : 0;
        $lengths[] = self::FIRST;
        sort($lengths);
        $few = max(0, $first - 1);

        try {
            foreach (array_unique($lengths) as $most) {
                if ($most > $few && $this->goesOn($cost, $most, $underJit)) {
                    $least = WitnessCost::least($few, $most, fn (int $pumps): bool => $this->goesOn($cost, $pumps, $underJit));
                    if ($least <= $first) {
                        return $this->isShown($cost, $underJit) ? 0 : NoRepetitions::NotKnown;
                    }

                    return $cost->isPaid($least, $this->doubles, $underJit) ? $least : NoRepetitions::NotKnown;
                }

                $few = max($few, $most);
            }
        } catch (ModelLimitException) {
            // The budget is spent.
        }

        return NoRepetitions::NotKnown;
    }

    /**
     * Whether the first repetitions show the cost. The proof saw it in the
     * interpreter, on the texts it counted the steps of; under the JIT, only
     * an attempt whose steps are multiplied is asked for them. The JIT may
     * read once the text a polynomial takes its steps on.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function isShown(WitnessCost $cost, bool $underJit): bool
    {
        return $this->doubles
            ? !$underJit || $cost->isPaid(self::DOUBLED, true, true)
            : !$underJit && $cost->hasRoomOn($cost->pumpsFor(self::SHOWN_BYTES), false, self::SHOWN_STEPS);
    }

    /**
     * Whether PHP makes the attempt on so many pumps, and does not end at
     * once.
     *
     * @throws ModelLimitException when the budget runs out
     */
    private function goesOn(WitnessCost $cost, int $pumps, bool $underJit): bool
    {
        return AttackAnswer::Ends !== $cost->answers($pumps, 1, $underJit)
            && (0 === $this->paidOn || AttackAnswer::Ends !== $cost->answers($pumps, max(1, min(self::AT_ONCE, intdiv($pumps, 2))), $underJit));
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
