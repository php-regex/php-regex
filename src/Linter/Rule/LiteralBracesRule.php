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

use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;

/**
 * Detects two counts in braces that are no quantifier, "\d{1-3}": without a
 * comma between them PCRE reads the braces as text, and repeats nothing.
 *
 * Read only right after a class, a type, a dot, a property or a group: after
 * a letter, "a{1-3}", the braces may well be the text.
 *
 * @internal
 */
final class LiteralBracesRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.literalBraces';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [SequenceNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof SequenceNode) {
            return [];
        }

        $issues = [];
        foreach ($node->children as $index => $brace) {
            if (!$brace instanceof LiteralNode || '{' !== $brace->value || !self::mayBeRepeated($node->children[$index - 1] ?? null)) {
                continue;
            }

            // An escaped "\{" starts on its backslash.
            $start = $brace->getStartPosition();
            if (1 !== LibraryPcre::match('/\G\{(\d{1,5})(?:-|\.\.?|;)(\d{1,5})\}/', $context->pattern->source, $braces, 0, $start) || (int) $braces[1] > (int) $braces[2]) {
                continue;
            }

            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Braces "%s"', $braces[0]),
                $start,
                ' are no quantifier: PCRE reads them as text.',
                \sprintf('Write "{%s,%s}" to repeat, or "\%s" to match the text.', $braces[1], $braces[2], $braces[0]),
                end: $start + \strlen($braces[0]),
            );
        }

        return $issues;
    }

    private static function mayBeRepeated(?NodeInterface $node): bool
    {
        return $node instanceof CharClassNode || $node instanceof CharTypeNode || $node instanceof DotNode || $node instanceof UnicodePropNode
            || ($node instanceof GroupNode && !NodePredicates::canBeEmpty($node));
    }
}
