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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * How a finding names the group it is about, so two findings of one rule
 * on one pattern read apart: by its number or its name, and the group as
 * the pattern writes it.
 *
 * @internal
 */
final class GroupLabel
{
    private function __construct() {}

    /**
     * A capturing group by its name or number, then as written:
     * 'capturing group 2 "(b+)"', 'named group "(?<run>a+)"', the name
     * whole however long. Where another group of the pattern bears the
     * same number, in a branch reset, or the same name, under (?J), the
     * label adds where the group starts: 'capturing group 1 "(a)" at
     * offset 3'. Null for a node that captures nothing or a group whose
     * number is not known.
     */
    public static function of(NodeInterface $node, LintContext $context): ?string
    {
        if (!$node instanceof GroupNode) {
            return null;
        }

        $number = $context->groups->pcre?->numberOf($node);
        if (null !== $node->name) {
            $label = \sprintf('named group "%s"', SourceQuote::named($node, $context));
        } elseif (null !== $number) {
            $label = \sprintf('capturing group %d "%s"', $number, SourceQuote::of($node, $context));
        } else {
            return null;
        }

        return $context->groups->sharesItsNumberOrName($node) ? $label.' at offset '.$node->getStartPosition() : $label;
    }
}
