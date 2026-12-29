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
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;

/**
 * The repeats of a pattern for Rewriter: a run of the same item written as
 * a count, "aaaa" as "a{4}"; a quantifier written in its short form,
 * "{0,}" as "*"; a count of one or of zero removed; and what a quantifier
 * may repeat as written, one character, a group or a reference, where
 * anything else goes into a group.
 *
 * It shares the rewriter's RewriteState, and reads the items the rewriter
 * has already rewritten.
 *
 * @internal
 */
final class RepeatRewrites
{
    /**
     * The largest count PCRE takes in a quantifier.
     */
    private const MAX_COUNT = 65535;

    /**
     * How many bytes an item takes that is compared again with those beside
     * its group.
     */
    private const SHORT_ITEM = 64;

    /**
     * @param int  $minQuantifierCount how many repetitions of an item become a
     *                                 count, at least 2, as OptimizerOptions
     *                                 checks
     * @param bool $joinsRepeats       whether an item written before its own repeat goes into it, "\d\d*"
     *                                 being "\d+"
     */
    public function __construct(
        private readonly RewriteState $state,
        private readonly int $minQuantifierCount = 4,
        private readonly bool $joinsRepeats = false,
    ) {}

    /**
     * @param array<NodeInterface> $children
     *
     * @return list<NodeInterface>
     */
    public function compactSequence(array $children): array
    {
        if (empty($children)) {
            return [];
        }

        $compacted = [];
        // The items of the run counted so far, as written.
        $run = [];
        $currentNode = null;
        $currentCount = 0;
        $currentFromQuantifier = false;

        foreach ($children as $child) {
            $baseNode = $child;
            $count = 1;
            $fromQuantifier = false;

            if ($child instanceof QuantifierNode) {
                $baseNode = $child->node;
                $parsedCount = $this->parseQuantifierCount($child);
                // A variable quantifier is not merged, nor a possessive one,
                // which is atomic.
                if (null === $parsedCount || QuantifierType::Possessive === $child->type) {
                    $joined = $this->joined($currentNode, $currentCount, $currentFromQuantifier, $child);
                    if (null !== $joined) {
                        $this->state->changed(Rewriter::RUN_COUNTED);
                        array_push($compacted, ...$joined);
                        $run = [];
                        $currentNode = null;
                        $currentCount = 0;
                        $currentFromQuantifier = false;

                        continue;
                    }

                    $this->flushCompactedSequence($compacted, $run, $currentNode, $currentCount, $currentFromQuantifier);
                    $compacted[] = $child;

                    continue;
                }
                $count = $parsedCount;
                $fromQuantifier = true;
            }

            // Never compact nodes that can affect capture numbering or
            // backreferences, nor an assertion: "$$$$" counted is no shorter,
            // and PCRE refuses "${4}". What an item holds is read only where
            // it would be counted: a group in a group is not read again at
            // each level.
            $goesOn = null !== $currentNode && $this->areNodesEqual($currentNode, $baseNode);
            if (self::isZeroWidth($baseNode) || (($goesOn || $fromQuantifier) && $this->isCaptureSensitive($baseNode))) {
                $this->flushCompactedSequence($compacted, $run, $currentNode, $currentCount, $currentFromQuantifier);
                $compacted[] = $child;

                continue;
            }

            // A run counted past what PCRE takes goes on in a count of its
            // own: "\d\d{65535}" is no "\d{65536}", which PCRE refuses.
            if (!$goesOn || $currentCount + $count > self::MAX_COUNT) {
                $this->flushCompactedSequence($compacted, $run, $currentNode, $currentCount, $currentFromQuantifier);
                $run = [$child];
                $currentNode = $baseNode;
                $currentCount = $count;
                $currentFromQuantifier = $fromQuantifier;
            } else {
                $run[] = $child;
                $currentCount += $count;
                $currentFromQuantifier = $currentFromQuantifier || $fromQuantifier;
            }
        }

        $this->flushCompactedSequence($compacted, $run, $currentNode, $currentCount, $currentFromQuantifier);

        return $compacted;
    }

    /**
     * The items with each literal that repeats one character, as many
     * times as a count takes at least, written as that count: "aaaa" is
     * "a{4}".
     *
     * @param list<NodeInterface> $children
     *
     * @return list<NodeInterface>
     */
    public function countLiteralRuns(array $children): array
    {
        foreach ($children as $i => $child) {
            // \z, not $: "aaa\n" is no run of "a", though $ matches before its newline.
            if ($child instanceof LiteralNode && LibraryPcre::match('/^(.)\1+\z/s', $child->value, $matches)) {
                $char = $matches[1];
                $count = \strlen($child->value);
                // Only compact if count meets the configured minimum (avoids making output longer/less readable)
                if ($count >= $this->minQuantifierCount) {
                    $baseNode = new LiteralNode($char, $child->startPosition, $child->endPosition);
                    $children[$i] = new QuantifierNode($baseNode, '{'.$count.'}', QuantifierType::Greedy, $child->startPosition, $child->endPosition);
                    $this->state->changed(Rewriter::RUN_COUNTED);
                }
            }
        }

        return $children;
    }

    public function normalizeQuantifier(QuantifierNode $node): NodeInterface
    {
        $quantifier = $node->quantifier;

        $short = ['{0,}' => '*', '{1,}' => '+', '{0,1}' => '?'][$quantifier] ?? null;
        // "{3,3}" says its bound twice.
        $bounds = $node->bounds;
        if (null !== $bounds && $bounds->min > 0 && '{'.$bounds->min.','.$bounds->min.'}' === $quantifier) {
            $short = '{'.$bounds->min.'}';
        }

        if (null !== $short) {
            $this->state->changed(Rewriter::SHORT_QUANTIFIER);

            return new QuantifierNode($node->node, $short, $node->type, $node->startPosition, $node->endPosition);
        }

        if ($this->isRemovedRepeat($node)) {
            $this->state->changed(Rewriter::REPEAT_OF_ZERO);

            return new LiteralNode('', $node->startPosition, $node->endPosition);
        }

        return $node;
    }

    /**
     * Whether the quantifier says nothing: "X{1}". "X{1}+" is possessive, as
     * an atomic group is: it never gives back.
     */
    public function isCountOfOne(QuantifierNode $node): bool
    {
        return ('{1}' === $node->quantifier || '{1,1}' === $node->quantifier) && QuantifierType::Possessive !== $node->type;
    }

    /**
     * Whether the item is repeated zero times and goes with its quantifier.
     * A group still takes its number, and can still be called or referred
     * to. One holding an assertion still tells PCRE2 where a match may
     * start: "(?:x|(?=a)){0}\w" never matches "\tb", where "\w" does.
     */
    public function isRemovedRepeat(QuantifierNode $node): bool
    {
        return ('{0}' === $node->quantifier || '{0,0}' === $node->quantifier)
            && !$this->isCaptureSensitive($node->node) && !self::holdsAssertion($node->node);
    }

    /**
     * Whether the node matches exactly one character, so that a quantifier
     * written right after it repeats the same thing it repeated on the group.
     */
    public function isSingleCharacter(NodeInterface $node): bool
    {
        return match (true) {
            // Without UTF a character is a byte: "é" is two.
            $node instanceof LiteralNode => 1 === ($this->state->utf ? mb_strlen($node->value, 'UTF-8') : \strlen($node->value)),
            $node instanceof CharLiteralNode, $node instanceof CharTypeNode, $node instanceof DotNode,
            $node instanceof CharClassNode, $node instanceof UnicodePropNode => true,
            default => false,
        };
    }

    /**
     * The node as a quantifier may repeat it: one character, a group or a
     * reference stands as written, anything else goes into a group, as a
     * quantifier repeats the one item written before it. "ab" counted four
     * times is "(?:ab){4}", never "ab{4}", and nothing repeated twice is
     * "(?:){2}", never "{2}". A DEFINE group stands as written too: PCRE2
     * compiles "(?(DEFINE)a){7000}", and refuses "(?:(?(DEFINE)a)){7000}",
     * where it compiles the group once for each repeat, as too large.
     */
    public function repeatable(NodeInterface $node): NodeInterface
    {
        if ($this->isSingleCharacter($node)
            || $node instanceof GroupNode
            || $node instanceof DefineNode
            || $node instanceof ConditionalNode
            || $node instanceof BackrefNode
            || $node instanceof SubroutineNode
            || $node instanceof ControlCharNode
        ) {
            return $node;
        }

        return new GroupNode($node, GroupType::NonCapturing, null, null, $node->getStartPosition(), $node->getEndPosition());
    }

    public function isCaptureSensitive(NodeInterface $node): bool
    {
        // Never compact nodes that affect capture numbering, backreferences, or complex semantics
        if ($node instanceof GroupNode && \in_array($node->type, [
            GroupType::Capturing,
            GroupType::Named,
            GroupType::BranchReset,
        ], true)) {
            return true;
        }

        if ($node instanceof BackrefNode
            || $node instanceof SubroutineNode
            || $node instanceof ConditionalNode) {
            return true;
        }

        // Recurse into children
        $children = [];
        if ($node instanceof SequenceNode) {
            $children = $node->children;
        } elseif ($node instanceof AlternationNode) {
            $children = $node->alternatives;
        } elseif ($node instanceof GroupNode) {
            $children = [$node->child];
        } elseif ($node instanceof QuantifierNode) {
            $children = [$node->node];
        } elseif ($node instanceof CharClassNode) {
            $children = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        } elseif ($node instanceof DefineNode) {
            $children = [$node->content];
        } elseif ($node instanceof ScriptRunNode && null !== $node->content) {
            $children = [$node->content];
        }

        foreach ($children as $child) {
            if ($this->isCaptureSensitive($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many items written alike stand at the start of the list, or at its
     * end, that would be counted with one more beside them: 1 where nothing
     * counts the item. An item that is long to read is taken alone, for it
     * would be read again at each level of nesting.
     *
     * @param non-empty-list<NodeInterface> $items
     *
     * @return positive-int
     */
    public function runLength(array $items, bool $atTheEnd): int
    {
        $last = \count($items) - 1;
        $item = $items[$atTheEnd ? $last : 0];
        if ($item instanceof QuantifierNode || !self::isShort($item)) {
            return 1;
        }

        for ($length = 1; $length <= $last; $length++) {
            $next = $items[$atTheEnd ? $last - $length : $length];
            if (!self::isShort($next) || !$this->areNodesEqual($item, $next)) {
                break;
            }
            if (1 === $length && (self::isZeroWidth($item) || $this->isCaptureSensitive($item))) {
                break;
            }
        }

        return $length;
    }

    /**
     * The repeat with the items written before it counted in, "_____+"
     * being "_{5,}", after what is left of the literal they end, "foo*"
     * being "fo+": null where it repeats another item, or where that is no
     * shorter, as "aa?" is. A possessive repeat takes one more item where
     * the item matches one way alone, and has nothing to give back: "abc"
     * matches "(?:a|ab)(?:a|ab)*+c" and not "(?:a|ab)++c".
     *
     * @return list<NodeInterface>|null
     */
    private function joined(?NodeInterface $item, int $count, bool $counted, QuantifierNode $repeat): ?array
    {
        $bounds = $repeat->bounds;
        if (!$this->joinsRepeats || null === $item || null === $bounds) {
            return null;
        }

        // A group left its parentheses where nothing repeats it: "(?:ab)"
        // written before "(?:ab)*" is "ab" here.
        $repeated = $repeat->node;
        $held = $repeated instanceof GroupNode && GroupType::NonCapturing === $repeated->type && null === $repeated->flags ? $repeated->child : $repeated;
        $before = null;
        if (!$this->areNodesEqual($item, $repeated) && !$this->areNodesEqual($item, $held)) {
            if ($counted || 1 !== $count || !$item instanceof LiteralNode || $item->isRaw || !$held instanceof LiteralNode || $held->isRaw || '' === $held->value) {
                return null;
            }

            $start = $item->value;
            for ($count = 0; str_ends_with($start, $held->value); $count++) {
                $start = substr($start, 0, -\strlen($held->value));
            }
            if (0 === $count) {
                return null;
            }

            $end = \strlen($item->value) === $item->endPosition - $item->startPosition ? $item->startPosition + \strlen($start) : $item->endPosition;
            $before = '' === $start ? null : new LiteralNode($start, $item->startPosition, $end);
            $item = $held;
        }

        // Read last, for the item it would count alone: a group in a group
        // is not read again at each level.
        if ($this->isCaptureSensitive($repeated) || (QuantifierType::Possessive === $repeat->type && !self::matchesOneWay($repeated))) {
            return null;
        }

        $min = $bounds->min + $count;
        $max = null === $bounds->max ? null : $bounds->max + $count;
        if (max($min, $max) > self::MAX_COUNT) {
            return null;
        }

        $quantifier = match (true) {
            null === $max => 1 === $min ? '+' : '{'.$min.',}',
            $min === $max => '{'.$min.'}',
            default => '{'.$min.','.$max.'}',
        };
        $length = \strlen($this->state->written($item));
        $written = ($counted ? $length + \strlen('{'.$count.'}') : $length * $count) + \strlen($repeat->quantifier);
        if (\strlen($quantifier) >= $written) {
            return null;
        }

        $joined = new QuantifierNode($repeated, $quantifier, $repeat->type, null === $before ? $item->getStartPosition() : $before->endPosition, $repeat->endPosition);

        return null === $before ? [$joined] : [$before, $joined];
    }

    /**
     * Whether an item matches one way alone where it matches: a character,
     * a class of them, or several in a row.
     */
    private static function matchesOneWay(NodeInterface $item): bool
    {
        if ($item instanceof SequenceNode || ($item instanceof GroupNode && GroupType::NonCapturing === $item->type)) {
            foreach ($item->getChildren() as $child) {
                if (!self::matchesOneWay($child)) {
                    return false;
                }
            }

            return true;
        }

        return $item instanceof LiteralNode || $item instanceof CharLiteralNode || $item instanceof CharTypeNode
            || $item instanceof CharClassNode || $item instanceof UnicodePropNode || $item instanceof DotNode;
    }

    /**
     * Ends the run counted so far: a count where the items are enough of
     * them, or where one is counted already. Letters past ASCII, which need
     * a group without u, stay as written where the count would be longer
     * than they are: "éééé" is no "(?:é){4}".
     *
     * @param list<NodeInterface> $compacted
     * @param list<NodeInterface> $run
     *
     * @param-out null $currentNode
     * @param-out array{} $run
     */
    private function flushCompactedSequence(
        array &$compacted,
        array &$run,
        ?NodeInterface &$currentNode,
        int &$currentCount,
        bool &$currentFromQuantifier
    ): void {
        if (null === $currentNode) {
            return;
        }

        $counted = $currentCount >= $this->minQuantifierCount || $currentFromQuantifier ? $this->createQuantifiedNode($currentNode, $currentCount) : null;
        if ($counted instanceof QuantifierNode && $counted->node !== $currentNode && $currentNode instanceof LiteralNode && $currentNode->value >= "\x80" && !$currentFromQuantifier) {
            $length = $run[\count($run) - 1]->getEndPosition() - $run[0]->getStartPosition();
            $counted = $length > 0 && \strlen($this->state->written($counted)) > $length ? null : $counted;
        }
        array_push($compacted, ...null === $counted ? $run : [$counted]);

        $run = [];
        $currentNode = null;
        $currentCount = 0;
        $currentFromQuantifier = false;
    }

    private static function isShort(NodeInterface $item): bool
    {
        return $item->getEndPosition() - $item->getStartPosition() <= self::SHORT_ITEM;
    }

    /**
     * Whether the item matches no character and takes no quantifier
     * written straight after it: an anchor, an assertion, "\K", a verb, a
     * callout or a comment.
     */
    private static function isZeroWidth(NodeInterface $node): bool
    {
        return $node instanceof AnchorNode
            || $node instanceof AssertionNode
            || $node instanceof KeepNode
            || $node instanceof PcreVerbNode
            || $node instanceof LimitMatchNode
            || $node instanceof CalloutNode
            || $node instanceof CommentNode;
    }

    /**
     * Whether an anchor, an assertion or a lookaround stands anywhere under
     * the node.
     */
    private static function holdsAssertion(NodeInterface $node): bool
    {
        if ($node instanceof AnchorNode || $node instanceof AssertionNode
            || ($node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative, GroupType::ScanSubstring], true))
        ) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsAssertion($child)) {
                return true;
            }
        }

        return false;
    }

    private function parseQuantifierCount(QuantifierNode $node): ?int
    {
        // Only merge exact {n} counts; ranges and * + ? never merge.
        if (!str_starts_with($node->quantifier, '{')) {
            return null;
        }

        $bounds = $node->bounds;
        if (null !== $bounds && $bounds->min === $bounds->max) {
            return $bounds->min;
        }

        return null;
    }

    private function areNodesEqual(NodeInterface $a, NodeInterface $b): bool
    {
        return self::haveOneShape($a, $b) && $this->state->spelling($a) === $this->state->spelling($b);
    }

    /**
     * Whether two nodes are of one kind, and so are the parts they hold. The
     * first difference ends the reading: a short group beside a long one
     * does not have the long one written out, at each level of nesting.
     */
    private static function haveOneShape(NodeInterface $a, NodeInterface $b): bool
    {
        if ($a::class !== $b::class) {
            return false;
        }

        [$parts, $others] = match (true) {
            $a instanceof SequenceNode && $b instanceof SequenceNode => [array_values($a->children), array_values($b->children)],
            $a instanceof AlternationNode && $b instanceof AlternationNode => [array_values($a->alternatives), array_values($b->alternatives)],
            $a instanceof GroupNode && $b instanceof GroupNode => [[$a->child], [$b->child]],
            $a instanceof QuantifierNode && $b instanceof QuantifierNode => [[$a->node], [$b->node]],
            default => [[], []],
        };
        if (\count($parts) !== \count($others)) {
            return false;
        }

        foreach ($parts as $place => $part) {
            if (!self::haveOneShape($part, $others[$place])) {
                return false;
            }
        }

        return true;
    }

    private function createQuantifiedNode(NodeInterface $node, int $count): NodeInterface
    {
        if (1 === $count) {
            return $node;
        }

        return new QuantifierNode(
            $this->repeatable($node),
            '{'.$count.'}',
            QuantifierType::Greedy,
            $node->getStartPosition(),
            $node->getEndPosition(),
        );
    }
}
