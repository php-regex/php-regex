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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;

/**
 * How PCRE2 compares two items that read one character each, where it
 * decides whether a repeat of the first gives nothing back before the
 * second (compare_opcodes() of pcre2_auto_possess.c, the same from 10.39 to
 * 10.50 for what is read here, but for two refused properties of one kind).
 *
 * A character written alone is compared with the characters the other item
 * reads, and so is a class of characters below 256 with another such class
 * or with "\d", "\s", "\w". Two types of character, and two properties, are
 * looked up in tables that name a few pairs apart which share characters:
 * "\h" before "\S" (U+00A0), "\w" before "\p{Pc}" (the underscore), and up
 * to 10.49 two refused categories as "\P{L}" before "\P{N}", which 10.50
 * finds sharing a character (PcreFeature::RefusedPropertiesOfOneKindShareACharacter).
 * Any other pair shares a character to PCRE2, whatever the two read.
 *
 * An item is named by how PCRE2 compiles it:
 *
 *  - "c", a character with its other cases; "n", every character but one;
 *  - "b", a class of characters below 256; "x", a class holding a property;
 *    "?", a class whose compiled form is not read;
 *  - a type by its letter, "d" for "\d"; "." for the dot and "\N", "A" for
 *    any character;
 *  - "z" for "\z", "Z" for "\Z", "$" for the end of the subject or its last
 *    line, "M" for the end of any line;
 *  - a property by "p", or "P" where it is refused, the letter of its kind,
 *    a colon and its value, "pG:L" for "\p{L}" (property());
 *  - "u" for an item that is not read.
 *
 * @internal
 */
final class PossessivePairs
{
    /**
     * PCRE2 finds a character in both: the repeat stays as written.
     */
    public const SHARED = 0;

    /**
     * PCRE2 finds the two apart, whatever they read.
     */
    public const APART = 1;

    /**
     * PCRE2 compares what the two read: apart where no character is in
     * both.
     */
    public const COMPARED = 2;

    /**
     * PCRE2 finds a character in both where one is; where none is, how it
     * compares the two is not read.
     */
    public const UNREAD_APART = 3;

    /**
     * How PCRE2 compares the two is not read.
     */
    public const UNREAD = 4;

    /**
     * The types and ends PCRE2 finds apart from each type (autoposstab).
     */
    private const TYPES = [
        'D' => 'dz', 'd' => 'DsWRhvZz$M', 'S' => 'sRhvZz$M', 's' => 'dSwz', 'W' => 'dwz', 'w' => 'sWRhvZz$M',
        '.' => 'Rz', 'A' => 'z', 'R' => 'dsw.hz', 'H' => 'hz', 'h' => 'dSwRHvz', 'V' => 'Rvz', 'v' => 'dSwhVz', 'X' => 'z',
    ];

    /**
     * The particular categories, each between two spaces.
     */
    private const PARTICULAR = ' cc cf cn co cs ll lm lo lt lu mc me mn nd nl no pc pd pe pf pi po ps sc sk sm so zl zp zs ';

    /**
     * What PCRE2 skips in a property name from 10.40: the ASCII spaces, "_"
     * and "-".
     */
    private const SKIPPED = " \t\n\v\f\r_-";

    /**
     * The categories PCRE2 reads the letters and digits ("A"), the spaces
     * ("S") and the word characters ("W") as made of: two general ones,
     * then a general and a particular one that hold a character of the
     * property among others (posspropstab). The underscore is a "Pc", which
     * the last row does not name.
     */
    private const MADE_OF = ['A' => ['L', 'N', 'N', 'Nl'], 'S' => ['Z', 'Z', 'C', 'Cc'], 'W' => ['L', 'N', 'P', 'Po']];

    /**
     * How PCRE2 compares a repeat of $repeated with $next, the item after
     * it: one of the constants of this class.
     *
     * @param bool $refusedApart whether the release judged finds two refused properties of one kind apart where they differ, as PCRE2 up to 10.49 does
     */
    public static function compare(string $repeated, string $next, bool $refusedApart = false): int
    {
        if ('u' === $repeated || 'u' === $next) {
            return self::UNREAD;
        }

        if ('c' === $repeated || 'c' === $next) {
            $other = 'c' === $repeated ? $next : $repeated;

            return match (true) {
                'z' === $other => self::APART,
                // The characters of a universal name, "\p{Xuc}", are
                // compared with no character.
                str_contains('.AXM', $other), 'U' === ($other[1] ?? '') => self::SHARED,
                // A script is compared, a Bidi class or a binary property
                // shares a character whatever it reads.
                'O' === ($other[1] ?? '') => self::UNREAD_APART,
                default => self::COMPARED,
            };
        }

        if ('b' === $repeated || 'b' === $next) {
            $other = 'b' === $repeated ? $next : $repeated;

            return match (true) {
                '?' === $other => self::UNREAD_APART,
                str_contains('bdDsSwW', $other) => self::COMPARED,
                default => self::SHARED,
            };
        }

        if ('?' === $repeated || '?' === $next) {
            return self::UNREAD_APART;
        }

        if ('p' !== $repeated[0] && 'P' !== $repeated[0]) {
            return str_contains(self::TYPES[$repeated] ?? '', $next) ? self::APART : self::SHARED;
        }

        if ('z' === $next) {
            return self::APART;
        }

        return 'p' === $next[0] || 'P' === $next[0] ? self::properties($repeated, $next, $refusedApart) : self::SHARED;
    }

    /**
     * How a property is named: the name as written between the braces,
     * loosely or not, and whether "\P" refuses it. A "^" first refuses it
     * too, and so does one after the characters PCRE2 skips, a spelling it
     * accepts from 10.45 only.
     */
    public static function property(string $name, bool $negated): string
    {
        if (str_starts_with($name, '^')) {
            $negated = !$negated;
            $name = substr($name, 1);
        }

        if (str_starts_with(ltrim($name, self::SKIPPED), '^')) {
            $negated = !$negated;
        }

        $loose = self::looseName($name);
        if ('any' === $loose) {
            return $negated ? 'u' : 'A';
        }

        return ($negated ? 'P' : 'p').match (true) {
            'l&' === $loose, 'lc' === $loose => 'L:',
            'xan' === $loose => 'A:',
            'xsp' === $loose, 'xps' === $loose => 'S:',
            'xwd' === $loose => 'W:',
            'xuc' === $loose => 'U:',
            1 === \strlen($loose) && str_contains('clmnpsz', $loose) => 'G:'.Ascii::upper($loose),
            str_contains(self::PARTICULAR, ' '.$loose.' ') => 'C:'.Ascii::upperFirst($loose),
            default => 'O:'.$loose,
        };
    }

    /**
     * A property name as PCRE2 looks it up from 10.40: in lower case,
     * without what it skips, nor a "^".
     */
    public static function looseName(string $name): string
    {
        return Ascii::lower(str_replace(Bytes::split(self::SKIPPED.'^'), '', $name));
    }

    /**
     * Two properties (propposstab): each is "p" or "P", the letter of its
     * kind, a colon, its value. Two refused ones of one kind that differ
     * are apart up to 10.49 alone ($refusedApart).
     */
    private static function properties(string $repeated, string $next, bool $refusedApart): int
    {
        $kinds = $repeated[1].$next[1];
        $same = $repeated[0] === $next[0];
        $equal = substr($repeated, 3) === substr($next, 3);
        $bothRefused = $same && 'P' === $next[0];
        if (str_contains($kinds, 'O')) {
            // A script, a Bidi class or a binary property, not told apart:
            // PCRE2 compares two scripts by their names, and nothing else;
            // from 10.50 two refused ones share a character, whichever.
            return 'OO' === $kinds && !($equal && $same) && ($refusedApart || !$bothRefused) ? self::UNREAD : self::SHARED;
        }

        $apart = match (true) {
            // One property inside the other: apart where one is refused.
            \in_array($kinds, ['LL', 'LA', 'AL', 'AA', 'SS', 'WW', 'UU'], true) => !$same,
            // Properties PCRE2 holds apart: where both are taken.
            \in_array($kinds, ['LS', 'AS', 'SL', 'SA', 'SW', 'WS'], true) => $same && 'p' === $next[0],
            // Two categories of one kind: apart where they differ and both
            // are taken, or both refused up to 10.49, or where one is
            // refused and they are the same.
            'GG' === $kinds, 'CC' === $kinds => $equal !== $same && ($refusedApart || !$bothRefused),
            default => self::besideACategory($repeated, $next, $same),
        };

        return $apart ? self::APART : self::SHARED;
    }

    /**
     * Whether PCRE2 finds apart a category and a property of another kind:
     * a particular category beside a general one, or either beside the
     * letters and digits, the spaces or the word characters.
     */
    private static function besideACategory(string $repeated, string $next, bool $same): bool
    {
        // The category, the particular one of two, and the other property.
        [$category, $other] = 'C' === $next[1] || ('G' === $next[1] && 'C' !== $repeated[1]) ? [$next, $repeated] : [$repeated, $next];
        $value = substr($category, 3);
        if ('p' !== $category[0]) {
            return false;
        }

        if ('G' === $other[1]) {
            return ($value[0] !== $other[3]) === $same;
        }

        $made = self::MADE_OF[$other[1]] ?? null;
        if (null === $made || !str_contains('GC', $category[1])) {
            return false;
        }

        $taken = 'p' === $other[0];
        $among = 'G' === $category[1] ? $value === $made[2] : $value === $made[3];

        return $taken === ($value[0] !== $made[0] && $value[0] !== $made[1] && !($among && $taken));
    }
}
