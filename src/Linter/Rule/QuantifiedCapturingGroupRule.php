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

use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\Rule\Support\GroupLabel;
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;

/**
 * Detects quantified capturing groups, where only the last iteration's
 * capture is retained.
 *
 * @internal
 */
final class QuantifiedCapturingGroupRule extends AbstractLintRule
{
    public const ID = 'regex.lint.group.quantifiedCapture';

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

        $inner = $node->node;
        if (!$inner instanceof GroupNode) {
            return [];
        }

        $isCapturing = \in_array($inner->type, [
            GroupType::Capturing,
            GroupType::Named,
        ], true);

        if (!$isCapturing) {
            return [];
        }

        // Only flag repeating quantifiers (not ?, {1}, {0,1})
        if (!QuantifierMath::isRepeatable($node)) {
            return [];
        }

        $severity = null !== $inner->name ? LintSeverity::Warning : LintSeverity::Info;
        $hint = 'Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.';
        $after = \sprintf(' with "%s": only the last iteration\'s capture is retained.', QuantifierMath::written($node));
        $label = GroupLabel::of($inner, $context);
        if (null === $label) {
            // A group whose number is not known is quoted where it starts,
            // where the finding starts.
            return [RuleViolation::at(
                self::ID,
                \sprintf('Quantified capturing group "%s"', SourceQuote::of($inner, $context)),
                $node->startPosition,
                $after,
                $hint,
                $severity,
                $node->getEndPosition(),
            )];
        }

        return [new RuleViolation(self::ID, 'Quantified '.$label.$after, $node->startPosition, $hint, $severity, $node->getEndPosition())];
    }
}
