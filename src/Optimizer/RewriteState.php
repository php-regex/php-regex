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

namespace PHPRegex\Optimizer;

use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Syntax\WordEdge;

/**
 * What every part of Rewriter shares about the pattern it rewrites.
 *
 * Rewriter walks the tree; ClassRewrites, MemberRewrites, RepeatRewrites,
 * AlternationRewrites, PossessiveRewrites and FlagRewrites each rewrite a
 * family of constructs for it. The modes the flags of the pattern set are
 * kept here, read again from each pattern visited whole, with the kinds of
 * rewrite made so far, which every part records, and the printer that
 * spells a node to compare it with another. A tree visited without its
 * pattern reads the modes of no flag.
 *
 * @internal
 */
final class RewriteState
{
    /**
     * Whether a character is a UTF-8 sequence: "u".
     */
    public bool $unicodeMode = false;

    /**
     * Whether it is one with "u" or by the option the pattern opens with,
     * "(*UTF)".
     */
    public bool $utf = false;

    /**
     * Whether "\d", "\s" and "\w" read Unicode properties: "/u", or
     * "(*UCP)".
     */
    public bool $unicodeProperties = false;

    /**
     * Whether "U" makes a plain quantifier lazy and "??" greedy.
     */
    public bool $lazyByDefault = false;

    /**
     * Whether a space between two items reads as nothing: "x".
     */
    public bool $extended = false;

    /**
     * Whether an inline flag stands anywhere in the pattern visited.
     */
    public bool $inlineFlags = false;

    /**
     * The flags of the pattern visited.
     */
    private string $flags = '';

    /**
     * The character sets of the nodes, built once a rewrite asks for them.
     */
    private ?CharSetAnalyzer $charSets = null;

    /**
     * The kinds of rewrite made, in the order first made.
     *
     * @var array<string, true>
     */
    private array $changes = [];

    private ?PatternPrinter $printer = null;

    /**
     * The pattern visited, and the printer opened on it once a rewrite asks
     * how a node is written there.
     */
    private ?RegexNode $pattern = null;

    private ?PatternPrinter $writer = null;

    /**
     * Reads the modes of a pattern about to be rewritten, and forgets the
     * rewrites made on the one before.
     *
     * @param bool $inlineFlags whether an inline flag stands anywhere in it
     */
    public function start(RegexNode $node, bool $inlineFlags): void
    {
        $this->flags = $node->flags;
        $this->pattern = $node;
        $this->writer = null;
        $this->unicodeMode = str_contains($node->flags, 'u');
        $this->utf = $this->unicodeMode || StartOptions::turnUtfOn($node->source ?? '');
        $this->unicodeProperties = UnicodeProperties::on($node);
        $this->charSets = null;
        $this->lazyByDefault = str_contains($node->flags, 'U');
        $this->extended = str_contains($node->flags, 'x');
        $this->inlineFlags = $inlineFlags;
        $this->changes = [];
    }

    /**
     * The character sets of the nodes, read under the outer flags of the
     * pattern visited.
     */
    public function charSets(): CharSetAnalyzer
    {
        return $this->charSets ??= new CharSetAnalyzer($this->flags);
    }

    /**
     * Records a kind of rewrite made.
     */
    public function changed(string $change): void
    {
        $this->changes[$change] = true;
    }

    /**
     * The kinds of rewrite made, each once, in the order first made.
     *
     * @return list<string>
     */
    public function changes(): array
    {
        return array_keys($this->changes);
    }

    /**
     * Whether the pattern visited writes the group as "[[:<:]]" or
     * "[[:>:]]", which hold no brackets.
     */
    public function isWordEdge(GroupNode $node): bool
    {
        return WordEdge::isGroup($node, $this->pattern?->source);
    }

    /**
     * The node as the rewrite writes it into the pattern visited: under its
     * delimiter and its modifiers, a part of the pattern in the author's
     * spelling or a shorter one.
     */
    public function written(NodeInterface $node): string
    {
        if (null === $this->writer) {
            $this->writer = PatternPrinter::shortened();
            if (null !== $this->pattern) {
                $this->writer->open($this->pattern);
            }
        }

        return $this->writer->part($node);
    }

    /**
     * The node in a spelling that depends on it alone, to tell two nodes
     * apart.
     */
    public function spelling(NodeInterface $node): string
    {
        $this->printer ??= PatternPrinter::asWritten();
        $this->printer->resetState();

        return $node->accept($this->printer);
    }
}
