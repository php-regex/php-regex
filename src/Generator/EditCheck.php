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

namespace PHPRegex\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Parser\ErrorCode;

/**
 * What the running engine answers for the strings a near miss is searched
 * among, and what those answers cost: one is built for each near miss, over
 * all the samples edited for it.
 *
 * A string the engine gives no answer for is no near miss, and is not said
 * to match: each costs what the engine's limit lets it, and sixteen of them
 * end the search. The strings tried are counted, with their bytes: a search
 * those end says how many.
 *
 * @internal
 */
final class EditCheck
{
    /**
     * How many strings the engine may give no answer for before the
     * search for a near miss ends: the eight edits drawn, and eight of the
     * list that follows them, whose first are the cheapest to check.
     */
    private const MAX_GIVE_UPS = 16;

    /**
     * How many bytes the edits tried for one near miss may hold. A byte
     * of an edit costs the engine a hundredth of what a byte drawn costs:
     * the allowance is a hundred and twenty-eight times what the samples
     * of a search may hold in vain, and lets the sixty-four megabytes of
     * edits of a sample as long as the longest be tried.
     */
    private const MAX_EDITED_BYTES = 67108864;

    private int $tried = 0;

    private int $triedBytes = 0;

    /**
     * The strings the engine gave up on, and the error it gave for the
     * last of them.
     */
    private int $gaveUp = 0;

    private string $engineError = '';

    /**
     * The strings whose other starts would read too much.
     */
    private int $unsearched = 0;

    /**
     * The strings the interpreter refuses and the JIT matches, or may, at
     * a skip or a lookbehind the two read otherwise: no near miss either,
     * and not said to match.
     */
    private int $matchedByTheJit = 0;

    /**
     * The bytes the other starts of the edits may have read.
     */
    private int $searchedBytes = 0;

    /**
     * The length asked for, in words that follow what the strings are; none
     * where no length is asked.
     */
    private readonly string $holding;

    private readonly WholeSearch $search;

    /**
     * @param AskedLength $length the length asked of the near miss
     */
    public function __construct(
        private readonly PreparedPattern $pattern,
        private readonly PcreEngine $engine,
        private readonly AskedLength $length,
    ) {
        $this->holding = $length->isAny() ? '' : ' holding '.$length->inWords();
        $this->search = new WholeSearch($engine, $pattern);
    }

    /**
     * Whether the engine matches a string; null where that is not known.
     * Where the pattern as written, or the JIT, reads it otherwise, the
     * three have to refuse it for the answer to be false.
     *
     * @throws SampleGenerationException when the strings tried end the search
     */
    public function matches(string $text): ?bool
    {
        if ($this->triedBytes >= self::MAX_EDITED_BYTES) {
            throw $this->noneFound(true);
        }
        $this->tried++;
        $this->triedBytes += \strlen($text);

        $checked = $this->pattern->checked;
        $match = $this->answered((string) $checked?->regex, $text);
        if (false === $match?->matched && null !== $checked?->asWritten) {
            // A string the running engine matches as written is no
            // near miss, whatever the target makes of it.
            $match = $this->answered($checked->asWritten, $text);
        }
        foreach (false === $match?->matched ? $checked->underTheJit ?? [] : [] as $underTheJit) {
            $match = $this->answeredByTheJit($underTheJit, $text);
            if (true === $match?->matched) {
                $this->matchedByTheJit++;

                return null;
            }
            if (false !== $match?->matched) {
                break;
            }
        }

        if (null === $match) {
            $this->unsearched++;
        } elseif (null === $match->matched) {
            $this->engineError = (string) $match->error;
            $this->gaveUp++;
        } else {
            return $match->matched;
        }
        if ($this->gaveUp + $this->unsearched >= self::MAX_GIVE_UPS) {
            throw new SampleGenerationException(\sprintf('No near miss of %s was found: %s.', (string) $this->pattern->regex, $this->unanswered()), null, ErrorCode::GenerateNoNearMiss);
        }

        return null;
    }

    /**
     * The failure of a search none of whose strings was refused.
     *
     * @param bool $cut whether what was tried ended it, rather than the strings there are
     */
    public function noneFound(bool $cut): SampleGenerationException
    {
        $regex = (string) $this->pattern->regex;
        $jit = 0 === $this->matchedByTheJit ? '' : \sprintf(' The JIT matches, or may match, %d of the strings, which the interpreter refuses.', $this->matchedByTheJit);

        return new SampleGenerationException(match (true) {
            $this->unsearched > 0 => \sprintf('No near miss of %s was found: %s, and the engine matches the others.', $regex, $this->unanswered()),
            $this->gaveUp > 0 => \sprintf('No near miss of %s was found: %s, and matches the others.', $regex, $this->unanswered()),
            $cut => \sprintf('No near miss of %s was found: it matches every string%s that was tried, and the search ended at %d of them.', $regex, $this->holding, $this->tried),
            default => \sprintf('No near miss of %s was found: it matches every string%s that was tried.', $regex, $this->holding),
        }.$jit, null, ErrorCode::GenerateNoNearMiss);
    }

    /**
     * What the engine answers for an edit of a near miss: at its first
     * start under the caller's limits, then at every other start. A search
     * that reads the string again from each start costs the square of its
     * length: the edits of a sample of a million bytes took minutes. The
     * engine does not count the characters a step reads, as each of
     * "a{1000}": the bytes the other starts may read, as many as the
     * string holds or the most a match reads, are counted for one near
     * miss, and those of an edit past SampleCheck::MAX_SEARCHED_BYTES of
     * them are not searched, which null tells. Where no length is asked,
     * the other starts are searched, as a string past the draws a sample is
     * owed, under a share of SampleCheck::MAX_STEPS each.
     *
     * A pattern the "A" modifier, "^" or "\A" anchors, in a group or not,
     * has no other start; one that may read "\G" or "(*NOTEMPTY_ATSTART)",
     * or holds a verb that moves or ends the search past a start, is
     * searched from its first start.
     *
     * @param bool $everyStart whether the pattern checked is searched at every start, where the "A" modifier ties the
     *                         one the near miss is of to the first
     */
    private function answered(string $checked, string $text, bool $everyStart = false): ?PcreMatch
    {
        // No share, where the caller's backtrack limit is lower, leaves the
        // caller's limits: they do not bound the bytes a step reads, which
        // are counted all the same.
        $share = $this->length->isAny() ? CheckLimits::within(SampleCheck::MAX_STEPS, $text) : null;
        $first = $this->engine->match($checked.'A', $text);
        if (null === $first->matched && WholeSearch::START_PAST_END === $first->error) {
            // The match stands, its start moved past its end by "\K".
            return new PcreMatch(true);
        }
        // An empty string has no other start, and the engine refuses an
        // offset past the end; but it is tried again where a skip found no
        // mark, which the "A" modifier rules out.
        if (false !== $first->matched || ('' === $text && !$this->search->startsAgain($checked)) || (!$everyStart && str_contains($this->pattern->tree->flags, 'A')) || $this->pattern->startsAnchored()) {
            return $first;
        }
        if (!$this->mayRead($everyStart ? \strlen($text) * \strlen($text) : StartsPastTheFirst::mayRead($this->pattern, $text))) {
            return null;
        }

        // A start refused at once costs two steps: "^" under "m" at each
        // start of a million bytes is no search the engine gives up on.
        $limits = null === $share ? null : new PcreLimits(max(2, $share->backtrackLimit), $share->recursionLimit);
        if (WholeSearch::readsWhereItBegins($checked) || str_contains($checked, '(*COMMIT') || str_contains($checked, '(*SKIP')) {
            return $this->search->match($checked, $text, 0, $limits);
        }

        $rest = $this->engine->match($checked, $text, 0, StartsPastTheFirst::widthAt($text, 0, $this->pattern->unicode), $limits);

        return null === $rest->matched && WholeSearch::START_PAST_END === $rest->error ? new PcreMatch(true) : $rest;
    }

    /**
     * What the JIT answers for a string the interpreter refuses, asked of
     * the interpreter: a refusal where it stops at no skip is one of the
     * JIT too, and where it does, a refusal of the pattern that matches
     * every string the JIT matches. A match where neither is known, and
     * null where it would read too much.
     */
    private function answeredByTheJit(PatternUnderTheJit $underTheJit, string $text): ?PcreMatch
    {
        if (!$this->mayRead($underTheJit->reads($text))) {
            return null;
        }
        $read = $underTheJit->on($text);
        if (null === $read) {
            // It reads the string as the interpreter does.
            return new PcreMatch(false);
        }

        $match = null === $read->settled ? null : $this->answered($read->settled, $text);
        if (null !== $match?->matched) {
            return $match;
        }
        if (null === $read->pattern) {
            return new PcreMatch(true);
        }
        $match = $this->answered($read->pattern, $text, $read->everyStart);

        return \PREG_INTERNAL_ERROR === $match?->pcreError ? new PcreMatch(true) : $match;
    }

    /**
     * Whether as many bytes may still be read for the near miss, and counts
     * them where they may.
     */
    private function mayRead(int $bytes): bool
    {
        if ($bytes > SampleCheck::MAX_SEARCHED_BYTES - $this->searchedBytes) {
            return false;
        }
        $this->searchedBytes += $bytes;

        return true;
    }

    /**
     * Why some of the strings tried have no answer: the engine gave up on
     * them, or the search did, whose other starts would read past
     * SampleCheck::MAX_SEARCHED_BYTES.
     */
    private function unanswered(): string
    {
        $engine = \sprintf('the engine gave up checking %d of the strings%s that were tried (%s)', $this->gaveUp, $this->holding, $this->engineError);
        $search = \sprintf('the search of the other starts of %d %s would read more than %d bytes', $this->unsearched, 0 === $this->gaveUp ? 'of the strings'.$this->holding.' that were tried' : 'others', SampleCheck::MAX_SEARCHED_BYTES);

        return match (true) {
            0 === $this->unsearched => $engine,
            0 === $this->gaveUp => $search,
            default => $engine.', '.$search,
        };
    }
}
