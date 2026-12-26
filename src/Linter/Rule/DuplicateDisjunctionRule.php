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

use PHPRegex\Explain\Highlighter\TokenText;
use PHPRegex\Linter\Rule\Support\DuplicateBranches;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Printer\PatternPrinter;

/**
 * Detects duplicate alternation branches. Nothing is said to go in a pattern
 * the JIT of the target may misread (see LintContext::jitMayMisread()).
 *
 * @internal
 */
final class DuplicateDisjunctionRule extends AbstractLintRule
{
    public const ID = 'regex.lint.alternation.duplicateDisjunction';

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
        foreach (array_keys(DuplicateBranches::in($node, $context)) as $index) {
            $alt = $node->alternatives[$index];
            // The branch as written, a piece of the body spelled in the
            // pattern's mode, never read again as a pattern; the printed
            // form when the body is unknown.
            $written = LanguageQuestions::text($alt, $context);

            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Duplicate alternation branch "%s"', TokenText::line('' !== $written ? $written : $alt->accept(PatternPrinter::asWritten()), $context->pattern->unicodeMode)),
                $alt->getStartPosition(),
                '.',
                $context->jitMayMisread($node) ? null : 'Remove the redundant alternative.',
                end: $alt->getEndPosition(),
            );
        }

        return $issues;
    }
}
