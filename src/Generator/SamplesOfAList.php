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

/**
 * The samples a list of distinct ones is made of, each drawn as the list
 * stands: as generate() draws one at first, wider once the list stalls, as
 * the draws made so far have few strings left to give. Once it stalls
 * again, one draw in two is made near a length: parts drawn each on its own
 * give the same few lengths.
 *
 * @internal
 */
final class SamplesOfAList
{
    /**
     * How many draws made wider, and how many made near a length, may fail
     * before no other is made so.
     */
    private const MAX_FAILED = 8;

    private int $failedWider = 0;

    private int $failedNearALength = 0;

    /**
     * The fewest and the most characters the samples may hold, once one is
     * drawn near a length.
     */
    private ?AskedLength $lengths = null;

    /**
     * The last sample, which the next is drawn away from the length of;
     * null where that one was drawn near a length.
     */
    private ?string $last = null;

    /**
     * @param int                                             $count   how many samples the list is to hold
     * @param AskedLength|null                                $length  the length asked of each; null where none is
     * @param bool                                            $wider   whether they are drawn wider from the first
     * @param \Closure(AskedLength|null, bool, bool=): string $draw    a sample of the length given, drawn wider where
     *                                                                 the second argument is true, or where the third
     *                                                                 is and no other was found
     * @param \Closure(int, int): int                         $between a number between two, both included
     */
    public function __construct(
        private readonly PreparedPattern $pattern,
        private readonly LengthPlan $plan,
        private readonly DistinctStrings $found,
        private readonly int $count,
        private readonly ?AskedLength $length,
        private readonly bool $wider,
        private readonly \Closure $draw,
        private readonly \Closure $between,
    ) {}

    /**
     * @throws SampleGenerationException when no sample the running engine matches was found
     */
    public function next(): string
    {
        if (null !== $this->last && $this->found->hasStalledAgain() && $this->failedNearALength < self::MAX_FAILED) {
            $sample = $this->nearALength($this->last);
            $this->last = null;
            if (null !== $sample) {
                return $sample;
            }
        }

        if ((!$this->wider && !$this->found->hasStalled()) || $this->failedWider >= self::MAX_FAILED) {
            return $this->last = ($this->draw)($this->length, false, true);
        }

        try {
            return $this->last = ($this->draw)($this->length, true);
        } catch (SampleGenerationException) {
            $this->failedWider++;

            return $this->last = ($this->draw)($this->length, false);
        }
    }

    /**
     * A sample drawn wider at a length, each of those the list may hold as
     * often as the others, or at the next the pattern has past it, away
     * from the length of the last sample. Null where none was found.
     */
    private function nearALength(string $last): ?string
    {
        $this->lengths ??= $this->lengthsOfAll();
        if (null === $this->lengths?->most) {
            return null;
        }

        [$fewest, $most] = [$this->lengths->fewest, $this->lengths->most];
        $length = ($this->between)($fewest, $most);

        try {
            return ($this->draw)($length < $this->lengths->heldBy($last)
                ? AskedLength::of($this->pattern, $fewest, $length)
                : AskedLength::of($this->pattern, $length, $most), true);
        } catch (SampleGenerationException) {
            $this->failedNearALength++;

            return null;
        }
    }

    /**
     * The lengths the samples may have, those asked for where some are, the
     * list no more in all than the longest sample: null where they are the
     * same, or where nothing says the most.
     */
    private function lengthsOfAll(): ?AskedLength
    {
        [$fewest, $most] = $this->plan->range($this->pattern->tree->pattern);
        $mosts = array_filter([$most, $this->length?->most], is_int(...));
        if ([] === $mosts) {
            return null;
        }

        $fewest = max($fewest, $this->length->fewest ?? 0);
        $most = min(intdiv(SampleCheck::MAX_SAMPLE_LENGTH, $this->count), ...$mosts);

        return $fewest < $most ? AskedLength::of($this->pattern, $fewest, $most) : null;
    }
}
