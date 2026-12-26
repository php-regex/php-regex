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

namespace PHPRegex\Automata\Ordered;

/**
 * What one candidate of a first-match list keeps: the strings it matches
 * that no candidate before it matches. A string is a tuple, one part per
 * field of the candidates (a method, a scheme, a host, a path).
 */
final class FirstMatchCell
{
    /**
     * @param int                      $index       the candidate's place in the list
     * @param bool|null                $reachable   whether some string reaches it past the earlier candidates it was compared with; null when the solver gave up on it
     * @param list<string>|null        $example     the parts of the least shortest string it keeps, null when it keeps none or the solver gave up;
     *                                              the shortest has the fewest characters, a byte counting for one where a field is read as bytes, and a tuple past the limits of
     *                                              the solver is left out where another one, read in another encoding, gives a string
     * @param array<int, list<string>> $takenBy     the earlier candidates that take some of its strings, each with the least shortest one
     * @param list<int>                $unread      the earlier candidates left out, a field read in another encoding than the candidate's, or in two by one of them
     * @param string|null              $refused     why the solver gave up on the candidate, which then shadows no later one: a pattern outside what it reads, or one PCRE2 refuses
     * @param int|null                 $shadowedBy  the one earlier candidate that takes all its strings alone, when it keeps none
     * @param list<int>                $notCompared the earlier candidates that may take some of its strings, and were not compared with it on them: the solver gave up on one of
     *                                              the two, or the earlier one may take more than it does for certain (FirstMatchCandidate::$mayTake), which is asked for a
     *                                              candidate said reachable. With one, a true $reachable and the $example hold past the others, and past what it takes for certain
     *
     * @internal built by FirstMatchPartition::partition()
     */
    public function __construct(
        public readonly int $index,
        public readonly ?bool $reachable,
        public readonly ?array $example,
        public readonly array $takenBy = [],
        public readonly array $unread = [],
        public readonly ?string $refused = null,
        public readonly ?int $shadowedBy = null,
        public readonly array $notCompared = [],
    ) {}

    /**
     * Whether earlier candidates take every string of this one, none of
     * them alone: only their union does.
     */
    public function isShadowedCumulatively(): bool
    {
        return false === $this->reachable && [] !== $this->takenBy && null === $this->shadowedBy;
    }
}
