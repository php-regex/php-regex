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
 * A list of strings no two alike, in the order drawn, as many as asked for
 * or the fewer that were found: the search ends once draw after draw brings
 * nothing new, and after a number of draws for each string asked for,
 * counted so that no count overflows. Long strings end it sooner: once the
 * draws in a row that brought nothing new held the bytes a search may hold
 * in vain, or as many as the strings found hold, or a number of times as
 * many where a draw had something to choose, which is then told. A string
 * shorter than the pattern counts for the bytes of the pattern.
 *
 * @internal
 */
final class DistinctStrings
{
    /**
     * How many draws in a row bring a list nothing new before it draws
     * wider, and how many bytes fewer of them may hold: their share of
     * those that end a search, which would end it before a wider draw was
     * made.
     */
    public const DRAWS_BEFORE_WIDER = 8;

    public const BYTES_BEFORE_WIDER = 65536;

    /**
     * How many strings are drawn, at most, for each different one asked for.
     */
    private const DRAWS_FOR_EACH = 32;

    /**
     * How many draws in a row may bring nothing new before a search for
     * different strings ends, whatever the count asked for. The last of
     * the 676 matches of "[a-z]{2}" came after 4,619 such draws at most
     * over three hundred seeds, the last of the hundred of "a{1,100}"
     * after 644.
     */
    private const MAX_IDLE_DRAWS = 8192;

    /**
     * How many times the bytes of the strings found the draws in a row
     * that bring a list nothing new may hold, where the draws had
     * something to choose: the last of the samples a pattern has is met
     * after many met before, as many as it has on average, and the
     * second of two after eight draws but once in 256 lists. Four times
     * left one list of two in sixteen short of the second. A list whose
     * draws chose nothing is given the same string again: once what was
     * found, or the bytes above, is enough to tell.
     */
    private const IDLE_BYTES_FOR_A_BYTE_FOUND = 8;

    /**
     * @var array<array-key, true> the strings found, as keys
     */
    public array $found = [];

    /**
     * The draws in a row that brought nothing new, and the bytes they held.
     */
    public int $idle = 0;

    public int $idleBytes = 0;

    /**
     * What ended the search, where the bytes of its draws did: words that
     * follow the count found.
     */
    private string $ended = '';

    /**
     * @param string $what what the strings are: "sample", or "near miss"
     *
     * @throws SampleGenerationException when the count is negative
     */
    public function __construct(
        private readonly string $regex,
        private readonly int $count,
        private readonly string $what,
    ) {
        if ($count < 0) {
            throw new SampleGenerationException(\sprintf('The count of %s of %s cannot be negative: %d was asked for.', $this->plural(), $regex, $count), null, ErrorCode::GenerateInvalidCount);
        }
    }

    /**
     * @param \Closure(): ?string     $draw  one string, or null where there is no other to draw
     * @param (\Closure(): bool)|null $chose whether a draw had something to choose, which says the next may give
     *                                       another string; null where that is not known
     */
    public function draw(\Closure $draw, ?\Closure $chose = null): void
    {
        // A draw reads the pattern, and counts for the bytes of it where
        // the string it gives holds fewer.
        $patternBytes = \strlen($this->regex);
        $foundBytes = 0;
        $idleBytes = 0;
        // The bytes the draws in a row that bring nothing new may count
        // for: as many as the strings found do, where those count for more,
        // so that the last of a list are met after many met before, and a
        // search for nothing new costs no more than what was found did;
        // that many times over once a draw had something to choose.
        $allowed = SampleCheck::MAX_IDLE_BYTES;
        for ($draws = 0; \count($this->found) < $this->count && $this->idle < self::MAX_IDLE_DRAWS && $idleBytes < $allowed && intdiv($draws, self::DRAWS_FOR_EACH) < $this->count; $draws++) {
            $drawn = $draw();
            if (null === $drawn) {
                break;
            }

            $bytes = max($patternBytes, \strlen($drawn));
            if (isset($this->found[$drawn])) {
                $this->idle++;
                $this->idleBytes += \strlen($drawn);
                $idleBytes += $bytes;
            } else {
                $this->found[$drawn] = true;
                $this->idle = 0;
                $this->idleBytes = 0;
                $idleBytes = 0;
                $foundBytes += $bytes;
            }

            $allowed = max(SampleCheck::MAX_IDLE_BYTES, (null !== $chose && $chose() ? self::IDLE_BYTES_FOR_A_BYTE_FOUND : 1) * $foundBytes);
        }

        $this->ended = match (true) {
            $idleBytes < $allowed => '',
            $this->idleBytes < $idleBytes => \sprintf(': the last %d draws, each of a pattern of %d bytes, brought nothing new', $this->idle, $patternBytes),
            1 === $this->idle => \sprintf(': the last draw, %d bytes, brought nothing new', $this->idleBytes),
            default => \sprintf(': the last %d draws, %d bytes in all, brought nothing new', $this->idle, $this->idleBytes),
        };
    }

    /**
     * The strings found, as many as asked for.
     *
     * @param SampleGenerationException|null $failure the failure of the last draw, where one ended the list
     *
     * @throws SampleGenerationException when fewer were found
     *
     * @return list<string>
     */
    public function all(?SampleGenerationException $failure = null): array
    {
        $found = \count($this->found);
        if ($found < $this->count) {
            throw new SampleGenerationException(\sprintf(
                'Only %d %s %s %s %s found, %d were asked for%s.',
                $found,
                1 === $found ? $this->what : 'different '.$this->plural(),
                'sample' === $this->what ? 'matching' : 'of',
                $this->regex,
                1 === $found ? 'was' : 'were',
                $this->count,
                $this->ended,
            ), $failure, ErrorCode::GenerateTooFew);
        }

        // A string of digits alone is a number as a key: a string again.
        return array_map(strval(...), array_keys($this->found));
    }

    private function plural(): string
    {
        return 'sample' === $this->what ? 'samples' : 'near misses';
    }
}
