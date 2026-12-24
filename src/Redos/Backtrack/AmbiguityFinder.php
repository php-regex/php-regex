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

use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosComplexity;

/**
 * Finds the worst ambiguity of one search that a witness can trigger:
 * exponential first, then the longest polynomial chain.
 *
 * An ambiguity is set aside only when it is disproved: every way around it
 * reads a character after which success is certain, or no continuation of
 * it is ever rejected. One found and neither witnessed nor disproved is
 * reported as such: the verdict is then no proof.
 *
 * @internal
 *
 * @phpstan-type Witness array{before: int, prefix: list<int>, pump: list<int>, suffix: list<int>, alternatives: list<list<int>>, published: list<int>, withoutMatches: bool}
 * @phpstan-type Verdict array{complexity: RedosComplexity, degree: int|null, before: int, prefix: list<int>, pump: list<int>, suffix: list<int>, alternatives: list<list<int>>, published: list<int>, withoutMatches: bool, approximated: bool, abstracted: bool, unwitnessed: int|null, offset: int, state: int, abandoned: int|null, loop: array{int, int}|null}
 */
final class AmbiguityFinder
{
    /**
     * The most paths one attempt may try at once on one input, the ways an
     * acyclic stretch reads it multiplied along the attempt: a margin under
     * the default backtrack limit of 1,000,000. A run abandoned inside a
     * loop is held to it too.
     */
    public const MAX_ACYCLIC_AMBIGUITY = 1024;

    /**
     * The most pumps and prefixes a witness search tries for one ambiguity.
     */
    private const MAX_PUMPS = 8;

    private const MAX_PREFIXES = 8;

    /**
     * The most links between two loops a witness is looked for on.
     */
    private const MAX_LINKS = 8;

    /**
     * The most pairs of states of one loop read in two ways a link is
     * looked for between.
     */
    private const MAX_PAIRS = 4_096;

    /**
     * The most words of lookaheads the suffixes are tried after, where the
     * attempt never gets to the loop on them.
     */
    private const MAX_WORDS = 8;

    /**
     * The most continuations a witness through a lookaround is tried with,
     * and the most sets searched for them.
     */
    private const MAX_CONTINUATIONS = 8;

    private const MAX_CONTINUATION_SETS = 64;

    /**
     * The sets of items looked at for what to write before a literal PCRE2
     * requires, so that the attempt still fails.
     */
    private const MAX_SETS_BEFORE_A_LITERAL = 128;

    /**
     * The most witnesses of pumps through a lookaround the engine is asked
     * to pay the cost of, in one search: about 3 ms each where it pays
     * none.
     */
    private const MAX_ENGINE_WITNESSES = 4;

    /**
     * The most sets of items read to bound the runs abandoned inside one
     * loop: the reading stays cheap, and past it no bound is proven.
     */
    private const MAX_ABANDONED_RUN_SETS = 64;

    /**
     * The most steps the reading of a whole attempt on one input may take
     * (readWhole()), on a budget of its own, which takes nothing from the
     * proof: past them the attempt stays as the stretches count it. Sixteen
     * for each path of the margin; the semver.org pattern takes 375.
     */
    private const MAX_WHOLE_READ_STEPS = 16_384;

    /**
     * The slots of what an attempt tries at once, besides the classes: what
     * stands in every class, and what stands at the attempt start, before
     * any character.
     */
    private const SLOT_ANY = -1;

    private const SLOT_START = -2;

    /**
     * @var array<int, bool> whether every run abandoned inside a strongly
     *                       connected component is short, by its first item
     */
    private array $boundedRuns = [];

    /**
     * @var array<int, true> the items of the components whose abandoned runs
     *                       are short
     */
    private array $shortRuns = [];

    /**
     * @var array<int, int> the cyclic component of each reading item in one
     */
    private array $component = [];

    /**
     * @var list<list<int>> the components with a cycle, their items ascending,
     *                      from the start of the pattern
     */
    private array $cyclic = [];

    /**
     * @var array<string, list<int>|false> the rejecting suffix found from a set
     *                                     of items, false when there is none
     */
    private array $suffixes = [];

    /**
     * @var list<list<int>>
     */
    private array $literals = [];

    /**
     * The engine, asked about a witness through a lookaround; null when the
     * search holds none, or no pattern is given.
     */
    private ?WitnessCheck $check = null;

    /**
     * @var list<list<int>> what a lookbehind at the attempt start asks to
     *                      read before it, tried before the prefix
     */
    private array $leads = [];

    /**
     * @var list<list<int>> what a lookahead asks to read after it, tried
     *                      after a success the model leaves undecided
     */
    private array $ahead = [];

    /**
     * @var list<list<int>> what the body of a negative lookahead reads, tried
     *                      after a suffix on which the engine still matches
     */
    private array $refuting = [];

    /**
     * Whether the engine said, of a suffix on which the witness tried would
     * stand otherwise, that the attempt never gets to the item the run
     * starts at (checked()).
     */
    private bool $astray = false;

    /**
     * @var array<int, int> an item of each ambiguity left without witness,
     *                      by its offset in the pattern
     */
    private array $unwitnessedItems = [];

    /**
     * @var array<int, true>|null the components whose links alone are
     *                            searched, when set
     */
    private ?array $onlyWithin = null;

    /**
     * @var list<list<int>>|null every strongly connected component of the
     *                           reading items, once computed
     */
    private ?array $fullComponents = null;

    /**
     * @var array<string, array<int, true>> the items reading a class of each
     *                                      shared alphabet
     */
    private array $usable = [];

    /**
     * @var array<string, bool> whether each component asked about has a state
     *                          with two paths back to itself on one word
     */
    private array $splitting = [];

    /**
     * @var array<int, string> the classes the items of each cyclic component read
     */
    private array $alphabets = [];

    /**
     * What checkWays() read, to count again sharper (sharpen()): the paths
     * that reach the search, the most routes round each loop, the stretches
     * from each attempt start and out of each item of a loop, and the items
     * of every loop; with what each stretch tries, as sharp as counted yet.
     *
     * @var array{int, array<int, int>, list<array{array<int, int>, int, array<int, int>, list<int>, array<int, true>|null}>, array<int, list<array{array<int, int>, int, array<int, int>, list<int>, array<int, true>|null}>>, array<int, int>}|null
     */
    private ?array $stretches = null;

    /**
     * @var array{list<array{array<int, int>, array<int, array<int, array<int, int>>>}>, array<int, list<array{array<int, int>, array<int, array<int, array<int, int>>>}>>}|null
     */
    private ?array $counts = null;

    /**
     * How the stretches are counted yet: whatever they read (0), one way at
     * most (1), on one input (2).
     */
    private int $sharpness = 0;

    /**
     * @var array{array<int, int>, array<int, int>, array<int, array<int, int>>} the leaves and the nodes under each acyclic item, and the routes from it to each item of a loop and through each mark
     */
    private array $whateverPaths = [[], [], []];

    /**
     * Whether the paths one attempt tries at once were counted, and whether
     * they go past the margin: then no attempt is proven linear.
     */
    private bool $counted = false;

    private bool $beyond = false;

    /**
     * @var array<int, list<int>> the classes each reading item reads, once
     *                            read
     */
    private array $entries = [];

    /**
     * @var array<int, array<int, int>> the epsilon paths from each reading
     *                                  item to each item after it, once read
     */
    private array $routesFrom = [];

    /**
     * @var array<int, array<int, int>> the routes from each reading item
     *                                  through each mark, once read
     */
    private array $marksFrom = [];

    /**
     * @var array<int, bool> whether reaching each item is a success the
     *                       engine stops at, once read
     */
    private array $successes = [];

    private readonly int $size;

    /**
     * Whether the search holds a bounded repeat read as unbounded or an
     * atomic body kept with every way through it: then a success it reads
     * may not be the engine's.
     */
    private readonly bool $widens;

    /**
     * @param array<int, true> $jumps where the repeats PCRE2 moves to the end of the subject in one
     *                                step read, by offset (SearchCostProver::jumpsOf()): such a run is
     *                                read at once and gives nothing back, so no loop before it reads it
     *                                again character by character (jumpsToTheEnd())
     */
    public function __construct(
        public readonly ItemAutomaton $automaton,
        private readonly Budget $budget,
        public readonly array $jumps = []
    ) {
        $this->size = $automaton->count();
        $this->widens = [] !== $automaton->pnfa->abstractedLoops || [] !== $automaton->pnfa->keptWhole;
    }

    /**
     * Whether the search reads some input in two ways at all, witness or
     * not.
     */
    public function isAmbiguous(): bool
    {
        $this->components(false);
        foreach ($this->cyclic as $members) {
            if ($this->exponentialCandidates($members)->valid()) {
                return true;
            }
        }

        return [] !== $this->links(false);
    }

    /**
     * Where the first lookaround read in place stands whose loop a loop
     * outside it links to, on one word, both loops the pattern's own: the
     * body reads that word again from each position the outer loop gives,
     * a product of the two. Null when there is none. The search is the one
     * built with its lookarounds in place; whether a run in their bodies is
     * abandoned or not, the engine reads it.
     */
    public function rereadLookaround(): ?int
    {
        $pnfa = $this->automaton->pnfa;
        $this->components(false);
        $found = null;
        foreach ($this->links(false) as $from => $targets) {
            $outside = $this->lookaroundOf($from);
            foreach ($targets as $to => $_) {
                $inside = $this->lookaroundOf($to);
                if (null === $inside || $inside === $outside || !$this->loopsOwn($from) || !$this->loopsOwn($to)) {
                    continue;
                }

                $found = min($found ?? \PHP_INT_MAX, $pnfa->lookarounds[$inside]);
            }
        }

        return $found;
    }

    /**
     * An upper bound on the steps one attempt takes, as the degree d of
     * n^d, or null when an exponential ambiguity may exist. Without a state
     * that has two distinct paths back to itself on one word, two items of a
     * strongly connected component are joined by at most one path on any
     * word (Weber and Seidl, 1991): a path crosses at most c cyclic
     * components, so an attempt follows at most n^c partial paths, the nodes
     * of a backtracking matcher's search tree. The automaton reads at least
     * what the pattern reads, so the bound holds for the pattern.
     */
    public function stepBound(): ?int
    {
        $this->components(false);
        foreach ($this->cyclic as $members) {
            if ($this->splits($members)) {
                return null;
            }
        }

        return $this->heaviestPath(static fn (int $items, bool $isCyclic): int => $isCyclic ? 1 : 0);
    }

    /**
     * The worst ambiguity: its class, the degree of a polynomial, the
     * witness as characters (prefix, pump, suffix), other suffixes that also
     * reject for the replay, the suffix to publish, whether the pump crosses
     * an over-approximated atomic body, the offset of an ambiguity left
     * without witness (then the class is that ambiguity's, not proven), and
     * the place of the loop the pump goes round; null when every attempt is
     * linear.
     *
     * When the search holds a lookaround, the model leaves it undecided: a
     * witness is then asked of the engine too, its attempt pinned where it
     * starts. It must fail there where the model leaves a success undecided,
     * and, when the way to the ambiguity crosses a lookaround, match once
     * the suffix is replaced with one the search accepts, and get to the
     * item its run starts at: the lookarounds on the way hold (checked()).
     *
     * @param list<list<int>> $literals literals every match of the search
     *                                  holds, which PCRE looks for before it
     *                                  backtracks, the likeliest first
     * @param list<list<int>> $leads    what a lookbehind at the attempt start
     *                                  asks to read before it
     * @param list<list<int>> $ahead    what a lookahead asks to read after it
     * @param list<list<int>> $refuting what the body of a negative lookahead
     *                                  reads, which makes it fail
     * @param int             $looped   the characters written in lookarounds
     *                                  that hold a loop
     * @param int             $looking  those written in every lookaround
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    public function find(array $literals = [], ?WitnessCheck $check = null, array $leads = [], array $ahead = [], array $refuting = [], int $looped = 0, int $looking = 0): ?array
    {
        $this->literals = $literals;
        $this->check = $check;
        $this->leads = $leads;
        $this->ahead = $ahead;
        $this->refuting = $refuting;
        $this->components(false);
        $this->checkAcyclicAmbiguity();
        $cyclic = $this->cyclic;
        $component = $this->component;
        $this->components(true);

        // A pump through an over-approximated atomic body, or resting only on
        // loops the model made of bounded repeats, proves nothing: it counts
        // only when no exact pump of the same class exists.
        $approximated = null;
        $unwitnessed = null;
        // The pumps that cross a lookaround the model leaves undecided, or
        // an atomic body kept with every way through it, each with its
        // labels and loop: their witnesses are candidates the engine
        // settles, asked only when no pump is witnessed exactly.
        $candidates = [];
        foreach ($this->cyclic as $members) {
            foreach ($this->exponentialCandidates($members) as [$state, $labels, $crosses, $real, $lookaround, $outer]) {
                $inexact = $crosses || !$real;
                if ($real && ($crosses || $lookaround)) {
                    $candidates[] = [$state, $labels, $outer];
                }

                if ($lookaround) {
                    $unwitnessed ??= $state;

                    continue;
                }

                if (($inexact && null !== $approximated) || $this->disproved($state)) {
                    continue;
                }

                $witness = $this->witness($state, $this->pumps($labels));
                if (null === $witness) {
                    if (!$this->abandonsShortRuns($state)) {
                        $unwitnessed ??= $state;
                    }

                    continue;
                }

                $verdict = $this->verdict(RedosComplexity::Exponential, null, $state, $witness, $inexact, $outer, !$crosses && !$real);
                if (!$inexact) {
                    return $verdict;
                }

                $approximated = $verdict;
            }
        }

        $paid = $this->paidOnTheEngine($candidates, $looped, $looking);
        if (null !== $paid) {
            return $paid;
        }

        if (null !== $approximated) {
            return $approximated;
        }

        if (null !== $unwitnessed) {
            return $this->unwitnessed(RedosComplexity::Exponential, null, $unwitnessed);
        }

        return $this->polynomials($cyclic, $component);
    }

    /**
     * The exact polynomial of the highest degree that has a witness, below
     * a worse ambiguity the last search left without one, or with one that
     * proves nothing: the attempt costs that degree or more. Null when there
     * is none.
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    public function lowerBound(): ?array
    {
        $this->components(false);
        $cyclic = $this->cyclic;
        $component = $this->component;
        $this->components(true);

        return $this->polynomials($cyclic, $component, true);
    }

    /**
     * The verdict on the other witnesses of its pump, for an engine that
     * does not pay the cost on its own: without the character every match
     * needs, PCRE2 tries nothing, and a text that holds it may be one the
     * attempt matches once it has paid, "a" x n . "!b" for "^.*?a*b", or one
     * that reads it on the way into the loop, "abb" . "c" x n for
     * "a(?:[^b]|bb|c)*b".
     *
     * @param Verdict        $verdict one of this search
     * @param list<int>|null $literal the code unit PCRE2 requires, or the first literal every match holds
     *
     * @throws ModelLimitException
     *
     * @return \Generator<int, Verdict>
     */
    public function otherWitnesses(array $verdict, ?array $literal): \Generator
    {
        $state = $verdict['state'];
        $abandoned = $verdict['abandoned'];
        $pump = array_map($this->automaton->classOf(...), $verdict['pump']);
        if (null !== $abandoned) {
            $witness = $this->witness($state, [$pump], $abandoned);
            if (null !== $witness) {
                yield [...$verdict, ...$witness];
            }
        }

        if (null === $literal || 1 !== \count($literal)) {
            return;
        }

        $class = $this->automaton->classOf($literal[0]);
        foreach ($this->automaton->initials as $start) {
            $prefix = $this->prefixThrough($start['items'], $state, $class);
            if (null === $prefix) {
                continue;
            }

            foreach (null === $abandoned ? [null] : [null, $abandoned] as $loop) {
                $witness = $this->witnessFrom($state, $start['items'], $start['context'], $prefix, $pump, abandoned: $loop);
                if (null !== $witness) {
                    yield [...$verdict, ...$witness, 'withoutMatches' => false];
                }
            }
        }
    }

    /**
     * An item of the ambiguity left without witness at the offset, from the
     * last search.
     */
    public function unwitnessedItem(int $offset): ?int
    {
        return $this->unwitnessedItems[$offset] ?? null;
    }

    /**
     * Whether one attempt tries more paths at once than the margin allows
     * (checkWays()): no attempt of the search is then proven linear, its cost
     * out of the model, whose classes speak of growth with the input. An
     * ambiguity found stands: the paths only add to its cost, and they are
     * counted only for a search found linear.
     *
     * @throws ModelLimitException
     */
    public function beyondMargin(): bool
    {
        if (!$this->counted) {
            $this->checkWays();
        }

        return $this->beyond;
    }

    /**
     * Counts the paths an attempt tries at once on one input, against the
     * margin of an acyclic stretch, the paths the attempt reaches the search
     * by included: a lookaround's body runs once for each path through its
     * mark. Past the margin, no attempt is proven linear (beyondMargin()).
     * An attempt that fails tries every path: every epsilon route, every way
     * an input is read, and every route that dies, at "\b" between two word
     * characters or at a success "(*NOTEMPTY)" refuses, which the engine
     * walks as it walks one that goes on. The paths of one stretch multiply
     * those of the next: a stretch that ends at a loop or at a lookaround
     * does not start the count again. Ten groups "(?:b{0}|)" on each side
     * of "a+" give one attempt 2^20 routes, and ten copies "(?:a|[a])"
     * before "x+" with ten groups after it 2^20 ways to read ten "a", an
     * "x" and a newline, each stretch within the margin. A loop is entered
     * by the ways that reach it at once, its routes round it counted once:
     * going round again is its own ambiguity.
     *
     * Paths that leave a loop at different times meet at one position: the
     * stretches out of a loop count every step they stand at at once, one
     * for each time the loop was left. "a+a{0,15}" gives "b+" after it
     * sixteen ways at once. Paths that enter a loop at different times go on
     * in it together, where it reads what brought the later ones. Paths
     * from stretches apart stand at once only after one character: what each
     * tries is counted by the class of the character read last (slots). Each
     * stretch is counted first whatever it reads, then, past the margin, by
     * the ways it reads one input: one way at most when no two items any
     * list holds read one class, or class by class.
     *
     * @param int $before the paths through the mark of the search, when it is a lookaround's body
     *
     * @throws ModelLimitException when the budget runs out
     *
     * @return array<int, int> the most paths through each sub-search's mark at once, for its body to start from
     */
    public function checkWays(int $before = 1): array
    {
        if (null === $this->fullComponents) {
            $this->components(false);
        }

        $this->counted = true;
        // An automaton that reads every input one way at most tries one list
        // at once: nothing to count further.
        $oneList = $this->oneListAtOnce();
        if (null !== $oneList) {
            $this->beyond = $before * $oneList > self::MAX_ACYCLIC_AMBIGUITY;

            return [];
        }

        $automaton = $this->automaton;
        $loops = $this->loopItems();
        // The stretches, with the routes to their first items, the routes
        // that die and those through each mark, the slots their first paths
        // stand in, and whether they start again at each step: from each
        // attempt start, once, and out of each item of a loop, after the
        // character it reads, each time the loop is left.
        $starts = [];
        foreach ($automaton->initials as $index => $start) {
            $starts[] = [self::routes($start['items'], $automaton->initialRoutes[$index] ?? []), $automaton->initialDead[$index] ?? 0, $automaton->initialMarkRoutes[$index] ?? [], [self::SLOT_START], null];
        }

        $exits = [];
        $rounds = [];
        $reads = [];
        foreach ($loops as $item => $loop) {
            $reads[$loop] = ($reads[$loop] ?? []) + array_fill_keys($this->slotsOf($item, false), true);
        }

        foreach ($loops as $item => $loop) {
            $own = array_fill_keys($this->fullComponents[$loop] ?? [], true);
            $routes = $this->routesOf($item);
            $exits[$loop][] = [array_diff_key($routes, $own), $automaton->dead[$item] ?? 0, $automaton->markRoutes[$item] ?? [], $this->slotsOf($item), $reads[$loop]];
            foreach (array_intersect_key($routes, $own) as $round) {
                $rounds[$loop] = max($rounds[$loop] ?? 1, $round);
            }
        }

        ksort($exits);
        $this->stretches = [$before, $rounds, $starts, $exits, $loops];
        $this->whateverPaths = $this->paths($loops);
        $this->counts = $this->each(null);
        $this->sharpness = 0;
        do {
            [$marks, $most] = $this->multiply($before, $rounds, ...$this->counts);
            $within = $most <= self::MAX_ACYCLIC_AMBIGUITY;
        } while (!$within && $this->sharpen());

        // Past the margin stretch by stretch, the attempt read whole on one
        // input may stand within it.
        $whole = $within ? null : $this->readWhole($before);
        $this->beyond = !$within && null === $whole;

        return $whole ?? $marks;
    }

    /**
     * Reads every attempt whole on one input, its loops included, where
     * checkWays() adds up the ways into a loop from every stretch before it,
     * whether or not one input brings them together: the paths that stand at
     * once after each character, every route counted, those that die too, a
     * success the engine stops at left out (tally()). The paths are read in
     * the order the engine tries them, and nothing after a success it stops
     * at is tried (after()); the paths of an attempt start are all kept, as
     * a success that reads nothing may be refused, under
     * "(*NOTEMPTY_ATSTART)" or when PHP looks for the next match after an
     * empty one. The classes the same
     * items read are read together, and each list of paths once: one step
     * for each of its items, one for each class the item reads, and one for
     * each item listed after it each time it reads.
     *
     * The most paths through each sub-search's mark at once, when no input
     * gives an attempt more paths at once than the margin allows; null when
     * one does, or when the reading takes more steps than it may: a loop
     * that reads one input in two ways holds more paths at each round.
     *
     * @param int $before the paths through the mark of the search, when it is a lookaround's body
     *
     * @return array<int, int>|null
     */
    public function readWhole(int $before = 1): ?array
    {
        $automaton = $this->automaton;
        $budget = new Budget(self::MAX_WHOLE_READ_STEPS, 0);
        // The routes through each mark at each step read.
        $passed = [];
        $queue = [];
        foreach ($automaton->initials as $index => $start) {
            $first = [];
            foreach (self::routes($start['items'], $automaton->initialRoutes[$index] ?? []) as $item => $count) {
                $first[$item] = $before * $count;
            }

            if ($before * ($automaton->initialDead[$index] ?? 0) + $this->tally($first, [])[0] > self::MAX_ACYCLIC_AMBIGUITY) {
                return null;
            }

            foreach ($automaton->initialMarkRoutes[$index] ?? [] as $mark => $ways) {
                $passed[$mark][] = $before * $ways;
            }

            $queue[] = $first;
        }

        // The lists of paths met, by what they hold.
        $seen = [];

        try {
            for ($head = 0; isset($queue[$head]); $head++) {
                $current = $queue[$head];
                // The items that read each class, in the order of the paths.
                $readers = [];
                foreach ($current as $item => $_) {
                    if ($automaton->isFinal($item)) {
                        continue;
                    }

                    $this->entries[$item] ??= $this->slotsOf($item, false);
                    $budget->step(1 + \count($this->entries[$item]));
                    foreach ($this->entries[$item] as $class) {
                        $readers[$class][] = $item;
                    }
                }

                $lists = [];
                foreach ($readers as $items) {
                    $lists[implode(',', $items)] = $items;
                }

                foreach ($lists as $items) {
                    [$next, $died, $passes] = $this->after($current, $items, $budget);
                    if ($died + $this->tally($next, [])[0] > self::MAX_ACYCLIC_AMBIGUITY) {
                        return null;
                    }

                    foreach ($passes as $mark => $ways) {
                        $passed[$mark][] = $ways;
                    }

                    $key = serialize($next);
                    if (!isset($seen[$key])) {
                        $seen[$key] = $next;
                        $queue[] = $next;
                    }
                }
            }
        } catch (ModelLimitException) {
            return null;
        }

        return array_map(max(...), $passed);
    }

    /**
     * Whether no input gives one attempt more paths at once than the margin
     * allows, each path kept in the order the engine tries it, for a pattern
     * without loop. readWhole() adds the routes to one item up where the
     * first of them stands, as if every one of them came before what the
     * first comes before; here a success the engine stops at cuts what it
     * would try after it, the later routes to an item before it included.
     * The copies of a bounded repeat that read one input in two ways are
     * each read with every way through the copies before them, and a
     * success after the repeat was left one copy early cuts every other way
     * through those copies. Two lists of paths at the same items in the same
     * order are read as one, with the more paths of the two at each: what
     * an attempt tries after a list depends on its items alone, and grows
     * with the paths at each. On an allowance of its own, as readWhole()
     * reads: past it, the attempt is not within the margin.
     */
    public function readInOrder(): bool
    {
        $automaton = $this->automaton;
        $budget = new Budget(self::MAX_WHOLE_READ_STEPS, 0);
        $queue = [];
        // The paths of an attempt start are all kept: a success that reads
        // nothing may be refused.
        foreach ($automaton->initials as $index => $start) {
            $first = [];
            self::extend($first, $start['items'], $automaton->initialRoutes[$index] ?? [], 1);
            if (($automaton->initialDead[$index] ?? 0) + $this->aliveIn($first) > self::MAX_ACYCLIC_AMBIGUITY) {
                return false;
            }

            $queue[] = $first;
        }

        // The place in the queue of the list met at each sequence of items.
        $seen = [];

        try {
            for ($head = 0; isset($queue[$head]); $head++) {
                $current = $queue[$head];
                // The paths that read each class, by their place in the list.
                $readers = [];
                foreach ($current as $place => [$item]) {
                    if ($automaton->isFinal($item)) {
                        continue;
                    }

                    $this->entries[$item] ??= $this->slotsOf($item, false);
                    $budget->step(1 + \count($this->entries[$item]));
                    foreach ($this->entries[$item] as $class) {
                        $readers[$class][] = $place;
                    }
                }

                $lists = [];
                foreach ($readers as $places) {
                    $lists[implode(',', $places)] = $places;
                }

                foreach ($lists as $places) {
                    $next = [];
                    $died = 0;
                    foreach ($places as $place) {
                        [$item, $count] = $current[$place];
                        $budget->step(\count($automaton->successors[$item]));
                        $died += $count * ($automaton->dead[$item] ?? 0);
                        if (self::extend($next, $automaton->successors[$item], $automaton->routes[$item] ?? [], $count, $this)) {
                            break;
                        }
                    }

                    if ($died + $this->aliveIn($next) > self::MAX_ACYCLIC_AMBIGUITY) {
                        return false;
                    }

                    $key = implode(',', array_column($next, 0));
                    $known = $seen[$key] ?? null;
                    if (null === $known) {
                        $seen[$key] = \count($queue);
                        $queue[] = $next;

                        continue;
                    }

                    $merged = $queue[$known];
                    $grew = false;
                    foreach ($next as $place => [, $count]) {
                        if ($count > $merged[$place][1]) {
                            $merged[$place][1] = $count;
                            $grew = true;
                        }
                    }

                    // A list still to read is read with the more paths; one
                    // read already is read again.
                    if ($grew && $known > $head) {
                        $queue[$known] = $merged;
                    } elseif ($grew) {
                        $seen[$key] = \count($queue);
                        $queue[] = $merged;
                    }
                }
            }
        } catch (ModelLimitException) {
            return false;
        }

        return true;
    }

    /**
     * The most the strongly connected components a path crosses add up.
     *
     * @param \Closure(int, bool): int $weight what one adds, from the items it holds and whether a path
     *                                         goes round them
     */
    private function heaviestPath(\Closure $weight): int
    {
        // Over the components in topological order, the last first.
        $edges = $this->edges([]);
        $strong = StronglyConnectedComponents::of($edges, $this->budget);
        $components = $strong->components;
        $of = $strong->componentOf;

        $longest = array_fill(0, \count($components), 0);
        for ($index = \count($components) - 1; $index >= 0; $index--) {
            $after = 0;
            foreach ($components[$index] as $member) {
                foreach ($edges[$member] as $next) {
                    if ($of[$next] !== $index) {
                        $after = max($after, $longest[$of[$next]]);
                    }
                }
            }

            $items = \count($components[$index]);
            $longest[$index] = $after + $weight($items, $items > 1 || \in_array($components[$index][0], $edges[$components[$index][0]], true));
        }

        return [] === $longest ? 0 : max($longest);
    }

    /**
     * Appends the paths to the items in order, an item next to itself
     * counted once with the paths of both, one reached by more routes than
     * the automaton lists counted where the first route stands; whether one
     * of them is a success the engine stops at, after which nothing is
     * tried. No success is cut without a finder to ask, nor in a pattern
     * that holds an atomic group or a possessive repeat (after()).
     *
     * @param list<array{int, int}> $list
     * @param list<int>             $items
     * @param array<int, int>       $folded
     *
     * @param-out list<array{int, int}> $list
     */
    private static function extend(array &$list, array $items, array $folded, int $count, ?self $finder = null): bool
    {
        foreach ($items as $item) {
            $ways = $folded[$item] ?? 1;
            if (isset($folded[$item])) {
                $folded[$item] = 0;
            }

            if (0 === $ways) {
                continue;
            }

            $last = array_key_last($list);
            if (null !== $last && $list[$last][0] === $item) {
                $list[$last][1] += $count * $ways;
            } else {
                $list[] = [$item, $count * $ways];
            }

            if (null !== $finder && $finder->succeeds($item) && !$finder->automaton->pnfa->holdsPossessive) {
                return true;
            }
        }

        return false;
    }

    /**
     * The paths of the list that have not reached a success the engine
     * stops at.
     *
     * @param list<array{int, int}> $list
     */
    private function aliveIn(array $list): int
    {
        $alive = 0;
        foreach ($list as [$item, $count]) {
            if (!$this->succeeds($item)) {
                $alive += $count;
            }
        }

        return $alive;
    }

    /**
     * The paths after the items read one character, in the order the engine
     * tries them, up to a success it stops at; with the routes that died on
     * the way and those through each mark. A route reached by more than the
     * two the automaton lists is counted where the first one stands. Nothing
     * is cut in a pattern that holds an atomic group or a possessive repeat:
     * PCRE2 may make a repeat before it possessive, and miss the success the
     * search reads where that repeat gives a character back
     * (Pnfa::$holdsPossessive).
     *
     * @param array<int, int> $paths  the paths at each item
     * @param list<int>       $items  the items that read the character, in the order of the paths
     * @param Budget          $budget the allowance of the reading, which takes one step for each item listed after one that reads
     *
     * @throws ModelLimitException
     *
     * @return array{array<int, int>, int, array<int, int>}
     */
    private function after(array $paths, array $items, Budget $budget): array
    {
        $automaton = $this->automaton;
        $next = [];
        $died = 0;
        $passes = [];
        foreach ($items as $item) {
            $budget->step(\count($automaton->successors[$item]));
            $count = $paths[$item];
            $died += $count * ($automaton->dead[$item] ?? 0);
            foreach ($automaton->markRoutes[$item] ?? [] as $mark => $ways) {
                $passes[$mark] = ($passes[$mark] ?? 0) + $count * $ways;
            }

            $folded = $automaton->routes[$item] ?? [];
            foreach ($automaton->successors[$item] as $successor) {
                $next[$successor] = ($next[$successor] ?? 0) + $count * ($folded[$successor] ?? 1);
                if ($this->succeeds($successor) && !$automaton->pnfa->holdsPossessive) {
                    return [$next, $died, $passes];
                }

                if (isset($folded[$successor])) {
                    $folded[$successor] = 0;
                }
            }
        }

        return [$next, $died, $passes];
    }

    /**
     * The most items one list holds, when every list, from an attempt start
     * or after an item, loops included, holds each item once, no two that
     * read one class, and no route that dies or goes through a mark: every
     * input is then read one way at most, and one list is tried at once.
     * Null otherwise.
     *
     * @throws ModelLimitException
     */
    private function oneListAtOnce(): ?int
    {
        $automaton = $this->automaton;
        if ([] !== $automaton->routes || [] !== $automaton->initialRoutes || [] !== $automaton->dead || [] !== $automaton->initialDead
            || [] !== $automaton->markRoutes || [] !== $automaton->initialMarkRoutes) {
            return null;
        }

        $most = 0;
        foreach ([...array_column($automaton->initials, 'items'), ...$automaton->successors] as $list) {
            $this->budget->step();
            $union = null;
            $met = [];
            foreach ($list as $item) {
                if (isset($met[$item])) {
                    return null;
                }

                $met[$item] = true;
                if ($automaton->isFinal($item)) {
                    continue;
                }

                $mask = $automaton->masks[$item];
                if (null !== $union && !ItemAutomaton::isEmpty($union & $mask)) {
                    return null;
                }

                $union = null === $union ? $mask : $union | $mask;
            }

            $most = max($most, \count($list));
        }

        return $most;
    }

    /**
     * Counts the stretches more sharply, when they can be: one way at most
     * when no list reads an input two ways (oneWay()), otherwise on one
     * input. False once counted on one input.
     *
     * @throws ModelLimitException
     */
    private function sharpen(): bool
    {
        if (null === $this->stretches || null === $this->counts || $this->sharpness >= 2) {
            return false;
        }

        $automaton = $this->automaton;
        [, , $starts, , $loops] = $this->stretches;
        [$tree] = $this->whateverPaths;
        if (0 === $this->sharpness) {
            $this->sharpness = 1;
            $lists = $starts;
            foreach ($loops as $item => $_) {
                $lists[] = [$this->routesOf($item), $automaton->dead[$item] ?? 0, $automaton->markRoutes[$item] ?? [], [], null];
            }

            foreach ($tree as $item => $_) {
                $lists[] = [$this->routesOf($item), $automaton->dead[$item] ?? 0, $automaton->markRoutes[$item] ?? [], [], null];
            }

            $oneWay = $this->oneWay($lists, $loops);
            if (null !== $oneWay) {
                [$fromStarts, $fromLoops] = $this->counts;
                foreach ($fromStarts as $index => $count) {
                    $fromStarts[$index] = self::within($count, $oneWay);
                }

                foreach ($fromLoops as $loop => $counts) {
                    foreach ($counts as $index => $count) {
                        $fromLoops[$loop][$index] = self::within($count, $oneWay);
                    }
                }

                $this->counts = [$fromStarts, $fromLoops];

                return true;
            }
        }

        $this->sharpness = 2;
        $reading = [];
        foreach ($tree as $item => $_) {
            $reading[$item] = $this->slotsOf($item, false);
        }

        $this->counts = $this->each($reading);

        return true;
    }

    /**
     * The slots the paths after a reading item stand in: the classes it
     * reads, or every class at once.
     *
     * @return list<int>
     */
    private function slotsOf(int $item, bool $any = true): array
    {
        $classes = [];
        for ($class = 0; $class < $this->automaton->classCount(); $class++) {
            if (ItemAutomaton::has($this->automaton->masks[$item], $class)) {
                $classes[] = $class;
            }
        }

        return $any && \count($classes) === $this->automaton->classCount() ? [self::SLOT_ANY] : $classes;
    }

    /**
     * What each stretch tries: whatever it reads, or on one input when the
     * classes each acyclic item reads are given.
     *
     * @param array<int, list<int>>|null $reading
     *
     * @throws ModelLimitException
     *
     * @return array{list<array{array<int, int>, array<int, array<int, array<int, int>>>}>, array<int, list<array{array<int, int>, array<int, array<int, array<int, int>>>}>>}
     */
    private function each(?array $reading): array
    {
        [, , $starts, $exits, $loops] = $this->stretches ?? [1, [], [], [], []];
        $fromStarts = [];
        foreach ($starts as $stretch) {
            $fromStarts[] = null === $reading ? $this->whatever($stretch, $loops) : $this->readOneInput($stretch, $loops, $reading);
        }

        $fromLoops = [];
        foreach ($exits as $loop => $stretches) {
            $fromLoops[$loop] = [];
            foreach ($stretches as $stretch) {
                $fromLoops[$loop][] = null === $reading ? $this->whatever($stretch, $loops) : $this->readOneInput($stretch, $loops, $reading);
            }
        }

        return [$fromStarts, $fromLoops];
    }

    /**
     * What a stretch tries whatever it reads, held to what one list tries
     * when every input is read one way at most (oneWay()).
     *
     * @param array{array<int, int>, array<int, array<int, array<int, int>>>} $count
     * @param array{int, array<int, int>}                                     $oneWay
     *
     * @return array{array<int, int>, array<int, array<int, array<int, int>>>}
     */
    private static function within(array $count, array $oneWay): array
    {
        [$paths, $arrivals] = $count;
        foreach ($paths as $slot => $ways) {
            $paths[$slot] = min($ways, $oneWay[0]);
        }

        foreach ($arrivals as $key => $groups) {
            foreach ($groups as $group => $slots) {
                foreach ($slots as $slot => $ways) {
                    $arrivals[$key][$group][$slot] = min($ways, $oneWay[1][$key] ?? $ways);
                }
            }
        }

        return [$paths, $arrivals];
    }

    /**
     * The most paths through each sub-search's mark at once, the most paths
     * the attempt tries at once, and the most ways it enters each loop at
     * once: what the stretches try in one slot, each times the ways the
     * attempt enters at once the loop it leaves, the routes round that loop
     * counted once, add up. Each start is an attempt of its own.
     *
     * @param array<int, int>                                                                   $rounds the most routes round each loop
     * @param list<array{array<int, int>, array<int, array<int, array<int, int>>>}>             $starts what each stretch from an attempt start tries: the paths at once by slot, and the routes to each item of a loop and through each mark (marks()), by the time they stand at, then by slot
     * @param array<int, list<array{array<int, int>, array<int, array<int, array<int, int>>>}>> $exits  what each stretch out of an item of a loop tries, by loop, in the order an attempt meets them
     *
     * @return array{array<int, int>, int, array<int, int>}
     */
    private function multiply(int $before, array $rounds, array $starts, array $exits): array
    {
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        $marks = [];
        $most = 0;
        $into = [];
        foreach ($starts as $start) {
            $paths = [];
            $arrivals = [];
            self::add($paths, $arrivals, $start, $before, 'start');
            foreach ($exits as $loop => $stretches) {
                $in = $this->entering($arrivals, $loop);
                if (0 === $in) {
                    continue;
                }

                // The items of a loop left at one time read one character:
                // their stretches stand at once, one group.
                $into[$loop] = max($into[$loop] ?? 0, $in);
                $out = min($limit, $in * ($rounds[$loop] ?? 1));
                foreach ($stretches as $stretch) {
                    self::add($paths, $arrivals, $stretch, $out, 'loop'.$loop);
                }
            }

            $most = max($most, self::most($paths));
            foreach ($arrivals as $key => $groups) {
                if ($key < 0) {
                    $passes = [];
                    foreach ($groups as $slots) {
                        foreach ($slots as $slot => $ways) {
                            $passes[$slot] = min($limit, ($passes[$slot] ?? 0) + $ways);
                        }
                    }

                    $marks[-1 - $key] = max($marks[-1 - $key] ?? 0, self::most($passes));
                }
            }
        }

        return [$marks, min($limit, max([$most, ...array_values($marks)])), $into];
    }

    /**
     * Adds what a stretch tries, times the ways it is reached, to what the
     * attempt tries in each slot, its routes to the items of loops and
     * through marks kept by the time they stand at, apart for each source.
     *
     * @param array<int, int>                                                 $paths
     * @param array<int, array<string, array<int, int>>>                      $arrivals
     * @param array{array<int, int>, array<int, array<int, array<int, int>>>} $count
     *
     * @param-out array<int, int> $paths
     * @param-out array<int, array<string, array<int, int>>> $arrivals
     */
    private static function add(array &$paths, array &$arrivals, array $count, int $ways, string $source): void
    {
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        foreach ($count[0] as $slot => $tried) {
            $paths[$slot] = min($limit, ($paths[$slot] ?? 0) + $ways * $tried);
        }

        foreach ($count[1] as $key => $groups) {
            foreach ($groups as $group => $slots) {
                foreach ($slots as $slot => $reached) {
                    $arrivals[$key][$source.':'.$group][$slot] = min($limit, ($arrivals[$key][$source.':'.$group][$slot] ?? 0) + $ways * $reached);
                }
            }
        }
    }

    /**
     * The most ways the attempt enters a loop at once. Of the routes that
     * reach its items at one time, those whose item reads the next
     * character go on: the most over the classes they read, in the slot of
     * the character read last. Routes that reach it at different times go
     * on in it together only where it reads what brought the later ones: the
     * oldest stands in any slot, every later one in a slot the loop reads.
     *
     * @param array<int, array<string, array<int, int>>> $arrivals by item, by the time they stand at, by slot
     */
    private function entering(array $arrivals, int $loop): int
    {
        $byTime = [];
        $reads = [];
        foreach ($this->fullComponents[$loop] ?? [] as $item) {
            $this->entries[$item] ??= $this->slotsOf($item, false);
            $reads += array_fill_keys($this->entries[$item], true);
            foreach ($arrivals[$item] ?? [] as $time => $slots) {
                foreach ($slots as $slot => $ways) {
                    foreach ($this->entries[$item] as $class) {
                        $byTime[$time][$slot][$class] = ($byTime[$time][$slot][$class] ?? 0) + $ways;
                    }
                }
            }
        }

        // At one time, the routes stand in one slot: the most over its slots.
        // Every time counts the most in a slot the loop reads, and the oldest
        // the most in any.
        $together = 0;
        $oldest = 0;
        foreach ($byTime as $bySlot) {
            $any = isset($bySlot[self::SLOT_ANY]) ? max($bySlot[self::SLOT_ANY]) : 0;
            $readable = $any;
            $all = max($any, isset($bySlot[self::SLOT_START]) ? max($bySlot[self::SLOT_START]) : 0);
            foreach ($bySlot as $slot => $classes) {
                if ($slot < 0) {
                    continue;
                }

                $all = max($all, max($classes) + $any);
                if (isset($reads[$slot])) {
                    $readable = max($readable, max($classes) + $any);
                }
            }

            $together += $readable;
            $oldest = max($oldest, $all - $readable);
        }

        return min(self::MAX_ACYCLIC_AMBIGUITY + 1, $together + $oldest);
    }

    /**
     * The most in one slot: a class's own, and what stands in every class.
     *
     * @param array<int, int> $slots
     */
    private static function most(array $slots): int
    {
        $any = $slots[self::SLOT_ANY] ?? 0;
        $most = $slots[self::SLOT_START] ?? 0;
        foreach ($slots as $slot => $count) {
            if ($slot >= 0) {
                $most = max($most, $count + $any);
            }
        }

        return max($most, $any);
    }

    /**
     * Under each acyclic reading item, whatever they read and those that
     * die included, a loop or the end ending one: the paths, the nodes
     * every step of them stands at, and how many reach each item of a loop
     * and go through each mark; capped just past the margin. The paths a
     * stretch tries at once on one input are as many as its paths at most,
     * two items tried together leading to paths apart; at every step at
     * once, as many as its nodes.
     *
     * @param array<int, int> $loops the items of every loop, by their component
     *
     * @return array{array<int, int>, array<int, int>, array<int, array<int, int>>}
     */
    private function paths(array $loops): array
    {
        $automaton = $this->automaton;
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        $tree = [];
        $nodes = [];
        $reach = [];
        // The components from the last back, a component after the ones it reaches.
        $components = $this->fullComponents ?? [];
        for ($index = \count($components) - 1; $index >= 0; $index--) {
            $item = $components[$index][0];
            if (isset($loops[$item])) {
                continue;
            }

            $leaves = $automaton->dead[$item] ?? 0;
            $under = $leaves;
            $into = self::marks($automaton->markRoutes[$item] ?? []);
            foreach ($this->routesOf($item) as $successor => $routes) {
                $this->budget->step();
                if (isset($tree[$successor])) {
                    $leaves = min($limit, $leaves + $routes * $tree[$successor]);
                    $under = min($limit, $under + $routes * (1 + $nodes[$successor]));
                    foreach ($reach[$successor] as $key => $ways) {
                        $into[$key] = min($limit, ($into[$key] ?? 0) + $routes * $ways);
                    }

                    continue;
                }

                $leaves = min($limit, $leaves + $routes);
                $under = min($limit, $under + $routes);
                if (isset($loops[$successor])) {
                    $into[$successor] = min($limit, ($into[$successor] ?? 0) + $routes);
                }
            }

            $tree[$item] = max(1, $leaves);
            $nodes[$item] = $under;
            $reach[$item] = $into;
        }

        return [$tree, $nodes, $reach];
    }

    /**
     * The routes through each mark, by the key that keeps them apart from
     * the items: -1 for the first.
     *
     * @param array<int, int> $routes
     *
     * @return array<int, int>
     */
    private static function marks(array $routes): array
    {
        $keyed = [];
        foreach ($routes as $mark => $count) {
            $keyed[-1 - $mark] = min(self::MAX_ACYCLIC_AMBIGUITY + 1, $count);
        }

        return $keyed;
    }

    /**
     * What a stretch tries, whatever it reads: its first paths, in the slots
     * they stand in, and every path after them, in every class, its nodes
     * when it starts again at each step; and every route to each item of a
     * loop and through each mark, at any step.
     *
     * @param array{array<int, int>, int, array<int, int>, list<int>, array<int, true>|null} $stretch the routes to its first items, those that die, those through each mark, the slots they stand in, and when it starts again at each step, out of a loop, the classes that loop reads
     * @param array<int, int>                                                                $loops
     *
     * @return array{array<int, int>, array<int, array<int, array<int, int>>>}
     */
    private function whatever(array $stretch, array $loops): array
    {
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        [$tree, $nodes, $reach] = $this->whateverPaths;
        [$routes, $first, $passes, $slots, $loopReads] = $stretch;
        $again = null !== $loopReads;
        $first = min($limit, $first);
        $later = 0;
        $firstArrivals = self::marks($passes);
        $laterArrivals = [];
        foreach ($routes as $item => $count) {
            $first = min($limit, $first + $count);
            if (isset($loops[$item])) {
                $firstArrivals[$item] = min($limit, ($firstArrivals[$item] ?? 0) + $count);

                continue;
            }

            if (!isset($tree[$item])) {
                continue;
            }

            $later = min($limit, $later + $count * ($again ? $nodes[$item] : $tree[$item]));
            foreach ($reach[$item] as $key => $ways) {
                $laterArrivals[$key] = min($limit, ($laterArrivals[$key] ?? 0) + $count * $ways);
            }
        }

        // Out of a loop, every step stands at one time; from an attempt start,
        // the steps after the first at any time.
        $paths = [];
        $arrivals = [];
        foreach ($slots as $slot) {
            $paths[$slot] = $first;
            foreach ($firstArrivals as $key => $ways) {
                $arrivals[$key][0][$slot] = $ways;
            }
        }

        if (0 !== $later) {
            $paths[self::SLOT_ANY] = min($limit, ($paths[self::SLOT_ANY] ?? 0) + $later);
        }

        foreach ($laterArrivals as $key => $ways) {
            $arrivals[$key][$again ? 0 : 1][self::SLOT_ANY] = min($limit, ($arrivals[$key][$again ? 0 : 1][self::SLOT_ANY] ?? 0) + $ways);
        }

        return [$paths, $arrivals];
    }

    /**
     * When no list holds an item reached by two routes, nor two items, loops
     * included, that read one class, every input is read one way at most: at
     * once, one list is tried, and reaches an item of a loop or goes through
     * a mark the ways that list does. The most paths a list tries and the
     * most routes one has to each item of a loop or through each mark; null
     * when some list reads an input two ways.
     *
     * @param list<array{array<int, int>, int, array<int, int>, list<int>, array<int, true>|null}> $lists every list of routes, with its routes that die and those through each mark
     * @param array<int, int>                                                                      $loops
     *
     * @return array{int, array<int, int>}|null
     */
    private function oneWay(array $lists, array $loops): ?array
    {
        $automaton = $this->automaton;
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        $most = 0;
        $into = [];
        foreach ($lists as [$routes, $paths, $passes]) {
            $union = null;
            $at = self::marks($passes);
            foreach ($routes as $item => $count) {
                $paths = min($limit, $paths + $count);
                if (isset($loops[$item])) {
                    $at[$item] = min($limit, ($at[$item] ?? 0) + $count);
                }

                if ($automaton->isFinal($item)) {
                    continue;
                }

                $mask = $automaton->masks[$item];
                if ($count > 1 || (null !== $union && !ItemAutomaton::isEmpty($union & $mask))) {
                    return null;
                }

                $union = null === $union ? $mask : $union | $mask;
            }

            $most = max($most, $paths);
            foreach ($at as $key => $ways) {
                $into[$key] = max($into[$key] ?? 0, $ways);
            }
        }

        return [$most, $into];
    }

    /**
     * What a stretch tries on one input: the routes alive, read class by
     * class, those that went into a loop or to the end too, which are not
     * read further, and those that died, step by step, but a success the
     * engine stops at. At once, in the slot
     * of the class read last: the most paths at one step, or every step
     * together when the stretch starts again at each; and every route to
     * each item of a loop and through each mark, at any step.
     *
     * @param array{array<int, int>, int, array<int, int>, list<int>, array<int, true>|null} $stretch the routes to its first items, those that die, those through each mark, the slots they stand in, and when it starts again at each step, out of a loop, the classes that loop reads
     * @param array<int, int>                                                                $loops
     * @param array<int, list<int>>                                                          $reading the classes each acyclic item reads
     *
     * @throws ModelLimitException
     *
     * @return array{array<int, int>, array<int, array<int, array<int, int>>>}
     */
    private function readOneInput(array $stretch, array $loops, array $reading): array
    {
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        [$routes, $died, $passes, $slots, $loopReads] = $stretch;
        // Each entry: a vector, the routes that died and those through each
        // mark on the way to it, the slots it stands in (by their number in
        // $lists), whether its next vectors are still to read, its step, how
        // many characters from the first the loop it leaves reads too, and
        // the vector's number (-1 for the first one).
        $lists = [$slots];
        $queue = [[array_map(static fn (int $count): int => min($limit, $count), $routes), min($limit, $died), self::marks($passes), 0, true, 0, 0, -1]];
        $seen = [];
        // The most paths tried at each step and the most routes to each item
        // of a loop and through each mark, by the list of slots they stand
        // in, spread over those slots once every entry is read.
        $tries = [];
        $arrivals = [];
        // The vectors met, by number: what each tries and reaches, and what
        // reading it gives. A vector met again at another step reads the
        // same, and takes the same steps from the budget.
        $numbers = [];
        $tallies = [];
        $expansions = [];
        for ($head = 0; isset($queue[$head]); $head++) {
            [$current, $died, $at, $list, $unread, $step, $alongside, $number] = $queue[$head];
            unset($queue[$head]);
            [$alive, $loopItems] = $tallies[$number] ??= $this->tally($current, $loops);
            $tried = $died + $alive;
            $tries[$step][$alongside][$list] = max($tries[$step][$alongside][$list] ?? 0, min($limit, $tried));
            foreach ($at + $loopItems as $key => $ways) {
                $arrivals[$step][$alongside][$key][$list] = max($arrivals[$step][$alongside][$key][$list] ?? 0, min($limit, $ways));
            }

            if (!$unread || $tried > self::MAX_ACYCLIC_AMBIGUITY) {
                continue;
            }

            if (isset($expansions[$number])) {
                [$charges, $along, $apart] = $expansions[$number];
                foreach ($charges as $charge) {
                    $this->budget->step($charge);
                }
            } else {
                [$charges, $along, $apart] = $this->expand($current, $reading, $loopReads, $numbers, $lists);
                $expansions[$number] = [$charges, $along, $apart];
            }

            // A vector met again at one step stands in one more slot: its
            // next ones are read once.
            foreach ($alongside === $step ? $along : $apart as [$classes, $next, $dies, $through, $nextNumber, $readAlong]) {
                $further = $readAlong ? $alongside + 1 : $alongside;
                $key = ($step + 1).'|'.$further.'|'.$nextNumber;
                $queue[] = [$next, $dies, $through, $classes, !isset($seen[$key]), $step + 1, $further, $nextNumber];
                $seen[$key] = true;
            }
        }

        $steps = [];
        foreach ($tries as $step => $byAlongside) {
            foreach ($byAlongside as $alongside => $byList) {
                foreach ($byList as $list => $tried) {
                    foreach ($lists[$list] as $slot) {
                        $steps[$step][$alongside][$slot] = max($steps[$step][$alongside][$slot] ?? 0, $tried);
                    }
                }
            }
        }

        $reached = [];
        foreach ($arrivals as $step => $byAlongside) {
            foreach ($byAlongside as $alongside => $byKey) {
                foreach ($byKey as $key => $byList) {
                    foreach ($byList as $list => $ways) {
                        foreach ($lists[$list] as $slot) {
                            $reached[$step][$alongside][$key][$slot] = max($reached[$step][$alongside][$key][$slot] ?? 0, $ways);
                        }
                    }
                }
            }
        }

        if (null === $loopReads) {
            // From an attempt start, each step is a time of its own.
            $paths = [];
            $arrivals = [];
            foreach ($steps as $step => $byAlongside) {
                foreach ($byAlongside as $alongside => $bySlot) {
                    foreach ($bySlot as $slot => $tried) {
                        $paths[$slot] = max($paths[$slot] ?? 0, $tried);
                    }

                    foreach ($reached[$step][$alongside] ?? [] as $key => $slotWays) {
                        foreach ($slotWays as $slot => $ways) {
                            $arrivals[$key][$step][$slot] = max($arrivals[$key][$step][$slot] ?? 0, $ways);
                        }
                    }
                }
            }

            return [$paths, $arrivals];
        }

        return [self::atOnceOut($steps), self::atOnceOutReached($reached)];
    }

    /**
     * What reading a vector gives: the steps it takes from the budget, one
     * for each item that reads, then the vectors after it, with the classes
     * read into each, in the order an attempt meets them; once with the
     * classes the loop left reads apart from the others, for a step whose
     * every character that loop read too, and once with them together. The
     * classes the same items read share one next vector, numbered by what it
     * holds in $numbers; each list of classes is numbered in $lists.
     *
     * @param array<int, int>       $vector
     * @param array<int, list<int>> $reading
     * @param array<int, true>|null $loopReads
     * @param array<string, int>    $numbers
     * @param list<list<int>>       $lists
     *
     * @param-out array<string, int> $numbers
     * @param-out list<list<int>> $lists
     *
     * @throws ModelLimitException
     *
     * @return array{list<int>, list<array{int, array<int, int>, int, array<int, int>, int, bool}>, list<array{int, array<int, int>, int, array<int, int>, int, bool}>}
     */
    private function expand(array $vector, array $reading, ?array $loopReads, array &$numbers, array &$lists): array
    {
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        $charges = [];
        $readers = [];
        foreach (array_intersect_key($vector, $reading) as $item => $_) {
            $charges[] = 1 + \count($reading[$item]);
            $this->budget->step(1 + \count($reading[$item]));
            foreach ($reading[$item] as $class) {
                $readers[$class][] = $item;
            }
        }

        $shared = [];
        $along = [];
        $apart = [];
        foreach ($readers as $class => $items) {
            $group = implode(',', $items);
            if (!isset($shared[$group])) {
                $next = [];
                $dies = 0;
                $through = [];
                foreach ($items as $item) {
                    $count = $vector[$item];
                    foreach ($this->routesOf($item) as $successor => $ways) {
                        $next[$successor] = min($limit, ($next[$successor] ?? 0) + $count * $ways);
                    }

                    $dies = min($limit, $dies + $count * ($this->automaton->dead[$item] ?? 0));
                    foreach ($this->marksOf($item) as $key => $ways) {
                        $through[$key] = min($limit, ($through[$key] ?? 0) + $count * $ways);
                    }
                }

                ksort($next);
                ksort($through);
                $held = implode(',', array_keys($next)).'|'.implode(',', $next).'|'.$dies.'|'.implode(',', array_keys($through)).'|'.implode(',', $through);
                $shared[$group] = [$next, $dies, $through, $numbers[$held] ??= \count($numbers)];
            }

            [$next, $dies, $through, $number] = $shared[$group];
            $readAlong = isset($loopReads[$class]);
            $key = $number.'|'.($readAlong ? 1 : 0);
            $along[$key] ??= [[], $next, $dies, $through, $number, $readAlong];
            $along[$key][0][] = $class;
            $apart[$number] ??= [[], $next, $dies, $through, $number, false];
            $apart[$number][0][] = $class;
        }

        return [$charges, self::numbered($along, $lists), self::numbered($apart, $lists)];
    }

    /**
     * The next vectors with their list of classes numbered in $lists.
     *
     * @param array<array{list<int>, array<int, int>, int, array<int, int>, int, bool}> $groups
     * @param list<list<int>>                                                           $lists
     *
     * @param-out list<list<int>> $lists
     *
     * @return list<array{int, array<int, int>, int, array<int, int>, int, bool}>
     */
    private static function numbered(array $groups, array &$lists): array
    {
        $numbered = [];
        foreach ($groups as [$classes, $next, $dies, $through, $number, $readAlong]) {
            $numbered[] = [\count($lists), $next, $dies, $through, $number, $readAlong];
            $lists[] = $classes;
        }

        return $numbered;
    }

    /**
     * What a vector tries at once: its paths, but those that reached a
     * success the engine stops at, and its routes to each item of a loop.
     *
     * @param array<int, int> $vector
     * @param array<int, int> $loops
     *
     * @return array{int, array<int, int>}
     */
    private function tally(array $vector, array $loops): array
    {
        $alive = 0;
        $loopItems = [];
        foreach ($vector as $item => $count) {
            if (isset($loops[$item])) {
                $loopItems[$item] = $count;
            }

            // A success ends the attempt: one at most is ever reached.
            if (!$this->succeeds($item)) {
                $alive += $count;
            }
        }

        return [$alive, $loopItems];
    }

    /**
     * What the stretch out of a loop tries at one time, the loop left at
     * several: the paths at the shallowest step, with those at each deeper
     * step whose first characters, as many as the steps between, the loop
     * reads too, for it went on reading them to be left again.
     *
     * @param array<int, array<int, array<int, int>>> $steps the most paths by step, by the characters from the first the loop reads too, by slot
     *
     * @return array<int, int>
     */
    private static function atOnceOut(array $steps): array
    {
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        // At each step, by slot, the most paths whose first characters, as
        // many at least as the index, the loop reads too.
        $alongside = [];
        foreach ($steps as $step => $byAlongside) {
            $most = [];
            $deepest = 0;
            foreach ($byAlongside as $read => $_) {
                $deepest = max($deepest, $read);
            }

            for ($read = $deepest; $read >= 0; $read--) {
                foreach ($byAlongside[$read] ?? [] as $slot => $tried) {
                    $most[$slot] = max($most[$slot] ?? 0, $tried);
                }

                $alongside[$step][$read] = $most;
            }
        }

        $paths = [];
        foreach ($alongside as $shallowest => $atShallowest) {
            $together = $atShallowest[0] ?? [];
            foreach ($alongside as $step => $deeper) {
                if ($step <= $shallowest) {
                    continue;
                }

                foreach ($deeper[$step - $shallowest] ?? [] as $slot => $tried) {
                    $together[$slot] = min($limit, ($together[$slot] ?? 0) + $tried);
                }
            }

            foreach ($together as $slot => $tried) {
                $paths[$slot] = max($paths[$slot] ?? 0, $tried);
            }
        }

        return $paths;
    }

    /**
     * The routes out of a loop to each item of a loop and through each mark
     * at one time, the loop left at several (atOnceOut()): one time.
     *
     * @param array<int, array<int, array<int, array<int, int>>>> $reached by step, by the characters from the first the loop reads too, by key, by slot
     *
     * @return array<int, array<int, array<int, int>>>
     */
    private static function atOnceOutReached(array $reached): array
    {
        $byKey = [];
        foreach ($reached as $step => $byAlongside) {
            foreach ($byAlongside as $alongside => $keys) {
                foreach ($keys as $key => $bySlot) {
                    $byKey[$key][$step][$alongside] = $bySlot;
                }
            }
        }

        $arrivals = [];
        foreach ($byKey as $key => $steps) {
            $arrivals[$key][0] = self::atOnceOut($steps);
        }

        return $arrivals;
    }

    /**
     * Whether reaching the item is a success the engine stops at: the end
     * of the pattern whatever comes next, past no undecided check, where the
     * model reads no success the engine may refuse.
     */
    private function succeeds(int $item): bool
    {
        return $this->successes[$item] ??= !$this->widens && $this->automaton->isUnconditional($item) && !$this->automaton->holdsUndecided([$item => true]);
    }

    /**
     * Whether every run the engine tries and abandons inside the loop of the
     * item is short: whatever character the loop goes on with, a success is
     * sure a few characters later. "^(?:a|a)+." is such a loop: once it can
     * read an "a", the dot can too.
     *
     * The engine never backtracks out of a node that holds a success: it
     * returns from inside it. A run it abandons holds none, so its paths
     * stand, after each character, at a set of items some continuation
     * rejects (rejectingSuffix()). Those sets are read from what follows
     * each item of the loop, on every class, as long as one of their items
     * is in the loop: when no cycle of them exists, an abandoned run reads a
     * bounded number of characters inside the loop, and the paths through
     * the loop's items over that many characters bound the ways it reads
     * them, each way the attempt has into one of them read again with each.
     * Every path counts: k groups "(?:|)" before a character give 2^k ways
     * to it, and a route that dies at a check is walked as one that goes on.
     * Held to the margin of the paths an attempt tries at once, they cost a
     * bounded number of steps per character, however many ways the loop has
     * around it. A run abandoned past the loop is read by the links out of it.
     *
     * The model must count no success the engine may refuse: a search with
     * a lookaround or inside one, an atomic body kept with every way through
     * it (one that reads nothing too, "(?>\K|)"), a bounded repeat read as
     * unbounded, or a "$" read with the final newline, is not read. A "^"
     * under m is read as PCRE2 reads it, after a newline a character
     * follows only.
     *
     * @throws ModelLimitException
     */
    private function abandonsShortRuns(int $item): bool
    {
        if (!$this->successesAreCertain()) {
            return false;
        }

        $members = [$item];
        foreach ($this->fullComponents ?? [] as $component) {
            if (\in_array($item, $component, true)) {
                $members = $component;

                break;
            }
        }

        $first = min([$item, ...$members]);
        if (!isset($this->boundedRuns[$first])) {
            $this->boundedRuns[$first] = $this->runsShortInside($members);
            if ($this->boundedRuns[$first]) {
                $this->shortRuns += array_fill_keys($members, true);
            }
        }

        return $this->boundedRuns[$first];
    }

    /**
     * Whether the model counts no success the engine may refuse.
     */
    private function successesAreCertain(): bool
    {
        $pnfa = $this->automaton->pnfa;

        return !$this->widens && null === $pnfa->parent && [] === $pnfa->marks && !$pnfa->readsFinalNewline;
    }

    /**
     * Whether the engine never reads the second loop for two ways out of the
     * first at once: in "^.*'.*'" the first ".*" is left again at a quote
     * only, where the run after the quote before it matches. A character of
     * the second loop is then read once for each way into the first, and the
     * two loops cost n, not n^2.
     *
     * A run the engine abandons holds no success (abandonsShortRuns()): the
     * sets of items it stands at after each character are read from every
     * item after the first loop, as long as some continuation rejects them,
     * beside the items of that loop that read the same characters. The two
     * loops are apart when no later way out of the first leads to a loop
     * while the run stands in the second one, or on the stretch into it, and
     * one continuation rejects both.
     *
     * @throws ModelLimitException
     */
    private function triesOneRun(int $item, int $other): bool
    {
        $loops = $this->loopItems();
        $first = $loops[$item] ?? null;
        $second = $loops[$other] ?? null;
        if (null === $first || null === $second || $first === $second || !$this->successesAreCertain()) {
            return false;
        }

        $inside = array_fill_keys(array_keys($loops, $first, true), true);
        $further = array_diff_key($loops, $inside);
        $target = array_fill_keys(array_keys($loops, $second, true), true);
        $before = $this->leadingTo($target, []);
        $into = $this->leadingTo($target, $loops);
        $queue = [];
        foreach ($inside as $member => $_) {
            foreach ($this->automaton->successors[$member] as $after) {
                if (!isset($inside[$after])) {
                    $queue[$after] ??= [[$after => true], $inside];
                }
            }
        }

        $queue = array_values($queue);
        $seen = [];
        for ($head = 0; $head < \count($queue); $head++) {
            [$run, $loop] = $queue[$head];
            for ($class = 0; $class < $this->automaton->classCount(); $class++) {
                $still = $this->automaton->stepSet($loop, $class) ?? [];
                $next = [] === $still ? null : $this->automaton->stepSet($run, $class);
                if (null === $next || [] === array_intersect_key($next, $before) || null === $this->rejectingSuffix($next)) {
                    continue;
                }

                if ([] !== array_intersect_key($next, $into)) {
                    foreach (array_diff_key($still, $inside) as $after => $_) {
                        if ($this->runsTogether($next, [$after => true], $further)) {
                            return false;
                        }
                    }
                }

                $still = array_intersect_key($still, $inside);
                $key = self::key($next).'|'.self::key($still);
                if ([] === $still || isset($seen[$key])) {
                    continue;
                }

                if (\count($seen) >= self::MAX_ABANDONED_RUN_SETS) {
                    return false;
                }

                $seen[$key] = true;
                $queue[] = [$next, $still];
            }
        }

        return true;
    }

    /**
     * Whether some input leads the later run to a loop while the older one
     * stands, with a continuation that rejects both; true too when more sets
     * than the reading allows would tell.
     *
     * @param array<int, true> $older
     * @param array<int, true> $later
     * @param array<int, int>  $loops the items the later run may loop at
     *
     * @throws ModelLimitException
     */
    private function runsTogether(array $older, array $later, array $loops): bool
    {
        $queue = [[$older, $later]];
        $seen = [];
        for ($head = 0; $head < \count($queue); $head++) {
            [$older, $later] = $queue[$head];
            if ([] !== array_intersect_key($later, $loops)) {
                return true;
            }

            for ($class = 0; $class < $this->automaton->classCount(); $class++) {
                $on = $this->automaton->stepSet($later, $class) ?? [];
                $next = [] === $on ? [] : $this->automaton->stepSet($older, $class) ?? [];
                $both = $next + $on;
                ksort($both);
                $key = self::key($next).'|'.self::key($on);
                if ([] === $next || isset($seen[$key]) || null === $this->rejectingSuffix($both)) {
                    continue;
                }

                if (\count($seen) >= self::MAX_ABANDONED_RUN_SETS) {
                    return true;
                }

                $seen[$key] = true;
                $queue[] = [$next, $on];
            }
        }

        return false;
    }

    /**
     * The items, with those that lead to them through items that are not
     * among the barred ones.
     *
     * @param array<int, true> $items
     * @param array<int, int>  $barred
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>
     */
    private function leadingTo(array $items, array $barred): array
    {
        do {
            $size = \count($items);
            foreach ($this->automaton->successors as $item => $successors) {
                $this->budget->step();
                if (!isset($items[$item]) && !isset($barred[$item]) && [] !== array_intersect_key(array_fill_keys($successors, true), $items)) {
                    $items[$item] = true;
                }
            }
        } while ($size !== \count($items));

        return $items;
    }

    /**
     * Whether every run abandoned after an item of the strongly connected
     * component reads it on a bounded stretch, in no more ways than an
     * acyclic stretch may, each way the attempt enters it at once
     * (checkWays()) read again with each.
     *
     * @param list<int> $members
     *
     * @throws ModelLimitException
     */
    private function runsShortInside(array $members): bool
    {
        if (!$this->counted) {
            $this->checkWays();
        }

        // Counted as one list at once, the search reads every input one way:
        // no loop of it is read in two.
        if (null === $this->stretches || null === $this->counts) {
            return false;
        }

        [$before, $rounds, , , $loops] = $this->stretches;
        $loop = $loops[$members[0]] ?? -1;
        [, , $entering] = $this->multiply($before, $rounds, ...$this->counts);
        $into = $entering[$loop] ?? 1;
        $inside = array_fill_keys($members, true);
        $heights = [];
        $outs = [];
        foreach ($members as $member) {
            $after = array_fill_keys($this->automaton->successors[$member], true);
            ksort($after);
            $height = $this->runInside($after, $inside, $heights);
            if (null === $height || $into * $this->waysInside($member, $inside, $height, $loop, $outs) > self::MAX_ACYCLIC_AMBIGUITY) {
                return false;
            }
        }

        return true;
    }

    /**
     * The most characters a run some continuation rejects reads inside the
     * loop after the set, -1 when it is not such a run; null when a cycle of
     * such sets keeps it inside, or when more sets than the reading allows
     * would tell. Depth first, each set met kept with its answer, null while
     * it is on the way to the current one.
     *
     * @param array<int, true>        $items
     * @param array<int, true>        $inside  the items of the loop
     * @param array<string, int|null> $heights
     *
     * @throws ModelLimitException
     */
    private function runInside(array $items, array $inside, array &$heights): ?int
    {
        $key = self::key($items);
        if (\array_key_exists($key, $heights)) {
            return $heights[$key];
        }

        if (\count($heights) >= self::MAX_ABANDONED_RUN_SETS) {
            return null;
        }

        if ([] === array_intersect_key($items, $inside) || null === $this->rejectingSuffix($items)) {
            return $heights[$key] = -1;
        }

        $heights[$key] = null;
        $height = 0;
        for ($class = 0; $class < $this->automaton->classCount(); $class++) {
            $next = $this->automaton->stepSet($items, $class);
            $below = null === $next ? -1 : $this->runInside($next, $inside, $heights);
            if (null === $below) {
                return null;
            }

            $height = max($height, $below + 1);
        }

        return $heights[$key] = $height;
    }

    /**
     * The paths a run abandoned after the item tries, at most: through the
     * items of the loop over that many characters, and out of the loop after
     * the item and each of them that reads, every path on after one way out
     * (outOf()). The items the run stands at last read nothing more: a
     * character they read would keep it inside.
     *
     * @param array<int, true> $inside the items of the loop
     * @param array<int, int>  $outs   the paths after one way out of each item, once counted
     *
     * @param-out array<int, int> $outs
     *
     * @throws ModelLimitException
     */
    private function waysInside(int $item, array $inside, int $characters, int $loop, array &$outs): int
    {
        $limit = self::MAX_ACYCLIC_AMBIGUITY + 1;
        $current = [$item => 1];
        $ways = 0;
        for ($read = 0; $read <= $characters; $read++) {
            $next = [];
            foreach ($current as $from => $count) {
                $outs[$from] ??= $this->outOf($from, $loop);
                $ways = min($limit, $ways + $count * $outs[$from]);
                foreach ($this->routesOf($from) as $successor => $routes) {
                    if (isset($inside[$successor])) {
                        $next[$successor] = min($limit, ($next[$successor] ?? 0) + $count * $routes);
                    }
                }
            }

            $current = $next;
            $ways = min($limit, $ways + array_sum($current));
        }

        return $ways;
    }

    /**
     * The most paths tried at once after one way out of an item of a loop:
     * the stretch out of it, as checkWays() counts it, the routes that die
     * after the item included, and the stretches out of the loops after it,
     * one way reaching it; past the margin, counted sharper.
     *
     * @throws ModelLimitException
     */
    private function outOf(int $item, int $loop): int
    {
        [, $rounds, , , $loops] = $this->stretches ?? [1, [], [], [], []];
        // The stretches out of a loop stand in the order of its items.
        $index = 0;
        foreach ($loops as $member => $component) {
            if ($member === $item) {
                break;
            }

            if ($component === $loop) {
                $index++;
            }
        }

        do {
            $exits = $this->counts[1] ?? [];
            [, $most] = $this->multiply(1, $rounds, [$exits[$loop][$index] ?? [[], []]], $exits);
        } while ($most > self::MAX_ACYCLIC_AMBIGUITY && $this->sharpen());

        return $most;
    }

    /**
     * The items of every strongly connected component that goes round, by
     * that component.
     *
     * @return array<int, int>
     */
    private function loopItems(): array
    {
        $loops = [];
        foreach ($this->fullComponents ?? [] as $index => $members) {
            if (\count($members) > 1 || \in_array($members[0], $this->automaton->successors[$members[0]], true)) {
                $loops += array_fill_keys($members, $index);
            }
        }

        return $loops;
    }

    /**
     * The epsilon paths to each item of a list, a list holding an item twice
     * at most: those reaching one more often, counted apart.
     *
     * @param list<int>       $list
     * @param array<int, int> $folded
     *
     * @return array<int, int>
     */
    private static function routes(array $list, array $folded): array
    {
        $routes = array_count_values($list);

        return [] === $folded ? $routes : array_replace($routes, $folded);
    }

    /**
     * The epsilon paths from a reading item to each item after it.
     *
     * @return array<int, int>
     */
    private function routesOf(int $item): array
    {
        return $this->routesFrom[$item] ??= self::routes($this->automaton->successors[$item], $this->automaton->routes[$item] ?? []);
    }

    /**
     * The routes from a reading item through each mark, keyed apart from
     * the items (marks()).
     *
     * @return array<int, int>
     */
    private function marksOf(int $item): array
    {
        return $this->marksFrom[$item] ??= self::marks($this->automaton->markRoutes[$item] ?? []);
    }

    /**
     * The lookaround read in place a cyclic component lies in, null for the
     * search itself: a component never leaves one, whose body ends nowhere.
     */
    private function lookaroundOf(int $component): ?int
    {
        return $this->automaton->pnfa->insideLookaround[$this->automaton->states[$this->cyclic[$component][0]]] ?? null;
    }

    /**
     * Whether a cyclic component goes round a loop of the pattern, not only
     * one the model made of a bounded repeat.
     */
    private function loopsOwn(int $component): bool
    {
        foreach ($this->cyclic[$component] as $item) {
            foreach ($this->automaton->successors[$item] as $index => $successor) {
                if (($this->component[$successor] ?? null) === $component && 0 !== ($this->automaton->edges[$item][$index] & ItemAutomaton::EDGE_LOOP)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The worse of two polynomial verdicts, the second over every item: the
     * higher degree; at a tie, a witnessed exact one.
     *
     * @param Verdict|null $first
     * @param Verdict|null $second
     *
     * @return Verdict|null
     */
    private static function worse(?array $first, ?array $second): ?array
    {
        if (null === $first || null === $second) {
            return $first ?? $second;
        }

        // An unwitnessed link over every item is a branch tried and abandoned
        // around a loop; chains inside one component are not counted, so its
        // degree is a floor: no proven degree stands beside it.
        if (null !== $second['unwitnessed']) {
            return $second;
        }

        if (($first['degree'] ?? 0) !== ($second['degree'] ?? 0)) {
            return ($first['degree'] ?? 0) > ($second['degree'] ?? 0) ? $first : $second;
        }

        $firstExact = !$first['approximated'] && null === $first['unwitnessed'];

        return $firstExact ? $first : $second;
    }

    /**
     * An acyclic stretch read in more ways than the cap, written out copies
     * or nested options, costs PCRE that many tries per input: out of the
     * model, whose classes speak of growth with the input.
     *
     * @throws ModelLimitException
     */
    private function checkAcyclicAmbiguity(): void
    {
        $automaton = $this->automaton;
        $cyclic = $this->component;
        $starts = [];
        foreach ($automaton->initials as $start) {
            $starts[] = $start['items'];
        }

        foreach ($this->cyclic as $members) {
            $exits = [];
            foreach ($members as $member) {
                foreach ($automaton->successors[$member] as $successor) {
                    if (!isset($cyclic[$successor])) {
                        $exits[] = $successor;
                    }
                }
            }

            $starts[] = array_values(array_unique($exits));
        }

        // The paths through the acyclic part, whatever they read, bound the
        // paths that read one input: under the cap, nothing to count.
        $paths = [];
        $within = true;
        foreach ($starts as $items) {
            $total = 0;
            foreach ($items as $item) {
                if (!$automaton->isFinal($item) && !isset($cyclic[$item])) {
                    $total = min(self::MAX_ACYCLIC_AMBIGUITY + 1, $total + $this->pathsFrom($item, $cyclic, $paths));
                }
            }

            $within = $within && $total <= self::MAX_ACYCLIC_AMBIGUITY;
        }

        if ($within) {
            return;
        }

        // When no list of items holds two reading the same class, every input
        // is read one way at most: nothing to count.
        $lists = $starts;
        for ($item = 0; $item < $this->size; $item++) {
            if (!$automaton->isFinal($item) && !isset($cyclic[$item])) {
                $lists[] = $automaton->successors[$item];
            }
        }

        $ambiguous = false;
        foreach ($lists as $list) {
            $union = null;
            foreach ($list as $item) {
                if ($automaton->isFinal($item) || isset($cyclic[$item])) {
                    continue;
                }

                $mask = $automaton->masks[$item];
                if (null !== $union && !ItemAutomaton::isEmpty($union & $mask)) {
                    $ambiguous = true;

                    break 2;
                }

                $union = null === $union ? $mask : $union | $mask;
            }
        }

        if (!$ambiguous) {
            return;
        }

        // The classes each item reads, once.
        $reading = [];
        for ($item = 0; $item < $this->size; $item++) {
            if ($automaton->isFinal($item) || isset($cyclic[$item])) {
                continue;
            }

            $reading[$item] = [];
            for ($class = 0; $class < $automaton->classCount(); $class++) {
                if (ItemAutomaton::has($automaton->masks[$item], $class)) {
                    $reading[$item][] = $class;
                }
            }
        }

        foreach ($starts as $items) {
            $vector = [];
            foreach ($items as $item) {
                if (isset($reading[$item])) {
                    $vector[$item] = ($vector[$item] ?? 0) + 1;
                }
            }

            $queue = [] === $vector ? [] : [$vector];
            $seen = [];
            for ($head = 0; $head < \count($queue); $head++) {
                $current = $queue[$head];
                if (array_sum($current) > self::MAX_ACYCLIC_AMBIGUITY) {
                    throw ModelLimitException::outOfModel(\sprintf('An acyclic stretch read in more than %d ways', self::MAX_ACYCLIC_AMBIGUITY));
                }

                // Every class's next vector, in one pass over the items.
                $nexts = [];
                foreach ($current as $item => $count) {
                    $this->budget->step(1 + \count($reading[$item]));
                    foreach ($reading[$item] as $class) {
                        foreach ($automaton->successors[$item] as $successor) {
                            if (isset($reading[$successor])) {
                                $nexts[$class][$successor] = min(self::MAX_ACYCLIC_AMBIGUITY + 1, ($nexts[$class][$successor] ?? 0) + $count);
                            }
                        }
                    }
                }

                foreach ($nexts as $next) {
                    ksort($next);
                    $key = implode(',', array_keys($next)).'|'.implode(',', $next);
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $queue[] = $next;
                    }
                }
            }
        }
    }

    /**
     * How many paths start at the item and stay in the acyclic part, capped
     * just past the most ways allowed.
     *
     * @param array<int, int> $cyclic
     * @param array<int, int> $paths  the counts found so far
     *
     * @param-out array<int, int> $paths
     */
    private function pathsFrom(int $item, array $cyclic, array &$paths): int
    {
        if (isset($paths[$item])) {
            return $paths[$item];
        }

        // The item and every item after it; a cycle never meets here, as the
        // cyclic items are left out.
        /** @var list<array{int, bool}> $stack */
        $stack = [[$item, false]];
        while ([] !== $stack) {
            [$current, $expanded] = array_pop($stack);
            if (isset($paths[$current])) {
                continue;
            }

            $next = array_filter(
                $this->automaton->successors[$current],
                fn (int $successor): bool => !$this->automaton->isFinal($successor) && !isset($cyclic[$successor]),
            );
            if (!$expanded) {
                $stack[] = [$current, true];
                foreach ($next as $successor) {
                    if (!isset($paths[$successor])) {
                        $stack[] = [$successor, false];
                    }
                }

                continue;
            }

            $this->budget->step(1 + \count($next));
            $count = 1;
            foreach ($next as $successor) {
                $count = min(self::MAX_ACYCLIC_AMBIGUITY + 1, $count + ($paths[$successor] ?? 0));
            }

            $paths[$current] = $count;
        }

        return $paths[$item] ?? 1;
    }

    /**
     * The verdict of a witnessed ambiguity, at the offset of the item its
     * pump goes round, with the place of the loop the pump goes round:
     * the outermost one its paths go back into.
     *
     * @param Witness  $witness
     * @param int|null $loop       the outermost loop the pump's paths go back into; null for none
     * @param bool     $abstracted whether the pump rests only on loops the model
     *                             made of bounded repeats, through exact sets
     * @param int|null $abandoned  the item of the second loop of a polynomial link
     *
     * @return Verdict
     */
    private function verdict(RedosComplexity $complexity, ?int $degree, int $state, array $witness, bool $crosses, ?int $loop, bool $abstracted = false, ?int $abandoned = null): array
    {
        $span = null === $loop ? null : $this->automaton->pnfa->loopSpans[$loop] ?? null;

        return ['complexity' => $complexity, 'degree' => $degree, ...$witness, 'approximated' => $crosses, 'abstracted' => $abstracted, 'unwitnessed' => null, 'offset' => $this->automaton->offsetOf($state), 'state' => $state, 'abandoned' => $abandoned, 'loop' => $span];
    }

    /**
     * The outer of two loops a path goes back into: a loop holding another
     * is numbered before it. Null stands for no loop.
     */
    private static function outermost(?int $loop, ?int $other): ?int
    {
        return null === $loop || null === $other ? $loop ?? $other : min($loop, $other);
    }

    /**
     * The exponential verdict of the first pump whose paths cross a
     * lookaround, or an atomic body kept with every way through it, on whose
     * witness the engine pays the cost of its class, with the first suffix
     * it pays it on to publish; null when it pays none, or when no engine is
     * asked. The model reads each lookaround as holding wherever the pump
     * goes, and each body every way: its witness is a candidate only. Where
     * the engine leaves no pump two ways, each item read in a loop adds one
     * to the degree at most, those of the lookarounds too: its count of the
     * steps of the whole search is the proof once it is past what a
     * polynomial of that degree could take (WitnessCost::outgrows()). The
     * items outside loops, the copies of a bounded repeat above all, add
     * ways until the pumps fill them: only the pumps after are compared.
     * A few distinct witnesses are asked at most, each run within the match
     * limits of the check.
     *
     * @param list<array{int, list<string>, int|null}> $candidates each pump's state, labels and outermost loop
     * @param int                                      $looped     the characters written in lookarounds that hold a loop
     * @param int                                      $looking    those written in every lookaround
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    private function paidOnTheEngine(array $candidates, int $looped, int $looking): ?array
    {
        $check = $this->check;
        if (null === $check?->cost || [] === $candidates) {
            return null;
        }

        $unicode = $this->automaton->pnfa->unicode;
        $degree = $this->heaviestPath(static fn (int $items, bool $isCyclic): int => $isCyclic ? $items : 0) + $looped;
        $read = $this->heaviestPath(static fn (int $items): int => $items) + $looking;
        $asked = [];
        // The witness the model builds, its lookarounds taken to hold: the
        // engine is asked about the whole search, not about each attempt.
        $this->check = null;

        try {
            foreach ($candidates as [$state, $labels, $outer]) {
                $witness = $this->witness($state, $this->pumps($labels));
                if (null === $witness) {
                    continue;
                }

                $prefix = Utf8::encode($witness['prefix'], $unicode);
                $pump = Utf8::encode($witness['pump'], $unicode);
                $start = \strlen(Utf8::encode(\array_slice($witness['prefix'], 0, $witness['before']), $unicode));
                $filled = (int) ceil($read / \count($witness['pump']));
                foreach (array_unique([$witness['published'], $witness['suffix'], ...$witness['alternatives']], \SORT_REGULAR) as $suffix) {
                    $key = implode(',', [...$witness['prefix'], -1, ...$witness['pump'], -1, ...$suffix, $witness['withoutMatches'] ? -1 : -2]);
                    if (isset($asked[$key])) {
                        continue;
                    }

                    if (\count($asked) >= self::MAX_ENGINE_WITNESSES) {
                        return null;
                    }

                    $asked[$key] = true;

                    try {
                        $outgrows = $check->cost->on($prefix, $pump, Utf8::encode($suffix, $unicode), $witness['withoutMatches'], $start)->outgrows($degree, $filled);
                    } catch (ModelLimitException) {
                        // Nothing more is asked of the engine.
                        return null;
                    }

                    if ($outgrows) {
                        $witness['published'] = $suffix;

                        return $this->verdict(RedosComplexity::Exponential, null, $state, $witness, false, $outer);
                    }
                }
            }
        } finally {
            $this->check = $check;
        }

        return null;
    }

    /**
     * @return Verdict
     */
    private function unwitnessed(RedosComplexity $complexity, ?int $degree, int $state): array
    {
        $this->unwitnessedItems[$this->automaton->offsetOf($state)] ??= $state;

        return [
            'complexity' => $complexity,
            'degree' => $degree,
            'before' => 0,
            'prefix' => [],
            'pump' => [],
            'suffix' => [],
            'alternatives' => [],
            'published' => [],
            'withoutMatches' => false,
            'approximated' => false,
            'abstracted' => false,
            'unwitnessed' => $this->automaton->offsetOf($state),
            'offset' => $this->automaton->offsetOf($state),
            'state' => $state,
            'abandoned' => null,
            'loop' => null,
        ];
    }

    /**
     * Whether no witness can exist for an ambiguity of the item: after it
     * reads, every continuation is accepted, on paths the model reads as the
     * engine does, or every run abandoned inside its loop is bounded
     * (abandonsShortRuns()), or the engine, once it reads the item,
     * succeeds or gives it back before it reads on
     * (ItemAutomaton::succeedsOnceRead()). A bounded repeat read as
     * unbounded, or an atomic body kept with every way through it, widens
     * what succeeds: "[^x]{0,20}(?:x|\z)" read as "[^x]*(?:x|\z)" accepts
     * whatever follows, where the engine fails once twenty characters are
     * not enough.
     *
     * The end of the subject right after the item may reject
     * (acceptsEveryCharacter(), acceptsEveryCharacterExactly()): every
     * round of the ambiguity reads the item, and the first time the engine
     * reads it with a character left, it succeeds there. Only the last
     * character may be read by it on a path that fails: "^" under m after
     * the newline a loop reads last gives it back and holds before it,
     * "/\A(?:\n|\n)+^/m"; the dot of "/^(?:a|a)+[^x]{0,20}./s" reads the "a"
     * the loop gives back.
     */
    private function disproved(int $state): bool
    {
        if (isset($this->shortRuns[$state]) || $this->automaton->succeedsOnceRead($state)) {
            return true;
        }

        $after = $this->automaton->exactSuccessors($state);
        ksort($after);

        return $this->widens ? $this->acceptsEveryCharacterExactly($after) : $this->acceptsEveryCharacter($after);
    }

    /**
     * Whether every continuation of the set that reads one character at
     * least is accepted: after each class, a success, or a set no
     * continuation rejects, the end of the subject included.
     *
     * @param array<int, true> $items
     *
     * @throws ModelLimitException
     */
    private function acceptsEveryCharacter(array $items): bool
    {
        $automaton = $this->automaton;
        for ($class = 0; $class < $automaton->classCount(); $class++) {
            $next = $automaton->stepSet($items, $class);
            if (null !== $next && null !== $this->rejectingSuffix($next)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same on paths the model reads as the engine does
     * (ItemAutomaton::stepExactly()), where it widens what the pattern
     * reads.
     *
     * @param array<int, true> $items
     *
     * @throws ModelLimitException
     */
    private function acceptsEveryCharacterExactly(array $items): bool
    {
        $automaton = $this->automaton;
        for ($class = 0; $class < $automaton->classCount(); $class++) {
            $next = $automaton->stepExactly($items, $class);
            if (null !== $next && !$this->acceptsEverythingExactly($next)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every continuation of the set is accepted on paths the model
     * reads as the engine does (ItemAutomaton::stepExactly()), the end of the
     * subject included.
     *
     * @param array<int, true> $items
     *
     * @throws ModelLimitException
     */
    private function acceptsEverythingExactly(array $items): bool
    {
        $automaton = $this->automaton;
        $origin = self::key($items);
        $queue = [$items];
        $seen = [$origin => true];
        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            $current = $queue[$head];
            if (!$automaton->acceptsAtEnd($current)) {
                return false;
            }

            for ($class = 0; $class < $automaton->classCount(); $class++) {
                $next = $automaton->stepExactly($current, $class);
                if (null === $next || isset($seen[$key = self::key($next)])) {
                    continue;
                }

                $seen[$key] = true;
                $queue[] = $next;
            }
        }

        return true;
    }

    /**
     * @param list<int> $classes
     *
     * @return list<int>
     */
    private function representativesOf(array $classes): array
    {
        $characters = [];
        foreach ($classes as $class) {
            $characters[] = $this->automaton->representatives[$class];
        }

        return $characters;
    }

    /**
     * The states of a component with two distinct paths back to themselves
     * on one word, and the labels of that word: the pairs of states a word
     * leads to from the same state, where a strongly connected set of pairs
     * holds both a state paired with itself and two paths that split.
     *
     * @param list<int> $members
     *
     * @return \Generator<int, array{int, list<string>, bool, bool, bool, int|null}>
     */
    private function exponentialCandidates(array $members): \Generator
    {
        $key = implode(',', $members);
        foreach ($this->splittingComponents($members) as [$diagonal, $within]) {
            $this->splitting[$key] = true;
            foreach ($diagonal as $state) {
                $cycle = $this->splittingCycle($state, $within);
                if (null !== $cycle) {
                    yield [$state, ...$cycle];
                }
            }
        }

        $this->splitting[$key] ??= false;
    }

    /**
     * Whether a state of the component has two distinct paths back to itself
     * on one word.
     *
     * @param list<int> $members
     */
    private function splits(array $members): bool
    {
        return $this->splitting[implode(',', $members)] ??= $this->splittingComponents($members)->valid();
    }

    /**
     * The strongly connected sets of pairs of states a word leads to from
     * the same state that hold both a state paired with itself and two paths
     * that split: each is an exponential ambiguity, the states paired with
     * themselves listed.
     *
     * @param list<int> $members
     *
     * @return \Generator<int, array{list<int>, array<int, true>}>
     */
    private function splittingComponents(array $members): \Generator
    {
        $automaton = $this->automaton;
        $size = $this->size;
        $inside = array_fill_keys($members, true);

        /** @var array<int, list<int>> $edges */
        $edges = [];
        /** @var array<int, true> $splits */
        $splits = [];
        $queue = [];
        foreach ($members as $state) {
            $node = $state * $size + $state;
            $edges[$node] = [];
            $queue[] = $node;
        }

        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            $node = $queue[$head];
            $left = intdiv($node, $size);
            $right = $node % $size;
            foreach ($automaton->successors[$left] as $leftIndex => $nextLeft) {
                if (!isset($inside[$nextLeft])) {
                    continue;
                }

                foreach ($automaton->successors[$right] as $rightIndex => $nextRight) {
                    // From a state paired with itself, each pair of paths once.
                    if (!isset($inside[$nextRight]) || ($left === $right && $leftIndex > $rightIndex)) {
                        continue;
                    }

                    $this->budget->step();
                    if (ItemAutomaton::isEmpty($automaton->masks[$nextLeft] & $automaton->masks[$nextRight])) {
                        continue;
                    }

                    $next = $nextLeft * $size + $nextRight;
                    $edges[$node][] = $next;
                    if ($left === $right && $leftIndex !== $rightIndex) {
                        $splits[$next] = true;
                    }

                    if (!isset($edges[$next])) {
                        $edges[$next] = [];
                        $queue[] = $next;
                    }
                }
            }
        }

        if ([] === $splits) {
            return;
        }

        foreach (StronglyConnectedComponents::of($edges, $this->budget)->components as $component) {
            $diagonal = [];
            $split = false;
            foreach ($component as $node) {
                $left = intdiv($node, $size);
                if ($left === $node % $size) {
                    $diagonal[] = $left;
                } else {
                    $split = true;
                }

                $split = $split || isset($splits[$node]);
            }

            if ([] === $diagonal || !$split) {
                continue;
            }

            sort($diagonal);
            yield [$diagonal, array_fill_keys($component, true)];
        }
    }

    /**
     * The labels of the shortest word on which the state has two distinct
     * paths back to itself, through the given pairs only, and whether either
     * path reads inside an over-approximated atomic body.
     *
     * @param array<int, true> $within
     *
     * @return array{list<string>, bool, bool, bool, int|null}|null
     */
    private function splittingCycle(int $state, array $within): ?array
    {
        return $this->cycleThrough($state, $within);
    }

    /**
     * @param array<int, true> $within
     *
     * @return array{list<string>, bool, bool, bool, int|null}|null the labels,
     *                                                              whether a path
     *                                                              crosses an
     *                                                              over-approximated
     *                                                              atomic body,
     *                                                              whether it goes
     *                                                              back into a loop
     *                                                              of the pattern,
     *                                                              and into no
     *                                                              bounded repeat
     *                                                              read as
     *                                                              unbounded,
     *                                                              whether it
     *                                                              crosses a
     *                                                              lookaround, and
     *                                                              the outermost
     *                                                              loop either path
     *                                                              goes back into
     */
    private function cycleThrough(int $state, array $within): ?array
    {
        $automaton = $this->automaton;
        $size = $this->size;
        $origin = (($state * $size + $state) * 2) * 2;
        // A cycle through a loop of the pattern first; one through the
        // model's loops only when there is none.
        $target = (($state * $size + $state) * 2 + 1) * 2 + 1;
        $fallback = $target - 1;
        $found = null;
        $parents = [$origin => null];
        // Whether the way to each pair goes back into a bounded repeat read
        // as unbounded: past its bound, the engine takes no more copies,
        // whatever loop inside it, or beside it, the other path goes round.
        // A loop of the pattern around the cycle starts the count again at
        // each of its rounds: the cycle whose outermost loop is one goes
        // round without end.
        $bounded = [$origin => false];
        $queue = [[$state, $state, 0, 0, $automaton->isApproximated($state), false, null]];

        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            [$left, $right, $diverged, $real, $crosses, $lookaround, $outer] = $queue[$head];
            $key = (($left * $size + $right) * 2 + $diverged) * 2 + $real;
            $label = $automaton->masks[$left] & $automaton->masks[$right];

            foreach ($automaton->successors[$left] as $leftIndex => $nextLeft) {
                foreach ($automaton->successors[$right] as $rightIndex => $nextRight) {
                    if (!isset($within[$nextLeft * $size + $nextRight])) {
                        continue;
                    }

                    $this->budget->step();
                    $edge = $automaton->edges[$left][$leftIndex] | $automaton->edges[$right][$rightIndex];
                    $split = 1 === $diverged || ($left === $right && $leftIndex !== $rightIndex) ? 1 : 0;
                    $loop = 1 === $real || 0 !== ($edge & ItemAutomaton::EDGE_LOOP) ? 1 : 0;
                    $next = (($nextLeft * $size + $nextRight) * 2 + $split) * 2 + $loop;
                    if (\array_key_exists($next, $parents)) {
                        continue;
                    }

                    $parents[$next] = [$key, $label];
                    $bounded[$next] = $bounded[$key] || 0 !== ($edge & ItemAutomaton::EDGE_ABSTRACTED);
                    $crossing = $crosses || 0 !== ($edge & ItemAutomaton::EDGE_ATOMIC) || $automaton->isApproximated($nextLeft) || $automaton->isApproximated($nextRight);
                    $looking = $lookaround || 0 !== ($edge & ItemAutomaton::EDGE_LOOKAROUND);
                    $outermost = self::outermost(self::outermost($outer, $automaton->outerLoops[$left][$leftIndex] ?? null), $automaton->outerLoops[$right][$rightIndex] ?? null);
                    if ($next === $target) {
                        return [$this->labels($parents, $target), $crossing, !$bounded[$next] || (null !== $outermost && !isset($automaton->pnfa->abstractedLoops[$outermost])), $looking, $outermost];
                    }

                    if ($next === $fallback) {
                        $found ??= [$this->labels($parents, $fallback), $crossing, false, $looking, $outermost];
                    }

                    $queue[] = [$nextLeft, $nextRight, $split, $loop, $crossing, $looking, $outermost];
                }
            }
        }

        return $found;
    }

    /**
     * The worst polynomial, the components a certain success separates set:
     * chains across them, then the search over every item, whose components
     * are given: the loops of a branch PCRE tries and abandons before a
     * certain success count toward the degree.
     *
     * @param list<list<int>> $cyclic
     * @param array<int, int> $component
     * @param bool            $exact     whether only an exact pump with a witness counts
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    private function polynomials(array $cyclic, array $component, bool $exact = false): ?array
    {
        $split = $this->polynomial($exact);
        $separated = $this->cyclic;
        $this->cyclic = $cyclic;
        $this->component = $component;
        if ($separated === $cyclic) {
            return $split;
        }

        // Only a component a certain success split or removed holds anything
        // new: the links touching it, a branch tried and abandoned around it.
        $kept = array_fill_keys(array_map(static fn (array $members): string => implode(',', $members), $separated), true);
        $this->onlyWithin = [];
        foreach ($cyclic as $index => $members) {
            if (!isset($kept[implode(',', $members)])) {
                $this->onlyWithin[$index] = true;
            }
        }

        $whole = $this->polynomial($exact);
        $this->onlyWithin = null;

        return self::worse($split, $whole);
    }

    /**
     * @param bool $exact whether only an exact pump with a witness counts
     *
     * @return Verdict|null
     */
    private function polynomial(bool $exact): ?array
    {
        $links = $this->links($exact);
        $longest = [];
        $best = null;
        $bestDegree = 0;
        $unwitnessed = null;
        $costly = [];
        foreach ($links as $from => $targets) {
            foreach ($targets as $to => $link) {
                $costly[$from][$to] = $link[0];
                $degree = ($from === $to ? $this->loopsAtMost($to) : 2) + $this->longestChain($to, $links, $longest);
                $witnessed = 0;
                for ($tried = 1; null !== $link; $tried++) {
                    [$state, $labels, $crosses, $real, $lookaround, $end, $outer] = $link;
                    $inexact = $crosses || !$real;
                    if (null !== $best && ($degree < $bestDegree || ($degree === $bestDegree && !$best['approximated']))) {
                        continue 2;
                    }

                    // An exact pump wins a tie with an approximated one, and
                    // the next link may have one.
                    $loses = $inexact && ($exact || $degree === $bestDegree);

                    // The links of the chain may read different words: a pump
                    // shows the degree of the chain its own word drives, and
                    // the pumps are tried from the highest.
                    $byDegree = $lookaround || $loses ? [] : $this->pumpsByDegree($this->pumps($labels), $end, $degree);
                    if ([] !== $byDegree && array_key_first($byDegree) < $degree) {
                        $byDegree = $this->withChainedPumps($byDegree, $state, $end, $to, $links, $longest, $degree);
                    }

                    foreach ($byDegree as $pumpDegree => $pumps) {
                        if (null !== $best && ($pumpDegree < $bestDegree || ($pumpDegree === $bestDegree && ($inexact || !$best['approximated'])))) {
                            break;
                        }

                        $witness = $this->witness($state, $pumps) ?? $this->witness($state, $pumps, $end);
                        if (null !== $witness) {
                            $witnessed = $pumpDegree;
                            $best = $this->verdict(RedosComplexity::Polynomial, $witnessed, $state, $witness, $inexact, $outer, false, $end);
                            $bestDegree = $witnessed;

                            break 2;
                        }
                    }

                    // The runs tried and abandoned in the second loop are
                    // bounded: the link costs nothing.
                    if (1 === $tried && ($this->abandonsShortRuns($end) || $this->triesOneRun($state, $end))) {
                        unset($costly[$from][$to]);

                        continue 2;
                    }

                    // Another state of the first loop, or another word, may
                    // have the witness this link has not: under m and s, the
                    // "$" of "^x.*?a([^!]*)$" holds before a newline of the
                    // run, not before an "a".
                    if ($tried >= self::MAX_LINKS) {
                        break;
                    }

                    $link = $this->linkBetween($from, $to, $exact, [$state, $end]);
                }

                if ($witnessed < $degree && (null === $unwitnessed || $degree > $unwitnessed[0])) {
                    $unwitnessed = [$degree, $targets[$to][0]];
                }
            }
        }

        if (!$exact && null !== $best) {
            $known = [];
            foreach (array_keys($costly) as $from) {
                [$length, $state] = $this->linksInARow($from, $costly, $known);
                if ($length >= max($bestDegree, $unwitnessed[0] ?? 0)) {
                    $unwitnessed = [$length + 1, $state];
                }
            }
        }

        if (!$exact && null !== $unwitnessed && (null === $best || $unwitnessed[0] > $bestDegree)) {
            return $this->unwitnessed(RedosComplexity::Polynomial, $unwitnessed[0], $unwitnessed[1]);
        }

        return $best;
    }

    /**
     * The most links that follow one another from the component on, each
     * from a component the one before it reaches, whatever is read between
     * them, with the state of the last. "^a*a*bc*c*$" has two, on two words:
     * one subject holds both, and their costs multiply, n^3.
     *
     * @param array<int, array<int, int>> $links the state of each link, by component
     * @param array<int, array{int, int}> $known
     *
     * @return array{int, int}
     */
    private function linksInARow(int $component, array $links, array &$known): array
    {
        if (isset($known[$component])) {
            return $known[$component];
        }

        $longest = $known[$component] = [0, 0];
        $seen = array_fill_keys($this->cyclic[$component], true);
        $queue = $this->cyclic[$component];
        $from = [$component => true];
        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            $reached = $this->component[$queue[$head]] ?? null;
            if (null !== $reached) {
                $from[$reached] = true;
            }

            foreach ($this->automaton->successors[$queue[$head]] as $successor) {
                if (!isset($seen[$successor]) && !$this->automaton->isFinal($successor)) {
                    $seen[$successor] = true;
                    $queue[] = $successor;
                }
            }
        }

        foreach (array_keys(array_intersect_key($links, $from)) as $first) {
            $inside = isset($links[$first][$first]) ? $this->loopsAtMost($first) - 1 : 0;
            foreach ($links[$first] as $to => $state) {
                [$after, $last] = $to === $first ? [0, 0] : $this->linksInARow($to, $links, $known);
                $length = $inside + ($to === $first ? 0 : 1) + $after;
                if ($length > $longest[0]) {
                    $longest = [$length, 0 === $after ? $state : $last];
                }
            }
        }

        return $known[$component] = $longest;
    }

    /**
     * Every pair of cyclic components with a polynomial link: a state of the
     * first with a loop on a word, a path on the same word to a state of the
     * second, and a loop there on it, the second no run PCRE2 reads in one
     * step (jumpsToTheEnd()).
     *
     * @param bool $exact whether only the paths the engine takes for sure count
     *
     * @return array<int, array<int, array{int, list<string>, bool, bool, bool, int, int|null}>>
     */
    private function links(bool $exact): array
    {
        $count = \count($this->cyclic);
        if (0 === $count) {
            return [];
        }

        $jumping = [];
        foreach ($this->cyclic as $index => $members) {
            $alphabet = $this->automaton->masks[$members[0]];
            foreach ($members as $member) {
                $alphabet |= $this->automaton->masks[$member];
            }

            $this->alphabets[$index] = $alphabet;
            $jumping[$index] = $this->jumpsToTheEnd($members);
        }

        $reachable = $this->componentReachability($this->alphabets);

        $links = [];
        for ($from = 0; $from < $count; $from++) {
            for ($to = 0; $to < $count; $to++) {
                // A run PCRE2 reads in one step costs the loop before it
                // nothing.
                if ($jumping[$to] || (null !== $this->onlyWithin && !isset($this->onlyWithin[$from]) && !isset($this->onlyWithin[$to]))) {
                    continue;
                }

                // Inside one component, two distinct states count too: a run
                // tried and abandoned at every step of the loop around it.
                if ($from !== $to && !isset($reachable[$from][$to])) {
                    continue;
                }

                if ($from === $to && 2 > \count($this->cyclic[$from])) {
                    continue;
                }

                $link = $this->linkBetween($from, $to, $exact);
                if (null !== $link) {
                    $links[$from][$to] = $link;
                }
            }
        }

        return $links;
    }

    /**
     * @param array<int, array<int, array{int, list<string>, bool, bool, bool, int, int|null}>> $links
     * @param array<int, int>                                                                   $longest
     */
    private function longestChain(int $component, array $links, array &$longest): int
    {
        if (isset($longest[$component])) {
            return $longest[$component];
        }

        // Two components may link both ways through a character the
        // components leave out: a chain never comes back to one it holds.
        $longest[$component] = 0;
        $best = 0;
        foreach ($links[$component] ?? [] as $to => $_) {
            if ($to !== $component) {
                $best = max($best, ($this->loopsOwn($to) ? 1 : 0) + $this->longestChain($to, $links, $longest));
            }
        }

        return $longest[$component] = $best;
    }

    /**
     * The most states a chain holds inside a component: each reads a class
     * the next one reads too.
     */
    private function loopsAtMost(int $component): int
    {
        $masks = $this->automaton->masks;
        $members = $this->cyclic[$component];
        $count = 0;
        foreach ($members as $member) {
            foreach ($members as $other) {
                if ($member !== $other && !ItemAutomaton::isEmpty($masks[$member] & $masks[$other])) {
                    $count++;

                    break;
                }
            }
        }

        return $count;
    }

    /**
     * The pumps of a link by the degree the chain on each one's word
     * reaches, the highest first, none above the degree of the chain of
     * components: the link's two states, then each further state the word
     * leads to and loops on.
     *
     * @param list<list<int>> $pumps
     *
     * @return array<int, list<list<int>>>
     */
    private function pumpsByDegree(array $pumps, int $end, int $degree): array
    {
        $byDegree = [];
        foreach ($pumps as $pump) {
            $chains = [];
            $byDegree[min($degree, 2 + $this->chainOn($pump, $end, $chains))][] = $pump;
        }

        krsort($byDegree);

        return $byDegree;
    }

    /**
     * The pumps of a link, with the words that also read the links after
     * it: each pump followed by a word of each link along the longest
     * chain. In "^.*a.*b.*c$" the first link reads "a" and the second "b":
     * neither word drives the three loops, "ab" does, and the engine pays
     * n^3 on "ab" x n . "\nc". Of the words of each link, the first that
     * keeps the link's state looping on the whole and leading on it to the
     * second state is taken; the whole joins the pumps by the degree its
     * chain reaches.
     *
     * @param array<int, list<list<int>>>                                                       $byDegree the link's own pumps, by degree
     * @param array<int, array<int, array{int, list<string>, bool, bool, bool, int, int|null}>> $links
     * @param array<int, int>                                                                   $longest
     *
     * @return array<int, list<list<int>>>
     */
    private function withChainedPumps(array $byDegree, int $state, int $end, int $component, array $links, array $longest, int $degree): array
    {
        foreach ($byDegree as $pumps) {
            foreach ($pumps as $pump) {
                $word = $pump;
                $current = $component;
                // Down the longest chain, one component shorter at each link.
                while (null !== ($next = self::nextOnChain($links[$current] ?? [], $longest, $longest[$current] ?? 0))) {
                    $joined = null;
                    foreach ($this->pumps($links[$current][$next][1]) as $linkPump) {
                        $read = $this->read([$state => true], [...$word, ...$linkPump]);
                        if (isset($read[$state], $read[$end])) {
                            $joined = [...$word, ...$linkPump];

                            break;
                        }
                    }

                    if (null === $joined) {
                        break;
                    }

                    $word = $joined;
                    $current = $next;
                    // The chains met are the word's own.
                    $chains = [];
                    $byDegree[min($degree, 2 + $this->chainOn($word, $end, $chains))][] = $word;
                }
            }
        }

        krsort($byDegree);

        return $byDegree;
    }

    /**
     * The component a link leads to whose chain is one shorter than the
     * one it leaves: the next on a longest chain, or null at its end.
     *
     * @param array<int, array{int, list<string>, bool, bool, bool, int, int|null}> $targets
     * @param array<int, int>                                                       $longest
     */
    private static function nextOnChain(array $targets, array $longest, int $length): ?int
    {
        if ($length < 1) {
            return null;
        }

        $next = null;
        foreach ($targets as $to => $_) {
            if (($longest[$to] ?? -1) === $length - 1) {
                $next = $to;

                break;
            }
        }

        return $next;
    }

    /**
     * How many states a chain on the pump's word reaches after the state:
     * another cyclic state the word, read once or more from the state,
     * leads to, which loops on the word, is no run PCRE2 reads in one step,
     * and whose continuations do not all succeed, then the states after it.
     *
     * @param list<int>       $pump   classes
     * @param array<int, int> $chains the chain from each state met, for the pump
     */
    private function chainOn(array $pump, int $state, array &$chains): int
    {
        if (isset($chains[$state])) {
            return $chains[$state];
        }

        $chains[$state] = 0;
        $reached = [];
        $current = [$state => true];
        // The states the word read again and again leads to, until they
        // repeat.
        $seen = [];
        while ([] !== $current && !isset($seen[$key = self::key($current)])) {
            $seen[$key] = true;
            $current = $this->read($current, $pump);
            $reached += $current;
        }

        $best = 0;
        foreach ($reached as $next => $_) {
            $nextComponent = $this->component[$next] ?? null;
            if (null === $nextComponent || $next === $state || $this->jumpsToTheEnd($this->cyclic[$nextComponent])
                || $this->disproved($next) || !isset($this->read([$next => true], $pump)[$next])) {
                continue;
            }

            // The copies of a bounded repeat are so many at most: a loop that
            // goes round them alone adds no degree.
            $isOwn = [] === $this->automaton->pnfa->abstractedLoops
                || !isset($this->read([$next => true], $pump, ItemAutomaton::EDGE_LOOKAROUND | ItemAutomaton::EDGE_ATOMIC | ItemAutomaton::EDGE_LOOP)[$next]);
            $best = max($best, ($isOwn ? 1 : 0) + $this->chainOn($pump, $next, $chains));
        }

        return $chains[$state] = $best;
    }

    /**
     * The reading items the word leads to from the items, on the paths the
     * engine takes for sure unless told otherwise: none past a lookaround,
     * which may fail, nor through an atomic body kept with every way
     * through it, where the engine takes the first.
     *
     * @param array<int, true> $items
     * @param list<int>        $word    classes
     * @param int              $avoided what no path goes through (ItemAutomaton::EDGE_*)
     *
     * @return array<int, true>
     */
    private function read(array $items, array $word, int $avoided = ItemAutomaton::EDGE_LOOKAROUND | ItemAutomaton::EDGE_ATOMIC): array
    {
        $automaton = $this->automaton;
        foreach ($word as $class) {
            $next = [];
            foreach ($items as $item => $_) {
                $this->budget->step();
                if ($automaton->isFinal($item) || !ItemAutomaton::has($automaton->masks[$item], $class)) {
                    continue;
                }

                foreach ($automaton->successors[$item] as $index => $successor) {
                    if (0 === ($automaton->edges[$item][$index] & $avoided)) {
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
     * A state of the first component with a loop on a word, a path on the
     * same word to a state of the second one, and a loop there on it: the
     * state, the labels of the word, whether a path reads inside an
     * over-approximated atomic body, whether the loops are the pattern's,
     * whether a path crosses a lookaround, the state of the second, and the
     * outermost loop the first state's path goes back into; null when there
     * is none. Every item on the way reads a class both loops read.
     *
     * @param bool                 $exact whether no path crosses a lookaround, nor reads inside an
     *                                    over-approximated atomic body
     * @param array{int, int}|null $after the two states of the link found before; the first link when
     *                                    null
     *
     * @return array{int, list<string>, bool, bool, bool, int, int|null}|null
     */
    private function linkBetween(int $first, int $second, bool $exact, ?array $after = null): ?array
    {
        $common = $this->alphabets[$first] & $this->alphabets[$second];
        if (ItemAutomaton::isEmpty($common)) {
            return null;
        }

        $from = $this->cyclic[$first];
        $to = $this->cyclic[$second];
        $automaton = $this->automaton;
        $size = $this->size;
        $usable = static fn (int $item): bool => !$automaton->isFinal($item) && !ItemAutomaton::isEmpty($automaton->masks[$item] & $common);

        // The items reading only shared classes: without a path through them
        // from the first component to the second, no link. Inside one
        // component, a link makes two ways back to a state on one word: the
        // second state is a run, looping on itself, or any state of a
        // component that has them.
        $same = $from === $to;
        $starts = array_values(array_filter($from, $usable));
        $between = array_fill_keys($starts, true);
        $any = !$same || $this->splits($from);
        $targets = array_fill_keys(array_values(array_filter(
            $to,
            static fn (int $item): bool => $usable($item) && ($any || \in_array($item, $automaton->successors[$item], true)),
        )), true);
        if ($same) {
            $reached = [] !== $targets;
        }
        $queue = $starts;
        $reached ??= false;
        for ($head = 0; $head < \count($queue) && !$reached; $head++) {
            $this->budget->step();
            foreach ($automaton->successors[$queue[$head]] as $successor) {
                if (isset($between[$successor]) || !$usable($successor)) {
                    continue;
                }

                $between[$successor] = true;
                $queue[] = $successor;
                $reached = $reached || isset($targets[$successor]);
            }
        }

        if (!$reached) {
            return null;
        }

        // Every item reading a shared class may lie between.
        if (!isset($this->usable[$common])) {
            $this->usable[$common] = [];
            for ($item = 0; $item < $size; $item++) {
                if ($usable($item)) {
                    $this->usable[$common][$item] = true;
                }
            }
        }

        $between += $this->usable[$common];

        // A run whose every continuation succeeds is never tried and
        // abandoned: no work in it, whatever comes before.
        foreach ($targets as $end => $_) {
            if ($this->disproved($end)) {
                unset($targets[$end]);
            }
        }

        if ($same && $any && \count($starts) * \count($targets) > self::MAX_PAIRS) {
            throw ModelLimitException::outOfModel('A long loop read in two ways');
        }

        $inFrom = array_fill_keys($starts, true);
        foreach ($starts as $start) {
            foreach ($targets as $end => $_) {
                if (null !== $after) {
                    $after = $after === [$start, $end] ? null : $after;

                    continue;
                }

                if ($start === $end || ($exact && ($automaton->isApproximated($start) || $automaton->isApproximated($end)))) {
                    continue;
                }

                $target = ($start * $size + $end) * $size + $end;
                $parents = [($start * $size + $start) * $size + $end => null];
                // Whether the first loop, then the second, goes round one of
                // the pattern.
                $queue = [[$start, $start, $end, $automaton->isApproximated($start) || $automaton->isApproximated($end), [false, false], false, null]];
                for ($head = 0; $head < \count($queue); $head++) {
                    $this->budget->step();
                    [$x, $y, $z, $crosses, $real, $lookaround, $outer] = $queue[$head];
                    $key = ($x * $size + $y) * $size + $z;
                    $label = $automaton->masks[$x] & $automaton->masks[$y] & $automaton->masks[$z];
                    if (ItemAutomaton::isEmpty($label)) {
                        continue;
                    }

                    foreach ($automaton->successors[$x] as $xIndex => $x2) {
                        if (!isset($inFrom[$x2])) {
                            continue;
                        }

                        foreach ($automaton->successors[$y] as $yIndex => $y2) {
                            if (!isset($between[$y2])) {
                                continue;
                            }

                            foreach ($automaton->successors[$z] as $zIndex => $z2) {
                                if (!isset($targets[$z2])) {
                                    continue;
                                }

                                $edge = $automaton->edges[$x][$xIndex] | $automaton->edges[$y][$yIndex] | $automaton->edges[$z][$zIndex];
                                $approximated = 0 !== ($edge & ItemAutomaton::EDGE_ATOMIC) || $automaton->isApproximated($x2)
                                    || $automaton->isApproximated($y2) || $automaton->isApproximated($z2);

                                $this->budget->step();
                                if ($exact && ($approximated || 0 !== ($edge & ItemAutomaton::EDGE_LOOKAROUND))) {
                                    continue;
                                }

                                $next = ($x2 * $size + $y2) * $size + $z2;
                                if (\array_key_exists($next, $parents)) {
                                    continue;
                                }

                                $parents[$next] = [$key, $label];
                                $crossing = $crosses || $approximated;
                                $loop = [
                                    $real[0] || 0 !== ($automaton->edges[$x][$xIndex] & ItemAutomaton::EDGE_LOOP),
                                    $real[1] || 0 !== ($automaton->edges[$z][$zIndex] & ItemAutomaton::EDGE_LOOP),
                                ];
                                $looking = $lookaround || 0 !== ($edge & ItemAutomaton::EDGE_LOOKAROUND);
                                // The loop the first state goes round is the
                                // one the pump drives first; a loop holding
                                // another is numbered before it.
                                $back = $automaton->outerLoops[$x][$xIndex] ?? $outer;
                                $outermost = null === $outer || null === $back ? $back : min($outer, $back);
                                if ($next === $target) {
                                    return [$start, $this->labels($parents, $target), $crossing, $loop[0] && $loop[1], $looking, $end, $outermost];
                                }

                                $queue[] = [$x2, $y2, $z2, $crossing, $loop, $looking, $outermost];
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * The labels along the parent links, from the first step.
     *
     * @param array<int, array{int, string}|null> $parents
     *
     * @return list<string>
     */
    private function labels(array $parents, int $target): array
    {
        $labels = [];
        for ($key = $target; null !== $parents[$key]; $key = $parents[$key][0]) {
            $labels[] = $parents[$key][1];
        }

        return array_reverse($labels);
    }

    /**
     * The words a pump may be, as classes: when one class fits every step,
     * that class repeated, for each such class; otherwise each step's first
     * class, then each step's second, and so on.
     *
     * @param list<string> $labels
     *
     * @return list<list<int>>
     */
    private function pumps(array $labels): array
    {
        $common = $labels[0];
        foreach ($labels as $label) {
            $common &= $label;
        }

        $pumps = [];
        if (!ItemAutomaton::isEmpty($common)) {
            for ($class = 0; $class < $this->automaton->classCount() && \count($pumps) < self::MAX_PUMPS; $class++) {
                if (ItemAutomaton::has($common, $class)) {
                    $pumps[] = array_fill(0, \count($labels), $class);
                }
            }

            return $pumps;
        }

        $classes = [];
        foreach ($labels as $step => $label) {
            for ($class = 0; $class < $this->automaton->classCount(); $class++) {
                if (ItemAutomaton::has($label, $class)) {
                    $classes[$step][] = $class;
                }
            }
        }

        for ($rank = 0; \count($pumps) < self::MAX_PUMPS; $rank++) {
            $pump = [];
            $fresh = false;
            foreach ($classes as $choices) {
                $pump[] = $choices[min($rank, \count($choices) - 1)];
                $fresh = $fresh || $rank < \count($choices);
            }

            if (!$fresh) {
                break;
            }

            $pumps[] = $pump;
        }

        return $pumps;
    }

    /**
     * A prefix reaching the state before any success of a path tried
     * earlier, a pump, and a suffix that, after the pump repeated any number
     * of times, no path tried up to that state accepts; tried over the
     * prefixes and pumps until one holds. The prefix is in characters, the
     * pump and the suffixes in classes.
     *
     * A lookahead on the way may ask for a character past the run, which no
     * suffix found holds. Where no witness holds and the engine said of one
     * that the attempt never gets to the state on it, the suffixes are
     * tried again after the word of each lookahead (checked()).
     *
     * Given the loop a polynomial link leads to, only its runs must fail,
     * those the engine abandons before the state reads one pump more: each
     * costs what is left of the pumps, and the attempt may then match. In
     * "^(.*?) *$" the run of spaces is read again at each space, then
     * "(.*?)" reads up to the end.
     *
     * @param list<list<int>> $pumps
     * @param int|null        $abandoned an item of the loop whose runs are abandoned
     *
     * @return Witness|null
     */
    private function witness(int $state, array $pumps, ?int $abandoned = null): ?array
    {
        $this->astray = false;
        $found = $this->witnessLedBy([], $state, $pumps, $abandoned);
        if (null !== $found || !$this->astray || [] === $this->ahead) {
            return $found;
        }

        return $this->witnessLedBy(\array_slice(array_values(array_unique($this->ahead, \SORT_REGULAR)), 0, self::MAX_WORDS), $state, $pumps, $abandoned);
    }

    /**
     * The first witness that holds, and whether the attempt went astray on
     * one that would otherwise ($astray).
     *
     * @phpstan-impure
     *
     * @param list<list<int>> $words what the lookaheads ask to read, one of which must then lead
     *                               the suffix; none for the suffixes as found
     * @param list<list<int>> $pumps
     *
     * @return Witness|null
     */
    private function witnessLedBy(array $words, int $state, array $pumps, ?int $abandoned): ?array
    {
        // A lookbehind at the attempt start may fail where the subject
        // starts: the witness may then be led by what it asks for.
        foreach ([[], ...$this->leads] as $lead) {
            $context = [] === $lead ? null : $this->automaton->contextAfter($lead[\count($lead) - 1]);
            foreach (null === $abandoned ? $this->prefixes($state) : $this->prefixesLeavingOthers($state) as [$initial, $start, $prefix, $refusing]) {
                if (null !== $context && \count($this->automaton->initials) > 1 && $start !== $context) {
                    continue;
                }

                foreach ($pumps as $pump) {
                    $found = $this->witnessFrom($state, $initial, $start, $prefix, $pump, $lead, $refusing, $words, $abandoned);
                    if (null !== $found) {
                        return [...$found, 'withoutMatches' => $refusing];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param list<int>       $initial   the attempt start's items
     * @param list<int>       $prefix    classes
     * @param list<int>       $pump      classes
     * @param list<int>       $lead      characters read before the attempt starts
     * @param list<list<int>> $words     what must lead the suffix, one of them, when any is given
     * @param int|null        $abandoned an item of the loop whose runs alone must fail (witness())
     *
     * @return array{before: int, prefix: list<int>, pump: list<int>, suffix: list<int>, alternatives: list<list<int>>, published: list<int>}|null
     */
    private function witnessFrom(int $state, array $initial, int $context, array $prefix, array $pump, array $lead = [], bool $refusing = false, array $words = [], ?int $abandoned = null): ?array
    {
        $automaton = $this->automaton;
        $threads = array_values(array_unique($initial));
        // Whether the way to the ambiguity may cross a lookaround, or goes
        // through an atomic body kept with every way through it, where the
        // engine may take another.
        $crosses = [] !== $lead || ([] !== $automaton->pnfa->keptWhole && !$this->avoidsAtomicBodies($context, $prefix, $state));
        foreach ($automaton->initials as $start) {
            $crosses = $crosses || ($start['context'] === $context && [] !== $start['marks']);
        }

        // Whether a path met may succeed where the model leaves it undecided.
        $undecided = false;
        foreach ($prefix as $class) {
            foreach ($threads as $thread) {
                $crosses = $crosses || ([] !== ($automaton->marksAfter[$thread] ?? []));
            }

            $undecided = $undecided || $automaton->holdsUndecided(array_fill_keys($threads, true));
            $threads = $automaton->stepOrdered($threads, $class);
        }

        $undecided = $undecided || $automaton->holdsUndecided(array_fill_keys($threads, true));

        $position = array_search($state, $threads, true);
        if (false === $position) {
            return null;
        }

        // The paths PCRE tries before this one, and this one: each must fail.
        // Where the runs are abandoned before it reads on, it may match in
        // the end: only those runs must fail, each pump adding its own.
        $current = array_fill_keys(\array_slice($threads, 0, null === $abandoned ? $position + 1 : $position), true);
        $runs = [];
        if (null !== $abandoned) {
            $runs = $this->triedBefore($state, $pump);
            if (!isset($runs[$abandoned])) {
                return null;
            }
        }

        ksort($current);
        $seen = [self::key($current) => 0];
        $boundaries = [$current];
        while (true) {
            foreach ($pump as $class) {
                $current = $automaton->stepSet($current, $class);
                if (null === $current) {
                    return null;
                }

                $undecided = $undecided || $automaton->holdsUndecided($current);
            }

            if ([] !== $runs) {
                $current += $runs;
                ksort($current);
            }

            $key = self::key($current);
            if (isset($seen[$key])) {
                $periodic = \array_slice($boundaries, $seen[$key]);

                break;
            }

            $seen[$key] = \count($boundaries);
            $boundaries[] = $current;
        }

        $after = [];
        foreach ($periodic as $boundary) {
            $after += $boundary;
        }
        ksort($after);

        $suffix = $this->rejectingSuffix($after);
        if (null === $suffix) {
            return null;
        }

        // The engine may accept at the end what the model leaves undecided
        // (a lookahead): a suffix that rejects with a character to read is
        // replayed too, and so is one followed by a literal PCRE requires.
        $alternatives = [];
        $nonEmpty = [] === $suffix ? $this->rejectingSuffix($after, true) : $suffix;
        // An end the model only rejects for want of deciding a lookahead may
        // accept on the engine: the witness then reads a character more.
        if ([] === $suffix && null !== $nonEmpty && $automaton->mayAcceptAtEnd($after)) {
            $suffix = $nonEmpty;
        }

        if (null !== $nonEmpty && $nonEmpty !== $suffix) {
            $alternatives[] = $this->representativesOf($nonEmpty);
        }

        $contextCharacter = $automaton->contextCharacter($context);
        $before = [] !== $lead ? $lead : (null === $contextCharacter ? [] : [$contextCharacter]);
        $read = $this->representativesOf($prefix);
        $characters = [...$before, ...$read];
        $pumpCharacters = $this->representativesOf($pump);
        // PCRE2 looks for a code unit from where the attempt starts: one the
        // characters before it hold is not seen.
        $withLiterals = $this->suffixesBeforeLiterals($after, $suffix, [...$read, ...$pumpCharacters, ...$pumpCharacters]);
        foreach ($withLiterals as [$classes, $literal]) {
            $alternatives[] = [...$this->representativesOf($classes), ...$literal];
        }

        $suffixCharacters = $this->representativesOf($suffix);
        // When PCRE requires a literal, the witness carrying it is the one
        // likely to reproduce.
        $published = [] === $withLiterals ? $suffixCharacters : $alternatives[\count($alternatives) - \count($withLiterals)];
        $found = [
            'before' => \count($before),
            'prefix' => $characters,
            'pump' => $pumpCharacters,
            'suffix' => $suffixCharacters,
            'alternatives' => $alternatives,
            'published' => $published,
        ];

        foreach ([$suffixCharacters, $published, ...$alternatives] as $candidate) {
            $undecided = $undecided || $this->meetsUndecided($after, $candidate);
        }

        // Asked whether the attempt fails, the engine says nothing of the
        // runs alone.
        if (null !== $abandoned && ($undecided || $refusing)) {
            return null;
        }

        if (null === $this->check) {
            // The retry follows the first match of the search, after which
            // the call returns: unasked, a retry after a character may never
            // run.
            return $refusing && [] !== $before ? null : $found;
        }

        return $this->checked($this->check, $found, $after, $crosses, $undecided, $refusing, $crosses ? $automaton->placeOf($state) : null, $words);
    }

    /**
     * Whether a path of the attempt gets to the state on the prefix through
     * no atomic body kept with every way through it.
     *
     * @param list<int> $prefix classes
     */
    private function avoidsAtomicBodies(int $context, array $prefix, int $state): bool
    {
        $starts = [];
        foreach ($this->automaton->initials as $start) {
            if ($start['context'] === $context) {
                foreach ($start['items'] as $index => $item) {
                    if (0 === ($start['edges'][$index] & ItemAutomaton::EDGE_ATOMIC)) {
                        $starts[$item] = true;
                    }
                }
            }
        }

        return isset($this->read($starts, $prefix, ItemAutomaton::EDGE_ATOMIC)[$state]);
    }

    /**
     * Where the paths stand that leave the state on a pump and are tried
     * before the one that comes back to it: "(.*?) *$" tries " *$" before
     * it reads one character more. None when the state comes back first, or
     * on no path, or when one of them may succeed on the way through a check
     * the model leaves undecided.
     *
     * @param list<int> $pump classes
     *
     * @return array<int, true>
     */
    private function triedBefore(int $state, array $pump): array
    {
        $threads = [$state];
        foreach ($pump as $class) {
            $threads = $this->automaton->stepOrdered($threads, $class);
            if ($this->automaton->holdsUndecided(array_fill_keys($threads, true))) {
                return [];
            }
        }

        $back = array_search($state, $threads, true);

        return false === $back ? [] : array_fill_keys(\array_slice($threads, 0, $back), true);
    }

    /**
     * The witness as the engine sees it, its attempt pinned after the
     * characters before it: null when the way to the ambiguity crosses a
     * lookaround and no accepting continuation makes the attempt match up
     * to the end of two pumps, a shorter match having taken another way.
     * When the witness fails only for a success the model leaves undecided,
     * the suffixes on which the attempt fails, the published one first;
     * null when it fails on none. Otherwise the model decided the failure
     * of every path tried up to the ambiguity, and a later one may still
     * match after the cost is paid: the witness stands as found.
     *
     * A witness from the start that refuses an empty success stands for
     * the retry PHP makes without $matches after an empty match: the
     * engine is asked about that retry, pinned and refusing an empty match
     * at its start. Where it fails, so does every path of the first attempt
     * but its empty success: the cost is paid there or in the retry.
     *
     * The call returns at the first match of the search, and the retry
     * follows that match: a witness whose attempt, or retry, starts after
     * a character stands where the attempt at each character before fails.
     *
     * A match up to the end of two pumps may read the run another way than
     * the loop's. So the engine is also asked, on the witness itself,
     * whether the attempt gets to the item the run starts at (getsTo()): a
     * suffix on which it does not is no witness, and leaves the others to
     * be tried. A witness the engine says nothing about stands as found.
     *
     * Given words, the suffixes are tried after each of them alone, where
     * the model still says that no path tried up to the ambiguity accepts.
     *
     * @param array{before: int, prefix: list<int>, pump: list<int>, suffix: list<int>, alternatives: list<list<int>>, published: list<int>} $found
     * @param array<int, true>                                                                                                               $after
     * @param bool                                                                                                                           $refusing whether the witness starts with the retry after an empty match
     * @param array{int, int}|null                                                                                                           $place    where the pattern writes the item the run starts at, when the engine is asked that the attempt gets there
     * @param list<list<int>>                                                                                                                $words
     *
     * @return array{before: int, prefix: list<int>, pump: list<int>, suffix: list<int>, alternatives: list<list<int>>, published: list<int>}|null
     */
    private function checked(WitnessCheck $check, array $found, array $after, bool $crosses, bool $undecided, bool $refusing, ?array $place, array $words): ?array
    {
        $unicode = $this->automaton->pnfa->unicode;
        $before = $found['before'];
        $offset = \strlen(Utf8::encode(\array_slice($found['prefix'], 0, $before), $unicode));
        $head = Utf8::encode($found['prefix'], $unicode);
        $pump = Utf8::encode($found['pump'], $unicode);
        // Where the attempts before the witness's own start, each at a
        // character: the search gets past them only where each fails.
        $starts = [];
        $start = 0;
        foreach (\array_slice($found['prefix'], 0, $before) as $character) {
            $starts[] = $start;
            $start += \strlen(Utf8::encode([$character], $unicode));
        }

        if ($crosses) {
            // A match that ends before the pumps do took another way than
            // the one to the ambiguity: it says nothing of the lookarounds
            // on that way.
            $reached = false;
            foreach ($this->continuations($after) as $continuation) {
                if ($check->reaches($head.$pump.$pump.Utf8::encode($continuation, $unicode), $offset, \strlen($head.$pump.$pump), $refusing)) {
                    $reached = true;

                    break;
                }
            }

            if (!$reached) {
                return null;
            }
        }

        $arrives = function (array $suffix) use ($check, $head, $found, $offset, $place, $unicode, $refusing): bool {
            if (null === $place || self::getsTo($place, $check, $head, $found['pump'], $suffix, $offset, $unicode, $refusing)) {
                return true;
            }

            $this->astray = true;

            return false;
        };

        $own = [$found['published'], $found['suffix'], ...$found['alternatives']];
        foreach ($words as $word) {
            foreach ($own as $suffix) {
                $led = [...$word, ...$suffix];
                if (!$this->rejects($after, $led)) {
                    continue;
                }

                $decided = !$undecided && !$this->meetsUndecided($after, $led);
                if ([] !== self::failingOn($check, $head, $pump, $offset, $refusing, $starts, [$led], $unicode, $decided) && $arrives($led)) {
                    return [...$found, 'suffix' => $led, 'alternatives' => [], 'published' => $led];
                }
            }
        }

        if ([] !== $words) {
            return null;
        }

        if (!$undecided) {
            foreach ($own as $suffix) {
                if ([] !== self::failingOn($check, $head, $pump, $offset, $refusing, $starts, [$suffix], $unicode, true) && $arrives($suffix)) {
                    return [...$found, 'published' => $suffix];
                }
            }

            return null;
        }

        // The suffix with a literal PCRE requires is published when it
        // fails: the model may have picked the character before the literal
        // on a success it leaves undecided, so each one is tried, and so is
        // each after it, where the literal ends the match.
        $candidates = [$found['published']];
        $held = ','.implode(',', [...\array_slice($found['prefix'], $before), ...$found['pump'], ...$found['pump']]).',';
        foreach (\array_slice($this->literals, 0, 2) as $literal) {
            if (!str_contains($held, ','.implode(',', $literal).',')) {
                foreach ($this->automaton->representatives as $character) {
                    $candidates[] = [...$found['suffix'], $character, ...$literal];
                }

                foreach ($this->automaton->representatives as $character) {
                    $candidates[] = [...$found['suffix'], ...$literal, $character];
                }
            }
        }

        $failing = array_values(array_filter(self::failingOn($check, $head, $pump, $offset, $refusing, $starts, [...$candidates, $found['suffix'], ...$found['alternatives']], $unicode), $arrives));
        if ([] === $failing) {
            // A negative lookahead the model leaves undecided may hold where
            // the suffix ends: what its body reads, read next, makes it fail.
            $failing = array_values(array_filter(self::failingOn($check, $head, $pump, $offset, $refusing, $starts, array_map(static fn (array $word): array => [...$found['suffix'], ...$word], $this->refuting), $unicode), $arrives));
        }

        if ([] === $failing) {
            return null;
        }

        return [
            'before' => $before,
            'prefix' => $found['prefix'],
            'pump' => $found['pump'],
            'suffix' => $failing[0],
            'alternatives' => \array_slice($failing, 1),
            'published' => $failing[0],
        ];
    }

    /**
     * Whether the engine says that the attempt gets to the item where the
     * prefix ends, two pumps and the suffix ahead of it, or one or two
     * pumps later: a lookbehind may hold only past the first characters of
     * the run. It says so of any round of the item's quantifier, since a
     * polynomial witness often starts its run inside a loop the attempt
     * entered before. An attempt PHP gives up on before the item, under its
     * default limits, never gets there; one the engine cannot be asked
     * about is not refused (WitnessCheck::arrives()).
     *
     * @param array{int, int} $place  where the pattern writes the item
     * @param list<int>       $pump   characters
     * @param list<int>       $suffix characters
     */
    private static function getsTo(array $place, WitnessCheck $check, string $head, array $pump, array $suffix, int $offset, bool $unicode, bool $refusing): bool
    {
        [$item, $end] = $place;
        $rest = [...$pump, ...$pump, ...$suffix];
        foreach ([0, 1, 2] as $pumps) {
            if (false !== $check->arrives($head.str_repeat(Utf8::encode($pump, $unicode), $pumps), $rest, $offset, $item, $unicode, $refusing, $end)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the model says that no item of the set reaches success over
     * the characters, nor at the end of the subject after them.
     *
     * @param array<int, true> $items
     * @param list<int>        $characters
     */
    private function rejects(array $items, array $characters): bool
    {
        foreach ($characters as $character) {
            $items = $this->automaton->stepSet($items, $this->automaton->classOf($character));
            if (null === $items) {
                return false;
            }
        }

        return !$this->automaton->acceptsAtEnd($items);
    }

    /**
     * The suffixes, each once, on which the attempt at the offset fails
     * after one, two and three pumps, unless the model decided that every
     * path tried up to the ambiguity does, and so does the attempt at each
     * of the starts before it.
     *
     * @param list<int>       $starts
     * @param list<list<int>> $suffixes
     *
     * @return list<list<int>>
     */
    private static function failingOn(WitnessCheck $check, string $head, string $pump, int $offset, bool $refusing, array $starts, array $suffixes, bool $unicode, bool $decided = false): array
    {
        $failing = [];
        foreach ($suffixes as $suffix) {
            if (\in_array($suffix, $failing, true)) {
                continue;
            }

            $tail = Utf8::encode($suffix, $unicode);
            foreach ([1, 2, 3] as $pumps) {
                $subject = $head.str_repeat($pump, $pumps).$tail;
                if ((!$decided && false !== $check->matches($subject, $offset, $refusing)) || !self::failsAt($check, $subject, $starts)) {
                    continue 2;
                }
            }

            $failing[] = $suffix;
        }

        return $failing;
    }

    /**
     * Whether the first attempt at each of the starts fails on the subject,
     * so that the search goes past them.
     *
     * @param list<int> $starts
     */
    private static function failsAt(WitnessCheck $check, string $subject, array $starts): bool
    {
        foreach ($starts as $start) {
            if (false !== $check->matches($subject, $start, false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether reading the characters from the set meets a success the model
     * leaves undecided.
     *
     * @param array<int, true> $items
     * @param list<int>        $characters
     */
    private function meetsUndecided(array $items, array $characters): bool
    {
        $automaton = $this->automaton;
        foreach ($characters as $character) {
            if ($automaton->holdsUndecided($items)) {
                return true;
            }

            $items = $automaton->stepSet($items, $automaton->classOf($character)) ?? [];
        }

        return $automaton->holdsUndecided($items);
    }

    /**
     * Continuations, as characters, after which the set may succeed: one
     * the model accepts, or one reaching a success it leaves undecided,
     * alone and followed by what each lookahead asks to read.
     *
     * @param array<int, true> $items
     *
     * @return list<list<int>>
     */
    private function continuations(array $items): array
    {
        $automaton = $this->automaton;
        $found = [];
        $queue = [[$items, []]];
        $seen = [self::key($items) => true];
        for ($head = 0; $head < \count($queue) && $head < self::MAX_CONTINUATION_SETS && \count($found) < self::MAX_CONTINUATIONS; $head++) {
            $this->budget->step();
            [$current, $path] = $queue[$head];
            $characters = $this->representativesOf($path);
            if ($automaton->acceptsAtEnd($current)) {
                $found[] = $characters;
            }

            if ($automaton->holdsUndecided($current)) {
                $found[] = $characters;
                foreach ($this->ahead as $word) {
                    $found[] = [...$characters, ...$word];
                }
            }

            for ($class = 0; $class < $automaton->classCount(); $class++) {
                $next = $automaton->stepSet($current, $class);
                if (null === $next) {
                    $found[] = [...$characters, $automaton->representatives[$class]];

                    continue;
                }

                $key = self::key($next);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $queue[] = [$next, [...$path, $class]];
                }
            }
        }

        return $found;
    }

    /**
     * The prefixes to try for the state, from each attempt start: the
     * shortest, then the shortest beginning with each class.
     *
     * @return list<array{list<int>, int, list<int>, bool}> the start's items,
     *                                                      its context, the
     *                                                      prefix, and whether
     *                                                      the start refuses an
     *                                                      empty success
     */
    private function prefixes(int $state): array
    {
        $automaton = $this->automaton;
        $prefixes = [];
        $seen = [];
        foreach ($automaton->initials as $start) {
            $initial = $start['items'];
            // Without $matches, PHP retries an attempt whose match is empty,
            // refusing the empty match: the start is also tried that way.
            $refusing = array_values(array_filter($initial, static fn (int $item): bool => !$automaton->isFinal($item)));
            if ($refusing !== $initial && null !== $this->automaton->pnfa->parent) {
                $refusing = $initial;
            }

            $first = [null];
            for ($class = 0; $class < $automaton->classCount(); $class++) {
                $first[] = $class;
            }

            foreach ($first as $class) {
                if (\count($prefixes) >= self::MAX_PREFIXES) {
                    break 2;
                }

                $path = $this->prefixTo($initial, $state, $class);
                $key = $start['context'].':'.(null === $path ? '-' : implode(',', $path));
                if (null === $path || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $prefixes[] = [$initial, $start['context'], $path, false];
                if ($refusing !== $initial) {
                    $prefixes[] = [$refusing, $start['context'], $path, true];
                }
            }
        }

        return $prefixes;
    }

    /**
     * The prefixes to try for the state, then each followed by a character
     * the state reads and comes back on: a loop tried before it, which would
     * read the run too, may not read that character. In
     * "BY\s+(.*?)\s*$" the spaces after "BY x" are read by ".*?" and "\s*"
     * alone.
     *
     * @return list<array{list<int>, int, list<int>, bool}> as prefixes()
     */
    private function prefixesLeavingOthers(int $state): array
    {
        $prefixes = $this->prefixes($state);
        $longer = [];
        if (\in_array($state, $this->automaton->successors[$state], true)) {
            foreach ($prefixes as [$initial, $context, $prefix, $refusing]) {
                for ($class = 0; $class < $this->automaton->classCount() && \count($longer) < self::MAX_PREFIXES; $class++) {
                    if (ItemAutomaton::has($this->automaton->masks[$state], $class)) {
                        $longer[] = [$initial, $context, [...$prefix, $class], $refusing];
                    }
                }
            }
        }

        return [...$prefixes, ...$longer];
    }

    /**
     * The shortest input, as classes, after which the item is among the
     * items of the start, its first character in the class when one is given.
     *
     * @param list<int> $initial
     *
     * @return list<int>|null
     */
    private function prefixTo(array $initial, int $state, ?int $firstClass): ?array
    {
        $automaton = $this->automaton;
        $paths = [];
        $queue = [];
        if (null === $firstClass) {
            foreach ($initial as $item) {
                if (!isset($paths[$item])) {
                    $paths[$item] = [];
                    $queue[] = $item;
                }
            }
        } else {
            foreach ($initial as $item) {
                if ($automaton->isFinal($item) || !$automaton->reads($item, $firstClass)) {
                    continue;
                }

                foreach ($automaton->successors[$item] as $successor) {
                    if (!isset($paths[$successor])) {
                        $paths[$successor] = [$firstClass];
                        $queue[] = $successor;
                    }
                }
            }
        }

        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            $item = $queue[$head];
            if ($item === $state) {
                return $paths[$item];
            }

            if ($automaton->isFinal($item)) {
                continue;
            }

            $path = [...$paths[$item], ItemAutomaton::first($automaton->masks[$item])];
            foreach ($automaton->successors[$item] as $successor) {
                if (!isset($paths[$successor])) {
                    $paths[$successor] = $path;
                    $queue[] = $successor;
                }
            }
        }

        return null;
    }

    /**
     * The shortest input, as classes, after which the item is among the
     * items of the start, a character of the class read after the first one.
     *
     * @param list<int> $initial
     *
     * @return list<int>|null
     */
    private function prefixThrough(array $initial, int $state, int $class): ?array
    {
        $automaton = $this->automaton;
        // Each item, then each item once the class is read.
        $paths = array_fill_keys($initial, []);
        $queue = array_keys($paths);
        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            $node = $queue[$head];
            $held = $node >= $this->size;
            $item = $held ? $node - $this->size : $node;
            $path = $paths[$node];
            if ($held && $item === $state) {
                return $path;
            }

            if ($automaton->isFinal($item)) {
                continue;
            }

            $reads = [ItemAutomaton::first($automaton->masks[$item]) => $held];
            if (!$held && [] !== $path && $automaton->reads($item, $class)) {
                $reads[$class] = true;
            }

            foreach ($reads as $read => $through) {
                foreach ($automaton->successors[$item] as $successor) {
                    $next = $through ? $successor + $this->size : $successor;
                    if (!isset($paths[$next])) {
                        $paths[$next] = [...$path, $read];
                        $queue[] = $next;
                    }
                }
            }
        }

        return null;
    }

    /**
     * For each literal, the rejecting suffix followed by it, with at least
     * one character before it (the one that ends the pump), the first that
     * still rejects: the classes before the literal, and the literal. Where
     * every way through the literal to the end succeeds, the suffix
     * followed by the literal and a character that rejects: the classes
     * before the literal, and the literal with that character. Where none
     * of these rejects, the shortest input that does before the literal
     * (rejectingBefore()).
     *
     * A literal the prefix and the pump already hold needs no repeating.
     *
     * @param array<int, true> $items
     * @param list<int>        $suffix
     * @param list<int>        $witness the prefix after the characters before the attempt, and the pump twice, as characters
     *
     * @return list<array{list<int>, list<int>}>
     */
    private function suffixesBeforeLiterals(array $items, array $suffix, array $witness): array
    {
        $automaton = $this->automaton;
        $found = [];
        $held = ','.implode(',', $witness).',';
        foreach ($this->literals as $literal) {
            if (str_contains($held, ','.implode(',', $literal).',')) {
                continue;
            }

            $classes = array_map($automaton->classOf(...), $literal);
            // The classes before the literal, and those after it.
            $candidates = [];
            if ([] !== $suffix) {
                $candidates[] = [$suffix, []];
            }

            for ($class = 0; $class < $automaton->classCount(); $class++) {
                $candidates[] = [[...$suffix, $class], []];
            }

            $candidates[] = [$suffix, []];
            for ($class = 0; $class < $automaton->classCount(); $class++) {
                $candidates[] = [$suffix, [$class]];
            }

            foreach ($candidates as [$candidate, $then]) {
                $current = $items;
                foreach ([...$candidate, ...$classes, ...$then] as $class) {
                    $current = $automaton->stepSet($current, $class);
                    if (null === $current) {
                        continue 2;
                    }
                }

                if (!$automaton->acceptsAtEnd($current)) {
                    $found[] = [$candidate, [...$literal, ...$this->representativesOf($then)]];

                    continue 2;
                }
            }

            $before = $this->rejectingBefore($items, $classes);
            if (null !== $before) {
                $found[] = [$before, $literal];
            }
        }

        return $found;
    }

    /**
     * The shortest input, as classes, after which the literal, read next,
     * leaves no item that succeeds, the end of the subject included: a line
     * break after a character, before the "}" of "/{x\s+(.*?)}/". Null when
     * there is none, or none among the first sets met.
     *
     * @param array<int, true> $items
     * @param list<int>        $literal classes
     *
     * @return list<int>|null
     */
    private function rejectingBefore(array $items, array $literal): ?array
    {
        $automaton = $this->automaton;
        $queue = [[$items, []]];
        $seen = [self::key($items) => true];
        for ($head = 0; $head < \count($queue) && $head < self::MAX_SETS_BEFORE_A_LITERAL; $head++) {
            [$current, $word] = $queue[$head];
            $after = $current;
            foreach ($literal as $class) {
                $after = null === $after ? null : $automaton->stepSet($after, $class);
            }

            if (null !== $after && !$automaton->acceptsAtEnd($after)) {
                return $word;
            }

            for ($class = 0; $class < $automaton->classCount(); $class++) {
                $next = $automaton->stepSet($current, $class);
                $key = null === $next ? null : self::key($next);
                if (null !== $key && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $queue[] = [$next, [...$word, $class]];
                }
            }
        }

        return null;
    }

    /**
     * The shortest input, as classes, after which no item of the set reaches
     * success, the end of the subject included; one character at least when
     * asked.
     *
     * @param array<int, true> $items
     *
     * @return list<int>|null
     */
    private function rejectingSuffix(array $items, bool $nonEmpty = false): ?array
    {
        $origin = self::key($items);
        if (isset($this->suffixes[$origin]) && (!$nonEmpty || false === $this->suffixes[$origin])) {
            return false === $this->suffixes[$origin] ? null : $this->suffixes[$origin];
        }

        $automaton = $this->automaton;
        $classes = $automaton->classCount();
        $queue = [[$items, []]];
        $seen = [$origin => true];

        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            [$current, $suffix] = $queue[$head];
            if ((!$nonEmpty || [] !== $suffix) && !$automaton->acceptsAtEnd($current)) {
                if ($nonEmpty) {
                    return $suffix;
                }

                return $this->suffixes[$origin] = $suffix;
            }

            for ($class = 0; $class < $classes; $class++) {
                $next = $automaton->stepSet($current, $class);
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
     * The cyclic strongly connected components of the reading items, from
     * the start of the pattern. With $blocking, an item is left out when one
     * of the items after it succeeds before whatever character the loop reads
     * next: a pump through it is accepted at once, so no ambiguity through it
     * can make an attempt fail. So is an item the engine, once it reads it,
     * succeeds after or gives back before it reads on, a success the model
     * leaves undecided for a lookaround included
     * (ItemAutomaton::succeedsOnceRead()).
     */
    private function components(bool $blocking): void
    {
        $automaton = $this->automaton;
        $this->component = [];
        $this->cyclic = [];
        $edges = $this->edges([]);
        if ($blocking) {
            $within = [];
            foreach ($this->fullComponents ?? StronglyConnectedComponents::of($edges, $this->budget)->components as $index => $members) {
                foreach ($members as $member) {
                    $within[$member] = $index;
                }
            }

            $blocked = [];
            foreach ($edges as $item => $next) {
                if ($automaton->succeedsOnceRead($item)) {
                    $blocked[$item] = true;

                    continue;
                }

                // The classes the loop may read after the item.
                $ahead = null;
                foreach ($next as $successor) {
                    if (($within[$successor] ?? -1) === ($within[$item] ?? -2)) {
                        $ahead = null === $ahead ? $automaton->masks[$successor] : $ahead | $automaton->masks[$successor];
                    }
                }

                foreach ($automaton->exactSuccessors($item) as $successor => $_) {
                    if ($automaton->isFinal($successor) && $this->acceptsAll($successor, $ahead)) {
                        $blocked[$item] = true;

                        break;
                    }
                }
            }

            $edges = $this->edges($blocked);
        }

        $components = StronglyConnectedComponents::of($edges, $this->budget)->components;
        if (!$blocking) {
            $this->fullComponents = $components;
        }

        foreach ($components as $members) {
            if ([] === $members || (1 === \count($members) && !\in_array($members[0], $edges[$members[0]], true))) {
                continue;
            }

            sort($members);
            foreach ($members as $member) {
                $this->component[$member] = \count($this->cyclic);
            }

            $this->cyclic[] = $members;
        }
    }

    /**
     * Whether the items of the component each read the character of a
     * possessive or atomic repeat PCRE2 moves to the end of the subject in
     * one step: "/\A.+.*+x/s" reads the run once for each character ".+"
     * gives back, in one step each time, and is linear, where "/\A.+.*+x/"
     * reads it again character by character, and is quadratic. Such a run
     * gives nothing back either, and reads up to the end of the subject: no
     * loop comes after it. It stays a component of its own, the one way it
     * reads each character.
     *
     * @param list<int> $members
     */
    private function jumpsToTheEnd(array $members): bool
    {
        foreach ($members as $member) {
            if (!isset($this->jumps[$this->automaton->offsetOf($member)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a final item succeeds before every class of the mask; before
     * anything at all when there is no mask.
     */
    private function acceptsAll(int $final, ?string $classes): bool
    {
        $automaton = $this->automaton;
        if ($automaton->isUnconditional($final)) {
            return true;
        }

        $peek = $automaton->peeks[$final];
        if (null === $classes || null === $peek || ItemAutomaton::isEmpty($peek)) {
            return null === $peek && null !== $classes;
        }

        return ($classes & $peek) === $classes;
    }

    /**
     * The reading items and their reading successors, the blocked ones left
     * out.
     *
     * @param array<int, true> $blocked
     *
     * @return array<int, list<int>>
     */
    private function edges(array $blocked): array
    {
        $automaton = $this->automaton;
        $edges = [];
        for ($item = 0; $item < $this->size; $item++) {
            if ($automaton->isFinal($item) || isset($blocked[$item])) {
                continue;
            }

            $edges[$item] = array_values(array_filter(
                $automaton->successors[$item],
                static fn (int $next): bool => !$automaton->isFinal($next) && !isset($blocked[$next]),
            ));
        }

        return $edges;
    }

    /**
     * Which cyclic component reaches which through items that all read a
     * class the first one's loop reads: a link needs such a path.
     *
     * @param array<int, string> $alphabets the classes each component's loop reads
     *
     * @return array<int, array<int, true>>
     */
    private function componentReachability(array $alphabets): array
    {
        $automaton = $this->automaton;
        $reachable = [];
        foreach ($this->cyclic as $from => $members) {
            $alphabet = $alphabets[$from];
            $seen = array_fill_keys($members, true);
            $queue = $members;
            for ($head = 0; $head < \count($queue); $head++) {
                $this->budget->step();
                $item = $queue[$head];
                if (isset($this->component[$item]) && $this->component[$item] !== $from) {
                    $reachable[$from][$this->component[$item]] = true;
                }

                foreach ($automaton->successors[$item] as $successor) {
                    if (isset($seen[$successor]) || $automaton->isFinal($successor)
                        || ItemAutomaton::isEmpty($automaton->masks[$successor] & $alphabet)) {
                        continue;
                    }

                    $seen[$successor] = true;
                    $queue[] = $successor;
                }
            }
        }

        return $reachable;
    }

    /**
     * @param array<int, true> $items
     */
    private static function key(array $items): string
    {
        return implode(',', array_keys($items));
    }
}
