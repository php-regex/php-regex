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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * Builds the prioritized NFA of a pattern, Thompson style, from its AST.
 *
 * Alternatives are tried left to right, a greedy loop iterates before it
 * leaves and a lazy one the other way round. A lookaround is a search of its
 * own, marked where it stands; its constraint is not kept. A possessive
 * quantifier or an atomic group over one character set reads the longest run
 * and leaves only before a character outside it. So does each branch of an
 * atomic body whose branches each hold one such run, or one character, with
 * nothing but "\K" around it, and start with characters no other branch
 * starts with: "(?>a+\K|b)" is "(?>a+)\K|b". Any other atomic body is kept
 * as it is, with every way through it. "$", "\z" and "\Z" keep their
 * constraint on the end of the subject, "^", "\A" and "\G" theirs on its
 * start; "\b", "\B" and "^" under /m are not kept. A bounded repeat is
 * unrolled up to the cutoff and read as unbounded past it.
 *
 * Built with its lookarounds in place, the search reads a lookaround's body
 * where it stands, as a branch tried first that ends nowhere: what the body
 * reads each time the search passes it.
 *
 * Inline options hold where PCRE reads them: one set inside an alternative
 * also holds in the alternatives after it, up to the end of the group around
 * them. The caseless restriction r and the ASCII options are read per scope,
 * like the others, and the engine is asked for each set under the options in
 * force where its atom stands.
 *
 * The options a pattern opens with read nothing. Every set is asked of the
 * engine under "(*UCP)", whose case of a byte is the target's release's, and
 * the newline convention, which the dot and "\N" read. Under another locale's
 * tables, a set whose atom the engine's paths read apart is not known, and
 * under u a caseless letter of ASCII written alone, "i", "[i]" or "[^i]", has
 * the case those tables give it, as PCRE2 compares it, where a class of
 * several characters has Unicode's. Under
 * a convention other than LF an anchor that reads a newline, "$" but under D
 * alone, "\Z", and "^" and "$" under m, is outside the model. Under "(*CRLF)"
 * the dot and "\N" take a carriage return unless a line feed follows it: a
 * character and a look at the next one, no set, and outside the model in an
 * atomic group or a possessive repeat. "(*CASELESS_RESTRICT)" is
 * r. "(*UTF)" without u, under
 * which PHP hands the engine a subject it does not check, and caseless
 * matching under "(*TURKISH_CASING)" are outside the model. The other start
 * options change no match one attempt makes. Any other verb is outside the
 * model.
 *
 * @internal
 */
final class PnfaBuilder
{
    private const CASELESS = 1;

    private const DOT_ALL = 2;

    private const MULTILINE = 4;

    private const EXTENDED = 8;

    private const UNGREEDY = 16;

    private const RESTRICT = 32;

    private const ASCII_DIGIT = 64;

    private const ASCII_SPACE = 128;

    private const ASCII_WORD = 256;

    private const ASCII_POSIX = 512;

    private const ASCII_POSIX_DIGIT = 1024;

    /**
     * "xx": a class skips its unescaped spaces and tabs.
     */
    private const EXTENDED_MORE = 2048;

    /**
     * The ASCII options by the letter after "a": "(?aD)" for "\d", "(?aS)"
     * for "\s", "(?aW)" for "\w" and "\b", "(?aP)" for the POSIX classes,
     * the digit ones with them, "(?aT)" for the POSIX digit classes only.
     * "-aP" also takes the digit ones off.
     */
    private const ASCII_OPTIONS = [
        'D' => self::ASCII_DIGIT,
        'S' => self::ASCII_SPACE,
        'W' => self::ASCII_WORD,
        'P' => self::ASCII_POSIX | self::ASCII_POSIX_DIGIT,
        'T' => self::ASCII_POSIX_DIGIT,
    ];

    /**
     * What a lone "a" sets and "-a" takes off: every ASCII option.
     */
    private const ASCII_ALL = self::ASCII_DIGIT | self::ASCII_SPACE | self::ASCII_WORD | self::ASCII_POSIX | self::ASCII_POSIX_DIGIT;

    private const OUT_OF_MODEL_TYPES = ['R', 'X', 'C'];

    /**
     * The longest block of atoms looked for as written-out copies.
     */
    private const MAX_COPIED_BLOCK = 4;

    /**
     * What a class query costs in steps: a scan of every code point under
     * /u, of 256 bytes without it.
     */
    private const UNICODE_SCAN_STEPS = 12_000;

    private const BYTE_SCAN_STEPS = 16;

    /**
     * @var list<Pnfa>
     */
    private array $searches = [];

    /**
     * @var list<string>
     */
    private array $abstractions = [];

    private int $loops = 0;

    /**
     * Whether the next loop built stands for a bounded repeat.
     */
    private bool $abstractedLoop = false;

    /**
     * @var array<int, bool> whether a node holds an unbounded repeat, by object id
     */
    private array $unbounded = [];

    /**
     * Where the node being built starts in the pattern.
     */
    private int $offset = 0;

    /**
     * @var array<int, string> the bounded repeats read as unbounded because
     *                         their copies read the same input in two ways, by offset
     */
    private array $ambiguousRepeats = [];

    /**
     * How deep the build is inside atomic bodies kept with every way
     * through them.
     */
    private int $approximating = 0;

    /**
     * @var array<int, string> the atomic bodies kept as written, by offset
     */
    private array $atomicAbstractions = [];

    /**
     * @var array<int, CharSet> the alternations read as one character of the
     *                          union of their branches, by node
     */
    private array $unions = [];

    private ?CharSet $wordSet = null;

    /**
     * The set an atom PCRE refused on its own is read as: every character.
     */
    private ?CharSet $anyCharacter = null;

    /**
     * @var array<string, true> the atoms already charged to the budget
     */
    private array $queried = [];

    /**
     * @var array<int, CharSet>
     */
    private array $singles = [];

    /**
     * The largest bound of a repeat read as unbounded past the cutoff.
     */
    private ?int $widestBound = null;

    /**
     * @var array<int, true> the atomic groups and possessive repeats of a
     *                       group a repeat of one character may stand right
     *                       before, by object id (exposures())
     */
    private array $possessedBefore = [];

    /**
     * @var array<int, QuantifierNode> the repeats of one character PCRE2
     *                                 makes possessive before a group it may
     *                                 skip, read as possessive runs, by
     *                                 object id (markMadePossessive())
     */
    private array $possessedRepeats = [];

    /**
     * @var array<int, array{NodeInterface, int}> what PCRE2 reads past each
     *                                            repeat, and the options in
     *                                            force there, by object id
     *                                            (markMadePossessive())
     */
    private array $followers = [];

    /**
     * Whether PCRE2 compares every repeat of the pattern within its limit
     * (comparesEveryRepeat()), once asked.
     */
    private ?bool $comparedWhole = null;

    /**
     * Whether PCRE2 makes a repeat possessive by what follows it: not under
     * "(*NO_AUTO_POSSESS)".
     */
    private readonly bool $autoPossesses;

    private readonly bool $unicode;

    private readonly bool $dollarEndOnly;

    private readonly string $source;

    /**
     * The options the pattern opens with that change what an atom matches,
     * every set read under them: its newline convention but LF, which the
     * dot and "\N" read, and "(*UCP)"; empty for most patterns. No probe is
     * ever written under "(*UTF)" without u, which would read bytes that are
     * not UTF-8: such a pattern is outside the model.
     */
    private readonly string $startOptions;

    /**
     * The newline convention the pattern opens with, "(*CR)" say; empty for
     * LF, the one the model reads.
     */
    private readonly string $newline;

    /**
     * The length of the run of options the pattern opens with.
     */
    private readonly int $startEnd;

    private readonly bool $caselessRestrict;

    /**
     * Whether every attempt refuses an empty match, "(*NOTEMPTY)": "\K" is
     * then written as a state in the pattern's own search, since a match it
     * leaves empty is refused. In a lookaround it sets the start where the
     * lookaround stands, and the lookaround holds: it reads nothing there.
     */
    private readonly bool $refusesEmpty;

    /**
     * Why the options the pattern opens with keep it outside the model;
     * null when they do not.
     */
    private readonly ?string $startLimit;

    /**
     * The locale whose character tables the sets without /u are read
     * under, the target's; the one PHP compiles under when null.
     */
    private readonly ?string $locale;

    /**
     * Whether the bytes are read under another locale's tables than
     * PCRE2's own: without u, under a locale other than "C".
     */
    private readonly bool $localeTables;

    /**
     * The letters of ASCII a caseless letter written alone under u matches
     * alone, as keys: those the tables of the target's locale give no case
     * of their own (see CharacterTables::lettersOfOneCase()). None without
     * u, where every set is read under those tables, nor under C.
     *
     * @var array<int, true>
     */
    private readonly array $lettersOfOneCase;

    /**
     * @param PcreTarget|null $target  the PHP, PCRE2 and locale the sets are
     *                                 read for, each property spelled as the
     *                                 running engine reads it; the running
     *                                 engine's reading when null
     * @param bool            $inPlace whether the lookarounds are read in place, in the
     *                                 pattern's own search, instead of as searches of
     *                                 their own
     * @param bool            $written whether a bounded repeat within the cutoff is built as
     *                                 its copies even when they read the same input in two
     *                                 ways, instead of as an unbounded loop: what the engine
     *                                 reads, for the count of the paths it tries at once
     */
    public function __construct(
        private readonly RegexNode $regex,
        private readonly Budget $budget,
        private readonly int $boundedRepeatCutoff,
        private readonly ?PcreTarget $target = null,
        private readonly bool $inPlace = false,
        private readonly bool $written = false,
    ) {
        $this->locale = $target?->locale;
        $this->unicode = str_contains($regex->flags, 'u');
        $locale = $this->locale ?? CharacterTables::current();
        $this->localeTables = !$this->unicode && CharacterTables::BUILT_IN !== $locale;
        $this->lettersOfOneCase = $this->unicode && CharacterTables::BUILT_IN !== $locale ? CharacterTables::forLocale($locale)->lettersOfOneCase() : [];
        $this->dollarEndOnly = str_contains($regex->flags, 'D');
        $this->source = $regex->source ?? '';
        // Most patterns open with no option: nothing is read for them.
        $options = str_starts_with($this->source, '(*') ? StartOptions::items($this->source) : [];
        $this->startEnd = [] === $options ? 0 : \strlen(StartOptions::of($this->source));
        $newline = [] === $options ? 'LF' : StartOptions::newline($this->source);
        $this->newline = 'LF' === $newline ? '' : '(*'.$newline.')';
        $this->startOptions = $this->newline.(\in_array('UCP', $options, true) ? '(*UCP)' : '');
        $this->caselessRestrict = \in_array('CASELESS_RESTRICT', $options, true);
        $this->refusesEmpty = \in_array('NOTEMPTY', $options, true);
        $this->autoPossesses = !\in_array('NO_AUTO_POSSESS', $options, true);
        // "(*TURKISH_CASING)" folds "i" with U+0130 and "I" with U+0131.
        $this->startLimit = match (true) {
            !$this->unicode && (\in_array('UTF', $options, true) || \in_array('UTF8', $options, true)) => '(*UTF) without u',
            \in_array('TURKISH_CASING', $options, true) && (str_contains($regex->flags, 'i') || self::setsCaseless($regex->pattern)) => 'Caseless matching under (*TURKISH_CASING)',
            default => null,
        };
        $this->collectAbstractions($regex->pattern);
    }

    /**
     * The search of the pattern first, then one per lookaround.
     *
     * @throws ModelLimitException
     *
     * @return list<Pnfa>
     */
    public function build(): array
    {
        if (null !== $this->startLimit) {
            throw ModelLimitException::outOfModel($this->startLimit);
        }

        // "(*CASELESS_RESTRICT)" is a pattern-wide r: "(?-r)" takes it off.
        $flags = $this->caselessRestrict ? self::RESTRICT : 0;
        foreach ([['i', self::CASELESS], ['s', self::DOT_ALL], ['m', self::MULTILINE], ['x', self::EXTENDED], ['U', self::UNGREEDY], ['r', self::RESTRICT]] as [$letter, $bit]) {
            if (str_contains($this->regex->flags, $letter)) {
                $flags |= $bit;
            }
        }

        // Read before any state, under the options in force where each
        // repeat stands: which repeats PCRE2 makes possessive decides which
        // groups are kept whole. Only an atomic group or a possessive repeat
        // is a group PCRE2 may skip as if it could not.
        $possessive = self::holdsPossessive($this->regex->pattern);
        if ($this->autoPossesses && $possessive) {
            $this->markMadePossessive($this->regex->pattern, $flags);
        }

        $this->exposures($this->regex->pattern, false);

        $main = new Pnfa($this->unicode, $this->budget, $this->regex->pattern);
        foreach ($this->possessedRepeats as $repeat) {
            $main->madePossessive[$repeat->node->getStartPosition()] = $repeat->getEndPosition();
        }

        $this->searches[] = $main;
        $main->start = $this->node($this->regex->pattern, $main->final, $flags, $main, 0);

        // A lookaround reads the character before its mark: every search
        // keeps the context any of them looks at.
        $wordSet = null;
        $lineStart = false;
        foreach ($this->searches as $search) {
            $wordSet ??= $search->wordSet;
            $lineStart = $lineStart || $search->hasLineStart;
        }

        foreach ($this->searches as $search) {
            $search->wordSet ??= $wordSet;
            $search->hasLineStart = $search->hasLineStart || $lineStart;
            $search->holdsPossessive = $possessive;
        }

        return $this->searches;
    }

    /**
     * The bounded repeats read as unbounded, in the order met.
     *
     * @return list<string>
     */
    public function abstractions(): array
    {
        return [...$this->abstractions, ...array_values($this->ambiguousRepeats), ...array_values($this->atomicAbstractions)];
    }

    /**
     * The largest bound of a repeat read as unbounded because it is past
     * the cutoff; null when there is none.
     */
    public function widestBound(): ?int
    {
        return $this->widestBound;
    }

    /**
     * Whether a bounded repeat was read as unbounded for the two ways its
     * copies read the same input.
     */
    public function hasAmbiguousRepeats(): bool
    {
        return [] !== $this->ambiguousRepeats;
    }

    /**
     * Whether a set was read as any character: no safe verdict then.
     */
    public function hasApproximatedSets(): bool
    {
        return null !== $this->anyCharacter;
    }

    /**
     * Marks the atomic groups and possessive repeats of a group a repeat of
     * one character may stand right before; whether such a repeat may stand
     * right before what follows the node. PCRE2 makes the repeat possessive
     * when what comes next cannot start with its character, and passes over
     * what may read nothing, out of a group and into each alternative of
     * one, not out of a group repeated more than once, nor into a
     * lookaround. Into an atomic group, or a bounded possessive repeat of a
     * group, it may read a part that matches nothing as if the group could
     * not be skipped: "\n*" before "(?:y)?+" then never gives a newline
     * back (keptWhole()).
     */
    private function exposures(NodeInterface $node, bool $open): bool
    {
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $open = $this->exposures($child, $open);
            }

            return $open;
        }

        if ($node instanceof AlternationNode) {
            $after = false;
            foreach ($node->alternatives as $alternative) {
                $after = $this->exposures($alternative, $open) || $after;
            }

            return $after;
        }

        if ($node instanceof QuantifierNode) {
            $skipped = $open && 0 === ($node->bounds->min ?? 0);
            // A repeat read as PCRE2 makes it possessive exposes nothing.
            if (!$node->node instanceof GroupNode && !$node->node instanceof SequenceNode && !$node->node instanceof AlternationNode) {
                return (QuantifierType::Possessive !== $node->type && !isset($this->possessedRepeats[spl_object_id($node)])) || $skipped;
            }

            if ($open && QuantifierType::Possessive === $node->type) {
                $this->possessedBefore[spl_object_id($node)] = true;
            }

            $inside = $this->exposures($node->node, $open);
            $max = $node->bounds->max ?? null;

            return (null !== $max && $max <= 1 && $inside) || $skipped;
        }

        if ($node instanceof GroupNode) {
            if (\in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)) {
                $this->exposures($node->child, false);

                return false;
            }

            if ($open && GroupType::Atomic === $node->type) {
                $this->possessedBefore[spl_object_id($node)] = true;
            }

            return $this->exposures($node->child, $open);
        }

        foreach ($node->getChildren() as $child) {
            $this->exposures($child, $open);
        }

        return !self::isCharacter($node) && $open;
    }

    /**
     * Whether the node reads one character, every time.
     */
    private static function isCharacter(NodeInterface $node): bool
    {
        return $node instanceof CharLiteralNode || $node instanceof ControlCharNode || $node instanceof CharClassNode
            || $node instanceof CharTypeNode || $node instanceof DotNode || $node instanceof UnicodePropNode
            || $node instanceof ExtendedCharClassNode || ($node instanceof LiteralNode && '' !== $node->value);
    }

    /**
     * Whether PCRE2 may make a repeat of one character before the atomic
     * group or possessive repeat possessive as if the body could not be
     * skipped (exposures()): a body that may match nothing, other than one
     * repeat of one character, which it reads as it is.
     */
    private function keptWhole(NodeInterface $group, NodeInterface $body): bool
    {
        if (!isset($this->possessedBefore[spl_object_id($group)]) || !self::nullable($body)) {
            return false;
        }

        $body = $this->unwrap($body);

        return !$body instanceof QuantifierNode || !self::isCharacter($body->node);
    }

    /**
     * Marks the repeats of one character PCRE2 surely makes possessive
     * before a group it may skip, as if the group could not be skipped: a
     * greedy repeat the group follows, right after it, after the end of the
     * groups the repeat ends, or after repeats allowed no round of
     * characters it cannot read, all of which PCRE2 reads past, where each
     * way into the group starts with a character the repeat cannot read.
     * Each pair of characters compared holds one written alone. The group
     * is an atomic group around a repeat of a group allowed no round, or
     * around alternatives one of which, but the last, is empty, or a
     * bounded possessive repeat of a group allowed no round: "a*" of
     * "/a*(?:b)?+a/" never gives an "a" back, and the pattern matches
     * nowhere in a run of "a" and a "!". Any other repeat such a group may
     * stand after is read as written, and the group with every way through
     * it (keptWhole()).
     *
     * @param array{NodeInterface, int}|null $after what PCRE2 reads past the end of the node, and the
     *                                              options in force there
     *
     * @throws ModelLimitException
     */
    private function markMadePossessive(NodeInterface $node, int $flags, ?array $after = null): void
    {
        if ($node instanceof SequenceNode) {
            $states = [];
            foreach ($node->children as $index => $child) {
                $states[$index] = $flags;
                $flags = $this->flagsAfter($child, $flags);
            }

            // Read from the end, so that what follows each repeat is known
            // when it is met. A comment compiles to nothing.
            for ($index = \count($node->children) - 1; $index >= 0; $index--) {
                $child = $node->children[$index];
                $this->markMadePossessive($child, $states[$index], $after);
                if (!$child instanceof CommentNode) {
                    $after = [$child, $states[$index]];
                }
            }

            return;
        }

        if ($node instanceof AlternationNode) {
            // The end of an alternative leads to the end of the group.
            foreach ($node->alternatives as $alternative) {
                $this->markMadePossessive($alternative, $flags, $after);
                $flags = $this->flagsAfter($alternative, $flags);
            }

            return;
        }

        if ($node instanceof QuantifierNode) {
            if (null !== $after) {
                $this->followers[spl_object_id($node)] = $after;
                if ($this->possessesBefore($node, $flags, $after)) {
                    $this->possessedRepeats[spl_object_id($node)] = $node;
                }
            }

            $this->markMadePossessive($node->node, $flags);

            return;
        }

        if ($node instanceof GroupNode) {
            // PCRE2 reads past the end of a group it does not repeat. A
            // pattern that calls a group, where it reads no further than the
            // end of a capturing one, is out of the model (node()).
            $passes = match ($node->type) {
                GroupType::NonCapturing, GroupType::BranchReset, GroupType::InlineFlags, GroupType::Capturing, GroupType::Named => true,
                default => false,
            };
            $inner = GroupType::InlineFlags === $node->type ? $this->applyOptions($flags, $node->flags ?? '') : $flags;
            $this->markMadePossessive($node->child, $inner, $passes ? $after : null);

            return;
        }

        foreach ($node->getChildren() as $child) {
            $this->markMadePossessive($child, $flags);
        }
    }

    /**
     * Whether PCRE2 surely makes the repeat possessive before what follows
     * it (markMadePossessive()).
     *
     * @param array{NodeInterface, int} $after
     *
     * @throws ModelLimitException
     */
    private function possessesBefore(QuantifierNode $repeat, int $flags, array $after): bool
    {
        if (QuantifierType::Greedy !== $repeat->type || $this->isLazy($repeat, $flags) || !$this->isComparedCharacter($repeat->node)) {
            return false;
        }

        // The characters the repeat reads, only once something follows it
        // that they are compared with.
        $read = null;
        $written = $this->isWrittenCharacter($repeat->node);
        [$next, $nextFlags] = $after;
        while (null === ($firsts = $this->skippableFirsts($next, $nextFlags))) {
            // A repeat allowed no round of a character the repeat cannot
            // read is passed over.
            if (!$next instanceof QuantifierNode || 0 !== ($next->bounds->min ?? 1) || !$this->isComparedCharacter($next->node)) {
                return false;
            }

            $read ??= $this->comparedSet($repeat->node, $flags);
            if (!$this->readsApart($read, $written, $next->node, $nextFlags)) {
                return false;
            }

            $after = $this->followers[spl_object_id($next)] ?? null;
            if (null === $after) {
                return false;
            }

            [$next, $nextFlags] = $after;
        }

        if (!($this->comparedWhole ??= self::comparesEveryRepeat($this->regex->pattern))) {
            return false;
        }

        $read ??= $this->comparedSet($repeat->node, $flags);
        foreach ($firsts as [$first, $firstFlags]) {
            if (!$this->readsApart($read, $written, $first, $firstFlags)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether PCRE2 compares the item as reading none of the characters the
     * repeat reads: one of the two is a character written alone.
     *
     * @throws ModelLimitException
     */
    private function readsApart(CharSet $read, bool $written, NodeInterface $item, int $flags): bool
    {
        return ($written || $item instanceof LiteralNode || $this->isWrittenCharacter($item))
            && $read->intersect($this->comparedSet($item, $flags))->isEmpty();
    }

    /**
     * What each way into the group reads first, and the options in force
     * there, where it is a group PCRE2 may skip as if it could not
     * (markMadePossessive()); null for any other node, or where a way into
     * it may read nothing first.
     *
     * @return list<array{NodeInterface, int}>|null
     */
    private function skippableFirsts(NodeInterface $group, int $flags): ?array
    {
        if ($group instanceof QuantifierNode) {
            $bounds = $group->bounds;

            return QuantifierType::Possessive === $group->type && 0 === ($bounds->min ?? 1) && 0 < ($bounds->max ?? 0)
                ? $this->groupFirsts($group->node, $flags, true)
                : null;
        }

        if (!$group instanceof GroupNode || GroupType::Atomic !== $group->type) {
            return null;
        }

        // A repeat of a group written out as its copies, one at least,
        // possessive or not, or repeated without bound, whose end PCRE2 does
        // not read past. Allowed no round, the group compiles to nothing, and
        // a repeat before the atomic group is left as written.
        $body = $group->child;
        if ($body instanceof QuantifierNode) {
            $bounds = $body->bounds;
            $copies = null !== ($bounds->max ?? null);

            return 0 === ($bounds->min ?? 1) && ($copies ? 0 < ($bounds->max ?? 0) : QuantifierType::Possessive !== $body->type)
                ? $this->groupFirsts($body->node, $flags, $copies)
                : null;
        }

        // Alternatives one of which, but the last, is empty.
        if (!$body instanceof AlternationNode) {
            return null;
        }

        foreach (\array_slice($body->alternatives, 0, -1) as $alternative) {
            if ($alternative instanceof LiteralNode && '' === $alternative->value) {
                return $this->firsts($body, $flags, true);
            }
        }

        return null;
    }

    /**
     * What each way into a group reads first (firsts()).
     *
     * @return list<array{NodeInterface, int}>|null
     */
    private function groupFirsts(NodeInterface $node, int $flags, bool $emptyBeforeLast): ?array
    {
        if (!$node instanceof GroupNode) {
            return null;
        }

        return match ($node->type) {
            GroupType::NonCapturing, GroupType::BranchReset, GroupType::Capturing, GroupType::Named => $this->firsts($node->child, $flags, $emptyBeforeLast),
            GroupType::InlineFlags => $this->firsts($node->child, $this->applyOptions($flags, $node->flags ?? ''), $emptyBeforeLast),
            default => null,
        };
    }

    /**
     * The items the ways into the node read first, each with the options in
     * force there: one character, or a repeat of one taken once at least;
     * null where a way reads anything else first, or nothing. Where allowed,
     * an empty alternative before the last is passed over: it leads to the
     * end of its group, and from there of every group around it that it
     * ends, up to the group PCRE2 may skip.
     *
     * @return list<array{NodeInterface, int}>|null
     */
    private function firsts(NodeInterface $node, int $flags, bool $emptyBeforeLast = false): ?array
    {
        if ($node instanceof AlternationNode) {
            $firsts = [];
            $last = \count($node->alternatives) - 1;
            foreach ($node->alternatives as $index => $alternative) {
                $empty = $alternative instanceof LiteralNode && '' === $alternative->value;
                $first = $emptyBeforeLast && $index < $last && $empty ? [] : $this->firsts($alternative, $flags, $emptyBeforeLast);
                if (null === $first) {
                    return null;
                }

                // Appended in place: a copy of the list so far at each
                // alternative grows with the square of their number.
                array_push($firsts, ...$first);
                $flags = $this->flagsAfter($alternative, $flags);
            }

            return $firsts;
        }

        if ($node instanceof SequenceNode) {
            $children = array_values(array_filter($node->children, static fn (NodeInterface $child): bool => !$child instanceof CommentNode));
            $last = \count($children) - 1;
            foreach ($children as $index => $child) {
                // An option setting compiles to nothing.
                if ($child instanceof GroupNode && GroupType::InlineFlags === $child->type && $this->isBareOptionSetting($child)) {
                    $flags = $this->flagsAfter($child, $flags);

                    continue;
                }

                return $this->firsts($child, $flags, $emptyBeforeLast && $index === $last);
            }

            return null;
        }

        if ($node instanceof GroupNode) {
            return $this->groupFirsts($node, $flags, $emptyBeforeLast);
        }

        if ($node instanceof QuantifierNode && 0 < ($node->bounds->min ?? 0)) {
            $node = $node->node;
        }

        return ($node instanceof LiteralNode && '' !== $node->value) || $this->isComparedCharacter($node) ? [[$node, $flags]] : null;
    }

    /**
     * Whether PCRE2 compares the node as one character beside a repeat: a
     * character, a class, or a type of character but "\R", "\X", "\C" and
     * "\N".
     */
    private function isComparedCharacter(NodeInterface $node): bool
    {
        return $this->isWrittenCharacter($node) || $node instanceof CharClassNode
            || ($node instanceof CharTypeNode && \in_array($node->value, ['d', 'D', 's', 'S', 'w', 'W', 'h', 'H', 'v', 'V'], true));
    }

    /**
     * Whether the node is one character written alone.
     */
    private function isWrittenCharacter(NodeInterface $node): bool
    {
        return $node instanceof CharLiteralNode || $node instanceof ControlCharNode
            || ($node instanceof LiteralNode && 1 === \count(Utf8::decode($node->value, $this->unicode) ?? []));
    }

    /**
     * The characters PCRE2 compares the node as: those of its first
     * character for a literal.
     *
     * @throws ModelLimitException
     */
    private function comparedSet(NodeInterface $node, int $flags): CharSet
    {
        $codePoint = match (true) {
            $node instanceof CharLiteralNode, $node instanceof ControlCharNode => $node->codePoint,
            $node instanceof LiteralNode => Utf8::decode($node->value, $this->unicode)[0] ?? null,
            default => null,
        };

        return null === $codePoint ? $this->charSet($node, $flags) : $this->characterSet($codePoint, $flags);
    }

    /**
     * Whether PCRE2 compares every repeat of the pattern with what follows
     * it: past 999 comparisons for the whole pattern it makes no repeat
     * possessive. Each repeat of one item but a possessive one is compared
     * once, and once more at each group it may skip and each alternative
     * but the last on its way. Counted from above: the repeats, times two
     * to the number of such places in the pattern, each as often as the
     * repeats around it write it out.
     */
    private static function comparesEveryRepeat(NodeInterface $pattern): bool
    {
        [$repeats, $branches] = self::comparisons($pattern, 1.0);

        return $repeats * 2 ** $branches <= 999;
    }

    /**
     * @param float $copies how often the repeats around the node write it out
     *
     * @return array{float, float} the repeats of one item, and the places a comparison may branch at
     */
    private static function comparisons(NodeInterface $node, float $copies): array
    {
        $repeats = 0.0;
        $branches = 0.0;
        if ($node instanceof AlternationNode) {
            $branches = $copies * (\count($node->alternatives) - 1);
        }

        if ($node instanceof QuantifierNode && null !== $node->bounds) {
            [$min, $max] = [$node->bounds->min, $node->bounds->max];
            if (!$node->node instanceof GroupNode && !$node->node instanceof SequenceNode && !$node->node instanceof AlternationNode) {
                $repeats = QuantifierType::Possessive === $node->type ? 0.0 : $copies;
            } else {
                // The copies PCRE2 writes out, and the optional ones.
                $branches = $copies * (null === $max ? (0 === $min ? 1 : 0) : $max - $min);
                $copies *= max(1, $max ?? $min);
            }
        }

        foreach ($node->getChildren() as $child) {
            [$childRepeats, $childBranches] = self::comparisons($child, $copies);
            $repeats += $childRepeats;
            $branches += $childBranches;
        }

        return [$repeats, $branches];
    }

    /**
     * Whether the node holds an atomic group or a possessive repeat.
     */
    private static function holdsPossessive(NodeInterface $node): bool
    {
        if (($node instanceof GroupNode && GroupType::Atomic === $node->type) || ($node instanceof QuantifierNode && QuantifierType::Possessive === $node->type)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsPossessive($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an option setting may turn i on somewhere in the node.
     */
    private static function setsCaseless(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && GroupType::InlineFlags === $node->type && str_contains((string) $node->flags, 'i')) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::setsCaseless($child)) {
                return true;
            }
        }

        return false;
    }

    private function node(NodeInterface $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $this->offset = $node->getStartPosition();

        return match (true) {
            $node instanceof SequenceNode => $this->sequence($node, $next, $flags, $pnfa, $search),
            $node instanceof AlternationNode && isset($this->unions[spl_object_id($node)]) => $this->char($pnfa, $this->unions[spl_object_id($node)], $next),
            $node instanceof AlternationNode => $this->alternation($node, $next, $flags, $pnfa, $search),
            $node instanceof GroupNode => $this->group($node, $next, $flags, $pnfa, $search),
            $node instanceof QuantifierNode => $this->quantifier($node, $next, $flags, $pnfa, $search),
            $node instanceof LiteralNode => $this->literal($node, $next, $flags, $pnfa),
            $node instanceof AnchorNode, $node instanceof AssertionNode => $this->anchor($node, $next, $flags, $pnfa),
            $this->refusesEmpty && 0 === $search && $node instanceof KeepNode => $pnfa->keep($next),
            $node instanceof KeepNode, $node instanceof CommentNode => $next,
            // An option the pattern opens with, which reads nothing: no other
            // node ends inside their run.
            0 !== $this->startEnd && $node->getEndPosition() <= $this->startEnd => $next,
            $this->readsLineCharacter($node, $flags) => $this->lineCharacter($pnfa, $next),
            default => $this->char($pnfa, $this->charSet($node, $flags), $next),
        };
    }

    private function sequence(SequenceNode $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $states = [];
        foreach ($node->children as $index => $child) {
            $states[$index] = $flags;
            $flags = $this->flagsAfter($child, $flags);
        }

        [$children, $states] = $this->normalized($node->children, $states);
        for ($index = \count($children) - 1; $index >= 0; $index--) {
            $next = $this->node($children[$index], $next, $states[$index], $pnfa, $search);
        }

        return $next;
    }

    /**
     * Consecutive copies of the same atoms, written out, read as one bounded
     * repeat of them, "X{k}": the rules for bounded repeats then apply.
     *
     * @param list<NodeInterface> $children
     * @param array<int>          $states   the options in force before each child
     *
     * @return array{list<NodeInterface>, list<int>}
     */
    private function normalized(array $children, array $states): array
    {
        $texts = [];
        foreach ($children as $index => $child) {
            // Copies of an unbounded loop are exact in the model already.
            // A repeat PCRE2 makes possessive is no copy of the ones before.
            $texts[$index] = self::isZeroWidth($child) || $this->repeatsUnboundedly($child) || isset($this->possessedRepeats[spl_object_id($child)]) ? null : $states[$index].':'.$this->text($child);
        }

        $count = \count($children);
        $result = [];
        $resultStates = [];
        for ($index = 0; $index < $count;) {
            $best = [1, 1];
            for ($length = 1; $length <= self::MAX_COPIED_BLOCK && $index + 2 * $length <= $count; $length++) {
                $copies = 1;
                while ($index + ($copies + 1) * $length <= $count && $this->sameBlock($texts, $index, $index + $copies * $length, $length)) {
                    $copies++;
                }

                if ($copies > 1 && $copies * $length > $best[0] * $best[1]) {
                    $best = [$length, $copies];
                }
            }

            [$length, $copies] = $best;
            if ($copies < 2) {
                $result[] = $children[$index];
                $resultStates[] = $states[$index];
                $index++;

                continue;
            }

            $block = \array_slice($children, $index, $length);
            $first = $block[0];
            $last = $children[$index + $copies * $length - 1];
            $body = 1 === $length ? $first : new SequenceNode($block, $first->getStartPosition(), $block[$length - 1]->getEndPosition());
            $result[] = new QuantifierNode($body, '{'.$copies.'}', QuantifierType::Greedy, $first->getStartPosition(), $last->getEndPosition());
            $resultStates[] = $states[$index];
            $index += $copies * $length;
        }

        return [$result, $resultStates];
    }

    /**
     * @param array<int, string|null> $texts
     */
    private function sameBlock(array $texts, int $first, int $second, int $length): bool
    {
        for ($offset = 0; $offset < $length; $offset++) {
            if (null === $texts[$first + $offset] || $texts[$first + $offset] !== $texts[$second + $offset]) {
                return false;
            }
        }

        return true;
    }

    private function repeatsUnboundedly(NodeInterface $node): bool
    {
        return $this->unbounded[spl_object_id($node)] ??= self::holdsUnboundedRepeat($node);
    }

    private static function holdsUnboundedRepeat(NodeInterface $node): bool
    {
        if ($node instanceof QuantifierNode) {
            $bounds = $node->bounds;
            if (null === $bounds || null === $bounds->max) {
                return true;
            }
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsUnboundedRepeat($child)) {
                return true;
            }
        }

        return false;
    }

    private static function isZeroWidth(NodeInterface $node): bool
    {
        return $node instanceof AnchorNode || $node instanceof AssertionNode || $node instanceof KeepNode
            || $node instanceof CommentNode || $node instanceof PcreVerbNode || $node instanceof LimitMatchNode
            || ($node instanceof GroupNode && !\in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::Atomic, GroupType::BranchReset], true))
            || ($node instanceof LiteralNode && '' === $node->value);
    }

    private function alternation(AlternationNode $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        // An option set in one alternative holds in the ones after it.
        $states = [];
        foreach ($node->alternatives as $index => $alternative) {
            $states[$index] = $flags;
            $flags = $this->flagsAfter($alternative, $flags);
        }

        $targets = [];
        foreach ($node->alternatives as $index => $alternative) {
            $targets[] = $this->node($alternative, $next, $states[$index], $pnfa, $search);
        }

        return 1 === \count($targets) ? $targets[0] : $pnfa->epsilon($targets);
    }

    private function group(GroupNode $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        switch ($node->type) {
            case GroupType::Capturing:
            case GroupType::NonCapturing:
            case GroupType::Named:
            case GroupType::BranchReset:
                return $this->node($node->child, $next, $flags, $pnfa, $search);

            case GroupType::InlineFlags:
                if ($this->isBareOptionSetting($node)) {
                    return $next;
                }

                return $this->node($node->child, $next, $this->applyOptions($flags, $node->flags ?? ''), $pnfa, $search);

            case GroupType::LookaheadPositive:
            case GroupType::LookaheadNegative:
            case GroupType::LookbehindPositive:
            case GroupType::LookbehindNegative:
                // "(?*...)", "(*napla:...)" and their lookbehind forms backtrack
                // into their body: outside the model.
                if ('*' === $node->flags) {
                    throw ModelLimitException::outOfModel('A non-atomic lookaround');
                }

                if ($this->inPlace) {
                    return $this->readInPlace($node, $next, $flags, $pnfa, $search);
                }

                $index = \count($this->searches);
                $sub = new Pnfa(
                    $this->unicode,
                    $this->budget,
                    $node->child,
                    $search,
                    $index,
                    \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true),
                    \in_array($node->type, [GroupType::LookaheadNegative, GroupType::LookbehindNegative], true),
                );
                $this->searches[] = $sub;
                $sub->start = $this->node($node->child, $sub->final, $flags, $sub, $index);

                return $pnfa->mark($index, $next);

            case GroupType::Atomic:
                if ($this->keptWhole($node, $node->child)) {
                    return $this->approximated($node->getStartPosition(), $node->child, $next, $flags, $pnfa, $search);
                }

                // A run of one character set: the atomic group keeps its longest
                // run, or its shortest when the quantifier is lazy (under (?U)
                // too), exactly the minimum.
                $union = $this->unionOf($node->child, $flags);
                if (null !== $union) {
                    return $this->char($pnfa, $union, $next);
                }

                $child = $this->unwrap($node->child);
                // A first alternative allowed no round at all always matches:
                // the group commits to it, and never tries the others.
                if ($child instanceof AlternationNode) {
                    $first = $this->unwrap($child->alternatives[0]);
                    if ($first instanceof QuantifierNode && 0 === ($first->bounds->min ?? 1)) {
                        $child = $first;
                    }
                }

                if ($child instanceof QuantifierNode && null !== ($this->runSet($child->node, $flags) ?? $this->unionOf($child->node, $flags) ?? $this->nestedRun($child, $flags))) {
                    if (!$this->isLazy($child, $flags)) {
                        return $this->quantifier($child, $next, $flags, $pnfa, $search, true);
                    }

                    $bounds = $child->bounds;
                    for ($copy = 0; null !== $bounds && $copy < $bounds->min; $copy++) {
                        $next = $this->node($child->node, $next, $flags, $pnfa, $search);
                    }

                    if (null !== $bounds) {
                        return $next;
                    }
                }

                // Runs that start with characters of their own, "\K" around
                // them: each branch is an atomic group of its own.
                $branches = $this->atomicBranches($node->child, $flags);
                if (null !== $branches) {
                    return $this->atomicRuns($branches[0], $next, $flags, $pnfa, $search);
                }

                return $this->approximated($node->getStartPosition(), $node->child, $next, $flags, $pnfa, $search);

            default:
                throw ModelLimitException::outOfModel('A '.$node->type->value.' group');
        }
    }

    private function quantifier(QuantifierNode $node, int $next, int $flags, Pnfa $pnfa, int $search, bool $atomic = false): int
    {
        $bounds = $node->bounds;
        if (null === $bounds) {
            throw ModelLimitException::outOfModel('The quantifier '.$node->quantifier);
        }

        $min = $bounds->min;
        $max = $bounds->max;
        if (null !== $max && $max > 1) {
            // The copies of a bounded repeat each may match empty: PCRE tries
            // every way to share the input among them, outside the model.
            if (self::nullable($node->node)) {
                throw ModelLimitException::outOfModel('A bounded repeat of a body that can match empty');
            }

            // Copies that read the same input in two ways: the unbounded loop
            // carries that ambiguity, the unrolled copies hide it.
            if (($max <= $this->boundedRepeatCutoff || $max === $min) && !$this->written && $this->repeatsAmbiguously($node->node, $flags)) {
                $abstracted = true;
                $this->ambiguousRepeats[$node->getStartPosition()] ??= \sprintf(
                    '%s at offset %d analysed as {%d,} (its copies read the same input in two ways)',
                    $node->quantifier,
                    $node->getStartPosition(),
                    $min,
                );
                $max = null;
            }
        }

        // An exact count has no optional copy: its copies are one chain,
        // as many as the loop it would become unrolls, kept as written.
        if (null !== $max && $max > $this->boundedRepeatCutoff && $max !== $min) {
            $abstracted = true;
            $max = null;
        }

        // The loop a bounded repeat becomes is the model's, not the
        // pattern's: no proof rests on it alone.
        $this->abstractedLoop = $abstracted ?? false;

        if (0 === $max) {
            return $next;
        }

        $possessive = $atomic || QuantifierType::Possessive === $node->type || isset($this->possessedRepeats[spl_object_id($node)]);
        $greedy = $possessive || !$this->isLazy($node, $flags);
        // A bounded possessive repeat of a group a repeat of one character
        // may stand before is kept with every way through it (keptWhole()),
        // and so is a bounded repeat read as unbounded: as a possessive run
        // it would read on past the bound, where the engine stops and leaves
        // the rest to what follows.
        $exact = $possessive && !($abstracted ?? false) && !(null !== $bounds->max && $this->keptWhole($node, $node));

        // A possessive run of one character set leaves only before a
        // character outside the set: the one way PCRE reads it.
        $run = $exact ? $this->runSet($node->node, $flags) ?? $this->unionOf($node->node, $flags) : null;
        $body = $node->node;
        // So does a possessive repeat of a greedy run, "(?:a+)++": its first
        // way out reads the longest run, the one it commits to.
        $nested = $exact && null === $run ? $this->nestedRun($node, $flags) : null;
        if (null !== $nested) {
            [$run, $body, $min] = $nested;
        }

        $leave = $next;
        if (null !== $run) {
            $greedy = true;
            $leave = $pnfa->peek(CharSet::universe($this->unicode)->subtract($run), true, $next);
        }

        if ($possessive && null === $run) {
            // A possessive repeat is an atomic group around the repeat: a
            // body other than one run is kept with every way through it.
            $this->atomicAbstractions[$body->getStartPosition()] ??= self::atomicEntry($body->getStartPosition());
            $this->approximating++;
            $first = \count($pnfa->kinds);

            try {
                return $this->repeat($body, $min, $max, $next, $leave, $greedy, $flags, $pnfa, $search);
            } finally {
                $this->approximating--;
                self::keepWhole($pnfa, $first);
            }
        }

        return $this->repeat($body, $min, $max, $next, $leave, $greedy, $flags, $pnfa, $search);
    }

    private function repeat(NodeInterface $body, int $min, ?int $max, int $next, int $leave, bool $greedy, int $flags, Pnfa $pnfa, int $search): int
    {
        if (null === $max) {
            $entry = $this->loop($body, $next, $leave, 0 === $min, $greedy, $flags, $pnfa, $search);
            for ($copy = 1; $copy < $min; $copy++) {
                $entry = $this->node($body, $entry, $flags, $pnfa, $search);
            }

            return $entry;
        }

        // The optional copies nest: a later one is only tried when the one
        // before it matched.
        $entry = $next;
        for ($copy = $min; $copy < $max; $copy++) {
            $taken = $this->node($body, $entry, $flags, $pnfa, $search);
            $entry = $pnfa->epsilon($greedy ? [$taken, $leave] : [$leave, $taken]);
        }

        for ($copy = 0; $copy < $min; $copy++) {
            $entry = $this->node($body, $entry, $flags, $pnfa, $search);
        }

        return $entry;
    }

    /**
     * A lookaround read in place: its body, then nowhere, tried before what
     * follows it. Its states are marked with the lookaround they lie in, the
     * innermost one. A lookbehind is read forward from its mark: what it
     * reads itself is bounded, so no loop of the pattern's own lies in it,
     * only in a lookahead it holds.
     */
    private function readInPlace(GroupNode $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $first = \count($pnfa->kinds);
        $body = $this->node($node->child, $pnfa->epsilon(), $flags, $pnfa, $search);
        $lookaround = \count($pnfa->lookarounds);
        $pnfa->lookarounds[] = $node->getStartPosition();
        for ($state = $first; $state < \count($pnfa->kinds); $state++) {
            $pnfa->insideLookaround[$state] ??= $lookaround;
        }

        return $pnfa->epsilon([$body, $next]);
    }

    /**
     * The branches of an atomic body that commits to its first character:
     * each holds one run of one character set read greedily, one character,
     * or an atomic group read exactly, with nothing but "\K" and comments
     * around it, and starts with characters no other branch starts with; a
     * run that may read nothing stands alone. A run gives nothing back, and
     * no other branch matches where one started: the body is the
     * alternation of its runs, each an atomic group of its own, "(?>a+\K|b)"
     * read as "(?>a+)\K|b". With the characters the body starts with, and
     * whether it may read nothing; null for any other body.
     *
     * @return array{non-empty-list<non-empty-list<NodeInterface>>, CharSet, bool}|null
     */
    private function atomicBranches(NodeInterface $body, int $flags): ?array
    {
        $body = $this->unwrap($body);
        $alternatives = $body instanceof AlternationNode ? $body->alternatives : [$body];
        $branches = [];
        $starts = null;
        $empty = false;
        foreach ($alternatives as $alternative) {
            $items = $this->branchItems($alternative);
            $run = null;
            foreach ($items as $item) {
                if ($item instanceof KeepNode || $item instanceof CommentNode || ($item instanceof LiteralNode && '' === $item->value)) {
                    continue;
                }

                if (null !== $run) {
                    return null;
                }

                $run = $item;
            }

            $start = null === $run ? null : $this->runStart($run, $flags);
            if (null === $start || ($start[1] && \count($alternatives) > 1) || (null !== $starts && !$starts->intersect($start[0])->isEmpty())) {
                return null;
            }

            $branches[] = $items;
            $starts = $starts?->union($start[0]) ?? $start[0];
            $empty = $start[1];
        }

        return null === $starts || [] === $branches ? null : [$branches, $starts, $empty];
    }

    /**
     * The items of a branch, without the groups and sequences around them.
     *
     * @return non-empty-list<NodeInterface>
     */
    private function branchItems(NodeInterface $node): array
    {
        $node = $this->unwrap($node);
        if (!$node instanceof SequenceNode || [] === $node->children) {
            return [$node];
        }

        $items = [];
        foreach ($node->children as $child) {
            array_push($items, ...$this->branchItems($child));
        }

        return $items;
    }

    /**
     * The characters a branch's run starts with, and whether it may read
     * nothing: a greedy repeat of one character set, or of runs of one, a
     * character, or an atomic group read exactly; null for any other item.
     *
     * @return array{CharSet, bool}|null
     */
    private function runStart(NodeInterface $item, int $flags): ?array
    {
        $item = $this->unwrap($item);
        if ($item instanceof GroupNode && GroupType::Atomic === $item->type) {
            return $this->atomicStart($item, $flags);
        }

        if (!$item instanceof QuantifierNode) {
            $set = $this->runSet($item, $flags) ?? $this->unionOf($item, $flags);

            return null === $set ? null : [$set, false];
        }

        $bounds = $item->bounds;
        if (null === $bounds || $this->isLazy($item, $flags)) {
            return null;
        }

        $set = $this->runSet($item->node, $flags) ?? $this->unionOf($item->node, $flags);
        if (null !== $set) {
            return [$set, 0 === $bounds->min || 0 === $bounds->max];
        }

        $nested = $this->nestedRun($item, $flags);

        return null === $nested ? null : [$nested[0], 0 === $nested[2]];
    }

    /**
     * The characters an atomic group the model reads exactly starts with,
     * and whether it may read nothing, as group() reads it; null for one it
     * keeps with every way through it.
     *
     * @return array{CharSet, bool}|null
     */
    private function atomicStart(GroupNode $node, int $flags): ?array
    {
        $union = $this->unionOf($node->child, $flags);
        if (null !== $union) {
            return [$union, false];
        }

        $child = $this->unwrap($node->child);
        if ($child instanceof QuantifierNode && null !== $child->bounds && $this->isLazy($child, $flags)) {
            $set = $this->runSet($child->node, $flags) ?? $this->unionOf($child->node, $flags);

            return null === $set ? null : [$set, 0 === $child->bounds->min];
        }

        $branches = $this->atomicBranches($node->child, $flags);

        return null === $branches ? null : [$branches[1], $branches[2]];
    }

    /**
     * The alternation of the branches of an atomic body that commits to its
     * first character, each run read as an atomic group of its own.
     *
     * @param non-empty-list<non-empty-list<NodeInterface>> $branches the items of each branch
     */
    private function atomicRuns(array $branches, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $targets = [];
        foreach ($branches as $items) {
            $entry = $next;
            for ($index = \count($items) - 1; $index >= 0; $index--) {
                $item = $this->unwrap($items[$index]);
                $entry = $item instanceof QuantifierNode
                    ? $this->quantifier($item, $entry, $flags, $pnfa, $search, true)
                    : $this->node($item, $entry, $flags, $pnfa, $search);
            }

            $targets[] = $entry;
        }

        return 1 === \count($targets) ? $targets[0] : $pnfa->epsilon($targets);
    }

    /**
     * An atomic body other than runs that start apart, kept as written:
     * listed, and its reading states marked, so that a pump through it is
     * not proven.
     */
    private function approximated(int $offset, NodeInterface $body, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $this->atomicAbstractions[$offset] ??= self::atomicEntry($offset);
        $this->approximating++;
        $first = \count($pnfa->kinds);

        try {
            return $this->node($body, $next, $flags, $pnfa, $search);
        } finally {
            $this->approximating--;
            self::keepWhole($pnfa, $first);
        }
    }

    /**
     * Marks the states built since the first one as an atomic body kept
     * with every way through it.
     */
    private static function keepWhole(Pnfa $pnfa, int $first): void
    {
        for ($state = $first; $state < \count($pnfa->kinds); $state++) {
            $pnfa->keptWhole[$state] = true;
        }
    }

    private static function atomicEntry(int $offset): string
    {
        return \sprintf('atomic group at offset %d over-approximated', $offset);
    }

    /**
     * Whether repeating the body reads some input in two ways: the loop over
     * it is ambiguous. A body of one character never is.
     */
    private function repeatsAmbiguously(NodeInterface $body, int $flags): bool
    {
        if (null !== $this->runSet($body, $flags)) {
            return false;
        }

        if (self::holdsLookaround($body)) {
            return true;
        }

        $offset = $this->offset;
        $loop = new Pnfa($this->unicode, $this->budget, $body);
        $loop->start = $this->loop($body, $loop->final, $loop->final, false, true, $flags, $loop, -1);
        $this->offset = $offset;

        return (new AmbiguityFinder(new ItemAutomaton($loop, $this->budget, [ItemAutomaton::CONTEXT_START]), $this->budget))->isAmbiguous();
    }

    private static function holdsLookaround(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsLookaround($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the node can match the empty string.
     */
    private static function nullable(NodeInterface $node): bool
    {
        return match (true) {
            $node instanceof LiteralNode => '' === $node->value,
            $node instanceof SequenceNode => array_reduce($node->children, static fn (bool $all, NodeInterface $child): bool => $all && self::nullable($child), true),
            $node instanceof AlternationNode => array_reduce($node->alternatives, static fn (bool $any, NodeInterface $child): bool => $any || self::nullable($child), false),
            $node instanceof GroupNode => \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::BranchReset, GroupType::Atomic, GroupType::InlineFlags], true)
                ? self::nullable($node->child)
                : true,
            $node instanceof QuantifierNode => 0 === ($node->bounds->min ?? 0) || self::nullable($node->node),
            $node instanceof AnchorNode, $node instanceof AssertionNode, $node instanceof KeepNode, $node instanceof CommentNode => true,
            $node instanceof CharLiteralNode, $node instanceof ControlCharNode, $node instanceof CharClassNode, $node instanceof CharTypeNode,
            $node instanceof DotNode, $node instanceof UnicodePropNode, $node instanceof ExtendedCharClassNode => false,
            default => true,
        };
    }

    private function char(Pnfa $pnfa, CharSet $set, int $next): int
    {
        $state = $pnfa->char($set, $next, $this->offset);
        if ($this->approximating > 0 || $set === $this->anyCharacter) {
            $pnfa->approximated[$state] = true;
        }

        return $state;
    }

    /**
     * Every bounded repeat past the cutoff, once each, in the order written,
     * known before any state is built: the list holds even when the budget
     * stops the build.
     */
    private function collectAbstractions(NodeInterface $node): void
    {
        if ($node instanceof QuantifierNode) {
            $bounds = $node->bounds;
            if (null !== $bounds && null !== $bounds->max && $bounds->max > $this->boundedRepeatCutoff && $bounds->max !== $bounds->min) {
                $this->widestBound = max($this->widestBound ?? 0, $bounds->max);
                $this->abstractions[] = \sprintf(
                    '%s at offset %d analysed as {%d,}',
                    $node->quantifier,
                    $node->getStartPosition(),
                    $bounds->min,
                );
            }
        }

        foreach ($node->getChildren() as $child) {
            $this->collectAbstractions($child);
        }
    }

    private function isLazy(QuantifierNode $node, int $flags): bool
    {
        if (QuantifierType::Possessive === $node->type) {
            return false;
        }

        return (QuantifierType::Lazy === $node->type) !== (0 !== ($flags & self::UNGREEDY));
    }

    /**
     * An unbounded loop over one copy of the body. An iteration that read
     * nothing ends the loop, as in PCRE.
     */
    private function loop(NodeInterface $body, int $next, int $leave, bool $optional, bool $greedy, int $flags, Pnfa $pnfa, int $search): int
    {
        $loop = $this->loops++;
        if ($this->abstractedLoop) {
            $pnfa->abstractedLoops[$loop] = true;
            $this->abstractedLoop = false;
        }

        $head = $pnfa->epsilon();
        $end = $pnfa->leave($loop, $head, $next);
        $enter = $pnfa->enter($loop, $this->node($body, $end, $flags, $pnfa, $search));
        $pnfa->setTargets($head, $greedy ? [$enter, $leave] : [$leave, $enter]);

        return $optional ? $head : $enter;
    }

    private function literal(LiteralNode $node, int $next, int $flags, Pnfa $pnfa): int
    {
        $characters = Utf8::decode($node->value, $this->unicode);
        if (null === $characters) {
            throw ModelLimitException::outOfModel('A literal that is not UTF-8');
        }

        for ($index = \count($characters) - 1; $index >= 0; $index--) {
            $next = $this->char($pnfa, $this->characterSet($characters[$index], $flags), $next);
        }

        return $next;
    }

    private function anchor(AnchorNode|AssertionNode $node, int $next, int $flags, Pnfa $pnfa): int
    {
        // Under another convention a newline is not the line feed these read.
        if ('' !== $this->newline && $this->readsNewline($node->value, $flags)) {
            throw ModelLimitException::outOfModel(\sprintf('The anchor %s under %s', 'Z' === $node->value ? '\\Z' : $node->value, $this->newline));
        }

        $none = CharSet::empty();

        return match ($node->value) {
            '^' => 0 !== ($flags & self::MULTILINE) ? $pnfa->lineStart($next) : $pnfa->start($next),
            'A' => $pnfa->start($next),
            'G' => $pnfa->continuation($next),
            '$' => match (true) {
                0 !== ($flags & self::MULTILINE) => $pnfa->peek(CharSet::single(0x0A), true, $next),
                $this->dollarEndOnly => $pnfa->peek($none, true, $next),
                default => $this->endOrFinalNewline($next, $pnfa),
            },
            'z' => $pnfa->peek($none, true, $next),
            'Z' => $this->endOrFinalNewline($next, $pnfa),
            'b', 'B' => $pnfa->boundary('B' === $node->value, $this->wordSet($flags), $next),
            default => throw ModelLimitException::outOfModel('The assertion \\'.$node->value),
        };
    }

    /**
     * Whether the anchor reads a newline: "^" and "$" under m, "$" without
     * D, and "\Z".
     */
    private function readsNewline(string $anchor, int $flags): bool
    {
        $multiline = 0 !== ($flags & self::MULTILINE);

        return match ($anchor) {
            '^' => $multiline,
            '$' => $multiline || !$this->dollarEndOnly,
            'Z' => true,
            default => false,
        };
    }

    /**
     * The characters "\b" reads as word characters where it stands: "\w"
     * under the options in force, ASCII only under aW. One search keeps one
     * set: boundaries that read two different ones are outside the model.
     */
    private function wordSet(int $flags): CharSet
    {
        $set = $this->query('\\w', $flags);
        if (null !== $this->wordSet && $this->wordSet->key() !== $set->key()) {
            throw ModelLimitException::outOfModel('Word boundaries under different ASCII options');
        }

        return $this->wordSet = $set;
    }

    /**
     * The end of the subject, or a newline that ends it.
     */
    private function endOrFinalNewline(int $next, Pnfa $pnfa): int
    {
        $none = CharSet::empty();
        $pnfa->readsFinalNewline = true;
        $atEnd = $pnfa->peek($none, true, $next);
        $beforeNewline = $this->char($pnfa, CharSet::single(0x0A), $pnfa->peek($none, true, $next));

        return $pnfa->epsilon([$atEnd, $beforeNewline]);
    }

    /**
     * The set one character-matching node stands for.
     */
    private function charSet(NodeInterface $node, int $flags): CharSet
    {
        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return $this->characterSet($node->codePoint, $flags);
        }

        if ($node instanceof CharTypeNode && \in_array($node->value, self::OUT_OF_MODEL_TYPES, true)) {
            throw ModelLimitException::outOfModel('\\'.$node->value);
        }

        if ($node instanceof CharClassNode) {
            // Under xx "[a b]" is "[ab]": the engine reads such a class. So
            // it does a class of a byte and the other case another locale's
            // tables give it, which PCRE2 reads as the byte, caseless, and
            // its paths apart (see ClassSetProvider).
            $readsItsSpaces = 0 === ($flags & self::EXTENDED_MORE) || false === strpbrk($this->text($node), " \t");
            $direct = 0 === ($flags & self::CASELESS) && $readsItsSpaces && !$this->localeTables ? $this->directClass($node) : null;
            if (null !== $direct) {
                return $direct;
            }

            // A class of a letter alone, "[i]" or "[^i]", is read as the
            // letter alone (see characterSet()).
            $letter = 0 !== ($flags & self::CASELESS) ? $this->letterOfOneCase($node) : null;
            if (null !== $letter) {
                return $node->isNegated ? CharSet::universe($this->unicode)->subtract($letter) : $letter;
            }

            return $this->query($this->text($node), $flags);
        }

        if ($node instanceof DotNode || $node instanceof CharTypeNode || $node instanceof UnicodePropNode || $node instanceof ExtendedCharClassNode) {
            return $this->query($this->text($node), $flags);
        }

        throw ModelLimitException::outOfModel('The node '.(new \ReflectionClass($node))->getShortName());
    }

    /**
     * Whether the node is the dot without s, or "\N", under "(*CRLF)": one
     * character, but not a carriage return a line feed follows, which starts
     * a newline. No set of characters is that.
     */
    private function readsLineCharacter(NodeInterface $node, int $flags): bool
    {
        return '(*CRLF)' === $this->newline
            && (($node instanceof DotNode && 0 === ($flags & self::DOT_ALL)) || ($node instanceof CharTypeNode && 'N' === $node->value));
    }

    /**
     * A character of a line under "(*CRLF)": one other than a carriage
     * return, or a carriage return no line feed follows, at the end of the
     * subject too. The dot takes the line feed of a pair it starts after.
     * No set: an atomic body that holds one is kept with every way through
     * it, even a run of it alone, whose search the model then does not
     * read; it is outside the model.
     *
     * @throws ModelLimitException
     */
    private function lineCharacter(Pnfa $pnfa, int $next): int
    {
        if ($this->approximating > 0) {
            throw ModelLimitException::outOfModel('A dot or \N under (*CRLF) in an atomic group or a possessive repeat');
        }

        $universe = CharSet::universe($this->unicode);
        $return = CharSet::single(0x0D);

        return $pnfa->epsilon([
            $this->char($pnfa, $universe->subtract($return), $next),
            $this->char($pnfa, $return, $pnfa->peek($universe->subtract(CharSet::single(0x0A)), true, $next)),
        ]);
    }

    private function characterSet(int $codePoint, int $flags): CharSet
    {
        if ($codePoint > ($this->unicode ? 0x10FFFF : 0xFF)) {
            throw ModelLimitException::outOfModel('A character beyond the alphabet');
        }

        // Under u PCRE2 compares a letter of ASCII written alone by the
        // tables of the locale: one they give no other case matches alone,
        // "/^I$/iu" no "i" under glibc's tr_TR.UTF-8.
        if (0 === ($flags & self::CASELESS) || isset($this->lettersOfOneCase[$codePoint])) {
            // One shared set per character: the states reading it share a label.
            return $this->singles[$codePoint] ??= CharSet::single($codePoint);
        }

        return $this->query(\sprintf('\\x{%X}', $codePoint), $flags);
    }

    /**
     * The letter a class holds alone, as a set, where it matches alone
     * read caselessly: "[i]", "[i-i]" and "[^i]" under u where the tables
     * of the locale give "i" no other case. Null for any other class.
     */
    private function letterOfOneCase(CharClassNode $node): ?CharSet
    {
        $expression = $node->expression;
        if ($expression instanceof RangeNode) {
            $codePoint = $this->singleCodePoint($expression->start);
            $codePoint = $codePoint === $this->singleCodePoint($expression->end) ? $codePoint : null;
        } else {
            $codePoint = $expression instanceof AlternationNode ? null : $this->singleCodePoint($expression);
        }

        return null !== $codePoint && isset($this->lettersOfOneCase[$codePoint]) ? $this->singles[$codePoint] ??= CharSet::single($codePoint) : null;
    }

    /**
     * The set of a class made of characters and ranges only, without asking
     * the engine; null when it holds anything else.
     */
    private function directClass(CharClassNode $node): ?CharSet
    {
        $members = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        $set = CharSet::empty();
        foreach ($members as $member) {
            if ($member instanceof RangeNode) {
                $from = $this->singleCodePoint($member->start);
                $to = $this->singleCodePoint($member->end);
                if (null === $from || null === $to) {
                    return null;
                }

                $set = $set->union(CharSet::range($from, $to));

                continue;
            }

            $codePoint = $this->singleCodePoint($member);
            if (null === $codePoint) {
                return null;
            }

            $set = $set->union(CharSet::single($codePoint));
        }

        return $node->isNegated ? CharSet::universe($this->unicode)->subtract($set) : $set;
    }

    private function singleCodePoint(NodeInterface $node): ?int
    {
        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return $node->codePoint <= ($this->unicode ? 0x10FFFF : 0xFF) ? $node->codePoint : null;
        }

        if ($node instanceof LiteralNode) {
            $characters = Utf8::decode($node->value, $this->unicode);

            return null !== $characters && 1 === \count($characters) ? $characters[0] : null;
        }

        return null;
    }

    /**
     * The one character set a possessive run reads, when the repeated node
     * is one atom matching one character of a set (an alternation is not:
     * PCRE commits to the first alternative that matches).
     */
    private function runSet(NodeInterface $node, int $flags): ?CharSet
    {
        $node = $this->unwrap($node);
        if ($node instanceof LiteralNode) {
            $characters = Utf8::decode($node->value, $this->unicode);

            return null !== $characters && 1 === \count($characters) ? $this->characterSet($characters[0], $flags) : null;
        }

        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode || $node instanceof CharClassNode
            || $node instanceof DotNode || $node instanceof UnicodePropNode || $node instanceof ExtendedCharClassNode
            || ($node instanceof CharTypeNode && !\in_array($node->value, self::OUT_OF_MODEL_TYPES, true))) {
            return $this->readsLineCharacter($node, $flags) ? null : $this->charSet($node, $flags);
        }

        return null;
    }

    /**
     * The run a repeat of greedy runs reads where it gives nothing back, as
     * "(?:a+)+" or "((a*)+)+" inside an atomic group or a possessive repeat:
     * the set, the atom that reads one character of it, and the least
     * number of characters, 0 or 1. Each repeat is unbounded and taken at
     * most once at least, so the first way out of the body reads the
     * longest run, and the body fails only on a character outside the set,
     * at once: a repeat that must split the run into copies, "(?:a+){30,}",
     * tries every way to split it before it fails, and is no run. Null for
     * any other node.
     *
     * @return array{CharSet, NodeInterface, int}|null
     */
    private function nestedRun(QuantifierNode $node, int $flags): ?array
    {
        $bounds = $node->bounds;
        if (null === $bounds || null !== $bounds->max || $bounds->min > 1 || $this->isLazy($node, $flags)) {
            return null;
        }

        $inner = $this->unwrap($node->node);
        $set = $this->runSet($inner, $flags) ?? $this->unionOf($inner, $flags);
        if (null !== $set) {
            return [$set, $inner, $bounds->min];
        }

        $nested = $inner instanceof QuantifierNode ? $this->nestedRun($inner, $flags) : null;

        return null === $nested ? null : [$nested[0], $nested[1], $bounds->min * $nested[2]];
    }

    /**
     * The one character set an alternation of one-character branches reads
     * where it gives nothing back, inside an atomic group or a possessive
     * repeat: one character of the union of the branches, the options an
     * earlier branch sets holding in the later ones. The alternation is
     * then read as that one set. Null for any other node.
     */
    private function unionOf(NodeInterface $node, int $flags): ?CharSet
    {
        $node = $this->unwrap($node);
        if (!$node instanceof AlternationNode) {
            return null;
        }

        $union = null;
        foreach ($node->alternatives as $alternative) {
            $atom = null;
            $atomFlags = $flags;
            foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $child) {
                if ($child instanceof GroupNode && GroupType::InlineFlags === $child->type && $this->isBareOptionSetting($child)) {
                    $atomFlags = null === $atom ? $this->applyOptions($atomFlags, $child->flags ?? '') : $atomFlags;

                    continue;
                }

                if ($child instanceof CommentNode || ($child instanceof LiteralNode && '' === $child->value)) {
                    continue;
                }

                if (null !== $atom) {
                    return null;
                }

                $atom = $child;
            }

            $set = null === $atom ? null : $this->runSet($atom, $atomFlags);
            if (null === $set) {
                return null;
            }

            $union = $union?->union($set) ?? $set;
            $flags = $this->flagsAfter($alternative, $flags);
        }

        if (null !== $union) {
            $this->unions[spl_object_id($node)] = $union;
        }

        return $union;
    }

    private function unwrap(NodeInterface $node): NodeInterface
    {
        while ($node instanceof GroupNode
            && \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::BranchReset], true)) {
            $node = $node->child;
        }

        while ($node instanceof SequenceNode && 1 === \count($node->children)) {
            $node = $this->unwrap($node->children[0]);
        }

        return $node;
    }

    private function query(string $atom, int $flags): CharSet
    {
        $modifiers = self::modifiers($flags);
        $written = $atom;
        $atom = ClassSetProvider::spelledFor($atom, $this->target);

        // A scan of the Unicode range costs the engine tens of milliseconds:
        // each distinct atom is charged before it runs, the same whether the
        // set is cached or not, so that the verdict does not depend on what
        // ran before.
        if (!isset($this->queried[$modifiers.':'.$written])) {
            $this->queried[$modifiers.':'.$written] = true;
            $this->budget->step($this->unicode ? self::UNICODE_SCAN_STEPS : self::BYTE_SCAN_STEPS);
        }

        // The options are the whole scope: a pattern-wide /r is a bit of
        // them already, and "(?-r)" takes it off. The start options change
        // what a class matches, "(*UCP)" without u the bytes past ASCII, and
        // so do the tables of the locale without u; the newline convention
        // what the dot and "\N" leave out.
        $set = null === $atom ? null : ClassSetProvider::query($atom, $this->unicode, $modifiers, $this->startOptions, true, $this->locale, $this->target?->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf));
        if (null !== $set) {
            return $set;
        }

        // PCRE refused the atom on its own, or gave up scanning it under its
        // limits, or the running engine has no name for a property of it as
        // the target reads it: every character stands for it.
        // A larger set can hide the continuation that rejects: the states
        // reading it are marked, so that only an exponential pump through
        // exact sets is proven.
        $entry = \sprintf('%s read as any character', $written);
        if (!\in_array($entry, $this->abstractions, true)) {
            $this->abstractions[] = $entry;
        }

        return $this->anyCharacter ??= CharSet::universe($this->unicode);
    }

    /**
     * The options in force that change what an atom matches, as an inline
     * group writes them: the letters set only.
     */
    private static function modifiers(int $flags): string
    {
        $modifiers = (0 !== ($flags & self::CASELESS) ? 'i' : '')
            .(0 !== ($flags & self::DOT_ALL) ? 's' : '')
            .(0 !== ($flags & self::EXTENDED_MORE) ? 'xx' : (0 !== ($flags & self::EXTENDED) ? 'x' : ''))
            .(0 !== ($flags & self::RESTRICT) ? 'r' : '');
        foreach (['D' => self::ASCII_DIGIT, 'S' => self::ASCII_SPACE, 'W' => self::ASCII_WORD, 'P' => self::ASCII_POSIX] as $letter => $bit) {
            if (0 !== ($flags & $bit)) {
                $modifiers .= 'a'.$letter;
            }
        }

        // "aP" holds the digit classes already.
        if (self::ASCII_POSIX_DIGIT === ($flags & (self::ASCII_POSIX | self::ASCII_POSIX_DIGIT))) {
            $modifiers .= 'aT';
        }

        return $modifiers;
    }

    private function text(NodeInterface $node): string
    {
        return substr($this->source, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
    }

    private function isBareOptionSetting(GroupNode $node): bool
    {
        $text = $this->text($node);
        $length = \strlen($text);

        return $length >= 3 && str_starts_with($text, '(?') && str_ends_with($text, ')')
            && $length - 3 === strspn($text, '^-abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', 2, $length - 3);
    }

    /**
     * The options in force after the node: those an option setting changes,
     * or one written anywhere in a sequence, up to the end of the group
     * around it. A group's own end restores what was set inside it.
     */
    private function flagsAfter(NodeInterface $node, int $flags): int
    {
        if ($node instanceof GroupNode && GroupType::InlineFlags === $node->type && $this->isBareOptionSetting($node)) {
            return $this->applyOptions($flags, $node->flags ?? '');
        }

        // "(?i)" inside a branch also holds in the branches after it.
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $flags = $this->flagsAfter($child, $flags);
            }
        }

        return $flags;
    }

    private function applyOptions(int $flags, string $options): int
    {
        $bits = ['i' => self::CASELESS, 's' => self::DOT_ALL, 'm' => self::MULTILINE, 'U' => self::UNGREEDY, 'r' => self::RESTRICT];
        if (str_starts_with($options, '^')) {
            // "(?^" takes i, m, n, s, x, xx and r back off; U and the ASCII
            // options stay.
            $flags &= ~(self::CASELESS | self::DOT_ALL | self::MULTILINE | self::EXTENDED | self::EXTENDED_MORE | self::RESTRICT);
            $options = substr($options, 1);
        }

        // The group's letters are gathered first and applied together, as
        // PCRE does: "x" alone takes xx off, so "(?xx)(?x)" leaves a class's
        // spaces in, while "(?xxix)" keeps xx. "-x" takes both off.
        $set = 0;
        $unset = 0;
        $on = true;
        $previous = '';
        $length = \strlen($options);
        for ($index = 0; $index < $length; $index++) {
            $letter = $options[$index];
            $bit = 0;
            if ('-' === $letter) {
                $on = false;
            } elseif ('x' === $letter) {
                $bit = $on && 'x' !== $previous ? self::EXTENDED : self::EXTENDED | self::EXTENDED_MORE;
            } elseif ('a' === $letter) {
                // "a" alone, or "a" and the one letter naming its option.
                $ascii = self::ASCII_OPTIONS[$options[$index + 1] ?? ''] ?? null;
                if (null !== $ascii) {
                    $index++;
                }

                $bit = $ascii ?? self::ASCII_ALL;
            } elseif (isset($bits[$letter])) {
                $bit = $bits[$letter];
            }

            if ($on) {
                $set |= $bit;
            } else {
                $unset |= $bit;
            }

            $previous = $letter;
        }

        if (self::EXTENDED === ($set & (self::EXTENDED | self::EXTENDED_MORE))) {
            $unset |= self::EXTENDED_MORE;
        }

        return ($flags | $set) & ~$unset;
    }
}
