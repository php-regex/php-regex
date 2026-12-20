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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Linter\Rule\Support\CharClassSets;
use PHPRegex\Linter\Rule\Support\CodePoints;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;

/**
 * Detects character-class elements whose matches are fully covered by the
 * other elements of the same class, each named with the elements that
 * cover it.
 *
 * A character written twice, a range that holds another and two ranges
 * that overlap are left to the redundant-elements rule, which names the
 * character or the range they repeat: one element is reported once.
 *
 * @internal
 */
final class DuplicateCharClassElementsRule extends AbstractLintRule
{
    public const ID = 'regex.lint.charclass.duplicateChars';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [CharClassNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof CharClassNode) {
            return [];
        }

        $parts = CharClassSets::collectParts($node->expression);
        if (\count($parts) < 2) {
            return [];
        }

        $unicodeMode = $context->pattern->unicodeMode;

        $entries = [];
        $characters = [];
        $others = [];
        foreach ($parts as $index => $part) {
            $set = CharClassSets::partCharSet($part, $unicodeMode);
            $codePoints = self::codePoints($part, $unicodeMode);
            $entries[$index] = [
                'node' => $part,
                'set' => $set instanceof ByteCharSet && !$set->isUnknown() && !$set->isEmpty() ? $set : null,
                'codePoints' => $codePoints,
            ];
            if (null === $codePoints) {
                $others[] = $index;
            } else {
                $characters[] = $index;
            }
        }

        // How many elements hold each byte: every one the rule reads, and
        // the characters and ranges alone, which the redundant-elements
        // rule reads. An element is covered where each of its bytes is held
        // twice, by it and by another, at one pass over its bytes however
        // wide the class.
        $held = [];
        $heldByCharacters = [];
        foreach ($entries as $entry) {
            if (null !== $entry['set']) {
                self::hold($held, $entry['set'], 1);
                if (null !== $entry['codePoints']) {
                    self::hold($heldByCharacters, $entry['set'], 1);
                }
            }
        }

        // Of a range and a shorthand that match alike, the range goes. Each
        // element goes when the ones still there cover it, so the class
        // without all of them matches the same.
        $removed = [];
        foreach ([...$characters, ...$others] as $index) {
            $set = $entries[$index]['set'];
            if (null === $set || !self::isReadWhole($entries[$index]['node'], $unicodeMode)) {
                continue;
            }

            if (self::isHeldTwice($held, $set) && !self::isLeftToTheRedundantRule($index, $entries, $heldByCharacters)) {
                $removed[$index] = $set;
                self::hold($held, $set, -1);
            }
        }

        $kept = [];
        foreach ($entries as $j => $entry) {
            if (!isset($removed[$j]) && null !== $entry['set']) {
                $kept[] = ['node' => $entry['node'], 'set' => $entry['set']];
            }
        }

        $violations = [];
        ksort($removed);
        foreach ($removed as $index => $set) {
            $violations[] = $this->violation($entries[$index]['node'], $set, $kept, $context);
        }

        return $violations;
    }

    /**
     * @param list<array{node: NodeInterface, set: ByteCharSet}> $kept the other elements the class keeps
     */
    private function violation(NodeInterface $element, ByteCharSet $set, array $kept, LintContext $context): RuleViolation
    {
        $quote = SourceQuote::of($element, $context);
        $covering = [];
        foreach ($kept as $other) {
            if (CharClassSets::isSubset($set, $other['set'])) {
                $covering = [SourceQuote::of($other['node'], $context)];

                break;
            }

            if ($set->intersects($other['set'])) {
                $covering[] = SourceQuote::of($other['node'], $context);
            }
        }

        if ([$quote] === $covering) {
            return RuleViolation::at(
                self::ID,
                \sprintf('Character class element "%s"', $quote),
                $element->getStartPosition(),
                ' is written twice in the class.',
                'Remove one of the two.',
                end: $element->getEndPosition(),
            );
        }

        $named = array_map(static fn (string $other): string => '"'.$other.'"', $covering);
        $list = array_pop($named) ?? '';
        if ([] !== $named) {
            $list = implode(', ', $named).' and '.$list;
        }

        return RuleViolation::at(
            self::ID,
            \sprintf('Character class element "%s"', $quote),
            $element->getStartPosition(),
            \sprintf(' is covered by %s.', $list),
            \sprintf('Remove "%s": the class matches the same characters without it.', $quote),
            end: $element->getEndPosition(),
        );
    }

    /**
     * Whether the redundant-elements rule names the element: a character
     * or a range the other characters and ranges of the class cover, or a
     * range that partly overlaps another.
     *
     * @param array<int, array{node: NodeInterface, set: ByteCharSet|null, codePoints: array{int, int}|null}> $entries
     * @param array<int, int>                                                                                 $heldByCharacters how many characters and ranges hold each byte
     */
    private static function isLeftToTheRedundantRule(int $index, array $entries, array $heldByCharacters): bool
    {
        $codePoints = $entries[$index]['codePoints'];
        $set = $entries[$index]['set'];
        if (null === $codePoints || null === $set) {
            return false;
        }

        if (self::isHeldTwice($heldByCharacters, $set)) {
            return true;
        }

        if (!$entries[$index]['node'] instanceof RangeNode) {
            return false;
        }

        [$start, $end] = $codePoints;
        foreach ($entries as $j => $other) {
            if ($j === $index || null === $other['codePoints'] || !$other['node'] instanceof RangeNode) {
                continue;
            }

            [$otherStart, $otherEnd] = $other['codePoints'];
            if ($start <= $otherEnd && $otherStart <= $end
                && ($start < $otherStart || $otherEnd < $end)
                && ($otherStart < $start || $end < $otherEnd)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the set the rule reads for the element is all it matches, so
     * that the others covering that set cover the element: the sets hold
     * ASCII only, and leave out what a negated shorthand or POSIX class
     * matches past it, and under u what Unicode adds to "\s" and to every
     * POSIX class but "[:xdigit:]".
     */
    private static function isReadWhole(NodeInterface $element, bool $unicodeMode): bool
    {
        if ($element instanceof CharTypeNode) {
            return !$unicodeMode && \in_array($element->value, ['d', 's', 'w'], true);
        }

        if ($element instanceof PosixClassNode) {
            return !str_starts_with($element->class, '^') && (!$unicodeMode || 'xdigit' === $element->class);
        }

        return true;
    }

    /**
     * Adds $count to the number of elements holding each byte of the set.
     *
     * @param array<int, int> $held
     */
    private static function hold(array &$held, ByteCharSet $set, int $count): void
    {
        foreach ($set->ranges() as [$first, $last]) {
            for ($byte = $first; $byte <= $last; $byte++) {
                $held[$byte] = ($held[$byte] ?? 0) + $count;
            }
        }
    }

    /**
     * Whether two elements or more hold each byte of the set.
     *
     * @param array<int, int> $held
     */
    private static function isHeldTwice(array $held, ByteCharSet $set): bool
    {
        foreach ($set->ranges() as [$first, $last]) {
            for ($byte = $first; $byte <= $last; $byte++) {
                if (($held[$byte] ?? 0) < 2) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The first and the last code point of a character or a range the
     * class writes, as the redundant-elements rule reads them; null for
     * any other element.
     *
     * @return array{int, int}|null
     */
    private static function codePoints(NodeInterface $part, bool $unicodeMode): ?array
    {
        if ($part instanceof RangeNode) {
            $start = CodePoints::fromNode($part->start, $unicodeMode);
            $end = CodePoints::fromNode($part->end, $unicodeMode);

            return null === $start || null === $end ? null : [$start, $end];
        }

        $codePoint = CodePoints::fromNode($part, $unicodeMode);

        return null === $codePoint ? null : [$codePoint, $codePoint];
    }
}
