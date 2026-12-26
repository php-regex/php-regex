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

use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Linter\Rule\Support\PossessiveBrackets;
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SubroutineNode;

/**
 * Detects {0} quantifiers, which always repeat zero times. Not in a
 * pattern whose calls run a part that repeats something (see
 * LintContext::aCallRunsARepeat()): there PCRE2's JIT reads the pattern
 * otherwise without it, "/(a+(?:x){0}b)c(?1)d/" finding "abcabd" in
 * "abcabcabd" where "/(a+b)c(?1)d/" finds nothing. Nor in one where the
 * item may decide where PCRE2 looks for a match, and that shows in what it
 * finds (see LintContext::removalMayMoveTheSearch()): "/(*COMMIT)x{0}a/"
 * finds nothing in "ba", where "/(*COMMIT)a/" finds the "a". Nor in one the
 * JIT of the target may misread (see LintContext::jitMayMisread()), nor a
 * group in a pattern that holds a repeat PCRE2 would make possessive without
 * it (see PossessiveBrackets::zeroRepeatDecides()).
 *
 * @internal
 */
final class ZeroQuantifierRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.zero';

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

        [$min, $max] = QuantifierMath::parseRange($node);
        if (0 !== $min || 0 !== $max || self::removalChangesTheMatch($node->node) || $context->aCallRunsARepeat($node) || $context->jitMayMisread($node)) {
            return [];
        }

        // PCRE2 reads the second alternative of a group repeated no time as
        // the item the pattern opens with, where nothing it reads comes
        // first: "/(?:x|.*){0}a/" finds nothing in "ba", and neither does
        // "/(?:a|b){0}(?:x|^){0}a/" once its first group is removed.
        if (ZeroRepeatReading::movesTheStart($context->parents()[0] ?? $node) || $context->removalMayMoveTheSearch($node)) {
            return [];
        }

        // The group may keep PCRE2 from making a repeat before it
        // possessive: "/^\w+(?:a){0}\p{Pc}$/u" finds "a_", and
        // "/^\w+\p{Pc}$/u" nothing.
        if (PossessiveBrackets::zeroRepeatDecides($node, $context)) {
            return [];
        }

        return [RuleViolation::at(
            self::ID,
            \sprintf('Quantifier in "%s"', SourceQuote::of($node, $context)),
            $node->startPosition,
            ' always repeats zero times; it can be removed.',
            'Remove the quantified element or replace it with an empty pattern.',
            end: $node->getEndPosition(),
        )];
    }

    /**
     * A repeat of zero copies still numbers the groups it holds, which a
     * call may reach, and an assertion it holds still tells PCRE2 where a
     * match may start: "(?:x|(?=a)){0}\w" never matches "\tb", where "\w"
     * does. Removing it then changes the match, as the optimizer guards it.
     */
    private static function removalChangesTheMatch(NodeInterface $node): bool
    {
        if ($node instanceof AnchorNode || $node instanceof AssertionNode
            || $node instanceof BackrefNode || $node instanceof SubroutineNode || $node instanceof ConditionalNode
            || ($node instanceof GroupNode && \in_array($node->type, [
                GroupType::Capturing, GroupType::Named, GroupType::BranchReset,
                GroupType::LookaheadPositive, GroupType::LookaheadNegative,
                GroupType::LookbehindPositive, GroupType::LookbehindNegative, GroupType::ScanSubstring,
            ], true))
        ) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::removalChangesTheMatch($child)) {
                return true;
            }
        }

        return false;
    }
}
