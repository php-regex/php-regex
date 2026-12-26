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
use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * Asks the running engine about one attempt of a witness, where the model
 * leaves a lookaround undecided: whether the attempt started at an offset
 * matches, and up to where. The attempt is pinned there with the "A"
 * modifier and run in the interpreter, "(*NO_JIT)", with
 * "(*NO_START_OPT)", so that no start-up optimization answers for it.
 * Subjects stay a few pumps long. The engine compiles the pattern under the
 * tables of the locale it runs under, the target's. The attempt is asked as
 * the first one of a search, or as the retry preg_match() makes without
 * $matches after an empty match, which refuses an empty match at its start,
 * "(*NOTEMPTY_ATSTART)", and runs in the interpreter whatever the JIT
 * setting. It runs under the backtrack and recursion limits PHP sets by
 * default, whatever the ini says, so that no php.ini moves a verdict, and
 * without the limits the pattern opens with (withoutLimits()). An attempt
 * whose frames hold many captures goes less deep, for the memory they take
 * (AttemptWeight::recursionLimit()): what it does past that is not known.
 *
 * @internal
 */
final class WitnessCheck
{
    /**
     * pcre.recursion_limit as PHP sets it by default.
     */
    public const RECURSION_LIMIT = 100_000;

    /**
     * pcre.backtrack_limit as PHP sets it by default.
     */
    public const BACKTRACK_LIMIT = 1_000_000;
    private const NO_START_OPT = '(*NO_START_OPT)';

    private const NOTEMPTY_AT_START = '(*NOTEMPTY_ATSTART)';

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
     * The match limits an attempt runs under first: most end within the
     * first ones, and take little of the budget. A witness led by the 255
     * characters of a lookbehind has as many attempts before its own.
     */
    private const FIRST_STEPS = [128, 500];

    private const FEW_STEPS = 2_000;

    /**
     * The most steps an attempt is asked for by matches() and reaches(), half
     * of what PHP allows, or the square of the bytes of the text where that
     * is more, which reading it again from each of them takes: one that does
     * not end within these most often never does, and a witness of an
     * exponential loop has several of them.
     */
    private const ATTEMPT_STEPS = 500_000;

    /**
     * What the attempts of one check take from the budget at most: half of
     * it, so that the cost of the witness found is still counted.
     */
    private const MAX_STEPS = 125_000;

    /**
     * What is kept for arrives() once they took it all: a loop PHP gives up
     * before leaves dozens of attempts without an answer, and that question
     * alone tells.
     */
    private const MAX_ARRIVAL_STEPS = 50_000;

    private readonly Budget $budget;

    private readonly Budget $arrivals;

    /**
     * @var array<string, array<int, array<int, array<string, PcreMatch>>>> the answers of the engine
     *                                                                      by pattern, flags, offset
     *                                                                      and subject, the whole match
     *                                                                      and the mark alone of their
     *                                                                      groups
     */
    private array $answers = [];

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
     * The bytes the limits the pattern opens with took: an item of the
     * pattern stands that much earlier in the one the engine is asked.
     */
    private readonly int $moved;

    /**
     * @var array<string, string> the head of the text an attempt was given up on before the item, by
     *                            what arrives() asked about it
     */
    private array $givenUpBefore = [];

    /**
     * @param string           $pattern the pattern as written, its limits included
     * @param Budget           $budget  what every question to the engine draws on
     * @param string|null      $locale  the LC_CTYPE locale the pattern runs under; the one PHP
     *                                  compiles under now when null
     * @param WitnessCost|null $cost    what counts the steps of an attempt of the pattern; null
     *                                  where the engine cannot be asked
     * @param AttemptWeight    $weight  what a step of the pattern and a call to the engine cost
     */
    public function __construct(
        string $pattern,
        Budget $budget,
        private readonly PcreEngine $engine = new PcreEngine(),
        private readonly ?string $locale = null,
        public readonly ?WitnessCost $cost = null,
        private readonly AttemptWeight $weight = new AttemptWeight(),
    ) {
        $this->budget = new Budget(self::MAX_STEPS, 1, $budget);
        $this->arrivals = new Budget(self::MAX_ARRIVAL_STEPS, 1, $budget);
        $asked = self::withoutLimits($pattern);
        $this->moved = \strlen($pattern) - \strlen($asked);
        $prepared = $this->engine->prepare($asked);
        $this->pinned = NoJit::VERB === substr($prepared, 1, \strlen(NoJit::VERB)) ? substr_replace($prepared, self::NO_START_OPT, 1, 0).'A' : null;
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
     * Whether the attempt at the offset matches: true or false as the
     * engine answers, null when it gives none, as where the attempt
     * exhausts the limits PHP sets by default, or takes many steps before.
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
     * and whatever way it would take past them, it never gets there. Half of
     * the steps PHP allows say so. Null when the engine cannot tell: the
     * budget is spent (unasked()), the pattern sets that mark itself, stands
     * between a delimiter the group holds with every other one in its body,
     * or no longer compiles. An item between "\Q" and "\E" has the group
     * between two quotes: "\Qab\E" is asked as "\Qa\E", the group, then
     * "\Qb\E".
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

        try {
            // The pattern is read here, and compiled anew for each question.
            $this->takes(0, 1, 2 * $this->weight->call(0), true);
        } catch (ModelLimitException) {
            return $this->unasked();
        }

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
        // On a text that differs by its end, or by a few pumps, the attempt
        // gets there within a few steps, or is given up on as before.
        $asked = implode(' ', [$offset, $item, $end, (int) $retried]);
        $isGivenUpBefore = str_starts_with($head, $this->givenUpBefore[$asked] ?? $head.'.');
        $match = $this->run($probed, $subject, $offset, \PREG_OFFSET_CAPTURE, $isGivenUpBefore ? self::FEW_STEPS : self::ATTEMPT_STEPS, true);
        if (null === $match) {
            return $this->unasked();
        }

        if (\PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError || (\PREG_RECURSION_LIMIT_ERROR === $match->pcreError && self::RECURSION_LIMIT === $this->weight->recursionLimit())) {
            $this->givenUpBefore[$asked] = $head;

            return false;
        }

        if ($isGivenUpBefore && null === $match->matched) {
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
     * What arrives() says once the budget is spent: nothing, except where
     * PHP gave up before an item of the pattern already. What costs so much
     * there stands before the others too, most often.
     */
    private function unasked(): ?bool
    {
        return [] === $this->givenUpBefore ? null : false;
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

        $steps = max(self::ATTEMPT_STEPS, min(self::BACKTRACK_LIMIT, \strlen($subject) ** 2));

        return null === $pinned ? null : $this->run($pinned, $subject, $offset, $flags, $steps);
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
     * default; null once the budget is spent. One question is asked once,
     * whether it is answered or not: several witnesses share the texts of a
     * few pumps.
     *
     * @param int-mask<0, \PREG_OFFSET_CAPTURE> $flags
     * @param int                               $steps     the most asked for: past fewer than half of what
     *                                                     PHP allows, there is no answer
     * @param bool                              $isArrival whether arrives() asks
     */
    private function run(string $pattern, string $subject, int $offset, int $flags, int $steps = self::BACKTRACK_LIMIT, bool $isArrival = false): ?PcreMatch
    {
        $match = $this->answers[$pattern][$flags][$offset][$subject] ?? null;
        if (null !== $match) {
            return $match;
        }

        // Most attempts end long before the limit PHP sets: where each step
        // may last too long to take as many, the attempt is asked for fewer,
        // and what it does past them is not known.
        $weight = $this->weight->on($subject);
        $most = max(self::FEW_STEPS, $weight->affordable($steps, \strlen($subject)));
        foreach (array_unique([...self::FIRST_STEPS, self::FEW_STEPS, $most]) as $limit) {
            try {
                $this->takes($limit, $weight->times(\strlen($subject)), $weight->call(\strlen($subject), 1, $limit), $isArrival);
            } catch (ModelLimitException) {
                return null;
            }

            $limits = new PcreLimits($limit, $this->weight->recursionLimit());
            CharacterTables::under($this->locale ?? CharacterTables::current(), function () use ($pattern, $subject, $offset, $flags, $limits, &$match): void {
                $match = $this->engine->match($pattern, $subject, $flags, $offset, $limits);
            });
            if (\PREG_BACKTRACK_LIMIT_ERROR !== $match?->pcreError) {
                break;
            }
        }

        if (null === $match || ($most < self::ATTEMPT_STEPS && \PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError)) {
            $match = new PcreMatch(null);
        }

        // A pattern may hold thousands of groups, and none but the whole
        // match is read.
        return $this->answers[$pattern][$flags][$offset][$subject] = new PcreMatch($match->matched, array_intersect_key($match->groups, [0 => true, 'MARK' => true]), $match->error, $match->pcreError);
    }

    /**
     * Takes what a question may last from the budget (Budget::engineRun()),
     * or from what is kept for arrives() where that one asks.
     *
     * @throws ModelLimitException
     */
    private function takes(int $limit, int $times, int $call, bool $isArrival): void
    {
        try {
            $this->budget->engineRun($limit, $times, $call);
        } catch (ModelLimitException $spent) {
            if (!$isArrival) {
                throw $spent;
            }

            $this->arrivals->engineRun($limit, $times, $call);
        }
    }
}
