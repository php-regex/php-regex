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

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\DotNode;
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
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Parser\Validation\OtherCases;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\SearchCostCause;

/**
 * The cost of an unanchored search whose every attempt is proven linear,
 * read on the automaton the per-attempt proof built, on what is left of its
 * budget.
 *
 * The witness is a prefix, a run word, the word of a cycle of the
 * automaton, and a breaker. On the prefix, the run repeated n times, then
 * the breaker: an attempt started at any word of the run reads it from
 * there to its end (the word enters its own cycle from an attempt's start),
 * no attempt started in the prefix or the run succeeds, and every one fails
 * on the breaker, which holds the last code unit PCRE2 requires before it
 * tries an attempt, with a character after it when an attempt of the run
 * would match it at the end. The search then starts n attempts, each linear
 * in what is left of the run: quadratic. The attempts the breaker starts,
 * and the one at the subject's end, come after all of them, and may match:
 * "(?:\w+\.)?x" matches the "x" it requires, "(?:a+\d)?$" and "\s*$" the
 * empty string at the end. preg_match() then returns 1, once the attempts of
 * the run have each read to its end. The prefix is there when the first
 * attempt would match the bare run, as "^\s+" does in the trim regex
 * "/^\s+|\s+$/". The run word is one character, a cycle's word, or up to four
 * characters of different classes, so that a "\b" holds inside the run; where
 * none of those tried is a witness, it is any word the attempts alive at each
 * character go round (LiveRuns), as "abc" for "aa|bcbc|(?:a|bc)+d", after a
 * prefix of any length and before a breaker of any length. It starts with a
 * character the interpreter starts an attempt at: PCRE2 looks for the first
 * code unit its compiler set before each attempt, in the one case it flags it
 * in, so a run word whose first character holds none is passed over, and the
 * class of that code unit is written with the character it was read from.
 *
 * PCRE2 ties every attempt to the search start under "A", and when each
 * alternative opens with "^" (without m), "\A", "\G", or a ".*" under s
 * outside an atomic group (a class of every character too, without u, where
 * PCRE2 reads it as the dot): none is reported. A leading "^" under m or
 * ".*" without s starts attempts only after a newline of the pattern's
 * convention: reported only when the run word ends with one. The options a
 * pattern opens with read nothing; "(*NO_DOTSTAR_ANCHOR)" keeps PCRE2 from
 * tying a leading ".*" to the search start or to line starts, and
 * "(*NO_START_OPT)" from tying it to line starts. Under "(*NOTEMPTY)" no
 * attempt succeeds before it reads a character, so one that the empty
 * string would end reads on, as "(?:a+\d)?" does; under
 * "(*NOTEMPTY_ATSTART)" only the attempt at the search start is held so.
 * "\K" sets the start of the match it reports where it stands, so under
 * "(*NOTEMPTY)" no attempt succeeds right after it either, before it reads
 * a character more: "a+\K" gives back every "a+". Under
 * "(*NOTEMPTY_ATSTART)" a "\K" past the search start moves the empty match
 * past it, and the attempt succeeds. A possessive or atomic repeat of any
 * character moves to the end of the subject in one step, alone in a branch
 * of the atomic group or with "\K": no run is read through it.
 *
 * The model reads a bounded repeat above the unrolling cutoff as unbounded:
 * no run is read through it, the engine's attempts there stop at the bound.
 * A possessive one it reads as a possessive run, which leaves only before a
 * character it does not read, where the engine also leaves it at its bound:
 * no witness holds a character such a repeat reads.
 * It reads an atomic body whose branches each hold one run, "\K" around
 * it, and start with characters of their own as those runs, "(?>a+\K)" as
 * "(?>a+)\K". It does not keep a lookaround's condition and keeps any other
 * atomic body with every way through it: such a witness is reported only
 * when the engine replay confirms it, and the replay is asked only where
 * the pattern counts within its reach. A pinned replay cannot confirm a
 * pattern holding "\G", which holds at every pinned offset. The replay runs
 * the pattern with each character a repeat reads in a group of its own,
 * which the engine's step counter sees inside a possessive or atomic repeat
 * too: "(*NOTEMPTY)a++\K" and "(*NOTEMPTY)(?>a+\K)" read the rest of the
 * run at every attempt and give nothing back. The replay accepts a search
 * that matches only where the breaker starts or after it, unless "\K" may
 * move there the match of an earlier attempt.
 *
 * The witness of short matches reads each call's first attempt in the
 * order PCRE2 tries its paths, on the items of the automaton, which list
 * them in that order: each item where it comes first. A success ends the
 * items after it, which are never tried, and the items before it go on:
 * the match is the last success met, once they all fail or go round, as
 * the twenty-one characters of "a(?:a+\d|a{20})?", whose "a{20}" is tried
 * before the group is left out. The first call starts the subject, where
 * its attempt may fail inside the run though every later one matches, as
 * "\Ba(?:a+\d)?" does: its search goes on at the next character, unless
 * the A modifier ties it to its start. A path through a further round of
 * a bounded repeat read as unbounded, or through an atomic body kept
 * whole, may not be one the engine takes: such a witness is reported only
 * when the engine replay confirms it, and an attempt that went through
 * such a body, then matched or read on, proves no search safe: each match
 * of "a++(?>[^b]++\w)?" is one "a", found once the rest of a run of "ac"
 * is read, where the model finds no witness. Where none is found so, the
 * bounded repeats read as unbounded are written out as their copies, up
 * to the most run words a short match reads: the engine ends the match at
 * the bound, "a(?:a+\d|a{1,20})?" after twenty-one characters. Behind a
 * lookaround the model counts no success; the short matches are then read
 * with each lookaround taken to hold, which may not be the way the engine
 * goes, and reported only when the replay, which follows PHP's own loop
 * from the subject's start, confirms them: "(?<=a{5})a(?:a+\d)?|a+"
 * matches short at every attempt pinned inside the run, but its first call
 * fails behind the lookbehind and reads the whole run with "a+".
 *
 * Where no word tried is a witness, the loop of every match is read over
 * what its calls leave alive at each character (MatchLoopRuns), whatever
 * the word, as LiveRuns reads the search of preg_match(): a run that goes
 * round several cycles of a loop in turn, "aab" for
 * "[ab](?:aaa|bbb|abab|baba|[ab]+c)?", or one some calls alone read, "ab"
 * for "a(?:b.*c)?", whose call on each "b" finds no match there. Where the
 * model reads the pattern as the engine does, the runs are all there: with
 * no witness among them the loop is linear. Otherwise each body is read in
 * place, and a success past a lookaround, an atomic body kept whole or a
 * bounded repeat read as unbounded may hold or not: a run found so stands
 * on its replay, and leaves the search unread without it.
 *
 * @internal
 */
final class SearchCostProver
{
    /**
     * The abstraction a search of every match left unread lists: its
     * witness went through a shape the model does not read exactly, and no
     * replay confirmed it.
     */
    public const UNREAD = 'search of every match not read exactly';

    /**
     * The abstraction the search of preg_match() left unread lists: its
     * witness went through a shape the model does not read exactly and no
     * replay confirmed it, or the model met its limits while it looked for
     * one.
     */
    public const UNREAD_SEARCH = 'unanchored search not read exactly';

    /**
     * The most run words tried of each kind, and how many of a cycle's
     * words are tried first: the rest of them are a kind of their own.
     */
    private const MAX_WORDS = 48;

    private const MAX_WORDS_PER_CYCLE = 8;

    /**
     * What an attempt may know of the character before it, where the search
     * looks at it: its attempts start after each kind of character.
     */
    private const CONTEXTS = [ItemAutomaton::CONTEXT_START, ItemAutomaton::CONTEXT_WORD, ItemAutomaton::CONTEXT_NEWLINE, ItemAutomaton::CONTEXT_OTHER];

    /**
     * The most words of different classes tried, from the pairs and from
     * each two-step cycle: two or four characters.
     */
    private const MAX_MIXED_WORDS = 16;

    /**
     * The most one-character prefixes tried.
     */
    private const MAX_PREFIXES = 8;

    private const MAX_BREAKERS = 4;

    private const MAX_BREAKER_NODES = 64;

    private const MAX_BREAKER_LENGTH = 4;

    /**
     * The most sets of attempts read after a run read over the attempts
     * alive (LiveRuns), to say whether any breaker ends it.
     */
    private const MAX_ENDING_NODES = 512;

    /**
     * The most run words a short match reads, as the engine replay bounds
     * it: a quarter of the run words it counts on.
     */
    private const MAX_MATCH_WORDS = 64;

    /**
     * The longest match of the first call of the loop of every match read,
     * in characters, where the next call starts after it.
     */
    private const MAX_FIRST_MATCH = 8;

    /**
     * The most a pattern may count for the engine replay to stand for a
     * run of any length: a quarter of the run words it counts on, as many
     * as lie before its first pinned attempt and between its two.
     */
    private const REPLAY_REACH = 64;

    /**
     * The attempts that refuse an empty match (pcre2api, PCRE2_NOTEMPTY and
     * PCRE2_NOTEMPTY_ATSTART): the one at the search start, the later ones.
     */
    private const EMPTY_REFUSED_AT_START = 1;

    private const EMPTY_REFUSED_LATER = 2;

    /**
     * Each attempt starts a search of its own, as in the loop of the
     * functions that look for every match, which calls the engine afresh
     * at each offset: "\G" holds there.
     */
    private const EVERY_CALL = 4;

    /**
     * The delimiters what the counting writes would end the pattern at: the
     * "?", ":" and ")" of a group around a repeated character, and the "+"
     * of a repeat written possessive.
     */
    private const HELD_BY_A_GROUP = '?:)+';

    /**
     * The characters of "\h" and of "\v" (pcre2pattern, "Generic character
     * types"), whatever u.
     */
    private const HORIZONTAL_SPACES = [[0x09, 0x09], [0x20, 0x20], [0xA0, 0xA0], [0x1680, 0x1680], [0x180E, 0x180E], [0x2000, 0x200A], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000]];

    private const VERTICAL_SPACES = [[0x0A, 0x0D], [0x85, 0x85], [0x2028, 0x2029]];

    /**
     * The characters a line starts after, by newline convention (pcre2pattern,
     * "Newline conventions"): what the dot without s leaves out. Under CRLF,
     * the line feed of a pair, after a carriage return only; the dot there
     * leaves out a carriage return a line feed follows.
     */
    private const LINE_ENDS = [
        'LF' => [[0x0A, 0x0A]],
        'CR' => [[0x0D, 0x0D]],
        'CRLF' => [[0x0A, 0x0A]],
        'ANYCRLF' => [[0x0A, 0x0A], [0x0D, 0x0D]],
        'ANY' => [[0x0A, 0x0D], [0x85, 0x85], [0x2028, 0x2029]],
        'NUL' => [[0x00, 0x00]],
    ];

    public function __construct(private readonly SearchCostReplayerInterface $replayer = new SearchCostReplayer()) {}

    /**
     * The search-cost witness of the pattern the proof found linear per
     * attempt, read from the automaton of its own search, replayed on the
     * engine when asked; null when none is found or the proof built no
     * search.
     *
     * False when the search goes unread: the witness found goes through a
     * shape the model does not read exactly and no replay confirms it, or
     * the model meets its limits while it looks for one. Where the search
     * finds none, it reads again a pattern holding a lookaround, an atomic
     * body it keeps with every way through it or a bounded repeat it reads
     * as unbounded: each lookaround's body in place, as a branch tried
     * first that ends nowhere, no success counted behind a lookaround nor
     * through such a body, and one round of such a repeat each time it is
     * entered. A witness found so is not read exactly.
     *
     * A library failure inside the search proof says nothing of one
     * attempt: it gives no witness, and the per-attempt verdict the caller
     * holds stands, but the search goes unread. Any other error is a bug,
     * and surfaces.
     *
     * @param PcreTarget|null $target the PCRE2 and the locale the pattern is read for, the
     *                                code unit it requires and the replay under the tables
     *                                of that locale; the running engine's when null
     */
    public function find(string $pattern, RegexNode $regex, ProofOutcome $proof, bool $replay, ?PcreTarget $target = null, ?ConfirmationOptions $options = null): RedosSearchCost|false|null
    {
        try {
            return $this->seek($pattern, $regex, $proof, $replay, $target ?? PcreTarget::runtime(), $options, false);
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * The witness of a search quadratic only in the functions that look for
     * every match (preg_match_all(), preg_replace(), preg_split(), ...),
     * for the pattern whose own search find() gave none: the pattern
     * matches the empty string inside the run, where preg_match() stops,
     * and after each empty match PHP tries the same offset again with
     * PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED, which reads what is left of
     * the run then fails, before it moves one character on. Every offset
     * the loop stops at starts a call of its own: "\G" and the A modifier
     * hold at each, and so does a leading ".*", which PCRE2 tries at the
     * offset it is given; "^" without m and "\A" hold at the subject's
     * start alone. A call tied so tries that offset alone, and the loop
     * ends where the first one fails: its witness starts with an empty
     * match where the subject starts. The retry runs in PCRE2's interpreter whatever
     * pcre.jit, as the JIT takes no PCRE2_ANCHORED at match time. Under
     * "(*NOTEMPTY)" no match is empty, and PHP never retries.
     *
     * Without such a retry, the witness of short matches: preg_match()
     * stops at a short match inside the run, of 64 run words at most, which
     * the attempt finds after the paths it tries first read to the end of
     * the run and fail, as in "a(?:a+\d)?", "a*b|a" or "a{5}(?:a+\d)?", and
     * each call of the loop starts where the last match ended. Its
     * RedosSearchCost names SearchCostCause::ShortMatch. A short match
     * behind a lookaround, as in "(?<=a)a(?:a+\d)?", is given only when
     * replayed. The retry after an empty match at a call's start may be
     * the attempt that settles on the short match, as in "a+b|a??". So may
     * a later attempt of the call, past a character where the first one
     * read on and failed, as on the "b" of "ab" in "ab[ab]*c|b".
     *
     * Without either, the search of a call past the first, which starts
     * after a character, where "^", "\A", "\b", "\B" or "\G" holds or
     * fails as that character makes it: read as find() reads its search, a
     * prefix led by that character, as "\s+$" in "^\s*|\s+$" is after a
     * character where "^" fails. Its RedosSearchCost names
     * SearchCostCause::UnanchoredSearch. Without any, a pattern holding a
     * lookaround is read again with each lookaround's body in place, as
     * find() does, so that what a body reads at each call is counted, as
     * in "\G(?!a+b)a": such a witness is given only when replayed.
     *
     * False when the witness found goes through a shape the model does not
     * read exactly, a lookaround, an atomic body or a bounded repeat it
     * reads as unbounded, and no replay confirms it: the search of every
     * match goes unread, and no proof covers it. Null when no witness is
     * found.
     *
     * @param PcreTarget|null $target the PCRE2 and the locale the pattern is read for; the
     *                                running engine's when null
     */
    public function findEveryMatch(string $pattern, RegexNode $regex, ProofOutcome $proof, bool $replay, ?PcreTarget $target = null, ?ConfirmationOptions $options = null): RedosSearchCost|false|null
    {
        try {
            return $this->seek($pattern, $regex, $proof, $replay, $target ?? PcreTarget::runtime(), $options, true);
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * The witness of a search quadratic in a loop that looks for every
     * match with preg_match() itself, for the pattern whose own search
     * find() gave none: the loop calls it again where each match ended,
     * one byte on after an empty one, and makes no retry there, as the
     * generator nette/utils' Strings::matchAll() returns under "lazy"
     * does. Each call pays the run when the paths its first attempt tries
     * before its match read to the end of the run, the match short or
     * empty: "(?:a+\d)?" reads the rest of the run at each position before
     * it settles on the empty string. A match found before those paths, as
     * the empty one of "(?:a+\d)??", costs that loop nothing, where PHP's
     * retry after it costs the functions that look for every match. The
     * RedosSearchCost names SearchCostCause::ShortMatch.
     *
     * A witness of a pattern holding "\K" is given only when replayed: the
     * loop goes one byte on after a match it leaves empty, which the model
     * does not tell from another. Under u a call that ends on an empty match
     * before a character of several bytes starts the next one inside that
     * character, which PCRE2 refuses: no run of such a character is read.
     * False when the search of that loop goes unread, as for
     * findEveryMatch().
     *
     * @param PcreTarget|null $target the PCRE2 and the locale the pattern is read for; the
     *                                running engine's when null
     */
    public function findMatchLoop(string $pattern, RegexNode $regex, ProofOutcome $proof, bool $replay, ?PcreTarget $target = null, ?ConfirmationOptions $options = null): RedosSearchCost|false|null
    {
        try {
            return $this->seek($pattern, $regex, $proof, $replay, $target ?? PcreTarget::runtime(), $options, true, true);
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * The witness of a search quadratic in preg_match() given an offset
     * past the subject's start, for the pattern whose own search find()
     * gave none: the call starts after a character, where "^" without m
     * and "\A" fail, "^" under m holds after a newline alone, "\b" at the
     * edge of a word and "\G" holds, and its search reads the run as the
     * search from the start does, each of its attempts to the end of the
     * run: "\s+$" in "^\s*|\s+$", where the search from the start stops at
     * the empty match "^\s*" makes there. That character leads the
     * witness; the offset is past it. The RedosSearchCost names
     * SearchCostCause::UnanchoredSearch.
     *
     * A pattern whose search is tied to the offset ("\G", a caret before
     * every branch, the A modifier) tries one attempt. False when the
     * search goes unread, as for find().
     *
     * @param PcreTarget|null $target the PCRE2 and the locale the pattern is read for; the
     *                                running engine's when null
     */
    public function findFromOffset(string $pattern, RegexNode $regex, ProofOutcome $proof, bool $replay, ?PcreTarget $target = null, ?ConfirmationOptions $options = null): RedosSearchCost|false|null
    {
        try {
            return $this->seek($pattern, $regex, $proof, $replay, $target ?? PcreTarget::runtime(), $options, false, false, true);
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * The witness of a search quadratic in preg_match_all() given an offset
     * past the subject's start, for the pattern whose loop of every match
     * findEveryMatch() read from the start gave none: the loop's first call
     * starts after a character, where "\A" fails and "\G" holds, and PHP
     * retries after each empty match as from the start. Read as the search
     * findFromOffset() reads, then as the retry after an empty match and
     * the short matches findEveryMatch() reads, from that first call:
     * "\G(?!\A)(?:a+\d)?" fails at once from the start, and from offset 1
     * each call reads the rest of the run before its empty match. That
     * character leads the witness; the offset is past it. A pattern that
     * reads nothing before an attempt's start runs that loop as from the
     * start, on what follows the offset: "(?:a+\d)?" is read as
     * findEveryMatch() reads it, its witness led by a character.
     *
     * A witness through a lookaround, or one the model does not read
     * exactly, stands on its replay alone, which follows the loop from the
     * offset. False when the search goes unread.
     *
     * @param PcreTarget|null $target the PCRE2 and the locale the pattern is read for; the
     *                                running engine's when null
     */
    public function findEveryMatchFromOffset(string $pattern, RegexNode $regex, ProofOutcome $proof, bool $replay, ?PcreTarget $target = null, ?ConfirmationOptions $options = null): RedosSearchCost|false|null
    {
        try {
            return $this->seek($pattern, $regex, $proof, $replay, $target ?? PcreTarget::runtime(), $options, true, false, true);
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * Where the repeats of any character the target moves in one step read,
     * possessive or atomic as written (jumps()) or made possessive by
     * PCRE2, from the sets its searches read: the proof of one attempt
     * reads such a run as one step too.
     *
     * @param list<Pnfa> $searches the pattern's own search and those of its lookarounds
     *
     * @return array<int, true> the offsets of their characters
     */
    public static function jumpsOf(RegexNode $regex, array $searches, PcreTarget $target): array
    {
        $jumps = [];
        if ($searches[0]->holdsPossessive) {
            self::jumps($regex->pattern, self::setsOf($searches), $searches[0]->unicode, self::caseless($regex), self::startsWithUcp($regex), $target, $jumps);
        }

        return $jumps + array_map(static fn (): bool => true, self::movedRuns($searches[0], $target));
    }

    /**
     * Whether the target compiles the atom, which reads the set, to its
     * any-character item: the dot under s, "\p{Any}", and from 10.45 a class
     * of every character, which it then makes possessive before "\z" and
     * moves to the end of the subject in one step.
     *
     * @param bool $ucp whether the pattern opens with "(*UCP)", read without u
     */
    public static function compilesToAnyCharacter(NodeInterface $atom, CharSet $set, bool $unicode, bool $caseless, bool $ucp, PcreTarget $target): bool
    {
        return self::anchorsAsCompiled($atom, $target)
            && true === self::isAnyCharacter($atom, $unicode, $caseless, $ucp, $target)
            && CharSet::universe($unicode)->subtract($set)->isEmpty();
    }

    /**
     * The pattern with each character a repeat reads in a group of its own
     * (countingReads()), for what counts the cost of one attempt: those of a
     * run of any character too, unless the target moves it in one step.
     *
     * @param list<Pnfa> $searches the pattern's own search and those of its lookarounds
     */
    public static function countable(string $pattern, RegexNode $regex, array $searches, PcreTarget $target): string
    {
        return self::countingReads($pattern, $regex, self::setsOf($searches), $searches[0]->unicode, self::caseless($regex), self::startsWithUcp($regex), $searches[0]->madePossessive, self::movedRuns($searches[0], $target), $target, self::jumpsOf($regex, $searches, $target));
    }

    /**
     * Whether PCRE2 ties every attempt to where the search starts, as it
     * compiles the pattern or under the A modifier: it then looks for the
     * last code unit a match needs on short subjects alone. Not where its
     * first item is not read.
     *
     * @param list<Pnfa> $searches the pattern's own search and those of its lookarounds
     */
    public static function isAnchored(RegexNode $regex, array $searches, PcreTarget $target): bool
    {
        if (str_contains($regex->flags, 'A')) {
            return true;
        }

        $anchorsDotStar = !\in_array('NO_DOTSTAR_ANCHOR', StartOptions::items($regex->source ?? ''), true);
        $start = self::start($regex->pattern, self::setsOf($searches), str_contains($regex->flags, 'm'), $searches[0]->unicode, self::caseless($regex), self::startsWithUcp($regex), $target, false, $anchorsDotStar, null);

        return null !== $start && $start[0];
    }

    /**
     * The repeats of any character PCRE2 makes possessive that the target
     * moves to the end of the subject in one step (jumpsAsCompiled()).
     *
     * @return array<int, QuantifierNode> by where their atom starts
     */
    private static function movedRuns(Pnfa $pnfa, PcreTarget $target): array
    {
        return array_filter($pnfa->runsToTheEnd, static fn (QuantifierNode $repeat): bool => null !== $repeat->bounds && null === $repeat->bounds->max && self::jumpsAsCompiled($repeat->node, $target));
    }

    /**
     * The set the searches read each character from, by where the pattern
     * writes it.
     *
     * @param list<Pnfa> $searches
     *
     * @return array<int, CharSet>
     */
    private static function setsOf(array $searches): array
    {
        $sets = [];
        foreach ($searches as $pnfa) {
            foreach ($pnfa->sets as $state => $set) {
                if (Pnfa::CHAR === $pnfa->kinds[$state]) {
                    $sets[$pnfa->offsets[$state] ?? 0] ??= $set;
                }
            }
        }

        return $sets;
    }

    private static function startsWithUcp(RegexNode $regex): bool
    {
        return \in_array('UCP', StartOptions::items($regex->source ?? ''), true);
    }

    /**
     * The witness, replayed when asked; false when the one found goes
     * through a shape the model does not read exactly and no replay
     * confirms it, null when none is found.
     *
     * @param bool $everyMatch whether the witness is the one of the loop of every match
     * @param bool $matchLoop  whether that loop calls preg_match() itself, with no retry after an empty
     *                         match
     * @param bool $fromOffset whether the call is given an offset past the subject's start: preg_match(),
     *                         or preg_match_all() for the loop of every match
     */
    private function seek(string $pattern, RegexNode $regex, ProofOutcome $proof, bool $replay, PcreTarget $target, ?ConfirmationOptions $options, bool $everyMatch, bool $matchLoop = false, bool $fromOffset = false): RedosSearchCost|false|null
    {
        $search = $proof->search;
        if (null === $search || (!$everyMatch && str_contains($regex->flags, 'A'))) {
            return null;
        }

        [$automaton, $budget] = $search;
        $searched = $automaton;
        $pnfa = $automaton->pnfa;
        $unicode = $pnfa->unicode;
        $sets = self::setsOf([$pnfa]);
        $caseless = self::caseless($regex);
        // Most patterns open with no option: nothing is read for them.
        $source = $regex->source ?? '';
        $startOptions = str_starts_with($source, '(*') ? StartOptions::items($source) : [];
        $newline = [] === $startOptions ? 'LF' : StartOptions::newline($source);
        $lineEnds = CharSet::fromRanges(self::LINE_ENDS[$newline] ?? self::LINE_ENDS['LF']);
        // Under "(*CRLF)" a line starts after a line feed only where a
        // carriage return comes before it. The dot without s and "\N" are
        // read there as a character other than a carriage return, or a
        // carriage return and a look at the next character: their first
        // state leaves the carriage return out.
        $afterReturn = 'CRLF' === $newline;
        $dotLeaves = $afterReturn ? CharSet::single(0x0D) : $lineEnds;
        $anchorsDotStar = !\in_array('NO_DOTSTAR_ANCHOR', $startOptions, true);
        $startsAtLines = $anchorsDotStar && !\in_array('NO_START_OPT', $startOptions, true);
        $ucp = \in_array('UCP', $startOptions, true);
        $start = self::start($regex->pattern, $sets, str_contains($regex->flags, 'm'), $unicode, $caseless, $ucp, $target, false, $anchorsDotStar, $startsAtLines ? $dotLeaves : null, $everyMatch);
        if (null === $start || $start[0]) {
            return null;
        }

        $lineStart = $start[1];
        // A call of the loop of every match tries the offset it is given
        // alone under the A modifier, and where a search would be tied to
        // its start, as behind "\G": the loop ends where one fails.
        // Past that attempt, a call searches on as preg_match() does: a
        // leading ".*" starts its later attempts at line starts alone.
        $alone = $everyMatch ? self::start($regex->pattern, $sets, str_contains($regex->flags, 'm'), $unicode, $caseless, $ucp, $target, false, $anchorsDotStar, $startsAtLines ? $dotLeaves : null) : $start;
        $tied = $everyMatch && (str_contains($regex->flags, 'A') || false !== ($alone[0] ?? null));
        $jumps = [];
        self::jumps($regex->pattern, $sets, $unicode, $caseless, $ucp, $target, $jumps);
        $moved = self::movedRuns($pnfa, $target);
        $jumps += array_map(static fn (): bool => true, $moved);
        // "(*NOTEMPTY)" refuses an empty match at every attempt,
        // "(*NOTEMPTY_ATSTART)" at the one at the search start.
        // The retries of the loop of every match refuse it at each start.
        $refused = match (true) {
            \in_array('NOTEMPTY', $startOptions, true) => $everyMatch ? null : self::EMPTY_REFUSED_AT_START | self::EMPTY_REFUSED_LATER,
            $everyMatch => self::EMPTY_REFUSED_AT_START | self::EMPTY_REFUSED_LATER | self::EVERY_CALL,
            \in_array('NOTEMPTY_ATSTART', $startOptions, true) => self::EMPTY_REFUSED_AT_START,
            default => 0,
        };

        // Each call of the loop of every match refuses an empty match at its
        // start under either option.
        $emptyRefused = \in_array('NOTEMPTY', $startOptions, true) || \in_array('NOTEMPTY_ATSTART', $startOptions, true);
        // One call, searched as preg_match() searches, refuses it where the
        // options say, and nowhere else.
        $refusedOnce = match (true) {
            \in_array('NOTEMPTY', $startOptions, true) => self::EMPTY_REFUSED_AT_START | self::EMPTY_REFUSED_LATER,
            $emptyRefused => self::EMPTY_REFUSED_AT_START,
            default => 0,
        };
        $cause = $everyMatch ? SearchCostCause::EmptyMatchRetry : SearchCostCause::UnanchoredSearch;
        $exact = [] === $pnfa->marks;
        // The interpreter starts an attempt only where the subject holds
        // the first code unit the compiler set, unless the pattern turns
        // the start-up optimizations off.
        [$first, $required] = LastCodeUnit::firstAndRequired($regex, $target);
        $first = \in_array('NO_START_OPT', $startOptions, true) ? null : $first;
        $starts = self::starts($automaton, $first, $unicode);
        // Whether the run words tried stopped short of those found.
        $capped = false;
        // A loop of every match whose pattern reads nothing before where an
        // attempt starts, no "^", "\A", "\b", "\B" nor lookbehind, runs from
        // an offset as from the subject's start, on what follows the offset:
        // "(?:a+\d)?" retries after each empty match from either. It is read
        // as the loop from the start, and its witness led by a character
        // the offset is past.
        $shifted = $fromOffset && $everyMatch && !self::holds($regex->pattern, static fn (NodeInterface $node): bool => ($node instanceof GroupNode && \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true))
            || (($node instanceof AnchorNode || $node instanceof AssertionNode) && \in_array($node->value, ['^', 'A', 'b', 'B'], true)));
        $fromOffset = $fromOffset && !$shifted;
        $keeps = self::holds($regex->pattern, static fn (NodeInterface $node): bool => $node instanceof KeepNode);
        // Where the later attempts of a call start at line starts alone, and
        // whether the model tells them after a carriage return alone.
        $searchesLines = true === ($alone[1] ?? null) ? $lineEnds : null;
        $searchesAfterReturns = $afterReturn && null !== $searchesLines;

        try {
            // Under "(*NOTEMPTY)" no match is empty, and PHP never retries;
            // nor does a loop that calls preg_match() itself.
            // The search from an offset is read past the subject's start
            // alone: the one from the start found nothing.
            $found = null === $refused || $matchLoop || $fromOffset ? null : $this->retryWitness($automaton, $budget, $required, $lineStart ? $lineEnds : null, $afterReturn, $jumps, $pnfa->readsFinalNewline, $refused, $starts, $everyMatch, $tied, $capped);
            $retryCapped = $capped;

            // Or preg_match() stops at a short match, which the attempt
            // finds after it read the run, and the loop starts a call where
            // that match ends.
            if ($everyMatch && null === $found && !$fromOffset) {
                $found = $this->shortMatches($automaton, $budget, $jumps, $pnfa->readsFinalNewline, $emptyRefused, $starts, !$tied, $capped, $matchLoop);
                $cause = SearchCostCause::ShortMatch;
                $exact = $exact && null !== $found && $found['exact'];
            }

            // A bounded repeat read as unbounded never ends a short match:
            // written out as its copies, up to the most run words such a
            // match reads, it ends one at its bound. The short matches are
            // read afresh: only the retry's words stand.
            if ($everyMatch && null === $found && !$fromOffset && [] !== $pnfa->abstractedLoops) {
                $pnfa = (new PnfaBuilder($regex, $budget, self::MAX_MATCH_WORDS, $target, false, true))->build()[0];
                $automaton = new ItemAutomaton($pnfa, $budget, array_column($automaton->initials, 'context'));
                $starts = self::starts($automaton, $first, $unicode);
                $capped = $retryCapped;
                $found = $this->shortMatches($automaton, $budget, $jumps, $pnfa->readsFinalNewline, $emptyRefused, $starts, !$tied, $capped, $matchLoop);
                $exact = [] === $pnfa->marks && null !== $found && $found['exact'];
            }

            // The runs no word tried gives, read over what the calls of the
            // loop leave alive at each character. Where the model reads the
            // pattern as the engine does they hold every word there is, and
            // nothing is left unread past those tried.
            $approximates = [] !== $pnfa->marks || [] !== $pnfa->keptWhole || [] !== $pnfa->abstractedLoops;
            if ($everyMatch && null === $found && !$fromOffset && [] === $pnfa->marks) {
                $read = true;
                $found = $this->loopWitness($this->matchLoop($automaton, $budget, $searchesLines, $jumps, $refusedOnce, $starts, !$tied, $matchLoop, $keeps), $starts, $read);
                $cause = $found['cause'] ?? $cause;
                $exact = null !== $found && $found['exact'] && !$searchesAfterReturns;
                $capped = $approximates ? $capped || !$read : !$read;
            }

            // Behind a lookaround the model counts no success: read with
            // each lookaround taken to hold, the witness of the retry after
            // an empty match, or else of short matches, is not read
            // exactly, and stands on its replay alone, which follows the
            // loop from the subject's start. Without the replay, it leaves
            // the search unread.
            if ($everyMatch && null === $found && !$matchLoop && !$fromOffset && [] !== $pnfa->marks) {
                $automaton = new ItemAutomaton($pnfa, $budget, array_column($automaton->initials, 'context'), array_values($pnfa->marks));
                $starts = self::starts($automaton, $first, $unicode);
                $found = null === $refused ? null : $this->retryWitness($automaton, $budget, $required, $lineStart ? $lineEnds : null, $afterReturn, $jumps, $pnfa->readsFinalNewline, $refused, $starts, true, $tied, $capped);
                $cause = null === $found ? SearchCostCause::ShortMatch : SearchCostCause::EmptyMatchRetry;
                $found ??= $this->shortMatches($automaton, $budget, $jumps, $pnfa->readsFinalNewline, $emptyRefused, $starts, !$tied, $capped);
                $exact = false;
            }

            // The body of a lookaround runs at every call that reaches it:
            // read in place, a branch tried first that ends nowhere, with
            // the lookaround taken to hold after it, a body that reads the
            // rest of the run before a short or an empty match makes each
            // call pay it, as "(?!a+b)" does in "\G(?!a+b)a". That is not
            // the way the engine goes: the witness is not read exactly.
            if ($everyMatch && null === $found && !$matchLoop && !$fromOffset && [] !== $pnfa->marks) {
                $pnfa = (new PnfaBuilder($regex, $budget, self::MAX_MATCH_WORDS, $target, true, true))->build()[0];
                // A body read in place may look at the character before the
                // attempt: its calls start after each kind of character.
                $automaton = new ItemAutomaton($pnfa, $budget, $pnfa->looksBehindStart ? self::CONTEXTS : [ItemAutomaton::CONTEXT_START]);
                $starts = self::starts($automaton, $first, $unicode);
                $found = null === $refused ? null : $this->retryWitness($automaton, $budget, $required, $lineStart ? $lineEnds : null, $afterReturn, $jumps, $pnfa->readsFinalNewline, $refused, $starts, true, $tied, $capped);
                $cause = null === $found ? SearchCostCause::ShortMatch : SearchCostCause::EmptyMatchRetry;
                $found ??= $this->shortMatches($automaton, $budget, $jumps, $pnfa->readsFinalNewline, $emptyRefused, $starts, !$tied, $capped);
                $exact = false;
                // The replay counts what the body's repeats read too.
                foreach ($pnfa->sets as $state => $set) {
                    if (Pnfa::CHAR === $pnfa->kinds[$state]) {
                        $sets[$pnfa->offsets[$state] ?? 0] ??= $set;
                    }
                }
            }

            // A call of the loop past the first starts where the last match
            // ended, past the subject's start: "^" without m and "\A" fail
            // there, "^" under m holds after a newline alone, "\b" at the
            // edge of a word. Where the first call ends on an empty match
            // such an assertion lets it make, the next one searches the run
            // with what is left of the pattern, as "\s+$" does in
            // "^\s*|\s+$": read as the search of preg_match() is, from the
            // attempt that starts that call. A call tied to its start tries
            // one attempt.
            if ($everyMatch && null === $found && !$fromOffset && !$tied && $searched->pnfa->looksBehindStart) {
                $found = $this->laterCall($searched, $budget, $required, $searchesLines, $afterReturn, $jumps, $refusedOnce, self::starts($searched, $first, $unicode), !$matchLoop, $capped, false, $keeps);
                if (null !== $found) {
                    $pnfa = $searched->pnfa;
                    $cause = SearchCostCause::UnanchoredSearch;
                    $exact = [] === $pnfa->marks && $found['exact'];
                }
            }

            // preg_match() given an offset past the subject's start searches
            // from there as a later call of that loop does, from the offset
            // the caller gives, whatever the search from the start finds; so
            // does the first call of preg_match_all() given one, and its
            // loop goes on from there, retrying after each empty match.
            if ($fromOffset && $searched->pnfa->looksBehindStart) {
                $found = $this->laterCall($searched, $budget, $required, $searchesLines, $afterReturn, $jumps, $refusedOnce, $starts, false, $capped, true);
                $cause = SearchCostCause::UnanchoredSearch;
                $exact = [] === $pnfa->marks && null !== $found && $found['exact'];
                // Behind a lookaround the model counts no success: read
                // again with each lookaround taken to hold, after every kind
                // of character, the witness stands on its replay alone.
                $readings = $everyMatch && null === $found ? [[$searched, false]] : [];
                if ([] !== $readings && [] !== $pnfa->marks) {
                    $readings[] = [new ItemAutomaton($pnfa, $budget, array_column($searched->initials, 'context'), array_values($pnfa->marks)), true];
                }

                foreach ($readings as [$reading, $holding]) {
                    $readingStarts = self::starts($reading, $first, $unicode);
                    foreach (self::leadsAfter($reading, $holding) as [$lead, $characters]) {
                        $retry = null === $refused ? null : $this->retryWitness($reading, $budget, $required, $lineStart ? $lineEnds : null, $afterReturn, $jumps, $pnfa->readsFinalNewline, $refused, $readingStarts, true, $tied, $capped, $lead);
                        $short = null === $retry ? $this->shortMatches($reading, $budget, $jumps, $pnfa->readsFinalNewline, $emptyRefused, $readingStarts, !$tied, $capped, false, $lead) : null;
                        $witness = $retry ?? $short;
                        $loop = null;
                        if (null === $witness && [] === $pnfa->marks) {
                            $read = true;
                            $witness = $loop = $this->loopWitness($this->matchLoop($reading, $budget, $searchesLines, $jumps, $refusedOnce, $readingStarts, !$tied, false, $keeps, $lead), $readingStarts, $read);
                            $capped = $capped || !$read;
                        }

                        if (null !== $witness) {
                            $found = ['prefix' => [array_key_first($characters), ...$witness['prefix']], 'run' => $witness['run'], 'breakers' => $witness['breakers'], 'exact' => true];
                            $cause = $loop['cause'] ?? (null === $retry ? SearchCostCause::ShortMatch : SearchCostCause::EmptyMatchRetry);
                            $exact = [] === $pnfa->marks && (null !== $retry || true === ($short['exact'] ?? null) || (true === ($loop['exact'] ?? null) && !$searchesAfterReturns));

                            break 2;
                        }
                    }
                }
            }

            // The body of a lookaround runs at each call of that loop too:
            // read in place, after every kind of character, as the loop
            // from the start reads it, "(?!a+b)" in "\G(?!\A)(?!a+b)a"
            // reads the rest of the run at each call from offset 1, where
            // the loop from the start fails at once. That is not the way
            // the engine goes: the witness stands on its replay alone.
            if ($fromOffset && $everyMatch && null === $found && [] !== $pnfa->marks) {
                $pnfa = (new PnfaBuilder($regex, $budget, self::MAX_MATCH_WORDS, $target, true, true))->build()[0];
                $reading = new ItemAutomaton($pnfa, $budget, $pnfa->looksBehindStart ? self::CONTEXTS : [ItemAutomaton::CONTEXT_START]);
                $readingStarts = self::starts($reading, $first, $unicode);
                foreach (self::leadsAfter($reading, true) as [$lead, $characters]) {
                    $retry = null === $refused ? null : $this->retryWitness($reading, $budget, $required, $lineStart ? $lineEnds : null, $afterReturn, $jumps, $pnfa->readsFinalNewline, $refused, $readingStarts, true, $tied, $capped, $lead);
                    $witness = $retry ?? $this->shortMatches($reading, $budget, $jumps, $pnfa->readsFinalNewline, $emptyRefused, $readingStarts, !$tied, $capped, false, $lead);
                    if (null !== $witness) {
                        $found = ['prefix' => [array_key_first($characters), ...$witness['prefix']], 'run' => $witness['run'], 'breakers' => $witness['breakers'], 'exact' => false];
                        $cause = null === $retry ? SearchCostCause::ShortMatch : SearchCostCause::EmptyMatchRetry;
                        $exact = false;

                        break;
                    }
                }

                // The replay counts what the body's repeats read too.
                foreach ($pnfa->sets as $state => $set) {
                    if (Pnfa::CHAR === $pnfa->kinds[$state]) {
                        $sets[$pnfa->offsets[$state] ?? 0] ??= $set;
                    }
                }
            }

            // Where the model reads the pattern otherwise than the engine
            // does, the runs of the loop are read once more with each body
            // in place, each success behind a lookaround or through an
            // atomic body kept with every way through it taken to hold or
            // not, and one round of a bounded repeat it reads as unbounded:
            // whichever way the engine goes, the loop is among those read. A
            // lookaround gives one answer at one place, whichever attempt
            // asks, but one that holds "\G", which knows where the call
            // starts. A run found so is not read exactly.
            if ($everyMatch && null === $found && $approximates && !($matchLoop && [] !== $searched->pnfa->marks)) {
                $continues = self::holds($regex->pattern, static fn (NodeInterface $node): bool => $node instanceof AssertionNode && 'G' === $node->value);
                $pnfa = self::uncounted((new PnfaBuilder($regex, $budget, self::MAX_MATCH_WORDS, $target, true, true))->build()[0], !$continues);
                $reading = new ItemAutomaton($pnfa, $budget, $pnfa->looksBehindStart ? self::CONTEXTS : [ItemAutomaton::CONTEXT_START]);
                $readingStarts = self::starts($reading, $first, $unicode);
                foreach ($fromOffset ? self::leadsAfter($reading, true) : [[null, []]] as [$lead, $characters]) {
                    $read = true;
                    $found = $this->loopWitness($this->matchLoop($reading, $budget, $searchesLines, $jumps, $refusedOnce, $readingStarts, !$tied, $matchLoop, $keeps, $lead), $readingStarts, $read);
                    $capped = $capped || !$read;
                    if (null !== $found) {
                        $cause = $found['cause'];
                        $exact = false;
                        if ([] !== $characters) {
                            $found['prefix'] = [array_key_first($characters), ...$found['prefix']];
                        }

                        break;
                    }
                }

                // The replay counts what the body's repeats read too.
                foreach ($pnfa->sets as $state => $set) {
                    if (Pnfa::CHAR === $pnfa->kinds[$state]) {
                        $sets[$pnfa->offsets[$state] ?? 0] ??= $set;
                    }
                }
            }

            // The loop of a lazy Strings::matchAll() is not read so: behind a
            // lookaround, where it finds no witness, its search goes unread.
            $capped = $capped || ($matchLoop && null === $found && [] !== $pnfa->marks);

            // The search of preg_match() through a lookaround, whose body
            // may read the run, through an atomic body kept with every way
            // through it, which may succeed where the engine, committed to
            // its first way, fails, or through a bounded repeat read as
            // unbounded, which a run may enter afresh at each word: read
            // again with each body in place, no success counted behind a
            // lookaround nor through such a body, and one round of such a
            // repeat each time it is entered, the witness is not read
            // exactly.
            if (!$everyMatch && null === $found && null !== $refused && ([] !== $pnfa->marks || [] !== $pnfa->keptWhole || [] !== $pnfa->abstractedLoops)) {
                $pnfa = self::uncounted((new PnfaBuilder($regex, $budget, self::MAX_MATCH_WORDS, $target, true, true))->build()[0]);
                // Read in place, a lookaround's "\b", "\B", "^" or "\G" looks
                // at the character before the attempt: its attempts start
                // after each kind of character, as the proof's do.
                $automaton = new ItemAutomaton($pnfa, $budget, $pnfa->looksBehindStart ? self::CONTEXTS : [ItemAutomaton::CONTEXT_START]);
                $found = match (true) {
                    !$fromOffset => $this->witness($automaton, $budget, $required, $lineStart ? $lineEnds : null, $afterReturn, $jumps, $pnfa->readsFinalNewline, $refused, self::starts($automaton, $first, $unicode), $capped),
                    $pnfa->looksBehindStart => $this->laterCall($automaton, $budget, $required, $lineStart ? $lineEnds : null, $afterReturn, $jumps, $refused, self::starts($automaton, $first, $unicode), false, $capped, true),
                    default => null,
                };
                $exact = false;
            }
        } catch (ModelLimitException) {
            // The model met its limits before it read the search: it goes
            // unread.
            return false;
        }

        // Where the run words tried stopped short of those found, a witness
        // may lie past them: the search goes unread.
        if (null === $found) {
            return $capped ? false : null;
        }

        // An atomic body kept with every way through it is read as the
        // engine reads it on a witness none of whose characters it reads:
        // its states never take one. A witness one of them reads is not
        // read exactly.
        $characters = [...$found['prefix'], ...$found['run']];
        $untouched = array_values(array_filter(
            $found['breakers'],
            static fn (array $breaker): bool => !self::readsAnApproximatedState($pnfa, [...$characters, ...$breaker]),
        ));
        if ([] === $untouched) {
            $exact = false;
        } else {
            $found['breakers'] = $untouched;
        }

        // A loop of preg_match() goes one byte on after a match "\K" leaves
        // empty, which the model does not tell from one that is not.
        $exact = $exact && !($matchLoop && $keeps);

        if ($shifted) {
            $found['prefix'] = [[...$found['prefix'], ...$found['run']][0], ...$found['prefix']];
        }

        $prefix = Utf8::encode($found['prefix'], $unicode);
        $run = Utf8::encode($found['run'], $unicode);
        $breakers = array_map(static fn (array $breaker): string => Utf8::encode($breaker, $unicode), $found['breakers']);

        // A witness the model does not read exactly stands on its replay,
        // which vouches for nothing the pattern counts past its reach:
        // without it, the search goes unread.
        if (!$exact && (!$replay || !self::countsWithinTheReplay($regex->pattern, $unicode, 1, false))) {
            return false;
        }

        if (!$replay) {
            return new RedosSearchCost(2, $cause, $prefix, $run, $breakers[0], $unicode);
        }

        // Replayed under the tables of the target's locale, as the pattern
        // runs there.
        // "\G" holds where a replay pins an attempt, as it does at each call
        // of the loop of every match, never at a later attempt of a search.
        // The search of a later call of the loop of every match is one search
        // of its own: past its first attempt, "\G" holds nowhere.
        $laterCall = ($fromOffset || $everyMatch) && SearchCostCause::UnanchoredSearch === $cause;
        // The call given an offset starts past the witness' first character.
        $offset = $fromOffset || $shifted ? \strlen(Utf8::encode(\array_slice($found['prefix'], 0, 1), $unicode)) : null;
        $pinnable = ($everyMatch && !$laterCall) || !self::holds($regex->pattern, static fn (NodeInterface $node): bool => $node instanceof AssertionNode && 'G' === $node->value);
        $counted = self::countingReads($pattern, $regex, $sets, $unicode, $caseless, $ucp, $pnfa->madePossessive, $moved, $target);
        $replayed = null;
        $measured = true;
        // A witness the model does not read exactly may stand on attempts
        // the loop of every match never makes, past a first call that
        // matches the whole run, or between calls that pass over them: that
        // loop is followed from the subject's start first, and the replay
        // pins two of its own calls, from the offset a call is given. The
        // replay of a later call follows that loop itself.
        $fromTheStart = $everyMatch && !$exact && !$laterCall;

        try {
            CharacterTables::under($target->locale, function () use ($pinnable, $breakers, $counted, $prefix, $run, $options, $cause, $matchLoop, $fromTheStart, $laterCall, $offset, &$replayed, &$measured): void {
                foreach ($pinnable ? $breakers : [] as $breaker) {
                    $calls = $fromTheStart ? $this->replayer->callsFromTheStart($counted, $prefix, $run, $breaker, $options, !$matchLoop, $offset ?? 0) : null;
                    $pinned = $calls ?: null;
                    $replays = $fromTheStart && null === $pinned ? $calls : match (true) {
                        $laterCall => $this->replayer->replaysLaterCall($counted, $prefix, $run, $breaker, $options, !$matchLoop, $offset),
                        $matchLoop => $this->replayer->replaysMatchLoop($counted, $prefix, $run, $breaker, $options, $pinned),
                        default => match ($cause) {
                            SearchCostCause::ShortMatch => $this->replayer->replaysShortMatches($counted, $prefix, $run, $breaker, $options, $pinned),
                            SearchCostCause::EmptyMatchRetry => $this->replayer->replaysEveryMatch($counted, $prefix, $run, $breaker, $options, $pinned),
                            SearchCostCause::UnanchoredSearch => $this->replayer->replays($counted, $prefix, $run, $breaker, $options),
                        },
                    };
                    if (true === $replays) {
                        $replayed = $breaker;

                        return;
                    }
                    $measured = $measured && null !== $replays;
                }
            });
        } catch (ExceptionInterface $e) {
            // A failure of the library confirms nothing: the witness the
            // model does not read exactly leaves the search unread, the
            // other gives none.
            if ($exact) {
                throw $e;
            }
        }

        if (null !== $replayed) {
            return new RedosSearchCost(2, $cause, $prefix, $run, $replayed, $unicode, true);
        }

        // Under limits too low to count, the replay neither confirms nor
        // refutes the witness: "replayed" is null, as for a skipped replay.
        // One the model does not read exactly stands on the replay alone:
        // unconfirmed, it leaves the search unread.
        return $exact ? new RedosSearchCost(2, $cause, $prefix, $run, $breakers[0], $unicode, $measured ? false : null) : false;
    }

    /**
     * The search built with its lookarounds in place, with no success
     * counted where the model does not read it exactly: behind each
     * lookaround, whose body is a branch tried first that ends nowhere, and
     * past every way into an atomic body kept with every way through it. A
     * mark no search holds stands there: the paths read on, and a success
     * past it is not one the search counts. A bounded repeat read as
     * unbounded goes round once each time it is entered, as the engine may,
     * where the search of the model reads no run through it: a run that
     * enters it afresh at each word, "(?:a{1,300}b)*", reads through it.
     *
     * @param bool $apart whether each lookaround has a mark of its own, which tells its answer from another's
     */
    private static function uncounted(Pnfa $pnfa, bool $apart = false): Pnfa
    {
        $built = \count($pnfa->kinds);
        for ($state = 0; $state < $built; $state++) {
            if (Pnfa::LEAVE === $pnfa->kinds[$state] && isset($pnfa->abstractedLoops[$pnfa->loops[$state]])) {
                $loop = $pnfa->loops[$state];
                $pnfa->kinds[$state] = Pnfa::EPSILON;
                $pnfa->setTargets($state, array_values(array_filter(
                    $pnfa->targets[$pnfa->next[$state]],
                    static fn (int $target): bool => Pnfa::ENTER !== $pnfa->kinds[$target] || $loop !== $pnfa->loops[$target],
                )));
            }
        }

        $marks = [];
        $into = static function (int $state) use ($pnfa, &$marks): int {
            return isset($pnfa->keptWhole[$state]) ? ($marks[$state] ??= $pnfa->mark(-1, $state)) : $state;
        };
        for ($state = 0; $state < $built; $state++) {
            if (isset($pnfa->keptWhole[$state])) {
                continue;
            }

            if (isset($pnfa->next[$state])) {
                $pnfa->next[$state] = $into($pnfa->next[$state]);
            }

            if (isset($pnfa->exits[$state])) {
                $pnfa->exits[$state] = $into($pnfa->exits[$state]);
            }

            if (isset($pnfa->targets[$state])) {
                $pnfa->setTargets($state, array_map($into, $pnfa->targets[$state]));
            }
        }

        $pnfa->start = $into($pnfa->start);
        // A lookaround is entered right after its body is built: the state
        // that tries its body, then goes on.
        $entries = [];
        foreach ($pnfa->insideLookaround as $state => $lookaround) {
            $entries[$lookaround] = max($entries[$lookaround] ?? 0, $state + 1);
        }

        foreach ($entries as $lookaround => $entry) {
            [$body, $next] = $pnfa->targets[$entry];
            $pnfa->setTargets($entry, [$body, $pnfa->mark($apart ? -2 - $lookaround : -1, $next)]);
        }

        return $pnfa;
    }

    /**
     * The pattern with each character a repeat reads put in a group of its
     * own, "a++" read as "(?:a)++": the engine's step counter sees nothing
     * inside a possessive or atomic repeat of one character set, which
     * reads the run without a backtracking frame, and counts each pass
     * through a repeated group, once per character. The group changes no
     * match, and a repeat the counter already sees takes as many steps
     * through it. A character of a set of every character that PCRE2 may
     * read as its any character stays as written: a possessive or atomic
     * repeat of it moves to the end of the subject in one step, which the
     * group would count as a read of each character. A character "\Q"
     * quotes, which "\E" follows where a repeat does, takes its group
     * outside the quote, quoted inside it: "\Qa\E++" read as
     * "\Q\E(?:\Qa\E)\E++", the last "\E" then ending no quote. Where the
     * group's "?", ":" or ")" is the delimiter, the pattern moves to one its
     * body does not hold, and stays as written where it holds every one.
     * A repeat PCRE2 makes possessive beside an item that reads one of its
     * characters, before a group it may skip or beside an item its tables
     * name apart, is written possessive, "/a*(?:b)?+a/" read as
     * "/(?:a)*+(?:b)?+a/" and "/\p{Pc}+\w/u" as "/(?:\p{Pc})++\w/u": PCRE2
     * makes no repeat of a group possessive. A repeat of any character it
     * makes possessive and moves in one step is written possessive as it
     * stands, "/.*\z/s" read as "/.*+\z/s": what counts turns PCRE2's own
     * reading of it off.
     *
     * @param array<int, CharSet>        $sets      the set the automaton reads for the atom at each offset
     * @param bool                       $ucp       whether the pattern opens with "(*UCP)" (isAnyCharacter())
     * @param array<int, int>            $possessed where the quantifier ends of each repeat PCRE2 makes
     *                                              possessive, by where its atom starts (Pnfa::$madePossessive)
     * @param array<int, QuantifierNode> $moved     the runs PCRE2 makes possessive and moves in one step (movedRuns())
     * @param array<int, true>|null      $jumps     where the runs of any character the target moves in one step read
     *                                              (jumpsOf()), which alone stay as written; when null, every run
     *                                              PCRE2 may read as its any character does
     */
    private static function countingReads(string $pattern, RegexNode $regex, array $sets, bool $unicode, bool $caseless, bool $ucp, array $possessed, array $moved, PcreTarget $target, ?array $jumps = null): string
    {
        $parts = NoJit::split($pattern);
        if (null === $parts) {
            return $pattern;
        }

        [$open, $body, $close, $flags] = $parts;
        if (str_contains(self::HELD_BY_A_GROUP, $open)) {
            $outside = NoJit::delimiterOutside($body);
            if (null === $outside) {
                return $pattern;
            }

            [$open, $close] = [$outside, $outside];
        }

        $universe = CharSet::universe($unicode);
        $atoms = [];
        self::repeatedCharacters($regex->pattern, $sets, $universe, $unicode, $caseless, $ucp, $possessed, $target, $jumps, $atoms);
        foreach ($moved as $start => $repeat) {
            $atoms[$start] = [$repeat->node->getEndPosition(), null];
        }

        krsort($atoms);
        foreach ($atoms as $start => [$end, $literal]) {
            $atom = substr($body, $start, $end - $start);
            if (isset($moved[$start])) {
                // A lazy repeat made possessive loses its "?".
                $after = $moved[$start]->getEndPosition();
                $body = substr($body, 0, $end).rtrim(substr($body, $end, $after - $end), '?').'+'.substr($body, $after);

                continue;
            }

            // A quoted character is written as it is read, and ends where
            // "\E" ends the quote.
            $group = $atom === $literal && '\E' === substr($body, $end, 2) ? '\E(?:\Q'.$atom.'\E)' : '(?:'.$atom.')';
            $quantifier = isset($possessed[$start]) ? substr($body, $end, $possessed[$start] - $end).'+' : '';
            $body = substr($body, 0, $start).$group.$quantifier.substr($body, $possessed[$start] ?? $end);
        }

        return $open.$body.$close.$flags;
    }

    /**
     * Where the characters repeats read one at a time stand: the atom of
     * each repeat the automaton reads as one set, but a set of every
     * character PCRE2 may read as its any character, and the atom of each
     * repeat PCRE2 makes possessive, in a lookaround too, whose atoms the
     * automaton of the pattern does not read: the replay runs without
     * auto-possession, and "/(?=a*(?:b)?+a)a/", which finds nothing in "a",
     * matches it there with "a*" left as written. Such a repeat reads none
     * of the characters of what follows it, so it is no repeat of every
     * character. A repeated group is no such atom, though a condition the
     * automaton reads as the end gives it a set: its passes are counted
     * already, and the repeats it holds stand inside it.
     *
     * @param array<int, CharSet>                 $sets
     * @param array<int, int>                     $possessed the repeats PCRE2 makes possessive (countingReads())
     * @param array<int, true>|null               $jumps     the runs of any character left as written (countingReads())
     * @param array<int, array{int, string|null}> $atoms     the end of each such atom, by its start, and the
     *                                                       character it is where it is a literal one
     *
     * @param-out array<int, array{int, string|null}> $atoms
     */
    private static function repeatedCharacters(NodeInterface $node, array $sets, CharSet $universe, bool $unicode, bool $caseless, bool $ucp, array $possessed, PcreTarget $target, ?array $jumps, array &$atoms): void
    {
        if ($node instanceof QuantifierNode && !PnfaBuilder::isGroup($node->node)) {
            $atom = $node->node;
            $start = $atom->getStartPosition();
            $set = $sets[$start] ?? null;
            if (match (true) {
                null === $set => isset($possessed[$start]),
                !$universe->subtract($set)->isEmpty() => true,
                null !== $jumps => !isset($jumps[$start]),
                default => false === self::isAnyCharacter($atom, $unicode, $caseless, $ucp, $target),
            }) {
                $atoms[$start] = [$atom->getEndPosition(), $atom instanceof LiteralNode ? $atom->value : null];
            }
        }

        foreach ($node->getChildren() as $child) {
            self::repeatedCharacters($child, $sets, $universe, $unicode, $caseless, $ucp, $possessed, $target, $jumps, $atoms);
        }
    }

    /**
     * Whether the replay, which counts on SearchCostReplayer's 256 run
     * words at two attempts pinned 64 and 128 of them in, shows what the
     * engine does on a run of any length: nothing under the node tells
     * those attempts from the ones of a longer run. A repeat that counts
     * past REPLAY_REACH does, its count multiplied by those of the repeats
     * around it; so does a lookaround that must read further than that,
     * and one that goes round a loop of several characters, which holds at
     * one position in so many: "(?=a{200})" fails at both pinned attempts
     * and holds on a longer run, "(?=(?:a{5})*\z)" holds every fifth
     * character from the end. A lookbehind that may read REPLAY_REACH
     * characters reaches the subject's start from the first pinned attempt
     * on a run of one character, where no attempt of a longer run sees it:
     * "(?<=^a{64})" holds there alone.
     *
     * @param int  $times        the product of the counts of the repeats around the node
     * @param bool $inLookaround whether the node lies in a lookaround
     */
    private static function countsWithinTheReplay(NodeInterface $node, bool $unicode, int $times, bool $inLookaround): bool
    {
        if ($node instanceof QuantifierNode) {
            $bounds = $node->bounds;
            $times *= max(1, $bounds->max ?? $bounds->min ?? 1);
            if ($times > self::REPLAY_REACH || ($inLookaround && null === $bounds?->max && 1 !== $node->node->accept(new LengthRangeCalculator($unicode))[1])) {
                return false;
            }
        }

        if ($node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)) {
            [$shortest, $longest] = $node->child->accept(new LengthRangeCalculator($unicode));
            $behind = \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
            if ($shortest > self::REPLAY_REACH || ($behind && ($longest ?? \PHP_INT_MAX) >= self::REPLAY_REACH)) {
                return false;
            }

            $inLookaround = true;
        }

        foreach ($node->getChildren() as $child) {
            if (!self::countsWithinTheReplay($child, $unicode, $times, $inLookaround)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a state of an atomic body kept with every way through it
     * reads one of the characters.
     *
     * @param list<int> $characters those of the prefix, the run and a breaker
     */
    private static function readsAnApproximatedState(Pnfa $pnfa, array $characters): bool
    {
        foreach ($pnfa->approximated as $state => $_) {
            foreach ($characters as $character) {
                if ($pnfa->sets[$state]->contains($character)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The character of each class an attempt may start at, where PCRE2's
     * compiler set a first code unit: the interpreter starts an attempt
     * only where the subject holds it, in the one case it looks for or in
     * either. The class's own character where that one holds the code
     * unit, and the character the code unit was read from for its class:
     * "\xFF" for the class of "\xDF" and "\xFF" under ru_RU.KOI8-R,
     * where PCRE2 looks for "\xFF" alone. A class left out starts no
     * attempt; null when an attempt starts at any character.
     *
     * @param array{int, ?int}|null $first the character of the first code unit, and its other case when
     *                                     PCRE2 looks for either
     *
     * @return array<int, int>|null
     */
    private static function starts(ItemAutomaton $automaton, ?array $first, bool $unicode): ?array
    {
        if (null === $first) {
            return null;
        }

        $units = [Utf8::character($first[0], $unicode)[0] => true];
        if (null !== $first[1]) {
            $units[Utf8::character($first[1], $unicode)[0]] = true;
        }

        $starts = [];
        foreach ($automaton->representatives as $class => $representative) {
            if (isset($units[Utf8::character($representative, $unicode)[0]])) {
                $starts[$class] = $representative;
            }
        }

        return $starts + [$automaton->classOf($first[0]) => $first[0]];
    }

    /**
     * The characters of the classes: of each the one an attempt starts at,
     * else the one that stands for the class.
     *
     * @param list<int>            $classes
     * @param array<int, int>|null $starts
     *
     * @return list<int>
     */
    private static function characters(ItemAutomaton $automaton, array $classes, ?array $starts): array
    {
        return array_map(static fn (int $class): int => $starts[$class] ?? $automaton->representatives[$class], $classes);
    }

    /**
     * Whether the run holds the code unit PCRE2 requires: the character
     * itself, or its other case when PCRE2 looks for either, as the tables
     * of the target's locale, or Unicode under u or "(*UCP)", give it. A
     * character that only shares a class with it, as ";" with "!" under
     * ".", or "A" with a case-sensitive "a" after "[aA]", is not it.
     *
     * @param list<int> $run
     */
    private static function holdsCodeUnit(array $run, int $required, ?int $otherCase): bool
    {
        foreach ($run as $character) {
            if ($character === $required || $character === $otherCase) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the node or one of its descendants passes the test.
     *
     * @param \Closure(NodeInterface): bool $test
     */
    private static function holds(NodeInterface $node, \Closure $test): bool
    {
        if ($test($node)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holds($child, $test)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every attempt of the node is tied to the search start, and
     * whether it starts only at the subject's start or after a newline, read
     * as PCRE2 reads the first item of each alternative under the m option
     * in force there; null when the start is undecided. An option the
     * pattern opens with reads nothing: the proof leaves no other verb. A
     * leading repeat of every character ties it where the target compiles
     * it to its any-character item (anchorsAsCompiled()).
     *
     * @param array<int, CharSet> $sets           the set the automaton reads for the atom at each offset
     * @param bool                $ucp            whether the pattern opens with "(*UCP)" (isAnyCharacter())
     * @param PcreTarget          $target         the PCRE2 the pattern is read for
     * @param bool                $anchorsDotStar whether PCRE2 ties a leading ".*" under s to the search start
     * @param CharSet|null        $dotLeaves      what the first state of the dot without s leaves out,
     *                                            where PCRE2 starts a leading ".*" without s at line
     *                                            starts; null when it starts it anywhere
     * @param bool                $everyCall      whether each attempt starts a call of its own, as in the
     *                                            loop of every match: "\G" and a leading ".*" then tie
     *                                            nothing, PCRE2 tries them at the offset it is given
     *
     * @return array{bool, bool}|null
     */
    private static function start(NodeInterface $node, array $sets, bool $multiline, bool $unicode, bool $caseless, bool $ucp, PcreTarget $target, bool $atomic, bool $anchorsDotStar, ?CharSet $dotLeaves, bool $everyCall = false): ?array
    {
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if (self::isOptionSetting($child)) {
                    $multiline = self::multilineUnder((string) $child->flags, $multiline);
                } elseif (!$child instanceof CommentNode && !$child instanceof PcreVerbNode && !$child instanceof LimitMatchNode && !($child instanceof LiteralNode && '' === $child->value)) {
                    return self::start($child, $sets, $multiline, $unicode, $caseless, $ucp, $target, $atomic, $anchorsDotStar, $dotLeaves, $everyCall);
                }
            }

            return [false, false];
        }

        if ($node instanceof AlternationNode) {
            $anchored = true;
            $lineStart = true;
            foreach ($node->alternatives as $alternative) {
                $start = self::start($alternative, $sets, $multiline, $unicode, $caseless, $ucp, $target, $atomic, $anchorsDotStar, $dotLeaves, $everyCall);
                if (null === $start) {
                    return null;
                }

                // "(?m)" inside a branch also holds in the branches after it.
                $multiline = self::multilineAfter($alternative, $multiline);

                $anchored = $anchored && $start[0];
                $lineStart = $lineStart && $start[1];
            }

            return [$anchored, $lineStart];
        }

        if ($node instanceof GroupNode) {
            return match ($node->type) {
                GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::BranchReset => self::start($node->child, $sets, $multiline, $unicode, $caseless, $ucp, $target, $atomic, $anchorsDotStar, $dotLeaves, $everyCall),
                GroupType::InlineFlags => self::start($node->child, $sets, self::multilineUnder((string) $node->flags, $multiline), $unicode, $caseless, $ucp, $target, $atomic, $anchorsDotStar, $dotLeaves, $everyCall),
                GroupType::Atomic => self::start($node->child, $sets, $multiline, $unicode, $caseless, $ucp, $target, true, $anchorsDotStar, $dotLeaves, $everyCall),
                default => [false, false],
            };
        }

        if ($node instanceof AnchorNode || $node instanceof AssertionNode) {
            return match ($node->value) {
                // "^" without m holds where a line starts too; "\A" and "\G" are no line start for PCRE2.
                '^' => [!$multiline, true],
                'A' => [true, false],
                'G' => [!$everyCall, false],
                default => [false, false],
            };
        }

        if (!$node instanceof QuantifierNode) {
            return [false, false];
        }

        $bounds = $node->bounds;
        if (null !== $bounds && $bounds->min > 0) {
            return self::start($node->node, $sets, $multiline, $unicode, $caseless, $ucp, $target, $atomic, $anchorsDotStar, $dotLeaves, $everyCall);
        }

        // A leading ".*": PCRE2 anchors it under s, and starts it after a
        // newline without s; inside an atomic group, or under
        // "(*NO_DOTSTAR_ANCHOR)", it does neither.
        if ($everyCall || $atomic || !$anchorsDotStar || null === $bounds || null !== $bounds->max) {
            return [false, false];
        }

        $set = $sets[$node->node->getStartPosition()] ?? null;
        $universe = CharSet::universe($unicode);
        if (null === $set) {
            return [false, false];
        }

        if ($universe->subtract($set)->isEmpty()) {
            if (!self::anchorsAsCompiled($node->node, $target)) {
                return [false, false];
            }

            $anchored = self::isAnyCharacter($node->node, $unicode, $caseless, $ucp, $target);

            return null === $anchored ? null : [$anchored, false];
        }

        $dot = $node->node instanceof DotNode || ($node->node instanceof CharTypeNode && 'N' === $node->node->value);

        return [false, $dot && null !== $dotLeaves && $set->key() === $universe->subtract($dotLeaves)->key()];
    }

    /**
     * Whether the target compiles a repeat of the atom, which PCRE2 reads as
     * its any-character item (isAnyCharacter()), to that item, which it
     * anchors when it leads every alternative. The dot under s is that item
     * on every release, "\p{Any}" from 10.33 and a class of every character
     * from 10.45; before, PCRE2 reads them one character at a time, and
     * tries the search at every start. The interpreter then pays the rest of
     * the subject at each, where the JIT stays linear: the interpreter
     * decides. Measured with /X*x!\d/ on "x!" repeated, then four times as
     * often, in the interpreter and the JIT of PCRE2 10.32 to 10.35 (PHP
     * 7.3, 7.4.5, 7.4.10, 8.0), 10.39 to 10.44 (PHP 8.1 to 8.4), 10.46 and
     * 10.49.
     */
    private static function anchorsAsCompiled(NodeInterface $atom, PcreTarget $target): bool
    {
        return match (true) {
            $atom instanceof CharClassNode => $target->supports(PcreFeature::ClassesCompiledFromMergedRanges),
            $atom instanceof UnicodePropNode => $target->supports(PcreFeature::AnyPropertyMatchesAnyCharacter),
            default => true,
        };
    }

    /**
     * Whether PCRE2 reads the atom, which matches every character, as its
     * any-character item, which it anchors when it leads the pattern
     * repeated and moves to the end of the subject in one step when
     * possessive (on the releases anchorsAsCompiled() and jumpsAsCompiled()
     * name): the dot under s, "\p{Any}" alone among the properties, and a
     * class. Without u a class is that item when it holds no property but
     * "\p{Any}" and "\P{Any}": "[\p{L}\P{L}]", "[\x00-\xff\p{L}]" or
     * "[\p{Any}\p{L}\x00-\xff]" is read one character at a time, though it
     * matches every byte. Under "(*UCP)", "\d", "\s", "\w", their negations
     * and the POSIX classes but "[:ascii:]" and "[:blank:]" are properties
     * too, so "[\s\S]" is no such class there. Under u (UTF and UCP) a class
     * reads every item into a bitmap below U+0100, and above it only its
     * characters, ranges, "\h", "\v", "[:ascii:]", "[:blank:]" and their
     * negations: it is that item when these cover every code point from
     * U+0100, the surrogates included, or when it holds "\p{Any}". "\d",
     * "\s", "\w", their negations, the other POSIX classes and the other
     * properties count for nothing there, so "[\s\S]" is no such class. A
     * negated class is that item only as the negation of "\P{Any}" alone
     * (pcre2test 10.49; the search of /[^\p{Cs}]*x!\d/u is quadratic on
     * 10.46 and 10.49). Under u and i, PCRE2 adds to a class the other case
     * of each character it holds, never one a property matches: the gap the
     * class leaves is filled where the other case of each of its characters,
     * in the target's tables, is one the class holds. The search of
     * /[\x{0}-\x{FF}\x{101}-\x{10FFFF}]*x!\d/iu is linear on 10.49, that of
     * /[\x{0}-\x{4DFF}\x{4E01}-\x{10FFFF}\p{L}]*x!\d/iu quadratic: U+4E00
     * has no other case, and "\p{L}" alone matches it. A character whose
     * caseless set holds a third, which another case in the set may bring,
     * counts as left out. A class holding an item not read here is
     * undecided: null.
     *
     * @param bool $ucp whether the pattern opens with "(*UCP)", read without u
     */
    private static function isAnyCharacter(NodeInterface $atom, bool $unicode, bool $caseless, bool $ucp, PcreTarget $target): ?bool
    {
        if ($atom instanceof DotNode) {
            return true;
        }

        if ($atom instanceof UnicodePropNode) {
            return true === self::anyProperty($atom);
        }

        if (!$atom instanceof CharClassNode) {
            return false;
        }

        if ($atom->isNegated) {
            return $atom->expression instanceof UnicodePropNode && false === self::anyProperty($atom->expression);
        }

        $parts = $atom->expression instanceof AlternationNode ? $atom->expression->alternatives : [$atom->expression];
        if (!$unicode) {
            foreach ($parts as $part) {
                if (self::isPropertyWithoutUtf($part, $ucp)) {
                    return false;
                }
            }

            return true;
        }

        $every = CharSet::range(0, 0x10FFFF);
        $ranges = [];
        $undecided = false;
        foreach ($parts as $part) {
            if ($part instanceof UnicodePropNode && true === self::anyProperty($part)) {
                return true;
            }

            $characters = self::classCharacters($part, $every);
            if (null === $characters) {
                $undecided = true;
            } else {
                $ranges[] = $characters->ranges;
            }
        }

        // Joined once: a class may write thousands of members.
        $covered = CharSet::fromRanges(array_merge(...$ranges));

        // Below U+0100 PCRE2 reads every item into a bitmap, which the set
        // covering every character fills.
        $gap = CharSet::range(0x100, 0x10FFFF)->subtract($covered);
        if ($gap->isEmpty()) {
            return true;
        }

        if ($undecided) {
            return null;
        }

        return $caseless && self::otherCasesFill($gap, $covered, $target);
    }

    /**
     * Whether the other case of each character of the gap is one the class
     * holds (isAnyCharacter()). The first character without one ends the
     * read, so it goes through the characters that have another case at
     * most. A surrogate has none.
     */
    private static function otherCasesFill(CharSet $gap, CharSet $covered, PcreTarget $target): bool
    {
        $cases = OtherCases::of($target);
        foreach ($gap->ranges as [$from, $to]) {
            for ($codePoint = $from; $codePoint <= $to; $codePoint++) {
                $other = $cases->otherCase($codePoint);
                if ($other === $codePoint || !$covered->contains($other)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether the property is "\p{Any}", false when it is its negation, its
     * name read loosely as PCRE2 reads it: case, white space, "-" and "_"
     * aside, each "^" before the name negating it, the one "\P" brings
     * included; null for another property.
     */
    private static function anyProperty(UnicodePropNode $node): ?bool
    {
        $negated = false;
        $name = '';
        foreach (Bytes::split(trim($node->prop, '{}')) as $character) {
            if ('^' === $character && '' === $name) {
                $negated = !$negated;
            } elseif (!str_contains(" \t\n\v\f\r-_", $character)) {
                $name .= Ascii::lower($character);
            }
        }

        return 'any' === $name ? !$negated : null;
    }

    /**
     * Whether PCRE2 reads the part of a class without u as a Unicode
     * property: any property but "\p{Any}" and "\P{Any}", and under
     * "(*UCP)" "\d", "\s", "\w", their negations and the POSIX classes but
     * "[:ascii:]" and "[:blank:]" (pcre2pattern, "POSIX character classes").
     */
    private static function isPropertyWithoutUtf(NodeInterface $part, bool $ucp): bool
    {
        return match (true) {
            $part instanceof UnicodePropNode => null === self::anyProperty($part),
            $part instanceof CharTypeNode => $ucp && \in_array($part->value, ['d', 'D', 's', 'S', 'w', 'W'], true),
            $part instanceof PosixClassNode => $ucp && !\in_array($part->class, ['ascii', '^ascii', 'blank', '^blank'], true),
            default => false,
        };
    }

    /**
     * The code points a part of a class under u covers as PCRE2 reads it;
     * nothing for a property, null for a part not read here.
     */
    private static function classCharacters(NodeInterface $part, CharSet $every): ?CharSet
    {
        if ($part instanceof RangeNode) {
            $from = LastCodeUnit::literalCharacter($part->start, true);
            $to = LastCodeUnit::literalCharacter($part->end, true);

            return null === $from || null === $to ? null : CharSet::range($from, $to);
        }

        $character = LastCodeUnit::literalCharacter($part, true);
        if (null !== $character) {
            return CharSet::single($character);
        }

        if ($part instanceof UnicodePropNode) {
            return CharSet::empty();
        }

        // "[:ascii:]" stays a range and "[:blank:]" is "\h"; the other POSIX
        // classes are properties.
        if ($part instanceof PosixClassNode) {
            return match ($part->class) {
                'ascii' => CharSet::range(0, 0x7F),
                '^ascii' => CharSet::range(0x80, 0x10FFFF),
                'blank' => CharSet::fromRanges(self::HORIZONTAL_SPACES),
                '^blank' => $every->subtract(CharSet::fromRanges(self::HORIZONTAL_SPACES)),
                default => CharSet::empty(),
            };
        }

        if (!$part instanceof CharTypeNode) {
            return null;
        }

        return match ($part->value) {
            'h' => CharSet::fromRanges(self::HORIZONTAL_SPACES),
            'H' => $every->subtract(CharSet::fromRanges(self::HORIZONTAL_SPACES)),
            'v' => CharSet::fromRanges(self::VERTICAL_SPACES),
            'V' => $every->subtract(CharSet::fromRanges(self::VERTICAL_SPACES)),
            // Unicode properties under u.
            'd', 'D', 's', 'S', 'w', 'W' => CharSet::empty(),
            default => null,
        };
    }

    /**
     * Whether the node is an option setting such as "(?i)", which holds up
     * to the end of the group around it.
     *
     * @phpstan-assert-if-true GroupNode $node
     */
    private static function isOptionSetting(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && GroupType::InlineFlags === $node->type && $node->child instanceof LiteralNode && '' === $node->child->value;
    }

    /**
     * Whether m holds after the node: an option setting changes it up to the
     * end of the group around it, the branches after it included.
     */
    private static function multilineAfter(NodeInterface $node, bool $multiline): bool
    {
        if (self::isOptionSetting($node)) {
            return self::multilineUnder((string) $node->flags, $multiline);
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $multiline = self::multilineAfter($child, $multiline);
            }
        }

        return $multiline;
    }

    /**
     * Whether m holds under the options: "^" takes it off, and its last
     * letter sets it, or takes it off after "-".
     */
    private static function multilineUnder(string $options, bool $multiline): bool
    {
        if (str_starts_with($options, '^')) {
            $multiline = false;
        }

        $letter = strrpos($options, 'm');
        if (false === $letter) {
            return $multiline;
        }

        $minus = strpos($options, '-');

        return false === $minus || $letter < $minus;
    }

    /**
     * Whether a class may read the other case of its characters: "i" set
     * anywhere, or taken off.
     */
    private static function caseless(RegexNode $regex): bool
    {
        return str_contains($regex->flags, 'i')
            || self::holds($regex->pattern, static fn (NodeInterface $node): bool => $node instanceof GroupNode && GroupType::InlineFlags === $node->type && str_contains((string) $node->flags, 'i'));
    }

    /**
     * Where the possessive or atomic repeats of any character with no upper
     * bound read: PCRE2 moves such a repeat to the end of the subject in one
     * step, so a run read through it costs nothing. A run another loop reads
     * is not concerned. The target says which atoms it reads so
     * (jumpsAsCompiled()); a class undecided (isAnyCharacter()) keeps its
     * reads.
     *
     * @param array<int, CharSet> $sets
     * @param array<int, true>    $jumps the offsets of their characters
     *
     * @param-out array<int, true> $jumps
     */
    private static function jumps(NodeInterface $node, array $sets, bool $unicode, bool $caseless, bool $ucp, PcreTarget $target, array &$jumps): void
    {
        $atomic = $node instanceof GroupNode && GroupType::Atomic === $node->type;
        foreach ($atomic ? self::branchRepeats($node->child) : [$node] as $repeat) {
            if (!$repeat instanceof QuantifierNode || (!$atomic && QuantifierType::Possessive !== $repeat->type)) {
                continue;
            }

            $bounds = $repeat->bounds;
            $offset = $repeat->node->getStartPosition();
            $set = $sets[$offset] ?? null;
            if (null !== $bounds && null === $bounds->max && null !== $set && CharSet::universe($unicode)->subtract($set)->isEmpty()
                && true === self::isAnyCharacter($repeat->node, $unicode, $caseless, $ucp, $target) && self::jumpsAsCompiled($repeat->node, $target)) {
                $jumps[$offset] = true;
            }
        }

        foreach ($node->getChildren() as $child) {
            self::jumps($child, $sets, $unicode, $caseless, $ucp, $target, $jumps);
        }
    }

    /**
     * Whether the target moves a repeat of the atom, which PCRE2 reads as
     * its any-character item (isAnyCharacter()), in one step, in its
     * interpreter and in its JIT. A class of every character is that item
     * from 10.45, and was read one character at a time before. The dot
     * under s is that item on every release, and "\p{Any}" from 10.33, but
     * the JIT moves it in one step from 10.34 only. Measured with
     * /\A.+X*+x/ on "!" repeated, then "!x": four times the run takes four
     * times as long where X jumps, sixteen times where it does not, on
     * PCRE2 10.32 to 10.35 (PHP 7.3, 7.4.5, 7.4.10, 8.0), 10.39 to 10.44
     * (PHP 8.1 to 8.4), 10.46 and 10.49.
     */
    private static function jumpsAsCompiled(NodeInterface $atom, PcreTarget $target): bool
    {
        return $target->supports($atom instanceof CharClassNode ? PcreFeature::ClassesCompiledFromMergedRanges : PcreFeature::JitMovesAnyCharacterRunInOneStep);
    }

    /**
     * The repeat each branch of an atomic body holds alone, "\K" and
     * comments aside: once it has read the repeat the branch commits, and
     * nothing backtracks into it. A body other than such branches is kept
     * with every way through it, so no witness crosses it before the replay.
     *
     * @return list<NodeInterface>
     */
    private static function branchRepeats(NodeInterface $body): array
    {
        $body = self::unwrap($body);
        $repeats = [];
        foreach ($body instanceof AlternationNode ? $body->alternatives : [$body] as $branch) {
            $items = array_values(array_filter(
                self::branchItems($branch),
                static fn (NodeInterface $item): bool => !$item instanceof KeepNode && !$item instanceof CommentNode && !($item instanceof LiteralNode && '' === $item->value),
            ));
            if (1 === \count($items)) {
                $repeats[] = self::unwrap($items[0]);
            }
        }

        return $repeats;
    }

    /**
     * The items of a branch, without the groups and sequences around them.
     *
     * @return list<NodeInterface>
     */
    private static function branchItems(NodeInterface $node): array
    {
        $node = self::unwrap($node);
        if (!$node instanceof SequenceNode) {
            return [$node];
        }

        $items = [];
        foreach ($node->children as $child) {
            array_push($items, ...self::branchItems($child));
        }

        return $items;
    }

    private static function unwrap(NodeInterface $node): NodeInterface
    {
        while ($node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::BranchReset], true)) {
            $node = $node->child;
        }

        return $node;
    }

    /**
     * The witness of the retry, as witness() reads it, in the loop of every
     * match only where the pattern matches the empty string inside its run,
     * where preg_match() stops and the loop retries, and, for a loop tied
     * to the subject's start, where its first call ends there on an empty
     * match too: the loop reaches the run only then. Null otherwise.
     *
     * @param array{int, ?int}|null $required   the code unit PCRE2 requires, as witness() takes it
     * @param array<int, true>      $jumps      where the repeats that jump to the end read
     * @param array<int, int>|null  $starts     the character of each class an attempt starts at; null
     *                                          when an attempt starts anywhere
     * @param bool                  $everyMatch whether the witness is the one of the loop of every match
     * @param bool                  $tied       whether each call of that loop tries its offset alone
     * @param bool                  $capped     whether the run words tried stopped short of those found
     * @param list<int>|null        $lead       the items the first call starts with, as witness() takes them:
     *                                          after a character, for a call given an offset
     *
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>}|null
     */
    private function retryWitness(ItemAutomaton $automaton, Budget $budget, ?array $required, ?CharSet $lineStart, bool $afterReturn, array $jumps, bool $finalNewline, int $refused, ?array $starts, bool $everyMatch, bool $tied, bool &$capped, ?array $lead = null): ?array
    {
        $found = $this->witness($automaton, $budget, $required, $lineStart, $afterReturn, $jumps, $finalNewline, $refused, $starts, $capped, $lead);
        // preg_match() stops at an empty match inside the run, where the
        // loop of every match retries: without one, every call pays the
        // run.
        if ($everyMatch && null !== $found && !self::matchesEmptyInside($automaton, $found['run'])) {
            return null;
        }

        // The loop reaches the run only when its first call, tied to the
        // subject's start, ends there on an empty match too.
        if ($tied && null !== $found && !self::matchesEmptyBefore($automaton, $lead ?? $automaton->initials[0]['items'], [...$found['prefix'], ...$found['run']][0])) {
            return null;
        }

        return $found;
    }

    /**
     * The witness of the search a later call of the loop of every match
     * runs: the call starts after a character, where "^" without m and
     * "\A" fail and "\G" holds, and its search reads the run as the search
     * of preg_match() does, each of its attempts to the end of the run.
     * That character leads the witness. The witness is read exactly where
     * the first call ends on an empty match before it, at the subject's
     * start, and the retry PHP makes there fails on the whole witness, so
     * that the next call starts right after it; a loop of preg_match()
     * calls goes one byte on, which under u that character must be. It is
     * read exactly too where the first call matches a word that ends with
     * that character, every way it may succeed ending there (firstMatches()
     * and endsAfter()): the next call starts right after the word, which
     * then leads the witness. Where a call starts after a character of each
     * kind the same way the search starts at the subject's start, nothing
     * is read: that search gave no witness.
     *
     * @param array{int, ?int}|null $required  as witness() takes it
     * @param CharSet|null          $lineStart as witness() takes it
     * @param array<int, true>      $jumps
     * @param int                   $refused   the attempts of that search that refuse an empty match
     * @param array<int, int>|null  $starts
     * @param bool                  $retries   whether the loop is PHP's own, which retries after an empty
     *                                         match, or one of preg_match() calls
     * @param bool                  $given     whether the call is preg_match() given the offset past the
     *                                         character, whatever the search from the start finds: the
     *                                         witness found is read exactly
     * @param bool                  $keeps     whether the pattern holds "\K", after which the match a call
     *                                         reports may be empty: a first call that matches a word is
     *                                         not read
     *
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>, exact: bool}|null
     */
    private function laterCall(ItemAutomaton $automaton, Budget $budget, ?array $required, ?CharSet $lineStart, bool $afterReturn, array $jumps, int $refused, ?array $starts, bool $retries, bool &$capped, bool $given = false, bool $keeps = false): ?array
    {
        $inexact = null;
        $firstMatches = null;
        foreach (self::leadsAfter($automaton) as [$lead, $characters]) {
            $found = $this->witness($automaton, $budget, $required, $lineStart, $afterReturn, $jumps, $automaton->pnfa->readsFinalNewline, $refused, $starts, $capped, $lead);
            if (null === $found) {
                continue;
            }

            if ($given) {
                return ['prefix' => [array_key_first($characters), ...$found['prefix']], 'run' => $found['run'], 'breakers' => $found['breakers'], 'exact' => true];
            }

            foreach ($characters as $character => $_) {
                $breakers = array_values(array_filter(
                    $found['breakers'],
                    static fn (array $breaker): bool => (!$automaton->pnfa->unicode || $retries || $character < 0x80)
                        && self::endsBefore($automaton, $character, $found['prefix'], $found['run'], $breaker),
                ));
                if ([] !== $breakers) {
                    return ['prefix' => [$character, ...$found['prefix']], 'run' => $found['run'], 'breakers' => $breakers, 'exact' => true];
                }
            }

            // The words that end with a character of this kind.
            $words = $keeps ? [] : array_filter($firstMatches ??= self::firstMatches($automaton), static fn (array $first): bool => isset($characters[$first[0][\count($first[0]) - 1]]));
            foreach ($words as $first) {
                $breakers = array_values(array_filter(
                    $found['breakers'],
                    static fn (array $breaker): bool => self::endsAfter($automaton, $first, $found['prefix'], $found['run'], $breaker),
                ));
                if ([] !== $breakers) {
                    return ['prefix' => [...$first[0], ...$found['prefix']], 'run' => $found['run'], 'breakers' => $breakers, 'exact' => true];
                }
            }

            $inexact ??= ['prefix' => [array_key_first($characters), ...$found['prefix']], 'run' => $found['run'], 'breakers' => $found['breakers'], 'exact' => false];
        }

        return $inexact;
    }

    /**
     * The items a call starts with after a character, for each kind of
     * character the assertions tell apart, with the characters of that
     * kind; none that starts as a call at the subject's start does. PCRE2
     * tries the offset a call is given whatever comes before it, a leading
     * ".*" too, and its later attempts at line starts alone.
     *
     * @param bool $all whether the items that start a call at the subject's start count as well
     *
     * @return list<array{list<int>, non-empty-array<int, true>}>
     */
    private static function leadsAfter(ItemAutomaton $automaton, bool $all = false): array
    {
        $after = [];
        foreach ([...$automaton->representatives, ...($automaton->pnfa->hasLineStart ? [0x0A] : [])] as $character) {
            $after[self::contextOf($automaton, $character)][$character] = true;
        }

        $leads = [];
        $read = [];
        foreach ($after as $context => $characters) {
            $lead = $automaton->searchStart($context);
            $key = implode(',', $lead);
            if ((!$all && $lead === $automaton->initials[0]['items']) || isset($read[$key])) {
                continue;
            }

            $read[$key] = true;
            $leads[] = [$lead, $characters];
        }

        return $leads;
    }

    /**
     * The words the first call of the loop of every match may match at the
     * subject's start, of one character to MAX_FIRST_MATCH, with the items
     * of its ways after each: those after which one of its ways succeeds
     * along paths the model reads as the engine does, and inside which none
     * of its ways succeeds. Of words that leave the same ways, and a call
     * after them the same items, the shortest is kept. endsAfter() says
     * which of them the call matches.
     *
     * @throws ModelLimitException
     *
     * @return list<array{non-empty-list<int>, array<int, true>, array<int, true>}> each word, the items of every way
     *                                                                              after it, and those of the ways the
     *                                                                              model reads as the engine does
     */
    private static function firstMatches(ItemAutomaton $automaton): array
    {
        $words = [];
        $seen = [];
        $start = self::set($automaton->initials[0]['items']);
        $level = [[[], $start, $start]];
        for ($length = 0; $length < self::MAX_FIRST_MATCH; $length++) {
            $next = [];
            foreach ($level as [$word, $set, $exactly]) {
                foreach ($automaton->representatives as $class => $character) {
                    $after = $automaton->stepSet($set, $class);
                    $exactAfter = $automaton->stepExactly($exactly, $class) ?? [];
                    $key = null === $after ? null : implode(',', array_keys($after)).'|'.implode(',', array_keys($exactAfter)).'|'.self::contextOf($automaton, $character);
                    if (null === $key || [] === $exactAfter || isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;
                    $read = [...$word, $character];
                    if ([] !== array_filter(array_keys($exactAfter), static fn (int $item): bool => $automaton->isFinal($item))) {
                        $words[] = [$read, $after, $exactAfter];
                    }

                    $next[] = [$read, $after, $exactAfter];
                }
            }

            $level = $next;
        }

        return $words;
    }

    /**
     * Whether the first call of the loop of every match, on the word, the
     * prefix, the run repeated any number of times and the breaker, matches
     * the word: a match the engine makes ends after it, and no way of the
     * call succeeds inside it or after it on all of the rest, so that the
     * match is the word whichever way the engine takes first. The next call
     * starts after it.
     *
     * @param array{non-empty-list<int>, array<int, true>, array<int, true>} $first   the word, as firstMatches() gives it
     * @param list<int>                                                      $prefix  characters
     * @param list<int>                                                      $run     characters
     * @param list<int>                                                      $breaker characters
     *
     * @throws ModelLimitException
     */
    private static function endsAfter(ItemAutomaton $automaton, array $first, array $prefix, array $run, array $breaker): bool
    {
        [, $set, $exactly] = $first;

        return self::matchesEmptyBefore($automaton, array_keys($exactly), [...$prefix, ...$run][0])
            && self::failsOnTheRuns($automaton, self::readWord($automaton, self::attempt($automaton, array_keys($set), self::EMPTY_REFUSED_AT_START, self::EMPTY_REFUSED_AT_START), $prefix), $run, $breaker);
    }

    /**
     * Whether the first call of the loop of every match, on the character,
     * the prefix, the run repeated any number of times and the breaker,
     * ends on an empty match where the subject starts, and the retry PHP
     * makes there, which refuses it, fails on all of it: the next call
     * starts after the character. A loop of preg_match() calls makes no
     * retry, and its call takes the empty match only where nothing longer
     * matches there: "^.*" may match empty, and takes the whole subject.
     *
     * @param list<int> $prefix  characters
     * @param list<int> $run     characters
     * @param list<int> $breaker characters
     *
     * @throws ModelLimitException
     */
    private static function endsBefore(ItemAutomaton $automaton, int $character, array $prefix, array $run, array $breaker): bool
    {
        $start = $automaton->initials[0]['items'];
        if (!self::matchesEmptyBefore($automaton, $start, $character)) {
            return false;
        }

        return self::failsOnTheRuns($automaton, self::readWord($automaton, self::attempt($automaton, $start, self::EMPTY_REFUSED_AT_START, self::EMPTY_REFUSED_AT_START), [$character, ...$prefix]), $run, $breaker);
    }

    /**
     * Whether no way of the set, as readWord() leaves it, succeeds on the
     * run repeated any number of times and the breaker: the sets at the end
     * of each run word, until they repeat, each before the breaker.
     *
     * @param array<int, true>|null $set
     * @param list<int>             $run     characters
     * @param list<int>             $breaker characters
     */
    private static function failsOnTheRuns(ItemAutomaton $automaton, ?array $set, array $run, array $breaker): bool
    {
        $seen = [];
        while (null !== $set && !isset($seen[$key = implode(',', array_keys($set))])) {
            $seen[$key] = true;
            $set = self::readWord($automaton, $set, $run);
            $end = null === $set ? null : self::readWord($automaton, $set, $breaker);
            if (null === $end || $automaton->acceptsAtEnd($end)) {
                return false;
            }
        }

        return null !== $set;
    }

    /**
     * The items alive once the word is read from the set, as stepSet()
     * gives them; null where one of them succeeds on the way.
     *
     * @param array<int, true> $set
     * @param list<int>        $word characters
     *
     * @return array<int, true>|null
     */
    private static function readWord(ItemAutomaton $automaton, array $set, array $word): ?array
    {
        foreach ($word as $read) {
            $set = $automaton->stepSet($set, $automaton->classOf($read));
            if (null === $set) {
                return null;
            }
        }

        return $set;
    }

    /**
     * The first run word that enters its own cycle and that no attempt it
     * starts succeeds on, after the shortest prefix that
     * keeps the first attempt from succeeding, with the breakers found after
     * it, in characters. Where no word tried gives one, the runs are read
     * over the attempts alive at each character (liveWitness()), but for
     * the retry of the loop of every match.
     *
     * @param array{int, ?int}|null $required     the code unit PCRE2 requires, as a character, and its other case
     *                                            when PCRE2 looks for either
     * @param CharSet|null          $lineStart    the characters a line starts after, when attempts start
     *                                            only at line starts; null when they start anywhere
     * @param bool                  $afterReturn  whether a line starts after one of them only where a
     *                                            carriage return comes before it, as under "(*CRLF)"
     * @param array<int, true>      $jumps        where the repeats that jump to the end read
     * @param bool                  $finalNewline whether "$" or "\Z" may hold before a final newline
     * @param int                   $refused      the attempts that refuse an empty match
     * @param array<int, int>|null  $starts       the character of each class an attempt starts at; null
     *                                            when one starts anywhere
     * @param bool                  $capped       whether a run may lie unread: past the run words tried for the
     *                                            retry, past what is read over the attempts alive otherwise
     * @param list<int>|null        $lead         the items of the attempt the search starts with: the one at the
     *                                            subject's start when null, or the one of a later call of the
     *                                            loop of every match
     *
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>}|null
     */
    private function witness(ItemAutomaton $automaton, Budget $budget, ?array $required, ?CharSet $lineStart, bool $afterReturn, array $jumps, bool $finalNewline, int $refused, ?array $starts, bool &$capped, ?array $lead = null): ?array
    {
        $prefixes = [[]];
        for ($class = 0; $class < $automaton->classCount() && \count($prefixes) <= self::MAX_PREFIXES; $class++) {
            $prefixes[] = [$class];
        }

        // Whether the run words tried stopped short of those found: the
        // runs read over the attempts alive hold every one of them.
        $short = false;
        foreach ($this->runWords($automaton, $budget, $jumps, $starts, $short) as $word) {
            $length = \count($word);
            $last = $automaton->representatives[$word[$length - 1]];
            // The word, repeated, ends each round with a newline: under
            // "(*CRLF)" its last two characters, round to its start when it
            // has one.
            if (null !== $lineStart && (!$lineStart->contains($last) || ($afterReturn && 0x0D !== $automaton->representatives[$word[(2 * $length - 2) % $length]]))) {
                continue;
            }

            // The search starts no attempt at a run word whose first
            // character holds no first code unit.
            $later = self::later($automaton, $last, $refused);
            if ((null !== $starts && !isset($starts[$word[0]])) || !$this->entersItself($automaton, $budget, $later, $word, $jumps)) {
                continue;
            }

            $run = self::characters($automaton, $word, $starts);
            $missing = null === $required || self::holdsCodeUnit($run, ...$required) ? [] : [$required[0]];
            // The shortest prefix after which the attempt at the run's start
            // reads the run too, and no attempt succeeds inside it.
            foreach ($prefixes as $prefix) {
                $first = [] === $prefix
                    ? self::attempt($automaton, $lead ?? $automaton->initials[0]['items'], $refused, self::EMPTY_REFUSED_AT_START)
                    : self::later($automaton, $automaton->representatives[$prefix[\count($prefix) - 1]], $refused);
                $inside = $this->entersItself($automaton, $budget, $first, $word, $jumps) ? $this->runEnd($automaton, $prefix, $word, $refused, $lead) : null;
                if (null === $inside) {
                    continue;
                }

                $breakers = $this->breakers($automaton, $budget, $inside, $missing, $finalNewline ? $last : null);
                if ([] !== $breakers) {
                    $capped = $capped || $short;

                    return [
                        'prefix' => self::characters($automaton, $prefix, $starts),
                        'run' => $run,
                        'breakers' => $breakers,
                    ];
                }

                break;
            }
        }

        // The retry of the loop of every match past these words is read
        // with the rest of that loop (loopWitness()).
        if (0 !== ($refused & self::EVERY_CALL)) {
            $capped = $capped || $short;

            return null;
        }

        $read = true;
        $found = $this->liveWitness($automaton, $budget, $required, $lineStart, $afterReturn, $jumps, $finalNewline, $refused, $starts, $read, $lead);
        $capped = $capped || !$read;

        return $found;
    }

    /**
     * The witness of a run no word tried gives, read over the attempts
     * alive at each character (LiveRuns): a run that goes round several
     * cycles of a loop in turn, as "abc" in "aa|bcbc|(?:a|bc)+d", or that
     * needs a prefix of several characters.
     *
     * Where a run has no breaker, and one of the attempts it leaves alive
     * succeeds whatever follows it, the search ends at the first of them:
     * that run costs nothing. Any other run without a witness leaves the
     * search unread, and so do the runs past those read.
     *
     * @param array{int, ?int}|null $required as witness() takes it
     * @param array<int, true>      $jumps
     * @param array<int, int>|null  $starts
     * @param bool                  $read     whether every run was read: each gave a witness or costs nothing
     * @param list<int>|null        $lead     as witness() takes it
     *
     * @param-out bool $read
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>}|null
     */
    private function liveWitness(ItemAutomaton $automaton, Budget $budget, ?array $required, ?CharSet $lineStart, bool $afterReturn, array $jumps, bool $finalNewline, int $refused, ?array $starts, bool &$read, ?array $lead = null): ?array
    {
        // Under "(*CRLF)" a line starts after a line feed only where a
        // carriage return comes before it. The sets tell where the carriage
        // return stands for a class of its own, as the dot without s and
        // "\N" leave it; where it shares its class, no line start is read,
        // and the search goes unread.
        $return = $afterReturn && null !== $lineStart ? $automaton->classOf(0x0D) : null;
        $told = null === $return || 0x0D === $automaton->representatives[$return];
        $first = self::attempt($automaton, $lead ?? $automaton->initials[0]['items'], $refused, self::EMPTY_REFUSED_AT_START);
        $later = [];
        $lines = null === $lineStart ? null : [];
        foreach ($automaton->representatives as $class => $character) {
            $later[$class] = self::later($automaton, $character, $refused);
            if (null !== $lineStart && $told && $lineStart->contains($character)) {
                $lines[$class] = true;
            }
        }

        $graph = self::runGraph($automaton, $budget, $jumps);

        // A family of runs none of whose classes holds the code unit PCRE2
        // requires needs it after the run: where no breaker that holds it
        // ends the attempts the family leaves alive, its runs cost nothing.
        $units = null === $required ? [] : array_map($automaton->classOf(...), array_filter($required, \is_int(...)));
        $runs = new LiveRuns($automaton, $budget, $first, $later, $graph, $starts, $lines, $return, fn (array $inside, array $classes): bool => false !== $this->ending(
            $automaton,
            $budget,
            $inside,
            null === $required || [] !== array_intersect_key(array_flip($units), $classes) ? [] : [$required[0]],
            null,
        ));
        foreach ($runs->runs() as [$prefix, $word, $inside]) {
            $found = $this->liveWitnessOf($automaton, $budget, $prefix, $word, $inside, $required, $jumps, $finalNewline, $refused, $starts, $lead);
            if (\is_array($found)) {
                return $found;
            }

            $read = $read && false === $found;
        }

        $read = $read && $told && !$runs->isCapped();

        return null;
    }

    /**
     * The witness of one run read over the attempts alive, after its
     * prefix; false when the run costs nothing, as one of the attempts it
     * leaves alive succeeds whatever follows it; null when it has no
     * witness and nothing says it costs nothing.
     *
     * @param list<int>             $prefix   classes
     * @param non-empty-list<int>   $word     classes
     * @param array<int, true>      $inside   the items of the attempts alive where the run starts again, the one
     *                                        the search starts there aside
     * @param array{int, ?int}|null $required
     * @param array<int, true>      $jumps
     * @param array<int, int>|null  $starts
     * @param list<int>|null        $lead     as witness() takes it
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>}|false|null
     */
    private function liveWitnessOf(ItemAutomaton $automaton, Budget $budget, array $prefix, array $word, array $inside, ?array $required, array $jumps, bool $finalNewline, int $refused, ?array $starts, ?array $lead = null): array|false|null
    {
        $last = $automaton->representatives[$word[\count($word) - 1]];
        $run = self::characters($automaton, $word, $starts);
        $missing = null === $required || self::holdsCodeUnit($run, ...$required) ? [] : [$required[0]];
        // Every way on from the attempts the run leaves alive: where no
        // breaker ends them, the run costs nothing, after any prefix.
        $breaker = $this->ending($automaton, $budget, $inside, $missing, $finalNewline ? $last : null);
        // The shortest prefix first, as for a word tried: none, then one
        // character; last the one that leads to the run's own set. The run
        // is the shortest word the word found repeats: an attempt reads
        // "abaaba" as it reads "aba".
        $prefixes = [[]];
        for ($class = 0; $class < $automaton->classCount() && \count($prefixes) <= self::MAX_PREFIXES; $class++) {
            $prefixes[] = [$class];
        }

        $repeated = self::repeatedBy($word);
        foreach (false === $breaker ? [] : [...$prefixes, $prefix] as $leading) {
            $first = [] === $leading
                ? self::attempt($automaton, $lead ?? $automaton->initials[0]['items'], $refused, self::EMPTY_REFUSED_AT_START)
                : self::later($automaton, $automaton->representatives[$leading[\count($leading) - 1]], $refused);
            $end = $this->entersItself($automaton, $budget, $first, $repeated, $jumps) ? $this->runEnd($automaton, $leading, $repeated, $refused, $lead) : null;
            $breakers = null === $end ? [] : $this->breakers($automaton, $budget, $end, $missing, $finalNewline ? $last : null);
            if ([] !== $breakers) {
                return [
                    'prefix' => self::characters($automaton, $leading, $starts),
                    'run' => self::characters($automaton, $repeated, $starts),
                    'breakers' => $breakers,
                ];
            }
        }

        // A breaker past the few tried ends the run after the prefix that
        // leads to its own set, a whole number of rounds of the word found
        // later.
        return \is_array($breaker) ? ['prefix' => self::characters($automaton, $prefix, $starts), 'run' => $run, 'breakers' => [$breaker]] : $breaker;
    }

    /**
     * The shortest word the word repeats: "aba" for "abaaba", the word
     * itself where it repeats none.
     *
     * @param non-empty-list<int> $word
     *
     * @return non-empty-list<int>
     */
    private static function repeatedBy(array $word): array
    {
        $length = \count($word);
        $period = 1;
        while (0 !== $length % $period || $word !== array_merge(...array_fill(0, intdiv($length, $period), \array_slice($word, 0, $period)))) {
            $period++;
        }

        return \array_slice($word, 0, $period);
    }

    /**
     * A breaker that ends the run, however long, read over every way on
     * from the attempts the run leaves alive: characters after which each
     * of them has failed, the code unit PCRE2 requires among them when the
     * run does not hold it, as it must come after the run. The ways that
     * leave the fewest attempts alive are read first: each attempt may
     * need a character of its own to fail, and the ways on double with
     * each of them.
     *
     * False when there is none: whatever follows the run, one of those
     * attempts succeeds before a character or at the subject's end, or the
     * subject holds no such code unit and PCRE2 starts no attempt. The
     * search ends at the first attempt that succeeds, and the run costs
     * nothing. Null when the ways on are more than are read, or when the
     * only breakers end with a newline the witness must not end with.
     *
     * @param array<int, true> $inside  the items of the attempts the run started, at its end
     * @param list<int>        $missing characters
     * @param int|null         $runEnd  the run's last character, when the witness must not end with a newline
     *
     * @throws ModelLimitException
     *
     * @return list<int>|false|null
     */
    private function ending(ItemAutomaton $automaton, Budget $budget, array $inside, array $missing, ?int $runEnd): array|false|null
    {
        $unit = $missing[0] ?? null;
        $required = null === $unit ? null : $automaton->classOf($unit);
        $ended = false;
        $sets = [$inside];
        $paths = [[]];
        $heldAt = [null === $required];
        // The ways on yet to read, each with the number of attempts it
        // leaves alive: the fewest first, then the first found.
        /** @var \SplMinHeap<array{int, int}> $waiting */
        $waiting = new \SplMinHeap();
        $waiting->insert([\count($inside), 0]);
        $seen = [implode(',', array_keys($inside)).(null === $required ? '+' : '-') => true];
        while (!$waiting->isEmpty()) {
            $node = $waiting->extract()[1];
            [$current, $path, $held] = [$sets[$node], $paths[$node], $heldAt[$node]];
            // Every attempt has failed: the code unit may come last. Or the
            // subject ends here, where none of them succeeds.
            if ([] === $current || ($held && !$automaton->acceptsAtEnd($current))) {
                $ended = true;
                $breaker = $held || null === $unit ? $path : [...$path, $unit];
                if (null === $runEnd || 0x0A !== ([] === $breaker ? $runEnd : $breaker[\count($breaker) - 1])) {
                    return $breaker;
                }

                continue;
            }

            for ($class = 0; $class < $automaton->classCount(); $class++) {
                $budget->step();
                $next = $automaton->stepSet($current, $class);
                if (null === $next) {
                    continue;
                }

                $holds = $held || $class === $required;
                $key = implode(',', array_keys($next)).($holds ? '+' : '-');
                if (isset($seen[$key])) {
                    continue;
                }

                if (\count($seen) >= self::MAX_ENDING_NODES) {
                    return null;
                }

                $seen[$key] = true;
                $waiting->insert([\count($next), \count($sets)]);
                $sets[] = $next;
                $paths[] = [...$path, $class === $required && null !== $unit ? $unit : $automaton->representatives[$class]];
                $heldAt[] = $holds;
            }
        }

        return $ended ? null : false;
    }

    /**
     * The first run word on which each call of the loop of every match
     * reads to the end of the run before it ends on a short match, with the
     * breakers found after it, in characters, and whether the model read
     * each call as the engine does.
     *
     * The first call starts the subject, each other one where the match
     * before it ended, inside the run. Its first attempt tries its paths in
     * the order PCRE2 does, and ends on the last success it meets, after
     * at least one character and within MAX_MATCH_WORDS run words: the
     * paths it tries before that success all fail, and one of them reads
     * to the end of the run. A match that "\K" leaves empty makes PHP retry
     * where it ends, refusing an empty match there: as the attempt succeeds
     * no earlier than one character on, the retry ends on the same match.
     * The breakers stop the paths tried before each match, at the run's
     * end, without a success.
     *
     * @param array<int, true>     $jumps
     * @param bool                 $emptyRefused whether each call refuses an empty match at its start
     * @param array<int, int>|null $starts       the character of each class an attempt starts at; null
     *                                           when one starts anywhere
     * @param bool                 $searches     whether a call goes on to the next character when its
     *                                           attempt fails: not where it is tied to its start
     * @param bool                 $capped       whether the run words tried stopped short of those found,
     *                                           or a call was not read, as callsEnd() says
     * @param bool                 $emptyToo     whether a call may end on an empty match, the loop
     *                                           going one byte on with no retry
     * @param list<int>|null       $lead         the items the first call starts with: after a character,
     *                                           for a call given an offset; at the subject's start when null
     *
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>, exact: bool}|null
     */
    private function shortMatches(ItemAutomaton $automaton, Budget $budget, array $jumps, bool $finalNewline, bool $emptyRefused, ?array $starts, bool $searches, bool &$capped, bool $emptyToo = false, ?array $lead = null): ?array
    {
        foreach ($this->runWords($automaton, $budget, $jumps, $starts, $capped) as $word) {
            $exact = true;
            $after = $this->callsEnd($automaton, $budget, $word, $jumps, $emptyRefused, $starts, $searches, $emptyToo, $exact, $capped, $lead);
            if (null === $after) {
                continue;
            }

            $last = $automaton->representatives[$word[\count($word) - 1]];
            $breakers = $this->breakers($automaton, $budget, $after, [], $finalNewline ? $last : null);
            if ([] !== $breakers) {
                return [
                    'prefix' => [],
                    'run' => self::characters($automaton, $word, $starts),
                    'breakers' => $breakers,
                    'exact' => $exact,
                ];
            }
        }

        return null;
    }

    /**
     * The items the paths each call tries before its match hold at the end
     * of the run, whatever its length; null when a call matches nothing
     * short, or when those paths succeed or fail before the run's end. The
     * calls start at the phases of the run word their matches end at.
     *
     * The first call starts the subject: where its attempt fails inside
     * the run, or is not started, its search goes on with an attempt at
     * the next character, which starts no call, once for each character of
     * the run word at most. Every other call must match where it starts,
     * and one of them where a run word starts, as the attempts the engine
     * replay pins do: "\Bba(?:(?:ba)+\d)?" is read on a run of "ba", not
     * of "ab", whose calls all start on the "b".
     *
     * @param non-empty-list<int>  $word
     * @param array<int, true>     $jumps
     * @param array<int, int>|null $starts   the character of each class an attempt starts at; null when
     *                                       one starts anywhere
     * @param bool                 $searches whether a call goes on to the next character when its attempt
     *                                       fails
     * @param bool                 $emptyToo whether a call may end on an empty match: the next one then
     *                                       starts one byte on, which under u is inside a character of
     *                                       several
     * @param bool                 $exact    whether every path the calls went through is one the model
     *                                       reads as the engine does
     * @param bool                 $capped   whether a match read past the most run words, or an attempt went
     *                                       round a bounded repeat read as unbounded or through an atomic
     *                                       body kept whole, as shortMatch() says
     * @param list<int>|null       $lead     the items the first call starts with; at the subject's start
     *                                       when null
     *
     * @param-out bool $exact
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>|null
     */
    private function callsEnd(ItemAutomaton $automaton, Budget $budget, array $word, array $jumps, bool $emptyRefused, ?array $starts, bool $searches, bool $emptyToo, bool &$exact, bool &$capped, ?array $lead = null): ?array
    {
        $length = \count($word);
        $calls = [[0, $lead ?? $automaton->initials[0]['items']]];
        $started = [];
        $after = [];
        // PHP's own loop retries after an empty match, unless the pattern
        // refuses every one at the start of a call.
        $retries = !$emptyToo && !$emptyRefused;
        for ($index = 0; $index < \count($calls); $index++) {
            [$phase, $items] = $calls[$index];
            $match = self::attemptMatch($automaton, $budget, $items, $word, $phase, $emptyRefused, $starts, $emptyToo || $retries, $exact, $capped);
            for ($moved = 0; 0 === $index && $searches && false === $match && $moved < $length; $moved++) {
                $items = $automaton->laterStart(self::contextOf($automaton, $automaton->representatives[$word[$phase]]));
                $phase = ($phase + 1) % $length;
                $match = self::attemptMatch($automaton, $budget, $items, $word, $phase, $emptyRefused, $starts, $emptyToo || $retries, $exact, $capped);
                $started[0] = false;
            }

            // After an empty match PHP calls the engine again where it
            // stands, refusing an empty match there: that retry tries the
            // paths the attempt tried before its empty match again, and the
            // ones after it, and the call ends on its short match. The
            // paths it tries first may read the rest of the run, as the
            // "a+b" of "a+b|a??" and of "|a+b|a" does before one "a"
            // matches.
            if ($retries && \is_array($match) && 0 === $match[0]) {
                $match = self::attemptMatch($automaton, $budget, $items, $word, $phase, true, $starts, false, $exact, $capped);
            }

            if (!\is_array($match)) {
                return null;
            }

            // The paths tried before the match read the character after it.
            $end = ($phase + $match[0]) % $length;
            $runEnd = $this->readsToTheEnd($automaton, $budget, $match[1], $word, ($end + 1) % $length, $jumps);
            if (null === $runEnd) {
                return null;
            }

            $after += $runEnd;
            if (0 === $match[0]) {
                // The loop goes one byte on: inside the character, under u,
                // when that one is written with several.
                if ($automaton->pnfa->unicode && self::characters($automaton, [$word[$end]], $starts)[0] > 0x7F) {
                    return null;
                }

                $end = ($end + 1) % $length;
            }

            if (true !== ($started[$end] ?? false)) {
                $started[$end] = true;
                $before = $automaton->representatives[$word[($end + $length - 1) % $length]];
                $calls[] = [$end, $automaton->searchStart(self::contextOf($automaton, $before))];
            }
        }

        // No call matched where a run word starts: the first one went on
        // from there, and no match ended there.
        if (false === ($started[0] ?? true)) {
            return null;
        }

        ksort($after);

        return $after;
    }

    /**
     * The match of the attempt started with the items at the phase of the
     * run word, as shortMatch() gives it; false where the engine starts no
     * attempt, the character holding no first code unit.
     *
     * @param list<int>            $items
     * @param non-empty-list<int>  $word
     * @param array<int, int>|null $starts
     *
     * @param-out bool $exact
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return array{int, array<int, true>}|false|null
     */
    private static function attemptMatch(ItemAutomaton $automaton, Budget $budget, array $items, array $word, int $phase, bool $emptyRefused, ?array $starts, bool $emptyToo, bool &$exact, bool &$capped): array|false|null
    {
        return null !== $starts && !isset($starts[$word[$phase]]) ? false : self::shortMatch($automaton, $budget, $items, $word, $phase, $emptyRefused, $emptyToo, $exact, $capped);
    }

    /**
     * How many characters the match of an attempt reads, and the items of
     * the paths the attempt tries before that match once they read the
     * character after it. False when the attempt fails inside the run;
     * null when it reads on with no match, matches empty where the loop
     * retries after such a match, or reads more than MAX_MATCH_WORDS run
     * words. $capped says the last, and an attempt that went round a
     * bounded repeat read as unbounded, or through an atomic body kept
     * whole, then matched or read on: the engine leaves such a repeat at
     * its bound, and keeps the first way through such a body. The items
     * are kept in the order PCRE2 tries them, each where it comes first: a
     * success ends the items after it, which are never tried, and those
     * before it go on. The match is the last success met once they all
     * fail, or come back to where they were; when they come back to a
     * success, the match reads the run, and the paths before it succeed
     * inside the run.
     *
     * @param list<int>           $items the attempt's items at its start, in that order
     * @param non-empty-list<int> $word
     *
     * @param-out bool $exact
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return array{int, array<int, true>}|false|null
     */
    private static function shortMatch(ItemAutomaton $automaton, Budget $budget, array $items, array $word, int $phase, bool $emptyRefused, bool $emptyToo, bool &$exact, bool &$capped): array|false|null
    {
        $length = \count($word);
        $current = [];
        foreach ($items as $item) {
            if (!$emptyRefused || !$automaton->isFinal($item)) {
                $current[$item] ??= true;
            }
        }

        $match = null;
        // Whether a path met so far, or one the match ends, may not be one
        // the engine takes.
        $widened = false;
        $matchWidened = false;
        // Whether a path met so far went round a bounded repeat read as
        // unbounded, or through an atomic body kept whole.
        $unbounded = false;
        $seen = [];
        for ($read = 0; [] !== $current; $read++) {
            $at = ($phase + $read) % $length;
            $key = $at.':'.implode(',', array_keys($current));
            if (isset($seen[$key])) {
                break;
            }

            $seen[$key] = true;
            $next = [];
            foreach ($current as $item => $_) {
                $budget->step();
                if ($automaton->isFinal($item)) {
                    if (!$automaton->accepts($item, $word[$at])) {
                        continue;
                    }

                    $match = [$read, $next];
                    $matchWidened = $widened;

                    break;
                }

                if (!$automaton->reads($item, $word[$at])) {
                    continue;
                }

                foreach ($automaton->successors[$item] as $index => $successor) {
                    // A further round of a bounded repeat read as unbounded,
                    // or a way through an atomic body kept whole, may not be
                    // one the engine takes.
                    if (0 !== ($automaton->edges[$item][$index] & (ItemAutomaton::EDGE_ABSTRACTED | ItemAutomaton::EDGE_WIDENED))) {
                        $widened = true;
                        $unbounded = true;
                    }

                    $next[$successor] ??= true;
                }
            }

            $current = $next;
        }

        // Round a bounded repeat read as unbounded, the paths that go on may
        // not be the engine's, which leaves the repeat at its bound: the
        // engine may end a match there where the model sees none, or none
        // where the model sees one that reads the run. Through an atomic
        // body kept whole they may not be either: the engine keeps the
        // first way through it and may fail where the model goes on by
        // another, so that it ends a short match the model does not see.
        if (null === $match) {
            $capped = $capped || ($unbounded && [] !== $current);

            return [] === $current ? false : null;
        }

        $capped = $capped || $unbounded;
        if (0 === $match[0] && !$emptyToo) {
            return null;
        }

        // Past the most run words, the replay would not see where the match
        // ends: the attempts may read the run all the same.
        if ($match[0] > self::MAX_MATCH_WORDS * $length) {
            $capped = true;

            return null;
        }

        $exact = $exact && !$matchWidened;

        return $match;
    }

    /**
     * The items the paths a call tried before its match hold at the end of
     * the run, whatever its length, when one of them reads to it along the
     * ways a run may take and none succeeds first; null otherwise.
     *
     * @param array<int, true>    $tried the items of those paths, the next character at the phase
     * @param non-empty-list<int> $word
     * @param array<int, true>    $jumps
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>|null
     */
    private function readsToTheEnd(ItemAutomaton $automaton, Budget $budget, array $tried, array $word, int $phase, array $jumps): ?array
    {
        ksort($tried);
        $length = \count($word);

        // No path succeeds inside the run: the items at the end of each run
        // word, from the phase on, until they repeat.
        $set = $tried;
        $seen = [];
        $after = [];
        for ($at = $phase; true; $at = ($at + 1) % $length) {
            if (0 === $at) {
                $key = implode(',', array_keys($set));
                if (isset($seen[$key])) {
                    break;
                }

                $seen[$key] = true;
                $after += $set;
            }

            $set = $automaton->stepSet($set, $word[$at]);
            if (null === $set) {
                return null;
            }
        }

        // One of them reads to the end of any run.
        $exactly = $tried;
        foreach (0 === $phase ? [] : \array_slice($word, $phase) as $class) {
            $exactly = self::stepExactly($automaton, $exactly, $class, $jumps);
            if (null === $exactly || [] === $exactly) {
                return null;
            }
        }

        return $this->entersItself($automaton, $budget, $exactly, $word, $jumps) ? $after : null;
    }

    /**
     * The loop of every match over the items of the automaton.
     *
     * @param CharSet|null         $lineStart the characters a line starts after, when the later attempts of a call
     *                                        start only at line starts; null when they start anywhere
     * @param array<int, true>     $jumps
     * @param int                  $refused   the attempts of one call that refuse an empty match
     * @param array<int, int>|null $starts
     * @param bool                 $searches  whether a call goes on to the next character when its attempt fails
     * @param bool                 $matchLoop whether the loop calls preg_match() itself, with no retry
     * @param bool                 $keeps     whether the pattern holds "\K"
     * @param list<int>|null       $lead      the items the first call starts with; at the subject's start when null
     *
     * @throws ModelLimitException
     */
    private function matchLoop(ItemAutomaton $automaton, Budget $budget, ?CharSet $lineStart, array $jumps, int $refused, ?array $starts, bool $searches, bool $matchLoop, bool $keeps, ?array $lead = null): MatchLoop
    {
        $calls = [];
        $later = [];
        $steppable = [];
        foreach ($automaton->representatives as $class => $character) {
            $context = self::contextOf($automaton, $character);
            $calls[$class] = self::ordered($automaton, $automaton->searchStart($context), 0 !== ($refused & self::EMPTY_REFUSED_AT_START));
            $later[$class] = null === $lineStart || $lineStart->contains($character)
                ? self::ordered($automaton, $automaton->laterStart($context), 0 !== ($refused & self::EMPTY_REFUSED_LATER))
                : [];
            if (!$automaton->pnfa->unicode || $character < 0x80) {
                $steppable[$class] = true;
            }
        }

        return new MatchLoop(
            $automaton,
            $budget,
            self::runGraph($automaton, $budget, $jumps),
            self::ordered($automaton, $lead ?? $automaton->initials[0]['items'], 0 !== ($refused & self::EMPTY_REFUSED_AT_START)),
            $calls,
            $later,
            $starts,
            $searches,
            $matchLoop ? $steppable : null,
            $keeps,
        );
    }

    /**
     * The items an attempt starts with, in the order PCRE2 tries them, each
     * where it comes first; without the final ones when it refuses an empty
     * match.
     *
     * @param list<int> $items
     *
     * @return list<int>
     */
    private static function ordered(ItemAutomaton $automaton, array $items, bool $refuses): array
    {
        return array_keys(array_fill_keys($refuses ? array_filter($items, static fn (int $item): bool => !$automaton->isFinal($item)) : $items, true));
    }

    /**
     * The reading items a run may go on to after each reading item.
     *
     * @param array<int, true> $jumps
     *
     * @throws ModelLimitException
     *
     * @return array<int, list<int>>
     */
    private static function runGraph(ItemAutomaton $automaton, Budget $budget, array $jumps): array
    {
        $graph = [];
        for ($item = 0; $item < $automaton->count(); $item++) {
            if (!$automaton->isFinal($item)) {
                $budget->step();
                $graph[$item] = array_values(array_filter(self::exactSuccessors($automaton, $item, $jumps), static fn (int $next): bool => !$automaton->isFinal($next)));
            }
        }

        return $graph;
    }

    /**
     * The witness of a run of the loop of every match no word tried gives,
     * read over what its calls leave alive at each character
     * (MatchLoopRuns): a run that goes round several cycles of a loop in
     * turn, as "aab" in "[ab](?:aaa|bbb|abab|baba|[ab]+c)?", or one that
     * some of its calls alone read, as "ab" in "a(?:b.*c)?", whose call on
     * each "b" finds no match there and goes on to the next "a".
     *
     * A run whose items left alive no breaker ends costs nothing: the match
     * of one of its calls takes the rest. Any other run without a witness
     * leaves the search of every match unread, and so do the runs past
     * those read.
     *
     * @param array<int, int>|null $starts
     * @param bool                 $read   whether every run was read: each gave a witness or costs nothing
     *
     * @param-out bool $read
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>, exact: bool, cause: SearchCostCause}|null
     */
    private function loopWitness(MatchLoop $loop, ?array $starts, bool &$read): ?array
    {
        $runs = new MatchLoopRuns($loop, fn (array $left): bool => false !== $this->ending($loop->automaton, $loop->budget, $left, [], null));
        foreach ($runs->runs() as $run) {
            $found = $this->loopWitnessOf($loop, $run, $starts);
            if (null !== $found) {
                return $found;
            }

            // No pattern is known to come here: each run found so far gave
            // its witness. One that does not is no proof of a linear loop.
            $read = false;
        }

        $read = $read && !$runs->isCapped();

        return null;
    }

    /**
     * The witness of one run of the loop of every match: the loop followed
     * from the subject's start on the shortest word the run repeats, then
     * on the run, then after the prefix that leads to it. Each must bring
     * the loop to a call at the word's start that reads to the end of the
     * run. A pattern that holds an undecided check is not followed: its run
     * is given after its prefix, and stands on its replay.
     *
     * @param array{prefix: list<int>, word: non-empty-list<int>, left: array<int, true>, retried: bool} $run
     * @param array<int, int>|null                                                                       $starts
     *
     * @throws ModelLimitException
     *
     * @return array{prefix: list<int>, run: list<int>, breakers: non-empty-list<list<int>>, exact: bool, cause: SearchCostCause}|null
     */
    private function loopWitnessOf(MatchLoop $loop, array $run, ?array $starts): ?array
    {
        $automaton = $loop->automaton;
        $followed = $loop->follow($run['prefix'], $run['word']);
        $decided = isset($followed['pays'][0]);
        foreach ($decided ? [[[], self::repeatedBy($run['word'])], [[], $run['word']], [$run['prefix'], $run['word']]] : [[$run['prefix'], $run['word']]] as [$prefix, $word]) {
            $reading = $decided ? $loop->follow($prefix, $word) : ['pays' => [$run['retried']], 'left' => $run['left'], 'exact' => false];
            if (!isset($reading['pays'][0])) {
                continue;
            }

            $runEnd = $automaton->pnfa->readsFinalNewline ? $automaton->representatives[$word[\count($word) - 1]] : null;
            $breakers = $this->breakers($automaton, $loop->budget, $reading['left'], [], $runEnd);
            // A breaker past the few tried ends the run all the same.
            $breaker = [] === $breakers ? $this->ending($automaton, $loop->budget, $reading['left'], [], $runEnd) : null;
            $breakers = \is_array($breaker) ? [$breaker] : $breakers;
            if ([] !== $breakers) {
                return [
                    'prefix' => self::characters($automaton, $prefix, $starts),
                    'run' => self::characters($automaton, $word, $starts),
                    'breakers' => $breakers,
                    'exact' => $reading['exact'],
                    'cause' => $reading['pays'][0] ? SearchCostCause::EmptyMatchRetry : SearchCostCause::ShortMatch,
                ];
            }
        }

        return null;
    }

    /**
     * The words of the shortest cycle through each reading item, as
     * classes: one class repeated when it fits every step, else each step's
     * first class, then each step's second, and so on, the first
     * MAX_WORDS_PER_CYCLE of each cycle; then words of up to four characters
     * that mix classes, so that a word boundary holds inside the run: two
     * classes the loops read, characters of different kinds first, and a
     * two-step cycle read twice with two choices; then the rest of each
     * cycle's words. A cycle goes through no repeat that jumps to the end
     * and back into no bounded repeat the model reads as unbounded. Whether
     * the attempts read a word again and again is entersItself()'s to say.
     *
     * Once those are tried, the words an attempt reads from where it starts
     * into each cycle and round it again (leadIn()): "a0[^x]++." reads "a0"
     * into "[^x]++", a run no word of that cycle alone gives where only "a"
     * starts an attempt. Last, the words that alternate the classes a step
     * of a cycle reads where an item tells them apart (alternatingWordsOf()):
     * beside "aa" and "bb", "[ab]+c" reads "ab" again and again, where each
     * attempt on a run of "a" or of "b" alone matches at once. Of each kind,
     * MAX_WORDS words at most are tried: where there are more cycles or
     * words than are tried, $capped says so, as a witness may lie past them.
     * Of the words that alternate classes it says nothing: a run may
     * alternate them over any number of rounds, which no count of words
     * holds, and one that needs more than two rounds is not tried. Those
     * runs, and the words past the ones tried, are read over what is alive
     * at each character: the attempts of the search of preg_match()
     * (liveWitness()), those of the loop of every match (loopWitness()).
     *
     * @param array<int, true>     $jumps
     * @param array<int, int>|null $starts the character of each class an attempt starts at; null when one
     *                                     starts anywhere
     *
     * @param-out bool $capped
     *
     * @throws ModelLimitException
     *
     * @return \Generator<int, non-empty-list<int>>
     */
    private function runWords(ItemAutomaton $automaton, Budget $budget, array $jumps, ?array $starts, bool &$capped): \Generator
    {
        // The ways a run may go, read once; a cycle stays in the strongly
        // connected component of its items.
        $graph = [];
        for ($item = 0; $item < $automaton->count(); $item++) {
            if (!$automaton->isFinal($item) && !isset($jumps[$automaton->offsetOf($item)])) {
                $budget->step();
                $graph[$item] = array_values(array_filter(self::exactSuccessors($automaton, $item, $jumps), static fn (int $next): bool => !$automaton->isFinal($next)));
            }
        }

        $components = StronglyConnectedComponents::of($graph, $budget)->componentOf;
        $sizes = array_count_values($components);
        // Mixing classes matters only where an attempt's start depends on
        // the character before it: the classes any item on a cycle reads.
        $kinds = null !== $automaton->pnfa->wordSet || $automaton->pnfa->hasLineStart;
        $words = [];
        $later = [];
        $mixed = [];
        $looped = [];
        $cycles = [];
        foreach ($graph as $item => $successors) {
            if (1 === $sizes[$components[$item]] && !\in_array($item, $successors, true)) {
                continue;
            }

            foreach ($kinds ? self::choices($automaton, [$automaton->masks[$item]]) : [] as $classes) {
                $looped += array_fill_keys($classes, true);
            }

            if (\count($words) >= self::MAX_WORDS) {
                $capped = true;

                continue;
            }

            $cycle = $this->cycle($budget, $item, $graph, $components);
            if (null === $cycle) {
                continue;
            }

            // A cycle is found from each of its items: it is led into once,
            // from its least item round.
            $least = array_keys($cycle, min($cycle), true)[0];
            $cycles[implode(',', [...\array_slice($cycle, $least), ...\array_slice($cycle, 0, $least)])] ??= $cycle;
            $labels = array_map(static fn (int $at): string => $automaton->masks[$at], $cycle);
            // A cycle's first words are tried before the words of the cycles
            // after it, the rest after the words that mix classes, with a
            // budget of their own.
            foreach (self::wordsOf($automaton, $labels, $capped) as $rank => $word) {
                if ($rank < self::MAX_WORDS_PER_CYCLE) {
                    $words[implode(',', $word)] ??= $word;
                } else {
                    $later[implode(',', $word)] ??= $word;
                }
            }

            foreach (self::mixedWordsOf($automaton, $labels) as $word) {
                $mixed[implode(',', $word)] ??= $word;
            }
        }

        $pairs = [];
        foreach (self::pairsOf($automaton, array_keys($looped), $budget) as $word) {
            $pairs[implode(',', $word)] ??= $word;
        }

        $found = [...array_values($words), ...array_values(array_diff_key($pairs + $mixed, $words))];
        $rest = array_values(array_diff_key($later, $words, $pairs, $mixed));
        $capped = $capped || \count($found) > self::MAX_WORDS || \count($rest) > self::MAX_WORDS;
        $tried = [];
        foreach ([...\array_slice($found, 0, self::MAX_WORDS), ...\array_slice($rest, 0, self::MAX_WORDS)] as $word) {
            $tried[implode(',', $word)] = true;

            yield $word;
        }

        $sources = [];
        foreach ($automaton->initials as $initial) {
            $sources += array_fill_keys(array_filter($initial['items'], static fn (int $start): bool => isset($graph[$start])), true);
        }

        $first = null;
        if (null !== $starts) {
            $bytes = array_fill(0, max(1, (int) ceil($automaton->classCount() / 8)), 0);
            foreach ($starts as $class => $_) {
                $bytes[$class >> 3] |= 1 << ($class & 7);
            }

            $first = implode('', array_map(\chr(...), $bytes));
        }

        foreach ($cycles as $cycle) {
            $labels = self::leadIn($automaton, $budget, $graph, $sources, $cycle, $first);
            $leading = null === $labels ? [] : self::wordsOf($automaton, $labels, $capped);
            $capped = $capped || \count($leading) > self::MAX_WORDS;
            foreach (\array_slice($leading, 0, self::MAX_WORDS) as $word) {
                $key = implode(',', $word);
                if (!isset($tried[$key])) {
                    $tried[$key] = true;

                    yield $word;
                }
            }
        }

        // Last, the words that alternate the classes a step reads where an
        // item tells them apart: beside "aa" and "bb", "[ab]+c" reads "ab"
        // again and again, where each attempt on "a" or on "b" alone
        // matches at once.
        $alternating = [];
        foreach ($cycles as $cycle) {
            $labels = array_map(static fn (int $at): string => $automaton->masks[$at], $cycle);
            foreach (self::alternatingWordsOf($automaton, $budget, $labels, $starts) as $word) {
                if (self::MAX_WORDS === \count($alternating)) {
                    break 2;
                }

                $key = implode(',', $word);
                if (!isset($tried[$key])) {
                    $alternating[$key] ??= $word;
                }
            }
        }

        foreach ($alternating as $word) {
            yield $word;
        }
    }

    /**
     * The words of a cycle that alternate the classes a step reads, where an
     * item an attempt may reach on a run of the cycle's classes tells them
     * apart (kindsOf()): each step's first kind, its second, and so on, in
     * one round; then two rounds of two of those ranks, the first two either
     * way round, then each rank after them with each one before it. None
     * where every step reads one kind, and none of one class repeated, which
     * alternates nothing: wordsOf() gives those, within its own budget.
     *
     * @param non-empty-list<string> $labels
     * @param array<int, int>|null   $starts the character of each class an attempt starts at; null when one
     *                                       starts anywhere
     *
     * @throws ModelLimitException
     *
     * @return \Generator<int, non-empty-list<int>>
     */
    private static function alternatingWordsOf(ItemAutomaton $automaton, Budget $budget, array $labels, ?array $starts): \Generator
    {
        $kinds = self::kindsOf($automaton, $budget, $labels, $starts);
        if (null === $kinds) {
            return;
        }

        $ranked = [];
        $ranks = max(array_map(\count(...), $kinds));
        for ($rank = 0; $rank < $ranks; $rank++) {
            $ranked[] = array_map(static fn (array $step): int => $step[min($rank, \count($step) - 1)], $kinds);
        }

        foreach ($ranked as $word) {
            if (\count(array_unique($word)) > 1) {
                yield $word;
            }
        }

        for ($last = 1; $last < $ranks; $last++) {
            for ($rank = 0; $rank < $last; $rank++) {
                yield [...$ranked[$rank], ...$ranked[$last]];
                yield [...$ranked[$last], ...$ranked[$rank]];
            }
        }
    }

    /**
     * The classes each step of a cycle reads, one of each kind. Two classes
     * are of a kind when each item an attempt may reach on a run of the
     * cycle's classes, from wherever an attempt starts, reads both or
     * neither, each success among those items holds before both or neither,
     * and both leave an attempt after them in the same context, start an
     * attempt alike and are the same vertical space or none: a run reads
     * alike whichever class of a kind it holds. Null when every step reads
     * one kind: each word of the cycle then reads as its first, which
     * wordsOf() gives.
     *
     * @param non-empty-list<string> $labels
     * @param array<int, int>|null   $starts the character of each class an attempt starts at; null when one
     *                                       starts anywhere
     *
     * @throws ModelLimitException
     *
     * @return non-empty-list<non-empty-list<int>>|null
     */
    private static function kindsOf(ItemAutomaton $automaton, Budget $budget, array $labels, ?array $starts): ?array
    {
        $choices = self::choices($automaton, $labels);
        if ([] === $choices || 1 === max(array_map(\count(...), $choices))) {
            return null;
        }

        $classes = [];
        foreach ($choices as $step) {
            $classes += array_fill_keys($step, true);
        }

        // The items reached from where any attempt starts, on the cycle's
        // classes alone.
        $queue = [];
        foreach ($automaton->initials as $initial) {
            array_push($queue, ...$initial['items']);
        }

        foreach (self::CONTEXTS as $context) {
            array_push($queue, ...$automaton->laterStart($context));
        }

        $reached = [];
        while ([] !== $queue) {
            $item = array_pop($queue);
            if (isset($reached[$item])) {
                continue;
            }

            $budget->step();
            $reached[$item] = true;
            if ($automaton->isFinal($item)) {
                continue;
            }

            foreach ($classes as $class => $_) {
                if ($automaton->reads($item, $class)) {
                    array_push($queue, ...$automaton->successors[$item]);

                    break;
                }
            }
        }

        $kindOf = [];
        foreach ($classes as $class => $_) {
            $budget->step(1 + \count($reached));
            $character = $automaton->representatives[$class];
            $kind = self::contextOf($automaton, $character).(isset($starts[$class]) ? 's' : '-');
            foreach (self::VERTICAL_SPACES as [$from, $to]) {
                $kind .= $character >= $from && $character <= $to ? 'v'.$character : '';
            }

            foreach ($reached as $item => $_) {
                $kind .= ($automaton->isFinal($item) ? $automaton->accepts($item, $class) : $automaton->reads($item, $class)) ? '1' : '0';
            }

            $kindOf[$class] = $kind;
        }

        $kinds = [];
        $several = false;
        foreach ($choices as $step) {
            $first = [];
            foreach ($step as $class) {
                $first[$kindOf[$class]] ??= $class;
            }

            $several = $several || \count($first) > 1;
            $kinds[] = array_values($first);
        }

        return $several ? $kinds : null;
    }

    /**
     * The labels of the shortest way an attempt reads from where it starts
     * into the cycle, beside the cycle: each step of the way reads a class
     * the step of the cycle beside it reads too, the first one a class an
     * attempt starts at, and the way ends on the item of the cycle the next
     * step of the cycle stands at. Then on round the cycle to a whole number
     * of rounds. On a run of that word, an attempt started at each word
     * reads its way into the cycle, which reads the word again and again:
     * "a0[^x]++." reads "a0" into "[^x]++", which reads "a0" again. An
     * attempt that starts on the cycle, beside its own step, reads the
     * cycle's words, tried already.
     *
     * @param array<int, list<int>> $graph   the ways a run may go, by reading item
     * @param array<int, true>      $sources the items attempts start with
     * @param non-empty-list<int>   $cycle   the items of the cycle, in order
     * @param string|null           $first   the classes an attempt starts at, as a mask; null for any
     *
     * @throws ModelLimitException
     *
     * @return non-empty-list<string>|null
     */
    private static function leadIn(ItemAutomaton $automaton, Budget $budget, array $graph, array $sources, array $cycle, ?string $first): ?array
    {
        $length = \count($cycle);
        // A state is an item of the way and the step of the cycle beside it.
        $parents = [];
        foreach ($sources as $source => $_) {
            for ($step = 0; $step < $length; $step++) {
                if ($source !== $cycle[$step]) {
                    $parents[$source * $length + $step] = -1;
                }
            }
        }

        $queue = array_keys($parents);
        for ($head = 0; $head < \count($queue); $head++) {
            $budget->step();
            $state = $queue[$head];
            $item = intdiv($state, $length);
            $label = $automaton->masks[$item] & $automaton->masks[$cycle[$state % $length]];
            if (ItemAutomaton::isEmpty(-1 === $parents[$state] && null !== $first ? $label & $first : $label)) {
                continue;
            }

            $next = ($state % $length + 1) % $length;
            foreach ($graph[$item] as $successor) {
                if ($successor === $cycle[$next]) {
                    $labels = [];
                    for ($at = $state; -1 !== $at; $at = $parents[$at]) {
                        $labels[] = $automaton->masks[intdiv($at, $length)] & $automaton->masks[$cycle[$at % $length]];
                    }

                    $labels = array_reverse($labels);
                    $labels[0] = null === $first ? $labels[0] : $labels[0] & $first;
                    for ($step = $next; 0 !== \count($labels) % $length; $step = ($step + 1) % $length) {
                        $labels[] = $automaton->masks[$cycle[$step]];
                    }

                    return $labels;
                }

                if (!isset($parents[$successor * $length + $next])) {
                    $parents[$successor * $length + $next] = $state;
                    $queue[] = $successor * $length + $next;
                }
            }
        }

        return null;
    }

    /**
     * Two-character words of two different classes: a word character then
     * another kind first, then two kinds, then the rest.
     *
     * @param list<int> $classes
     *
     * @throws ModelLimitException
     *
     * @return list<non-empty-list<int>>
     */
    private static function pairsOf(ItemAutomaton $automaton, array $classes, Budget $budget): array
    {
        sort($classes);
        $contexts = [];
        foreach ($classes as $class) {
            $budget->step();
            $contexts[$class] = self::contextOf($automaton, $automaton->representatives[$class]);
        }

        // Each context shares its ordered second choices. Build these linear
        // lists once, rather than storing the Cartesian product of classes.
        $seconds = [];
        foreach (array_unique($contexts) as $context) {
            foreach ($contexts as $class => $other) {
                $budget->step();
                $rank = match (true) {
                    ItemAutomaton::CONTEXT_WORD === $context && $context !== $other => 0,
                    $context !== $other => 1,
                    default => 2,
                };
                $seconds[$rank][$context][] = $class;
            }
        }

        $pairs = [];
        for ($rank = 0; $rank < 3; $rank++) {
            foreach ($contexts as $first => $context) {
                $budget->step();
                foreach ($seconds[$rank][$context] ?? [] as $second) {
                    $budget->step();
                    if ($first === $second) {
                        continue;
                    }

                    $pairs[] = [$first, $second];
                    if (\count($pairs) >= self::MAX_MIXED_WORDS) {
                        return $pairs;
                    }
                }
            }
        }

        return $pairs;
    }

    /**
     * The items of the shortest cycle from the item back to itself, the
     * item first, inside its component.
     *
     * @param array<int, list<int>> $graph
     * @param array<int, int>       $components
     *
     * @throws ModelLimitException
     *
     * @return non-empty-list<int>|null
     */
    private function cycle(Budget $budget, int $item, array $graph, array $components): ?array
    {
        $parents = [$item => $item];
        $queue = [$item];
        for ($head = 0; $head < \count($queue); $head++) {
            $budget->step();
            $current = $queue[$head];
            foreach ($graph[$current] as $next) {
                if ($components[$next] !== $components[$item]) {
                    continue;
                }

                if ($next === $item) {
                    $path = [];
                    for ($at = $current; $at !== $item; $at = $parents[$at]) {
                        $path[] = $at;
                    }

                    return [$item, ...array_reverse($path)];
                }

                if (!isset($parents[$next])) {
                    $parents[$next] = $current;
                    $queue[] = $next;
                }
            }
        }

        return null;
    }

    /**
     * The successors of a reading item a run may go on to: not back into a
     * bounded repeat read as unbounded, not into a repeat that jumps to the
     * end.
     *
     * @param array<int, true> $jumps
     *
     * @return list<int>
     */
    private static function exactSuccessors(ItemAutomaton $automaton, int $item, array $jumps): array
    {
        $successors = [];
        foreach ($automaton->successors[$item] as $index => $next) {
            if (0 !== ($automaton->edges[$item][$index] & ItemAutomaton::EDGE_ABSTRACTED)
                || (!$automaton->isFinal($next) && isset($jumps[$automaton->offsetOf($next)]))) {
                continue;
            }

            $successors[] = $next;
        }

        return $successors;
    }

    /**
     * The words of a cycle, in the order they are tried, as many as may be
     * tried of one cycle at most: where it gives more, $capped says so.
     *
     * @param non-empty-list<string> $labels
     *
     * @param-out bool $capped
     *
     * @return list<non-empty-list<int>>
     */
    private static function wordsOf(ItemAutomaton $automaton, array $labels, bool &$capped): array
    {
        $most = self::MAX_WORDS_PER_CYCLE + self::MAX_WORDS;
        $common = $labels[0];
        foreach ($labels as $label) {
            $common &= $label;
        }

        $words = [];
        if (!ItemAutomaton::isEmpty($common)) {
            for ($class = 0; $class < $automaton->classCount(); $class++) {
                if (!ItemAutomaton::has($common, $class)) {
                    continue;
                }

                if (\count($words) === $most) {
                    $capped = true;

                    break;
                }

                $words[] = array_fill(0, \count($labels), $class);
            }

            return $words;
        }

        $choices = self::choices($automaton, $labels);
        for ($rank = 0; \count($words) < $most; $rank++) {
            $word = [];
            $fresh = false;
            foreach ($choices as $classes) {
                $word[] = $classes[min($rank, \count($classes) - 1)];
                $fresh = $fresh || $rank < \count($classes);
            }

            if (!$fresh || [] === $word) {
                break;
            }

            $words[] = $word;
        }

        // A step that reads more classes than the words given leaves some
        // of them untried.
        foreach ($choices as $classes) {
            $capped = $capped || \count($classes) > $most;
        }

        return $words;
    }

    /**
     * Words of a two-step cycle read twice, four characters, whose two
     * halves differ.
     *
     * @param non-empty-list<string> $labels
     *
     * @return list<non-empty-list<int>>
     */
    private static function mixedWordsOf(ItemAutomaton $automaton, array $labels): array
    {
        if (2 !== \count($labels)) {
            return [];
        }

        $choices = self::choices($automaton, $labels);
        if (2 !== \count($choices)) {
            return [];
        }

        $halves = [];
        foreach ($choices[0] as $first) {
            foreach ($choices[1] as $second) {
                $halves[] = [$first, $second];
            }
        }

        $halves = \array_slice($halves, 0, self::MAX_MIXED_WORDS);
        $words = [];
        foreach ($halves as $first) {
            foreach ($halves as $second) {
                if ($first !== $second && \count($words) < self::MAX_MIXED_WORDS) {
                    $words[] = [...$first, ...$second];
                }
            }
        }

        return $words;
    }

    /**
     * The classes each label reads, in order.
     *
     * @param non-empty-list<string> $labels
     *
     * @return list<non-empty-list<int>>
     */
    private static function choices(ItemAutomaton $automaton, array $labels): array
    {
        $choices = [];
        foreach ($labels as $label) {
            $classes = [];
            for ($class = 0; $class < $automaton->classCount(); $class++) {
                if (ItemAutomaton::has($label, $class)) {
                    $classes[] = $class;
                }
            }

            if ([] !== $classes) {
                $choices[] = $classes;
            }
        }

        return $choices;
    }

    /**
     * Whether an attempt started with the items reads the run word again
     * and again without ever failing nor succeeding: it reads to the end of
     * any run. It reads along the ways a run may take: not back into a
     * bounded repeat read as unbounded, not through a repeat that jumps to
     * the end.
     *
     * @param array<int, true>    $current the attempt's items at its start
     * @param non-empty-list<int> $word
     * @param array<int, true>    $jumps
     *
     * @throws ModelLimitException
     */
    private function entersItself(ItemAutomaton $automaton, Budget $budget, array $current, array $word, array $jumps): bool
    {
        // The sets are finite: they repeat, or the budget stops the search.
        $seen = [];
        while (true) {
            $key = implode(',', array_keys($current));
            if (isset($seen[$key])) {
                return true;
            }

            $seen[$key] = true;
            $budget->step(1 + \count($current));
            foreach ($word as $class) {
                $current = self::stepExactly($automaton, $current, $class, $jumps);
                if (null === $current || [] === $current) {
                    return false;
                }
            }
        }
    }

    /**
     * The items after the set reads the class along the ways a run may
     * take, or null when one of its final items succeeds before it.
     *
     * @param array<int, true> $items
     * @param array<int, true> $jumps
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>|null
     */
    private static function stepExactly(ItemAutomaton $automaton, array $items, int $class, array $jumps): ?array
    {
        $next = [];
        foreach ($items as $item => $_) {
            if ($automaton->isFinal($item)) {
                if ($automaton->accepts($item, $class)) {
                    return null;
                }

                continue;
            }

            if ($automaton->reads($item, $class)) {
                foreach (self::exactSuccessors($automaton, $item, $jumps) as $successor) {
                    $next[$successor] = true;
                }
            }
        }

        ksort($next);

        return $next;
    }

    /**
     * The items of every attempt of the search at the end of the run, an
     * attempt started at each character of the prefix and of the run, the
     * one started at its end aside, whatever the run's length (one word at
     * least); null when one of them succeeds before the run ends.
     *
     * @param list<int>           $prefix  classes
     * @param non-empty-list<int> $word
     * @param int                 $refused the attempts that refuse an empty match
     * @param list<int>|null      $lead    as witness() takes it
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>|null
     */
    private function runEnd(ItemAutomaton $automaton, array $prefix, array $word, int $refused, ?array $lead = null): ?array
    {
        $later = [];
        foreach ($word as $index => $class) {
            $later[$index + 1 === \count($word) ? 0 : $index + 1] = self::later($automaton, $automaton->representatives[$class], $refused);
        }

        $current = self::attempt($automaton, $lead ?? $automaton->initials[0]['items'], $refused, self::EMPTY_REFUSED_AT_START);
        foreach ($prefix as $class) {
            $current = $automaton->stepSet($current, $class);
            if (null === $current) {
                return null;
            }

            $current += self::later($automaton, $automaton->representatives[$class], $refused);
        }

        $seen = [];
        $inside = [];
        while (true) {
            foreach ($word as $index => $class) {
                if ($index > 0) {
                    $current += $later[$index];
                }

                $current = $automaton->stepSet($current, $class);
                if (null === $current) {
                    return null;
                }
            }

            // The run ends here at this length: the attempt it starts there
            // is not yet one of those it started.
            $inside += $current;
            $current += $later[0];
            ksort($current);
            $key = implode(',', array_keys($current));
            if (isset($seen[$key])) {
                ksort($inside);

                return $inside;
            }

            $seen[$key] = true;
        }
    }

    /**
     * The breakers, shortest first: characters after which every attempt of
     * the run has failed, then the code unit PCRE2 requires when the run
     * does not hold it, and one more character when an attempt of the run
     * would match that code unit at the end. An attempt the breaker starts
     * may match it, as the second alternative of "/a+b|b$/" matches the "b"
     * of "!b", or the empty string at the subject's end, as "$" does: the
     * search tries those attempts after every attempt of the run. When "$"
     * or "\Z" may hold before a final newline, a witness ending with a
     * newline gets one more character: the model reads such a newline into
     * the anchor, where a pattern item may read it instead.
     *
     * @param array<int, true> $inside  the items of the attempts the run started, at its end
     * @param list<int>        $missing characters
     * @param int|null         $runEnd  the run's last character, when the witness must not end with a newline
     *
     * @throws ModelLimitException
     *
     * @return list<list<int>>
     */
    private function breakers(ItemAutomaton $automaton, Budget $budget, array $inside, array $missing, ?int $runEnd): array
    {
        $found = [];
        // The code unit with a character after it only when it fails last.
        foreach ([] === $missing ? [false] : [false, true] as $trailing) {
            $queue = [[$inside, []]];
            $seen = [implode(',', array_keys($inside)) => true];
            for ($head = 0; $head < \count($queue) && $head < self::MAX_BREAKER_NODES && \count($found) < self::MAX_BREAKERS; $head++) {
                $budget->step();
                [$current, $path] = $queue[$head];
                $this->collect($automaton, $inside, $path, $missing, $runEnd, $trailing, $found);
                if (\count($path) >= self::MAX_BREAKER_LENGTH) {
                    continue;
                }

                for ($class = 0; $class < $automaton->classCount() && \count($found) < self::MAX_BREAKERS; $class++) {
                    $next = $automaton->stepSet($current, $class);
                    if (null === $next) {
                        continue;
                    }

                    if ([] === $next) {
                        $this->collect($automaton, $inside, [...$path, $class], $missing, $runEnd, $trailing, $found);

                        continue;
                    }

                    $key = implode(',', array_keys($next));
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $queue[] = [$next, [...$path, $class]];
                    }
                }
            }

            if ([] !== $found) {
                break;
            }
        }

        return $found;
    }

    /**
     * Keeps the breaker the path and the missing code unit write when the
     * model rejects it; trailing, the first of a few with one more
     * character the model rejects.
     *
     * @param array<int, true> $inside   the items of the attempts the run started, at its end
     * @param list<int>        $path     classes
     * @param list<int>        $missing  characters
     * @param bool             $trailing whether a character comes after the missing code unit
     * @param list<list<int>>  $found
     *
     * @param-out list<list<int>> $found
     *
     * @throws ModelLimitException
     */
    private function collect(ItemAutomaton $automaton, array $inside, array $path, array $missing, ?int $runEnd, bool $trailing, array &$found): void
    {
        $breaker = [...array_map(static fn (int $class): int => $automaton->representatives[$class], $path), ...$missing];
        $newline = null !== $runEnd && 0x0A === ([] === $breaker ? $runEnd : $breaker[\count($breaker) - 1]);
        $candidates = $newline || $trailing ? [] : [$breaker];
        foreach ($newline || $trailing ? $automaton->representatives : [] as $character) {
            if ((null === $runEnd || 0x0A !== $character) && (!$trailing || \count($candidates) < self::MAX_BREAKERS)) {
                $candidates[] = [...$breaker, $character];
            }
        }

        foreach ($candidates as $candidate) {
            if (\in_array($candidate, $found, true)) {
                return;
            }

            if ($this->rejects($automaton, $inside, $candidate)) {
                $found[] = $candidate;

                return;
            }
        }
    }

    /**
     * Whether every attempt of the run fails on the breaker. The attempts
     * the breaker starts, and the one at the subject's end, are tried after
     * them, once each has read to the end of the run: they may succeed.
     *
     * @param array<int, true> $inside  the items of the attempts the run started, at its end
     * @param list<int>        $breaker characters
     *
     * @throws ModelLimitException
     */
    private function rejects(ItemAutomaton $automaton, array $inside, array $breaker): bool
    {
        $current = $inside;
        foreach ($breaker as $character) {
            $current = $automaton->stepSet($current, $automaton->classOf($character));
            if (null === $current) {
                return false;
            }
        }

        return !$automaton->acceptsAtEnd($current);
    }

    /**
     * The context the character leaves for an attempt started after it.
     */
    private static function contextOf(ItemAutomaton $automaton, int $character): int
    {
        $pnfa = $automaton->pnfa;

        return match (true) {
            null !== $pnfa->wordSet && $pnfa->wordSet->contains($character) => ItemAutomaton::CONTEXT_WORD,
            $pnfa->hasLineStart && 0x0A === $character => ItemAutomaton::CONTEXT_NEWLINE,
            default => ItemAutomaton::CONTEXT_OTHER,
        };
    }

    /**
     * The items of an attempt started after the character, as a set: a
     * later attempt of the search, or the start of a call of its own in the
     * loop of every match.
     *
     * @param int $refused the attempts that refuse an empty match, and whether each starts a call
     *
     * @throws ModelLimitException
     *
     * @return array<int, true>
     */
    private static function later(ItemAutomaton $automaton, int $character, int $refused): array
    {
        $context = self::contextOf($automaton, $character);
        $items = 0 === ($refused & self::EVERY_CALL) ? $automaton->laterStart($context) : $automaton->searchStart($context);

        return self::attempt($automaton, $items, $refused, self::EMPTY_REFUSED_LATER);
    }

    /**
     * Whether an attempt started inside the run, after the run character
     * before it, may succeed on the empty string before the run character
     * after it, as a call of the loop of every match starts it: an empty
     * match at the subject's end alone does not stop preg_match() before
     * the run.
     *
     * @param list<int> $run characters
     */
    private static function matchesEmptyInside(ItemAutomaton $automaton, array $run): bool
    {
        foreach ($run as $index => $character) {
            $before = $run[(0 === $index ? \count($run) : $index) - 1];
            if (self::matchesEmptyBefore($automaton, $automaton->searchStart(self::contextOf($automaton, $before)), $character)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an attempt started with the items may succeed on the empty
     * string before the character.
     *
     * @param list<int> $items
     */
    private static function matchesEmptyBefore(ItemAutomaton $automaton, array $items, int $character): bool
    {
        $class = $automaton->classOf($character);
        foreach ($items as $item) {
            if ($automaton->isFinal($item) && $automaton->accepts($item, $class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The items an attempt starts with, as a set; without the final ones
     * when the attempt is among those that refuse an empty match: they
     * succeed before it reads anything.
     *
     * @param list<int> $items
     * @param int       $refused the attempts that refuse an empty match
     * @param int       $which   the attempt: at the search start, or a later one
     *
     * @return array<int, true>
     */
    private static function attempt(ItemAutomaton $automaton, array $items, int $refused, int $which): array
    {
        $set = self::set($items);
        if (0 === ($refused & $which)) {
            return $set;
        }

        foreach ($set as $item => $_) {
            if ($automaton->isFinal($item)) {
                unset($set[$item]);
            }
        }

        return $set;
    }

    /**
     * @param list<int> $items
     *
     * @return array<int, true>
     */
    private static function set(array $items): array
    {
        $set = array_fill_keys($items, true);
        ksort($set);

        return $set;
    }
}
