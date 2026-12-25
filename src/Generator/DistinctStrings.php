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
 * many where a draw had something to choose, which is then told. A long
 * pattern ends it after fewer draws, each of which reads the pattern.
 *
 * @internal
 */
final class DistinctStrings
{
    /**
     * How many draws in a row bring a list nothing new before it stalls,
     * and how many bytes fewer of them may hold: their share of those that
     * end a search, which would end it before a wider draw was made.
     */
    private const DRAWS_OF_A_STALL = 8;

    private const BYTES_OF_A_STALL = 65536;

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
     * How many of them a long pattern may take at the least, where the
     * draws had something to choose: its length says nothing of how seldom
     * it gives one of its strings. One given once in 78 draws is missed by
     * two searches in a million.
     */
    private const IDLE_DRAWS_OF_A_LONG_PATTERN = 1024;

    /**
     * And at the least where they had nothing to choose: a stall for each
     * way of drawing, as generate() does, wider, then near a length. Fewer
     * would end the search before a wider draw was made.
     */
    private const IDLE_DRAWS_OF_EACH_WAY = 3 * self::DRAWS_OF_A_STALL;

    /**
     * How many times the strings found the draws in a row that bring a
     * list nothing new may be, and hold, where the draws had something to
     * choose: the last of the samples a pattern has is met after many met
     * before, as many as it has on average, and the second of two after
     * eight draws but once in 256 lists. Four times left one list of two
     * in sixteen short of the second. A list whose draws chose nothing is
     * given the same string again: once what was found, or the bytes a
     * search may hold in vain, is enough to tell.
     */
    private const IDLE_FOR_ONE_FOUND = 8;

    /**
     * @var array<array-key, true> the strings found, as keys
     */
    private array $found = [];

    /**
     * The bytes they hold in all.
     */
    private int $foundBytes = 0;

    /**
     * The draws in a row that brought nothing new, and the bytes they held.
     */
    private int $idle = 0;

    private int $idleBytes = 0;

    private bool $stalled = false;

    private bool $stalledAgain = false;

    /**
     * What ended the search, where the bytes of its draws did: words that
     * follow the count found.
     */
    private string $ended = '';

    /**
     * The failure of the draw that ended the search, where one did.
     */
    private ?SampleGenerationException $failure = null;

    /**
     * @throws SampleGenerationException when the count is negative
     */
    public function __construct(
        private readonly string $regex,
        private readonly int $count,
        private readonly StringKind $kind,
    ) {
        if ($count < 0) {
            throw new SampleGenerationException(\sprintf('The count of %s of %s cannot be negative: %d was asked for.', $kind->plural(), $regex, $count), null, ErrorCode::GenerateInvalidCount);
        }
    }

    /**
     * Draws until the list holds the strings asked for, or the search ends.
     * The failure of the first draw is that of the list; a later one that
     * a list of near misses meets ends it with those found.
     *
     * @param \Closure(): string      $draw  one string
     * @param (\Closure(): bool)|null $chose whether a draw had something to choose, which says the next may give
     *                                       another string; null where that is not known
     *
     * @throws SampleGenerationException when a draw fails
     */
    public function draw(\Closure $draw, ?\Closure $chose = null): void
    {
        $patternBytes = \strlen($this->regex);
        // What the draws in a row that bring nothing new may be, and hold:
        // as many as the strings found, where those are more, so that the
        // last of a list are met after many met before, and a search for
        // nothing new costs no more than what was found did; that many
        // times over once a draw had something to choose.
        $allowedDraws = self::MAX_IDLE_DRAWS;
        $allowedBytes = SampleCheck::MAX_IDLE_BYTES;
        for ($draws = 0; \count($this->found) < $this->count && $this->idle < $allowedDraws && $this->idleBytes < $allowedBytes && intdiv($draws, self::DRAWS_FOR_EACH) < $this->count; $draws++) {
            try {
                $drawn = $draw();
            } catch (SampleGenerationException $exception) {
                if ([] === $this->found || StringKind::Sample === $this->kind) {
                    throw $exception;
                }
                $this->failure = $exception;

                break;
            }

            if ($this->holds($drawn)) {
                $this->idle++;
                $this->idleBytes += \strlen($drawn);
                $this->stalled = $this->stalled || $this->hasIdledFor(1);
                $this->stalledAgain = $this->stalledAgain || $this->hasIdledFor(2);
            } else {
                $this->found[$drawn] = true;
                $this->idle = 0;
                $this->idleBytes = 0;
                $this->foundBytes += \strlen($drawn);
            }

            [$fewest, $times] = null !== $chose && $chose() ? [self::IDLE_DRAWS_OF_A_LONG_PATTERN, self::IDLE_FOR_ONE_FOUND] : [self::IDLE_DRAWS_OF_EACH_WAY, 1];
            $allowedBytes = max(SampleCheck::MAX_IDLE_BYTES, $times * $this->foundBytes);
            // A draw reads the pattern, and costs that where the string it
            // gives is shorter.
            $allowedDraws = min(self::MAX_IDLE_DRAWS, max($fewest, $times * \count($this->found), intdiv(SampleCheck::MAX_IDLE_BYTES, $patternBytes)));
        }

        $this->ended = match (true) {
            $this->idleBytes >= $allowedBytes => 1 === $this->idle
                ? \sprintf(': the last draw, %d bytes, brought nothing new', $this->idleBytes)
                : \sprintf(': the last %d draws, %d bytes in all, brought nothing new', $this->idle, $this->idleBytes),
            $this->idle >= $allowedDraws && $allowedDraws < self::MAX_IDLE_DRAWS => \sprintf(': the last %d draws, each of a pattern of %d bytes, brought nothing new', $this->idle, $patternBytes),
            default => '',
        };
    }

    public function isEmpty(): bool
    {
        return [] === $this->found;
    }

    /**
     * How many strings were found.
     */
    public function size(): int
    {
        return \count($this->found);
    }

    /**
     * How many bytes they hold in all.
     */
    public function bytes(): int
    {
        return $this->foundBytes;
    }

    public function holds(string $string): bool
    {
        return isset($this->found[$string]);
    }

    /**
     * Whether eight draws in a row brought nothing new, or fewer that held
     * 65,536 bytes, once: the draws made so far have few strings left to
     * give, and are made otherwise from then on.
     */
    public function hasStalled(): bool
    {
        return $this->stalled;
    }

    /**
     * Whether twice as many did.
     */
    public function hasStalledAgain(): bool
    {
        return $this->stalledAgain;
    }

    /**
     * Whether the list would stall by the bytes of a string it holds. It
     * stalls then: the string is to be drawn again, not counted.
     */
    public function stallsWith(string $drawn): bool
    {
        return $this->stalled = $this->stalled
            || ($this->holds($drawn) && $this->idleBytes + \strlen($drawn) >= self::BYTES_OF_A_STALL);
    }

    /**
     * The strings found, as many as asked for.
     *
     * @throws SampleGenerationException when fewer were found
     *
     * @return list<string>
     */
    public function all(): array
    {
        $found = \count($this->found);
        if ($found < $this->count) {
            throw new SampleGenerationException(\sprintf(
                'Only %d %s %s %s %s found, %d were asked for%s.',
                $found,
                1 === $found ? $this->kind->value : 'different '.$this->kind->plural(),
                StringKind::Sample === $this->kind ? 'matching' : 'of',
                $this->regex,
                1 === $found ? 'was' : 'were',
                $this->count,
                $this->ended,
            ), $this->failure, ErrorCode::GenerateTooFew);
        }

        // A string of digits alone is a number as a key: a string again.
        return array_map(strval(...), array_keys($this->found));
    }

    private function hasIdledFor(int $stalls): bool
    {
        return $this->idle >= $stalls * self::DRAWS_OF_A_STALL || $this->idleBytes >= $stalls * self::BYTES_OF_A_STALL;
    }
}
