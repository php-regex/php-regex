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

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects out-of-range Unicode and octal escapes and unknown Unicode
 * character names.
 *
 * @internal
 */
final class SuspiciousEscapeRule extends AbstractLintRule
{
    public const ID = 'regex.lint.escape.suspicious';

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
        if (!$node instanceof CharLiteralNode) {
            return [];
        }

        if (CharLiteralType::Unicode === $node->type && $node->codePoint > 0x10FFFF) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Suspicious Unicode escape "%s"', $node->originalRepresentation),
                $node->startPosition,
                ' (out of range).',
                end: $node->getEndPosition(),
            )];
        }

        // Past "\377", an octal escape is a code point in UTF mode only.
        if (\in_array($node->type, [CharLiteralType::Octal, CharLiteralType::OctalLegacy], true) && $node->codePoint > 0xFF && !$context->pattern->unicodeMode) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Suspicious octal escape "%s"', $node->originalRepresentation),
                $node->startPosition,
                ' (out of range).',
                end: $node->getEndPosition(),
            )];
        }

        if (CharLiteralType::UnicodeNamed === $node->type && class_exists(\IntlChar::class)) {
            $name = $node->originalRepresentation;
            // \N{U+hh} spells a code point, not a name.
            if (LibraryPcre::match('/^\\\\N\\{(.+)}$/', $name, $matches) && !LibraryPcre::match('/^U\\+[0-9A-Fa-f]+$/', $matches[1])) {
                $char = \IntlChar::charFromName($matches[1]);
                if (null === $char) {
                    return [RuleViolation::at(
                        self::ID,
                        \sprintf('Unknown Unicode character name "%s"', $matches[1]),
                        $node->startPosition,
                        '.',
                        end: $node->getEndPosition(),
                    )];
                }
            }
        }

        return [];
    }
}
