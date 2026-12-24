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

namespace PHPRegex\Generator;

use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\RegexParser;

/**
 * A pattern written so that PCRE2's interpreter, which alone is given a
 * drawn string, reads its skips as the JIT does. The two differ twice.
 *
 * A "(*SKIP:NAME)" backtracked onto where a "(*MARK:NAME)" was met moves
 * the search to that mark in both. Where none was, the JIT passes over it,
 * and the interpreter starts the attempt again without the skips it ran so
 * far: an anchored pattern has no second attempt, and fails; another passes
 * over a skip whose mark was met, with the others. In a negative
 * lookaround, in the lookaround a condition asks and in a group a call
 * runs, the JIT ends that part alone, the mark met or not, as "(*PRUNE)"
 * does there. The condition "(?(R)" tells a call from the group itself.
 *
 * Under the "A" modifier, the JIT goes on from where a skip moves the
 * search, named or not, and the interpreter tries the first start alone.
 *
 * @internal
 */
final class SkipsUnderTheJit
{
    /**
     * What a skip the JIT passes over is written as: nothing, and in a call
     * the end of that call.
     */
    private const PASSED_OVER = '(?(R)(*PRUNE))';

    /**
     * @param string|null $pattern    the pattern as the JIT reads its skips, or, where it is not exact, one that
     *                                matches every string the JIT matches; null where neither can be written
     * @param bool        $exact      whether it matches those strings alone: no skip of it may move the search
     * @param bool        $everyStart whether it is searched at every start, where the "A" modifier ties the pattern
     *                                to the first
     * @param string|null $unmoved    where it is searched at every start, a pattern that matches where the first one
     *                                was given up without a skip, so that the JIT tries no other: every skip ends the
     *                                attempt, and an empty branch stands last; null where it is not written
     */
    private function __construct(
        public readonly ?string $pattern,
        public readonly bool $exact = false,
        public readonly bool $everyStart = false,
        public readonly ?string $unmoved = null,
    ) {}

    /**
     * What the JIT makes of the skips of the pattern; null where it runs
     * none the interpreter reads otherwise.
     */
    public static function of(string $regex, RegexParser $parser): ?self
    {
        if (!str_contains($regex, '(*SKIP')) {
            return null;
        }

        try {
            $tree = $parser->parse($regex);
        } catch (RegexException) {
            return new self(null);
        }

        $verbs = [];
        $marks = [];
        // "(?(R)" asks for a group of that name where there is one.
        $groupNamedR = false;
        self::collect($tree->pattern, false, $verbs, $marks, $groupNamedR);

        $named = false;
        $moves = false;
        $anchored = str_contains($tree->flags, 'A');
        foreach ($verbs as [$verb, $closed]) {
            if (self::skipsToAName($verb)) {
                $named = true;
                $moves = $moves || (!$closed && isset($marks[$verb->argument ?? '']));
            } else {
                $moves = $moves || ('SKIP' === $verb->name && !$closed && $anchored);
            }
        }
        if (!$named && !$moves) {
            return null;
        }
        if ($groupNamedR) {
            return new self(null);
        }

        // A skip that moves the search ends the attempt: passed over, it
        // leaves the pattern the matches it had, and more, at every start
        // the search may move to. A verb met after it, which would end a
        // search the skip moves on, ends the attempt alone.
        $texts = [];
        $ended = [];
        foreach ($verbs as [$verb, $closed]) {
            $ended[$verb->startPosition] = [$verb->endPosition, '(*PRUNE)'];
            $text = match (true) {
                self::skipsToAName($verb) => $closed ? '(*PRUNE)' : self::PASSED_OVER,
                $moves => '(*PRUNE)',
                default => null,
            };
            if (null !== $text) {
                $texts[$verb->startPosition] = [$verb->endPosition, $text];
            }
        }

        $written = ClassesOfTheTarget::spliced($regex, $tree, $texts);
        if (null === $written || !$moves || !$anchored) {
            return new self($written, null !== $written && !$moves);
        }

        [$body, $modifiers] = self::cut($written);

        return new self($body.str_replace('A', '', $modifiers), false, true, self::withAnEmptyBranch(ClassesOfTheTarget::spliced($regex, $tree, $ended)));
    }

    /**
     * The pattern with an empty branch last: null where one written at its
     * end may be read as something else, in a comment, in a quote or as the
     * delimiter.
     */
    private static function withAnEmptyBranch(?string $regex): ?string
    {
        if (null === $regex || str_contains($regex, '#') || str_contains($regex, '\Q')) {
            return null;
        }

        [$body, $modifiers] = self::cut($regex);
        $delimiter = substr($body, -1);

        return '|' === $delimiter ? null : substr($body, 0, -1).'|'.$delimiter.$modifiers;
    }

    /**
     * A delimited pattern cut past its closing delimiter: PHP allows
     * letters, spaces and line ends after it.
     *
     * @return array{0: string, 1: string}
     */
    private static function cut(string $regex): array
    {
        $closesAt = \strlen(rtrim($regex, "a..zA..Z \r\n"));

        return [substr($regex, 0, $closesAt), substr($regex, $closesAt)];
    }

    /**
     * Whether the verb is a "(*SKIP:NAME)": PCRE2 reads "(*SKIP:)", whose
     * name is empty, as "(*SKIP)".
     */
    private static function skipsToAName(PcreVerbNode $verb): bool
    {
        return 'SKIP' === $verb->name && !\in_array($verb->argument, [null, ''], true);
    }

    /**
     * The verbs of a tree that end a search or move it, each with whether
     * it stands in a part the JIT ends alone, and the names its marks set.
     *
     * @param list<array{PcreVerbNode, bool}> $verbs
     * @param array<int|string, true>         $marks
     */
    private static function collect(NodeInterface $node, bool $closed, array &$verbs, array &$marks, bool &$groupNamedR): void
    {
        if ($node instanceof PcreVerbNode) {
            if ('MARK' === $node->name) {
                $marks[$node->argument ?? ''] = true;
            } elseif ('SKIP' === $node->name || 'COMMIT' === $node->name) {
                $verbs[] = [$node, $closed];
            }
        }

        if ($node instanceof GroupNode) {
            $groupNamedR = $groupNamedR || 'R' === $node->name;
            $closed = $closed || GroupType::LookaheadNegative === $node->type || GroupType::LookbehindNegative === $node->type;
        }

        foreach ($node->getChildren() as $child) {
            self::collect($child, $closed || ($node instanceof ConditionalNode && $child === $node->condition), $verbs, $marks, $groupNamedR);
        }
    }
}
