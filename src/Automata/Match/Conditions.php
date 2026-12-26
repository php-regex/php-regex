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

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\Support\WorkBudget;

/**
 * The lookaheads and lookbehinds of two automata, interned: two whose bodies
 * are built alike, on either side, are one condition, answered once.
 *
 * A condition holds where a path from its first state reaches its goal, the
 * state that ends its body: from the position on, or up to it from some
 * position behind. A choice inside an atomic group sets one on each of its
 * targets, that the end of the group can be reached from there.
 *
 * @internal
 */
final class Conditions
{
    /**
     * @var list<array{int, int, bool}> the first state of each condition, its goal, and whether it looks behind
     */
    private array $list = [];

    /**
     * @var list<array{int, int}> the automaton of each goal and the state it is
     */
    private array $goals = [];

    /**
     * @var array<int, int> the conditions that look behind
     */
    private array $behind = [];

    /**
     * @var array<string, int> each condition by how it is written
     */
    private array $written = [];

    /**
     * @var array<string, int> each goal, by its automaton and its state
     */
    private array $goalAt = [];

    /**
     * @var array<string, int> each condition, by its automaton and its two states
     */
    private array $between = [];

    /**
     * @var array<string, int> the number of each set of characters, by its key
     */
    private array $setNumbers = [];

    /**
     * @var array{array<int, int>, array<int, int>} the number of the set each state of the two automata reads
     */
    private array $sets = [[], []];

    /**
     * @param array{PriorityNfa, PriorityNfa} $automata
     */
    public function __construct(public readonly array $automata, private readonly WorkBudget $budget)
    {
        foreach ($automata as $side => $nfa) {
            foreach ($nfa->sets as $state => $set) {
                $this->sets[$side][$state] = $this->setNumbers[$set->key()] ??= \count($this->setNumbers);
            }
        }

        // A body that looks behind runs along the subject whoever asks, and
        // when: each is known before the first character is read.
        foreach ($automata as $side => $nfa) {
            foreach (array_keys($nfa->ends) as $state) {
                if (0 !== (($nfa->looks[$state] ?? 0) & PriorityNfa::BEHIND)) {
                    $condition = $this->ofLook($side, $state);
                    $this->behind[$condition] = $condition;
                }
            }
        }
    }

    /**
     * @return array{int, int, bool} its first state, its goal, and whether it looks behind
     */
    public function condition(int $condition): array
    {
        return $this->list[$condition];
    }

    /**
     * @return array{int, int} its automaton and the state it is
     */
    public function goal(int $goal): array
    {
        return $this->goals[$goal];
    }

    /**
     * @return array<int, int> the conditions that look behind
     */
    public function behind(): array
    {
        return $this->behind;
    }

    /**
     * The condition a lookaround state sets, whether it holds with it or
     * against it.
     */
    public function ofLook(int $side, int $state): int
    {
        $nfa = $this->automata[$side];

        return $this->between($side, $nfa->targets[$state][0], $nfa->ends[$state], 0 !== ($nfa->looks[$state] & PriorityNfa::BEHIND));
    }

    /**
     * Counts the states a condition walks at one position, which the threads
     * of the runs do not tell.
     *
     * @throws ComplexityException
     */
    public function walked(int $states): void
    {
        $this->budget->consume($states);
    }

    /**
     * The condition a choice inside an atomic group sets on one of its
     * targets: the end of the group can be reached from there.
     */
    public function ofTarget(int $side, int $state, int $target): int
    {
        return $this->between($side, $target, $this->automata[$side]->ends[$state], false);
    }

    private function between(int $side, int $start, int $end, bool $behind): int
    {
        $between = $side.':'.$start.':'.$end;
        if (isset($this->between[$between])) {
            return $this->between[$between];
        }

        $written = ($behind ? '<' : '>').$this->spelled($side, $start, $end);
        if (!isset($this->written[$written])) {
            $goal = $side.':'.$end;
            if (!isset($this->goalAt[$goal])) {
                $this->goalAt[$goal] = \count($this->goals);
                $this->goals[] = [$side, $end];
            }

            $this->written[$written] = \count($this->list);
            $this->list[] = [$start, $this->goalAt[$goal], $behind];
        }

        return $this->between[$between] = $this->written[$written];
    }

    /**
     * The automaton from the first state to the last, its states numbered in
     * the order a walk meets them: two parts spelled alike run alike. A set
     * of characters is spelled by its number: "\p{L}" has six hundred ranges,
     * and an atomic group spells what is left of it for each choice in it.
     */
    private function spelled(int $side, int $start, int $end): string
    {
        $nfa = $this->automata[$side];
        $numbers = [$end => 0];
        $numbers[$start] ??= 1;
        $pending = [$start];
        $spelled = '';
        while (null !== $state = array_pop($pending)) {
            if ($state === $end) {
                continue;
            }

            $this->budget->consume();
            $spelled .= '|'.$numbers[$state].' '.$nfa->kinds[$state].' '.($nfa->looks[$state] ?? '').' '.($this->sets[$side][$state] ?? '');
            $after = [...$nfa->targets[$state] ?? [], ...isset($nfa->next[$state]) ? [$nfa->next[$state]] : []];
            if (PriorityNfa::COMMIT === $nfa->kinds[$state]) {
                // Which group it chooses in: the one the walk ends with, or
                // one inside it.
                $after[] = $nfa->ends[$state];
            }
            foreach ($after as $next) {
                if (!isset($numbers[$next])) {
                    $numbers[$next] = \count($numbers);
                    $pending[] = $next;
                }
                $spelled .= '>'.$numbers[$next];
            }
        }

        return $spelled;
    }
}
