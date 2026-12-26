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
 * A preg_quote() call that leaves $delimiter, the delimiter of the pattern
 * it stands in, as it is.
 *
 * @internal
 */
final class QuotedTextFact
{
    use PropertySerialization;

    public function __construct(public readonly string $delimiter) {}
}
