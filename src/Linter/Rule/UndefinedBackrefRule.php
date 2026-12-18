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

use PHPRegex\Linter\Rule\Support\BackrefTarget;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects backreferences to non-existent capturing groups.
 *
 * @internal
 */
final class UndefinedBackrefRule extends AbstractLintRule
{
    public const ID = 'regex.lint.backref.undefined';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [BackrefNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof BackrefNode) {
            return [];
        }

        $target = BackrefTarget::parse($node->ref);
        if (null === $target) {
            return [];
        }

        if ('number' === $target['type']) {
            $num = $target['value'];
            if (0 === $num) {
                return [];
            }

            // "\NN" of two digits or more that names no group is an octal
            // escape when it starts with an octal digit: "\11" is a tab.
            if ($num > $context->groups->maxCapturingGroup && 1 === LibraryPcre::match('/^\\\\[0-7]\d/', $node->ref)) {
                return [];
            }

            if ($num > $context->groups->maxCapturingGroup) {
                return [RuleViolation::at(
                    self::ID,
                    \sprintf('Backreference "%s"', SourceQuote::of($node, $context)),
                    $node->startPosition,
                    ' refers to a non-existent capturing group.',
                    end: $node->getEndPosition(),
                )];
            }

            return [];
        }

        $name = $target['value'];
        if (!isset($context->groups->definedNamedGroups[$name])) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Backreference "%s"', SourceQuote::of($node, $context)),
                $node->startPosition,
                ' refers to a non-existent named group.',
                end: $node->getEndPosition(),
            )];
        }

        return [];
    }
}
