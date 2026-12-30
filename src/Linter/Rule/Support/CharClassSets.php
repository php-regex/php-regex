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
use PHPRegex\Parser\Syntax\PropertyNames;
use PHPRegex\Parser\Text\Ascii;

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
     * braces: "{ C c }", "{C_c}" and "{cc}" are "{Cc}". A "^" before it
     * stays.
     */
    public static function propertyName(UnicodePropNode $property): string
    {
        return PropertyNames::loose(str_replace(['{', '}'], '', $property->prop));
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
}
