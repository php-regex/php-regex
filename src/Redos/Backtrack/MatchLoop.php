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
 * The loop of every match over the items of an automaton: the attempts its
 * calls make, each with its items in the order PCRE2 tries them, and what
 * the loop does after each.
 *
 * A call starts with an attempt where the last match ended. Where that
 * attempt fails, its search goes on with another at the next character,
 * unless the pattern ties it to its start. After an empty match PHP's own
 * loop tries again where the match stands, refusing an empty one there,
 * and starts a call at the next character when that retry fails; a loop
 * that calls preg_match() itself goes one byte on.
 *
 * An attempt starts with a list of items and goes on to the list of those
 * after them, each where it comes first. A success ends the items after it,
 * which PCRE2 never tries; the match is the last success met once the items
 * before it have all failed. A success through an undecided check, such as
 * a lookahead, may hold or not.
 *
 * @phpstan-type Start array{int, list<int>, list<int>}
 *
 * @internal
 */
final class MatchLoop
{
    /**
     * The attempt a call of the loop starts with.
     */
    public const CALL = 0;

    /**
     * A later attempt of a call, whose search goes on.
     */
    public const LATER = 1;

    /**
     * PHP's retry where an empty match stands, which refuses an empty one.
     */
    public const RETRY = 2;

    /**
     * No attempt: a loop with no retry goes past the byte an empty match
     * stands before.
     */
    public const STEP = 3;

    /**
     * Whether a call started at a character may try what a later attempt
     * of the call before it, there, does not: a call tied to its start goes
     * on to none, and "\G" holds, or a leading ".*" starts inside a line,
     * for the first attempt of a call alone.
     */
    private readonly bool $renews;

    /**
     * @param array<int, list<int>> $graph     the reading items a run may go on to after each reading item
     * @param list<int>             $first     the items of the first call, in the order PCRE2 tries them
     * @param array<int, list<int>> $calls     those of a call started after a character of each class
     * @param array<int, list<int>> $later     those of a later attempt of a call, likewise; none for a class no
     *                                         attempt starts after
     * @param array<int, int>|null  $starts    the classes an attempt starts at; null when one starts anywhere
     * @param bool                  $searches  whether a call goes on to the next character when its attempt fails
     * @param array<int, true>|null $steppable the classes a loop with no retry goes past after an empty match,
     *                                         those of one byte under u; null for PHP's own loop, which retries
     * @param bool                  $keeps     whether the pattern holds "\K", after which a match that reads may
     *                                         be reported empty
     */
    public function __construct(
        public readonly ItemAutomaton $automaton,
        public readonly Budget $budget,
        public readonly array $graph,
        private readonly array $first,
        private readonly array $calls,
        private readonly array $later,
        private readonly ?array $starts,
        private readonly bool $searches,
        private readonly ?array $steppable,
        private readonly bool $keeps,
    ) {
        $this->renews = !$searches || $calls !== $later;
    }

    /**
     * What the first call starts with: the kind of its attempt, its items,
     * and those of the retry PHP makes there after an empty match.
     *
     * @return Start
     */
    public function first(): array
    {
        return [self::CALL, $this->first, $this->refusingEmpty($this->first)];
    }

    /**
     * What an attempt of the kind starts with after a character of the
     * class.
     *
     * @return Start
     */
    public function after(int $class, int $kind): array
    {
        $retry = $this->refusingEmpty($this->calls[$class]);

        return [$kind, match ($kind) {
            self::RETRY => $retry,
            self::LATER => $this->later[$class] ?? [],
            default => $this->calls[$class],
        }, $retry];
    }

    /**
     * What the loop may start where a match that reads a character ends: a
     * call; and what comes after an empty match too, where "\K" may leave
     * the match empty. A loop with no retry then goes one byte on. PHP's own
     * loop retries, and where the retry fails a new call starts one
     * character on. That makes a difference only where the attempt a call
     * goes on to there is another ($renews).
     *
     * @return non-empty-list<Start>
     */
    public function afterMatch(int $class): array
    {
        $starts = [$this->after($class, self::CALL)];
        if ($this->keeps && !$this->retries()) {
            $starts[] = [self::STEP, [], []];
        } elseif ($this->keeps && $this->renews) {
            $starts[] = $this->after($class, self::RETRY);
        }

        return $starts;
    }

    /**
     * What the loop starts one character on when an attempt of the kind
     * fails before a character of the class; null where the loop ends.
     *
     * @return Start|null
     */
    public function afterFailure(int $class, int $kind): ?array
    {
        return match (true) {
            self::STEP === $kind => $this->stepsPast($class) ? $this->after($class, self::CALL) : null,
            self::RETRY === $kind => $this->after($class, self::CALL),
            $this->searches => $this->after($class, self::LATER),
            default => null,
        };
    }

    /**
     * Whether PHP retries after an empty match.
     */
    public function retries(): bool
    {
        return null === $this->steppable;
    }

    /**
     * Whether a loop with no retry goes past a character of the class after
     * an empty match: it goes one byte on, which under u the character must
     * be.
     */
    public function stepsPast(int $class): bool
    {
        return isset($this->steppable[$class]);
    }

    /**
     * Whether PCRE2 starts an attempt before a character of the class: it
     * looks for the first code unit its compiler set.
     */
    public function startsAt(int $class): bool
    {
        return null === $this->starts || isset($this->starts[$class]);
    }

    /**
     * The items of a list that read the class, in order, up to a success
     * that holds before it; how many of them come before each success the
     * list may meet; and whether the last of those holds.
     *
     * @param list<int>        $items
     * @param array<int, true> $refuted the successes a lookaround decides, where it does not hold there
     *
     * @throws ModelLimitException
     *
     * @return array{list<int>, list<int>, bool}
     */
    public function read(array $items, int $class, array $refuted = []): array
    {
        $this->budget->step(1 + \count($items));
        $readers = [];
        $matches = [];
        foreach ($items as $item) {
            if (!$this->automaton->isFinal($item)) {
                if ($this->automaton->reads($item, $class)) {
                    $readers[] = $item;
                }
            } elseif ($this->automaton->accepts($item, $class)) {
                return [$readers, [...$matches, \count($readers)], true];
            } elseif ($this->automaton->isUndecided($item) && !isset($refuted[$item])) {
                $matches[] = \count($readers);
            }
        }

        return [$readers, $matches, false];
    }

    /**
     * The items after those, in order, each where it comes first.
     *
     * @param list<int> $readers
     *
     * @return list<int>
     */
    public function next(array $readers): array
    {
        $next = [];
        foreach ($readers as $item) {
            foreach ($this->automaton->successors[$item] as $successor) {
                $next[$successor] = true;
            }
        }

        return array_keys($next);
    }

    /**
     * What the loop does on the prefix, then the word again and again, once
     * its calls come back to where they were: the phases of the word where
     * a call starts that reads to the end of the run before its match, each
     * with whether PHP's retry does so, then fails; the items the attempts
     * leave alive at the end of the run, whatever its length; and whether
     * the model reads every attempt as the engine does. Null where a match
     * reads the run, or where the loop ends inside it or may go on two
     * ways. A success through an undecided check is not counted.
     *
     * @param list<int>           $prefix classes
     * @param non-empty-list<int> $word   classes
     *
     * @throws ModelLimitException
     *
     * @return array{pays: array<int, bool>, left: array<int, true>, exact: bool}|null
     */
    public function follow(array $prefix, array $word): ?array
    {
        $lead = \count($prefix);
        $length = \count($word);
        $at = 0;
        $start = $this->first();
        $made = [];
        $seen = [];
        $left = [];
        $exact = true;
        while (true) {
            $phase = $at < $lead ? $at - $lead : ($at - $lead) % $length;
            [$kind, $items, $retry] = $start;
            $key = $phase.'|'.$kind.'|'.implode(',', $items).'|'.implode(',', $retry);
            if (isset($seen[$key])) {
                break;
            }

            $seen[$key] = \count($made);
            $class = $at < $lead ? $prefix[$at] : $word[$phase];
            $attempt = $this->attempt($this->startsAt($class) ? $items : [], $at, $prefix, $word);
            if (null === $attempt) {
                return null;
            }

            [$match, $reads, $alive, $exactly] = $attempt;
            $made[] = [$phase, $kind, $reads, null === $match];
            $left += $alive;
            $exact = $exact && $exactly;
            if (0 === $match && $this->retries()) {
                $start = [self::RETRY, $retry, $retry];

                continue;
            }

            $end = $at + max(1, $match ?? 1);
            $starts = match (true) {
                null === $match => [$this->afterFailure($class, $kind)],
                0 < $match => $this->afterMatch($end <= $lead ? $prefix[$end - 1] : $word[($end - 1 - $lead) % $length]),
                $this->stepsPast($class) => [$this->after($class, self::CALL)],
                default => [null],
            };
            if (1 !== \count($starts) || null === $starts[0]) {
                return null;
            }

            [$start, $at] = [$starts[0], $end];
        }

        // The attempts made again and again: each belongs to the last call
        // started before it, the first ones to the last call of the round
        // before.
        $pays = [];
        $round = \array_slice($made, $seen[$key]);
        $call = null;
        foreach ([...$round, ...$round] as [$phase, $kind, $reads, $fails]) {
            if (self::CALL === $kind) {
                $call = $phase;
            }

            if ($reads && null !== $call) {
                $pays[$call] = ($pays[$call] ?? false) || (self::RETRY === $kind && $fails);
            }
        }

        ksort($left);

        return ['pays' => $pays, 'left' => $left, 'exact' => $exact];
    }

    /**
     * One attempt on the prefix, then the word again and again, followed
     * until its items fail or come back to where they were: how many
     * characters it matches, null when it fails; whether one of its items
     * reads to the end of any run, along the ways a run may take; the items
     * it leaves alive at the end of the run; and whether the model reads it
     * as the engine does. Null when its match reads the run.
     *
     * @param list<int>           $items
     * @param list<int>           $prefix classes
     * @param non-empty-list<int> $word   classes
     *
     * @throws ModelLimitException
     *
     * @return array{int|null, bool, array<int, true>, bool}|null
     */
    private function attempt(array $items, int $at, array $prefix, array $word): ?array
    {
        $length = \count($word);
        $place = $at - \count($prefix);
        // The items reached along the ways a run may take.
        $running = array_fill_keys(array_filter($items, fn (int $item): bool => isset($this->graph[$item])), true);
        $match = null;
        $exact = true;
        $left = [];
        $seen = [];
        for ($read = 0; [] !== $items; $read++, $place++) {
            $phase = $place < 0 ? $place : $place % $length;
            $key = $phase.'|'.implode(',', $items).'|'.implode(',', array_keys($running));
            if (isset($seen[$key])) {
                // A success met again and again: the match reads the run.
                if (null !== $match && $match >= $seen[$key]) {
                    return null;
                }

                break;
            }

            $seen[$key] = $read;
            // The run may end where its word does.
            if (0 === $phase && $place > 0) {
                $left += array_fill_keys($items, true);
            }

            [$readers, , $matches] = $this->read($items, $place < 0 ? $prefix[$at + $read] : $word[$phase]);
            if ($matches) {
                // The attempt leaves the items before its match alone.
                $match = $read;
                $left = [];
            }

            $further = [];
            foreach ($readers as $item) {
                foreach ($this->automaton->edges[$item] as $edge) {
                    $exact = $exact && 0 === ($edge & (ItemAutomaton::EDGE_ABSTRACTED | ItemAutomaton::EDGE_WIDENED));
                }

                if (isset($running[$item])) {
                    $further += array_fill_keys($this->graph[$item], true);
                }
            }

            ksort($further);
            $items = $this->next($readers);
            $running = $further;
        }

        return [$match, [] !== $items && [] !== $running, $left, $exact];
    }

    /**
     * The items without the successes: an attempt that refuses an empty
     * match meets none before it reads a character.
     *
     * @param list<int> $items
     *
     * @return list<int>
     */
    private function refusingEmpty(array $items): array
    {
        return array_values(array_filter($items, fn (int $item): bool => !$this->automaton->isFinal($item)));
    }
}
