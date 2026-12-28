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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\SubroutineNode;

/**
 * The items that act on the match or on the assertion around them, and match
 * no character: a verb, a callout and "\K".
 *
 * @internal
 */
final class ControlItems
{
    private function __construct() {}

    /**
     * Whether the node is such an item, or holds one at any depth.
     */
    public static function heldBy(NodeInterface $node): bool
    {
        if (self::acts($node)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::heldBy($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes of the pattern that are such an item or hold one, and, where
     * the pattern holds one, those that are a call or hold one: the group it
     * runs may hold the item. Every node is answered at once, as a rule asks
     * at each of the lookarounds nested in one another.
     *
     * @return \WeakMap<NodeInterface, true>
     */
    public static function holders(NodeInterface $pattern): \WeakMap
    {
        /** @var \WeakMap<NodeInterface, true> $holders */
        $holders = new \WeakMap();
        if (!self::heldBy($pattern)) {
            return $holders;
        }

        $nodes = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            $nodes[] = $node;
            array_push($pending, ...$node->getChildren());
        }

        // Those a node holds are answered before it.
        foreach (array_reverse($nodes) as $node) {
            $holds = $node instanceof SubroutineNode || self::acts($node);
            foreach ($node->getChildren() as $child) {
                $holds = $holds || isset($holders[$child]);
            }
            if ($holds) {
                $holders[$node] = true;
            }
        }

        return $holders;
    }

    private static function acts(NodeInterface $node): bool
    {
        return $node instanceof PcreVerbNode || $node instanceof CalloutNode || $node instanceof KeepNode;
    }
}
