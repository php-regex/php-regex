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

use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SubroutineNode;

/**
 * Detects a quantifier on a lookaround. With a minimum of zero PCRE tries the
 * rest of the pattern with and without the assertion, so "/(?=a)?b/" matches
 * "b"; with a minimum of one or more the assertion is checked once. The
 * quantifier after "[[:<:]]" or "[[:>:]]" is one on the lookaround PCRE2
 * reads there, after a "\b" the match never skips. In a pattern the JIT of
 * the target may misread (see LintContext::jitMayMisread()) the hint gives no
 * edit PCRE2 compiles otherwise and says to match the same.
 *
 * @internal
 */
final class QuantifiedAssertionRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.assertion';

    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * The side of a word each of the old POSIX word boundaries asks for.
     */
    private const WORD_EDGES = ['[[:<:]]' => 'start', '[[:>:]]' => 'end'];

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
        if (!$node instanceof QuantifierNode || !$node->node instanceof GroupNode || !\in_array($node->node->type, self::LOOKAROUNDS, true)) {
            return [];
        }

        $bounds = $node->bounds;
        if (null === $bounds || 0 === $bounds->max || (1 === $bounds->min && 1 === $bounds->max)) {
            return [];
        }

        if (0 === $bounds->min) {
            // A lookaround that captures still sets its groups when it holds.
            // In a pattern whose calls run a repeat, PCRE2's JIT reads the
            // pattern otherwise without it: "/(a+(?=a)?b)c(?1)d/" finds
            // "abcabd" in "abcabcabd", "/(a+b)c(?1)d/" nothing. A verb in it
            // acts on the match: "/(?=(*COMMIT)b)?a/" finds nothing in "a".
            if (self::captures($node->node->child) || $context->aCallRunsARepeat($node) || $context->mayActOnTheMatch($node->node->child)) {
                return [];
            }

            // The JIT of PCRE2 10.35 to 10.42 finds "b" with
            // "/(?:b|^)(?=x)?y*b/", and nothing with "/(?:b|^)y*b/".
            $misread = $context->jitMayMisread($node);

            // After "[[:<:]]" or "[[:>:]]" the quantifier repeats the
            // lookaround of the "\b(?=\w)" or "\b(?<=\w)" PCRE2 reads there:
            // the match may skip that lookaround, never the boundary before
            // it, so "/[[:<:]]*a/" matches as "/\ba/" and not as "/a/".
            $edge = substr($context->pattern->source, $node->getStartPosition(), 7);
            if (isset(self::WORD_EDGES[$edge])) {
                return [RuleViolation::at(
                    self::ID,
                    self::quantifier($node, $context),
                    $node->getStartPosition(),
                    \sprintf(' lets the match skip the word character "%s" looks for: its word boundary stays.', $edge),
                    \sprintf($misread ? 'Remove the quantifier to require the %s of a word.' : 'The pattern matches as with "\b" here: write "\b", or remove the quantifier to require the %s of a word.', self::WORD_EDGES[$edge]),
                    end: $node->getEndPosition(),
                )];
            }

            return [RuleViolation::at(
                self::ID,
                self::quantifier($node, $context),
                $node->getStartPosition(),
                ' lets the match skip the assertion, so it constrains nothing.',
                'Remove the quantifier to require the assertion'.($misread ? '.' : ', or remove the assertion.'),
                end: $node->getEndPosition(),
            )];
        }

        return [RuleViolation::at(
            self::ID,
            self::quantifier($node, $context),
            $node->getStartPosition(),
            ' changes nothing on an assertion: PCRE checks it once.',
            $context->jitMayMisread($node) ? null : 'Remove the quantifier.',
            end: $node->getEndPosition(),
        )];
    }

    /**
     * Whether the node sets a group: it captures one, or its call returns
     * one, "(?1(2))".
     */
    private static function captures(NodeInterface $node): bool
    {
        if (($node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::Named], true))
            || ($node instanceof SubroutineNode && [] !== $node->returnedGroups)
        ) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::captures($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The quantifier, then the assertion it repeats with it, as written.
     */
    private static function quantifier(QuantifierNode $node, LintContext $context): string
    {
        return \sprintf('Quantifier "%s" in "%s"', QuantifierMath::written($node), SourceQuote::of($node, $context));
    }
}
