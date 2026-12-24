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
 * The runs the loop of every match may pay for, read over what its calls
 * leave alive at each character, whatever the word: LiveRuns reads those of
 * one search, which ends at its first match.
 *
 * The loop is quadratic on a run when attempts it starts at each round of a
 * word read on to the end of the run, while each of its calls ends on a
 * match inside the word, or goes past the characters where it finds none.
 * Which match a call ends on depends on the order PCRE2 tries its paths in,
 * so an attempt under way is the list of its items in that order. Where it
 * meets a success, the attempt matches there, or goes on with the items
 * before it to match further; where it starts, it matches or fails. Each of
 * those ways is read, and each says what must come: the items an attempt
 * leaves behind once it has matched or failed never succeed, or its match
 * would be another. Those items, of every attempt so far, make a set, whose
 * order no longer matters. Where one of them is a success a lookaround
 * alone decides, that lookaround fails there, for every attempt.
 *
 * A state of the loop is that set, with the list of the attempt under way
 * or the attempt that starts there. The states are finite, so a run of any
 * length comes back to one of them: a run is a word that leads a state back
 * to itself, on which a call ends, and an attempt started in the word
 * reaches an item the word leads back to itself. It is looked for as
 * LiveRuns looks for its own, along three walks at once: the states, an
 * item left alive, and an attempt that starts. Where there is none, no run
 * exists, but for what the model does not read exactly.
 *
 * Two counts bound the reading, MAX_STATES states of the loop and MAX_WALKED
 * steps of the walks, never a clock: past either the runs go unread. A
 * window of many characters, as "e[ef]{9}g", or a repeat written out as its
 * copies beside a loop, gives that many states.
 *
 * @phpstan-import-type Start from MatchLoop
 *
 * @phpstan-type Move array{class: int, target: int, ends: bool, calls: bool, retries: bool, left: array<int, true>, kept: array<int, true>, startedLeft: array<int, true>, startedKept: array<int, true>}
 * @phpstan-type Changes array{ends?: bool, calls?: bool, retries?: bool, left?: array<int, true>, kept?: array<int, true>, startedLeft?: array<int, true>, startedKept?: array<int, true>}
 * @phpstan-type Run array{prefix: list<int>, word: non-empty-list<int>, left: array<int, true>, retried: bool}
 *
 * @internal
 */
final class MatchLoopRuns
{
    /**
     * The most states of the loop read: past them the runs go unread.
     */
    private const MAX_STATES = 1024;

    /**
     * The most states the walks go through, all together, likewise.
     */
    private const MAX_WALKED = 20000;

    private bool $capped = false;

    /**
     * The states the walks went through so far.
     */
    private int $walked = 0;

    /**
     * @var list<array<int, true>> the items left alive at each state by the attempts that matched or failed
     */
    private array $left = [];

    /**
     * @var list<list<int>|null> the items of the attempt under way at each state, in order; null where one starts
     */
    private array $current = [];

    /**
     * @var list<Start|null> what starts at each state
     */
    private array $starts = [];

    /**
     * @var list<array{int, int}|null> the state and the class each state was first reached from
     */
    private array $from = [];

    /**
     * @var list<list<Move>> the ways on from each state: the class read and the state after it; whether a call
     *                       ends before that class, whether one starts, and whether PHP's retry fails there; the
     *                       items of the attempt under way it leaves behind and those it goes on with; the same
     *                       of the attempts started there
     */
    private array $moves = [];

    /**
     * @var array<string, int> the states, by what they hold
     */
    private array $ids = [];

    /**
     * @var array<int, string> what a call started after each class starts with
     */
    private array $callAfter = [];

    /**
     * @param \Closure(array<int, true>): bool $ends whether a breaker may end the items given, left alive at the
     *                                               end of a run
     */
    public function __construct(private readonly MatchLoop $loop, private readonly \Closure $ends) {}

    /**
     * Whether the states or the walks stopped short: a run may lie past
     * them.
     */
    public function isCapped(): bool
    {
        return $this->capped;
    }

    /**
     * One run of each family: the prefix that leads to its state, then its
     * word, as classes, the word starting where the call starts whose
     * attempt reads it again and again; the items left alive there; and
     * whether that attempt is PHP's retry after an empty match, which
     * fails.
     *
     * @throws ModelLimitException
     *
     * @return \Generator<int, Run>
     */
    public function runs(): \Generator
    {
        $loops = RepeatedItems::of($this->loop->automaton, $this->loop->graph, $this->entered(), $this->loop->budget, self::MAX_WALKED, $this->walked);
        // An item left alive comes with every item after the one before
        // it: where no breaker ends those, none ends a run round it.
        $loops = null === $loops ? null : array_filter(
            $loops,
            fn (int $item): bool => ($this->ends)(array_fill_keys($this->loop->automaton->successors[$item], true)),
            \ARRAY_FILTER_USE_KEY,
        );
        if ([] === $loops) {
            return;
        }

        if (null === $loops || !$this->states()) {
            $this->capped = true;

            return;
        }

        $count = $this->loop->automaton->count();
        $pairs = $this->pairs($loops, $count);
        foreach (StronglyConnectedComponents::of($pairs, $this->loop->budget)->components as $members) {
            if (1 === \count($members) && !\in_array($members[0], $pairs[$members[0]], true)) {
                continue;
            }

            sort($members);
            // The states of one family lead to one another: where no
            // breaker ends the items left alive at one of them, none ends
            // those left at another.
            if (!($this->ends)($this->left[intdiv($members[0], $count)])) {
                continue;
            }

            $runs = $this->runsWithin(array_fill_keys($members, true), $count);
            if (null === $runs) {
                $this->capped = true;

                return;
            }

            yield from $runs;
        }
    }

    /**
     * Where an attempt of the loop may stand after its first character, by
     * the class of that character: at an item of the graph, or not started,
     * -1.
     *
     * @return array<int, array<int, true>>
     */
    private function entered(): array
    {
        $automaton = $this->loop->automaton;
        $starters = array_fill_keys($this->loop->first()[1], true);
        for ($class = 0; $class < $automaton->classCount(); $class++) {
            foreach ([MatchLoop::CALL, MatchLoop::LATER] as $kind) {
                $starters += array_fill_keys($this->loop->after($class, $kind)[1], true);
            }
        }

        $entered = array_fill(0, $automaton->classCount(), [-1 => true]);
        foreach ($starters as $item => $_) {
            foreach (isset($this->loop->graph[$item]) ? $automaton->classesOf($item) : [] as $class => $_) {
                if ($this->loop->startsAt($class)) {
                    $entered[$class] += array_fill_keys($this->loop->graph[$item], true);
                }
            }
        }

        return $entered;
    }

    /**
     * The states of the loop, from the subject's start on, with the ways on
     * from each. False when there are more than are read.
     *
     * @throws ModelLimitException
     */
    private function states(): bool
    {
        $this->state([], null, $this->loop->first(), null);
        for ($state = 0; $state < \count($this->left); $state++) {
            for ($class = 0; $class < $this->loop->automaton->classCount(); $class++) {
                $this->read($state, $class);
                if (\count($this->left) > self::MAX_STATES) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The ways on from the state before a character of the class. None
     * where an item left alive succeeds there.
     *
     * @throws ModelLimitException
     */
    private function read(int $state, int $class): void
    {
        [$readers, , $succeeds] = $this->loop->read(array_keys($this->left[$state]), $class);
        if ($succeeds) {
            return;
        }

        $left = array_fill_keys($this->loop->next($readers), true);
        $start = $this->starts[$state];
        if (null !== $start) {
            $this->start($state, $class, $left, $start, [], [], false, MatchLoop::CALL === $start[0]);

            return;
        }

        [$readers, $matches] = $this->loop->read($this->current[$state] ?? [], $class, $this->loop->automaton->checkedOf($this->left[$state]));
        // The attempt matches further on.
        $this->move($state, $class, $left, $this->loop->next($readers), null, ['kept' => array_fill_keys($readers, true)]);

        // Or it matches here, and the loop goes on from there.
        foreach ($matches as $before) {
            foreach ($this->loop->afterMatch($this->from[$state][1] ?? 0) as $start) {
                $this->start($state, $class, $left, $start, \array_slice($readers, 0, $before), [], true, true);
            }
        }
    }

    /**
     * The ways on from the state, before a character of the class, of what
     * the loop starts there.
     *
     * @param array<int, true> $left    the items left alive before the state, after the class
     * @param Start            $start
     * @param list<int>        $behind  the items the attempt under way leaves behind there, as it matches
     * @param list<int>        $started those the call started there leaves behind, as it matches the empty string
     * @param bool             $ends    whether a call ends there
     * @param bool             $calls   whether one starts there
     *
     * @throws ModelLimitException
     */
    private function start(int $state, int $class, array $left, array $start, array $behind, array $started, bool $ends, bool $calls): void
    {
        [$kind, $items, $retry] = $start;
        $left += array_fill_keys($this->loop->next([...$behind, ...$started]), true);
        $move = ['ends' => $ends, 'calls' => $calls, 'left' => array_fill_keys($behind, true), 'startedLeft' => array_fill_keys($started, true)];
        [$readers, $matches, $succeeds] = $this->loop->startsAt($class)
            ? $this->loop->read($items, $class, $this->loop->automaton->checkedOf($this->left[$state]))
            : [[], [], false];

        // The attempt matches further on.
        $this->move($state, $class, $left, $this->loop->next($readers), null, ['startedKept' => array_fill_keys($readers, true)] + $move);

        // It fails.
        $next = $succeeds ? null : $this->loop->afterFailure($class, $kind);
        if (null !== $next) {
            $this->move($state, $class, $left + array_fill_keys($this->loop->next($readers), true), null, $next, [
                'retries' => MatchLoop::RETRY === $kind,
                'startedLeft' => $move['startedLeft'] + array_fill_keys($readers, true),
            ] + $move);
        }

        // It matches the empty string.
        foreach ($matches as $before) {
            $tried = \array_slice($readers, 0, $before);
            if ($this->loop->retries()) {
                $this->start($state, $class, $left, [MatchLoop::RETRY, $retry, $retry], $behind, $tried, true, $calls);
            } elseif ($this->loop->stepsPast($class)) {
                $this->move($state, $class, $left + array_fill_keys($this->loop->next($tried), true), null, $this->loop->after($class, MatchLoop::CALL), [
                    'ends' => true,
                    'startedLeft' => $move['startedLeft'] + array_fill_keys($tried, true),
                ] + $move);
            }
        }
    }

    /**
     * One way on from the state, unless the attempt under way holds no item
     * to match with, or one of the items left alive succeeds before any
     * character.
     *
     * @param array<int, true> $left    the items left alive after the class
     * @param list<int>|null   $current those of the attempt under way after it, null where one starts
     * @param Start|null       $start   what starts there
     * @param Changes          $move
     */
    private function move(int $state, int $class, array $left, ?array $current, ?array $start, array $move): void
    {
        if ([] === $current) {
            return;
        }

        foreach ($left as $item => $_) {
            if ($this->loop->automaton->isFinal($item) && null === $this->loop->automaton->peeks[$item]) {
                return;
            }
        }

        ksort($left);
        $this->moves[$state][] = $move + [
            'class' => $class,
            'target' => $this->state($left, $current, $start, [$state, $class]),
            'ends' => false,
            'calls' => false,
            'retries' => false,
            'left' => [],
            'kept' => [],
            'startedLeft' => [],
            'startedKept' => [],
        ];
    }

    /**
     * The state that holds those, a new one where none does. The attempt
     * under way comes with the class read last: what a call starts with
     * where it matches depends on it.
     *
     * @param array<int, true>     $left
     * @param list<int>|null       $current
     * @param Start|null           $start
     * @param array{int, int}|null $from    the state and the class it is reached from
     */
    private function state(array $left, ?array $current, ?array $start, ?array $from): int
    {
        $key = implode(',', array_keys($left)).'|'.(null === $start
            ? implode(',', $current ?? []).'|'.(null === $from ? '' : $this->callAfter[$from[1]] ??= implode(',', $this->loop->after($from[1], MatchLoop::CALL)[1]))
            : $start[0].':'.implode(',', $start[1]).':'.implode(',', $start[2]));
        if (!isset($this->ids[$key])) {
            $this->ids[$key] = \count($this->left);
            $this->left[] = $left;
            $this->current[] = $current;
            $this->starts[] = $start;
            $this->from[] = $from;
            $this->moves[] = [];
        }

        return $this->ids[$key];
    }

    /**
     * Each item a run may go round with each state it is left alive in, as
     * one number, and the pairs after it: a run leads such a pair back to
     * itself.
     *
     * @param array<int, true> $loops
     *
     * @throws ModelLimitException
     *
     * @return array<int, list<int>>
     */
    private function pairs(array $loops, int $count): array
    {
        $pairs = [];
        foreach ($this->left as $state => $items) {
            foreach (array_intersect_key($items, $loops) as $item => $_) {
                $this->loop->budget->step();
                $next = [];
                $reads = $this->loop->automaton->classesOf($item);
                foreach ($this->moves[$state] as $move) {
                    foreach (isset($reads[$move['class']]) ? $this->loop->graph[$item] : [] as $successor) {
                        if (isset($loops[$successor])) {
                            $next[$move['target'] * $count + $successor] = true;
                        }
                    }
                }

                $pairs[$state * $count + $item] = array_keys($next);
            }
        }

        return $pairs;
    }

    /**
     * The runs among pairs a run may lead back to one another: one of each
     * family, null when the walks stop short.
     *
     * A state of the walk is a pair, where an attempt the loop starts
     * stands, and whether a call has ended. The attempt is not started yet,
     * or at an item, still under way or left behind; only what is left
     * behind is sure to fail. A walk whose attempt was left behind at the
     * pair's own item, a call ended, goes back to the same pair with no
     * attempt started and no call ended: a run exists where both lie on one
     * cycle.
     *
     * @param array<int, true> $within the pairs
     *
     * @throws ModelLimitException
     *
     * @return list<Run>|null
     */
    private function runsWithin(array $within, int $count): ?array
    {
        // Where the attempt stands: 0 before it starts, else twice its item
        // and one more, or two more once it is left behind.
        $width = 2 * (2 * $count + 1);
        $ids = [];
        $walks = [];
        foreach ($within as $pair => $_) {
            $ids[$pair * $width] = \count($walks);
            $walks[] = [$pair, 0, 0];
        }

        $edges = [];
        $taken = [];
        $again = [];
        for ($walk = 0; $walk < \count($walks); $walk++) {
            $this->loop->budget->step();
            [$pair, $attempt, $ended] = $walks[$walk];
            $state = intdiv($pair, $count);
            $item = $pair % $count;
            $reads = $this->loop->automaton->classesOf($item);
            $edges[$walk] = [];
            foreach ($this->moves[$state] as $index => $move) {
                $attempts = null;
                foreach (isset($reads[$move['class']]) ? $this->loop->graph[$item] : [] as $successor) {
                    $next = $move['target'] * $count + $successor;
                    if (!isset($within[$next])) {
                        continue;
                    }

                    $attempts ??= $this->attemptsAfter($attempt, $move);
                    foreach ($attempts as $to => $_) {
                        $key = $next * $width + 2 * $to + ($move['ends'] ? 1 : $ended);
                        if (!isset($ids[$key])) {
                            if (++$this->walked > self::MAX_WALKED) {
                                return null;
                            }

                            $ids[$key] = \count($walks);
                            $walks[] = [$next, $to, $move['ends'] ? 1 : $ended];
                        }

                        if (!isset($taken[$walk][$ids[$key]])) {
                            $edges[$walk][] = $ids[$key];
                            $taken[$walk][$ids[$key]] = $index;
                        }
                    }
                }
            }

            if (2 * $item + 2 === $attempt && 1 === $ended) {
                $again[$walk] = $ids[$pair * $width];
            }
        }

        $rounds = $edges;
        foreach ($again as $walk => $source) {
            $rounds[$walk][] = $source;
        }

        $components = StronglyConnectedComponents::of($rounds, $this->loop->budget);
        $runs = [];
        $done = [];
        foreach ($again as $target => $source) {
            $family = $components->componentOf[$source];
            if ($family !== $components->componentOf[$target] || isset($done[$family])) {
                continue;
            }

            $done[$family] = true;
            $way = [];
            $nodes = $components->way($source, $target, $edges, $this->loop->budget);
            for ($step = 1; $step < \count($nodes); $step++) {
                [$before, $after] = [$nodes[$step - 1], $nodes[$step]];
                $state = intdiv($walks[$before][0], $count);
                $way[] = [$state, $this->moves[$state][$taken[$before][$after]], 0 === $walks[$before][1] && 0 !== $walks[$after][1]];
            }

            if ([] !== $way) {
                $runs[] = $this->runAlong($way);
            }
        }

        return $runs;
    }

    /**
     * Where an attempt may stand after the way on: 0 before it starts, else
     * twice its item and one more while it is under way, two more once it
     * is left behind. An attempt under way whose item comes after a match
     * goes no further.
     *
     * @param Move $move
     *
     * @return array<int, true>
     */
    private function attemptsAfter(int $attempt, array $move): array
    {
        if (0 === $attempt) {
            return [0 => true] + $this->standing($move['startedLeft'], 2) + $this->standing($move['startedKept'], 1);
        }

        $item = intdiv($attempt - 1, 2);
        if (!$this->loop->automaton->reads($item, $move['class'])) {
            return [];
        }

        return match (true) {
            0 === $attempt % 2, isset($move['left'][$item]) => $this->standing([$item => true], 2),
            isset($move['kept'][$item]) => $this->standing([$item => true], 1),
            default => [],
        };
    }

    /**
     * @param array<int, true> $items the items before the class
     * @param int              $more  what to add to twice each item after it
     *
     * @return array<int, true>
     */
    private function standing(array $items, int $more): array
    {
        $attempts = [];
        foreach ($items as $item => $_) {
            foreach ($this->loop->graph[$item] as $successor) {
                $attempts[2 * $successor + $more] = true;
            }
        }

        return $attempts;
    }

    /**
     * The run of a way that leads a state back to itself: its word turned to
     * start where the call starts that makes the attempt, the last one
     * started before it round the way, after the prefix that leads to the
     * state there.
     *
     * @param non-empty-list<array{int, Move, bool}> $way each state with the way on it takes, and whether the
     *                                                    attempt starts there
     *
     * @return Run
     */
    private function runAlong(array $way): array
    {
        $length = \count($way);
        $turn = max(0, (int) array_search(true, array_column($way, 2), true));
        $retried = $way[$turn][1]['retries'];
        for ($step = 0; $step < $length && !$way[$turn][1]['calls']; $step++) {
            $turn = ($turn + $length - 1) % $length;
        }

        $word = [];
        foreach ($way as $step => $_) {
            $word[] = $way[($turn + $step) % $length][1]['class'];
        }

        $state = $way[$turn][0];
        $prefix = [];
        for ($from = $this->from[$state]; null !== $from; $from = $this->from[$from[0]]) {
            $prefix[] = $from[1];
        }

        return [
            'prefix' => array_reverse($prefix),
            'word' => $word,
            'left' => $this->left[$state],
            'retried' => $retried,
        ];
    }
}
