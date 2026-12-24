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

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Redos\RedosComplexity;

/**
 * Asks the running engine about one attempt of a witness, where the model
 * leaves a lookaround undecided: whether the attempt started at an offset
 * matches, and up to where. The attempt is pinned there with the "A"
 * modifier and run in the interpreter, "(*NO_JIT)", with
 * "(*NO_START_OPT)", so that no start-up optimization answers for it.
 * Subjects stay a few pumps long. The engine
 * compiles the pattern under the tables of the locale it runs under, the
 * target's. The attempt is asked as the first one of a search, or as the
 * retry preg_match() makes without $matches after an empty match, which
 * refuses an empty match at its start, "(*NOTEMPTY_ATSTART)", and runs in
 * the interpreter whatever the JIT setting. It runs under the backtrack and
 * recursion limits PHP sets by default, whatever the ini says, so that no
 * php.ini moves a verdict.
 *
 * It also asks whether the search preg_match() runs on a witness pays the
 * cost of its class (pays()). Each question is asked of the pattern without
 * the limits it opens with (withoutLimits()).
 *
 * @internal
 */
final class WitnessCheck
{
    private const NO_START_OPT = '(*NO_START_OPT)';

    private const NOTEMPTY_AT_START = '(*NOTEMPTY_ATSTART)';

    private const NO_AUTO_POSSESS = '(*NO_AUTO_POSSESS)';

    /**
     * The mark the group of arrives() sets where it ends the match: PHP
     * names the last mark of a match in $matches['MARK'].
     */
    private const ARRIVED = 'arrived';

    /**
     * A verb no PCRE2 knows: refused wherever it is written, but between
     * "\Q" and "\E", where it is four characters (arrives()).
     */
    private const UNKNOWN_VERB = '(*X)';

    /**
     * The match limit the search on an exponential witness must exhaust
     * within the pumps given, and how many times as many steps it must take
     * a few pumps later: a cost that at least doubles with each pump takes
     * sixteen times as many four pumps later, a polynomial one that reaches
     * the limit within these pumps less than twice as many.
     */
    private const GIVE_UP_LIMIT = 10_000;

    private const MAX_PUMPS = 32;

    private const LATER_PUMPS = 4;

    private const LATER_GROWTH = 8;

    /**
     * The steps the first count outgrows() starts from takes at least, and
     * the match limit it goes up to.
     */
    private const COUNTED_STEPS = 1_000;

    private const MAX_OUTGROWN_LIMIT = 1_000_000;

    /**
     * The pumps a polynomial witness is counted on first, the steps they may
     * take at most, fewer pumps being counted past them, and how many times
     * as many steps twice the pumps must take: a cost that grows as the
     * square of the run takes about four times as many, a linear one twice.
     */
    private const COUNTED_PUMPS = 16;

    private const MAX_COUNTED_STEPS = 20_000;

    private const POLYNOMIAL_GROWTH = 3;

    /**
     * The match limit any attempt on a witness of thousands of bytes
     * exhausts, and a search that ends before it tries one does not.
     */
    private const TRIED_LIMIT = 10;

    /**
     * The most bytes of one character.
     */
    private const MAX_CHARACTER_BYTES = 4;

    /**
     * pcre.recursion_limit as PHP sets it by default.
     */
    private const RECURSION_LIMIT = 100_000;

    /**
     * pcre.backtrack_limit as PHP sets it by default.
     */
    private const BACKTRACK_LIMIT = 1_000_000;

    /**
     * The most attempts one check asks about, and for how many counts one
     * that exhausts the limits, which takes the engine milliseconds: a
     * pattern whose calls and lookarounds leave thousands of witnesses to
     * ask about would keep it busy for seconds.
     */
    private const MAX_ATTEMPTS = 768;

    private const EXHAUSTED_ATTEMPTS = 32;

    /**
     * The pattern pinned to the offset; null when no delimiter is left for
     * the verbs, and the engine is then not asked.
     */
    private readonly ?string $pinned;

    /**
     * The same, refusing an empty match at the offset: the retry after an
     * empty match.
     */
    private readonly ?string $retried;

    /**
     * The pattern as PHP runs it, in the interpreter; null with the pinned
     * one.
     */
    private readonly ?string $interpreted;

    /**
     * The bytes the limits the pattern opens with took: an item of the
     * pattern stands that much earlier in the one the engine is asked.
     */
    private readonly int $moved;

    /**
     * The attempts asked about, as MAX_ATTEMPTS counts them.
     */
    private int $attempts = 0;

    /**
     * @param string      $pattern the pattern as written, its limits included
     * @param string|null $locale  the LC_CTYPE locale the pattern runs under; the one PHP
     *                             compiles under now when null
     */
    public function __construct(
        string $pattern,
        private readonly PcreEngine $engine = new PcreEngine(),
        private readonly ?string $locale = null,
    ) {
        $asked = self::withoutLimits($pattern);
        $this->moved = \strlen($pattern) - \strlen($asked);
        $prepared = $this->engine->prepare($asked);
        $this->interpreted = NoJit::VERB === substr($prepared, 1, \strlen(NoJit::VERB)) ? $prepared : null;
        $this->pinned = null === $this->interpreted ? null : substr_replace($this->interpreted, NoJit::VERB.self::NO_START_OPT, 1, \strlen(NoJit::VERB)).'A';
        $this->retried = null === $this->pinned ? null : substr_replace($this->pinned, self::NOTEMPTY_AT_START, 1, 0);
    }

    /**
     * The pattern without the limits it opens with, "(*LIMIT_MATCH=n)" and
     * the like: they lower the limits PHP runs it under, while the checks
     * the proof asks of the engine run under PHP's defaults, so that a
     * limit, which changes no match, changes no verdict either. The rest of
     * the pattern is kept byte for byte, the white space before it too.
     */
    public static function withoutLimits(string $pattern): string
    {
        // Most patterns set no limit: nothing is read for them.
        if (!str_contains($pattern, '(*LIMIT_')) {
            return $pattern;
        }

        // A pattern PHP refuses before its body is left as it is.
        [, $body, $close, $flags] = NoJit::split($pattern) ?? ['', '', '', ''];
        $options = StartOptions::of($body);
        $kept = '';
        foreach (StartOptions::items($body) as $option) {
            $kept .= str_starts_with($option, 'LIMIT_') ? '' : '(*'.$option.')';
        }

        return $kept === $options ? $pattern : substr_replace($pattern, $kept, \strlen($pattern) - \strlen($body.$close.$flags), \strlen($options));
    }

    /**
     * Whether the search preg_match() runs on the witness, from the start of
     * the subject and with every start-up optimization of the engine, pays
     * the cost of the class, in the interpreter: on an exponential witness,
     * it exhausts a match limit of 10,000 within 32 pumps, and one eight
     * times as high four pumps later; on a polynomial witness, twice the
     * pumps take three times as many steps, counted with
     * "(*NO_AUTO_POSSESS)": PCRE2 makes most single loops possessive, which
     * reads the same characters but counts none of them. The match limit
     * counts afresh at each start of the search, so either holds of one
     * attempt. False when the engine cannot be asked.
     *
     * @param bool $withoutMatches whether preg_match() is called without $matches
     */
    public function pays(RedosComplexity $complexity, string $prefix, string $pump, string $suffix, bool $withoutMatches): bool
    {
        $interpreted = $this->interpreted;
        if (null === $interpreted) {
            return false;
        }

        $paid = false;
        CharacterTables::under($this->locale ?? CharacterTables::current(), function () use ($interpreted, $complexity, $prefix, $pump, $suffix, $withoutMatches, &$paid): void {
            $paid = RedosComplexity::Exponential === $complexity
                ? $this->doubles($interpreted, $prefix, $pump, $suffix, $withoutMatches)
                : $this->grows(substr_replace($interpreted, self::NO_AUTO_POSSESS, 1 + \strlen(NoJit::VERB), 0), $prefix, $pump, $suffix, $withoutMatches);
        });

        return $paid;
    }

    /**
     * Whether the steps of the search grow with the pumps more than those of
     * a polynomial of the degree could: on q pumps such a polynomial takes at
     * most (q / p)^degree times the steps it takes on p, and twice that is
     * asked. pays() leaves a high degree out: the sixth power of four pumps
     * more is more than eight times the steps too.
     */
    public function outgrows(int $degree, string $prefix, string $pump, string $suffix, bool $withoutMatches): bool
    {
        $interpreted = $this->interpreted;
        if (null === $interpreted) {
            return false;
        }

        $outgrown = false;
        CharacterTables::under($this->locale ?? CharacterTables::current(), function () use ($interpreted, $degree, $prefix, $pump, $suffix, $withoutMatches, &$outgrown): void {
            $from = 0;
            do {
                $steps = $this->steps($interpreted, $prefix.str_repeat($pump, ++$from).$suffix, $withoutMatches);
            } while (null !== $steps && $steps < self::COUNTED_STEPS && $from < self::MAX_PUMPS);

            // A search that ends at once shows no cost, however long it is.
            if (null === $steps || $steps < self::COUNTED_STEPS) {
                return;
            }

            for ($pumps = $from + self::LATER_PUMPS; !$outgrown && $pumps <= 2 * self::MAX_PUMPS; $pumps += self::LATER_PUMPS) {
                $limit = 2 * $steps * ($pumps / $from) ** $degree;
                if ($limit > self::MAX_OUTGROWN_LIMIT) {
                    return;
                }

                $outgrown = $this->givesUp($interpreted, $prefix.str_repeat($pump, $pumps).$suffix, (int) $limit, $withoutMatches);
            }
        });

        return $outgrown;
    }

    /**
     * The repetitions of the pump from which PCRE2 tries the pattern on the
     * witness, where it tries nothing on fewer: it looks for the last code
     * unit a match needs first, until the subject is too long for that
     * (LastCodeUnit::CAP), counted from where the attempt starts, which may
     * be past a character it looks at. 0 where it tries the pattern on fewer
     * too, and where the length changes nothing: a "\G" after such a
     * character waits for a search from an offset.
     */
    public function triedFrom(string $prefix, string $pump, string $suffix, bool $withoutMatches): int
    {
        if (null === $this->interpreted) {
            return 0;
        }

        $regex = substr_replace($this->interpreted, self::NO_AUTO_POSSESS, 1 + \strlen(NoJit::VERB), 0);
        $repetitions = static fn (int $length): int => max(1, (int) ceil(($length - \strlen($prefix.$suffix)) / \strlen($pump)));
        $anchored = $repetitions(LastCodeUnit::ANCHORED_CAP);
        $from = 0;
        CharacterTables::under($this->locale ?? CharacterTables::current(), function () use ($regex, $prefix, $pump, $suffix, $withoutMatches, $repetitions, $anchored, &$from): void {
            $tried = fn (int $count): bool => $this->givesUp($regex, $prefix.str_repeat($pump, $count).$suffix, self::TRIED_LIMIT, $withoutMatches);
            if ($tried($anchored - 1)) {
                return;
            }

            $counts = [$anchored];
            for ($start = 0; $start <= min(self::MAX_CHARACTER_BYTES, \strlen($prefix)); $start++) {
                $counts[] = $repetitions(LastCodeUnit::CAP + $start);
            }

            foreach (array_unique($counts) as $count) {
                if ($tried($count)) {
                    $from = $count;

                    return;
                }
            }
        });

        return $from;
    }

    /**
     * Whether the attempt at the offset matches: true or false as the
     * engine answers, null when it gives none, as where the attempt
     * exhausts the limits PHP sets by default.
     *
     * @param bool $retried whether the attempt is the retry after an empty match
     */
    public function matches(string $subject, int $offset, bool $retried): ?bool
    {
        return $this->attempt($subject, $offset, $retried)?->matched;
    }

    /**
     * Whether the attempt at the offset matches up to the byte given, or
     * past it: a match that ends before it never read what lies up to
     * there, whatever way it took. An attempt that exhausts the limits PHP
     * sets by default reads nothing up to there.
     *
     * @param bool $retried whether the attempt is the retry after an empty match
     */
    public function reaches(string $subject, int $offset, int $end, bool $retried): bool
    {
        $whole = $this->attempt($subject, $offset, $retried, \PREG_OFFSET_CAPTURE)?->groups[0] ?? null;

        return \is_array($whole) && $whole[1] + \strlen((string) $whole[0]) >= $end;
    }

    /**
     * Whether the attempt at the offset gets to the item of the pattern at
     * the offset given, in the pattern as written, where the head of the
     * subject ends, the rest ahead of it: the pattern is asked with a group
     * just before the item that ends the match there when what follows is
     * that rest, and sets the mark "arrived" (ARRIVED), which the engine
     * names on that match. A match without the mark took another way,
     * whatever byte it ends at: no arrival. An attempt that exhausts the
     * limits PHP sets by default is no arrival either: PHP gives up on it,
     * and whatever way it would take past them, it never gets there. Null
     * when the engine cannot be asked: the pattern sets that mark itself,
     * stands between a delimiter the group holds with every other one in
     * its body, or no longer compiles. An item between "\Q" and "\E" has
     * the group between two quotes: "\Qab\E" is asked as "\Qa\E", the
     * group, then "\Qb\E".
     *
     * An item a quantifier repeats is got to at each of its rounds. Told
     * where the item ends, the pattern is asked with the group and the item
     * in a group the quantifier repeats: "a+" as "(?:", the group, then
     * "(?:a))+". Otherwise the group stands before the quantifier, and only
     * the first round is an arrival.
     *
     * The retry after an empty match is asked as that retry, which refuses
     * an empty match where it starts. Where the head ends at that start,
     * the group reads the rest before it ends the match, at the end of the
     * subject, so the match it ends is not empty: the retry tries the ways
     * of the attempt before it, past its empty successes, and with the
     * mark it got to the item before any other success.
     *
     * @param list<int> $rest    the characters after the head
     * @param bool      $retried whether the attempt is the retry after an empty match
     * @param int|null  $end     where the pattern writes the end of the item, when each round of
     *                           its quantifier is an arrival
     */
    public function arrives(string $head, array $rest, int $offset, int $item, bool $unicode, bool $retried, ?int $end = null): ?bool
    {
        $pinned = $retried ? $this->retried : $this->pinned;
        $parts = null === $pinned || str_contains($pinned, ':'.self::ARRIVED.')') ? null : NoJit::split($pinned);
        if (null === $parts) {
            return null;
        }

        $ahead = '';
        foreach ($rest as $character) {
            $ahead .= \sprintf('\x{%x}', $character);
        }

        $reads = $retried && \strlen($head) === $offset;
        $group = '(?(?='.$ahead.'\z)(*MARK:'.self::ARRIVED.')'.($reads ? $ahead : '').'(*ACCEPT))';
        [$open, $body, $close, $flags] = $parts;
        // A delimiter the group holds would end the pattern inside it; a
        // pair of brackets counts the group's, which it balances.
        if ($open === $close && str_contains($group, $open)) {
            $open = NoJit::delimiterOutside($body);
            if (null === $open) {
                return null;
            }

            $close = $open;
        }

        $verbs = ($retried ? self::NOTEMPTY_AT_START : '').NoJit::VERB.self::NO_START_OPT;
        $at = \strlen($verbs) + $item - $this->moved;
        // Read as characters inside a quote, the group ends it first and
        // opens it again. The engine says where a quote runs, whatever
        // "\Q" stands in a comment or after a backslash of its own: it
        // refuses a verb it does not know anywhere else.
        $quoted = str_contains($body, '\Q') && $this->compiles($open.substr_replace($body, self::UNKNOWN_VERB, $at, 0).$close.$flags);
        $length = 0;
        if (null !== $end) {
            $length = $end - $item;
            $written = substr($body, $at, $length);
            $group = '(?:'.$group.($quoted ? '\Q'.$written.'\E' : '(?:'.$written.')').')';
        }

        if ($quoted) {
            $group = '\E'.$group.'\Q';
        }

        $probed = $open.substr_replace($body, $group, $at, $length).$close.$flags;
        $subject = $head.Utf8::encode($rest, $unicode);
        $match = $this->run($probed, $subject, $offset, \PREG_OFFSET_CAPTURE);
        if (null === $match || \PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError || \PREG_RECURSION_LIMIT_ERROR === $match->pcreError) {
            return false;
        }

        if (null === $match->matched) {
            return null;
        }

        $whole = $match->groups[0] ?? null;

        return self::ARRIVED === ($match->groups['MARK'] ?? null)
            && \is_array($whole)
            && $whole[1] + \strlen((string) $whole[0]) === \strlen($reads ? $subject : $head);
    }

    /**
     * Whether the search exhausts the match limit on a few pumps, and one
     * eight times as high four pumps later.
     */
    private function doubles(string $interpreted, string $prefix, string $pump, string $suffix, bool $withoutMatches): bool
    {
        for ($pumps = 1; $pumps <= self::MAX_PUMPS; $pumps++) {
            if ($this->givesUp($interpreted, $prefix.str_repeat($pump, $pumps).$suffix, self::GIVE_UP_LIMIT, $withoutMatches)) {
                return $this->givesUp($interpreted, $prefix.str_repeat($pump, $pumps + self::LATER_PUMPS).$suffix, self::LATER_GROWTH * self::GIVE_UP_LIMIT, $withoutMatches);
            }
        }

        return false;
    }

    /**
     * Whether twice the pumps take three times as many steps, counted on the
     * most pumps up to sixteen, halved each time, whose steps stay within
     * the most counted.
     */
    private function grows(string $counted, string $prefix, string $pump, string $suffix, bool $withoutMatches): bool
    {
        for ($pumps = self::COUNTED_PUMPS; $pumps >= 1; $pumps = intdiv($pumps, 2)) {
            $steps = $this->steps($counted, $prefix.str_repeat($pump, $pumps).$suffix, $withoutMatches);
            if (null !== $steps) {
                return $this->givesUp($counted, $prefix.str_repeat($pump, 2 * $pumps).$suffix, self::POLYNOMIAL_GROWTH * $steps - 1, $withoutMatches);
            }
        }

        return false;
    }

    /**
     * The steps of the search on the subject: the lowest match limit under
     * which it ends; null past the most counted.
     */
    private function steps(string $counted, string $subject, bool $withoutMatches): ?int
    {
        $low = 1;
        $high = self::MAX_COUNTED_STEPS;
        if ($this->givesUp($counted, $subject, $high, $withoutMatches)) {
            return null;
        }

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->givesUp($counted, $subject, $middle, $withoutMatches)) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * Whether the search on the subject exhausts the match limit.
     */
    private function givesUp(string $regex, string $subject, int $limit, bool $withoutMatches): bool
    {
        $limits = new PcreLimits($limit, self::RECURSION_LIMIT);
        $match = $withoutMatches ? $this->engine->test($regex, $subject, $limits) : $this->engine->match($regex, $subject, limits: $limits);

        return \PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError;
    }

    /**
     * What the engine answers for the attempt at the offset; null when it
     * is not asked.
     *
     * @param int-mask<0, \PREG_OFFSET_CAPTURE> $flags
     */
    private function attempt(string $subject, int $offset, bool $retried, int $flags = 0): ?PcreMatch
    {
        $pinned = $retried ? $this->retried : $this->pinned;

        return null === $pinned ? null : $this->run($pinned, $subject, $offset, $flags);
    }

    /**
     * Whether the engine compiles the pattern, asked on the empty subject:
     * one it gives up on there, under the same limits as any other, does.
     */
    private function compiles(string $pattern): bool
    {
        $match = $this->run($pattern, '', 0, 0);

        return null !== $match?->matched || \in_array($match?->pcreError, [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR], true);
    }

    /**
     * What the engine answers for the pattern on the subject from the
     * offset, under the tables of the locale and the limits PHP sets by
     * default; null past the most attempts asked about.
     *
     * @param int-mask<0, \PREG_OFFSET_CAPTURE> $flags
     */
    private function run(string $pattern, string $subject, int $offset, int $flags): ?PcreMatch
    {
        if ($this->attempts >= self::MAX_ATTEMPTS) {
            return null;
        }

        $match = null;
        $limits = new PcreLimits(self::BACKTRACK_LIMIT, self::RECURSION_LIMIT);
        CharacterTables::under($this->locale ?? CharacterTables::current(), function () use ($pattern, $subject, $offset, $flags, $limits, &$match): void {
            $match = $this->engine->match($pattern, $subject, $flags, $offset, $limits);
        });
        $this->attempts += \in_array($match?->pcreError, [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR], true) ? self::EXHAUSTED_ATTEMPTS : 1;

        return $match;
    }
}
