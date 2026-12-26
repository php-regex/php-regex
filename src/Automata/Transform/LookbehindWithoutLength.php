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

use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;

/**
 * A lookbehind an old PCRE2 compiles without having measured it: it moves
 * back by nothing, and its body starts where the lookbehind stands.
 *
 * Before 10.34 a lookahead met while a lookbehind is measured is skipped
 * whole, with the lookbehinds in it: "/(?<=(?=(?<=b)a)a)c/" finds nothing in
 * "bac". On 10.34 the measure takes a DEFINE group that opens on a group for
 * closed one level early, and stops there: "/(?(DEFINE)(?<n>a))(?<=b)c/"
 * finds nothing in "bc". Any lookbehind after a DEFINE group is taken for one
 * of those. 10.35 measures them all.
 *
 * @internal
 */
final class LookbehindWithoutLength
{
    public const MESSAGE = 'Before PCRE2 10.35 a lookbehind may be compiled with no length, and reads from where it stands: before 10.34 one inside a lookahead of another, "/(?<=(?=(?<=b)a)a)c/" finding nothing in "bac", on 10.34 one after a DEFINE group, "/(?(DEFINE)(?<n>a))(?<=b)c/" finding nothing in "bc", which the solvers do not read.';

    /**
     * The first lookbehind of the pattern the PCRE2 judged may give no
     * length, or null.
     */
    public static function in(RegexNode $regex, PcreTarget $target): ?GroupNode
    {
        if ($target->supports(PcreFeature::DefineSkippedInLookbehind)) {
            return null;
        }

        return $target->supports(PcreFeature::LookbehindInLookaheadMeasured) ? self::afterADefine($regex->pattern) : self::inALookaheadOfALookbehind($regex->pattern);
    }

    private static function afterADefine(NodeInterface $pattern): ?GroupNode
    {
        $defines = false;
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            $defines = $defines || $node instanceof DefineNode;
            if ($defines && self::looksBehind($node)) {
                return $node;
            }

            array_push($pending, ...array_reverse($node->getChildren()));
        }

        return null;
    }

    private static function inALookaheadOfALookbehind(NodeInterface $pattern): ?GroupNode
    {
        // What each node stands in: a lookbehind, then a lookahead of one.
        $pending = [[$pattern, false, false]];
        while (null !== $next = array_pop($pending)) {
            [$node, $behind, $aheadOfOne] = $next;
            if (self::looksBehind($node)) {
                if ($aheadOfOne) {
                    return $node;
                }

                $behind = true;
            }

            $aheadOfOne = $aheadOfOne || ($behind && $node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative], true));
            foreach (array_reverse($node->getChildren()) as $child) {
                $pending[] = [$child, $behind, $aheadOfOne];
            }
        }

        return null;
    }

    /**
     * @phpstan-assert-if-true GroupNode $node
     */
    private static function looksBehind(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }
}
