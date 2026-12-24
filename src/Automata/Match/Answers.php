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
 * What is owed goes from one position to the next as a string: thousands of
 * configurations wait with theirs.
 *
 * @internal
 *
 * @phpstan-type States array<int, true>
 * @phpstan-type Owed array{must: list<array{int, States}>, never: list<array{int, States}>, behind: list<array{int, States}>}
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
     * @param Owed       $owed
     * @param list<bool> $given
     */
    public static function past(Conditions $conditions, array $owed, Symbols $symbols, int $symbol, array $given): self
    {
        $arrived = [];
        foreach ($owed['behind'] as [$condition, $states]) {
            $arrived[$condition] = self::step($conditions, $symbols, $conditions->list[$condition][1], $states, $symbol);
        }

        $answers = new self($conditions, false, $arrived, $given);
        foreach ($owed['never'] as [$goal, $states]) {
            [$waiting, $reached] = $answers->follow($goal, self::step($conditions, $symbols, $goal, $states, $symbol));
            if ($reached) {
                $answers->possible = false;

                return $answers;
            }
            if ([] !== $waiting) {
                // A condition the body asked for may owe the same goal by now.
                $answers->never[$goal] = ($answers->never[$goal] ?? []) + $waiting;
            }
        }
        foreach ($owed['must'] as [$goal, $states]) {
            [$waiting, $reached] = $answers->follow($goal, self::step($conditions, $symbols, $goal, $states, $symbol));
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
     * Once every thread asked what it had to: what is owed from here on,
     * which tells this position from another for the rest of the subject.
     * Null where two answers contradict each other.
     */
    public function settle(): ?string
    {
        if (!$this->possible) {
            return null;
        }

        // The bodies that look behind run on, whether a thread asked or not.
        foreach ($this->conditions->behind as $condition) {
            $this->holds($condition);
        }

        $parts = [];
        $must = $this->must;
        foreach ($must as $index => [$goal, $states]) {
            if (isset($this->never[$goal]) && [] === array_diff_key($states, $this->never[$goal])) {
                return null;
            }

            // What another debt says already is dropped.
            $this->conditions->walked(\count($must));
            foreach ($must as $other => [$otherGoal, $otherStates]) {
                if ($other !== $index && $otherGoal === $goal && [] === array_diff_key($otherStates, $states)) {
                    unset($must[$index]);

                    continue 2;
                }
            }
            $parts[] = self::written('+', $goal, $states);
        }
        foreach ($this->never as $goal => $states) {
            ksort($states);
            $parts[] = self::written('-', $goal, $states);
        }
        foreach ($this->behind as $condition => $states) {
            if ([] !== $states) {
                $parts[] = self::written('<', $condition, $states);
            }
        }
        sort($parts);

        return implode(' ', $parts);
    }

    /**
     * What settle() wrote: the goals to reach, those never to, and the
     * conditions behind, each with its states that wait for the next
     * character. The subject may end where nothing must be reached.
     *
     * @return Owed
     */
    public static function owed(string $written): array
    {
        $owed = ['must' => [], 'never' => [], 'behind' => []];
        foreach ('' === $written ? [] : explode(' ', $written) as $part) {
            [$of, $states] = explode(':', substr($part, 1));
            $debt = [(int) $of, array_fill_keys(array_map(\intval(...), explode(',', $states)), true)];
            match ($part[0]) {
                '+' => $owed['must'][] = $debt,
                '-' => $owed['never'][] = $debt,
                default => $owed['behind'][] = $debt,
            };
        }

        return $owed;
    }

    /**
     * The states that wait for the next character, by automaton.
     *
     * @param Owed $owed
     *
     * @return iterable<array{int, int}>
     */
    public static function waiting(Conditions $conditions, array $owed): iterable
    {
        foreach ($owed as $kind => $debts) {
            foreach ($debts as [$of, $states]) {
                $goal = 'behind' === $kind ? $conditions->list[$of][1] : $of;
                foreach (array_keys($states) as $state) {
                    yield [$conditions->goals[$goal][0], $state];
                }
            }
        }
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
     * @param States $states in ascending order
     */
    private static function written(string $kind, int $of, array $states): string
    {
        return $kind.$of.':'.implode(',', array_keys($states));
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
                    $this->conditions->walked(\count($seen));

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
        ksort($waiting);
        $this->conditions->walked(\count($seen));

        return [$waiting, $reached];
    }

    /**
     * @param States $states
     *
     * @return States
     */
    private static function step(Conditions $conditions, Symbols $symbols, int $goal, array $states, int $symbol): array
    {
        $conditions->walked(\count($states));
        [$side] = $conditions->goals[$goal];
        $next = [];
        foreach (array_keys($states) as $state) {
            if ($symbols->reads($side, $state, $symbol)) {
                $next[$conditions->automata[$side]->next[$state]] = true;
            }
        }

        return $next;
    }
}
