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

use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Text\Bytes;

/**
 * The strings a near miss is searched among: a sample with one edit, a
 * character removed, added or changed, or two neighbours swapped. It
 * judges none of them: its caller says which strings the engine matches.
 *
 * The edits most likely to be refused come first. A few are drawn, at a
 * place of the sample chosen at random, and put in a character outside a
 * set of the pattern, or one that neither the sample nor the pattern
 * holds. A fixed list follows, tried whole: each of those characters at
 * the start, the middle and the end of the sample, a removal at each end,
 * a swap at each end, then the characters the pattern writes, those
 * outside its sets that do not print, a line break, the control
 * characters and, where the pattern reads bytes, a high byte. What a seed
 * draws first it draws again; what the list holds is found whatever is
 * drawn.
 *
 * A list of near misses that stalls asks for more: the same edits, less
 * the strings it holds, then every other character put at the same
 * places, those that print first.
 *
 * A character is a character of the subject as the pattern reads it: a
 * UTF-8 one under "u", a byte otherwise. A sample is not cut into its
 * characters: an edit copies it once, around the place it changes.
 *
 * @internal
 */
final class NearMissEdits
{
    /**
     * Characters a rule often refuses: a space, a letter of each case, a
     * digit and punctuation. They print.
     */
    private const OTHERS = [' ', 'a', 'Z', '0', '_', '-', '!'];

    /**
     * The character tried once the others were all matched: a line break,
     * which a dot and "$" refuse where they take every character above.
     */
    private const LINE_BREAK = "\n";

    /**
     * The characters tried last: control characters, which a rule on what
     * a text may hold refuses where it takes all that prints, and a byte
     * no ASCII text holds, for a pattern that reads bytes.
     */
    private const CONTROLS = ["\x00", "\t", "\x7f"];

    private const HIGH_BYTE = "\x80";

    /**
     * Characters past ASCII a list that stalls puts in a sample under
     * "u", after the control characters: a letter of three scripts, an
     * ideograph, a space that is no ASCII, a line separator and an emoji.
     */
    private const PAST_ASCII = ['é', 'Ω', 'Ж', '中', "\u{a0}", "\u{2028}", '😀'];

    /**
     * How many edits are drawn before the fixed list is tried.
     */
    private const DRAWN = 8;

    /**
     * How many of the characters the pattern writes the fixed list tries,
     * and how many of its words are put in a sample.
     */
    private const OWN = 8;

    /**
     * @var list<string> the characters outside a set of the pattern that print
     */
    private readonly array $plain;

    /**
     * @var list<string> the others outside a set: control characters, and what is no ASCII
     */
    private readonly array $unusual;

    /**
     * @param list<string> $own       the characters the pattern writes as literals
     * @param list<string> $words     the literals of two characters or more it writes
     * @param list<string> $forbidden those of them a negative lookahead writes
     * @param list<string> $refused   characters outside a set of the pattern, each one character as it reads its
     *                                subject
     */
    private function __construct(
        private readonly bool $unicode,
        private readonly array $own,
        private readonly array $words,
        private readonly array $forbidden,
        array $refused,
    ) {
        $prints = static fn (string $character): bool => 1 === \strlen($character) && $character >= ' ' && $character <= '~';
        $this->plain = array_values(array_filter($refused, $prints));
        $this->unusual = array_values(array_filter($refused, static fn (string $character): bool => !$prints($character)));
    }

    /**
     * @param list<string> $refused characters outside a set of the pattern, a class, a character type, a property
     *                              or a dot: the ones a rule on what a text may hold refuses, tried first
     */
    public static function of(PreparedPattern $pattern, array $refused = []): self
    {
        $own = [];
        $words = [];
        $forbidden = [];
        self::collect($pattern->tree->pattern, $pattern->unicode, $own, $words, $forbidden, false);

        return new self($pattern->unicode, array_map(strval(...), array_keys($own)), array_map(strval(...), array_keys($words)), array_map(strval(...), array_keys($forbidden)), $refused);
    }

    /**
     * The sample with one edit, which holds the length asked for and which
     * the engine refuses; null where every edit tried is matched, or none
     * holds the length.
     *
     * A list that stalls gives the near misses it holds: they are passed
     * over without the engine being asked, and every character is put in
     * the sample, not the few most likely to be refused alone.
     *
     * @param \Closure(int, int): int     $draw    a number between two, both included
     * @param \Closure(string): ?bool     $matches whether the engine matches a string, null where it gave up
     * @param array<array-key, true>|null $known   the near misses a list that stalls holds, as keys; null for the
     *                                             edits most likely to be refused alone
     */
    public function ofSample(string $sample, int $minLength, ?int $maxLength, \Closure $draw, \Closure $matches, ?array $known = null): ?string
    {
        foreach ($this->edits($sample, $minLength, $maxLength, $draw, null !== $known) as $edited) {
            if ($edited !== $sample && !isset($known[$edited]) && false === $matches($edited)) {
                return $edited;
            }
        }

        return null;
    }

    /**
     * A word a negative lookahead of the pattern writes, put in the
     * sample as withWord() puts one: the near miss a rule that forbids a
     * word is tested with, tried before the edits of one character. Null
     * where the pattern forbids no word so, or the engine does not refuse
     * the sample that holds it one edit away from a string it matches.
     * That string is the same with the word less its last character, or
     * with that character changed: to the character of the sample the
     * word took the place of, then to the first of the sample, where
     * "root" took the place of a sample that ends in "t".
     *
     * @param \Closure(string): ?bool $matches whether the engine matches a string, null where it gave up
     */
    public function withForbiddenWord(string $sample, int $minLength, ?int $maxLength, \Closure $matches): ?string
    {
        return $this->holding($this->forbidden, $sample, $minLength, $maxLength, $matches, null, true);
    }

    /**
     * A word the pattern writes, put at the start of the sample, which
     * holds the length asked for and which the engine refuses, where the
     * engine matches the string one edit away: the same with the word
     * less its last character. It is the near miss of a rule that forbids
     * a word, as "(?!.*admin)", no single edit of whose samples is
     * refused. Null where the pattern writes no such word.
     *
     * @param \Closure(string): ?bool     $matches whether the engine matches a string, null where it gave up
     * @param array<array-key, true>|null $known   the near misses a list that stalls holds, as keys
     */
    public function withWord(string $sample, int $minLength, ?int $maxLength, \Closure $matches, ?array $known = null): ?string
    {
        return $this->holding($this->words, $sample, $minLength, $maxLength, $matches, $known, false);
    }

    /**
     * @param list<string>                $words
     * @param \Closure(string): ?bool     $matches
     * @param array<array-key, true>|null $known
     * @param bool                        $orFirst whether the last character of the word is also changed to the first
     *                                             of the sample
     */
    private function holding(array $words, string $sample, int $minLength, ?int $maxLength, \Closure $matches, ?array $known, bool $orFirst): ?string
    {
        $count = $this->length($sample);
        $first = $orFirst && '' !== $sample ? substr($sample, 0, $this->width($sample, 0)) : null;
        foreach (\array_slice($words, 0, self::OWN) as $word) {
            $length = $this->length($word);
            $shorter = substr($word, 0, $this->start($word, \strlen($word) - 1));

            // The word takes the place of none of the sample's characters,
            // then of one, of two: each gives the string another length.
            $at = 0;
            $taken = '';
            for ($replaced = 0; $replaced <= min($count, $length + 1); $replaced++) {
                $held = $count - $replaced + $length;
                $rest = substr($sample, $at);
                $put = $word.$rest;
                if ($held >= $minLength && $held <= ($maxLength ?? \PHP_INT_MAX) && !isset($known[$put]) && false === $matches($put)) {
                    // One edit away: the word less its last character, or
                    // with the character of the sample it took the place
                    // of; where that character ends the word, with the
                    // first of the sample.
                    foreach (null === $first || $taken === $first ? [$taken] : [$taken, $first] as $other) {
                        if ($shorter.$other.$rest !== $put && true === $matches($shorter.$other.$rest)) {
                            return $put;
                        }
                    }
                }

                if ($replaced < $count) {
                    $taken = substr($sample, $at, $this->width($sample, $at));
                    $at += \strlen($taken);
                }
            }
        }

        return null;
    }

    /**
     * The edits of a sample that hold the length asked for, the ones most
     * likely to be refused first; where $wider, every other character
     * after them, at the places the list puts one.
     *
     * @param \Closure(int, int): int $draw
     *
     * @return \Generator<int, string>
     */
    private function edits(string $sample, int $minLength, ?int $maxLength, \Closure $draw, bool $wider = false): \Generator
    {
        $count = $this->length($sample);
        $bytes = \strlen($sample);
        $holds = static fn (int $length): bool => $length >= $minLength && $length <= ($maxLength ?? \PHP_INT_MAX);

        $removes = $count >= 1 && $holds($count - 1);
        $inserts = $holds($count + 1);
        $changes = $count >= 1 && $holds($count);
        $swaps = $count >= 2 && $holds($count);
        $kinds = array_keys(array_filter(['removal' => $removes, 'insertion' => $inserts, 'substitution' => $changes, 'swap' => $swaps]));
        if ([] === $kinds) {
            return;
        }

        // The characters outside a set of the pattern come first, then
        // those neither the sample nor the pattern holds: one of them is
        // the likeliest to be refused.
        $outside = $this->plain;
        $inside = [];
        foreach (self::OTHERS as $other) {
            if (\in_array($other, $outside, true)) {
                continue;
            }

            if (str_contains($sample, $other) || \in_array($other, $this->own, true)) {
                $inside[] = $other;
            } else {
                $outside[] = $other;
            }
        }
        $drawn = [] === $outside ? $inside : $outside;

        for ($tried = 0; $tried < self::DRAWN; $tried++) {
            $kind = $kinds[$draw(0, \count($kinds) - 1)];
            if ('insertion' === $kind) {
                $at = $draw(0, $bytes);

                yield $this->inserted($sample, $at < $bytes ? $this->start($sample, $at) : $at, $drawn[$draw(0, \count($drawn) - 1)]);

                continue;
            }

            $at = $this->start($sample, $draw(0, $bytes - 1));
            if ('removal' === $kind) {
                yield $this->removed($sample, $at);
            } elseif ('substitution' === $kind) {
                yield $this->changed($sample, $at, $drawn[$draw(0, \count($drawn) - 1)]);
            } else {
                // The last character is swapped with the one before it.
                yield $this->swapped($sample, $at + $this->width($sample, $at) < $bytes ? $at : $this->start($sample, $at - 1));
            }
        }

        $last = $bytes > 0 ? $this->start($sample, $bytes - 1) : 0;
        $middle = $bytes > 0 ? $this->start($sample, intdiv($bytes, 2)) : 0;
        $places = $changes ? array_values(array_unique([0, $middle, $last])) : [];
        $gaps = $inserts ? array_values(array_unique([0, $middle, $bytes])) : [];

        foreach ([...$outside, ...$inside] as $character) {
            yield from $this->put($sample, $character, $places, $gaps);
        }

        if ($removes) {
            yield $this->removed($sample, 0);
            yield $this->removed($sample, $last);
        }

        if ($swaps) {
            yield $this->swapped($sample, 0);
            yield $this->swapped($sample, $this->start($sample, $last - 1));
        }

        // What does not print comes last: a near miss prints where a
        // character that does is refused.
        $late = [...\array_slice($this->own, 0, self::OWN), ...$this->unusual, self::LINE_BREAK, ...self::CONTROLS, ...($this->unicode ? [] : [self::HIGH_BYTE])];
        foreach (array_values(array_unique($late)) as $character) {
            yield from $this->put($sample, $character, $places, $gaps);
        }

        if (!$wider) {
            return;
        }

        // Every other character: a list that stalls has the strings above.
        $put = array_fill_keys([...$outside, ...$inside, ...$late], true);
        foreach ($this->everyCharacter() as $character) {
            if (!isset($put[$character])) {
                yield from $this->put($sample, $character, $places, $gaps);
            }
        }
    }

    /**
     * The characters a list that stalls puts in a sample: those of ASCII
     * that print, then the control characters, then the high bytes where
     * the pattern reads bytes, a few characters past ASCII under "u".
     *
     * @return \Generator<int, string>
     */
    private function everyCharacter(): \Generator
    {
        for ($byte = 0x20; $byte <= 0x7E; $byte++) {
            yield \chr($byte);
        }

        for ($byte = 0x00; $byte <= 0x1F; $byte++) {
            yield \chr($byte);
        }

        yield "\x7f";

        if ($this->unicode) {
            yield from self::PAST_ASCII;

            return;
        }

        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            yield \chr($byte);
        }
    }

    /**
     * A character in the place of the one at each place, then added at
     * each gap.
     *
     * @param list<int> $places where a character of the sample starts
     * @param list<int> $gaps   where a character is added
     *
     * @return \Generator<int, string>
     */
    private function put(string $sample, string $character, array $places, array $gaps): \Generator
    {
        foreach ($places as $at) {
            yield $this->changed($sample, $at, $character);
        }

        foreach ($gaps as $at) {
            yield $this->inserted($sample, $at, $character);
        }
    }

    private function removed(string $text, int $at): string
    {
        return substr($text, 0, $at).substr($text, $at + $this->width($text, $at));
    }

    private function inserted(string $text, int $at, string $character): string
    {
        return substr($text, 0, $at).$character.substr($text, $at);
    }

    private function changed(string $text, int $at, string $character): string
    {
        return substr($text, 0, $at).$character.substr($text, $at + $this->width($text, $at));
    }

    /**
     * The character that starts at $at and the one after it, each in the
     * place of the other.
     */
    private function swapped(string $text, int $at): string
    {
        $width = $this->width($text, $at);
        $next = $this->width($text, $at + $width);

        return substr($text, 0, $at).substr($text, $at + $width, $next).substr($text, $at, $width).substr($text, $at + $width + $next);
    }

    /**
     * How many characters a text holds, as the pattern counts them.
     */
    private function length(string $text): int
    {
        return $this->unicode ? mb_strlen($text, 'UTF-8') : \strlen($text);
    }

    /**
     * Where the character that holds the byte at $at starts: under "u", a
     * byte that continues a character belongs to the one before it.
     */
    private function start(string $text, int $at): int
    {
        if ($this->unicode) {
            while ($at > 0 && 0x80 === (\ord($text[$at]) & 0xC0)) {
                $at--;
            }
        }

        return $at;
    }

    /**
     * How many bytes the character that starts at $at takes: under "u",
     * as many as its first byte announces.
     */
    private function width(string $text, int $at): int
    {
        if (!$this->unicode) {
            return 1;
        }

        $byte = \ord($text[$at]);

        return match (true) {
            $byte >= 0xF0 => 4,
            $byte >= 0xE0 => 3,
            $byte >= 0xC0 => 2,
            default => 1,
        };
    }

    /**
     * The characters a tree writes as literals, and its words: the
     * literals that follow one another in a sequence, read as one.
     *
     * @param array<int|string, true> $own       the characters met, as keys
     * @param array<int|string, true> $words     the words of two characters or more met, as keys
     * @param array<int|string, true> $forbidden those met in a negative lookahead, as keys
     * @param bool                    $refusing  whether the tree stands in a negative lookahead
     */
    private static function collect(NodeInterface $node, bool $unicode, array &$own, array &$words, array &$forbidden, bool $refusing): void
    {
        $refusing = $refusing || ($node instanceof GroupNode && GroupType::LookaheadNegative === $node->type);
        // A literal alone is a sequence of one: "\Qa.b\E" is one node.
        $word = '';
        foreach ($node instanceof LiteralNode ? [$node] : $node->getChildren() as $child) {
            if ($child instanceof LiteralNode && ($node instanceof SequenceNode || $node instanceof LiteralNode)) {
                $word .= $child->value;

                continue;
            }

            self::keep($word, $unicode, $own, $words, $forbidden, $refusing);
            $word = '';
            // A literal elsewhere stands alone: a member of a set, or what a repeat holds.
            self::collect($child, $unicode, $own, $words, $forbidden, $refusing);
        }

        self::keep($word, $unicode, $own, $words, $forbidden, $refusing);
    }

    /**
     * @param array<int|string, true> $own
     * @param array<int|string, true> $words
     * @param array<int|string, true> $forbidden
     */
    private static function keep(string $text, bool $unicode, array &$own, array &$words, array &$forbidden, bool $refusing): void
    {
        $characters = $unicode ? mb_str_split($text, 1, 'UTF-8') : Bytes::split($text);
        foreach ($characters as $character) {
            $own[$character] = true;
        }

        if (\count($characters) >= 2) {
            $words[$text] = true;
            if ($refusing) {
                $forbidden[$text] = true;
            }
        }
    }
}
