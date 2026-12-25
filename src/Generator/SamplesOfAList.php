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

    /**
     * How many lengths past the fewest a sample is drawn near, at first: a
     * run without a bound has a million, and a list needs no string so long.
     */
    private const LENGTHS = 1024;

    private int $failedWider = 0;

    private int $failedNearALength = 0;

    /**
     * The fewest and the most characters the samples may hold, once one is
     * drawn near a length; no most where nothing says it.
     *
     * @var array{int, int|null}|null
     */
    private ?array $range = null;

    /**
     * The last sample, which the next is drawn away from the length of;
     * null where that one was drawn near a length.
     */
    private ?string $last = null;

    /**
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
     * from the length of the last sample. Null where none was found, where
     * they all have one length, where nothing says the most, or once the
     * samples found hold what the longest may: forty of a million
     * characters would take a hundred times what one does.
     *
     * The lengths are twice as many as the samples found where those are
     * more: a run of one letter has one sample a length, and one drawn among
     * them is new at least one time in two. How many are asked for says
     * nothing of it: a shorter list is the start of a longer one.
     */
    private function nearALength(string $last): ?string
    {
        [$fewest, $most] = $this->range ??= $this->rangeOfAll();
        if (null === $most || $this->found->bytes() >= SampleCheck::MAX_SAMPLE_LENGTH) {
            return null;
        }

        $most = min($most, $fewest + max(self::LENGTHS, 2 * $this->found->size()));
        if ($fewest >= $most) {
            return null;
        }

        $length = ($this->between)($fewest, $most);

        try {
            return ($this->draw)($length < AskedLength::of($this->pattern, $fewest, $most)->heldBy($last)
                ? AskedLength::of($this->pattern, $fewest, $length)
                : AskedLength::of($this->pattern, $length, $most), true);
        } catch (SampleGenerationException) {
            $this->failedNearALength++;

            return null;
        }
    }

    /**
     * The fewest and the most characters the samples may hold: those the
     * pattern allows among those asked for.
     *
     * @return array{int, int|null}
     */
    private function rangeOfAll(): array
    {
        [$fewest, $most] = $this->plan->range($this->pattern->tree->pattern);
        $mosts = array_filter([$most, $this->length?->most], is_int(...));

        return [max($fewest, $this->length->fewest ?? 0), [] === $mosts ? null : min($mosts)];
    }
}
