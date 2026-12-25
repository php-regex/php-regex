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
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\Hir\LookKind;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;

/**
 * Where a pattern without u may ask "\B" inside a character: PCRE reads
 * bytes, and "\B" holds between the two bytes of "é", where a target that
 * reads characters never stands. "\Ba*" finds a match of nothing there in
 * "aé"; "a\B" and "\Ba" ask it beside a character of ASCII, and find none.
 *
 * The match may stand inside a character before an item where a search may
 * start there, or where a set took one byte of it, and it stays there after
 * an item that takes nothing. The other way round, an item goes on from
 * there where it takes nothing or one such byte.
 *
 * @internal
 */
final class NotWordBoundaries
{
    private const LEADS_THERE = 0;

    private const GOES_ON_FROM_THERE = 1;

    /**
     * What each item answers, by the question and by what the item beside
     * it answers: a repeat asks its body twice, at each level of a nest.
     *
     * @var \SplObjectStorage<Hir, array<int, bool>>
     */
    private readonly \SplObjectStorage $answers;

    private function __construct()
    {
        $this->answers = new \SplObjectStorage();
    }

    /**
     * Where the first "\B" that may be asked inside a character stands in
     * the pattern, or null: none is where the pattern reads characters
     * itself.
     *
     * @param PcreTarget|null $target the PCRE2 the pattern is read for, the running one when null
     */
    public static function insideACharacter(RegexNode $regex, ?PcreTarget $target): ?int
    {
        return $regex->isUnicode() ? null : (new self())->find((new HirTranslator($target))->translate($regex), true, true);
    }

    /**
     * @param bool $before whether the match may stand inside a character where the item starts
     * @param bool $after  whether what follows the item may go on from inside one
     */
    private function find(Hir $item, bool $before, bool $after): ?int
    {
        if ($item instanceof AssertionHir) {
            return $before && $after && AssertionKind::NotWordBoundary === $item->kind ? $item->startPosition : null;
        }

        if ($item instanceof ConcatHir) {
            return $this->findInOrder($item, $before, $after);
        }

        if ($item instanceof RepetitionHir) {
            return 0 === $item->max ? null : $this->find(
                $item->body,
                $before || $this->stands(self::LEADS_THERE, $item->body, $before),
                $after || $this->stands(self::GOES_ON_FROM_THERE, $item->body, $after),
            );
        }

        if ($item instanceof LookHir) {
            // "(?!\B)" fails inside a character, as if no match stood there.
            return match ($item->kind) {
                LookKind::Ahead => $this->find($item->body, $before, true),
                LookKind::Behind => $this->find($item->body, true, $after),
                default => null,
            };
        }

        foreach ($item->children() as $child) {
            $found = $this->find($child, $before, $after);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    private function findInOrder(ConcatHir $sequence, bool $before, bool $after): ?int
    {
        $afterEach = [];
        foreach (array_reverse($sequence->parts, true) as $index => $part) {
            $afterEach[$index] = $after;
            $after = $this->stands(self::GOES_ON_FROM_THERE, $part, $after);
        }

        foreach ($sequence->parts as $index => $part) {
            $found = $this->find($part, $before, $afterEach[$index]);
            if (null !== $found) {
                return $found;
            }

            $before = $this->stands(self::LEADS_THERE, $part, $before);
        }

        return null;
    }

    /**
     * Whether the match may stand inside a character past the item, given
     * whether it may before; or, read from its end, whether the item may go
     * on from there, given whether what follows it may.
     */
    private function stands(int $question, Hir $item, bool $beside): bool
    {
        $key = 2 * $question + (int) $beside;
        $answers = $this->answers->offsetExists($item) ? $this->answers[$item] : [];
        if (!isset($answers[$key])) {
            $answers[$key] = $this->read($question, $item, $beside);
            $this->answers[$item] = $answers;
        }

        return $answers[$key];
    }

    private function read(int $question, Hir $item, bool $beside): bool
    {
        if ($item instanceof ConcatHir) {
            foreach (self::LEADS_THERE === $question ? $item->parts : array_reverse($item->parts) as $part) {
                $beside = $this->stands($question, $part, $beside);
            }

            return $beside;
        }

        if ($item instanceof RepetitionHir) {
            if (0 === $item->max) {
                return $beside;
            }

            $once = $this->stands($question, $item->body, $beside);

            return ($beside && 0 === $item->min) || $this->stands($question, $item->body, $beside || $once);
        }

        return match (true) {
            $item instanceof AlternationHir => [] !== array_filter($item->branches, fn (Hir $branch): bool => $this->stands($question, $branch, $beside)),
            $item instanceof ConditionalHir => $this->stands($question, $item->yes, $beside) || $this->stands($question, $item->no, $beside),
            $item instanceof AtomicHir, $item instanceof CaptureHir => $this->stands($question, $item->body, $beside),
            // A character written out is whole, and one of ASCII is alone.
            $item instanceof LiteralHir => $beside && [] === $item->codePoints,
            $item instanceof ClassHir => !$item->set->intersect(CharSet::range(0x80, 0xFF))->isEmpty(),
            // "\b", a start and an end hold between two characters alone.
            $item instanceof AssertionHir => $beside && \in_array($item->kind, [AssertionKind::NotWordBoundary, AssertionKind::ResetMatchStart], true),
            $item instanceof LookHir => $beside && match ($item->kind) {
                LookKind::Ahead => $this->stands(self::GOES_ON_FROM_THERE, $item->body, true),
                LookKind::Behind => $this->stands(self::LEADS_THERE, $item->body, true),
                default => true,
            },
            // Nothing, or an item read apart from the others: a set that
            // takes a byte in the group it names has its own warning.
            default => $beside,
        };
    }
}
