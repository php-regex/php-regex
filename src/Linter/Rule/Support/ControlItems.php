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
        if ($node instanceof PcreVerbNode || $node instanceof CalloutNode || $node instanceof KeepNode) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::heldBy($child)) {
                return true;
            }
        }

        return false;
    }
}
