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
 * The text a call replaces the matches of one of $patterns with, which one
 * the run alone says.
 *
 * @internal
 */
final class ReplacementFact
{
    use PropertySerialization;

    /**
     * @param non-empty-list<string> $patterns
     */
    public function __construct(public readonly array $patterns, public readonly string $replacement) {}
}
