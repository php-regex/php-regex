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

namespace PHPRegex\Explain\Highlighter;

/**
 * A run of bytes of the delimited pattern with one role. The opening and
 * the closing token of a group's parentheses, or of a class's brackets,
 * share a pair id; a group's tokens carry how many groups hold it.
 *
 * @internal SourceTokenizer builds the tokens the renderers write
 */
final class HighlightToken
{
    /**
     * @param int         $offset  where the run starts in the delimited pattern
     * @param int         $length  how many bytes it covers, at least one
     * @param int|null    $depth   for a group's tokens, how many groups hold it, 1 for the outermost
     * @param int|null    $pair    the id the opening and the closing token of one pair share
     * @param string|null $message for an error, why the pattern fails there
     */
    public function __construct(
        public readonly HighlightRole $role,
        public readonly int $offset,
        public readonly int $length,
        public readonly ?int $depth = null,
        public readonly ?int $pair = null,
        public readonly ?string $message = null,
    ) {}
}
