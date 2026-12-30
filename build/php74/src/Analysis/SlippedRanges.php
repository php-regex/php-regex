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

namespace PHPRegex\Parser\Analysis;

use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;

/**
 * The ranges of a class that are more often a slip than meant: "A-z" for
 * "A-Z" and "a-z", "+-_" for three characters, "1-12" for a number. The lint
 * rule reports them, and the optimizer leaves alone the members beside one,
 * which say what it was meant to be.
 *
 * @internal
 */
final class SlippedRanges
{
    /**
     * The kinds of ASCII letters and digits, each a run of code points with
     * punctuation on both sides.
     */
    public const KINDS = [
        'digits' => [0x30, 0x39],
        'uppercase letters' => [0x41, 0x5A],
        'lowercase letters' => [0x61, 0x7A],
    ];

    /**
     * The edges of the printable ASCII characters: "!", the first after
     * the space, and "~".
     */
    private const FIRST_PRINTABLE = 0x21;

    private const LAST_PRINTABLE = 0x7E;

    /**
     * The hours and the minutes, whose last digit stands apart from the
     * range: "0-59" may also list the digits 0 to 5 and 9.
     */
    private const CLOCK_NUMBERS = ['0-24', '1-24', '0-59', '1-59'];

    /**
     * Whether a class of these members holds one of those ranges.
     *
     * @param list<NodeInterface> $parts
     */
    public static function areIn(array $parts): bool
    {
        return null !== self::acrossKinds($parts) || [] !== self::ofNumbers($parts);
    }

    /**
     * The index of the first range that takes in more than its ends say,
     * and the kinds it takes in that neither end is; null when there is
     * none.
     *
     * Both ends letters or digits, of two kinds, the punctuation between the
     * kinds comes along and no kind is named. With an end on punctuation, the
     * range takes in a kind neither end is; one over every digit and letter,
     * or from or to the edge of the printable characters ("[ -?]", "[@-~]"),
     * spans a block of them on purpose, and so does one of a class that
     * writes another range with such an end, as "[!#$&-;=?-\[\]_a-z~]" lists
     * the characters of a URL. Only ends written as themselves are read: an
     * escape, "[\x00-\x1F]", is meant as a code point.
     *
     * @param list<NodeInterface> $parts the members of the class
     *
     * @return array{int, list<string>}|null
     */
    public static function acrossKinds(array $parts): ?array
    {
        $punctuated = null;
        foreach ($parts as $index => $part) {
            $from = $part instanceof RangeNode ? self::ascii($part->start) : null;
            $to = $part instanceof RangeNode ? self::ascii($part->end) : null;
            if (null === $from || null === $to) {
                continue;
            }

            [$from, $to] = [min($from, $to), max($from, $to)];
            $ends = [self::kindOf($from), self::kindOf($to)];
            if (null !== $ends[0] && null !== $ends[1]) {
                if ($ends[0] !== $ends[1]) {
                    return [$index, []];
                }

                continue;
            }

            if (($from <= self::KINDS['digits'][0] && $to >= self::KINDS['lowercase letters'][1]) || $from <= self::FIRST_PRINTABLE || $to >= self::LAST_PRINTABLE) {
                continue;
            }

            $silent = [];
            foreach (self::KINDS as $kind => [$first, $last]) {
                if (!\in_array($kind, $ends, true) && $from <= $last && $to >= $first) {
                    $silent[] = $kind;
                }
            }
            // The range is one of those counted.
            if ([] !== $silent && 1 === ($punctuated ??= self::punctuatedRanges($parts))) {
                return [$index, $silent];
            }
        }

        return null;
    }

    /**
     * The kind of an ASCII letter or digit, null for any other character.
     */
    public static function kindOf(int $ord): ?string
    {
        foreach (self::KINDS as $kind => [$first, $last]) {
            if ($ord >= $first && $ord <= $last) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * The ranges of numbers written in the class, "1-12" or "10-20", each
     * with the index of its first and last member and its two numbers. A
     * digit after the range may also stand apart, as in "1-35": a number is
     * read only where the range holds one digit, as "1-1" in "1-15", or the
     * digits around it repeat one or go on from its ends. Those that only go
     * on, as the "6" of "3-56", may still stand apart: "apart" says it. So
     * may the last digit of the hours and the minutes, "0-24" and "0-59",
     * read as numbers where the class holds nothing else.
     *
     * @param list<NodeInterface> $parts
     *
     * @return list<array{first: int, last: int, from: string, to: string, apart: bool}>
     */
    public static function ofNumbers(array $parts): array
    {
        $clock = self::clockNumbers($parts);
        if (null !== $clock) {
            return [['first' => 0, 'last' => 1, 'from' => $clock[0], 'to' => $clock[1], 'apart' => true]];
        }

        $ranges = [];
        foreach ($parts as $index => $part) {
            $start = $part instanceof RangeNode ? self::digit($part->start) : null;
            $end = $part instanceof RangeNode ? self::digit($part->end) : null;
            if (null === $start || null === $end || $start > $end) {
                continue;
            }

            for ($first = $index, $before = ''; null !== $digit = self::digit($parts[$first - 1] ?? null); --$first) {
                $before .= $digit;
            }
            $before = strrev($before);
            for ($last = $index, $after = ''; null !== $digit = self::digit($parts[$last + 1] ?? null); ++$last) {
                $after .= $digit;
            }

            // "0-235-9" lists the digits but the 4, "1-90" all of them, and
            // "1-5678" goes on up to the 8.
            $next = $parts[$last + 1] ?? null;
            if ('' === $after || '190' === $before.$start.$end.$after || ($next instanceof RangeNode && null !== self::digit($next->start))
                || ($start !== $end && \strlen($after) > 1 && false !== strpos('0123456789', $end.$after))
            ) {
                continue;
            }

            $around = array_map(\Closure::fromCallable('intval'), Bytes::split($before.$after));
            $goesOn = \in_array((int) $after[0], [$start - 1, $end + 1], true);
            $isOne = $start === $end || \count($around) !== \count(array_unique($around)) || [] !== array_intersect($around, range($start, $end));
            $from = $before.$start;
            $to = $end.$after;
            if (($isOne || $goesOn) && self::isLower($from, $to)) {
                $ranges[] = ['first' => $first, 'last' => $last, 'from' => $from, 'to' => $to, 'apart' => !$isOne];
            }
        }

        return $ranges;
    }

    /**
     * The two numbers of a class that is a range of hours or of minutes and
     * nothing else, "0-24" being the range "0-2" and a "4".
     *
     * @param list<NodeInterface> $parts
     *
     * @return array{string, string}|null
     */
    private static function clockNumbers(array $parts): ?array
    {
        [$range, $last] = 2 === \count($parts) ? $parts : [null, null];
        if (!$range instanceof RangeNode) {
            return null;
        }

        $from = (string) self::digit($range->start);
        $to = (string) self::digit($range->end).(string) self::digit($last);

        return \in_array($from.'-'.$to, self::CLOCK_NUMBERS, true) ? [$from, $to] : null;
    }

    /**
     * How many ranges of the class have an end that is no letter or digit
     * written as itself: punctuation, or an escape.
     *
     * @param list<NodeInterface> $parts
     */
    private static function punctuatedRanges(array $parts): int
    {
        return \count(array_filter($parts, static fn (NodeInterface $part): bool => $part instanceof RangeNode
            && (null === self::kindOf(self::ascii($part->start) ?? 0) || null === self::kindOf(self::ascii($part->end) ?? 0))));
    }

    /**
     * The ASCII character the node writes as itself.
     */
    private static function ascii(NodeInterface $node): ?int
    {
        return $node instanceof LiteralNode && 1 === \strlen($node->value) && \ord($node->value) < 0x80 ? \ord($node->value) : null;
    }

    /**
     * Whether the first number is lower than the second, each written with
     * any number of digits.
     */
    private static function isLower(string $number, string $other): bool
    {
        $number = ltrim($number, '0');
        $other = ltrim($other, '0');

        return ((\strlen($number) <=> \strlen($other)) ?: strcmp($number, $other)) < 0;
    }

    private static function digit(?NodeInterface $node): ?int
    {
        return $node instanceof LiteralNode && 1 === \strlen($node->value) && Ascii::isDigit($node->value) ? (int) $node->value : null;
    }
}
