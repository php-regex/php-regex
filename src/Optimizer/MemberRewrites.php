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
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\PropertyNames;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;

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
    private const OPEN_CONSTRUCT = '/(?:\\\\(?:g[+-]?[0-9]*+|[0-9]++|x[0-9A-Fa-f]?)|\{[ \t]*+[0-9]*+[ \t]*+(?:,[ \t]*+[0-9]*+)?+)\z/';

    /**
     * What such a construct may hold any number of, and how many bytes it
     * opens on: "\x4", "\g".
     */
    private const CONSTRUCT_GOES_ON = " \t0123456789,+-";

    private const CONSTRUCT_OPENS = 3;

    /**
     * The escapes of one character that read alike in a class and out of it,
     * whatever comes after them: "\b" is a backspace in a class alone, "\1"
     * a reference out of it, and "\x4" takes one more digit.
     */
    private const CLOSED_ESCAPE = '/\A\\\\(?:[nrtfea]|x[0-9A-Fa-f]{2}|x\{[0-9A-Fa-f]+\}|o\{[0-7]+\}|0[0-7]{2})\z/';

    /**
     * What every release PCRE2 is judged by reads alike, whichever tables of
     * Unicode it holds: the letters of Latin up to its Extended-B, and the
     * Kelvin sign, the other case of "k". Not the middle dot, U+00B7, which
     * Unicode 16 gave to the scripts that write it, nor U+019B, to which it
     * gave a capital.
     */
    private const LONG_ASSIGNED = [[0x00, 0xB6], [0xB8, 0x19A], [0x19C, 0x24F], [0x212A, 0x212A]];

    /**
     * What a letter of three cases may be, "s" and any past ASCII: "k" is
     * read right.
     */
    private const MAY_HAVE_THREE_CASES = '/\A(?:[sS]|[^\x00-\x7F]++)\z/';

    /**
     * "I" and "i". In a class of several members PCRE2 pairs them by Unicode
     * under UTF, and by the tables of the locale, Turkish ones that do not
     * pair them among them, where one stands alone.
     */
    private const TURKISH = [[0x49, 0x49], [0x69, 0x69]];

    /**
     * The body of the pattern visited, or null where nothing is rewritten:
     * the rewrite is off, or the tree was built with no text to read.
     */
    private ?string $source = null;

    private ?ClassMemberSets $sets = null;

    /**
     * What tells whether some members may share a class: null where the tree
     * was built with no text to read.
     */
    private ?ClassMemberSets $together = null;

    private bool $utf = false;

    /**
     * Whether Unicode says what a type or a POSIX class matches, and not the
     * tables of a locale.
     */
    private bool $readsProperties = false;

    /**
     * Whether "\w" and "\W" may be read otherwise out of a class than in it:
     * where the tables of a locale say what they match under UTF, "[\w]"
     * takes a character they hold from U+0080 to U+00FF, and PCRE2 looks for
     * none of them where a match may open with "\w" alone. Nor does it look
     * for one where a match may open with "[\W]" and the tables call every
     * byte from 0xC0 to 0xFF a letter, as those of ru_RU.KOI8-R do, but it
     * does with "\W" alone. The other types are read alike, under every
     * locale of macOS, in a pattern RewriteHazards::mayMoveUnderALocale()
     * lets be rewritten.
     */
    private bool $readsWordsApart = false;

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
     * Whether an ASCII letter takes its other case from the tables of the
     * locale where it stands alone, and from Unicode in a class of several
     * members: under "i" and UTF, for a target that is not C.
     */
    private bool $readsLettersAlone = false;

    /**
     * Whether a letter past ASCII is read otherwise alone than in a class of
     * several members: under "i" without UTF, where PCRE2 compares it by its
     * small letter with no JIT, and has the class hold its other case. The
     * final sigma of a Greek locale finds its capital in the class alone.
     */
    private bool $readsBytesAlone = false;

    /**
     * Whether the running PCRE2, which the sets are asked of, reads the
     * tables of Unicode the target's does.
     */
    private bool $readsTheTablesOfTheTarget = false;

    /**
     * The members that go from each class of several read so far, by its
     * members as they are written: a class written again is not read again.
     *
     * @var array<string, list<int>>
     */
    private array $coveredIn = [];

    /**
     * @param bool            $simplifies whether a class loses what says nothing in it
     * @param PcreTarget|null $target     what the pattern is read for; null leaves every class as written
     */
    public function __construct(
        private readonly RewriteState $state,
        private readonly bool $simplifies,
        private readonly ?PcreTarget $target = null,
    ) {}

    /**
     * Reads the modes of a pattern about to be rewritten.
     */
    public function start(RegexNode $node): void
    {
        $this->source = null;
        $this->sets = null;
        $this->together = null;
        $this->readsLettersAlone = false;
        $this->readsBytesAlone = false;
        $this->coveredIn = [];
        if (null === $this->target || null === $node->source) {
            return;
        }

        $this->source = $this->simplifies ? $node->source : null;
        $inForce = $this->state->charSets()->flagsAtTheStart($node->flags);
        $this->utf = str_contains($node->flags, 'u') || StartOptions::turnUtfOn($node->source);
        $this->readsProperties = str_contains($node->flags, 'u') || \in_array('UCP', StartOptions::items($node->source), true);
        $this->readsWordsApart = RewriteHazards::readsWordsByTheLocale($node, $this->state->inlineFlags);
        $this->caseless = str_contains($node->flags, 'i');
        $this->foldsPastAscii = CharacterTables::BUILT_IN !== $this->target->locale || \in_array('TURKISH_CASING', StartOptions::items($node->source), true)
            ? null
            : $this->utf && !str_contains($inForce, 'r');
        $this->readsLettersAlone = $this->utf && null === $this->foldsPastAscii && $this->mayBeCaseless();
        $this->readsBytesAlone = !$this->utf && $this->mayBeCaseless();
        // The set of a class is read from the tables of the running PCRE2,
        // which are the target's where both are one release.
        $this->readsTheTablesOfTheTarget = $this->target->pcreVersion === PcreTarget::runtime()->pcreVersion;
        $this->together = MisreadClasses::reader($node, $inForce, $this->state->inlineFlags, $this->target);
        $this->sets = $this->simplifies && !$this->state->inlineFlags ? $this->together : null;
    }

    /**
     * Whether a class of the members holds what each of them does, for the
     * target.
     *
     * @param array<int, NodeInterface> $members
     */
    public function areReadApart(array $members): bool
    {
        return $this->together?->areReadApart($members) ?? true;
    }

    /**
     * Whether the node is a letter, or a class of one, that may match
     * another case in a class of several members: an ASCII one under UTF,
     * any other without.
     */
    public function isReadAlone(NodeInterface $node): bool
    {
        if (!$this->readsLettersAlone && !$this->readsBytesAlone) {
            return false;
        }

        [$first, $last] = $this->characters($node instanceof CharClassNode ? $node->expression : $node) ?? [0, 0];

        return $first === $last && ($this->readsLettersAlone ? $first < 0x80 && Ascii::isAlpha(\chr($first)) : $first > 0x7F);
    }

    /**
     * Whether a class is not written with the branches beside it: one that
     * reads otherwise there, or one that holds a range that looks like a
     * slip, "[0-24]|3" being no "[0-4]".
     */
    public function staysAlone(NodeInterface $node): bool
    {
        return $this->isReadAlone($node) || ($node instanceof CharClassNode
            && SlippedRanges::areIn($node->expression instanceof AlternationNode ? array_values($node->expression->alternatives) : [$node->expression]));
    }

    /**
     * Whether the members of a class are one letter written again, "[ii]",
     * which matches fewer characters written once.
     *
     * @param array<NodeInterface> $members
     */
    public function holdOneLetterReadAlone(array $members): bool
    {
        if (!$this->readsLettersAlone || \count($members) < 2) {
            return false;
        }

        $letter = $this->characters(array_values($members)[0]);
        foreach ($members as $member) {
            if (!$this->isReadAlone($member) || $this->characters($member) !== $letter) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a class of all but one letter, written more than once, "[^sS]"
     * under "i", is one the target's JIT misreads written once, "[^s]".
     *
     * @param array<NodeInterface> $members
     */
    public function isMisreadWrittenOnce(CharClassNode $class, array $members): bool
    {
        if (!$class->isNegated || \count($members) < 2) {
            return false;
        }

        $letters = [];
        foreach ($members as $member) {
            if (!$this->isMisreadAlone($member)) {
                return false;
            }
            $letters[$this->codePoint($member) ?? 0] = true;
        }

        return 1 === \count($letters) || [] === array_diff_key($letters, [\ord('s') => true, \ord('S') => true]);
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
    public function withoutCovered(array $parts, bool $isNegated): array
    {
        if (null === $this->sets || \count($parts) < 2) {
            return $parts;
        }

        $parts = array_values($parts);
        $written = [];
        $others = [];
        foreach ($parts as $index => $part) {
            // Without UTF, a byte past ASCII written as itself is most often
            // one of a letter its author meant whole, "é" being two.
            if (!$this->utf && self::writesAByte($part)) {
                continue;
            }

            $characters = $this->characters($part);
            if (null === $characters) {
                $others[$index] = $part;
            } else {
                $written[$index] = $characters;
            }
        }

        // Characters and ranges alone are merged where the class is sorted.
        $comparesCases = $this->caseless && null !== $this->foldsPastAscii && \count($written) <= self::MAX_MEMBERS_COMPARED;
        if (([] === $others && !$comparesCases) || \count($others) > self::MAX_MEMBERS_COMPARED) {
            return $parts;
        }

        $spelling = ($isNegated ? '^' : '').implode("\0", array_map($this->state->written(...), $parts));
        $covered = $this->coveredIn[$spelling] ??= $this->covered($parts, $others, $written, $comparesCases, $isNegated);
        if ([] === $covered) {
            return $parts;
        }

        $this->state->changed(Rewriter::COVERED_MEMBER);

        return array_values(array_diff_key($parts, array_flip($covered)));
    }

    /**
     * The alternatives, those side by side that take one character each
     * written as a class where that is no longer: "(?:\+|-)" is "[+-]",
     * and "ab|\.|\d" is "ab|[.\d]". The engine tries a class once.
     *
     * @param array<NodeInterface> $alternatives
     *
     * @return array<NodeInterface>
     */
    public function joined(array $alternatives): array
    {
        if (null === $this->sets) {
            return $alternatives;
        }

        $joined = [];
        $run = [];
        foreach ([...array_values($alternatives), null] as $alternative) {
            if (null !== $alternative && $this->takesOneCharacter($alternative)) {
                $run[] = $alternative;

                continue;
            }

            array_push($joined, ...$this->asClass($run, \count($run) === \count($alternatives)));
            $run = [];
            if (null !== $alternative) {
                $joined[] = $alternative;
            }
        }

        return $joined;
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
            $member instanceof CharTypeNode => $this->typeAlone($node->isNegated ? self::otherType($member, $node) : $member),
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
     * The places of the members the others hold, none where one of them may be
     * what keeps the class read right.
     *
     * @param list<NodeInterface>         $parts
     * @param array<int, NodeInterface>   $others        those that are no character and no range
     * @param array<int, array{int, int}> $written       the characters and the ranges
     * @param bool                        $comparesCases whether those are compared with each other
     *
     * @return list<int>
     */
    private function covered(array $parts, array $others, array $written, bool $comparesCases, bool $isNegated): array
    {
        if (SlippedRanges::areIn($parts) || !$this->areReadApart($parts)) {
            return [];
        }

        // One whose set is not known stays, and says nothing of the others.
        $known = array_filter(array_map($this->reachOf(...), $others));
        $kept = self::withoutHeld($known, CharSet::empty());
        $held = self::held($kept);
        $covered = array_diff_key($known, $kept);
        // A character written beside "\w" may be there because the target
        // does not know it for a letter.
        if (!$this->readsTheTablesOfTheTarget) {
            $held = $held->intersect(CharSet::fromRanges(self::LONG_ASSIGNED));
        }

        $matched = [];
        foreach (array_filter(array_map(fn (array $characters): ?MemberReach => $this->reachOfWritten(...$characters), $written)) as $index => $reach) {
            if ($reach->possible->subtract($held)->isEmpty()) {
                $covered[$index] = $reach;
            } else {
                $matched[$index] = $reach;
            }
        }

        if ($comparesCases) {
            $covered += array_diff_key($matched, self::withoutHeld($matched, $held));
        }

        // Without UTF each member may hold no byte, and none holds more than
        // another: the first stays.
        $covered = array_keys($covered);
        if (\count($covered) === \count($parts)) {
            $covered = array_values(array_diff($covered, [0]));
        }

        $kept = array_values(array_diff_key($parts, array_flip($covered)));
        if (1 === \count($kept) && (($isNegated && $this->isMisreadAlone($kept[0])) || ($this->caseless && \in_array($this->characters($kept[0]), self::TURKISH, true)))) {
            return [];
        }

        return $this->areReadApart($kept) ? $covered : [];
    }

    /**
     * Whether the target's JIT misreads a class of all but the member, where
     * the class holds nothing else: a letter of three cases, "[^s]" under
     * "iu".
     */
    private function isMisreadAlone(NodeInterface $member): bool
    {
        if (!$this->utf || !$this->mayBeCaseless() || (null !== $this->target && $this->target->supports(PcreFeature::JitReadsAllButALetterOfThreeCases))) {
            return false;
        }

        $codePoint = $this->codePoint($member);

        return null !== $codePoint && 1 === LibraryPcre::match(self::MAY_HAVE_THREE_CASES, (string) mb_chr($codePoint, 'UTF-8'));
    }

    /**
     * One class of the alternatives, or the alternatives where it would
     * read otherwise or be longer. A class that is all the alternation
     * holds may leave a group around it.
     *
     * @param list<NodeInterface> $alternatives each takes one character
     *
     * @return list<NodeInterface>
     */
    private function asClass(array $alternatives, bool $isWhole): array
    {
        if (\count($alternatives) < 2) {
            return $alternatives;
        }

        $members = [];
        foreach ($alternatives as $alternative) {
            if (!$alternative instanceof CharClassNode) {
                $members[] = $alternative;
            } else {
                array_push($members, ...($alternative->expression instanceof AlternationNode ? array_values($alternative->expression->alternatives) : [$alternative->expression]));
            }
        }
        if (!$this->areReadApart($members)) {
            return $alternatives;
        }

        $first = $alternatives[0]->getStartPosition();
        $last = $alternatives[\count($alternatives) - 1]->getEndPosition();
        $class = new CharClassNode(new AlternationNode($members, $first, $last), false, $first, $last);
        $written = \strlen(implode('|', array_map($this->state->written(...), $alternatives)));
        if (!$isWhole && \strlen($this->state->written($class)) > $written) {
            return $alternatives;
        }

        return [$class];
    }

    /**
     * Whether the alternative takes one character, which a class of it and
     * others takes too: no byte of a longer one, and no letter "i" reads by
     * the tables of a locale, which a class of several reads by Unicode's.
     */
    private function takesOneCharacter(NodeInterface $node): bool
    {
        if ($node instanceof CharTypeNode) {
            return \in_array($node->value, ['d', 'D', 's', 'S', 'w', 'W', 'h', 'H', 'v', 'V'], true) && null !== $this->typeAlone($node);
        }

        if ($node instanceof CharClassNode) {
            return !$node->isNegated && !$this->staysAlone($node);
        }

        return null !== $this->characters($node) && ($this->utf || !self::writesAByte($node)) && !$this->isReadAlone($node);
    }

    /**
     * The type, or null where a class that holds it may take a character it
     * refuses out of one.
     */
    private function typeAlone(CharTypeNode $type): ?CharTypeNode
    {
        return $this->readsWordsApart && \in_array($type->value, ['w', 'W'], true) ? null : $type;
    }

    /**
     * Whether a character reads the same out of its class, whatever stands
     * around it.
     */
    private function readsAlikeAlone(LiteralNode|CharLiteralNode $member): bool
    {
        $written = substr($this->source ?? '', $member->startPosition, $member->endPosition - $member->startPosition);
        $character = $this->characters($member)[0] ?? null;
        // A backslash no one needs goes with the brackets.
        if (2 === \strlen($written) && '\\' === $written[0] && \ord($written[1]) === $character) {
            $written = $written[1];
        }

        // A letter alone takes its cases from the tables of the locale, and
        // one of several members from Unicode under "u".
        if (null === $character || (null === $this->foldsPastAscii && $this->mayBeCaseless())) {
            return false;
        }

        if (1 === LibraryPcre::match(self::CLOSED_ESCAPE, $written)) {
            return true;
        }

        if (1 === \strlen($written) ? !Ascii::isAlnum($written) && '_' !== $written : !$this->utf || 1 !== LibraryPcre::match('/\A[\p{L}\p{N}]\z/u', $written)) {
            return false;
        }

        // The class opens one byte before its member, unless it was made of
        // branches: nothing stands before the first of a pattern.
        $opensAt = max(0, $member->startPosition - 1);
        $source = $this->source ?? '';
        $from = $opensAt;
        while ($from > 0 && str_contains(self::CONSTRUCT_GOES_ON, $source[$from - 1] ?? '|')) {
            $from--;
        }
        $from = max(0, $from - self::CONSTRUCT_OPENS);

        return 1 !== LibraryPcre::match(self::OPEN_CONSTRUCT, substr($source, $from, $opensAt - $from));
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

    /**
     * Whether a byte past ASCII, or an end of a range, is written as itself.
     */
    private static function writesAByte(NodeInterface $part): bool
    {
        return $part instanceof RangeNode
            ? self::writesAByte($part->start) || self::writesAByte($part->end)
            : $part instanceof LiteralNode && $part->value >= "\x80";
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
     * What a type, a POSIX class or a property matches, null where it is not
     * known.
     */
    private function reachOf(NodeInterface $member): ?MemberReach
    {
        $set = $this->sets?->of($member, null);
        if (null === $set) {
            return null;
        }

        if ($member instanceof UnicodePropNode && !$this->readsTheTablesOfTheTarget && !PropertyNames::isOfGeneralCategories($member->prop)) {
            return MemberReach::asFarAs($set, CharSet::fromRanges(self::LONG_ASSIGNED), CharSet::universe($this->utf));
        }

        if ($this->readsProperties) {
            return $member instanceof PosixClassNode && 'ascii' === ltrim($member->class, '^') ? MemberReach::ofAscii($set) : MemberReach::exactly($set);
        }

        // "(*UTF)" alone reads the tables of a locale up to U+00FF, and
        // nothing past it.
        return $this->utf ? null : MemberReach::ofBytes($member, $set, $this->caseless);
    }

    /**
     * What a character or a range matches: under "i" one of ASCII, its
     * letters in both cases, and under UTF the Kelvin sign with "k" and the
     * long s with "s". Null past ASCII, or where the tables are not known.
     */
    private function reachOfWritten(int $first, int $last): ?MemberReach
    {
        if ($this->caseless && null === $this->foldsPastAscii) {
            return null;
        }

        if (!$this->utf) {
            return MemberReach::ofWritten($first, $last, $this->caseless);
        }

        if (!$this->caseless) {
            return MemberReach::exactly(CharSet::range($first, $last));
        }

        if ($last > 0x7F) {
            return null;
        }

        $set = MemberReach::inBothCases($first, $last);
        foreach ($this->foldsPastAscii ? ['k' => 0x212A, 's' => 0x17F] : [] as $letter => $character) {
            if ($set->contains(\ord($letter))) {
                $set = $set->union(CharSet::single($character));
            }
        }

        return MemberReach::exactly($set);
    }

    /**
     * The members less each one that the others and $held hold together, the
     * last written going first.
     *
     * @param array<int, MemberReach> $members
     *
     * @return array<int, MemberReach>
     */
    private static function withoutHeld(array $members, CharSet $held): array
    {
        // What those before each hold is added up once: a class of dozens of
        // properties holds thousands of ranges.
        $before = [];
        foreach ($members as $index => $member) {
            $before[$index] = $held;
            $held = $held->union($member->held);
        }

        $after = CharSet::empty();
        foreach (array_reverse($members, true) as $index => $member) {
            if ($member->possible->subtract($before[$index]->union($after))->isEmpty()) {
                unset($members[$index]);
            } else {
                $after = $after->union($member->held);
            }
        }

        return $members;
    }

    /**
     * What some members hold together, whatever the locale.
     *
     * @param array<int, MemberReach> $members
     */
    private static function held(array $members): CharSet
    {
        return array_reduce($members, static fn (CharSet $union, MemberReach $member): CharSet => $union->union($member->held), CharSet::empty());
    }

    /**
     * The type a class of all but one type stands for: "[^\s]" is "\S".
     */
    private static function otherType(CharTypeNode $member, CharClassNode $class): CharTypeNode
    {
        $lower = Ascii::lower($member->value);
        $value = $lower === $member->value ? Ascii::upper($member->value) : $lower;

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
