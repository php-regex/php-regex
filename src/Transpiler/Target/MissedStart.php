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
use PHPRegex\Parser\Hir\AtomicHir;
use PHPRegex\Parser\Hir\CaptureHir;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\ConditionalHir;
use PHPRegex\Parser\Hir\EmptyHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\Hir\LookKind;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Text\Ascii;

/**
 * A match PCRE2 misses because it starts one at the character a lookahead
 * asserts (see LookaheadStart). It looks for the byte the pattern requires
 * past that character, where the match may read it there alone:
 * "/(?=a)b?A/i" finds nothing in "a". And it may take the wrong character
 * of the lookahead, where a match may start at another:
 * "/(?=(?:x|y){0})a?/" finds nothing but from a "y".
 *
 * The pattern is walked for such a match, each item by the characters it
 * may start at and by whether it may stand past the start: a match that
 * reads the required byte again there is found.
 *
 * @internal
 *
 * @phpstan-type Ways array{waits: CharSet, waitsAtTheEnd: bool, starts: CharSet, goesOn: bool}
 */
final class MissedStart
{
    /**
     * The ranges past which the characters an item may start before are no
     * longer narrowed by the next, a match then said to be missed where it
     * may not be: "\w" under u has some 900, and each item costs as many.
     */
    private const MAX_RANGES = 1000;

    private readonly CharSet $none;

    /**
     * What each set does: the translation gives a class written twice the
     * same one, and "\w" under u holds hundreds of ranges.
     *
     * @var \SplObjectStorage<CharSet, Ways>
     */
    private readonly \SplObjectStorage $readings;

    /**
     * @param CharSet $first the characters the match may start at
     * @param CharSet $rest  those it may read past the first
     */
    private function __construct(private readonly CharSet $first, private readonly CharSet $rest)
    {
        $this->none = CharSet::empty();
        $this->readings = new \SplObjectStorage();
    }

    /**
     * The lookahead PCRE2 starts a match by, and the character it looks for
     * past the one asserted, null where the match starts at another than the
     * one it takes; null where PCRE2 misses no match.
     *
     * @param PcreTarget|null $target the PCRE2 the pattern is read for, the running one when null
     *
     * @return array{GroupNode, int|null}|null
     */
    public static function of(RegexNode $regex, ?PcreTarget $target): ?array
    {
        $start = LookaheadStart::of($regex);
        if (null === $start) {
            return null;
        }

        [$lookahead, $asserted, $last] = $start;
        $target ??= PcreTarget::runtime();
        if ($asserted[0] === ($last[0] ?? null) && $target->supports(PcreFeature::AssertedFirstCharacterCheckedAgainstRequired)) {
            return null;
        }

        $tree = (new HirTranslator($target))->translate($regex);
        $characters = CharSet::universe($regex->isUnicode());
        $starts = self::charactersFrom($asserted, $regex->isUnicode());
        $elsewhere = (new self($characters->subtract($starts), $characters))->ways($tree);
        if ($elsewhere['waitsAtTheEnd'] || !$elsewhere['waits']->isEmpty() || !$elsewhere['starts']->isEmpty()) {
            return [$lookahead, null];
        }

        // A character of several bytes ends with none it may start with.
        if (null === $last || $last[0] > 0x7F) {
            return null;
        }

        // Under A, PCRE2 looks for the required byte only past an item of no
        // fixed length, and for two characters before the end otherwise.
        $required = self::charactersFrom($last, $regex->isUnicode());
        $varies = null !== NodeFinder::findFirst($regex->pattern, static fn (NodeInterface $node): bool => $node instanceof QuantifierNode && $node->bounds?->min !== $node->bounds?->max);
        $rest = str_contains($regex->flags, 'A') && !$varies ? CharSet::empty() : $characters->subtract($required);
        $twice = (new self($starts->intersect($required), $rest))->ways($tree);

        return $twice['starts']->isEmpty() ? null : [$lookahead, $last[0]];
    }

    /**
     * The characters that start with a byte, of either case where it is a
     * letter compared caseless.
     *
     * @param array{int, bool} $byte
     */
    private static function charactersFrom(array $byte, bool $unicode): CharSet
    {
        [$value, $caseless] = $byte;
        if ($caseless && Ascii::isAlpha(\chr($value))) {
            return CharSet::single($value)->union(CharSet::single($value ^ 0x20));
        }

        return match (true) {
            !$unicode || $value < 0x80 => CharSet::single($value),
            $value < 0xE0 => CharSet::range(($value & 0x1F) << 6, ($value & 0x1F) << 6 | 0x3F),
            $value < 0xF0 => CharSet::range(($value & 0x0F) << 12, ($value & 0x0F) << 12 | 0xFFF),
            default => CharSet::range(($value & 0x07) << 18, ($value & 0x07) << 18 | 0x3FFFF),
        };
    }

    /**
     * The characters before which the item may match nothing where the match
     * starts, and whether it may at the end of the subject; those it may
     * read there; and whether it may match past the start.
     *
     * @return Ways
     */
    private function ways(Hir $item): array
    {
        if ($item instanceof RepetitionHir) {
            if (0 === $item->max) {
                return $this->anywhere();
            }

            $once = $this->ways($item->body);

            return match (true) {
                0 === $item->min => $this->either([$once, $this->anywhere()]),
                1 === $item->min => $once,
                default => $this->inOrder([$once, $once]),
            };
        }

        return match (true) {
            $item instanceof ConcatHir => $this->inOrder(array_map($this->ways(...), $item->parts)),
            $item instanceof LiteralHir => $this->inOrder(array_map(fn (int $codePoint): array => $this->reading(CharSet::single($codePoint)), $item->codePoints)),
            $item instanceof ClassHir => $this->readings[$item->set] ??= $this->reading($item->set),
            $item instanceof AlternationHir => $this->either(array_map($this->ways(...), $item->branches)),
            $item instanceof ConditionalHir => $this->either([$this->ways($item->yes), $this->ways($item->no)]),
            $item instanceof AtomicHir, $item instanceof CaptureHir => $this->ways($item->body),
            $item instanceof AssertionHir => $this->waysOfAnAssertion($item->kind),
            $item instanceof LookHir => match ($item->kind) {
                LookKind::Ahead => $this->ahead($this->ways($item->body)),
                LookKind::NegativeAhead => $this->notAhead($item->body),
                default => $this->anywhere(),
            },
            $item instanceof EmptyHir => $this->anywhere(),
            // A backreference: the text of its group, whichever it is.
            default => ['starts' => $this->first] + $this->anywhere(),
        };
    }

    /**
     * @return Ways
     */
    private function anywhere(): array
    {
        return ['waits' => $this->first, 'waitsAtTheEnd' => true, 'starts' => $this->none, 'goesOn' => true];
    }

    /**
     * @return Ways
     */
    private function reading(CharSet $set): array
    {
        return ['waits' => $this->none, 'waitsAtTheEnd' => false, 'starts' => $set->intersect($this->first), 'goesOn' => !$set->intersect($this->rest)->isEmpty()];
    }

    /**
     * @return Ways
     */
    private function waysOfAnAssertion(AssertionKind $kind): array
    {
        return match ($kind) {
            AssertionKind::SubjectStart, AssertionKind::MatchStart => ['goesOn' => false] + $this->anywhere(),
            AssertionKind::SubjectEnd => ['waits' => $this->none] + $this->anywhere(),
            AssertionKind::EndOrFinalNewline, AssertionKind::LineEnd => ['waits' => CharSet::single(0x0A)->intersect($this->first)] + $this->anywhere(),
            default => $this->anywhere(),
        };
    }

    /**
     * A lookahead leaves the character it reads to what follows it.
     *
     * @param Ways $body
     *
     * @return Ways
     */
    private function ahead(array $body): array
    {
        return ['waits' => $this->joined([$body['waits'], $body['starts']]), 'starts' => $this->none] + $body;
    }

    /**
     * A negative lookahead fails before a character its body takes alone.
     *
     * @return Ways
     */
    private function notAhead(Hir $body): array
    {
        $taken = $this->takenAlone($body);

        return null === $taken
            ? ['waits' => $this->none, 'waitsAtTheEnd' => false, 'starts' => $this->none, 'goesOn' => false]
            : ['waits' => $this->first->subtract($taken)] + $this->anywhere();
    }

    /**
     * The characters an item always matches before, whatever comes next:
     * null where it always matches, having nothing to read. An item that
     * reads more than one character is left out.
     */
    private function takenAlone(Hir $item): ?CharSet
    {
        if ($item instanceof AlternationHir) {
            $taken = array_map($this->takenAlone(...), $item->branches);

            return \in_array(null, $taken, true) ? null : $this->joined($taken);
        }

        return match (true) {
            $item instanceof ClassHir => $item->set,
            $item instanceof LiteralHir && 1 === \count($item->codePoints) => CharSet::single($item->codePoints[0]),
            $item instanceof AtomicHir, $item instanceof CaptureHir => $this->takenAlone($item->body),
            $item instanceof EmptyHir, $item instanceof RepetitionHir && 0 === $item->min => null,
            $item instanceof RepetitionHir && 1 === $item->min => $this->takenAlone($item->body),
            default => $this->none,
        };
    }

    /**
     * @param non-empty-list<Ways> $each
     *
     * @return Ways
     */
    private function either(array $each): array
    {
        return [
            'waits' => $this->joined(array_column($each, 'waits')),
            'waitsAtTheEnd' => \in_array(true, array_column($each, 'waitsAtTheEnd'), true),
            'starts' => $this->joined(array_column($each, 'starts')),
            'goesOn' => \in_array(true, array_column($each, 'goesOn'), true),
        ];
    }

    /**
     * @param list<Ways> $each
     *
     * @return Ways
     */
    private function inOrder(array $each): array
    {
        $waits = $this->first;
        $starts = [];
        foreach ($each as $next) {
            // What started the match before has to go on past this item.
            $starts = $next['goesOn'] ? $starts : [];
            $starts[] = $this->shared($waits, $next['starts']);
            $waits = \count($waits->ranges) > self::MAX_RANGES && [] !== $next['waits']->ranges ? $waits : $this->shared($waits, $next['waits']);
        }

        return [
            'waits' => $waits,
            'waitsAtTheEnd' => !\in_array(false, array_column($each, 'waitsAtTheEnd'), true),
            'starts' => $this->joined($starts),
            'goesOn' => !\in_array(false, array_column($each, 'goesOn'), true),
        ];
    }

    /**
     * What two sets of characters a match may start at share: most often
     * one of them is every such character, or the two are one.
     */
    private function shared(CharSet $one, CharSet $other): CharSet
    {
        return match (true) {
            $one === $other, $one === $this->first, [] === $other->ranges => $other,
            $other === $this->first, [] === $one->ranges => $one,
            default => $one->intersect($other),
        };
    }

    /**
     * The characters of any of the sets.
     *
     * @param array<CharSet> $sets
     */
    private function joined(array $sets): CharSet
    {
        $apart = [];
        foreach ($sets as $set) {
            if ($set === $this->first) {
                return $set;
            }

            if ([] !== $set->ranges) {
                $apart[spl_object_id($set)] = $set;
            }
        }

        $apart = array_values($apart);

        return match (\count($apart)) {
            0 => $this->none,
            1 => $apart[0],
            2 => $apart[0]->union($apart[1]),
            default => CharSet::fromRanges(array_merge(...array_map(static fn (CharSet $set): array => $set->ranges, $apart))),
        };
    }
}
