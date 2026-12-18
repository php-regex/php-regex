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
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;

/**
 * Detects {1} quantifiers, which match exactly once and can be removed. A
 * count that keeps an escape apart from the digit after it stays, as in
 * "(a)\1{1}0", which is not "(a)\10".
 *
 * @internal
 */
final class UselessQuantifierRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.useless';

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

        if (!str_starts_with($node->quantifier, '{')) {
            return [];
        }

        // "{1}+" is possessive, an atomic group: it never gives back.
        [$min, $max] = QuantifierMath::parseRange($node);
        if (1 !== $min || 1 !== $max || QuantifierType::Possessive === $node->type) {
            return [];
        }

        if (EscapeJoin::separatesBetween($context->pattern->source, $node->node->getEndPosition(), $node->getEndPosition(), '')) {
            return [];
        }

        // The lazy marker goes with the count: "a{1}?b" without "{1}" is "a?b".
        $written = $node->quantifier.(QuantifierType::Lazy === $node->type ? '?' : '');

        return [RuleViolation::at(
            self::ID,
            \sprintf('Quantifier in "%s"', SourceQuote::of($node, $context)),
            $node->startPosition,
            ' is redundant; it matches exactly once.',
            \sprintf('Remove the %s quantifier; it does not change the match.', $written),
            end: $node->getEndPosition(),
        )];
    }
}
