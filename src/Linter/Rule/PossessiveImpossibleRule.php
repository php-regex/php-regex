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

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\QuestionBudget;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Detects a possessive repeat, or a greedy one in an atomic group, that
 * takes every character the atom after it could read: "a*+a" never
 * matches, the repeat having taken every "a" and giving none back. Decided
 * on atoms of one character, the next atom's set inside the repeat's under
 * the flags in force at each; an unbounded repeat only (a bounded one
 * stops at its bound: "^a{0,3}+a$" matches "aaaa"), and never before an
 * atom that may match nothing.
 *
 * @internal
 */
final class PossessiveImpossibleRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.possessiveImpossible';

    /**
     * Groups that hold the repeat without changing what it matches.
     */
    private const WRAPPERS = [GroupType::NonCapturing, GroupType::InlineFlags, GroupType::Capturing, GroupType::Named, GroupType::Atomic];

    private readonly QuestionBudget $questions;

    public function __construct()
    {
        $this->questions = new QuestionBudget();
    }

    public function begin(LintContext $context): void
    {
        $this->questions->reset();
    }

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [SequenceNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof SequenceNode) {
            return []; // never taken: getNodeTypes() dispatches sequences only
        }

        $children = $node->children;
        $flagsAtChild = array_values($context->flagsAtEachChild($node));
        $issues = [];
        $spelled = null;
        foreach ($children as $index => $child) {
            $repeat = self::committedRepeat($child, $flagsAtChild[$index], $context);
            // Looked for after a repeat only: a run of comments is read once,
            // for the repeat before it, not for each comment of the run.
            $nextIndex = null === $repeat ? null : self::nextItem($children, $index);
            if (null === $repeat || null === $nextIndex) {
                continue;
            }

            $unicode = $context->pattern->unicodeMode;
            $taken = NodePredicates::unwrapTransparentNode($repeat->node);
            $next = self::readAtom($children[$nextIndex]);
            if (null === $next || !LanguageQuestions::isOneCharacter($taken, $unicode) || !LanguageQuestions::isOneCharacter($next, $unicode)) {
                continue;
            }

            // An option the questions cannot carry is in the pattern.
            $spelled ??= LanguageQuestions::spelledFlags($context, $node) ?? false;
            if (false === $spelled) {
                continue;
            }

            $takenPattern = LanguageQuestions::pattern($context, LanguageQuestions::text($taken, $context), $context->flagsAt($taken, $child, $flagsAtChild[$index]), $spelled);
            $nextPattern = LanguageQuestions::pattern($context, LanguageQuestions::text($next, $context), $context->flagsAt($next, $children[$nextIndex], $flagsAtChild[$nextIndex]), $spelled);
            if (!$this->questions->allows() || true !== LanguageQuestions::isSubset($nextPattern, $takenPattern, $context->dfas, $context->target)) {
                continue;
            }

            // Under "(*CRLF)" the dot and "\N" take a "\r" alone, not the one
            // a "\n" follows: the atom after them still reads that one,
            // "/(*CRLF).++\r/" matching "a\r" in "a\r\n".
            if (self::leavesTheCarriageReturnOfANewline($taken, $context->flagsAt($taken, $child, $flagsAtChild[$index]), $context)) {
                $carriageReturn = LanguageQuestions::pattern($context, '\r', $context->flagsAt($next, $children[$nextIndex], $flagsAtChild[$nextIndex]), $spelled);
                if (!$this->questions->allows() || true !== LanguageQuestions::areDisjoint($nextPattern, $carriageReturn, $context->dfas, $context->target)) {
                    continue;
                }
            }

            // PCRE2 makes "\w+" possessive before "\p{Pc}" too, and
            // "/^\w+\p{Pc}$/u" finds nothing in "a_" either.
            $greedyHelps = !AutoPossession::staysPossessiveWrittenGreedy($context->parents()[0] ?? $node, $repeat->node, $next, $context->pattern->flags, $context->pattern->source, $context->target);

            // In a negative lookaround the dead path makes the lookaround
            // hold: "(?!a*+a)b" matches "b".
            $outcome = self::inNegativeLookaround($context)
                ? 'the negative lookaround always holds'
                : 'the pattern can never match through here';

            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('"%s"', LanguageQuestions::text($child, $context)),
                $child->getStartPosition(),
                \sprintf(' never gives back a character, and takes every one "%s" could read: %s.', LanguageQuestions::text($children[$nextIndex], $context), $outcome),
                $greedyHelps ? 'Make the repeat greedy, or exclude from it what must follow.' : 'Exclude from the repeat what must follow: written greedy, PCRE2 may make it possessive here too.',
                end: $child->getEndPosition(),
            );
        }

        return $issues;
    }

    /**
     * Whether the atom is a dot without s, or "\N", under "(*CRLF)": its
     * set holds a "\r", which it does not take where a "\n" follows.
     */
    private static function leavesTheCarriageReturnOfANewline(NodeInterface $atom, string $flags, LintContext $context): bool
    {
        return (($atom instanceof DotNode && !str_contains($flags, 's')) || ($atom instanceof CharTypeNode && 'N' === $atom->value))
            && 'CRLF' === StartOptions::newline($context->pattern->source);
    }

    /**
     * The unbounded repeat the item ends with that never gives back what
     * it took: possessive, or greedy inside an atomic group ("(?>a*)"),
     * the U flag swapping greedy and lazy.
     */
    private static function committedRepeat(NodeInterface $item, string $flags, LintContext $context): ?QuantifierNode
    {
        $atomic = false;
        $node = $item;
        while ($node instanceof GroupNode && \in_array($node->type, self::WRAPPERS, true) && !NodePredicates::isStandaloneInlineFlags($node)) {
            $atomic = $atomic || GroupType::Atomic === $node->type;
            $node = $node->child;
            if ($node instanceof SequenceNode) {
                // A comment beside the repeat changes nothing it matches.
                $items = array_values(array_filter($node->children, static fn (NodeInterface $child): bool => !$child instanceof CommentNode));
                $node = 1 === \count($items) ? $items[0] : $node;
            }
        }

        if (!$node instanceof QuantifierNode) {
            return null;
        }

        $bounds = $node->bounds;
        if (null === $bounds || null !== $bounds->max) {
            return null;
        }

        if (QuantifierType::Possessive === $node->type) {
            return $node;
        }

        $ungreedy = str_contains($context->flagsAt($node, $item, $flags), 'U');
        $greedy = (QuantifierType::Greedy === $node->type) !== $ungreedy;

        return $atomic && $greedy ? $node : null;
    }

    /**
     * Whether the nearest lookaround around the node is a negative one.
     */
    private static function inNegativeLookaround(LintContext $context): bool
    {
        foreach (array_reverse($context->parents()) as $parent) {
            if ($parent instanceof GroupNode && \in_array($parent->type, [GroupType::LookaheadPositive, GroupType::LookbehindPositive], true)) {
                return false;
            }
            if ($parent instanceof GroupNode && \in_array($parent->type, [GroupType::LookaheadNegative, GroupType::LookbehindNegative], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The index of the item after the one at $index, past comments.
     *
     * @param list<NodeInterface> $children
     */
    private static function nextItem(array $children, int $index): ?int
    {
        for ($next = $index + 1, $count = \count($children); $next < $count; $next++) {
            if (!$children[$next] instanceof CommentNode) {
                return $next;
            }
        }

        return null;
    }

    /**
     * The atom the item must read a character with: the item itself, or
     * the atom it repeats at least once; null when it may match nothing.
     */
    private static function readAtom(NodeInterface $item): ?NodeInterface
    {
        if (!$item instanceof QuantifierNode) {
            return $item;
        }

        $bounds = $item->bounds;

        return null === $bounds || $bounds->min < 1 ? null : NodePredicates::unwrapTransparentNode($item->node);
    }
}
