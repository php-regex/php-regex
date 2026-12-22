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
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SequenceNode;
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
     * The letters an option of "a" names: "(?aD)" for \d, "(?aS)" for \s,
     * "(?aW)" for \w, "(?aP)" and "(?aT)" for the POSIX classes.
     */
    private const LETTERS = ['D', 'S', 'W', 'P', 'T'];

    /**
     * The letters of the shorthands, which a bare "(?a)" keeps to ASCII.
     */
    private const SHORTHANDS = ['D', 'S', 'W'];

    /**
     * Whether the pattern opens with "(*UCP)", read once per pattern.
     */
    private bool $ucp = false;

    /**
     * The option of "a" that keeps each shorthand of the pattern to ASCII,
     * and the group that sets it, once a shorthand asked for them.
     *
     * @var \WeakMap<CharTypeNode, array{string, GroupNode}>|null
     */
    private ?\WeakMap $keepers = null;

    public function begin(LintContext $context): void
    {
        $this->ucp = \in_array('UCP', StartOptions::items($context->pattern->source), true);
        $this->keepers = null;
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

        [$key, $option] = $this->keepsToAscii($node, $context) ?? [null, null];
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
     * The option of "a" that keeps the shorthand to ASCII where it stands,
     * and the group that sets it: the letter of its type, for "(?aW)" and
     * the like, or "a" for a bare "(?a)", which keeps all of them; null
     * where none does. The pattern is walked once, at its first shorthand.
     *
     * @return array{string, GroupNode}|null
     */
    private function keepsToAscii(CharTypeNode $node, LintContext $context): ?array
    {
        if (null === $this->keepers) {
            $this->keepers = new \WeakMap();
            self::readKeepers($context->parents()[0] ?? $node, [], $this->keepers);
        }

        return $this->keepers[$node] ?? null;
    }

    /**
     * Writes the option that keeps each shorthand under the node to ASCII,
     * read as FlagScope reads the flags: a scoped group sets its options
     * for its content, a standalone one for what follows it in its sequence
     * and in the later branches.
     *
     * @param array<string, array{string, GroupNode}>          $inForce the option in force for each of "D", "S" and "W"
     * @param \WeakMap<CharTypeNode, array{string, GroupNode}> $keepers
     */
    private static function readKeepers(NodeInterface $node, array $inForce, \WeakMap $keepers): void
    {
        if ($node instanceof CharTypeNode) {
            $keeper = $inForce[Ascii::upper($node->value)] ?? null;
            if (null !== $keeper) {
                $keepers[$node] = $keeper;
            }

            return;
        }

        if ($node instanceof GroupNode) {
            $scoped = GroupType::InlineFlags === $node->type && !NodePredicates::isStandaloneInlineFlags($node);
            self::readKeepers($node->child, $scoped ? self::setBy($node, $inForce) : $inForce, $keepers);

            return;
        }

        foreach ($node->getChildren() as $child) {
            self::readKeepers($child, $inForce, $keepers);
            $inForce = self::inForceAfter($child, $inForce);
        }
    }

    /**
     * @param array<string, array{string, GroupNode}> $inForce
     *
     * @return array<string, array{string, GroupNode}>
     */
    private static function inForceAfter(NodeInterface $node, array $inForce): array
    {
        if ($node instanceof GroupNode && NodePredicates::isStandaloneInlineFlags($node)) {
            return self::setBy($node, $inForce);
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $inForce = self::inForceAfter($child, $inForce);
            }
        }

        return $inForce;
    }

    /**
     * The options in force once the group's are set, then taken off: "aW"
     * is that of "\w", a bare "a" that of each shorthand, so that "(?a-aW)"
     * keeps "\d" and "\s" to ASCII and frees "\w". "(?^)", which resets the
     * other options, leaves them in force.
     *
     * @param array<string, array{string, GroupNode}> $inForce
     *
     * @return array<string, array{string, GroupNode}>
     */
    private static function setBy(GroupNode $group, array $inForce): array
    {
        $parts = explode('-', (string) $group->flags, 2);
        foreach (self::optionsOfA($parts[0]) as $key) {
            foreach ('a' === $key ? self::SHORTHANDS : [$key] as $type) {
                $inForce[$type] = [$key, $group];
            }
        }

        foreach (self::optionsOfA($parts[1] ?? '') as $key) {
            foreach ('a' === $key ? self::SHORTHANDS : [$key] as $type) {
                unset($inForce[$type]);
            }
        }

        return $inForce;
    }

    /**
     * The options of "a" among the letters, in order: "W" for "aW", "a" for
     * a bare one.
     *
     * @return list<string>
     */
    private static function optionsOfA(string $letters): array
    {
        $options = [];
        for ($at = 0, $length = \strlen($letters); $at < $length; $at++) {
            if ('a' === $letters[$at]) {
                $letter = $letters[$at + 1] ?? '';
                $options[] = \in_array($letter, self::LETTERS, true) ? $letter : 'a';
            }
        }

        return $options;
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
