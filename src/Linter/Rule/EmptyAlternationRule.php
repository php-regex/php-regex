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

use PHPRegex\Linter\Rule\Support\GroupLabel;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects empty alternatives in alternations, with as the hint the
 * quantifier that matches what the alternation matches, in the order PCRE
 * tries it: "?" for an empty alternative written last, "??" for one written
 * first, inside a capturing group, which still captures "" where the empty
 * alternative matched. None for an empty alternative between two others,
 * which no quantifier tries there, nor in a pattern whose calls run a part
 * that repeats something (see LintContext::aCallRunsARepeat()).
 *
 * @internal
 */
final class EmptyAlternationRule extends AbstractLintRule
{
    public const ID = 'regex.lint.alternation.empty';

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
        $holder = null;
        $last = \count($node->alternatives) - 1;
        foreach ($node->alternatives as $index => $alt) {
            if (NodePredicates::isSyntacticallyEmptyAlternative($alt)) {
                [$label, $captures] = $holder ??= self::holder($context);
                $issues[] = RuleViolation::at(
                    self::ID,
                    '' === $label ? 'The pattern has an empty alternative' : \sprintf('Alternation in %s has an empty alternative', $label),
                    $alt->getStartPosition(),
                    '.',
                    // In a pattern whose calls run a repeat, PCRE2's JIT reads
                    // "(?:b)?" otherwise than "(?:b|)": no rewrite is offered.
                    $context->aCallRunsARepeat($node) ? null : self::hint(0 === $index, $last === $index, $captures),
                    end: $alt->getEndPosition(),
                );
            }
        }

        return $issues;
    }

    /**
     * The group that holds the alternation, which an empty alternative has
     * no text to tell apart by: a capturing group by its label, any other
     * as written, without where it starts, so that the message holds one
     * offset, the alternative's. '' for an alternation the pattern is. Then
     * whether the group captures.
     *
     * @return array{string, bool}
     */
    private static function holder(LintContext $context): array
    {
        $parents = $context->parents();
        $group = end($parents);
        if (false === $group) {
            return ['', false];
        }

        $label = GroupLabel::of($group, $context);

        return null === $label ? [\sprintf('group "%s"', SourceQuote::of($group, $context)), false] : [$label, true];
    }

    /**
     * The quantifier that matches what the alternation matches: greedy for
     * an empty alternative written last, which PCRE tries after the others,
     * lazy for one written first, which it tries before them. Inside a
     * capturing group, where "(a)?" would leave the group unset where "(a|)"
     * captures "". None between two others.
     */
    private static function hint(bool $first, bool $last, bool $captures): ?string
    {
        if (!$first && !$last) {
            return null;
        }

        if ($captures) {
            return $last
                ? 'Write "?" inside the group if the empty string should be allowed, as in "(a?)" for "(a|)": outside, as in "(a)?", it leaves the group unset where it now captures "".'
                : 'Write "??" inside the group if the empty string should be allowed, as in "(a??)" for "(|a)": outside, as in "(a)??", it leaves the group unset where it now captures "".';
        }

        return $last
            ? 'Use a quantifier (e.g., "?") if the empty string should be allowed.'
            : 'Use a lazy quantifier (e.g., "??") if the empty string should be allowed: it tries the empty string first, as the alternation does.';
    }
}
