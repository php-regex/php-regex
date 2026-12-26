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
use PHPRegex\Linter\Rule\Support\EndOfLineTail;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\QuestionBudget;
use PHPRegex\Parser\Analysis\GroupIndex as PcreGroups;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * A style rule: a lazy quantifier whose greedy form writes the same
 * $matches on every subject, as "(a+?)b" and "(a+)b", only makes the
 * reader wonder why it is lazy. Reported once the automata prove the
 * pattern without the lazy marker matches as written; never under U, where
 * "+?" is the greedy one, nor where nothing that can fail follows a
 * variable count (quantifier.lazyEnd speaks for it), nor in a pattern that
 * may match the empty string, sets a match limit, or whose calls run a part
 * that repeats something (see LintContext::aCallRunsARepeat()), nor in one
 * the JIT of the target may misread (see LintContext::jitMayMisread()).
 *
 * @internal
 */
final class UselessLazyRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.uselessLazy';

    private readonly QuestionBudget $questions;

    /**
     * Whether the pattern linted leaves every lazy quantifier as written,
     * asked once of the whole pattern.
     */
    private ?bool $patternLeftAsWritten = null;

    public function __construct()
    {
        $this->questions = new QuestionBudget();
    }

    public function begin(LintContext $context): void
    {
        $this->questions->reset();
        $this->patternLeftAsWritten = null;
    }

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
        if (!$node instanceof QuantifierNode || QuantifierType::Lazy !== $node->type || str_contains($context->activeFlags(), 'U')) {
            return [];
        }

        $bounds = $node->bounds;
        if (null === $bounds) {
            return [];
        }

        if ($bounds->min !== $bounds->max && ($context->endsThePatternForEveryCall($node) || $context->onlyEmptyMatchesFollowForEveryCall($node))) {
            return [];
        }

        $pattern = $context->pattern;
        if ($this->patternLeftAsWritten ??= self::leavesItsLazyQuantifiersAsWritten($context->parents()[0] ?? $node, $context)) {
            return [];
        }

        $start = $node->getStartPosition();
        $end = $node->getEndPosition();
        if ('?' !== substr($pattern->source, $end - 1, 1)) {
            return [];
        }

        // The automata read PCRE2's interpreter. In a pattern whose calls
        // run a repeat its JIT reads the greedy form otherwise:
        // "/b*?(a*b)c(?1)d/" finds "abcabd" in "abcabcabd", "/b*(a*b)c(?1)d/"
        // finds "bcabd".
        if ($context->aCallRunsARepeat($node) || $context->jitMayMisread($node) || !$this->questions->allows() || true !== LanguageQuestions::matchTheSameFromAnyOffset($context, $end - 1, $end, '')) {
            return [];
        }

        $written = LanguageQuestions::text($node, $context);

        return [RuleViolation::at(
            self::ID,
            \sprintf('Lazy quantifier "%s"', $written),
            $start,
            \sprintf(' matches what "%s" matches: the lazy marker changes nothing.', substr($written, 0, -1)),
            'Drop the "?".',
            LintSeverity::Style,
            $end,
        )];
    }

    /**
     * The patterns the automata are asked nothing about. After an empty
     * match, preg_match_all(), preg_replace() and preg_split() try again at
     * the same offset for a non-empty one, where the two forms part in most
     * patterns that may match nothing; and a match limit the pattern sets
     * stops the form that backtracks more. A reference or a call may read a
     * group that matched nothing: "/(x|)(?:(?1)|b{1,2}?.)/" may match nothing.
     */
    private static function leavesItsLazyQuantifiersAsWritten(NodeInterface $root, LintContext $context): bool
    {
        return NodePredicates::canBeEmpty($root)
            || (new EndOfLineTail($context->charSetAnalyzer, "\n", $context->groups->pcre ?? PcreGroups::empty()))->canMatchNothingAnywhere($root)
            || str_contains(StartOptions::of($context->pattern->source), 'LIMIT_');
    }
}
