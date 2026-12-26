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
 * The length asked of a sample or of a near miss, the fewest characters it
 * holds and the most, counted as its pattern counts them: under "u" in
 * characters, in bytes otherwise. What no string of the pattern can hold is
 * refused before one is drawn, in words that say what its matches hold.
 *
 * @internal
 */
final class AskedLength
{
    /**
     * @param int|null $most         null for no most
     * @param bool     $inCharacters whether it counts characters, not bytes
     */
    private function __construct(
        public readonly int $fewest,
        public readonly ?int $most,
        private readonly bool $inCharacters,
    ) {}

    /**
     * The length asked of a string of the pattern. A most past the longest
     * sample is that sample's length: no sample holds more, and no length
     * is counted past it.
     */
    public static function of(PreparedPattern $pattern, int $fewest, ?int $most): self
    {
        return new self($fewest, null === $most ? null : min($most, SampleCheck::MAX_SAMPLE_LENGTH), $pattern->unicode);
    }

    /**
     * Refuses the lengths no pattern has a string of, before the pattern is
     * read. One mistake is told, the first of them.
     *
     * @throws SampleGenerationException when a length is negative, the most is below the fewest, or the fewest is
     *                                   past the longest sample drawn
     */
    public static function refuseWrong(string $regex, int $fewest, ?int $most, StringKind $kind): void
    {
        $mistake = match (true) {
            $fewest < 0 => \sprintf('The fewest a %s of %s holds cannot be negative: %d was asked for.', $kind->value, $regex, $fewest),
            null !== $most && $most < 0 => \sprintf('The most a %s of %s holds cannot be negative: %d was asked for.', $kind->value, $regex, $most),
            null !== $most && $most < $fewest => \sprintf('The most a %s of %s holds cannot be below the fewest: %d to %d was asked for.', $kind->value, $regex, $fewest, $most),
            $fewest > SampleCheck::MAX_SAMPLE_LENGTH => \sprintf('The fewest a %s of %s holds cannot pass %d, the bytes of the longest sample drawn: %d was asked for.', $kind->value, $regex, SampleCheck::MAX_SAMPLE_LENGTH, $fewest),
            default => null,
        };
        if (null !== $mistake) {
            throw new SampleGenerationException($mistake, null, ErrorCode::GenerateInvalidLength);
        }
    }

    /**
     * What the matches of the pattern hold, in words that are true of
     * every one of them: a reference counted as the group it repeats and a
     * call as what it runs, the fewest a bound no match is below and the
     * most a bound none is above. A sample holds more than its match where
     * the pattern reads text around it, which is said.
     */
    public static function ofMatches(PreparedPattern $pattern, LengthPlan $plan): string
    {
        return \sprintf(
            'its matches hold %s%s',
            (new self(...$plan->range($pattern->tree->pattern), inCharacters: $pattern->unicode))->inWords(),
            $pattern->readsAround() ? ', and a sample also holds the text its assertions read around a match' : '',
        );
    }

    /**
     * Whether no length is asked for, but any.
     */
    public function isAny(): bool
    {
        return 0 === $this->fewest && null === $this->most;
    }

    /**
     * As many characters more, the fewest and the most, or fewer.
     */
    public function shifted(int $by): self
    {
        return new self(max(0, $this->fewest + $by), null === $this->most ? null : max(0, $this->most + $by), $this->inCharacters);
    }

    /**
     * The length of the strings one edit away: a character fewer, or more.
     */
    public function oneEditAway(): self
    {
        return new self(max(0, $this->fewest - 1), null === $this->most ? null : $this->most + 1, $this->inCharacters);
    }

    /**
     * How long a text is.
     */
    public function heldBy(string $text): int
    {
        return $this->inCharacters ? mb_strlen($text, 'UTF-8') : \strlen($text);
    }

    public function isHeldBy(string $text): bool
    {
        return $this->allows($this->heldBy($text));
    }

    /**
     * Whether so many characters are the length asked for.
     */
    public function allows(int $held): bool
    {
        return $held >= $this->fewest && (null === $this->most || $held <= $this->most);
    }

    public function inWords(): string
    {
        $unit = $this->inCharacters ? 'character' : 'byte';
        $units = static fn (int $count): string => 1 === $count ? $unit : $unit.'s';

        if (null === $this->most) {
            return \sprintf('%d %s or more', $this->fewest, $units($this->fewest));
        }

        return $this->fewest === $this->most
            ? \sprintf('%d %s', $this->fewest, $units($this->fewest))
            : \sprintf('%d to %d %s', $this->fewest, $this->most, $units($this->most));
    }

    /**
     * A fewest the longest sample cannot hold is refused before a sample
     * is drawn, as a fewest past the bytes of that sample is: under "u" a
     * length counts characters, and the pattern may tell that each
     * character of its samples takes several bytes. A near miss is an
     * edit of a sample, which may hold one character fewer.
     *
     * @throws SampleGenerationException when the fewest characters asked for take more bytes than the longest
     *                                   sample holds
     */
    public function refuseFewestTheLongestCannotHold(PreparedPattern $pattern, StringKind $kind): void
    {
        $width = $pattern->fewestBytesOfACharacter();
        if (1 === $width) {
            return;
        }

        $characters = StringKind::Sample === $kind ? $this->fewest : $this->fewest - 1;
        if ($characters > intdiv(SampleCheck::MAX_SAMPLE_LENGTH, $width)) {
            throw new SampleGenerationException(\sprintf('The fewest a %s of %s holds cannot pass the %d bytes of the longest sample drawn: %d characters were asked for, %d bytes or more.', $kind->value, (string) $pattern->regex, SampleCheck::MAX_SAMPLE_LENGTH, $this->fewest, $characters * $width), null, ErrorCode::GenerateInvalidLength);
        }
    }

    /**
     * A length none of the pattern's matches has is refused before a
     * sample is drawn: one below the fewest characters they hold, or above
     * the most where the pattern reads no text around its match, and a
     * subject it matches holds no more than the match.
     *
     * @throws SampleGenerationException when no match of the pattern has the length
     */
    public function refuseWhereNoMatchHasIt(PreparedPattern $pattern, LengthPlan $plan): void
    {
        [$fewest, $most] = $plan->range($pattern->tree->pattern);
        $below = null !== $this->most && $this->most < $fewest;
        $above = null !== $most && $this->fewest > $most && !$pattern->readsAround();
        if ($below || $above) {
            throw new SampleGenerationException(\sprintf('No sample of %s holding %s can be drawn: %s.', (string) $pattern->regex, $this->inWords(), self::ofMatches($pattern, $plan)));
        }
    }
}
