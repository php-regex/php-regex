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

use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * What one proof has read so far, which stands whichever way it ends: a
 * proof that meets a limit of the model leaves what it knew before it.
 *
 * @internal
 */
final class PartialProof
{
    /**
     * What the abstractions say of a witness the engine was not asked about.
     */
    private const UNASKED = 'witness not run on the engine';

    /**
     * What they say of one PHP could not be asked for enough steps on.
     */
    private const UNCONFIRMED = 'PHP not seen to give up on the witness';

    /**
     * The degree of the bound on the steps of one attempt, known once every
     * search was read.
     */
    public ?int $stepBound = null;

    /**
     * What found the ambiguities of the pattern's own search, once it was
     * searched.
     */
    public ?AmbiguityFinder $own = null;

    /**
     * What looks for a text the engine pays a verdict on; null where it
     * cannot be asked.
     */
    public ?PayingWitness $paying = null;

    /**
     * What refuses that the work of the lookarounds adds nothing to the
     * polynomial proven: a loop reads one again at each of its steps, or the
     * search for such a loop met a limit.
     */
    public ?ModelLimitException $reread = null;

    /**
     * Whether the witness stands as the model reads it, the engine not
     * asked what it costs: where no limit can be set, as with ini_set()
     * disabled.
     */
    public bool $unasked = false;

    /**
     * The verdict as the structure of the pattern alone gives it, where the
     * engine was not seen to pay for its text, nor to end on it: it could
     * not be asked for as many steps as would tell
     * (PayingWitness::isLeftOpen()).
     */
    public ?ProofResult $unconfirmed = null;

    public function __construct(private readonly Budget $budget) {}

    /**
     * What the verdict does not count, beside what the automaton
     * approximates, and whether the engine was not asked about it.
     *
     * @return list<string>
     */
    public function abstractions(): array
    {
        $abstractions = null === $this->reread?->abstraction ? [] : [$this->reread->abstraction];

        return [...$abstractions, ...($this->unasked ? [self::UNASKED] : []), ...(null === $this->unconfirmed ? [] : [self::UNCONFIRMED])];
    }

    /**
     * The result, its degree exact where the bound proven on the steps of
     * one attempt is of that degree too: no work left uncounted adds to it,
     * and nothing more is said of it.
     */
    public function settled(ProofResult $result): ProofResult
    {
        if (!$result->isLowerBound || null === $this->stepBound || null === $result->degree || $result->degree < $this->stepBound) {
            return $result;
        }

        $this->reread = null;

        return $result->exact();
    }

    /**
     * The automaton of the pattern's own search with the budget it shares,
     * for the search-cost proof.
     *
     * @return array{ItemAutomaton, Budget}|null
     */
    public function search(): ?array
    {
        return null === $this->own ? null : [$this->own->automaton, $this->budget];
    }

    /**
     * The polynomial that stands below the ambiguity the proof stopped at,
     * on a text the engine pays its cost on: the attempt costs that degree
     * or more. One through an atomic body the model reads every way of is
     * asked about too, where no other is there: the count of the steps is
     * the proof. Null when there is none, when the engine cannot be asked,
     * or when it was not seen to stop multiplying what an exponential one
     * costs: a polynomial would say less than is known.
     */
    public function lowerBound(): ?ProofResult
    {
        $own = $this->own;
        if (null === $this->paying || null === $own || $own->mayMultiply()) {
            return null;
        }

        $verdict = null;

        try {
            $this->budget->inPart(4, static function () use ($own, &$verdict): void {
                $verdict = $own->lowerBound() ?? $own->lowerBound(false);
            });
        } catch (ModelLimitException) {
            return null;
        }

        return null === $verdict ? null : $this->paying->of($verdict, $own, true);
    }
}
