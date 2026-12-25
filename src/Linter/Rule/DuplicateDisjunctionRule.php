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
use PHPRegex\Linter\Rule\Support\FlagScope;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\SequenceNode;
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

        $seen = [];
        $issues = [];
        // A standalone setting in a branch holds for the branches after it:
        // a branch is read with the flags in effect where it starts.
        $flags = $context->flagsAtEachChild($node);

        foreach ($node->alternatives as $index => $alt) {
            if (NodePredicates::isSyntacticallyEmptyAlternative($alt)) {
                continue;
            }

            if ($this->alternativeHasCapturingGroupOrBackref($alt)) {
                continue;
            }

            $compiler = PatternPrinter::asWritten();
            $signature = $alt->accept($compiler);
            [$readWith, $settings] = self::flagsItReadsWith($alt, $flags[$index] ?? '');
            // The settings at its head are read into its flags: "a" after
            // "(?i)a" reads as that branch does.
            $read = $readWith."\0".(str_starts_with($signature, $settings) ? substr($signature, \strlen($settings)) : $signature);
            // Each branch written again, and read with the same flags, is
            // reported where it stands, unless a setting in it reaches the
            // branches after it, which read otherwise without it.
            if (isset($seen[$read]) && (!isset($flags[$index + 1]) || $flags[$index + 1] === ($flags[$index] ?? ''))) {
                // The branch as written, a piece of the body spelled in the
                // pattern's mode, never read again as a pattern; the printed
                // form when the body is unknown.
                $start = $alt->getStartPosition();
                $written = substr($context->pattern->source, $start, $alt->getEndPosition() - $start);
                $display = TokenText::line('' !== $written ? $written : $signature, $context->pattern->unicodeMode);

                $issues[] = RuleViolation::at(
                    self::ID,
                    \sprintf('Duplicate alternation branch "%s"', $display),
                    $alt->getStartPosition(),
                    '.',
                    $context->jitMayMisread($node) ? null : 'Remove the redundant alternative.',
                    end: $alt->getEndPosition(),
                );

                continue;
            }

            $seen[$read] = true;
        }

        return $issues;
    }

    /**
     * The flags a branch reads its first item with: those in effect where
     * it starts, changed by the standalone settings written at its head,
     * so "(?x)a" reads the same after a branch that sets x as before it;
     * then those settings, printed.
     *
     * @return array{string, string}
     */
    private static function flagsItReadsWith(NodeInterface $alt, string $flags): array
    {
        $settings = '';
        foreach ($alt instanceof SequenceNode ? $alt->children : [$alt] as $child) {
            if (!NodePredicates::isStandaloneInlineFlagsGroup($child)) {
                break;
            }

            $flags = FlagScope::flagsAfter($child, $flags);
            $settings .= $child->accept(PatternPrinter::asWritten());
        }

        return [$flags, $settings];
    }

    private function alternativeHasCapturingGroupOrBackref(NodeInterface $node): bool
    {
        if ($node instanceof BackrefNode) {
            return true;
        }

        if ($node instanceof GroupNode) {
            if (GroupType::BranchReset === $node->type
                || GroupType::Capturing === $node->type
                || GroupType::Named === $node->type
            ) {
                return true;
            }

            return $this->alternativeHasCapturingGroupOrBackref($node->child);
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alt) {
                if ($this->alternativeHasCapturingGroupOrBackref($alt)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if ($this->alternativeHasCapturingGroupOrBackref($child)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof QuantifierNode) {
            return $this->alternativeHasCapturingGroupOrBackref($node->node);
        }

        if ($node instanceof ConditionalNode) {
            return $this->alternativeHasCapturingGroupOrBackref($node->condition)
                || $this->alternativeHasCapturingGroupOrBackref($node->yes)
                || $this->alternativeHasCapturingGroupOrBackref($node->no);
        }

        if ($node instanceof DefineNode) {
            return $this->alternativeHasCapturingGroupOrBackref($node->content);
        }

        if ($node instanceof CharClassNode) {
            return $this->alternativeHasCapturingGroupOrBackref($node->expression);
        }

        if ($node instanceof RangeNode) {
            return $this->alternativeHasCapturingGroupOrBackref($node->start)
                || $this->alternativeHasCapturingGroupOrBackref($node->end);
        }

        return false;
    }
}
