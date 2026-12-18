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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Linter\Rule\Support\LoopShape;
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;

/**
 * Detects an unbounded quantifier wrapping a dot-star, which can cause
 * severe backtracking.
 *
 * @internal
 */
final class NestedDotStarRule extends AbstractLintRule
{
    public const ID = 'regex.lint.dotstar.nested';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [QuantifierNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof QuantifierNode) {
            return [];
        }

        if (!QuantifierMath::isVariable($node)) {
            return [];
        }

        $isAtomicQuantifier = QuantifierType::Possessive === $node->type
            || ($node->node instanceof GroupNode && GroupType::Atomic === $node->node->type);

        if ($isAtomicQuantifier
            || $context->isTheTailOfAnAtomicGroup($node)
            || !QuantifierMath::isUnbounded($node)
            || !$this->containsDotStar($node->node)
            || $this->isSeparated($node, $context)
        ) {
            return [];
        }

        return [RuleViolation::at(
            self::ID,
            \sprintf('Unbounded quantifier "%s"', SourceQuote::of($node, $context)),
            $node->startPosition,
            ' wraps a dot-star, which can cause severe backtracking.',
            'Refactor with atomic groups or a more specific character class — verify the rewrite still matches everything you need.',
            end: $node->getEndPosition(),
        )];
    }

    /**
     * Without the s flag the dot stops at a newline, so "(?:.*\n)+" splits
     * its text into iterations one way only.
     */
    private function isSeparated(QuantifierNode $loop, LintContext $context): bool
    {
        $iteration = LoopShape::iteration($loop);
        if (null === $iteration) {
            return false;
        }

        foreach ($iteration->children as $child) {
            if ($child instanceof QuantifierNode && $child->node instanceof DotNode) {
                return LoopShape::isSeparatedIteration($iteration, $child, $context);
            }
        }

        return false;
    }

    private function containsDotStar(NodeInterface $node): bool
    {
        if ($node instanceof QuantifierNode && $node->node instanceof DotNode) {
            return QuantifierMath::isUnbounded($node) && QuantifierType::Possessive !== $node->type;
        }

        if ($node instanceof GroupNode) {
            return $this->containsDotStar($node->child);
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if ($this->containsDotStar($child)) {
                    return true;
                }
            }
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alt) {
                if ($this->containsDotStar($alt)) {
                    return true;
                }
            }
        }

        if ($node instanceof ConditionalNode) {
            return $this->containsDotStar($node->yes) || $this->containsDotStar($node->no);
        }

        if ($node instanceof DefineNode) {
            return $this->containsDotStar($node->content);
        }

        return false;
    }
}
