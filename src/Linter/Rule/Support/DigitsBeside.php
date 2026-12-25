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

use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SequenceNode;

/**
 * Whether the pattern may read a digit or a dot right before a node or
 * right after it, as beside the class of "8\.[0-24]" and of
 * "1[0-59]\d{8}". Each side is read outwards, through the parts that may
 * read nothing, up to the first one that reads a character or to an anchor.
 *
 * No flag changes what a digit or a dot is: a sequence is read once for all
 * its items, whatever the flags in effect.
 *
 * @internal
 */
final class DigitsBeside
{
    /**
     * Whether one may be read before each node, and after it.
     *
     * @var \WeakMap<NodeInterface, array{bool, bool}>
     */
    private \WeakMap $beside;

    private readonly ByteCharSet $digits;

    public function __construct(private readonly LintContext $context)
    {
        $this->beside = new \WeakMap();
        $this->digits = ByteCharSet::fromRange(0x30, 0x39)->union(ByteCharSet::fromChar('.'));
    }

    /**
     * Whether one may be read beside the node the traversal stands on.
     */
    public function mayBeRead(NodeInterface $node): bool
    {
        $parent = null;
        foreach ([...$this->context->parents(), $node] as $part) {
            if (null === $parent) {
                $this->beside[$part] ??= [false, false];
            } elseif (!isset($this->beside[$part])) {
                $this->readBesideTheChildOf($parent, $part);
            }

            $parent = $part;
        }

        return \in_array(true, $this->beside[$node], true);
    }

    private function readBesideTheChildOf(NodeInterface $parent, NodeInterface $child): void
    {
        [$before, $after] = $this->beside[$parent];
        if ($parent instanceof SequenceNode) {
            $this->readBesideTheItemsOf($parent, $before, $after);

            return;
        }

        // Each round of a loop stands beside the next one.
        if ($parent instanceof QuantifierNode && 1 !== QuantifierMath::parseRange($parent)[1]) {
            $before = $before || $this->mayHold($this->context->lastChars($child));
            $after = $after || $this->mayHold($this->context->firstChars($child));
        }

        // What follows the body of a lookahead is read again from its
        // start, and what stands before that of a lookbehind is not known.
        if ($parent instanceof GroupNode) {
            $before = $before || \in_array($parent->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
            $after = $after || \in_array($parent->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative], true);
        }

        $this->beside[$child] = [$before, $after];
    }

    private function readBesideTheItemsOf(SequenceNode $sequence, bool $before, bool $after): void
    {
        $beforeEach = [];
        foreach ($sequence->children as $index => $item) {
            $beforeEach[$index] = $before;
            $before = !self::isAnchor($item, ['^', 'A'])
                && ($this->mayHold($this->context->lastChars(self::bodyOf($item, GroupType::LookbehindPositive))) || ($before && NodePredicates::canBeEmpty($item)));
        }

        foreach (array_reverse($sequence->children, true) as $index => $item) {
            $this->beside[$item] = [$beforeEach[$index], $after];
            $after = !self::isAnchor($item, ['$', 'z', 'Z'])
                && ($this->mayHold($this->context->firstChars(self::bodyOf($item, GroupType::LookaheadPositive))) || ($after && NodePredicates::canBeEmpty($item)));
        }
    }

    /**
     * A lookaround that holds reads the characters beside it.
     */
    private static function bodyOf(NodeInterface $item, GroupType $lookaround): NodeInterface
    {
        return $item instanceof GroupNode && $lookaround === $item->type ? $item->child : $item;
    }

    /**
     * @param list<string> $anchors
     */
    private static function isAnchor(NodeInterface $item, array $anchors): bool
    {
        return ($item instanceof AnchorNode || $item instanceof AssertionNode) && \in_array($item->value, $anchors, true);
    }

    private function mayHold(ByteCharSet $read): bool
    {
        return $read->isUnknown() || $read->intersects($this->digits);
    }
}
