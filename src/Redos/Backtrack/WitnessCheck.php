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
use PHPRegex\Parser\Engine\PcreMatch;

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
 * the interpreter whatever the JIT setting.
 *
 * @internal
 */
final class WitnessCheck
{
    private const NO_START_OPT = '(*NO_START_OPT)';

    private const NOTEMPTY_AT_START = '(*NOTEMPTY_ATSTART)';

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
     * @param string|null $locale the LC_CTYPE locale the pattern runs under; the one PHP
     *                            compiles under now when null
     */
    public function __construct(
        string $pattern,
        private readonly PcreEngine $engine = new PcreEngine(),
        private readonly ?string $locale = null,
    ) {
        $prepared = $this->engine->prepare($pattern);
        $this->pinned = NoJit::VERB === substr($prepared, 1, \strlen(NoJit::VERB))
            ? substr_replace($prepared, NoJit::VERB.self::NO_START_OPT, 1, \strlen(NoJit::VERB)).'A'
            : null;
        $this->retried = null === $this->pinned ? null : substr_replace($this->pinned, self::NOTEMPTY_AT_START, 1, 0);
    }

    /**
     * Whether the attempt at the offset matches: true or false as the
     * engine answers, null when it gives none.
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
     * there, whatever way it took.
     *
     * @param bool $retried whether the attempt is the retry after an empty match
     */
    public function reaches(string $subject, int $offset, int $end, bool $retried): bool
    {
        $whole = $this->attempt($subject, $offset, $retried, \PREG_OFFSET_CAPTURE)?->groups[0] ?? null;

        return \is_array($whole) && $whole[1] + \strlen((string) $whole[0]) >= $end;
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
        if (null === $pinned) {
            return null;
        }

        $match = null;
        CharacterTables::under($this->locale ?? CharacterTables::current(), function () use ($pinned, $subject, $offset, $flags, &$match): void {
            $match = $this->engine->match($pinned, $subject, $flags, $offset);
        });

        return $match;
    }
}
