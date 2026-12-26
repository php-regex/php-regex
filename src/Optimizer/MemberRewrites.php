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
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassMemberSets;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * The members of a class that say nothing, for Rewriter: one the others
 * hold already, "\t" beside "\s" or "A-Z" beside "a-z" under "i", and the
 * class around a member left alone, "[\s]" being "\s".
 *
 * The sets are those of the target the pattern is read for. A pattern with
 * an option setting, "(?i)", keeps its members: what they match changes
 * along the way.
 *
 * @internal
 */
final class MemberRewrites
{
    /**
     * How many types and properties, and how many characters and ranges of
     * the two cases, are compared with each other: each is, with all the
     * others.
     */
    private const MAX_MEMBERS_COMPARED = 64;

    /**
     * What a digit or a letter written next would go on: "\1" and "2", "\x4"
     * and "1", "{" and "2}".
     */
    private const OPEN_CONSTRUCT = '/(?:\\\\(?:g[+-]?[0-9]*|[0-9]+|x[0-9A-Fa-f]?)|\{[ \t]*[0-9]*[ \t]*(?:,[ \t]*[0-9]*)?)\z/';

    /**
     * How far back from a class such a construct may start.
     */
    private const LONGEST_CONSTRUCT = 24;

    /**
     * The escapes of one character that read alike in a class and out of it,
     * whatever comes after them: "\b" is a backspace in a class alone, "\1"
     * a reference out of it, and "\x4" takes one more digit.
     */
    private const CLOSED_ESCAPE = '/\A\\\\(?:[nrtfea]|x[0-9A-Fa-f]{2}|x\{[0-9A-Fa-f]+\}|o\{[0-7]+\}|0[0-7]{2})\z/';

    /**
     * The body of the pattern visited, or null where nothing is rewritten:
     * the rewrite is off, or the tree was built with no text to read.
     */
    private ?string $source = null;

    private ?ClassMemberSets $sets = null;

    private bool $utf = false;

    /**
     * Whether "i" is on for the whole of the pattern.
     */
    private bool $caseless = false;

    /**
     * Whether a letter of ASCII matches its other case, as every table but a
     * locale's own says, and "k" and "s" the Kelvin sign and the long s with
     * them under UTF: null where the tables, or Turkish rules, say
     * otherwise.
     */
    private ?bool $foldsPastAscii = null;

    /**
     * @param PcreTarget|null $target what the pattern is read for; null leaves every class as written
     */
    public function __construct(private readonly RewriteState $state, private readonly ?PcreTarget $target = null) {}

    /**
     * Reads the modes of a pattern about to be rewritten.
     */
    public function start(RegexNode $node): void
    {
        $this->source = null;
        $this->sets = null;
        if (null === $this->target || null === $node->source) {
            return;
        }

        $this->source = $node->source;
        $inForce = $this->state->charSets()->flagsAtTheStart($node->flags);
        $this->utf = str_contains($node->flags, 'u') || StartOptions::turnUtfOn($node->source);
        $this->caseless = str_contains($node->flags, 'i');
        $this->foldsPastAscii = CharacterTables::BUILT_IN !== $this->target->locale || \in_array('TURKISH_CASING', StartOptions::items($node->source), true)
            ? null
            : $this->utf && !str_contains($inForce, 'r');
        if (!$this->state->inlineFlags) {
            $this->sets = new ClassMemberSets($node->source, $node->flags, $inForce, $this->utf, $this->target);
        }
    }

    /**
     * The members of a class without those the others hold, or all of them
     * where none does. A class beside a range that looks like a slip keeps
     * every member, as it does when it is sorted.
     *
     * @param array<NodeInterface> $parts
     *
     * @return array<NodeInterface>
     */
    public function withoutCovered(array $parts): array
    {
        if (null === $this->sets || \count($parts) < 2) {
            return $parts;
        }

        $parts = array_values($parts);
        $written = [];
        $others = [];
        foreach ($parts as $index => $part) {
            $characters = $this->characters($part);
            if (null === $characters) {
                $others[$index] = $part;
            } else {
                $written[$index] = $characters;
            }
        }

        // Characters and ranges alone are merged where the class is sorted.
        $comparesCases = $this->caseless && null !== $this->foldsPastAscii && \count($written) <= self::MAX_MEMBERS_COMPARED;
        if (([] === $others && !$comparesCases) || \count($others) > self::MAX_MEMBERS_COMPARED
            || null !== SlippedRanges::acrossKinds($parts) || [] !== SlippedRanges::ofNumbers($parts)
            || !$this->sets->areReadApart($parts)
        ) {
            return $parts;
        }

        $sets = [];
        foreach ($others as $index => $other) {
            $sets[$index] = $this->sets->of($other, null);
        }
        $sets = self::withoutHeld(array_filter($sets), CharSet::empty());
        $held = self::union($sets);

        // What a character matches is known under "i" for ASCII alone.
        $matched = [];
        foreach ($written as $index => $characters) {
            $set = $this->caseless ? $this->caselessSet(...$characters) : CharSet::range(...$characters);
            if (null !== $set && !$set->subtract($held)->isEmpty()) {
                $matched[$index] = $set;
            } elseif (null !== $set) {
                unset($parts[$index]);
            }
        }

        $kept = $comparesCases ? self::withoutHeld($matched, $held) : $matched;
        $parts = array_diff_key($parts, array_diff_key($matched, $kept));
        foreach (array_keys($others) as $index) {
            // One whose set is not known stays.
            if (!isset($sets[$index]) && null !== $this->sets->of($others[$index], null)) {
                unset($parts[$index]);
            }
        }

        if (\count($parts) < \count($written) + \count($others)) {
            $this->state->changed(Rewriter::COVERED_MEMBER);
        }

        return array_values($parts);
    }

    /**
     * The one member of a class written without the class, or the class
     * where it holds several, or one that reads otherwise on its own. A
     * sign or a space stays in its class, "[.]" and "[ ]": they are put
     * there to be seen.
     */
    public function alone(CharClassNode $node): NodeInterface
    {
        if (null === $this->source) {
            return $node;
        }

        $member = $node->expression;
        $alone = match (true) {
            $member instanceof CharTypeNode => $node->isNegated ? self::otherType($member, $node) : $member,
            $member instanceof UnicodePropNode => $this->mayBeCaseless() ? null : ($node->isNegated ? self::otherProperty($member, $node) : $member),
            $member instanceof LiteralNode, $member instanceof CharLiteralNode => !$node->isNegated && $this->readsAlikeAlone($member) ? $member : null,
            default => null,
        };
        if (null === $alone) {
            return $node;
        }

        $this->state->changed(Rewriter::CLASS_OF_ONE);

        return $alone;
    }

    /**
     * Whether a character reads the same out of its class, whatever stands
     * around it.
     */
    private function readsAlikeAlone(LiteralNode|CharLiteralNode $member): bool
    {
        $written = substr($this->source ?? '', $member->startPosition, $member->endPosition - $member->startPosition);
        $character = $this->characters($member)[0] ?? null;
        // A letter alone takes its cases from the tables of the locale, and
        // one of several members from Unicode under "u".
        if (null === $character || (null === $this->foldsPastAscii && $this->mayBeCaseless())) {
            return false;
        }

        if (1 === LibraryPcre::match(self::CLOSED_ESCAPE, $written)) {
            return true;
        }

        if (1 === \strlen($written) ? !ctype_alnum($written) && '_' !== $written : !$this->utf || 1 !== LibraryPcre::match('/\A[\p{L}\p{N}]\z/u', $written)) {
            return false;
        }

        // The class opens one byte before its member.
        $opensAt = $member->startPosition - 1;
        $from = max(0, $opensAt - self::LONGEST_CONSTRUCT);

        return 1 !== LibraryPcre::match(self::OPEN_CONSTRUCT, substr($this->source ?? '', $from, $opensAt - $from));
    }

    private function mayBeCaseless(): bool
    {
        return $this->caseless || $this->state->inlineFlags;
    }

    /**
     * The first and the last code point of a character or a range, null for
     * any other member.
     *
     * @return array{int, int}|null
     */
    private function characters(NodeInterface $part): ?array
    {
        $first = $this->codePoint($part instanceof RangeNode ? $part->start : $part);
        $last = $part instanceof RangeNode ? $this->codePoint($part->end) : $first;

        return null === $first || null === $last || $first > $last ? null : [$first, $last];
    }

    private function codePoint(NodeInterface $node): ?int
    {
        if ($node instanceof CharLiteralNode) {
            return $node->codePoint;
        }

        if (!$node instanceof LiteralNode || $node->isRaw || '' === $node->value) {
            return null;
        }

        if (1 === \strlen($node->value) && (!$this->utf || \ord($node->value) < 0x80)) {
            return \ord($node->value);
        }

        return $this->utf && 1 === mb_strlen($node->value, 'UTF-8') && mb_check_encoding($node->value, 'UTF-8') ? mb_ord($node->value, 'UTF-8') : null;
    }

    /**
     * What a character or a range of ASCII matches under "i": its letters in
     * both cases, and under UTF the Kelvin sign with "k" and the long s with
     * "s". Null past ASCII, or where the tables are not known.
     */
    private function caselessSet(int $first, int $last): ?CharSet
    {
        if ($last > 0x7F || null === $this->foldsPastAscii) {
            return null;
        }

        $set = CharSet::range($first, $last);
        foreach ([[0x41, 0x5A, 0x20], [0x61, 0x7A, -0x20]] as [$from, $to, $shift]) {
            if ($first <= $to && $last >= $from) {
                $set = $set->union(CharSet::range(max($first, $from) + $shift, min($last, $to) + $shift));
            }
        }

        foreach ($this->foldsPastAscii ? ['k' => 0x212A, 's' => 0x17F] : [] as $letter => $character) {
            if ($set->contains(\ord($letter))) {
                $set = $set->union(CharSet::single($character));
            }
        }

        return $set;
    }

    /**
     * The sets less each one that the others and $held hold together, the
     * last written going first.
     *
     * @param array<int, CharSet> $sets
     *
     * @return array<int, CharSet>
     */
    private static function withoutHeld(array $sets, CharSet $held): array
    {
        foreach (array_reverse($sets, true) as $index => $set) {
            $others = array_diff_key($sets, [$index => true]);
            if ($set->subtract($held->union(self::union($others)))->isEmpty()) {
                $sets = $others;
            }
        }

        return $sets;
    }

    /**
     * @param array<int, CharSet> $sets
     */
    private static function union(array $sets): CharSet
    {
        return array_reduce($sets, static fn (CharSet $union, CharSet $set): CharSet => $union->union($set), CharSet::empty());
    }

    /**
     * The type a class of all but one type stands for: "[^\s]" is "\S".
     */
    private static function otherType(CharTypeNode $member, CharClassNode $class): CharTypeNode
    {
        $value = ctype_lower($member->value) ? strtoupper($member->value) : strtolower($member->value);

        return new CharTypeNode($value, $class->startPosition, $class->endPosition);
    }

    /**
     * The property a class of all but one property stands for: "[^\p{L}]" is
     * "\P{L}".
     */
    private static function otherProperty(UnicodePropNode $member, CharClassNode $class): UnicodePropNode
    {
        $name = trim($member->prop, '{}');
        $other = str_starts_with($name, '^') ? substr($name, 1) : '^'.$name;

        return new UnicodePropNode(
            $member->hasBraces ? '{'.$other.'}' : $other,
            $member->hasBraces,
            $class->startPosition,
            $class->endPosition,
            str_starts_with($other, '^'),
        );
    }
}
