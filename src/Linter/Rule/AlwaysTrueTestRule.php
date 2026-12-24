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

use PHPRegex\Linter\PatternUse;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;

/**
 * Detects a test every subject passes: preg_match() whose answer alone is
 * read, with a pattern proven to match whatever the subject. "[0-9]*"
 * without an anchor does: it matches the empty string at the start. Under
 * "u" the call still answers: it returns false for a subject that is not
 * UTF-8, which "//u" is written for.
 *
 * @internal
 */
final class AlwaysTrueTestRule extends AbstractLintRule
{
    public const ID = 'regex.lint.test.alwaysTrue';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [RegexNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof RegexNode || PatternUse::Test !== $context->pattern->use || $context->pattern->unicodeMode) {
            return [];
        }

        // A pattern that reads a character fails on the empty subject: the
        // proof is only asked for the few that read none.
        if (0 !== $node->accept(new LengthRangeCalculator())[0] || !(new PatternInfoAnalyzer($context->target))->analyze($node)->alwaysMatches) {
            return [];
        }

        return [new RuleViolation(
            self::ID,
            'The pattern matches every subject, the empty one included: preg_match() returns 1 whatever it is given.',
            hint: 'Ask for what must be there: "+" instead of "*", or "^" and "$" around a pattern that describes the whole subject.',
        )];
    }
}
