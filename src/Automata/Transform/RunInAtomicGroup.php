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

use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;

/**
 * Where the JIT of PCRE2 10.35 to 10.42 misreads a run in an atomic group.
 * A run is one character repeated without an upper bound, "b*", "b++" or
 * "b{2,}". That JIT takes a run that failed from one start of the match to
 * fail from the next one too, though the group gave nothing back and never
 * tried its other branches: it goes on through one of them, and
 * "/(?>b+|)b/" finds "b" in "bb", where its interpreter and the JIT of 10.44
 * find nothing. Or it misses a match: "/(?>b+?)c/" finds nothing in "bbc".
 *
 * Checked, the JIT against the interpreter, on 10.39, 10.40, 10.42 and 10.44
 * over patterns drawn by the hundred thousand, the examples on 10.35 too.
 * Read right are
 *
 *  - a repeat with an upper bound, and one written as a group: the brackets
 *    decide, "/(?>(?:b)+|)b/" finding nothing;
 *  - a run in a group repeated possessively that may be skipped, or by "++";
 *    "{1}+", "{1,2}+" and "{2,}+" read as an atomic group does;
 *  - the runs of a group nothing takes a character before, whose last
 *    branch, the only one with a run, is made of characters and possessive
 *    runs up to its last run: "(?>|b*+a.+)" (see goesOneWay()).
 *
 * Any other run counts as misread, though many are not. A run only a call
 * reaches is not looked for: a pattern whose calls run a repeat is read as
 * no other (see AutoPossession::repeatingPartsACallRuns()).
 *
 * @internal
 */
final class RunInAtomicGroup
{
    public const MESSAGE = 'Before PCRE2 10.44 the JIT may go on through a branch an atomic group never tried, or miss a match, where a character repeated without an upper bound stands in the group, or in one repeated possessively at least once: "/(?>b+|)b/" finds "b" in "bb", which the solvers do not read.';

    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * The first atomic group that holds a run that JIT may misread, or null.
     *
     * @param string $flags       the flags of the pattern
     * @param bool   $groupsTaken whether a run may be written as a group, "(?:b)+", as if each such group were taken out
     * @param bool   $spliced     whether the pattern may stand after other text, spliced into a larger one
     */
    public static function misread(NodeInterface $pattern, string $flags, bool $groupsTaken = false, bool $spliced = false): ?NodeInterface
    {
        $holdsARun = false;
        // "U" makes each run lazy.
        $lazy = str_contains($flags, 'U');
        foreach (self::nodes($pattern) as $node) {
            $holdsARun = $holdsARun || self::isRun($node, $groupsTaken);
            $lazy = $lazy || ($node instanceof GroupNode && GroupType::InlineFlags === $node->type && str_contains((string) $node->flags, 'U'));
        }

        if (!$holdsARun) {
            return null;
        }

        // Each node with the outermost atomic group around it, and whether
        // something before it may take a character.
        /** @var list<array{NodeInterface, NodeInterface|null, bool}> $pending */
        $pending = [[$pattern, null, $spliced]];
        while (null !== $next = array_pop($pending)) {
            [$node, $atomic, $after] = $next;
            if (null !== $atomic && self::isRun($node, $groupsTaken)) {
                return $atomic;
            }

            if ($node instanceof GroupNode && \in_array($node->type, self::LOOKAROUNDS, true)) {
                // The group around a lookaround takes nothing in it, and its
                // runs are read right.
                $atomic = null;
            } elseif (null === $atomic && self::isAtomic($node)) {
                if (!$after && !$lazy && self::goesOneWay($node, $groupsTaken)) {
                    continue;
                }
                $atomic = $node;
            }

            $after = $after || ($node instanceof QuantifierNode && 1 !== $node->bounds?->max);
            $children = [];
            foreach ($node->getChildren() as $child) {
                $children[] = [$child, $atomic, $after];
                $after = $after || ($node instanceof SequenceNode && self::mayTakeACharacter($child));
            }
            array_push($pending, ...array_reverse($children));
        }

        return null;
    }

    /**
     * Whether the last branch of the group, the only one with a run, goes
     * one fixed way up to its last run, through characters and possessive
     * runs, and holds characters alone after it: where nothing takes a
     * character before the group, that JIT reads its runs right.
     */
    public static function goesOneWay(NodeInterface $atomic, bool $groupsTaken): bool
    {
        $group = $atomic instanceof QuantifierNode ? $atomic->node : $atomic;
        if (!$group instanceof GroupNode) {
            return false;
        }

        $branches = $group->child instanceof AlternationNode ? $group->child->alternatives : [$group->child];
        $last = array_pop($branches);
        foreach ($branches as $branch) {
            foreach (self::nodes($branch) as $node) {
                if (self::isRun($node, $groupsTaken)) {
                    return false;
                }
            }
        }

        $keptAll = true;
        foreach ($last instanceof SequenceNode ? $last->children : [$last] as $item) {
            if (null === $item || self::isOneCharacter($item)) {
                continue;
            }

            // A run written as a group goes the same way.
            if (!$keptAll || !$item instanceof QuantifierNode || !self::isRun($item, true) || QuantifierType::Lazy === $item->type
                || ($item->bounds->min ?? 0) > 1 || !self::isOneCharacter(self::repeated($item, true))) {
                return false;
            }

            $keptAll = QuantifierType::Possessive === $item->type;
        }

        return true;
    }

    /**
     * Whether that JIT reads the node as an atomic group: one, or a group
     * repeated possessively that it runs at least once, but by "++", which
     * it runs as a loop.
     */
    private static function isAtomic(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode) {
            return GroupType::Atomic === $node->type;
        }

        return $node instanceof QuantifierNode && QuantifierType::Possessive === $node->type
            && !$node->node instanceof BackrefNode && !AutoPossession::oneCharacter($node->node)
            && (null === $node->bounds || $node->bounds->min > 1 || (1 === $node->bounds->min && null !== $node->bounds->max));
    }

    /**
     * Whether the node is one character repeated without an upper bound: a
     * reference to a group counts as one.
     */
    private static function isRun(NodeInterface $node, bool $groupsTaken): bool
    {
        if (!$node instanceof QuantifierNode || null !== $node->bounds?->max) {
            return false;
        }

        $repeated = self::repeated($node, $groupsTaken);

        return $repeated instanceof BackrefNode || AutoPossession::oneCharacter($repeated);
    }

    /**
     * What the quantifier repeats, each non-capturing group around it taken
     * out where asked.
     */
    private static function repeated(QuantifierNode $node, bool $groupsTaken): NodeInterface
    {
        $repeated = $node->node;
        while ($groupsTaken && $repeated instanceof GroupNode && GroupType::NonCapturing === $repeated->type) {
            $repeated = $repeated->child;
        }

        return $repeated;
    }

    /**
     * "\R" and "\X" take more than one character, and choose how many.
     */
    private static function isOneCharacter(NodeInterface $node): bool
    {
        return AutoPossession::oneCharacter($node) && !($node instanceof CharTypeNode && \in_array($node->value, ['R', 'X'], true));
    }

    private static function mayTakeACharacter(NodeInterface $node): bool
    {
        return !$node instanceof AnchorNode && !$node instanceof AssertionNode && !$node instanceof KeepNode && !$node instanceof CommentNode
            && !($node instanceof GroupNode && \in_array($node->type, self::LOOKAROUNDS, true));
    }

    /**
     * @return iterable<NodeInterface>
     */
    private static function nodes(NodeInterface $pattern): iterable
    {
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            yield $node;
            array_push($pending, ...$node->getChildren());
        }
    }
}
