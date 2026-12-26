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
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosComplexity;

/**
 * Looks for a text the engine pays the class of a verdict on: the one the
 * model built, or another of its pump, on the search as PHP runs it. The
 * text published is the attack a user pastes.
 *
 * @internal
 *
 * @phpstan-import-type Verdict from AmbiguityFinder
 */
final class PayingWitness
{
    /**
     * The most texts one search asks the engine about.
     */
    private const MAX_TEXTS = 64;

    /**
     * The most of them once one is known to cost a lower degree on 5,000
     * bytes: the others may only say a higher one of it.
     */
    private const MAX_BETTER_TEXTS = 16;

    /**
     * Those whose steps are counted again where they show a lower degree
     * than the verdict (WitnessCost::degree()).
     */
    private const MAX_COUNTED_AGAIN = 4;

    /**
     * The most it asks about on other lengths than the first ones, where the
     * pattern checks what it reads.
     */
    private const MAX_CHECKED_TEXTS = 8;

    /**
     * The most pumps a witness through bounded repeats alone is run with,
     * the one the model found included, and the most rejecting suffixes that
     * one is tried with. It is run on 16 repetitions, then on 64, the others
     * on 32, more than the copies the engine needs to give up.
     */
    private const MAX_COPY_PUMPS = 16;

    private const BOUNDED_SUFFIXES = 3;

    private const BOUNDED_REPETITIONS = [16, 64];

    private const COPY_REPETITIONS = [32];

    /**
     * The times one character of a copy is written to make it longer.
     */
    private const WIDENINGS = [2, 8, 32];

    private const LINE_BREAK = 0x0A;

    /**
     * What isLeftOpen() says of the last verdict.
     */
    private bool $isLeftOpen = false;

    /**
     * @var array<string, WitnessCost> the cost of each text asked about
     */
    private array $costs = [];

    /**
     * @param list<int>|null $literal the code unit PCRE2 requires, or the first literal every match holds
     */
    public function __construct(
        private readonly WitnessCost $cost,
        private readonly bool $unicode,
        private readonly ?array $literal,
    ) {}

    /**
     * What the engine proves of the verdict: its class, on the first text
     * found that costs it. The text the model built is asked first, then its
     * other suffixes. Then, where the code unit PCRE2 requires is missing,
     * so that it rejects the subject before it makes an attempt, the text
     * with it at each place of the prefix, of one copy of the pump read
     * after the prefix, and of the suffix: a place where a loop before the
     * pump reads it, as the "}" of "/(\.[^{]+)\s*\{\s*([^}]+)\s*}/" in
     * ".}!{", or after which the attempt still fails. Then the pumps one
     * copy of a bounded repeat may hold (copyPumps()), then the other texts
     * of the finder.
     *
     * Where none does, the text the model built may lack that code unit
     * alone: it is an attack once PCRE2 no longer looks for it, from the
     * repetitions given. Or a text costs a lower degree, which is what the
     * attempt costs, or more: the highest is published, on 5,000 bytes at
     * most, for one that needs 5,000,000 is an attack only where no other
     * is found, and one whose length is not known where there is none else.
     * Null when none costs more than reading it, or when PHP ends within its
     * default limits on the text whose steps are multiplied.
     *
     * @param Verdict              $verdict      one with a witness
     * @param AmbiguityFinder|null $finder       the finder of the verdict, when it is as found
     * @param bool                 $isLowerBound whether the attempt may cost more than the verdict says
     * @param bool                 $isAlone      whether nothing is said where none is found, and isLeftOpen()
     *                                           not asked: the budget is for the texts then
     */
    public function of(array $verdict, ?AmbiguityFinder $finder, bool $isLowerBound = false, bool $isAlone = false): ?ProofResult
    {
        $this->isLeftOpen = true;

        return $this->costing($verdict, $finder, $isLowerBound, false, $isAlone)
            ?? (null === $verdict['degree'] && $this->costOf($verdict)->checksTheText() ? $this->costing($verdict, $finder, $isLowerBound, true) : null);
    }

    /**
     * Whether of(), where it proves nothing, was not told what the pump of
     * the model costs either: the engine could not be asked for as many
     * steps as would tell. PHP may pay for it all the same.
     */
    public function isLeftOpen(): bool
    {
        return $this->isLeftOpen;
    }

    /**
     * What a verdict whose text is known to cost it proves, with the
     * repetitions it does from: more than the first ones where a match is
     * longer than those are.
     *
     * @param Verdict $verdict
     */
    public function paid(array $verdict, bool $isLowerBound): ProofResult
    {
        $lengths = $this->costOf($verdict)->paidLength(null === $verdict['degree']);
        $from = $lengths->inTheInterpreter();

        return ProofResult::of($verdict, $this->unicode, $isLowerBound, [$from, $lengths->underTheJit($from)]);
    }

    /**
     * The first of the claims whose text costs its class, with the first of
     * its suffixes it does on, its own before those given besides, then the
     * same led by what the engine may need (withLeads()); null when none
     * does. Where the attempt starts is not known of a claim inside a
     * lookaround: at the start of the text, after its lead, or after the
     * whole prefix, which a lookbehind reads.
     *
     * @param non-empty-list<array{Verdict, list<list<int>>}> $claims   each with the words the negative lookarounds of its body refuse
     * @param list<list<int>>                                 $leads    the words of the lookbehinds at the start of the pattern's own search
     * @param list<list<int>>                                 $refusals the words the negative lookarounds of the pattern's own search refuse
     *
     * @return Verdict|null
     */
    public function ofClaims(array $claims, array $leads, array $refusals): ?array
    {
        try {
            foreach ($this->withLeads($claims, $leads, $refusals) as [$verdict, $besides]) {
                $starts = array_unique([0, $verdict['before'], \count($verdict['prefix'])]);
                foreach (array_unique([$verdict['published'], $verdict['suffix'], ...$verdict['alternatives'], ...$besides], \SORT_REGULAR) as $suffix) {
                    $verdict['published'] = $suffix;
                    foreach ($starts as $before) {
                        $verdict['before'] = $before;
                        $cost = $this->costOf($verdict);
                        if ($cost->isMade() && self::degree($verdict, $cost) === ($verdict['degree'] ?? \PHP_INT_MAX)) {
                            return $verdict;
                        }
                    }
                }
            }
        } catch (ModelLimitException) {
            // The budget is spent, and none is found.
        }

        return null;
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
     * The pump as the model found it is tried first, with each of the first
     * rejecting suffixes, then the pumps the copies of such a repeat may
     * hold (copyPumps()), with the suffix published: a copy grows,
     * "/^\d(?::\d+\.?\d*){0,15}\z/" on ":000" where ":00" reads two ways
     * each, and "/^(-?[a-z]+){1,7}\.json$/i" on "-" and 32 "A" where "-AA"
     * ends each copy at its hyphen, or a copy splits a run in more ways
     * than the pump reads.
     *
     * @param Verdict $verdict
     *
     * @return Verdict|null
     */
    public function givingUp(array $verdict): ?array
    {
        ['prefix' => $prefix, 'pump' => $pump] = $verdict;

        try {
            foreach (\array_slice([$verdict['suffix'], ...$verdict['alternatives']], 0, self::BOUNDED_SUFFIXES) as $suffix) {
                $text = self::witnessed($verdict, $prefix, $pump, $suffix);
                if ($this->givesUpOn($text, self::BOUNDED_REPETITIONS)) {
                    return $text;
                }
            }

            $tried = 1;
            foreach (self::copyPumps($prefix, $pump) as [$lead, $inner, $rest]) {
                if (++$tried > self::MAX_COPY_PUMPS) {
                    break;
                }

                $text = self::witnessed($verdict, $lead, $inner, [...$rest, ...$verdict['published']]);
                if ($this->givesUpOn($text, self::COPY_REPETITIONS)) {
                    return $text;
                }
            }
        } catch (ModelLimitException) {
            // The budget is spent, and none is found.
        }

        return null;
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
     */
    public function misses(array $verdict, array $leads): bool
    {
        if (null !== $this->literal && !str_contains(Utf8::encode([...$verdict['prefix'], ...$verdict['pump'], ...$verdict['published']], $this->unicode), Utf8::encode($this->literal, $this->unicode))) {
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
     * What of() finds on the first lengths asked, or on the ones beside
     * them: a check of the length may stop the attempt on those and let it
     * go on on these, "(?=.{1,64}@)".
     *
     * @param Verdict $verdict
     */
    private function costing(array $verdict, ?AmbiguityFinder $finder, bool $isLowerBound, bool $isBeside, bool $isAlone = false): ?ProofResult
    {
        $most = $verdict['degree'] ?? \PHP_INT_MAX;
        $best = null;
        $rank = [false, false, 1, 0];
        $later = [];

        try {
            foreach ($this->texts($verdict, $finder, $isBeside) as $asked => $text) {
                if ($asked >= match (true) {
                    $isBeside => self::MAX_CHECKED_TEXTS,
                    $rank[0] => self::MAX_BETTER_TEXTS,
                    default => self::MAX_TEXTS,
                }) {
                    break;
                }

                $cost = $this->costOf($text);
                $isMade = $cost->isMade();
                if (!$isMade && $asked > 0) {
                    continue;
                }

                if (0 === $asked && null === $text['degree'] && $cost->isNeverMade()) {
                    $this->isLeftOpen = false;

                    continue;
                }

                $degree = self::degree($text, $cost, $isBeside, $rank[0] ? $rank[2] : 2, $asked < self::MAX_COUNTED_AGAIN);
                if ($isMade && $degree === $most) {
                    return $isLowerBound ? $this->multipliedOr($text, $finder, fn (): ProofResult => $this->paid($text, true)) : $this->paid($text, false);
                }

                $paidOn = $degree < 2 ? null : ($isMade ? 0 : $cost->paidOn(null === $text['degree']));
                // The lengths beside the first ones are asked about before the
                // other texts take what is left of the budget.
                if (!$isAlone && 0 === $asked && null === $paidOn && ($isBeside || $degree > 1 || null !== $text['degree'] || !$cost->checksTheText() || !$cost->mayGoOnBeside())) {
                    $this->isLeftOpen = $this->isLeftOpen && $cost->isLeftOpen();
                }

                if (null === $paidOn || ($rank[0] && $degree < $rank[2])) {
                    continue;
                }

                if ($paidOn > $cost->pumpsFor(LastCodeUnit::ANCHORED_CAP)) {
                    // The length of megabytes is asked where no other is found.
                    $later[] = [$text, $degree, $paidOn];

                    continue;
                }

                $found = $this->from($text, $degree, $paidOn);
                if (null !== $found && $rank < $found['rank']) {
                    $best = $found;
                    $rank = $found['rank'];
                }
            }
        } catch (ModelLimitException) {
            // The budget is spent: what is known by now stands.
        }

        foreach ($rank[0] ? [] : $later as [$text, $degree, $paidOn]) {
            $found = $this->from($text, $degree, $paidOn);
            if (null !== $found && $rank < $found['rank']) {
                $best = $found;
                $rank = $found['rank'];
            }
        }

        if (null === $best) {
            return null;
        }

        $paid = fn (): ProofResult => ProofResult::of($best['text'], $this->unicode, $isLowerBound || $rank[2] < $most, [$best['from'], $best['underJit'] ?? $best['lengths']->underTheJit($best['from'])]);

        return $isLowerBound ? $this->multipliedOr($best['text'], $finder, $paid) : $paid();
    }

    /**
     * The repetitions PHP pays for the text from, and what they are worth
     * beside those of another: within 5,000 bytes, then known, then of the
     * highest degree, then the fewest. The JIT is asked where the
     * interpreter tells none. Null where PHP ends within its default limits
     * on the length asked: it has the last word on a text whose steps are
     * multiplied.
     *
     * @param Verdict $text
     *
     * @return array{rank: array{bool, bool, int, int}, text: Verdict, lengths: PaidLength, from: int|NoRepetitions, underJit: int|NoRepetitions|null}|null
     */
    private function from(array $text, int $degree, int $paidOn): ?array
    {
        $cost = $this->costOf($text);
        $lengths = $cost->paidLength(null === $text['degree'], $paidOn);
        $from = $lengths->inTheInterpreter();
        if (null === $text['degree'] && 0 !== $paidOn && !\is_int($from) && !$cost->isConfirmedOn($paidOn)) {
            $this->isLeftOpen = $this->isLeftOpen && $cost->isLeftOpen();

            return null;
        }

        $underJit = \is_int($from) ? null : $lengths->underTheJit($from);
        $rank = [\is_int($from) && $from <= $cost->pumpsFor(LastCodeUnit::ANCHORED_CAP), \is_int($from) || \is_int($underJit), $degree, \is_int($from) ? -$from : 0];
        $text['degree'] = null === $text['degree'] ? null : $degree;

        return ['rank' => $rank, 'text' => $text, 'lengths' => $lengths, 'from' => $from, 'underJit' => $underJit];
    }

    /**
     * The exponential verdict of a text that costs a polynomial or more,
     * where PHP gives up on it as its steps go on doubling: below an
     * ambiguity not seen to cost anything on its own text, another one may
     * read this one. The polynomial where they do not. Null where the
     * pattern has such an ambiguity and they were multiplied on every
     * length asked, though repeats in a row could be why, or nothing is left
     * to ask with, or a lookaround may refuse the text of that ambiguity: a
     * polynomial would say less than is known.
     *
     * @param Verdict                 $text
     * @param \Closure(): ProofResult $polynomial
     */
    private function multipliedOr(array $text, ?AmbiguityFinder $finder, \Closure $polynomial): ?ProofResult
    {
        $cost = $this->costOf($text);
        if (null === $text['degree']) {
            return $polynomial();
        }

        $isHidden = true === $finder?->isExponentialOnAnotherText();
        if (!$cost->isMade()) {
            return $isHidden ? null : $polynomial();
        }

        $mayGoOn = true;

        try {
            if ($cost->doubles(true)) {
                return $this->paid(['complexity' => RedosComplexity::Exponential, 'degree' => null] + $text, false);
            }

            $mayGoOn = $cost->mayGoOnDoubling();
        } catch (ModelLimitException) {
            // Nothing is left to ask with: the steps were not seen to stop
            // doubling.
        }

        return $isHidden || (null !== $finder && $finder->isExponential() && $mayGoOn) ? null : $polynomial();
    }

    /**
     * The degree the attempt costs on the text of the verdict, that of the
     * verdict at most, or the greatest integer where the verdict is
     * exponential and the steps double.
     *
     * @param Verdict $verdict
     * @param bool    $isBeside whether the lengths beside the first ones are asked about too
     * @param int     $least    the lowest degree worth asking about, one known already
     * @param bool    $isFirst  whether the text is one of the first ones, whose steps may be counted again
     */
    private static function degree(array $verdict, WitnessCost $cost, bool $isBeside = true, int $least = 2, bool $isFirst = true): int
    {
        if (null === $verdict['degree']) {
            return $cost->goesOnDoubling($isBeside) ? \PHP_INT_MAX : 0;
        }

        return $cost->degree($verdict['degree'], $least, $isFirst);
    }

    /**
     * The cost of the text of the verdict, one for each text: what the
     * engine answered on it is asked once.
     *
     * @param Verdict $verdict
     */
    private function costOf(array $verdict): WitnessCost
    {
        $prefix = Utf8::encode($verdict['prefix'], $this->unicode);
        $pump = Utf8::encode($verdict['pump'], $this->unicode);
        $suffix = Utf8::encode($verdict['published'], $this->unicode);
        $start = \strlen(Utf8::encode(\array_slice($verdict['prefix'], 0, $verdict['before']), $this->unicode));

        return $this->costs[serialize([$prefix, $pump, $suffix, $verdict['withoutMatches'], $start])] ??= $this->cost->on($prefix, $pump, $suffix, $verdict['withoutMatches'], $start);
    }

    /**
     * @param Verdict             $verdict
     * @param non-empty-list<int> $repetitions
     */
    private function givesUpOn(array $verdict, array $repetitions): bool
    {
        $cost = $this->costOf($verdict);
        foreach ($repetitions as $pumps) {
            if ($cost->givesUp($pumps)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The texts of() asks the engine about, in order, the one the model
     * built first, then that one without its suffix where the engine matches
     * it: the model reads a lookahead as one that may fail, and refuses the
     * ";" of "!;" to "^(?=.{6,})([^;]*)+;". Where a check stops the first
     * lengths, the suffix may be what it looks for: "!@", then the pumps, is
     * asked for "^(?=.{1,64}@)([^;]*)+;". The key of these is 0 too.
     *
     * @param Verdict $verdict
     *
     * @throws ModelLimitException
     *
     * @return \Generator<int, Verdict>
     */
    private function texts(array $verdict, ?AmbiguityFinder $finder, bool $isBeside): \Generator
    {
        $count = 0;
        yield $count++ => $verdict;
        if ([] !== $verdict['published'] && $this->costOf($verdict)->isMade() && $this->costOf($verdict)->isMatched()) {
            yield 0 => self::witnessed($verdict, $verdict['prefix'], $verdict['pump'], []);
        }

        if ($isBeside && [] !== $verdict['published']) {
            yield 0 => self::witnessed($verdict, [...$verdict['prefix'], ...$verdict['published']], $verdict['pump'], []);
            yield 0 => self::witnessed($verdict, $verdict['prefix'], $verdict['pump'], []);
        }

        // Fifty characters a pump, for a loop that reads as many each round,
        // pass the most steps counted within two of them: the degree shows on
        // the characters after the first ones.
        $round = null === $verdict['degree'] ? $verdict['pump'] : self::repeated($verdict['pump']);
        if ($round !== $verdict['pump']) {
            yield 0 => self::witnessed($verdict, [...$verdict['prefix'], ...$verdict['pump']], $round, $verdict['published']);
        }

        foreach ($this->repairs($verdict, $isBeside) as $text) {
            yield $count++ => $text;
        }

        foreach ($finder?->otherWitnesses($verdict, $this->literal) ?? [] as $other) {
            yield $count++ => $other;
            foreach ($this->repairs($other, $isBeside) as $text) {
                yield $count++ => $text;
            }
        }
    }

    /**
     * The verdict on its other suffixes, then on its text with the code unit
     * PCRE2 requires, then on the pumps one copy of a repeat may hold: on
     * the parts of the pump alone beside the first lengths, for a check that
     * lets so many characters by lets more of these by, "ab" for the "aab"
     * of "^(?=.{1,50}$)(?:a|b|ab)*?;", and on a line break after them, which
     * the dot of "^(?!.{20})(\w+)+!" does not count.
     *
     * @param Verdict $verdict
     *
     * @return \Generator<int, Verdict>
     */
    private function repairs(array $verdict, bool $isBeside): \Generator
    {
        ['prefix' => $prefix, 'pump' => $pump, 'published' => $published, 'before' => $before] = $verdict;
        foreach ([$verdict['suffix'], ...$verdict['alternatives']] as $suffix) {
            if ($suffix !== $published) {
                yield self::witnessed($verdict, $prefix, $pump, $suffix);
            }
        }

        // PCRE2 looks for it after the code unit the match starts with: the
        // "/" of "/\*" is not the one its "\*/" needs.
        $literal = $this->literal;
        $held = ','.implode(',', [...\array_slice($prefix, 1), ...$pump, ...$pump, ...$published]).',';
        if (null !== $literal && [] !== $literal && !str_contains($held, ','.implode(',', $literal).',')) {
            // Before the attempt, or as the first of what it reads.
            for ($at = 0; $at <= \count($prefix); $at++) {
                $led = self::witnessed($verdict, self::inserted($prefix, $at, $literal), $pump, $published);
                if ($at >= $before) {
                    yield $led;
                }

                if ($at <= $before) {
                    yield ['before' => $before + \count($literal)] + $led;
                }
            }

            for ($at = 0; $at <= \count($pump); $at++) {
                yield self::witnessed($verdict, [...$prefix, ...self::inserted($pump, $at, $literal)], $pump, $published);
            }

            for ($at = 0; $at <= \count($published); $at++) {
                yield self::witnessed($verdict, $prefix, $pump, self::inserted($published, $at, $literal));
            }
        }

        foreach ($isBeside ? self::partsOf($prefix, $pump) : self::copyPumps($prefix, $pump) as [$lead, $inner, $rest]) {
            yield self::witnessed($verdict, $lead, $inner, [...$rest, ...$published]);
        }

        if ($isBeside && [] !== $published) {
            yield self::witnessed($verdict, $prefix, $pump, [self::LINE_BREAK, ...\array_slice($published, 1)]);
        }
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
     * @param list<list<int>>                                 $refusals the words the negative lookarounds of the pattern's own search refuse
     *
     * @return non-empty-list<array{Verdict, list<list<int>>}>
     */
    private function withLeads(array $claims, array $leads, array $refusals): array
    {
        $literal = $this->literal;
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
                $claim['before'] += \count($lead);
                $led[] = [$claim, $besides];
            }
        }

        return [...$asked, ...$led];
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
     * @return \Generator<int, array{list<int>, list<int>, list<int>}> the prefix, the pump, and what
     *                                                                 comes before the suffix
     */
    private static function copyPumps(array $prefix, array $pump): \Generator
    {
        $length = \count($pump);
        foreach ($pump as $at => $character) {
            foreach (self::WIDENINGS as $times) {
                yield [$prefix, [...\array_slice($pump, 0, $at), ...array_fill(0, $times, $character), ...\array_slice($pump, $at + 1)], []];
            }
        }

        for ($start = 0; $start < $length; $start++) {
            for ($end = $start + 1; $end <= $length; $end++) {
                if (0 !== $start || $length !== $end) {
                    yield [[...$prefix, ...\array_slice($pump, 0, $start)], \array_slice($pump, $start, $end - $start), \array_slice($pump, $end)];
                }
            }
        }
    }

    /**
     * The parts of the pump, with what leads each and what follows it: the
     * longest first, those of one character repeated after all the others.
     * What reads "ab" in two ways reads "aab" so, and not "aa".
     *
     * @param list<int> $prefix
     * @param list<int> $pump
     *
     * @return \Generator<int, array{list<int>, list<int>, list<int>}>
     */
    private static function partsOf(array $prefix, array $pump): \Generator
    {
        $isMixed = static fn (array $part): bool => \count(array_unique($part)) > 1;
        foreach ($isMixed($pump) ? [true, false] : [false] as $mixed) {
            for ($length = \count($pump) - 1; $length > 0; $length--) {
                for ($start = 0; $start <= \count($pump) - $length; $start++) {
                    $part = \array_slice($pump, $start, $length);
                    if ($mixed === $isMixed($part)) {
                        yield [[...$prefix, ...\array_slice($pump, 0, $start)], $part, \array_slice($pump, $start + $length)];
                    }
                }
            }
        }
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
     * The shortest word the pump repeats: "a" for "aaa", the pump itself
     * where it repeats none.
     *
     * @param list<int> $pump
     *
     * @return list<int>
     */
    private static function repeated(array $pump): array
    {
        $length = \count($pump);
        for ($part = 1; 2 * $part <= $length; $part++) {
            if (0 === $length % $part && \array_slice($pump, $part) === \array_slice($pump, 0, $length - $part)) {
                return \array_slice($pump, 0, $part);
            }
        }

        return $pump;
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
}
