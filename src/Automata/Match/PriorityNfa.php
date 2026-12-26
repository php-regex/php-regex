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

use PHPRegex\Parser\Hir\CharSet;

/**
 * A Thompson NFA that keeps the order PCRE tries its paths in: the targets of
 * a split are listed from the most preferred to the least, as a backtracking
 * matcher would take them. Capture boundaries are tags on the way.
 *
 * Slot 2k opens group k and slot 2k+1 closes it; slots 0 and 1 hold the
 * whole match, set by whoever runs the automaton.
 *
 * A lookaround is a state that leads to what follows it and holds its body
 * apart, which ends at a state of its own. An end anchor is one too: a
 * negative lookahead of what stands where the subject does not end. The body
 * of an atomic group stands on the way, and a split in it takes one target.
 *
 * @internal
 */
final class PriorityNfa
{
    public const CHAR = 0;

    public const SPLIT = 1;

    public const TAG = 2;

    public const MATCH = 3;

    /**
     * The start of the subject: "^" without /m, "\A".
     */
    public const START = 4;

    /**
     * The end of the subject: "\z", "$" under /D.
     */
    public const END = 5;

    /**
     * The end of the subject or before a newline that ends it: "$", "\Z".
     */
    public const END_OR_FINAL_NEWLINE = 6;

    /**
     * A lookaround: its only target is where its body starts.
     */
    public const LOOK = 7;

    /**
     * The end of the body of a lookaround.
     */
    public const LOOK_END = 8;

    /**
     * The end of the subject or before a newline: "$" under /m.
     */
    public const LINE_END = 9;

    /**
     * A choice inside an atomic group: the first target the end of the group
     * can be reached from is taken, and no other.
     */
    public const COMMIT = 10;

    /**
     * The end of the body of an atomic group.
     */
    public const COMMIT_END = 11;

    /**
     * What a lookaround is, for the state that opens it and the state that
     * ends its body: it looks behind, it holds where its body does not
     * match, what follows it backtracks into its body.
     */
    public const BEHIND = 1;

    public const NEGATIVE = 2;

    public const NOT_ATOMIC = 4;

    /**
     * @var list<int>
     */
    public array $kinds = [];

    /**
     * @var array<int, int>
     */
    public array $next = [];

    /**
     * @var array<int, list<int>>
     */
    public array $targets = [];

    /**
     * @var array<int, CharSet>
     */
    public array $sets = [];

    /**
     * @var array<int, int>
     */
    public array $slots = [];

    /**
     * What the lookaround each state that opens or ends one stands for is:
     * BEHIND, NEGATIVE and NOT_ATOMIC, added up.
     *
     * @var array<int, int>
     */
    public array $looks = [];

    /**
     * The state that ends the body of the lookaround each state opens, or of
     * the atomic group each COMMIT chooses in.
     *
     * @var array<int, int>
     */
    public array $ends = [];

    /**
     * Why the automaton is compared as built and never run, for whoever is
     * asked to run it: the message, where the first construct it is about
     * stands and the pattern that holds it. Null when it runs.
     *
     * @var array{string, int, string}|null
     */
    public ?array $neverRun = null;

    /**
     * Why the automaton is not run for a search from an offset, in the same
     * words. The retry after an empty match is another call.
     *
     * @var array{string, int, string}|null
     */
    public ?array $neverRunFromAnOffset = null;

    public int $start = 0;

    /**
     * @param int                $groupCount the number of capturing groups
     * @param array<int, string> $names      group number => name
     */
    public function __construct(
        public readonly bool $unicode,
        public int $groupCount = 0,
        public array $names = [],
    ) {}

    public function add(int $kind): int
    {
        $this->kinds[] = $kind;

        return \count($this->kinds) - 1;
    }

    /**
     * Whether both automata do the same, positions in the pattern aside:
     * they then run alike on every subject.
     */
    public function runsAs(self $other): bool
    {
        // A set is held by every state that reads it: one object stands
        // for itself, and its ranges are read where two stand for one set.
        if ($this->unicode !== $other->unicode || $this->start !== $other->start || !$this->hasTheShapeOf($other)
            || $this->kinds !== $other->kinds || \count($this->sets) !== \count($other->sets)) {
            return false;
        }

        foreach ([$this, $other] as $nfa) {
            ksort($nfa->next);
            ksort($nfa->targets);
            ksort($nfa->slots);
        }

        if ($this->next !== $other->next || $this->targets !== $other->targets || $this->slots !== $other->slots
            || $this->looks !== $other->looks || $this->ends !== $other->ends) {
            return false;
        }

        foreach ($this->sets as $state => $set) {
            $read = $other->sets[$state] ?? null;
            if ($set !== $read && $set->ranges !== $read?->ranges) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether preg_match() writes $matches of the same keys for both: as many
     * groups, named alike.
     */
    public function hasTheShapeOf(self $other): bool
    {
        return $this->groupCount === $other->groupCount && $this->names === $other->names;
    }
}
