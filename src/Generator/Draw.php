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

namespace PHPRegex\Generator;

/**
 * One text drawn from a pattern, which the engine was not asked about.
 *
 * @internal
 */
final class Draw
{
    /**
     * @param int         $start      where the match starts in the text, as it was drawn
     * @param string|null $bare       the text without the characters its word boundaries read, where some were put around
     *                                it; null where none was
     * @param int         $bareStart  where the match starts in that one
     * @param bool        $waysDiffer whether a draw of the sample, this one included, shared a length in a way the other
     *                                would not have
     */
    public function __construct(
        public readonly string $text,
        public readonly int $start,
        public readonly ?string $bare,
        public readonly int $bareStart,
        public readonly bool $waysDiffer,
    ) {}
}
