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

namespace PHPRegex\Parser\Printer;

/**
 * What formatting or compacting a pattern gave.
 */
final class FormatResult
{
    /**
     * @internal built by PatternFormatter
     */
    public function __construct(
        /**
         * The pattern, delimiters and flags included: laid out, compacted,
         * or the input as it was written.
         */
        public readonly string $pattern,
        private readonly bool $changed,
        /**
         * Why the input was given back as it was, when it was refused.
         */
        public readonly ?FormatRefusal $refusal = null,
    ) {}

    /**
     * Whether the pattern differs from the input.
     */
    public function isChanged(): bool
    {
        return $this->changed;
    }
}
