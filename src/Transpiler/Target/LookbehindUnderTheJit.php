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

namespace PHPRegex\Transpiler\Target;

use PHPRegex\Parser\Hir\AlternationHir;
use PHPRegex\Parser\Hir\AssertionHir;
use PHPRegex\Parser\Hir\AssertionKind;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\Hir\LookKind;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;

/**
 * The lookbehind the JIT of PCRE2 reads otherwise than its interpreter. It
 * tries one of several lengths, which PCRE2 takes from 10.43, by ending the
 * subject where the lookbehind is asked: "\b" in "(?<=\w{1,3}\b)b" holds
 * there before any "b", and "(?=b)" in "(?<=a{1,2}(?=b))b" finds none. One
 * alternative of several lengths has every other read so, and what is
 * nested in them; "(?<=a\b|bb\b)", where each has one, is read whole.
 *
 * An item differs that reads further than what is sure to follow it in the
 * lookbehind: "(?=a)" does not in "(?<=a{1,2}(?=a)a)". An atomic group or a
 * possessive repeat that would take more is not looked for: the targets
 * refuse it in a lookbehind of several lengths, unless it gives back
 * nothing the pattern would ask for.
 *
 * @internal
 */
final class LookbehindUnderTheJit
{
    /**
     * How far past its end each lookaround and what holds it may read, null
     * for as far as the subject goes.
     *
     * @var \SplObjectStorage<Hir, array{int|null}>
     */
    private readonly \SplObjectStorage $past;

    /**
     * @param array<int, true> $byAlternative where the lookbehinds stand that are written as alternatives,
     *                                        each measured apart
     */
    private function __construct(private readonly array $byAlternative)
    {
        $this->past = new \SplObjectStorage();
    }

    /**
     * The first lookbehind read so, and the first item in it that reads
     * past its end; null where there is none.
     *
     * @param PcreTarget|null $target the PCRE2 the pattern is read for, the running one when null
     *
     * @return array{GroupNode, AnchorNode|AssertionNode|GroupNode}|null
     */
    public static function firstCut(RegexNode $regex, ?PcreTarget $target): ?array
    {
        $target ??= PcreTarget::runtime();
        if (!$target->supports(PcreFeature::VariableLengthLookbehind)) {
            return null;
        }

        $byAlternative = [];
        $lookbehinds = [];
        foreach (NodeFinder::findInstanceOf($regex->pattern, GroupNode::class) as $group) {
            if (GroupType::LookbehindPositive !== $group->type && GroupType::LookbehindNegative !== $group->type) {
                continue;
            }

            $lookbehinds[$group->startPosition] = $group;
            if ($group->child instanceof AlternationNode) {
                $byAlternative[$group->startPosition] = true;
            }
        }

        if ([] === $lookbehinds) {
            return null;
        }

        $cut = (new self($byAlternative))->find((new HirTranslator($target))->translate($regex));
        if (null === $cut) {
            return null;
        }

        [$lookbehind, $at] = $cut;
        $item = NodeFinder::findFirst($regex->pattern, static fn (NodeInterface $node): bool => $at === $node->getStartPosition() && ($node instanceof AnchorNode || $node instanceof AssertionNode || ($node instanceof GroupNode && (GroupType::LookaheadPositive === $node->type || GroupType::LookaheadNegative === $node->type))));

        return $item instanceof AnchorNode || $item instanceof AssertionNode || $item instanceof GroupNode ? [$lookbehinds[$lookbehind], $item] : null;
    }

    /**
     * Where the lookbehind and the item stand.
     *
     * @return array{int, int}|null
     */
    private function find(Hir $item): ?array
    {
        if ($item instanceof LookHir && self::looksBehind($item) && $this->readsSeveralLengths($item)) {
            $cut = $this->readingPast($item->body, 0);
            if (null !== $cut) {
                return [$item->startPosition, $cut];
            }
        }

        foreach ($item->children() as $child) {
            $found = $this->find($child);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    private function readsSeveralLengths(LookHir $lookbehind): bool
    {
        $body = $lookbehind->body;
        $alternatives = $body instanceof AlternationHir && isset($this->byAlternative[$lookbehind->startPosition]) ? $body->branches : [$body];

        return [] !== array_filter($alternatives, static fn (Hir $alternative): bool => $alternative->properties->minLength !== $alternative->properties->maxLength);
    }

    /**
     * Where the first item stands that may read more than what follows it.
     *
     * @param int $follow the characters sure to follow the item in the lookbehind
     */
    private function readingPast(Hir $item, int $follow): ?int
    {
        $past = $this->pastTheEnd($item);
        if (null !== $past && $past <= $follow) {
            return null;
        }

        if ($item instanceof AssertionHir || ($item instanceof LookHir && !self::looksBehind($item))) {
            return $item->startPosition;
        }

        $children = $item->children();
        $followEach = [];
        foreach (array_reverse($children, true) as $index => $child) {
            $followEach[$index] = $follow;
            $follow += $item instanceof ConcatHir ? $child->properties->minLength : 0;
        }

        foreach ($children as $index => $child) {
            $found = $this->readingPast($child, $followEach[$index]);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    private function pastTheEnd(Hir $item): ?int
    {
        if (!$this->past->offsetExists($item)) {
            $this->past[$item] = [$this->measure($item)];
        }

        return $this->past[$item][0];
    }

    private function measure(Hir $item): ?int
    {
        if ($item instanceof AssertionHir) {
            return match ($item->kind) {
                // At the end, or before the newline there.
                AssertionKind::EndOrFinalNewline => 2,
                // "^" under m asks for a character past the newline.
                AssertionKind::LineStart, AssertionKind::LineEnd, AssertionKind::SubjectEnd, AssertionKind::WordBoundary, AssertionKind::NotWordBoundary => 1,
                AssertionKind::SubjectStart, AssertionKind::MatchStart, AssertionKind::ResetMatchStart => 0,
            };
        }

        $past = 0;
        $follow = 0;
        foreach (array_reverse($item->children()) as $child) {
            $further = $this->pastTheEnd($child);
            if (null === $further) {
                return null;
            }

            $past = max($past, $further - $follow);
            $follow += $item instanceof ConcatHir ? $child->properties->minLength : 0;
        }

        if ($item instanceof LookHir && !self::looksBehind($item)) {
            $longest = $item->body->properties->maxLength;

            return null === $longest ? null : $longest + $past;
        }

        return $past;
    }

    private static function looksBehind(LookHir $look): bool
    {
        return LookKind::Behind === $look->kind || LookKind::NegativeBehind === $look->kind;
    }
}
