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

/**
 * The text that shows an ambiguity AmbiguityFinder found: a prefix that gets
 * the attempt to it, a pump that goes round it, and a suffix on which every
 * path tried fails.
 *
 * @internal
 *
 * @phpstan-type Witness array{before: int, prefix: list<int>, pump: list<int>, suffix: list<int>, alternatives: list<list<int>>, published: list<int>, withoutMatches: bool}
 * @phpstan-type Way array{list<int>, int, list<int>, bool}
 */
final class WitnessSearch
{
    /**
     * The most prefixes tried for one ambiguity.
     */
    private const MAX_PREFIXES = 8;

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
     * Whether the engine said, of a suffix on which the witness tried would
     * stand otherwise, that the attempt never gets to the item the run
     * starts at (checked()).
     */
    private bool $astray = false;

    /**
     * @param list<list<int>>   $literals those every match holds, the code unit PCRE2 requires first
     * @param WitnessCheck|null $check    the engine, asked about a witness through a lookaround; null
     *                                    when the search holds none, or no pattern is given
     * @param list<list<int>>   $leads    what a lookbehind at the attempt start asks to read before it,
     *                                    tried before the prefix
     * @param list<list<int>>   $ahead    what a lookahead asks to read after it, tried after a success
     *                                    the model leaves undecided
     * @param list<list<int>>   $refuting what the body of a negative lookahead reads, tried after a
     *                                    suffix on which the engine still matches
     */
    public function __construct(
        private readonly ItemAutomaton $automaton,
        private readonly Budget $budget,
        private readonly array $literals = [],
        public readonly ?WitnessCheck $check = null,
        private readonly array $leads = [],
        private readonly array $ahead = [],
        private readonly array $refuting = [],
    ) {}

    /**
     * The same search, the engine asked nothing: the witnesses the model
     * builds, its lookarounds taken to hold.
     */
    public function unasked(): self
    {
        return new self($this->automaton, $this->budget, $this->literals, null, $this->leads, $this->ahead, $this->refuting);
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
     * @throws ModelLimitException
     *
     * @return Witness|null
     */
    public function find(int $state, array $pumps, ?int $abandoned = null): ?array
    {
        $this->astray = false;
        $found = $this->ledBy([], $state, $pumps, $abandoned);
        if (null !== $found || !$this->astray || [] === $this->ahead) {
            return $found;
        }

        return $this->ledBy(\array_slice(array_values(array_unique($this->ahead, \SORT_REGULAR)), 0, self::MAX_WORDS), $state, $pumps, $abandoned);
    }

    /**
     * The witnesses whose prefix reads a character of the class after its
     * first one, from each attempt start.
     *
     * @param list<int> $pump      classes
     * @param int|null  $abandoned an item of the loop whose runs alone must fail, where one is given too
     *
     * @throws ModelLimitException
     *
     * @return \Generator<int, Witness>
     */
    public function through(int $class, int $state, array $pump, ?int $abandoned): \Generator
    {
        foreach ($this->automaton->initials as $start) {
            $prefix = $this->prefixThrough($start['items'], $state, $class);
            if (null === $prefix) {
                continue;
            }

            foreach (null === $abandoned ? [null] : [null, $abandoned] as $loop) {
                $witness = $this->from([$start['items'], $start['context'], $prefix, false], $state, $pump, abandoned: $loop);
                if (null !== $witness) {
                    yield $witness;
                }
            }
        }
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
    private function ledBy(array $words, int $state, array $pumps, ?int $abandoned): ?array
    {
        // A lookbehind at the attempt start may fail where the subject
        // starts: the witness may then be led by what it asks for.
        foreach ([[], ...$this->leads] as $lead) {
            $context = [] === $lead ? null : $this->automaton->contextAfter($lead[\count($lead) - 1]);
            foreach (null === $abandoned ? $this->prefixes($state) : $this->prefixesLeavingOthers($state) as $way) {
                if (null !== $context && \count($this->automaton->initials) > 1 && $way[1] !== $context) {
                    continue;
                }

                foreach ($pumps as $pump) {
                    $found = $this->from($way, $state, $pump, $lead, $words, $abandoned);
                    if (null !== $found) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param Way             $way       as prefixes()
     * @param list<int>       $pump      classes
     * @param list<int>       $lead      characters read before the attempt starts
     * @param list<list<int>> $words     what must lead the suffix, one of them, when any is given
     * @param int|null        $abandoned an item of the loop whose runs alone must fail (find())
     *
     * @return Witness|null
     */
    private function from(array $way, int $state, array $pump, array $lead = [], array $words = [], ?int $abandoned = null): ?array
    {
        [$initial, $context, $prefix, $refusing] = $way;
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
        $seen = [ItemAutomaton::key($current) => 0];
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

            $key = ItemAutomaton::key($current);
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

        $suffix = $automaton->rejectingSuffix($after);
        if (null === $suffix) {
            return null;
        }

        // The engine may accept at the end what the model leaves undecided
        // (a lookahead): a suffix that rejects with a character to read is
        // replayed too, and so is one followed by a literal PCRE requires.
        $alternatives = [];
        $nonEmpty = [] === $suffix ? $automaton->rejectingSuffix($after, true) : $suffix;
        // An end the model only rejects for want of deciding a lookahead may
        // accept on the engine: the witness then reads a character more.
        if ([] === $suffix && null !== $nonEmpty && $automaton->mayAcceptAtEnd($after)) {
            $suffix = $nonEmpty;
        }

        if (null !== $nonEmpty && $nonEmpty !== $suffix) {
            $alternatives[] = $automaton->charactersOf($nonEmpty);
        }

        $contextCharacter = $automaton->contextCharacter($context);
        $before = [] !== $lead ? $lead : (null === $contextCharacter ? [] : [$contextCharacter]);
        $read = $automaton->charactersOf($prefix);
        $characters = [...$before, ...$read];
        $pumpCharacters = $automaton->charactersOf($pump);
        // PCRE2 looks for a code unit from where the attempt starts: one the
        // characters before it hold is not seen.
        $withLiterals = $this->suffixesBeforeLiterals($after, $suffix, [...$read, ...$pumpCharacters, ...$pumpCharacters]);
        foreach ($withLiterals as [$classes, $literal]) {
            $alternatives[] = [...$automaton->charactersOf($classes), ...$literal];
        }

        $suffixCharacters = $automaton->charactersOf($suffix);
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
            'withoutMatches' => $refusing,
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

        return $this->checked($this->check, $found, $after, $crosses, $undecided, $crosses ? $automaton->placeOf($state) : null, $words);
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

        return isset($this->automaton->follow($starts, $prefix, ItemAutomaton::EDGE_ATOMIC)[$state]);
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
     * @param Witness              $found
     * @param array<int, true>     $after
     * @param array{int, int}|null $place where the pattern writes the item the run starts at, when the engine is asked that the attempt gets there
     * @param list<list<int>>      $words
     *
     * @return Witness|null
     */
    private function checked(WitnessCheck $check, array $found, array $after, bool $crosses, bool $undecided, ?array $place, array $words): ?array
    {
        $unicode = $this->automaton->pnfa->unicode;
        $before = $found['before'];
        // Whether the witness starts with the retry after an empty match.
        $refusing = $found['withoutMatches'];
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

        return [] === $failing ? null : [...$found, 'suffix' => $failing[0], 'alternatives' => \array_slice($failing, 1), 'published' => $failing[0]];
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
        $seen = [ItemAutomaton::key($items) => true];
        for ($head = 0; $head < \count($queue) && $head < self::MAX_CONTINUATION_SETS && \count($found) < self::MAX_CONTINUATIONS; $head++) {
            $this->budget->step();
            [$current, $path] = $queue[$head];
            $characters = $automaton->charactersOf($path);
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

                $key = ItemAutomaton::key($next);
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
     * @return list<Way> the start's items, its context, the prefix as classes, and whether the start
     *                   refuses an empty success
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
     * @return list<Way> as prefixes()
     */
    private function prefixesLeavingOthers(int $state): array
    {
        $prefixes = $this->prefixes($state);
        $longer = [];
        if (\in_array($state, $this->automaton->successors[$state], true)) {
            foreach ($prefixes as [$initial, $context, $prefix, $refusing]) {
                for ($class = 0; $class < $this->automaton->classCount() && \count($longer) < self::MAX_PREFIXES; $class++) {
                    if ($this->automaton->reads($state, $class)) {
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
        $size = $automaton->count();
        $paths = array_fill_keys($initial, []);
        $queue = array_keys($paths);
        for ($head = 0; $head < \count($queue); $head++) {
            $this->budget->step();
            $node = $queue[$head];
            $held = $node >= $size;
            $item = $held ? $node - $size : $node;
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
                    $next = $through ? $successor + $size : $successor;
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
                    $found[] = [$candidate, [...$literal, ...$automaton->charactersOf($then)]];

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
        $seen = [ItemAutomaton::key($items) => true];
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
                $key = null === $next ? null : ItemAutomaton::key($next);
                if (null !== $key && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $queue[] = [$next, [...$word, $class]];
                }
            }
        }

        return null;
    }
}
