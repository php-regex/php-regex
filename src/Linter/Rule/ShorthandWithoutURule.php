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
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;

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
     * The letters an option of "a" names: "(?aD)" for \d, "(?aS)" for \s,
     * "(?aW)" for \w, "(?aP)" and "(?aT)" for the POSIX classes.
     */
    private const LETTERS = ['D', 'S', 'W', 'P', 'T'];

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

        $key = $this->keepsToAscii($node, $context);
        $option = null === $key ? null : self::optionSetting($node, $key, $context);
        // Under UCP, which the u modifier and "(*UCP)" turn on, the option
        // alone keeps the shorthand to ASCII, but for "\d" without UTF,
        // which UCP leaves ASCII: there /u is what is missing.
        $ucp = $this->ucp || $context->pattern->hasFlag('u');
        $needsU = !$ucp || ('D' === Ascii::upper($node->value) && !$context->pattern->unicodeMode);
        $written = null === $option ? null : self::written($option);

        return [RuleViolation::at(
            self::ID,
            \sprintf('Shorthand "\\%s"', $node->value),
            $node->startPosition,
            null === $written || $needsU ? ' matches only ASCII without /u flag.' : \sprintf(' matches only ASCII under "%s".', $written),
            null === $key || null === $option ? 'Add /u flag for Unicode support, or use \\p{L} for letters.' : self::hint($option, $key, $needsU),
            LintSeverity::Style,
            end: $node->getEndPosition(),
        )];
    }

    /**
     * What lifts the restriction where an option of "a" keeps the shorthand
     * to ASCII: that option rewritten without it, "(?iaW)" as "(?i)", and
     * /u where the pattern needs it as well.
     */
    private static function hint(GroupNode $option, string $key, bool $needsU): string
    {
        $standalone = NodePredicates::isStandaloneInlineFlags($option);
        $kept = self::without((string) $option->flags, $key);
        $action = '' === $kept && $standalone
            ? \sprintf('Remove "%s"', self::written($option))
            : \sprintf('Change "%s" to "%s"', self::written($option), '(?'.$kept.($standalone ? ')' : ':'));

        return $action.($needsU ? ' and add /u flag' : '').' for Unicode support, or use \\p{L} for letters.';
    }

    /**
     * The option group as it opens: "(?iaW)" standalone, "(?aW:" scoped.
     */
    private static function written(GroupNode $option): string
    {
        return '(?'.($option->flags ?? '').(NodePredicates::isStandaloneInlineFlags($option) ? ')' : ':');
    }

    /**
     * Whether the shorthand reads Unicode: under UCP, which the u modifier
     * turns on and "(*UTF)" alone does not. Without UTF, "(*UCP)" reads a
     * byte past ASCII as the code point it is, "\xE9" a word character, and
     * none of them a decimal digit: "\d" stays ASCII there. Under UCP, the
     * options of "a" in force at the shorthand keep it to ASCII: "(?aD)",
     * "(?aS)" or "(?aW)" for its own type, "(?a)" for all of them, under
     * the u modifier as under "(*UCP)".
     */
    private function readsUnicode(CharTypeNode $node, LintContext $context): bool
    {
        if ($context->pattern->hasFlag('u')) {
            return null === $this->keepsToAscii($node, $context);
        }

        if (!$this->ucp) {
            return false;
        }

        if ('D' === Ascii::upper($node->value) && !$context->pattern->unicodeMode) {
            return false;
        }

        return null === $this->keepsToAscii($node, $context);
    }

    /**
     * The option of "a" that keeps the shorthand to ASCII where it stands:
     * the letter of its type, for "(?aW)" and the like, or "a" for a bare
     * "(?a)", which keeps all of them; null where none does.
     */
    private function keepsToAscii(CharTypeNode $node, LintContext $context): ?string
    {
        // No modifier is "a": without it in force, no option of "a" stands
        // here. Otherwise read from the root with no modifier: a D or an S
        // found there is the one of "(?aD)" or "(?aS)", never /D or /S.
        if (!str_contains($context->activeFlags(), 'a')) {
            return null;
        }
        $root = $context->parents()[0] ?? $node;
        $inline = FlagScope::flagsAt($node, $root, '') ?? '';
        if (!str_contains($inline, 'a')) {
            return null;
        }

        $type = Ascii::upper($node->value);
        $letters = array_intersect(self::LETTERS, Bytes::split($inline));
        if ([] === $letters) {
            return 'a';
        }

        return \in_array($type, $letters, true) ? $type : null;
    }

    /**
     * The option group whose "a" option, of the key keepsToAscii() gives,
     * is the last one set before the shorthand, read as FlagScope reads
     * the flags: a scoped group for its content, a standalone one for what
     * follows it in its sequence and in the later branches.
     */
    private static function optionSetting(CharTypeNode $node, string $key, LintContext $context): ?GroupNode
    {
        return self::settersAt($node, $context->parents()[0] ?? $node, [])[$key] ?? null;
    }

    /**
     * @param array<string, GroupNode> $setters
     *
     * @return array<string, GroupNode>|null null when $target is not inside $node
     */
    private static function settersAt(NodeInterface $target, NodeInterface $node, array $setters): ?array
    {
        if ($node === $target) {
            return $setters;
        }

        if ($node instanceof GroupNode) {
            $scoped = GroupType::InlineFlags === $node->type && null !== $node->flags && !NodePredicates::isStandaloneInlineFlags($node);

            return self::settersAt($target, $node->child, $scoped ? self::setBy($node, $setters) : $setters);
        }

        foreach ($node->getChildren() as $child) {
            $found = self::settersAt($target, $child, $setters);
            if (null !== $found) {
                return $found;
            }

            $setters = self::settersAfter($child, $setters);
        }

        return null;
    }

    /**
     * @param array<string, GroupNode> $setters
     *
     * @return array<string, GroupNode>
     */
    private static function settersAfter(NodeInterface $node, array $setters): array
    {
        if ($node instanceof GroupNode && NodePredicates::isStandaloneInlineFlags($node)) {
            return self::setBy($node, $setters);
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $setters = self::settersAfter($child, $setters);
            }
        }

        return $setters;
    }

    /**
     * The setters once the group's options are set: "aW" for the W key, a
     * bare "a" for the a key.
     *
     * @param array<string, GroupNode> $setters
     *
     * @return array<string, GroupNode>
     */
    private static function setBy(GroupNode $group, array $setters): array
    {
        $set = explode('-', ltrim((string) $group->flags, '^'), 2)[0];
        for ($at = 0, $length = \strlen($set); $at < $length; $at++) {
            if ('a' !== $set[$at]) {
                continue;
            }

            $letter = $set[$at + 1] ?? '';
            $setters[\in_array($letter, self::LETTERS, true) ? $letter : 'a'] = $group;
        }

        return $setters;
    }

    /**
     * The options written without the one of the key: "iaW" without W is
     * "i", "aDaW" without W is "aD", "ai" without a is "i".
     */
    private static function without(string $flags, string $key): string
    {
        $parts = explode('-', $flags, 2);
        $set = $parts[0];
        $unset = $parts[1] ?? null;
        $kept = '';
        for ($at = 0, $length = \strlen($set); $at < $length; $at++) {
            $letter = 'a' === $set[$at] ? ($set[$at + 1] ?? '') : '';
            if (\in_array($letter, self::LETTERS, true)) {
                $kept .= $letter === $key ? '' : 'a'.$letter;
                $at++;
            } elseif ('a' !== $set[$at] || 'a' !== $key) {
                $kept .= $set[$at];
            }
        }

        return null === $unset ? $kept : $kept.'-'.$unset;
    }
}
