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
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Detects a back reference repeated possessively with a count range, as
 * "\1{2,}+", where the JIT of the target's PCRE2 may write past its memory:
 * 10.48 and 10.49 read the bounds of such a repeat from the wrong place
 * and leave out the room for its count when the bytes read are equal
 * (advisory GHSA-q9x7-hgmq-fm6m, fixed in 10.50). On "\0a" after
 * "/(*NO_START_OPT)(?i)(a+)\1{2,}+", under u, preg_match() returns false
 * where the interpreter matches. Whether the room goes depends on the
 * compiled bytes after the repeat, which are not read here: every range of
 * two different bounds is reported. "*+", "++", "?+" and the same counts in
 * braces compile to other codes, and a single count needs no room; a
 * pattern that turns the JIT off with "(*NO_JIT)" is left alone.
 *
 * @internal
 */
final class JitBackrefRangeRule extends AbstractLintRule
{
    public const ID = 'regex.lint.compat.jitBackrefRange';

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
        if (!$node instanceof QuantifierNode || QuantifierType::Possessive !== $node->type || !$node->node instanceof BackrefNode) {
            return [];
        }

        $target = $context->target;
        if (!$target->supports(PcreFeature::PossessiveReferenceRepeatedInPlace) || $target->supports(PcreFeature::JitSizesAPossessiveReferenceRange)) {
            return [];
        }

        [$min, $max] = QuantifierMath::parseRange($node);
        if ($min === $max || (null === $max && $min <= 1) || (0 === $min && 1 === $max)
            || \in_array('NO_JIT', StartOptions::items($context->pattern->source), true)) {
            return [];
        }

        return [RuleViolation::at(
            self::ID,
            \sprintf('Back reference "%s" repeated with "%s+"', SourceQuote::of($node->node, $context), $node->quantifier),
            $node->startPosition,
            \sprintf(': the JIT of PCRE2 %s may leave out the room for its count and write past its memory, so that preg_match() returns false, with the warning "Get subpatterns list failed", where the pattern matches, or PHP crashes (advisory GHSA-q9x7-hgmq-fm6m, fixed in PCRE2 10.50).', $target->pcreVersion),
            'Start the pattern with "(*NO_JIT)", which keeps its matches.',
            end: $node->getEndPosition(),
        )];
    }
}
