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
use PHPRegex\Linter\Rule\Support\GroupLabel;
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;

/**
 * Detects a pattern the JIT of the target's PCRE2 crashes on: from 10.47
 * through 10.49, a capturing group repeated possessively without an upper
 * bound that holds a call returning that group, as "(a(?R(1)))*+". The JIT
 * sizes the frame of the group wrongly and writes past it (advisory
 * GHSA-xp6h-2mfg-88g9, fixed in 10.50, whose regression test is
 * "(a(?R(1))){2,}+b"). A bounded repeat, an atomic group and a group the
 * repeat is not on were not seen to crash, and are left alone, as is a
 * pattern that turns the JIT off with "(*NO_JIT)".
 *
 * @internal
 */
final class JitCrashRule extends AbstractLintRule
{
    public const ID = 'regex.lint.compat.jitCrash';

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
        if (!$node instanceof QuantifierNode || QuantifierType::Possessive !== $node->type) {
            return [];
        }

        $group = $node->node;
        if (!$group instanceof GroupNode || (GroupType::Capturing !== $group->type && GroupType::Named !== $group->type)) {
            return [];
        }

        $target = $context->target;
        if (!$target->supports(PcreFeature::CallsReturnCaptureGroups) || $target->supports(PcreFeature::JitSizesAGroupACallReturns)) {
            return [];
        }

        [, $max] = QuantifierMath::parseRange($node);
        if (null !== $max || \in_array('NO_JIT', StartOptions::items($context->pattern->source), true)) {
            return [];
        }

        $call = self::callReturning($group, $context);
        if (null === $call) {
            return [];
        }

        // A call returns the group by its number: the group has one, and a
        // label.
        $label = (string) GroupLabel::of($group, $context);

        return [RuleViolation::at(
            self::ID,
            \sprintf('%s repeated with "%s+" holds "%s", a call that returns it,', Ascii::upperFirst($label), $node->quantifier, SourceQuote::of($call, $context)),
            $node->startPosition,
            \sprintf(': the JIT of PCRE2 %s writes out of bounds on it and may crash PHP (advisory GHSA-xp6h-2mfg-88g9, fixed in PCRE2 10.50).', $target->pcreVersion),
            'Start the pattern with "(*NO_JIT)", which keeps its matches; dropping the possessive quantifier, or the argument of the call that names the group, may change them.',
            LintSeverity::Error,
            $node->getEndPosition(),
        )];
    }

    /**
     * The first call inside the group that returns it, at any depth.
     */
    private static function callReturning(GroupNode $group, LintContext $context): ?SubroutineNode
    {
        $groups = $context->groups->pcre;
        $number = $groups?->numberOf($group);
        if (null === $groups || null === $number) {
            return null;
        }

        foreach (NodeFinder::findInstanceOf($group, SubroutineNode::class) as $call) {
            foreach ($groups->groupsReturnedBy($call) as $returned) {
                if ($number === $returned['number']) {
                    return $call;
                }
            }
        }

        return null;
    }
}
