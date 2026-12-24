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
     * A text, $replacement, given for the matches of one of $patterns.
     */
    public const REPLACEMENT = 'replacement';

    /**
     * @param string       $kind        one of the constants above
     * @param string       $delimiter   the delimiter a quoted text may hold
     * @param list<string> $patterns    the patterns the call may read
     * @param string       $replacement what replaces the matches
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $delimiter = '',
        public readonly array $patterns = [],
        public readonly string $replacement = '',
    ) {}

    public static function quoting(string $delimiter): self
    {
        return new self(self::QUOTING, $delimiter);
    }

    /**
     * @param non-empty-list<string> $patterns
     */
    public static function replacement(array $patterns, string $replacement): self
    {
        return new self(self::REPLACEMENT, patterns: $patterns, replacement: $replacement);
    }
}
