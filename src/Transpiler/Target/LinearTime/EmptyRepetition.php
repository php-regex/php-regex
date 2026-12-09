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

namespace PHPRegex\Transpiler\Target\LinearTime;

use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;

/**
 * Where the linear-time engines repeat otherwise than PCRE, found once a
 * pattern is printed for one.
 *
 * Under a repeat without bound, "*", "+" or "{n,}", they never take a
 * repetition that matches empty once one has matched, where PCRE takes it
 * and stops: "(a?)+" on "a" captures the empty string in PCRE and "a" in
 * Go and in Rust, and "(?:a??b?)*" matches "b" in "ba" in PCRE, where the
 * engines go on to the "a". The two agree where the empty repetition sets
 * no group and is tried after every longer one: PCRE then stops where the
 * engines leave the repeat, in the same state.
 *
 * A repeat with a bound is written out by the engines, one item after the
 * other, and takes an empty repetition as PCRE does.
 *
 * The lookarounds and the backreferences have been refused by then, but
 * for a lookaround under a repeat that may leave it out: it is left out of
 * the pattern written, and the repeats inside it are read as greedy.
 *
 * @internal
 */
final class EmptyRepetition
{
    /**
     * @var array<int, bool> whether each node read so far may match empty, keyed by its object id
     */
    private array $emptyNodes = [];

    /**
     * @param array<int, bool> $lazyRepeats whether each repeat is lazy where it stands, keyed by its object id
     */
    private function __construct(private readonly array $lazyRepeats) {}

    /**
     * The first repeat the engines read otherwise, with the reason, or
     * null when there is none.
     *
     * @param array<int, bool> $lazyRepeats whether each repeat printed is lazy where it stands, U swapping greedy and lazy in its scope alone, keyed by its object id
     *
     * @return array{string, NodeInterface}|null
     */
    public static function firstDivergence(RegexNode $ast, LinearTimeEngine $engine, array $lazyRepeats): ?array
    {
        return (new self($lazyRepeats))->walk($ast->pattern, $engine);
    }

    /**
     * @return array{string, NodeInterface}|null
     */
    private function walk(NodeInterface $node, LinearTimeEngine $engine): ?array
    {
        foreach ($node->getChildren() as $child) {
            $found = $this->walk($child, $engine);
            if (null !== $found) {
                return $found;
            }
        }

        if (!$node instanceof QuantifierNode || null === $node->bounds || null !== $node->bounds->max || !$this->matchesEmpty($node->node)) {
            return null;
        }

        if ($this->setsGroupWhenEmpty($node->node)) {
            return ['A capturing group in a repetition without bound that may match empty cannot be carried into '.$engine->label().': PCRE takes an empty repetition and the groups it sets, '.$engine->label().' never does.', $node];
        }

        if ($this->prefersEmpty($node->node)) {
            return ['A repetition without bound that may match empty before it tries a longer match cannot be carried into '.$engine->label().': PCRE takes the empty repetition and stops, '.$engine->label().' goes on to the longer one.', $node];
        }

        return null;
    }

    /**
     * Whether the node may try an empty match before a longer one where it
     * stands: a lazy repetition that may be left out, an alternative that
     * may match empty ahead of one that may take a character, or an item
     * of a sequence that does either where the whole sequence may match
     * empty. U swaps greedy and lazy where it is in force, as the printer
     * read it; a repeat it did not print is read as greedy. A class is one
     * character, whatever it holds.
     */
    private function prefersEmpty(NodeInterface $node): bool
    {
        return match (true) {
            $node instanceof QuantifierNode => (($this->lazyRepeats[spl_object_id($node)] ?? false) && 0 === $node->bounds?->min) || $this->prefersEmpty($node->node),
            $node instanceof AlternationNode => $this->hasEmptyAlternativeFirst($node),
            $node instanceof SequenceNode => $this->matchesEmpty($node) && [] !== array_filter($node->children, $this->prefersEmpty(...)),
            $node instanceof GroupNode => $this->prefersEmpty($node->child),
            default => false,
        };
    }

    /**
     * Whether an alternative tries empty first, or may match empty ahead
     * of one that may take a character. Read from the last: one that never
     * takes a character matches empty, so the one read just before tells
     * whether any after it takes one.
     */
    private function hasEmptyAlternativeFirst(AlternationNode $node): bool
    {
        $takesACharacterAfter = false;
        foreach (array_reverse($node->alternatives) as $alternative) {
            if ($this->prefersEmpty($alternative) || ($takesACharacterAfter && $this->matchesEmpty($alternative))) {
                return true;
            }

            $takesACharacterAfter = self::consumes($alternative);
        }

        return false;
    }

    /**
     * Whether the node may match empty with a capturing group set: a group
     * that may match empty, in a sequence that may as a whole. A repeat of
     * no time sets none.
     */
    private function setsGroupWhenEmpty(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && (GroupType::Capturing === $node->type || GroupType::Named === $node->type) && $this->matchesEmpty($node->child)) {
            return true;
        }

        if (($node instanceof SequenceNode && !$this->matchesEmpty($node)) || ($node instanceof QuantifierNode && 0 === $node->bounds?->max)) {
            return false;
        }

        foreach ($node->getChildren() as $child) {
            if ($this->setsGroupWhenEmpty($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the node may match the empty string; anything not read as a
     * character, an assertion among them, is taken to. Each node is read
     * once, however many repeats hold it.
     */
    private function matchesEmpty(NodeInterface $node): bool
    {
        return $this->emptyNodes[spl_object_id($node)] ??= match (true) {
            $node instanceof LiteralNode => '' === $node->value,
            $node instanceof SequenceNode => [] === array_filter($node->children, fn (NodeInterface $child): bool => !$this->matchesEmpty($child)),
            $node instanceof AlternationNode => [] !== array_filter($node->alternatives, $this->matchesEmpty(...)),
            $node instanceof QuantifierNode => 0 === $node->bounds?->min || $this->matchesEmpty($node->node),
            $node instanceof GroupNode => $this->matchesEmpty($node->child),
            $node instanceof CharClassNode, $node instanceof CharTypeNode, $node instanceof DotNode, $node instanceof CharLiteralNode,
            $node instanceof UnicodePropNode, $node instanceof ControlCharNode => false,
            default => true,
        };
    }

    /**
     * Whether the node may match a character: anything not read as an
     * assertion or the empty string is taken to.
     */
    private static function consumes(NodeInterface $node): bool
    {
        return match (true) {
            $node instanceof LiteralNode => '' !== $node->value,
            $node instanceof SequenceNode => [] !== array_filter($node->children, self::consumes(...)),
            $node instanceof AlternationNode => [] !== array_filter($node->alternatives, self::consumes(...)),
            $node instanceof QuantifierNode => 0 !== $node->bounds?->max && self::consumes($node->node),
            $node instanceof GroupNode => self::consumes($node->child),
            $node instanceof AnchorNode, $node instanceof AssertionNode, $node instanceof CommentNode => false,
            default => true,
        };
    }
}
