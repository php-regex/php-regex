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

use PHPRegex\Linter\Rule\Support\DuplicateBranches;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Linter\Rule\Support\UnreachableBranches;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects an alternation branch PCRE never takes, a branch before it always
 * matching first, as "templates" in "(temp|templates)": UnreachableBranches
 * holds the proof. A branch written twice is left to DuplicateDisjunctionRule,
 * an empty one to EmptyAlternationRule, and to OverlappingAlternationRule
 * "(.|\n)" and a loop whose branches overlap, whose finding tells what the
 * loop costs too. What to do about it is not said in a pattern the JIT of the
 * target may misread (see LintContext::jitMayMisread()).
 *
 * @internal
 */
final class UnreachableBranchRule extends AbstractLintRule
{
    public const ID = 'regex.lint.alternation.unreachable';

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

        $branches = UnreachableBranches::in($node, $context);
        if ([] !== $branches) {
            $branches = array_diff_key($branches, DuplicateBranches::in($node, $context));
        }
        if ($context->isRuleEnabled(EmptyAlternationRule::ID)) {
            $branches = array_filter($branches, static fn (int $index): bool => !NodePredicates::isSyntacticallyEmptyAlternative($node->alternatives[$index]), \ARRAY_FILTER_USE_KEY);
        }

        if ([] === $branches || OverlappingAlternationRule::reports($node, $context)) {
            return [];
        }

        $issues = [];
        foreach ($branches as $index => [$winner, $byItsStart]) {
            $branch = $node->alternatives[$index];
            [$quote, $before] = SourceQuote::apart($branch, $node->alternatives[$winner], $context);

            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Alternation branch "%s"', $quote),
                $branch->getStartPosition(),
                \sprintf(' is never taken: "%s" before it always matches first.', $before),
                match (true) {
                    // Up to PCRE2 10.49 the JIT may lose a match without the
                    // branch: that of 10.44 finds "bbab" in "1bbab" with
                    // "/(?:.|9)b+?(*PRUNE)ab/", and nothing without the "9".
                    $context->jitMayMisread($node) => null,
                    // Placed before the winner, the branch would match no
                    // more, and fill no group of its own.
                    !$byItsStart && !UnreachableBranches::holdsACapture($branch),
                    LanguageQuestions::text($branch, $context) === LanguageQuestions::text($node->alternatives[$winner], $context) => 'Remove it.',
                    UnreachableBranches::winsFromBefore($node, $index, $winner, $context) => \sprintf('Remove one of the two: in the other order "%s" is never taken.', $before),
                    default => \sprintf('Put "%s" before "%s", or remove it.', $quote, $before),
                },
                end: $branch->getEndPosition(),
            );
        }

        return $issues;
    }
}
