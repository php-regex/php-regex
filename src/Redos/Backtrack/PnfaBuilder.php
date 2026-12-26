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

use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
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
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\Nullability;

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
 * A group that reads a few texts only, and that what follows it in its
 * sequence refers to, is read as the alternation of those texts, in the
 * order PCRE tries them, each followed by its own copy of what follows, where
 * the reference reads that text: "(['"])(.*?)\1" is "(?:"(.*?)"|'(.*?)')". A
 * reference to a group that did not match fails. Any other reference is
 * outside the model.
 *
 * Built to end at what it does not read, the search takes such a construct,
 * "(*SKIP)" for one, as a match once the first character of it is read: a
 * subject the search fails on is one no path gets past that character on,
 * and the engine tries the same paths there. A call is then read as what it
 * runs, one level deep. Such a search proves an ambiguity, never that there
 * is none.
 *
 * Built with its lookarounds in place, the search reads a lookaround's body
 * where it stands, as a branch tried first that ends nowhere: what the body
 * reads each time the search passes it.
 *
 * What each atom matches, under the options in force where it stands, is
 * AtomReader's to say. The options a pattern opens with read nothing. Under
 * a newline convention other than LF an anchor that reads a newline, "$" but
 * under D alone, "\Z", and "^" and "$" under m, is outside the model. Under
 * "(*CRLF)" the dot and "\N" take a carriage return unless a line feed
 * follows it: a character and a look at the next one, no set, and outside
 * the model in an atomic group or a possessive repeat.
 * "(*CASELESS_RESTRICT)" is r. "(*UTF)" without u, under which PHP hands the
 * engine a subject it does not check, and caseless matching under
 * "(*TURKISH_CASING)" are outside the model. The other start options change
 * no match one attempt makes. Any other verb is outside the model.
 *
 * @internal
 */
final class PnfaBuilder
{
    /**
     * The longest block of atoms looked for as written-out copies.
     */
    private const MAX_COPIED_BLOCK = 4;

    /**
     * How PCRE2 may leave a repeat of one character it compares with what
     * follows it (follows()): as written; possessive where no character of
     * it could start what follows, which matches the same either way;
     * possessive though what follows may read one of its characters, as
     * "a*" of "/a*(?:b)?+a/", which then never gives an "a" back.
     */
    private const LEFT_AS_WRITTEN = 1;

    private const MADE_POSSESSIVE = 2;

    private const MADE_POSSESSIVE_SHARING = 4;

    /**
     * How a comparison goes on past what may read nothing: each item read
     * so far apart from the repeat, or one of them read apart though it
     * reads one of its characters.
     */
    private const SO_FAR_APART = 1;

    private const SO_FAR_SHARING = 2;

    /**
     * What PCRE2 compiles after a repeat, one entry each (follows()): a
     * node; the end of a group; the alternatives of a group it enters; a
     * copy of a repeated group it writes out, by its rank; the optional
     * copies of one, nested in one another, by their number.
     */
    private const NEXT_NODE = 0;

    private const NEXT_END = 1;

    private const NEXT_BRANCHES = 2;

    private const NEXT_COPY = 3;

    private const NEXT_COPIES = 4;

    /**
     * How PCRE2 reads past the end of a group: on; as the end of the
     * comparison, possessive unless it entered a group itself (an atomic
     * group, a lookahead); never (the last copy of a group repeated without
     * bound, a lookbehind, which holds a repeat only when its length
     * varies); on for a repeat of a character alone, as it names it (a
     * script run). END_ENTERED marks a group the comparison entered, not
     * one the repeat stands in.
     */
    private const END_PASSES = 0;

    private const END_ATOMIC = 1;

    private const END_STOPS = 2;

    private const END_PASSES_CHARACTERS = 3;

    private const END_ENTERED = 4;

    /**
     * How PCRE2 compares the repeat with an item (pair()): it finds a
     * character in both; it finds them apart; it finds them apart though a
     * character is in both. More than one where it is not read.
     */
    private const PAIR_SHARED = 1;

    private const PAIR_APART = 2;

    private const PAIR_APART_SHARING = 4;

    /**
     * PCRE2's limit on the comparisons of a pattern (rec_limit).
     */
    private const MAX_COMPARISONS = 1000;

    /**
     * The items the comparisons of a pattern read at most, where PCRE2
     * reads on: a run of 317 different optional characters, each compared
     * with all those after it, reads more.
     */
    private const MAX_COMPARE_STEPS = 50_000;

    /**
     * The copies at most of what follows the groups a reference reads again,
     * one in another.
     */
    private const MAX_COPIES = 32;

    /**
     * What each atom matches, and the options in force where it stands.
     */
    private readonly AtomReader $atoms;

    /**
     * What a reference or a call reads again, once the build has started.
     */
    private GroupReader $groups;

    /**
     * @var list<Pnfa>
     */
    private array $searches = [];

    /**
     * @var list<BackrefNode>
     */
    private array $references = [];

    /**
     * @var array<int, list<CharSet>|null> what each group read, by number,
     *                                     where what follows it is built,
     *                                     null for a group left out
     */
    private array $captured = [];

    /**
     * How many copies of what is being built the groups before it make.
     */
    private int $copies = 1;

    /**
     * Whether what is being built is repeated.
     */
    private bool $repeated = false;

    /**
     * Whether the pattern calls a group, or itself.
     */
    private bool $calls = false;

    /**
     * Whether what is being built is what a call runs.
     */
    private bool $calling = false;

    /**
     * @var array<int, string> the constructs read as the end, by offset
     */
    private array $unread = [];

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
     * Where that node ends.
     */
    private int $end = 0;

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

    private ?CharSet $wordSet = null;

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
     *                                 makes possessive though what follows
     *                                 may read one of their characters, read
     *                                 as possessive runs, by object id
     *                                 (readComparisons())
     */
    private array $possessedRepeats = [];

    /**
     * @var array<int, array{QuantifierNode, bool}> the repeats of one
     *                                              character PCRE2 compares
     *                                              with what follows them,
     *                                              and whether each is
     *                                              greedy, by object id
     */
    private array $compared = [];

    /**
     * @var array<int, int> how PCRE2 may leave each of them, every copy of
     *                      it it writes out, by object id (follows())
     */
    private array $outcomes = [];

    /**
     * @var array<int, bool> whether PCRE2 compiles what each of them repeats
     *                       to its any-character item, in every copy
     */
    private array $runs = [];

    /**
     * The comparisons PCRE2 has made so far, in the order it compiles the
     * repeats: the 1,000th of the pattern and all after it fail.
     */
    private int $comparisons = 0;

    /**
     * Whether the comparisons are counted as PCRE2 counts them: no longer
     * once one of them is not read, which PCRE2 may have ended sooner.
     */
    private bool $counted = true;

    /**
     * The items the comparisons have read so far.
     */
    private int $compareSteps = 0;

    /**
     * @var array<string, CharSet> the characters of each item a comparison
     *                             read (sharesCharacter())
     */
    private array $comparedSets = [];

    /**
     * @var array<int, QuantifierNode> the repeats of one character PCRE2
     *                                 compares with what follows them, by
     *                                 object id, listed before the scan
     *                                 (collectAbstractions()), each taken
     *                                 out as the scan meets it: one still
     *                                 there once the scan is over stands
     *                                 where the scan does not read
     */
    private array $unscanned = [];

    /**
     * Whether the count of one of them varies: PCRE2 compares a class
     * repeated an exact number of times too, which changes nothing but the
     * count of the comparisons.
     */
    private bool $varies = false;

    /**
     * @var array<int, true> the repeated groups that hold such a repeat, by
     *                       object id: the copies of any other are not
     *                       scanned (scanRepeat())
     */
    private array $scannedGroups = [];

    /**
     * @var list<int> where the repeats read as possessive start in the
     *                pattern, in order (normalized())
     */
    private array $possessedAt = [];

    /**
     * Whether PCRE2 makes a repeat possessive by what follows it: not under
     * "(*NO_AUTO_POSSESS)".
     */
    private readonly bool $autoPossesses;

    /**
     * Whether the release judged, the running one where no target is named,
     * finds two refused properties of one kind apart where they differ, as
     * up to 10.49 (PossessivePairs::compare()); read at the first pair
     * compared.
     */
    private ?bool $refusedApart = null;

    private readonly bool $unicode;

    private readonly bool $dollarEndOnly;

    /**
     * The length of the run of options the pattern opens with.
     */
    private readonly int $startEnd;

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
     * @param PcreTarget|null $target          the PHP, PCRE2 and locale the sets are
     *                                         read for, each property spelled as the
     *                                         running engine reads it; the running
     *                                         engine's reading when null
     * @param bool            $inPlace         whether the lookarounds are read in place, in the
     *                                         pattern's own search, instead of as searches of
     *                                         their own
     * @param bool            $written         whether a bounded repeat within the cutoff is built as
     *                                         its copies even when they read the same input in two
     *                                         ways, instead of as an unbounded loop: what the engine
     *                                         reads, for the count of the paths it tries at once
     * @param bool            $endsAtTheUnread whether a construct outside the model is read as a
     *                                         match once its first character is, instead of
     *                                         refusing the pattern
     */
    public function __construct(
        private readonly RegexNode $regex,
        private readonly Budget $budget,
        private readonly int $boundedRepeatCutoff,
        private readonly ?PcreTarget $target = null,
        private readonly bool $inPlace = false,
        private readonly bool $written = false,
        private readonly bool $endsAtTheUnread = false,
    ) {
        $this->unicode = str_contains($regex->flags, 'u');
        $this->dollarEndOnly = str_contains($regex->flags, 'D');
        $source = $regex->source ?? '';
        // Most patterns open with no option: nothing is read for them.
        $options = str_starts_with($source, '(*') ? StartOptions::items($source) : [];
        $this->atoms = new AtomReader($regex, $budget, $options, $target);
        $this->startEnd = [] === $options ? 0 : \strlen(StartOptions::of($source));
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

        // Read before any state, under the options in force where each
        // repeat stands: which repeats PCRE2 makes possessive decides which
        // groups are kept whole. A pattern without a repeat to read, as one
        // of exact counts alone, has nothing to scan.
        $flags = $this->atoms->startFlags;
        $possessive = self::holdsPossessive($this->regex->pattern);
        if ($this->autoPossesses && $this->varies) {
            $this->scanRepeats($this->regex->pattern, $flags, []);
            $this->readComparisons();
        }

        $this->exposures($this->regex->pattern, false);
        $this->groups = new GroupReader($this->regex->pattern, $this->atoms, $this->references, $this->possessedRepeats, $this->budget);

        $main = new Pnfa($this->unicode, $this->budget, $this->regex->pattern);
        foreach ($this->possessedRepeats as $repeat) {
            $main->madePossessive[$repeat->node->getStartPosition()] = $repeat->getEndPosition();
        }

        foreach (array_filter($this->runs) as $id => $run) {
            if (0 === ($this->outcomes[$id] & self::LEFT_AS_WRITTEN)) {
                $repeat = $this->compared[$id][0];
                $main->runsToTheEnd[$repeat->node->getStartPosition()] = $repeat;
            }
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
        return [...$this->abstractions, ...$this->atoms->readAsAnyCharacter(), ...array_values($this->ambiguousRepeats), ...array_values($this->atomicAbstractions), ...array_values($this->unread)];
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
        return [] !== $this->atoms->readAsAnyCharacter();
    }

    /**
     * Whether PCRE2 compiles the node as a group: what it repeats it writes
     * out as copies, and an option set in it ends with it.
     *
     * @phpstan-assert-if-true GroupNode|ConditionalNode|DefineNode|ScriptRunNode $node
     */
    public static function isGroup(NodeInterface $node): bool
    {
        return $node instanceof GroupNode || $node instanceof ConditionalNode || $node instanceof DefineNode || $node instanceof ScriptRunNode;
    }

    /**
     * Marks the atomic groups and possessive repeats of a group a repeat of
     * one character may stand right before; whether such a repeat may stand
     * right before what follows the node. PCRE2 makes the repeat possessive
     * when what comes next cannot start with its character, and passes over
     * what may read nothing, out of a group and into each alternative of
     * one, not out of a group repeated more than once, nor into a
     * lookaround, a condition, a definition or a script run. Into an atomic
     * group, or a bounded possessive repeat of a group, it may read a part
     * that matches nothing as if the group could not be skipped: "\n*"
     * before "(?:y)?+" then never gives a newline back (keptWhole()).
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
            if (!self::isGroup($node->node) && !$node->node instanceof SequenceNode && !$node->node instanceof AlternationNode) {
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
            if (AtomReader::isLookaround($node)) {
                $this->exposures($node->child, false);

                return false;
            }

            if ($open && GroupType::Atomic === $node->type) {
                $this->possessedBefore[spl_object_id($node)] = true;
            }

            return $this->exposures($node->child, $open);
        }

        // PCRE2 enters none of these from before it, and reads out of a
        // branch of a condition, or of a script run. No match runs from the
        // end of a definition to what follows it.
        if ($node instanceof ConditionalNode) {
            $this->exposures($node->condition, false);
            $after = $this->exposures($node->yes, false);

            return $this->exposures($node->no, false) || $after;
        }

        if ($node instanceof ScriptRunNode) {
            return null !== $node->content && $this->exposures($node->content, false);
        }

        if ($node instanceof DefineNode) {
            $this->exposures($node->content, false);

            return false;
        }

        return !AtomReader::isCharacter($node) && $open;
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

        $body = AtomReader::unwrap($body);

        return !$body instanceof QuantifierNode || !AtomReader::isCharacter($body->node);
    }

    /**
     * Reads possessive the repeats PCRE2 surely makes possessive though what
     * follows them may read one of their characters, every copy of them it
     * writes out: such a repeat never gives a character back, and the
     * pattern may match nowhere where the repeat as written would let it.
     * A repeat PCRE2 makes so in one copy and leaves as written in another,
     * or may leave as written where a comparison is not read, or makes
     * possessive while lazy, is outside the model. Any other repeat is read
     * as written, and so is an atomic group it stands before (keptWhole()).
     * So is a repeat the scan has not met, in a node it does not read: a
     * proof would rest on what PCRE2 makes of it.
     *
     * @throws ModelLimitException
     */
    private function readComparisons(): void
    {
        foreach ($this->unscanned as $repeat) {
            throw self::undecided($repeat);
        }

        foreach ($this->outcomes as $id => $outcome) {
            if (0 === ($outcome & self::MADE_POSSESSIVE_SHARING)) {
                continue;
            }

            [$repeat, $greedy] = $this->compared[$id];
            if (!$greedy || 0 !== ($outcome & self::LEFT_AS_WRITTEN)) {
                throw self::undecided($repeat);
            }

            $this->possessedRepeats[$id] = $repeat;
            $this->possessedAt[] = $repeat->getStartPosition();
        }

        sort($this->possessedAt);
    }

    private static function undecided(QuantifierNode $repeat): ModelLimitException
    {
        return ModelLimitException::outOfModel(\sprintf('Whether PCRE2 makes the repeat at offset %d possessive', $repeat->getStartPosition()));
    }

    /**
     * Whether PCRE2 repeats the group at most once past its minimum where
     * the repeat has no bound: "(?=a)+" is "(?=a){1,2}".
     *
     * @phpstan-assert-if-true GroupNode $node
     */
    private static function isRepeatedOnce(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && (GroupType::ScanSubstring === $node->type || AtomReader::isLookaround($node));
    }

    /**
     * Whether PCRE2 compares the repeat with what follows it: one of a
     * character whose count varies, or of a class. It compiles a class
     * taken once as the class alone, and one taken no time as nothing.
     */
    private static function isCompared(QuantifierNode $node): bool
    {
        $bounds = $node->bounds;
        if (null === $bounds || QuantifierType::Possessive === $node->type || !AtomReader::isCharacter($node->node)) {
            return false;
        }

        return $bounds->min !== $bounds->max || ($bounds->min > 1 && ($node->node instanceof CharClassNode || $node->node instanceof ExtendedCharClassNode));
    }

    /**
     * Reads, in the order PCRE2 compiles them, the repeats of one character
     * the node holds, each copy PCRE2 writes out of a repeated group, and
     * records how PCRE2 may leave each by what follows it (follows()).
     *
     * @param list<array{int, NodeInterface, int, int}> $rest what PCRE2 compiles after the node, the next item last
     *
     * @throws ModelLimitException
     */
    private function scanRepeats(NodeInterface $node, int $flags, array $rest): void
    {
        if ($node instanceof SequenceNode) {
            $states = [];
            foreach ($node->children as $index => $child) {
                $states[$index] = $flags;
                $flags = $this->atoms->flagsAfter($child, $flags);
            }

            for ($index = \count($node->children) - 1; $index > 0; $index--) {
                $rest[] = [self::NEXT_NODE, $node->children[$index], $states[$index], 0];
            }

            foreach ($node->children as $index => $child) {
                if ($index > 0) {
                    array_pop($rest);
                }

                $this->scanRepeats($child, $states[$index], $rest);
            }

            return;
        }

        if ($node instanceof AlternationNode) {
            // The end of an alternative leads to the end of the group.
            foreach ($node->alternatives as $alternative) {
                $this->scanRepeats($alternative, $flags, $rest);
                $flags = $this->atoms->flagsAfter($alternative, $flags);
            }

            return;
        }

        if ($node instanceof QuantifierNode) {
            $this->scanRepeat($node, $flags, $rest);

            return;
        }

        // A character, a reference, a call: no repeat in it. One that a node
        // not listed here holds is left for readComparisons() to refuse.
        if (self::isGroup($node)) {
            $this->scanGroup($node, $flags, $rest, $this->endOf($node));
        }
    }

    /**
     * What a group holds, one copy of it, up to the end given.
     *
     * @param list<array{int, NodeInterface, int, int}> $rest what PCRE2 compiles after the group, the next item last
     *
     * @throws ModelLimitException
     */
    private function scanGroup(GroupNode|ConditionalNode|DefineNode|ScriptRunNode $group, int $flags, array $rest, int $end): void
    {
        $rest[] = [self::NEXT_END, $group, $flags, $end];
        if ($group instanceof GroupNode) {
            $this->scanRepeats($group->child, $this->atoms->innerFlags($group, $flags), $rest);

            return;
        }

        if ($group instanceof ConditionalNode) {
            // An option set in the first branch holds in the second, one set
            // in the assertion the condition tests ends with it.
            $this->scanRepeats($group->condition, $flags, $rest);
            $this->scanRepeats($group->yes, $flags, $rest);
            $this->scanRepeats($group->no, $this->atoms->flagsAfter($group->yes, $flags), $rest);

            return;
        }

        $content = $group->content;
        if (null !== $content) {
            $this->scanRepeats($content, $flags, $rest);
        }
    }

    /**
     * A repeat of one character, compared with what follows it unless it
     * is possessive or repeated an exact number of times; or a repeated
     * group, written out as PCRE2 writes it: its copies, the optional ones
     * nested in one another, in an atomic group when the repeat is
     * possessive. "*+" and "++" stand in none, unless they repeat a script
     * run, or a group PCRE2 repeats once at most past its minimum.
     *
     * @param list<array{int, NodeInterface, int, int}> $rest what PCRE2 compiles after the repeat, the next item last
     *
     * @throws ModelLimitException
     */
    private function scanRepeat(QuantifierNode $node, int $flags, array $rest): void
    {
        $bounds = $node->bounds;
        $body = $node->node;
        if (!self::isGroup($body)) {
            unset($this->unscanned[spl_object_id($node)]);
            if (null === $bounds || !self::isCompared($node)) {
                return;
            }

            // Naming a class may ask the engine for its set: one compared
            // for the count alone is not named (follows()), nor is "\C".
            $exact = $bounds->min === $bounds->max;
            if ($exact && $body instanceof CharClassNode && null !== ($character = $this->characterName($body, $flags))) {
                if (1 === \strlen($character)) {
                    return;
                }

                $this->counted = false;
            }

            $name = match (true) {
                $exact => null,
                $body instanceof LiteralNode && 1 !== \count(Utf8::decode($body->value, $this->unicode) ?? []) => 'u',
                default => $this->compiledName($body, $flags),
            } ?? '';
            $greedy = !$this->atoms->isLazy($node, $flags);
            $outcome = $this->follows([$name, $body, $flags, $greedy], $rest);
            if ('' !== $name) {
                $id = spl_object_id($node);
                $this->compared[$id] = [$node, $greedy];
                $this->outcomes[$id] = ($this->outcomes[$id] ?? 0) | $outcome;
                $this->runs[$id] = 'A' === $name && ($this->runs[$id] ?? true);
            }

            return;
        }

        // A group without a repeat to read: none of its copies would read
        // anything.
        if (!isset($this->scannedGroups[spl_object_id($node)])) {
            return;
        }

        // PCRE2 compiles a definition once, whatever its repeat.
        if ($body instanceof DefineNode) {
            $this->scanRepeats($body, $flags, $rest);

            return;
        }

        $end = $this->endOf($body);
        $min = $bounds->min ?? 0;
        $max = null === $bounds ? 0 : $bounds->max;
        if (null === $max && self::isRepeatedOnce($body)) {
            $max = $min + 1;
        }

        if (QuantifierType::Possessive === $node->type && (null !== $max || $min > 1 || $body instanceof ScriptRunNode)) {
            $rest[] = [self::NEXT_END, $node, $flags, self::END_ATOMIC];
        }

        // A group allowed no round is compiled once, and skipped.
        if (0 === $max) {
            $this->scanGroup($body, $flags, $rest, $end);

            return;
        }

        $copies = null === $max ? max($min, 1) : $min;
        for ($copy = 0; $copy < $copies; $copy++) {
            $after = $rest;
            if ($copy + 1 < $copies) {
                $after[] = [self::NEXT_COPY, $node, $flags, $copy + 1];
            } elseif (null !== $max && $max > $min) {
                $after[] = [self::NEXT_COPIES, $node, $flags, $max - $min];
            }

            // The last copy of a repeat without bound ends where PCRE2 does
            // not read on, but for "*+" and "++", whose copy it reads past,
            // atomic or not, unless it stops at every end of the group. That
            // of a script run stops there even so, and the atomic group
            // "(*asr:" stands for lies in the copy.
            $last = null === $max && $copy === $copies - 1;
            $this->scanGroup($body, $flags, $after, match (true) {
                !$last, self::END_STOPS === $end, $body instanceof ScriptRunNode && $body->isAtomic => $end,
                QuantifierType::Possessive === $node->type && !$body instanceof ScriptRunNode => self::END_PASSES,
                default => self::END_STOPS,
            });
        }

        // Each optional copy but the last stands in a group of its own with
        // the copies after it: "(?:b){0,3}" is "(?:b(?:b(?:b)?)?)?".
        $optional = null === $max ? 0 : $max - $min;
        for ($copy = 1; $copy <= $optional; $copy++) {
            $after = $rest;
            if ($copy < $optional) {
                $rest[] = [self::NEXT_END, $body, $flags, self::END_PASSES];
                $after = $rest;
                $after[] = [self::NEXT_COPIES, $node, $flags, $optional - $copy];
            }

            $this->scanGroup($body, $flags, $after, $end);
        }
    }

    /**
     * How PCRE2 may leave a repeat of one character by what it compiles
     * after it (compare_opcodes() of pcre2_auto_possess.c, one call of it):
     * LEFT_AS_WRITTEN, MADE_POSSESSIVE, MADE_POSSESSIVE_SHARING, more than
     * one where a comparison is not read. It compares the repeat with each
     * item that reads one character, and goes on past one that may read
     * nothing, past the end of a group, past an optional group and into it,
     * into each alternative of a group, the alternatives but the last and
     * what an optional group skips to in calls of their own. It stops at an
     * item it does not compare, a lookaround, a condition, a script run, the
     * end of a group repeated without bound. At the end of an atomic group a
     * call that entered no group takes the repeat as the last of that group,
     * made possessive, even where an earlier call entered the group: what
     * the call skipped is then read as if it could not be skipped.
     *
     * A repeat with no name is compared for the count alone, as far as the
     * comparison may go: nothing says how PCRE2 leaves it.
     *
     * @param array{string, NodeInterface, int, bool}   $repeat the name of the item repeated (compiledName()), empty for none, the item, the options in force, whether it is greedy
     * @param list<array{int, NodeInterface, int, int}> $rest   what PCRE2 compiles after the repeat, the next item last
     *
     * @throws ModelLimitException
     */
    private function follows(array $repeat, array $rest): int
    {
        $outcome = 0;
        if (++$this->comparisons >= self::MAX_COMPARISONS) {
            if ($this->counted) {
                return self::LEFT_AS_WRITTEN;
            }

            $outcome = self::LEFT_AS_WRITTEN;
        }

        $greedy = $repeat[3];
        $soFar = self::SO_FAR_APART;
        $entered = false;
        while (null !== ($next = array_pop($rest))) {
            if (++$this->compareSteps > self::MAX_COMPARE_STEPS) {
                throw ModelLimitException::outOfModel('Whether PCRE2 makes the repeats of so long a pattern possessive');
            }

            [$kind, $node, $flags, $value] = $next;
            if (self::NEXT_END === $kind) {
                $end = $value & ~self::END_ENTERED;
                if (self::END_PASSES === $end && $greedy) {
                    continue;
                }

                if (self::END_PASSES_CHARACTERS === $end && $greedy && str_starts_with($repeat[0], 'c')) {
                    // One that may be a character or a class, "c|b".
                    if ('c' !== $repeat[0]) {
                        $outcome |= self::LEFT_AS_WRITTEN;
                        $this->counted = false;
                    }

                    continue;
                }

                if (!$greedy || self::END_ATOMIC !== $end || $entered) {
                    return $outcome | self::LEFT_AS_WRITTEN;
                }

                return $outcome | (0 !== ($value & self::END_ENTERED) ? self::MADE_POSSESSIVE_SHARING : self::made($soFar));
            }

            if (self::NEXT_BRANCHES === $kind) {
                $entered = true;
                $branches = $node instanceof AlternationNode ? $node->alternatives : [$node];
                $last = \count($branches) - 1;
                foreach ($branches as $index => $branch) {
                    if ($index === $last) {
                        $rest[] = [self::NEXT_NODE, $branch, $flags, 0];

                        break;
                    }

                    $called = $this->follows($repeat, [...$rest, [self::NEXT_NODE, $branch, $flags, 0]]);
                    $outcome |= $called & self::LEFT_AS_WRITTEN;
                    $soFar = self::goesOn($called, $soFar);
                    if (0 === $soFar) {
                        return $outcome;
                    }

                    $flags = $this->atoms->flagsAfter($branch, $flags);
                }

                continue;
            }

            if (self::NEXT_COPY === $kind || self::NEXT_COPIES === $kind) {
                \assert($node instanceof QuantifierNode && null !== $node->bounds);
                $group = $node->node;
                if (!self::isEntered($group)) {
                    // Copies past the first of the optional ones stand in a
                    // group with it, which PCRE2 skips in a call of its own.
                    if (self::NEXT_COPIES === $kind && $value > 1) {
                        $this->follows($repeat, $rest);
                    }

                    return $outcome | self::LEFT_AS_WRITTEN;
                }

                [$min, $max] = [$node->bounds->min, $node->bounds->max];
                $copies = null === $max ? max($min, 1) : $min;
                $last = self::NEXT_COPY === $kind && null === $max && $value === $copies - 1;
                if (self::NEXT_COPIES === $kind) {
                    // What an optional copy skips to, in a call of its own.
                    $called = $this->follows($repeat, $rest);
                    $outcome |= $called & self::LEFT_AS_WRITTEN;
                    $soFar = self::goesOn($called, $soFar);
                    if (0 === $soFar) {
                        return $outcome;
                    }

                    // The copies after it, in a group with it (scanRepeat()).
                    if ($value > 1) {
                        $rest[] = [self::NEXT_END, $group, $flags, self::END_PASSES | self::END_ENTERED];
                        $rest[] = [self::NEXT_COPIES, $node, $flags, $value - 1];
                    }

                    $rest[] = [self::NEXT_END, $group, $flags, $this->endOf($group) | self::END_ENTERED];
                } elseif ($last && (QuantifierType::Possessive === $node->type || self::mayBeSkipped($group))) {
                    // A possessive copy, or one that may match nothing,
                    // repeated without bound: not compared.
                    return $outcome | self::LEFT_AS_WRITTEN;
                } else {
                    if ($value + 1 < $copies) {
                        $rest[] = [self::NEXT_COPY, $node, $flags, $value + 1];
                    } elseif (null !== $max && $max > $min) {
                        $rest[] = [self::NEXT_COPIES, $node, $flags, $max - $min];
                    }

                    $rest[] = [self::NEXT_END, $group, $flags, ($last ? self::END_STOPS : $this->endOf($group)) | self::END_ENTERED];
                }

                $rest[] = [self::NEXT_BRANCHES, $group->child, $this->atoms->innerFlags($group, $flags), 0];

                continue;
            }

            if ($node instanceof SequenceNode) {
                $states = [];
                foreach ($node->children as $index => $child) {
                    $states[$index] = $flags;
                    $flags = $this->atoms->flagsAfter($child, $flags);
                }

                for ($index = \count($node->children) - 1; $index >= 0; $index--) {
                    $rest[] = [self::NEXT_NODE, $node->children[$index], $states[$index], 0];
                }

                continue;
            }

            // PCRE2 passes over a callout.
            if ($node instanceof CalloutNode || $this->atoms->compilesToNothing($node)) {
                continue;
            }

            if (self::isEntered($node)) {
                $rest[] = [self::NEXT_END, $node, $flags, $this->endOf($node) | self::END_ENTERED];
                $rest[] = [self::NEXT_BRANCHES, $node->child, $this->atoms->innerFlags($node, $flags), 0];

                continue;
            }

            $optional = false;
            $item = $node;
            if ($node instanceof QuantifierNode) {
                $bounds = $node->bounds;
                if (null === $bounds) {
                    return $outcome | self::LEFT_AS_WRITTEN;
                }

                // A character or a reference allowed no round compiles to
                // nothing. A group, a condition, a definition, a script run
                // or a call is compiled, and skipped: PCRE2 stops there.
                if (0 === $bounds->max) {
                    if ($node->node instanceof BackrefNode || AtomReader::isCharacter($node->node)) {
                        continue;
                    }

                    return $outcome | self::LEFT_AS_WRITTEN;
                }

                if (self::isEntered($node->node)) {
                    [$min, $max] = [$bounds->min, $bounds->max];
                    if (QuantifierType::Possessive === $node->type) {
                        // "*+" and "++" are not compared; the other
                        // possessive repeats are an atomic group.
                        if (null === $max && $min < 2) {
                            return $outcome | self::LEFT_AS_WRITTEN;
                        }

                        $rest[] = [self::NEXT_END, $node, $flags, self::END_ATOMIC | self::END_ENTERED];
                        $entered = true;
                    }

                    if (0 === $min && null === $max) {
                        if (self::mayBeSkipped($node->node)) {
                            return $outcome | self::LEFT_AS_WRITTEN;
                        }

                        $called = $this->follows($repeat, $rest);
                        $outcome |= $called & self::LEFT_AS_WRITTEN;
                        $soFar = self::goesOn($called, $soFar);
                        if (0 === $soFar) {
                            return $outcome;
                        }
                    }

                    $rest[] = 0 === $min && null !== $max ? [self::NEXT_COPIES, $node, $flags, $max] : [self::NEXT_COPY, $node, $flags, 0];

                    continue;
                }

                $optional = 0 === $bounds->min;
                $item = $node->node;
                // A group it does not enter, one it may skip or not: the
                // copies of more than one stand in a group, a call in one of
                // its own, which PCRE2 skips in a call of its own.
                if ($optional && null !== $bounds->max && ($item instanceof SubroutineNode || ($bounds->max > 1 && self::isGroup($item) && !$item instanceof DefineNode))) {
                    $this->follows($repeat, $rest);

                    return $outcome | self::LEFT_AS_WRITTEN;
                }
            }

            // Compared for the count alone: whichever item stands there ends
            // the comparison, or may let it go on.
            if ('' === $repeat[0]) {
                if (!$optional) {
                    return $outcome | self::LEFT_AS_WRITTEN;
                }

                $this->counted = false;

                continue;
            }

            $name = $this->compiledName($item, $flags);
            if (null === $name) {
                // What PCRE2 stops at; any other node is not read.
                return $outcome | self::LEFT_AS_WRITTEN | (self::endsComparison($item) ? 0 : self::MADE_POSSESSIVE | self::MADE_POSSESSIVE_SHARING);
            }

            $pair = $this->pair($repeat, $name, $item, $flags);
            $outcome |= 0 !== ($pair & self::PAIR_SHARED) ? self::LEFT_AS_WRITTEN : 0;
            $soFar = (0 !== ($pair & self::PAIR_APART) ? $soFar : 0) | (0 !== ($pair & self::PAIR_APART_SHARING) ? self::SO_FAR_SHARING : 0);
            if (!$optional || 0 === $soFar) {
                return $outcome | self::made($soFar);
            }
        }

        // The end of the pattern.
        return $outcome | ($greedy ? self::made($soFar) : self::LEFT_AS_WRITTEN);
    }

    /**
     * Whether the comparison enters the group, from before it: neither a
     * lookaround nor what "(*scs:" scans, nor a condition, a definition or
     * a script run.
     *
     * @phpstan-assert-if-true GroupNode $node
     */
    private static function isEntered(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && GroupType::ScanSubstring !== $node->type && !AtomReader::isLookaround($node);
    }

    /**
     * Whether the comparison ends at the node, which PCRE2 compiles to a
     * code it does not compare: a group it does not enter, a reference, a
     * call, an assertion, a verb, "\K", "\C".
     */
    private static function endsComparison(NodeInterface $node): bool
    {
        return self::isGroup($node) || $node instanceof BackrefNode || $node instanceof SubroutineNode
            || $node instanceof AnchorNode || $node instanceof AssertionNode || $node instanceof KeepNode
            || $node instanceof PcreVerbNode || $node instanceof LimitMatchNode || $node instanceof CharTypeNode;
    }

    /**
     * Whether PCRE2 writes the last copy of the group, repeated without
     * bound, in the form it gives a group that may match nothing, which it
     * does not compare: any group but an atomic one.
     */
    private static function mayBeSkipped(GroupNode $group): bool
    {
        return GroupType::Atomic !== $group->type && self::nullable($group->child, true);
    }

    /**
     * The repeat made possessive, as the items read so far allow.
     */
    private static function made(int $soFar): int
    {
        return (0 !== ($soFar & self::SO_FAR_APART) ? self::MADE_POSSESSIVE : 0) | (0 !== ($soFar & self::SO_FAR_SHARING) ? self::MADE_POSSESSIVE_SHARING : 0);
    }

    /**
     * How the comparison goes on after a call of its own made the repeat
     * possessive: as before, or sharing a character once the call did.
     */
    private static function goesOn(int $called, int $soFar): int
    {
        return (0 !== ($called & self::MADE_POSSESSIVE) ? $soFar : 0) | (0 !== ($called & self::MADE_POSSESSIVE_SHARING) ? self::SO_FAR_SHARING : 0);
    }

    /**
     * How PCRE2 reads past the end of the group (follows()): a lookbehind
     * that holds a repeat it compares varies in length, and PCRE2 does not
     * read past its end, nor past that of a non-atomic lookaround. Nor does
     * it read past the end of a capturing group of a pattern that holds a
     * call, whether it calls that group or not. It reads past the end of a
     * script run from a repeat of a character alone, and "(*asr:" is an
     * atomic group in one. The end of a branch of a condition, or of a
     * definition, it passes.
     */
    private function endOf(GroupNode|ConditionalNode|DefineNode|ScriptRunNode $group): int
    {
        if ($group instanceof ScriptRunNode) {
            return $group->isAtomic ? self::END_ATOMIC : self::END_PASSES_CHARACTERS;
        }

        if (!$group instanceof GroupNode) {
            return self::END_PASSES;
        }

        return match ($group->type) {
            GroupType::Atomic => self::END_ATOMIC,
            GroupType::LookaheadPositive, GroupType::LookaheadNegative => '*' === $group->flags ? self::END_STOPS : self::END_ATOMIC,
            GroupType::LookbehindPositive, GroupType::LookbehindNegative => self::END_STOPS,
            GroupType::Capturing, GroupType::Named => $this->calls ? self::END_STOPS : self::END_PASSES,
            default => self::END_PASSES,
        };
    }

    /**
     * How PCRE2 compiles an item that reads one character, named as
     * PossessivePairs names it; null for an item PCRE2 does not compare.
     * Under u, or "(*UCP)", "\d", "\s" and "\w" are properties; a class of
     * one character is that character; a class of characters below 256 is
     * a bitmap, but a refused one under u; any other class is not read, nor
     * a case property under i, its name written loosely or not, which PCRE2
     * reads as the cased letters, nor a type under an ASCII option and u.
     */
    private function compiledName(NodeInterface $node, int $flags): ?string
    {
        return match (true) {
            $node instanceof LiteralNode, $node instanceof CharLiteralNode, $node instanceof ControlCharNode => 'c',
            $node instanceof CharClassNode => $this->className($node, $flags),
            $node instanceof DotNode => 0 !== ($flags & AtomReader::DOT_ALL) ? 'A' : '.',
            $node instanceof CharTypeNode => match ($node->value) {
                'd', 'D', 's', 'S', 'w', 'W' => match (true) {
                    !$this->atoms->readsProperties => $node->value,
                    0 !== ($flags & AtomReader::ASCII_ALL) => 'u',
                    default => ['d' => 'pC:Nd', 'D' => 'PC:Nd', 's' => 'pS:', 'S' => 'PS:', 'w' => 'pW:', 'W' => 'PW:'][$node->value],
                },
                'h', 'H', 'v', 'V', 'R', 'X' => $node->value,
                'N' => '.',
                default => null,
            },
            $node instanceof UnicodePropNode => 0 !== ($flags & AtomReader::CASELESS) && \in_array(PossessivePairs::looseName(trim($node->prop, '{}')), ['lu', 'll', 'lt'], true)
                ? 'u'
                : PossessivePairs::property(trim($node->prop, '{}'), false),
            $node instanceof ExtendedCharClassNode => '?',
            $node instanceof AnchorNode => '$' === $node->value ? (0 !== ($flags & AtomReader::MULTILINE) ? 'M' : '$') : null,
            $node instanceof AssertionNode => 'z' === $node->value || 'Z' === $node->value ? $node->value : null,
            default => null,
        };
    }

    /**
     * How PCRE2 compiles a class (compiledName()): one of every character
     * as the dot under s, from the release that does; the two names it may
     * have, "c|b", where it is not told whether PCRE2 makes it a character.
     */
    private function className(CharClassNode $node, int $flags): string
    {
        if (SearchCostProver::compilesToAnyCharacter($node, $this->atoms->charSet($node, $flags), $this->unicode, 0 !== ($flags & AtomReader::CASELESS), $this->atoms->readsProperties, $this->target ?? PcreTarget::runtime())) {
            return 'A';
        }

        $character = $this->characterName($node, $flags) ?? '';
        if (1 === \strlen($character) || null === $this->atoms->directClass($node)) {
            return '' === $character ? '?' : $character;
        }

        $set = $this->atoms->charSet($node, $flags);

        return $character.(($node->isNegated && $this->unicode) || ($set->ranges[\count($set->ranges) - 1][1] ?? 0) > 0xFF ? '?' : 'b');
    }

    /**
     * The name of a class PCRE2 compiles as a character: "c" for one that
     * holds one character, written once, "[a]" or "[a-a]", and "n" for a
     * refused one, "[^a]"; "c" too for a letter and its other case, "[aA]",
     * which it reads caselessly, but not for "[kK]" and "[sS]", letters of
     * three cases, without r; "c|" where the tables of a locale, or a letter
     * past ASCII, decide. Null for any other class: "[aa]" is one, and so
     * are "[^aA]" and "[^aa]". No set is asked of the engine.
     */
    private function characterName(CharClassNode $node, int $flags): ?string
    {
        $members = $node->expression instanceof AlternationNode ? \count($node->expression->alternatives) : 1;
        $direct = $members > 2 ? null : $this->atoms->directClass($node);
        if (null === $direct) {
            return null;
        }

        $ranges = ($node->isNegated ? CharSet::universe($this->unicode)->subtract($direct) : $direct)->ranges;
        $characters = [];
        foreach ($ranges as [$from, $to]) {
            if ($to - $from > 1) {
                return null;
            }

            $characters[$from] = $from;
            $characters[$to] = $to;
        }

        if (1 === $members) {
            return 1 === \count($characters) ? ($node->isNegated ? 'n' : 'c') : null;
        }

        // Two members that hold two characters hold one each, but for "a"
        // and "a-b", which are no two cases of a letter.
        if ($node->isNegated || 2 !== \count($characters)) {
            return null;
        }

        [$first, $second] = array_values($characters);
        if ($this->atoms->readsCaseByLocale || ($second > 0x7F && ($this->unicode || $this->atoms->readsProperties))) {
            return 'c|';
        }

        if ($first < 0x41 || $first > 0x5A || $second !== $first + 0x20) {
            return null;
        }

        return 0 === ($flags & AtomReader::RESTRICT) && (0x4B === $first || 0x53 === $first) ? null : 'c';
    }

    /**
     * How PCRE2 compares the repeat with an item that reads one character
     * (PossessivePairs): whether it finds a character in both, by what the
     * two read where it compares that, and whether a character is in both
     * where it finds them apart; each way where one of the two has two
     * names (className()).
     *
     * @param array{string, NodeInterface, int, bool} $repeat
     */
    private function pair(array $repeat, string $name, NodeInterface $item, int $flags): int
    {
        $pair = 0;
        foreach (explode('|', $repeat[0]) as $repeated) {
            foreach (explode('|', $name) as $next) {
                $pair |= $this->namedPair([$repeated, $repeat[1], $repeat[2], $repeat[3]], $next, $item, $flags);
            }
        }

        // A comparison not read may end where the count goes on.
        if (self::PAIR_SHARED !== $pair && 0 !== ($pair & self::PAIR_SHARED)) {
            $this->counted = false;
        }

        return $pair;
    }

    /**
     * How PCRE2 compares the two under one name each (pair()).
     *
     * @param array{string, NodeInterface, int, bool} $repeat
     */
    private function namedPair(array $repeat, string $name, NodeInterface $item, int $flags): int
    {
        $verdict = PossessivePairs::compare($repeat[0], $name, $this->refusedApart ??= !($this->target ?? PcreTarget::runtime())->supports(PcreFeature::RefusedPropertiesOfOneKindShareACharacter));
        if (PossessivePairs::SHARED === $verdict) {
            return self::PAIR_SHARED;
        }

        $apart = $this->sharesCharacter($repeat, $name, $item, $flags, false) ? self::PAIR_APART_SHARING : self::PAIR_APART;

        return match ($verdict) {
            PossessivePairs::APART => $apart,
            PossessivePairs::COMPARED => $this->sharesCharacter($repeat, $name, $item, $flags, true) ? self::PAIR_SHARED : $apart,
            PossessivePairs::UNREAD_APART => self::PAIR_APART === $apart ? self::PAIR_SHARED | $apart : self::PAIR_SHARED,
            default => self::PAIR_SHARED | $apart,
        };
    }

    /**
     * Whether the repeat and the item read a character in common: as they
     * match, or as PCRE2 compares them, where "\w" is a letter, a digit or
     * the underscore beside a property, and a character of 255 is none
     * beside "\w" without u.
     *
     * @param array{string, NodeInterface, int, bool} $repeat
     *
     * @throws ModelLimitException
     */
    private function sharesCharacter(array $repeat, string $name, NodeInterface $item, int $flags, bool $compared): bool
    {
        if ('z' === $name) {
            return false;
        }

        // Each item is compared with every repeat before it: its set is
        // asked once.
        $set = $this->comparedSets[$repeat[0].':'.spl_object_id($repeat[1]).':'.$repeat[2].':'.(int) $compared] ??= $this->comparedCharacters($repeat[0], $repeat[1], $repeat[2], $compared);
        $other = $this->comparedSets[$name.':'.spl_object_id($item).':'.$flags.':'.(int) $compared] ??= $this->comparedCharacters($name, $item, $flags, $compared);
        if ($compared && (('c' === $repeat[0] && 'w' === $name) || ('w' === $repeat[0] && 'c' === $name))) {
            $other = $other->subtract(CharSet::single(0xFF));
        }

        return !$set->intersect($other)->isEmpty();
    }

    /**
     * The characters an item reads, as it matches, or as PCRE2 compares it
     * (sharesCharacter()): those of its first character for a literal.
     *
     * @throws ModelLimitException
     */
    private function comparedCharacters(string $name, NodeInterface $node, int $flags, bool $compared): CharSet
    {
        // PCRE2 compares an end of the subject or of a line with the
        // vertical spaces, which "\R" reads; the end stands before a line
        // feed alone.
        if ('$' === $name || 'Z' === $name || 'M' === $name || 'R' === $name) {
            $set = CharSet::empty();
            foreach ($compared || 'R' === $name ? AtomReader::NEWLINES : [0x0A] as $codePoint) {
                $set = $codePoint > ($this->unicode ? 0x10FFFF : 0xFF) ? $set : $set->union(CharSet::single($codePoint));
            }

            return $set;
        }

        if ($compared && ('pW:' === $name || 'PW:' === $name)) {
            $word = $this->atoms->query('[\p{L}\p{N}_]', $flags);

            return 'p' === $name[0] ? $word : CharSet::universe($this->unicode)->subtract($word);
        }

        return $node instanceof LiteralNode ? $this->atoms->characterSet((Utf8::decode($node->value, $this->unicode) ?? [])[0] ?? 0, $flags) : $this->atoms->charSet($node, $flags);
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
        if (!$this->endsAtTheUnread) {
            return $this->modelled($node, $next, $flags, $pnfa, $search);
        }

        [$captured, $copies] = [$this->captured, $this->copies];

        try {
            return $this->modelled($node, $next, $flags, $pnfa, $search);
        } catch (ModelLimitException $limit) {
            if ($limit->budgetExceeded) {
                throw $limit;
            }
        }

        [$this->captured, $this->copies] = [$captured, $copies];
        [$this->offset, $this->end] = [$node->getStartPosition(), $node->getEndPosition()];
        $this->unread[$this->offset] ??= \sprintf('construct at offset %d not read', $this->offset);
        $first = $this->groups->first($node, $flags);

        return null === $first ? $pnfa->final : $this->char($pnfa, $first, $pnfa->final);
    }

    private function modelled(NodeInterface $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $this->offset = $node->getStartPosition();
        $this->end = $node->getEndPosition();

        return match (true) {
            $node instanceof SequenceNode => $this->sequence($node, $next, $flags, $pnfa, $search),
            $node instanceof AlternationNode && null !== ($union = $this->atoms->readAsUnion($node)) => $this->char($pnfa, $union, $next),
            $node instanceof AlternationNode => $this->alternation($node, $next, $flags, $pnfa, $search),
            $node instanceof GroupNode => $this->group($node, $next, $flags, $pnfa, $search),
            $node instanceof QuantifierNode => $this->quantifier($node, $next, $flags, $pnfa, $search),
            $node instanceof LiteralNode => $this->literal($node, $next, $flags, $pnfa),
            $node instanceof AnchorNode, $node instanceof AssertionNode => $this->anchor($node, $next, $flags, $pnfa),
            $this->refusesEmpty && 0 === $search && $node instanceof KeepNode => $pnfa->keep($next),
            // "(?(DEFINE)...)" is read where it is called only.
            $node instanceof KeepNode, $node instanceof CommentNode, $node instanceof DefineNode => $next,
            $node instanceof BackrefNode => $this->reference($node, $next, $flags, $pnfa),
            $node instanceof ConditionalNode && $node->condition instanceof BackrefNode => $this->branch($node, $node->condition, $next, $flags, $pnfa, $search),
            $node instanceof SubroutineNode => $this->call($node, $next, $pnfa, $search),
            // An option the pattern opens with, which reads nothing: no other
            // node ends inside their run.
            0 !== $this->startEnd && $node->getEndPosition() <= $this->startEnd => $next,
            $this->atoms->readsLineCharacter($node, $flags) => $this->lineCharacter($pnfa, $next),
            $node instanceof CharTypeNode && 'R' === $node->value => $this->newlineSequence($pnfa, $next),
            default => $this->char($pnfa, $this->atoms->charSet($node, $flags), $next),
        };
    }

    private function sequence(SequenceNode $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $states = [];
        foreach ($node->children as $child) {
            $states[] = $flags;
            $flags = $this->atoms->flagsAfter($child, $flags);
        }

        return $this->inOrder($node->children, $states, $next, $pnfa, $search);
    }

    /**
     * The children one after the other: up to the first one that holds a
     * group a later one refers to, where that child reads a few texts only,
     * then each of those texts with its own copy of what follows it.
     *
     * @param list<NodeInterface> $children
     * @param list<int>           $states   the options in force before each child
     * @param int                 $from     the child to start from: the ones before it are read already
     *
     * @throws ModelLimitException
     */
    private function inOrder(array $children, array $states, int $next, Pnfa $pnfa, int $search, int $from = 0): int
    {
        $end = \count($children);
        for ($index = $from; $index < $end; $index++) {
            $child = $children[$index];
            $numbers = $this->groups->readAfter($children, $index);
            $texts = [] === $numbers ? null : $this->groups->texts($child, $states[$index]);
            if (null === $texts) {
                continue;
            }

            // Of what the groups read, the texts of these alone change: the
            // whole list, kept for each of a row of groups, would hold its
            // square.
            $captured = array_intersect_key($this->captured, array_flip($numbers));
            $copies = $this->copies;
            $this->copies *= \count($texts);
            if ($this->copies > self::MAX_COPIES) {
                throw ModelLimitException::outOfModel('What follows groups that read many texts');
            }

            $entries = [];
            foreach ($texts as [$text, $read]) {
                foreach ($numbers as $number) {
                    // PCRE keeps what an earlier round read.
                    if (!isset($read[$number]) && $this->repeated) {
                        throw ModelLimitException::outOfModel('A reference to a group a round leaves out');
                    }

                    $this->captured[$number] = $read[$number] ?? null;
                }

                $entry = $this->inOrder($children, $states, $next, $pnfa, $search, $index + 1);
                [$this->offset, $this->end] = [$child->getStartPosition(), $child->getEndPosition()];
                foreach (array_reverse($text) as $set) {
                    $entry = $this->char($pnfa, $set, $entry);
                }

                $entries[] = $entry;
            }

            foreach ($numbers as $number) {
                unset($this->captured[$number]);
            }
            $this->captured += $captured;
            $this->copies = $copies;
            $next = 1 === \count($entries) ? $entries[0] : $pnfa->epsilon($entries);
            $end = $index;

            break;
        }

        [$children, $states] = $this->normalized(\array_slice($children, $from, $end - $from), \array_slice($states, $from, $end - $from));
        for ($index = \count($children) - 1; $index >= 0; $index--) {
            $next = $this->node($children[$index], $next, $states[$index], $pnfa, $search);
        }

        return $next;
    }

    /**
     * What the call runs, read where the call stands, for a build that ends
     * at what it does not read: a call inside it, of a recursion above all,
     * is not read in turn. Nor is a reference there to a group outside it.
     * What the engine makes of a call changes with its release, so only one
     * for the release that runs is read, whose engine can be asked.
     *
     * @throws ModelLimitException
     */
    private function call(SubroutineNode $node, int $next, Pnfa $pnfa, int $search): int
    {
        $running = PcreTarget::runtime()->pcreVersion;
        $called = $this->endsAtTheUnread && !$this->calling && $running === ($this->target->pcreVersion ?? $running) ? $this->groups->readAgainBy($node) : [];
        if (1 !== \count($called)) {
            throw ModelLimitException::outOfModel('The node SubroutineNode');
        }

        [$captured, $this->captured, $this->calling] = [$this->captured, [], true];

        try {
            return $this->node($called[0][0], $next, $called[0][1], $pnfa, $search);
        } finally {
            [$this->captured, $this->calling] = [$captured, false];
        }
    }

    /**
     * What the group read, read again, in either case under i; nothing it
     * reads where the group was left out.
     *
     * @throws ModelLimitException
     */
    private function reference(BackrefNode $node, int $next, int $flags, Pnfa $pnfa): int
    {
        $text = $this->textOf($node, 'A reference to');
        if (null === $text) {
            return $pnfa->epsilon();
        }

        foreach (array_reverse($text) as $set) {
            $again = $this->atoms->characterSet($set->ranges[0][0], $flags);
            // Read in either case, then in the one case it was given; or in
            // one, by the tables of a locale.
            if ($set->key() !== $again->key() && ($this->atoms->readsCaseByLocale || $set->ranges[0][0] !== $set->ranges[\count($set->ranges) - 1][1])) {
                throw ModelLimitException::outOfModel('A reference that reads another case than its group');
            }

            $next = $this->char($pnfa, $again, $next);
        }

        return $next;
    }

    /**
     * The branch a condition on a group takes where the group took part in
     * the match, or left out. An option set in the first holds in the second.
     *
     * @throws ModelLimitException
     */
    private function branch(ConditionalNode $node, BackrefNode $group, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        return null === $this->textOf($group, 'A condition on')
            ? $this->node($node->no, $next, $this->atoms->flagsAfter($node->yes, $flags), $pnfa, $search)
            : $this->node($node->yes, $next, $flags, $pnfa, $search);
    }

    /**
     * What the group read where the node stands, null where it was left out.
     *
     * @throws ModelLimitException
     *
     * @return list<CharSet>|null
     */
    private function textOf(BackrefNode $node, string $what): ?array
    {
        $number = $this->groups->numberReadBy($node);
        if (null === $number || !\array_key_exists($number, $this->captured)) {
            throw ModelLimitException::outOfModel($what.' a group that may read many texts');
        }

        return $this->captured[$number];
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
            // Nor is a group one of a group that holds another such repeat.
            $texts[$index] = self::isZeroWidth($child) || $this->repeatsUnboundedly($child) || isset($this->possessedRepeats[spl_object_id($child)]) ? null : $states[$index].':'.$this->possessedIn($child).':'.$this->atoms->text($child);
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
     * How far from the start of the node each repeat in it read as
     * possessive starts: "(?:a?)" twice before "(?:b)?+" is written alike,
     * and PCRE2 makes the second repeat alone possessive.
     */
    private function possessedIn(NodeInterface $node): string
    {
        $start = $node->getStartPosition();
        $end = $node->getEndPosition();
        // The first one that starts in the node.
        [$low, $high] = [0, \count($this->possessedAt)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->possessedAt[$middle] < $start) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $offsets = '';
        for (; isset($this->possessedAt[$low]) && $this->possessedAt[$low] < $end; $low++) {
            $offsets .= ($this->possessedAt[$low] - $start).',';
        }

        return $offsets;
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
            $flags = $this->atoms->flagsAfter($alternative, $flags);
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
                if ($this->atoms->isBareOptionSetting($node)) {
                    return $next;
                }

                return $this->node($node->child, $next, $this->atoms->innerFlags($node, $flags), $pnfa, $search);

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
                $union = $this->atoms->unionOf($node->child, $flags);
                if (null !== $union) {
                    return $this->char($pnfa, $union, $next);
                }

                $child = AtomReader::unwrap($node->child);
                // A first alternative allowed no round at all always matches:
                // the group commits to it, and never tries the others.
                if ($child instanceof AlternationNode) {
                    $first = AtomReader::unwrap($child->alternatives[0]);
                    if ($first instanceof QuantifierNode && 0 === ($first->bounds->min ?? 1)) {
                        $child = $first;
                    }
                }

                if ($child instanceof QuantifierNode && null !== ($this->atoms->runSet($child->node, $flags) ?? $this->atoms->unionOf($child->node, $flags) ?? $this->atoms->nestedRun($child, $flags))) {
                    if (!$this->atoms->isLazy($child, $flags)) {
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
        // PCRE2 repeats a lookaround at most once past its minimum: "(?=a)+"
        // is "(?=a){1,2}", two ways on to what follows at one place.
        if (null === $max && $node->node instanceof GroupNode && AtomReader::isLookaround($node->node)) {
            $max = $min + 1;
        }

        // A count of a body that reads no character, "(?=\w){2}", tests one
        // place as many times: its copies share no input, and stand one
        // after the other as written, the optional ones each one more way
        // on. A loop in the body, which may run once or not at all at that
        // place, is left out.
        $tests = null !== $max && $max > 1 && ($min === $max || $max <= $this->boundedRepeatCutoff) && Nullability::readsNoCharacter($node->node) && !self::holdsUnboundedRepeat($node->node);
        if (null !== $max && $max > 1 && !$tests) {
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
        $greedy = $possessive || !$this->atoms->isLazy($node, $flags);
        // A bounded possessive repeat of a group a repeat of one character
        // may stand before is kept with every way through it (keptWhole()),
        // and so is a bounded repeat read as unbounded: as a possessive run
        // it would read on past the bound, where the engine stops and leaves
        // the rest to what follows.
        $exact = $possessive && !($abstracted ?? false) && !(null !== $bounds->max && $this->keptWhole($node, $node));

        // A possessive run of one character set leaves only before a
        // character outside the set: the one way PCRE reads it.
        $run = $exact ? $this->atoms->runSet($node->node, $flags) ?? $this->atoms->unionOf($node->node, $flags) : null;
        $body = $node->node;
        // So does a possessive repeat of a greedy run, "(?:a+)++": its first
        // way out reads the longest run, the one it commits to.
        $nested = $exact && null === $run ? $this->atoms->nestedRun($node, $flags) : null;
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
                return $this->repeat($node, $body, $min, $max, $next, $leave, $greedy, $flags, $pnfa, $search);
            } finally {
                $this->approximating--;
                self::keepWhole($pnfa, $first);
            }
        }

        return $this->repeat($node, $body, $min, $max, $next, $leave, $greedy, $flags, $pnfa, $search);
    }

    /**
     * @param QuantifierNode $node the repeat as the pattern writes it, whose place its loop keeps
     */
    private function repeat(QuantifierNode $node, NodeInterface $body, int $min, ?int $max, int $next, int $leave, bool $greedy, int $flags, Pnfa $pnfa, int $search): int
    {
        $repeated = $this->repeated;
        $this->repeated = $repeated || null === $max || $max > 1;

        try {
            return $this->copies($node, $body, $min, $max, $next, $leave, $greedy, $flags, $pnfa, $search);
        } finally {
            $this->repeated = $repeated;
        }
    }

    /**
     * @param QuantifierNode $node as for repeat()
     */
    private function copies(QuantifierNode $node, NodeInterface $body, int $min, ?int $max, int $next, int $leave, bool $greedy, int $flags, Pnfa $pnfa, int $search): int
    {
        if (null === $max) {
            $entry = $this->loop($body, $next, $leave, 0 === $min, $greedy, $flags, $pnfa, $search, $node);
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
        $body = AtomReader::unwrap($body);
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
        $node = AtomReader::unwrap($node);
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
        $item = AtomReader::unwrap($item);
        if ($item instanceof GroupNode && GroupType::Atomic === $item->type) {
            return $this->atomicStart($item, $flags);
        }

        if (!$item instanceof QuantifierNode) {
            $set = $this->atoms->runSet($item, $flags) ?? $this->atoms->unionOf($item, $flags);

            return null === $set ? null : [$set, false];
        }

        $bounds = $item->bounds;
        if (null === $bounds || $this->atoms->isLazy($item, $flags)) {
            return null;
        }

        $set = $this->atoms->runSet($item->node, $flags) ?? $this->atoms->unionOf($item->node, $flags);
        if (null !== $set) {
            return [$set, 0 === $bounds->min || 0 === $bounds->max];
        }

        $nested = $this->atoms->nestedRun($item, $flags);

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
        $union = $this->atoms->unionOf($node->child, $flags);
        if (null !== $union) {
            return [$union, false];
        }

        $child = AtomReader::unwrap($node->child);
        if ($child instanceof QuantifierNode && null !== $child->bounds && $this->atoms->isLazy($child, $flags)) {
            $set = $this->atoms->runSet($child->node, $flags) ?? $this->atoms->unionOf($child->node, $flags);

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
                $item = AtomReader::unwrap($items[$index]);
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
     * it is ambiguous. A body of one character never is, nor "\R".
     */
    private function repeatsAmbiguously(NodeInterface $body, int $flags): bool
    {
        $atom = AtomReader::unwrap($body);
        if (null !== $this->atoms->runSet($body, $flags) || ($atom instanceof CharTypeNode && 'R' === $atom->value)) {
            return false;
        }

        if (self::holdsLookaround($body)) {
            return true;
        }

        [$offset, $end] = [$this->offset, $this->end];
        $loop = new Pnfa($this->unicode, $this->budget, $body);
        $loop->start = $this->loop($body, $loop->final, $loop->final, false, true, $flags, $loop, -1);
        [$this->offset, $this->end] = [$offset, $end];

        return (new AmbiguityFinder(new ItemAutomaton($loop, $this->budget, [ItemAutomaton::CONTEXT_START]), $this->budget))->isAmbiguous();
    }

    private static function holdsLookaround(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && AtomReader::isLookaround($node)) {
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
     * Whether the node can match the empty string: a condition and a script
     * run may, as the model reads them. As PCRE2 tells it when it compiles
     * the node, a condition may where a branch of it may, and a script run
     * where what it holds may.
     */
    private static function nullable(NodeInterface $node, bool $compiled = false): bool
    {
        return match (true) {
            $node instanceof LiteralNode => '' === $node->value,
            $node instanceof SequenceNode => array_reduce($node->children, static fn (bool $all, NodeInterface $child): bool => $all && self::nullable($child, $compiled), true),
            $node instanceof AlternationNode => array_reduce($node->alternatives, static fn (bool $any, NodeInterface $child): bool => $any || self::nullable($child, $compiled), false),
            $node instanceof GroupNode => \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::BranchReset, GroupType::Atomic, GroupType::InlineFlags], true)
                ? self::nullable($node->child, $compiled)
                : true,
            $compiled && $node instanceof ConditionalNode => self::nullable($node->yes, true) || self::nullable($node->no, true),
            $compiled && $node instanceof ScriptRunNode && null !== $node->content => self::nullable($node->content, true),
            $node instanceof QuantifierNode => 0 === ($node->bounds->min ?? 0) || self::nullable($node->node, $compiled),
            $node instanceof AnchorNode, $node instanceof AssertionNode, $node instanceof KeepNode, $node instanceof CommentNode => true,
            $node instanceof CharLiteralNode, $node instanceof ControlCharNode, $node instanceof CharClassNode, $node instanceof CharTypeNode,
            $node instanceof DotNode, $node instanceof UnicodePropNode, $node instanceof ExtendedCharClassNode => false,
            default => true,
        };
    }

    private function char(Pnfa $pnfa, CharSet $set, int $next): int
    {
        $state = $pnfa->char($set, $next, $this->offset);
        $pnfa->places[$state] = [$this->offset, $this->end];
        if ($this->approximating > 0 || $this->atoms->isAnyCharacter($set)) {
            $pnfa->approximated[$state] = true;
        }

        return $state;
    }

    /**
     * Every bounded repeat past the cutoff, once each, in the order written,
     * known before any state is built: the list holds even when the budget
     * stops the build.
     *
     * On the way, the repeats PCRE2 compares with what follows them are
     * listed, for the scan to meet (scanRepeat()). Each repeated group that
     * holds one is marked: the copies of any other are not scanned. The
     * references are listed.
     */
    private function collectAbstractions(NodeInterface $node): void
    {
        if ($node instanceof BackrefNode) {
            $this->references[] = $node;
        }

        $this->calls = $this->calls || $node instanceof SubroutineNode;
        // "(?(R)" asks whether a recursion runs, and calls nothing.
        if ($node instanceof ConditionalNode && $node->condition instanceof SubroutineNode) {
            $this->collectAbstractions($node->yes);
            $this->collectAbstractions($node->no);

            return;
        }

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

            if (self::isGroup($node->node)) {
                $listed = \count($this->unscanned);
                $this->collectAbstractions($node->node);
                if (\count($this->unscanned) > $listed) {
                    $this->scannedGroups[spl_object_id($node)] = true;
                }

                return;
            }

            if (self::isCompared($node)) {
                $this->unscanned[spl_object_id($node)] = $node;
                $this->varies = $this->varies || $bounds?->min !== $bounds?->max;
            }
        }

        foreach ($node->getChildren() as $child) {
            $this->collectAbstractions($child);
        }
    }

    /**
     * An unbounded loop over one copy of the body. An iteration that read
     * nothing ends the loop, as in PCRE. A loop is numbered before its body
     * is built: a loop inside it has a higher number.
     *
     * @param QuantifierNode|null $repeat the repeat the loop is made of, whose place it keeps; none for a loop the model builds for itself
     */
    private function loop(NodeInterface $body, int $next, int $leave, bool $optional, bool $greedy, int $flags, Pnfa $pnfa, int $search, ?QuantifierNode $repeat = null): int
    {
        $loop = $this->loops++;
        if ($this->abstractedLoop) {
            $pnfa->abstractedLoops[$loop] = true;
            $this->abstractedLoop = false;
        }

        if (null !== $repeat) {
            $pnfa->loopSpans[$loop] = [$repeat->getStartPosition(), $repeat->getEndPosition()];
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

        // Written as it reads, each character has a place of its own.
        $end = $this->end;
        $asRead = $end - $this->offset === \strlen($node->value);
        for ($index = \count($characters) - 1; $index >= 0; $index--) {
            $next = $this->char($pnfa, $this->atoms->characterSet($characters[$index], $flags), $next);
            if ($asRead) {
                $start = $end - \strlen(Utf8::encode([$characters[$index]], $this->unicode));
                $pnfa->places[$next] = [$start, $end];
                $end = $start;
            }
        }

        return $next;
    }

    private function anchor(AnchorNode|AssertionNode $node, int $next, int $flags, Pnfa $pnfa): int
    {
        // Under another convention a newline is not the line feed these read.
        if ('' !== $this->atoms->newline && $this->readsNewline($node->value, $flags)) {
            throw ModelLimitException::outOfModel(\sprintf('The anchor %s under %s', 'Z' === $node->value ? '\\Z' : $node->value, $this->atoms->newline));
        }

        $none = CharSet::empty();

        return match ($node->value) {
            '^' => 0 !== ($flags & AtomReader::MULTILINE) ? $pnfa->lineStart($next) : $pnfa->start($next),
            'A' => $pnfa->start($next),
            'G' => $pnfa->continuation($next),
            '$' => match (true) {
                0 !== ($flags & AtomReader::MULTILINE) => $pnfa->peek(CharSet::single(0x0A), true, $next),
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
        $multiline = 0 !== ($flags & AtomReader::MULTILINE);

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
        $set = $this->atoms->query('\\w', $flags);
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

    /**
     * "\R": a carriage return and the line feed after it, read as one, or
     * one newline alone, which a carriage return is where no line feed
     * follows it. PCRE2 never gives back the line feed alone.
     */
    private function newlineSequence(Pnfa $pnfa, int $next): int
    {
        $feed = CharSet::single(0x0A);
        $return = CharSet::single(0x0D);

        return $pnfa->epsilon([
            $this->char($pnfa, $return, $this->char($pnfa, $feed, $next)),
            $this->char($pnfa, $return, $pnfa->peek(CharSet::universe($this->unicode)->subtract($feed), true, $next)),
            $this->char($pnfa, $this->atoms->newlines()->subtract($return), $next),
        ]);
    }
}
