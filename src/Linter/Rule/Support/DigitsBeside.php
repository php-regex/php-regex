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
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Whether the pattern may read a digit or a dot right before a node or
 * right after it, as beside the class of "8\.[0-24]" and of
 * "1[0-59]\d{8}". Each side is read outwards, through the parts that may
 * read nothing, up to the first one that reads a character or to an anchor.
 *
 * What each part reads at its two ends is worked out once, from those of
 * its own parts, as [first, last, onwards, backwards]: whether the first
 * character it reads may be a digit or a dot, whether the last one may, and
 * whether it may leave what follows it right after what it follows, read
 * from the left, then from the right. A "$" does not, read from the left:
 * no digit follows it. Nor does a "^" read from the right.
 *
 * No flag changes what a digit or a dot is: a part is read once, whatever
 * the flags in effect.
 *
 * @internal
 */
final class DigitsBeside
{
    private const READS_NOTHING = [false, false, true, true];

    /**
     * A reference, a call, and what the rules cannot read.
     */
    private const MAY_READ_ANYTHING = [true, true, true, true];

    /**
     * Whether one may be read before each node, and after it.
     *
     * @var \WeakMap<NodeInterface, array{bool, bool}>
     */
    private \WeakMap $beside;

    /**
     * @var \WeakMap<NodeInterface, array{bool, bool, bool, bool}>
     */
    private \WeakMap $ends;

    /**
     * Whether each part whose characters the rules cannot tell matches one,
     * by the text it is written with.
     *
     * @var array<string, bool>
     */
    private array $matched = [];

    private readonly ByteCharSet $digits;

    /**
     * The start options that change what a class reads.
     */
    private readonly string $options;

    public function __construct(private readonly LintContext $context)
    {
        $this->beside = new \WeakMap();
        $this->ends = new \WeakMap();
        $this->digits = ByteCharSet::fromRange(0x30, 0x39)->union(ByteCharSet::fromChar('.'));
        $source = $context->pattern->source;
        $this->options = (StartOptions::turnUtfOn($source) ? '(*UTF)' : '').(\in_array('UCP', StartOptions::items($source), true) ? '(*UCP)' : '');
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
            $this->readBesideEach($parent->children, $before, $after);

            return;
        }

        if ($parent instanceof ConditionalNode) {
            $this->beside[$parent->no] = [$before, $after];
            $this->readBesideEach(self::itemsWhereItHolds($parent), $before, $after);

            return;
        }

        // Each round of a loop stands beside the next one.
        if ($parent instanceof QuantifierNode && 1 !== QuantifierMath::parseRange($parent)[1]) {
            [$first, $last] = $this->endsOf($child);
            $before = $before || $last;
            $after = $after || $first;
        }

        // What follows the body of a lookahead is read again from its
        // start, and what stands before that of a lookbehind is not known.
        if ($parent instanceof GroupNode) {
            $before = $before || \in_array($parent->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
            $after = $after || \in_array($parent->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative], true);
        }

        $this->beside[$child] = [$before, $after];
    }

    /**
     * @param array<NodeInterface> $items
     */
    private function readBesideEach(array $items, bool $before, bool $after): void
    {
        $beforeEach = [];
        foreach ($items as $index => $item) {
            $beforeEach[$index] = $before;
            [, $last, , $backwards] = $this->endsOf($item);
            $before = $last || ($before && $backwards);
        }

        foreach (array_reverse($items, true) as $index => $item) {
            $this->beside[$item] = [$beforeEach[$index], $after];
            [$first, , $onwards] = $this->endsOf($item);
            $after = $first || ($after && $onwards);
        }
    }

    /**
     * @return array{bool, bool, bool, bool}
     */
    private function endsOf(NodeInterface $node): array
    {
        return $this->ends[$node] ??= $this->readEnds($node);
    }

    /**
     * @return array{bool, bool, bool, bool}
     */
    private function readEnds(NodeInterface $node): array
    {
        if ($node instanceof SequenceNode) {
            return $this->endsOfItems($node->children);
        }

        if ($node instanceof AlternationNode) {
            return $this->endsOfBranches($node->alternatives);
        }

        if ($node instanceof ConditionalNode) {
            return self::either($this->endsOfItems(self::itemsWhereItHolds($node)), $this->endsOf($node->no));
        }

        if ($node instanceof QuantifierNode) {
            [$min, $max] = QuantifierMath::parseRange($node);
            if (0 === $max) {
                return self::READS_NOTHING;
            }

            [$first, $last, $onwards, $backwards] = $this->endsOf($node->node);

            return [$first, $last, 0 === $min || $onwards, 0 === $min || $backwards];
        }

        if ($node instanceof GroupNode) {
            return $this->endsOfGroup($node);
        }

        if ($node instanceof ScriptRunNode) {
            return null === $node->content ? self::MAY_READ_ANYTHING : $this->endsOf($node->content);
        }

        if ($node instanceof AnchorNode || $node instanceof AssertionNode) {
            return [false, false, !\in_array($node->value, ['$', 'z', 'Z'], true), !\in_array($node->value, ['^', 'A'], true)];
        }

        if ($node instanceof BackrefNode || $node instanceof SubroutineNode) {
            return self::MAY_READ_ANYTHING;
        }

        $readsNothing = $node instanceof KeepNode
            || $node instanceof CommentNode
            || $node instanceof CalloutNode
            || $node instanceof PcreVerbNode
            || $node instanceof LimitMatchNode
            || $node instanceof DefineNode
            || $node instanceof VersionConditionNode
            || ($node instanceof LiteralNode && '' === $node->value);

        return $readsNothing ? self::READS_NOTHING : [$this->mayHold($this->context->firstChars($node), $node), $this->mayHold($this->context->lastChars($node), $node), false, false];
    }

    /**
     * What the pattern reads where the condition holds: a lookaround right
     * before its branch, and the branch alone after a condition that asks
     * for a group, a call or a version.
     *
     * @return list<NodeInterface>
     */
    private static function itemsWhereItHolds(ConditionalNode $node): array
    {
        return $node->condition instanceof GroupNode ? [$node->condition, $node->yes] : [$node->yes];
    }

    /**
     * A lookaround reads the characters beside it: the ones that follow, to
     * hold, or the ones it follows. One that must not hold says nothing of
     * them.
     *
     * @return array{bool, bool, bool, bool}
     */
    private function endsOfGroup(GroupNode $group): array
    {
        if (NodePredicates::isTransparentGroup($group->type)) {
            return $this->endsOf($group->child);
        }

        [$first, $last, $onwards, $backwards] = $this->endsOf($group->child);

        return match ($group->type) {
            GroupType::LookaheadPositive => [$first, false, $onwards, true],
            GroupType::LookbehindPositive => [false, $last, true, $backwards],
            default => self::READS_NOTHING,
        };
    }

    /**
     * @param array<NodeInterface> $items
     *
     * @return array{bool, bool, bool, bool}
     */
    private function endsOfItems(array $items): array
    {
        $first = $last = false;
        $onwards = $backwards = true;
        foreach ($items as $item) {
            $ends = $this->endsOf($item);
            $first = $first || ($onwards && $ends[0]);
            $onwards = $onwards && $ends[2];
        }

        foreach (array_reverse($items) as $item) {
            $ends = $this->endsOf($item);
            $last = $last || ($backwards && $ends[1]);
            $backwards = $backwards && $ends[3];
        }

        return [$first, $last, $onwards, $backwards];
    }

    /**
     * @param array<NodeInterface> $branches
     *
     * @return array{bool, bool, bool, bool}
     */
    private function endsOfBranches(array $branches): array
    {
        $ends = [false, false, false, false];
        foreach ($branches as $branch) {
            $ends = self::either($ends, $this->endsOf($branch));
        }

        return $ends;
    }

    /**
     * @param array{bool, bool, bool, bool} $one
     * @param array{bool, bool, bool, bool} $other
     *
     * @return array{bool, bool, bool, bool}
     */
    private static function either(array $one, array $other): array
    {
        return [$one[0] || $other[0], $one[1] || $other[1], $one[2] || $other[2], $one[3] || $other[3]];
    }

    private function mayHold(ByteCharSet $read, NodeInterface $node): bool
    {
        return $read->isUnknown() ? $this->matchesOne($node) : $read->intersects($this->digits);
    }

    /**
     * Whether the engine matches a digit or a dot with the part alone, as
     * "\p{L}" or "[^\d]" under u, whose characters the rules cannot tell.
     */
    private function matchesOne(NodeInterface $node): bool
    {
        $body = $this->options.$node->accept(PatternPrinter::asWritten());
        if (isset($this->matched[$body])) {
            return $this->matched[$body];
        }

        $delimiter = NoJit::delimiterOutside($body);
        $flags = str_contains($this->context->pattern->flags, 'u') ? 'u' : '';

        return $this->matched[$body] = null === $delimiter
            || false !== (new PcreEngine())->match((string) new DelimitedPattern($body, $flags, $delimiter), '0123456789.')->matched;
    }
}
