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
 * What two runs carry of their lookarounds from one position to the next.
 *
 * A lookahead said to hold is a positive promise: kept once its body matches,
 * broken once it no longer can. One said not to hold is a negative promise,
 * broken once its body matches. The body of a lookbehind runs along the
 * subject whatever was said. Each is the set of states its body may be in,
 * waiting for the next character.
 *
 * Two positions that carry the same are one for the rest of the subject:
 * written() is their key, and what thousands of them are kept as.
 *
 * @internal
 *
 * @phpstan-type States array<int, true>
 */
final class Promises
{
    /**
     * @param list<array{int, States}> $positive the goal of each promise, and the states one of which must reach it
     * @param array<int, States>       $negative by goal, the states none of which may reach it
     * @param array<int, States>       $behind   by condition, the states of the body of a lookbehind
     */
    public function __construct(
        public readonly array $positive = [],
        public readonly array $negative = [],
        public readonly array $behind = [],
    ) {}

    /**
     * What written() wrote.
     */
    public static function read(string $written): self
    {
        $positive = $negative = $behind = [];
        foreach ('' === $written ? [] : explode(' ', $written) as $part) {
            [$of, $states] = explode(':', substr($part, 1));
            $states = array_fill_keys(array_map(\intval(...), explode(',', $states)), true);
            match ($part[0]) {
                '+' => $positive[] = [(int) $of, $states],
                '-' => $negative[(int) $of] = $states,
                default => $behind[(int) $of] = $states,
            };
        }

        return new self($positive, $negative, $behind);
    }

    /**
     * The same string for the same promises, in whatever order they came.
     */
    public function written(): string
    {
        $parts = [];
        foreach ($this->positive as [$goal, $states]) {
            $parts[] = self::part('+', $goal, $states);
        }
        foreach ($this->negative as $goal => $states) {
            $parts[] = self::part('-', $goal, $states);
        }
        foreach ($this->behind as $condition => $states) {
            $parts[] = self::part('<', $condition, $states);
        }
        sort($parts);

        return implode(' ', $parts);
    }

    /**
     * Whether the subject may end here: no positive promise is left to keep.
     */
    public function areKept(): bool
    {
        return [] === $this->positive;
    }

    /**
     * The states that wait for the next character, each after its automaton.
     *
     * @return iterable<array{int, int}>
     */
    public function waiting(Conditions $conditions): iterable
    {
        $byGoal = $this->positive;
        foreach ($this->negative as $goal => $states) {
            $byGoal[] = [$goal, $states];
        }
        foreach ($this->behind as $condition => $states) {
            $byGoal[] = [$conditions->condition($condition)[1], $states];
        }

        foreach ($byGoal as [$goal, $states]) {
            [$side] = $conditions->goal($goal);
            foreach (array_keys($states) as $state) {
                yield [$side, $state];
            }
        }
    }

    /**
     * @param States $states
     */
    private static function part(string $kind, int $of, array $states): string
    {
        ksort($states);

        return $kind.$of.':'.implode(',', array_keys($states));
    }
}
