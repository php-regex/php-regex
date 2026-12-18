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

use PHPRegex\Linter\Rule\Support\GroupLabel;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects empty alternatives in alternations, with a quantifier as the hint,
 * except in a pattern whose calls run a part that repeats something (see
 * LintContext::aCallRunsARepeat()).
 *
 * @internal
 */
final class EmptyAlternationRule extends AbstractLintRule
{
    public const ID = 'regex.lint.alternation.empty';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [AlternationNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof AlternationNode) {
            return [];
        }

        $issues = [];
        $holder = null;
        foreach ($node->alternatives as $alt) {
            if (NodePredicates::isSyntacticallyEmptyAlternative($alt)) {
                $holder ??= self::holder($context);
                $issues[] = RuleViolation::at(
                    self::ID,
                    '' === $holder ? 'The pattern has an empty alternative' : \sprintf('Alternation in %s has an empty alternative', $holder),
                    $alt->getStartPosition(),
                    '.',
                    // In a pattern whose calls run a repeat, PCRE2's JIT reads
                    // "(?:b)?" otherwise than "(?:b|)": no rewrite is offered.
                    $context->aCallRunsARepeat($node) ? null : 'Use a quantifier (e.g., "?") if the empty string should be allowed.',
                    end: $alt->getEndPosition(),
                );
            }
        }

        return $issues;
    }

    /**
     * The group that holds the alternation, which an empty alternative has
     * no text to tell apart by: a capturing group by its label, any other
     * as written, without where it starts, so that the message holds one
     * offset, the alternative's. '' for an alternation the pattern is.
     */
    private static function holder(LintContext $context): string
    {
        $parents = $context->parents();
        $group = end($parents);
        if (false === $group) {
            return '';
        }

        return GroupLabel::of($group, $context) ?? \sprintf('group "%s"', SourceQuote::of($group, $context));
    }
}
