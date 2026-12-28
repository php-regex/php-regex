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

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\RepeatedCasePair;
use PHPRegex\Linter\Rule\Support\CharClassSets;
use PHPRegex\Linter\Rule\Support\CodePoints;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\Validation\OtherCases;

/**
 * Detects duplicate characters and overlapping ranges inside a character class.
 * Not in one that writes a single mark or connector several times beside a
 * "\w", which PCRE2 would read as that character alone and make a repeat
 * possessive before (see AutoPossession::writtenOnceDecidesBesideARepeat()).
 * In a pattern the JIT of the target may misread (see
 * LintContext::jitMayMisread()) the elements to take out are not named where
 * the class then holds one letter, or its two cases, which PCRE2 compiles as
 * that letter; any other class it compiles as before.
 *
 * @internal
 */
final class RedundantCharClassRule extends AbstractLintRule
{
    public const ID = 'regex.lint.charclass.redundant';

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
        if (!$node instanceof CharClassNode || SuspiciousCharClassPipeRule::reports($node, $context)) {
            return [];
        }

        // The second "1" of "[1-31]" ends a number: removing it would hide
        // the mistake.
        $members = CharClassSets::collectParts($node->expression);
        $parts = array_diff_key($members, SuspiciousCharClassRangeRule::membersNamedIn($node, $context));

        $unicodeMode = $context->pattern->unicodeMode;
        $source = $context->pattern->source;

        $ranges = [];
        $literals = [];
        // The characters each member is a byte of, null for one written as
        // it is, and where the class writes each of those characters first.
        $rangeOrigins = [];
        $literalOrigins = [];
        $written = [];
        $redundant = false;
        $redundantNotes = [];
        $redundantOverflow = 0;

        foreach ($parts as $part) {
            if (!$part instanceof RangeNode) {
                $codePoint = CodePoints::fromNode($part, $unicodeMode);
                if (null !== $codePoint) {
                    $origin = self::origin($part, $unicodeMode, $source);
                    self::write($origin, $written);
                    if (isset($literals[$codePoint])) {
                        if (!self::fromSplitting($origin, $literalOrigins[$codePoint] ?? null, $written)) {
                            $redundant = true;
                            $this->recordRedundantNote(
                                $redundantNotes,
                                $redundantOverflow,
                                CodePoints::formatCodePointForHint($codePoint).' (duplicate)',
                            );
                        }
                    } else {
                        $covering = $this->findCoveringRange($codePoint, $ranges);
                        if (null !== $covering && !self::fromSplitting($origin, $rangeOrigins[$covering] ?? null, $written)) {
                            $redundant = true;
                            $this->recordRedundantNote(
                                $redundantNotes,
                                $redundantOverflow,
                                CodePoints::formatCodePointForHint($codePoint).' (covered by range '.$ranges[$covering]['label'].')',
                            );
                        }

                        $literalOrigins[$codePoint] = $origin;
                    }
                    $literals[$codePoint] = true;

                    continue;
                }
            }

            if ($part instanceof RangeNode) {
                $start = CodePoints::fromNode($part->start, $unicodeMode);
                $end = CodePoints::fromNode($part->end, $unicodeMode);
                if (null === $start || null === $end) {
                    continue;
                }

                if ($start > $end) {
                    continue;
                }

                // A range from "a" to "ä" holds "\xA4", the last byte of "ä":
                // an end written as it is holds no byte of the other's.
                $startOrigin = self::origin($part->start, $unicodeMode, $source);
                $endOrigin = self::origin($part->end, $unicodeMode, $source);
                $origin = null === $startOrigin && null === $endOrigin ? null : ($startOrigin ?? []) + ($endOrigin ?? []);
                self::write($origin, $written);
                $rangeLabel = $this->formatRangeForHint($start, $end);
                foreach ($ranges as $key => $existingRange) {
                    // Two ranges sharing an ASCII character share one the
                    // author wrote in both, which no split makes: "[a-äb-ö]".
                    if ($start <= $existingRange['end'] && $end >= $existingRange['start']
                        && (max($start, $existingRange['start']) < 0x80 || !self::fromSplitting($origin, $rangeOrigins[$key] ?? null, $written))
                    ) {
                        $redundant = true;
                        $this->recordRedundantNote(
                            $redundantNotes,
                            $redundantOverflow,
                            $this->describeRangeOverlap($existingRange, ['start' => $start, 'end' => $end, 'label' => $rangeLabel]),
                        );

                        break;
                    }
                }

                foreach ($literals as $codePoint => $seen) {
                    if ($codePoint >= $start && $codePoint <= $end) {
                        if (!self::fromSplitting($origin, $literalOrigins[$codePoint] ?? null, $written)) {
                            $redundant = true;
                            $this->recordRedundantNote(
                                $redundantNotes,
                                $redundantOverflow,
                                CodePoints::formatCodePointForHint($codePoint).' (covered by range '.$rangeLabel.')',
                            );
                        }
                        unset($literals[$codePoint], $literalOrigins[$codePoint]);
                    }
                }

                $ranges[] = ['start' => $start, 'end' => $end, 'label' => $rangeLabel];
                $rangeOrigins[array_key_last($ranges)] = $origin;
            }
        }

        // PCRE2 reads a class of one character as that character, and may make
        // a repeat beside it possessive: "/^\w+[\x{301}\x{301}]$/u" finds
        // "a\u{301}", and "/^\w+[\x{301}]$/u" nothing.
        if ($redundant && !self::isOneLetterReadOtherwiseAlone($members, $context) && !self::isMisreadWrittenOnce($node, $members, $context)
            && !AutoPossession::writtenOnceDecidesBesideARepeat($context->parents()[0] ?? $node, $node, $context->pattern->flags, $source, $context->target)
        ) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Character class "%s"', SourceQuote::of($node, $context)),
                $node->startPosition,
                ' holds redundant elements.',
                self::isOneLetterOnce($members, $context) && $context->jitMayMisread($node) ? null : $this->formatRedundantCharClassHint($redundantNotes, $redundantOverflow),
                end: $node->getEndPosition(),
            )];
        }

        return [];
    }

    /**
     * Whether the class holds one letter only, repeated, that it reads
     * otherwise once: under u and i a class of several members takes
     * Unicode's cases and a letter alone those of the locale's tables, so
     * that "[ii]" matches "I" under glibc's tr_TR.UTF-8 and "[i]" does not.
     *
     * @param list<NodeInterface> $parts
     */
    private static function isOneLetterReadOtherwiseAlone(array $parts, LintContext $context): bool
    {
        if (null === $context->lettersOfOneCase() || !str_contains($context->activeFlags(), 'i')) {
            return false;
        }

        $letters = [];
        foreach ($parts as $part) {
            foreach ($part instanceof RangeNode ? [$part->start, $part->end] : [$part] as $character) {
                $alone = $context->letterWrittenAlone($character);
                if (null === $alone) {
                    return false;
                }

                $letters[$alone[0]] = true;
            }
        }

        return 1 === \count($letters);
    }

    /**
     * Whether the class, once it writes each member once, is one character
     * the target's PCRE2 looks for in the wrong place, where it is none as
     * written: one letter, or from 10.34 its two cases.
     *
     *  - from 10.34 to 10.39 "/[aAa]{2}/" finds "AA" and "/[aA]{2}/"
     *    nothing, and so do "/[aAa][Aa]{2}/" and "/[aA][Aa]{2}/" in "Aaa"
     *    (see RepeatedCasePair);
     *  - "/(?=[aa])b?A/i" finds "a", "/(?=[a])b?A/i" nothing (see
     *    AssertedFirstCharacter);
     *  - from 10.35 to 10.43 the JIT may take a branch an atomic group never
     *    tried (see RunInAtomicGroup), by how the group is written.
     *
     * @param list<NodeInterface> $members
     */
    private static function isMisreadWrittenOnce(CharClassNode $class, array $members, LintContext $context): bool
    {
        $unicode = $context->pattern->unicodeMode;
        $once = self::charactersOnce($members, $unicode);
        if (null === $once) {
            return false;
        }

        $written = new CharClassNode(new AlternationNode($once, $class->startPosition, $class->endPosition), $class->isNegated, $class->startPosition, $class->endPosition);
        $isAPair = RepeatedCasePair::isPairOfCases($written, $unicode, $context->target) && $context->target->supports(PcreFeature::CasePairClassIsACaselessCharacter);
        if ($class->isNegated || (1 !== \count($once) && !$isAPair)) {
            return false;
        }

        $parents = $context->parents();
        $repeat = end($parents);

        return ($repeat instanceof QuantifierNode && !str_contains($context->activeFlags(), 'i') && RepeatedCasePair::isMisread($repeat, $written, $unicode, $context->target))
            || $context->aRepeatedCasePairIsMisread($class)
            || $context->removalMayMoveTheSearch($class)
            || $context->theJitMayTakeABranchNotTried($class);
    }

    /**
     * Whether the class, once it writes each member once, holds one letter
     * or a letter and its other case.
     *
     * @param list<NodeInterface> $members
     */
    private static function isOneLetterOnce(array $members, LintContext $context): bool
    {
        $once = array_keys(self::charactersOnce($members, $context->pattern->unicodeMode) ?? []);
        if (2 !== \count($once)) {
            return 1 === \count($once);
        }

        // A locale may pair a byte past ASCII with another, or with a letter,
        // where Unicode does not.
        $cases = OtherCases::of($context->target);

        return $once[1] === $cases->otherCase($once[0]) || $once[0] === $cases->otherCase($once[1])
            || (!$context->pattern->unicodeMode && max($once) >= 0x80);
    }

    /**
     * The characters the class holds, each with the member that writes it
     * first, or null for a class that holds a range or a type.
     *
     * @param list<NodeInterface> $members
     *
     * @return array<int, NodeInterface>|null
     */
    private static function charactersOnce(array $members, bool $unicode): ?array
    {
        $once = [];
        foreach ($members as $member) {
            $character = CodePoints::fromNode($member instanceof RangeNode ? $member->start : $member, $unicode);
            if (null === $character || ($member instanceof RangeNode && $character !== CodePoints::fromNode($member->end, $unicode))) {
                return null;
            }

            $once[$character] ??= $member;
        }

        return $once;
    }

    /**
     * @param array<string, true> $notes
     */
    private function recordRedundantNote(array &$notes, int &$overflow, string $note, int $limit = 4): void
    {
        if (isset($notes[$note])) {
            return;
        }

        if (\count($notes) >= $limit) {
            $overflow++;

            return;
        }

        $notes[$note] = true;
    }

    /**
     * @param array<string, true> $notes
     */
    private function formatRedundantCharClassHint(array $notes, int $overflow): string
    {
        if ([] === $notes) {
            return 'Remove duplicate characters or overlapping ranges from the character class.';
        }

        $hint = 'Redundant elements: '.implode(', ', array_keys($notes));
        if ($overflow > 0) {
            $hint .= \sprintf(' (and %d more).', $overflow);
        }

        return $hint;
    }

    /**
     * A repeated range or one inside the other can go; two ranges that only
     * partly overlap are both needed, and the fix is to merge them.
     *
     * @param array{start: int, end: int, label: string} $earlier
     * @param array{start: int, end: int, label: string} $later
     */
    private function describeRangeOverlap(array $earlier, array $later): string
    {
        if ($earlier['start'] === $later['start'] && $earlier['end'] === $later['end']) {
            return 'range '.$later['label'].' (overlaps '.$earlier['label'].')';
        }

        if ($earlier['start'] <= $later['start'] && $later['end'] <= $earlier['end']) {
            return 'range '.$later['label'].' (covered by range '.$earlier['label'].')';
        }

        if ($later['start'] <= $earlier['start'] && $earlier['end'] <= $later['end']) {
            return 'range '.$earlier['label'].' (covered by range '.$later['label'].')';
        }

        return \sprintf(
            'ranges %s and %s overlap: merge them into %s',
            $earlier['label'],
            $later['label'],
            $this->formatRangeForHint(min($earlier['start'], $later['start']), max($earlier['end'], $later['end'])),
        );
    }

    private function formatRangeForHint(int $start, int $end): string
    {
        return CodePoints::formatCodePointForHint($start).'-'.CodePoints::formatCodePointForHint($end);
    }

    /**
     * @param array<int, array{start: int, end: int, label: string}> $ranges
     *
     * @return int|null the key of the first range holding the code point
     */
    private function findCoveringRange(int $ord, array $ranges): ?int
    {
        foreach ($ranges as $key => $range) {
            if ($ord >= $range['start'] && $ord <= $range['end']) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The characters the pattern writes whole that a member of the class is
     * a byte of, by where each starts: without UTF the tree holds each byte
     * of a multibyte character apart. Null for a member written as it is.
     *
     * @return array<int, string>|null
     */
    private static function origin(NodeInterface $node, bool $unicodeMode, string $source): ?array
    {
        if ($unicodeMode || !$node instanceof LiteralNode) {
            return null;
        }

        $character = SplitCharacter::holding($source, $node);

        return null === $character ? null : [$character[1] => $character[0]];
    }

    /**
     * Notes where the class writes each character of the member first.
     *
     * @param array<int, string>|null $origin
     * @param array<string, int>      $written
     */
    private static function write(?array $origin, array &$written): void
    {
        foreach ($origin ?? [] as $at => $character) {
            $written[$character] ??= $at;
        }
    }

    /**
     * Whether a member that holds a byte an earlier one holds is only a
     * byte of a character the pattern writes, as the earlier one is, the
     * class writing that character nowhere before: "[äö]" holds 0xC3
     * twice, which no one wrote twice, and "[ö¤ää]" writes "ä" twice,
     * though "ö" and "¤" hold each of its bytes first. The class is
     * reported for the missing u already, whose fix leaves no duplicate.
     *
     * @param array<int, string>|null $one     the member's characters, by where each starts
     * @param array<int, string>|null $other   the earlier member's
     * @param array<string, int>      $written where the class writes each character first
     */
    private static function fromSplitting(?array $one, ?array $other, array $written): bool
    {
        if (null === $one || null === $other) {
            return false;
        }

        foreach ($one as $at => $character) {
            if (($written[$character] ?? $at) !== $at) {
                return false;
            }
        }

        return true;
    }
}
