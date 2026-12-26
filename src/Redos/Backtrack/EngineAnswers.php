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

use PHPRegex\Parser\Engine\PcreMatch;

/**
 * What the engine answered about one text, for whoever asks it again.
 *
 * A run takes the same steps each time: one that gives up under a match
 * limit does under every lower one, and one that ends under a limit ends the
 * same under every higher one. A run stopped by the depth it goes to, or by
 * the room it has, tells of its own limit alone.
 *
 * @internal
 */
final class EngineAnswers
{
    /**
     * @var array<string, array<string, array{givenUp: int, ends: int, match: PcreMatch|null, others: array<int, PcreMatch>}>>
     */
    private array $known = [];

    /**
     * @var array<string, self>
     */
    private array $others = [];

    /**
     * What it answered about the text of a pump repeated between a prefix
     * and a suffix, to a call given $matches or to one without: PHP looks
     * for another match after an empty one in the second alone.
     */
    public function about(string $prefix, string $pump, string $suffix, bool $withoutMatches): self
    {
        return $this->others[(int) $withoutMatches.' '.\strlen($prefix).' '.\strlen($pump).' '.$prefix.$pump.$suffix] ??= new self();
    }

    /**
     * The answer known, without its groups; null where there is none.
     *
     * @param string $run what sets the run besides its pattern and its limit: where it starts, on how
     *                    many pumps
     */
    public function of(string $regex, string $run, int $limit): ?PcreMatch
    {
        $known = $this->known[$regex][$run] ?? null;

        return match (true) {
            null === $known => null,
            $limit <= $known['givenUp'] => new PcreMatch(null, pcreError: \PREG_BACKTRACK_LIMIT_ERROR),
            $limit >= $known['ends'] => $known['match'],
            default => $known['others'][$limit] ?? null,
        };
    }

    public function keep(string $regex, string $run, int $limit, PcreMatch $match): void
    {
        $known = $this->known[$regex][$run] ?? ['givenUp' => 0, 'ends' => \PHP_INT_MAX, 'match' => null, 'others' => []];
        $answer = new PcreMatch($match->matched, pcreError: $match->pcreError);
        if (\PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError) {
            $known['givenUp'] = max($known['givenUp'], $limit);
        } elseif (\PREG_NO_ERROR === $match->pcreError && null !== $match->matched) {
            $known['ends'] = min($known['ends'], $limit);
            $known['match'] = $answer;
        } else {
            $known['others'][$limit] = $answer;
        }

        $this->known[$regex][$run] = $known;
    }
}
