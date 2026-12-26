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

use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Text\Bytes;

/**
 * Characters outside the sets of a pattern, its classes, character types,
 * properties and dots, two for each of the first sixteen: a rule on what a
 * text may hold refuses them and nothing else, and the edits of a near miss
 * put them in first. The engine is asked which of a few characters each set
 * leaves out: those the classes name, as the ends of a range, then usual
 * ones, control characters and, where the pattern reads bytes, high bytes.
 * A set is read under the flags of the pattern, not those set inside it:
 * the engine judges each edit.
 *
 * @internal
 */
final class RefusedCharacters
{
    /**
     * How many sets of a pattern are asked which characters they leave
     * out, how many characters a class names are asked about, and how
     * many are kept for each set.
     */
    private const MAX_ASKED = 16;

    private const PER_SET = 2;

    /**
     * The bytes a set of a pattern that reads bytes is asked about: usual
     * characters, control characters and high bytes.
     */
    private const BYTES = "aZ09_ .,!+\t\n\x00\x7f\x80\xc3\xff";

    /**
     * @var array<string, true> the sets met, as the pattern writes them, as keys
     */
    private array $sets = [];

    /**
     * @var array<int|string, true> the characters their classes name, as keys
     */
    private array $named = [];

    private function __construct(private readonly bool $unicode) {}

    /**
     * @return list<string>
     */
    public static function of(PreparedPattern $pattern, PcreEngine $engine): array
    {
        $read = new self($pattern->unicode);
        $read->readSets($pattern->tree->pattern);
        if ([] === $read->sets) {
            return [];
        }

        $usual = $pattern->unicode ? mb_str_split(CharactersOfASet::COMMON, 1, 'UTF-8') : Bytes::split(self::BYTES);
        $asked = implode('', array_keys($read->named + array_fill_keys($usual, true)));
        $flags = $pattern->tree->flags;
        $modes = (str_contains($flags, 'i') ? 'i' : '').(str_contains($flags, 's') ? 's' : '');

        $refused = [];
        foreach (array_keys($read->sets) as $written) {
            $outside = $engine->matchAll("\x01(?!".('' === $modes ? '' : '(?'.$modes.')').$written.")(?s:.)\x01".($pattern->unicode ? 'u' : ''), $asked) ?? [];
            foreach (\array_slice($outside, 0, self::PER_SET) as $character) {
                $refused[$character] = true;
            }
        }

        // A digit alone is a number as a key: a string again.
        return array_map(strval(...), array_keys($refused));
    }

    /**
     * Reads the sets of a tree, the first sixteen, and the characters
     * their classes name: each literal, and both ends of each range.
     */
    private function readSets(NodeInterface $node): void
    {
        if ($node instanceof CharClassNode || $node instanceof DotNode || $node instanceof UnicodePropNode
            || $node instanceof ExtendedCharClassNode || ($node instanceof CharTypeNode && !\in_array($node->value, ['R', 'X'], true))) {
            if (\count($this->sets) < self::MAX_ASKED) {
                try {
                    // A control character is written as its escape: none ends the
                    // question the engine is asked of the set early.
                    $this->sets[$node->accept(PatternPrinter::asWritten())] = true;
                } catch (RegexException) {
                    // A node that refuses to be written, as one of another library may.
                }
            }
            if ($node instanceof CharClassNode) {
                $this->readNames($node->expression);
            }

            return;
        }

        foreach ($node->getChildren() as $child) {
            $this->readSets($child);
        }
    }

    /**
     * Reads the characters a member of a class names, the first sixteen
     * met: a literal, an escape of one character, both ends of a range.
     */
    private function readNames(NodeInterface $member): void
    {
        if (\count($this->named) >= self::MAX_ASKED) {
            return;
        }

        if ($member instanceof LiteralNode) {
            // A text that is no UTF-8 names nothing the engine can be asked about under "u".
            foreach ($this->unicode ? (mb_check_encoding($member->value, 'UTF-8') ? mb_str_split($member->value, 1, 'UTF-8') : []) : Bytes::split($member->value) as $character) {
                $this->named[$character] = true;
            }
        } elseif ($member instanceof CharLiteralNode || $member instanceof ControlCharNode) {
            $codePoint = $member->codePoint;
            if (!$this->unicode && $codePoint >= 0 && $codePoint <= 0xFF) {
                $this->named[\chr($codePoint)] = true;
            } elseif ($this->unicode && $codePoint >= 0 && $codePoint <= 0x10FFFF && ($codePoint < 0xD800 || $codePoint > 0xDFFF)) {
                $this->named[mb_chr($codePoint, 'UTF-8')] = true;
            }
        } elseif ($member instanceof RangeNode) {
            $this->readNames($member->start);
            $this->readNames($member->end);
        } elseif ($member instanceof AlternationNode) {
            foreach ($member->alternatives as $alternative) {
                $this->readNames($alternative);
            }
        }
    }
}
