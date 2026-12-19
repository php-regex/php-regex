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
use PHPRegex\Parser\Node\NodeInterface;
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

        // Of a range and a shorthand that match alike, the range goes. Each
        // element goes when the ones still there cover it, so the class
        // without all of them matches the same.
        $removed = [];
        foreach ([...$characters, ...$others] as $index) {
            $set = $entries[$index]['set'];
            if (null === $set) {
                continue;
            }

            $union = ByteCharSet::empty();
            foreach ($entries as $j => $other) {
                if ($j !== $index && !isset($removed[$j]) && null !== $other['set']) {
                    $union = $union->union($other['set']);
                }
            }

            if (CharClassSets::isSubset($set, $union) && !self::isLeftToTheRedundantRule($index, $entries)) {
                $removed[$index] = $set;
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
     */
    private static function isLeftToTheRedundantRule(int $index, array $entries): bool
    {
        $codePoints = $entries[$index]['codePoints'];
        $set = $entries[$index]['set'];
        if (null === $codePoints || null === $set) {
            return false;
        }

        [$start, $end] = $codePoints;
        $isRange = $entries[$index]['node'] instanceof RangeNode;
        $union = ByteCharSet::empty();
        foreach ($entries as $j => $other) {
            if ($j === $index || null === $other['codePoints']) {
                continue;
            }

            if (null !== $other['set']) {
                $union = $union->union($other['set']);
            }

            [$otherStart, $otherEnd] = $other['codePoints'];
            if ($isRange && $other['node'] instanceof RangeNode
                && $start <= $otherEnd && $otherStart <= $end
                && ($start < $otherStart || $otherEnd < $end)
                && ($otherStart < $start || $end < $otherEnd)
            ) {
                return true;
            }
        }

        return CharClassSets::isSubset($set, $union);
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
