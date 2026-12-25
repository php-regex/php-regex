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

namespace PHPRegex\Automata\Transform;

use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\NodeWalker;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Parser\TraversalAction;

/**
 * A pattern written one way for every spelling PCRE2 compiles alike, to tell
 * a rewrite that changes the spelling alone from one that changes more.
 *
 * Two patterns have one form where they hold the same groups, choices,
 * repeats and items in the same order, but for the comments, a count of one,
 * the spelling of a reference and of a named group, and an item of one
 * character, which goes by the characters it takes: "[0-9]" is "\d", "[a]"
 * is "a", and without a verb nor UTF "(#|@)" is "([#@])". Under UTF an item
 * that takes a character past ASCII goes by its spelling. The modifiers are
 * no part of the form: a rewrite drops one only where nothing reads it, and
 * the "i" of a pattern the JIT may misread stays.
 *
 * @internal
 */
final class CompiledForm
{
    private string $written = '';

    private readonly bool $unicode;

    /**
     * Whether the pattern holds a verb, beside which the JIT from 10.43 on
     * tells a choice of single characters from a class, as it does under
     * UTF.
     */
    private bool $holdsAVerb = false;

    private readonly PatternPrinter $printer;

    /**
     * What each node takes, under the flags in effect there.
     *
     * @var \SplObjectStorage<NodeInterface, CharSetAnalyzer>
     */
    private readonly \SplObjectStorage $sets;

    private function __construct(RegexNode $regex, string $startOptions)
    {
        $this->unicode = str_contains($regex->flags, 'u') || str_contains($startOptions, 'UTF');
        $this->printer = PatternPrinter::asWritten();
        $this->sets = (new CharSetAnalyzer($regex->flags, $startOptions, true))->inForce($regex->pattern);
        NodeWalker::walk($regex->pattern, function (NodeInterface $node): ?TraversalAction {
            $this->holdsAVerb = $this->holdsAVerb || $node instanceof PcreVerbNode;

            return null;
        });
        $this->read($regex->pattern);
    }

    /**
     * @param string $startOptions those the pattern opens with, which a tree built again does not hold
     */
    public static function of(RegexNode $regex, string $startOptions): string
    {
        return (new self($regex, $startOptions))->written;
    }

    private function read(NodeInterface $node): void
    {
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $this->read($child);
            }
        } elseif ($node instanceof AlternationNode) {
            $this->readChoice($node);
        } elseif ($node instanceof GroupNode) {
            $this->write(\sprintf('group %s %s %s', $node->type->value, $node->name ?? '', $node->flags ?? ''));
            $this->read($node->child);
            $this->write(')');
        } elseif ($node instanceof QuantifierNode) {
            $this->readRepeat($node);
        } elseif ($node instanceof LiteralNode) {
            $utf = $this->unicode && mb_check_encoding($node->value, 'UTF-8');
            foreach ($utf ? mb_str_split($node->value, 1, 'UTF-8') : Bytes::split($node->value) as $character) {
                $this->readItem(new LiteralNode($character, 0, 0), $this->sets[$node] ?? null);
            }
        } elseif ($node instanceof BackrefNode) {
            $this->write('reference '.str_replace(['\\', 'g{', '}'], '', $node->ref));
        } elseif (!$node instanceof CommentNode) {
            $this->readItem($node, $this->sets[$node] ?? null);
        }
    }

    private function readChoice(AlternationNode $choice): void
    {
        $single = !$this->holdsAVerb && !$this->unicode;
        foreach ($choice->alternatives as $alternative) {
            $single = $single && self::isOneCharacter($alternative);
        }

        if ($single) {
            $this->readItem($choice, $this->sets[$choice] ?? null);

            return;
        }

        $this->write('choice of '.\count($choice->alternatives));
        foreach ($choice->alternatives as $alternative) {
            $this->read($alternative);
            $this->write('|');
        }
    }

    private function readRepeat(QuantifierNode $repeat): void
    {
        $bounds = $repeat->bounds;
        if (1 === $bounds?->min && 1 === $bounds->max) {
            $this->read($repeat->node);

            return;
        }

        // PCRE2 writes "\d{2,}" as "\d{2}", then "\d*", and "[0-9]{2,}" as
        // one item.
        $class = $repeat->node instanceof CharClassNode && !self::isWrittenAlone($repeat->node) && ($bounds->min ?? 0) > 1 ? ' of a class' : '';
        $this->write(\sprintf('repeat%s %s {%s,%s}', $class, $repeat->type->value, $bounds->min ?? '?', $bounds->max ?? ''));
        $this->read($repeat->node);
        $this->write(')');
    }

    /**
     * An item of one character by those it takes, any other as it is
     * written.
     */
    private function readItem(NodeInterface $item, ?CharSetAnalyzer $sets): void
    {
        $ranges = $item instanceof AlternationNode || self::isOneCharacter($item) ? array_values($sets?->firstChars($item)->ranges() ?? []) : [];
        $count = \count($ranges);
        if (0 === $count || ($this->unicode && $ranges[$count - 1][1] > 0x7F)) {
            $this->write('item '.$item->accept($this->printer));

            return;
        }

        $this->write((self::isWrittenAlone($item) ? 'character ' : 'characters ').json_encode($ranges));
    }

    /**
     * Whether the item is one character written alone, or a class of one,
     * negated or not, which PCRE2 compiles as the character. "[aa]" stays a
     * class.
     */
    private static function isWrittenAlone(NodeInterface $item): bool
    {
        $item = $item instanceof CharClassNode ? $item->expression : $item;

        return $item instanceof LiteralNode || $item instanceof CharLiteralNode || $item instanceof ControlCharNode;
    }

    private static function isOneCharacter(NodeInterface $item): bool
    {
        return ($item instanceof LiteralNode && 1 === \strlen($item->value)) || $item instanceof CharLiteralNode || $item instanceof ControlCharNode
            || $item instanceof CharClassNode || ($item instanceof CharTypeNode && !\in_array($item->value, ['R', 'X'], true));
    }

    private function write(string $item): void
    {
        $this->written .= \strlen($item).':'.$item;
    }
}
