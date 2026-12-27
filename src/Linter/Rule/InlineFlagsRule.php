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
        $applied = NodePredicates::applyInlineFlags($baseFlags, $flags);
        $after = AsciiOptions::split($applied);

        // What the findings so far say to remove, and whether some more can
        // go with it. "i" changes nothing in "(?xix-i)", but the two "x" it
        // keeps apart are "xx" without it.
        $gone = [];
        $canGo = static function (array $options) use (&$gone, $baseFlags, $set, $unset, $applied): bool {
            $removed = [...$gone, ...$options];
            if (!self::sameFlags($applied, NodePredicates::applyInlineFlags($baseFlags, self::without($set, $removed, '').'-'.self::without($unset, $removed, '-')))) {
                return false;
            }

            $gone = $removed;

            return true;
        };
        $set = self::partsByOption($set, str_contains($set, 'xx') ? 'xx' : 'x');
        $unset = self::partsByOption($unset, 'x');
        $together = self::offBeforeAndAfter($set, $unset, $inForce, $after);

        foreach ($set as $flag => $parts) {
            if ('xx' === $flag ? $extendedMore : [] === array_diff($parts, $inForce) && ('x' !== $flag || !$extendedMore)) {
                if (!$canGo([$flag])) {
                    continue;
                }

                $issues[] = RuleViolation::at(
                    self::ID_REDUNDANT,
                    \sprintf("Inline flag '%s' in \"%s\"", $flag, SourceQuote::of($node, $context)),
                    $node->startPosition,
                    \sprintf(' is redundant; it is already %s.', $this->originOf($flag, $context, $resetAll)),
                    end: $node->getEndPosition(),
                );
            } elseif ([] === array_intersect($parts, $after) && !\in_array($flag, array_merge([], ...array_values($together)), true)) {
                if (!$canGo([$flag])) {
                    continue;
                }

                // "(?x)(?xx-x)" turns x off, with or without its "xx".
                $by = array_keys(array_filter($unset, static fn (array $off): bool => [] !== array_intersect($parts, $off)));
                $issues[] = RuleViolation::at(
                    self::ID_REDUNDANT,
                    \sprintf("Inline flag '%s' in \"%s\"", $flag, SourceQuote::of($node, $context)),
                    $node->startPosition,
                    \sprintf(' is redundant; %s in the same group %s it off.', self::enumerate([], $by), 1 === \count($by) ? 'turns' : 'turn'),
                    end: $node->getEndPosition(),
                );
            }
        }

        foreach ($unset as $flag => $parts) {
            if (isset($together[$flag])) {
                if (!$canGo([...$together[$flag], '-'.$flag])) {
                    continue;
                }

                $named = self::enumerate($together[$flag], [$flag]);
                $issues[] = RuleViolation::at(
                    self::ID_REDUNDANT,
                    \sprintf('Inline flags %s in "%s"', $named, SourceQuote::of($node, $context)),
                    $node->startPosition,
                    1 === \count($together[$flag])
                        ? ' are redundant; the group sets the flag and turns it off, and it was off before.'
                        : ' are redundant; the group sets the flags and turns them off, and they were off before.',
                    \sprintf('Remove %s from the inline flag group; together they change nothing.', $named),
                    end: $node->getEndPosition(),
                );
            } elseif ([] === array_intersect($parts, $inForce)) {
                // "(?a-aW)" takes off a part its own "a" sets: neither is
                // redundant.
                if ([] !== array_intersect($parts, array_merge([], ...array_values($set))) || !$canGo(['-'.$flag])) {
                    continue;
                }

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
                // Without the modifier the pattern is compiled otherwise,
                // which the JIT may misread (see LintContext::jitMayMisread()).
                $issues[] = RuleViolation::at(
                    self::ID_OVERRIDE,
                    \sprintf("Inline flag '-%s' in \"%s\"", $flag, SourceQuote::of($node, $context)),
                    $node->startPosition,
                    ' overrides a flag set globally.',
                    $context->jitMayMisread($node) ? null : \sprintf("The '%1\$s' modifier after the closing delimiter sets the flag for the whole pattern, and '-%1\$s' turns it off here: drop the modifier and set '%1\$s' only on the groups that need it, as \"(?%1\$s:...)\".", $flag),
                    end: $node->getEndPosition(),
                );
            }
        }

        return $issues;
    }

    /**
     * The letters of a group, before its hyphen or after it, without some of
     * the options it writes.
     *
     * @param list<string> $removed the options, those after the hyphen with theirs; "xx" is every "x"
     * @param string       $sign    "-" for the letters after the hyphen
     */
    private static function without(string $letters, array $removed, string $sign): string
    {
        return implode('', array_filter(
            AsciiOptions::split($letters),
            static fn (string $option): bool => !\in_array($sign.$option, $removed, true) && ('x' !== $option || !\in_array($sign.'xx', $removed, true)),
        ));
    }

    /**
     * Whether two sets of flags in force are the same, "xx" told from "x".
     */
    private static function sameFlags(string $flags, string $others): bool
    {
        $flags = AsciiOptions::split($flags);
        $others = AsciiOptions::split($others);
        sort($flags);
        sort($others);

        return $flags === $others;
    }

    /**
     * The options written in some letters, each once, with the parts it
     * sets or takes off.
     *
     * @param string $extended the name of the letters "x", which are one option however many there are
     *
     * @return array<string, list<string>>
     */
    private static function partsByOption(string $letters, string $extended): array
    {
        $options = [];
        foreach (AsciiOptions::split($letters) as $option) {
            $options['x' === $option ? $extended : $option] = AsciiOptions::parts($option);
        }

        return $options;
    }

    /**
     * The options a group sets and takes off itself, by the unset one that
     * does, where it takes off nothing else: "(?i-i)" where i was off, and
     * "(?aDaW-a)", change nothing, though neither "-i" nor "-a" can go
     * alone.
     *
     * @param array<string, list<string>> $set
     * @param array<string, list<string>> $unset
     * @param list<string>                $before the options in force before the group
     * @param list<string>                $after  those in force after it
     *
     * @return array<string, list<string>>
     */
    private static function offBeforeAndAfter(array $set, array $unset, array $before, array $after): array
    {
        $together = [];
        foreach ($unset as $flag => $parts) {
            $own = array_filter($set, static fn (array $theirs): bool => [] === array_diff($theirs, $parts) && [] === array_intersect($theirs, $after));
            $others = array_merge($before, ...array_values(array_diff_key($set, $own)));
            if ([] !== $own && [] === array_intersect($parts, $others)) {
                $together[$flag] = array_keys($own);
            }
        }

        return $together;
    }

    /**
     * Names the options a group sets, then those it takes off: "'aD', 'aW'
     * and '-a'".
     *
     * @param list<string> $set
     * @param list<string> $unset
     */
    private static function enumerate(array $set, array $unset): string
    {
        $named = [
            ...array_map(static fn (string $flag): string => "'".$flag."'", $set),
            ...array_map(static fn (string $flag): string => "'-".$flag."'", $unset),
        ];
        $last = (string) array_pop($named);

        return [] === $named ? $last : implode(', ', $named).' and '.$last;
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
