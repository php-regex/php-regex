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

use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;

/**
 * A prioritized NFA: the states of one search, their epsilon moves ordered
 * the way PCRE tries them. A state either reads one character of a set,
 * checks the next character without reading it, or moves on without
 * reading.
 *
 * @internal
 */
final class Pnfa
{
    /**
     * Moves to its targets, first one first.
     */
    public const EPSILON = 0;

    /**
     * Reads one character of its set.
     */
    public const CHAR = 1;

    /**
     * Goes on only when the next character is in its set, or when the
     * subject ends there and the end is allowed.
     */
    public const PEEK = 2;

    /**
     * Goes on only before the first character of the attempt.
     */
    public const START = 3;

    /**
     * Enters an iteration of an unbounded loop.
     */
    public const ENTER = 4;

    /**
     * Leaves an iteration: back to the loop, or out of it when the
     * iteration read nothing.
     */
    public const LEAVE = 5;

    /**
     * Passes the place of a sub-search (a lookaround), without a constraint.
     */
    public const MARK = 6;

    /**
     * The search succeeds.
     */
    public const FINAL = 7;

    /**
     * A word boundary, "\b", or its negation, "\B": decided from the word
     * class of the character read last and of the next one.
     */
    public const BOUNDARY = 8;

    /**
     * A start of line under /m: holds at the subject's start, and after a
     * newline a character follows, never at the end of the subject.
     */
    public const LINE_START = 9;

    /**
     * "\G": goes on only where an attempt starts.
     */
    public const CONTINUATION = 10;

    /**
     * "\K": goes on, the reported match starting where it stands. Written in
     * the pattern's own search under "(*NOTEMPTY)" alone, where the engine
     * refuses the success right after it: the match it reports is empty.
     */
    public const KEEP = 11;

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
     * @var array<int, bool>
     */
    public array $ends = [];

    /**
     * @var array<int, int>
     */
    public array $loops = [];

    /**
     * @var array<int, int>
     */
    public array $exits = [];

    /**
     * @var array<int, int>
     */
    public array $marks = [];

    /**
     * @var array<int, bool> whether a boundary state is "\B"
     */
    public array $negated = [];

    /**
     * @var array<int, true> the reading states inside an atomic body kept
     *                       with every way through it
     */
    public array $approximated = [];

    /**
     * @var array<int, true> every state of an atomic body kept with every way
     *                       through it, reading or not: a path through one
     *                       may reach a success the engine, committed to the
     *                       body's first way, never reaches
     */
    public array $keptWhole = [];

    /**
     * @var list<int> where each lookaround read in place starts in the
     *                pattern, in the order their bodies were built
     */
    public array $lookarounds = [];

    /**
     * @var array<int, int> the lookaround read in place each of its states
     *                      lies in, the innermost one
     */
    public array $insideLookaround = [];

    /**
     * The characters "\b" counts as word characters, set when the search
     * holds a boundary.
     */
    public ?CharSet $wordSet = null;

    /**
     * @var array<int, true> the loops the model made of bounded repeats
     */
    public array $abstractedLoops = [];

    /**
     * @var array<int, array{int, int}> where the pattern writes the repeat
     *                                  each loop is made of, from its first
     *                                  byte to the one after its quantifier
     */
    public array $loopSpans = [];

    /**
     * @var array<int, int> where the pattern writes the atom of each repeat
     *                      of one character PCRE2 makes possessive beside an
     *                      item that reads one of its characters, and where
     *                      its quantifier ends: "a*" of "/a*(?:b)?+a/", read
     *                      as "a*+"
     */
    public array $madePossessive = [];

    /**
     * @var array<int, QuantifierNode> the repeats of any character PCRE2
     *                                 makes possessive everywhere it writes
     *                                 them, by where their atom starts: ".*"
     *                                 of "/a.*\z/s", which reads to the end
     *                                 of the subject and gives nothing back
     */
    public array $runsToTheEnd = [];

    public int $start = 0;

    public int $final;

    /**
     * @var array<int, int> where the pattern writes what a reading state reads
     */
    public array $offsets = [];

    /**
     * @var array<int, array{int, int}> from which byte to which the pattern
     *                                  writes the one character a reading
     *                                  state reads: "b" alone of the literal
     *                                  "ab", whose offset is the "a"
     */
    public array $places = [];

    /**
     * Whether the search holds "^" under /m.
     */
    public bool $hasLineStart = false;

    /**
     * Whether the search looks at the character before an attempt's first
     * one: "^", "\A", "\G", "^" under /m, "\b" or "\B".
     */
    public bool $looksBehindStart = false;

    /**
     * Whether the pattern holds an atomic group or a possessive repeat.
     * PCRE2 makes a character repeated before a group one of them holds,
     * which the engine may skip, possessive as if the group could not be
     * skipped: "/a+(?:b)?+a/" finds nothing in "aa". A success the search
     * reads where such a repeat gives a character back is not the engine's.
     */
    public bool $holdsPossessive = false;

    /**
     * Whether the search holds "$" (without /m nor /D) or "\Z": the model
     * reads the final newline it may stand before into the anchor, where
     * an item after it may read that newline instead. A subject that does
     * not end with a newline is read exactly.
     */
    public bool $readsFinalNewline = false;

    /**
     * @param int|null $parent     the search this one is a lookaround of, and the
     *                             mark where it stands there
     * @param bool     $lookbehind whether the lookaround looks behind its mark
     * @param bool     $negative   whether it holds where its body does not match
     */
    public function __construct(
        public readonly bool $unicode,
        private readonly Budget $budget,
        public readonly NodeInterface $body,
        public readonly ?int $parent = null,
        public readonly ?int $mark = null,
        public readonly bool $lookbehind = false,
        public readonly bool $negative = false,
    ) {
        $this->final = $this->add(self::FINAL);
    }

    /**
     * The states a path from the state may reach, the state included.
     *
     * @return array<int, true>
     */
    public function reachableFrom(int $state): array
    {
        $seen = [$state => true];
        $queue = [$state];
        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            foreach ($this->movesFrom($queue[$head]) as [$next]) {
                if (!isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return $seen;
    }

    /**
     * A short word the search reads to its success, each character the
     * representative of its set, its checks left aside; null when no path
     * reaches it.
     *
     * @return list<int>|null
     */
    public function shortestWord(): ?array
    {
        $words = [$this->start => []];
        $queue = [$this->start];
        // Breadth first by length: a move that reads nothing goes to the
        // front of the length it stands at.
        while ([] !== $queue) {
            $this->budget->step();
            $state = array_shift($queue);
            if (self::FINAL === $this->kinds[$state]) {
                return $words[$state];
            }

            foreach ($this->movesFrom($state) as [$next, $character]) {
                if (isset($words[$next])) {
                    continue;
                }

                if (null === $character) {
                    $words[$next] = $words[$state];
                    array_unshift($queue, $next);
                } else {
                    $words[$next] = [...$words[$state], $character];
                    $queue[] = $next;
                }
            }
        }

        return null;
    }

    /**
     * @param list<int> $targets
     */
    public function epsilon(array $targets = []): int
    {
        $state = $this->add(self::EPSILON);
        $this->targets[$state] = $targets;

        return $state;
    }

    /**
     * @param list<int> $targets
     */
    public function setTargets(int $state, array $targets): void
    {
        $this->targets[$state] = $targets;
    }

    public function char(CharSet $set, int $next, int $offset = 0): int
    {
        $this->budget->state();
        $state = $this->add(self::CHAR);
        $this->sets[$state] = $set;
        $this->next[$state] = $next;
        $this->offsets[$state] = $offset;

        return $state;
    }

    public function peek(CharSet $set, bool $end, int $next): int
    {
        $state = $this->add(self::PEEK);
        $this->sets[$state] = $set;
        $this->ends[$state] = $end;
        $this->next[$state] = $next;

        return $state;
    }

    public function start(int $next): int
    {
        $this->looksBehindStart = true;
        $state = $this->add(self::START);
        $this->next[$state] = $next;

        return $state;
    }

    public function enter(int $loop, int $next): int
    {
        $state = $this->add(self::ENTER);
        $this->loops[$state] = $loop;
        $this->next[$state] = $next;

        return $state;
    }

    public function leave(int $loop, int $back, int $exit): int
    {
        $state = $this->add(self::LEAVE);
        $this->loops[$state] = $loop;
        $this->next[$state] = $back;
        $this->exits[$state] = $exit;

        return $state;
    }

    public function boundary(bool $negated, CharSet $wordSet, int $next): int
    {
        $this->wordSet = $wordSet;
        $this->looksBehindStart = true;
        $state = $this->add(self::BOUNDARY);
        $this->negated[$state] = $negated;
        $this->next[$state] = $next;

        return $state;
    }

    public function continuation(int $next): int
    {
        $this->looksBehindStart = true;
        $state = $this->add(self::CONTINUATION);
        $this->next[$state] = $next;

        return $state;
    }

    public function keep(int $next): int
    {
        $state = $this->add(self::KEEP);
        $this->next[$state] = $next;

        return $state;
    }

    public function lineStart(int $next): int
    {
        $this->hasLineStart = true;
        $this->looksBehindStart = true;
        $state = $this->add(self::LINE_START);
        $this->next[$state] = $next;

        return $state;
    }

    public function mark(int $search, int $next): int
    {
        $state = $this->add(self::MARK);
        $this->marks[$state] = $search;
        $this->next[$state] = $next;

        return $state;
    }

    /**
     * The moves out of a state: the next state, and the character read on
     * the way, null for none.
     *
     * @return list<array{int, int|null}>
     */
    private function movesFrom(int $state): array
    {
        return match ($this->kinds[$state]) {
            self::FINAL => [],
            self::EPSILON => array_map(static fn (int $target): array => [$target, null], $this->targets[$state]),
            self::LEAVE => [[$this->next[$state], null], [$this->exits[$state], null]],
            self::CHAR => null === $this->sets[$state]->representative() ? [] : [[$this->next[$state], $this->sets[$state]->representative()]],
            default => [[$this->next[$state], null]],
        };
    }

    private function add(int $kind): int
    {
        $this->budget->step();
        $state = \count($this->kinds);
        $this->kinds[] = $kind;

        return $state;
    }
}
