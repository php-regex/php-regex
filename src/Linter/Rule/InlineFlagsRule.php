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

use PHPRegex\Linter\Rule\Support\AsciiOptions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects redundant inline flags and inline flags that override a global
 * modifier: a flag an inline group turned on and a later one turns off,
 * "(?i)abc(?-i)", overrides none.
 *
 * The two rule IDs interleave per flag; keeping them in one rule preserves
 * the historical emission order.
 *
 * @internal
 */
final class InlineFlagsRule extends AbstractLintRule
{
    public const ID_REDUNDANT = 'regex.lint.flag.redundant';

    public const ID_OVERRIDE = 'regex.lint.flag.override';

    public function getRuleIds(): array
    {
        return [self::ID_REDUNDANT, self::ID_OVERRIDE];
    }

    public function getNodeTypes(): array
    {
        return [GroupNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof GroupNode) {
            return [];
        }

        if (GroupType::InlineFlags !== $node->type || null === $node->flags) {
            return [];
        }

        $flags = (string) $node->flags;
        if ('' === $flags) {
            return [];
        }

        $resetAll = str_starts_with($flags, '^');
        if ($resetAll) {
            $flags = substr($flags, 1);
        }

        [$set, $unset] = str_contains($flags, '-')
            ? explode('-', $flags, 2)
            : [$flags, ''];

        // (?^ turns i, m, n, r, s and x off; U and J stay as they were.
        $baseFlags = $resetAll ? str_replace(['i', 'm', 'n', 'r', 's', 'x'], '', $context->activeFlags()) : $context->activeFlags();
        $issues = [];

        // "xx" is an option of its own, set by the letters together: a
        // second "x" adds nothing to read, "(?xx)" is redundant where xx is
        // in force already, and "(?x)" only where x is in force without it,
        // which it takes off.
        $extendedMore = str_contains($baseFlags, 'xx');
        // An option of "a" is read by the parts it sets, and named as it is
        // written: "(?aW)" is redundant after "(?a)", not after "(?aD)".
        $inForce = AsciiOptions::split($baseFlags);
        $setHere = [];
        $readX = false;
        foreach (AsciiOptions::split($set) as $flag) {
            if ('x' === $flag) {
                if ($readX) {
                    continue;
                }

                $readX = true;
                $flag = str_contains($set, 'xx') ? 'xx' : 'x';
            }

            $parts = AsciiOptions::parts($flag);
            $setHere += array_flip($parts);
            if ('xx' === $flag ? $extendedMore : [] === array_diff($parts, $inForce) && ('x' !== $flag || !$extendedMore)) {
                $issues[] = RuleViolation::at(
                    self::ID_REDUNDANT,
                    \sprintf("Inline flag '%s' in \"%s\"", $flag, SourceQuote::of($node, $context)),
                    $node->startPosition,
                    \sprintf(' is redundant; it is already %s.', $this->originOf($flag, $context, $resetAll)),
                    end: $node->getEndPosition(),
                );
            }
        }

        foreach (AsciiOptions::split($unset) as $flag) {
            $parts = AsciiOptions::parts($flag);
            // "(?a-aW)" takes off a part its own "a" sets: neither is
            // redundant.
            if ('a' === $flag[0] && [] !== array_intersect_key(array_flip($parts), $setHere)) {
                continue;
            }

            if ([] === array_intersect($parts, $inForce)) {
                $issues[] = RuleViolation::at(
                    self::ID_REDUNDANT,
                    \sprintf("Inline flag '-%s' in \"%s\"", $flag, SourceQuote::of($node, $context)),
                    $node->startPosition,
                    ' is redundant; the flag is not set at this position.',
                    \sprintf("Remove '-%s' from the inline flag group; it has no effect unless the flag is enabled first.", $flag),
                    end: $node->getEndPosition(),
                );
            } elseif ($this->isModifier($flag, $context)) {
                // A flag an inline group turned on, "(?i)abc(?-i)", is
                // turned off as "(?i:abc)" reads: no modifier is overridden.
                $issues[] = RuleViolation::at(
                    self::ID_OVERRIDE,
                    \sprintf("Inline flag '-%s' in \"%s\"", $flag, SourceQuote::of($node, $context)),
                    $node->startPosition,
                    ' overrides a flag set globally.',
                    \sprintf("The '%1\$s' modifier after the closing delimiter sets the flag for the whole pattern, and '-%1\$s' turns it off here: drop the modifier and set '%1\$s' only on the groups that need it, as \"(?%1\$s:...)\".", $flag),
                    end: $node->getEndPosition(),
                );
            }
        }

        return $issues;
    }

    /**
     * Tell apart a flag inherited from the pattern modifiers and one enabled
     * by an inline flag group earlier in the pattern.
     */
    private function originOf(string $flag, LintContext $context, bool $resetAll): string
    {
        return (!$resetAll || !str_contains('imnrsx', $flag)) && $this->isModifier($flag, $context)
            ? 'set globally'
            : 'set by an earlier inline flag group';
    }

    /**
     * Whether the flag is a modifier of the pattern, written after its
     * closing delimiter.
     */
    private function isModifier(string $flag, LintContext $context): bool
    {
        return str_contains(NodePredicates::modifierFlags($context->pattern->flags), $flag);
    }
}
