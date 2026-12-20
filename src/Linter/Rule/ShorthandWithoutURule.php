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
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;

/**
 * Detects \w, \d, \s shorthands that match only ASCII without the /u flag.
 *
 * Disabled by default; enable via the 'unicode.shorthandWithoutU' rule ID.
 *
 * @internal
 */
final class ShorthandWithoutURule extends AbstractLintRule
{
    public const ID = 'regex.lint.unicode.shorthandWithoutU';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [CharTypeNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof CharTypeNode) {
            return [];
        }

        if (!\in_array($node->value, ['w', 'd', 's', 'W', 'D', 'S'], true) || self::readsUnicode($node->value, $context)) {
            return [];
        }

        return [RuleViolation::at(
            self::ID,
            \sprintf('Shorthand "\\%s"', $node->value),
            $node->startPosition,
            ' matches only ASCII without /u flag.',
            'Add /u flag for Unicode support, or use \\p{L} for letters.',
            LintSeverity::Style,
            end: $node->getEndPosition(),
        )];
    }

    /**
     * Whether the shorthand reads Unicode: under UCP, which the u modifier
     * turns on and "(*UTF)" alone does not. Without UTF, "(*UCP)" reads a
     * byte past ASCII as the code point it is, "\xE9" a word character, and
     * none of them a decimal digit: "\d" stays ASCII there.
     */
    private static function readsUnicode(string $type, LintContext $context): bool
    {
        if ($context->pattern->hasFlag('u')) {
            return true;
        }

        $options = StartOptions::items($context->pattern->source);
        if (!\in_array('UCP', $options, true)) {
            return false;
        }

        return 'd' !== Ascii::lower($type) || $context->pattern->unicodeMode;
    }
}
