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
use PHPRegex\Linter\Rule\Support\BranchRace;
use PHPRegex\Linter\Rule\Support\DuplicateBranches;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\QuestionBudget;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Linter\Rule\Support\UnreachableBranches;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Detects an alternation branch the pattern matches alike without, as "core"
 * in "^(core|[a-z]+)$": PCRE takes it, and a later branch would write the
 * same $matches. The pattern and the one without the branch are compared in
 * every call, only where the running engine sees a later branch match a
 * string of the branch whole. Not in a pattern the JIT of the target may
 * misread (see LintContext::jitMayMisread()): that of PCRE2 10.35 to 10.42
 * finds "1999" with "/(?:1|19|\d)\d+99/", and nothing without the "1".
 *
 * Such a branch is often there for the reader: the rule is off by default. A
 * branch never taken, or written twice, is left to the rules that name it,
 * and so is the branch that stays for it, and an alternation
 * OverlappingAlternationRule reports.
 *
 * @internal
 */
final class RedundantBranchRule extends AbstractLintRule
{
    public const ID = 'regex.lint.alternation.redundant';

    private readonly QuestionBudget $questions;

    /**
     * What the races of the pattern may read, in bytes.
     */
    private readonly QuestionBudget $bytes;

    public function __construct()
    {
        $this->questions = new QuestionBudget();
        $this->bytes = new QuestionBudget(BranchRace::BYTES_PER_PATTERN);
    }

    public function begin(LintContext $context): void
    {
        $this->questions->reset();
        $this->bytes->reset();
    }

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
        // Under a limit the pattern sets, "(*LIMIT_MATCH=6)", the branch left
        // out may be what makes the engine give up.
        if (!$node instanceof AlternationNode || $context->readsTurkishCases() || str_contains(StartOptions::of($context->pattern->source), 'LIMIT_')
            || $context->jitMayMisread($node)
        ) {
            return [];
        }

        $twins = DuplicateBranches::in($node, $context) + array_map(static fn (array $found): int => $found[0], UnreachableBranches::in($node, $context));
        // Run backwards, the race names the last branch that matches.
        $race = new BranchRace($node, $context, array_reverse(array_keys(array_diff_key($node->alternatives, $twins))), false);
        $issues = [];
        foreach (array_diff_key($node->alternatives, $twins, array_flip($twins)) as $index => $branch) {
            // An option set in the branch holds in the branches after it.
            if ($this->questions->isSpent() || ($race->flags[$index + 1] ?? null) !== $race->flags[$index] || ($race->run($index, $this->bytes)[1] ?? $index) <= $index) {
                continue;
            }

            if ($this->questions->allows() && true === LanguageQuestions::matchTheSameFromAnyOffset($context, $branch->getStartPosition(), $node->alternatives[$index + 1]->getStartPosition(), '')) {
                $issues[] = RuleViolation::at(
                    self::ID,
                    \sprintf('Alternation branch "%s"', SourceQuote::of($branch, $context)),
                    $branch->getStartPosition(),
                    ' changes nothing: without it the pattern gives the same matches.',
                    'Remove it, unless it is there for the reader.',
                    LintSeverity::Style,
                    end: $branch->getEndPosition(),
                );
            }
        }

        return [] === $issues || OverlappingAlternationRule::reports($node, $context) ? [] : $issues;
    }
}
