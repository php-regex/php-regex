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
 * - Test: preg_match() whose answer alone is read, as a yes or a no:
 *   "if (preg_match($pattern, $subject))", which takes no groups
 * - Match: any other preg_match(), preg_match_all(), preg_grep(), and the
 *   wrappers, assertions and constraints that test a subject
 * - Replace: preg_replace(), preg_replace_callback(),
 *   preg_replace_callback_array(), preg_filter(), and their wrappers
 * - Split: preg_split(), and its wrappers
 * - Unknown: a pattern read without a call, or by a function whose use the
 *   library does not know, one the configuration or a marker names
 */
enum PatternUse: string
{
    case Test = 'test';
    case Match = 'match';
    case Replace = 'replace';
    case Split = 'split';
    case Unknown = 'unknown';

    /**
     * The use of a pattern two calls read, which the lint reads once: the
     * one a rule reads most of, a call of unknown use first, then a test, a
     * match, a replacement and a split. "^<|>$" one call tests a subject
     * with is a slip there, whatever the other does with it.
     *
     * @internal read by the extraction
     */
    public function with(self $other): self
    {
        $rank = [self::Unknown->value => 4, self::Test->value => 3, self::Match->value => 2, self::Replace->value => 1, self::Split->value => 0];

        return $rank[$other->value] > $rank[$this->value] ? $other : $this;
    }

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
            'preg_match_all', PregFunctions::MATCH_LOOP, PregFunctions::OFFSET_CALL, PregFunctions::OFFSET_LOOP, null => self::Match,
            default => self::Unknown,
        };
    }
}
