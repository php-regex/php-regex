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

namespace PHPRegex\Linter\Extraction;

use PHPRegex\Linter\Parallel\PropertySerialization;

/**
 * The texts a call replaces the matches of its patterns with: in each pair,
 * the patterns, then the texts, one of each going together, which ones the
 * run alone says.
 *
 * @internal
 */
final class ReplacementFact
{
    use PropertySerialization;

    /**
     * @param non-empty-list<array{non-empty-list<string>, non-empty-list<string>}> $pairs
     */
    public function __construct(public readonly array $pairs) {}
}
