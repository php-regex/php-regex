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
 * What a call does around the pattern it reads, for the lint to judge: the
 * mistake, when there is one, is in the call, and the pattern alone does
 * not show it.
 *
 * @internal
 */
final class CallFact
{
    use PropertySerialization;

    /**
     * A preg_quote() call that leaves $delimiter, the delimiter of the
     * pattern it stands in, as it is.
     */
    public const QUOTING = 'quoting';

    /**
     * @param string $kind      one of the constants above
     * @param string $delimiter the delimiter a quoted text may hold
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $delimiter = '',
    ) {}

    public static function quoting(string $delimiter): self
    {
        return new self(self::QUOTING, $delimiter);
    }
}
