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

/**
 * A rewrite of a pattern open to catastrophic backtracking, with what was
 * proven about it. Its attempts are proven linear, every one of them: a
 * rewrite the backtracking model cannot prove linear is no repair.
 */
final class RedosRepair
{
    /**
     * @internal built by RedosRepairer::repair()
     *
     * @param bool|null $sameSubjects whether it is proven to match the subjects the pattern matches, by the automata or as it writes the same $matches; null when neither can judge
     * @param bool|null $sameMatches  whether every call, preg_match_all() included, also writes the same $matches; null when the match solver cannot judge
     */
    public function __construct(
        public readonly string $pattern,
        public readonly ?bool $sameSubjects,
        public readonly ?bool $sameMatches,
    ) {}

    /**
     * Whether both proofs hold: the same subjects, and attempts proven
     * linear, as every repair's are.
     */
    public function isCertified(): bool
    {
        return true === $this->sameSubjects;
    }
}
