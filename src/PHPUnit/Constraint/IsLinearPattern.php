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

namespace PHPRegex\PHPUnit\Constraint;

use PHPRegex\PHPUnit\PatternLab;
use PHPUnit\Framework\Constraint\Constraint;

/**
 * Whether the pattern is proven to match in linear time, the name staying
 * honest: the constraint passes only when one match attempt is proven
 * linear and the unanchored search was read and carries no quadratic-cost
 * witness. For every match, it also asks that of the search of the
 * functions that look for every match, preg_match_all(), preg_replace()
 * and preg_split() among them, which retry after an empty match and start
 * again where each match ends.
 *
 * The failure's first line carries the verdict's stable prefix, so a
 * quarantine can tell a held witness from an unproven verdict apart:
 * "proven unsafe:" for an unsafe attempt or a quadratic search,
 * "could not analyze:" for a budget, a model or a parse refusal, or a
 * search the analysis did not read.
 */
final class IsLinearPattern extends Constraint
{
    private ?string $failure = null;

    /**
     * @param bool $everyMatch whether the pattern must be linear for the functions that look for every match too
     */
    public function __construct(private readonly bool $everyMatch = false) {}

    /**
     * Returns a string representation of the constraint.
     */
    public function toString(): string
    {
        return $this->everyMatch ? 'is proven to find every match in linear time' : 'is proven to match in linear time';
    }

    /**
     * The verdict the last evaluation reached, in the assertion's own words
     * and led by its stable prefix, or null before any evaluation and for a
     * pattern proven linear: the trait door words its failure from it, so
     * the pattern is analysed once.
     *
     * @internal read by RegexAssertions
     */
    public function verdict(): ?string
    {
        return $this->failure;
    }

    protected function matches(mixed $other): bool
    {
        if (!\is_string($other)) {
            $this->failure = sprintf('the pattern must be a string, %s given', get_debug_type($other));

            return false;
        }

        $this->failure = PatternLab::linearFailure($other, $this->everyMatch);

        return null === $this->failure;
    }

    /**
     * The beginning of the failure message: the pattern and the constraint.
     */
    protected function failureDescription(mixed $other): string
    {
        return sprintf('%s %s', PatternLab::export($other), $this->toString());
    }

    /**
     * The verdict in the assertion's own words, its stable prefix leading.
     */
    protected function additionalFailureDescription(mixed $other): string
    {
        return $this->failure ?? '';
    }
}
