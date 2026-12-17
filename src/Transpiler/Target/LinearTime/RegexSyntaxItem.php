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

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\Utf8;

/**
 * An item of a pattern as regex-syntax, the parser of Rust's regex crate,
 * keeps it once read: a run of characters, a set of characters, an
 * assertion, a repeat, a capturing group or alternatives.
 *
 * Two items the crate takes for the same are equal here, however each is
 * written: "[ab]" and "[ba]", "(?:b)*" and "b*", "a|b" and "[ab]". Two
 * capturing groups never are, each having its number.
 *
 * A set is its characters when the pattern names them all, and what the
 * Unicode tables give when it is read under "(?i)". The tables asked are
 * those of the running PCRE2, and the crate has its own: a letter that got
 * another case in a later Unicode is one character to an older crate. A
 * set read from the tables is therefore kept between the fewest characters
 * the crate may read for it, those the pattern names, and the most, and
 * two sets are equal when one set of characters can be both.
 *
 * A set that holds a property is what the tables of the crate make of it,
 * which those here do not tell: it is equal to one written alike, and to
 * any character or set written otherwise, without a question to the
 * tables.
 *
 * The tables of the crate may be the later ones as well: it then knows,
 * for a character past ASCII under "(?i)", a case the tables here do not.
 * Such a case is a character they leave unassigned, since two characters
 * that are no cases of each other never become so in a later Unicode:
 * two sets are then equal too when no character the tables know keeps
 * them apart.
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
 * Alternatives of one character or one set each are one set to the crate
 * when it reads them all as characters, or all as sets. Where one of them
 * may be either, a character past ASCII under "(?i)" that has another case
 * in one Unicode and none in an older one, or a negated set that may leave
 * one character, the crate may read the set or the alternatives: such
 * alternatives are both here, and their last one again would leave the set
 * as it is. They get an alternative
 * that is neither a character nor a set and never matches, a set of no
 * character twice:
 *
 *     A|B      A|B|[^\x00-\x{10FFFF}]{2}
 *
 * Among alternatives of several items, those of one character or one set
 * each that follow each other are compared as they are and, where one of
 * them may be either, taken together as one set as well: which a group of
 * their own is to the crate when it reads them alike. Taken together they
 * are the same set with their last one again, which then leaves them the
 * item they were: where that is so, they get the alternative that never
 * matches too.
 *
 * A set that may be one character makes, with the characters around it,
 * one run to a crate that reads it so, and several items to another; and
 * two sets read from the tables may be the same for one crate only. The
 * crate takes out what alternatives start with when each is several items,
 * as far as they start alike: alternatives for which that depends on the
 * crate are read in two ways, as they are or with their start taken out,
 * and are one item here. Where an item written otherwise may be the same
 * as they are, or as what they start with, and where the alternatives
 * around them take theirs up, they get the alternative that never matches:
 * one item for every crate, with which they are read in one way.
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
     * How many characters the engine is shown at once.
     */
    private const ASKED_AT_ONCE = 0x400;

    /**
     * ASCII, with the two characters past it that are cases of an ASCII
     * letter in every Unicode: the long s and the Kelvin sign.
     */
    private const CASES_OF_ASCII = [[0x00, 0x7F], [0x17F, 0x17F], [0x212A, 0x212A]];

    /**
     * The fewest and the most characters of a set read from the tables,
     * once asked: false before, and null when they cannot tell.
     *
     * @var array{CharSet, CharSet}|false|null
     */
    private array|false|null $asked = false;

    /**
     * The item one character at a time, once split.
     *
     * @var list<self>|null
     */
    private ?array $units = null;

    /**
     * @param string                                                    $written    the item as it is written, sets by their text
     * @param string                                                    $characters the characters of a run
     * @param list<list<self>>                                          $bodies     what a repeat repeats, or each of the alternatives
     * @param CharSet|(\Closure(): (array{CharSet, CharSet}|null))|null $set        the characters of a set, or what asks the tables for
     *                                                                              the fewest and the most it may hold
     * @param array{int, ?int, bool}|null                               $bounds     the fewest and the most times of a repeat, and whether
     *                                                                              it is lazy
     * @param array{int, int, int}|null                                 $span       where a repeat starts, where what it repeats ends and
     *                                                                              where it ends; where alternatives start, where they
     *                                                                              end and where the last one starts
     * @param bool                                                      $perhapsOne whether a set may be one character to the crate
     * @param bool                                                      $laterCases whether the crate may know, for the characters of a
     *                                                                              set, cases of a later Unicode than the tables asked
     * @param bool                                                      $twoWays    whether the crate may read alternatives in two ways,
     *                                                                              as they are or with what they start with taken out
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
        public readonly bool $perhapsOne = false,
        private readonly bool $laterCases = false,
        public readonly bool $twoWays = false,
    ) {}

    public static function characters(string $characters): self
    {
        return new self(self::CHARACTERS, 'L'.\strlen($characters).':'.$characters, characters: $characters);
    }

    /**
     * @param string                                                    $written    the set as it is written, with the options it is
     *                                                                              read under
     * @param CharSet|(\Closure(): (array{CharSet, CharSet}|null))|null $set        its characters when the pattern names them all, or
     *                                                                              what asks the tables: the other cases of a
     *                                                                              character are theirs to tell, as the fewest and
     *                                                                              the most characters the crate may read, null when
     *                                                                              they cannot. Null for a set that holds a property,
     *                                                                              which the crate reads from its own tables: those
     *                                                                              here are not asked
     * @param bool                                                      $perhapsOne whether the fewest are one character, which the
     *                                                                              crate then keeps as a character
     * @param bool                                                      $laterCases whether the set is read under "(?i)" by a crate
     *                                                                              whose tables may be later than those asked: it
     *                                                                              may then hold, besides the most, characters they
     *                                                                              leave unassigned
     */
    public static function set(string $written, CharSet|\Closure|null $set, bool $perhapsOne = false, bool $laterCases = false): self
    {
        $item = new self(self::SET, $set instanceof CharSet ? 'S'.$set->key().';' : 'T'.\strlen($written).':'.$written, set: $set ?? static fn (): ?array => null, perhapsOne: $perhapsOne, laterCases: $laterCases);
        // What the crate alone tells is answered before any table is asked.
        $item->asked = null === $set ? null : false;

        return $item;
    }

    /**
     * The set alternatives of one set each make when one of them is read
     * from the tables: the characters of any of them.
     *
     * @param list<self> $items
     */
    public static function union(array $items): self
    {
        return new self(self::SET, 'U('.self::writtenOf($items).')', set: self::charactersOfAny($items), laterCases: self::mayHaveLaterCases($items));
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
     * @param int              $from       where the alternatives start in the pattern, $to where they end, $lastFrom
     *                                     where the last one starts
     * @param bool             $perhapsSet whether the crate may read them as one set: each is one character or one
     *                                     set, and one of them either
     * @param bool             $twoWays    whether the crate may read them as they are or take out what they start
     *                                     with: one of them is characters and sets that may each be a character,
     *                                     one item to the crate when they all are, several otherwise
     */
    public static function alternatives(array $branches, int $from, int $to, int $lastFrom, bool $perhapsSet = false, bool $twoWays = false): self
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
            set: $perhapsSet ? self::charactersOfAny(array_merge(...$branches)) : null,
            span: [$from, $to, $lastFrom],
            perhapsOne: $perhapsSet,
            laterCases: $perhapsSet && self::mayHaveLaterCases(array_merge(...$branches)),
            twoWays: $twoWays,
        );
    }

    /**
     * Whether the set holds a character the running tables know, or one
     * they leave unassigned, which a later Unicode may make a character.
     *
     * The characters of a small set are shown to the engine. A larger one
     * is compared with the characters the tables leave unassigned, asked
     * once, and shown to the engine as well when they do not answer.
     *
     * @param bool $known whether a character the tables know is looked for, one they do not otherwise
     */
    public static function holdsACharacter(CharSet $set, bool $known): bool
    {
        $set = $set->intersect(CharSet::universe(true));
        $characters = 0;
        foreach ($set->ranges as [$low, $high]) {
            $characters += $high - $low + 1;
        }

        $unassigned = $characters > self::ASKED_AT_ONCE ? ClassSetProvider::query('\p{Cn}', true, '') : null;
        if (null !== $unassigned) {
            return !($known ? $set->subtract($unassigned) : $set->intersect($unassigned))->isEmpty();
        }

        $one = $known ? '/\P{Cn}/u' : '/\p{Cn}/u';
        foreach ($set->ranges as [$low, $high]) {
            for ($from = $low; $from <= $high; $from += self::ASKED_AT_ONCE) {
                if (1 === LibraryPcre::match($one, Utf8::encode(range($from, min($high, $from + self::ASKED_AT_ONCE - 1)), true))) {
                    return true;
                }
            }
        }

        return false;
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
     * Whether the crate may take both items for the same. Items written
     * alike are; those written otherwise are compared by what they match,
     * one character at a time: a run of characters is the same as its
     * characters one after the other, however they are split.
     */
    public function equals(self $other): bool
    {
        return self::same([$this], [$other]);
    }

    /**
     * The alternatives the crate may read in two ways that it depends on
     * whether it takes this item and another for the same: the first of
     * this item, or else of the other. Null for items written alike, which
     * it reads alike, and for those no reading makes the same.
     *
     * Such alternatives are, as they are, the other's alternatives or not;
     * with their start taken out, the first item of their first one stands
     * where they did, and is the other item or not. Any other item holds
     * them: one of another kind, or counted otherwise, is never the same,
     * and what a capturing group holds is compared with nothing.
     */
    public function readTwoWaysWith(self $other): ?self
    {
        if ($this->written === $other->written || \in_array(self::CAPTURE, [$this->kind, $other->kind], true)) {
            return null;
        }

        foreach ([[$this, $other], [$other, $this]] as [$one, $against]) {
            $first = $one->twoWays ? ($one->bodies[0][0] ?? null)?->units()[0] ?? $one : null;
            if (null !== $first && ($first === $one || $one->equals($against) || $first->equals($against) || null !== $first->readTwoWaysWith($against))) {
                return $one;
            }
        }

        if ($this->twoWays || $other->twoWays || $this->kind !== $other->kind || $this->bounds !== $other->bounds) {
            return null;
        }

        return $this->firstReadTwoWays() ?? $other->firstReadTwoWays();
    }

    /**
     * Whether no crate tells the two items apart where one may take them
     * for the same: items written alike, characters and sets whose
     * characters do not depend on the tables, and items that hold such
     * ones, each where the other has it. Two that fail this are the same
     * to one crate and not to another.
     *
     * What a crate may leave out of a set are the other cases of its
     * characters. Those of the ASCII letters are in every Unicode; those of
     * a character past ASCII are not, nor are the cases a later Unicode may
     * add.
     */
    public function isSurelyThe(self $other): bool
    {
        if ($this->written === $other->written) {
            return true;
        }

        if (\in_array($this->kind, [self::CHARACTERS, self::SET], true) && \in_array($other->kind, [self::CHARACTERS, self::SET], true)) {
            $told = null !== $this->asked && null !== $other->asked && !$this->laterCases && !$other->laterCases;
            $mine = $told && $this->isTheUnit($other) ? $this->characterBounds() : null;
            $theirs = null === $mine ? null : $other->characterBounds();

            return null !== $mine && null !== $theirs && $mine[1]->subtract($mine[0])->union($theirs[1]->subtract($theirs[0]))->subtract(CharSet::fromRanges(self::CASES_OF_ASCII))->isEmpty();
        }

        if ($this->kind !== $other->kind || $this->bounds !== $other->bounds || null !== $this->set || null !== $other->set || \count($this->bodies) !== \count($other->bodies)) {
            return false;
        }

        foreach ($this->bodies as $index => $body) {
            $units = array_merge(...array_map(static fn (self $item): array => $item->units(), $body));
            $otherUnits = array_merge(...array_map(static fn (self $item): array => $item->units(), $other->bodies[$index]));
            if (\count($units) !== \count($otherUnits)) {
                return false;
            }

            foreach ($units as $at => $unit) {
                if (!$unit->isSurelyThe($otherUnits[$at])) {
                    return false;
                }
            }
        }

        return [] !== $this->bodies;
    }

    /**
     * Whether the crate may read the item as one character, which joins
     * the characters around it: a character, and a set that may be one
     * when the fewest characters it may hold are one at the most. The
     * tables are asked for such a set, and for no other.
     */
    public function mayBeOneCharacter(): bool
    {
        if (self::CHARACTERS === $this->kind || !$this->perhapsOne) {
            return self::CHARACTERS === $this->kind;
        }

        $fewest = $this->characterBounds()[0] ?? null;

        return null === $fewest || $fewest->isEmpty() || (1 === \count($fewest->ranges) && $fewest->ranges[0][0] === $fewest->ranges[0][1]);
    }

    /**
     * The item one character at a time: a run of characters is each of
     * them, any other item is itself.
     *
     * @return list<self>
     */
    public function units(): array
    {
        if (null !== $this->units) {
            return $this->units;
        }

        $codePoints = self::CHARACTERS === $this->kind ? Utf8::decode($this->characters, true) ?? [] : [];
        if (\count($codePoints) < 2) {
            return $this->units = [$this];
        }

        return $this->units = array_map(static fn (int $codePoint): self => self::characters(Utf8::character($codePoint, true)), $codePoints);
    }

    /**
     * The characters of a set the pattern names all of, and of one
     * character: null for a set read from the tables, and for any other
     * item.
     */
    public function exactCharacters(): ?CharSet
    {
        if ($this->set instanceof CharSet) {
            return $this->set;
        }

        return self::CHARACTERS === $this->kind && 1 === \count($this->units()) ? $this->named() : null;
    }

    /**
     * The fewest and the most characters the crate may read for a set or
     * for one character: the same ones twice when the pattern names them
     * all. Null when the tables cannot tell.
     *
     * @return array{CharSet, CharSet}|null
     */
    public function characterBounds(): ?array
    {
        if ($this->set instanceof \Closure) {
            return false === $this->asked ? $this->asked = ($this->set)() : $this->asked;
        }

        $named = $this->set ?? $this->named();

        return [$named, $named];
    }

    /**
     * The item written another way: where the text to replace starts in
     * the pattern, how long it is, and what replaces it. An item that
     * matches in more than one way has one.
     *
     * @param bool $neverMatching whether alternatives get the one that never matches, whatever they are
     *
     * @return array{int, int, string}
     */
    public function writtenAnotherWay(string $pattern, bool $neverMatching = false): array
    {
        [$from, $middle, $to] = $this->span ?? [0, 0, 0];
        if (null === $this->bounds) {
            // Alternatives: $middle is where they end, $to where the last starts.
            $more = null === $this->set && !$this->twoWays && !$neverMatching ? substr($pattern, $to, $middle - $to) : '[^\x00-\x{10FFFF}]{2}';

            return [$from, $middle - $from, substr($pattern, $from, $middle - $from).'|'.$more];
        }

        [$min, $max, $lazy] = $this->bounds;
        $inside = self::firstOfManyWays($this->bodies[0] ?? []);
        if ($min === $max && null !== $inside) {
            // A count that is exact is one way to repeat: what it repeats is not.
            return $inside->writtenAnotherWay($pattern, $neverMatching);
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
     * The characters of a run, as a set.
     */
    private function named(): CharSet
    {
        return CharSet::fromRanges(array_map(static fn (int $codePoint): array => [$codePoint, $codePoint], Utf8::decode($this->characters, true) ?? []));
    }

    /**
     * What asks for the characters of any of the items, each one character
     * or one set: the fewest and the most the crate may read.
     *
     * @param list<self> $items
     *
     * @return \Closure(): (array{CharSet, CharSet}|null)
     */
    private static function charactersOfAny(array $items): \Closure
    {
        return static function () use ($items): ?array {
            // With one item the tables cannot tell, the others are not asked.
            foreach ($items as $item) {
                if (null === $item->asked) {
                    return null;
                }
            }

            $union = [CharSet::empty(), CharSet::empty()];
            foreach ($items as $item) {
                $characters = $item->characterBounds();
                $union = null === $union || null === $characters ? null : [$union[0]->union($characters[0]), $union[1]->union($characters[1])];
            }

            return $union;
        };
    }

    /**
     * Whether the crate may know, for one of the items, cases of a later
     * Unicode than the tables asked.
     *
     * @param list<self> $items
     */
    private static function mayHaveLaterCases(array $items): bool
    {
        foreach ($items as $item) {
            if ($item->laterCases) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first alternatives the crate may read in two ways, the item or
     * what it holds: what a capturing group holds is compared with nothing.
     */
    private function firstReadTwoWays(): ?self
    {
        if ($this->twoWays) {
            return $this;
        }

        foreach ($this->bodies as $body) {
            foreach ($body as $item) {
                $found = $item->firstReadTwoWays();
                if (null !== $found) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Whether the crate may take the items of one list for those of the
     * other, one character at a time.
     *
     * @param list<self> $items
     * @param list<self> $others
     */
    private static function same(array $items, array $others): bool
    {
        $units = array_merge(...array_map(static fn (self $item): array => $item->units(), $items));
        $otherUnits = array_merge(...array_map(static fn (self $item): array => $item->units(), $others));
        if (\count($units) !== \count($otherUnits)) {
            return false;
        }

        foreach ($units as $index => $unit) {
            if (!$unit->isTheUnit($otherUnits[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the crate may take both for the same, each being one
     * character, one set or an item that is no character.
     */
    private function isTheUnit(self $other): bool
    {
        if ($this->written === $other->written) {
            return true;
        }

        // A character, a set, and alternatives the crate may read as a set.
        if ((self::CHARACTERS === $this->kind || null !== $this->set) && (self::CHARACTERS === $other->kind || null !== $other->set)) {
            // One set of characters can be both when it holds the fewest of
            // each and no more than the most of each. A set the tables
            // cannot tell is taken for any other: an item written another
            // way without need matches the same. One known as such, as a
            // property is, spares the other the question.
            $mine = null === $this->asked || null === $other->asked ? null : $this->characterBounds();
            $theirs = null === $mine ? null : $other->characterBounds();
            if (null === $mine || null === $theirs) {
                return true;
            }

            // A case of a later Unicode is a character the tables leave
            // unassigned: where the crate may know some, only a character
            // the tables know keeps two sets apart.
            $apart = $mine[0]->union($theirs[0])->subtract($mine[1]->intersect($theirs[1]));
            if ($apart->isEmpty() || (($this->laterCases || $other->laterCases) && !self::holdsACharacter($apart, true))) {
                return true;
            }
        }

        if ($this->kind !== $other->kind || $this->bounds !== $other->bounds || [] === $this->bodies) {
            return false;
        }

        if (self::sameEach($this->bodies, $other->bodies)) {
            return true;
        }

        // Alternatives of one character or one set each, in a group of their
        // own among others, are one set to a crate that reads them all as
        // characters or all as sets, and each its own to one that reads a
        // character and a set among them. Where one of them may be either,
        // on one side at least, both sides are compared with those taken
        // together.
        [$gathered, $either] = $this->gathered();
        [$otherGathered, $otherEither] = $other->gathered();

        return ($either || $otherEither) && self::sameEach($gathered, $otherGathered);
    }

    /**
     * Whether the crate may take each body for the one that stands where
     * it does among the others.
     *
     * @param list<list<self>> $bodies
     * @param list<list<self>> $others
     */
    private static function sameEach(array $bodies, array $others): bool
    {
        if (\count($bodies) !== \count($others)) {
            return false;
        }

        foreach ($bodies as $index => $body) {
            if (!self::same($body, $others[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The alternatives with those of one character or one set each that
     * follow each other taken together, as one set, and whether one of
     * those may be a character or a set to the crate. What a repeat holds
     * is no alternative, and is left as it is.
     *
     * @return array{list<list<self>>, bool}
     */
    private function gathered(): array
    {
        $either = false;
        $gathered = [];
        $run = [];
        foreach (null === $this->bounds ? [...$this->bodies, null] : [] as $body) {
            $one = null !== $body && 1 === \count($body) && 1 === \count($body[0]->units()) && \in_array($body[0]->kind, [self::CHARACTERS, self::SET], true) ? $body[0] : null;
            if (null !== $one) {
                $run[] = $one;
                $either = $either || $one->perhapsOne;

                continue;
            }

            // The run ends on an alternative that is no character, and after the last one.
            $gathered = [...$gathered, ...([] === $run ? [] : [[self::union($run)]]), ...(null === $body ? [] : [$body])];
            $run = [];
        }

        return [$gathered, $either];
    }
}
