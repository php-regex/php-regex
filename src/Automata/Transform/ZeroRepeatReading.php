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

namespace PHPRegex\Automata\Transform;

use PHPRegex\Parser\Hir\AlternationHir;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\RepetitionHir;

/**
 * How PCRE2 reads a group repeated no time to choose where it tries a match.
 *
 * PCRE2 writes "(...){0}" as the group behind OP_SKIPZERO, which the
 * matcher steps over whole. To tell whether every match starts at the
 * start of the subject (is_anchored()), at the start of a line
 * (is_startline()), or on a character a lookahead asserts
 * (find_firstassertedcu()), the compiler reads the item each alternative
 * of the pattern opens with, and first_significant_code() passes the
 * group over with "code += 2 + GET(code, 2) + LINK_SIZE": past the end of
 * its first alternative, past the whole group only when it has no other
 * (pcre2_compile.c, 10.39 to 10.49). Given two alternatives or more, it
 * lands on the second and reads it as the item the pattern opens with.
 * There "^", "\A", "\G" or a lookahead, or a dot repeated from zero
 * without bound (".*", ".*?", ".*+", "\N*", "\p{Any}*", "\C*" without "u",
 * and from 10.45 a class of every character, "[\s\S]*"), moves where a
 * match may start: "/(?:x|.*){0}a/" finds nothing in "ba", where "/a/"
 * finds "a", with the JIT and without, under "s" with "(*NO_START_OPT)"
 * too. An item passed over before that second alternative, or before the
 * group, a comment, an option setting, a callout, "(*MARK:m)", a DEFINE
 * group or a group of one alternative repeated no time, does not stop it.
 *
 * @internal
 */
final class ZeroRepeatReading
{
    /**
     * The characters a dot leaves out under some newline convention, the
     * line feed of the default one first.
     */
    private const NEWLINES = [0x0A, 0x0D, 0x0B, 0x0C, 0x85, 0x00];

    private function __construct() {}

    /**
     * The repeat from zero without bound of a dot an alternative after the
     * first, of an alternation under the body of a group repeated no time,
     * holds, or null: wider than the reading above, any later alternative
     * of any alternation, the repeat anywhere in it, a class that leaves out
     * no byte but the newlines counting as a dot, "[\s\S]" before 10.45 and
     * "[^\n]" too. The anchors, assertions and lookarounds such a body holds,
     * a dot under "(*CRLF)" among them, are refused on their own, wherever
     * they stand.
     */
    public static function laterAlternativeDotRepeat(Hir $body): ?RepetitionHir
    {
        $pending = [[$body, false]];
        while ([] !== $pending) {
            [$node, $later] = array_pop($pending);
            if ($later && $node instanceof RepetitionHir && 0 === $node->min && null === $node->max && self::isDot($node->body)) {
                return $node;
            }

            foreach ($node->children() as $index => $child) {
                $pending[] = [$child, $later || ($node instanceof AlternationHir && $index > 0)];
            }
        }

        return null;
    }

    private static function isDot(Hir $hir): bool
    {
        if (!$hir instanceof ClassHir) {
            return false;
        }

        $left = CharSet::range(0, 0xFF)->subtract($hir->set);
        foreach (self::NEWLINES as $newline) {
            $left = $left->subtract(CharSet::single($newline));
        }

        return $left->isEmpty();
    }
}
