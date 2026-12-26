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
     * How many draws made wider, and how many made near a length since one
     * that brought a new sample, may fail before no other is made so.
     */
    private const MAX_FAILED = 8;

    /**
     * How many characters past the fewest a sample is drawn near a length
     * of, at first: a run without a bound has a million lengths, and a list
     * needs no string so long.
     */
    private const LENGTHS = 1024;

    /**
     * How many draws near a length may bring nothing new in a row before
     * they go as far again.
     */
    private const DRAWS_OF_THE_LENGTHS = 8;

    /**
     * The bytes the samples found may hold before no other is drawn near a
     * length: those of the longest sample, of four bytes a character. Forty
     * of a million characters would take a hundred times what one does.
     */
    private const MAX_BYTES = 4 * SampleCheck::MAX_SAMPLE_LENGTH;

    private int $failedWider = 0;

    private int $failedNearALength = 0;

    /**
     * The draws near a length in a row that brought nothing new, and how
     * far past the fewest they go.
     */
    private int $idleNearALength = 0;

    private int $lengths = self::LENGTHS;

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
     * samples found hold too much.
     *
     * The draws go twice as far each time they bring nothing new: a run of
     * one letter has one sample a length, a longer turn has fewer, and the
     * next length of a pattern may stand far past the others. How many are
     * asked for says nothing of it: a shorter list is the start of a longer
     * one.
     */
    private function nearALength(string $last): ?string
    {
        [$fewest, $longest] = $this->range ??= $this->rangeOfAll();
        if (null === $longest || $fewest >= $longest || $this->found->bytes() >= self::MAX_BYTES) {
            return null;
        }

        $most = min($longest, $fewest + $this->lengths);
        $length = ($this->between)($fewest, $most);

        try {
            $sample = ($this->draw)($length < AskedLength::of($this->pattern, $fewest, $most)->heldBy($last)
                ? AskedLength::of($this->pattern, $fewest, $length)
                : AskedLength::of($this->pattern, $length, $most), true);
        } catch (SampleGenerationException) {
            $this->failedNearALength++;
            $sample = null;
        }

        $new = null !== $sample && !$this->found->holds($sample);
        $goesFurther = !$new && ++$this->idleNearALength >= self::DRAWS_OF_THE_LENGTHS && $most < $longest;
        if ($goesFurther) {
            $this->lengths *= 2;
        }
        if ($new || $goesFurther) {
            // What failed says nothing of the lengths further, nor of those
            // that still give a sample.
            $this->idleNearALength = $this->failedNearALength = 0;
        }

        return $sample;
    }

    /**
     * The fewest and the most characters the samples may hold: those the
     * pattern allows among those asked for, and the longest sample drawn.
     *
     * @return array{int, int|null}
     */
    private function rangeOfAll(): array
    {
        [$fewest, $most] = $this->plan->range($this->pattern->tree->pattern);
        $mosts = array_filter([$most, $this->length?->most], is_int(...));

        return [max($fewest, $this->length->fewest ?? 0), [] === $mosts ? null : min([SampleCheck::MAX_SAMPLE_LENGTH, ...$mosts])];
    }
}
