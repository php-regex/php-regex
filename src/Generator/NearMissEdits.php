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

use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Text\Bytes;

/**
 * The strings a near miss is searched among: a sample with one edit, a
 * character removed, added or changed, or two neighbours swapped, and
 * strings made of the characters of the pattern. It judges none of them:
 * the generator asks the engine which it refuses.
 *
 * A character is a character of the subject as the pattern reads it: a
 * UTF-8 one under "u", a byte otherwise.
 *
 * @internal
 */
final class NearMissEdits
{
    /**
     * Characters a rule often refuses, tried beside those of the sample: a
     * space, a letter of each case, a digit and punctuation. They print.
     */
    private const OTHERS = [' ', 'a', 'Z', '0', '_', '-', '!'];

    /**
     * The character tried once the others were all matched: a line break,
     * which a dot and "$" refuse where they take every character above.
     */
    private const LINE_BREAK = "\n";

    /**
     * How many characters a string made for no sample holds beyond the
     * fewest asked for, at most.
     */
    private const MORE = 8;

    /**
     * @param list<string> $own the characters the pattern writes as literals
     */
    private function __construct(private readonly bool $unicode, private readonly array $own) {}

    public static function of(PreparedPattern $pattern): self
    {
        $own = [];
        self::collect($pattern->tree->pattern, $pattern->unicode, $own);

        return new self($pattern->unicode, array_map(strval(...), array_keys($own)));
    }

    /**
     * The sample with one edit, which holds the length asked for; null
     * where no edit of it does.
     *
     * @param \Closure(int, int): int $draw      a number between two, both included
     * @param bool                    $lineBreak whether a line break may be put in the sample
     */
    public function edited(string $sample, int $minLength, ?int $maxLength, \Closure $draw, bool $lineBreak = false): ?string
    {
        $characters = $this->characters($sample);
        $count = \count($characters);
        $most = $maxLength ?? \PHP_INT_MAX;

        $kinds = [];
        if ($count >= 1 && $count - 1 >= $minLength && $count - 1 <= $most) {
            $kinds[] = 'removal';
        }
        if ($count + 1 >= $minLength && $count < $most) {
            $kinds[] = 'insertion';
        }
        if ($count >= 1 && $count >= $minLength && $count <= $most) {
            $kinds[] = 'substitution';
        }
        if ($count >= 2 && $count >= $minLength && $count <= $most) {
            $kinds[] = 'swap';
        }
        if ([] === $kinds) {
            return null;
        }

        $kind = $kinds[$draw(0, \count($kinds) - 1)];
        if ('insertion' === $kind) {
            array_splice($characters, $draw(0, $count), 0, [$this->character($characters, $draw, $lineBreak)]);

            return implode('', $characters);
        }

        $at = $draw(0, $count - ('swap' === $kind ? 2 : 1));
        if ('removal' === $kind) {
            array_splice($characters, $at, 1);
        } elseif ('substitution' === $kind) {
            $characters[$at] = $this->character($characters, $draw, $lineBreak);
        } else {
            [$characters[$at], $characters[$at + 1]] = [$characters[$at + 1], $characters[$at]];
        }

        return implode('', $characters);
    }

    /**
     * A string of the pattern's characters, of the sample's and of a few
     * others, which holds the length asked for: every second character, at
     * random, is one the pattern writes, so that what it refuses by a
     * literal, as "(?!.*zz)", is met.
     *
     * @param \Closure(int, int): int $draw a number between two, both included
     */
    public function text(string $sample, int $minLength, ?int $maxLength, \Closure $draw): string
    {
        $characters = $this->characters($sample);
        $length = $draw($minLength, min($maxLength ?? \PHP_INT_MAX, $minLength + self::MORE));

        $text = '';
        for ($index = 0; $index < $length; $index++) {
            $text .= [] !== $this->own && 1 === $draw(0, 1)
                ? $this->own[$draw(0, \count($this->own) - 1)]
                : $this->character($characters, $draw, true);
        }

        return $text;
    }

    /**
     * A character to put in a sample: one of its own, one the pattern
     * writes, or one of the others.
     *
     * @param list<string>            $characters
     * @param \Closure(int, int): int $draw
     */
    private function character(array $characters, \Closure $draw, bool $lineBreak): string
    {
        $among = [...$characters, ...$this->own, ...self::OTHERS];
        if ($lineBreak) {
            $among[] = self::LINE_BREAK;
        }

        return $among[$draw(0, \count($among) - 1)];
    }

    /**
     * @return list<string>
     */
    private function characters(string $text): array
    {
        return $this->unicode ? mb_str_split($text, 1, 'UTF-8') : Bytes::split($text);
    }

    /**
     * @param array<int|string, true> $own the characters met, as keys
     */
    private static function collect(NodeInterface $node, bool $unicode, array &$own): void
    {
        if ($node instanceof LiteralNode) {
            foreach ($unicode ? mb_str_split($node->value, 1, 'UTF-8') : Bytes::split($node->value) as $character) {
                $own[$character] = true;
            }

            return;
        }

        foreach ($node->getChildren() as $child) {
            self::collect($child, $unicode, $own);
        }
    }
}
