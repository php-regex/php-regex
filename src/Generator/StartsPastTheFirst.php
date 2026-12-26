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

use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreMatch;

/**
 * The search of a string its first start refuses: what the starts past it
 * may read, counted, as each may read the rest of the string again and no
 * limit of the engine counts the bytes a step reads.
 *
 * It keeps what was read over the strings tried for one sample.
 *
 * @internal
 */
final class StartsPastTheFirst
{
    /**
     * How many steps the other starts of a draw a sample is owed are given
     * first, and how many times more those that need more are given next.
     */
    private const FIRST_STEPS = 4;

    private const MORE_STEPS = 4;

    /**
     * How many bytes the engine reads in the time one step takes, whatever
     * the step reads.
     */
    private const BYTES_OF_A_STEP = 32;

    /**
     * How many bytes the engine reads in the time one byte of a pattern
     * takes to be read again, as each call reads its pattern before the
     * engine runs it.
     */
    private const BYTES_OF_A_PATTERN_BYTE = 128;

    /**
     * The bytes the steps given to the starts may have read, past the
     * first steps of each, and those of the pattern the starts asked alone
     * read again.
     */
    private int $read = 0;

    /**
     * @param PreparedPattern|null $pattern the pattern samples are drawn from; null for a node visited on its own
     */
    public function __construct(
        private readonly PcreEngine $engine,
        private readonly ?PreparedPattern $pattern,
        private readonly WholeSearch $search,
    ) {}

    /**
     * What preg_match() answers for a string its first start refuses. The
     * backtrack limit counts the steps of each start, not the bytes a step
     * reads, and each may read the rest of the string: the starts of
     * "a+[a-z]*+xz" read the cube of the length of a run of letters. The
     * starts are so given few steps, then four times more for those that
     * need them, and what those steps may read is counted: the starts of
     * one string may read half of what is left of MAX_SEARCHED_BYTES for
     * one sample. Past it, two are tried under the caller's limits, the
     * first undecided and the one the match was drawn at, and no answer is
     * given where both refuse it: null.
     *
     * All the starts are asked in one call, the engine passing over those
     * where no match begins, as long as each may be given the steps; one
     * at a time past that. The few steps given first are not counted: they
     * read what SampleCheck counts for each string a few times over. The
     * pattern, which a call for each start reads again, is. A pattern that
     * may read "\G", which holds where the search begins and at no other
     * start, or "(*NOTEMPTY_ATSTART)", which refuses an empty match there
     * alone, has its starts asked in one call alone: past the steps that
     * are counted, that call runs under the caller's limits.
     *
     * @param int $drawnAt where the match starts in the string, as it was drawn
     */
    public function match(string $pattern, string $subject, int $drawnAt): ?PcreMatch
    {
        // An empty string has no other start, and the "A" modifier tries
        // none.
        if ('' === $subject || self::hasNone($pattern)) {
            return new PcreMatch(false);
        }

        $length = \strlen($subject);
        [$starts, $most] = null === $this->pattern ? [$length, $length] : self::startsAndBytes($this->pattern, $subject);
        $unicode = $this->pattern->unicode ?? false;
        $second = self::widthAt($subject, 0, $unicode);
        $asOne = WholeSearch::readsWhereItBegins($pattern);
        // A verb met at one start may end the search or move it, and under
        // a newline of two characters the engine passes over the start
        // between them.
        $passesOver = $asOne || $this->search->mayEndEarly($pattern) || str_contains($subject, "\r\n");
        $allowed = intdiv(SampleCheck::MAX_SEARCHED_BYTES - $this->read, 2);

        $steps = self::FIRST_STEPS;
        while (true) {
            $limits = CheckLimits::ofSteps($steps);
            $match = $this->engine->match($pattern, $subject, 0, $passesOver ? 0 : $second, $limits);
            if (null === $limits || \PREG_BACKTRACK_LIMIT_ERROR !== $match->pcreError) {
                return WholeSearch::START_PAST_END === $match->error ? $this->search->match($pattern, $subject) : $match;
            }

            $read = $starts * ($most + self::BYTES_OF_A_STEP) * self::MORE_STEPS * $steps;
            if ($read > intdiv($allowed, 4)) {
                break;
            }
            $this->read += $read;
            $steps *= self::MORE_STEPS;
        }

        if ($asOne) {
            return $this->search->match($pattern, $subject);
        }

        // A start that matches, or that the engine gives up on, is the
        // answer of the search where every start before it was refused.
        // Where one is undecided, the search may give up before it: it is
        // made, as preg_match() makes it.
        $undecided = self::startsFrom($second, $subject, $unicode);
        $written = self::BYTES_OF_A_PATTERN_BYTE * \strlen($pattern);
        for ($counted = 0; ; $steps *= self::MORE_STEPS) {
            $limits = CheckLimits::ofSteps($steps);
            $left = [];
            foreach ($undecided as $start) {
                $read = $written + (self::FIRST_STEPS === $steps ? 0 : $steps * (min($most, $length - $start) + self::BYTES_OF_A_STEP));
                $counted += $read;
                if ($counted > $allowed) {
                    break 2;
                }
                $this->read += $read;
                $match = $this->engine->match($pattern.'A', $subject, 0, $start, $limits);
                if (null !== $limits && \PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError) {
                    $left[] = $start;
                } elseif (false !== $match->matched) {
                    return $passesOver || [] !== $left || WholeSearch::START_PAST_END === $match->error ? $this->search->match($pattern, $subject) : $match;
                }
            }
            if ([] === $left) {
                return new PcreMatch(false);
            }
            $undecided = $left;
        }

        // Every start before the first undecided was refused: where that
        // one matches, or the engine gives up on it, so does the search.
        foreach ([$left[0] ?? $start, $drawnAt] as $start) {
            if ($start > 0 && false !== $this->engine->match($pattern.'A', $subject, 0, $start)->matched) {
                return $this->search->match($pattern, $subject);
            }
        }

        return null;
    }

    /**
     * The bytes the starts of the text past its first may read: for each,
     * as many as the text holds, or the most a match reads. None where the
     * "A" modifier, "^" or "\A" anchors the pattern, in a group or not. The
     * engine tries no start fewer bytes than its shortest match hold remain
     * after, up to 65,535: PCRE2 keeps that length in two bytes, and learns
     * none past "(*ACCEPT)" or "(*NO_START_OPT)".
     */
    public static function mayRead(PreparedPattern $pattern, string $text): int
    {
        [$starts, $most] = self::startsAndBytes($pattern, $text);

        return $starts * $most;
    }

    /**
     * Whether the "A" modifier has the pattern tried at its first start
     * alone. The modifiers follow the closing delimiter, no letter: the
     * pattern checked is written again, with no space among them.
     */
    public static function hasNone(string $pattern): bool
    {
        return str_contains(substr($pattern, \strlen(rtrim($pattern, 'a..zA..Z'))), 'A');
    }

    /**
     * How many bytes the character of the text at the offset holds, as the
     * pattern reads it: the next start of a search is past them. One at
     * the end of the text, where the last start is.
     */
    public static function widthAt(string $text, int $offset, bool $unicode): int
    {
        $lead = $unicode && isset($text[$offset]) ? \ord($text[$offset]) : 0;

        return match (true) {
            $lead < 0xC0 => 1,
            $lead < 0xE0 => 2,
            $lead < 0xF0 => 3,
            default => 4,
        };
    }

    /**
     * How many starts of the text past its first the engine tries, and the
     * most bytes a match from one reads, as mayRead() counts them.
     *
     * @return array{0: int, 1: int}
     */
    private static function startsAndBytes(PreparedPattern $pattern, string $text): array
    {
        if ('' === $text || str_contains($pattern->tree->flags, 'A') || $pattern->startsAnchored()) {
            return [0, 0];
        }

        $checked = (string) $pattern->checked?->regex;
        [$fewest, $most] = $pattern->lengthRange($pattern->tree->pattern);
        $fewest = str_contains($checked, '(*ACCEPT') || str_contains($checked, '(*NO_START_OPT') ? 0 : min($fewest, 65535);
        $most = $pattern->readsAround() || null === $most ? \strlen($text) : min(\strlen($text), $most * ($pattern->unicode ? 4 : 1));

        return [max(0, \strlen($text) - self::widthAt($text, 0, $pattern->unicode) + 1 - $fewest), $most];
    }

    /**
     * The starts a search of the text tries from an offset on, one for
     * each character, the last at its end.
     *
     * @return \Generator<int, int>
     */
    private static function startsFrom(int $start, string $text, bool $unicode): \Generator
    {
        for ($length = \strlen($text); $start <= $length; $start += self::widthAt($text, $start, $unicode)) {
            yield $start;
        }
    }
}
