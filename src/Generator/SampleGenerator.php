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

namespace PHPRegex\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ClassSetOperationNode;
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
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;

/**
 * A visitor that generates a random sample string that matches the AST.
 *
 * @extends AbstractNodeVisitor<string>
 */
final class SampleGenerator extends AbstractNodeVisitor
{
    private const MAX_RECURSION_DEPTH = 2;

    // Sibling lookaheads recurse through suffixes even in a flat AST.
    private const MAX_SEQUENCE_DEPTH = 128;

    private const MAX_SEQUENCE_WORK = 131072;

    /**
     * The longest sample built: past it, repeats of references or calls
     * would outgrow any subject worth testing with.
     */
    private const MAX_SAMPLE_LENGTH = 1048576;

    /**
     * How many repeats may add nothing to one sample, as a reference to a
     * group that captured nothing: as many as the bytes it may hold. The
     * repeats that add text are bounded by its length.
     */
    private const MAX_EMPTY_REPEATS = 1048576;

    /**
     * How many turns of repeats one draw takes before a repeat whose turns
     * are drawn takes its fewest. Repeats drawn inside repeats multiply
     * their turns: sixteen "+" nested take two to the sixteenth on
     * average, and a draw of them went on for seconds before it passed the
     * longest sample. A count the pattern sets is taken whatever the turns.
     */
    private const MAX_DRAWN_TURNS = 65536;

    /**
     * How many times, for one sample, lookaheads nothing fits are drawn again.
     */
    private const MAX_LOOKAHEAD_DRAWS = 32;

    /**
     * How many times the body of a scan is drawn to fit the group it reads.
     */
    private const MAX_SCAN_DRAWS = 8;

    /**
     * Characters from the common scripts and categories, tried first.
     */
    private const COMMON_CHARACTERS = "aZ09_ .,!+\t\n\x00\u{7f}éÀÿ×αΩЖжאب٣कক中あアク한ก\u{301}\u{200b}\u{2028}\u{a0}\u{3000}€∑«»¿\u{e000}\u{378}😀Ａ\u{ff10}";

    /**
     * Printable characters, letters, digits and marks in turn: tried first
     * where a character must also fit what stands beside it.
     */
    private const USUAL_CHARACTERS = "a b-c.x,Y:Z!0?1/2_9+@#=*%&~'\"()[]{}<>|\\^\$;\t\n\r";

    /**
     * What preg_match() warns of when it is given $matches and "\K" moved
     * the start of the match past its end: the call fails, and the same
     * call without $matches answers 1.
     */
    private const START_PAST_END = 'Get subpatterns list failed';

    /**
     * What "$" and "\Z" ask of a character drawn after them, by the verb
     * that sets what a newline is: the newline they hold before, its first
     * character where it has two. A line feed where no verb is written.
     */
    private const NEWLINES = [
        'LF' => '(?=\n)',
        'CR' => '(?=\r)',
        'CRLF' => '(?=\r)',
        'ANYCRLF' => '(?=[\r\n])',
        'ANY' => '(?=\v)',
        'NUL' => '(?=\x00)',
    ];

    /**
     * The most a counted repeat may ask for, as PCRE2 reads "{n}".
     */
    private const MAX_COUNT = 65535;

    /**
     * How many samples are drawn, at most, for each different one asked for.
     */
    private const DRAWS_PER_DISTINCT_SAMPLE = 32;

    /**
     * How many draws in a row may bring nothing new before a search for
     * different samples ends, whatever the count asked for. The last of
     * the 676 matches of "[a-z]{2}" came after 4,619 such draws at most
     * over three hundred seeds, the last of the hundred of "a{1,100}"
     * after 644.
     */
    private const MAX_IDLE_DRAWS = 8192;

    /**
     * How many samples are drawn to be edited into one near miss, beside
     * the shortest and the longest the pattern has.
     */
    private const SAMPLES_PER_NEAR_MISS = 4;

    /**
     * How many strings the engine may give no answer for before the
     * search for a near miss ends: the eight edits drawn, and eight of the
     * list that follows them, whose first are the cheapest to check.
     */
    private const MAX_NEAR_MISS_GIVE_UPS = 16;

    /**
     * How many sets of a pattern are asked which characters they leave
     * out, how many characters a class names are asked about, and how
     * many are kept for each set: the edits of a near miss try them first.
     */
    private const MAX_SETS_ASKED = 16;

    private const REFUSED_PER_SET = 2;

    /**
     * The bytes a set of a pattern that reads bytes is asked about: usual
     * characters, control characters and high bytes.
     */
    private const BYTES_A_SET_MAY_REFUSE = "aZ09_ .,!+\t\n\x00\x7f\x80\xc3\xff";

    /**
     * How many draws in a row bring a list of distinct samples nothing
     * new before it draws wider, and how many wider draws the engine may
     * refuse before the list draws as generate() does again.
     */
    private const IDLE_DRAWS_BEFORE_WIDER = 8;

    private const MAX_REFUSED_WIDER_DRAWS = 8;

    /**
     * The printable characters of ASCII: a wider draw gives those of them
     * a set holds, each as often as the others.
     */
    private const PRINTABLE_CHARACTERS = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';

    /**
     * How many bytes of a literal a wider draw gives in either case under
     * "i": a longer one has cases enough in those.
     */
    private const MAX_BYTES_IN_EITHER_CASE = 64;

    /**
     * How many checks of one sample the engine may give up on, past a
     * limit of its own, before the search for that sample ends: the check
     * of a sample, of a text against an assertion or of a padded sample,
     * each of which costs what the limit lets it.
     */
    private const MAX_GIVE_UPS = 8;

    /**
     * The errors of the engine that are a limit it ran into.
     */
    private const LIMIT_ERRORS = [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR];

    /**
     * How many draws a sample takes at least, each way of sharing a
     * length once, and how many at most. Between the two, the draws end
     * once the strings tried held the bytes a search may hold in vain: a
     * length every draw is refused at costs a few long draws, not
     * thirty-two. Once the engine gave up on a draw, the second is owed
     * only where the two ways share the length differently, as between
     * two parts that can each take it: where one part alone takes it,
     * the next draw is of the same shape and as long, given up on too,
     * and is made only while those bytes are not spent. Where a draw
     * gave a match of another length, as many again are owed, each way
     * once more with the length that draw was off by taken into account.
     */
    private const MIN_DRAWS = 2;

    private const MAX_DRAWS = 32;

    /**
     * How many bytes the strings of one search may hold without bringing
     * what is searched: the strings the engine was given for a sample not
     * found yet, the draws in a row that brought a list nothing new, the
     * samples no near miss was found among. Half of what the longest
     * sample holds: a search of long strings ends after a few of them,
     * and one of short strings by the counts of draws. No clock is read:
     * a seed answers the same on a slow machine. A byte drawn costs one
     * to nine microseconds, as the pattern nests: the allowance is a
     * second or two of draws.
     */
    private const MAX_IDLE_BYTES = 524288;

    /**
     * How many steps the engine may take to check one string past the
     * draws a sample is owed, whatever length is asked: each later draw,
     * and each draw with text around it. They are shared between
     * the starts of the string, each of the n + 1 starts of n bytes taking
     * as many as this over n + 1, and never more than the backtrack limit
     * lets one. About what that limit lets one start take by default: the
     * bytes of a draw bound the starts searched, not what each of them
     * costs, and a pattern the engine searches long at every start took
     * seconds on each of them. A string the engine needs more on is one it
     * gave up on. Steps, not a clock: a seed answers the same on a slow
     * machine.
     */
    private const MAX_CHECK_STEPS = 1048576;

    /**
     * How many bytes the edits tried for one near miss may hold. A byte
     * of an edit costs the engine a hundredth of what a byte drawn costs:
     * the allowance is a hundred and twenty-eight times the one above,
     * and lets the sixty-four megabytes of edits of a sample as long as
     * the longest be tried.
     */
    private const MAX_EDITED_BYTES = 67108864;

    /**
     * How many bytes the starts past the first of the edits tried for one
     * near miss may read, and those of the strings tried for one sample:
     * the most each may read, for each start. A second or so of the
     * interpreter's search.
     */
    private const MAX_SEARCHED_BYTES = 1073741824;

    /**
     * Marks an edit past MAX_SEARCHED_BYTES: the search stopped there, not
     * the engine, so no limit of the engine is named for it.
     */
    private const PAST_THE_SEARCHED_BYTES = 'past the searched bytes';

    /**
     * How many bytes the start of a string past the draws a sample is owed
     * may read, each of its steps counted as reading the whole string: a
     * tenth of a second or so. The backtrack limit lets a start take a
     * million steps, each of which may read a run of 60,000 letters again,
     * as "[a-z]{60000}+" does. One string of each sample may take more,
     * under the caller's limits: a long match takes the engine a few steps
     * for each byte.
     */
    private const MAX_START_BYTES = 134217728;

    /**
     * How many steps the other starts of a draw a sample is owed are given
     * first, and how many times more those that need more are given next.
     */
    private const FIRST_STEPS = 4;

    private const MORE_STEPS = 4;

    /**
     * How many bytes the engine reads in the time one step takes, whatever
     * the step reads.
     */
    private const BYTES_OF_A_STEP = 32;

    /**
     * How many bytes the engine reads in the time one byte of a pattern
     * takes to be read again, as each call reads its pattern before the
     * engine runs it.
     */
    private const BYTES_OF_A_PATTERN_BYTE = 128;

    /**
     * How many times the bytes of the samples found the draws in a row
     * that bring a list nothing new may hold, where the draws had
     * something to choose: the last of the samples a pattern has is met
     * after many met before, as many as it has on average, and the
     * second of two after eight draws but once in 256 lists. Four times
     * left one list of two in sixteen short of the second. A list whose
     * draws chose nothing is given the same string again: once what was
     * found, or the bytes above, is enough to tell.
     */
    private const IDLE_BYTES_FOR_A_BYTE_FOUND = 8;

    /**
     * How deep a call runs what it calls where a length is asked of it:
     * each call holds less than the one around it, so the length ends
     * the recursion before this does.
     */
    private const MAX_ASKED_RECURSION_DEPTH = 32;

    private MersenneTwister $randomizer;

    /**
     * Stores generated text from capturing groups.
     * Keyed by both numeric index and name (if available).
     *
     * @var array<int|string, string>
     */
    private array $captures = [];

    private int $groupCounter = 1;

    private int $recursionDepth = 0;

    /**
     * What is known of the pattern samples are drawn from, read once and
     * kept for the last pattern alone: the next one takes its place. Null
     * until a pattern is read: a node visited on its own before that is
     * read with no group around it.
     */
    private ?PreparedPattern $pattern = null;

    /**
     * The fewest and most characters the sample being drawn holds, null
     * for no most: what generate() was asked. Null where no length is
     * asked for, and the sample is drawn as the tree alone has it.
     *
     * @var array{0: int, 1: int|null}|null
     */
    private ?array $bounds = null;

    /**
     * The fewest and most characters the node about to be drawn holds, so
     * that the sample holds the length asked for: set by the node around
     * it, taken by a sequence, a repeat or an alternation, and passed on
     * by a group. Null where no length is asked for.
     *
     * @var array{0: int, 1: int|null}|null
     */
    private ?array $wanted = null;

    /**
     * Splits the length asked for across the pattern; built with the first
     * sample of a length drawn from it.
     */
    private ?LengthPlan $plan = null;

    /**
     * The edits a near miss of the pattern is searched among; built with
     * the first near miss drawn from it.
     */
    private ?NearMissEdits $edits = null;

    /**
     * Which part takes the length a sequence has to spare: the last that
     * can, or, when set, the first. A part that takes none or a lot, as an
     * optional group, cannot take what little the parts before it left:
     * every second draw of a length gives it all to the first.
     */
    private bool $eager = false;

    /**
     * Whether a draw of the sample searched shared a length in a way the
     * other would not have: some part was given another share than the
     * one it would get with what is to spare going the other way. Where
     * no part was, the two ways draw the same shape.
     */
    private bool $waysDiffer = false;

    /**
     * How many numbers were drawn between two that differ since a list
     * of samples was started: none says every draw of the list gave what
     * the pattern and the lengths asked for leave no choice about.
     */
    private int $choices = 0;

    private int $lookaheadDraws = 0;

    private int $sequenceDepth = 0;

    private int $sequenceWork = 0;

    /**
     * The repeats that added nothing, over every draw of one sample.
     */
    private int $emptyRepeats = 0;

    /**
     * The turns of repeats the draw under way took.
     */
    private int $turns = 0;

    /**
     * The checks the engine gave up on, over every draw of one sample, and
     * the error it gave for the last of them.
     */
    private int $gaveUp = 0;

    private string $engineError = '';

    /**
     * The strings tried over every draw of one sample, and the bytes they
     * held: the samples, the texts read against an assertion and the
     * padded samples the engine was given, and the draws past twice the
     * most, which it was not. The bytes of those it gave up on are
     * counted apart: they count twice against what a search may hold.
     */
    private int $triedStrings = 0;

    private int $triedBytes = 0;

    private int $givenUpBytes = 0;

    /**
     * Whether those bytes ended the draws of the sample, not their count.
     */
    private bool $endedByBytes = false;

    /**
     * The bytes the starts past the first of the strings tried for one
     * sample may have read, how many strings had theirs left out, as they
     * would pass MAX_SEARCHED_BYTES, whether the start of the sample in
     * one took the steps that would read MAX_START_BYTES, and how many
     * were searched for a pattern that skips to a name.
     */
    private int $searchedBytes = 0;

    /**
     * The bytes the steps given to the other starts of the draws the
     * sample is owed may have read, past the first steps of each.
     */
    private int $readAgain = 0;

    private int $startsUnsearched = 0;

    /**
     * How many strings the interpreter matched and the JIT refuses, or may
     * refuse, at a skip the two read otherwise.
     */
    private int $refusedByTheJit = 0;

    private bool $longStart = false;

    private int $restartedSearches = 0;

    /**
     * The failure of the last text that would pass the longest sample:
     * a search that it ends names the pattern and the lengths asked for.
     */
    private ?SampleGenerationException $tooLong = null;

    /**
     * Whether every sample of generate() is drawn wider, as the Faker
     * provider asks, and whether the sample being drawn is: a set then
     * gives any of the printable characters it holds, a letter either case
     * under "i", and an alternation each of its branches as often as the
     * others, the nested ones included.
     */
    private bool $wider = false;

    private bool $wide = false;

    /**
     * Whether a "(*ACCEPT)" ended what is being generated, up to the call or
     * the assertion it stands in.
     */
    private bool $accepted = false;

    /**
     * @var array<int, true> the groups being fitted to the scans that read them
     */
    private array $fitting = [];

    private bool $unicode = false;

    /**
     * Whether the pattern ignores case, which changes what a set holds.
     */
    private bool $caseless = false;

    /**
     * Whether "$" ends a line, under "m", rather than the subject.
     */
    private bool $dollarEndsLine = false;

    /**
     * Whether a dot takes a newline, under "s".
     */
    private bool $dotAll = false;

    /**
     * The text each sequence being generated holds so far, outermost first,
     * held by reference: what stands before the node being generated.
     *
     * @var array<int, string>
     */
    private array $textsBefore = [];

    /**
     * The groups the calls being generated run, innermost last: 0 for the
     * whole pattern. "(?(R)" and its like read it.
     *
     * @var list<int>
     */
    private array $calls = [];

    /**
     * The fewest characters the pattern still adds after the node being
     * generated, which an alternative ending the subject leaves no room for.
     */
    private int $textAhead = 0;

    /**
     * The sets the next character drawn lies outside, each as a negative
     * lookahead PCRE reads: "(?![a-z])" after a possessive repeat of the
     * set, which took every character of it; and the newline the next
     * character is, as "(?=\n)" after "$" or "\Z", which hold before it.
     * The first text drawn after them ends them.
     */
    private string $nextOutside = '';

    /**
     * What "$" and "\Z" ask of the next character under the newline the
     * pattern sets, one of NEWLINES: the last verb that sets it decides.
     */
    private string $newlineNext = self::NEWLINES['LF'];

    /**
     * Whether the next character drawn is a word character, after a word
     * boundary: one where the character before is none, none where it is
     * one, and "\B" the reverse. Null where no boundary asks. The first
     * text drawn after it ends it.
     */
    private ?bool $nextIsWord = null;

    /**
     * The greedy repeat an atomic group holds alone, as "(?>[a-z]+)": it
     * gives nothing back, as a possessive repeat does.
     */
    private ?QuantifierNode $atomicRepeat = null;

    /**
     * The word boundary met before any text of the sample, "b" or "B":
     * where the sample then starts with a character it does not stand
     * before, it reads a word character before the match. Null where
     * the pattern has none there.
     */
    private ?string $boundaryAtStart = null;

    /**
     * The last sample drawn as it was before the characters its word
     * boundaries read were put around it, where some were: the engine is
     * asked about that one first. Null where the draw was given none.
     */
    private ?string $bare = null;

    /**
     * Characters found to have a property, by the escape and the mode.
     *
     * @var array<string, list<string>>
     */
    private static array $propertySamples = [];

    /**
     * @var array<int, string>
     */
    private static array $codePointChunks = [];

    /**
     * @var array<int, string>
     */
    private array $requiredPrefixes = [];

    /**
     * @var array<int, string>
     */
    private array $requiredSuffixes = [];

    /**
     * The bytes put before the match drawn: the text its lookbehinds lack,
     * and the character a word boundary reads.
     */
    private int $putBefore = 0;

    /**
     * Where the match starts in the texts of the last draw, the sample and
     * the one without the characters a boundary reads.
     *
     * @var array<int|string, int>
     */
    private array $drawnAt = [];

    /**
     * The PCRE2 a sample is drawn for while generate() runs: each property
     * is asked of the running engine as it spells what the target means.
     * Null outside it, where a tree is read as the running engine reads it.
     */
    private ?PcreTarget $target = null;

    /**
     * Asks the running engine what a class or a property holds, and checks
     * each sample: PCRE2's interpreter, never its JIT.
     */
    private readonly PcreEngine $engine;

    /**
     * @param RegexParser|null $parser        Reads and judges every pattern generate() takes; one for the running PHP,
     *                                        built on the first of them and kept, when null
     * @param int              $maxRepetition Maximum repetitions for quantifiers like `*` or `+`
     * @param int|null         $seed          Locks the random source of the instance: each sample starts again from
     *                                        it; null draws from a random one
     */
    public function __construct(
        private ?RegexParser $parser = null,
        private readonly int $maxRepetition = 3,
        private ?int $seed = null,
    ) {
        $this->engine = new PcreEngine();
        $this->randomizer = new MersenneTwister($seed);
    }

    /**
     * Another generator, seeded as asked, which keeps what this one read
     * of its last pattern: a caller that seeds every sample from a random
     * source of its own, as the Faker provider does, reads a pattern once.
     * This one keeps its seed.
     *
     * Its samples are drawn wider where $wider asks: a class gives any of
     * the printable characters it holds, not the few generate() draws from
     * it, so that strings asked for one at a time differ as those of a
     * list do. A seed then draws another sample than generate() does.
     *
     * @internal
     */
    public function seededWith(int $seed, bool $wider = false): self
    {
        $seeded = clone $this;
        $seeded->seed = $seed;
        $seeded->randomizer = new MersenneTwister($seed);
        $seeded->wider = $wider;

        return $seeded;
    }

    /**
     * A sample the running engine matches. Visiting the tree draws a sample
     * from it alone, which an assertion, a condition or a backreference may
     * make wrong; this draws again and checks each one with the engine.
     *
     * The check is that of PCRE2's interpreter: its JIT, which crashes PHP
     * on some pattern and subject pairs, is never given a drawn subject.
     * preg_match(), which runs the JIT by default, answers otherwise in
     * seven known cases: a long sample of a group that is repeated, which
     * exhausts the stack of the JIT; from PCRE2 10.43, a lookbehind of
     * several lengths that ends in a possessive repeat, an atomic group
     * or "\R"; a branch that calls a group another one opens with an
     * unbounded repeat; before PCRE2 10.50, a repeat that opens a branch of
     * an atomic group or stands before a verb; a "(*THEN)" beside a
     * lookaround; "(*NOTEMPTY)" and "(*NOTEMPTY_ATSTART)", which it
     * ignores; and, from PCRE2 10.44 and given no $matches, a recursion
     * that may match nothing. A "(*SKIP:NAME)" whose mark was not met, a "(*SKIP)" under the "A"
     * modifier or in a lookahead, and a verb of a group that calls itself
     * are read otherwise too (see SkipsUnderTheJit): the interpreter is
     * also asked for the pattern as the JIT reads them, and a string the
     * two may answer otherwise is not given.
     *
     * The engine reads the pattern as it spells what the target means: a
     * property it reads otherwise is written as it reads the target's (see
     * ClassSetProvider::spelledFor()). A pattern with a property it has no
     * name for, as the target reads it, gets no sample: no character of
     * the property can be drawn or checked.
     *
     * The pattern is read and judged with the parser the generator was
     * built with, once: the samples that follow of the same pattern are
     * drawn from what was read.
     *
     * A sample holds the length asked for, counted as the pattern counts
     * it: in characters under "u", in bytes otherwise. The length is the
     * sample's, the subject the engine is given: the match, and the text
     * an assertion reads around it, so "/a(?=b)/" asked for two
     * characters gives "ab". The pattern decides what its matches hold,
     * and no other text is added to reach a length none of them has.
     *
     * The longest sample drawn holds 1,048,576 bytes, whatever the unit:
     * the fewest asked for is no more than that. Under "u" a fewest within
     * it may still take more bytes: it is refused before a sample is drawn
     * where the pattern tells, its samples holding the characters it
     * writes and no other, none of one byte, as "/^é+$/u" asked for
     * 600,000 characters; otherwise the sample is refused as it is built,
     * in a message that names the pattern and the lengths asked for.
     *
     * The search is bounded by what its draws held, and reads no clock: a
     * seed gives the same answer on every machine. Thirty-two draws at
     * most are made, and fewer of long samples: past the first two, and
     * the two that follow a match of another length, the draws end once
     * the strings tried held 524,288 bytes, which the message then counts.
     * Whatever length is asked, the engine is also given a number of steps
     * for each string past the first two draws, and for each draw with text
     * around it: it is asked first whether a match starts where the sample
     * does, then at every start under a share of 1,048,576 backtracking
     * steps, which it gives up past. The first two draws are checked under
     * the caller's limits where they start, and what their other starts
     * read is counted. Where every draw was refused before the bytes ended
     * them, thirty-two more are made wider, a set giving any of the
     * printable characters it holds: "[^a]" gives "b" first, which
     * "/^[^a]\B$/" refuses at every draw.
     *
     * @param string   $regex     The delimited pattern
     * @param int      $minLength The fewest characters the sample holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse (a delimiter, flag or syntax fault)
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException when a length is negative, the most is below the fewest or the fewest is
     *                                   past the longest sample drawn (ErrorCode::GenerateInvalidLength); when the
     *                                   pattern parses but is invalid, as a call to a group that does not exist,
     *                                   holds a property the running engine cannot read as the target does, more
     *                                   repeats add nothing than a sample may hold, no match of it has the length
     *                                   asked for, or no sample the running engine matches was found
     */
    public function generate(string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        $bounds = self::bounds($regex, $minLength, $maxLength, 'sample');
        $pattern = $this->prepared($regex);
        $this->refuseLengthNoMatchHas($pattern, $bounds);
        self::refuseFewestTheLongestCannotHold($pattern, $bounds, 'sample');
        $this->restart();

        return $this->wider ? $this->drawnWider($pattern, $bounds) : $this->drawn($pattern, $bounds, true);
    }

    /**
     * Samples of the pattern, no two alike, in the order drawn: the first
     * is the one generate() draws, and the others go on from it, so a seed
     * draws the same list and a shorter list is the start of a longer one.
     * Each is drawn and checked as generate() draws one, of the length
     * asked for.
     *
     * A list that stalls draws wider: once eight draws in a row bring
     * nothing new, or fewer that held 65,536 bytes, a class gives any of
     * the printable characters it holds, a letter either case under "i",
     * and an alternation each of its branches as often as the others.
     *
     * Where fewer were found than asked for, the exception says how many
     * were found, not how many the pattern has: the search ends once
     * 8,192 draws in a row bring no new sample, and after thirty-two
     * draws for each sample asked for. Long samples end it sooner, once
     * the draws in a row that brought nothing new held 524,288 bytes, or
     * as many as the samples found hold where those hold more, eight
     * times as many once a draw had something to choose, and the
     * message then counts those draws and their bytes. A list that asks
     * for every long sample a pattern has may still end short of the
     * last, at a rare seed.
     * No clock is read: a seed gives the same answer on every machine.
     *
     * @param string   $regex     The delimited pattern
     * @param int      $count     How many samples; none for a count of 0
     * @param int      $minLength The fewest characters each sample holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException when the count is negative (ErrorCode::GenerateInvalidCount); as
     *                                   generate() throws it; when fewer different samples than asked for were
     *                                   found (ErrorCode::GenerateTooFew)
     *
     * @return list<string>
     */
    public function generateDistinct(string $regex, int $count, int $minLength = 0, ?int $maxLength = null): array
    {
        self::count($regex, $count, 'samples');
        $bounds = self::bounds($regex, $minLength, $maxLength, 'sample');
        $pattern = $this->prepared($regex);
        $this->refuseLengthNoMatchHas($pattern, $bounds);
        self::refuseFewestTheLongestCannotHold($pattern, $bounds, 'sample');
        $this->restart();

        // A list that stalls draws wider from then on: eight draws in a
        // row that bring nothing new say the draws of generate() have
        // few strings left to give. Long draws stall it sooner, by the
        // share of those eight in the bytes that end a search, which
        // would end it before a wider draw was made.
        $stalled = $this->wider;
        $refused = 0;
        $ended = '';
        $this->choices = 0;
        $samples = $this->distinct($count, function (int $idle, array $found, int $idleBytes) use ($pattern, $bounds, &$stalled, &$refused): string {
            $stalled = $stalled || $idle >= self::IDLE_DRAWS_BEFORE_WIDER || $idleBytes >= intdiv(self::MAX_IDLE_BYTES, self::IDLE_DRAWS_BEFORE_WIDER);

            return $stalled && $refused < self::MAX_REFUSED_WIDER_DRAWS ? $this->drawnWider($pattern, $bounds, $refused) : $this->drawn($pattern, $bounds, true);
        }, $ended, self::IDLE_BYTES_FOR_A_BYTE_FOUND);
        $found = \count($samples);
        if ($found < $count) {
            throw new SampleGenerationException(\sprintf('Only %d %s matching %s %s found, %d were asked for%s.', $found, 1 === $found ? 'sample' : 'different samples', $regex, 1 === $found ? 'was' : 'were', $count, $ended), null, ErrorCode::GenerateTooFew);
        }

        return $samples;
    }

    /**
     * A near miss: a string the running engine refuses, one edit away from
     * a string it matches, a character removed, added or changed, or two
     * neighbours swapped. It holds the length asked for, counted as
     * generate() counts it. A seed draws the same one. Both answers are
     * those of PCRE2's interpreter, as for generate(): it refuses the near
     * miss as the JIT reads the skips of the pattern too.
     *
     * The string it is one edit away from is a sample of the pattern: one
     * drawn for the near miss, then the shortest and the longest the
     * pattern has, as "/^.{0,5}$/s" refuses six characters alone. The
     * edits most likely to be refused are tried first: a character outside
     * a class, a character type or a property of the pattern, then one
     * neither the sample nor the pattern holds, changed or added at a
     * place drawn, then at the start, the middle and the end, and a
     * removal at each end; last what does not print, a line break, the
     * control characters and, without "u", a high byte. A rule on what a
     * text may hold, as "/^[^\x00]*$/", so has the character it refuses as
     * its near miss. No other string is given: where none of these is
     * refused, no near miss is found.
     *
     * The word a rule forbids comes before those edits: where a negative
     * lookahead writes a word of two characters or more, as
     * "(?!.*admin)", the word is put at the start of the sample, and that
     * string is the near miss where the engine refuses it and matches the
     * same string with the last character of the word changed or removed.
     * A word the pattern writes elsewhere is put in a sample the same way
     * once no edit of one character was refused.
     *
     * An edit is of one character as the pattern reads its subject: under
     * "u" a near miss is UTF-8, without it an edit is of one byte, and may
     * cut a character of several bytes in two.
     *
     * Long strings end the search sooner: the samples edited for one near
     * miss hold 524,288 bytes in all, beside the shortest and the longest
     * the pattern has and one of the length asked for, and the edits
     * given to the engine 67,108,864. The message then says how many
     * strings were tried.
     *
     * @param string   $regex     The delimited pattern
     * @param int      $minLength The fewest characters the near miss holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException as generate() throws it for wrong lengths and for a pattern with no
     *                                   sample; when the running engine does not compile the pattern
     *                                   (ErrorCode::PcreRuntime); when no near miss was found
     *                                   (ErrorCode::GenerateNoNearMiss): the pattern matches every string that
     *                                   was tried, no string one edit away from a sample holds the length, or
     *                                   the engine gave up checking sixteen of the strings tried
     */
    public function generateNearMiss(string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        $bounds = self::bounds($regex, $minLength, $maxLength, 'near miss') ?? [0, null];
        $pattern = $this->compiled($regex);
        self::refuseFewestTheLongestCannotHold($pattern, $bounds, 'near miss');
        $this->restart();

        return $this->nearMiss($pattern, $bounds);
    }

    /**
     * Near misses of the pattern, no two alike, in the order drawn: the
     * first is the one generateNearMiss() draws, and the others go on from
     * it, so a seed draws the same list and a shorter list is the start of
     * a longer one. Each holds the length asked for.
     *
     * A list that stalls draws wider, as a list of samples does: once
     * eight draws in a row bring nothing new, or fewer that held 65,536
     * bytes, the near misses found are passed over and every character is
     * put in a sample, those that print first, then the control
     * characters and, without "u", the high bytes; under "u", a few
     * characters past ASCII.
     *
     * Where fewer were found than asked for, the exception says how many
     * were found, not how many the pattern has: a near miss is an edit of
     * a sample that was drawn, at the places the edits are made. The
     * search ends as that of generateDistinct() does, and once a wider
     * draw finds no near miss the list does not hold: the failure of
     * that draw is then the previous exception of the one thrown.
     *
     * @param string   $regex     The delimited pattern
     * @param int      $count     How many near misses; none for a count of 0
     * @param int      $minLength The fewest characters each near miss holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException when the count is negative (ErrorCode::GenerateInvalidCount); as
     *                                   generateNearMiss() throws it; when fewer different near misses than asked
     *                                   for were found (ErrorCode::GenerateTooFew)
     *
     * @return list<string>
     */
    public function generateNearMisses(string $regex, int $count, int $minLength = 0, ?int $maxLength = null): array
    {
        self::count($regex, $count, 'near misses');
        $bounds = self::bounds($regex, $minLength, $maxLength, 'near miss') ?? [0, null];
        $pattern = $this->compiled($regex);
        self::refuseFewestTheLongestCannotHold($pattern, $bounds, 'near miss');
        $this->restart();

        // A list that stalls draws wider from then on, as a list of
        // samples does: eight draws in a row that bring nothing new say
        // the edits most likely to be refused have few strings left to
        // give. The near misses found are passed over then, and a draw
        // that finds no other ends the list. Long draws stall it sooner,
        // by the share of those eight in the bytes that end a search,
        // and the draw that reaches it is made again, wider: a draw that
        // passes over what the list holds brings a new string or ends
        // it, and so holds no bytes in vain, where one near miss of the
        // longest drawn twice would end the list.
        $first = true;
        $stalled = false;
        $ended = '';
        $failure = null;
        $nearMisses = $this->distinct($count, function (int $idle, array $found, int $idleBytes) use ($pattern, $bounds, &$first, &$stalled, &$failure): ?string {
            $stalled = $stalled || $idle >= self::IDLE_DRAWS_BEFORE_WIDER;

            try {
                $nearMiss = $this->nearMiss($pattern, $bounds, $first, $stalled ? $found : null);
                if ($stalled || !isset($found[$nearMiss]) || $idleBytes + \strlen($nearMiss) < intdiv(self::MAX_IDLE_BYTES, self::IDLE_DRAWS_BEFORE_WIDER)) {
                    return $nearMiss;
                }

                $stalled = true;

                return $this->nearMiss($pattern, $bounds, false, $found);
            } catch (SampleGenerationException $exception) {
                // No near miss at all is told as it is; none after the
                // first ends the search with those found, and is what
                // the failure of the list comes with.
                $failure = $exception;

                return $first ? throw $exception : null;
            } finally {
                $first = false;
            }
        }, $ended);
        $found = \count($nearMisses);
        if ($found < $count) {
            throw new SampleGenerationException(\sprintf('Only %d %s of %s %s found, %d were asked for%s.', $found, 1 === $found ? 'near miss' : 'different near misses', $regex, 1 === $found ? 'was' : 'were', $count, $ended), $failure, ErrorCode::GenerateTooFew);
        }

        return $nearMisses;
    }

    #[\Override]
    public function visitRegex(RegexNode $node): string
    {
        // The draws of one generate() share the count of repeats that add
        // nothing, and what generate() read of the pattern; a tree visited
        // on its own counts from none, and is read once while it is the
        // tree visited.
        if (null === $this->target) {
            $this->forgetEmptyRepeats();
            if (null === $this->pattern || $node !== $this->pattern->tree || null !== $this->pattern->regex) {
                $this->pattern = new PreparedPattern($node);
                $this->plan = null;
            }
        }

        // Reset state for this run
        $this->captures = [];
        $this->groupCounter = 1;
        $this->recursionDepth = 0;
        $this->lookaheadDraws = 0;
        $this->sequenceDepth = 0;
        $this->sequenceWork = 0;
        $this->turns = 0;
        $this->accepted = false;
        $this->requiredPrefixes = [];
        $this->requiredSuffixes = [];
        $this->putBefore = 0;
        $this->drawnAt = [];
        $this->caseless = str_contains($node->flags, 'i');
        $this->dollarEndsLine = str_contains($node->flags, 'm');
        $this->dotAll = str_contains($node->flags, 's');
        $this->textsBefore = [];
        $this->calls = [];
        $this->textAhead = 0;
        $this->nextOutside = '';
        $this->nextIsWord = null;
        $this->boundaryAtStart = null;
        $this->newlineNext = self::NEWLINES['LF'];
        $this->unicode = $this->pattern->unicode ?? false;

        // A seeded sample starts again from the seed; the draws of one
        // generate() go on from one another, generate() seeds them once.
        if (null !== $this->seed && null === $this->target) {
            $this->randomizer = $this->randomizer->again();
        }

        // Note: Flags (like /i) are ignored, as we generate the sample
        // from the literal pattern. The length generate() was asked is
        // asked of the whole pattern.
        $this->wanted = $this->bounds;
        $sample = $node->pattern->accept($this);
        $this->wanted = null;

        $before = $this->putBefore;
        $read = $this->withBoundaryCharacters($sample);
        $this->bare = $read === $sample ? null : $this->applyLookaroundHints($sample, $before);

        return $this->applyLookaroundHints($read, $this->putBefore);
    }

    #[\Override]
    public function visitAlternation(AlternationNode $node): string
    {
        if (empty($node->alternatives)) {
            return '';
        }

        // Pick one of the alternatives at random, among those that leave
        // room for what the pattern still adds.
        $alternatives = array_values(array_filter(
            $node->alternatives,
            fn (NodeInterface $alternative): bool => $this->textAhead <= $this->roomAfter($alternative),
        ));
        if ([] === $alternatives) {
            $alternatives = $node->alternatives;
        }

        // And, where a length is asked of it, among those that can hold
        // it: the one chosen is asked the same length.
        $wanted = $this->wanted;
        if (null !== $wanted) {
            $holding = array_values(array_filter(
                $alternatives,
                fn (NodeInterface $alternative): bool => LengthPlan::meets($this->plan?->range($alternative) ?? [0, null], $wanted),
            ));
            if ([] !== $holding) {
                $alternatives = $holding;
            }
        }
        if ($this->wide && \count($alternatives) > 1) {
            // A wider draw: each branch as often as the others, those of
            // an alternation nested in one counted with them.
            $branches = array_map($this->branches(...), $alternatives);
            $drawn = $this->randomInt(1, array_sum($branches));
            foreach ($alternatives as $index => $alternative) {
                $drawn -= $branches[$index];
                if ($drawn <= 0) {
                    return $alternative->accept($this);
                }
            }
        }
        $chosenAlt = $alternatives[$this->randomInt(0, \count($alternatives) - 1)];

        return $chosenAlt->accept($this);
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): string
    {
        return $this->generateSequence($node);
    }

    #[\Override]
    public function visitGroup(GroupNode $node): string
    {
        // "(?s)" sets its flags for the rest of the group it stands in,
        // "(?s:...)" for its own content: the group around them ends them.
        if (GroupType::InlineFlags === $node->type && $node->child instanceof LiteralNode && '' === $node->child->value) {
            $this->applyFlags($node->flags ?? '');

            return '';
        }

        $modes = [$this->caseless, $this->dotAll, $this->dollarEndsLine];
        if (GroupType::InlineFlags === $node->type) {
            $this->applyFlags($node->flags ?? '');
        }
        $atomicRepeat = $this->atomicRepeat;
        if (GroupType::Atomic === $node->type && $node->child instanceof QuantifierNode && QuantifierType::Greedy === $node->child->type) {
            $this->atomicRepeat = $node->child;
        }

        try {
            return $this->generateGroup($node);
        } finally {
            [$this->caseless, $this->dotAll, $this->dollarEndsLine] = $modes;
            $this->atomicRepeat = $atomicRepeat;
        }
    }

    #[\Override]
    public function visitDot(DotNode $node): string
    {
        if ($this->wide && [] !== ($members = $this->members($node))) {
            return $this->fitting($this->getRandomChar($members), $node);
        }

        // Generate a random, simple, printable ASCII char, or a newline
        // where "s" lets the dot take one.
        $characters = ['a', 'b', 'c', '1', '2', '3', ' '];

        return $this->fitting($this->getRandomChar($this->dotAll ? [...$characters, "\n"] : $characters), $node);
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): string
    {
        $wanted = $this->wanted;
        $this->wanted = null;
        [$min, $max] = $this->parseQuantifierRange($node);

        // What takes no text, optional, need not hold: it adds nothing. It
        // stays in its sequence, where a call may name a group it holds.
        if (0 === $min && 0 === $this->lengthRange($node->node)[1]) {
            return '';
        }

        // Pick a random number of repetitions
        // $min and $max are guaranteed to be in the correct order
        // by parseQuantifierRange(); past MAX_DRAWN_TURNS in the draw, the
        // fewest. Where a length is asked of the repeat, it takes the
        // turns that hold it, past the usual most where the length asks
        // for them.
        $turn = [0, null];
        if (null === $wanted) {
            $repeats = $min === $max || $this->turns >= self::MAX_DRAWN_TURNS ? $min : $this->randomInt($min, $max);
        } else {
            $turn = $this->plan?->range($node->node) ?? $turn;
            // With no most asked for, the turns still stop at the longest
            // sample: a fewest next to it is not passed by a turn more.
            [$from, $to] = LengthPlan::turns([$wanted[0], $wanted[1] ?? self::MAX_SAMPLE_LENGTH], $turn, $min, null === $node->bounds ? 0 : $node->bounds->max, $max, $this->maxRepetition);
            $repeats = $from === $to ? $from : $this->randomInt($from, $to);
        }

        // What the turns before added stands before each turn, as the text
        // of a sequence stands before its children.
        $sample = '';
        $this->textsBefore[] = &$sample;
        $ahead = $this->textAhead;
        // What the turns after one add, at the fewest: nothing after the last.
        $each = $repeats > 1 ? $this->minLength($node->node) : 0;
        $done = 0;

        try {
            for ($i = 0; $i < $repeats; $i++) {
                $this->turns++;
                $this->textAhead = $ahead + ($repeats - 1 - $i) * $each;
                if (null !== $wanted) {
                    // What this turn holds, the turns after it counted.
                    $left = $repeats - 1 - $i;
                    $leftMin = $left * $turn[0];
                    $leftMax = 0 === $left ? 0 : (null === $turn[1] ? null : $left * $turn[1]);
                    $this->wanted = LengthPlan::share($wanted, $done, $turn, $leftMin, $this->eager ? $leftMin : $leftMax);
                    // The other way would have given this turn another
                    // share: the two ways draw two shapes.
                    if (!$this->waysDiffer && $leftMin !== $leftMax) {
                        $this->waysDiffer = $this->wanted !== LengthPlan::share($wanted, $done, $turn, $leftMin, $this->eager ? $leftMax : $leftMin);
                    }
                    $piece = $node->node->accept($this);
                    $this->wanted = null;
                    $done += $this->textLength($piece);
                } else {
                    $piece = $node->node->accept($this);
                }
                if ('' === $piece && ++$this->emptyRepeats > self::MAX_EMPTY_REPEATS) {
                    throw new SampleGenerationException(\sprintf('No sample was built: more than %d repeats added nothing to it.', self::MAX_EMPTY_REPEATS));
                }

                // Joined here where it fits, which it nearly always does, and
                // added to the text in place: a copy of it for each turn
                // would cost the square of its length.
                if (\strlen($piece) <= self::MAX_SAMPLE_LENGTH - \strlen($sample)) {
                    $sample .= $piece;
                } else {
                    $sample = $this->concatenate($sample, $piece);
                }
                $this->textAhead = $ahead;
                if ($this->accepted) {
                    break;
                }
            }
        } finally {
            array_pop($this->textsBefore);
        }

        // A possessive repeat of one character set, short of its most, took
        // every character of the set it met: the next one lies outside it.
        // So did a greedy one alone in an atomic group, and either of a
        // group that holds the set alone, as "(?:\W)++".
        if ((QuantifierType::Possessive === $node->type || $node === $this->atomicRepeat) && null !== $node->bounds && $repeats < ($node->bounds->max ?? \PHP_INT_MAX) && $this->drawsOneCharacter($this->groupedSet($node->node))) {
            $set = $this->written($node->node);
            if (null !== $set) {
                $this->nextOutside .= '(?!'.$this->modes().$set.')';
            }
        }

        return $sample;
    }

    #[\Override]
    public function visitLiteral(LiteralNode $node): string
    {
        // Fixed text ends what was asked of the next character, as fixed()
        // has it: a literal is the node drawn most, and spares the calls.
        $value = $node->value;
        if ('' !== $value) {
            $this->nextOutside = '';
            $this->nextIsWord = null;
            if ($this->wide && $this->caseless) {
                $value = $this->inEitherCase($value);
            }
        }

        return \strlen($value) <= self::MAX_SAMPLE_LENGTH ? $value : $this->concatenate($value);
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): string
    {
        if ($this->wide && $this->drawsOneCharacter($node) && [] !== ($members = $this->members($node))) {
            return $this->fitting($this->getRandomChar($members), $node);
        }

        // Any character starts an extended grapheme cluster: a wider draw
        // gives a printable one.
        $drawn = $this->wide && 'X' === $node->value
            ? self::PRINTABLE_CHARACTERS[$this->randomInt(0, \strlen(self::PRINTABLE_CHARACTERS) - 1)]
            : $this->generateForCharType($node->value);
        if ('X' === $node->value && $this->unicode && null !== $this->wanted && $this->wanted[0] > 1) {
            // An extended grapheme cluster takes the marks that follow its
            // first character: as many as the length asks for.
            return $this->fixed($this->concatenate($drawn, str_repeat("\u{301}", min($this->wanted[0] - 1, intdiv(self::MAX_SAMPLE_LENGTH, 2)))));
        }

        return '' === $this->nextOutside && null === $this->nextIsWord ? $drawn : $this->fitting($drawn, $node);
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): string
    {
        // Anchors do not generate text. A character after "$" is the
        // newline it holds before, at the end of the subject or, under
        // "m", of a line.
        if ('$' === $node->value) {
            $this->nextOutside .= $this->newlineNext;
        }

        return '';
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): string
    {
        // Assertions do not generate text. A word boundary stands between
        // a word character and none: it says which the next one is.
        if ('b' === $node->value || 'B' === $node->value) {
            $before = $this->characterBefore();
            $this->nextIsWord = ('b' === $node->value) !== $this->isWordCharacter($before);
            if ('' === $before) {
                $this->boundaryAtStart ??= $node->value;
            }
        } elseif ('Z' === $node->value) {
            // A character after it is the final newline it holds before.
            $this->nextOutside .= $this->newlineNext;
        }

        return '';
    }

    #[\Override]
    public function visitKeep(KeepNode $node): string
    {
        // \K does not generate text
        return '';
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): string
    {
        if ($this->wide && [] !== ($members = $this->members($node))) {
            return $this->fitting($this->getRandomChar($members), $node);
        }

        if ($node->isNegated) {
            return $this->fitting($this->sampleForNegatedClass($node), $node);
        }

        $parts = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        if (empty($parts)) {
            // Only an AST built by hand holds one: "[]" opens a class whose first member is "]".
            throw new SampleGenerationException('Cannot generate sample for empty character class');
        }

        // Pick one of the parts at random: what is asked of the next
        // character is asked of the class, not of the part drawn.
        $randomKey = $this->randomInt(0, \count($parts) - 1);
        $outside = $this->nextOutside;
        $word = $this->nextIsWord;
        if ('' === $outside && null === $word) {
            // Nothing is asked, most of the time: the part drawn is the draw.
            return $parts[$randomKey]->accept($this);
        }

        $this->nextOutside = '';
        $this->nextIsWord = null;
        $drawn = $parts[$randomKey]->accept($this);
        $this->nextOutside = $outside;
        $this->nextIsWord = $word;

        return $this->fitting($drawn, $node);
    }

    #[\Override]
    public function visitRange(RangeNode $node): string
    {
        $first = $this->codePointOf($node->start);
        $last = $this->codePointOf($node->end);
        if (null === $first || null === $last || $first > $last) {
            $sample = $node->start->accept($this);

            return '' !== $sample ? $sample : $node->end->accept($this);
        }

        // A code point of the range, the surrogates aside, which UTF-8 cannot
        // hold; without UTF mode, a byte.
        $codePoint = $this->randomInt($first, $last);
        if ($codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
            $codePoint = $first;
        }

        return $this->unicode ? (string) mb_chr($codePoint, 'UTF-8') : \chr($codePoint & 0xFF);
    }

    #[\Override]
    public function visitBackref(BackrefNode $node): string
    {
        return $this->fixed($this->referenced($node));
    }

    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): string
    {
        if ($this->wide && [] !== ($members = $this->members($node))) {
            return $this->fitting($this->getRandomChar($members), $node);
        }

        // PCRE knows which characters are in the set, under "i" too: ask it,
        // when it reads "(?[".
        $written = $node->accept(PatternPrinter::asWritten());
        $class = ClassSetProvider::spelledFor($written, $this->target) ?? $written;
        $samples = $this->charactersWithProperty($this->caseless ? '(?i)'.$class : $class);
        if ([] !== $samples) {
            return $this->fitting($this->getRandomChar($samples), $node);
        }

        return $node->expression->accept($this);
    }

    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): string
    {
        // A guess for an engine that cannot tell: a member of the left operand.
        return $node->left?->accept($this) ?? '!';
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): string
    {
        return $node->content?->accept($this) ?? '';
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): string
    {
        return '';
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): string
    {
        if ($node->codePoint < 0 || $node->codePoint > 0xFF) {
            return $this->fixed('?');
        }

        return $this->fixed(\chr($node->codePoint));
    }

    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): string
    {
        return $this->fixed($this->characterOf($node));
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): string
    {
        if ($this->wide && [] !== ($members = $this->members($node))) {
            return $this->fitting($this->getRandomChar($members), $node);
        }

        // PCRE knows which characters have the property: ask it.
        $escape = $node->hasBraces
            ? '\\p'.$node->prop
            : ((\strlen($node->prop) > 1 || str_starts_with($node->prop, '^')) ? '\\p{'.$node->prop.'}' : '\\p'.$node->prop);
        $samples = $this->charactersWithProperty(ClassSetProvider::spelledFor($escape, $this->target) ?? $escape);
        if ([] !== $samples) {
            return $this->fitting($this->getRandomChar($samples), $node);
        }

        // Nothing encodable has it (the surrogates): a guess.
        if (str_contains($node->prop, 'L')) { // 'L' (Letter)
            return $this->getRandomChar(['a', 'b', 'c']);
        }
        if (str_contains($node->prop, 'N')) { // 'N' (Number)
            return $this->getRandomChar(['1', '2', '3']);
        }
        if (str_contains($node->prop, 'P')) { // 'P' (Punctuation)
            return $this->getRandomChar(['.', ',', '!']);
        }

        return $this->getRandomChar(['a', '1', '.']); // Generic fallback
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): string
    {
        // PCRE knows the members, negated classes and UTF mode included.
        $samples = $this->charactersWithProperty('[[:'.$node->class.':]]');
        if ([] !== $samples) {
            return $this->getRandomChar($samples);
        }

        return match (Ascii::lower($node->class)) {
            'alpha' => $this->getRandomChar(['a', 'b', 'C', 'Z']),
            'alnum' => $this->getRandomChar(['a', 'Z', '1', '9']),
            'digit' => $this->getRandomChar(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9']),
            'xdigit' => $this->getRandomChar(['0', '9', 'a', 'f', 'A', 'F']),
            'space' => $this->getRandomChar([' ', "\t", "\n"]),
            'lower' => $this->getRandomChar(['a', 'b', 'c', 'z']),
            'upper' => $this->getRandomChar(['A', 'B', 'C', 'Z']),
            'punct' => $this->getRandomChar(['.', '!', ',', '?']),
            'word' => $this->getRandomChar(['a', 'Z', '0', '9', '_']),
            'blank' => $this->getRandomChar([' ', "\t"]),
            'cntrl' => "\x00", // Control character
            'graph', 'print' => $this->getRandomChar(['!', '@', '#']),
            default => $this->getRandomChar(['a', '1', ' ']),
        };
    }

    #[\Override]
    public function visitComment(CommentNode $node): string
    {
        // Comments do not generate text
        return '';
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): string
    {
        // A length asked of the conditional is asked of the branch taken,
        // not of what the condition reads.
        $wanted = $this->wanted;
        $this->wanted = null;
        $satisfied = $this->isConditionSatisfied($node->condition);
        $this->wanted = $wanted;

        return ($satisfied ? $node->yes : $node->no)->accept($this);
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): string
    {
        $pattern = $this->pattern;
        if (null === $pattern || $pattern->tree->pattern instanceof SubroutineNode) {
            throw new SampleGenerationException('Sample generation for subroutines is not supported.');
        }

        // A call runs what it calls two deep where nothing is asked of
        // it; where a length is, as deep as the length asks.
        $asked = null !== $this->wanted && $this->wanted[0] > 0;
        if ($this->recursionDepth >= ($asked ? self::MAX_ASKED_RECURSION_DEPTH : self::MAX_RECURSION_DEPTH)) {
            return '';
        }

        $target = $pattern->called($node);
        if (null === $target) {
            throw new SampleGenerationException('Sample generation for subroutines is not supported.');
        }

        $this->recursionDepth++;
        $this->calls[] = $node->callsWholePattern() || !$target instanceof GroupNode
            ? 0
            : $pattern->groupNumbers[spl_object_id($target)] ?? -1;

        try {
            return $this->acceptedIn($target instanceof GroupNode ? $target->child : $target, inPlace: true);
        } finally {
            array_pop($this->calls);
            $this->recursionDepth--;
        }
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): string
    {
        // Verbs do not generate text. One at the start may set what a
        // newline is, which "$" and "\Z" hold before.
        $this->newlineNext = self::NEWLINES[$node->name] ?? $this->newlineNext;

        return '';
    }

    #[\Override]
    public function visitDefine(DefineNode $node): string
    {
        // DEFINE blocks do not generate text, they only define subpatterns
        return '';
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): string
    {
        return '';
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): string
    {
        // Callouts do not match characters, so they generate no sample text.
        return '';
    }

    /**
     * The sample with the characters its word boundaries read past the
     * ends of the match, as it holds the text of a lookahead: a word
     * character after a boundary no text followed, which asked for one,
     * and one before a boundary the sample starts with a character it
     * does not stand before. A sample of a length so comes out longer
     * than asked, and the next draws are asked that much less. Where no
     * length is asked for, the sample is left as drawn: the engine is
     * asked about it, and about text around it once every draw failed.
     */
    private function withBoundaryCharacters(string $sample): string
    {
        $after = true === $this->nextIsWord && !$this->accepted;
        $before = null !== $this->boundaryAtStart && '' !== $sample
            && ('b' === $this->boundaryAtStart) !== $this->isWordCharacter($sample);
        $this->nextIsWord = null;
        $this->boundaryAtStart = null;
        $this->putBefore += null !== $this->bounds && $before ? 1 : 0;

        return null !== $this->bounds && ($after || $before) ? $this->concatenate($before ? 'a' : '', $sample, $after ? 'a' : '') : $sample;
    }

    /**
     * The text a reference repeats: what the group it names captured, or
     * nothing where it captured none.
     */
    private function referenced(BackrefNode $node): string
    {
        $ref = $node->ref;

        // Check numeric reference first
        if (Ascii::isDigit($ref)) {
            $key = (int) $ref;
            if (isset($this->captures[$key])) {
                return $this->captures[$key];
            }
        }

        // Check numeric reference with \
        if (LibraryPcre::match('/^\\\\(\d++)$/', $ref, $matches)) {
            $key = (int) $matches[1];
            if (isset($this->captures[$key])) {
                return $this->captures[$key];
            }
        }

        // "\g1", "\g{1}", and relative "\g-1", "\g{-1}", "\g{+1}": relative
        // ones count the groups opened before the reference.
        if (LibraryPcre::match('/^\\\\g\{?([+-]?)(\d++)\}?$/', $ref, $matches)) {
            $number = (int) $matches[2];
            if ('' !== $matches[1]) {
                $opened = $this->pattern?->openedBefore($node->startPosition) ?? 0;
                $number = '-' === $matches[1] ? $opened - $number + 1 : $opened + $number;
            }

            return $this->captures[$number] ?? '';
        }

        // Check string/named reference (e.g. for (?&name) conditionals)
        if (isset($this->captures[$ref])) {
            return $this->captures[$ref];
        }

        // "\k<name>", "\k{name}", "\k'name'": several groups may share the
        // name, and the reference matches the first of them that captured.
        if (1 === LibraryPcre::match('/^\\\\k[<{\']([^>}\']++)[>}\']$/', $ref, $m)) {
            foreach ($this->pattern?->groupNumbersByName[$m[1]] ?? [] as $number) {
                if (isset($this->captures[$number])) {
                    return $this->captures[$number];
                }
            }

            return '';
        }

        // Backreference to a group that hasn't matched yet
        // (or doesn't exist). In a real engine, this fails the match.
        // For generation, we must return empty string.
        return '';
    }

    /**
     * The character an escape names: a byte without UTF mode, "?" for a
     * code point no string holds.
     */
    private function characterOf(CharLiteralNode $node): string
    {
        if ($node->codePoint < 0 || $node->codePoint > 0x10FFFF) {
            return '?';
        }

        // Without UTF mode, a character up to 255 is a byte.
        if (!$this->unicode && $node->codePoint <= 0xFF) {
            return \chr($node->codePoint);
        }

        // A surrogate is no character.
        $char = mb_chr($node->codePoint, 'UTF-8');

        return false === $char ? '?' : $char;
    }

    /**
     * What generate() reads of a pattern before it draws from it: read
     * once, and kept until another pattern is asked for.
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException when the pattern is invalid, or holds a property the running engine cannot
     *                                   read as the target does
     */
    private function prepared(string $regex): PreparedPattern
    {
        if (null !== $this->pattern && $regex === $this->pattern->regex) {
            return $this->pattern;
        }

        $this->plan = null;
        $this->edits = null;
        $parser = $this->parser ??= RegexParser::create();
        $ast = $parser->parse($regex);
        // A pattern PCRE refuses, as a call to a group that does not exist,
        // has no sample to draw.
        $validation = $parser->validate($regex);
        if (!$validation->isValid) {
            throw new SampleGenerationException(\sprintf('No sample matching %s can be drawn: %s', $regex, (string) $validation->error), null, $validation->errorCode ?? ErrorCode::GenerateNoMatch);
        }

        $target = $parser->target();
        // A class the target reads otherwise than the running engine is
        // checked as the characters the target puts in it, and drawn from
        // those both put in it: the running engine checks the pattern as
        // written too.
        $written = ClassesOfTheTarget::written($ast, $regex, $target);
        if (null === $written) {
            throw new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, reads a class of it otherwise than PCRE2 %s, and it cannot be written with the characters of that release.', $regex, PcreTarget::runtime()->pcreVersion, $target->pcreVersion), null, ErrorCode::GenerateNoMatch);
        }

        // A property the running engine cannot spell as the target reads
        // it, in the pattern as given, gives no sample, written as a set
        // or not.
        [$theirWay, $bothWays] = $written;
        $checked = null === ClassSetProvider::spelledFor($regex, $target) ? null : ClassSetProvider::spelledFor($theirWay, $target);
        if (null === $checked) {
            throw new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, has no name for a property of it as PCRE2 %s reads it.', $regex, PcreTarget::runtime()->pcreVersion, $target->pcreVersion), null, ErrorCode::GenerateNoMatch);
        }

        $asWritten = $theirWay === $regex || null !== $this->engine->compile($regex) ? null : $regex;
        $compiles = null === $this->engine->compile($checked);

        try {
            $drawn = $bothWays === $regex ? $ast : $parser->parse($bothWays);
        } catch (LimitException) {
            $drawn = null;
        }

        if (null === $drawn || (!$compiles && null !== $asWritten)) {
            throw new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, reads a class of it otherwise than PCRE2 %s, and the pattern is too long once written with the characters of that release.', $regex, PcreTarget::runtime()->pcreVersion, $target->pcreVersion), null, ErrorCode::GenerateNoMatch);
        }

        $skips = [];
        foreach (null === $asWritten ? [$checked] : [$checked, $asWritten] as $read) {
            $underTheJit = SkipsUnderTheJit::of($read, $parser);
            if (null !== $underTheJit) {
                $skips[$read] = $underTheJit;
            }
        }

        // Only a pattern this PHP cannot compile gets a sample nothing checks.
        return $this->pattern = new PreparedPattern($drawn, $regex, $checked, $compiles, $target, $asWritten, $skips);
    }

    /**
     * The pattern a near miss is drawn from: one the running engine
     * compiles, which alone says what it refuses.
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException as prepared() throws it, or when the running engine does not compile the
     *                                   pattern
     */
    private function compiled(string $regex): PreparedPattern
    {
        $pattern = $this->prepared($regex);
        if (!$pattern->compiles) {
            // The code validate() gives a pattern PHP refuses to compile.
            throw new SampleGenerationException(\sprintf('No near miss of %s can be drawn: PCRE2 %s, which runs, does not compile it, and nothing else tells what it refuses.', $regex, PcreTarget::runtime()->pcreVersion), null, ErrorCode::PcreRuntime);
        }

        return $pattern;
    }

    /**
     * The lengths asked of a sample, judged before the pattern is read, so
     * in no unit: null where none is asked, and the sample is drawn as it
     * always was. One mistake is told, the first of them. A most past the
     * longest sample is given as that sample's length.
     *
     * @param string $what what the lengths are asked of: "sample", or "near miss"
     *
     * @throws SampleGenerationException when a length is negative, the most is below the fewest, or the fewest is
     *                                   past the longest sample drawn
     *
     * @return array{0: int, 1: int|null}|null
     */
    private static function bounds(string $regex, int $minLength, ?int $maxLength, string $what): ?array
    {
        $mistake = match (true) {
            $minLength < 0 => \sprintf('The fewest a %s of %s holds cannot be negative: %d was asked for.', $what, $regex, $minLength),
            null !== $maxLength && $maxLength < 0 => \sprintf('The most a %s of %s holds cannot be negative: %d was asked for.', $what, $regex, $maxLength),
            null !== $maxLength && $maxLength < $minLength => \sprintf('The most a %s of %s holds cannot be below the fewest: %d to %d was asked for.', $what, $regex, $minLength, $maxLength),
            $minLength > self::MAX_SAMPLE_LENGTH => \sprintf('The fewest a %s of %s holds cannot pass %d, the bytes of the longest sample drawn: %d was asked for.', $what, $regex, self::MAX_SAMPLE_LENGTH, $minLength),
            default => null,
        };
        if (null !== $mistake) {
            throw new SampleGenerationException($mistake, null, ErrorCode::GenerateInvalidLength);
        }

        // A most past the longest sample is that sample's length: no sample
        // holds more, and no length is counted past it.
        return 0 === $minLength && null === $maxLength ? null : [$minLength, null === $maxLength ? null : min($maxLength, self::MAX_SAMPLE_LENGTH)];
    }

    /**
     * The count asked for, judged before the pattern is read.
     *
     * @param string $what what is counted: "samples", or "near misses"
     *
     * @throws SampleGenerationException when the count is negative
     */
    private static function count(string $regex, int $count, string $what): void
    {
        if ($count < 0) {
            throw new SampleGenerationException(\sprintf('The count of %s of %s cannot be negative: %d was asked for.', $what, $regex, $count), null, ErrorCode::GenerateInvalidCount);
        }
    }

    /**
     * A range of lengths in words, in the unit the pattern counts in.
     *
     * @param array{0: int, 1: int|null} $range
     */
    private static function lengths(array $range, bool $characters): string
    {
        $unit = $characters ? 'character' : 'byte';
        $units = static fn (int $count): string => 1 === $count ? $unit : $unit.'s';

        if (null === $range[1]) {
            return \sprintf('%d %s or more', $range[0], $units($range[0]));
        }

        return $range[0] === $range[1]
            ? \sprintf('%d %s', $range[0], $units($range[0]))
            : \sprintf('%d to %d %s', $range[0], $range[1], $units($range[1]));
    }

    /**
     * Splits a length across the pattern, and measures what its matches
     * hold: built once for a pattern.
     */
    private function plan(PreparedPattern $pattern): LengthPlan
    {
        return $this->plan ??= new LengthPlan($pattern);
    }

    /**
     * What the matches of the pattern hold, in words that are true of
     * every one of them: a reference counted as the group it repeats and a
     * call as what it runs, the fewest a bound no match is below and the
     * most a bound none is above. A sample holds more than its match where
     * the pattern reads text around it, which is said.
     */
    private function lengthsOfMatches(PreparedPattern $pattern): string
    {
        return \sprintf(
            'its matches hold %s%s',
            self::lengths($this->plan($pattern)->range($pattern->tree->pattern), $pattern->unicode),
            $pattern->readsAround() ? ', and a sample also holds the text its assertions read around a match' : '',
        );
    }

    /**
     * A fewest the longest sample cannot hold is refused before a sample
     * is drawn, as a fewest past the bytes of that sample is: under "u" a
     * length counts characters, and the pattern may tell that each
     * character of its samples takes several bytes. A near miss is an
     * edit of a sample, which may hold one character fewer.
     *
     * @param array{0: int, 1: int|null}|null $bounds
     * @param string                          $what   what the lengths are asked of: "sample", or "near miss"
     *
     * @throws SampleGenerationException when the fewest characters asked for take more bytes than the longest
     *                                   sample holds
     */
    private static function refuseFewestTheLongestCannotHold(PreparedPattern $pattern, ?array $bounds, string $what): void
    {
        $width = null === $bounds ? 1 : $pattern->fewestBytesOfACharacter();
        if (null === $bounds || 1 === $width) {
            return;
        }

        $characters = 'sample' === $what ? $bounds[0] : $bounds[0] - 1;
        if ($characters > intdiv(self::MAX_SAMPLE_LENGTH, $width)) {
            throw new SampleGenerationException(\sprintf('The fewest a %s of %s holds cannot pass the %d bytes of the longest sample drawn: %d characters were asked for, %d bytes or more.', $what, (string) $pattern->regex, self::MAX_SAMPLE_LENGTH, $bounds[0], $characters * $width), null, ErrorCode::GenerateInvalidLength);
        }
    }

    /**
     * A length none of the pattern's matches has is refused before a
     * sample is drawn: one below the fewest characters they hold, or above
     * the most where the pattern reads no text around its match, and a
     * subject it matches holds no more than the match.
     *
     * @param array{0: int, 1: int|null}|null $bounds
     *
     * @throws SampleGenerationException when no match of the pattern has the length
     */
    private function refuseLengthNoMatchHas(PreparedPattern $pattern, ?array $bounds): void
    {
        if (null === $bounds) {
            return;
        }

        $range = $this->plan($pattern)->range($pattern->tree->pattern);
        $below = null !== $bounds[1] && $bounds[1] < $range[0];
        $above = null !== $range[1] && $bounds[0] > $range[1] && !$pattern->readsAround();
        if ($below || $above) {
            throw new SampleGenerationException(\sprintf('No sample of %s holding %s can be drawn: %s.', (string) $pattern->regex, self::lengths($bounds, $pattern->unicode), $this->lengthsOfMatches($pattern)));
        }
    }

    /**
     * A seeded generator starts each of its answers from the seed.
     */
    private function restart(): void
    {
        if (null !== $this->seed) {
            $this->randomizer = $this->randomizer->again();
        }
    }

    /**
     * One sample of the pattern the engine matches, of the length asked
     * for, drawn from where the random source stands.
     *
     * @param array{0: int, 1: int|null}|null $bounds
     * @param bool                            $widerAfter whether every draw refused is followed by wider draws,
     *                                                    where nothing goes on after a refusal
     *
     * @throws SampleGenerationException when no sample the running engine matches was found
     */
    private function drawn(PreparedPattern $pattern, ?array $bounds, bool $widerAfter = false): string
    {
        $sample = $this->sought($pattern, $bounds);
        if (null !== $sample) {
            return $sample;
        }

        // Every draw was refused, before their bytes ended the search: a
        // set may have given at each draw the one character it starts
        // with, which nothing around it takes, as "[^a]" gives "b" before
        // "\B$". The draws are made again wider, a set giving any of the
        // printable characters it holds; the samples the first draws give
        // stay what they are, and the failure is that of the first draws.
        $refused = $this->noneFound($pattern, $bounds);
        if (!$widerAfter || $this->wide || $this->endedByBytes) {
            throw $refused;
        }

        $this->wide = true;

        try {
            return $this->sought($pattern, $bounds) ?? throw $refused;
        } catch (SampleGenerationException) {
            throw $refused;
        } finally {
            $this->wide = false;
        }
    }

    /**
     * One sample of the pattern the engine matches, of the length asked
     * for, or null where no draw gave one.
     *
     * @param array{0: int, 1: int|null}|null $bounds
     *
     * @throws SampleGenerationException when a sample could not be built, or the engine gave up checking the draws
     */
    private function sought(PreparedPattern $pattern, ?array $bounds): ?string
    {
        $this->target = $pattern->target;
        $this->forgetEmptyRepeats();
        $this->bounds = $bounds;
        if (null !== $bounds) {
            $this->plan($pattern);
        }

        try {
            return $this->checkedSample($pattern, $bounds);
        } catch (SampleGenerationException $exception) {
            if ($exception !== $this->tooLong || null === $pattern->regex) {
                throw $exception;
            }

            // The sample that would pass the longest: the failure names
            // the pattern and the lengths asked for, as those of a search do.
            throw new SampleGenerationException(\sprintf('No sample matching %s%s was built: it would pass %d bytes.', $pattern->regex, null === $bounds ? '' : ' and holding '.self::lengths($bounds, $pattern->unicode), self::MAX_SAMPLE_LENGTH), $exception);
        } finally {
            $this->target = null;
            $this->bounds = null;
            $this->eager = false;
            $this->tooLong = null;
        }
    }

    /**
     * One sample drawn wider: a set gives any of the printable characters
     * it holds, a letter either case under "i", an alternation each of its
     * branches as often as the others. Where the engine refuses what the
     * wider draws give, the sample is drawn as generate() draws it, and
     * the refusal is counted.
     *
     * @param array{0: int, 1: int|null}|null $bounds
     *
     * @throws SampleGenerationException when no sample the running engine matches was found
     */
    private function drawnWider(PreparedPattern $pattern, ?array $bounds, int &$refused = 0): string
    {
        $this->wide = true;

        try {
            return $this->drawn($pattern, $bounds);
        } catch (SampleGenerationException) {
            $refused++;
        } finally {
            $this->wide = false;
        }

        return $this->drawn($pattern, $bounds);
    }

    /**
     * One near miss of the pattern, drawn from where the random source
     * stands: the first string the engine refuses among the edits of a
     * sample, then among the words the pattern writes put in it. The
     * first near miss of a call is searched before that among the words
     * a negative lookahead writes: the word a rule forbids is what the
     * rule is tested with.
     *
     * A list that stalls gives the near misses it holds: they are passed
     * over, and the edits are of every character.
     *
     * @param array{0: int, 1: int|null}  $bounds
     * @param bool                        $first  whether the near miss is the first of its call
     * @param array<array-key, true>|null $known  the near misses a list that stalls holds, as keys
     *
     * @throws SampleGenerationException when the pattern has no sample, or no near miss was found
     */
    private function nearMiss(PreparedPattern $pattern, array $bounds, bool $first = true, ?array $known = null): string
    {
        $checked = (string) $pattern->checked;
        $edits = $this->edits ??= NearMissEdits::of($pattern, $this->refusedBy($pattern));
        $draw = $this->randomInt(...);
        $holding = [0, null] === $bounds ? '' : ' holding '.self::lengths($bounds, $pattern->unicode);
        // A string the engine gives no answer for is no near miss, and
        // is not said to match: each costs what the engine's limit lets
        // it, and sixteen of them end the search. The strings tried are
        // counted, with their bytes: a search those end says how many. An
        // edit whose other starts would read past MAX_SEARCHED_BYTES is
        // counted apart, the search and not the engine having stopped.
        $gaveUp = 0;
        $error = '';
        $unsearched = 0;
        $tried = 0;
        $triedBytes = 0;
        $why = static function (int $gaveUp, string $error, int $unsearched) use ($holding): string {
            $engine = \sprintf('the engine gave up checking %d of the strings%s that were tried (%s)', $gaveUp, $holding, $error);
            $search = \sprintf('the search of the other starts of %d %s would read more than %d bytes', $unsearched, 0 === $gaveUp ? 'of the strings'.$holding.' that were tried' : 'others', self::MAX_SEARCHED_BYTES);

            return match (true) {
                0 === $unsearched => $engine,
                0 === $gaveUp => $search,
                default => $engine.', '.$search,
            };
        };
        // A string the interpreter refuses and the JIT matches, or may, at a
        // skip the two read otherwise, is no near miss either, and is not
        // said to match.
        $matchedByTheJit = 0;
        $none = static function (bool $cut, int $gaveUp, string $error, int $tried, int $unsearched, int $matchedByTheJit) use ($pattern, $holding, $why): SampleGenerationException {
            $regex = (string) $pattern->regex;
            $jit = 0 === $matchedByTheJit ? '' : \sprintf(' The JIT matches, or may match, %d of the strings, which the interpreter refuses.', $matchedByTheJit);

            return new SampleGenerationException(match (true) {
                0 === $unsearched && $gaveUp > 0 => \sprintf('No near miss of %s was found: %s, and matches the others.', $regex, $why($gaveUp, $error, 0)),
                $unsearched > 0 => \sprintf('No near miss of %s was found: %s, and the engine matches the others.', $regex, $why($gaveUp, $error, $unsearched)),
                $cut => \sprintf('No near miss of %s was found: it matches every string%s that was tried, and the search ended at %d of them.', $regex, $holding, $tried),
                default => \sprintf('No near miss of %s was found: it matches every string%s that was tried.', $regex, $holding),
            }.$jit, null, ErrorCode::GenerateNoNearMiss);
        };
        $shared = [0, null] === $bounds;
        $searched = 0;
        $matches = function (string $text) use ($checked, $pattern, $none, $why, $shared, &$gaveUp, &$error, &$unsearched, &$matchedByTheJit, &$tried, &$triedBytes, &$searched): ?bool {
            if ($triedBytes >= self::MAX_EDITED_BYTES) {
                throw $none(true, $gaveUp, $error, $tried, $unsearched, $matchedByTheJit);
            }

            $match = $this->edited($pattern, $checked, $text, $shared, $searched);
            if (false === $match->matched && null !== $pattern->asWritten) {
                // A string the running engine matches as written is no
                // near miss, whatever the target makes of it.
                $match = $this->edited($pattern, $pattern->asWritten, $text, $shared, $searched);
            }

            $tried++;
            $triedBytes += \strlen($text);
            foreach (false === $match->matched ? $pattern->skips : [] as $skips) {
                $match = $this->editedUnderTheJit($pattern, $skips, $text, $shared, $searched);
                if (true === $match->matched) {
                    $matchedByTheJit++;

                    return null;
                }
                if (null === $match->matched) {
                    break;
                }
            }
            if (null === $match->matched) {
                if (self::PAST_THE_SEARCHED_BYTES === $match->error) {
                    $unsearched++;
                } else {
                    $error = (string) $match->error;
                    $gaveUp++;
                }
                if ($gaveUp + $unsearched >= self::MAX_NEAR_MISS_GIVE_UPS) {
                    throw new SampleGenerationException(\sprintf('No near miss of %s was found: %s.', (string) $pattern->regex, $why($gaveUp, $error, $unsearched)), null, ErrorCode::GenerateNoNearMiss);
                }
            }

            return $match->matched;
        };

        $cut = false;
        foreach ($this->samplesToEdit($pattern, $bounds, $cut) as $sample) {
            $nearMiss = ($first ? $edits->withForbiddenWord($sample, $bounds[0], $bounds[1], $matches) : null)
                ?? $edits->ofSample($sample, $bounds[0], $bounds[1], $draw, $matches, $known)
                ?? $edits->withWord($sample, $bounds[0], $bounds[1], $matches, $known);
            if (null !== $nearMiss) {
                return $nearMiss;
            }
        }

        throw $none($cut, $gaveUp, $error, $tried, $unsearched, $matchedByTheJit);
    }

    /**
     * Characters outside the sets of a pattern, its classes, character
     * types, properties and dots, two for each of the first sixteen: a
     * rule on what a text may hold refuses them and nothing else, and the
     * edits of a near miss put them in first. The engine is asked which of
     * a few characters each set leaves out: those the classes name, as the
     * ends of a range, then usual ones, control characters and, where the
     * pattern reads bytes, high bytes. A set is read under the flags of
     * the pattern, not those set inside it: the engine judges each edit.
     *
     * @return list<string>
     */
    private function refusedBy(PreparedPattern $pattern): array
    {
        $sets = [];
        $named = [];
        $this->setsOf($pattern->tree->pattern, $pattern->unicode, $sets, $named);
        if ([] === $sets) {
            return [];
        }

        $usual = $pattern->unicode ? mb_str_split(self::COMMON_CHARACTERS, 1, 'UTF-8') : Bytes::split(self::BYTES_A_SET_MAY_REFUSE);
        $asked = implode('', array_keys($named + array_fill_keys($usual, true)));
        $flags = $pattern->tree->flags;
        $modes = (str_contains($flags, 'i') ? 'i' : '').(str_contains($flags, 's') ? 's' : '');

        $refused = [];
        foreach (array_keys($sets) as $written) {
            $outside = $this->engine->matchAll("\x01(?!".('' === $modes ? '' : '(?'.$modes.')').$written.")(?s:.)\x01".($pattern->unicode ? 'u' : ''), $asked) ?? [];
            foreach (\array_slice($outside, 0, self::REFUSED_PER_SET) as $character) {
                $refused[$character] = true;
            }
        }

        // A digit alone is a number as a key: a string again.
        return array_map(strval(...), array_keys($refused));
    }

    /**
     * The sets of a tree as the engine reads them, the first sixteen, and
     * the characters their classes name: each literal, and both ends of
     * each range.
     *
     * @param array<string, true>     $sets  the sets met, as written, as keys
     * @param array<int|string, true> $named the characters named, as keys
     */
    private function setsOf(NodeInterface $node, bool $unicode, array &$sets, array &$named): void
    {
        if ($node instanceof CharClassNode || $node instanceof DotNode || $node instanceof UnicodePropNode
            || $node instanceof ExtendedCharClassNode || ($node instanceof CharTypeNode && $this->drawsOneCharacter($node))) {
            // A control character is written as its escape: none ends the
            // question the engine is asked of the set early.
            $written = \count($sets) < self::MAX_SETS_ASKED ? $this->written($node) : null;
            if (null !== $written) {
                $sets[$written] = true;
            }
            if ($node instanceof CharClassNode) {
                self::nameMembers($node->expression, $unicode, $named);
            }

            return;
        }

        foreach ($node->getChildren() as $child) {
            $this->setsOf($child, $unicode, $sets, $named);
        }
    }

    /**
     * The characters a member of a class names, the first sixteen met:
     * a literal, an escape of one character, both ends of a range.
     *
     * @param array<int|string, true> $named the characters named, as keys
     */
    private static function nameMembers(NodeInterface $member, bool $unicode, array &$named): void
    {
        if (\count($named) >= self::MAX_SETS_ASKED) {
            return;
        }

        if ($member instanceof LiteralNode) {
            // A text that is no UTF-8 names nothing the engine can be asked about under "u".
            foreach ($unicode ? (mb_check_encoding($member->value, 'UTF-8') ? mb_str_split($member->value, 1, 'UTF-8') : []) : Bytes::split($member->value) as $character) {
                $named[$character] = true;
            }
        } elseif ($member instanceof CharLiteralNode || $member instanceof ControlCharNode) {
            $codePoint = $member->codePoint;
            if (!$unicode && $codePoint >= 0 && $codePoint <= 0xFF) {
                $named[\chr($codePoint)] = true;
            } elseif ($unicode && $codePoint >= 0 && $codePoint <= 0x10FFFF && ($codePoint < 0xD800 || $codePoint > 0xDFFF)) {
                $named[mb_chr($codePoint, 'UTF-8')] = true;
            }
        } elseif ($member instanceof RangeNode) {
            self::nameMembers($member->start, $unicode, $named);
            self::nameMembers($member->end, $unicode, $named);
        } elseif ($member instanceof AlternationNode) {
            foreach ($member->alternatives as $alternative) {
                self::nameMembers($alternative, $unicode, $named);
            }
        }
    }

    /**
     * The samples a near miss is an edit of, each drawn as it is asked
     * for: one a single edit away from the length asked for, then the
     * shortest and the longest the pattern has within it, which alone are
     * refused with a character more or less where the pattern takes any
     * character, then a few more.
     *
     * Every draw is of the length asked for, one character more or less:
     * where none gives a sample, the failure is told from what the draws
     * and the lengths of the matches say. Lengths that leave out no match
     * of the pattern are not what failed, and the failure is generate()'s
     * own; other lengths have no sample to edit.
     *
     * Long samples are fewer: once those edited held the bytes a search
     * may hold in vain, no other is drawn, but the shortest and the
     * longest the pattern has, which no other sample stands for, and one
     * of the lengths asked for where none of those edited held them: a
     * sample that holds a character more has one taken away by each edit,
     * and none changed.
     *
     * @param array{0: int, 1: int|null} $bounds
     * @param bool                       $cut    whether the bytes of the samples ended the draws
     *
     * @throws SampleGenerationException when the pattern has no sample, or none a single edit away from the length
     *
     * @return \Generator<int, string>
     */
    private function samplesToEdit(PreparedPattern $pattern, array $bounds, bool &$cut): \Generator
    {
        // A sample one edit away holds one character more or less at most.
        $around = [0, null] === $bounds ? null : [max(0, $bounds[0] - 1), null === $bounds[1] ? null : $bounds[1] + 1];
        $range = $this->plan($pattern)->range($pattern->tree->pattern);
        $fewest = $around[0] ?? 0;
        $most = $around[1] ?? \PHP_INT_MAX;
        // Whether the shortest match and the longest are within the
        // lengths: no match is left out where both are.
        $shortest = $range[0] >= $fewest;
        $longest = null === $range[1] ? \PHP_INT_MAX === $most : $range[1] <= $most;

        try {
            $this->refuseLengthNoMatchHas($pattern, $around);
            $sample = $this->sought($pattern, $around) ?? throw $this->noneFound($pattern, $shortest && $longest ? null : $around);
        } catch (SampleGenerationException $exception) {
            if (null === $around || ($shortest && $longest)) {
                throw $exception;
            }

            throw new SampleGenerationException(\sprintf('No near miss of %s holding %s was found: it is one edit away from a sample, and no sample holding %s was found.', (string) $pattern->regex, self::lengths($bounds, $pattern->unicode), self::lengths($around, $pattern->unicode)), $exception, ErrorCode::GenerateNoNearMiss);
        }

        $held = \strlen($sample);
        $within = $this->fits($sample, $bounds);

        yield $sample;

        foreach ([[max($range[0], $fewest), $shortest], [min($range[1] ?? \PHP_INT_MAX, $most), $longest]] as [$length, $own]) {
            if ($length > self::MAX_SAMPLE_LENGTH) {
                continue;
            }

            // A length that only ends what was asked is one more sample.
            if (!$own && $held >= self::MAX_IDLE_BYTES) {
                $cut = true;

                continue;
            }

            try {
                $sample = $this->drawn($pattern, [$length, $length]);
            } catch (SampleGenerationException) {
                // No sample of that length was found: the others are edited.
                continue;
            }

            $held += \strlen($sample);
            $within = $within || $this->fits($sample, $bounds);

            yield $sample;
        }

        for ($more = 1; $more < self::SAMPLES_PER_NEAR_MISS; $more++) {
            if ($held >= self::MAX_IDLE_BYTES) {
                $cut = true;

                break;
            }

            try {
                $sample = $this->drawn($pattern, $around);
            } catch (SampleGenerationException) {
                return;
            }

            $held += \strlen($sample);
            $within = $within || $this->fits($sample, $bounds);

            yield $sample;
        }

        if (!$cut || $within) {
            return;
        }

        // The samples edited all held a character more or less than was
        // asked for, and their edits were of one kind each, a character
        // put in or one taken away: the search does not end before one
        // of the lengths asked for is edited, where a character is changed.
        try {
            $this->refuseLengthNoMatchHas($pattern, $bounds);
            $sample = $this->drawn($pattern, $bounds);
        } catch (SampleGenerationException) {
            // No match of the pattern holds those lengths, or none was drawn.
            return;
        }

        yield $sample;
    }

    /**
     * Strings no two alike, in the order drawn, as many as asked for or
     * the fewer that were found: the search ends once draw after draw
     * brings nothing new, and after a number of draws for each string
     * asked for, counted so that no count overflows. Long strings end it
     * sooner: once the draws in a row that brought nothing new held the
     * bytes a search may hold in vain, or as many as the strings found
     * hold, or a number of times as many where the caller asks and a
     * draw had something to choose, which is then told.
     *
     * @param \Closure(int, array<array-key, true>, int): ?string $draw          one string, told how many draws in a
     *                                                                           row brought nothing new, the strings
     *                                                                           found, as keys, and the bytes those
     *                                                                           draws held; null where there is no
     *                                                                           other to draw
     * @param string                                              $ended         what ended the search, where the
     *                                                                           bytes of its draws did: words that
     *                                                                           follow the count found
     * @param int                                                 $forAByteFound how many times the bytes of the
     *                                                                           strings found those draws may hold,
     *                                                                           once a draw had something to choose
     *
     * @return list<string>
     */
    private function distinct(int $count, \Closure $draw, string &$ended = '', int $forAByteFound = 1): array
    {
        $found = [];
        $foundBytes = 0;
        $idle = 0;
        $idleBytes = 0;
        // The bytes the draws in a row that bring nothing new may hold:
        // as many as the strings found do, where those hold more, so
        // that the last of a list are met after many met before, and a
        // search for nothing new costs no more than what was found did;
        // that many times over once a draw had something to choose,
        // which says the next may give another string.
        $allowed = self::MAX_IDLE_BYTES;
        for ($draws = 0; \count($found) < $count && $idle < self::MAX_IDLE_DRAWS && $idleBytes < $allowed && intdiv($draws, self::DRAWS_PER_DISTINCT_SAMPLE) < $count; $draws++) {
            $drawn = $draw($idle, $found, $idleBytes);
            if (null === $drawn) {
                break;
            }

            if (isset($found[$drawn])) {
                $idle++;
                $idleBytes += \strlen($drawn);
            } else {
                $found[$drawn] = true;
                $idle = 0;
                $idleBytes = 0;
                $foundBytes += \strlen($drawn);
            }

            $allowed = max(self::MAX_IDLE_BYTES, ($this->choices > 0 ? $forAByteFound : 1) * $foundBytes);
        }

        $ended = match (true) {
            $idleBytes < $allowed => '',
            1 === $idle => \sprintf(': the last draw, %d bytes, brought nothing new', $idleBytes),
            default => \sprintf(': the last %d draws, %d bytes in all, brought nothing new', $idle, $idleBytes),
        };

        // A string of digits alone is a number as a key: a string again.
        return array_map(strval(...), array_keys($found));
    }

    /**
     * Whether a text holds the length asked for.
     *
     * @param array{0: int, 1: int|null} $bounds
     */
    private function fits(string $text, array $bounds): bool
    {
        $length = $this->textLength($text);

        return $length >= $bounds[0] && (null === $bounds[1] || $length <= $bounds[1]);
    }

    /**
     * A sample of the tree the engine matches, checked by the pattern as it
     * spells it, which holds the length asked for; null where no draw gave
     * one, each refused by the engine or of another length.
     *
     * @param array{0: int, 1: int|null}|null $bounds
     *
     * @throws SampleGenerationException when a sample could not be built, or the engine gave up checking the draws
     */
    private function checkedSample(PreparedPattern $pattern, ?array $bounds = null): ?string
    {
        // Generation is best-effort (lookaround hints, negated classes, ...):
        // verify the sample against the real engine and retry a few times
        // before settling for the last attempt. The engine checks it without
        // the JIT, which crashes PHP on some pattern and subject pairs.
        $checked = (string) $pattern->checked;
        $ast = $pattern->tree;
        $compiles = $pattern->compiles;
        $attempts = [];
        // A length is shared in two ways, in turn: what is to spare goes
        // to the last part that can take it, then to the first. Each way
        // keeps what its last draw held too many or too few, as the text
        // an assertion reads around the match, which no part of the
        // pattern counts: every second pair of draws is asked the length
        // with that taken off.
        $shifts = [0, 0];
        // A condition with one valid branch in two misses once in 2^32
        // calls. Long draws are fewer: past the first of each way, they
        // end once the strings tried held the bytes a search may hold in
        // vain. Where the engine gave up on a string that long, the
        // other way is owed its draw only if it shares the length
        // otherwise: the same shape as long is given up on too. A draw
        // that gave a match of another length says what the next of its
        // way is to be asked: that pair is owed too, the bytes of the
        // first saying nothing against it. The draws past those owed, and
        // the draws given with text around them, are each checked under a
        // share of the backtrack limit, and the bytes the starts of a string
        // may read are counted, whatever length is asked.
        $owed = self::MIN_DRAWS;
        for ($attempt = 0; $attempt < self::MAX_DRAWS && (($attempt < $owed && (0 === $this->gaveUp || $this->waysDiffer)) || !$this->spent()); $attempt++) {
            $steps = $attempt < $owed && (0 === $this->gaveUp || $this->waysDiffer) ? null : self::MAX_CHECK_STEPS;
            $way = $attempt % 2;
            $shifted = 1 === intdiv($attempt, 2) % 2;
            if (null !== $bounds) {
                $shift = $shifted ? $shifts[$way] : 0;
                $this->eager = 1 === $way;
                $this->bounds = [max(0, $bounds[0] + $shift), null === $bounds[1] ? null : max(0, $bounds[1] + $shift)];
            }
            $sample = $ast->accept($this);
            // The character a word boundary reads past an end of the match
            // is no part of a sample the engine matches without it, as one
            // an empty branch matches: the same answer as with no length.
            $bare = $this->bare;
            if (null !== $bounds && null !== $bare && $this->fits($bare, $bounds) && true === $this->checked($checked, $bare, 0, 0, $steps)->matched && $this->matchedByAll($pattern, $bare, 0, $steps)) {
                return $bare;
            }

            if (null !== $bounds && null !== $bounds[1] && ($length = $this->textLength($sample)) > 2 * $bounds[1]) {
                // More than twice the most: not the answer whatever the
                // engine says of it, and past what the text of an
                // assertion explains. It is not checked, a check costing
                // what the pattern makes of its length, and the next draws
                // of its way are asked the fewest. It counts as tried.
                $this->triedStrings++;
                $this->triedBytes += \strlen($sample);
                if (!$shifted) {
                    $shifts[$way] = $bounds[1] - $length;
                    $owed = 2 * self::MIN_DRAWS;
                }

                continue;
            }

            $match = $this->checked($checked, $sample, 0, 0, $steps);
            if (true === $match->matched && !$this->matchedByAll($pattern, $sample, 0, $steps)) {
                $match = new PcreMatch(false);
            }

            // Verified, or a pattern this PCRE runtime cannot compile: what
            // we have. A limit or an error it met checks nothing: another try.
            if (true === $match->matched || !$compiles) {
                if (null === $bounds || $this->fits($sample, $bounds)) {
                    return $sample;
                }

                // A match of another length: the lengths of its parts hang
                // on one another, and another draw may share them better.
                if (!$shifted) {
                    $length = $this->textLength($sample);
                    $shifts[$way] = $length < $bounds[0] ? $bounds[0] - $length : ($bounds[1] ?? $length) - $length;
                    $owed = 2 * self::MIN_DRAWS;
                }

                continue;
            }

            if (false === $match->matched) {
                $attempts[$sample] = true;
            } elseif (!\in_array($match->pcreError, self::LIMIT_ERRORS, true)) {
                // A sample that matches is found quickly: the samples the
                // engine gives no answer for are costly misses, and eight
                // end it. Those a limit ended are counted as they are
                // checked, with the checks of the assertions.
                $this->engineError = (string) $match->error;
                if (++$this->gaveUp >= self::MAX_GIVE_UPS) {
                    break;
                }
            }
        }

        // Fewer draws than a sample may take: the bytes of the strings
        // tried ended them, where the engine did not give up.
        $this->endedByBytes = $attempt < self::MAX_DRAWS;

        // An assertion on what surrounds the match, as "\b" or "(?!^)", may
        // hold once the sample has text around it. A sample the engine gave
        // up on is not tried again: with text around it, it gives up again.
        // Where no most is asked, each is checked under a share of the
        // backtrack limit, past where the sample starts: nine checks of a
        // draw the engine searches long at every start would cost nine
        // times what that draw did. Past the first two draws, the bytes of
        // the strings tried end them, as they end the draws.
        foreach (array_keys($attempts) as $index => $attempt) {
            $attempt = (string) $attempt;
            foreach (['a', ' ', "\n"] as $padding) {
                foreach (self::within(self::MAX_SAMPLE_LENGTH, [$padding, $attempt], [$attempt, $padding], [$padding, $attempt, $padding]) as $layout => $padded) {
                    if (self::MIN_DRAWS <= $index && $this->spent()) {
                        $this->endedByBytes = true;

                        break 3;
                    }
                    // The sample starts after the text put before it, none
                    // in the second layout. One that does not hold the
                    // length is not the answer: the engine is not asked.
                    $start = 1 === $layout ? 0 : \strlen($padding);
                    if ((null === $bounds || $this->fits($padded, $bounds)) && true === $this->checked($checked, $padded, 0, $start)->matched && $this->matchedByAll($pattern, $padded, $start, self::MAX_CHECK_STEPS)) {
                        return $padded;
                    }
                }
            }
        }

        if ($this->gaveUp > 0) {
            throw $this->gaveUpOn();
        }

        return null;
    }

    /**
     * The failure of a search no draw of which gave a sample: each was
     * refused by the engine, or held another length than the one asked
     * for. A search the bytes of its strings ended says how many were
     * tried, and one that left out the other starts of some says so.
     *
     * @param array{0: int, 1: int|null}|null $bounds
     */
    private function noneFound(PreparedPattern $pattern, ?array $bounds): SampleGenerationException
    {
        $unsearched = 0 === $this->startsUnsearched ? '' : \sprintf(' The other starts of %d of the strings tried were not searched, as they may read more than %d bytes.', $this->startsUnsearched, self::MAX_SEARCHED_BYTES);
        if ($this->refusedByTheJit > 0) {
            $unsearched .= \sprintf(' The JIT refuses, or may refuse, %d of the strings, which the interpreter matches.', $this->refusedByTheJit);
        }
        if (null === $bounds) {
            return new SampleGenerationException(\sprintf('No sample matching %s was found: the pattern may match nothing, or its assertions ask for more than the samples give.%s', (string) $pattern->regex, $unsearched));
        }

        return new SampleGenerationException(\sprintf(
            'No sample matching %s and holding %s was found: %s%s.%s%s',
            (string) $pattern->regex,
            self::lengths($bounds, $pattern->unicode),
            $this->lengthsOfMatches($pattern),
            $pattern->readsAround() ? '' : ', and none of that length was drawn',
            $this->endedByBytes ? \sprintf(' The search ended once %d strings were tried, %d bytes in all.', $this->triedStrings, $this->triedBytes) : '',
            $unsearched,
        ));
    }

    private function generateGroup(GroupNode $node): string
    {
        // Lookarounds are zero-width assertions and should not generate text
        if (\in_array($node->type, [
            GroupType::LookaheadPositive,
            GroupType::LookaheadNegative,
            GroupType::LookbehindPositive,
            GroupType::LookbehindNegative,
            GroupType::ScanSubstring,
        ], true)) {
            // What is asked of the next character is asked of the text that
            // follows the assertion, not of the text it reads.
            [$outside, $word] = [$this->nextOutside, $this->nextIsWord];
            $this->nextOutside = '';
            $this->nextIsWord = null;
            if (GroupType::LookbehindPositive === $node->type) {
                $prefix = $this->acceptedIn($node->child);
                if ('' !== $prefix) {
                    $this->requiredPrefixes[] = $prefix;
                }
            } elseif (GroupType::LookaheadPositive === $node->type) {
                $suffix = $this->acceptedIn($node->child);
                if ('' !== $suffix) {
                    $this->requiredSuffixes[] = $suffix;
                }
            }
            [$this->nextOutside, $this->nextIsWord] = [$outside, $word];

            return '';
        }

        $result = $node->child->accept($this);

        // Store the result if it's a capturing group
        if (GroupType::Capturing === $node->type) {
            $groupIndex = $this->pattern?->groupNumbers[spl_object_id($node)] ?? $this->groupCounter++;
            $result = $this->fitScans($groupIndex, $node, $result);
            $this->captures[$groupIndex] = $result;
            $this->groupCounter = max($this->groupCounter, $groupIndex + 1);
        } elseif (GroupType::Named === $node->type) {
            $groupIndex = $this->pattern?->groupNumbers[spl_object_id($node)] ?? $this->groupCounter++;
            $result = $this->fitScans($groupIndex, $node, $result);
            $this->captures[$groupIndex] = $result;
            if ($node->name) {
                $this->captures[$node->name] = $result;
            }
            $this->groupCounter = max($this->groupCounter, $groupIndex + 1);
        }

        // For non-capturing, etc., just return the child's result
        return $result;
    }

    /**
     * The code point a range end stands for: a character, a byte without UTF
     * mode, or an escape.
     */
    private function codePointOf(NodeInterface $node): ?int
    {
        if ($node instanceof CharLiteralNode) {
            return $node->codePoint >= 0 && $node->codePoint <= 0x10FFFF ? $node->codePoint : null;
        }

        if (!$node instanceof LiteralNode || '' === $node->value) {
            return null;
        }

        $codePoint = $this->unicode ? mb_ord($node->value, 'UTF-8') : \ord($node->value[0]);

        return false === $codePoint ? null : $codePoint;
    }

    /**
     * Up to eight characters the escape "\p{...}", or an extended class,
     * matches: common ones first, then the whole range, one chunk at a time;
     * bytes without UTF mode. None when the engine refuses it. The usual
     * characters come before them all where $usualFirst asks: a character
     * that must also fit what stands beside it is a printable one where
     * one fits. A wider draw asks for more than eight.
     *
     * @return list<string>
     */
    private function charactersWithProperty(string $escape, string $delimiter = '/', bool $usualFirst = false, int $most = 8): array
    {
        $key = ($this->unicode ? 'u' : 'b').($usualFirst ? '+' : '').(8 === $most ? '' : $most.'*').$escape;
        if (isset(self::$propertySamples[$key])) {
            return self::$propertySamples[$key];
        }

        // A written class escapes its "/", so "/" delimits it.
        $pattern = $delimiter.$escape.$delimiter.($this->unicode ? 'u' : '');
        $found = [];
        foreach (self::chunks($this->unicode, $usualFirst) as $chunk) {
            $matches = $this->engine->matchAll($pattern, $chunk);
            if (null === $matches) {
                break;
            }

            foreach ($matches as $character) {
                $found[$character] = true;
                if (\count($found) >= $most) {
                    break 2;
                }
            }
        }

        self::$propertySamples = StaticCaches::makeRoom(self::$propertySamples);
        StaticCaches::register(self::class, self::clearCaches(...));

        return self::$propertySamples[$key] = array_map(strval(...), array_keys($found));
    }

    /**
     * The chunks are bounded by the code points, 272 of them; the property
     * samples by StaticCaches::MAX_ENTRIES.
     */
    private static function clearCaches(): void
    {
        self::$propertySamples = [];
        self::$codePointChunks = [];
    }

    /**
     * The texts the engine is asked about, in turn: the usual characters
     * where asked, then every code point in UTF mode, every byte without.
     *
     * @return \Generator<int, string>
     */
    private static function chunks(bool $unicode, bool $usualFirst): \Generator
    {
        if ($usualFirst) {
            yield self::USUAL_CHARACTERS;
        }

        if (!$unicode) {
            yield implode('', array_map(\chr(...), range(0, 255)));

            return;
        }

        foreach (self::codePointChunks() as $chunk) {
            yield $chunk;
        }
    }

    /**
     * Common characters first, then every code point but the surrogates,
     * 4096 at a time, built once.
     *
     * @return \Generator<int, string>
     */
    private static function codePointChunks(): \Generator
    {
        yield self::COMMON_CHARACTERS;

        for ($start = 0; $start <= 0x10FFFF; $start += 4096) {
            if (!isset(self::$codePointChunks[$start])) {
                $chunk = '';
                for ($codePoint = $start; $codePoint < $start + 4096 && $codePoint <= 0x10FFFF; $codePoint++) {
                    if ($codePoint < 0xD800 || $codePoint > 0xDFFF) {
                        $chunk .= mb_chr($codePoint, 'UTF-8');
                    }
                }
                StaticCaches::register(self::class, self::clearCaches(...));
                self::$codePointChunks[$start] = $chunk;
            }

            yield self::$codePointChunks[$start];
        }
    }

    /**
     * Picks a character that is actually outside the negated set by testing
     * candidates against the compiled character class.
     */
    private function sampleForNegatedClass(CharClassNode $node): string
    {
        $compiled = $this->written($node);
        if (null === $compiled) {
            return '!';
        }

        // The class is asked once: the same class under the same modes
        // holds the same characters, whatever the pattern.
        $key = ($this->unicode ? 'u' : 'b').($this->caseless ? '^i' : '^').$compiled;
        $found = self::$propertySamples[$key] ?? null;
        if (null === $found) {
            $found = $this->charactersOutside($compiled);
            self::$propertySamples = StaticCaches::makeRoom(self::$propertySamples);
            StaticCaches::register(self::class, self::clearCaches(...));
            self::$propertySamples[$key] = $found;
        }

        // No character was found (or the class could not be compiled into
        // a testable pattern): keep the historical fallback.
        return match (\count($found)) {
            0 => '!',
            1 => $found[0],
            default => $this->getRandomChar($found),
        };
    }

    /**
     * The first usual character a negated class holds; where it holds none
     * of them, as a class of a few control characters, up to eight of the
     * characters the engine finds in it.
     *
     * @return list<string>
     */
    private function charactersOutside(string $compiled): array
    {
        $candidates = [
            'a', 'b', 'c', 'd', 'e',
            'A', 'B', 'C', 'D', 'E',
            '0', '1', '2', '3', '4',
            '!', '?', '_', '-', ' ', "\t",
        ];
        if ($this->unicode) {
            // One character each under "u" alone: read as bytes, the class
            // would take the first of them and the others would follow it
            // into the sample. A class of bytes that holds none of the
            // above is asked for its bytes, the high ones included.
            $candidates = [...$candidates, 'é', '☃'];
        }

        foreach (['/', '~', '#', '%', '@', ';'] as $delimiter) {
            if (str_contains($compiled, $delimiter)) {
                continue;
            }

            // The class as it reads where it stands: caseless under "i".
            $classPattern = $delimiter.$compiled.$delimiter.($this->caseless ? 'i' : '').($this->unicode ? 'u' : '');
            foreach ($candidates as $candidate) {
                if (true === $this->engine->match($classPattern, $candidate)->matched) {
                    return [$candidate];
                }
            }

            return $this->charactersWithProperty(($this->caseless ? '(?i)' : '').$compiled, $delimiter);
        }

        return [];
    }

    /**
     * A node as the engine reads it: written as the pattern writes it, a
     * property the engine reads otherwise spelled as it reads the target's.
     * Null for a node that cannot be written.
     */
    private function written(NodeInterface $node): ?string
    {
        // Written once for a node of the pattern, as each target reads it.
        $write = function () use ($node): ?string {
            try {
                $written = $node->accept(PatternPrinter::asWritten());
            } catch (RegexException) {
                // A node that refuses to be written, as one of another library may.
                return null;
            }

            return ClassSetProvider::spelledFor($written, $this->target) ?? $written;
        };

        return null === $this->pattern ? $write() : $this->pattern->text($node, null === $this->target ? 'written' : 'spelled', $write);
    }

    /**
     * The modes a set is read under where it stands, as an inline setting.
     */
    private function modes(): string
    {
        $modes = ($this->caseless ? 'i' : '').($this->dotAll ? 's' : '');

        return '' === $modes ? '' : '(?'.$modes.')';
    }

    /**
     * The characters a wider draw takes one of for a set, as the set reads
     * where it stands: the printable characters of ASCII it holds and,
     * where they are fewer than eight, up to sixty-four the engine finds
     * in it. None for a set that cannot be written or that the engine
     * refuses: it is drawn as generate() draws it.
     *
     * @return list<string>
     */
    private function members(NodeInterface $set): array
    {
        $written = $this->written($set);
        if (null === $written) {
            // No test reaches this: a wider draw is of a tree the parser
            // built, each set of which can be written. A control character
            // is written as its escape, so none ends the question early.
            return [];
        }

        // The set is asked once: under the same modes it holds the same
        // characters, whatever the pattern.
        $asked = $this->modes().$written;
        $key = ($this->unicode ? 'u' : 'b').'*'.$asked;
        if (isset(self::$propertySamples[$key])) {
            return self::$propertySamples[$key];
        }

        $found = [];
        foreach ($this->engine->matchAll("\x01".$asked."\x01".($this->unicode ? 'u' : ''), self::PRINTABLE_CHARACTERS) ?? [] as $character) {
            $found[$character] = true;
        }
        if (\count($found) < 8) {
            foreach ($this->charactersWithProperty($asked, "\x01", false, 64) as $character) {
                $found[$character] = true;
            }
        }

        self::$propertySamples = StaticCaches::makeRoom(self::$propertySamples);
        StaticCaches::register(self::class, self::clearCaches(...));

        // A digit alone is a number as a key: a string again.
        return self::$propertySamples[$key] = array_map(strval(...), array_keys($found));
    }

    /**
     * How many branches a wider draw counts for a node: those of an
     * alternation, the ones nested in its branches included, through the
     * groups that only hold them; one for anything else.
     */
    private function branches(NodeInterface $node): int
    {
        // The parser holds one node alone as it is, in no sequence.
        while ($node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::Atomic], true)) {
            $node = $node->child;
        }

        return $node instanceof AlternationNode ? max(1, array_sum(array_map($this->branches(...), $node->alternatives))) : 1;
    }

    /**
     * A literal read under "i", its ASCII letters each in the case drawn:
     * those of its first bytes, a longer one having cases enough in them.
     */
    private function inEitherCase(string $text): string
    {
        $length = min(\strlen($text), self::MAX_BYTES_IN_EITHER_CASE);
        for ($index = 0; $index < $length; $index++) {
            if (Ascii::isAlpha($text[$index]) && 1 === $this->randomInt(0, 1)) {
                // The two cases of an ASCII letter are one bit apart.
                $text[$index] = \chr(\ord($text[$index]) ^ 0x20);
            }
        }

        return $text;
    }

    /**
     * Whether a node matches one character and nothing else.
     */
    private function drawsOneCharacter(NodeInterface $node): bool
    {
        return match (true) {
            $node instanceof DotNode, $node instanceof CharClassNode, $node instanceof UnicodePropNode,
            $node instanceof ExtendedCharClassNode, $node instanceof CharLiteralNode, $node instanceof ControlCharNode => true,
            $node instanceof CharTypeNode => !\in_array($node->value, ['R', 'X'], true),
            $node instanceof LiteralNode => 1 === $this->textLength($node->value),
            default => false,
        };
    }

    /**
     * What a group holds alone, through the groups around it that match
     * what it matches: a capture, a name, flags or an atomic group. Any
     * other node is itself.
     */
    private function groupedSet(NodeInterface $node): NodeInterface
    {
        while ($node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::InlineFlags, GroupType::Atomic], true)) {
            $node = $node->child;
        }

        return $node;
    }

    /**
     * Fixed text, as a literal or what a reference repeats: it ends what
     * was asked of the next character, which it cannot be drawn to fit.
     */
    private function fixed(string $text): string
    {
        if ('' !== $text) {
            $this->nextOutside = '';
            $this->nextIsWord = null;
        }

        return $text;
    }

    /**
     * The character a set drew, or another of the set where what stands
     * before asks otherwise: one outside the set a possessive repeat took,
     * a word character or none after a word boundary. The character drawn
     * stays where the set holds none that fits.
     */
    private function fitting(string $drawn, NodeInterface $set): string
    {
        if ('' === $this->nextOutside && null === $this->nextIsWord) {
            return $drawn;
        }

        [$outside, $word] = [$this->nextOutside, $this->nextIsWord];
        $this->nextOutside = '';
        $this->nextIsWord = null;
        if ('' === $outside && $word === $this->isWordCharacter($drawn)) {
            return $drawn;
        }

        $written = $this->written($set);
        if (null === $written) {
            return $drawn;
        }

        $asked = $outside.(null === $word ? '' : ($word ? '(?=\\w)' : '(?!\\w)'));
        $characters = $this->charactersWithProperty($asked.$this->modes().$written, "\x01", true);

        return [] === $characters ? $drawn : $this->getRandomChar($characters);
    }

    /**
     * Whether the text starts with a word character, as "\w" reads it in
     * the pattern's mode. The empty text, as the ends of the subject, does
     * not.
     */
    private function isWordCharacter(string $text): bool
    {
        return '' !== $text && 1 === LibraryPcre::match($this->unicode ? '/^\\w/u' : '/^\\w/', $text);
    }

    /**
     * The last character of the text before the node being generated, or
     * the empty string at the start.
     */
    private function characterBefore(): string
    {
        for ($index = \count($this->textsBefore) - 1; $index >= 0; $index--) {
            // The last four bytes hold the last character, whatever its length.
            $end = substr($this->textsBefore[$index], -4);
            if ('' !== $end) {
                return $this->unicode ? mb_substr($end, -1, 1, 'UTF-8') : $end[-1];
            }
        }

        return '';
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseQuantifierRange(QuantifierNode $node): array
    {
        $bounds = $node->bounds;
        if (null === $bounds) {
            return [0, 0];
        }

        $max = $bounds->max ?? $bounds->min + $this->maxRepetition;

        // Ensure min <= max, as Validator may not have run.
        // This handles invalid cases like {5,2} and silences PHPStan
        return [$bounds->min, max($max, $bounds->min)];
    }

    /**
     * The text of a node laid out as a sequence, of its children or of
     * itself: laid out once for a node of the pattern.
     */
    private function generateSequence(NodeInterface $node): string
    {
        $wanted = $this->wanted;
        $this->wanted = null;
        [$children, $after] = $this->pattern?->layout($node) ?? $this->laidOut($node);

        return $this->generateLaidOut($children, $after, $wanted);
    }

    /**
     * A node as a sequence is drawn: its children, or itself, a plain
     * "(?:...)" among them opened where it stands, and for each the fewest
     * characters those after it add.
     *
     * @return array{0: list<NodeInterface>, 1: list<int>}
     */
    private function laidOut(NodeInterface $node): array
    {
        $children = $this->withPlainGroupsOpened($node instanceof SequenceNode ? $node->children : [$node]);
        $after = [];
        $rest = 0;
        foreach (array_reverse($children) as $child) {
            $after[] = $rest;
            $rest += $this->minLength($child);
        }
        $after = array_reverse($after);

        return $this->pattern?->laidOut($node, [$children, $after]) ?? [$children, $after];
    }

    /**
     * A positive lookahead holds the text that follows it in the sequence,
     * and a positive lookbehind the text before it: what either generates is
     * laid over that text, not added at the ends of the sample.
     *
     * @param list<NodeInterface>             $children the nodes drawn in turn, the plain groups among them opened
     * @param list<int>                       $after    the fewest characters the children after each one add
     * @param array{0: int, 1: int|null}|null $wanted   the fewest and most characters they hold together, where a
     *                                                  length is asked of them
     */
    private function generateLaidOut(array $children, array $after, ?array $wanted = null): string
    {
        if ($this->sequenceDepth >= self::MAX_SEQUENCE_DEPTH) {
            throw new SampleGenerationException('No sample was built: sequence depth limit exceeded.');
        }

        $this->sequenceDepth++;
        $ahead = $this->textAhead;
        $text = '';
        $this->textsBefore[] = &$text;

        try {
            return $this->generateChildren($children, $after, $ahead, $text, $wanted);
        } finally {
            $this->textAhead = $ahead;
            array_pop($this->textsBefore);
            $this->sequenceDepth--;
        }
    }

    /**
     * Charge the entries a lookahead copies when it draws what follows it
     * again: a plain sequence or repetition copies none, so it is not
     * charged. Shared by nested lookaheads and retries for this sample.
     */
    private function reserveSequenceWork(int $entries): void
    {
        if ($entries > self::MAX_SEQUENCE_WORK - $this->sequenceWork) {
            throw new SampleGenerationException('No sample was built: sequence work limit exceeded.');
        }

        $this->sequenceWork += $entries;
    }

    /**
     * What one child of a sequence may hold so that the sequence holds the
     * length asked of it, the text drawn before it and what the children
     * after it add counted as they are known now: a reference to a group
     * that captured adds its text, and one to the child itself, a group
     * about to capture, adds what the child will hold.
     *
     * @param list<NodeInterface>        $children
     * @param array{0: int, 1: int|null} $wanted
     *
     * @return array{0: int, 1: int|null}
     */
    private function shareOf(array $children, int $index, array $wanted, int $done): array
    {
        $child = $children[$index];
        $times = 1;
        $restMin = 0;
        $restMax = 0;
        for ($next = $index + 1, $count = \count($children); $next < $count; $next++) {
            $after = $children[$next];
            $range = null;
            if ($after instanceof BackrefNode) {
                if ([$child] === $this->pattern?->groupsReferenced($after)) {
                    $times++;

                    continue;
                }

                foreach ($this->pattern?->numbersReferenced($after) ?? [] as $number) {
                    if (isset($this->captures[$number])) {
                        $range = [$this->textLength($this->captures[$number]), $this->textLength($this->captures[$number])];

                        break;
                    }
                }
            }

            $range ??= $this->plan?->range($after) ?? [0, null];
            $restMin += $range[0];
            $restMax = null === $restMax || null === $range[1] ? null : $restMax + $range[1];
        }

        $own = $this->plan?->range($child) ?? [0, null];
        $share = LengthPlan::share($wanted, $done, $own, $restMin, $this->eager ? $restMin : $restMax, $times);
        // The other way would have given this part another share: the
        // two ways draw two shapes.
        if (!$this->waysDiffer && $restMin !== $restMax) {
            $this->waysDiffer = $share !== LengthPlan::share($wanted, $done, $own, $restMin, $this->eager ? $restMax : $restMin, $times);
        }

        return $share;
    }

    /**
     * @param list<NodeInterface>             $children
     * @param list<int>                       $after    the fewest characters the children after each one add
     * @param array{0: int, 1: int|null}|null $wanted   the fewest and most characters the children hold together
     */
    private function generateChildren(array $children, array $after, int $ahead, string &$text, ?array $wanted = null): string
    {
        // Where each child's text starts, and the word boundary the next
        // text is read against.
        $starts = [];
        $boundary = null;
        $asksBoundary = true;
        foreach ($children as $index => $child) {
            $this->textAhead = $ahead;
            $starts[$index] = \strlen($text);
            if ($child instanceof GroupNode && GroupType::LookaheadPositive === $child->type) {
                // Its text laid over what follows, or before it, or after it:
                // the first that what is left of the sequence matches, as
                // lookaheads in a row each ask something of the same text.
                // None does: the whole is drawn again, while tries are left.
                $this->reserveSequenceWork(\count($children) - $index);
                $left = new SequenceNode(\array_slice($children, $index), $child->getStartPosition(), $child->getEndPosition());
                // What is asked of the next character is asked of both
                // texts: each starts where the lookahead stands.
                [$outside, $word] = [$this->nextOutside, $this->nextIsWord];
                do {
                    // The lookahead first: what it captures holds after it.
                    // Under a most, its text is drawn at its fewest, three
                    // draws in four: it lies over what follows and counts
                    // in the sample, whose most a longer one would pass.
                    [$this->nextOutside, $this->nextIsWord] = [$outside, $word];
                    $fewest = null === $wanted || null === $wanted[1] || null === $this->plan || 3 === $this->lookaheadDraws % 4
                        ? null
                        : $this->plan->range($child->child)[0];
                    $ahead = $this->acceptedIn($child->child, wanted: null === $fewest ? null : [$fewest, $fewest]);
                    [$this->nextOutside, $this->nextIsWord] = [$outside, $word];
                    $this->reserveSequenceWork(\count($children) - $index - 1);
                    // What is left of the length is asked of what follows.
                    $done = null === $wanted ? 0 : $this->textLength($text);
                    $rest = $this->generateLaidOut(
                        \array_slice($children, $index + 1),
                        \array_slice($after, $index + 1),
                        null === $wanted ? null : [max(0, $wanted[0] - $done), null === $wanted[1] ? null : max(0, $wanted[1] - $done)],
                    );
                    // What the sequence built before the lookahead counts
                    // against the limit too: a layout past it is not taken.
                    $room = self::MAX_SAMPLE_LENGTH - \strlen($text);
                    if (\strlen($rest) <= $room && $this->holds($child->child, $rest, '\\A', '')) {
                        return $text.$rest;
                    }

                    // The rest alone again, read with the groups it defines: a
                    // call in the lookahead may name one of them.
                    $laidOver = $this->overlay($ahead, $rest);
                    foreach (self::within($room, [$rest], $laidOver, [$ahead, $rest], [$rest, $ahead]) as $candidate) {
                        if ($this->holds($left, $candidate, '\\A', '')) {
                            return $text.$candidate;
                        }
                    }
                    // Each draw is checked, and its text counts: the draws
                    // end with the bytes a search may hold in vain.
                } while ($this->lookaheadDraws++ < self::MAX_LOOKAHEAD_DRAWS && !$this->spent());

                return $this->concatenate($text, ...$laidOver);
            }

            // "(*ACCEPT)" ends what it stands in: what follows it is not read.
            if ($child instanceof PcreVerbNode && 1 === LibraryPcre::match('/^ACCEPT(?::|$)/', $child->verb)) {
                $this->accepted = true;

                return $text;
            }

            if ($child instanceof GroupNode && GroupType::LookbehindPositive === $child->type) {
                $this->layBehind($child->child);

                continue;
            }

            $this->textAhead = $ahead + $after[$index];
            if (null === $wanted) {
                $piece = $child->accept($this);
            } else {
                $this->wanted = $this->shareOf($children, $index, $wanted, $this->textLength($text));
                $piece = $child->accept($this);
                $this->wanted = null;
            }
            if ($child instanceof AssertionNode && ('b' === $child->value || 'B' === $child->value)) {
                [$boundary, $asksBoundary] = [$index, 'b' === $child->value];
            } elseif (null !== $boundary && '' !== $piece) {
                $before = $children[$boundary - 1] ?? null;
                if (null !== $before) {
                    $text = $this->keepingBoundary($text, $piece, $asksBoundary, $before, $starts[$boundary - 1]);
                }
                $boundary = null;
            }

            // Joined here where it fits, which it nearly always does.
            $text = \strlen($piece) <= self::MAX_SAMPLE_LENGTH - \strlen($text) ? $text.$piece : $this->concatenate($text, $piece);
            if ($this->accepted) {
                return $text;
            }
        }

        return $text;
    }

    /**
     * A positive lookbehind reads the text before it, what the groups
     * around hold before this one included. Text that does not satisfy it
     * is changed: where it is shorter than what the lookbehind reads, what
     * it lacks is put before it all; else the lookbehind's text is laid
     * over its end.
     */
    private function layBehind(NodeInterface $body): void
    {
        $before = $this->concatenate(...$this->textsBefore);
        if ($this->holds($body, $before, '', '\\z')) {
            return;
        }

        // The body is drawn on its own: a lookbehind in it reads the
        // body's text, and puts before it what it lacks. What is asked of
        // the next character is asked of the text after the lookbehind,
        // and a boundary at the start of the body is not at the start of
        // the sample.
        [$texts, $outside, $word, $boundary, $putBefore] = [$this->textsBefore, $this->nextOutside, $this->nextIsWord, $this->boundaryAtStart, $this->putBefore];
        $this->textsBefore = [];
        $this->nextOutside = '';
        $this->nextIsWord = null;

        try {
            $behind = $this->acceptedIn($body);
        } finally {
            [$this->textsBefore, $this->nextOutside, $this->nextIsWord, $this->boundaryAtStart, $this->putBefore] = [$texts, $outside, $word, $boundary, $putBefore];
        }

        $missing = $this->textLength($behind) - $this->textLength($before);
        if ($missing > 0 && $this->holds($body, $this->textTo($behind, $missing).$before, '', '\\z')) {
            $lacking = $this->textTo($behind, $missing);
            $this->textsBefore[0] = $this->concatenate($lacking, $this->textsBefore[0]);
            $this->putBefore += \strlen($lacking);

            return;
        }

        // Laid over the end of the texts before, the nearest first.
        for ($index = \count($this->textsBefore) - 1; $index >= 0 && '' !== $behind; $index--) {
            $own = $this->textsBefore[$index];
            $taken = min($this->textLength($own), $this->textLength($behind));
            $this->textsBefore[$index] = $this->textTo($own, $this->textLength($own) - $taken).$this->textFrom($behind, $this->textLength($behind) - $taken);
            $behind = $this->textTo($behind, $this->textLength($behind) - $taken);
        }

        $this->textsBefore[0] = $this->concatenate($behind, $this->textsBefore[0]);
        $this->putBefore += \strlen($behind);
    }

    /**
     * The text before a word boundary, changed where the text after it
     * breaks the boundary: the node before it, a set of characters or a
     * repeat of one, ends with a word character or with none as the
     * boundary asks, its last character drawn again, or one more added
     * where it repeated no time. Any other node keeps its text.
     *
     * @param bool $boundary whether "\b" asks, rather than "\B"
     * @param int  $start    where the text of the node before starts
     */
    private function keepingBoundary(string $text, string $after, bool $boundary, NodeInterface $before, int $start): string
    {
        $wordAfter = $this->isWordCharacter($after);
        if (($this->isWordCharacter($this->characterBefore()) !== $wordAfter) === $boundary) {
            return $text;
        }

        $set = $before instanceof QuantifierNode ? $before->node : $before;
        if ($set instanceof LiteralNode || !$this->drawsOneCharacter($set)) {
            return $text;
        }

        $written = $this->written($set);
        if (null === $written) {
            return $text;
        }

        $characters = $this->charactersWithProperty(($boundary === $wordAfter ? '(?!\\w)' : '(?=\\w)').$this->modes().$written, "\x01", true);
        if ([] === $characters) {
            return $text;
        }

        if (\strlen($text) > $start) {
            return $this->textTo($text, $this->textLength($text) - 1).$this->getRandomChar($characters);
        }

        if ($before instanceof QuantifierNode && null !== $before->bounds && 0 !== $before->bounds->max) {
            return $this->concatenate($text, $this->getRandomChar($characters));
        }

        return $text;
    }

    /**
     * How many characters may follow an alternative: none after one that
     * ends the subject, any number after the others. "$" and "\Z" let a
     * final newline follow, which what the pattern still adds seldom is.
     */
    private function roomAfter(NodeInterface $alternative): int
    {
        $last = $alternative instanceof SequenceNode ? ($alternative->children[\count($alternative->children) - 1] ?? null) : $alternative;

        return match (true) {
            $last instanceof AssertionNode && 'z' === $last->value => 0,
            $last instanceof AssertionNode && 'Z' === $last->value => 0,
            $last instanceof AnchorNode && '$' === $last->value && !$this->dollarEndsLine => 0,
            default => \PHP_INT_MAX,
        };
    }

    /**
     * The fewest characters a node matches. A call counts what it runs; a
     * reference, or a call inside another node, counts none.
     */
    private function minLength(NodeInterface $node): int
    {
        return $this->pattern?->minLength($node) ?? $this->lengthRange($node)[0];
    }

    /**
     * The fewest and most characters a node matches, counted once for a
     * node of the pattern.
     *
     * @return array{0: int, 1: int|null}
     */
    private function lengthRange(NodeInterface $node): array
    {
        return $this->pattern?->lengthRange($node) ?? $node->accept(new LengthRangeCalculator($this->unicode));
    }

    /**
     * Whether "(?(VERSION...)" holds on a PCRE2 release.
     */
    private static function versionConditionHolds(VersionConditionNode $condition, int $major, int $minor): bool
    {
        [$wantedMajor, $wantedMinor] = explode('.', $condition->version.'.0');
        $tens = 1 === \strlen($wantedMinor) && [$major, $minor] < [10, 47] ? 10 : 1;
        $running = [$major, $minor] <=> [(int) $wantedMajor, (int) $wantedMinor * $tens];

        return '=' === $condition->operator ? 0 === $running : $running >= 0;
    }

    /**
     * The text of a call or an assertion: a "(*ACCEPT)" in it ends it, and
     * no more. Laid out as a sequence, a lookahead in it gives its text.
     *
     * @param array{0: int, 1: int|null}|null $wanted the fewest and most characters asked of a text that does not
     *                                                stand in place: null for any
     */
    private function acceptedIn(NodeInterface $node, bool $asSequence = false, bool $inPlace = false, ?array $wanted = null): string
    {
        // A lookaround's or a scan's text stands over the subject, not
        // before what follows it: nothing it holds is refused for lack of
        // room. A call's text stands in the call's place.
        $ahead = $this->textAhead;
        $this->textAhead = $inPlace ? $ahead : 0;
        // Nor is the sample's length asked of it: the length is the
        // sample's, and a call alone adds its text to it. A lookahead
        // under a most is asked its own fewest.
        if (!$inPlace) {
            $this->wanted = $wanted;
        }

        try {
            $text = $asSequence ? $this->generateSequence($node) : $node->accept($this);
        } finally {
            $this->textAhead = $ahead;
        }
        $this->accepted = false;

        return $text;
    }

    /**
     * A capture a substring scan reads must start with what the scan's body
     * matches: the body's sample is put before the text, or in its place,
     * where the group still matches the whole of it.
     */
    private function fitScans(int $number, GroupNode $group, string $text): string
    {
        // No scan reads most groups; a group inside the body of a scan that
        // reads it is fitted once.
        if (!isset($this->pattern?->scansByGroup[$number]) || isset($this->fitting[$number])) {
            return $text;
        }

        $this->fitting[$number] = true;

        try {
            return $this->fitScansOnce($number, $group, $text);
        } finally {
            unset($this->fitting[$number]);
        }
    }

    private function fitScansOnce(int $number, GroupNode $group, string $text): string
    {
        foreach ($this->pattern?->scansByGroup[$number] ?? [] as $body) {
            $captured = $this->scanned($body, $text);

            // Laid out as a sequence, so a lookahead in it gives its text;
            // drawn again where the group takes none of it. What is asked
            // of the next character is asked of the text after the group.
            [$outside, $word] = [$this->nextOutside, $this->nextIsWord];
            for ($draw = 0; null === $captured && $draw < self::MAX_SCAN_DRAWS; $draw++) {
                $this->nextOutside = '';
                $this->nextIsWord = null;
                $prefix = $this->acceptedIn($body, true);
                foreach ([$prefix.$text, $prefix] as $candidate) {
                    $captured = $this->holds($group->child, $candidate, '\\A', '\\z') ? $this->scanned($body, $candidate) : null;
                    if (null !== $captured) {
                        $text = $candidate;

                        break;
                    }
                }
            }
            [$this->nextOutside, $this->nextIsWord] = [$outside, $word];

            // What the groups of the scan captured in the text holds for
            // the references after it.
            foreach ($this->pattern->groupsByNumber as $inner => $innerGroup) {
                $held = $captured[$inner] ?? null;
                if (\is_string($held) && $innerGroup->startPosition >= $body->getStartPosition() && $innerGroup->endPosition <= $body->getEndPosition()) {
                    $this->captures[$inner] = $held;
                    if (null !== $innerGroup->name) {
                        $this->captures[$innerGroup->name] = $held;
                    }
                }
            }
        }

        return $text;
    }

    /**
     * What the groups of a scan's body capture in the text of the group it
     * reads, by group number, or null where the body does not match it. The
     * body matches from the start of the text to no further than its end,
     * and a lookbehind in it reads what stands before the text.
     *
     * @return array<int|string, string|array{string|null, int}|null>|null
     */
    private function scanned(NodeInterface $body, string $text): ?array
    {
        $before = $this->concatenate(...$this->textsBefore);
        $skipped = $this->textLength($before);
        if ($skipped > self::MAX_COUNT || \strlen($before) > self::MAX_SAMPLE_LENGTH - \strlen($text)) {
            [$before, $skipped] = ['', 0];
        }

        $match = $this->checked($this->inContext($body, '\\A(?s:.{'.$skipped.'})', ''), $before.$text, \PREG_UNMATCHED_AS_NULL);

        return true === $match->matched ? $match->groups : null;
    }

    /**
     * Whether the text already satisfies a lookaround's body where it stands,
     * so it is left as it is: "red" before "\b(?<=\w)".
     */
    private function holds(NodeInterface $body, string $text, string $before, string $after): bool
    {
        // Checked by the engine, as generate() checks its samples.
        return true === $this->checked($this->inContext($body, $before, $after), $text)->matched;
    }

    /**
     * A part of the pattern as a pattern of its own, between what must
     * stand before and after it. Its groups keep the numbers the whole
     * pattern gives them, so a reference or a call in it names the group it
     * names there: as many empty groups as the pattern opens before the
     * part are defined first.
     */
    private function inContext(NodeInterface $body, string $before, string $after): string
    {
        // Written once for a node of the pattern.
        $write = function () use ($body): string {
            $opened = $this->pattern?->openedBefore($body->getStartPosition()) ?? 0;

            return (0 === $opened ? '' : '(?(DEFINE)'.str_repeat('()', $opened).')').'(?:'.$body->accept(PatternPrinter::asWritten()).')';
        };

        return "\x01".$before.($this->pattern?->text($body, 'part', $write) ?? $write()).$after."\x01".($this->unicode ? 'u' : '');
    }

    /**
     * What the engine answers for the pattern and the subject, as
     * preg_match($pattern, $subject) answers it. Where "\K" moves the start
     * of the match past its end, the call that passes $matches fails and
     * the call that does not answers 1: that answer is the one given, with
     * no group.
     *
     * @param int-mask<0, \PREG_UNMATCHED_AS_NULL> $flags
     * @param PcreLimits|null                      $limits the limits it runs under; those of the caller when null
     */
    private function matched(string $pattern, string $subject, int $flags = 0, ?PcreLimits $limits = null): PcreMatch
    {
        $limits = $this->limitsOfASearch($pattern, $subject, $limits);
        $match = $this->engine->match($pattern, $subject, $flags, 0, $limits);
        if (null === $match->matched && self::START_PAST_END === $match->error) {
            return $this->engine->test($pattern, $subject, $limits);
        }

        return $match;
    }

    /**
     * Whether a text drawn for a sample, which the pattern checked matches,
     * is matched by what else reads it: by the pattern as written, where a
     * class of it was written as the target reads it, as a sample holds
     * characters both read alike; and by the JIT, where it reads a skip of
     * the pattern otherwise.
     *
     * The JIT is not given the text: the interpreter is asked for the
     * patterns whose match is known to be one of the JIT, the one that
     * matches at its first start alone first. The one that stops at a skip
     * is searched from there: a skip met before the sample may move the
     * search past it.
     */
    private function matchedByAll(PreparedPattern $pattern, string $text, int $start, ?int $steps): bool
    {
        if (null !== $pattern->asWritten && !$this->matchedToo($pattern->asWritten, $text, $start, $steps)) {
            return false;
        }

        foreach ($pattern->skips as $skips) {
            $matched = (null !== $skips->atStart && true === $this->atItsStart($skips->atStart, $text, 0, 0, null !== $steps)->matched)
                || (null !== $skips->settled && $this->matchedToo($skips->settled, $text, 0, $steps))
                || ($skips->exact && null !== $skips->pattern && $this->matchedToo($skips->pattern, $text, $start, $steps));
            if (!$matched) {
                $this->refusedByTheJit++;

                return false;
            }
        }

        return true;
    }

    /**
     * Whether the running engine matches a text drawn for a sample with a
     * pattern that stands beside the one checked. It is asked where the
     * sample starts first, then at the other starts under the steps and
     * the bytes checked() counts.
     */
    private function matchedToo(string $written, string $text, int $start, ?int $steps): bool
    {
        if (null === $steps && !$this->skipsToAName($written)) {
            return true === $this->owed($written, $text)->matched;
        }
        if ($this->searchTries($written, $start) && true === $this->atItsStart($written, $text, 0, $start, null !== $steps)->matched) {
            return true;
        }
        if (!$this->maySearch($text)) {
            $this->startsUnsearched++;

            return false;
        }

        return true === $this->matched($written, $text, 0, null === $steps ? null : self::limitsWithin($steps, $text))->matched;
    }

    /**
     * What the engine answers for a text drawn for a sample: the sample,
     * a part of it read against an assertion, or the sample with text
     * around it. A check the engine gives up on, past a limit of its own,
     * is counted over every draw of the sample: one that many cost what
     * the limit allows each, and the last a sample may take ends the
     * search for it. Each string given is counted with its bytes: those
     * end the search for a sample too, once they are as many as a search
     * may hold in vain.
     *
     * Where $start is given, the string is one a sample is searched among,
     * and the sample starts at that byte. Past the draws a sample is owed,
     * it is limited: the engine is asked first whether a match starts
     * there (see atItsStart()); refused there, the string is searched at
     * every start, each under its share of $steps, and one that needs more
     * is given up on as well. The two count as one string tried.
     *
     * No limit of the engine bounds the characters the starts read, each
     * the rest of a long run in a step or two: a string whose other starts
     * would read past the most those of one sample may is checked where
     * the sample starts alone.
     *
     * @param int-mask<0, \PREG_UNMATCHED_AS_NULL> $flags
     * @param int|null                             $steps the steps the starts of the string share; null for a
     *                                                    draw a sample is owed, under the caller's limits
     *
     * @throws SampleGenerationException when the engine gave up on as many checks as a sample may take
     */
    private function checked(string $pattern, string $subject, int $flags = 0, ?int $start = null, ?int $steps = self::MAX_CHECK_STEPS): PcreMatch
    {
        if (null !== $start && null === $steps && !$this->skipsToAName($pattern)) {
            $match = $this->owed($pattern, $subject);
        } else {
            $share = null === $start || null === $steps ? null : self::limitsWithin($steps, $subject);
            $searched = null === $start || $this->maySearch($subject);
            $match = null;
            // A pattern whose search may end before the sample is searched as
            // preg_match() searches it, or not at all. One that skips to a name
            // has its start tried alone first, where the skip starts nothing
            // again: its search is given few steps.
            if (null !== $start && (null !== $share || !$searched || $this->skipsToAName($pattern)) && $this->searchTries($pattern, $start)) {
                $match = $this->atItsStart($pattern, $subject, $flags, $start, null !== $steps);
            }
            if (true !== $match?->matched) {
                if ($searched) {
                    $match = $this->matched($pattern, $subject, $flags, $share);
                } else {
                    $this->startsUnsearched++;
                    $match ??= new PcreMatch(false);
                }
            }
        }

        $this->triedStrings++;
        $this->triedBytes += \strlen($subject);
        if (null === $match->matched && \in_array($match->pcreError, self::LIMIT_ERRORS, true)) {
            // Its bytes count twice: the next string as long is given up
            // on more often than not, and costs as much to draw.
            $this->givenUpBytes += \strlen($subject);
            $this->engineError = (string) $match->error;
            if (++$this->gaveUp >= self::MAX_GIVE_UPS) {
                throw $this->gaveUpOn();
            }
        }

        return $match;
    }

    /**
     * What preg_match() answers for a draw a sample is owed: at its first
     * start under the caller's limits, as preg_match() runs it, then at
     * the others, whose reads are counted.
     */
    private function owed(string $pattern, string $subject): PcreMatch
    {
        $searched = $this->maySearch($subject);
        $match = $this->atItsStart($pattern, $subject, 0, 0, false);
        if (true === $match->matched) {
            return $match;
        }
        if (!$searched) {
            $this->startsUnsearched++;

            return $match;
        }

        if (false === $match->matched) {
            return $this->atItsOtherStarts($pattern, $subject);
        }

        // The engine gave up at the first start, and gives up there again,
        // unless it passes over it: no match begins with the character
        // there, which only the text of an assertion puts before a sample.
        return null === $this->pattern || ($this->pattern->readsAround() && !$this->pattern->startsAnchored())
            ? $this->matched($pattern, $subject)
            : $match;
    }

    /**
     * What preg_match() answers for a string its first start refuses. The
     * backtrack limit counts the steps of each start, not the bytes a step
     * reads, and each may read the rest of the string: the starts of
     * "a+[a-z]*+xz" read the cube of the length of a run of letters. The
     * starts are so given few steps, then four times more for those that
     * need them, and what those steps may read is counted: the starts of
     * one string may read half of what is left of MAX_SEARCHED_BYTES for
     * one sample. Past it, two are tried under the caller's limits, the
     * first undecided and the one the match was drawn at, and the string is
     * refused where both refuse it.
     *
     * All the starts are asked in one call, the engine passing over those
     * where no match begins, as long as each may be given the steps; one
     * at a time past that. The few steps given first are not counted: they
     * read what maySearch() counts a few times over. The pattern, which a
     * call for each start reads again, is. A pattern that may read "\G",
     * which holds where the search begins and at no other start, or
     * "(*NOTEMPTY_ATSTART)", which refuses an empty match there alone, has
     * its starts asked in one call alone: past the steps that are counted,
     * that call runs under the caller's limits.
     */
    private function atItsOtherStarts(string $pattern, string $subject): PcreMatch
    {
        // An empty string has no other start, and the "A" modifier tries
        // none.
        if ('' === $subject || str_contains(self::modifiers($pattern), 'A')) {
            return new PcreMatch(false);
        }

        $length = \strlen($subject);
        [$starts, $most] = null === $this->pattern ? [$length, $length] : self::otherStarts($this->pattern, $subject);
        $unicode = $this->pattern->unicode ?? false;
        $second = self::widthAt($subject, 0, $unicode);
        $asOne = self::readsWhereTheSearchBegins($pattern);
        // A verb met at one start may end the search or move it, and under
        // a newline of two characters the engine passes over the start
        // between them.
        $passesOver = $asOne || $this->mayEndTheSearch($pattern) || str_contains($subject, "\r\n");
        $allowed = intdiv(self::MAX_SEARCHED_BYTES - $this->readAgain, 2);

        $steps = self::FIRST_STEPS;
        while (true) {
            $limits = self::limitsOf($steps);
            $match = $this->engine->match($pattern, $subject, 0, $passesOver ? 0 : $second, $limits);
            if (null === $limits || \PREG_BACKTRACK_LIMIT_ERROR !== $match->pcreError) {
                return self::START_PAST_END === $match->error ? $this->matched($pattern, $subject) : $match;
            }

            $read = $starts * ($most + self::BYTES_OF_A_STEP) * self::MORE_STEPS * $steps;
            if ($read > intdiv($allowed, 4)) {
                break;
            }
            $this->readAgain += $read;
            $steps *= self::MORE_STEPS;
        }

        if ($asOne) {
            return $this->matched($pattern, $subject);
        }

        // A start that matches, or that the engine gives up on, is the
        // answer of the search where every start before it was refused.
        // Where one is undecided, the search may give up before it: it is
        // made, as preg_match() makes it.
        $undecided = self::startsFrom($second, $subject, $unicode);
        $written = self::BYTES_OF_A_PATTERN_BYTE * \strlen($pattern);
        for ($counted = 0; ; $steps *= self::MORE_STEPS) {
            $limits = self::limitsOf($steps);
            $left = [];
            foreach ($undecided as $start) {
                $read = $written + (self::FIRST_STEPS === $steps ? 0 : $steps * (min($most, $length - $start) + self::BYTES_OF_A_STEP));
                $counted += $read;
                if ($counted > $allowed) {
                    break 2;
                }
                $this->readAgain += $read;
                $match = $this->engine->match($pattern.'A', $subject, 0, $start, $limits);
                if (null !== $limits && \PREG_BACKTRACK_LIMIT_ERROR === $match->pcreError) {
                    $left[] = $start;
                } elseif (false !== $match->matched) {
                    return $passesOver || [] !== $left || self::START_PAST_END === $match->error ? $this->matched($pattern, $subject) : $match;
                }
            }
            if ([] === $left) {
                return new PcreMatch(false);
            }
            $undecided = $left;
        }

        // Every start before the first undecided was refused: where that
        // one matches, or the engine gives up on it, so does the search.
        foreach ([$left[0] ?? $start, $this->drawnAt[$subject] ?? 0] as $start) {
            if ($start > 0 && false !== $this->engine->match($pattern.'A', $subject, 0, $start)->matched) {
                return $this->matched($pattern, $subject);
            }
        }
        $this->startsUnsearched++;

        return new PcreMatch(false);
    }

    /**
     * The starts a search of the text tries from an offset on, one for
     * each character, the last at its end.
     *
     * @return \Generator<int, int>
     */
    private static function startsFrom(int $start, string $text, bool $unicode): \Generator
    {
        for ($length = \strlen($text); $start <= $length; $start += self::widthAt($text, $start, $unicode)) {
            yield $start;
        }
    }

    /**
     * What the engine answers for the string where the sample starts, and
     * nowhere else, the "A" modifier anchoring the search at that offset:
     * under the caller's limits for a draw a sample is owed. A limited
     * string is given the steps that would read MAX_START_BYTES, each
     * reading the whole string, and the first to need more is checked
     * again under the caller's limits, where the engine gave up on none
     * before.
     *
     * @param int-mask<0, \PREG_UNMATCHED_AS_NULL> $flags
     */
    private function atItsStart(string $pattern, string $subject, int $flags, int $start, bool $limited): PcreMatch
    {
        $limits = $limited ? self::limitsWithin(self::MAX_START_BYTES, $subject) : null;
        $match = $this->engine->match($pattern.'A', $subject, $flags, $start, $limits);
        if (null !== $limits && !$this->longStart && 0 === $this->gaveUp && \in_array($match->pcreError, self::LIMIT_ERRORS, true)) {
            $this->longStart = true;
            $match = $this->engine->match($pattern.'A', $subject, $flags, $start);
        }

        // Where "\K" moved the start of the match past its end, the match
        // stands: the call given no $matches answers 1 there.
        return null === $match->matched && self::START_PAST_END === $match->error ? new PcreMatch(true) : $match;
    }

    /**
     * Whether every start of the string may be searched: the bytes those
     * past the first may read are counted over the strings tried for one
     * sample, up to MAX_SEARCHED_BYTES. The square of its length bounds
     * them, and is enough for a short string; a pattern "^" anchors, or
     * that matches a few characters at most, has them read fewer.
     */
    private function maySearch(string $subject): bool
    {
        $left = self::MAX_SEARCHED_BYTES - $this->searchedBytes;
        $reads = \strlen($subject) * \strlen($subject);
        if ($reads > $left && null !== $this->pattern) {
            $reads = self::readByTheOtherStarts($this->pattern, $subject);
        }
        if ($reads > $left) {
            return false;
        }
        $this->searchedBytes += $reads;

        return true;
    }

    /**
     * The bytes the starts of the text past its first may read: for each,
     * as many as the text holds, or the most a match reads. None where the
     * "A" modifier, "^" or "\A" anchors the pattern, in a group or not. The
     * engine tries no start fewer bytes than its shortest match hold remain
     * after, up to 65,535: PCRE2 keeps that length in two bytes, and learns
     * none past "(*ACCEPT)" or "(*NO_START_OPT)".
     */
    private static function readByTheOtherStarts(PreparedPattern $pattern, string $text): int
    {
        [$starts, $most] = self::otherStarts($pattern, $text);

        return $starts * $most;
    }

    /**
     * How many starts of the text past its first the engine tries, and the
     * most bytes a match from one reads, as readByTheOtherStarts() counts
     * them.
     *
     * @return array{0: int, 1: int}
     */
    private static function otherStarts(PreparedPattern $pattern, string $text): array
    {
        if ('' === $text || str_contains($pattern->tree->flags, 'A') || $pattern->startsAnchored()) {
            return [0, 0];
        }

        $checked = (string) $pattern->checked;
        [$fewest, $most] = $pattern->lengthRange($pattern->tree->pattern);
        $fewest = str_contains($checked, '(*ACCEPT') || str_contains($checked, '(*NO_START_OPT') ? 0 : min($fewest, 65535);
        $most = $pattern->readsAround() || null === $most ? \strlen($text) : min(\strlen($text), $most * ($pattern->unicode ? 4 : 1));

        return [max(0, \strlen($text) - self::widthAt($text, 0, $pattern->unicode) + 1 - $fewest), $most];
    }

    /**
     * How many bytes the character of the text at the offset holds, as the
     * pattern reads it: the next start of a search is past them. One at
     * the end of the text, where the last start is.
     */
    private static function widthAt(string $text, int $offset, bool $unicode): int
    {
        $lead = $unicode && isset($text[$offset]) ? \ord($text[$offset]) : 0;

        return match (true) {
            $lead < 0xC0 => 1,
            $lead < 0xE0 => 2,
            $lead < 0xF0 => 3,
            default => 4,
        };
    }

    /**
     * What the engine answers for an edit of a near miss: at its first
     * start under the caller's limits, then at every other start. A search
     * that reads the string again from each start costs the square of its
     * length: the edits of a sample of a million bytes took minutes. The
     * engine does not count the characters a step reads, as each of
     * "a{1000}": the bytes the other starts may read, as many as the
     * string holds or the most a match reads, are counted for one near
     * miss, and an edit past MAX_SEARCHED_BYTES of them is given up on.
     * Where no length is asked, the other starts are searched, as a
     * string past the draws a sample is owed, under a share of
     * MAX_CHECK_STEPS each.
     *
     * A pattern the "A" modifier, "^" or "\A" anchors, in a group or not,
     * has no other start;
     * one that may read "\G", or holds a verb that moves or ends the
     * search past a start, is searched from its first start.
     *
     * @param bool $shared     whether no length is asked
     * @param int  $searched   the bytes the other starts of the edits before may have read
     * @param bool $everyStart whether the pattern checked is searched at every start, where the "A" modifier ties the
     *                         one the near miss is of to the first
     */
    private function edited(PreparedPattern $pattern, string $checked, string $text, bool $shared, int &$searched, bool $everyStart = false): PcreMatch
    {
        // No share, where the caller's backtrack limit is lower, leaves the
        // caller's limits: they do not bound the bytes a step reads, which
        // are counted all the same.
        $share = $shared ? self::limitsWithin(self::MAX_CHECK_STEPS, $text) : null;
        $first = $this->engine->match($checked.'A', $text);
        if (null === $first->matched && self::START_PAST_END === $first->error) {
            // The match stands, its start moved past its end by "\K".
            return new PcreMatch(true);
        }
        // An empty string has no other start, and the engine refuses an
        // offset past the end; but it is tried again where a skip found no
        // mark, which the "A" modifier rules out.
        if (false !== $first->matched || ('' === $text && !str_contains($checked, '(*SKIP:')) || (!$everyStart && str_contains($pattern->tree->flags, 'A')) || $pattern->startsAnchored()) {
            return $first;
        }

        $reads = $everyStart ? \strlen($text) * \strlen($text) : self::readByTheOtherStarts($pattern, $text);
        if ($reads > self::MAX_SEARCHED_BYTES - $searched) {
            return new PcreMatch(null, [], self::PAST_THE_SEARCHED_BYTES);
        }
        $searched += $reads;

        // A start refused at once costs two steps: "^" under "m" at each
        // start of a million bytes is no search the engine gives up on.
        $limits = null === $share ? null : new PcreLimits(max(2, $share->backtrackLimit), $share->recursionLimit);
        if (self::readsWhereTheSearchBegins($checked) || str_contains($checked, '(*COMMIT') || str_contains($checked, '(*SKIP')) {
            return $this->matched($checked, $text, 0, $limits);
        }

        $rest = $this->engine->match($checked, $text, 0, self::widthAt($text, 0, $pattern->unicode), $limits);

        return null === $rest->matched && self::START_PAST_END === $rest->error ? new PcreMatch(true) : $rest;
    }

    /**
     * What the JIT answers for an edit the interpreter refuses, asked of the
     * interpreter: a refusal where it stops at no skip is one of the JIT
     * too, and where it does, a refusal of the pattern that matches every
     * string the JIT matches. A match where neither is known.
     */
    private function editedUnderTheJit(PreparedPattern $pattern, SkipsUnderTheJit $skips, string $text, bool $shared, int &$searched): PcreMatch
    {
        $match = null === $skips->settled ? null : $this->edited($pattern, $skips->settled, $text, $shared, $searched);
        if (null !== $match && null !== $match->matched) {
            return $match;
        }

        $match = null === $skips->pattern ? null : $this->edited($pattern, $skips->pattern, $text, $shared, $searched, $skips->everyStart);

        return null === $match || \PREG_INTERNAL_ERROR === $match->pcreError ? new PcreMatch(true) : $match;
    }

    /**
     * Whether the pattern may hold what is read otherwise at the start of
     * the search than at the others: "\G", or "(*NOTEMPTY_ATSTART)", which
     * refuses an empty match there alone.
     */
    private static function readsWhereTheSearchBegins(string $pattern): bool
    {
        return str_contains($pattern, '\G') || str_contains($pattern, '(*NOTEMPTY_ATSTART)');
    }

    /**
     * Whether preg_match() tries the start at the offset as the "A"
     * modifier tries it there, whatever the starts before it gave. It does
     * at the first byte. Past it, not where "\G" may be read, which holds
     * there and at no other start of preg_match(); nor where the "A"
     * modifier tries the first start alone, or where a start before the
     * offset may end the search, failing past "(*COMMIT)", or move it past
     * the offset, failing past "(*SKIP)". The verbs are those the pattern
     * read runs; of a pattern it did not read, those its text spells.
     */
    private function searchTries(string $pattern, int $start): bool
    {
        if (0 === $start) {
            return true;
        }
        if (self::readsWhereTheSearchBegins($pattern)) {
            return false;
        }

        return !str_contains(self::modifiers($pattern), 'A') && !$this->mayEndTheSearch($pattern);
    }

    /**
     * The modifiers of a pattern, which follow the closing delimiter, no
     * letter: the pattern checked is written again, with no space among
     * them.
     */
    private static function modifiers(string $pattern): string
    {
        return substr($pattern, \strlen(rtrim($pattern, 'a..zA..Z')));
    }

    /**
     * Whether the pattern runs "(*COMMIT)" or "(*SKIP)": as it was read,
     * or as its text spells them where it was not.
     */
    private function mayEndTheSearch(string $pattern): bool
    {
        return null !== $this->pattern && $pattern === $this->pattern->checked
            ? $this->pattern->mayEndTheSearch()
            : str_contains($pattern, '(*COMMIT') || str_contains($pattern, '(*SKIP');
    }

    /**
     * The limits a string past the draws a sample is owed is checked
     * under: the caller's recursion limit, and the backtrack limit a start
     * of it may take. The budget is one of steps, shared between the starts
     * of the string, or one of the bytes one start reads, each step reading
     * the whole string: either is divided by as many as the string holds.
     * Null, the caller's limits, where that is no less than the caller's
     * backtrack limit, or where the settings cannot be read or changed.
     */
    private static function limitsWithin(int $budget, string $subject): ?PcreLimits
    {
        return self::limitsOf(intdiv($budget, \strlen($subject) + 1));
    }

    /**
     * The limits a search of the subject runs under, those given or, where
     * the pattern runs "(*SKIP:NAME)", fewer steps: the interpreter starts
     * an attempt again for each such skip whose mark it does not find, and
     * the backtrack limit counts each start alone. An attempt may then take
     * the square of its limit: the squares of all of them stay under
     * MAX_CHECK_STEPS, or for the first MAX_GIVE_UPS searches of one sample
     * under MAX_START_BYTES, as a long sample may match only where the skip
     * is ignored, once its start is read again.
     */
    private function limitsOfASearch(string $pattern, string $subject, ?PcreLimits $limits): ?PcreLimits
    {
        if (!$this->skipsToAName($pattern)) {
            return $limits;
        }

        $squares = ++$this->restartedSearches > self::MAX_GIVE_UPS ? self::MAX_CHECK_STEPS : self::MAX_START_BYTES;
        $most = self::limitsOf((int) sqrt(intdiv($squares, \strlen($subject) + 1)));

        return null === $most || (null !== $limits && $limits->backtrackLimit <= $most->backtrackLimit) ? $limits : $most;
    }

    /**
     * Whether the pattern runs "(*SKIP:NAME)": as it was read, or as its
     * text spells it where it was not.
     */
    private function skipsToAName(string $pattern): bool
    {
        return null !== $this->pattern && $pattern === $this->pattern->checked
            ? $this->pattern->skipsToAName()
            : str_contains($pattern, '(*SKIP:');
    }

    /**
     * The limits that let one start take so many steps, under the caller's
     * recursion limit; null as limitsWithin() says.
     */
    private static function limitsOf(int $share): ?PcreLimits
    {
        $backtrack = \function_exists('ini_get') && \function_exists('ini_set') ? ini_get('pcre.backtrack_limit') : false;
        $recursion = \function_exists('ini_get') ? ini_get('pcre.recursion_limit') : false;
        if (false === $backtrack || false === $recursion || $share >= (int) $backtrack) {
            return null;
        }

        return new PcreLimits(max(1, $share), max(1, (int) $recursion));
    }

    /**
     * Whether the strings tried for the sample searched held as many
     * bytes as a search may hold in vain.
     */
    private function spent(): bool
    {
        return $this->triedBytes + $this->givenUpBytes >= self::MAX_IDLE_BYTES;
    }

    /**
     * The failure of a sample the engine gave up checking.
     */
    private function gaveUpOn(): SampleGenerationException
    {
        $regex = $this->pattern?->regex;

        return new SampleGenerationException(null === $regex
            ? \sprintf('No sample was built: the engine gave up checking %d of its parts (%s).', $this->gaveUp, $this->engineError)
            : \sprintf('No sample matching %s was found: the engine gave up checking %d of the samples (%s).', (string) $regex, $this->gaveUp, $this->engineError));
    }

    /**
     * A plain "(?:...)" in a sequence is laid out inside it, so a lookahead
     * that closes the group holds the text after it: "(?:\b(?=\w))red".
     *
     * @param array<NodeInterface> $children
     *
     * @return list<NodeInterface>
     */
    private function withPlainGroupsOpened(array $children): array
    {
        $opened = [];
        foreach ($children as $child) {
            // What takes no text, repeated, is generated once: each turn
            // stands at the same place.
            if ($child instanceof QuantifierNode && 0 === $this->lengthRange($child->node)[1]
                && $this->parseQuantifierRange($child)[0] > 0) {
                array_push($opened, ...$this->withPlainGroupsOpened([$child->node]));

                continue;
            }

            if ($child instanceof GroupNode && GroupType::NonCapturing === $child->type && null === $child->flags
                && !$this->setsFlags($child->child)) {
                $inner = $child->child instanceof SequenceNode ? $child->child->children : [$child->child];
                array_push($opened, ...$this->withPlainGroupsOpened($inner));

                continue;
            }

            $opened[] = $child;
        }

        return $opened;
    }

    /**
     * Whether "(?s)" or its like stands directly in a node: laid out in the
     * sequence around, it would set its flags past the group that ends them.
     */
    private function setsFlags(NodeInterface $node): bool
    {
        foreach ($node instanceof SequenceNode ? $node->children : [$node] as $child) {
            if ($child instanceof GroupNode && GroupType::InlineFlags === $child->type
                && $child->child instanceof LiteralNode && '' === $child->child->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * The "s" and "m" flags an inline setting turns on or off, as "s-m", or
     * "^" to turn them all off first.
     */
    private function applyFlags(string $flags): void
    {
        [$on, $off] = explode('-', $flags, 2) + [1 => ''];
        if (str_starts_with($on, '^')) {
            $this->caseless = false;
            $this->dotAll = false;
            $this->dollarEndsLine = false;
        }

        $this->caseless = (str_contains($on, 'i') || $this->caseless) && !str_contains($off, 'i');
        $this->dotAll = (str_contains($on, 's') || $this->dotAll) && !str_contains($off, 's');
        $this->dollarEndsLine = (str_contains($on, 'm') || $this->dollarEndsLine) && !str_contains($off, 'm');
    }

    /**
     * The lookahead's text laid over what follows it, as its two parts: the
     * text, then what follows past as many characters. It is judged against
     * the limit in bytes where it is joined.
     *
     * @return array{string, string}
     */
    private function overlay(string $ahead, string $rest): array
    {
        return [$ahead, $this->textFrom($rest, $this->textLength($ahead))];
    }

    private function textLength(string $text): int
    {
        return $this->unicode ? mb_strlen($text, 'UTF-8') : \strlen($text);
    }

    private function textFrom(string $text, int $start): string
    {
        return $this->unicode ? mb_substr($text, $start, null, 'UTF-8') : substr($text, $start);
    }

    private function textTo(string $text, int $length): string
    {
        return $this->unicode ? mb_substr($text, 0, $length, 'UTF-8') : substr($text, 0, $length);
    }

    /**
     * Generates a random integer using the local RNG.
     */
    private function randomInt(int $min, int $max): int
    {
        if ($max < $min) {
            $max = $min;
        }

        if ($max > $min) {
            $this->choices++;
        }

        try {
            return $this->randomizer->between($min, $max);
        } catch (\Throwable) {
            return $min;
        }
    }

    /**
     * Each layout joined, in order, where it fits the room left, keyed by
     * its place among the layouts: one past it is skipped, and built only
     * when the one before it was tried.
     *
     * @param list<string> ...$layouts
     *
     * @return \Generator<int, string>
     */
    private static function within(int $room, array ...$layouts): \Generator
    {
        foreach (array_values($layouts) as $index => $parts) {
            $length = 0;
            foreach ($parts as $part) {
                $length += \strlen($part);
            }

            if ($length <= $room) {
                yield $index => implode('', $parts);
            }
        }
    }

    /**
     * Check the byte budget before allocating a combined sample. Captures
     * and references can grow exponentially even without a quantifier.
     */
    private function concatenate(string ...$parts): string
    {
        $remaining = self::MAX_SAMPLE_LENGTH;
        foreach ($parts as $part) {
            $length = \strlen($part);
            if ($length > $remaining) {
                throw $this->tooLong = new SampleGenerationException(\sprintf('No sample was built: it would pass %d bytes.', self::MAX_SAMPLE_LENGTH));
            }
            $remaining -= $length;
        }

        return implode('', $parts);
    }

    /**
     * The text drawn for a match with what its lookarounds ask around it.
     * Where the match starts in it is kept: after the text put before it,
     * or after what the text starts with where that is what a lookbehind
     * asks.
     *
     * @param int $start where the match starts in the text
     */
    private function applyLookaroundHints(string $sample, int $start = 0): string
    {
        foreach ($this->requiredPrefixes as $prefix) {
            if ('' === $prefix) {
                continue;
            }

            if (!str_starts_with($sample, $prefix)) {
                $sample = $this->concatenate($prefix, $sample);
                $start += \strlen($prefix);
            } else {
                $start = max($start, \strlen($prefix));
            }
        }

        foreach ($this->requiredSuffixes as $suffix) {
            if ('' === $suffix) {
                continue;
            }

            // A lookbehind constrains what the sample must END with.
            if (!str_ends_with($sample, $suffix)) {
                $sample = $this->concatenate($sample, $suffix);
            }
        }
        $this->drawnAt[$sample] = $start;

        return $sample;
    }

    private function isConditionSatisfied(NodeInterface $condition): bool
    {
        if ($condition instanceof BackrefNode) {
            return $this->hasCaptureForReference($condition->ref);
        }

        if ($condition instanceof GroupNode) {
            // Whether a lookaround holds depends on the text around the
            // sample: either branch may be the one that matches, so each
            // attempt takes one at random.
            if (\in_array($condition->type, [
                GroupType::LookaheadPositive,
                GroupType::LookbehindPositive,
                GroupType::LookaheadNegative,
                GroupType::LookbehindNegative,
            ], true)) {
                return 1 === $this->randomInt(0, 1);
            }

            return '' !== $condition->accept($this);
        }

        if ($condition instanceof AssertionNode) {
            return true;
        }

        // Samples are checked by the running engine: its version decides. From
        // PCRE2 10.47 the minor is read as a number, "10.5" below "10.49";
        // before, one digit counts tens, "10.5" is "10.50".
        if ($condition instanceof VersionConditionNode) {
            [$major, $minor] = array_map(intval(...), explode('.', explode(' ', \PCRE_VERSION)[0].'.0'));

            return self::versionConditionHolds($condition, $major, $minor);
        }

        // "(?(R)" holds inside any call, "(?(R2)" and "(?(R&name)" inside a
        // call to that group, the latest call.
        if ($condition instanceof SubroutineNode && 1 === LibraryPcre::match('/^R(?:(\d++)|&(.++))?$/', $condition->reference, $matches)) {
            $latest = [] === $this->calls ? null : $this->calls[\count($this->calls) - 1];
            // Both groups match at least one character: an empty one did not take part.
            $number = $matches[1] ?? '';
            $name = $matches[2] ?? '';

            return match (true) {
                '' !== $number => (int) $number === $latest,
                '' !== $name => \in_array($latest, $this->pattern?->groupNumbersByName[$name] ?? [], true),
                default => null !== $latest,
            };
        }

        return 1 === $this->randomInt(0, 1);
    }

    private function hasCaptureForReference(string $reference): bool
    {
        if (Ascii::isDigit($reference)) {
            return isset($this->captures[(int) $reference]);
        }

        if (isset($this->captures[$reference])) {
            return true;
        }

        if (LibraryPcre::match('/^\\\\(\d++)$/', $reference, $matches)) {
            return isset($this->captures[(int) $matches[1]]);
        }

        return false;
    }

    /**
     * @param array<string> $chars
     */
    private function getRandomChar(array $chars): string
    {
        if (empty($chars)) {
            return '?'; // Safe fallback
        }
        $key = $this->randomInt(0, \count($chars) - 1);

        return $chars[$key];
    }

    private function generateForCharType(string $type): string
    {
        try {
            return match ($type) {
                'd' => (string) $this->randomInt(0, 9),
                'D' => $this->getRandomChar(['a', ' ', '!']), // Not a digit
                's' => $this->getRandomChar([' ', "\t", "\n"]),
                'S' => $this->getRandomChar(['a', '1', '!']), // Not whitespace
                'w' => $this->getRandomChar(['a', 'Z', '5', '_']),
                'W' => $this->getRandomChar(['!', ' ', '@']), // Not word
                'h' => $this->getRandomChar([' ', "\t"]),
                'H' => $this->getRandomChar(['a', '1', "\n"]), // Not horiz space
                'v' => "\n", // vertical space
                'V' => $this->getRandomChar(['a', '1', ' ']), // Not vert space
                'R' => $this->getRandomChar(["\r\n", "\r", "\n"]),
                default => '?',
            };
        } catch (\Throwable) {
            return '?'; // Fallback for random generation failure
        }
    }

    /**
     * A sample starts with nothing counted against it: no repeat that
     * added nothing, no check the engine gave up on, no string tried, no
     * byte read by its starts, no length shared in a way the other would
     * not have.
     */
    private function forgetEmptyRepeats(): void
    {
        $this->emptyRepeats = 0;
        $this->waysDiffer = false;
        $this->gaveUp = 0;
        $this->engineError = '';
        $this->triedStrings = 0;
        $this->triedBytes = 0;
        $this->givenUpBytes = 0;
        $this->endedByBytes = false;
        $this->searchedBytes = 0;
        $this->readAgain = 0;
        $this->startsUnsearched = 0;
        $this->refusedByTheJit = 0;
        $this->longStart = false;
        $this->restartedSearches = 0;
    }
}
