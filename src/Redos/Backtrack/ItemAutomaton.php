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
use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * The prioritized NFA without its epsilon moves, keeping how many distinct
 * epsilon paths lead to each state: an item reads one character of its
 * label, then moves to the ordered list of items its epsilon closure
 * reaches, a state reached by two paths listed twice. A final item stands
 * for the success of the search, under the constraint on the next character
 * its path picked up.
 *
 * The alphabet is cut into classes no label tells apart; a label is the
 * bitmask of its classes, one bit per class, the classes in the order their
 * representatives are tried.
 *
 * @internal
 */
final class ItemAutomaton
{
    /**
     * The end of the subject, as a symbol.
     */
    public const END = -1;

    /**
     * What a path knows of the character before the next one: none, the
     * attempt starts the subject; or a word character, a newline, or any
     * other character. "^", "\A", "^" under /m and "\b" are decided by it.
     */
    public const CONTEXT_START = 0;

    public const CONTEXT_WORD = 1;

    public const CONTEXT_NEWLINE = 2;

    public const CONTEXT_OTHER = 3;

    public const EDGE_LOOP = 1;

    public const EDGE_ABSTRACTED = 2;

    public const EDGE_LOOKAROUND = 4;

    public const EDGE_KEEP = 8;

    public const EDGE_WIDENED = 16;

    public const EDGE_ATOMIC = 32;

    /**
     * @var list<int> the item's state in the pNFA
     */
    public array $states = [];

    /**
     * @var array<int, string> the classes a reading item reads, as a bitmask
     */
    public array $masks = [];

    /**
     * @var array<int, string|null> the classes a final item succeeds before; null for any
     */
    public array $peeks = [];

    /**
     * @var array<int, bool> whether a final item succeeds at the end of the subject
     */
    public array $ends = [];

    /**
     * @var array<int, list<int>> the items after a reading item, in priority order
     */
    public array $successors = [];

    /**
     * The attempt starts: the subject's start, and when the pattern looks at
     * the character before, a later start after each kind of character. What
     * the path to each item went through is as in $edges.
     *
     * @var list<array{context: int, items: list<int>, marks: list<int>, edges: list<int>}>
     */
    public array $initials = [];

    /**
     * @var array<int, array<int, int>> the epsilon paths from a reading item to
     *                                  an item after it reached by more than
     *                                  two, every one counted: the successors
     *                                  list two of them at most
     */
    public array $routes = [];

    /**
     * @var array<int, array<int, int>> the same from an attempt start, by its
     *                                  index in the initials
     */
    public array $initialRoutes = [];

    /**
     * @var array<int, int> the epsilon paths from a reading item that end
     *                      before any item: at a check that fails, at a
     *                      success refused, or nowhere. The engine walks
     *                      each of them all the same.
     */
    public array $dead = [];

    /**
     * @var array<int, int> the same from an attempt start, by its index in
     *                      the initials
     */
    public array $initialDead = [];

    /**
     * @var array<int, array<int, int>> the epsilon paths from a reading item
     *                                  through each sub-search's mark: its
     *                                  body runs once for each
     */
    public array $markRoutes = [];

    /**
     * @var array<int, array<int, int>> the same from an attempt start, by its
     *                                  index in the initials
     */
    public array $initialMarkRoutes = [];

    /**
     * @var array<int, list<int>> the sub-searches met after a reading item
     */
    public array $marksAfter = [];

    /**
     * What the epsilon path to each successor went through, one entry per
     * successor: EDGE_LOOP when it went back into a loop of the pattern,
     * EDGE_ABSTRACTED back into a loop the model abstracted (a bounded repeat
     * read as unbounded), EDGE_LOOKAROUND past a lookaround, EDGE_KEEP past
     * "\K", EDGE_ATOMIC through an atomic body kept with every way through
     * it, and EDGE_WIDENED through such a body, one the engine can fail
     * neither in nor after set apart (succeedsFrom()), or into a further
     * round of a loop the model abstracted.
     *
     * @var array<int, list<int>>
     */
    public array $edges = [];

    /**
     * The outermost loop the epsilon path to each successor went back into,
     * by the successor's index, where it went back into one: the number
     * Pnfa::$loops gives it, whose place Pnfa::$loopSpans keeps.
     *
     * @var array<int, array<int, int>>
     */
    public array $outerLoops = [];

    /**
     * @var array<int, array<int, true>> the contexts each sub-search is met in
     */
    public array $markContexts = [];

    /**
     * @var list<int> the character each class stands for in a witness
     */
    public array $representatives = [];

    /**
     * @var list<CharSet> the characters of each class
     */
    private array $classSets = [];

    /**
     * @var array<int, array<int, true>> the classes each reading item reads, once asked
     */
    private array $read = [];

    /**
     * @var array<int, CharSet>
     */
    private array $labels = [];

    /**
     * @var array<int, CharSet|null>
     */
    private array $peekSets = [];

    /**
     * @var array<int, int> the context a reading item leaves
     */
    private array $contexts = [];

    /**
     * @var array<int, bool> whether a reading item lies after an undecided check
     */
    private array $uncertain = [];

    /**
     * @var array<int, true> the final items reached through an undecided
     *                       check: the model does not count their success,
     *                       but the engine may succeed there
     */
    private array $undecidedFinals = [];

    /**
     * @var array<int, true> those one lookaround told apart from the others
     *                       alone decides, where it stands: it holds there
     *                       or not, whichever attempt asks
     */
    private array $checkedFinals = [];

    /**
     * @var array<int, bool> whether the engine, once it reads each reading
     *                       item, succeeds or gives it back before it reads
     *                       on (succeedsOnceRead())
     */
    private array $sureSuccesses = [];

    /**
     * @var array<int, bool> whether the engine, once at each state of the
     *                       pNFA asked, succeeds whatever comes next
     *                       (succeedsFrom())
     */
    private array $successes = [];

    /**
     * @var array<string, list<int>|false> the rejecting suffix found from a set
     *                                     of items, false when there is none
     */
    private array $suffixes = [];

    /**
     * @var array<string, int>
     */
    private array $ids = [];

    /**
     * @var array<string, array{list<int>, list<int>, list<int>, array<int, int>, int, array<int, int>, bool, array<int, int>}> by state and path context
     */
    private array $closures = [];

    /**
     * Each set a path reads or asks for, by what it holds. A path gets to a
     * character from many places, and a class under /u has hundreds of
     * ranges: what one is next to another is worked out once.
     *
     * @var array<string, CharSet>
     */
    private array $sets = [];

    /**
     * @var array<int, string> what each of these sets holds, by its object
     */
    private array $setKeys = [];

    /**
     * @var array<int, CharSet> the one of these sets a state reads or asks for
     */
    private array $stateSets = [];

    /**
     * @var array<int, array<int, CharSet>> what two of these sets share, by their objects
     */
    private array $sharedSets = [];

    /**
     * @var array<int, list<array{CharSet, int}>> each of these sets cut by context (byContext()), by its object
     */
    private array $cutSets = [];

    private readonly bool $splitsContext;

    /**
     * Whether the search holds "\K" under "(*NOTEMPTY)" (succeedsFrom()).
     */
    private readonly bool $keeps;

    /**
     * @param list<int> $startContexts the contexts the search's attempts start in
     * @param list<int> $held          the sub-searches whose lookaround is taken
     *                                 to hold: a success after one is counted
     */
    public function __construct(
        public readonly Pnfa $pnfa,
        private readonly Budget $budget,
        array $startContexts,
        private readonly array $held = [],
    ) {
        $this->splitsContext = null !== $pnfa->wordSet || $pnfa->hasLineStart;
        $this->keeps = \in_array(Pnfa::KEEP, $pnfa->kinds, true);
        foreach ($startContexts as $context) {
            [$items, $marks, $edges, $routes, $dead, $passes] = $this->closure($pnfa->start, $context, false, true);
            if ([] !== $routes) {
                $this->initialRoutes[\count($this->initials)] = $routes;
            }

            if (0 !== $dead) {
                $this->initialDead[\count($this->initials)] = $dead;
            }

            if ([] !== $passes) {
                $this->initialMarkRoutes[\count($this->initials)] = $passes;
            }

            $this->initials[] = ['context' => $context, 'items' => $items, 'marks' => $marks, 'edges' => $edges];
        }

        for ($item = 0; $item < \count($this->states); $item++) {
            if (!isset($this->labels[$item])) {
                continue;
            }

            [$this->successors[$item], $this->marksAfter[$item], $this->edges[$item], $routes, $dead, $passes, $sure, $outers] = $this->closure(
                $pnfa->next[$this->states[$item]],
                $this->contexts[$item],
                $this->uncertain[$item],
            );
            $this->sureSuccesses[$item] = $sure;
            if ([] !== $outers) {
                $this->outerLoops[$item] = $outers;
            }
            if ([] !== $routes) {
                $this->routes[$item] = $routes;
            }

            if (0 !== $dead) {
                $this->dead[$item] = $dead;
            }

            if ([] !== $passes) {
                $this->markRoutes[$item] = $passes;
            }
        }

        $this->partition();
    }

    /**
     * The character that puts a later attempt start in the context: a word
     * character, a newline, another one; none for the subject's start, nor
     * for a lookaround's body.
     */
    public function contextCharacter(int $context): ?int
    {
        // A lookaround's body starts after the outer search's own prefix.
        if (null !== $this->pnfa->parent) {
            return null;
        }

        $universe = CharSet::universe($this->pnfa->unicode);
        $word = $this->pnfa->wordSet ?? CharSet::empty();

        return match ($context) {
            self::CONTEXT_WORD => $word->isEmpty() ? null : $word->representative(),
            self::CONTEXT_NEWLINE => 0x0A,
            self::CONTEXT_OTHER => $universe->subtract($word)->subtract(CharSet::single(0x0A))->representative(),
            default => null,
        };
    }

    /**
     * The items of a later attempt of an unanchored search, after a
     * character that leaves the context: "\G" holds only where the search
     * started, so it fails there. Without "\G" the paths are the ones of the
     * attempt start in the same context, with it fewer: every item is among
     * those built already. A search that looks at no character before its
     * attempt starts the same way everywhere.
     *
     * @throws ModelLimitException
     *
     * @return list<int>
     */
    public function laterStart(int $context): array
    {
        if (!$this->pnfa->looksBehindStart) {
            return $this->initials[0]['items'];
        }

        return $this->closure($this->pnfa->start, $context, false)[0];
    }

    /**
     * The items of an attempt that starts a search of its own after a
     * character that leaves the context, as each call of PHP's loop over
     * every match does: "\G" holds there. A search that looks at no
     * character before its attempt starts the same way everywhere.
     *
     * @return list<int>
     */
    public function searchStart(int $context): array
    {
        foreach ($this->initials as $initial) {
            if ($context === $initial['context']) {
                return $initial['items'];
            }
        }

        return $this->initials[0]['items'];
    }

    /**
     * Where the pattern writes the character the item reads.
     */
    public function offsetOf(int $item): int
    {
        return $this->pnfa->offsets[$this->states[$item]] ?? 0;
    }

    /**
     * From which byte to which the pattern writes the one character the item
     * reads, its quantifier left out.
     *
     * @return array{int, int}|null
     */
    public function placeOf(int $item): ?array
    {
        return $this->pnfa->places[$this->states[$item]] ?? null;
    }

    /**
     * Whether a final item succeeds whatever comes next: once in the items,
     * every continuation is accepted.
     */
    public function isUnconditional(int $item): bool
    {
        return $this->isFinal($item) && null === $this->peeks[$item] && $this->ends[$item];
    }

    /**
     * Whether, once the engine reads the reading item, it succeeds before it
     * reads another character or gives this one back: a success whatever
     * comes next follows it through no atomic body kept with every way
     * through it, but one the engine can fail neither in nor after
     * (succeedsFrom()), and past no lookaround, or past the one lookaround
     * every way on from the item crosses, which either fails at once or
     * lets the success hold. The model leaves that success undecided when
     * the item lies after a lookaround, which may have failed; but then the
     * engine never reads the item. "(?:[^b]|b(?!c)|a)*" reads an "a" after
     * "b" and its lookahead in two ways, and the success after the loop
     * holds after each: failing inside a loop that nothing after it can make
     * fail, a lookaround only ends the loop earlier.
     */
    public function succeedsOnceRead(int $item): bool
    {
        return $this->sureSuccesses[$item];
    }

    /**
     * Whether the item reads inside an atomic body kept with every way
     * through it.
     */
    public function isApproximated(int $item): bool
    {
        return isset($this->pnfa->approximated[$this->states[$item]]);
    }

    public function isFinal(int $item): bool
    {
        return !isset($this->masks[$item]);
    }

    public function count(): int
    {
        return \count($this->states);
    }

    public function classCount(): int
    {
        return \count($this->representatives);
    }

    /**
     * The class a character falls in.
     */
    public function classOf(int $codePoint): int
    {
        foreach ($this->classSets as $class => $set) {
            if ($set->contains($codePoint)) {
                return $class;
            }
        }

        return 0;
    }

    /**
     * The character each class stands for in a witness.
     *
     * @param list<int> $classes
     *
     * @return list<int>
     */
    public function charactersOf(array $classes): array
    {
        $characters = [];
        foreach ($classes as $class) {
            $characters[] = $this->representatives[$class];
        }

        return $characters;
    }

    /**
     * Whether a reading item reads the class.
     */
    public function reads(int $item, int $class): bool
    {
        return self::has($this->masks[$item], $class);
    }

    /**
     * The classes a reading item reads, each a key.
     *
     * @return array<int, true>
     */
    public function classesOf(int $item): array
    {
        if (!isset($this->read[$item])) {
            $this->read[$item] = [];
            for ($class = 0; $class < $this->classCount(); $class++) {
                if ($this->reads($item, $class)) {
                    $this->read[$item][$class] = true;
                }
            }
        }

        return $this->read[$item];
    }

    /**
     * Whether a final item succeeds before the symbol: a class, or the end.
     */
    public function accepts(int $item, int $symbol): bool
    {
        if (self::END === $symbol) {
            return $this->ends[$item];
        }

        $peek = $this->peeks[$item];

        return null === $peek || self::has($peek, $symbol);
    }

    /**
     * The items after the ordered list reads the class, in priority order,
     * each once; a final item that succeeds cuts the ones after it.
     *
     * @param list<int> $items
     *
     * @return list<int>
     */
    public function stepOrdered(array $items, int $class): array
    {
        $next = [];
        foreach ($items as $item) {
            $this->budget->step();
            if ($this->isFinal($item)) {
                if ($this->accepts($item, $class)) {
                    break;
                }

                continue;
            }

            if (!self::has($this->masks[$item], $class)) {
                continue;
            }

            foreach ($this->successors[$item] as $successor) {
                $next[$successor] = true;
            }
        }

        return array_keys($next);
    }

    /**
     * The items after the set reads the class, or null when one of its
     * final items succeeds before it.
     *
     * @param array<int, true> $items
     *
     * @return array<int, true>|null
     */
    public function stepSet(array $items, int $class): ?array
    {
        $next = [];
        foreach ($items as $item => $_) {
            $this->budget->step();
            if ($this->isFinal($item)) {
                if ($this->accepts($item, $class)) {
                    return null;
                }

                continue;
            }

            if (!self::has($this->masks[$item], $class)) {
                continue;
            }

            foreach ($this->successors[$item] as $successor) {
                $next[$successor] = true;
            }
        }

        ksort($next);

        return $next;
    }

    /**
     * The items after the set reads the class on paths the model reads as
     * the engine does, or null when one of its final items succeeds before
     * it: no path takes a further round of a bounded repeat read as
     * unbounded, which may be past its bound, nor goes through an atomic body
     * kept with every way through it, which may not be the way the engine
     * commits to. Both widen what succeeds.
     *
     * @param array<int, true> $items
     *
     * @return array<int, true>|null
     */
    public function stepExactly(array $items, int $class): ?array
    {
        $next = [];
        foreach ($items as $item => $_) {
            $this->budget->step();
            if ($this->isFinal($item)) {
                if ($this->accepts($item, $class)) {
                    return null;
                }

                continue;
            }

            if (!self::has($this->masks[$item], $class)) {
                continue;
            }

            $next += $this->exactSuccessors($item);
        }

        ksort($next);

        return $next;
    }

    /**
     * The items after the item on paths the model reads as the engine does.
     *
     * @return array<int, true>
     */
    public function exactSuccessors(int $item): array
    {
        $next = [];
        foreach ($this->successors[$item] as $index => $successor) {
            if (0 === ($this->edges[$item][$index] & self::EDGE_WIDENED)) {
                $next[$successor] = true;
            }
        }

        return $next;
    }

    /**
     * Whether the items may succeed at the end of the subject on the
     * engine: they do, or one of them is a success through an undecided
     * check, such as a lookahead, which the model does not count.
     *
     * @param array<int, true> $items
     */
    public function mayAcceptAtEnd(array $items): bool
    {
        return $this->holdsUndecided($items) || $this->acceptsAtEnd($items);
    }

    /**
     * Whether the item is a success through an undecided check: the engine
     * may succeed there, or not.
     */
    public function isUndecided(int $item): bool
    {
        return isset($this->undecidedFinals[$item]);
    }

    /**
     * Those of the items that are a success one lookaround alone decides
     * where they stand: where one attempt fails there, so does any other.
     *
     * @param array<int, true> $items
     *
     * @return array<int, true>
     */
    public function checkedOf(array $items): array
    {
        return array_intersect_key($items, $this->checkedFinals);
    }

    /**
     * Whether one of the items is a success through an undecided check.
     *
     * @param array<int, true> $items
     */
    public function holdsUndecided(array $items): bool
    {
        foreach ($items as $item => $_) {
            if (isset($this->undecidedFinals[$item])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The context an attempt starts in after the character: a word
     * character, a newline, another one; read only when the search looks at
     * the character before.
     */
    public function contextAfter(int $codePoint): int
    {
        if (null !== $this->pnfa->wordSet && $this->pnfa->wordSet->contains($codePoint)) {
            return self::CONTEXT_WORD;
        }

        if ($this->pnfa->hasLineStart && 0x0A === $codePoint) {
            return self::CONTEXT_NEWLINE;
        }

        return self::CONTEXT_OTHER;
    }

    /**
     * @param array<int, true> $items
     */
    public function acceptsAtEnd(array $items): bool
    {
        foreach ($items as $item => $_) {
            if ($this->isFinal($item) && $this->ends[$item]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reading items the word leads to from the items, on the paths the
     * engine takes for sure unless told otherwise: none past a lookaround,
     * which may fail, nor through an atomic body kept with every way
     * through it, where the engine takes the first.
     *
     * @param array<int, true> $items
     * @param list<int>        $word    classes
     * @param int              $avoided what no path goes through (EDGE_*)
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>
     */
    public function follow(array $items, array $word, int $avoided = self::EDGE_LOOKAROUND | self::EDGE_ATOMIC): array
    {
        foreach ($word as $class) {
            $next = [];
            foreach ($items as $item => $_) {
                $this->budget->step();
                if ($this->isFinal($item) || !self::has($this->masks[$item], $class)) {
                    continue;
                }

                foreach ($this->successors[$item] as $index => $successor) {
                    if (0 === ($this->edges[$item][$index] & $avoided)) {
                        $next[$successor] = true;
                    }
                }
            }

            $items = $next;
        }

        ksort($items);

        return $items;
    }

    /**
     * The shortest input, as classes, after which no item of the set reaches
     * success, the end of the subject included; one character at least when
     * asked.
     *
     * @param array<int, true> $items
     *
     * @throws ModelLimitException
     *
     * @return list<int>|null
     */
    public function rejectingSuffix(array $items, bool $nonEmpty = false): ?array
    {
        $origin = self::key($items);
        if (isset($this->suffixes[$origin]) && (!$nonEmpty || false === $this->suffixes[$origin])) {
            return false === $this->suffixes[$origin] ? null : $this->suffixes[$origin];
        }

        $classes = $this->classCount();
        $queue = [[$items, []]];
        $seen = [$origin => true];

        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            [$current, $suffix] = $queue[$head];
            if ((!$nonEmpty || [] !== $suffix) && !$this->acceptsAtEnd($current)) {
                if ($nonEmpty) {
                    return $suffix;
                }

                return $this->suffixes[$origin] = $suffix;
            }

            for ($class = 0; $class < $classes; $class++) {
                $next = $this->stepSet($current, $class);
                if (null === $next) {
                    continue;
                }

                $key = self::key($next);
                if (isset($seen[$key])) {
                    continue;
                }

                // Known to reject nothing: neither does anything after it.
                if (false === ($this->suffixes[$key] ?? null)) {
                    continue;
                }

                $seen[$key] = true;
                $queue[] = [$next, [...$suffix, $class]];
            }
        }

        // Every set met rejects nothing either: all it reaches was searched.
        // The first one may still reject at once when a character was asked.
        foreach ($seen as $key => $_) {
            if (!$nonEmpty || $key !== $origin) {
                $this->suffixes[$key] = false;
            }
        }

        return null;
    }

    /**
     * The set, as a key.
     *
     * @param array<int, true> $items
     */
    public static function key(array $items): string
    {
        return implode(',', array_keys($items));
    }

    public static function has(string $mask, int $class): bool
    {
        return 0 !== (\ord($mask[$class >> 3]) & (1 << ($class & 7)));
    }

    public static function isEmpty(string $mask): bool
    {
        return \strlen($mask) === strspn($mask, "\0");
    }

    /**
     * The first class of the mask, the one whose representative is tried
     * first; -1 when the mask is empty.
     */
    public static function first(string $mask): int
    {
        $byte = strspn($mask, "\0");
        if ($byte === \strlen($mask)) {
            return -1;
        }

        $bits = \ord($mask[$byte]);
        $bit = 0;
        while (0 === ($bits & (1 << $bit))) {
            $bit++;
        }

        return $byte * 8 + $bit;
    }

    /**
     * Cuts the alphabet into the classes no label and no constraint tells
     * apart, orders them by their representative, and writes every label
     * as the bitmask of its classes.
     */
    private function partition(): void
    {
        $universe = CharSet::universe($this->pnfa->unicode);
        $sets = [$universe->key() => $universe];
        $keyOf = [];
        foreach ([...$this->labels, ...$this->peekSets] as $set) {
            if (null !== $set && !isset($keyOf[spl_object_id($set)])) {
                $key = $set->key();
                $keyOf[spl_object_id($set)] = $key;
                $sets[$key] ??= $set;
            }
        }

        $bounds = [];
        foreach ($sets as $set) {
            foreach ($set->ranges as [$from, $to]) {
                $bounds[$from] = true;
                $bounds[$to + 1] = true;
            }
        }

        $points = array_keys($bounds);
        sort($points);
        $position = array_flip($points);

        // The sets each elementary interval lies in.
        $signatures = array_fill(0, \count($points), '');
        $keys = array_keys($sets);
        foreach ($keys as $index => $key) {
            foreach ($sets[$key]->ranges as [$from, $to]) {
                // The partition costs what it writes: one mark per interval.
                $this->budget->step(1 + $position[$to + 1] - $position[$from]);
                for ($interval = $position[$from]; $interval < $position[$to + 1]; $interval++) {
                    $signatures[$interval] .= $index.',';
                }
            }
        }

        $groups = [];
        foreach ($signatures as $interval => $signature) {
            // Outside the universe: the surrogates, and past the last character.
            if (!str_starts_with($signature, '0,')) {
                continue;
            }

            $groups[$signature][] = [$points[$interval], $points[$interval + 1] - 1];
        }

        $classes = [];
        foreach ($groups as $signature => $ranges) {
            $set = CharSet::fromSorted($ranges);
            $representative = (int) $set->representative();
            $classes[] = [CharSet::preference($representative), $representative, (string) $signature, $set];
        }

        usort($classes, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $length = max(1, (int) ceil(\count($classes) / 8));
        $bytes = array_fill(0, \count($keys), array_fill(0, $length, 0));
        foreach ($classes as $class => [, $representative, $signature, $set]) {
            $this->representatives[] = $representative;
            $this->classSets[] = $set;
            foreach (explode(',', rtrim($signature, ',')) as $index) {
                $bytes[(int) $index][$class >> 3] |= 1 << ($class & 7);
            }
        }

        $masks = [];
        foreach ($keys as $index => $key) {
            $masks[$key] = implode('', array_map(\chr(...), $bytes[$index]));
        }

        foreach ($this->labels as $item => $label) {
            $this->masks[$item] = $masks[$keyOf[spl_object_id($label)]];
        }

        foreach ($this->peekSets as $item => $peek) {
            $this->peeks[$item] = null === $peek ? null : $masks[$keyOf[spl_object_id($peek)]];
        }
    }

    /**
     * The epsilon closure of a state: the items it reaches, in priority
     * order, a state reached by two paths listed twice, and the sub-searches
     * it passes. A path keeps the context of the character read last, to
     * decide "^", "\A", "^" under /m and "\b", and whether it went through
     * a lookaround, whose constraint the model does not keep: a success after
     * one is not counted. Returned: the items, the sub-searches met, what
     * each item's path went through, how many paths reach each item more
     * than two reach, how many paths end before any item, how many go
     * through each sub-search's mark, whether a success is sure once the
     * path got here (succeedsOnceRead()), and the outermost loop each item's
     * path went back into, where it went back into one.
     *
     * @return array{list<int>, list<int>, list<int>, array<int, int>, int, array<int, int>, bool, array<int, int>}
     */
    private function closure(int $state, int $context, bool $uncertain, bool $attemptStart = false): array
    {
        $cacheKey = 'c'.$state.'|'.$context.($uncertain ? 'u' : '').($attemptStart ? 's' : '');
        if (isset($this->closures[$cacheKey])) {
            return $this->closures[$cacheKey];
        }

        $pnfa = $this->pnfa;
        $entries = [];
        $through = [];
        $seen = [];
        $folded = [];
        $dead = 0;
        $marks = [];
        $passes = [];
        // Whether a success whatever comes next is reached, one past no
        // lookaround, and whether every path to a character crosses one.
        $succeeds = false;
        $bare = false;
        $crossed = true;
        // The outermost loop the path to each entry went back into, by the
        // entry's index, where there is one.
        $outers = [];
        // Each frame: the state, the constraint on the next character, whether
        // the end may come next, the loops this path entered, whether it went
        // through an undecided check, or which lookaround where it crossed
        // that one alone, here, what it went through (EDGE_*), and the
        // outermost loop it went back into, -1 for none.
        $stack = [[$state, null, true, [], $uncertain, 0, -1]];
        while ([] !== $stack) {
            /** @var array{int, CharSet|null, bool, array<int, true>, bool|int, int, int} $frame */
            $frame = array_pop($stack);
            [$current, $peek, $end, $entered, $undecided, $edge, $outer] = $frame;
            // A frame costs what it carries: the loops it remembers.
            $this->budget->step(1 + \count($entered));
            // An atomic body kept with every way through it widens the path,
            // unless the engine, which gets here whatever comes next, cannot
            // miss the success from here on.
            if (isset($pnfa->keptWhole[$current])) {
                $edge |= null === $peek && $end && $this->succeedsFrom($current) ? self::EDGE_ATOMIC : self::EDGE_ATOMIC | self::EDGE_WIDENED;
            }

            switch ($pnfa->kinds[$current]) {
                case Pnfa::EPSILON:
                    $targets = $pnfa->targets[$current];
                    // The end of a lookaround read in place: its body leads nowhere.
                    if ([] === $targets) {
                        $dead++;
                    }

                    for ($index = \count($targets) - 1; $index >= 0; $index--) {
                        $stack[] = [$targets[$index], $peek, $end, $entered, $undecided, $edge, $outer];
                    }

                    break;

                case Pnfa::CHAR:
                    $label = $this->setOf($current, $peek);
                    $parts = $this->byContext($label);
                    if ([] === $parts) {
                        $dead++;
                    } else {
                        $crossed = $crossed && 0 !== ($edge & self::EDGE_LOOKAROUND);
                    }

                    foreach ($parts as [$part, $left]) {
                        $item = $this->item($current, $part, null, false, null === $peek && !$this->splitsContext, $left, $undecided);
                        $seen[$item] = ($seen[$item] ?? 0) + 1;
                        if ($seen[$item] <= 2) {
                            if (-1 !== $outer) {
                                $outers[\count($entries)] = $outer;
                            }

                            $entries[] = $item;
                            $through[] = $edge;
                        } else {
                            $folded[$item] = $seen[$item];
                        }
                    }

                    break;

                case Pnfa::PEEK:
                case Pnfa::BOUNDARY:
                    [$narrowed, $allowsEnd] = Pnfa::PEEK === $pnfa->kinds[$current]
                        ? [$this->setOf($current, $peek), $pnfa->ends[$current]]
                        : $this->boundary($pnfa->negated[$current], self::CONTEXT_WORD === $context, $peek);
                    $endAllowed = $end && $allowsEnd;
                    if (!$narrowed->isEmpty() || $endAllowed) {
                        $stack[] = [$pnfa->next[$current], $narrowed, $endAllowed, $entered, $undecided, $edge, $outer];
                    } else {
                        $dead++;
                    }

                    break;

                case Pnfa::CONTINUATION:
                    // "\G" holds where an attempt starts: the call's offset or
                    // PHP's retry offset, after any character.
                    if ($attemptStart) {
                        $stack[] = [$pnfa->next[$current], $peek, $end, $entered, $undecided, $edge, $outer];
                    } else {
                        $dead++;
                    }

                    break;

                case Pnfa::START:
                    if (self::CONTEXT_START === $context) {
                        $stack[] = [$pnfa->next[$current], $peek, $end, $entered, $undecided, $edge, $outer];
                    } else {
                        $dead++;
                    }

                    break;

                case Pnfa::LINE_START:
                    // "^" holds at the subject's start, and after a newline a
                    // character follows: never at the end of the subject.
                    if (self::CONTEXT_START === $context) {
                        $stack[] = [$pnfa->next[$current], $peek, $end, $entered, $undecided, $edge, $outer];
                    } elseif (self::CONTEXT_NEWLINE === $context) {
                        $stack[] = [$pnfa->next[$current], $peek, false, $entered, $undecided, $edge, $outer];
                    } else {
                        $dead++;
                    }

                    break;

                case Pnfa::ENTER:
                    // A second round of a bounded repeat read as unbounded,
                    // once the path went back into one, may be past its bound.
                    $loop = $pnfa->loops[$current];
                    if (isset($pnfa->abstractedLoops[$loop]) && 0 !== ($edge & self::EDGE_ABSTRACTED)) {
                        $edge |= self::EDGE_WIDENED;
                    }

                    $entered[$loop] = true;
                    $stack[] = [$pnfa->next[$current], $peek, $end, $entered, $undecided, $edge, $outer];

                    break;

                case Pnfa::LEAVE:
                    $loop = $pnfa->loops[$current];
                    if (isset($entered[$loop])) {
                        $stack[] = [$pnfa->exits[$current], $peek, $end, $entered, $undecided, $edge, $outer];

                        break;
                    }

                    $back = isset($pnfa->abstractedLoops[$loop]) ? self::EDGE_ABSTRACTED : self::EDGE_LOOP;
                    // A loop holding another is numbered before it.
                    $stack[] = [$pnfa->next[$current], $peek, $end, $entered, $undecided, $edge | $back, -1 === $outer ? $loop : min($outer, $loop)];

                    break;

                case Pnfa::MARK:
                    // A lookaround: its constraint is not kept, so the paths
                    // after it may fail, unless it is taken to hold. Its body
                    // starts in this context.
                    $marks[$pnfa->marks[$current]] = true;
                    $passes[$pnfa->marks[$current]] = ($passes[$pnfa->marks[$current]] ?? 0) + 1;
                    $this->markContexts[$pnfa->marks[$current]][$context] = true;
                    $mark = $pnfa->marks[$current];
                    $check = match (true) {
                        \in_array($mark, $this->held, true) => $undecided,
                        // One lookaround told apart from the others.
                        false === $undecided && $mark < -1 => $mark,
                        default => true,
                    };
                    $stack[] = [$pnfa->next[$current], $peek, $end, $entered, $check, $edge | self::EDGE_LOOKAROUND, $outer];

                    break;

                case Pnfa::KEEP:
                    $stack[] = [$pnfa->next[$current], $peek, $end, $entered, $undecided, $edge | self::EDGE_KEEP, $outer];

                    break;

                default:
                    // Right after "\K" the match is empty: under "(*NOTEMPTY)",
                    // the one option the search holds "\K" under, the engine
                    // refuses that success and backtracks.
                    if (0 !== ($edge & self::EDGE_KEEP)) {
                        $dead++;

                        break;
                    }

                    if (null === $peek && $end && 0 === ($edge & self::EDGE_WIDENED)) {
                        $succeeds = true;
                        $bare = $bare || 0 === ($edge & self::EDGE_LOOKAROUND);
                    }

                    // What the lookaround alone decides, here, whatever the
                    // next character or the rounds of a repeat.
                    $alone = \is_int($undecided) && null === $peek && $end && 0 === ($edge & self::EDGE_WIDENED);
                    $item = $this->item($current, null, $peek, $end, false, self::CONTEXT_OTHER, $alone ? $undecided : false !== $undecided);
                    $seen[$item] = ($seen[$item] ?? 0) + 1;
                    if ($seen[$item] <= 2) {
                        if (-1 !== $outer) {
                            $outers[\count($entries)] = $outer;
                        }

                        $entries[] = $item;
                        $through[] = $edge;
                    } else {
                        $folded[$item] = $seen[$item];
                    }
            }
        }

        // A success sure once the path got here, whatever lookaround it
        // crossed before; or behind the one lookaround every path to a
        // character crosses, which fails before anything else is read, or
        // lets the success hold: a success the next character refuses, on a
        // path that crosses no lookaround, ends that path at once.
        $sure = $bare || ($succeeds && $crossed && 1 === \count($marks));

        return $this->closures[$cacheKey] = [$entries, array_keys($marks), $through, $folded, $dead, $passes, $sure, $outers];
    }

    /**
     * Whether the engine, once at the state, succeeds whatever comes next:
     * a path from the state to the success reads nothing and asks nothing.
     * Such a path may cross an atomic body kept with every way through it:
     * one way through the body then reads nothing, so the body matches
     * wherever the engine tries it, and whichever way the engine commits
     * to, it leaves the body by the one state after it, which the path goes
     * on from. "/^(?:a|a)+(?>y|)/" matches on its first path. The engine gets
     * to such a body whatever it reads before, a repeat PCRE2 makes
     * possessive before it included: no success rests on a character given
     * back. None is sure in a pattern that holds "\K" under "(*NOTEMPTY)":
     * committed to the way through a body that crosses it, the engine
     * refuses the empty match it may leave, and has no other way to try.
     */
    private function succeedsFrom(int $state): bool
    {
        if (isset($this->successes[$state])) {
            return $this->successes[$state];
        }

        $pnfa = $this->pnfa;
        $seen = [$state => true];
        $queue = $this->keeps ? [] : [$state];
        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            $current = $queue[$head];
            if (Pnfa::FINAL === $pnfa->kinds[$current]) {
                return $this->successes[$state] = true;
            }

            $moves = match ($pnfa->kinds[$current]) {
                Pnfa::EPSILON => $pnfa->targets[$current],
                // Into a round of a loop, or out of one back to its head,
                // which may leave it.
                Pnfa::ENTER, Pnfa::LEAVE => [$pnfa->next[$current]],
                // Any other state reads or asks something: the path ends
                // there.
                default => [],
            };
            foreach ($moves as $next) {
                if (!isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return $this->successes[$state] = false;
    }

    /**
     * The label cut by the context its characters leave, when the search
     * looks at the character before: word characters, the newline, others.
     *
     * @param CharSet $label one of the sets the paths meet (known())
     *
     * @return list<array{CharSet, int}>
     */
    private function byContext(CharSet $label): array
    {
        if ($label->isEmpty()) {
            return [];
        }

        if (!$this->splitsContext) {
            return [[$label, self::CONTEXT_OTHER]];
        }

        $id = spl_object_id($label);
        if (isset($this->cutSets[$id])) {
            return $this->cutSets[$id];
        }

        $parts = [];
        $rest = $label;
        if (null !== $this->pnfa->wordSet) {
            $word = $rest->intersect($this->pnfa->wordSet);
            if (!$word->isEmpty()) {
                $parts[] = [$this->known($word), self::CONTEXT_WORD];
            }

            $rest = $rest->subtract($this->pnfa->wordSet);
        }

        if ($this->pnfa->hasLineStart) {
            $newline = $rest->intersect(CharSet::single(0x0A));
            if (!$newline->isEmpty()) {
                $parts[] = [$this->known($newline), self::CONTEXT_NEWLINE];
            }

            $rest = $rest->subtract(CharSet::single(0x0A));
        }

        if (!$rest->isEmpty()) {
            $parts[] = [$this->known($rest), self::CONTEXT_OTHER];
        }

        return $this->cutSets[$id] = $parts;
    }

    /**
     * What "\b" (or "\B") asks of the next character, after a word
     * character or not, with what the path asks of it already: the
     * characters allowed, and whether the end is.
     *
     * @return array{CharSet, bool}
     */
    private function boundary(bool $negated, bool $afterWord, ?CharSet $peek): array
    {
        // "\b" holds where the word class changes; the end is not a word character.
        $asksOther = $afterWord !== $negated;
        // No state has these numbers: the two sets a boundary asks for.
        $index = $asksOther ? -1 : -2;
        if (!isset($this->stateSets[$index])) {
            $word = $this->pnfa->wordSet ?? CharSet::empty();
            $this->stateSets[$index] = $this->known($asksOther ? CharSet::universe($this->pnfa->unicode)->subtract($word) : $word);
        }

        return [$this->setOf($index, $peek), $asksOther];
    }

    /**
     * What a state reads or asks for, with what the path asks of the next
     * character already.
     *
     * @param CharSet|null $peek one of the sets the paths meet (known())
     */
    private function setOf(int $state, ?CharSet $peek): CharSet
    {
        $set = $this->stateSets[$state] ??= $this->known($this->pnfa->sets[$state]);

        return null === $peek ? $set : $this->sharedSets[spl_object_id($set)][spl_object_id($peek)] ??= $this->known($set->intersect($peek));
    }

    /**
     * The set the paths meet that holds the same characters: the first of
     * them, kept, so that its object stands for what it holds.
     */
    private function known(CharSet $set): CharSet
    {
        $key = $set->key();
        $known = $this->sets[$key] ??= $set;
        $this->setKeys[spl_object_id($known)] = $key;

        return $known;
    }

    /**
     * @param CharSet|null $label     one of the sets the paths meet (known())
     * @param CharSet|null $peek      the same
     * @param bool|int     $undecided whether the path went through an undecided check; the mark of the lookaround that
     *                                alone decides a success here, where one does
     */
    private function item(int $state, ?CharSet $label, ?CharSet $peek, bool $end, bool $whole, int $context, bool|int $undecided): int
    {
        $uncertain = false !== $undecided;
        $undecidedFinal = null === $label && $uncertain;
        if ($undecidedFinal) {
            // A success through an undecided check is not counted.
            $peek = CharSet::empty();
            $end = false;
        }

        $tail = $context.($uncertain ? 'u' : '');
        $key = match (true) {
            $whole => 'S'.$state.'|'.$tail,
            null !== $label => $state.'|'.$this->setKeys[spl_object_id($label)].'|'.$tail,
            $undecidedFinal => 'U'.(\is_int($undecided) ? $undecided : ''),
            default => 'F|'.(null === $peek ? '*' : $this->setKeys[spl_object_id($peek)]).'|'.($end ? '1' : '0'),
        };

        if (isset($this->ids[$key])) {
            return $this->ids[$key];
        }

        $this->budget->step();
        $item = \count($this->states);
        $this->ids[$key] = $item;
        $this->states[] = $state;
        if (null !== $label) {
            $this->labels[$item] = $label;
            $this->contexts[$item] = $context;
            $this->uncertain[$item] = $uncertain;
        } else {
            $this->peekSets[$item] = $peek;
            $this->ends[$item] = $end;
            if ($undecidedFinal) {
                $this->undecidedFinals[$item] = true;
                if (\is_int($undecided)) {
                    $this->checkedFinals[$item] = true;
                }
            }
        }

        return $item;
    }
}
