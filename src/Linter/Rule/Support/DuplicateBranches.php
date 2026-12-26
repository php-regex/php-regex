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
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;

/**
 * The branches of an alternation written twice, read with the same flags:
 * every rule that names a branch leaves them to DuplicateDisjunctionRule.
 *
 * @internal
 */
final class DuplicateBranches
{
    private function __construct() {}

    /**
     * The index of each branch written again, with that of the branch it
     * repeats. An empty branch is left out, and so is one that holds a
     * capturing group or a reference. None is named where a call runs a
     * repeat, or where the JIT may take a branch an atomic group never
     * tried: PCRE2 then reads the pattern by how the whole of it is written.
     *
     * @return array<int, int>
     */
    public static function in(AlternationNode $node, LintContext $context): array
    {
        if ($context->aCallRunsARepeat($node) || $context->theJitMayTakeABranchNotTried($node)) {
            return [];
        }

        $seen = $again = [];
        // A standalone setting in a branch holds for the branches after it:
        // a branch is read with the flags in effect where it starts.
        $flags = $context->flagsAtEachChild($node);

        foreach ($node->alternatives as $index => $alt) {
            if (NodePredicates::isSyntacticallyEmptyAlternative($alt)) {
                continue;
            }

            if (self::holdsAGroupOrAReference($alt)) {
                continue;
            }

            $signature = $alt->accept(PatternPrinter::asWritten());
            [$readWith, $settings] = self::flagsItReadsWith($alt, $flags[$index] ?? '');
            // The settings at its head are read into its flags: "a" after
            // "(?i)a" reads as that branch does.
            $read = $readWith."\0".(str_starts_with($signature, $settings) ? substr($signature, \strlen($settings)) : $signature);
            // Each branch written again, and read with the same flags, is
            // one, unless a setting in it reaches the branches after it,
            // which read otherwise without it.
            if (isset($seen[$read]) && (!isset($flags[$index + 1]) || $flags[$index + 1] === ($flags[$index] ?? ''))) {
                $again[$index] = $seen[$read];

                continue;
            }

            $seen[$read] = $index;
        }

        return $again;
    }

    /**
     * The flags a branch reads its first item with: those in effect where
     * it starts, changed by the standalone settings written at its head,
     * so "(?x)a" reads the same after a branch that sets x as before it;
     * then those settings, printed.
     *
     * @return array{string, string}
     */
    private static function flagsItReadsWith(NodeInterface $alt, string $flags): array
    {
        $settings = '';
        foreach ($alt instanceof SequenceNode ? $alt->children : [$alt] as $child) {
            if (!NodePredicates::isStandaloneInlineFlagsGroup($child)) {
                break;
            }

            $flags = FlagScope::flagsAfter($child, $flags);
            $settings .= $child->accept(PatternPrinter::asWritten());
        }

        return [$flags, $settings];
    }

    private static function holdsAGroupOrAReference(NodeInterface $node): bool
    {
        if ($node instanceof BackrefNode) {
            return true;
        }

        if ($node instanceof GroupNode) {
            if (GroupType::BranchReset === $node->type
                || GroupType::Capturing === $node->type
                || GroupType::Named === $node->type
            ) {
                return true;
            }

            return self::holdsAGroupOrAReference($node->child);
        }

        $children = match (true) {
            $node instanceof AlternationNode => $node->alternatives,
            $node instanceof SequenceNode => $node->children,
            $node instanceof QuantifierNode => [$node->node],
            $node instanceof ConditionalNode => [$node->condition, $node->yes, $node->no],
            $node instanceof DefineNode => [$node->content],
            $node instanceof CharClassNode => [$node->expression],
            $node instanceof RangeNode => [$node->start, $node->end],
            default => [],
        };
        foreach ($children as $child) {
            if (self::holdsAGroupOrAReference($child)) {
                return true;
            }
        }

        return false;
    }
}
