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
use PHPRegex\Parser\Hir\Greed;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\Hir\LookKind;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Text\Ascii;

/**
 * A match PCRE2 misses by the bytes it looks for before it runs the pattern
 * (see SoughtBytes). It looks for the byte the pattern requires past the
 * character a lookahead asserts, where the match may read it there alone:
 * "/(?=a)b?A/i" finds nothing in "a". It may take the wrong character of the
 * lookahead: "/(?=(?:x|y){0})a?/" finds nothing but from a "y". And before
 * 10.40 it looks for one case of a letter where the match may hold the
 * other: "/[Aa]{2}/" finds nothing in "aa".
 *
 * The pattern is walked for such a match, each item by the characters it
 * may start at and by whether it may stand past the start: a match that
 * reads the required byte again there is found.
 *
 * @internal
 *
 * @phpstan-type Ways array{waits: CharSet, waitsAtTheEnd: bool, starts: CharSet, goesOn: bool, takes: CharSet, always: bool}
 */
final class MissedStart
{
    /**
     * The ranges of characters a walk may go through: "\w" under u has some
     * 900, and an item may cost as many. Past them no answer is read.
     */
    private const MAX_RANGES = 200_000;

    private readonly CharSet $none;

    /**
     * What each set does: the translation gives a class written twice the
     * same one.
     *
     * @var \SplObjectStorage<CharSet, Ways>
     */
    private readonly \SplObjectStorage $readings;

    /**
     * The two sets last asked about, and the answer, for each question.
     *
     * @var array<'shared'|'joined'|'without', array{CharSet, CharSet, CharSet}>
     */
    private array $answers = [];

    private int $ranges = self::MAX_RANGES;

    /**
     * @param CharSet      $first   the characters the match may start at
     * @param CharSet|null $refused those it may not read past the first, null for all of them
     */
    private function __construct(private readonly CharSet $first, private readonly ?CharSet $refused)
    {
        $this->none = CharSet::empty();
        $this->readings = new \SplObjectStorage();
    }

    /**
     * What has PCRE2 miss a match, null where it misses none. That is the
     * lookahead it starts a match by, and the character it looks for past
     * the one asserted, null where the match starts at another than the one
     * it takes; or the repeat of a letter it looks for in one case, and the
     * letter in that case. False says the walk was given up, and that
     * nothing tells whether there is such a match.
     *
     * @param PcreTarget|null $target the PCRE2 the pattern is read for, the running one when null
     *
     * @return array{GroupNode|QuantifierNode, int|null, bool}|null
     */
    public static function of(RegexNode $regex, ?PcreTarget $target): ?array
    {
        $target ??= PcreTarget::runtime();
        $sought = SoughtBytes::of($regex, $target);
        if (null === $sought) {
            return null;
        }

        $unicode = $regex->isUnicode();
        $tree = null;
        $starts = null === $sought['first'] ? null : self::charactersFrom($sought['first'], $unicode);
        if ($sought['misread'] && null !== $starts && null !== $sought['lookahead']) {
            $tree = (new HirTranslator($target))->translate($regex);
            $elsewhere = new self(CharSet::universe($unicode)->subtract($starts), CharSet::empty());
            if ($elsewhere->finds($tree, true)) {
                return [$sought['lookahead'], null, $elsewhere->ranges >= 0];
            }
        }

        // A character of several bytes ends with none it may start with.
        $last = $sought['last'];
        if (null === $last || $last[0] > 0x7F) {
            return null;
        }

        $required = self::charactersFrom($last, $unicode);
        if (null !== $sought['inOneCase']) {
            $tree ??= (new HirTranslator($target))->translate($regex);
            $inTheOther = new self($starts ?? CharSet::universe($unicode)->subtract($required), $required);
            if ($inTheOther->finds($tree, false)) {
                return [$sought['inOneCase'], $last[0], $inTheOther->ranges >= 0];
            }
        }

        $both = $starts?->intersect($required);
        if (null === $sought['lookahead'] || null === $both || $both->isEmpty()) {
            return null;
        }

        $twice = new self($both, $sought['pair'] ? null : $required);

        return $twice->finds($tree ?? (new HirTranslator($target))->translate($regex), false) ? [$sought['lookahead'], $last[0], $twice->ranges >= 0] : null;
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
     * Whether the pattern may match from one of the characters, or, where it
     * is asked, at the end of the subject: true too where the walk was given
     * up.
     */
    private function finds(Hir $tree, bool $atTheEnd): bool
    {
        $ways = $this->ways($tree);

        return $this->ranges < 0 || !$ways['waits']->isEmpty() || !$ways['starts']->isEmpty() || ($atTheEnd && $ways['waitsAtTheEnd']);
    }

    /**
     * What an item does where the match starts, and past it: the characters
     * it may match nothing before there, and whether it may at the end of
     * the subject; those it may read there; whether it may match past the
     * start; the characters it reads there whatever follows, by its first
     * choice; and whether it matches anywhere.
     *
     * @return Ways
     */
    private function ways(Hir $item): array
    {
        return match (true) {
            $this->ranges < 0 => $this->anywhere(),
            $item instanceof ConcatHir => $this->inOrder($this->each($item->parts)),
            $item instanceof LiteralHir => $this->literal($item->codePoints),
            $item instanceof ClassHir => $this->readings[$item->set] ??= $this->reading($item->set),
            $item instanceof RepetitionHir => $this->repeated($item),
            $item instanceof AlternationHir => $this->either($this->each($item->branches)),
            $item instanceof ConditionalHir => ['takes' => $this->none] + $this->either($this->each([$item->yes, $item->no])),
            $item instanceof AtomicHir => $this->kept($this->ways($item->body)),
            $item instanceof CaptureHir => $this->ways($item->body),
            $item instanceof AssertionHir => $this->assertion($item->kind),
            $item instanceof LookHir => match ($item->kind) {
                LookKind::Ahead => $this->ahead($this->ways($item->body)),
                LookKind::NegativeAhead => $this->notAhead($item->body),
                default => $this->somewhere(),
            },
            $item instanceof EmptyHir => $this->anywhere(),
            // A backreference: the text of its group, whichever it is.
            default => ['starts' => $this->first] + $this->somewhere(),
        };
    }

    /**
     * The items one after the other: what one does is let go once read.
     *
     * @param list<Hir> $items
     *
     * @return iterable<Ways>
     */
    private function each(array $items): iterable
    {
        foreach ($items as $item) {
            yield $this->ways($item);
        }
    }

    /**
     * @return Ways
     */
    private function anywhere(): array
    {
        return ['waits' => $this->first, 'waitsAtTheEnd' => true, 'starts' => $this->none, 'goesOn' => true, 'takes' => $this->none, 'always' => true];
    }

    /**
     * @return Ways
     */
    private function somewhere(): array
    {
        return ['always' => false] + $this->anywhere();
    }

    /**
     * @return Ways
     */
    private function reading(CharSet $set): array
    {
        // Kept with the set until the walk ends.
        $starts = $set->intersect($this->first);
        $this->ranges -= \count($starts->ranges);

        return [
            'waits' => $this->none,
            'waitsAtTheEnd' => false,
            'starts' => $starts,
            'goesOn' => null !== $this->refused && !$set->subtract($this->refused)->isEmpty(),
            'takes' => $starts,
            'always' => false,
        ];
    }

    /**
     * @param list<int> $codePoints
     *
     * @return Ways
     */
    private function literal(array $codePoints): array
    {
        $goesOn = true;
        foreach (\array_slice($codePoints, 1) as $codePoint) {
            $goesOn = $goesOn && null !== $this->refused && !$this->refused->contains($codePoint);
        }

        $opening = $codePoints[0] ?? 0;
        $starts = $goesOn && $this->first->contains($opening) ? CharSet::single($opening) : $this->none;

        return [
            'waits' => $this->none,
            'waitsAtTheEnd' => false,
            'starts' => $starts,
            'goesOn' => $goesOn && null !== $this->refused && !$this->refused->contains($opening),
            'takes' => 1 === \count($codePoints) ? $starts : $this->none,
            'always' => false,
        ];
    }

    /**
     * @return Ways
     */
    private function repeated(RepetitionHir $item): array
    {
        if (0 === $item->max) {
            return $this->anywhere();
        }

        $once = $this->ways($item->body);
        if ($item->min > 1) {
            $once = $this->inOrder([$once, $once]);
        } elseif (0 === $item->min) {
            $takes = Greed::Lazy === $item->greed ? $this->none : $once['takes'];
            $once = ['takes' => $takes] + $this->either([$once, $this->anywhere()]);
        }

        return Greed::Possessive === $item->greed ? $this->kept($once) : $once;
    }

    /**
     * An item that gives nothing back is not left without the characters
     * its first choice reads.
     *
     * @param Ways $ways
     *
     * @return Ways
     */
    private function kept(array $ways): array
    {
        return ['waits' => $this->without($ways['waits'], $ways['takes'])] + $ways;
    }

    /**
     * @return Ways
     */
    private function assertion(AssertionKind $kind): array
    {
        return match ($kind) {
            AssertionKind::SubjectStart, AssertionKind::MatchStart => ['goesOn' => false] + $this->somewhere(),
            AssertionKind::SubjectEnd => ['waits' => $this->none] + $this->somewhere(),
            AssertionKind::EndOrFinalNewline, AssertionKind::LineEnd => ['waits' => CharSet::single(0x0A)->intersect($this->first)] + $this->somewhere(),
            default => $this->somewhere(),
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
        return ['waits' => $this->joined($body['waits'], $body['starts']), 'starts' => $this->none, 'takes' => $this->none] + $body;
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
            ? ['waits' => $this->none, 'waitsAtTheEnd' => false, 'goesOn' => false] + $this->somewhere()
            : ['waits' => $this->without($this->first, $taken)] + $this->somewhere();
    }

    /**
     * The characters an item always matches before, whatever comes next:
     * null where it always matches, having nothing to read. An item that
     * reads more than one character is left out.
     */
    private function takenAlone(Hir $item): ?CharSet
    {
        if ($item instanceof AlternationHir) {
            $taken = $this->none;
            foreach ($item->branches as $branch) {
                $more = $this->takenAlone($branch);
                if (null === $more) {
                    return null;
                }

                $taken = $this->joined($taken, $more);
            }

            return $taken;
        }

        return match (true) {
            $item instanceof ClassHir, $item instanceof LiteralHir => $this->ways($item)['takes'],
            $item instanceof AtomicHir, $item instanceof CaptureHir => $this->takenAlone($item->body),
            $item instanceof EmptyHir, $item instanceof RepetitionHir && 0 === $item->min => null,
            $item instanceof RepetitionHir && 1 === $item->min => $this->takenAlone($item->body),
            default => $this->none,
        };
    }

    /**
     * @param iterable<Ways> $each the first that matches decides
     *
     * @return Ways
     */
    private function either(iterable $each): array
    {
        $ways = ['waits' => $this->none, 'waitsAtTheEnd' => false, 'starts' => $this->none, 'goesOn' => false, 'takes' => $this->none, 'always' => false];
        foreach ($each as $next) {
            $ways = [
                'waits' => $this->joined($ways['waits'], $next['waits']),
                'waitsAtTheEnd' => $ways['waitsAtTheEnd'] || $next['waitsAtTheEnd'],
                'starts' => $this->joined($ways['starts'], $next['starts']),
                'goesOn' => $ways['goesOn'] || $next['goesOn'],
                'takes' => $this->joined($ways['takes'], $this->without($next['takes'], $ways['waits'])),
                'always' => $ways['always'] || $next['always'],
            ];
        }

        return $ways;
    }

    /**
     * @param iterable<Ways> $each
     *
     * @return Ways
     */
    private function inOrder(iterable $each): array
    {
        $ways = $this->anywhere();
        $mayFail = 0;
        foreach ($each as $next) {
            // One item that may fail is reached again without the character,
            // where those before it may be left without it; two may not be.
            $mayFail += $next['always'] ? 0 : 1;
            $takes = match (true) {
                0 === $mayFail => $this->joined($ways['takes'], $next['takes']),
                $next['always'] => $ways['takes'],
                1 === $mayFail => $this->shared($ways['waits'], $next['takes']),
                default => $this->none,
            };
            $ways = [
                'waits' => $this->shared($ways['waits'], $next['waits']),
                'waitsAtTheEnd' => $ways['waitsAtTheEnd'] && $next['waitsAtTheEnd'],
                // What started the match before has to go on past this item.
                'starts' => $this->joined($next['goesOn'] ? $ways['starts'] : $this->none, $this->shared($ways['waits'], $next['starts'])),
                'goesOn' => $ways['goesOn'] && $next['goesOn'],
                'takes' => $takes,
                'always' => 0 === $mayFail,
            ];
        }

        return $ways;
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
            default => $this->once('shared', $one, $other),
        };
    }

    /**
     * The characters of either set.
     */
    private function joined(CharSet $one, CharSet $other): CharSet
    {
        return match (true) {
            $one === $other, $one === $this->first, [] === $other->ranges => $one,
            $other === $this->first, [] === $one->ranges => $other,
            default => $this->once('joined', $one, $other),
        };
    }

    /**
     * The characters of the first set that are not in the second.
     */
    private function without(CharSet $one, CharSet $other): CharSet
    {
        return match (true) {
            [] === $one->ranges, [] === $other->ranges => $one,
            $one === $other, $other === $this->first => $this->none,
            default => $this->once('without', $one, $other),
        };
    }

    /**
     * What two sets give, the last answer kept: the same item written
     * several times in a row asks the same again. A set the other changes
     * nothing in is given as it is, to be known by what follows. Past the
     * ranges a walk may go through, the first is given.
     *
     * @param 'shared'|'joined'|'without' $how
     */
    private function once(string $how, CharSet $one, CharSet $other): CharSet
    {
        [$before, $and, $answer] = $this->answers[$how] ?? [null, null, $one];
        if ($before === $one && $and === $other) {
            return $answer;
        }

        $this->ranges -= \count($one->ranges) + \count($other->ranges);
        if ($this->ranges < 0) {
            return $one;
        }

        $answer = match ($how) {
            'shared' => $one->intersect($other),
            'joined' => $one->union($other),
            'without' => $one->subtract($other),
        };
        $answer = $answer->ranges === $one->ranges ? $one : $answer;
        $this->answers[$how] = [$one, $other, $answer];

        return $answer;
    }
}
