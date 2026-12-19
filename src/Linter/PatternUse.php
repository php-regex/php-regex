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

namespace PHPRegex\Linter;

use PHPRegex\Linter\Extraction\PregFunctions;

/**
 * What the call holding a pattern does with it, as a lint rule may read
 * the pattern otherwise: "^<|>$" is a slip in a test, and strips both ends
 * in a replacement.
 *
 * - Match: preg_match(), preg_match_all(), preg_grep(), and the wrappers,
 *   assertions and constraints that test a subject
 * - Replace: preg_replace(), preg_replace_callback(),
 *   preg_replace_callback_array(), preg_filter(), and their wrappers
 * - Split: preg_split(), and its wrappers
 * - Unknown: a pattern read without a call, or by a function whose use the
 *   library does not know, one the configuration or a marker names
 */
enum PatternUse: string
{
    case Match = 'match';
    case Replace = 'replace';
    case Split = 'split';
    case Unknown = 'unknown';

    /**
     * The use of a call that runs the preg function given when it looks for
     * every match, null for one that stops at the first: a match.
     *
     * @internal read by the extraction
     */
    public static function ofLoop(?string $everyMatch): self
    {
        return match ($everyMatch) {
            'preg_replace', 'preg_replace_callback', 'preg_replace_callback_array', 'preg_filter' => self::Replace,
            'preg_split' => self::Split,
            'preg_match_all', PregFunctions::MATCH_LOOP, null => self::Match,
            default => self::Unknown,
        };
    }
}
