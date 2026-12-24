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
 * Whether each condition two automata ask for holds at one position of the
 * subject.
 *
 * What stands behind the position is read: the body of each condition behind
 * runs along the subject, started at every position. What comes next is not:
 * a condition ahead is answered either way, and the answer is owed from there
 * on. One that holds leaves the states of its body one of which must reach
 * the goal, one that does not the states none of which ever may. The subject
 * may only end where nothing must be reached any more. On one subject one way
 * to answer pays what it owes, the right one, so a search that tries them all
 * approximates nothing.
 *
 * @internal
 *
 * @phpstan-type States array<int, true>
 */
final class Answers
{
    /**
     * Whether no answer contradicts another so far.
     */
    public bool $possible = true;

    /**
     * The states one of which must reach the goal, for each condition that
     * holds and is not settled.
     *
     * @var list<array{int, States}>
     */
    private array $must = [];

    /**
     * The states none of which may ever reach the goal, by goal.
     *
     * @var array<int, States>
     */
    private array $never = [];

    /**
     * The states of the body of each condition behind that wait for the next
     * character, by condition.
     *
     * @var array<int, States>
     */
    private array $behind = [];

    /**
     * @var array<int, bool> the conditions answered here
     */
    private array $holds = [];

    /**
     * @var list<bool> the answers only what comes next settles, in the order they were asked
     */
    private array $guesses = [];

    /**
     * @param array<int, States> $arrived the states each condition behind reaches here from an earlier position
     * @param list<bool>         $given   the first of the answers to guess; those past them are false
     */
    private function __construct(
        private readonly Conditions $conditions,
        public readonly bool $atSubjectStart,
        private readonly array $arrived,
        private readonly array $given,
    ) {}

    /**
     * At the start of the subject, or past it where no condition reads what
     * stands before.
     *
     * @param list<bool> $given
     */
    public static function first(Conditions $conditions, bool $atSubjectStart, array $given): self
    {
        return new self($conditions, $atSubjectStart, [], $given);
    }

    /**
     * One character further, what is owed read on.
     *
     * @param list<bool> $given
     */
    public function past(Symbols $symbols, int $symbol, array $given): self
    {
        $arrived = [];
        foreach ($this->behind as $condition => $states) {
            $arrived[$condition] = $this->step($symbols, $this->conditions->list[$condition][1], $states, $symbol);
        }

        $answers = new self($this->conditions, false, $arrived, $given);
        foreach ($this->never as $goal => $states) {
            [$waiting, $reached] = $answers->follow($goal, $this->step($symbols, $goal, $states, $symbol));
            if ($reached) {
                $answers->possible = false;

                return $answers;
            }
            if ([] !== $waiting) {
                // A condition the body asked for may owe the same goal by now.
                $answers->never[$goal] = ($answers->never[$goal] ?? []) + $waiting;
            }
        }
        foreach ($this->must as [$goal, $states]) {
            [$waiting, $reached] = $answers->follow($goal, $this->step($symbols, $goal, $states, $symbol));
            if ($reached) {
                continue;
            }
            if ([] === $waiting) {
                $answers->possible = false;

                return $answers;
            }
            $answers->must[] = [$goal, $waiting];
        }

        return $answers;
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
     * Once every thread asked what it had to: reads the conditions behind
     * nothing asked for, whose bodies run on, and drops what another debt
     * says already.
     */
    public function settle(): void
    {
        foreach ($this->conditions->behind as $condition) {
            $this->holds($condition);
        }

        $must = $this->must;
        foreach ($must as $index => [$goal, $states]) {
            if (isset($this->never[$goal]) && [] === array_diff_key($states, $this->never[$goal])) {
                $this->possible = false;

                return;
            }

            foreach ($must as $other => [$otherGoal, $otherStates]) {
                if ($other !== $index && $otherGoal === $goal && [] === array_diff_key($otherStates, $states)) {
                    unset($must[$index]);

                    break;
                }
            }
        }
        $this->must = array_values($must);
    }

    /**
     * Whether the subject may end here.
     */
    public function mayEnd(): bool
    {
        return [] === $this->must;
    }

    /**
     * The next way to guess the answers once this one is done, the last one
     * that was false turned true; null when each was tried.
     *
     * @return list<bool>|null
     */
    public function next(): ?array
    {
        $given = $this->guesses;
        while ([] !== $given && $given[\count($given) - 1]) {
            array_pop($given);
        }

        return [] === $given ? null : [...\array_slice($given, 0, -1), true];
    }

    /**
     * The states that wait for the next character, by automaton.
     *
     * @return iterable<array{int, int}>
     */
    public function waiting(): iterable
    {
        foreach ($this->owed() as [$goal, $states]) {
            foreach (array_keys($states) as $state) {
                yield [$this->conditions->goals[$goal][0], $state];
            }
        }
    }

    /**
     * What tells this position from another for the rest of the subject.
     */
    public function key(): string
    {
        $parts = [];
        foreach ($this->must as [$goal, $states]) {
            $parts[] = '+'.$goal.':'.implode(',', array_keys($states));
        }
        foreach ($this->never as $goal => $states) {
            ksort($states);
            $parts[] = '-'.$goal.':'.implode(',', array_keys($states));
        }
        foreach ($this->behind as $condition => $states) {
            $parts[] = '<'.$condition.':'.implode(',', array_keys($states));
        }
        sort($parts);

        return implode('', $parts);
    }

    /**
     * @return iterable<array{int, States}>
     */
    private function owed(): iterable
    {
        yield from $this->must;
        foreach ($this->never as $goal => $states) {
            yield [$goal, $states];
        }
        foreach ($this->behind as $condition => $states) {
            yield [$this->conditions->list[$condition][1], $states];
        }
    }

    private function holds(int $condition): bool
    {
        if (isset($this->holds[$condition])) {
            return $this->holds[$condition];
        }

        [$start, $goal, $behind] = $this->conditions->list[$condition];
        if ($behind) {
            // The body goes on past its goal: it may end further on too.
            [$this->behind[$condition], $reached] = $this->follow($goal, [$start => true] + ($this->arrived[$condition] ?? []), true);

            return $this->holds[$condition] = $reached;
        }

        [$waiting, $reached] = $this->follow($goal, [$start => true]);

        return $this->holds[$condition] = $reached || ([] !== $waiting && $this->guess($goal, $waiting));
    }

    /**
     * An answer only what comes next settles, unless what is owed already
     * says it.
     *
     * @param States $states
     */
    private function guess(int $goal, array $states): bool
    {
        if (isset($this->never[$goal]) && [] === array_diff_key($states, $this->never[$goal])) {
            return false;
        }

        foreach ($this->must as [$owed, $some]) {
            if ($owed === $goal && [] === array_diff_key($some, $states)) {
                return true;
            }
        }

        $holds = $this->given[\count($this->guesses)] ?? false;
        $this->guesses[] = $holds;
        if ($holds) {
            $this->must[] = [$goal, $states];
        } else {
            $this->never[$goal] = ($this->never[$goal] ?? []) + $states;
        }

        return $holds;
    }

    /**
     * Where the states lead with nothing read: those that wait for a
     * character, and whether one reaches the goal, which ends the walk
     * unless the body goes on.
     *
     * @param States $states
     *
     * @return array{States, bool}
     */
    private function follow(int $goal, array $states, bool $goesOn = false): array
    {
        [$side, $end] = $this->conditions->goals[$goal];
        $nfa = $this->conditions->automata[$side];
        $pending = array_keys($states);
        $seen = [];
        $waiting = [];
        $reached = false;
        while (null !== $state = array_pop($pending)) {
            if (isset($seen[$state])) {
                continue;
            }
            $seen[$state] = true;

            if ($state === $end) {
                if (!$goesOn) {
                    return [[], true];
                }
                $reached = true;

                continue;
            }

            switch ($nfa->kinds[$state]) {
                case PriorityNfa::CHAR:
                    $waiting[$state] = true;

                    break;
                case PriorityNfa::SPLIT:
                    array_push($pending, ...$nfa->targets[$state]);

                    break;
                case PriorityNfa::START:
                    if ($this->atSubjectStart) {
                        $pending[] = $nfa->next[$state];
                    }

                    break;
                case PriorityNfa::TAG:
                    $pending[] = $nfa->next[$state];

                    break;
                default:
                    if ($this->passes($side, $state)) {
                        $pending[] = $nfa->next[$state];
                    }
            }
        }
        ksort($waiting);

        return [$waiting, $reached];
    }

    /**
     * @param States $states
     *
     * @return States
     */
    private function step(Symbols $symbols, int $goal, array $states, int $symbol): array
    {
        [$side] = $this->conditions->goals[$goal];
        $next = [];
        foreach (array_keys($states) as $state) {
            if ($symbols->reads($side, $state, $symbol)) {
                $next[$this->conditions->automata[$side]->next[$state]] = true;
            }
        }

        return $next;
    }
}
