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
use PHPRegex\Linter\Rule\Support\CodePoints;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects braced Unicode escapes (e.g. \x{100}) that require the /u flag
 * for code points above U+FF.
 *
 * @internal
 */
final class BracedHexWithoutURule extends AbstractLintRule
{
    public const ID = 'regex.lint.unicode.bracedHexWithoutU';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [CharLiteralNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if ($context->pattern->unicodeMode) {
            return [];
        }

        if (!$node instanceof CharLiteralNode) {
            return [];
        }

        if (CharLiteralType::Unicode === $node->type
            && CodePoints::isBracedUnicodeEscape($node->originalRepresentation)
            && $node->codePoint > 0xFF
        ) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Unicode escape "%s"', $node->originalRepresentation),
                $node->startPosition,
                ' requires /u flag for code points > U+FF.',
                'Add /u flag or use byte-level encoding.',
                LintSeverity::Error,
                end: $node->getEndPosition(),
            )];
        }

        return [];
    }
}
