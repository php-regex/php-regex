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

namespace PHPRegex\Optimizer;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Parser\Exception\ExceptionInterface;

/**
 * The proof that a rewrite may replace its pattern, one verdict for the
 * optimizer and the lint: the $matches preg_match() writes on every subject,
 * or, where the match solver does not read a pattern or gives up, the same
 * normal form but for parts proven alone, each running alike wherever it
 * stands. The strings both match prove no $matches: /a(?!b)/ and /a/ match
 * the same strings whole, yet not the same text in "ab". A check that runs
 * out of its budget proves nothing.
 *
 * @internal
 */
final class RewriteCheck
{
    /**
     * The configurations the match check may explore: a few hundred settle
     * the rewrites of real patterns (an anchored alternation of some thirty
     * SQL statements takes some six hundred), and the huge ones stay
     * unproven. Each is kept as text, whose size the work below bounds: a
     * check that gives up has held some tens of megabytes at most.
     */
    private const MATCH_CHECK_STATES = 1_000;

    /**
     * The work of the match check in all: the threads it steps, with the
     * states they go through and the groups they carry, the length of what
     * it writes of them, and the states the bodies of the lookarounds go
     * through. A configuration of a list of
     * hundreds of words holds a thread per word, so a few hundred
     * configurations there cost seconds.
     */
    private const MATCH_CHECK_WORK = 200_000;

    /**
     * The pattern and the rewrite refused last: one made again without some
     * of its steps may come out the same.
     *
     * @var array{string, string}|null
     */
    private ?array $refused = null;

    public function __construct(private readonly LanguageSolver $solver) {}

    /**
     * @throws ExceptionInterface when the match solver cannot parse a side
     *
     * @return bool true when proven, false when disproven or unproven
     */
    public function verify(string $original, string $optimized): bool
    {
        if ([$original, $optimized] === $this->refused) {
            return false;
        }

        try {
            $verdict = $this->matchCheck($original, $optimized);
        } catch (ComplexityException) {
            // Outside what the match solver reads, or past its budget, and
            // not reading alike: the strings both match whole would prove no
            // $matches, a lookahead at the edge of the match or alternatives
            // taken in another order write other text.
            $verdict = null;
        }

        if ($verdict ?? $this->provenInPlace($original, $optimized)) {
            return true;
        }

        $this->refused = [$original, $optimized];

        return false;
    }

    /**
     * The match check alone, the first proof verify() asks for: whether the
     * rewrite writes the $matches the pattern writes, in every call.
     *
     * @throws ComplexityException when the match solver does not read a
     *                             side, or gives up on its configurations
     *                             or on the threads it may step
     * @throws ExceptionInterface  when the match solver cannot parse a side
     *
     * @return bool|null null when no run proves anything: a pattern the
     *                   match solver reads in none, as one that holds "\K"
     */
    public function matchCheck(string $original, string $optimized): ?bool
    {
        // A pattern goes to preg_match_all(), preg_replace(), preg_split()
        // and preg_match() from an offset as well: the rewrite must write
        // what the pattern writes in each. "^", "\b" and a lookbehind need
        // a search past the start of the subject, and an empty match the
        // retry those calls make after it. Two patterns that read alike
        // need no run at all.
        $runs = $this->solver->runsOfEveryCall($original, $optimized);
        if (null === $runs) {
            return null;
        }

        // The same strings are not enough: a rewrite must write the same
        // $matches, which /(a|ab)/ and /(ab|a)/ do not on "ab". The same
        // $matches on every subject is the same answer on every subject,
        // so the strings preg_match() accepts agree as well.
        foreach ($runs as $run) {
            if (!$this->solver->matchEquivalentIn($run, $original, $optimized, self::limits())->isEquivalent) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether each part the rewrite changed runs alike wherever it stands,
     * the rest of the pattern untouched: /x\K(?:_|%)/ into /x\K[_%]/, where
     * the "\K" keeps the match check out.
     */
    private function provenInPlace(string $original, string $optimized): bool
    {
        try {
            return $this->solver->rewritesAlikeInPlace($original, $optimized, self::limits());
        } catch (ComplexityException) {
            return false;
        }
    }

    private static function limits(): SolverOptions
    {
        return new SolverOptions(maxDfaStates: self::MATCH_CHECK_STATES, maxTransitionsProcessed: self::MATCH_CHECK_WORK);
    }
}
