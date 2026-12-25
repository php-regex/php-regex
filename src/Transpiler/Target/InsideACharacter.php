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
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;

/**
 * Where a pattern without u may find a match inside a character and none
 * before it: PCRE reads bytes, and "\B" holds between the two bytes of "é",
 * where a target that reads characters never stands. "\Ba*" finds a match
 * of nothing there in "aé"; "a\B" and "\Ba" ask it beside a character of
 * ASCII, and find none. A negative lookaround holds there too where its
 * body finds nothing: "(?!^)" and "(?!é)" in "é". "(?!)" holds nowhere, and
 * "(?!a)" before the "é" already, where both find the match.
 *
 * The match may stand inside a character before an item where a search may
 * start there, or where a set took one byte of it, and it stays there after
 * an item that takes nothing. The other way round, an item goes on from
 * there where it takes nothing or one such byte.
 *
 * @internal
 */
final class InsideACharacter
{
    private const LEADS_THERE = 0;

    private const GOES_ON_FROM_THERE = 1;

    /**
     * The same two, for the place before a character past ASCII.
     */
    private const LEADS_BEFORE_ONE = 2;

    private const GOES_ON_FROM_BEFORE_ONE = 3;

    /**
     * Whether the item can match nothing before every character past ASCII.
     */
    private const MATCHES_BEFORE_ONE = 4;

    /**
     * The places a subject that holds a character past ASCII always has.
     */
    private const PLACES = [self::AT_THE_START, self::PAST_ONE, self::AT_THE_END];

    private const AT_THE_START = 0;

    private const PAST_ONE = 1;

    private const AT_THE_END = 2;

    /**
     * What each item answers, by the question and by what the item beside
     * it answers: a repeat asks its body twice, at each level of a nest.
     *
     * @var \SplObjectStorage<Hir, array<int, bool>>
     */
    private readonly \SplObjectStorage $answers;

    private readonly CharSet $bytes;

    /**
     * @param bool $keepsOne whether an item may read a character past ASCII and give none of it back:
     *                       "(?!1)" is then asked past the "é" of "(?>é|)(?!1)", and not before it
     */
    private function __construct(private readonly bool $keepsOne)
    {
        $this->answers = new \SplObjectStorage();
        $this->bytes = CharSet::range(0x80, 0xFF);
    }

    /**
     * Where the first "\B" or negative lookaround that may be asked inside
     * a character stands in the pattern, or null: none is where the pattern
     * reads characters itself.
     *
     * What is asked is whether PCRE finds, from the start of a character, a
     * match the target does not. After a match of nothing preg_match_all()
     * and preg_replace() go on one byte further without u, and find another
     * inside the character whatever the pattern: that is not read.
     *
     * @param PcreTarget|null $target      the PCRE2 the pattern is read for, the running one when null
     * @param bool            $answersOnly whether the target says no more than whether there is a match: null too
     *                                     where it finds one in every subject that holds a character past ASCII
     */
    public static function firstHeld(RegexNode $regex, ?PcreTarget $target, bool $answersOnly = false): ?int
    {
        if ($regex->isUnicode()) {
            return null;
        }

        $tree = (new HirTranslator($target))->translate($regex);
        $reader = new self(self::keepsACharacter($tree, false));
        $anywhere = !str_contains($regex->flags, 'A');
        $held = $reader->find($tree, $anywhere, true);

        if (null === $held || !$answersOnly || !$anywhere) {
            return $held;
        }

        return [] === array_filter(self::PLACES, static fn (int $place): bool => $reader->matchesNothing($tree, $place)) ? $held : null;
    }

    /**
     * Whether the item surely may match nothing there, whatever the subject:
     * at the start or the end of one that holds a character past ASCII, or
     * right after that character.
     */
    private function matchesNothing(Hir $item, int $place): bool
    {
        // What gives nothing back may read what follows, and stay past it.
        if (self::AT_THE_END !== $place && self::keepsWhatItTakes($item) && 0 !== $item->properties->maxLength) {
            return false;
        }

        return match (true) {
            $item instanceof ConcatHir => [] === array_filter($item->parts, fn (Hir $part): bool => !$this->matchesNothing($part, $place)),
            $item instanceof AlternationHir => [] !== array_filter($item->branches, fn (Hir $branch): bool => $this->matchesNothing($branch, $place)),
            $item instanceof RepetitionHir => 0 === $item->min || $this->matchesNothing($item->body, $place),
            $item instanceof AtomicHir, $item instanceof CaptureHir => $this->matchesNothing($item->body, $place),
            $item instanceof AssertionHir => match ($item->kind) {
                AssertionKind::SubjectStart, AssertionKind::LineStart => self::AT_THE_START === $place,
                AssertionKind::SubjectEnd, AssertionKind::EndOrFinalNewline, AssertionKind::LineEnd => self::AT_THE_END === $place,
                default => false,
            },
            $item instanceof LookHir => match ($item->kind) {
                LookKind::NegativeAhead => $this->findsNothing($item->body, true, $place),
                LookKind::NegativeBehind => $this->findsNothing($item->body, false, $place),
                default => $this->matchesNothing($item->body, $place),
            },
            default => $item instanceof EmptyHir,
        };
    }

    /**
     * Whether the body of a lookaround surely fails there: it asks for the
     * start of the subject elsewhere, for a character past one of its two
     * ends, or for one of ASCII where the character past it stands.
     */
    private function findsNothing(Hir $body, bool $ahead, int $place): bool
    {
        $read = $body->properties;
        if ($read->minLength > 0 && match ($place) {
            self::AT_THE_START => !$ahead,
            self::AT_THE_END => $ahead,
            default => !$ahead && true === $read->last?->intersect($this->bytes)->isEmpty(),
        }) {
            return true;
        }

        if ($body instanceof ConcatHir) {
            $beside = $body->parts[$ahead ? 0 : \count($body->parts) - 1] ?? null;

            return null !== $beside && $this->findsNothing($beside, $ahead, $place);
        }

        return match (true) {
            $body instanceof AssertionHir => self::AT_THE_START !== $place && \in_array($body->kind, [AssertionKind::SubjectStart, AssertionKind::LineStart], true),
            $body instanceof AlternationHir => [] === array_filter($body->branches, fn (Hir $branch): bool => !$this->findsNothing($branch, $ahead, $place)),
            $body instanceof AtomicHir, $body instanceof CaptureHir => $this->findsNothing($body->body, $ahead, $place),
            default => $body instanceof RepetitionHir && $body->min > 0 && $this->findsNothing($body->body, $ahead, $place),
        };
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

        // What may be skipped keeps no match from starting before the character.
        if (($item instanceof RepetitionHir || $item instanceof AlternationHir) && $this->stands(self::MATCHES_BEFORE_ONE, $item, true)) {
            return null;
        }

        if ($item instanceof ConcatHir) {
            return $this->findInOrder($item, $before, $after);
        }

        if ($item instanceof RepetitionHir) {
            return $this->find(
                $item->body,
                $before || $this->stands(self::LEADS_THERE, $item->body, $before),
                $after || $this->stands(self::GOES_ON_FROM_THERE, $item->body, $after),
            );
        }

        if ($item instanceof LookHir) {
            // The match goes on from where the lookaround is asked.
            $there = $before && $after;
            if ($there && $this->startsAMatchThere($item)) {
                return $item->startPosition;
            }

            // "(?!\B)" fails inside a character, as if no match stood there.
            return match ($item->kind) {
                LookKind::Ahead => $this->find($item->body, $there, true),
                LookKind::Behind => $this->find($item->body, true, $there),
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
     * Whether a match may start by a negative lookaround inside a character
     * and not before it: where it holds inside, and may fail before.
     */
    private function startsAMatchThere(LookHir $look): bool
    {
        return \in_array($look->kind, [LookKind::NegativeAhead, LookKind::NegativeBehind], true) && $this->holdsInside($look) && !$this->stands(self::MATCHES_BEFORE_ONE, $look, true);
    }

    /**
     * Whether a negative lookaround may hold inside a character: unless its
     * body matches beside each byte that may stand there.
     */
    private function holdsInside(LookHir $look): bool
    {
        return !$this->alwaysMatches($look->body, LookKind::NegativeAhead === $look->kind);
    }

    private function alwaysMatches(Hir $item, bool $ahead): bool
    {
        // The next byte goes on with the character; the one before may open it.
        return CharSet::range(0x80, $ahead ? 0xBF : 0xF4)->subtract($this->bytesTaken($item, $ahead))->isEmpty();
    }

    /**
     * The bytes above 0x7F an item surely matches beside, read from inside a
     * character, ahead or behind: every one for an item that needs none.
     *
     * @param bool $takingNone whether it has to match there without taking one, as each copy but the last does
     */
    private function bytesTaken(Hir $item, bool $ahead, bool $takingNone = false): CharSet
    {
        if ($takingNone && self::keepsAByte($item)) {
            return CharSet::empty();
        }

        if ($item instanceof ConcatHir && $takingNone) {
            return array_reduce($item->parts, fn (CharSet $taken, Hir $part): CharSet => $taken->intersect($this->bytesTaken($part, $ahead, true)), $this->bytes);
        }

        if ($item instanceof ConcatHir) {
            return $this->bytesTakenInOrder($ahead ? $item->parts : array_reverse($item->parts), $ahead);
        }

        if ($item instanceof AlternationHir) {
            return CharSet::fromRanges(array_merge(...array_map(fn (Hir $branch): array => $this->bytesTaken($branch, $ahead, $takingNone)->ranges, $item->branches)));
        }

        $always = match (true) {
            $item instanceof ClassHir => $takingNone ? CharSet::empty() : $item->set,
            $item instanceof AtomicHir, $item instanceof CaptureHir => $this->bytesTaken($item->body, $ahead, $takingNone),
            $item instanceof RepetitionHir && $item->min > 0 => $this->bytesTaken($item->body, $ahead, $takingNone || $item->min > 1),
            $item instanceof LiteralHir => [] === $item->codePoints,
            $item instanceof RepetitionHir => 0 === $item->min,
            $item instanceof AssertionHir => \in_array($item->kind, [AssertionKind::NotWordBoundary, AssertionKind::ResetMatchStart], true),
            $item instanceof LookHir => match ($item->kind) {
                LookKind::Ahead => $this->alwaysMatches($item->body, true),
                LookKind::Behind => $this->alwaysMatches($item->body, false),
                LookKind::NegativeAhead => !$this->stands(self::GOES_ON_FROM_THERE, $item->body, true),
                LookKind::NegativeBehind => !$this->stands(self::LEADS_THERE, $item->body, true),
            },
            default => $item instanceof EmptyHir,
        };

        return $always instanceof CharSet ? $always : ($always ? $this->bytes : CharSet::empty());
    }

    /**
     * One item reads the byte, past others that may read nothing; what comes
     * after it stands past the byte, and has to match whatever is there.
     *
     * @param list<Hir> $parts in the order the lookaround reads them
     */
    private function bytesTakenInOrder(array $parts, bool $ahead): CharSet
    {
        $taken = $this->bytes;
        $read = false;
        foreach ($parts as $part) {
            $optional = $part instanceof RepetitionHir && 0 === $part->min;
            if (($read && !$optional) || self::keepsAByte($part)) {
                return CharSet::empty();
            }

            $taken = $optional ? $taken : $taken->intersect($this->bytesTaken($part, $ahead));
            $read = $read || $part->properties->minLength > 0;
        }

        return $taken;
    }

    private static function keepsACharacter(Hir $item, bool $kept): bool
    {
        if ($item instanceof LookHir) {
            return false;
        }

        $kept = $kept || self::keepsWhatItTakes($item);
        foreach ($item->children() as $child) {
            if (self::keepsACharacter($child, $kept)) {
                return true;
            }
        }

        return $kept && match (true) {
            $item instanceof LiteralHir => [] !== array_filter($item->codePoints, static fn (int $byte): bool => $byte > 0x7F),
            $item instanceof ClassHir => self::takesAByteOfOne($item),
            default => false,
        };
    }

    /**
     * Whether an item may take a byte of a character and not give it back.
     */
    private static function keepsAByte(Hir $item): bool
    {
        return self::keepsWhatItTakes($item) && self::keepsACharacter($item, false);
    }

    private static function keepsWhatItTakes(Hir $item): bool
    {
        return $item instanceof AtomicHir || ($item instanceof RepetitionHir && Greed::Possessive === $item->greed);
    }

    /**
     * Whether the match may stand inside a character past the item, given
     * whether it may before; or, read from its end, whether the item may go
     * on from there, given whether what follows it may. The same is asked of
     * the place before a character past ASCII.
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
        if (self::MATCHES_BEFORE_ONE === $question) {
            return $this->matchesBeforeOne($item);
        }

        $forward = self::LEADS_THERE === $question || self::LEADS_BEFORE_ONE === $question;
        if ($item instanceof ConcatHir) {
            foreach ($forward ? $item->parts : array_reverse($item->parts) as $part) {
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
            self::LEADS_BEFORE_ONE === $question && ($item instanceof LiteralHir || $item instanceof ClassHir) => true,
            // A character written out is whole, and one of ASCII is alone.
            $item instanceof LiteralHir => [] === $item->codePoints ? $beside : self::GOES_ON_FROM_BEFORE_ONE === $question && $item->codePoints[0] >= 0x80,
            $item instanceof ClassHir => (self::GOES_ON_FROM_BEFORE_ONE === $question || !self::isAByteOfOne($item)) && self::takesAByteOfOne($item),
            $item instanceof AssertionHir => $beside && match ($item->kind) {
                AssertionKind::NotWordBoundary, AssertionKind::ResetMatchStart => true,
                AssertionKind::SubjectEnd, AssertionKind::EndOrFinalNewline, AssertionKind::LineEnd => false,
                // "\b" and a start hold between two characters alone.
                default => self::LEADS_THERE !== $question && self::GOES_ON_FROM_THERE !== $question,
            },
            $item instanceof LookHir => $beside && $this->looksFromThere($question, $item),
            // Nothing, or an item read apart from the others: a set that
            // takes a byte in the group it names has its own warning.
            default => $beside,
        };
    }

    private function looksFromThere(int $question, LookHir $look): bool
    {
        $inside = self::LEADS_THERE === $question || self::GOES_ON_FROM_THERE === $question;

        return match ($look->kind) {
            LookKind::Ahead => $this->stands($inside ? self::GOES_ON_FROM_THERE : self::GOES_ON_FROM_BEFORE_ONE, $look->body, true),
            LookKind::Behind => $this->stands($inside ? self::LEADS_THERE : self::LEADS_BEFORE_ONE, $look->body, true),
            default => $inside ? $this->holdsInside($look) : !$this->stands(self::MATCHES_BEFORE_ONE, $look->body, true),
        };
    }

    private function matchesBeforeOne(Hir $item): bool
    {
        return match (true) {
            $item instanceof RepetitionHir => 0 === $item->min || $this->stands(self::MATCHES_BEFORE_ONE, $item->body, true),
            $item instanceof AlternationHir => [] !== array_filter($item->branches, fn (Hir $branch): bool => $this->stands(self::MATCHES_BEFORE_ONE, $branch, true)),
            $item instanceof ConcatHir => [] === array_filter($item->parts, fn (Hir $part): bool => !$this->stands(self::MATCHES_BEFORE_ONE, $part, true)),
            $item instanceof AtomicHir, $item instanceof CaptureHir => $this->stands(self::MATCHES_BEFORE_ONE, $item->body, true),
            $item instanceof LookHir => match ($item->kind) {
                LookKind::NegativeAhead => !$this->keepsOne && !$this->stands(self::GOES_ON_FROM_BEFORE_ONE, $item->body, true),
                LookKind::NegativeBehind => !$this->keepsOne && !$this->stands(self::LEADS_BEFORE_ONE, $item->body, true),
                default => $this->stands(self::MATCHES_BEFORE_ONE, $item->body, true),
            },
            default => $item instanceof EmptyHir,
        };
    }

    private static function takesAByteOfOne(ClassHir $class): bool
    {
        $ranges = $class->set->ranges;

        return [] !== $ranges && $ranges[\count($ranges) - 1][1] > 0x7F;
    }

    /**
     * Under i, each byte of a character written out is a class of its own.
     */
    private static function isAByteOfOne(ClassHir $class): bool
    {
        return 1 === \count($class->set->ranges) && $class->set->ranges[0][0] === $class->set->ranges[0][1];
    }
}
