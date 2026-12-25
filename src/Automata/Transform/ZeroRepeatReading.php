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
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;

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
 * (pcre2_compile.c, 10.39 to 10.50). Given two alternatives or more, it
 * lands on the second and reads it as the item the pattern opens with. A
 * condition, "(?(1)x|y){0}", is a group of two alternatives there: every
 * condition compiles to one, the version one too.
 * In that second alternative "^", "\A", "\G" or a positive lookahead, or a dot repeated from
 * zero without bound (".*", ".*?", ".*+", "\N*", "\p{Any}*", "\C*" without "u",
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

    /**
     * The repeat read for each tree, false where there is none: the lint
     * asks it of every zero repeat. The repeat is held weakly: it may be the
     * tree itself, which a WeakMap value would keep.
     *
     * @var \WeakMap<NodeInterface, \WeakReference<QuantifierNode>|false>|null
     */
    private static ?\WeakMap $repeatMovingTheStart = null;

    private function __construct() {}

    /**
     * The repeat from zero without bound of a dot an alternative after the
     * first, of an alternation under the body of a group repeated no time,
     * holds, or null: wider than the reading above, any later alternative
     * of any alternation, the repeat anywhere in it, a class that leaves out
     * no byte but the newlines counting as a dot, "[\s\S]" before 10.45 and
     * "[^\n]" too. The anchors, assertions and lookarounds such a body holds,
     * a dot under "(*CRLF)" among them, are refused on their own, wherever
     * they stand, and so is a condition, whose branches are not read here.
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

    /**
     * Whether the tree holds a group repeated no time an alternative after
     * the first of which holds a repeat from zero without bound, an anchor,
     * an assertion or a positive lookahead, anywhere in it, or a condition
     * repeated no time whose second branch does: wider than the reading
     * above, as the solvers are. Removing that group, or an item before it
     * that PCRE2 reads first, then changes where a match may start:
     * "/(?:a|b){0}(?:x|^){0}a/" finds "a" in "ba", "/(?:x|^){0}a/" nothing,
     * and neither does "/(?(R)x|^){0}a/".
     */
    public static function movesTheStart(NodeInterface $tree): bool
    {
        return null !== self::repeatMovingTheStart($tree);
    }

    /**
     * The group or the condition repeated no time, as its quantifier, a
     * branch after the first of which holds what movesTheStart() looks for,
     * or null.
     */
    public static function repeatMovingTheStart(NodeInterface $tree): ?QuantifierNode
    {
        self::$repeatMovingTheStart ??= new \WeakMap();
        if (!isset(self::$repeatMovingTheStart[$tree])) {
            $read = self::readRepeatMovingTheStart($tree);
            self::$repeatMovingTheStart[$tree] = null === $read ? false : \WeakReference::create($read);
        }

        $kept = self::$repeatMovingTheStart[$tree];

        return false === $kept ? null : $kept->get();
    }

    private static function readRepeatMovingTheStart(NodeInterface $tree): ?QuantifierNode
    {
        $pending = [[$tree, null, null]];
        while ([] !== $pending) {
            [$node, $zero, $later] = array_pop($pending);
            if (null !== $later && self::mayMoveTheStart($node)) {
                return $later;
            }

            if ($node instanceof QuantifierNode && 0 === $node->bounds?->max) {
                $zero = $node;
            }

            foreach ($node->getChildren() as $index => $child) {
                $isLater = ($node instanceof AlternationNode && $index > 0) || ($node instanceof ConditionalNode && $child === $node->no);
                $pending[] = [$child, $zero, $later ?? ($isLater ? $zero : null)];
            }
        }

        return null;
    }

    private static function mayMoveTheStart(NodeInterface $node): bool
    {
        if ($node instanceof QuantifierNode) {
            return 0 === $node->bounds?->min && null === $node->bounds->max;
        }

        return $node instanceof AnchorNode || $node instanceof AssertionNode
            || ($node instanceof GroupNode && GroupType::LookaheadPositive === $node->type);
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
