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
use PHPRegex\Parser\Hir\EmptyHir;
use PHPRegex\Parser\Hir\Greed;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;

/**
 * Whether a pattern without u, which PCRE runs on bytes, takes the
 * characters of a UTF-8 subject whole, so that it finds the same match in a
 * target that reads characters.
 *
 * It does where each set that takes one byte above 0x7F takes them all, and
 * where a match that stands inside a character, once such a set has taken
 * its first byte, can only take the rest of it: "[\x80-\xFF]+" does, and so
 * does "[a-z\x80-\xFF][0-9\x80-\xFF]*", where "[\x80-\xFF]" and
 * "[\x80-\xFF]{2}" stop inside a character. The items are read from the last
 * to the first, each with what those after it do from inside a character.
 *
 * @internal
 */
final class WholeCharacters
{
    /**
     * Nothing matches from there.
     */
    private const FAILS = 'fails';

    /**
     * The pattern may end there, and takes nothing more.
     */
    private const ENDS = 'ends';

    /**
     * The rest of the character is taken, and the match goes on as if it
     * stood at its end.
     */
    private const FINISHES = 'finishes';

    /**
     * Anything else.
     */
    private const SPLITS = 'splits';

    /**
     * Whether the pattern takes the characters of a subject whole.
     */
    public readonly bool $taken;

    /**
     * Whether the pattern may match nothing, and something from inside a
     * character: each further search of preg_match_all(), preg_replace() or
     * preg_split() starts one byte after a match of nothing, and
     * "/[a-z]*(?:[\x80-\xFF]+x)?/" then matches nothing inside "é" too,
     * where a target that reads characters goes on past it.
     */
    public readonly bool $foundInside;

    /**
     * What each item does from inside a character, by what follows it.
     *
     * @var \SplObjectStorage<Hir, array<string, string>>
     */
    private readonly \SplObjectStorage $does;

    private function __construct(Hir $pattern)
    {
        $this->does = new \SplObjectStorage();
        $this->taken = $this->takes($pattern, self::ENDS) && !self::commitsToTheStartOfACharacter($pattern);
        $this->foundInside = $this->taken && false !== $pattern->properties->nullable
            && \in_array($this->fromInside($pattern, self::ENDS), [self::ENDS, self::SPLITS], true);
    }

    /**
     * Null for a pattern that reads characters itself.
     *
     * @param PcreTarget|null $target the PCRE2 the pattern is read for, the running one when null
     */
    public static function takenBy(RegexNode $regex, ?PcreTarget $target): ?self
    {
        return $regex->isUnicode() ? null : new self((new HirTranslator($target))->translate($regex));
    }

    /**
     * Whether the item leaves no match inside a character, given what the
     * pattern does after it from there.
     */
    private function takes(Hir $item, string $after): bool
    {
        if ($item instanceof ConcatHir) {
            foreach (array_reverse($item->parts) as $part) {
                if (!$this->takes($part, $after)) {
                    return false;
                }

                $after = $this->fromInside($part, $after);
            }

            return true;
        }

        if ($item instanceof AlternationHir) {
            foreach ($item->branches as $branch) {
                if (!$this->takes($branch, $after)) {
                    return false;
                }
            }

            return true;
        }

        return match (true) {
            $item instanceof EmptyHir => true,
            $item instanceof LiteralHir => mb_check_encoding(implode('', array_map(chr(...), $item->codePoints)), 'UTF-8'),
            $item instanceof ClassHir => self::staysInAscii($item) || (self::FINISHES === $after && self::takesEveryHighByte($item)),
            // "\B" holds inside a character, "\K" may start the match there.
            $item instanceof AssertionHir => !\in_array($item->kind, [AssertionKind::NotWordBoundary, AssertionKind::ResetMatchStart], true),
            // The group would end inside the character.
            $item instanceof CaptureHir => $this->takes($item->body, self::FINISHES === $after ? self::SPLITS : $after),
            $item instanceof AtomicHir => $this->takes($item->body, self::ENDS),
            $item instanceof RepetitionHir => Greed::Possessive === $item->greed
                ? $this->takes(self::greedy($item), self::ENDS)
                : $this->takes($item->body, 1 === $item->max ? $after : $this->afterATurn($item, $after)),
            default => false,
        };
    }

    /**
     * What the item, then what follows it, does from inside a character:
     * asked again of a repeat at each level it stands under, and answered
     * once for each of the four things that may follow.
     */
    private function fromInside(Hir $item, string $after): string
    {
        $does = $this->does->offsetExists($item) ? $this->does[$item] : [];
        if (!isset($does[$after])) {
            $does[$after] = $this->read($item, $after);
            $this->does[$item] = $does;
        }

        return $does[$after];
    }

    private function read(Hir $item, string $after): string
    {
        if ($item instanceof ConcatHir) {
            foreach (array_reverse($item->parts) as $part) {
                $after = $this->fromInside($part, $after);
            }

            return $after;
        }

        if ($item instanceof AlternationHir) {
            $does = array_unique(array_map(fn (Hir $branch): string => $this->fromInside($branch, $after), $item->branches));

            return match (true) {
                [] !== array_intersect($does, [self::FINISHES, self::SPLITS]) => self::SPLITS,
                \in_array(self::ENDS, $does, true) => self::ENDS,
                default => self::FAILS,
            };
        }

        if ($item instanceof AtomicHir) {
            $does = $this->fromInside($item->body, self::ENDS);

            return self::ENDS === $does ? self::skipping($after) : $does;
        }

        if ($item instanceof RepetitionHir) {
            if (Greed::Possessive === $item->greed) {
                return $this->fromInside(new AtomicHir(self::greedy($item)), $after);
            }

            if (self::isARun($item)) {
                return 0 === $item->min ? $this->afterATurn($item, $after) : self::SPLITS;
            }

            if (0 !== $item->max && self::FAILS !== $this->fromInside($item->body, self::SPLITS)) {
                return self::SPLITS;
            }

            return $item->min > 0 ? self::FAILS : self::skipping($after);
        }

        return match (true) {
            $item instanceof EmptyHir => $after,
            // The next byte is not the first of a character, nor in ASCII.
            $item instanceof LiteralHir => [] === $item->codePoints ? $after : self::FAILS,
            $item instanceof ClassHir => self::staysInAscii($item) ? self::FAILS : self::SPLITS,
            // The group would start inside the character.
            $item instanceof CaptureHir => self::FINISHES === ($does = $this->fromInside($item->body, $after)) ? self::SPLITS : $does,
            // No line starts there and none ends, and "\b" stands between two
            // bytes that are no word characters.
            $item instanceof AssertionHir && !\in_array($item->kind, [AssertionKind::NotWordBoundary, AssertionKind::ResetMatchStart], true) => self::FAILS,
            default => self::SPLITS,
        };
    }

    /**
     * What the pattern does from inside a character a turn of the repeat
     * ended in: another turn, or what follows.
     */
    private function afterATurn(RepetitionHir $repeat, string $after): string
    {
        $run = self::isARun($repeat);
        foreach (self::branches($repeat) as $branch) {
            if (!($run && self::isEveryHighByte($branch)) && self::FAILS !== $this->fromInside($branch, self::SPLITS)) {
                return self::SPLITS;
            }
        }

        if (!$run) {
            return self::skipping($after);
        }

        // A lazy repeat would end the match as soon as it may.
        return self::SPLITS === $after || (self::ENDS === $after && Greed::Lazy === $repeat->greed) ? self::SPLITS : self::FINISHES;
    }

    /**
     * What is left to do once an item that takes nothing inside a character
     * is passed: past its end the item may take something, which leaves the
     * rest of the pattern elsewhere.
     */
    private static function skipping(string $after): string
    {
        return self::FINISHES === $after ? self::SPLITS : $after;
    }

    /**
     * Whether each turn of the repeat may be one byte above 0x7F, whichever
     * it is, as many times as there are: "[\x80-\xFF]*", "(?:\\.|[^"])+".
     */
    private static function isARun(RepetitionHir $repeat): bool
    {
        return null === $repeat->max && $repeat->min < 2 && [] !== array_filter(self::branches($repeat), self::isEveryHighByte(...));
    }

    /**
     * @return non-empty-list<Hir>
     */
    private static function branches(RepetitionHir $repeat): array
    {
        return $repeat->body instanceof AlternationHir ? $repeat->body->branches : [$repeat->body];
    }

    private static function greedy(RepetitionHir $repeat): RepetitionHir
    {
        return new RepetitionHir($repeat->body, $repeat->min, $repeat->max, Greed::Greedy);
    }

    private static function isEveryHighByte(Hir $item): bool
    {
        return $item instanceof ClassHir && self::takesEveryHighByte($item);
    }

    private static function takesEveryHighByte(ClassHir $class): bool
    {
        return CharSet::range(0x80, 0xFF)->subtract($class->set)->isEmpty();
    }

    private static function staysInAscii(ClassHir $class): bool
    {
        return $class->set->intersect(CharSet::range(0x80, 0xFF))->isEmpty();
    }

    /**
     * Whether an atomic group may match from the start of a character what
     * it does not from inside it, and keep it: in "ééb",
     * "(?>é|[\x80-\xFF]+)b" keeps the first "é" alone and fails, then
     * matches from its second byte.
     */
    private static function commitsToTheStartOfACharacter(Hir $item, bool $inAtomic = false): bool
    {
        if ($inAtomic && ($item instanceof AssertionHir || ($item instanceof LiteralHir && [] !== array_filter($item->codePoints, static fn (int $byte): bool => $byte > 0x7F)))) {
            return true;
        }

        $inAtomic = $inAtomic || $item instanceof AtomicHir || ($item instanceof RepetitionHir && Greed::Possessive === $item->greed);
        foreach ($item->children() as $child) {
            if (self::commitsToTheStartOfACharacter($child, $inAtomic)) {
                return true;
            }
        }

        return false;
    }
}
