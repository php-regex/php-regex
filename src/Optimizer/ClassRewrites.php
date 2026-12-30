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

namespace PHPRegex\Optimizer;

use PHPRegex\Parser\Analysis\SlippedRanges;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Text\Ascii;

/**
 * The character classes of a pattern for Rewriter: a class written as the
 * shorthand it stands for, "[0-9]" as "\d"; the members of a class sorted,
 * merged and written as ranges; the classes of an alternation merged into
 * one, and an alternation of single characters written as a class.
 *
 * It shares the rewriter's RewriteState, and reads the parts of a class
 * the rewriter has already rewritten.
 *
 * @internal
 */
final class ClassRewrites
{
    private const CHAR_CLASS_META = [']' => true, '\\' => true, '^' => true, '-' => true];

    public function __construct(
        private readonly RewriteState $state,
        private readonly bool $optimizeDigits = true,
        private readonly bool $ranges = true,
        private readonly bool $canonicalizeCharClasses = true,
    ) {}

    /**
     * The shorthand the class stands for, "\d" or "\D", or null.
     *
     * "\d" is the ten ASCII digits under every locale, as C's isdigit()
     * is; with Unicode properties it matches every decimal digit, as
     * U+0663. A word class is never written "\w": with Unicode properties
     * "\w" matches every letter, and without them PHP builds its table
     * from LC_CTYPE once a program calls setlocale(), where a Latin-1
     * locale makes it take "\xE9".
     *
     * @param array<NodeInterface> $parts the members of the class, as written
     */
    public function shorthand(CharClassNode $node, array $parts): ?CharTypeNode
    {
        if ($this->optimizeDigits && !$this->state->unicodeProperties && 1 === \count($parts)) {
            $part = $parts[0];
            if ($part instanceof RangeNode && $part->start instanceof LiteralNode && $part->end instanceof LiteralNode) {
                if ('0' === $part->start->value && '9' === $part->end->value) {
                    $this->state->changed(Rewriter::DIGITS);

                    return new CharTypeNode($node->isNegated ? 'D' : 'd', $node->startPosition, $node->endPosition);
                }
            }
        }

        return null;
    }

    /**
     * The members of a class sorted and merged, when the option is on, and
     * whether that rebuilt them. A class whose members would only move
     * keeps the order it is written in: "[a-zA-Z0-9_]" sorted is no
     * shorter, where "[cbaa]" becomes "[a-c]". So does one that sorted is
     * longer in the pattern it stands in, "[^>=<]{1}" under "<" as the
     * delimiter, one as long that would gain a range between punctuation
     * marks, "[>=<]" being "[<->]", and one beside a range that looks like
     * a slip.
     *
     * @param CharClassNode        $node  the class, as written
     * @param array<NodeInterface> $parts
     *
     * @return array{0: array<NodeInterface>, 1: bool}
     */
    public function canonicalized(CharClassNode $node, array $parts): array
    {
        if (!$this->canonicalizeCharClasses || SlippedRanges::areIn(array_values($parts))) {
            return [$parts, false];
        }

        [$normalizedParts, $normalizedChanged] = $this->normalizeCharClassParts($parts);
        if (!$normalizedChanged || self::members($normalizedParts) === self::members($parts)) {
            return [$parts, false];
        }

        // Ranges are taken apart and built again: only members that
        // read otherwise were rewritten.
        if ($this->partsToString($normalizedParts) !== $this->partsToString($parts)) {
            [$sorted, $asWritten] = array_map(static fn (array $members): CharClassNode => new CharClassNode(new AlternationNode($members, $node->startPosition, $node->endPosition), $node->isNegated, $node->startPosition, $node->endPosition), [$normalizedParts, $parts]);
            $longer = \strlen($this->state->written($sorted)) <=> \strlen($this->state->written($asWritten));
            if ($longer > 0 || (0 === $longer && self::joinsPunctuation($normalizedParts, $parts))) {
                return [$parts, false];
            }

            $this->state->changed(Rewriter::CLASS_MEMBERS);
        }

        return [$normalizedParts, true];
    }

    /**
     * @param array<NodeInterface> $alternatives
     *
     * @phpstan-assert-if-true array<LiteralNode> $alternatives
     */
    public function canAlternationBeCharClass(array $alternatives): bool
    {
        if (empty($alternatives)) {
            return false;
        }

        foreach ($alternatives as $alt) {
            if (!$alt instanceof LiteralNode) {
                return false;
            }
            if (1 !== \strlen($alt->value)) {  // Also excludes empty strings
                return false;
            }
            if (isset(self::CHAR_CLASS_META[$alt->value])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Merges adjacent character class nodes in an alternation.
     * For example: [a-z]|[0-9] becomes [a-z0-9]
     *
     * @param array<NodeInterface>                $alternatives
     * @param \Closure(list<NodeInterface>): bool $areReadApart whether a class of some members holds what each does
     * @param \Closure(NodeInterface): bool       $staysAlone   whether a class is not written with others
     *
     * @return array<NodeInterface>
     */
    public function mergeAdjacentCharClasses(array $alternatives, \Closure $areReadApart, \Closure $staysAlone): array
    {
        if (\count($alternatives) < 2) {
            return $alternatives;
        }

        $merged = [];
        $i = 0;

        while ($i < \count($alternatives)) {
            $current = $alternatives[$i];

            // Check if current is a character class or a char type that can be converted
            $isCharClass = $current instanceof CharClassNode && !$current->isNegated && !$staysAlone($current);
            $isCharType = $current instanceof CharTypeNode && $this->canConvertCharTypeToCharClass($current);

            if (!$isCharClass && !$isCharType) {
                $merged[] = $current;
                $i++;

                continue;
            }

            // Look ahead to find adjacent character classes or char types
            $nodesToMerge = [$current];
            $j = $i + 1;

            while ($j < \count($alternatives)) {
                $next = $alternatives[$j];
                $isNextCharClass = $next instanceof CharClassNode && !$next->isNegated && !$staysAlone($next);
                $isNextCharType = $next instanceof CharTypeNode && $this->canConvertCharTypeToCharClass($next);

                if ($isNextCharClass || $isNextCharType) {
                    $nodesToMerge[] = $next;
                    $j++;
                } else {
                    break;
                }
            }

            // If we found multiple adjacent character classes/char types, merge them
            if (\count($nodesToMerge) > 1 && $areReadApart($this->membersOf($nodesToMerge))) {
                $merged[] = $this->mergeCharClassesAndCharTypes($nodesToMerge);
                $i = $j;
            } else {
                array_push($merged, ...$nodesToMerge);
                $i = $j;
            }
        }

        return $merged;
    }

    /**
     * Whether sorting the members made a range that starts or ends on
     * punctuation, "<->" for "<=>": no shorter than what it replaces, it
     * says less.
     *
     * @param array<NodeInterface> $sorted
     * @param array<NodeInterface> $parts  the members, as written
     */
    private static function joinsPunctuation(array $sorted, array $parts): bool
    {
        return [] !== array_diff(self::punctuationRanges($sorted), self::punctuationRanges($parts));
    }

    /**
     * @param array<NodeInterface> $parts
     *
     * @return list<string>
     */
    private static function punctuationRanges(array $parts): array
    {
        $ranges = [];
        foreach ($parts as $part) {
            if ($part instanceof RangeNode && $part->start instanceof LiteralNode && $part->end instanceof LiteralNode
                && (!Ascii::isAlnum($part->start->value) || !Ascii::isAlnum($part->end->value))) {
                $ranges[] = $part->start->value.'-'.$part->end->value;
            }
        }

        return $ranges;
    }

    /**
     * The members of a class in an order that does not depend on how it is
     * written: an ASCII character or range as the bytes it covers, "-" and
     * "\-" alike, any other member as the node it is, which normalizing
     * keeps.
     *
     * @param array<NodeInterface> $parts
     *
     * @return list<string>
     */
    private static function members(array $parts): array
    {
        $members = [];
        foreach ($parts as $part) {
            if ($part instanceof LiteralNode && 1 === \strlen($part->value) && \ord($part->value) < 0x80) {
                $members[] = \ord($part->value).'-'.\ord($part->value);
            } elseif ($part instanceof RangeNode
                && $part->start instanceof LiteralNode
                && $part->end instanceof LiteralNode
                && 1 === \strlen($part->start->value)
                && 1 === \strlen($part->end->value)
                && \ord($part->start->value) < 0x80
                && \ord($part->end->value) < 0x80
            ) {
                $members[] = min(\ord($part->start->value), \ord($part->end->value)).'-'.max(\ord($part->start->value), \ord($part->end->value));
            } else {
                $members[] = 'node '.spl_object_id($part);
            }
        }
        sort($members);

        return $members;
    }

    /**
     * Classify a character by its ASCII category for range merging: two
     * neighbours of two categories are joined only where a range of the
     * author's holds both, "[ -~]" staying whole and "[0-9:]" no "[0-:]".
     *
     * @param int $ord the ASCII ordinal of the character
     *
     * @return int category: 0=other, 1=digits, 2=uppercase, 3=lowercase
     */
    private function getCharCategory(int $ord): int
    {
        if ($ord >= 48 && $ord <= 57) { // 0-9
            return 1;
        }
        if ($ord >= 65 && $ord <= 90) { // A-Z
            return 2;
        }
        if ($ord >= 97 && $ord <= 122) { // a-z
            return 3;
        }

        return 0; // other
    }

    /**
     * @param array<NodeInterface> $parts
     *
     * @return array{0: array<NodeInterface>, 1: bool}
     */
    private function normalizeCharClassParts(array $parts): array
    {
        // "joined" is a character a range as written goes on through from
        // the one before.
        /** @var array<int, array{start: int, end: int, fromRange: bool, joined: bool}> $scalarChars */
        $scalarChars = [];
        // The members and the ends of ranges that write a character, which
        // keeps the first spelling it has: "\/" stays "\/".
        $written = [];
        $otherParts = [];
        $changed = false;

        foreach ($parts as $part) {
            // Only an ASCII byte is the same character in both modes: a lone
            // byte above 0x7F (byte mode) is no code point, and stays as written.
            if ($part instanceof LiteralNode && 1 === \strlen($part->value) && \ord($part->value) < 0x80) {
                $ord = \ord($part->value);
                $written[$ord] ??= $part;
                if (isset($scalarChars[$ord])) {
                    $scalarChars[$ord]['start'] = min($scalarChars[$ord]['start'], $part->startPosition);
                    $scalarChars[$ord]['end'] = max($scalarChars[$ord]['end'], $part->endPosition);
                    $changed = true;
                } else {
                    $scalarChars[$ord] = ['start' => $part->startPosition, 'end' => $part->endPosition, 'fromRange' => false, 'joined' => false];
                }

                continue;
            }

            if ($part instanceof RangeNode
                && $part->start instanceof LiteralNode
                && $part->end instanceof LiteralNode
                && 1 === \strlen($part->start->value)
                && 1 === \strlen($part->end->value)
                && \ord($part->start->value) < 0x80
                && \ord($part->end->value) < 0x80
            ) {
                $startOrd = \ord($part->start->value);
                $endOrd = \ord($part->end->value);
                $written[$startOrd] ??= $part->start;
                $written[$endOrd] ??= $part->end;
                if ($startOrd > $endOrd) {
                    [$startOrd, $endOrd] = [$endOrd, $startOrd];
                }
                for ($ord = $startOrd; $ord <= $endOrd; $ord++) {
                    if (isset($scalarChars[$ord])) {
                        $scalarChars[$ord]['start'] = min($scalarChars[$ord]['start'], $part->startPosition);
                        $scalarChars[$ord]['end'] = max($scalarChars[$ord]['end'], $part->endPosition);
                        $scalarChars[$ord]['fromRange'] = true;
                        $scalarChars[$ord]['joined'] = $scalarChars[$ord]['joined'] || $ord > $startOrd;
                    } else {
                        $scalarChars[$ord] = [
                            'start' => $part->startPosition,
                            'end' => $part->endPosition,
                            'fromRange' => true,
                            'joined' => $ord > $startOrd,
                        ];
                    }
                }
                $changed = true;

                continue;
            }

            $otherParts[] = $part;
        }

        if (empty($scalarChars)) {
            return [$parts, $changed];
        }

        ksort($scalarChars);

        $normalized = [];
        $hasRange = false;
        $rangeStart = 0;
        $rangeEnd = 0;
        $rangeStartPos = 0;
        $rangeEndPos = 0;
        $rangeHasExplicit = false;
        $rangeCategory = 0;

        foreach ($scalarChars as $ord => $pos) {
            $ord = (int) $ord;
            $posStart = (int) $pos['start'];
            $posEnd = (int) $pos['end'];
            $fromRange = (bool) $pos['fromRange'];

            if (!$hasRange) {
                $rangeStart = $ord;
                $rangeEnd = $ord;
                $rangeStartPos = $posStart;
                $rangeEndPos = $posEnd;
                $rangeHasExplicit = $fromRange;
                $rangeCategory = $this->getCharCategory($ord);
                $hasRange = true;

                continue;
            }

            $category = $this->getCharCategory($ord);
            $canMerge = $ord === $rangeEnd + 1;
            if ($canMerge && $this->ranges && !$pos['joined'] && $category !== $rangeCategory) {
                $canMerge = false;
            }

            if ($canMerge) {
                $rangeEnd = $ord;
                $rangeEndPos = max($rangeEndPos, $posEnd);
                $rangeHasExplicit = $rangeHasExplicit || $fromRange;
                $rangeCategory = $category;

                continue;
            }

            $normalized = array_merge(
                $normalized,
                $this->buildRangeOrLiteral(
                    $rangeStart,
                    $rangeEnd,
                    $rangeStartPos,
                    $rangeEndPos,
                    $written,
                    $this->shouldBuildRange($rangeStart, $rangeEnd, $rangeHasExplicit),
                ),
            );
            $rangeStart = $ord;
            $rangeEnd = $ord;
            $rangeStartPos = $posStart;
            $rangeEndPos = $posEnd;
            $rangeHasExplicit = $fromRange;
            $rangeCategory = $category;
        }

        $normalized = array_merge(
            $normalized,
            $this->buildRangeOrLiteral(
                $rangeStart,
                $rangeEnd,
                $rangeStartPos,
                $rangeEndPos,
                $written,
                $this->shouldBuildRange($rangeStart, $rangeEnd, $rangeHasExplicit),
            ),
        );

        $finalParts = array_merge($normalized, $otherParts);

        return [$finalParts, $changed || \count($finalParts) !== \count($parts)];
    }

    /**
     * @param array<int, LiteralNode> $written what writes each character, by its code point
     *
     * @return array<NodeInterface>
     */
    private function buildRangeOrLiteral(int $startOrd, int $endOrd, int $startPos, int $endPos, array $written, bool $allowRange = true): array
    {
        // A character nothing writes, one inside a range, has no text.
        $literal = fn (int $ord): LiteralNode => $written[$ord] ?? new LiteralNode($this->charFromCodePoint($ord), $startPos, $startPos);

        // Only create a range if it covers 3 or more characters to save space
        if (!$allowRange || $endOrd - $startOrd < 2) {
            return array_map($literal, range($startOrd, $endOrd));
        }

        return [new RangeNode($literal($startOrd), $literal($endOrd), $startPos, $endPos)];
    }

    private function shouldBuildRange(int $startOrd, int $endOrd, bool $hasExplicitRange): bool
    {
        if ($hasExplicitRange) {
            return true;
        }

        return 45 !== $startOrd && 45 !== $endOrd;
    }

    private function charFromCodePoint(int $codePoint): string
    {
        $char = mb_chr($codePoint);

        return false !== $char ? $char : '';
    }

    /**
     * @param array<NodeInterface> $parts
     */
    private function partsToString(array $parts): string
    {
        return implode('', array_map($this->state->spelling(...), $parts));
    }

    /**
     * Checks if a CharTypeNode can be converted to a CharClassNode.
     */
    private function canConvertCharTypeToCharClass(CharTypeNode $node): bool
    {
        // For now, only handle \d (digits) which can be converted to [0-9]
        if ('d' !== $node->value) {
            return false;
        }

        if ($this->state->unicodeProperties) {
            return false;
        }

        return $this->optimizeDigits;
    }

    /**
     * Converts a CharTypeNode to an equivalent CharClassNode.
     */
    private function convertCharTypeToCharClass(CharTypeNode $node): CharClassNode
    {
        $startPos = $node->startPosition;
        $endPos = $node->endPosition;

        return match ($node->value) {
            'd' => new CharClassNode(
                new RangeNode(
                    new LiteralNode('0', $startPos, $startPos + 1),
                    new LiteralNode('9', $startPos + 1, $startPos + 2),
                    $startPos,
                    $startPos + 2,
                ),
                false,
                $startPos,
                $endPos,
            ),
            default => throw new \LogicException("Unsupported char type: {$node->value}"),
        };
    }

    /**
     * The members of character classes and char types, in the order written.
     *
     * @param array<NodeInterface> $nodes
     *
     * @return list<NodeInterface>
     */
    private function membersOf(array $nodes): array
    {
        $members = [];
        foreach ($nodes as $node) {
            if ($node instanceof CharTypeNode) {
                $node = $this->convertCharTypeToCharClass($node);
            }
            if ($node instanceof CharClassNode) {
                array_push($members, ...($node->expression instanceof AlternationNode ? array_values($node->expression->alternatives) : [$node->expression]));
            }
        }

        return $members;
    }

    /**
     * Merges character classes and char types into a single character class.
     *
     * @param array<NodeInterface> $nodes
     */
    private function mergeCharClassesAndCharTypes(array $nodes): CharClassNode
    {
        $startPos = $nodes[0]->getStartPosition();
        $endPos = $nodes[\count($nodes) - 1]->getEndPosition();

        // A member an earlier class already holds is not written again:
        // "[ab]|[ba]" is "[ab]", "[0-9]|\d" is "[0-9]". The order of the
        // others stays.
        $seen = [];
        $parts = [];
        foreach ($this->membersOf($nodes) as $part) {
            $key = $part::class.' '.$this->state->spelling($part);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $parts[] = $part;
            }
        }

        // Create a new alternation with all parts
        $mergedExpression = 1 === \count($parts) ? $parts[0] : new AlternationNode($parts, $startPos, $endPos);

        return new CharClassNode($mergedExpression, false, $startPos, $endPos);
    }
}
