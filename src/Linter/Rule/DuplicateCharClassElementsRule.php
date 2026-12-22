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
use PHPRegex\Linter\Rule\Support\ClassMemberSets;
use PHPRegex\Linter\Rule\Support\CodePoints;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;

/**
 * Detects character-class elements whose matches are fully covered by the
 * other elements of the same class, as PCRE reads them under the options
 * in force there, each named with the elements that cover it.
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
                self::hold($held, $entry['set']->ranges(), 1);
                if (null !== $entry['codePoints']) {
                    self::hold($heldByCharacters, $entry['set']->ranges(), 1);
                }
            }
        }

        // The ASCII sets pick the elements the others seem to cover, at no
        // cost: most classes hold none.
        $picked = [];
        foreach ([...$characters, ...$others] as $index) {
            $set = $entries[$index]['set'];
            if (null !== $set && self::isReadWhole($entries[$index]['node'], $unicodeMode)
                && self::isHeldTwice($held, $set->ranges()) && !self::isLeftToTheRedundantRule($index, $entries, $heldByCharacters)
            ) {
                $picked[] = $index;
            }
        }

        return [] === $picked ? [] : $this->violations($node, $entries, $picked, $context);
    }

    /**
     * The findings among the picked elements: those the others cover as
     * PCRE reads them under the options in force. Under i and u "a" matches
     * "A", which "[:lower:]" leaves out, and "(?aW)" keeps "\w" to ASCII
     * beside a "[:lower:]" that is not.
     *
     * @param array<int, array{node: NodeInterface, set: ByteCharSet|null, codePoints: array{int, int}|null}> $entries
     * @param non-empty-list<int>                                                                             $picked  characters and ranges first
     *
     * @return list<RuleViolation>
     */
    private function violations(CharClassNode $class, array $entries, array $picked, LintContext $context): array
    {
        $sets = new ClassMemberSets($context);
        if (!$sets->areReadApart(array_column($entries, 'node'))) {
            return [];
        }

        $matched = [];
        foreach ($picked as $index) {
            $set = $sets->of($entries[$index]['node'], $entries[$index]['codePoints']);
            if (null !== $set) {
                $matched[$index] = $set;
            }
        }

        // The other elements matter at the characters of these alone.
        $asked = CharSet::fromRanges(array_merge([], ...array_map(static fn (CharSet $set): array => $set->ranges, array_values($matched))));
        $among = [];
        $held = [];
        foreach ($entries as $index => $entry) {
            $among[$index] = $matched[$index] ?? (null === $entry['codePoints']
                ? $sets->of($entry['node'], null)?->intersect($asked)
                : $sets->ofWrittenAmong($entry['codePoints'], $asked));
            self::hold($held, $among[$index]->ranges ?? [], 1);
        }

        // Of a range and a shorthand that match alike, the range goes. Each
        // element goes when the ones still there cover it, so the class
        // without all of them matches the same.
        $removed = [];
        foreach ($matched as $index => $set) {
            if (self::isHeldTwice($held, $set->ranges)) {
                $removed[$index] = $set;
                self::hold($held, $set->ranges, -1);
            }
        }

        $kept = [];
        foreach ($entries as $index => $entry) {
            if (!isset($removed[$index]) && null !== $among[$index]) {
                $kept[] = ['node' => $entry['node'], 'set' => $among[$index]];
            }
        }

        $violations = [];
        ksort($removed);
        // Whether each element so far goes, so that the next one kept
        // starts the class.
        $startsTheClass = !$class->isNegated;
        foreach ($removed as $index => $set) {
            $startsTheClass = $startsTheClass && \count($violations) === $index;
            $next = isset($entries[$index + 1]) && !isset($removed[$index + 1]) ? SourceQuote::of($entries[$index + 1]['node'], $context) : '';
            $sign = match (true) {
                // A bare hyphen joins what stands before it to what
                // follows, "[+0-9-.\d]" becoming "[+-.\d]".
                str_starts_with($next, '-') && $index > 0 && ('-' !== $next || isset($entries[$index + 2])) => '-',
                // A bare caret negates the class it starts.
                str_starts_with($next, '^') && $startsTheClass => '^',
                default => null,
            };
            $violations[] = $this->violation($entries[$index]['node'], $set, $kept, $sign, $context);
        }

        return $violations;
    }

    /**
     * @param list<array{node: NodeInterface, set: CharSet}> $kept the other elements the class keeps
     * @param string|null                                    $sign the sign after the element that turns into syntax without it
     */
    private function violation(NodeInterface $element, CharSet $set, array $kept, ?string $sign, LintContext $context): RuleViolation
    {
        $quote = SourceQuote::of($element, $context);
        $covering = [];
        foreach ($kept as $other) {
            $shared = $set->intersect($other['set']);
            if ($shared->ranges === $set->ranges) {
                $covering = [SourceQuote::of($other['node'], $context)];

                break;
            }

            if (!$shared->isEmpty()) {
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
            null === $sign
                ? \sprintf('Remove "%s": the class matches the same characters without it.', $quote)
                : \sprintf('Remove "%s" and escape the "%s" after it: the class matches the same characters.', $quote, $sign),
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

        if (self::isHeldTwice($heldByCharacters, $set->ranges())) {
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
     * Whether the rule reads the element from its ASCII set: not a negated
     * shorthand or POSIX class, which matches past ASCII, nor under u a
     * shorthand or a POSIX class but "[:xdigit:]", which Unicode widens.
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
     * Adds $count to the number of elements holding each character of a set.
     *
     * @param array<int, int>        $held
     * @param array<array{int, int}> $ranges the set's
     */
    private static function hold(array &$held, array $ranges, int $count): void
    {
        foreach ($ranges as [$first, $last]) {
            for ($character = $first; $character <= $last; $character++) {
                $held[$character] = ($held[$character] ?? 0) + $count;
            }
        }
    }

    /**
     * Whether two elements or more hold each character of a set.
     *
     * @param array<int, int>        $held
     * @param array<array{int, int}> $ranges the set's
     */
    private static function isHeldTwice(array $held, array $ranges): bool
    {
        foreach ($ranges as [$first, $last]) {
            for ($character = $first; $character <= $last; $character++) {
                if (($held[$character] ?? 0) < 2) {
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
