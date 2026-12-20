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
use PHPRegex\Linter\Rule\Support\FlagScope;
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

    /**
     * Whether the pattern opens with "(*UCP)", read once per pattern.
     */
    private bool $ucp = false;

    public function begin(LintContext $context): void
    {
        $this->ucp = \in_array('UCP', StartOptions::items($context->pattern->source), true);
    }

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

        if (!\in_array($node->value, ['w', 'd', 's', 'W', 'D', 'S'], true) || $this->readsUnicode($node, $context)) {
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
     * none of them a decimal digit: "\d" stays ASCII there. Under "(*UCP)",
     * the options of "a" in force at the shorthand keep it to ASCII:
     * "(?aD)", "(?aS)" or "(?aW)" for its own type, "(?a)" for all of them.
     */
    private function readsUnicode(CharTypeNode $node, LintContext $context): bool
    {
        if ($context->pattern->hasFlag('u')) {
            return true;
        }

        if (!$this->ucp) {
            return false;
        }

        $type = Ascii::upper($node->value);
        if ('D' === $type && !$context->pattern->unicodeMode) {
            return false;
        }

        // No modifier is "a": without it in force, no option of "a" stands
        // here. Otherwise read from the root with no modifier: a D or an S
        // found there is the one of "(?aD)" or "(?aS)", never /D or /S.
        if (!str_contains($context->activeFlags(), 'a')) {
            return true;
        }
        $root = $context->parents()[0] ?? $node;
        $inline = FlagScope::flagsAt($node, $root, '') ?? '';
        if (!str_contains($inline, 'a')) {
            return true;
        }

        $letters = array_intersect(['D', 'S', 'W', 'P', 'T'], str_split($inline));

        return [] !== $letters && !\in_array($type, $letters, true);
    }
}
