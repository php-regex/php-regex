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

namespace PHPRegex\Parser\Syntax;

use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;

/**
 * "[[:<:]]" and "[[:>:]]", the edges of a word, which PCRE2 reads as a "\b"
 * and a lookaround on "\w". The tree holds them as a group of the two, which
 * only the source tells from one written so.
 *
 * @internal
 */
final class WordEdge
{
    private function __construct()
    {
    }

    /**
     * The source of a pattern that writes "[[:<:]]" or "[[:>:]]", null for any
     * other: a tree made from the pattern tells its edges by it, and without
     * it says "\w" where an edge looks at a word character no option narrows.
     */
    public static function sourceOf(RegexNode $node): ?string
    {
        $source = $node->source ?? '';

        return false !== strpos($source, '[[:<:]]') || false !== strpos($source, '[[:>:]]') ? $source : null;
    }

    /**
     * Whether the group is "[[:<:]]" or "[[:>:]]" as the source writes it,
     * with or without a quantifier on its lookaround: PCRE2 compiles the
     * "\b" and the lookaround it reads there, and no brackets around them.
     * A tree the source does not spell so is a group, as it is printed.
     */
    public static function isGroup(GroupNode $node, ?string $source): bool
    {
        return null !== $source && GroupType::NonCapturing() === $node->type && $node->child instanceof SequenceNode
            && \in_array(substr($source, $node->startPosition, 7), ['[[:<:]]', '[[:>:]]'], true);
    }

    /**
     * Whether the node is the "\w" "[[:<:]]" or "[[:>:]]" looks at, as the
     * parser builds it from $source, two bytes into the edge. Under Unicode
     * properties PCRE2 writes "\p{Xwd}" there, which no ASCII option
     * narrows: "(?aW)" keeps the "\b" of an edge to ASCII, and not its look
     * (pcre2_compile.c). Without them the look is "\w", which no ASCII
     * option narrows either.
     */
    public static function isLook(CharTypeNode $node, ?string $source): bool
    {
        return null !== $source && 'w' === $node->value && $node->startPosition >= 2
            && \in_array(substr($source, $node->startPosition - 2, 7), ['[[:<:]]', '[[:>:]]'], true);
    }
}
