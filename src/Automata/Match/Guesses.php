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

namespace PHPRegex\Automata\Match;

/**
 * One way to answer the lookaheads only the rest of the subject settles, in
 * the order they are asked at a position: no to each past the ones given.
 * next() is the way after it, so that a loop tries them all, whatever each
 * answer makes the runs ask next.
 *
 * @internal
 */
final class Guesses
{
    /**
     * @var list<bool>
     */
    private array $made = [];

    /**
     * @param list<bool> $given
     */
    public function __construct(private readonly array $given = []) {}

    public function make(): bool
    {
        return $this->made[] = $this->given[\count($this->made)] ?? false;
    }

    /**
     * The last answer that was no turned to yes, those after it asked anew;
     * null once there is none.
     */
    public function next(): ?self
    {
        $given = $this->made;
        while ([] !== $given && $given[\count($given) - 1]) {
            array_pop($given);
        }

        return [] === $given ? null : new self([...\array_slice($given, 0, -1), true]);
    }
}
