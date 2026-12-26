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

namespace PHPRegex\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Parser\ErrorCode;

/**
 * The samples a near miss is an edit of, each drawn as it is asked for: one
 * a single edit away from the length asked for, then the shortest and the
 * longest the pattern has within it, which alone are refused with a
 * character more or less where the pattern takes any character, then a few
 * more.
 *
 * Long samples are fewer: once those edited held the bytes a search may
 * hold in vain, no other is drawn, but the shortest and the longest the
 * pattern has, which no other sample stands for, and one of the lengths
 * asked for where none of those edited held them: a sample that holds a
 * character more has one taken away by each edit, and none changed.
 *
 * @internal
 */
final class SamplesToEdit
{
    /**
     * How many samples are drawn to be edited into one near miss, beside
     * the shortest and the longest the pattern has.
     */
    private const PER_NEAR_MISS = 4;

    /**
     * The bytes of the samples given.
     */
    private int $held = 0;

    /**
     * Whether one of them held the length asked of the near miss.
     */
    private bool $oneOfTheLength = false;

    private bool $cut = false;

    /**
     * @param AskedLength                              $length the length asked of the near miss
     * @param \Closure(AskedLength|null, bool): string $draw   a sample of the length given; the failure names that length
     *                                                         where the second argument is true
     */
    public function __construct(
        private readonly PreparedPattern $pattern,
        private readonly LengthPlan $plan,
        private readonly AskedLength $length,
        private readonly \Closure $draw,
    ) {}

    /**
     * Every draw is of the length asked for, one character more or less:
     * where none gives a sample, the failure is told from what the draws
     * and the lengths of the matches say. Lengths that leave out no match
     * of the pattern are not what failed, and the failure is generate()'s
     * own; other lengths have no sample to edit.
     *
     * @throws SampleGenerationException when the pattern has no sample, or none a single edit away from the length
     *
     * @return \Generator<int, string>
     */
    public function drawn(): \Generator
    {
        // A sample one edit away holds one character more or less at most.
        $around = $this->length->isAny() ? null : $this->length->oneEditAway();
        $range = $this->plan->range($this->pattern->tree->pattern);
        $fewest = $around->fewest ?? 0;
        $most = $around->most ?? \PHP_INT_MAX;
        // Whether the shortest match and the longest are within the
        // lengths: no match is left out where both are, as where no length
        // is asked.
        $shortest = $range[0] >= $fewest;
        $longest = null === $range[1] ? \PHP_INT_MAX === $most : $range[1] <= $most;

        try {
            $around?->refuseWhereNoMatchHasIt($this->pattern, $this->plan);

            yield $this->sample($around, !$shortest || !$longest);
        } catch (SampleGenerationException $exception) {
            if (null === $around || ($shortest && $longest)) {
                throw $exception;
            }

            throw new SampleGenerationException(\sprintf('No near miss of %s holding %s was found: it is one edit away from a sample, and no sample holding %s was found.', (string) $this->pattern->regex, $this->length->inWords(), $around->inWords()), $exception, ErrorCode::GenerateNoNearMiss);
        }

        foreach ([[max($range[0], $fewest), $shortest], [min($range[1] ?? \PHP_INT_MAX, $most), $longest]] as [$length, $own]) {
            // A length that only ends what was asked is one more sample.
            if ($length > SampleCheck::MAX_SAMPLE_LENGTH || (!$own && $this->cuts())) {
                continue;
            }

            try {
                yield $this->sample(AskedLength::of($this->pattern, $length, $length));
            } catch (SampleGenerationException) {
                // No sample of that length was found: the others are edited.
            }
        }

        try {
            for ($more = 1; $more < self::PER_NEAR_MISS && !$this->cuts(); $more++) {
                yield $this->sample($around);
            }

            if ($this->cut && !$this->oneOfTheLength) {
                // The samples edited all held a character more or less than
                // was asked for, and their edits were of one kind each, a
                // character put in or one taken away: the search does not
                // end before one of the lengths asked for is edited, where
                // a character is changed.
                $this->length->refuseWhereNoMatchHasIt($this->pattern, $this->plan);

                yield $this->sample($this->length);
            }
        } catch (SampleGenerationException) {
            // No other sample was drawn, or no match holds those lengths.
        }
    }

    /**
     * Whether the bytes of the samples given ended the draws.
     */
    public function wereCut(): bool
    {
        return $this->cut;
    }

    /**
     * Whether no other sample is to be drawn, as those given held the bytes
     * a search may hold in vain.
     */
    private function cuts(): bool
    {
        return $this->cut = $this->cut || $this->held >= SampleCheck::MAX_IDLE_BYTES;
    }

    /**
     * @throws SampleGenerationException when no sample of the length was found
     */
    private function sample(?AskedLength $length, bool $named = true): string
    {
        $sample = ($this->draw)($length, $named);
        $this->held += \strlen($sample);
        $this->oneOfTheLength = $this->oneOfTheLength || $this->length->isHeldBy($sample);

        return $sample;
    }
}
