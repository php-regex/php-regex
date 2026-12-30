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

namespace PHPRegex\Parser\Hir;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Validation\OtherCases;
use PHPRegex\Parser\Validation\PcreTables;

/**
 * A class PCRE2 looks up in a list from 10.45 on: under UTF, one whose
 * characters stand in six places or more.
 *
 * Where such a class writes no character below U+0100 and its first place
 * opens on U+0100 and holds U+0101, the interpreter takes every character
 * below U+0100 for one of that place, or none where the class is negated:
 * "/(*NO_JIT)x[\x{100}\x{3F4}-\x{520}]/iu" matches "xb". The JIT reads it
 * right. Under i the other cases of the characters count as written: U+0100
 * brings U+0101, and U+0178 the byte 0xFF, which keeps the class right.
 *
 * Asked of 2.5 million random classes on 10.50, with i and without: none was
 * read otherwise.
 *
 * @internal
 */
final class WideClass
{
    private const LIST_PLACES = 6;

    /**
     * Characters whose other cases hold a byte past ASCII, whichever the
     * tables: 0xFF, 0xB5 twice, 0xDF and 0xE5.
     */
    private const FOLDED_WITH_A_BYTE = [0x178, 0x39C, 0x3BC, 0x1E9E, 0x212B];

    /**
     * Whether the interpreter may take a character below U+0100 for one of
     * the characters and ranges a class writes, whatever else it holds. It
     * says so of more classes than are misread: beside some types, "\h" or
     * "\p{Any}", 10.50 reads the class right, and where a match may open
     * with the class, PCRE2 may refuse the others before it tries one.
     *
     * @param list<array{int, int}> $ranges    the first and the last code point of each character and range
     * @param string                $modifiers those in force where the class stands: "i" and "r" are read
     * @param PcreTarget|null       $target    whose tables give the other cases; the running engine's when null
     */
    public static function mayTakeEveryByte(array $ranges, string $modifiers, ?PcreTarget $target): bool
    {
        if ([] === $ranges || !\in_array(min(array_column($ranges, 0)), [0x100, 0x101], true)) {
            return false;
        }

        $caseless = false !== strpos($modifiers, 'i');
        // Told before the other cases are gathered: a range of every
        // character holds thousands.
        if ($caseless && [] !== array_filter($ranges, static fn (array $range): bool => self::foldsWithAByte($range[0], $range[1]))) {
            return false;
        }

        $places = CharSet::fromRanges($caseless ? self::withOtherCases($ranges, false !== strpos($modifiers, 'r'), $target ?? PcreTarget::runtime()) : $ranges)->ranges;

        return \count($places) >= self::LIST_PLACES && 0x100 === $places[0][0] && $places[0][1] > 0x100;
    }

    private static function foldsWithAByte(int $first, int $last): bool
    {
        foreach (self::FOLDED_WITH_A_BYTE as $character) {
            if ($first <= $character && $character <= $last) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ranges and the other cases of their characters, the letters of
     * ASCII left out where r parts them from what Unicode folds with them.
     *
     * @param non-empty-list<array{int, int}> $ranges
     *
     * @return non-empty-list<array{int, int}>
     */
    private static function withOtherCases(array $ranges, bool $restricted, PcreTarget $target): array
    {
        $written = CharSet::fromRanges($ranges);
        $table = OtherCases::of($target);
        foreach ($written->ranges as [$first, $last]) {
            foreach ($table->between($first, $last) as $other) {
                if ($other >= 0x80 || !$restricted) {
                    $ranges[] = [$other, $other];
                }
            }
        }

        foreach (PcreTables::CASELESS_SETS as $set) {
            if ([] === array_filter($set, \Closure::fromCallable([$written, 'contains']))) {
                continue;
            }

            foreach ($set as $character) {
                if ($character >= 0x80 || !$restricted) {
                    $ranges[] = [$character, $character];
                }
            }
        }

        return $ranges;
    }
}
