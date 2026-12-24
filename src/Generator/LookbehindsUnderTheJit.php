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

namespace PHPRegex\Generator;

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Analysis\LookbehindLength;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\NodeWalker;
use PHPRegex\Parser\TraversalAction;

/**
 * A pattern written so that PCRE2's interpreter, which alone is given a
 * drawn string, reads its lookbehinds as the JIT does.
 *
 * From PCRE2 10.43 a lookbehind may match texts of several lengths. The JIT
 * matches such a one as if the subject ended where it stands, and the
 * interpreter reads on past that place: on "aa", the repeat of
 * "(?<=a{1,2}+)a" takes both letters under the interpreter, gives none back
 * and fails, and takes one under the JIT, which matches. What looks at that
 * end may so answer otherwise: a repeat or a group that gives nothing back,
 * "\R", "$", "\b" or a lookahead.
 *
 * @internal
 */
final class LookbehindsUnderTheJit
{
    /**
     * What to write in the pattern, by where it starts, with where it ends.
     *
     * @var array<int, array{int, string}>
     */
    private array $texts = [];

    /**
     * The lengths of an item, and those PCRE2 counts for the branch of a
     * lookbehind, which reads a call or a reference as the group it names.
     */
    private readonly LengthRangeCalculator $lengths;

    private readonly LookbehindLength $counted;

    private bool $multiline;

    /**
     * Whether the pattern calls a group, which then runs outside the
     * lookbehind it is written in too.
     */
    private bool $calls = false;

    private function __construct(private readonly RegexNode $tree)
    {
        $this->lengths = new LengthRangeCalculator($tree->isUnicode());
        $this->counted = new LookbehindLength(GroupIndex::of($tree->pattern), $tree->isUnicode(), true);
        $this->multiline = str_contains($tree->flags, 'm');
    }

    /**
     * The pattern the interpreter matches where the JIT matches the tree:
     * as given where both read its lookbehinds alike, null where it cannot
     * be written.
     */
    public static function written(string $regex, RegexNode $tree): ?string
    {
        $lookbehinds = new self($tree);
        if (!$lookbehinds->writesEach()) {
            return null;
        }

        return [] === $lookbehinds->texts ? $regex : ClassesOfTheTarget::spliced($regex, $tree, $lookbehinds->texts);
    }

    private function writesEach(): bool
    {
        $lookbehinds = [];
        NodeWalker::walk($this->tree, function (NodeInterface $node) use (&$lookbehinds): ?TraversalAction {
            if ($node instanceof SubroutineNode) {
                $this->calls = true;
            } elseif ($node instanceof GroupNode && self::isLookbehind($node)) {
                $lookbehinds[] = $node;
            } elseif ($node instanceof GroupNode && GroupType::InlineFlags === $node->type) {
                $this->multiline = $this->multiline || str_contains((string) $node->flags, 'm');
            }

            return null;
        });

        foreach ($lookbehinds as $lookbehind) {
            // One whose branches have a length each is matched back from
            // where it stands, the subject whole.
            if (!$this->variesInLength($lookbehind)) {
                continue;
            }
            if (!$this->writes($lookbehind->child, true, true)) {
                return false;
            }
            // The interpreter of PCRE2 10.44 makes a repeat that ends the
            // last of several branches possessive, unless something stands
            // after it.
            if ($lookbehind->child instanceof AlternationNode) {
                $this->texts[$lookbehind->endPosition - 1] = [$lookbehind->endPosition - 1, '(?:)'];
            }
        }

        return true;
    }

    /**
     * Whether a branch of the lookbehind matches texts of several lengths.
     */
    private function variesInLength(GroupNode $lookbehind): bool
    {
        foreach ($lookbehind->child instanceof AlternationNode ? $lookbehind->child->alternatives : [$lookbehind->child] as $branch) {
            [[$fewest, $most]] = $this->counted->branch($branch);
            if ($fewest !== $most) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether both read the item alike, as it is or as it is written.
     *
     * @param bool $last     whether the item may end the text of the lookbehind
     * @param bool $alone    whether it may be written otherwise: it ends that text each time, and no call runs it
     *                       elsewhere
     * @param bool $repeated whether a repeat stands before it, which PCRE2 may make possessive by what the item is
     */
    private function writes(NodeInterface $node, bool $last, bool $alone, bool $repeated = false): bool
    {
        return match (true) {
            $node instanceof LiteralNode,
            $node instanceof CharLiteralNode,
            $node instanceof ControlCharNode,
            $node instanceof DotNode,
            $node instanceof CharClassNode,
            $node instanceof UnicodePropNode,
            $node instanceof CommentNode,
            $node instanceof BackrefNode => true,
            // "\R" takes "\r\n" whole, and "\r" alone where the text ends
            // after it.
            $node instanceof CharTypeNode => !\in_array($node->value, ['R', 'X'], true) || !$last || ('R' === $node->value && $alone && !$repeated && $this->put($node, '(?:\R|\r)')),
            $node instanceof SequenceNode => $this->writesSequence($node, $last, $alone, $repeated),
            $node instanceof AlternationNode => [] === array_filter($node->alternatives, fn (NodeInterface $branch): bool => !$this->writes($branch, $last, $alone, $repeated)),
            $node instanceof QuantifierNode => $this->writesRepeat($node, $last, $alone, $repeated),
            $node instanceof ConditionalNode => $node->condition instanceof BackrefNode && $this->writes($node->yes, $last, false) && $this->writes($node->no, $last, false),
            $node instanceof GroupNode => $this->writesGroup($node, $last, $alone, $repeated),
            // Where the text ends, "$" holds, "\b" asks for a word character
            // before it, and "^" holds under m at the start of the subject
            // alone, not after a line break.
            $node instanceof AnchorNode, $node instanceof AssertionNode => match ($node->value) {
                'A', 'G' => true,
                '^' => !$last || !$this->multiline || ($alone && $this->put($node, '\A')),
                'b' => !$last || ($alone && $this->put($node, '(?<=\w)')),
                'B' => !$last || ($alone && $this->put($node, '(?<!\w)')),
                '$', 'z', 'Z' => $alone && $this->put($node, '(?:)'),
                default => false,
            },
            default => false,
        };
    }

    private function writesSequence(SequenceNode $node, bool $last, bool $alone, bool $repeated): bool
    {
        $repeats = \count(array_filter($node->children, static fn (NodeInterface $child): bool => $child instanceof QuantifierNode));
        foreach (array_reverse($node->children) as $child) {
            $repeats -= $child instanceof QuantifierNode ? 1 : 0;
            if (!$this->writes($child, $last, $alone, $repeated || $repeats > 0)) {
                return false;
            }
            [$fewest, $most] = $child->accept($this->lengths);
            $last = $last && 0 === $fewest;
            $alone = $alone && 0 === $most;
        }

        return true;
    }

    private function writesRepeat(QuantifierNode $node, bool $last, bool $alone, bool $repeated): bool
    {
        if (QuantifierType::Possessive !== $node->type) {
            return $this->writes($node->node, $last, $alone && 1 === $node->bounds?->max, $repeated);
        }

        // A turn of a group, a reference or "\R" may end past the text for
        // the interpreter, which keeps it, where the JIT makes one less.
        if ($node->node instanceof GroupNode || $node->node instanceof BackrefNode || ($node->node instanceof CharTypeNode && 'R' === $node->node->value)) {
            return false;
        }

        // One character a turn: a greedy repeat that ends the text stops
        // where this one does, at its end.
        return !$last || ($alone && $this->put($node, substr((string) $this->tree->source, $node->startPosition, $node->endPosition - $node->startPosition - 1)));
    }

    private function writesGroup(GroupNode $node, bool $last, bool $alone, bool $repeated): bool
    {
        return match ($node->type) {
            GroupType::Capturing, GroupType::Named, GroupType::BranchReset => $this->writes($node->child, $last, $alone && !$this->calls, $repeated),
            GroupType::NonCapturing, GroupType::InlineFlags => $this->writes($node->child, $last, $alone, $repeated),
            GroupType::LookbehindPositive, GroupType::LookbehindNegative => !$this->variesInLength($node) && $this->writes($node->child, $last, false),
            default => false,
        };
    }

    private function put(NodeInterface $node, string $text): bool
    {
        $this->texts[$node->getStartPosition()] = [$node->getEndPosition(), $text];

        return true;
    }

    private static function isLookbehind(GroupNode $node): bool
    {
        return \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }
}
