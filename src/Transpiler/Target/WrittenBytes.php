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

namespace PHPRegex\Transpiler\Target;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Text\Utf8;

/**
 * The bytes above 0x7F a pattern without u writes, one by one or in a class,
 * and the characters they make: PCRE reads the bytes, and the targets the
 * characters.
 *
 * @internal
 */
final class WrittenBytes
{
    /**
     * The characters made here, which an escape without u never is: it
     * writes one byte.
     *
     * @var \WeakMap<CharLiteralNode, true>
     */
    private \WeakMap $characters;

    /**
     * @param string $body the pattern, delimiters left out
     */
    public function __construct(private readonly string $body)
    {
        $this->characters = new \WeakMap();
    }

    /**
     * The items of a sequence, the bytes written one by one that make a
     * character, as "\xC2\xA0", read as that character: it is written as an
     * escape too, unless a target would need more than that for it, a flag
     * for a character of four bytes or both cases under i.
     *
     * @param array<int, NodeInterface> $items
     *
     * @return list<NodeInterface>
     */
    public function asCharacters(array $items, bool $caseless): array
    {
        $items = array_values($items);
        $read = [];
        for ($index = 0; $index < \count($items); $index++) {
            $item = $items[$index];
            $bytes = '';
            for ($end = $index; $end < $index + 4 && ($items[$end] ?? null) instanceof CharLiteralNode && $items[$end]->codePoint > 0x7F; $end++) {
                $bytes .= \chr($items[$end]->codePoint);
                if (mb_check_encoding($bytes, 'UTF-8')) {
                    $item = $this->character($bytes, $item->getStartPosition(), $items[$end]->getEndPosition(), $caseless);
                    $index = $end;

                    break;
                }
            }

            $read[] = $item;
        }

        return $read;
    }

    /**
     * The node with the bytes of each sequence under it read so.
     */
    public function inCharacters(NodeInterface $node): NodeInterface
    {
        [$from, $to] = [$node->getStartPosition(), $node->getEndPosition()];

        return match (true) {
            $node instanceof SequenceNode => new SequenceNode($this->asCharacters(array_map($this->inCharacters(...), $node->children), false), $from, $to),
            $node instanceof AlternationNode => new AlternationNode(array_map($this->inCharacters(...), $node->alternatives), $from, $to),
            $node instanceof QuantifierNode => new QuantifierNode($this->inCharacters($node->node), $node->quantifier, $node->type, $from, $to),
            $node instanceof ConditionalNode => new ConditionalNode($node->condition, $this->inCharacters($node->yes), $this->inCharacters($node->no), $from, $to),
            $node instanceof GroupNode => new GroupNode($this->inCharacters($node->child), $node->type, $node->name, $node->flags, $from, $to),
            default => $node,
        };
    }

    /**
     * Whether the node is a character made of the bytes the pattern writes.
     */
    public function isCharacter(CharLiteralNode $node): bool
    {
        return isset($this->characters[$node]);
    }

    /**
     * Whether the byte the node writes starts a multibyte character the
     * pattern writes as valid UTF-8: the parser reads each byte of it in a
     * class as a member of its own, as PCRE does, the first byte first,
     * which is where a target refuses the class.
     */
    public function startsACharacter(NodeInterface $node): bool
    {
        $at = $node->getEndPosition() - 1;
        $width = Utf8::width($this->body, $at);

        return $width > 1 && mb_check_encoding(substr($this->body, $at, $width), 'UTF-8');
    }

    /**
     * The first member of a class that has a byte above 0x7F written in it:
     * the byte, or a range from it or to it.
     */
    public static function firstIn(CharClassNode $class): ?NodeInterface
    {
        foreach ($class->expression instanceof AlternationNode ? $class->expression->alternatives : [$class->expression] as $member) {
            foreach ($member instanceof RangeNode ? [$member->start, $member->end] : [$member] as $character) {
                if (($character instanceof CharLiteralNode && $character->codePoint > 0x7F) || ($character instanceof LiteralNode && 1 === LibraryPcre::match('/[\x80-\xFF]/', $character->value))) {
                    return $member;
                }
            }
        }

        return null;
    }

    private function character(string $bytes, int $from, int $to, bool $caseless): LiteralNode|CharLiteralNode
    {
        $codePoint = mb_ord($bytes, 'UTF-8');
        if ($caseless || $codePoint > 0xFFFF) {
            return new LiteralNode($bytes, $from, $to);
        }

        $character = new CharLiteralNode(substr($this->body, $from, $to - $from), $codePoint, CharLiteralType::Unicode, $from, $to);
        $this->characters[$character] = true;

        return $character;
    }
}
