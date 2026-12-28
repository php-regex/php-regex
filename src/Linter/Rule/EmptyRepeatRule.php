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
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\PossessiveBrackets;
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;

/**
 * Detects an unbounded quantifier whose item can match the empty string,
 * as "(a*)*" or "(?:a|b?)+": PCRE ends the loop on an empty iteration,
 * which matches nothing more, and when every empty way through the item
 * enters a capturing group that last, empty iteration sets the capture to
 * "": "(a*)*" on "aaa" captures "". An item that fails rather than match
 * the empty string, as "(?:a|(*FAIL))", is sound.
 *
 * One defect, one issue: where an empty alternative, a quantified
 * lookaround or a nested quantifier already reports the repeat, this rule
 * stays silent, as long as the configuration turns that rule on.
 *
 * @internal
 */
final class EmptyRepeatRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.emptyRepeat';

    /**
     * @var list<LintRuleInterface<NodeInterface>> the rules that report the same repeat their own way
     */
    private readonly array $owners;

    /**
     * The offsets of the "\" of each "\Q" that opens a quote and each "\E"
     * that closes one, in the order of the source: read once for each
     * pattern, as every repeat offered a rewrite asks whether a quote holds
     * its item.
     *
     * @var list<int>|null
     */
    private ?array $quoteMarks = null;

    public function __construct()
    {
        $this->owners = [new QuantifiedAssertionRule(), new NestedQuantifierRule(), new NestedDotStarRule()];
    }

    public function begin(LintContext $context): void
    {
        $this->quoteMarks = null;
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
        if (!$node instanceof QuantifierNode) {
            return []; // never taken: getNodeTypes() dispatches quantifiers only
        }

        $bounds = $node->bounds;
        if (null === $bounds || null !== $bounds->max || !self::matchesEmpty($node->node, false)) {
            return [];
        }

        if (self::holdsAnEmptyAlternative($node->node) && $context->isRuleEnabled(EmptyAlternationRule::ID)) {
            return [];
        }

        foreach ($this->owners as $owner) {
            foreach ($owner->check($node, $context) as $violation) {
                if ($context->isRuleEnabled($violation->id)) {
                    return [];
                }
            }
        }

        if (!self::matchesEmpty($node->node, true)) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Quantifier "%s" in "%s"', QuantifierMath::written($node), SourceQuote::of($node, $context)),
                $node->getStartPosition(),
                ' repeats a group that can match the empty string: the last, empty iteration is redundant, and changes the capture to "".',
                end: $node->getEndPosition(),
            )];
        }

        $rewrite = $this->rewrite($node, $context);

        return [RuleViolation::at(
            self::ID,
            \sprintf('Quantifier "%s" in "%s"', QuantifierMath::written($node), SourceQuote::of($node, $context)),
            $node->getStartPosition(),
            ' repeats an item that can match the empty string: an empty iteration matches nothing more.',
            null === $rewrite ? null : \sprintf('Write "%s" instead.', $rewrite),
            end: $node->getEndPosition(),
        )];
    }

    /**
     * Whether the node can match the empty string; with $outsideCaptures,
     * without entering a capturing group. A node that always fails, as
     * "(*FAIL)" or "(?!)", matches nothing at all; DEFINE matches the
     * empty string without running the groups it holds.
     */
    private static function matchesEmpty(NodeInterface $node, bool $outsideCaptures): bool
    {
        if (NodePredicates::alwaysFails($node)) {
            return false;
        }

        if ($node instanceof GroupNode) {
            // A lookaround reads nothing, and a capture inside it keeps what
            // the lookaround read: "(?:x|(?=(a)))*" on "xa" captures "a".
            if (!NodePredicates::isTransparentGroup($node->type)) {
                return true;
            }

            if ($outsideCaptures && self::isCapturing($node)) {
                return false;
            }

            return self::matchesEmpty($node->child, $outsideCaptures);
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if (!self::matchesEmpty($child, $outsideCaptures)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (self::matchesEmpty($alternative, $outsideCaptures)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof QuantifierNode) {
            return 0 === QuantifierMath::parseRange($node)[0] || self::matchesEmpty($node->node, $outsideCaptures);
        }

        if ($node instanceof ConditionalNode) {
            return self::matchesEmpty($node->yes, $outsideCaptures) || self::matchesEmpty($node->no, $outsideCaptures);
        }

        // A script run reads what its body reads: "(*sr:ö)" takes one
        // character, "(*sr:a?)" may take none.
        if ($node instanceof ScriptRunNode && null !== $node->content) {
            return self::matchesEmpty($node->content, $outsideCaptures);
        }

        return $node instanceof DefineNode || NodePredicates::canBeEmpty($node);
    }

    /**
     * The repeat rewritten, when the item is a non-capturing group around
     * one greedy repeat from zero of an item that reads a character, and
     * both repeats are greedy: "(?:a*)+", "(?:a?)*" and "(?:a{0,2})+" are
     * each "a*", where "(?:a{0})+" reads nothing. Null when no rewrite of
     * that shape applies, in a pattern whose calls run a part that repeats
     * something (see LintContext::aCallRunsARepeat()), in one the JIT of the
     * target may misread (see LintContext::jitMayMisread()), or before a
     * group PCRE2 reads as one the match cannot skip.
     */
    private function rewrite(QuantifierNode $node, LintContext $context): ?string
    {
        $group = $node->node;
        if (QuantifierType::Greedy !== $node->type || !$group instanceof GroupNode || GroupType::NonCapturing !== $group->type) {
            return null;
        }

        $inner = $group->child;
        if (!$inner instanceof QuantifierNode) {
            return null;
        }

        // "(?:a{0})+" reads nothing at all: only a maximum of one or more is "a*".
        [$min, $max] = QuantifierMath::parseRange($inner);
        if (QuantifierType::Greedy !== $inner->type
            || 0 !== $min
            || (null !== $max && $max < 1)
            || self::matchesEmpty($inner->node, false)
            || self::captures($inner->node)
        ) {
            return null;
        }

        $operand = LanguageQuestions::text($inner->node, $context);
        // A quoted character's text is the character alone: "\Q*\E" reads "*".
        if ('' === $operand || $this->isQuoted($context->pattern->source, $inner->node->getStartPosition())) {
            return null;
        }

        $rewrite = $operand.'*';

        // In a pattern whose calls run a repeat, PCRE2's JIT reads the
        // rewrite otherwise: "/((?:a*)+b)c(?1)d/" finds "abcabd" in
        // "abcabcabd", "/(a*b)c(?1)d/" nothing. So does the JIT of PCRE2
        // 10.35 to 10.42 one that follows alternatives of two lengths:
        // "/(?:b|^)(?:x*)+b/" finds "b", and "/(?:b|^)x*b/" nothing.
        if (EscapeJoin::separates($node, $rewrite, $context) || $context->aCallRunsARepeat($node) || $context->jitMayMisread($node)) {
            return null;
        }

        // Before "(?:,)?+" PCRE2 makes "\d*" possessive, and not the group:
        // "/^(?:\d*)+(?:,)?+5/" matches "15", "/^\d*(?:,)?+5/" does not.
        return PossessiveBrackets::groupDecidesBesideARepeat($group, $context) ? null : $rewrite;
    }

    /**
     * Whether an alternative of the item is written empty, as in "(|a)+":
     * alternation.empty reports it.
     */
    private static function holdsAnEmptyAlternative(NodeInterface $node): bool
    {
        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (NodePredicates::isSyntacticallyEmptyAlternative($alternative) || self::holdsAnEmptyAlternative($alternative)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof GroupNode && NodePredicates::isTransparentGroup($node->type)) {
            return self::holdsAnEmptyAlternative($node->child);
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if (self::holdsAnEmptyAlternative($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the offset falls inside a \Q...\E span of the source: an odd
     * number of quote marks stands before it.
     */
    private function isQuoted(string $source, int $offset): bool
    {
        $marks = $this->quoteMarks ??= self::quoteMarks($source);

        // The marks before the offset, counted by halving the list.
        $before = 0;
        $after = \count($marks);
        while ($before < $after) {
            $middle = intdiv($before + $after, 2);
            if ($marks[$middle] < $offset) {
                $before = $middle + 1;
            } else {
                $after = $middle;
            }
        }

        return 1 === $before % 2;
    }

    /**
     * The offsets of the "\" of each "\Q" that opens a quote and of each
     * "\E" that closes one: outside a quote a "\" escapes the byte after
     * it, inside one only "\E" means anything.
     *
     * @return list<int>
     */
    private static function quoteMarks(string $source): array
    {
        $marks = [];
        $quoted = false;
        for ($i = 0, $length = \strlen($source); $i < $length; $i++) {
            if ($quoted) {
                if ('\\' === $source[$i] && 'E' === ($source[$i + 1] ?? '')) {
                    $marks[] = $i;
                    $quoted = false;
                    $i++;
                }
            } elseif ('\\' === $source[$i]) {
                $quoted = 'Q' === ($source[$i + 1] ?? '');
                if ($quoted) {
                    $marks[] = $i;
                }

                $i++;
            }
        }

        return $marks;
    }

    private static function captures(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && self::isCapturing($node)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::captures($child)) {
                return true;
            }
        }

        return false;
    }

    private static function isCapturing(GroupNode $group): bool
    {
        return \in_array($group->type, [GroupType::Capturing, GroupType::Named], true);
    }
}
