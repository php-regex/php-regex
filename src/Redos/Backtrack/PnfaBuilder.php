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

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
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
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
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
     * varies). END_ENTERED marks a group the comparison entered, not one
     * the repeat stands in.
     */
    private const END_PASSES = 0;

    private const END_ATOMIC = 1;

    private const END_STOPS = 2;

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
     * The characters PCRE2 takes "$", "\Z" and "\R" to read beside a
     * repeat: the vertical spaces.
     */
    private const NEWLINES = [0x0A, 0x0B, 0x0C, 0x0D, 0x85, 0x2028, 0x2029];

    /**
     * The texts read at most of a group a reference reads again, and the
     * copies at most of what follows such groups, one in another.
     */
    private const MAX_TEXTS = 8;

    private const MAX_COPIES = 32;

    /**
     * @var list<Pnfa>
     */
    private array $searches = [];

    /**
     * @var list<BackrefNode>
     */
    private array $references = [];

    /**
     * @var array<int, int|null> the number of the group each reference reads,
     *                           null for more than one or none, by object id
     */
    private array $referenced = [];

    /**
     * @var list<array{int, int, int}> the number of a group a reference
     *                                 reads, where the group starts and
     *                                 where the reference does
     */
    private array $readAgain = [];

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
     * The options in force at the start of the pattern.
     */
    private int $options = 0;

    /**
     * @var array<int, string> the constructs read as the end, by offset
     */
    private array $unread = [];

    /**
     * @var array<string, CharSet|null> what each of them may read first, by
     *                                  object id and options in force
     */
    private array $firsts = [];

    /**
     * Whether what a call or a reference reads first is being read.
     */
    private bool $readingFirst = false;

    /**
     * The groups of the pattern, read once a call or a reference needs them.
     */
    private ?GroupIndex $groups = null;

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

    /**
     * @var array<int, CharSet> the alternations read as one character of the
     *                          union of their branches, by node
     */
    private array $unions = [];

    /**
     * @var array<int, CharSet|null> the set of each class directClass() read,
     *                               by object id
     */
    private array $directClasses = [];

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
     * How many repeats of one character the scan reads, counted before it
     * (collectAbstractions()): none, and the pattern is not scanned.
     */
    private int $scannedRepeats = 0;

    /**
     * @var array<int, true> the repeated groups that hold such a repeat, by
     *                       object id: the copies of any other are not
     *                       scanned (scanRepeat())
     */
    private array $scannedGroups = [];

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

    /**
     * Whether "\R" reads "\r\n", "\r" and "\n" only.
     */
    private readonly bool $anyCrlfBreaks;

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
        $breaks = array_values(array_intersect($options, ['BSR_ANYCRLF', 'BSR_UNICODE']));
        $this->anyCrlfBreaks = [] !== $breaks && 'BSR_ANYCRLF' === $breaks[\count($breaks) - 1];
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

        $this->options = $flags;

        // Read before any state, under the options in force where each
        // repeat stands: which repeats PCRE2 makes possessive decides which
        // groups are kept whole. A pattern without a repeat to read, as one
        // of exact counts alone, has nothing to scan.
        $possessive = self::holdsPossessive($this->regex->pattern);
        if ($this->autoPossesses && 0 !== $this->scannedRepeats) {
            $this->scanRepeats($this->regex->pattern, $flags, []);
            $this->readComparisons();
        }

        $this->exposures($this->regex->pattern, false);
        $this->resolveReferences();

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
        return [...$this->abstractions, ...array_values($this->ambiguousRepeats), ...array_values($this->atomicAbstractions), ...array_values($this->unread)];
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
     * Reads possessive the repeats PCRE2 surely makes possessive though what
     * follows them may read one of their characters, every copy of them it
     * writes out: such a repeat never gives a character back, and the
     * pattern may match nowhere where the repeat as written would let it.
     * A repeat PCRE2 makes so in one copy and leaves as written in another,
     * or may leave as written where a comparison is not read, or makes
     * possessive while lazy, is outside the model. Any other repeat is read
     * as written, and so is an atomic group it stands before (keptWhole()).
     *
     * @throws ModelLimitException
     */
    private function readComparisons(): void
    {
        foreach ($this->outcomes as $id => $outcome) {
            if (0 === ($outcome & self::MADE_POSSESSIVE_SHARING)) {
                continue;
            }

            [$repeat, $greedy] = $this->compared[$id];
            if (!$greedy || 0 !== ($outcome & self::LEFT_AS_WRITTEN)) {
                throw ModelLimitException::outOfModel(\sprintf('Whether PCRE2 makes the repeat at offset %d possessive', $repeat->getStartPosition()));
            }

            $this->possessedRepeats[$id] = $repeat;
        }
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
                $flags = $this->flagsAfter($child, $flags);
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
                $flags = $this->flagsAfter($alternative, $flags);
            }

            return;
        }

        if ($node instanceof QuantifierNode) {
            $this->scanRepeat($node, $flags, $rest);

            return;
        }

        if ($node instanceof GroupNode) {
            $rest[] = [self::NEXT_END, $node, $flags, $this->endOf($node)];
            $this->scanRepeats($node->child, $this->innerFlags($node, $flags), $rest);

            return;
        }

        foreach ($node->getChildren() as $child) {
            $this->scanRepeats($child, $flags, $rest);
        }
    }

    /**
     * A repeat of one character, compared with what follows it unless it
     * is possessive or repeated an exact number of times; or a repeated
     * group, written out as PCRE2 writes it: its copies, the optional ones
     * nested in one another, in an atomic group when the repeat is
     * possessive, but for "*+" and "++".
     *
     * @param list<array{int, NodeInterface, int, int}> $rest what PCRE2 compiles after the repeat, the next item last
     *
     * @throws ModelLimitException
     */
    private function scanRepeat(QuantifierNode $node, int $flags, array $rest): void
    {
        $bounds = $node->bounds;
        $body = $node->node;
        if (!$body instanceof GroupNode) {
            // A repeat compared with nothing is not named: naming a class
            // may ask the engine for its set.
            if (null === $bounds || $bounds->min === $bounds->max || QuantifierType::Possessive === $node->type) {
                return;
            }

            $name = $body instanceof LiteralNode && 1 !== \count(Utf8::decode($body->value, $this->unicode) ?? []) ? 'u' : $this->compiledName($body, $flags);
            if (null === $name) {
                return;
            }

            $greedy = !$this->isLazy($node, $flags);
            $id = spl_object_id($node);
            $this->compared[$id] = [$node, $greedy];
            $this->outcomes[$id] = ($this->outcomes[$id] ?? 0) | $this->follows([$name, $body, $flags, $greedy], $rest);

            return;
        }

        // A group without a repeat to read: none of its copies would read
        // anything.
        if (!isset($this->scannedGroups[spl_object_id($node)])) {
            return;
        }

        $end = $this->endOf($body);
        $inner = $this->innerFlags($body, $flags);
        $min = $bounds->min ?? 0;
        $max = null === $bounds ? 0 : $bounds->max;
        if (QuantifierType::Possessive === $node->type && (null !== $max || $min > 1)) {
            $rest[] = [self::NEXT_END, $node, $flags, self::END_ATOMIC];
        }

        // A group allowed no round is compiled once, and skipped.
        if (0 === $max) {
            $rest[] = [self::NEXT_END, $body, $flags, $end];
            $this->scanRepeats($body->child, $inner, $rest);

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
            // atomic or not.
            $last = null === $max && $copy === $copies - 1;
            $after[] = [self::NEXT_END, $body, $flags, $last ? (QuantifierType::Possessive === $node->type ? self::END_PASSES : self::END_STOPS) : $end];
            $this->scanRepeats($body->child, $inner, $after);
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

            $after[] = [self::NEXT_END, $body, $flags, $end];
            $this->scanRepeats($body->child, $inner, $after);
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
     * item it does not compare, a lookaround, the end of a group repeated
     * without bound. At the end of an atomic group a call that entered no
     * group takes the repeat as the last of that group, made possessive,
     * even where an earlier call entered the group: what the call skipped
     * is then read as if it could not be skipped.
     *
     * @param array{string, NodeInterface, int, bool}   $repeat the name of the item repeated (compiledName()), the item, the options in force, whether it is greedy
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

                if (!$greedy || self::END_STOPS === $end || $entered) {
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

                    $flags = $this->flagsAfter($branch, $flags);
                }

                continue;
            }

            if (self::NEXT_COPY === $kind || self::NEXT_COPIES === $kind) {
                \assert($node instanceof QuantifierNode && $node->node instanceof GroupNode && null !== $node->bounds);
                $group = $node->node;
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

                $rest[] = [self::NEXT_BRANCHES, $group->child, $this->innerFlags($group, $flags), 0];

                continue;
            }

            if ($node instanceof SequenceNode) {
                $states = [];
                foreach ($node->children as $index => $child) {
                    $states[$index] = $flags;
                    $flags = $this->flagsAfter($child, $flags);
                }

                for ($index = \count($node->children) - 1; $index >= 0; $index--) {
                    $rest[] = [self::NEXT_NODE, $node->children[$index], $states[$index], 0];
                }

                continue;
            }

            if ($this->compilesToNothing($node)) {
                continue;
            }

            if ($node instanceof GroupNode) {
                // PCRE2 does not read into a lookaround.
                if (self::isLookaround($node)) {
                    return $outcome | self::LEFT_AS_WRITTEN;
                }

                $rest[] = [self::NEXT_END, $node, $flags, $this->endOf($node) | self::END_ENTERED];
                $rest[] = [self::NEXT_BRANCHES, $node->child, $this->innerFlags($node, $flags), 0];

                continue;
            }

            $optional = false;
            $item = $node;
            if ($node instanceof QuantifierNode) {
                $bounds = $node->bounds;
                // Nor into one it may skip.
                if (null === $bounds || ($node->node instanceof GroupNode && (0 === $bounds->max || self::isLookaround($node->node)))) {
                    return $outcome | self::LEFT_AS_WRITTEN;
                }

                // An item allowed no round compiles to nothing.
                if (0 === $bounds->max) {
                    continue;
                }

                if ($node->node instanceof GroupNode) {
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
            }

            $name = $this->compiledName($item, $flags);
            if (null === $name) {
                return $outcome | self::LEFT_AS_WRITTEN;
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
     * Whether PCRE2 writes the last copy of the group, repeated without
     * bound, in the form it gives a group that may match nothing, which it
     * does not compare: any group but an atomic one.
     */
    private static function mayBeSkipped(GroupNode $group): bool
    {
        return GroupType::Atomic !== $group->type && self::nullable($group->child);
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
     * read past its end. A non-atomic lookaround is outside the model. Nor
     * does PCRE2 read past the end of a capturing group of a pattern that
     * holds a call, whether it calls that group or not.
     */
    private function endOf(GroupNode $group): int
    {
        return match ($group->type) {
            GroupType::Atomic, GroupType::LookaheadPositive, GroupType::LookaheadNegative => self::END_ATOMIC,
            GroupType::LookbehindPositive, GroupType::LookbehindNegative => self::END_STOPS,
            GroupType::Capturing, GroupType::Named => $this->calls ? self::END_STOPS : self::END_PASSES,
            default => self::END_PASSES,
        };
    }

    private function innerFlags(GroupNode $group, int $flags): int
    {
        return GroupType::InlineFlags === $group->type ? $this->applyOptions($flags, $group->flags ?? '') : $flags;
    }

    /**
     * Whether PCRE2 compiles nothing for the node: a comment, an empty
     * alternative, an option setting.
     */
    private function compilesToNothing(NodeInterface $node): bool
    {
        return $node instanceof CommentNode
            || ($node instanceof LiteralNode && '' === $node->value)
            || ($node instanceof GroupNode && GroupType::InlineFlags === $node->type && $this->isBareOptionSetting($node));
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
        $ucp = $this->unicode || str_contains($this->startOptions, '(*UCP)');

        return match (true) {
            $node instanceof LiteralNode, $node instanceof CharLiteralNode, $node instanceof ControlCharNode => 'c',
            $node instanceof CharClassNode => $this->className($node, $flags),
            $node instanceof DotNode => 0 !== ($flags & self::DOT_ALL) ? 'A' : '.',
            $node instanceof CharTypeNode => match ($node->value) {
                'd', 'D', 's', 'S', 'w', 'W' => match (true) {
                    !$ucp => $node->value,
                    0 !== ($flags & self::ASCII_ALL) => 'u',
                    default => ['d' => 'pC:Nd', 'D' => 'PC:Nd', 's' => 'pS:', 'S' => 'PS:', 'w' => 'pW:', 'W' => 'PW:'][$node->value],
                },
                'h', 'H', 'v', 'V', 'R', 'X' => $node->value,
                'N' => '.',
                default => null,
            },
            $node instanceof UnicodePropNode => 0 !== ($flags & self::CASELESS) && \in_array(PossessivePairs::looseName(trim($node->prop, '{}')), ['lu', 'll', 'lt'], true)
                ? 'u'
                : PossessivePairs::property(trim($node->prop, '{}'), false),
            $node instanceof ExtendedCharClassNode => '?',
            $node instanceof AnchorNode => '$' === $node->value ? (0 !== ($flags & self::MULTILINE) ? 'M' : '$') : null,
            $node instanceof AssertionNode => 'z' === $node->value || 'Z' === $node->value ? $node->value : null,
            default => null,
        };
    }

    /**
     * How PCRE2 compiles a class (compiledName()).
     */
    private function className(CharClassNode $node, int $flags): string
    {
        $direct = $this->directClass($node);
        if (null === $direct) {
            return '?';
        }

        $written = $node->isNegated ? CharSet::universe($this->unicode)->subtract($direct) : $direct;
        if (1 === \count($written->ranges) && $written->ranges[0][0] === $written->ranges[0][1]) {
            return $node->isNegated ? 'n' : 'c';
        }

        $set = $this->charSet($node, $flags);

        return ($node->isNegated && $this->unicode) || ($set->ranges[\count($set->ranges) - 1][1] ?? 0) > 0xFF ? '?' : 'b';
    }

    /**
     * How PCRE2 compares the repeat with an item that reads one character
     * (PossessivePairs): whether it finds a character in both, by what the
     * two read where it compares that, and whether a character is in both
     * where it finds them apart.
     *
     * @param array{string, NodeInterface, int, bool} $repeat
     */
    private function pair(array $repeat, string $name, NodeInterface $item, int $flags): int
    {
        $verdict = PossessivePairs::compare($repeat[0], $name, $this->refusedApart ??= !($this->target ?? PcreTarget::runtime())->supports(PcreFeature::RefusedPropertiesOfOneKindShareACharacter));
        if (PossessivePairs::SHARED === $verdict) {
            return self::PAIR_SHARED;
        }

        $apart = $this->sharesCharacter($repeat, $name, $item, $flags, false) ? self::PAIR_APART_SHARING : self::PAIR_APART;
        $pair = match ($verdict) {
            PossessivePairs::APART => $apart,
            PossessivePairs::COMPARED => $this->sharesCharacter($repeat, $name, $item, $flags, true) ? self::PAIR_SHARED : $apart,
            PossessivePairs::UNREAD_APART => self::PAIR_APART === $apart ? self::PAIR_SHARED | $apart : self::PAIR_SHARED,
            default => self::PAIR_SHARED | $apart,
        };

        // A comparison not read may end where the count goes on.
        if (self::PAIR_SHARED !== $pair && 0 !== ($pair & self::PAIR_SHARED)) {
            $this->counted = false;
        }

        return $pair;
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
            foreach ($compared || 'R' === $name ? self::NEWLINES : [0x0A] as $codePoint) {
                $set = $codePoint > ($this->unicode ? 0x10FFFF : 0xFF) ? $set : $set->union(CharSet::single($codePoint));
            }

            return $set;
        }

        if ($compared && ('pW:' === $name || 'PW:' === $name)) {
            $word = $this->query('[\p{L}\p{N}_]', $flags);

            return 'p' === $name[0] ? $word : CharSet::universe($this->unicode)->subtract($word);
        }

        return $node instanceof LiteralNode ? $this->characterSet((Utf8::decode($node->value, $this->unicode) ?? [])[0] ?? 0, $flags) : $this->charSet($node, $flags);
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
        $key = spl_object_id($node).' '.$flags;
        $first = \array_key_exists($key, $this->firsts) ? $this->firsts[$key] : ($this->firsts[$key] = $this->firstRead($node, $flags, null));

        return null === $first ? $pnfa->final : $this->char($pnfa, $first, $pnfa->final);
    }

    private function modelled(NodeInterface $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $this->offset = $node->getStartPosition();
        $this->end = $node->getEndPosition();

        return match (true) {
            $node instanceof SequenceNode => $this->sequence($node, $next, $flags, $pnfa, $search),
            $node instanceof AlternationNode && isset($this->unions[spl_object_id($node)]) => $this->char($pnfa, $this->unions[spl_object_id($node)], $next),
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
            $this->readsLineCharacter($node, $flags) => $this->lineCharacter($pnfa, $next),
            $node instanceof CharTypeNode && 'R' === $node->value => $this->newlineSequence($pnfa, $next),
            default => $this->char($pnfa, $this->charSet($node, $flags), $next),
        };
    }

    private function sequence(SequenceNode $node, int $next, int $flags, Pnfa $pnfa, int $search): int
    {
        $states = [];
        foreach ($node->children as $child) {
            $states[] = $flags;
            $flags = $this->flagsAfter($child, $flags);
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
     *
     * @throws ModelLimitException
     */
    private function inOrder(array $children, array $states, int $next, Pnfa $pnfa, int $search): int
    {
        foreach ([] === $this->readAgain ? [] : $children as $index => $child) {
            $numbers = $this->readAfter($child, \array_slice($children, $index + 1));
            $texts = [] === $numbers ? null : $this->texts($child, $states[$index]);
            if (null === $texts) {
                continue;
            }

            [$captured, $copies] = [$this->captured, $this->copies];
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

                $entry = $this->inOrder(\array_slice($children, $index + 1), \array_slice($states, $index + 1), $next, $pnfa, $search);
                [$this->offset, $this->end] = [$child->getStartPosition(), $child->getEndPosition()];
                foreach (array_reverse($text) as $set) {
                    $entry = $this->char($pnfa, $set, $entry);
                }

                $entries[] = $entry;
            }

            [$this->captured, $this->copies] = [$captured, $copies];
            $next = 1 === \count($entries) ? $entries[0] : $pnfa->epsilon($entries);
            $children = \array_slice($children, 0, $index);
            $states = \array_slice($states, 0, $index);

            break;
        }

        [$children, $states] = $this->normalized($children, $states);
        for ($index = \count($children) - 1; $index >= 0; $index--) {
            $next = $this->node($children[$index], $next, $states[$index], $pnfa, $search);
        }

        return $next;
    }

    /**
     * The characters one of which the node reads first, or, where it may
     * read nothing, what follows it; more where it is not known which. Null
     * where that may be any, or none.
     *
     * @throws ModelLimitException
     */
    private function firstRead(NodeInterface $node, int $flags, ?CharSet $then): ?CharSet
    {
        if ($node instanceof SequenceNode) {
            $states = [];
            foreach ($node->children as $index => $child) {
                $states[$index] = $flags;
                $flags = $this->flagsAfter($child, $flags);
            }

            for ($index = \count($node->children) - 1; $index >= 0; $index--) {
                $then = $this->firstRead($node->children[$index], $states[$index], $then);
            }

            return $then;
        }

        if ($node instanceof AlternationNode || $node instanceof ConditionalNode) {
            $first = CharSet::empty();
            foreach ($node instanceof AlternationNode ? $node->alternatives : [$node->yes, $node->no] as $branch) {
                $read = $this->firstRead($branch, $flags, $then);
                if (null === $read) {
                    return null;
                }

                $first = $first->union($read);
                $flags = $this->flagsAfter($branch, $flags);
            }

            return $first;
        }

        if ($node instanceof QuantifierNode) {
            $first = $this->firstRead($node->node, $flags, $then);
            if (0 !== ($node->bounds->min ?? 0)) {
                return $first;
            }

            return null === $first || null === $then ? null : $first->union($then);
        }

        if ($node instanceof GroupNode) {
            $readsNothing = $this->isBareOptionSetting($node) || \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);

            return $readsNothing ? $then : $this->firstRead($node->child, $this->innerFlags($node, $flags), $then);
        }

        if ($node instanceof SubroutineNode || $node instanceof BackrefNode) {
            return $this->firstReadAgain($node, $flags, $then);
        }

        if ($node instanceof LiteralNode) {
            $characters = Utf8::decode($node->value, $this->unicode);

            return [] === $characters ? $then : (null === $characters ? null : $this->characterSet($characters[0], $flags));
        }

        if ($node instanceof AnchorNode || $node instanceof AssertionNode || $node instanceof KeepNode || $node instanceof CommentNode || $node instanceof DefineNode) {
            return $then;
        }

        if ($node instanceof CharTypeNode && 'R' === $node->value) {
            return $this->newlines();
        }

        return $this->runSet($node, $flags);
    }

    /**
     * firstRead() of what a call runs or a reference reads, in either case
     * where the reference is under i. Null where that starts with a call or
     * a reference in turn.
     *
     * @throws ModelLimitException
     */
    private function firstReadAgain(BackrefNode|SubroutineNode $node, int $flags, ?CharSet $then): ?CharSet
    {
        if ($this->readingFirst) {
            return null;
        }

        $first = CharSet::empty();
        $this->readingFirst = true;

        try {
            foreach ($this->readAgainBy($node) as [$group, $options]) {
                $read = $this->firstRead($group, $node instanceof BackrefNode ? ($options | ($flags & self::CASELESS)) & ~self::RESTRICT : $options, $then);
                $first = null === $read ? null : $first?->union($read);
            }
        } finally {
            $this->readingFirst = false;
        }

        return $first?->isEmpty() ? null : $first;
    }

    /**
     * What a call runs, the whole pattern for "(?R)", or the groups whose
     * text a reference reads, each with the options in force where it stands.
     *
     * @return list<array{NodeInterface, int}>
     */
    private function readAgainBy(BackrefNode|SubroutineNode $node): array
    {
        if ($node instanceof SubroutineNode && \in_array($node->reference, ['R', '0'], true)) {
            return [[$this->regex->pattern, $this->options]];
        }

        $groups = [];
        $index = $this->groups ??= GroupIndex::of($this->regex->pattern);
        foreach ($node instanceof SubroutineNode ? $index->groupsCalledBy($node) : $index->groupsReferencedBy($node) as $group) {
            $groups[] = [$group->child, $this->optionsAt($group->getStartPosition(), $this->regex->pattern, $this->options)];
        }

        return $groups;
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
        $called = $this->endsAtTheUnread && !$this->calling && $running === ($this->target->pcreVersion ?? $running) ? $this->readAgainBy($node) : [];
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
     * The options in force where the group at the offset stands, read from a
     * node around it.
     */
    private function optionsAt(int $offset, NodeInterface $node, int $flags): int
    {
        while ($offset !== $node->getStartPosition() || !$node instanceof GroupNode) {
            $flags = $node instanceof GroupNode ? $this->innerFlags($node, $flags) : $flags;
            foreach ($node->getChildren() as $child) {
                if ($offset < $child->getEndPosition() && $offset >= $child->getStartPosition()) {
                    $node = $child;

                    continue 2;
                }

                $flags = $this->flagsAfter($child, $flags);
            }

            break;
        }

        return $flags;
    }

    /**
     * Finds the group each reference reads.
     */
    private function resolveReferences(): void
    {
        if ([] === $this->references) {
            return;
        }

        $groups = $this->groups ??= GroupIndex::of($this->regex->pattern);
        foreach ($this->references as $reference) {
            $numbers = [];
            foreach ($groups->groupsReferencedBy($reference) as $group) {
                $number = $groups->numberOf($group);
                if (null !== $number) {
                    $numbers[$number] = true;
                    $this->readAgain[] = [$number, $group->getStartPosition(), $reference->getStartPosition()];
                }
            }

            $this->referenced[spl_object_id($reference)] = 1 === \count($numbers) ? array_key_first($numbers) : null;
        }
    }

    /**
     * The groups the child holds that the ones after it refer to.
     *
     * @param list<NodeInterface> $after
     *
     * @return list<int>
     */
    private function readAfter(NodeInterface $child, array $after): array
    {
        if ([] === $after) {
            return [];
        }

        $numbers = [];
        $from = $after[0]->getStartPosition();
        $to = $after[\count($after) - 1]->getEndPosition();
        foreach ($this->readAgain as [$number, $group, $reference]) {
            if ($group >= $child->getStartPosition() && $group < $child->getEndPosition() && $reference >= $from && $reference < $to) {
                $numbers[$number] = $number;
            }
        }

        return array_values($numbers);
    }

    /**
     * The texts the node reads, one for each way through it, in the order
     * PCRE tries them, each as the characters it reads, with those each
     * group read: a character read in either case is the set of its cases.
     * Null where it reads more than a few, or anything but characters.
     *
     * @throws ModelLimitException
     *
     * @return list<array{list<CharSet>, array<int, list<CharSet>>}>|null
     */
    private function texts(NodeInterface $node, int $flags): ?array
    {
        if ($node instanceof SequenceNode) {
            $texts = [[[], []]];
            foreach ($node->children as $child) {
                $texts = self::followedBy($texts, $this->texts($child, $flags));
                if (null === $texts) {
                    return null;
                }

                $flags = $this->flagsAfter($child, $flags);
            }

            return $texts;
        }

        if ($node instanceof AlternationNode) {
            $texts = [];
            foreach ($node->alternatives as $alternative) {
                $read = $this->texts($alternative, $flags);
                if (null === $read || \count($texts) + \count($read) > self::MAX_TEXTS) {
                    return null;
                }

                $texts = [...$texts, ...$read];
                $flags = $this->flagsAfter($alternative, $flags);
            }

            return $texts;
        }

        if ($node instanceof GroupNode) {
            return $this->textsOfGroup($node, $flags);
        }

        if ($node instanceof QuantifierNode) {
            return $this->textsOfRepeat($node, $flags);
        }

        if ($node instanceof CommentNode || $node instanceof DefineNode) {
            return [[[], []]];
        }

        if ($node instanceof LiteralNode) {
            $text = [];
            foreach (Utf8::decode($node->value, $this->unicode) ?? throw ModelLimitException::outOfModel('A literal that is not UTF-8') as $codePoint) {
                $text[] = $this->characterSet($codePoint, $flags);
            }

            return [[$text, []]];
        }

        $characters = self::isCharacter($node) && !$this->readsLineCharacter($node, $flags) ? $this->runSet($node, $flags) : null;
        if (null === $characters) {
            return null;
        }

        $texts = [];
        foreach ($characters->ranges as [$from, $to]) {
            for ($codePoint = $from; $codePoint <= $to; $codePoint++) {
                if (\count($texts) >= self::MAX_TEXTS) {
                    return null;
                }

                $set = $this->characterSet($codePoint, $flags);
                $texts[$set->key()] = [[$set], []];
            }
        }

        return array_values($texts);
    }

    /**
     * @throws ModelLimitException
     *
     * @return list<array{list<CharSet>, array<int, list<CharSet>>}>|null
     */
    private function textsOfGroup(GroupNode $node, int $flags): ?array
    {
        if (!\in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::BranchReset, GroupType::InlineFlags], true)) {
            return null;
        }

        if ($this->compilesToNothing($node)) {
            return [[[], []]];
        }

        $texts = $this->texts($node->child, $this->innerFlags($node, $flags));
        if (null === $texts) {
            return null;
        }

        foreach ($this->readAgain as [$number, $group]) {
            if ($group === $node->getStartPosition()) {
                $texts = array_map(static fn (array $text): array => [$text[0], [$number => $text[0]] + $text[1]], $texts);
            }
        }

        return $texts;
    }

    /**
     * @throws ModelLimitException
     *
     * @return list<array{list<CharSet>, array<int, list<CharSet>>}>|null
     */
    private function textsOfRepeat(QuantifierNode $node, int $flags): ?array
    {
        $bounds = $node->bounds;
        if (null === $bounds || null === $bounds->max || $bounds->max > self::MAX_TEXTS || QuantifierType::Possessive === $node->type || isset($this->possessedRepeats[spl_object_id($node)])) {
            return null;
        }

        $body = $this->texts($node->node, $flags);
        $texts = [[[], []]];
        for ($copy = $bounds->max; $copy > 0 && null !== $texts; $copy--) {
            $texts = null === $body ? null : self::followedBy($body, $texts);
            if ($copy > $bounds->min && null !== $texts) {
                $texts = $this->isLazy($node, $flags) ? [[[], []], ...$texts] : [...$texts, [[], []]];
            }
        }

        return null === $texts || \count($texts) > self::MAX_TEXTS ? null : $texts;
    }

    /**
     * Each of the first texts followed by each of the others.
     *
     * @param list<array{list<CharSet>, array<int, list<CharSet>>}>      $first
     * @param list<array{list<CharSet>, array<int, list<CharSet>>}>|null $then
     *
     * @return list<array{list<CharSet>, array<int, list<CharSet>>}>|null
     */
    private static function followedBy(array $first, ?array $then): ?array
    {
        if (null === $then || \count($first) * \count($then) > self::MAX_TEXTS) {
            return null;
        }

        $texts = [];
        foreach ($first as [$text, $read]) {
            foreach ($then as [$rest, $after]) {
                $texts[] = [[...$text, ...$rest], $after + $read];
            }
        }

        return $texts;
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
            $again = $this->characterSet($set->ranges[0][0], $flags);
            // Read in either case, then in the one case it was given; or in
            // one, by the tables of a locale.
            if ($set->key() !== $again->key() && ($this->localeTables || [] !== $this->lettersOfOneCase || $set->ranges[0][0] !== $set->ranges[\count($set->ranges) - 1][1])) {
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
            ? $this->node($node->no, $next, $this->flagsAfter($node->yes, $flags), $pnfa, $search)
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
        $number = $this->referenced[spl_object_id($node)] ?? null;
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
        // PCRE2 repeats a lookaround at most once past its minimum: "(?=a)+"
        // is "(?=a){1,2}", two ways on to what follows at one place.
        if (null === $max && $node->node instanceof GroupNode && \in_array($node->node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)) {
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
     * it is ambiguous. A body of one character never is, nor "\R".
     */
    private function repeatsAmbiguously(NodeInterface $body, int $flags): bool
    {
        $atom = $this->unwrap($body);
        if (null !== $this->runSet($body, $flags) || ($atom instanceof CharTypeNode && 'R' === $atom->value)) {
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

    private static function isLookaround(GroupNode $node): bool
    {
        return \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }

    private static function holdsLookaround(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && self::isLookaround($node)) {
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
        $pnfa->places[$state] = [$this->offset, $this->end];
        if ($this->approximating > 0 || $set === $this->anyCharacter) {
            $pnfa->approximated[$state] = true;
        }

        return $state;
    }

    /**
     * Every bounded repeat past the cutoff, once each, in the order written,
     * known before any state is built: the list holds even when the budget
     * stops the build.
     *
     * On the way, the repeats of one character the scan reads are counted
     * (scanRepeat()): one compared with what follows it, or one of a class,
     * whose name may ask the engine for its set. Each repeated group that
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

            if ($node->node instanceof GroupNode) {
                $scanned = $this->scannedRepeats;
                $this->collectAbstractions($node->node);
                if ($this->scannedRepeats > $scanned) {
                    $this->scannedGroups[spl_object_id($node)] = true;
                }

                return;
            }

            if ($node->node instanceof CharClassNode || (null !== $bounds && $bounds->min !== $bounds->max && QuantifierType::Possessive !== $node->type)) {
                $this->scannedRepeats++;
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
            $next = $this->char($pnfa, $this->characterSet($characters[$index], $flags), $next);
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

        // A type is read by its letter: the look of "[[:<:]]" and "[[:>:]]",
        // a "\w" PCRE2 writes for them, stands on the edge's own text.
        if ($node instanceof CharTypeNode) {
            return $this->query('\\'.$node->value, $flags);
        }

        if ($node instanceof DotNode || $node instanceof UnicodePropNode || $node instanceof ExtendedCharClassNode) {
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
            $this->char($pnfa, $this->newlines()->subtract($return), $next),
        ]);
    }

    /**
     * The characters "\R" reads: the line feed and the carriage return
     * only under "(*BSR_ANYCRLF)", the last of its kind to stand.
     */
    private function newlines(): CharSet
    {
        $newlines = $this->anyCrlfBreaks ? [0x0A, 0x0D] : self::NEWLINES;

        return CharSet::fromRanges(array_map(static fn (int $newline): array => [$newline, $newline], $newlines))->intersect(CharSet::universe($this->unicode));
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
     * the engine; null when it holds anything else. The scan and the states
     * read a class more than once: its set is made once, and so is a null.
     */
    private function directClass(CharClassNode $node): ?CharSet
    {
        $id = spl_object_id($node);
        if (!\array_key_exists($id, $this->directClasses)) {
            $this->directClasses[$id] = $this->membersOf($node);
        }

        return $this->directClasses[$id];
    }

    private function membersOf(CharClassNode $node): ?CharSet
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
        $set = null === $atom ? null : ClassSetProvider::query($atom, $this->unicode, $modifiers, $this->startOptions, true, $this->locale, $this->target?->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf), $this->target);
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
