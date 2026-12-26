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

use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\InlineFlags;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Validation\OtherCases;

/**
 * The bytes PCRE2 looks for in a subject before it runs a pattern there: the
 * one it starts a match at, where a lookahead asserts it, and the last one
 * the pattern requires.
 *
 * The compiler notes the byte every match starts with and the last one
 * every match holds, alternative by alternative (compile_branch() and
 * compile_regex()). Where no item of the pattern gives the first itself, it
 * takes the one the lookaheads that open every alternative assert
 * (find_firstassertedcu()). Where they assert none that way, the start-up
 * study may still find that every match starts with one letter
 * (set_start_bits()): from 10.43 it passes over a lookahead that stands
 * before an item that always reads a character. From 10.34 to 10.39 the
 * letter of a repeated "[Aa]" is required in the case written first. A verb,
 * a call or "\K", which no target carries, is not read here.
 *
 * AssertedFirstCharacter answers the solvers and the lint, which leave a
 * pattern alone where the engine may look in the wrong place: it reads the
 * pattern wider than the engine, and names many that every release matches
 * as written.
 *
 * @internal
 *
 * @phpstan-type Unit array{int, bool}
 * @phpstan-type Required array{int, bool, bool}
 * @phpstan-type Sought array{lookahead: GroupNode|null, misread: bool, first: Unit|null, last: Unit|null, pair: bool, inOneCase: QuantifierNode|null}
 */
final class SoughtBytes
{
    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * The letters of ASCII with more than one other case under u: the
     * Kelvin sign for the one, the long s for the other.
     */
    private const MORE_CASES = ['k', 's'];

    /**
     * The types PCRE2 compiles to one unit that reads a character, without u
     * and with it.
     */
    private const TYPES = ['d', 'D', 'w', 'W', 's', 'S', 'h', 'v', 'R'];
    private const TYPES_UNDER_U = ['h', 'v', 'R'];

    /**
     * The first byte of the alternative read so far, and whether it is
     * compared caseless: false while no item has read a character, null once
     * one may read any of several.
     *
     * @var Unit|false|null
     */
    private array|false|null $first = false;

    /**
     * The last byte the alternative requires past the first, whether it is
     * compared caseless, and whether it stands past an item of no fixed
     * length.
     *
     * @var Required|null
     */
    private ?array $last = null;

    /**
     * What a repeat from zero of the item just read takes the two back to.
     *
     * @var array{Unit|false|null, Required|null}
     */
    private array $before = [false, null];

    /**
     * Whether the group just read gave the alternative its first byte.
     */
    private bool $openedByAGroup = false;

    /**
     * Whether an item of no fixed length has been read.
     */
    private bool $varies = false;

    /**
     * Whether a match may start at another byte than the one the lookaheads
     * are taken to assert.
     */
    private bool $misread = false;

    /**
     * The repeats whose letter is required in one case, by its byte.
     *
     * @var array<int, QuantifierNode>
     */
    private array $inOneCase = [];

    /**
     * The other case the Unicode tables of the target give each character,
     * null until a character past ASCII asks.
     */
    private ?OtherCases $otherCases = null;

    /**
     * The first lookahead the study finds the letter in.
     */
    private ?GroupNode $lookahead = null;

    /**
     * The literals and the classes PCRE2 compares caseless, and each "^" read under m.
     *
     * @var \SplObjectStorage<NodeInterface, null>
     */
    private readonly \SplObjectStorage $underOption;

    /**
     * The groups that may match nothing.
     *
     * @var \SplObjectStorage<NodeInterface, null>
     */
    private readonly \SplObjectStorage $skippable;

    private function __construct(
        private readonly bool $unicode,
        private readonly string $source,
        private readonly PcreTarget $target
    ) {
        $this->underOption = new \SplObjectStorage();
        $this->skippable = new \SplObjectStorage();
    }

    /**
     * The bytes looked for, where a match may be missed by them: null where
     * no lookahead gives the first and none is required in one case alone.
     *
     * "lookahead" is the one that gives the first byte, and "misread" says
     * whether a match may start at another. "last" is null where PCRE2 does
     * not look for it: in a pattern held to one place, unless it stands past
     * an item of no fixed length. There "pair" says whether PCRE2 asks for
     * two characters all the same, one for each byte. "inOneCase" is the
     * repeat the last byte comes from, where it leaves the other case out.
     *
     * @return Sought|null
     */
    public static function of(RegexNode $regex, PcreTarget $target): ?array
    {
        $reader = new self($regex->isUnicode(), $regex->source ?? '', $target);
        $alternatives = self::alternatives($regex->pattern);
        [$first, $last] = $reader->join($alternatives, $regex->flags);
        $sought = null !== $last && ($last[2] || !(str_contains($regex->flags, 'A') || $reader->isAnchored($alternatives)));
        $inOneCase = $sought && !$last[1] ? $reader->inOneCase[$last[0]] ?? null : null;
        $asserted = null;
        $pair = false;
        if (!\is_array($first)) {
            $first = null;
            $asserted = $reader->asserted($alternatives, null);
            if (null !== $asserted && $asserted[1][0] === ($last[0] ?? null) && $target->supports(PcreFeature::AssertedFirstCharacterCheckedAgainstRequired)) {
                // It is left out, and the study looks behind it.
                $asserted = null;
                $reader->misread = false;
            }

            $pair = null !== $asserted && !$sought;
            if (null === $asserted && $sought) {
                $asserted = $reader->studied($alternatives, $last);
            }
        }

        return null === $asserted && null === $inOneCase ? null : [
            'lookahead' => $asserted[0] ?? null,
            'misread' => null !== $asserted && $reader->misread,
            'first' => $asserted[1] ?? $first,
            'last' => null !== $last && ($sought || $pair) ? [$last[0], $last[1]] : null,
            'pair' => $pair,
            'inOneCase' => $inOneCase,
        ];
    }

    /**
     * The first and the last byte of a group, joined from those of its
     * alternatives. An option set in one holds in the next.
     *
     * @param non-empty-list<NodeInterface> $alternatives
     *
     * @return array{Unit|false|null, Required|null, bool} with whether each of them reads a character
     */
    private function join(array $alternatives, string $flags): array
    {
        [$first, $last, $reads] = $this->read($alternatives[0], $flags);
        foreach (\array_slice($alternatives, 1) as $alternative) {
            [$itsFirst, $itsLast, $itReads] = $this->read($alternative, $flags);
            $reads = $reads && $itReads;
            if ($first !== $itsFirst) {
                $last ??= self::required($first, false);
                $first = null;
            }

            if (!\is_array($first)) {
                $itsLast ??= self::required($itsFirst, false);
            }

            $last = null !== $last && null !== $itsLast && $last[0] === $itsLast[0] && $last[1] === $itsLast[1]
                ? [$last[0], $last[1], $last[2] || $itsLast[2]]
                : null;
        }

        return [$first, $last, $reads];
    }

    /**
     * The first byte of an alternative or a group, required past another.
     *
     * @param Unit|false|null $first
     *
     * @return Required|null
     */
    private static function required(array|false|null $first, bool $varies): ?array
    {
        return \is_array($first) ? [$first[0], $first[1], $varies] : null;
    }

    /**
     * @return array{Unit|false|null, Required|null, bool}
     */
    private function read(NodeInterface $alternative, string &$flags): array
    {
        $around = [$this->first, $this->last];
        [$this->first, $this->last, $this->before] = [false, null, [false, null]];
        $reads = false;
        foreach (self::items($alternative) as $item) {
            if ($this->setsOptions($item)) {
                $flags = self::flagsIn($item, $flags);
            } elseif ($this->take($item, $flags)) {
                $reads = true;
            }
        }

        $read = [$this->first, $this->last, $reads];
        [$this->first, $this->last] = $around;

        return $read;
    }

    /**
     * Takes in an item of an alternative.
     *
     * @return bool whether it always reads a character
     */
    private function take(NodeInterface $item, string $flags): bool
    {
        if ($item instanceof QuantifierNode) {
            return $this->takeRepeat($item, $flags);
        }

        if ($item instanceof GroupNode || $item instanceof ConditionalNode) {
            return $this->takeGroup($item, $flags);
        }

        $characters = $this->characters($item);
        if (null !== $characters) {
            $caseless = str_contains($flags, 'i') || ($item instanceof CharClassNode && $item->expression instanceof AlternationNode);
            if ($caseless) {
                $this->underOption->offsetSet($item);
            }

            foreach ($characters as $character) {
                $this->takeCharacter($character, $caseless);
            }

            return [] !== $characters;
        }

        if ($item instanceof CommentNode) {
            return false;
        }

        if ($item instanceof CharClassNode && str_contains($flags, 'i')) {
            $this->underOption->offsetSet($item);
        }

        if ($item instanceof AnchorNode) {
            if ('^' !== $item->value || !str_contains($flags, 'm')) {
                return false;
            }

            $this->underOption->offsetSet($item);
        }

        // "\b" and the like leave the first byte open, "^" under m and a
        // backreference do not, and any other item reads a character.
        $boundary = $item instanceof AssertionNode;
        $empty = $item instanceof AnchorNode || $item instanceof BackrefNode;
        if (!$boundary && false === $this->first) {
            $this->first = $this->before[0] = null;
        }

        if (!$empty) {
            $this->before = [$this->first, $this->last];
        }

        return !$boundary && !$empty;
    }

    /**
     * Takes in a character written out: one of several bytes gives its
     * first and its last, and neither where it is compared caseless.
     */
    private function takeCharacter(int $character, bool $caseless): void
    {
        if ($caseless && $this->isAProperty($character)) {
            if (false === $this->first) {
                $this->first = $this->before[0] = null;
            }

            return;
        }

        $bytes = Utf8::character($character, $this->unicode);
        $length = \strlen($bytes);
        $last = 1 === $length || !$caseless ? [\ord($bytes[$length - 1]), $caseless, $this->varies] : null;
        if (false !== $this->first) {
            $this->before = [$this->first, $this->last];
            $this->last = $last ?? $this->last;

            return;
        }

        $this->before = [null, $this->last];
        $this->first = null === $last ? null : [\ord($bytes[0]), $caseless];
        $this->last = 1 === $length ? $this->last : $last;
    }

    private function takeRepeat(QuantifierNode $repeat, string $flags): bool
    {
        $body = $repeat->node;
        $reads = $this->take($body, $flags);
        $min = $repeat->bounds->min ?? 0;
        if (0 === $min) {
            [$this->first, $this->last] = $this->before;
            $reads = false;
        } elseif ($min > 1) {
            $byte = $this->byte($body);
            if (null !== $byte) {
                // From 10.34 to 10.39 a class of two cases, compared caseless
                // with no i, has its letter required as it is written first.
                $inOneCase = $byte[1] && !str_contains($flags, 'i') && !$this->target->supports(PcreFeature::RepeatedCasePairSoughtInEitherCase);
                $this->last = [$byte[0], $byte[1] && !$inOneCase, $this->varies];
                if ($inOneCase) {
                    $this->inOneCase[$byte[0]] ??= $repeat;
                }
            } elseif ($this->openedByAGroup && self::isAGroup($body)) {
                $this->last ??= self::required($this->first, false);
            }
        }

        $this->varies = $this->varies || $min !== $repeat->bounds?->max;

        return $reads;
    }

    private function takeGroup(GroupNode|ConditionalNode $group, string $flags): bool
    {
        $alternatives = self::branches($group);
        $varied = $this->varies;
        [$first, $last, $reads] = $this->join($alternatives, $group instanceof GroupNode ? self::flagsIn($group, $flags) : $flags);
        // A condition on one branch has an empty second one.
        if ($group instanceof ConditionalNode && self::isEmpty($group->no)) {
            [$first, $last] = [null, null];
        }

        $this->before = [$this->first, $this->last];
        $this->openedByAGroup = false;
        if (!self::isAGroup($group)) {
            // What a lookahead asserts past its first byte is required too.
            if (self::isALookahead($group) && \is_array($first)) {
                $this->last = $last ?? $this->last;
            }

            return false;
        }

        if (false === $this->first && false !== $first) {
            $this->first = $first;
            $this->before[0] = null;
            $this->openedByAGroup = \is_array($first);
        } else {
            $last ??= self::required($first, $varied);
        }

        $this->last = $last ?? $this->last;
        if (!$reads) {
            $this->skippable->offsetSet($group);
        }

        return $reads;
    }

    /**
     * The byte the item that opens every alternative asserts, and the
     * lookahead that does, or null.
     *
     * @param non-empty-list<NodeInterface> $alternatives
     *
     * @return array{GroupNode, Unit}|null
     */
    private function asserted(array $alternatives, ?GroupNode $lookahead): ?array
    {
        $found = null;
        foreach ($alternatives as $alternative) {
            $item = $this->opening($alternative);
            if (null === $item) {
                return null;
            }

            [$body, $min, $max] = self::repeated($item);
            if (0 === $min) {
                return null;
            }

            if ($body instanceof GroupNode) {
                // The engine does not read into a group repeated without
                // bound that may match nothing, but one that captures.
                if (1 === $min && null === $max && $this->skippable->offsetExists($body) && !\in_array($body->type, [GroupType::Capturing, GroupType::Named], true)) {
                    return null;
                }

                $read = $this->asserted(self::branches($body), self::isALookahead($body) ? $body : $lookahead);
                if (null === $read || $read[1] !== ($found[1] ?? $read[1])) {
                    return null;
                }

                $found ??= $read;

                continue;
            }

            $byte = null === $lookahead ? null : $this->openingByte($body);
            if (null === $lookahead || null === $byte || $byte[0] !== ($found[1][0] ?? $byte[0])) {
                return null;
            }

            // A letter compared caseless counts as the first alternative
            // has it, in that case alone where that one is not.
            $found ??= [$lookahead, $byte];
            $this->misread = $this->misread || ($byte[1] && !$found[1][1]);
        }

        return $found;
    }

    /**
     * The item an alternative opens with, past those PCRE2 passes over. It
     * passes over a group repeated no time to the end of its first
     * alternative, and reads the second as what follows (see
     * ZeroRepeatReading).
     */
    private function opening(NodeInterface $alternative): ?NodeInterface
    {
        foreach (self::items($alternative) as $item) {
            [$body, , $max] = self::repeated($item);
            if (0 === $max) {
                $branches = $body instanceof GroupNode || $body instanceof ConditionalNode ? self::branches($body) : [];
                if (isset($branches[1])) {
                    $this->misread = true;

                    return $this->opening($branches[1]);
                }
            } elseif (!$this->isPassedOver($item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Whether the item says nothing to PCRE2 of what a match starts with: an
     * option, "\b" or "\B", a lookaround that is no lookahead.
     */
    private function isPassedOver(NodeInterface $item): bool
    {
        [$body, $min] = self::repeated($item);

        return $this->isNoCode($body)
            || ($body instanceof AssertionNode && \in_array($body->value, ['b', 'B'], true))
            || (0 !== $min && $body instanceof GroupNode && !self::isALookahead($body) && !self::isAGroup($body));
    }

    /**
     * Whether the item compiles to nothing.
     */
    private function isNoCode(NodeInterface $item): bool
    {
        return $item instanceof CommentNode || self::isEmpty($item) || $this->setsOptions($item);
    }

    /**
     * Whether every match starts where the search does, as the compiler
     * reads it: each alternative opens with "^", "\A" or "\G".
     *
     * @param non-empty-list<NodeInterface> $alternatives
     */
    private function isAnchored(array $alternatives): bool
    {
        foreach ($alternatives as $alternative) {
            $anchored = false;
            foreach (self::items($alternative) as $item) {
                [$body, $min, $max] = self::repeated($item);
                if (0 === $max || $this->isNoCode($body)) {
                    continue;
                }

                $anchored = $min > 0 && match (true) {
                    $body instanceof AnchorNode => $this->isTheStart($body),
                    $body instanceof AssertionNode => \in_array($body->value, ['A', 'G'], true),
                    $body instanceof GroupNode => (self::isALookahead($body) || self::isAGroup($body)) && $this->isAnchored(self::branches($body)),
                    default => false,
                };

                break;
            }

            if (!$anchored) {
                return false;
            }
        }

        return true;
    }

    /**
     * The letter the start-up study finds alone, and the lookahead it finds
     * it in. The study drops a byte it finds that is the required one: what
     * is left is a letter, its other case required caseless.
     *
     * @param non-empty-list<NodeInterface> $alternatives
     * @param Required                      $last
     *
     * @return array{GroupNode, Unit}|null
     */
    private function studied(array $alternatives, array $last): ?array
    {
        if (!$last[1] || !Ascii::isAlpha(\chr($last[0]))) {
            return null;
        }

        $letter = $last[0] ^ 0x20;

        return true === $this->startsWith($alternatives, $letter) && null !== $this->lookahead ? [$this->lookahead, [$letter, false]] : null;
    }

    /**
     * Whether the study finds that a match starts with the letter, in that
     * case alone: false where an alternative may match nothing, null where
     * a match may start with something else.
     *
     * @param non-empty-list<NodeInterface> $alternatives
     */
    private function startsWith(array $alternatives, int $letter): ?bool
    {
        $always = true;
        foreach ($alternatives as $alternative) {
            $starts = $this->opensWith($alternative, $letter);
            if (null === $starts) {
                return null;
            }

            $always = $always && $starts;
        }

        return $always;
    }

    private function opensWith(NodeInterface $alternative, int $letter): ?bool
    {
        $items = iterator_to_array(self::items($alternative), false);
        $leftAside = $this->lookaheadsLeftAside($items);
        foreach ($items as $at => $item) {
            [$body, $min, $max] = self::repeated($item);
            if (0 === $max || isset($leftAside[$at]) || $this->isPassedOver($item) || ($body instanceof AnchorNode && $this->isTheStart($body))) {
                continue;
            }

            if ($body instanceof GroupNode) {
                $starts = self::isALookbehind($body) ? null : $this->startsWith(self::branches($body), $letter);
                if (null === $starts) {
                    return null;
                }

                if ($starts && $min > 0) {
                    $this->lookahead ??= self::isALookahead($body) ? $body : null;

                    return true;
                }

                continue;
            }

            if (!$this->isTheLetterAlone($body, $letter)) {
                return null;
            }

            if ($min > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an item starts with the letter in that case alone. The study
     * reads a class by the bytes it takes, so "[aa]" and a negated class that
     * leaves one letter as that letter, which the compiler does not.
     */
    private function isTheLetterAlone(NodeInterface $item, int $letter): bool
    {
        if ($this->underOption->offsetExists($item)) {
            return false;
        }

        if (!$item instanceof CharClassNode) {
            return $letter === ($this->characters($item)[0] ?? null);
        }

        // "(*UTF)" reads the ASCII of a type or a POSIX class, which u does not change.
        $taken = (new CharSetAnalyzer('', $this->unicode ? '(*UTF)' : '', readsAboveAscii: true))->firstChars($item)->ranges();

        return [[$letter, $letter]] === $taken
            || ($this->unicode && $item->isNegated && [[$letter, $letter], [0x80, 0xFF]] === $taken && $this->leavesNonePastAscii($item));
    }

    /**
     * Whether the study reads a negated class under UTF as one that leaves no
     * character past ASCII. "[:^ascii:]" names them all, and so do ranges
     * that meet from U+0080 to U+10FFFF, the surrogates included, which no
     * subject holds. Before PCRE2 10.45 the study reads no class that holds a
     * character past U+00FF, a type or another POSIX class.
     */
    private function leavesNonePastAscii(CharClassNode $class): bool
    {
        $named = false;
        $inOneByte = true;
        $ranges = [];
        foreach (self::alternatives($class->expression) as $member) {
            if ($member instanceof PosixClassNode && '^ascii' === $member->class) {
                $named = true;

                continue;
            }

            [$from, $to] = $member instanceof RangeNode ? [$this->characters($member->start), $this->characters($member->end)] : [$this->characters($member), $this->characters($member)];
            if (1 !== \count($from ?? []) || 1 !== \count($to ?? [])) {
                $inOneByte = false;

                continue;
            }

            $inOneByte = $inOneByte && $to[0] <= 0xFF;
            $ranges[] = [$from[0], $to[0]];
        }

        if (!$this->target->supports(PcreFeature::StudyReadsClassOfNoCharacterPastAscii)) {
            return $named && $inOneByte;
        }

        sort($ranges);
        $next = 0x80;
        foreach ($ranges as [$from, $to]) {
            $next = $from <= $next ? max($next, $to + 1) : $next;
        }

        return $named || $next > 0x10FFFF;
    }

    /**
     * The lookaheads the study leaves aside, by their place: each that an
     * item always reading a character follows, past other assertions. One
     * repeated from one on has a copy that may be skipped behind it, where
     * the study looks no further for that item.
     *
     * @param list<NodeInterface> $items
     *
     * @return array<int, true>
     */
    private function lookaheadsLeftAside(array $items): array
    {
        if (!$this->target->supports(PcreFeature::StudyPassesOverLookaheadBeforeCharacter)) {
            return [];
        }

        $leftAside = [];
        $reads = false;
        for ($at = \count($items) - 1; $at >= 0; $at--) {
            [$body, $min, $max] = self::repeated($items[$at]);
            if ($body instanceof GroupNode && \in_array($body->type, self::LOOKAROUNDS, true)) {
                $reads = $reads && $min > 0 && $min === $max;
                if ($reads && self::isALookahead($body)) {
                    $leftAside[$at] = true;
                }
            } elseif (!$this->isPassedOver($items[$at]) && (0 !== $max || $body instanceof GroupNode)) {
                $reads = $this->alwaysReads($body, $min, $max);
            }
        }

        return $leftAside;
    }

    /**
     * Whether PCRE2 compiles the item to a unit the study knows to read a
     * character whatever follows: a class, a dot or a group is none.
     */
    private function alwaysReads(NodeInterface $item, int $min, ?int $max): bool
    {
        if ($min < 1) {
            return false;
        }

        $character = $this->characters($item)[0] ?? null;
        if (null !== $character && !($this->underOption->offsetExists($item) && $this->isAProperty($character))) {
            return true;
        }

        // A type, or a letter of three cases, is another unit once repeated.
        return 1 === $min && null !== $max
            && (null !== $character || ($item instanceof CharTypeNode && \in_array($item->value, $this->unicode ? self::TYPES_UNDER_U : self::TYPES, true)));
    }

    /**
     * The first byte of a literal, null where PCRE2 does not look for it:
     * that of several compared caseless, from 10.34.
     *
     * @return Unit|null
     */
    private function openingByte(NodeInterface $literal): ?array
    {
        $character = $this->characters($literal)[0] ?? null;
        if (null === $character) {
            return null;
        }

        $byte = \ord(Utf8::character($character, $this->unicode)[0]);
        $caseless = $this->underOption->offsetExists($literal);
        if (!$caseless || $byte < 0x80) {
            return $caseless && $this->isAProperty($character) ? null : [$byte, $caseless];
        }

        if (!$this->unicode || $this->target->supports(PcreFeature::AssertedFirstByteSharedByBothCases)) {
            return null;
        }

        // A letter whose other case came with a later Unicode has one case.
        if ($character === ($this->otherCases ??= OtherCases::of($this->target))->otherCase($character)) {
            return [$byte, false];
        }

        if ($this->hasMoreCases($character)) {
            return null;
        }

        // Before 10.34 the byte is that of the case written, where the
        // other may start with another: "ÿ" and "Ÿ" do.
        $this->misread = true;

        return [$byte, true];
    }

    /**
     * The byte of a literal of one byte.
     *
     * @return Unit|null
     */
    private function byte(NodeInterface $literal): ?array
    {
        $characters = $this->characters($literal) ?? [];
        $caseless = $this->underOption->offsetExists($literal);
        if (1 !== \count($characters) || ($this->unicode && $characters[0] > 0x7F) || ($caseless && $this->isAProperty($characters[0]))) {
            return null;
        }

        return [$characters[0], $caseless];
    }

    /**
     * The characters of a literal, or of a class PCRE2 reads as one: of one
     * character, or from 10.34 of a letter and its other case, as the first
     * of the two written. Null for any other item.
     *
     * @return list<int>|null
     */
    private function characters(NodeInterface $item): ?array
    {
        if ($item instanceof CharLiteralNode || $item instanceof ControlCharNode) {
            return [$item->codePoint];
        }

        if ($item instanceof LiteralNode) {
            return Utf8::decode($item->value, $this->unicode);
        }

        if ($item instanceof RangeNode) {
            $from = $this->characters($item->start);

            return $from === $this->characters($item->end) ? $from : null;
        }

        if (!$item instanceof CharClassNode || $item->isNegated) {
            return null;
        }

        $members = self::alternatives($item->expression);
        $one = \count($members) < 3 ? $this->characters($members[0]) : null;
        if (null === $one || 1 !== \count($one) || !isset($members[1])) {
            return null !== $one && 1 === \count($one) ? $one : null;
        }

        $letter = \chr($one[0] & 0xFF);
        if (!$this->target->supports(PcreFeature::CasePairClassIsACaselessCharacter)) {
            return null;
        }

        return $one[0] < 0x80 && Ascii::isAlpha($letter) && !\in_array(Ascii::lower($letter), self::MORE_CASES, true) && [$one[0] ^ 0x20] === $this->characters($members[1]) ? $one : null;
    }

    /**
     * Whether PCRE2 reads a character compared caseless as a property, for
     * the cases it has besides the other one.
     */
    private function isAProperty(int $character): bool
    {
        return $this->unicode && $character < 0x80 && \in_array(Ascii::lower(\chr($character)), self::MORE_CASES, true);
    }

    /**
     * Whether a character past ASCII has several other cases under u, as "µ"
     * has, which PCRE2 reads as a property too.
     */
    private function hasMoreCases(int $character): bool
    {
        $written = Utf8::character($character, true);
        $read = (new HirTranslator($this->target))->translate(new RegexNode(new LiteralNode($written, 0, \strlen($written)), 'iu', '/', 0, \strlen($written), $written));

        return $read instanceof ClassHir && array_sum(array_map(static fn (array $range): int => $range[1] - $range[0] + 1, $read->set->ranges)) > 2;
    }

    /**
     * Whether the anchor is "^" where m is not set.
     */
    private function isTheStart(AnchorNode $anchor): bool
    {
        return '^' === $anchor->value && !$this->underOption->offsetExists($anchor);
    }

    /**
     * Whether the item sets options for what follows it, as "(?i)" does.
     */
    private function setsOptions(NodeInterface $item): bool
    {
        return $item instanceof GroupNode && GroupType::InlineFlags === $item->type && InlineFlags::setOptionsOnly($this->source, $item->startPosition);
    }

    private static function flagsIn(NodeInterface $group, string $flags): string
    {
        $written = $group instanceof GroupNode ? (string) $group->flags : '';

        return InlineFlags::read(InlineFlags::withoutAsciiOptions($written), InlineFlags::LETTERS.'r')?->applyTo($flags) ?? $flags;
    }

    private static function isALookahead(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && GroupType::LookaheadPositive === $node->type;
    }

    private static function isALookbehind(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && (GroupType::LookbehindPositive === $node->type || GroupType::LookbehindNegative === $node->type);
    }

    private static function isAGroup(NodeInterface $node): bool
    {
        return $node instanceof ConditionalNode || ($node instanceof GroupNode && !\in_array($node->type, self::LOOKAROUNDS, true));
    }

    private static function isEmpty(NodeInterface $node): bool
    {
        return $node instanceof LiteralNode && '' === $node->value;
    }

    /**
     * What an item repeats, and how often at least and at most: itself once
     * when it is no repeat.
     *
     * @return array{NodeInterface, int, int|null}
     */
    private static function repeated(NodeInterface $item): array
    {
        return $item instanceof QuantifierNode ? [$item->node, $item->bounds->min ?? 0, $item->bounds?->max] : [$item, 1, 1];
    }

    /**
     * @return non-empty-list<NodeInterface>
     */
    private static function branches(GroupNode|ConditionalNode $group): array
    {
        return $group instanceof ConditionalNode ? [$group->yes, $group->no] : self::alternatives($group->child);
    }

    /**
     * @return non-empty-list<NodeInterface>
     */
    private static function alternatives(NodeInterface $node): array
    {
        return $node instanceof AlternationNode && [] !== $node->alternatives ? $node->alternatives : [$node];
    }

    /**
     * The items of an alternative. A character of several bytes without u
     * is a sequence of its own, a repeat taking its last byte.
     *
     * @return \Generator<NodeInterface>
     */
    private static function items(NodeInterface $alternative): \Generator
    {
        if (!$alternative instanceof SequenceNode) {
            yield $alternative;

            return;
        }

        foreach ($alternative->children as $child) {
            yield from self::items($child);
        }
    }
}
