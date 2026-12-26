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

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Analysis\LiteralExtractor;
use PHPRegex\Parser\Analysis\LiteralSet;
use PHPRegex\Parser\Engine\IniFlag;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\BackrefNode;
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
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosComplexity;

/**
 * The complexity class of one match attempt of a backtracking engine that
 * follows PCRE's order, after Weideman et al., "Analyzing Matching Time
 * Behavior of Backtracking Regular Expression Matchers by Using Ambiguity
 * of NFA" (2016).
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
     * The largest bound whose copies are written out to witness an
     * ambiguity left without witness where the repeat was read as unbounded.
     */
    private const MAX_WRITTEN_BOUND = 64;

    /**
     * What the engine is asked for one pattern, at most, in steps of the
     * analysis, about two microseconds each (Budget::engineRun()): half a
     * second for what a step costs as AttemptWeight estimates it, and about
     * a second on the worst pattern measured.
     */
    private const MAX_ENGINE_STEPS = 250_000;

    /**
     * What the engine is asked besides for the least length of a text it
     * pays, in the interpreter, then under the JIT, 0.45 second each at most,
     * and for the last questions of an exponential proof, half a second.
     */
    private const MAX_LENGTH_STEPS = 225_000;

    private const MAX_LAST_STEPS = 250_000;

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
        $proof = new PartialProof($budget);
        // Every question to the engine, whatever proof asks it, draws on one
        // budget: a text the engine takes seconds on costs the pattern its
        // proof, never those seconds.
        $asking = new Budget(self::MAX_ENGINE_STEPS, 1, $this->pool);

        try {
            $result = $this->attempt($regex, $pattern, $builder, $budget, $asking, $proof, $target);
        } catch (ModelLimitException $limit) {
            $proven = null;
            // A question without an answer takes nothing from what the
            // structure of the pattern says.
            $kept = $proof->unconfirmed;
            if ($limit->unwitnessed) {
                $widest = $builder->widestBound();
                $proven = (null !== $widest && $widest <= self::MAX_WRITTEN_BOUND ? $this->written($regex, $pattern, $widest, $asking, $target, null === $kept ? $this->budget() : $this->part(2)) : null)
                    ?? $this->linearAsWritten($regex, $target);
            }

            if (null !== $kept && (null === $proven?->result || self::outranks($kept->complexity, $kept->degree, $proven->result->complexity, $proven->result->degree))) {
                return ProofOutcome::proven($kept, [...$builder->abstractions(), ...$proof->abstractions()], $proof->stepBound, $proof->search());
            }

            if (null !== $proven) {
                return $proven;
            }

            $result = $builder->hasApproximatedSets() ? null : $proof->lowerBound();
            if (null === $result) {
                return (null === $pattern || $limit->budgetExceeded || $limit->approximated ? null : $this->beforeTheUnread($regex, $pattern, $asking, $target))
                    ?? ProofOutcome::limited($limit, $builder->abstractions(), $proof->stepBound, $proof->search());
            }

            return ProofOutcome::proven($proof->settled($result), [...$builder->abstractions(), ...(null === $limit->abstraction ? [] : [$limit->abstraction])], $proof->stepBound, $proof->search());
        }

        $result = $proof->settled($result);

        return ProofOutcome::proven($result, [...$builder->abstractions(), ...$proof->abstractions()], $proof->stepBound, $proof->search());
    }

    /**
     * What a proof reads the pattern's own search with: what finds its
     * ambiguities, the literals every match holds, what asks the engine
     * about its attempts, as written: each check leaves its limits out
     * (WitnessCheck::withoutLimits()), and what looks for a text the engine
     * pays a verdict on; the last two null where it cannot be asked.
     *
     * @param list<Pnfa> $searches
     *
     * @throws ModelLimitException
     *
     * @return array{AmbiguityFinder, list<list<int>>, WitnessCheck|null, PayingWitness|null}
     */
    private static function ownSearch(RegexNode $regex, ?string $pattern, array $searches, Budget $budget, Budget $asking, ?PcreTarget $target): array
    {
        $check = null === $pattern ? null : self::check($pattern, $regex, $searches, $asking, $target);
        // A possessive or atomic run PCRE2 moves to the end of the subject in
        // one step costs the loops before it nothing.
        $jumps = SearchCostProver::jumpsOf($regex, $searches, $target ?? PcreTarget::runtime());
        $finder = new AmbiguityFinder(new ItemAutomaton($searches[0], $budget, self::startContexts($searches[0])), $budget, $jumps);
        $literals = self::requiredLiterals($regex->pattern, $searches[0]->unicode, LastCodeUnit::of($regex, $target));

        return [$finder, $literals, $check, null === $check?->cost ? null : new PayingWitness($check->cost, $searches[0]->unicode, $literals[0] ?? null)];
    }

    /**
     * What asks the engine about the attempts of the pattern, every question
     * drawing on the budget.
     *
     * @param list<Pnfa> $searches
     */
    private static function check(string $pattern, RegexNode $regex, array $searches, Budget $asking, ?PcreTarget $target): WitnessCheck
    {
        $target ??= PcreTarget::runtime();
        $engine = new PcreEngine();
        $weight = AttemptWeight::of($regex, $pattern);
        // A step that reads the rest of the text is as dear as the text is
        // long: each character is counted then, whatever reads it.
        $rewritten = $weight->looksAtRuns() || $searches[0]->holdsPossessive || [] !== $searches[0]->madePossessive || [] !== $searches[0]->runsToTheEnd;
        $countable = $rewritten ? SearchCostProver::countable($pattern, $regex, $searches, $target) : $pattern;
        if ($countable !== $pattern) {
            // A group for each character of ".{200,6000}" may be more than
            // PCRE2 compiles.
            $countable = null === $engine->compile($countable) ? $countable : $pattern;
            $weight = AttemptWeight::of($regex, $countable);
        }

        $isTied = str_contains($regex->flags, 'A') || \in_array(Pnfa::CONTINUATION, $searches[0]->kinds, true);
        $jit = self::asksTheJit($regex, $target) ? PcreEngine::withJit() : null;

        return new WitnessCheck($pattern, $asking, $engine, $target->locale, WitnessCost::of($pattern, $countable, $engine, $asking, $target->locale, $isTied, $weight, $jit, [new Budget(self::MAX_LENGTH_STEPS, 1), new Budget(self::MAX_LENGTH_STEPS, 1), new Budget(self::MAX_LAST_STEPS, 1)]), $weight);
    }

    /**
     * Whether what the JIT answers on the pattern is what the JIT of the
     * target does: it is on, it is the one of the release the pattern is
     * read for, and nothing in the pattern makes its answer another one than
     * PHP's. Not where that JIT may write out of bounds, nor for a pattern
     * that sets how its text is read, nor for a lookaround that is not
     * atomic, which it runs otherwise than the interpreter.
     */
    private static function asksTheJit(RegexNode $regex, PcreTarget $target): bool
    {
        $runtime = PcreTarget::runtime();

        return $target->pcreVersion === $runtime->pcreVersion
            && \function_exists('ini_get')
            && IniFlag::isOn((string) \ini_get('pcre.jit'))
            && ($regex->isUnicode() || !\in_array('UTF', StartOptions::items($regex->source ?? ''), true))
            && !$runtime->jitMayWriteOutOfBounds($regex)
            && !self::holdsNonAtomicLookaround($regex->pattern);
    }

    private static function holdsNonAtomicLookaround(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && '*' === $node->flags) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsNonAtomicLookaround($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ambiguity of a pattern that holds a construct outside the model,
     * on a witness no path of the attempt gets past the first character of
     * such a construct on (see PnfaBuilder): the engine tries the same paths
     * there. What lies past the construct may cost more, and a polynomial is
     * a lower bound. Null when there is none, on a budget of its own, half of
     * the one of a proof: the pattern has none without it.
     */
    private function beforeTheUnread(RegexNode $regex, string $pattern, Budget $asking, ?PcreTarget $target): ?ProofOutcome
    {
        $budget = $this->part(2);
        $builder = new PnfaBuilder($regex, $budget, $this->boundedRepeatCutoff, $target, endsAtTheUnread: true);

        try {
            $searches = $builder->build();
            if ($builder->hasApproximatedSets()) {
                return null;
            }

            [$finder, $literals, $check, $paying] = self::ownSearch($regex, $pattern, $searches, $budget, $asking, $target);
            $words = self::lookaroundWords($finder->automaton, self::searchesInside($searches)[0] ?? []);
            $verdict = self::asked($check, [...$words, ...self::lookaroundCharacters($searches)], $finder, $budget, $literals);
            if (null !== $verdict && null !== $verdict['unwitnessed']) {
                $verdict = $finder->mayMultiply() ? null : $finder->lowerBound();
            }
        } catch (ModelLimitException) {
            return null;
        }

        $result = null === $verdict || $verdict['approximated'] ? null : $paying?->of($verdict, $finder, RedosComplexity::Polynomial === $verdict['complexity'], true);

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
     * The proof again, on the budget given, with the bounded repeats
     * written out as their copies up to the widest bound read as unbounded:
     * such a repeat read as a loop accepts whatever follows,
     * "[^x]{0,20}(?:x|\z)" read as "[^x]*(?:x|\z)", and leaves an ambiguity
     * before it without witness, where its copies reject twenty-one
     * characters that are not an "x". The outcome when it proves the
     * attempt exponential or polynomial; null otherwise.
     */
    private function written(RegexNode $regex, ?string $pattern, int $cutoff, Budget $asking, ?PcreTarget $target, Budget $budget): ?ProofOutcome
    {
        $builder = new PnfaBuilder($regex, $budget, $cutoff, $target);
        $proof = new PartialProof($budget);

        try {
            $result = $proof->settled($this->attempt($regex, $pattern, $builder, $budget, $asking, $proof, $target));
        } catch (ModelLimitException) {
            return null;
        }

        return RedosComplexity::Linear === $result->complexity ? null : ProofOutcome::proven($result, [...$builder->abstractions(), ...$proof->abstractions()], $proof->stepBound, $proof->search());
    }

    /**
     * The proof itself, which hands over what it reads as soon as it is
     * known (PartialProof).
     *
     * @throws ModelLimitException
     */
    private function attempt(RegexNode $regex, ?string $pattern, PnfaBuilder $builder, Budget $budget, Budget $asking, PartialProof $proof, ?PcreTarget $target): ProofResult
    {
        $searches = $builder->build();
        [$own, $ownLiterals, $check, $paying] = self::ownSearch($regex, $pattern, $searches, $budget, $asking, $target);
        $proof->paying = $paying;

        // A search's automaton is kept only while a lookaround of it is still
        // to analyse: the others are released as soon as they are read, but
        // the pattern's own, which search() hands to the search-cost proof.
        $searchesInside = self::searchesInside($searches);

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
        // the start of the pattern's own search, and those of its negative
        // lookarounds (PayingWitness::ofClaims()).
        $leads = [];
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

            $finder = null === $pnfa->parent ? $own : new AmbiguityFinder(new ItemAutomaton($pnfa, $budget, $contexts), $budget, $own->jumps);
            $automaton = $finder->automaton;
            if (isset($searchesInside[$index])) {
                $automata[$index] = $automaton;
            }

            // A lookaround's body runs once for each path through its mark:
            // the paths of the search around it multiply its own.
            if (\count($searches) > 1) {
                $marks[$index] = $finder->checkWays(null === $pnfa->parent || null === $pnfa->mark ? 1 : max(1, $marks[$pnfa->parent][$pnfa->mark] ?? 1));
            }

            $bound = null === $bound ? null : $this->boundOf($automaton, $bound);
            $words = self::lookaroundWords($automaton, $searchesInside[$index] ?? []);
            if (null === $pnfa->parent) {
                [$leads, , $refusals] = $words;
                $verdict = self::asked($check, [...$words, ...self::lookaroundCharacters($searches)], $finder, $budget, $ownLiterals);
                $proof->own = $finder;
                $ownVerdict = $verdict;
            } else {
                $verdict = $finder->find(self::requiredLiterals($pnfa->body, $pnfa->unicode));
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
        $proof->stepBound = $beyond ? null : $bound;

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
            $best = $this->throughFailingLookaheads($regex, $searches, $target, null, $lookaroundPumps, $own->jumps);
            if (null === $best) {
                if ($beyond) {
                    throw ModelLimitException::outOfModel(\sprintf('One attempt tried more than %d paths at once', AmbiguityFinder::MAX_ACYCLIC_AMBIGUITY));
                }

                $this->rereadLookarounds($regex, $searches, $target, $own->jumps);

                return new ProofResult(RedosComplexity::Linear, null, null, null, null, [], $unicode);
            }

            $bestInside = true;
            $inside = [[$best, []]];
        }

        // A pump through bounded repeats read as unbounded, and nothing else
        // the model approximates, holds up to the bound only: it is a proof
        // where the engine, run as PHP runs it by default, gives up within it.
        if ($best['approximated']) {
            $best = ($best['abstracted'] ? $paying?->givingUp($best) : null) ?? throw ModelLimitException::approximated();
        }

        // A verdict of a lookaround's body, or one the work of the bodies
        // raises, holds where the engine pays its cost on its witness: the
        // model reads neither how the attempt gets to the body, nor whether
        // the body fails there. An exponential verdict of the pattern's own
        // search whose witness misses what the engine needs to try the
        // attempt the model reads is asked with them, with what is missing.
        $claims = [];
        $raised = $best;
        if (RedosComplexity::Polynomial === $best['complexity']) {
            $raised = $this->throughFailingLookaheads($regex, $searches, $target, $best, $lookaroundPumps, $own->jumps);
            if ($raised !== $best) {
                $claims[] = [$raised, []];
            }

            // A body read again at each step of a loop costs its run at each,
            // which the degree of no search counts.
            try {
                $this->rereadLookarounds($regex, $searches, $target, $own->jumps);
            } catch (ModelLimitException $limit) {
                $proof->reread = $limit;
            }
        }

        if ($bestInside) {
            foreach ($inside as $claim) {
                if ($claim[0]['complexity'] === $best['complexity'] && $claim[0]['degree'] === $best['degree']) {
                    $claims[] = $claim;
                }
            }
        } elseif (RedosComplexity::Exponential === $best['complexity'] && true === $paying?->misses($best, $leads)) {
            $claims[] = [$best, []];
        }

        if ([] !== $claims && null !== $paying) {
            $claimed = null;
            // One of the pattern's own search leaves something to ask about
            // the other texts of its verdict with.
            $asking->inPart($bestInside ? 1 : 2, static function () use ($paying, $claims, $leads, $refusals, &$claimed): void {
                $claimed = $paying->ofClaims($claims, $leads, $refusals);
            });

            if (null !== $claimed) {
                if ($raised !== $best && $claimed['degree'] === $raised['degree']) {
                    $proof->reread = null;
                }

                return $paying->paid($claimed, null !== $proof->reread);
            }
        }

        if ($bestInside) {
            throw ModelLimitException::unwitnessed($best['offset']);
        }

        // The witness of the pattern's own search is the attack a user
        // pastes: a text the engine pays its cost on is published, and where
        // it pays it on none, nothing is proven. The model reads neither how
        // many pumps an atomic body before the loop takes, nor how many a
        // lookahead there lets by. One PHP gave up on at its default limits
        // is paid already. Where the engine cannot be asked, the witness
        // stands as the model reads it, and the verdict says so.
        if (null === $paying) {
            $proof->unasked = null !== $pattern;

            return ProofResult::of($best, $unicode, null !== $proof->reread, self::unasked($best, $regex, $searches, $target ?? PcreTarget::runtime()));
        }

        if ($best['abstracted']) {
            return $paying->paid($best, null !== $proof->reread);
        }

        $result = $paying->of($best, $best === $ownVerdict ? $own : null, null !== $proof->reread);
        if (null === $result) {
            if ($paying->isLeftOpen()) {
                $proof->unconfirmed = ProofResult::of($best, $unicode, null !== $proof->reread, [NoRepetitions::NotKnown, NoRepetitions::NotKnown]);
            }

            throw ModelLimitException::unwitnessed($best['offset']);
        }

        return $result;
    }

    /**
     * What is said of the repetitions a witness costs from where PHP is not
     * asked, in the interpreter then under the JIT: 0 where PCRE2 tries it
     * from the first ones, and no number for any other.
     *
     * @param Verdict    $verdict
     * @param list<Pnfa> $searches
     *
     * @return array{int|NoRepetitions, int|NoRepetitions}
     */
    private static function unasked(array $verdict, RegexNode $regex, array $searches, PcreTarget $target): array
    {
        $number = self::isTriedAtOnce($verdict, $regex, $searches[0]->unicode, $target) ? 0 : NoRepetitions::NotAsked;

        return [$number, \in_array('NO_JIT', StartOptions::items($regex->source ?? ''), true) ? $number : NoRepetitions::NotAsked];
    }

    /**
     * Whether PCRE2 tries the witness from its first repetitions on, as the
     * pattern alone tells: they are no shorter than the shortest match, and
     * hold the last code unit a match needs, where it needs one. PCRE2 looks
     * for it past the first character of the attempt, where it compiled one,
     * and for either case of it where it reads both. What a reference reads
     * makes the shortest match longer than the pattern tells.
     *
     * @param Verdict $verdict
     */
    private static function isTriedAtOnce(array $verdict, RegexNode $regex, bool $unicode, PcreTarget $target): bool
    {
        $repeated = PaidLength::FIRST * \count($verdict['pump']);
        if (self::holdsReference($regex->pattern) || $regex->pattern->accept(new LengthRangeCalculator($unicode))[0] > \count($verdict['prefix']) - $verdict['before'] + $repeated + \count($verdict['published'])) {
            return false;
        }

        [$first, $required] = LastCodeUnit::firstAndRequired($regex, $target);
        if (null === $required) {
            return true;
        }

        $read = substr(Utf8::encode([...\array_slice($verdict['prefix'], $verdict['before']), ...$verdict['pump'], ...$verdict['pump'], ...$verdict['published']], $unicode), null === $first ? 0 : 1);
        foreach ($required as $character) {
            // A code unit is a byte: the last one of a character of several.
            if (null !== $character && str_contains($read, substr(Utf8::encode([$character], $unicode), -1))) {
                return true;
            }
        }

        return false;
    }

    private static function holdsReference(NodeInterface $node): bool
    {
        if ($node instanceof BackrefNode) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsReference($child)) {
                return true;
            }
        }

        return false;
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
     * negative lookarounds, which make them fail.
     *
     * @param array<int, Pnfa> $inside the searches of its own lookarounds
     *
     * @return array{list<list<int>>, list<list<int>>, list<list<int>>}
     */
    private static function lookaroundWords(ItemAutomaton $automaton, array $inside): array
    {
        $leads = [];
        $ahead = [];
        $refuting = [];
        $atStart = [];
        foreach ([] === $inside ? [] : $automaton->initials as $start) {
            $atStart += array_fill_keys($start['marks'], true);
        }

        foreach ($inside as $search => $sub) {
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

        return [$leads, $ahead, $refuting];
    }

    /**
     * The searches of the lookarounds of each search, by its index.
     *
     * @param list<Pnfa> $searches
     *
     * @return array<int, array<int, Pnfa>>
     */
    private static function searchesInside(array $searches): array
    {
        $inside = [];
        foreach ($searches as $index => $pnfa) {
            if (null !== $pnfa->parent) {
                $inside[$pnfa->parent][$index] = $pnfa;
            }
        }

        return $inside;
    }

    /**
     * The most characters the pattern writes in lookarounds that hold a
     * loop, then in all of them, those of its own search left out.
     *
     * @param list<Pnfa> $searches
     *
     * @return array{int, int}
     */
    private static function lookaroundCharacters(array $searches): array
    {
        $looped = 0;
        $looking = 0;
        foreach ($searches as $pnfa) {
            if (null === $pnfa->parent) {
                continue;
            }

            $characters = \count(array_keys($pnfa->kinds, Pnfa::CHAR, true));
            $looped += [] === $pnfa->loops ? 0 : $characters;
            $looking += $characters;
        }

        return [$looped, $looking];
    }

    /**
     * The verdict of the pattern's own search, its witnesses asked of the
     * engine where the model cannot vouch for them: past a lookaround, past
     * an atomic body kept with every way through it, and for a pattern that
     * looks at the character before its start, whose witnesses are for a
     * retry that starts after one, and runs only where the attempts before
     * it fail.
     *
     * @param array{list<list<int>>, list<list<int>>, list<list<int>>, int, int} $words    as for throughLookarounds()
     * @param list<list<int>>                                                    $literals
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    private static function asked(?WitnessCheck $check, array $words, AmbiguityFinder $finder, Budget $budget, array $literals): ?array
    {
        $pnfa = $finder->automaton->pnfa;

        return null !== $check && [] !== $pnfa->marks
            ? self::throughLookarounds($check, $words, $finder, $budget, $literals)
            : $finder->find($literals, $pnfa->looksBehindStart || [] !== $pnfa->keptWhole ? $check : null);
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
     * @param array{list<list<int>>, list<list<int>>, list<list<int>>, int, int} $words    what the lookarounds of the search ask of the subject (lookaroundWords()), and the characters they write (lookaroundCharacters())
     * @param list<list<int>>                                                    $literals
     *
     * @throws ModelLimitException
     *
     * @return Verdict|null
     */
    private static function throughLookarounds(WitnessCheck $check, array $words, AmbiguityFinder $finder, Budget $budget, array $literals): ?array
    {
        $automaton = $finder->automaton;
        $pnfa = $automaton->pnfa;
        $verdict = $finder->find($literals, $check, ...$words);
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

        $again = (new AmbiguityFinder(new ItemAutomaton($pnfa, $budget, self::startContexts($pnfa), $held), $budget, $finder->jumps))->find($literals, $check, ...$words);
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
     * One of so many parts of it, for a proof that only adds to what is
     * known without it.
     */
    private function part(int $parts): Budget
    {
        return new Budget(intdiv($this->maxSteps, $parts), $this->maxStates, $this->pool);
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
