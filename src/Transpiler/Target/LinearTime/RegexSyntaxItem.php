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

use PHPRegex\Parser\Hir\CharSet;

/**
 * An item of a pattern as regex-syntax, the parser of Rust's regex crate,
 * keeps it once read: a run of characters, a set of characters, an
 * assertion, a repeat, a capturing group or alternatives.
 *
 * Two items the crate takes for the same are equal here, however each is
 * written: "[ab]" and "[ba]", "(?:b)*" and "b*", "\p{L}" and the five
 * categories of letters in a class. Two capturing groups never are, each
 * having its number.
 *
 * An item that matches in more than one way, a repeat that is not counted
 * exactly or alternatives, can be written another way the crate reads as
 * another item and that matches the same, each way in the same order:
 *
 *     X*       (?:X+)?           X*?       (?:X+?)??
 *     X+       XX*               X+?       XX*?
 *     X?       (?:X|)            X??       (?:|X)
 *     X{n,m}   X{n}X{0,m-n}      X{n,}     X{n}X*
 *     X{0,m}   (?:X{1,m})?       A|B       A|B|B
 *
 * @internal
 */
final class RegexSyntaxItem
{
    public const CHARACTERS = 'characters';

    public const SET = 'set';

    public const ASSERTION = 'assertion';

    public const REPEAT = 'repeat';

    public const CAPTURE = 'capture';

    public const ALTERNATIVES = 'alternatives';

    /**
     * The item as the crate keeps it, sets by their characters.
     */
    private ?string $read = null;

    /**
     * @param string                              $written    the item as it is written, sets by their text
     * @param string                              $characters the characters of a run
     * @param list<list<self>>                    $bodies     what a repeat repeats, or each of the alternatives
     * @param CharSet|(\Closure(): ?CharSet)|null $set        the characters of a set, or what asks the engine for them
     * @param array{int, ?int, bool}|null         $bounds     the fewest and the most times of a repeat, and whether it is lazy
     * @param array{int, int, int}|null           $span       where a repeat starts, where what it repeats ends and where it
     *                                                        ends; where alternatives start, where they end and where
     *                                                        the last one starts
     */
    private function __construct(
        public readonly string $kind,
        private readonly string $written,
        public readonly bool $manyWays = false,
        public readonly bool $onlyEmpty = false,
        public readonly string $characters = '',
        public readonly array $bodies = [],
        private readonly CharSet|\Closure|null $set = null,
        private readonly ?array $bounds = null,
        private readonly ?array $span = null,
    ) {}

    public static function characters(string $characters): self
    {
        return new self(self::CHARACTERS, 'L'.\strlen($characters).':'.$characters, characters: $characters);
    }

    /**
     * @param string                         $written the set as it is written, with the options it is read under
     * @param CharSet|(\Closure(): ?CharSet) $set     its characters, or what asks the engine for them: a property and
     *                                                the other cases of a character are the engine's to tell
     */
    public static function set(string $written, CharSet|\Closure $set): self
    {
        return new self(self::SET, $set instanceof CharSet ? 'S'.$set->key().';' : 'T'.\strlen($written).':'.$written, set: $set);
    }

    /**
     * The set alternatives of sets make: the characters of any of them.
     *
     * @param list<self> $sets
     */
    public static function union(array $sets): self
    {
        return new self(self::SET, 'U('.self::writtenOf($sets).')', set: static function () use ($sets): ?CharSet {
            $union = CharSet::empty();
            foreach ($sets as $set) {
                $characters = $set->characterSet();
                $union = null === $union || null === $characters ? null : $union->union($characters);
            }

            return $union;
        });
    }

    public static function assertion(string $name): self
    {
        return new self(self::ASSERTION, 'B'.$name.';', onlyEmpty: true);
    }

    /**
     * @param list<self> $body what is repeated
     * @param int        $from where the repeat starts in the pattern, $bodyEnd where what it repeats ends, $to where it ends
     */
    public static function repeat(array $body, int $min, ?int $max, bool $lazy, int $from, int $bodyEnd, int $to): self
    {
        $onlyEmpty = self::matchOnlyEmpty($body);

        return new self(
            self::REPEAT,
            self::repeatOf($min, $max, $lazy, self::writtenOf($body)),
            !$onlyEmpty && ($min !== $max || null !== self::firstOfManyWays($body)),
            $onlyEmpty,
            bodies: [$body],
            bounds: [$min, $max, $lazy],
            span: [$from, $bodyEnd, $to],
        );
    }

    /**
     * @param list<self> $body what the group holds
     * @param int        $at   where the group opens: no other group opens there
     */
    public static function capture(array $body, int $at): self
    {
        return new self(self::CAPTURE, 'G'.$at.';', onlyEmpty: self::matchOnlyEmpty($body));
    }

    /**
     * @param list<list<self>> $branches
     * @param int              $from     where the alternatives start in the pattern, $to where they end, $lastFrom
     *                                   where the last one starts
     */
    public static function alternatives(array $branches, int $from, int $to, int $lastFrom): self
    {
        $onlyEmpty = true;
        foreach ($branches as $branch) {
            $onlyEmpty = $onlyEmpty && self::matchOnlyEmpty($branch);
        }

        return new self(
            self::ALTERNATIVES,
            'A('.implode('|', array_map(self::writtenOf(...), $branches)).')',
            true,
            $onlyEmpty,
            bodies: $branches,
            span: [$from, $to, $lastFrom],
        );
    }

    /**
     * Whether the items can only match the empty string, as assertions do.
     *
     * @param list<self> $items
     */
    public static function matchOnlyEmpty(array $items): bool
    {
        foreach ($items as $item) {
            if (!$item->onlyEmpty) {
                return false;
            }
        }

        return true;
    }

    /**
     * The first of the items that matches in more than one way.
     *
     * @param list<self> $items
     */
    public static function firstOfManyWays(array $items): ?self
    {
        foreach ($items as $item) {
            if ($item->manyWays) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Whether the crate takes both items for the same. Items written alike
     * are; those written otherwise are compared by what they match, their
     * sets read from the engine.
     */
    public function equals(self $other): bool
    {
        if ($this->written === $other->written) {
            return true;
        }

        if ($this->kind !== $other->kind || $this->bounds !== $other->bounds || \count($this->bodies) !== \count($other->bodies)) {
            return false;
        }

        return $this->read() === $other->read();
    }

    /**
     * The characters of a set, null for another item or when the engine
     * cannot tell.
     */
    public function characterSet(): ?CharSet
    {
        return $this->set instanceof \Closure ? ($this->set)() : $this->set;
    }

    /**
     * The item written another way: where the text to replace starts in
     * the pattern, how long it is, and what replaces it. An item that
     * matches in more than one way has one.
     *
     * @return array{int, int, string}
     */
    public function writtenAnotherWay(string $pattern): array
    {
        [$from, $middle, $to] = $this->span ?? [0, 0, 0];
        if (null === $this->bounds) {
            // Alternatives: $middle is where they end, $to where the last starts.
            return [$from, $middle - $from, substr($pattern, $from, $middle - $from).'|'.substr($pattern, $to, $middle - $to)];
        }

        [$min, $max, $lazy] = $this->bounds;
        $inside = self::firstOfManyWays($this->bodies[0] ?? []);
        if ($min === $max && null !== $inside) {
            // A count that is exact is one way to repeat: what it repeats is not.
            return $inside->writtenAnotherWay($pattern);
        }

        $body = substr($pattern, $from, $middle - $from);
        $mark = $lazy ? '?' : '';
        $counted = $body.(1 === $min ? '' : '{'.$min.'}').$body;

        return [$from, $to - $from, match (true) {
            0 === $min && null === $max => '(?:'.$body.'+'.$mark.')?'.$mark,
            0 === $min && 1 === $max => $lazy ? '(?:|'.$body.')' : '(?:'.$body.'|)',
            0 === $min => '(?:'.$body.'{1,'.$max.'}'.$mark.')?'.$mark,
            null === $max => $counted.'*'.$mark,
            default => $counted.'{0,'.($max - $min).'}'.$mark,
        }];
    }

    /**
     * @param list<self> $items
     */
    private static function writtenOf(array $items): string
    {
        $written = '';
        foreach ($items as $item) {
            $written .= $item->written;
        }

        return $written;
    }

    private static function repeatOf(int $min, ?int $max, bool $lazy, string $body): string
    {
        return 'R'.$min.','.($max ?? '').($lazy ? 'l' : 'g').'('.$body.')';
    }

    /**
     * @param list<self> $items
     */
    private static function readOf(array $items): string
    {
        $read = '';
        foreach ($items as $item) {
            $read .= $item->read();
        }

        return $read;
    }

    private function read(): string
    {
        if (null !== $this->read) {
            return $this->read;
        }

        if (self::SET === $this->kind) {
            // A set the engine cannot tell is taken for any other it cannot:
            // an item written another way without need matches the same.
            $set = $this->characterSet();

            return $this->read = null === $set ? 'S?;' : 'S'.$set->key().';';
        }

        if (null !== $this->bounds) {
            return $this->read = self::repeatOf($this->bounds[0], $this->bounds[1], $this->bounds[2], self::readOf($this->bodies[0] ?? []));
        }

        if (self::ALTERNATIVES === $this->kind) {
            return $this->read = 'A('.implode('|', array_map(self::readOf(...), $this->bodies)).')';
        }

        return $this->read = $this->written;
    }
}
