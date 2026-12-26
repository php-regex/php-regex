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
 * The truth of the lookaheads and lookbehinds of two automata at one
 * position of the subject, as an alternating automaton reads them.
 *
 * A lookbehind is known: its body ran along the subject, started at every
 * position, and holds where a run ends here. A lookahead is guessed: said to
 * hold or not, it leaves a promise the rest of the subject keeps or breaks
 * (see Promises), unless its body ends at once, never can, or a promise made
 * before says it already. On one subject one way to guess keeps every
 * promise, the right one, so a search that tries them all approximates
 * nothing.
 *
 * @internal
 *
 * @phpstan-import-type States from Promises
 */
final class Answers
{
    /**
     * Whether a promise is broken here, whatever is guessed.
     */
    private bool $broken = false;

    /**
     * The positive promises still to keep.
     *
     * @var list<array{int, States}>
     */
    private array $positive = [];

    /**
     * The negative promises, by goal.
     *
     * @var array<int, States>
     */
    private array $negative = [];

    /**
     * Where the body of each lookbehind stands, by condition.
     *
     * @var array<int, States>
     */
    private array $behind = [];

    /**
     * @var array<int, bool> the conditions answered here
     */
    private array $holds = [];

    /**
     * @param array<int, States> $arrived the states the body of each lookbehind reaches here from an earlier position
     */
    private function __construct(
        private readonly Conditions $conditions,
        public readonly bool $atSubjectStart,
        private readonly array $arrived,
        private readonly Guesses $guesses,
    ) {}

    /**
     * At the start of the subject, or past it where no lookbehind reads what
     * stands before.
     */
    public static function first(Conditions $conditions, bool $atSubjectStart, Guesses $guesses): self
    {
        return new self($conditions, $atSubjectStart, [], $guesses);
    }

    /**
     * One character past the position the promises were carried from.
     */
    public static function past(Conditions $conditions, Promises $promises, Symbols $symbols, int $symbol, Guesses $guesses): self
    {
        $arrived = [];
        foreach ($promises->behind as $condition => $states) {
            $arrived[$condition] = self::step($conditions, $symbols, $conditions->condition($condition)[1], $states, $symbol);
        }

        $answers = new self($conditions, false, $arrived, $guesses);
        foreach ($promises->negative as $goal => $states) {
            [$waiting, $matched] = $answers->follow($goal, self::step($conditions, $symbols, $goal, $states, $symbol));
            if ($matched) {
                $answers->broken = true;

                return $answers;
            }
            if ([] !== $waiting) {
                // A lookaround in the body may have made one of the same goal.
                $answers->negative[$goal] = ($answers->negative[$goal] ?? []) + $waiting;
            }
        }
        foreach ($promises->positive as [$goal, $states]) {
            [$waiting, $matched] = $answers->follow($goal, self::step($conditions, $symbols, $goal, $states, $symbol));
            if ($matched) {
                continue;
            }
            if ([] === $waiting) {
                $answers->broken = true;

                return $answers;
            }
            $answers->positive[] = [$goal, $waiting];
        }

        return $answers;
    }

    /**
     * Whether a promise is broken here: no thread needs to run.
     */
    public function isBroken(): bool
    {
        return $this->broken;
    }

    /**
     * Whether a lookaround state lets a path through.
     */
    public function passes(int $side, int $state): bool
    {
        $negative = 0 !== ($this->conditions->automata[$side]->looks[$state] & PriorityNfa::NEGATIVE);

        return $negative !== $this->holds($this->conditions->ofLook($side, $state));
    }

    /**
     * The target a choice inside an atomic group takes: the first one the
     * end of the group can be reached from. Where none is, the last one
     * leads nowhere either.
     */
    public function taken(int $side, int $state): int
    {
        $targets = $this->conditions->automata[$side]->targets[$state];
        $last = \count($targets) - 1;
        for ($index = 0; $index < $last; $index++) {
            if ($this->holds($this->conditions->ofTarget($side, $state, $targets[$index]))) {
                return $targets[$index];
            }
        }

        return $targets[$last];
    }

    /**
     * Once every thread asked what it had to, the promises to carry on; null
     * where one is broken, or two contradict each other.
     */
    public function promises(): ?Promises
    {
        if ($this->broken) {
            return null;
        }

        // The body of a lookbehind runs on, whether a thread asked or not.
        foreach ($this->conditions->behind() as $condition) {
            $this->holds($condition);
        }

        $positive = $this->positive;
        foreach ($positive as $index => [$goal, $states]) {
            if ($this->isRefused($goal, $states)) {
                return null;
            }

            // A promise that another one keeps too is dropped.
            $this->conditions->walked(\count($positive));
            foreach ($positive as $other => [$otherGoal, $otherStates]) {
                if ($other !== $index && $otherGoal === $goal && [] === array_diff_key($otherStates, $states)) {
                    unset($positive[$index]);

                    break;
                }
            }
        }

        return new Promises(array_values($positive), $this->negative, array_filter($this->behind));
    }

    private function holds(int $condition): bool
    {
        if (isset($this->holds[$condition])) {
            return $this->holds[$condition];
        }

        [$start, $goal, $behind] = $this->conditions->condition($condition);
        if ($behind) {
            // The body goes on past its goal: it may end further on too.
            [$this->behind[$condition], $matched] = $this->follow($goal, [$start => true] + ($this->arrived[$condition] ?? []), true);

            return $this->holds[$condition] = $matched;
        }

        [$waiting, $matched] = $this->follow($goal, [$start => true]);

        return $this->holds[$condition] = $matched || ([] !== $waiting && $this->promise($goal, $waiting));
    }

    /**
     * Whether a lookahead whose body is in these states is said to hold: the
     * promises already made say it, or it is guessed and makes one.
     *
     * @param States $states
     */
    private function promise(int $goal, array $states): bool
    {
        if ($this->isRefused($goal, $states)) {
            return false;
        }

        foreach ($this->positive as [$promised, $some]) {
            if ($promised === $goal && [] === array_diff_key($some, $states)) {
                return true;
            }
        }

        if ($this->guesses->make()) {
            $this->positive[] = [$goal, $states];

            return true;
        }

        $this->negative[$goal] = ($this->negative[$goal] ?? []) + $states;

        return false;
    }

    /**
     * Whether the negative promises keep each of the states from the goal.
     *
     * @param States $states
     */
    private function isRefused(int $goal, array $states): bool
    {
        return isset($this->negative[$goal]) && [] === array_diff_key($states, $this->negative[$goal]);
    }

    /**
     * Where the states lead with nothing read: those that wait for a
     * character, and whether the goal is reached, which ends the walk unless
     * the body goes on.
     *
     * @param States $states
     *
     * @return array{States, bool}
     */
    private function follow(int $goal, array $states, bool $goesOn = false): array
    {
        [$side, $end] = $this->conditions->goal($goal);
        $nfa = $this->conditions->automata[$side];
        $pending = array_keys($states);
        $seen = [];
        $waiting = [];
        $matched = false;
        while (null !== $state = array_pop($pending)) {
            if (isset($seen[$state])) {
                continue;
            }
            $seen[$state] = true;

            if ($state === $end) {
                if (!$goesOn) {
                    $this->conditions->walked(\count($seen));

                    return [[], true];
                }
                $matched = true;

                continue;
            }

            switch ($nfa->kinds[$state]) {
                case PriorityNfa::CHAR:
                    $waiting[$state] = true;

                    break;
                case PriorityNfa::SPLIT:
                    array_push($pending, ...$nfa->targets[$state]);

                    break;
                case PriorityNfa::COMMIT:
                    // Whether the end of the group can be reached is asked of
                    // every way there: the group takes one of them.
                    array_push($pending, ...$nfa->ends[$state] === $end ? $nfa->targets[$state] : [$this->taken($side, $state)]);

                    break;
                case PriorityNfa::START:
                    if ($this->atSubjectStart) {
                        $pending[] = $nfa->next[$state];
                    }

                    break;
                case PriorityNfa::TAG:
                case PriorityNfa::COMMIT_END:
                    $pending[] = $nfa->next[$state];

                    break;
                default:
                    if ($this->passes($side, $state)) {
                        $pending[] = $nfa->next[$state];
                    }
            }
        }
        $this->conditions->walked(\count($seen));

        return [$waiting, $matched];
    }

    /**
     * @param States $states
     *
     * @return States
     */
    private static function step(Conditions $conditions, Symbols $symbols, int $goal, array $states, int $symbol): array
    {
        $conditions->walked(\count($states));
        [$side] = $conditions->goal($goal);
        $next = [];
        foreach (array_keys($states) as $state) {
            if ($symbols->reads($side, $state, $symbol)) {
                $next[$conditions->automata[$side]->next[$state]] = true;
            }
        }

        return $next;
    }
}
