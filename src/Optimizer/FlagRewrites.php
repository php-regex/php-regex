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

namespace PHPRegex\Optimizer;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Text\Ascii;

/**
 * The flags of a pattern for Rewriter: the "s", the "m" and the "i" nothing
 * in the pattern reads, which it removes, and whether an inline flag stands
 * anywhere, which keeps the rewrites that read the outer flags only out of
 * the pattern, or in one node, for the rewrites that move what follows it.
 *
 * It reads the tree it is handed and keeps nothing between two calls.
 *
 * @internal
 */
final class FlagRewrites
{
    /**
     * The general categories of Unicode "i" leaves as they are, and PCRE2's
     * own properties: all but Lu, Ll and Lt.
     */
    private const CASE_FREE_PROPERTY = '/\A\^?(?:L|Lm|Lo|M[nce]?|N[dlo]?|P[cdfiose]?|S[mcko]?|Z[slp]?|C[cfosn]?|Any|Xan|Xps|Xsp|Xwd)\z/';

    /**
     * Removes useless flags from the flags string.
     *
     * @param bool $caseless whether an "i" goes too, where no character of the pattern has another case
     */
    public function removeUselessFlags(string $flags, NodeInterface $pattern, bool $caseless = false): string
    {
        // Remove 's' flag if there are no dots in the pattern
        if (str_contains($flags, 's') && !$this->patternContainsDots($pattern)) {
            $flags = str_replace('s', '', $flags);
        }

        // Remove 'm' flag if there are no ^ or $ anchors
        if (str_contains($flags, 'm') && !$this->patternContainsMultilineAnchors($pattern)) {
            $flags = str_replace('m', '', $flags);
        }

        if ($caseless && str_contains($flags, 'i') && self::readsNoCase($pattern)) {
            $flags = str_replace('i', '', $flags);
        }

        return $flags;
    }

    /**
     * Whether an inline flag stands anywhere under the node: one may turn
     * "U" on or off around a group, which swaps what "?" and "??" mean.
     */
    public function containsInlineFlags(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && null !== $node->flags) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if ($this->containsInlineFlags($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the node sets an option for what follows it in its group: a
     * "(?i)" in it, or in a sequence or an alternative of it.
     */
    public static function setsOption(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode) {
            return GroupType::InlineFlags === $node->type
                && ($node->child instanceof LiteralNode ? '' === $node->child->value : $node->child instanceof SequenceNode && [] === $node->child->children);
        }

        $parts = match (true) {
            $node instanceof SequenceNode => $node->children,
            $node instanceof AlternationNode => $node->alternatives,
            default => [],
        };

        foreach ($parts as $part) {
            if (self::setsOption($part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether "i" changes nothing the node matches: it holds no letter, no
     * character past ASCII, no class or property of one case and no
     * reference, which matches what was captured in either case. A pattern
     * that sets an option inside keeps its "i", and so does one that holds
     * anything not read here.
     */
    private static function readsNoCase(NodeInterface $node): bool
    {
        $alone = match (true) {
            $node instanceof LiteralNode => !$node->isRaw && 0 === LibraryPcre::match('/[A-Za-z\x80-\xFF]/', $node->value),
            $node instanceof CharLiteralNode => $node->codePoint < 0x80 && !Ascii::isAlpha(\chr($node->codePoint)),
            $node instanceof PosixClassNode => !\in_array(ltrim($node->class, '^'), ['upper', 'lower'], true),
            $node instanceof UnicodePropNode => 1 === LibraryPcre::match(self::CASE_FREE_PROPERTY, trim($node->prop, '{}')),
            $node instanceof RangeNode => self::holdsNoLetter($node),
            $node instanceof GroupNode => null === $node->flags && GroupType::InlineFlags !== $node->type && GroupType::ScanSubstring !== $node->type,
            default => $node instanceof CharTypeNode || $node instanceof DotNode || $node instanceof AnchorNode
                || $node instanceof AssertionNode || $node instanceof KeepNode || $node instanceof CommentNode
                || $node instanceof SequenceNode || $node instanceof AlternationNode || $node instanceof QuantifierNode
                || $node instanceof CharClassNode || $node instanceof DefineNode || $node instanceof SubroutineNode,
        };
        if (!$alone) {
            return false;
        }

        foreach ($node->getChildren() as $child) {
            if (!self::readsNoCase($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a range of characters goes from one to another of ASCII with
     * no letter between them.
     */
    private static function holdsNoLetter(RangeNode $range): bool
    {
        $ends = [];
        foreach ([$range->start, $range->end] as $end) {
            $ends[] = match (true) {
                $end instanceof CharLiteralNode => $end->codePoint,
                $end instanceof LiteralNode && 1 === \strlen($end->value) => \ord($end->value),
                default => 0x80,
            };
        }

        return $ends[1] < 0x80 && ($ends[1] < 0x41 || $ends[0] > 0x7A || ($ends[0] > 0x5A && $ends[1] < 0x61));
    }

    /**
     * Whether a dot stands anywhere in the pattern. Every node is walked
     * through its children, so a dot inside a DEFINE body, a script run or
     * any other container still reads the flag.
     */
    private function patternContainsDots(NodeInterface $node): bool
    {
        if ($node instanceof DotNode) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if ($this->patternContainsDots($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a ^ or $ anchor, the two that depend on multiline mode,
     * stands anywhere in the pattern.
     */
    private function patternContainsMultilineAnchors(NodeInterface $node): bool
    {
        if ($node instanceof AnchorNode) {
            return '^' === $node->value || '$' === $node->value;
        }

        foreach ($node->getChildren() as $child) {
            if ($this->patternContainsMultilineAnchors($child)) {
                return true;
            }
        }

        return false;
    }
}
