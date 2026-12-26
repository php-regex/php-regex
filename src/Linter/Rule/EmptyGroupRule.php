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

use PHPRegex\Linter\Rule\Support\EscapeJoin;
use PHPRegex\Linter\Rule\Support\PossessiveBrackets;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SequenceNode;

/**
 * Detects an empty non-capturing or atomic group, "(?:)" or "(?>)": it
 * matches the empty string and can go. An empty capturing group "()" is a
 * placeholder that numbers a group, and an empty lookaround has rules of
 * its own; a "(?:)" that keeps an escape apart from the digit after it, as
 * in "(a)\1(?:)0", or braces from a count, as in "a{(?:)2}", stays. So does
 * the operand of a quantifier: without it, "a(?:)?" is "a?". An unbounded
 * repeat of it is quantifier.emptyRepeat's. So does a group PCRE2 enters
 * to choose which repeats it makes possessive: "/a+(?>(?:)|b)a/" finds
 * "aa", where "/a+(?>|b)a/" finds nothing. It enters it on its way from a
 * repeated character to a group it may skip, no further than the first
 * character that must be there: "(?:)" in "/a+x(?>(?:)|b)a/" can go. Every
 * one stays in a pattern the JIT of the target may misread, as "(?:)" in
 * "/(?:19|1)(((((?:)))))\d+99/" (see LintContext::jitMayMisread()), and in
 * one whose lookahead asserts a character PCRE2 may look for in the wrong
 * place, as written or once what the linter says can go is out:
 * "/(?:)(?=a)b?A/i" finds "a", where "/(?=a)b?A/i" finds nothing. So
 * does every one in a pattern where a "(*COMMIT)" runs before the first
 * character read, which ends the search where it starts:
 * "/(?:)(*COMMIT:c)(?=a)\w/" finds nothing in "ba", where
 * "/(*COMMIT:c)(?=a)\w/" finds the "a".
 *
 * @internal
 */
final class EmptyGroupRule extends AbstractLintRule
{
    public const ID = 'regex.lint.group.empty';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [GroupNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof GroupNode
            || !\in_array($node->type, [GroupType::NonCapturing, GroupType::Atomic], true)
            || !self::isEmpty($node->child)
            || EscapeJoin::groupSeparatesAnEscape($node, $context)
            || self::isQuantified($context)
            || $context->jitMayMisread($node)
            || PossessiveBrackets::groupDecides($node, $context)
            || $context->removalMayMoveTheSearch($node)
        ) {
            return [];
        }

        $written = GroupType::Atomic === $node->type ? '(?>)' : '(?:)';

        return [RuleViolation::at(
            self::ID,
            \sprintf('Empty group "%s"', $written),
            $node->getStartPosition(),
            ' matches nothing and changes nothing.',
            'Remove the group.',
            end: $node->getEndPosition(),
        )];
    }

    private static function isEmpty(NodeInterface $node): bool
    {
        return ($node instanceof LiteralNode && '' === $node->value)
            || ($node instanceof SequenceNode && [] === $node->children);
    }

    /**
     * Whether the group being checked is the operand of a quantifier, read
     * from the traversal cursor.
     */
    private static function isQuantified(LintContext $context): bool
    {
        $parents = $context->parents();

        return end($parents) instanceof QuantifierNode;
    }
}
