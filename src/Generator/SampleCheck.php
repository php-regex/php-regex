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

/**
 * What the running engine answers for the strings tried for one sample, and
 * what those answers cost: the strings and their bytes, the checks the
 * engine gave up on, the bytes the starts of the strings may have read. The
 * search for the sample ends by these counts, never by a clock.
 *
 * One is built for each sample, over all its draws. Its engine is PCRE2's
 * interpreter: the JIT crashes PHP on some pattern and subject pairs, and is
 * never given a drawn string.
 *
 * @internal
 */
final class SampleCheck
{
    /**
     * The longest sample built and checked, in bytes: past it, repeats of
     * references or calls would outgrow any subject worth testing with.
     */
    public const MAX_SAMPLE_LENGTH = 1048576;

    /**
     * How many bytes the strings of one search may hold without bringing
     * what is searched: the strings the engine was given for a sample not
     * found yet, the draws in a row that brought a list nothing new, the
     * samples no near miss was found among. Half of what the longest
     * sample holds: a search of long strings ends after a few of them,
     * and one of short strings by the counts of draws. No clock is read:
     * a seed answers the same on a slow machine. A byte drawn costs one
     * to nine microseconds, as the pattern nests: the allowance is a
     * second or two of draws.
     */
    public const MAX_IDLE_BYTES = 524288;

    /**
     * How many steps the engine may take to check one string past the
     * draws a sample is owed, whatever length is asked: each later draw,
     * and each draw with text around it. They are shared between
     * the starts of the string, each of the n + 1 starts of n bytes taking
     * as many as this over n + 1, and never more than the backtrack limit
     * lets one. About what that limit lets one start take by default: the
     * bytes of a draw bound the starts searched, not what each of them
     * costs, and a pattern the engine searches long at every start took
     * seconds on each of them. A string the engine needs more on is one it
     * gave up on. Steps, not a clock: a seed answers the same on a slow
     * machine.
     */
    public const MAX_STEPS = 1048576;

    /**
     * How many bytes the starts past the first of the edits tried for one
     * near miss may read, and those of the strings tried for one sample:
     * the most each may read, for each start. A second or so of the
     * interpreter's search.
     */
    public const MAX_SEARCHED_BYTES = 1073741824;

    /**
     * What preg_match() warns of when it is given $matches and "\K" moved
     * the start of the match past its end: the call fails, and the same
     * call without $matches answers 1.
     */
    public const START_PAST_END = 'Get subpatterns list failed';

    /**
     * How many checks of one sample the engine may give up on, past a
     * limit of its own, before the search for that sample ends: the check
     * of a sample, of a text against an assertion or of a padded sample,
     * each of which costs what the limit lets it.
     */
    private const MAX_GIVE_UPS = 8;

    /**
     * The errors of the engine that are a limit it ran into.
     */
    private const LIMIT_ERRORS = [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR];

    /**
     * How many bytes the start of a string past the draws a sample is owed
     * may read, each of its steps counted as reading the whole string: a
     * tenth of a second or so. The backtrack limit lets a start take a
     * million steps, each of which may read a run of 60,000 letters again,
     * as "[a-z]{60000}+" does. One string of each sample may take more,
     * under the caller's limits: a long match takes the engine a few steps
     * for each byte.
     */
    private const MAX_START_BYTES = 134217728;

    /**
     * The strings tried and the bytes they held: the samples, the texts
     * read against an assertion and the padded samples the engine was
     * given, and the draws past twice the most, which it was not.
     */
    public int $triedStrings = 0;

    public int $triedBytes = 0;

    /**
     * The checks the engine gave up on.
     */
    public int $gaveUp = 0;

    /**
     * How many strings had the starts past their first left out, as they
     * would pass MAX_SEARCHED_BYTES.
     */
    public int $startsUnsearched = 0;

    /**
     * How many strings the interpreter matched and the JIT refuses, or may
     * refuse, at a skip the two read otherwise.
     */
    public int $refusedByTheJit = 0;

    /**
     * The error the engine gave for the last check it gave up on.
     */
    private string $engineError = '';

    /**
     * The bytes of the strings it gave up on: they count twice against
     * what a search may hold.
     */
    private int $givenUpBytes = 0;

    /**
     * The bytes the starts past the first of the strings may have read.
     */
    private int $searchedBytes = 0;

    /**
     * Whether the start of the sample in one string took the steps that
     * would read MAX_START_BYTES.
     */
    private bool $longStart = false;

    /**
     * How many strings were searched for a pattern that skips to a name.
     */
    private int $restartedSearches = 0;

    private ?StartsPastTheFirst $otherStarts = null;

    /**
     * @param PreparedPattern|null $pattern the pattern samples are drawn from; null for a node visited on its own
     */
    public function __construct(private readonly PcreEngine $engine, private readonly ?PreparedPattern $pattern) {}

    /**
     * What the engine answers for a string a sample is searched among,
     * which the sample starts in at a byte: false too where the pattern as
     * written, or the JIT, reads it otherwise (see readAlike()).
     *
     * @param int|null $steps   as ofSample() takes them
     * @param int      $drawnAt where the match starts in the string, as it was drawn
     *
     * @throws SampleGenerationException when the engine gave up on as many checks as a sample may take
     */
    public function sample(string $text, int $start, ?int $steps, int $drawnAt = 0): PcreMatch
    {
        $match = $this->ofSample((string) $this->pattern?->checked, $text, $start, $steps, $drawnAt);

        return true === $match->matched && !$this->readAlike($text, $start, $steps, $drawnAt) ? new PcreMatch(false) : $match;
    }

    /**
     * What the engine answers for a string a sample is searched among. A
     * check it gives up on, past a limit of its own, is counted over every
     * draw of the sample: one that many cost what the limit allows each,
     * and the last a sample may take ends the search for it. Each string
     * given is counted with its bytes: those end the search for a sample
     * too, once they are as many as a search may hold in vain.
     *
     * The sample starts at $start. Past the draws a sample is owed,
     * the string is limited: the engine is asked first whether a match
     * starts there (see atItsStart()); refused there, the string is
     * searched at every start, each under its share of $steps, and one that
     * needs more is given up on as well. The two count as one string tried.
     *
     * No limit of the engine bounds the characters the starts read, each
     * the rest of a long run in a step or two: a string whose other starts
     * would read past the most those of one sample may is checked where
     * the sample starts alone.
     *
     * @param int|null $steps   the steps the starts of the string share; null for a draw a sample is owed, under the
     *                          caller's limits
     * @param int      $drawnAt where the match starts in the string, as it was drawn
     *
     * @throws SampleGenerationException when the engine gave up on as many checks as a sample may take
     */
    public function ofSample(string $pattern, string $text, int $start, ?int $steps = self::MAX_STEPS, int $drawnAt = 0): PcreMatch
    {
        $skipsToAName = $this->skipsToAName($pattern);
        if (null === $steps && !$skipsToAName) {
            return $this->counted($text, $this->owed($pattern, $text, $drawnAt));
        }

        $share = null === $steps ? null : StepLimits::within($steps, $text);
        $searched = $this->maySearch($text);
        $match = null;
        // A pattern whose search may end before the sample is searched as
        // preg_match() searches it, or not at all. One that skips to a name
        // has its start tried alone first, where the skip starts nothing
        // again: its search is given few steps.
        if ((null !== $share || !$searched || $skipsToAName) && $this->searchTries($pattern, $start)) {
            $match = $this->atItsStart($pattern, $text, $start, null !== $steps);
        }
        if (true !== $match?->matched) {
            if ($searched) {
                $match = $this->searched($pattern, $text, 0, $share);
            } else {
                $this->startsUnsearched++;
                $match ??= new PcreMatch(false);
            }
        }

        return $this->counted($text, $match);
    }

    /**
     * What the engine answers for a text and a part of the pattern, as a
     * lookaround's body, written as a pattern of its own: searched as
     * preg_match() searches it, and counted as a string tried.
     *
     * @param int-mask<0, \PREG_UNMATCHED_AS_NULL> $flags
     *
     * @throws SampleGenerationException when the engine gave up on as many checks as a sample may take
     */
    public function ofPart(string $part, string $text, int $flags = 0): PcreMatch
    {
        return $this->counted($text, $this->searched($part, $text, $flags));
    }

    /**
     * What the engine answers for the pattern and the subject, as
     * preg_match($pattern, $subject) answers it. Where "\K" moves the start
     * of the match past its end, the call that passes $matches fails and
     * the call that does not answers 1: that answer is the one given, with
     * no group. The string is not counted as tried.
     *
     * @param int-mask<0, \PREG_UNMATCHED_AS_NULL> $flags
     * @param PcreLimits|null                      $limits the limits it runs under; those of the caller when null
     */
    public function searched(string $pattern, string $subject, int $flags = 0, ?PcreLimits $limits = null): PcreMatch
    {
        $limits = $this->limitsOfASearch($pattern, $subject, $limits);
        $match = $this->engine->match($pattern, $subject, $flags, 0, $limits);
        if (null === $match->matched && self::START_PAST_END === $match->error) {
            return $this->engine->test($pattern, $subject, $limits);
        }

        return $match;
    }

    /**
     * Counts a string as tried that the engine is not given.
     */
    public function tried(string $text): void
    {
        $this->triedStrings++;
        $this->triedBytes += \strlen($text);
    }

    /**
     * Whether the engine gave up on as many checks as a sample may take,
     * the one given counted with them where an error other than a limit
     * ended it: those a limit ended are counted as they are checked, with
     * the checks of the assertions.
     */
    public function gaveUpEnough(PcreMatch $match): bool
    {
        if (null !== $match->matched || \in_array($match->pcreError, self::LIMIT_ERRORS, true)) {
            return false;
        }

        $this->engineError = (string) $match->error;

        return ++$this->gaveUp >= self::MAX_GIVE_UPS;
    }

    /**
     * Whether the strings tried held as many bytes as a search may hold in
     * vain.
     */
    public function spent(): bool
    {
        return $this->triedBytes + $this->givenUpBytes >= self::MAX_IDLE_BYTES;
    }

    /**
     * The failure of a sample the engine gave up checking.
     */
    public function gaveUpOn(): SampleGenerationException
    {
        $regex = $this->pattern?->regex;

        return new SampleGenerationException(null === $regex
            ? \sprintf('No sample was built: the engine gave up checking %d of its parts (%s).', $this->gaveUp, $this->engineError)
            : \sprintf('No sample matching %s was found: the engine gave up checking %d of the samples (%s).', $regex, $this->gaveUp, $this->engineError));
    }

    /**
     * Counts a string tried, and what its check gave.
     *
     * @throws SampleGenerationException when the engine gave up on as many checks as a sample may take
     */
    private function counted(string $text, PcreMatch $match): PcreMatch
    {
        $this->triedStrings++;
        $this->triedBytes += \strlen($text);
        if (null === $match->matched && \in_array($match->pcreError, self::LIMIT_ERRORS, true)) {
            // Its bytes count twice: the next string as long is given up
            // on more often than not, and costs as much to draw.
            $this->givenUpBytes += \strlen($text);
            $this->engineError = (string) $match->error;
            if (++$this->gaveUp >= self::MAX_GIVE_UPS) {
                throw $this->gaveUpOn();
            }
        }

        return $match;
    }

    /**
     * Whether a text drawn for a sample, which the pattern checked matches,
     * is matched by what else reads it: by the pattern as written, where a
     * class of it was written as the target reads it, as a sample holds
     * characters both read alike; and by the JIT, where it reads a skip or
     * a lookbehind of the pattern otherwise.
     *
     * The JIT is not given the text: the interpreter is asked for the
     * pattern as the JIT reads it. A match at the first start alone came
     * back to no skip, and the JIT makes the same. Otherwise no skip may
     * move the search.
     */
    private function readAlike(string $text, int $start, ?int $steps, int $drawnAt): bool
    {
        $asWritten = $this->pattern?->asWritten;
        if (null !== $asWritten && !$this->matchedToo($asWritten, $text, $start, $steps, $drawnAt)) {
            return false;
        }

        foreach ($this->pattern->underTheJit ?? [] as $underTheJit) {
            $read = $this->mayRead($underTheJit->reads($text)) ? $underTheJit->on($text) : SkipsUnderTheJit::untold();
            if (null === $read || (null !== $read->unskipped && true === $this->atItsStart($read->unskipped, $text, 0, null !== $steps)->matched)) {
                continue;
            }
            if (!$read->exact || null === $read->pattern || !$this->matchedToo($read->pattern, $text, $start, $steps, $drawnAt)) {
                $this->refusedByTheJit++;

                return false;
            }
        }

        return true;
    }

    /**
     * Whether the running engine matches a text drawn for a sample with a
     * pattern that stands beside the one checked. It is asked where the
     * sample starts first, then at the other starts under the steps and
     * the bytes ofSample() counts.
     */
    private function matchedToo(string $written, string $text, int $start, ?int $steps, int $drawnAt): bool
    {
        if (null === $steps && !$this->skipsToAName($written)) {
            return true === $this->owed($written, $text, $drawnAt)->matched;
        }
        if ($this->searchTries($written, $start) && true === $this->atItsStart($written, $text, $start, null !== $steps)->matched) {
            return true;
        }
        if (!$this->maySearch($text)) {
            $this->startsUnsearched++;

            return false;
        }

        return true === $this->searched($written, $text, 0, null === $steps ? null : StepLimits::within($steps, $text))->matched;
    }

    /**
     * What preg_match() answers for a draw a sample is owed: at its first
     * start under the caller's limits, as preg_match() runs it, then at
     * the others, whose reads are counted.
     */
    private function owed(string $pattern, string $text, int $drawnAt): PcreMatch
    {
        $searched = $this->maySearch($text);
        $match = $this->atItsStart($pattern, $text, 0, false);
        if (true === $match->matched) {
            return $match;
        }
        if (!$searched) {
            $this->startsUnsearched++;

            return $match;
        }

        if (false === $match->matched) {
            $this->otherStarts ??= new StartsPastTheFirst($this->engine, $this->pattern, $this->searched(...));
            $match = $this->otherStarts->match($pattern, $text, $this->mayEndTheSearch($pattern), $drawnAt);
            if (null === $match) {
                $this->startsUnsearched++;
            }

            return $match ?? new PcreMatch(false);
        }

        // The engine gave up at the first start, and gives up there again,
        // unless it passes over it: no match begins with the character
        // there, which only the text of an assertion puts before a sample.
        return null === $this->pattern || ($this->pattern->readsAround() && !$this->pattern->startsAnchored())
            ? $this->searched($pattern, $text)
            : $match;
    }

    /**
     * What the engine answers for the string where the sample starts, and
     * nowhere else, the "A" modifier anchoring the search at that offset:
     * under the caller's limits for a draw a sample is owed. A limited
     * string is given the steps that would read MAX_START_BYTES, each
     * reading the whole string, and the first to need more is checked
     * again under the caller's limits, where the engine gave up on none
     * before.
     */
    private function atItsStart(string $pattern, string $text, int $start, bool $limited): PcreMatch
    {
        $limits = $limited ? StepLimits::within(self::MAX_START_BYTES, $text) : null;
        $match = $this->engine->match($pattern.'A', $text, 0, $start, $limits);
        if (null !== $limits && !$this->longStart && 0 === $this->gaveUp && \in_array($match->pcreError, self::LIMIT_ERRORS, true)) {
            $this->longStart = true;
            $match = $this->engine->match($pattern.'A', $text, 0, $start);
        }

        // Where "\K" moved the start of the match past its end, the match
        // stands: the call given no $matches answers 1 there.
        return null === $match->matched && self::START_PAST_END === $match->error ? new PcreMatch(true) : $match;
    }

    /**
     * Whether every start of the string may be searched: the bytes those
     * past the first may read are counted over the strings tried for one
     * sample, up to MAX_SEARCHED_BYTES. The square of its length bounds
     * them, and is enough for a short string; a pattern "^" anchors, or
     * that matches a few characters at most, has them read fewer.
     */
    private function maySearch(string $text): bool
    {
        $left = self::MAX_SEARCHED_BYTES - $this->searchedBytes;
        $reads = \strlen($text) * \strlen($text);
        if ($reads > $left && null !== $this->pattern) {
            $reads = StartsPastTheFirst::mayRead($this->pattern, $text);
        }

        return $this->mayRead($reads);
    }

    /**
     * Whether as many bytes may still be read for the sample, and counts
     * them where they may.
     */
    private function mayRead(int $bytes): bool
    {
        if ($bytes > self::MAX_SEARCHED_BYTES - $this->searchedBytes) {
            return false;
        }
        $this->searchedBytes += $bytes;

        return true;
    }

    /**
     * Whether preg_match() tries the start at the offset as the "A"
     * modifier tries it there, whatever the starts before it gave. It does
     * at the first byte. Past it, not where "\G" may be read, which holds
     * there and at no other start of preg_match(); nor where the "A"
     * modifier tries the first start alone, or where a start before the
     * offset may end the search, failing past "(*COMMIT)", or move it past
     * the offset, failing past "(*SKIP)". The verbs are those the pattern
     * read runs; of a pattern it did not read, those its text spells.
     */
    private function searchTries(string $pattern, int $start): bool
    {
        if (0 === $start) {
            return true;
        }

        return !str_contains($pattern, '\G') && !StartsPastTheFirst::hasNone($pattern) && !$this->mayEndTheSearch($pattern);
    }

    /**
     * Whether the pattern runs "(*COMMIT)" or "(*SKIP)": as it was read,
     * or as its text spells them where it was not.
     */
    private function mayEndTheSearch(string $pattern): bool
    {
        return null !== $this->pattern && $pattern === $this->pattern->checked
            ? $this->pattern->mayEndTheSearch()
            : str_contains($pattern, '(*COMMIT') || str_contains($pattern, '(*SKIP');
    }

    /**
     * The limits a search of the subject runs under, those given or, where
     * the pattern runs "(*SKIP:NAME)", fewer steps: the interpreter starts
     * an attempt again for each such skip whose mark it does not find, and
     * the backtrack limit counts each start alone. An attempt may then take
     * the square of its limit: the squares of all of them stay under
     * MAX_STEPS, or for the first MAX_GIVE_UPS searches of one sample under
     * MAX_START_BYTES, as a long sample may match only where the skip is
     * ignored, once its start is read again.
     */
    private function limitsOfASearch(string $pattern, string $subject, ?PcreLimits $limits): ?PcreLimits
    {
        if (!$this->skipsToAName($pattern)) {
            return $limits;
        }

        $squares = ++$this->restartedSearches > self::MAX_GIVE_UPS ? self::MAX_STEPS : self::MAX_START_BYTES;
        $most = StepLimits::of((int) sqrt(intdiv($squares, \strlen($subject) + 1)));

        return null === $most || (null !== $limits && $limits->backtrackLimit <= $most->backtrackLimit) ? $limits : $most;
    }

    /**
     * Whether the pattern runs "(*SKIP:NAME)": as it was read, or as its
     * text spells it where it was not.
     */
    private function skipsToAName(string $pattern): bool
    {
        return null !== $this->pattern && $pattern === $this->pattern->checked
            ? $this->pattern->skipsToAName()
            : str_contains($pattern, '(*SKIP:');
    }
}
