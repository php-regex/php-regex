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

use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * The runs a search may pay for, read over the attempts alive at each
 * character, whatever the word: where no list of run words holds them all,
 * this reads every one.
 *
 * A search is quadratic on a run when an attempt starts at each round of a
 * word and reads on to the end of the run, while no attempt started so far
 * succeeds. The attempts alive after each character make a set, the one the
 * search starts there among them; a character one of them succeeds before
 * leads nowhere, as the search ends there. The sets are finite, so a run of
 * any length comes back to one of them: a run is a word that leads a set
 * back to itself, on which an attempt started in the word reaches an item
 * the word leads back to itself too. Such a word is looked for along three
 * walks at once: the sets, the attempt the search starts, and an attempt
 * started a round before. Where there is none, no run exists.
 *
 * Each run comes with the shortest prefix that leads to its set, and with
 * the attempts alive there. Whether a breaker ends them is the caller's to
 * say.
 *
 * @internal
 */
final class LiveRuns
{
    /**
     * The most sets of attempts read: past them the runs go unread.
     */
    private const MAX_SETS = 256;

    /**
     * The most states the walks go through, all together, likewise.
     */
    private const MAX_STATES = 20000;

    private bool $capped = false;

    /**
     * The states the walks went through so far.
     */
    private int $walked = 0;

    /**
     * @var list<array<int, true>> the items alive at each set, the attempt it starts among them
     */
    private array $alive = [];

    /**
     * @var list<array<int, true>> the items alive at each set, the attempt it starts aside
     */
    private array $before = [];

    /**
     * @var list<array<int, true>> the items of the attempt each set starts
     */
    private array $opened = [];

    /**
     * @var list<bool> whether the search starts an attempt at each set
     */
    private array $opens = [];

    /**
     * @var list<array{int, int}|null> the set and the class each set was first reached from
     */
    private array $from = [];

    /**
     * @var list<array<int, int>> the set after each class a set reads with no success
     */
    private array $moves = [];

    /**
     * @param array<int, true>                                          $first  the items of the attempt at the subject's start
     * @param array<int, array<int, true>>                              $later  the items of the attempt started after a character of each class
     * @param array<int, list<int>>                                     $graph  the reading items a run may go on to after each reading item
     * @param array<int, int>|null                                      $starts the classes an attempt starts at; null when one starts anywhere
     * @param array<int, true>|null                                     $lines  the classes an attempt starts after; null when one starts anywhere
     * @param int|null                                                  $return the class that must come before one of those for an attempt to
     *                                                                          start, as the carriage return under "(*CRLF)"; null for none
     * @param (\Closure(array<int, true>, array<int, true>): bool)|null $ends   whether a breaker may end the attempts
     *                                                                          of the items given, alive after a run of the classes given;
     *                                                                          null when one always may
     */
    public function __construct(
        private readonly ItemAutomaton $automaton,
        private readonly Budget $budget,
        private readonly array $first,
        private readonly array $later,
        private readonly array $graph,
        private readonly ?array $starts,
        private readonly ?array $lines,
        private readonly ?int $return = null,
        private readonly ?\Closure $ends = null,
    ) {}

    /**
     * Whether the sets or the walks stopped short: a run may lie past them.
     */
    public function isCapped(): bool
    {
        return $this->capped;
    }

    /**
     * One run of each family: the prefix that leads to its set, then its
     * word, as classes, the word starting where the search starts the
     * attempt that reads it again and again; last, the items of the
     * attempts alive at that set, the one it starts aside.
     *
     * @throws ModelLimitException
     *
     * @return \Generator<int, array{list<int>, non-empty-list<int>, array<int, true>}>
     */
    public function runs(): \Generator
    {
        // The items a word leads back to themselves while an attempt
        // started in that word reaches them, whatever succeeds on the way:
        // without one, no run exists, and no set is read.
        $loops = RepeatedItems::of($this->automaton, $this->graph, $this->entered(), $this->budget, self::MAX_STATES, $this->walked);
        if ([] === $loops) {
            return;
        }

        if (null === $loops || !$this->sets()) {
            $this->capped = true;

            return;
        }

        // An item on a cycle, with each set it is alive in: a run leads
        // such a pair back to itself.
        $count = $this->automaton->count();
        $pairs = [];
        foreach ($this->alive as $set => $items) {
            foreach ($items as $item => $_) {
                if (!isset($loops[$item])) {
                    continue;
                }

                $this->budget->step();
                $next = [];
                foreach (array_intersect_key($this->moves[$set], $this->automaton->classesOf($item)) as $after) {
                    foreach ($this->graph[$item] as $successor) {
                        if (isset($loops[$successor])) {
                            $next[$after * $count + $successor] = true;
                        }
                    }
                }

                $pairs[$set * $count + $item] = array_keys($next);
            }
        }

        foreach (StronglyConnectedComponents::of($pairs, $this->budget)->components as $members) {
            if (1 === \count($members) && !\in_array($members[0], $pairs[$members[0]], true)) {
                continue;
            }

            sort($members);
            $within = array_fill_keys($members, true);
            // The sets of one family lead to one another: where no breaker
            // ends the attempts alive at one of them, none ends those at
            // another, and no run of the family is looked for.
            if (null !== $this->ends && !($this->ends)($this->before[intdiv($members[0], $count)], $this->classesWithin($within, $count))) {
                continue;
            }

            $runs = $this->runsWithin($within, $count);
            if (null === $runs) {
                $this->capped = true;

                return;
            }

            yield from $runs;
        }
    }

    /**
     * The classes the runs of a family read: those that lead one of its
     * pairs to another.
     *
     * @param array<int, true> $within the pairs, each a set and an item as one number
     *
     * @return array<int, true>
     */
    private function classesWithin(array $within, int $count): array
    {
        $classes = [];
        foreach ($within as $pair => $_) {
            $set = intdiv($pair, $count);
            $item = $pair % $count;
            foreach (array_intersect_key($this->moves[$set], $this->automaton->classesOf($item)) as $class => $after) {
                foreach ($this->graph[$item] as $successor) {
                    if (isset($within[$after * $count + $successor])) {
                        $classes[$class] = true;

                        break;
                    }
                }
            }
        }

        return $classes;
    }

    /**
     * Where an attempt may stand after its first character, by the class
     * of that character: at an item of the graph, or not started, -1.
     *
     * @return array<int, array<int, true>>
     */
    private function entered(): array
    {
        $starters = $this->first;
        foreach ($this->later as $items) {
            $starters += $items;
        }

        $entered = array_fill(0, $this->automaton->classCount(), [-1 => true]);
        foreach ($starters as $item => $_) {
            foreach (isset($this->graph[$item]) ? $this->automaton->classesOf($item) : [] as $class => $_) {
                if (null === $this->starts || isset($this->starts[$class])) {
                    $entered[$class] += array_fill_keys($this->graph[$item], true);
                }
            }
        }

        return $entered;
    }

    /**
     * The sets of attempts, from the subject's start on: each with the set
     * every class leads it to, where no attempt succeeds before that class.
     * False when there are more than are read.
     *
     * @throws ModelLimitException
     */
    private function sets(): bool
    {
        $ids = ['|'.implode(',', array_keys($this->first)).'|1|0' => 0];
        $this->alive[] = $this->first;
        $this->before[] = [];
        $this->opened[] = $this->first;
        $this->opens[] = true;
        $this->from[] = null;
        $this->moves[] = [];
        // Whether each set comes after the class an attempt's line needs
        // before its newline.
        $returned = [false];
        for ($set = 0; $set < \count($this->alive); $set++) {
            // The set's items that read each class, and those that succeed:
            // one step of the set for every class, as stepSet() takes it.
            $readers = [];
            $finals = [];
            foreach ($this->alive[$set] as $item => $_) {
                if ($this->automaton->isFinal($item)) {
                    $finals[] = $item;

                    continue;
                }

                foreach ($this->automaton->classesOf($item) as $class => $_) {
                    $readers[$class][] = $item;
                }
            }

            for ($class = 0; $class < $this->automaton->classCount(); $class++) {
                $this->budget->step(1 + \count($readers[$class] ?? []));
                foreach ($finals as $final) {
                    if ($this->automaton->accepts($final, $class)) {
                        continue 2;
                    }
                }

                $next = [];
                foreach ($readers[$class] ?? [] as $item) {
                    foreach ($this->automaton->successors[$item] as $successor) {
                        $next[$successor] = true;
                    }
                }

                ksort($next);
                $opened = $this->later[$class];
                $opens = null === $this->lines || (isset($this->lines[$class]) && (null === $this->return || $returned[$set]));
                $returns = $class === $this->return;
                $key = implode(',', array_keys($next)).'|'.implode(',', array_keys($opened)).'|'.($opens ? '1' : '0').'|'.($returns ? '1' : '0');
                if (!isset($ids[$key])) {
                    if (\count($this->alive) >= self::MAX_SETS) {
                        return false;
                    }

                    $ids[$key] = \count($this->alive);
                    $this->alive[] = $next + $opened;
                    $this->before[] = $next;
                    $this->opened[] = $opened;
                    $this->opens[] = $opens;
                    $this->from[] = [$set, $class];
                    $this->moves[] = [];
                    $returned[] = $returns;
                }

                $this->moves[$set][$class] = $ids[$key];
            }
        }

        return true;
    }

    /**
     * The runs among pairs a run may lead back to one another: one of each
     * family, null when the walks stop short.
     *
     * A state is a pair with where the attempt the search starts stands:
     * not started yet, or at an item. It may start at any set the search
     * starts an attempt at, and a state whose attempt reached the pair's
     * own item goes back to the same pair with no attempt started: a run
     * exists where both lie on one cycle. The word of such a cycle leads
     * the set back to itself, the pair's item too, and the attempt its last
     * round starts to that item.
     *
     * @param array<int, true> $within the pairs, each a set and an item as one number
     *
     * @throws ModelLimitException
     *
     * @return list<array{list<int>, non-empty-list<int>, array<int, true>}>|null
     */
    private function runsWithin(array $within, int $count): ?array
    {
        $ids = [];
        $states = [];
        foreach ($within as $pair => $_) {
            $ids[$pair * ($count + 1)] = \count($states);
            $states[] = [$pair, -1];
        }

        $edges = [];
        $classes = [];
        $again = [];
        for ($state = 0; $state < \count($states); $state++) {
            $this->budget->step();
            [$pair, $attempt] = $states[$state];
            $set = intdiv($pair, $count);
            $item = $pair % $count;
            $edges[$state] = [];
            $classes[$state] = [];
            foreach (array_intersect_key($this->moves[$set], $this->automaton->classesOf($item)) as $class => $after) {
                $attempts = $this->attemptsAfter($set, $attempt, $class);
                foreach ($this->graph[$item] as $successor) {
                    $next = $after * $count + $successor;
                    if (!isset($within[$next])) {
                        continue;
                    }

                    foreach ($attempts as $to => $_) {
                        $key = $next * ($count + 1) + $to + 1;
                        if (!isset($ids[$key])) {
                            if (++$this->walked > self::MAX_STATES) {
                                return null;
                            }

                            $ids[$key] = \count($states);
                            $states[] = [$next, $to];
                        }

                        $target = $ids[$key];
                        if (!isset($classes[$state][$target])) {
                            $edges[$state][] = $target;
                            $classes[$state][$target] = $class;
                        }
                    }
                }
            }

            // The attempt reached the pair's own item: the next round may
            // start one more, which reads no character.
            if ($attempt === $item) {
                $again[$state] = $ids[$pair * ($count + 1)];
            }
        }

        $rounds = $edges;
        foreach ($again as $state => $target) {
            $rounds[$state][] = $target;
        }

        $components = StronglyConnectedComponents::of($rounds, $this->budget);
        $componentOf = $components->componentOf;
        $runs = [];
        $done = [];
        foreach ($within as $pair => $_) {
            $source = $ids[$pair * ($count + 1)];
            $target = $ids[$pair * ($count + 1) + $pair % $count + 1] ?? null;
            if (null === $target || $componentOf[$source] !== $componentOf[$target] || isset($done[$componentOf[$source]])) {
                continue;
            }

            $done[$componentOf[$source]] = true;
            $runs[] = $this->runAlong($components->way($source, $target, $edges, $this->budget), $states, $classes, $count);
        }

        return $runs;
    }

    /**
     * Where the attempt the search starts may stand after the class: not
     * started yet, started at this set where the search starts one, or one
     * item further.
     *
     * @return array<int, true> -1 for an attempt not started yet
     */
    private function attemptsAfter(int $set, int $attempt, int $class): array
    {
        if (-1 !== $attempt) {
            return isset($this->automaton->classesOf($attempt)[$class]) ? array_fill_keys($this->graph[$attempt], true) : [];
        }

        $attempts = [-1 => true];
        if (!$this->opens[$set] || (null !== $this->starts && !isset($this->starts[$class]))) {
            return $attempts;
        }

        foreach ($this->opened[$set] as $item => $_) {
            if (isset($this->graph[$item]) && isset($this->automaton->classesOf($item)[$class])) {
                $attempts += array_fill_keys($this->graph[$item], true);
            }
        }

        return $attempts;
    }

    /**
     * The run of the shortest way between two states of one cycle: its
     * word turned to start where the search starts the attempt, after the
     * prefix that leads to the set there. The way starts no attempt twice:
     * where it would, the same characters lead there with none started
     * yet.
     *
     * @param non-empty-list<int>         $way     the states of that way, both ends among them
     * @param list<array{int, int}>       $states
     * @param array<int, array<int, int>> $classes the class each edge reads
     *
     * @return array{list<int>, non-empty-list<int>, array<int, true>}
     */
    private function runAlong(array $way, array $states, array $classes, int $count): array
    {
        $word = [];
        $turn = 0;
        $set = 0;
        for ($step = 1; $step < \count($way); $step++) {
            [$before, $after] = [$way[$step - 1], $way[$step]];
            if (-1 === $states[$before][1] && -1 !== $states[$after][1]) {
                $turn = \count($word);
                $set = intdiv($states[$before][0], $count);
            }

            $word[] = $classes[$before][$after];
        }

        $prefix = [];
        for ($from = $this->from[$set]; null !== $from; $from = $this->from[$from[0]]) {
            $prefix[] = $from[1];
        }

        $word = [...\array_slice($word, $turn), ...\array_slice($word, 0, $turn)];
        \assert([] !== $word);

        return [array_reverse($prefix), $word, $this->before[$set]];
    }
}
