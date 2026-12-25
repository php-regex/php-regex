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

use PHPRegex\Automata\Transform\JitEarlyFail;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SequenceNode;

/**
 * Whether the JIT of the target loses a match once the edit a rule gives is
 * made (see JitEarlyFail): before PCRE2 10.43 "/(?:19|1)(?:\d)+99/" finds
 * "1999", and "/(?:19|1)\d+99/" nothing.
 *
 * @internal
 */
final class JitEdits
{
    /**
     * Each pattern asked about, read for the edits, kept as long as its tree
     * is: a rule asks at each item it would report, and reading it walks the
     * whole pattern.
     *
     * @var \WeakMap<NodeInterface, JitEarlyFail>|null
     */
    private static ?\WeakMap $read = null;

    private function __construct() {}

    /**
     * Whether the item, a group, a repeat of one or a reference to an empty
     * one, keeps a match its removal, or one character repeated written in
     * its place, would lose.
     *
     * @param NodeInterface|null $checked the node the rule checks, when it is not the item
     */
    public static function needsTheItem(GroupNode|QuantifierNode|BackrefNode $item, LintContext $context, ?NodeInterface $checked = null): bool
    {
        return self::read($checked ?? $item, $context)?->needsTheItemAt($item->getStartPosition()) ?? false;
    }

    /**
     * Whether the run of one character, in the sequence the rule checks,
     * keeps a match the repeat after it would lose in its place, or after
     * the fewest characters the run takes: "\d?" in "/(?:19|1)\d?\d*99/".
     */
    public static function needsTheRun(QuantifierNode $run, SequenceNode $checked, LintContext $context): bool
    {
        $read = self::read($checked, $context);

        return null !== $read && ($read->needsTheRunAt($run->getStartPosition()) || $read->needsTheItemAt($run->getStartPosition()));
    }

    /**
     * Whether the items the rule takes out together, for a reason the
     * pattern does not show, keep a match the pattern would lose without
     * them: "(9??)" in "/(?:19|1)(9??)\d+99/". Each call reads the pattern
     * again: a rule asks a bounded number of times.
     *
     * @param non-empty-list<NodeInterface> $items
     */
    public static function needsOneOf(array $items, NodeInterface $checked, LintContext $context): bool
    {
        $read = self::read($checked, $context);

        return null !== $read
            && JitEarlyFail::ofEdits($context->parents()[0] ?? $checked, $context->pattern->flags, $items)->misreadsMoreThan($read);
    }

    /**
     * The pattern the node the rule checks stands in, or null where the JIT
     * of the target loses none.
     */
    private static function read(NodeInterface $checked, LintContext $context): ?JitEarlyFail
    {
        if (!JitEarlyFail::mayMisread($context->target)) {
            return null;
        }

        $pattern = $context->parents()[0] ?? $checked;
        self::$read ??= new \WeakMap();

        return self::$read[$pattern] ??= JitEarlyFail::ofEdits($pattern, $context->pattern->flags);
    }
}
