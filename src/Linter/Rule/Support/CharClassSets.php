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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;

/**
 * Character-class decomposition and CharSet construction helpers shared by
 * lint rules.
 *
 * @internal
 */
final class CharClassSets
{
    private function __construct() {}

    /**
     * @return list<NodeInterface>
     */
    public static function collectParts(NodeInterface $node): array
    {
        if ($node instanceof AlternationNode) {
            return $node->alternatives;
        }

        if ($node instanceof SequenceNode) {
            return $node->children;
        }

        return [$node];
    }

    /**
     * The members, but the shorthands and the properties of a class that
     * reads any character: "[\s\S\p{L}]" reads them all, whatever each of
     * these does.
     *
     * @param list<NodeInterface> $parts
     *
     * @return array<int, NodeInterface>
     */
    public static function membersThatCount(array $parts, bool $unicodeMode): array
    {
        $others = array_filter($parts, static fn (NodeInterface $part): bool => !$part instanceof CharTypeNode && !$part instanceof UnicodePropNode);

        return \count($others) < \count($parts) && self::readsAnyCharacter($parts, $unicodeMode) ? $others : $parts;
    }

    /**
     * The name of a property as PCRE2 compares it from 10.40, without its
     * braces: "{ C c }" and "{cc}" are "{Cc}". A "^" before it stays.
     */
    public static function propertyName(UnicodePropNode $property): string
    {
        return Ascii::lower(str_replace(['{', '}', ' ', '_', '-'], '', $property->prop));
    }

    /**
     * The ranges of numbers written in the class, "1-12" or "10-20", each
     * with the index of its first and last member and its two numbers. A
     * digit after the range may also stand apart, as in "1-35": a number is
     * read only where the range holds one digit, as "1-1" in "1-15", or the
     * digits around it repeat one or go on from its ends. Those that only go
     * on, as the "6" of "3-56", may still stand apart: "apart" says it.
     *
     * @param list<NodeInterface> $parts
     *
     * @return list<array{first: int, last: int, from: string, to: string, apart: bool}>
     */
    public static function numberRanges(array $parts): array
    {
        $ranges = [];
        foreach ($parts as $index => $part) {
            $start = $part instanceof RangeNode ? self::digit($part->start) : null;
            $end = $part instanceof RangeNode ? self::digit($part->end) : null;
            if (null === $start || null === $end || $start > $end) {
                continue;
            }

            for ($first = $index, $before = ''; null !== $digit = self::digit($parts[$first - 1] ?? null); $first--) {
                $before .= $digit;
            }
            $before = strrev($before);
            for ($last = $index, $after = ''; null !== $digit = self::digit($parts[$last + 1] ?? null); $last++) {
                $after .= $digit;
            }

            // "0-235-9" lists the digits but the 4, "1-90" all of them, and
            // "1-5678" goes on up to the 8.
            $next = $parts[$last + 1] ?? null;
            if ('' === $after || '190' === $before.$start.$end.$after || ($next instanceof RangeNode && null !== self::digit($next->start))
                || ($start !== $end && \strlen($after) > 1 && str_contains('0123456789', $end.$after))
            ) {
                continue;
            }

            $around = array_map(intval(...), Bytes::split($before.$after));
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

    public static function partCharSet(NodeInterface $node, bool $unicodeMode): ?ByteCharSet
    {
        if ($node instanceof LiteralNode || $node instanceof CharLiteralNode) {
            $codePoint = CodePoints::fromNode($node, $unicodeMode);
            if (null === $codePoint) {
                return null;
            }

            $set = ByteCharSet::fromRange($codePoint, $codePoint);

            return $set->isUnknown() ? null : $set;
        }

        if ($node instanceof RangeNode) {
            $start = CodePoints::fromNode($node->start, $unicodeMode);
            $end = CodePoints::fromNode($node->end, $unicodeMode);
            if (null === $start || null === $end) {
                return null;
            }

            $set = ByteCharSet::fromRange(min($start, $end), max($start, $end));

            return $set->isUnknown() ? null : $set;
        }

        if ($node instanceof CharTypeNode) {
            return self::fromCharType($node->value, $unicodeMode);
        }

        if ($node instanceof PosixClassNode) {
            return self::fromPosixClass($node->class);
        }

        return null;
    }

    public static function fromCharType(string $type, bool $unicodeMode): ?ByteCharSet
    {
        if ($unicodeMode && \in_array($type, ['d', 'D', 'w', 'W'], true)) {
            return null;
        }

        $set = match ($type) {
            'd' => ByteCharSet::fromRange(\ord('0'), \ord('9')),
            'D' => ByteCharSet::fromRange(\ord('0'), \ord('9'))->complement(),
            'w' => ByteCharSet::fromRange(\ord('0'), \ord('9'))
                ->union(ByteCharSet::fromRange(\ord('A'), \ord('Z')))
                ->union(ByteCharSet::fromRange(\ord('a'), \ord('z')))
                ->union(ByteCharSet::fromRange(\ord('_'), \ord('_'))),
            'W' => ByteCharSet::fromRange(\ord('0'), \ord('9'))
                ->union(ByteCharSet::fromRange(\ord('A'), \ord('Z')))
                ->union(ByteCharSet::fromRange(\ord('a'), \ord('z')))
                ->union(ByteCharSet::fromRange(\ord('_'), \ord('_')))
                ->complement(),
            's' => self::asciiWhitespace(),
            'S' => self::asciiWhitespace()->complement(),
            default => null,
        };

        if (null === $set || $set->isUnknown()) {
            return null;
        }

        return $set;
    }

    public static function fromPosixClass(string $class): ?ByteCharSet
    {
        $negated = str_starts_with($class, '^');
        $normalized = Ascii::lower(ltrim($class, '^'));

        $set = match ($normalized) {
            'digit' => ByteCharSet::fromRange(\ord('0'), \ord('9')),
            'lower' => ByteCharSet::fromRange(\ord('a'), \ord('z')),
            'upper' => ByteCharSet::fromRange(\ord('A'), \ord('Z')),
            'alpha' => ByteCharSet::fromRange(\ord('A'), \ord('Z'))
                ->union(ByteCharSet::fromRange(\ord('a'), \ord('z'))),
            'alnum' => ByteCharSet::fromRange(\ord('0'), \ord('9'))
                ->union(ByteCharSet::fromRange(\ord('A'), \ord('Z')))
                ->union(ByteCharSet::fromRange(\ord('a'), \ord('z'))),
            'word' => ByteCharSet::fromRange(\ord('0'), \ord('9'))
                ->union(ByteCharSet::fromRange(\ord('A'), \ord('Z')))
                ->union(ByteCharSet::fromRange(\ord('a'), \ord('z')))
                ->union(ByteCharSet::fromRange(\ord('_'), \ord('_'))),
            'xdigit' => ByteCharSet::fromRange(\ord('0'), \ord('9'))
                ->union(ByteCharSet::fromRange(\ord('A'), \ord('F')))
                ->union(ByteCharSet::fromRange(\ord('a'), \ord('f'))),
            'space' => self::asciiWhitespace(),
            default => null,
        };

        if (null === $set || $set->isUnknown()) {
            return null;
        }

        return $negated ? $set->complement() : $set;
    }

    public static function asciiWhitespace(): ByteCharSet
    {
        $set = ByteCharSet::empty();
        foreach ([9, 10, 11, 12, 13, 32] as $code) {
            $set = $set->union(ByteCharSet::fromRange($code, $code));
        }

        return $set;
    }

    public static function isSubset(ByteCharSet $candidate, ByteCharSet $other): bool
    {
        if ($candidate->isUnknown() || $other->isUnknown()) {
            return false;
        }

        return !$candidate->intersects($other->complement());
    }

    /**
     * Whether the members read any character between them: a shorthand, a
     * property or a POSIX class beside its complement, or, read as bytes,
     * every one of them, alone or in a range.
     *
     * @param list<NodeInterface> $parts
     */
    public static function readsAnyCharacter(array $parts, bool $unicodeMode): bool
    {
        $bytes = $sides = [];
        foreach ($parts as $part) {
            [$start, $end] = array_map(
                static fn (NodeInterface $member): ?int => $member instanceof ControlCharNode ? $member->codePoint : CodePoints::fromNode($member, $unicodeMode),
                $part instanceof RangeNode ? [$part->start, $part->end] : [$part, $part],
            );
            if (!$unicodeMode && null !== $start && null !== $end && $start <= $end && $end <= 0xFF) {
                $bytes += array_fill($start, $end - $start + 1, true);

                continue;
            }

            [$name, $isComplement] = match (true) {
                $part instanceof CharTypeNode => [Ascii::lower($part->value), Ascii::lower($part->value) !== $part->value],
                $part instanceof UnicodePropNode => ['\p'.ltrim(self::propertyName($part), '^'), str_starts_with(self::propertyName($part), '^')],
                $part instanceof PosixClassNode => ['[:'.ltrim($part->class, '^'), str_starts_with($part->class, '^')],
                default => [null, false],
            };
            if (null === $name) {
                continue;
            }

            $sides[$name][$isComplement ? 'out' : 'in'] = true;
            if (2 === \count($sides[$name])) {
                return true;
            }
        }

        return 0x100 === \count($bytes);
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
