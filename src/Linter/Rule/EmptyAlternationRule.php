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

use PHPRegex\Linter\Rule\Support\FlagScope;
use PHPRegex\Linter\Rule\Support\GroupLabel;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\PossessiveBrackets;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Text\Ascii;

/**
 * Detects empty alternatives in alternations, with as the hint the
 * quantifier that matches what the alternation matches, in the order PCRE
 * tries it: "?" for an empty alternative written last, "??" for one written
 * first, inside a capturing group, which still captures "" where the empty
 * alternative matched. Under "U" the two spellings swap. None for an empty
 * alternative between two others, which no quantifier tries there, nor
 * where a "(?U)" or "(?-U)" inside the alternation decides the spelling by
 * where the quantifier is written, nor in a pattern whose calls run a part
 * that repeats something (see LintContext::aCallRunsARepeat()), nor in one
 * the JIT of the target may misread (see LintContext::jitMayMisread()), nor
 * in one PCRE2 may make a repeat possessive in by how a group after it may
 * match nothing (see PossessiveBrackets::repeatsMadePossessive()).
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
                [$label, $captures, $ungreedy] = $holder ??= self::holder($node, $context);
                $issues[] = RuleViolation::at(
                    self::ID,
                    '' === $label ? 'The pattern has an empty alternative' : \sprintf('Alternation in %s has an empty alternative', $label),
                    $alt->getStartPosition(),
                    '.',
                    // In a pattern whose calls run a repeat, PCRE2's JIT reads
                    // "(?:b)?" otherwise than "(?:b|)": no rewrite is offered.
                    // Nor from 10.35 to 10.37, where "/(-|)\w+a/" finds "-aa" in
                    // "a-aa", and "/(-?)\w+a/" nothing.
                    // Nor, on any release, before an atomic or possessive group
                    // that may match nothing: how it is written decides whether
                    // the repeat before it gives a character back.
                    $context->aCallRunsARepeat($node) || $context->jitMayMisread($node) || [] !== PossessiveBrackets::repeatsMadePossessive($node, $context) ? null : self::hint(0 === $index, $last === $index, $captures, $ungreedy),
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
     * whether the group captures, and whether "U" is in effect where the
     * quantifier of the hint is written.
     *
     * @return array{string, bool, ?bool}
     */
    private static function holder(AlternationNode $node, LintContext $context): array
    {
        $parents = $context->parents();
        $group = end($parents);
        if (false === $group) {
            return ['', false, self::ungreedyAfterTheAlternatives($node, $context->activeFlags())];
        }

        $label = GroupLabel::of($group, $context);
        if (null !== $label) {
            return [$label, true, self::ungreedyAfterTheAlternatives($node, $context->activeFlags())];
        }

        // After a group that sets flags inside itself, as "(?U:...)", the
        // quantifier reads the ones outside it.
        $flags = $group instanceof GroupNode && GroupType::InlineFlags === $group->type && null !== $group->flags && !NodePredicates::isStandaloneInlineFlags($group)
            ? $context->flagsAt($group, $parents[0], $context->pattern->flags)
            : $context->activeFlags();

        return [\sprintf('group "%s"', SourceQuote::of($group, $context)), false, str_contains($flags, 'U')];
    }

    /**
     * Whether "U" is in effect where a quantifier written in place of the
     * empty alternative goes: inside a capturing group, or in the pattern,
     * after the other alternative. A standalone "(?U)" or "(?-U)" there that
     * changes it holds after its atom, as in "((?U)a??)", and not around a
     * new group, as in "((?:(?U)a)?)": null, no spelling holds for both.
     */
    private static function ungreedyAfterTheAlternatives(AlternationNode $node, string $flags): ?bool
    {
        $ungreedy = str_contains($flags, 'U');
        foreach ($node->alternatives as $alternative) {
            foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $child) {
                $flags = FlagScope::flagsAfter($child, $flags);
                if (str_contains($flags, 'U') !== $ungreedy) {
                    return null;
                }
            }
        }

        return $ungreedy;
    }

    /**
     * The quantifier that matches what the alternation matches: greedy for
     * an empty alternative written last, which PCRE tries after the others,
     * lazy for one written first, which it tries before them. Under "U" the
     * two spellings swap. Inside a capturing group, where "(a)?" would leave
     * the group unset where "(a|)" captures "". None between two others, nor
     * where the spelling depends on where the quantifier is written.
     */
    private static function hint(bool $first, bool $last, bool $captures, ?bool $ungreedy): ?string
    {
        if ((!$first && !$last) || null === $ungreedy) {
            return null;
        }

        $greedy = $ungreedy ? '??' : '?';
        $lazy = $ungreedy ? '?' : '??';
        $under = $ungreedy ? 'Under "U", ' : '';

        if ($captures) {
            $quantifier = $last ? $greedy : $lazy;

            return Ascii::upperFirst($under.\sprintf('write "%s" inside the group if the empty string should be allowed, as in "(a%s)" for "%s": outside, as in "(a)%s", it leaves the group unset where it now captures "".', $quantifier, $quantifier, $last ? '(a|)' : '(|a)', $quantifier));
        }

        return $last
            ? Ascii::upperFirst($under.\sprintf('use a quantifier (e.g., "%s") if the empty string should be allowed.', $greedy))
            : Ascii::upperFirst($under.\sprintf('use a lazy quantifier (e.g., "%s") if the empty string should be allowed: it tries the empty string first, as the alternation does.', $lazy));
    }
}
