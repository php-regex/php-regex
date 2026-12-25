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
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Text\Bytes;

/**
 * Where the repeats of a pattern stand, to find one again in a rewrite of
 * it, whose nodes are others and whose offsets moved.
 *
 * The mark of a repeat holds all the pattern writes before it, the
 * alternatives before its own included, how many alternatives each choice
 * around it has, and the repeat itself. Two patterns give one mark where
 * they write that alike, but for the brackets that only group, a count of
 * one, the comments, and an ASCII character or a class of them, which goes
 * by the characters it takes: "[0-9]" is "\d". A repeat the rewrite moved
 * or wrote otherwise has another mark, and is not found. The modifiers are
 * no part of it: a rewrite drops one only where nothing reads it.
 *
 * @internal
 */
final class RepeatPlaces
{
    /**
     * @var array<string, true>
     */
    private array $marks = [];

    private readonly \HashContext $written;

    private readonly PatternPrinter $printer;

    /**
     * @param array<int, string>                                $repeats what to mark, by node, with what else tells each apart
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer> $sets
     */
    private function __construct(private readonly array $repeats, private readonly \SplObjectStorage $sets)
    {
        $this->written = hash_init('sha256');
        $this->printer = PatternPrinter::asWritten();
    }

    /**
     * The marks of the repeats named.
     *
     * @param array<int, string> $repeats      by node, each with what else tells it apart
     * @param string             $startOptions those the pattern opens with, which a tree built again does not hold
     *
     * @return array<string, true>
     */
    public static function of(RegexNode $regex, array $repeats, string $startOptions): array
    {
        $places = new self($repeats, (new CharSetAnalyzer($regex->flags, $startOptions, true))->inForce($regex->pattern));
        $places->read($regex->pattern);

        return $places->marks;
    }

    private function read(NodeInterface $node): void
    {
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $this->read($child);
            }
        } elseif ($node instanceof AlternationNode) {
            $this->write('choice of '.\count($node->alternatives));
            foreach ($node->alternatives as $alternative) {
                $this->read($alternative);
                $this->write('|');
            }
        } elseif ($node instanceof GroupNode) {
            $this->readGroup($node);
        } elseif ($node instanceof QuantifierNode) {
            $this->readRepeat($node);
        } elseif ($node instanceof LiteralNode) {
            $utf = mb_check_encoding($node->value, 'UTF-8');
            foreach ($utf ? mb_str_split($node->value, 1, 'UTF-8') : Bytes::split($node->value) as $character) {
                $this->readCharacter(new LiteralNode($character, 0, 0), $this->sets[$node] ?? null);
            }
        } elseif (!$node instanceof CommentNode) {
            $this->readCharacter($node, $this->sets[$node] ?? null);
        }
    }

    private function readGroup(GroupNode $group): void
    {
        if (GroupType::NonCapturing === $group->type) {
            $this->read($group->child);

            return;
        }

        $this->write('group '.$group->type->value.' '.($group->flags ?? ''));
        $this->read($group->child);
        $this->write(')');
    }

    private function readRepeat(QuantifierNode $repeat): void
    {
        $bounds = $repeat->bounds;
        if (1 === $bounds?->min && 1 === $bounds->max) {
            $this->read($repeat->node);

            return;
        }

        $this->write(\sprintf('repeat %s {%s,%s}', $repeat->type->value, $bounds->min ?? '?', $bounds->max ?? ''));
        $this->read($repeat->node);
        $this->write(')');

        $apart = $this->repeats[spl_object_id($repeat)] ?? null;
        if (null !== $apart) {
            $this->marks[hash_final(hash_copy($this->written)).$apart] = true;
        }
    }

    /**
     * An item of one character by those it takes, any other as it is
     * written.
     */
    private function readCharacter(NodeInterface $item, ?CharSetAnalyzer $sets): void
    {
        $reads = $item instanceof LiteralNode || $item instanceof CharLiteralNode || $item instanceof ControlCharNode
            || $item instanceof CharClassNode || ($item instanceof CharTypeNode && !\in_array($item->value, ['R', 'X'], true));
        $ranges = $reads ? $sets?->firstChars($item)->ranges() ?? [] : [];

        // Past ASCII, a set holds the first byte of a character only.
        $this->write([] === $ranges || $ranges[\count($ranges) - 1][1] > 0x7F ? 'item '.$item->accept($this->printer) : 'characters '.json_encode($ranges));
    }

    private function write(string $item): void
    {
        hash_update($this->written, \strlen($item).':'.$item);
    }
}
