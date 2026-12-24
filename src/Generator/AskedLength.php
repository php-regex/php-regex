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
 * Judges the lengths asked of a sample or of a near miss, before one is
 * drawn: what no string of the pattern can hold is refused, in words that
 * say what its matches hold.
 *
 * A length is its fewest characters, then its most, null for no most.
 *
 * @internal
 */
final class AskedLength
{
    private function __construct() {}

    /**
     * The lengths asked for, judged before the pattern is read, so in no
     * unit. One mistake is told, the first of them. A most past the longest
     * sample is given as that sample's length.
     *
     * @param string $what what the lengths are asked of: "sample", or "near miss"
     *
     * @throws SampleGenerationException when a length is negative, the most is below the fewest, or the fewest is
     *                                   past the longest sample drawn
     *
     * @return array{0: int, 1: int|null}
     */
    public static function of(string $regex, int $minLength, ?int $maxLength, string $what): array
    {
        $mistake = match (true) {
            $minLength < 0 => \sprintf('The fewest a %s of %s holds cannot be negative: %d was asked for.', $what, $regex, $minLength),
            null !== $maxLength && $maxLength < 0 => \sprintf('The most a %s of %s holds cannot be negative: %d was asked for.', $what, $regex, $maxLength),
            null !== $maxLength && $maxLength < $minLength => \sprintf('The most a %s of %s holds cannot be below the fewest: %d to %d was asked for.', $what, $regex, $minLength, $maxLength),
            $minLength > SampleCheck::MAX_SAMPLE_LENGTH => \sprintf('The fewest a %s of %s holds cannot pass %d, the bytes of the longest sample drawn: %d was asked for.', $what, $regex, SampleCheck::MAX_SAMPLE_LENGTH, $minLength),
            default => null,
        };
        if (null !== $mistake) {
            throw new SampleGenerationException($mistake, null, ErrorCode::GenerateInvalidLength);
        }

        // A most past the longest sample is that sample's length: no sample
        // holds more, and no length is counted past it.
        return [$minLength, null === $maxLength ? null : min($maxLength, SampleCheck::MAX_SAMPLE_LENGTH)];
    }

    /**
     * How long a text is, as a pattern counts it.
     */
    public static function heldBy(string $text, bool $characters): int
    {
        return $characters ? mb_strlen($text, 'UTF-8') : \strlen($text);
    }

    /**
     * Whether a text holds the length asked for.
     *
     * @param array{0: int, 1: int|null} $length
     */
    public static function isHeldBy(string $text, array $length, bool $characters): bool
    {
        $held = self::heldBy($text, $characters);

        return $held >= $length[0] && (null === $length[1] || $held <= $length[1]);
    }

    /**
     * A length in words, in the unit the pattern counts in.
     *
     * @param array{0: int, 1: int|null} $length
     */
    public static function inWords(array $length, bool $characters): string
    {
        $unit = $characters ? 'character' : 'byte';
        $units = static fn (int $count): string => 1 === $count ? $unit : $unit.'s';

        if (null === $length[1]) {
            return \sprintf('%d %s or more', $length[0], $units($length[0]));
        }

        return $length[0] === $length[1]
            ? \sprintf('%d %s', $length[0], $units($length[0]))
            : \sprintf('%d to %d %s', $length[0], $length[1], $units($length[1]));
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
            self::inWords($plan->range($pattern->tree->pattern), $pattern->unicode),
            $pattern->readsAround() ? ', and a sample also holds the text its assertions read around a match' : '',
        );
    }

    /**
     * The fewest and the most characters each sample of a list may hold, of
     * the length asked for where one is, the list no more in all than the
     * longest sample: null where they are the same, or where nothing says
     * the most.
     *
     * @param array{0: int, 1: int|null}|null $length
     *
     * @return array{0: int, 1: int}|null
     */
    public static function ofEach(int $count, PreparedPattern $pattern, LengthPlan $plan, ?array $length): ?array
    {
        [$fewest, $most] = $plan->range($pattern->tree->pattern);
        if (null === $most && null === ($length[1] ?? null)) {
            return null;
        }

        $fewest = max($fewest, $length[0] ?? 0);
        $most = min($most ?? \PHP_INT_MAX, $length[1] ?? \PHP_INT_MAX, intdiv(SampleCheck::MAX_SAMPLE_LENGTH, $count));

        return $fewest < $most ? [$fewest, $most] : null;
    }

    /**
     * A fewest the longest sample cannot hold is refused before a sample
     * is drawn, as a fewest past the bytes of that sample is: under "u" a
     * length counts characters, and the pattern may tell that each
     * character of its samples takes several bytes. A near miss is an
     * edit of a sample, which may hold one character fewer.
     *
     * @param array{0: int, 1: int|null} $length
     * @param string                     $what   what the length is asked of: "sample", or "near miss"
     *
     * @throws SampleGenerationException when the fewest characters asked for take more bytes than the longest
     *                                   sample holds
     */
    public static function refuseFewestTheLongestCannotHold(PreparedPattern $pattern, array $length, string $what): void
    {
        $width = $pattern->fewestBytesOfACharacter();
        if (1 === $width) {
            return;
        }

        $characters = 'sample' === $what ? $length[0] : $length[0] - 1;
        if ($characters > intdiv(SampleCheck::MAX_SAMPLE_LENGTH, $width)) {
            throw new SampleGenerationException(\sprintf('The fewest a %s of %s holds cannot pass the %d bytes of the longest sample drawn: %d characters were asked for, %d bytes or more.', $what, (string) $pattern->regex, SampleCheck::MAX_SAMPLE_LENGTH, $length[0], $characters * $width), null, ErrorCode::GenerateInvalidLength);
        }
    }

    /**
     * A length none of the pattern's matches has is refused before a
     * sample is drawn: one below the fewest characters they hold, or above
     * the most where the pattern reads no text around its match, and a
     * subject it matches holds no more than the match.
     *
     * @param array{0: int, 1: int|null} $length
     *
     * @throws SampleGenerationException when no match of the pattern has the length
     */
    public static function refuseWhereNoMatchHasIt(PreparedPattern $pattern, LengthPlan $plan, array $length): void
    {
        $range = $plan->range($pattern->tree->pattern);
        $below = null !== $length[1] && $length[1] < $range[0];
        $above = null !== $range[1] && $length[0] > $range[1] && !$pattern->readsAround();
        if ($below || $above) {
            throw new SampleGenerationException(\sprintf('No sample of %s holding %s can be drawn: %s.', (string) $pattern->regex, self::inWords($length, $pattern->unicode), self::ofMatches($pattern, $plan)));
        }
    }
}
