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

use PHPRegex\Parser\Analysis\LiteralExtractor;
use PHPRegex\Parser\Analysis\LiteralSet;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosComplexity;

/**
 * The complexity class of one match attempt of a backtracking engine that
 * follows PCRE's order, after Weideman et al., "Analyzing Matching Time
 * Behavior of Backtracking Regular Expression Matchers by Using Ambiguous
 * NFA" (2016).
 *
 * Exponential: a state with two distinct paths back to itself on the same
 * word (EDA), found on the product of the automaton with itself.
 * Polynomial of degree k: a chain of k states, each with a loop on a word
 * and a path to the next one on that word (IDA), found on the product of
 * three. Either counts only with a witness: a prefix reaching the state
 * before any success of a path tried earlier, then the pumped word, then a
 * suffix no path accepts. Without one, every continuation succeeds at once
 * and nothing backtracks.
 *
 * @internal
 *
 * @phpstan-import-type Verdict from AmbiguityFinder
 */
final class BacktrackProver
{
    /**
     * The limits PHP runs a pattern under by default: pcre.backtrack_limit
     * and pcre.recursion_limit.
     */
    private const DEFAULT_BACKTRACK_LIMIT = 1_000_000;

    private const DEFAULT_RECURSION_LIMIT = 100_000;

    /**
     * The pumps a witness through bounded repeats alone is run with, and the
     * most rejecting suffixes it is tried with.
     */
    private const BOUNDED_PUMPS = [16, 64];

    private const BOUNDED_SUFFIXES = 3;

    /**
     * The most pumps a witness through bounded repeats is run with, the one
     * the model found included (copyPumps()), the times one character of a
     * copy is written to make it longer, and the count of pumps each other
     * than the one found is run with.
     */
    private const MAX_COPY_PUMPS = 16;

    private const WIDENINGS = [2, 8, 32];

    private const COPY_PUMPS = 64;

    /**
     * The most witnesses the engine is asked about to find one it pays the
     * cost on (reproducing()), the one published included.
     */
    private const MAX_REPAIRS = 64;

    /**
     * The largest bound whose copies are written out to witness an
     * ambiguity left without witness where the repeat was read as unbounded.
     */
    private const MAX_WRITTEN_BOUND = 64;

    /**
     * @param Budget|null $pool the budget every proof of this prover draws its steps from too,
     *                          shared with other provers: running it out stops a proof as
     *                          running out its own budget does; none when each proof has its
     *                          own budget alone
     */
    public function __construct(
        private readonly int $maxStates,
        private readonly int $maxSteps,
        private readonly int $boundedRepeatCutoff,
        private readonly ?Budget $pool = null,
    ) {}

    /**
     * The outcome of the proof of one match attempt: the class proved, or
     * the limit of the model met on the way, with what was read until then.
     *
     * @param PcreTarget|null $target the PHP and PCRE2 the pattern is read for,
     *                                as its character sets go; the running
     *                                engine's reading when null
     */
    public function prove(RegexNode $regex, ?string $pattern = null, ?PcreTarget $target = null): ProofOutcome
    {
        $budget = $this->budget();
        $builder = new PnfaBuilder($regex, $budget, $this->boundedRepeatCutoff, $target);
        $stepBound = null;
        $finder = null;

        try {
            $result = $this->attempt($regex, $pattern, $builder, $budget, $stepBound, $finder, $target);
        } catch (ModelLimitException $limit) {
            $proven = null;
            if ($limit->unwitnessed) {
                $widest = $builder->widestBound();
                $proven = (null !== $widest && $widest <= self::MAX_WRITTEN_BOUND ? $this->written($regex, $pattern, $widest, $target) : null)
                    ?? $this->linearAsWritten($regex, $target);
            }

            if (null !== $proven) {
                return $proven;
            }

            $search = null === $finder ? null : [$finder->automaton, $budget];
            $result = null === $finder || $builder->hasApproximatedSets() ? null : self::lowerBound($regex, $pattern, $finder, $target);
            if (null === $result) {
                return (null === $pattern || $limit->budgetExceeded || $limit->approximated ? null : $this->beforeTheUnread($regex, $pattern, $target))
                    ?? ProofOutcome::limited($limit, $builder->abstractions(), $stepBound, $search);
            }

            return ProofOutcome::proven($result, [...$builder->abstractions(), ...(null === $limit->abstraction ? [] : [$limit->abstraction])], $stepBound, $search);
        }

        return ProofOutcome::proven($result, $builder->abstractions(), $stepBound, null === $finder ? null : [$finder->automaton, $budget]);
    }

    /**
     * The polynomial that stands below the ambiguity the proof stopped at,
     * on a witness the engine pays its cost on: the attempt costs that
     * degree or more. Null when there is none, or when no pattern is given
     * to ask the engine about.
     */
    private static function lowerBound(RegexNode $regex, ?string $pattern, AmbiguityFinder $finder, ?PcreTarget $target): ?ProofResult
    {
        try {
            $verdict = $finder->lowerBound();
        } catch (ModelLimitException) {
            return null;
        }

        return null === $verdict ? null : self::boundPaid($regex, $pattern, $verdict, $finder, $target);
    }

    /**
     * The verdict, as what the attempt costs or more, on a witness the
     * engine pays that cost on; null when there is none.
     *
     * @param Verdict $verdict
     */
    private static function boundPaid(RegexNode $regex, ?string $pattern, array $verdict, AmbiguityFinder $finder, ?PcreTarget $target): ?ProofResult
    {
        $unicode = str_contains($regex->flags, 'u');
        $literal = self::requiredLiterals($regex->pattern, $finder->automaton->pnfa->unicode, LastCodeUnit::of($regex, $target))[0] ?? null;
        $paid = self::reproducing($pattern, $verdict, $literal, $unicode, $target?->locale)
            ?? self::reproducingAnother($pattern, $verdict, $finder, $literal, $unicode, $target?->locale);

        return null === $paid ? null : self::result($paid, $unicode, RedosComplexity::Polynomial === $verdict['complexity']);
    }

    /**
     * The ambiguity of a pattern that holds a construct outside the model,
     * on a witness no path of the attempt gets past the first character of
     * such a construct on (see PnfaBuilder): the engine tries the same paths
     * there. What lies past the construct may cost more, and a polynomial is
     * a lower bound. Null when there is none, on a budget of its own.
     */
    private function beforeTheUnread(RegexNode $regex, string $pattern, ?PcreTarget $target): ?ProofOutcome
    {
        $budget = $this->budget();
        $builder = new PnfaBuilder($regex, $budget, $this->boundedRepeatCutoff, $target, endsAtTheUnread: true);

        try {
            $searches = $builder->build();
            if ($builder->hasApproximatedSets()) {
                return null;
            }

            $pnfa = $searches[0];
            $jumps = $pnfa->holdsPossessive ? SearchCostProver::jumpsOf($regex, $searches, $target ?? PcreTarget::runtime()) : [];
            $contexts = self::startContexts($pnfa);
            $finder = new AmbiguityFinder(new ItemAutomaton($pnfa, $budget, $contexts), $budget, $jumps);
            $literals = self::requiredLiterals($regex->pattern, $pnfa->unicode, LastCodeUnit::of($regex, $target));
            $verdict = self::asked($pattern, self::lookaroundWords($finder->automaton, $searches, 0), $finder, $contexts, $budget, $literals, $target?->locale);
            if (null !== $verdict && null !== $verdict['unwitnessed']) {
                $verdict = $finder->lowerBound();
            }
        } catch (ModelLimitException) {
            return null;
        }

        $result = null === $verdict || $verdict['approximated'] ? null : self::boundPaid($regex, $pattern, $verdict, $finder, $target);

        return null === $result ? null : ProofOutcome::proven($result, $builder->abstractions(), null, null);
    }

    /**
     * The attempt read on the copies of its bounded repeats, for a pattern
     * where each is bounded within the cutoff, without lookaround, and
     * every set exact: a repeat whose copies read one input in two ways,
     * read as a loop, leaves an ambiguity without witness, where the engine
     * stops at the last copy. Without loop, an attempt reads a bounded
     * stretch, and in the order the engine tries the paths, a success after
     * the repeat was left early cuts every other way through the copies:
     * linear when no input gives it more paths at once than the margin
     * allows (AmbiguityFinder::readInOrder()). Null otherwise.
     */
    private function linearAsWritten(RegexNode $regex, ?PcreTarget $target): ?ProofOutcome
    {
        $budget = $this->budget();
        $builder = new PnfaBuilder($regex, $budget, $this->boundedRepeatCutoff, $target, written: true);

        try {
            $searches = $builder->build();
            $pnfa = $searches[0];
            if (1 !== \count($searches) || [] !== $pnfa->loops || $builder->hasApproximatedSets()) {
                return null;
            }

            $automaton = new ItemAutomaton($pnfa, $budget, self::startContexts($pnfa));
            if (!(new AmbiguityFinder($automaton, $budget))->readInOrder()) {
                return null;
            }
        } catch (ModelLimitException) {
            return null;
        }

        return ProofOutcome::proven(new ProofResult(RedosComplexity::Linear, null, null, null, null, [], str_contains($regex->flags, 'u')), $builder->abstractions(), 0, [$automaton, $budget]);
    }

    /**
     * The proof again, on a budget of its own, with the bounded repeats
     * written out as their copies up to the widest bound read as unbounded:
     * such a repeat read as a loop accepts whatever follows,
     * "[^x]{0,20}(?:x|\z)" read as "[^x]*(?:x|\z)", and leaves an ambiguity
     * before it without witness, where its copies reject twenty-one
     * characters that are not an "x". The outcome when it proves the
     * attempt exponential or polynomial; null otherwise.
     */
    private function written(RegexNode $regex, ?string $pattern, int $cutoff, ?PcreTarget $target): ?ProofOutcome
    {
        $budget = $this->budget();
        $builder = new PnfaBuilder($regex, $budget, $cutoff, $target);
        $stepBound = null;
        $finder = null;

        try {
            $result = $this->attempt($regex, $pattern, $builder, $budget, $stepBound, $finder, $target);
        } catch (ModelLimitException) {
            return null;
        }

        return RedosComplexity::Linear === $result->complexity ? null : ProofOutcome::proven($result, $builder->abstractions(), $stepBound, null === $finder ? null : [$finder->automaton, $budget]);
    }

    /**
     * The proof itself. What a caller reads whichever way it ends is handed
     * back as soon as it is known: the bound once every search was read, the
     * finder of the pattern's own search once it was searched. The pattern
     * is the one the engine is asked about, as written: each check leaves
     * its limits out (WitnessCheck::withoutLimits()).
     *
     * @param-out int|null $stepBound
     * @param-out AmbiguityFinder|null $own
     *
     * @throws ModelLimitException
     */
    private function attempt(RegexNode $regex, ?string $pattern, PnfaBuilder $builder, Budget $budget, ?int &$stepBound, ?AmbiguityFinder &$own, ?PcreTarget $target): ProofResult
    {
        $searches = $builder->build();
        // A possessive or atomic run PCRE2 moves to the end of the subject in
        // one step costs the loops before it nothing.
        $jumps = $searches[0]->holdsPossessive ? SearchCostProver::jumpsOf($regex, $searches, $target ?? PcreTarget::runtime()) : [];

        // A search's automaton is kept only while a lookaround of it is still
        // to analyse: the others are released as soon as they are read, but
        // the pattern's own, which search() hands to the search-cost proof.
        $parents = [];
        foreach ($searches as $pnfa) {
            if (null !== $pnfa->parent) {
                $parents[$pnfa->parent] = true;
            }
        }

        /** @var array<int, ItemAutomaton> $automata */
        $automata = [];
        /** @var array<int, list<int>|null> $reach */
        $reach = [];
        /** @var array<int, array<int, int>> $marks */
        $marks = [];
        // Whether a search tries more paths at once than the margin allows:
        // then no attempt is proven linear.
        $beyond = false;
        $best = null;
        $ownVerdict = null;
        // The verdicts of the lookarounds' bodies, and whether the best
        // verdict is one of them.
        $inside = [];
        $bestInside = false;
        // What the engine may need for a claim to pay its cost that the
        // model leaves out of the witness: the words of the lookbehinds at
        // the start of the pattern's own search, the first literal every
        // match holds, the code unit PCRE2 requires where there is one, and
        // the words of the search's negative lookarounds (withLeads()).
        $leads = [];
        $literal = null;
        $refusals = [];
        /** @var list<list<int>> $lookaroundPumps */
        $lookaroundPumps = [];
        // A lookaround runs within the attempt that meets it: the bounds of
        // the searches add up, a ceiling for their product.
        $bound = 0;
        foreach ($searches as $index => $pnfa) {
            if (null !== $pnfa->parent && null !== $pnfa->mark) {
                // A lookaround's body starts where its mark stands, after the
                // character the outer search read last.
                $parent = $automata[$pnfa->parent];
                $contexts = array_keys($parent->markContexts[$pnfa->mark] ?? [ItemAutomaton::CONTEXT_OTHER => true]);
                $before = $reach[$pnfa->parent] ?? null;
                $to = $this->pathToMark($parent, $pnfa->mark, $budget);
                $reach[$index] = null === $before || null === $to ? null : [...$before, ...$to];
            } else {
                // The attempt at the subject's start, and when the pattern
                // looks at the character before, the later attempts of an
                // unanchored search after each kind of character.
                $contexts = self::startContexts($pnfa);
                $reach[$index] = [];
            }

            $automaton = new ItemAutomaton($pnfa, $budget, $contexts);
            if (isset($parents[$index])) {
                $automata[$index] = $automaton;
            }

            // A lookaround's body runs once for each path through its mark:
            // the paths of the search around it multiply its own.
            $finder = new AmbiguityFinder($automaton, $budget, $jumps);
            if (\count($searches) > 1) {
                $marks[$index] = $finder->checkWays(null === $pnfa->parent || null === $pnfa->mark ? 1 : max(1, $marks[$pnfa->parent][$pnfa->mark] ?? 1));
            }

            $bound = null === $bound ? null : $this->boundOf($automaton, $bound);
            $words = self::lookaroundWords($automaton, $searches, $index);
            if (null === $pnfa->parent) {
                $literals = self::requiredLiterals($regex->pattern, $pnfa->unicode, LastCodeUnit::of($regex, $target));
                [$leads, , $refusals] = $words;
                $literal = $literals[0] ?? null;
            } else {
                $literals = self::requiredLiterals($pnfa->body, $pnfa->unicode);
            }

            $verdict = null === $pnfa->parent && null !== $pattern
                ? self::asked($pattern, $words, $finder, $contexts, $budget, $literals, $target?->locale)
                : $finder->find($literals);
            if (null === $pnfa->parent) {
                $own = $finder;
                $ownVerdict = $verdict;
            }

            // Past the margin of the paths tried at once, a search found
            // linear is not proven so; an ambiguity found stands.
            $beyond = $beyond || ((null === $verdict || null === $reach[$index]) && $finder->beyondMargin());
            unset($automaton, $finder);
            if (null === $verdict || null === $reach[$index]) {
                continue;
            }

            if (null !== $pnfa->parent && RedosComplexity::Polynomial === $verdict['complexity']) {
                $lookaroundPumps[] = $verdict['pump'];
            }

            $verdict['prefix'] = [...$reach[$index], ...$verdict['prefix']];
            if (null !== $pnfa->parent) {
                $inside[] = [$verdict, $words[2]];
            }

            if (null === $best || self::better($verdict, $best)) {
                $best = $verdict;
                $bestInside = null !== $pnfa->parent;
            }
        }

        // Past the margin with a bounded repeat read as unbounded for the two
        // ways its copies read one input, the loop goes round without end
        // where the engine stops at the last copy: the copies written out
        // are what it reads, and the attempt is read whole on them. A
        // pattern with a lookaround, whose body is a search of its own, is
        // left as counted.
        if ($beyond && 1 === \count($searches) && $builder->hasAmbiguousRepeats()) {
            $beyond = !$this->withinMarginAsWritten($regex, $target);
        }

        // Known before any verdict is refused: a ceiling needs no witness,
        // but its factor is out of the model past the margin of the paths
        // tried at once.
        $stepBound = $beyond ? null : $bound;

        if (null !== $best && null !== $best['unwitnessed']) {
            throw ModelLimitException::unwitnessed($best['unwitnessed']);
        }

        // With a set read as any character, only an exponential pump through
        // exact sets is proven: a larger set can hide the rejecting suffix.
        if ($builder->hasApproximatedSets() && (null === $best || RedosComplexity::Exponential !== $best['complexity'] || $best['approximated'])) {
            throw ModelLimitException::approximated();
        }

        $unicode = str_contains($regex->flags, 'u');
        if (null === $best) {
            // Each search linear, a negative lookahead read again in a loop
            // may still cost a product, which the search read in place
            // proves where the body fails all over its witness.
            $best = $this->throughFailingLookaheads($regex, $searches, $target, null, $lookaroundPumps, $jumps);
            if (null === $best) {
                if ($beyond) {
                    throw ModelLimitException::outOfModel(\sprintf('One attempt tried more than %d paths at once', AmbiguityFinder::MAX_ACYCLIC_AMBIGUITY));
                }

                $this->rereadLookarounds($regex, $searches, $target, $jumps);

                return new ProofResult(RedosComplexity::Linear, null, null, null, null, [], $unicode);
            }

            $bestInside = true;
            $inside = [[$best, []]];
        }

        // A pump through bounded repeats read as unbounded, and nothing else
        // the model approximates, holds up to the bound only: it is a proof
        // where the engine, run as PHP runs it by default, gives up within it.
        if ($best['approximated']) {
            $best = ($best['abstracted'] ? self::givingUp($pattern, $best, $unicode, $target?->locale) : null) ?? throw ModelLimitException::approximated();
        }

        // A verdict of a lookaround's body, or one the work of the bodies
        // raises, holds where the engine pays its cost on its witness: the
        // model reads neither how the attempt gets to the body, nor whether
        // the body fails there. So does an exponential verdict of the
        // pattern's own search whose witness misses what the engine needs
        // to try the attempt the model reads (misses()). Each is asked as
        // the model built it, then with what the engine may need that the
        // model leaves out (withLeads()); the first the engine pays the
        // cost of is published. Where it pays none, the verdict of the
        // pattern's own search keeps its witness, and without one, the
        // heuristics decide.
        $claims = [];
        if (RedosComplexity::Polynomial === $best['complexity']) {
            $raised = $this->throughFailingLookaheads($regex, $searches, $target, $best, $lookaroundPumps, $jumps);
            if ($raised !== $best) {
                $claims[] = [$raised, []];
            }
        }

        if ($bestInside) {
            foreach ($inside as $claim) {
                if ($claim[0]['complexity'] === $best['complexity'] && $claim[0]['degree'] === $best['degree']) {
                    $claims[] = $claim;
                }
            }
        } elseif (RedosComplexity::Exponential === $best['complexity'] && self::misses($best, $leads, $literal, $unicode)) {
            $claims[] = [$best, []];
        }

        if ([] !== $claims) {
            $best = self::paid($pattern, self::withLeads($claims, $leads, $literal, $refusals), $unicode, $target?->locale) ?? ($bestInside ? throw ModelLimitException::unwitnessed($best['offset']) : $best);
        }

        // The witness of the pattern's own search is the attack a user
        // pastes: where the engine does not pay its cost on it, one it pays
        // it on is published, the verdict as it is. A witness PHP gave up
        // on at its default limits needs none.
        $minRepetitions = 0;
        if (!$bestInside && !$best['abstracted']) {
            $paid = self::reproducing($pattern, $best, $literal, $unicode, $target?->locale)
                ?? (null !== $own && $best === $ownVerdict ? self::reproducingAnother($pattern, $best, $own, $literal, $unicode, $target?->locale) : null);
            $minRepetitions = null === $paid ? self::triedFrom($pattern, $best, $unicode, $target?->locale) : 0;
            $best = $paid ?? $best;
        }

        return self::result($best, $unicode, minRepetitions: $minRepetitions);
    }

    /**
     * @param Verdict $verdict one with a witness
     */
    private static function result(array $verdict, bool $unicode, bool $isLowerBound = false, int $minRepetitions = 0): ProofResult
    {
        $others = [];
        foreach ([$verdict['suffix'], ...$verdict['alternatives']] as $suffix) {
            if ($suffix !== $verdict['published']) {
                $others[] = Utf8::encode($suffix, $unicode);
            }
        }

        return new ProofResult(
            $verdict['complexity'],
            $verdict['degree'],
            Utf8::encode($verdict['prefix'], $unicode),
            Utf8::encode($verdict['pump'], $unicode),
            Utf8::encode($verdict['published'], $unicode),
            array_values(array_unique($others)),
            $unicode,
            $verdict['withoutMatches'],
            $verdict['loop'],
            $isLowerBound,
            $minRepetitions,
        );
    }

    /**
     * Whether one attempt of a pattern without lookaround stays within the
     * margin of the paths tried at once (AmbiguityFinder::readWhole()) when
     * each bounded repeat within the cutoff is built as its copies, those
     * that read one input in two ways too: the search as the engine reads
     * it, where the loop such a repeat is read as holds more paths at each
     * round. Built and read on a budget of its own, which takes nothing from
     * the proofs that share one; past it, the attempt is not within.
     */
    private function withinMarginAsWritten(RegexNode $regex, ?PcreTarget $target): bool
    {
        $budget = new Budget($this->maxSteps, $this->maxStates);

        try {
            $pnfa = (new PnfaBuilder($regex, $budget, $this->boundedRepeatCutoff, $target, written: true))->build()[0];

            return null !== (new AmbiguityFinder(new ItemAutomaton($pnfa, $budget, self::startContexts($pnfa)), $budget))->readWhole();
        } catch (ModelLimitException) {
            return false;
        }
    }

    /**
     * The contexts the attempts of a pattern's own search start in: the
     * subject's start, and when the pattern looks at the character before,
     * after each kind of character.
     *
     * @return list<int>
     */
    private static function startContexts(Pnfa $pnfa): array
    {
        return $pnfa->looksBehindStart
            ? [ItemAutomaton::CONTEXT_START, ItemAutomaton::CONTEXT_WORD, ItemAutomaton::CONTEXT_NEWLINE, ItemAutomaton::CONTEXT_OTHER]
            : [ItemAutomaton::CONTEXT_START];
    }

    /**
     * What the lookarounds of a search ask of the subject around its
     * attempt, each as the shortest word its body reads: the words of the
     * lookbehinds at the attempt's start, which it needs read before it;
     * those of its positive lookaheads, read after it; and those of its
     * negative lookarounds, which make them fail. Then the most characters
     * the pattern writes in lookarounds that hold a loop.
     *
     * @param list<Pnfa> $searches
     *
     * @return array{list<list<int>>, list<list<int>>, list<list<int>>, int}
     */
    private static function lookaroundWords(ItemAutomaton $automaton, array $searches, int $index): array
    {
        $leads = [];
        $ahead = [];
        $refuting = [];
        $looped = 0;
        $atStart = [];
        foreach ($automaton->initials as $start) {
            $atStart += array_fill_keys($start['marks'], true);
        }

        foreach ($searches as $search => $sub) {
            if ($index !== $search && [] !== $sub->loops) {
                $looped += \count(array_keys($sub->kinds, Pnfa::CHAR, true));
            }

            if ($index !== $sub->parent) {
                continue;
            }

            $word = $sub->shortestWord();
            if (null === $word || [] === $word) {
                continue;
            }

            if ($sub->negative) {
                $refuting[] = $word;
            } elseif (!$sub->lookbehind) {
                $ahead[] = $word;
            } elseif (isset($atStart[$search]) && !\in_array($word, $leads, true)) {
                $leads[] = $word;
            }
        }

        return [$leads, $ahead, $refuting, $looped];
    }

    /**
     * The verdict of the pattern's own search, its witnesses asked of the
     * engine where the model cannot vouch for them: past a lookaround, past
     * an atomic body kept with every way through it, and for a pattern that
     * looks at the character before its start, whose witnesses are for a
     * retry that starts after one, and runs only where the attempts before
     * it fail.
     *
     * @param array{list<list<int>>, list<list<int>>, list<list<int>>, int} $words    as for throughLookarounds()
     * @param list<int>                                                     $contexts
     * @param list<list<int>>                                               $literals
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    private static function asked(string $pattern, array $words, AmbiguityFinder $finder, array $contexts, Budget $budget, array $literals, ?string $locale): ?array
    {
        $pnfa = $finder->automaton->pnfa;

        return [] !== $pnfa->marks
            ? self::throughLookarounds($pattern, $words, $finder, $contexts, $budget, $literals, $locale)
            : $finder->find($literals, $pnfa->looksBehindStart || [] !== $pnfa->keptWhole ? new WitnessCheck($pattern, new PcreEngine(), $locale) : null);
    }

    /**
     * The verdict of the pattern's own search when it holds a lookaround,
     * which the model leaves undecided: each witness is asked of the engine.
     * When none holds, the lookarounds the attempt crosses on its way to the
     * ambiguity, and never after it, are taken to hold, so that a success
     * after them counts, and the witness is looked for again: once crossed,
     * such a lookaround held, or the attempt failed before any backtracking.
     * That search only ever proves a class; a verdict it finds linear stays
     * unwitnessed.
     *
     * @param array{list<list<int>>, list<list<int>>, list<list<int>>, int} $words    what the lookarounds of the search ask of the subject (lookaroundWords())
     * @param list<int>                                                     $contexts
     * @param list<list<int>>                                               $literals
     * @param string|null                                                   $locale   the locale of the target, whose tables the engine is asked under
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    private static function throughLookarounds(string $pattern, array $words, AmbiguityFinder $finder, array $contexts, Budget $budget, array $literals, ?string $locale): ?array
    {
        $automaton = $finder->automaton;
        $pnfa = $automaton->pnfa;
        $check = new WitnessCheck($pattern, new PcreEngine(), $locale);
        [$leads, $ahead, $refuting, $looped] = $words;
        $verdict = $finder->find($literals, $check, $leads, $ahead, $refuting, $looped);
        $item = null === $verdict || null === $verdict['unwitnessed'] ? null : $finder->unwitnessedItem($verdict['unwitnessed']);
        if (null === $verdict || null === $item) {
            return $verdict;
        }

        $state = $automaton->states[$item];
        $after = $pnfa->reachableFrom($state);
        $held = [];
        foreach ($pnfa->marks as $mark => $search) {
            if (!isset($after[$mark]) && isset($pnfa->reachableFrom($mark)[$state])) {
                $held[] = $search;
            }
        }

        if ([] === $held) {
            return $verdict;
        }

        $again = (new AmbiguityFinder(new ItemAutomaton($pnfa, $budget, $contexts, $held), $budget, $finder->jumps))->find($literals, $check, $leads, $ahead, $refuting, $looped);
        if (null === $again || null !== $again['unwitnessed'] || self::outranks($verdict['complexity'], $verdict['degree'], $again['complexity'], $again['degree'])) {
            return $verdict;
        }

        return $again;
    }

    /**
     * Refuses a linear verdict whose lookaround reads a run again at each
     * step of a loop. A lookaround runs each time the attempt passes it, and
     * its body is a search of its own: one that reads a run, from each
     * position a loop around or before it gives, costs the attempt a
     * product, quadratic or more, though each search alone is linear and
     * PCRE2's step counter grows only linearly. The pattern is built again
     * with its lookarounds read in place, and a loop that links, on one word,
     * to a loop inside one of them refuses the proof. A lookbehind reads at
     * most a bounded run back, but a lookahead it holds reads on. Only a
     * lookaround holding a loop of the pattern's own can read a run, so only
     * then is the pattern built again, on a budget of its own, its attempts
     * started after each kind of character: a pattern that does not look
     * at the character before reads the same from each.
     *
     * @param list<Pnfa>       $searches
     * @param array<int, true> $jumps    where the runs PCRE2 moves in one step read
     *
     * @throws ModelLimitException
     */
    private function rereadLookarounds(RegexNode $regex, array $searches, ?PcreTarget $target, array $jumps): void
    {
        $loops = false;
        foreach ($searches as $pnfa) {
            $loops = $loops || (null !== $pnfa->parent && [] !== array_diff($pnfa->loops, array_keys($pnfa->abstractedLoops)));
        }

        if (!$loops) {
            return;
        }

        $budget = $this->budget();
        $inPlace = (new PnfaBuilder($regex, $budget, $this->boundedRepeatCutoff, $target, true))->build()[0];
        $contexts = [ItemAutomaton::CONTEXT_START, ItemAutomaton::CONTEXT_WORD, ItemAutomaton::CONTEXT_NEWLINE, ItemAutomaton::CONTEXT_OTHER];
        $offset = (new AmbiguityFinder(new ItemAutomaton($inPlace, $budget, $contexts), $budget, $jumps))->rereadLookaround();
        if (null !== $offset) {
            throw ModelLimitException::rereadLookaround($offset);
        }
    }

    /**
     * A polynomial verdict raised by the work of the negative lookaheads a
     * loop reads again. Each search alone misses that product: a body read
     * at each step of a loop costs its own degree at each. Where the body
     * fails, the engine reads all of it, then goes on past the lookahead,
     * which holds: exactly the search built with its lookarounds in place,
     * each body a branch tried first that ends nowhere. So the polynomial
     * that search proves stands for the engine on a witness every body
     * fails on from each position before its suffix (bodyFailsOn()): one of
     * its rejecting suffixes is published, the first such. Its pump must be
     * the pump of a lookahead's own polynomial, so that the body costs its
     * degree on that witness, and not only on another word the chain reads.
     * Where every search is linear, no verdict yet, a polynomial the search
     * read in place proves links a loop outside a body to one inside it on
     * the pump, every loop of its chain reading that word: the body reads
     * the run the pump writes from each position the loop gives, and a
     * polynomial on a witness it fails on stands. So /^(?:(?!a+b)a)+$/ is
     * proven quadratic, as the engine runs it.
     * A positive lookahead or a lookbehind is read otherwise in place, and
     * the verdict is then left as it is; so it is when that search runs out
     * of budget, proves no higher degree, or finds no such witness.
     *
     * @param list<Pnfa>       $searches
     * @param Verdict|null     $best            the verdict of the searches, null when each is linear
     * @param list<list<int>>  $lookaroundPumps the pumps of the lookarounds' own polynomials
     * @param array<int, true> $jumps           where the runs PCRE2 moves in one step read
     *
     * @return ($best is null ? Verdict|null : Verdict)
     */
    private function throughFailingLookaheads(RegexNode $regex, array $searches, ?PcreTarget $target, ?array $best, array $lookaroundPumps, array $jumps): ?array
    {
        $loops = false;
        $bodies = [];
        foreach ($searches as $pnfa) {
            if (null === $pnfa->parent) {
                continue;
            }

            if ($pnfa->lookbehind || !$pnfa->negative) {
                return $best;
            }

            $bodies[] = $pnfa;
            $loops = $loops || [] !== array_diff($pnfa->loops, array_keys($pnfa->abstractedLoops));
        }

        if (!$loops) {
            return $best;
        }

        $budget = $this->budget();

        try {
            $inPlace = (new PnfaBuilder($regex, $budget, $this->boundedRepeatCutoff, $target, true))->build()[0];
            $verdict = (new AmbiguityFinder(new ItemAutomaton($inPlace, $budget, self::startContexts($inPlace)), $budget, $jumps))->find(self::requiredLiterals($regex->pattern, $inPlace->unicode, LastCodeUnit::of($regex, $target)));
            if (null === $verdict || RedosComplexity::Polynomial !== $verdict['complexity'] || $verdict['approximated'] || null !== $verdict['unwitnessed']
                || ($verdict['degree'] ?? 0) <= (null === $best ? 1 : $best['degree'] ?? 0) || (null !== $best && !\in_array($verdict['pump'], $lookaroundPumps, true))) {
                return $best;
            }

            foreach ([$verdict['published'], $verdict['suffix'], ...$verdict['alternatives']] as $suffix) {
                $fails = true;
                foreach ($bodies as $body) {
                    $fails = $fails && self::bodyFailsOn($body, $verdict['prefix'], $verdict['pump'], $suffix, $budget);
                }

                if ($fails) {
                    $verdict['published'] = $suffix;

                    return $verdict;
                }
            }
        } catch (ModelLimitException) {
            return $best;
        }

        return $best;
    }

    /**
     * Whether the body of a lookahead matches from no position of the
     * prefix and the pumps, whatever the number of pumps, the suffix after
     * them. Every path of the body is followed at once, one started at each
     * position; a check the model does not decide (an anchor, a boundary, a
     * lookaround in the body) is taken to hold, so that a match is found
     * wherever the engine could find one. The paths alive where a pump
     * starts are the same set again after a few pumps: once one comes
     * back, every number of pumps has been read.
     *
     * @param list<int> $prefix
     * @param list<int> $pump
     * @param list<int> $suffix
     *
     * @throws ModelLimitException
     */
    private static function bodyFailsOn(Pnfa $body, array $prefix, array $pump, array $suffix, Budget $budget): bool
    {
        $alive = [];
        foreach ($prefix as $character) {
            $alive = self::readBody($body, [...$alive, $body->start], $character, $budget);
            if (null === $alive) {
                return false;
            }
        }

        $seen = [];
        while (!isset($seen[$key = implode(',', $alive)])) {
            $seen[$key] = true;
            $after = $alive;
            foreach ($suffix as $character) {
                $after = null === $after ? null : self::readBody($body, $after, $character, $budget);
            }

            if (null === $after || null === self::readBody($body, $after, null, $budget)) {
                return false;
            }

            foreach ($pump as $character) {
                $alive = self::readBody($body, [...$alive, $body->start], $character, $budget);
                if (null === $alive) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The states the paths of the body stand at after reading the
     * character, from those they stand at before it, sorted; null once one
     * of them succeeds before it. The end of the subject is read as null.
     *
     * @param list<int> $states
     *
     * @throws ModelLimitException
     *
     * @return list<int>|null
     */
    private static function readBody(Pnfa $body, array $states, ?int $character, Budget $budget): ?array
    {
        $seen = [];
        $after = [];
        while ([] !== $states) {
            $state = array_pop($states);
            if (isset($seen[$state])) {
                continue;
            }

            $seen[$state] = true;
            $budget->step();
            switch ($body->kinds[$state]) {
                case Pnfa::FINAL:
                    return null;

                case Pnfa::EPSILON:
                    array_push($states, ...$body->targets[$state]);

                    break;

                case Pnfa::LEAVE:
                    $states[] = $body->next[$state];
                    $states[] = $body->exits[$state];

                    break;

                case Pnfa::CHAR:
                    if (null !== $character && $body->sets[$state]->contains($character)) {
                        $after[$body->next[$state]] = true;
                    }

                    break;

                case Pnfa::PEEK:
                    if (null === $character ? $body->ends[$state] : $body->sets[$state]->contains($character)) {
                        $states[] = $body->next[$state];
                    }

                    break;

                default:
                    $states[] = $body->next[$state];
            }
        }

        $after = array_keys($after);
        sort($after);

        return $after;
    }

    /**
     * A budget of the prover's limits, drawing its steps from the pool too
     * when there is one.
     */
    private function budget(): Budget
    {
        return new Budget($this->maxSteps, $this->maxStates, $this->pool);
    }

    /**
     * The searches' bound so far plus this automaton's, on a budget of its
     * own so that it takes nothing from the proof; null for an exponential
     * ambiguity or a budget run out.
     */
    private function boundOf(ItemAutomaton $automaton, int $sofar): ?int
    {
        try {
            $bound = (new AmbiguityFinder($automaton, $this->budget()))->stepBound();
        } catch (ModelLimitException) {
            return null;
        }

        return null === $bound ? null : $sofar + $bound;
    }

    /**
     * The verdict of an exponential pump that goes round bounded repeats
     * read as unbounded, on the witness the engine, under PHP's default
     * limits and the tables of the target's locale, gives up on at the
     * backtrack limit; null when it gives up on none. Past its bound a
     * repeat takes no more copies and the cost stops growing, so only the
     * engine says whether the bound leaves enough of them: "(?:a|a){1,40}"
     * does on 24 letters and a "!", "(?:a|a){1,16}" never does.
     *
     * The pump as the model found it is tried first, then the pumps the
     * copies of such a repeat may hold (copyPumps()): a copy grows,
     * "/^\d(?::\d+\.?\d*){0,15}\z/" on ":000" where ":00" reads two ways
     * each, and "/^(-?[a-z]+){1,7}\.json$/i" on "-" and 32 "A" where "-AA"
     * ends each copy at its hyphen, or a copy splits a run in more ways
     * than the pump reads. The pump as found is run with 16 pumps, then 64, with each of
     * the first rejecting suffixes, the others with 64 and the suffix
     * published, each attempt pinned to the start with the "A" modifier:
     * the search tries that attempt first, so each run costs the limit at
     * most, whatever the length of the subject.
     *
     * @param Verdict     $verdict
     * @param string|null $locale  the LC_CTYPE locale the pattern runs under; the one PHP
     *                             compiles under now when null
     *
     * @return Verdict|null
     */
    private static function givingUp(?string $pattern, array $verdict, bool $unicode, ?string $locale): ?array
    {
        if (null === $pattern || !\function_exists('ini_set')) {
            return null;
        }

        $engine = new PcreEngine();
        $pinned = $engine->prepare(WitnessCheck::withoutLimits($pattern)).'A';
        $limits = new PcreLimits(self::DEFAULT_BACKTRACK_LIMIT, self::DEFAULT_RECURSION_LIMIT);
        $suffixes = \array_slice([$verdict['suffix'], ...$verdict['alternatives']], 0, self::BOUNDED_SUFFIXES);
        $found = null;
        CharacterTables::under($locale ?? CharacterTables::current(), static function () use ($engine, $limits, $pinned, $verdict, $unicode, $suffixes, &$found): void {
            $tried = 0;
            foreach ([[$verdict['prefix'], $verdict['pump'], []], ...self::copyPumps($verdict['prefix'], $verdict['pump'])] as [$prefix, $pump, $rest]) {
                if (++$tried > self::MAX_COPY_PUMPS) {
                    return;
                }

                foreach (1 === $tried ? $suffixes : [$verdict['published']] as $suffix) {
                    $tail = [...$rest, ...$suffix];
                    foreach (1 === $tried ? self::BOUNDED_PUMPS : [self::COPY_PUMPS] as $pumps) {
                        $subject = Utf8::encode($prefix, $unicode).str_repeat(Utf8::encode($pump, $unicode), $pumps).Utf8::encode($tail, $unicode);
                        $match = $verdict['withoutMatches'] ? $engine->test($pinned, $subject, $limits) : $engine->match($pinned, $subject, limits: $limits);
                        if (\PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError) {
                            $found = [$prefix, $pump, $tail];

                            return;
                        }
                    }
                }
            }
        });

        if (null === $found) {
            return null;
        }

        return self::witnessed($verdict, ...$found);
    }

    /**
     * The pumps one copy of a bounded repeat may hold, each with what
     * leads it and what follows it: the pump with one of its characters
     * written 2, 8 and 32 times, each copy then reading a longer run, then
     * a part of the pump inside one copy, pumped where the rest of the
     * copy stands around it.
     *
     * @param list<int> $prefix
     * @param list<int> $pump
     *
     * @return list<array{list<int>, list<int>, list<int>}> the prefix, the pump, and what
     *                                                      comes before the suffix
     */
    private static function copyPumps(array $prefix, array $pump): array
    {
        $length = \count($pump);
        $pumps = [];
        foreach ($pump as $at => $character) {
            foreach (self::WIDENINGS as $times) {
                $pumps[] = [$prefix, [...\array_slice($pump, 0, $at), ...array_fill(0, $times, $character), ...\array_slice($pump, $at + 1)], []];
            }
        }

        for ($start = 0; $start < $length; $start++) {
            for ($end = $start + 1; $end <= $length; $end++) {
                if (0 !== $start || $length !== $end) {
                    $pumps[] = [[...$prefix, ...\array_slice($pump, 0, $start)], \array_slice($pump, $start, $end - $start), \array_slice($pump, $end)];
                }
            }
        }

        return $pumps;
    }

    /**
     * The verdict on another witness: the suffix it was found on is the
     * one published, with no other beside it.
     *
     * @param Verdict   $verdict
     * @param list<int> $prefix
     * @param list<int> $pump
     * @param list<int> $suffix
     *
     * @return Verdict
     */
    private static function witnessed(array $verdict, array $prefix, array $pump, array $suffix): array
    {
        return ['prefix' => $prefix, 'pump' => $pump, 'suffix' => $suffix, 'alternatives' => [], 'published' => $suffix] + $verdict;
    }

    /**
     * The verdict on a witness the engine pays its cost on, as PHP runs the
     * search (WitnessCheck::pays()), with every start-up optimization: the
     * one published first, then its other suffixes. Then, where the code
     * unit PCRE2 requires is missing, so that it rejects the subject before
     * it tries an attempt, the witness with it at each place of the prefix,
     * of one copy of the pump read after the prefix, and of the suffix: a
     * place where a loop before the pump reads it, as the "}" of
     * "/(\.[^{]+)\s*\{\s*([^}]+)\s*}/" in ".}!{", or after which the
     * attempt still fails. Then the pumps one copy of a bounded repeat may
     * hold (copyPumps()). Null where the engine pays none of them, or when
     * no pattern is given to ask it about.
     *
     * @param Verdict        $verdict
     * @param list<int>|null $literal the code unit PCRE2 requires, or the first literal every match holds
     * @param string|null    $locale  the locale of the target, whose tables the engine is asked under
     * @param int            $tried   how many the engine was asked about, over several calls
     *
     * @return Verdict|null
     */
    private static function reproducing(?string $pattern, array $verdict, ?array $literal, bool $unicode, ?string $locale, int &$tried = 0): ?array
    {
        if (null === $pattern) {
            return null;
        }

        $check = new WitnessCheck($pattern, new PcreEngine(), $locale);

        try {
            foreach (self::repairs($verdict, $literal) as $repair => [$prefix, $pump, $suffix]) {
                if (++$tried > self::MAX_REPAIRS) {
                    break;
                }

                if ($check->pays($verdict['complexity'], Utf8::encode($prefix, $unicode), Utf8::encode($pump, $unicode), Utf8::encode($suffix, $unicode), $verdict['withoutMatches'])) {
                    return 0 === $repair ? $verdict : self::witnessed($verdict, $prefix, $pump, $suffix);
                }
            }
        } catch (InvalidRegexOptionException) {
            // Tables of a locale the machine cannot set: the engine cannot
            // be asked under them.
        }

        return null;
    }

    /**
     * The repetitions from which the engine tries the witness published, for
     * one it pays nothing on before (WitnessCheck::triedFrom()); 0 when it
     * tries it at once, or cannot be asked.
     *
     * @param Verdict $verdict
     */
    private static function triedFrom(?string $pattern, array $verdict, bool $unicode, ?string $locale): int
    {
        if (null === $pattern) {
            return 0;
        }

        try {
            return (new WitnessCheck($pattern, new PcreEngine(), $locale))->triedFrom(Utf8::encode($verdict['prefix'], $unicode), Utf8::encode($verdict['pump'], $unicode), Utf8::encode($verdict['published'], $unicode), $verdict['withoutMatches']);
        } catch (InvalidRegexOptionException) {
            return 0;
        }
    }

    /**
     * The verdict on another witness of its pump the engine pays its cost
     * on, where it pays it on none reproducing() asks about.
     *
     * @param Verdict        $verdict one of the finder
     * @param list<int>|null $literal
     *
     * @return Verdict|null
     */
    private static function reproducingAnother(?string $pattern, array $verdict, AmbiguityFinder $finder, ?array $literal, bool $unicode, ?string $locale): ?array
    {
        if (null === $pattern) {
            return null;
        }

        $tried = 0;

        try {
            foreach ($finder->otherWitnesses($verdict, $literal) as $other) {
                $paid = self::reproducing($pattern, $other, $literal, $unicode, $locale, $tried);
                if (null !== $paid) {
                    return $paid;
                }
            }
        } catch (ModelLimitException) {
            // The verdict is proven whatever its other witnesses are.
        }

        return null;
    }

    /**
     * The witnesses reproducing() asks the engine about, in order.
     *
     * @param Verdict        $verdict
     * @param list<int>|null $literal
     *
     * @return \Generator<int, array{list<int>, list<int>, list<int>}>
     */
    private static function repairs(array $verdict, ?array $literal): \Generator
    {
        $prefix = $verdict['prefix'];
        $pump = $verdict['pump'];
        $published = $verdict['published'];
        yield [$prefix, $pump, $published];
        foreach ([$verdict['suffix'], ...$verdict['alternatives']] as $suffix) {
            if ($suffix !== $published) {
                yield [$prefix, $pump, $suffix];
            }
        }

        // PCRE2 looks for it after the code unit the match starts with: the
        // "/" of "/\*" is not the one its "\*/" needs.
        $held = ','.implode(',', [...\array_slice($prefix, 1), ...$pump, ...$pump, ...$published]).',';
        if (null !== $literal && [] !== $literal && !str_contains($held, ','.implode(',', $literal).',')) {
            for ($at = 0; $at <= \count($prefix); $at++) {
                yield [self::inserted($prefix, $at, $literal), $pump, $published];
            }

            for ($at = 0; $at <= \count($pump); $at++) {
                yield [[...$prefix, ...self::inserted($pump, $at, $literal)], $pump, $published];
            }

            for ($at = 0; $at <= \count($published); $at++) {
                yield [$prefix, $pump, self::inserted($published, $at, $literal)];
            }
        }

        foreach (self::copyPumps($prefix, $pump) as [$lead, $inner, $rest]) {
            yield [$lead, $inner, [...$rest, ...$published]];
        }
    }

    /**
     * The characters with the word written at the place given.
     *
     * @param list<int> $characters
     * @param list<int> $word
     *
     * @return list<int>
     */
    private static function inserted(array $characters, int $at, array $word): array
    {
        return [...\array_slice($characters, 0, $at), ...$word, ...\array_slice($characters, $at)];
    }

    /**
     * Whether the witness of a verdict misses what the engine needs to try
     * the attempt the model reads: the first literal every match holds,
     * whose code unit PCRE2 looks for before it tries one where it requires
     * it, or, ahead of the witness, the word of a lookbehind at the start
     * of the search.
     *
     * @param Verdict         $verdict
     * @param list<list<int>> $leads   the words of the lookbehinds at the start of the search
     * @param list<int>|null  $literal the first literal every match of the search holds
     */
    private static function misses(array $verdict, array $leads, ?array $literal, bool $unicode): bool
    {
        if (null !== $literal && !str_contains(Utf8::encode([...$verdict['prefix'], ...$verdict['pump'], ...$verdict['published']], $unicode), Utf8::encode($literal, $unicode))) {
            return true;
        }

        foreach ($leads as $lead) {
            if ($lead === \array_slice($verdict['prefix'], 0, \count($lead))) {
                return false;
            }
        }

        return [] !== $leads;
    }

    /**
     * The witnesses to ask the engine about for the claims, each with the
     * suffixes to try besides its own: every claim as the model built it,
     * then led by the word of each lookbehind at the start of the pattern's
     * own search, then by the first literal every match holds, the code
     * unit PCRE2 requires where there is one. The suffixes besides are the
     * claim's suffix followed by each word a negative lookaround of its
     * body refuses, then by that literal, alone and before each word a
     * negative lookaround of the pattern's own search refuses.
     *
     * @param non-empty-list<array{Verdict, list<list<int>>}> $claims   each with the words the negative lookarounds of its body refuse
     * @param list<list<int>>                                 $leads    the words of the lookbehinds at the start of the pattern's own search
     * @param list<int>|null                                  $literal  the first literal every match holds
     * @param list<list<int>>                                 $refusals the words the negative lookarounds of the pattern's own search refuse
     *
     * @return non-empty-list<array{Verdict, list<list<int>>}>
     */
    private static function withLeads(array $claims, array $leads, ?array $literal, array $refusals): array
    {
        $after = [];
        if (null !== $literal) {
            $after[] = $literal;
            foreach ($refusals as $refusal) {
                $after[] = [...$literal, ...$refusal];
            }
        }

        $asked = [];
        foreach ($claims as [$claim, $refusing]) {
            $besides = [];
            foreach ([...$refusing, ...$after] as $word) {
                $besides[] = [...$claim['suffix'], ...$word];
            }

            $asked[] = [$claim, $besides];
        }

        $led = [];
        foreach (null === $literal ? $leads : [...$leads, $literal] as $lead) {
            foreach ($asked as [$claim, $besides]) {
                $claim['prefix'] = [...$lead, ...$claim['prefix']];
                $led[] = [$claim, $besides];
            }
        }

        return [...$asked, ...$led];
    }

    /**
     * The first of the claims the engine pays the cost of on its witness
     * (WitnessCheck::pays()), with the first of its suffixes it pays it on
     * to publish, its own before those given besides; null when it pays
     * none, or when no pattern is given to ask it about.
     *
     * @param non-empty-list<array{Verdict, list<list<int>>}> $claims each with the suffixes to try besides its own
     * @param string|null                                     $locale the locale of the target, whose tables the engine is asked under
     *
     * @return Verdict|null
     */
    private static function paid(?string $pattern, array $claims, bool $unicode, ?string $locale): ?array
    {
        if (null === $pattern) {
            return null;
        }

        $check = new WitnessCheck($pattern, new PcreEngine(), $locale);
        foreach ($claims as [$verdict, $besides]) {
            $prefix = Utf8::encode($verdict['prefix'], $unicode);
            $pump = Utf8::encode($verdict['pump'], $unicode);
            foreach (array_unique([$verdict['published'], $verdict['suffix'], ...$verdict['alternatives'], ...$besides], \SORT_REGULAR) as $suffix) {
                if ($check->pays($verdict['complexity'], $prefix, $pump, Utf8::encode($suffix, $unicode), $verdict['withoutMatches'])) {
                    $verdict['published'] = $suffix;

                    return $verdict;
                }
            }
        }

        return null;
    }

    /**
     * Whether a verdict outranks another: a higher class or degree; at a tie,
     * a witnessed exact pump over an approximated or unwitnessed one.
     *
     * @param Verdict $verdict
     * @param Verdict $than
     */
    private static function better(array $verdict, array $than): bool
    {
        if (self::outranks($verdict['complexity'], $verdict['degree'], $than['complexity'], $than['degree'])) {
            return true;
        }

        $tie = $verdict['complexity'] === $than['complexity'] && $verdict['degree'] === $than['degree'];
        $exact = !$verdict['approximated'] && null === $verdict['unwitnessed'];
        $thanExact = !$than['approximated'] && null === $than['unwitnessed'];

        return $tie && $exact && !$thanExact;
    }

    /**
     * Literals every match of the search holds, the one it ends with first,
     * then the runs of literals the search must read, from the last one,
     * found down through mandatory groups and repeats, atomic and possessive
     * ones included: PCRE gives up at once on a subject without a literal it
     * requires, so a replayed witness needs it.
     *
     * Where the code unit PCRE2 looks for is given, its character comes
     * first, in place of the literal a match ends with: PCRE2 looks for that
     * code unit alone, which a literal a match may end with need not hold,
     * and a whole literal may let the pattern match.
     *
     * @param int|null $unit the character of the code unit PCRE2 requires last
     *
     * @return list<list<int>>
     */
    private static function requiredLiterals(NodeInterface $search, bool $unicode, ?int $unit = null): array
    {
        $literals = [];
        $whole = $search->accept(new LiteralExtractor());
        if (null !== $unit) {
            $literals[] = Utf8::character($unit, $unicode);
        } elseif ($whole instanceof LiteralSet) {
            foreach ($whole->suffixes as $suffix) {
                if ('' !== $suffix) {
                    $literals[] = $suffix;

                    break;
                }
            }
        }

        foreach (array_reverse(self::mandatoryRuns($search, $unicode)) as $literal) {
            if (!\in_array($literal, $literals, true)) {
                $literals[] = $literal;
            }
        }

        $decoded = [];
        foreach ($literals as $literal) {
            $characters = Utf8::decode($literal, $unicode);
            if (null !== $characters && [] !== $characters) {
                $decoded[] = $characters;
            }
        }

        return $decoded;
    }

    /**
     * The runs of literal characters every match of the node reads, in
     * order.
     *
     * @return list<string>
     */
    private static function mandatoryRuns(NodeInterface $node, bool $unicode): array
    {
        $single = self::literalOf($node, $unicode);
        if (null !== $single) {
            return [$single];
        }

        if ($node instanceof GroupNode) {
            return \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::Atomic, GroupType::InlineFlags], true)
                ? self::mandatoryRuns($node->child, $unicode)
                : [];
        }

        if ($node instanceof QuantifierNode) {
            return ($node->bounds->min ?? 0) >= 1 ? self::mandatoryRuns($node->node, $unicode) : [];
        }

        if (!$node instanceof SequenceNode) {
            $set = $node->accept(new LiteralExtractor());

            return $set instanceof LiteralSet && '' !== self::commonPrefix($set->prefixes) ? [self::commonPrefix($set->prefixes)] : [];
        }

        $runs = [];
        $run = '';
        foreach ($node->children as $child) {
            $literal = self::literalOf($child, $unicode);
            if (null !== $literal) {
                $run .= $literal;

                continue;
            }

            if ('' !== $run) {
                $runs[] = $run;
                $run = '';
            }

            array_push($runs, ...self::mandatoryRuns($child, $unicode));
        }

        if ('' !== $run) {
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * The literal a node is, written plainly or as one escaped character.
     */
    private static function literalOf(NodeInterface $node, bool $unicode): ?string
    {
        if ($node instanceof LiteralNode) {
            return '' === $node->value ? null : $node->value;
        }

        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return Utf8::character($node->codePoint, $unicode);
        }

        return null;
    }

    /**
     * @param array<string> $prefixes
     */
    private static function commonPrefix(array $prefixes): string
    {
        $common = null;
        foreach ($prefixes as $prefix) {
            if (null === $common) {
                $common = $prefix;

                continue;
            }

            $length = 0;
            $limit = min(\strlen($common), \strlen($prefix));
            while ($length < $limit && $common[$length] === $prefix[$length]) {
                $length++;
            }

            $common = substr($common, 0, $length);
        }

        return $common ?? '';
    }

    private static function outranks(RedosComplexity $complexity, ?int $degree, RedosComplexity $than, ?int $thanDegree): bool
    {
        if ($complexity === $than) {
            return ($degree ?? 0) > ($thanDegree ?? 0);
        }

        return RedosComplexity::Exponential === $complexity;
    }

    /**
     * The shortest input after which the search passes the mark of a
     * sub-search.
     *
     * @return list<int>|null
     */
    private function pathToMark(ItemAutomaton $automaton, int $mark, Budget $budget): ?array
    {
        if (\in_array($mark, $automaton->initials[0]['marks'], true)) {
            return [];
        }

        $paths = [];
        $queue = [];
        foreach ($automaton->initials[0]['items'] as $item) {
            if (!$automaton->isFinal($item) && !isset($paths[$item])) {
                $paths[$item] = [];
                $queue[] = $item;
            }
        }

        for ($head = 0; $head < \count($queue); $head++) {
            $budget->step();
            $item = $queue[$head];
            $path = [...$paths[$item], $automaton->representatives[ItemAutomaton::first($automaton->masks[$item])]];
            if (\in_array($mark, $automaton->marksAfter[$item], true)) {
                return $path;
            }

            foreach ($automaton->successors[$item] as $successor) {
                if (!$automaton->isFinal($successor) && !isset($paths[$successor])) {
                    $paths[$successor] = $path;
                    $queue[] = $successor;
                }
            }
        }

        return null;
    }
}
