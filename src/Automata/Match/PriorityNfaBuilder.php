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

namespace PHPRegex\Automata\Match;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\LocaleBoundClasses;
use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Parser\Analysis\GroupIndex;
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
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\Hir\LookKind;
use PHPRegex\Parser\Hir\OpaqueHir;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SubroutineNode;

/**
 * Builds the priority NFA of a pattern, for the fragment where trying the
 * paths in priority order, all at once, picks the match PCRE's backtracking
 * picks: no backreference, no atomic group in a lookbehind, no loop over a
 * body that can match empty.
 *
 * An atomic group takes the first way its body matches: each choice in it
 * leads to the first of its paths from which the group ends, asked as a
 * lookahead is. A possessive quantifier that gives nothing back is built as
 * the greedy one, and another as the atomic group around its repeat.
 *
 * The body of a lookaround is built apart, between a state that leads to
 * what follows the lookaround and a state that ends the body, and an end
 * anchor is a negative lookahead. An automaton whose lookaround captures a
 * group is compared as built and never run. A possessive quantifier is
 * checked against what a lookaround beside it may read.
 *
 * A call of a group runs the body of the group where the call stands: from
 * PCRE2 10.30 the engine backtracks into it, the groups inside it are given
 * back the values they held before it, and the body keeps the options it
 * was written under, as its form already does. A group a DEFINE holds runs
 * nowhere else, yet takes its number and its name.
 *
 * Read through calls, a call that runs its own group again, "(?R)" for the
 * whole pattern, leads back to where that copy of the group starts, and the
 * end of the copy to where each such call returns as well as to what follows
 * the copy: the stack of calls forgotten, the automaton holds every path the
 * engine may take however deep the calls run, and more. Its possessive
 * quantifiers are checked against all it may read after them; it is never
 * run for a match.
 *
 * @internal
 */
final class PriorityNfaBuilder
{
    public const BACKREFERENCE_MESSAGE = 'Backreferences, subroutines, conditionals, callouts and control verbs carry match state the match solver cannot read.';

    public const CALL_MESSAGE = 'A call that may run its own group again, that returns groups, or whose group the match solver does not read is not one it runs where it stands.';

    public const LOOKAROUND_CAPTURE_MESSAGE = 'Lookarounds that capture a group write text the match does not read, which the match solver does not follow: it compares two patterns that hold one only where it builds the same automaton for both.';

    public const ATOMIC_MESSAGE = 'Atomic groups and possessive quantifiers, and "\R", which keeps the "\n" of a "\r\n", cut the paths PCRE would try, which the match solver does not read in a lookbehind, nor in a pattern that calls itself.';

    public const NULLABLE_LOOP_MESSAGE = 'A repeated body that can match empty is stopped by PCRE after an empty iteration, which the match solver does not read.';

    public const ASSERTION_MESSAGE = '"\G" holds where the search starts and "\K" moves where the match does, which the match solver does not read.';

    public const UNKNOWN_WORD_MESSAGE = 'The characters "\w" takes for this target are not known, which the match solver needs to read a word boundary.';

    public const ZERO_REPEAT_ASSERTION_MESSAGE = 'An anchor, an assertion or a lookaround in a group repeated no time still moves where PCRE2 tries a match, which the match solver does not read.';

    public const ZERO_REPEAT_ALTERNATIVE_MESSAGE = 'A dot repeated from zero without bound in an alternative after the first of a group repeated no time still moves where PCRE2 tries a match, "/(?:x|.*){0}a/" finding nothing in "ba", which the match solver does not read.';

    public const SKIPPED_GROUP_MESSAGE = 'PCRE2 makes a character repeated before a possessive or atomic group that may match nothing possessive, as if the group could not be skipped, which the match solver does not read.';

    public const POSSESSIVE_ONCE_MESSAGE = 'Before PCRE2 10.34 a possessive "{1}+" on a group is ignored, as "{1}" is, and the group gives back what it matched, which the match solver does not read.';

    public const POSSESSIVE_CAPTURE_MESSAGE = 'Before PCRE2 10.44 the JIT may leave a group of a possessive repeat set from an earlier start of the match, which the match solver does not read.';

    public const LAST_BYTE_MESSAGE = 'Without "u", PCRE2 makes a repeat of the byte 0xFF possessive before "\w", and one of "\w" before that byte, as if 0xFF were no word character, which the tables of a locale may make it: the match solver does not read that, and the target names no locale whose tables leave 0xFF out of "\w".';

    public const NON_SPACE_MESSAGE = 'PCRE2 makes a repeat of "\h" or "\v" possessive before "\S", and one of "\S" before "\h", "\v" or "\R", as if they shared no character, yet "\S" takes 0x85 and 0xA0 where the character tables leave them out of "\s", as those of C do, and under UTF, without UCP or under "(?aS)", the characters of "\h" and "\v" past 0xFF, which the match solver does not read.';

    public const PROPERTY_MESSAGE = 'PCRE2 makes a repeat of a Unicode property possessive before another one, "\w", "\s" and "\D" being properties under "u", where it looks the two up in a table that holds some apart though they share a character: "\w" and "\p{Pc}", a mark or a connector, "\s" and "\p{Cf}", two scripts, two refused properties before PCRE2 10.50. The match solver does not read that; a class around one of them, "[\p{Pc}]", has PCRE2 read the repeat as written.';

    public const LOCALE_TABLES_MESSAGE = 'Without "u", PHP hands PCRE2 the character tables of the locale a program sets: a possessive quantifier proven on a byte past ASCII against a class, or an atomic group in a pattern that reads both, holds under the tables of C alone, and the target names no other locale.';

    public const ASSERTED_FIRST_CHARACTER_MESSAGE = 'PCRE2 looks for the character a lookahead opening the pattern asserts, then for the one the pattern requires past it, and misses a match where the two are one character: the same before PCRE2 10.45, "/(?=a)b?a/" finding nothing in "a", or one in the other case, "/(?=a)b?A/i" nothing in "a"; it takes the case of the first alternative of the lookahead that starts with the character, "/(?=A|[Aa])/" finding nothing in "a"; it takes the character from the second alternative of a group repeated no time the lookahead opens on, "/(?=(?:x|y){0})a?/" finding nothing in "a"; and before 10.34 it takes the first byte of a letter past ASCII read in either case as it is written, "/(?=ÿ)./iu" finding nothing in "Ÿ", which the match solver does not read.';

    public const BEHIND_A_LOOKBEHIND_MESSAGE = 'Under "u", without the JIT, a search from an offset looks back no further than the longest lookbehind is long: one that reads before where it starts, through another or a word boundary, is told that the subject starts there, "/(?<=\Ba)c/u" finding nothing in "bac" from the "c" on, which the match solver does not read.';

    /**
     * The copy of the whole pattern, beside the groups keyed by object id.
     */
    private const WHOLE = -1;

    private const NEWLINE = 0x0A;

    private PriorityNfa $nfa;

    /**
     * The possessive quantifiers read as greedy ones, and the repeats PCRE2
     * may make possessive, each with the first characters of its body, the
     * class or the literal that reads them, the state that follows it and
     * the refusal it meets where it may give back, checked once the whole
     * automaton is built.
     *
     * @var list<array{first: CharSet, class: Hir, next: int, position: int, message: string, commits: bool}>
     */
    private array $possessives = [];

    /**
     * The possessive quantifiers that may give back, by the offset each
     * starts at: built as the atomic groups they are.
     *
     * @var array<int, true>
     */
    private array $givingBack = [];

    /**
     * The state that ends the innermost atomic group being built. Null
     * outside of one, and in a lookaround inside one: whether its body
     * matches is asked of every way there.
     */
    private ?int $groupEnd = null;

    /**
     * Where the first atomic group or possessive quantifier built as one
     * starts, "\R" left out, as no table decides what it keeps.
     */
    private ?int $firstAtomicAt = null;

    /**
     * Whether a lookbehind is being built, or something inside one.
     */
    private bool $behind = false;

    /**
     * Whether the pattern holds a class or a word boundary the tables of an
     * unknown locale decide, and whether it names or takes a byte past ASCII.
     *
     * @var array{bound: bool, pastAscii: bool}
     */
    private array $tables = ['bound' => false, 'pastAscii' => false];

    /**
     * The repeats of one character PCRE2 may make possessive, by the
     * offset each starts at: those before a group it may skip. Read from
     * the tree once a greedy repeat is built.
     *
     * @var array<int, true>|null
     */
    private ?array $madePossessive = null;

    /**
     * The class each character state reads, by state: without "u" the
     * tables of the locale may decide what it takes past ASCII.
     *
     * @var array<int, ClassHir>
     */
    private array $classes = [];

    /**
     * Where the lookaround being built that writes what its groups capture
     * starts, the outermost; false inside a negative one, which writes
     * nothing, null outside.
     */
    private int|false|null $keptBy = null;

    /**
     * The form being built and the tree it was translated from, which
     * numbers the groups a call runs.
     */
    private Hir $form;

    private NodeInterface $tree;

    /**
     * @var list<Hir> what each DEFINE of the tree holds, which only a call
     *                runs
     */
    private array $defined = [];

    /**
     * The groups of the tree as PCRE numbers them, and the group of the
     * form or of a DEFINE that starts at each offset: read once the build
     * meets a call.
     *
     * @var array{GroupIndex, array<int, CaptureHir>}|null
     */
    private ?array $groups = null;

    /**
     * The groups whose body is being built, by object id: a call of one of
     * them runs it inside itself.
     *
     * @var array<int, true>
     */
    private array $running = [];

    /**
     * How many calls the body being built runs inside: there the groups
     * write nothing.
     */
    private int $calls = 0;

    /**
     * Whether a call that runs its own group again is read through rather
     * than refused.
     */
    private bool $throughCalls = false;

    /**
     * Read through calls, the copies being built, the innermost last: the
     * group each copies, by object id, or the whole pattern, and the state
     * its end leads to. A group stands inside a copy of itself where it
     * calls a group that holds it.
     *
     * @var list<array{int, int}>
     */
    private array $copies = [];

    /**
     * The calls that run a copy again, by the state its end leads to: each
     * leads back to where the copy starts once it is built.
     *
     * @var array<int, list<int>>
     */
    private array $copyCalls = [];

    /**
     * @param bool                    $groupsOfPossessivesCleared whether the PCRE2 judged clears the groups
     *                                                            of a possessive repeat at each start of the
     *                                                            match, as its JIT does from 10.44
     * @param LocaleBoundClasses|null $localeBound                the classes whose characters past ASCII the
     *                                                            tables of an unknown locale decide; null when
     *                                                            the tables read are the ones the pattern
     *                                                            runs under
     * @param bool                    $possessiveOnceIsAtomic     whether the PCRE2 judged keeps what a group
     *                                                            repeated by "{1}+" matched, as it does from
     *                                                            10.34
     */
    public function __construct(
        private readonly int $maxStates,
        private readonly string $pattern,
        private readonly bool $groupsOfPossessivesCleared = true,
        private readonly ?LocaleBoundClasses $localeBound = null,
        private readonly bool $possessiveOnceIsAtomic = true,
    ) {}

    /**
     * @param NodeInterface $tree         the tree the form was translated
     *                                    from, the pattern a RegexNode holds
     * @param list<Hir>     $defined      what each DEFINE of the tree holds,
     *                                    which the form leaves out, read
     *                                    under the options in force where it
     *                                    stands
     * @param bool          $throughCalls whether a call that runs its own
     *                                    group again is read through, for an
     *                                    automaton never run for a match
     *
     * @throws ComplexityException
     */
    public function build(Hir $hir, bool $unicode, NodeInterface $tree, array $defined, bool $throughCalls = false): PriorityNfa
    {
        // A possessive quantifier is read as the greedy one first, which most
        // write the same as: only one that may give back is built as an
        // atomic group, the whole automaton built again.
        $this->givingBack = [];
        do {
            $built = \count($this->givingBack);
            $nfa = $this->assemble($hir, $unicode, $tree, $defined, $throughCalls);
        } while (\count($this->givingBack) > $built);

        return $nfa;
    }

    /**
     * @param list<Hir> $defined
     *
     * @throws ComplexityException
     */
    private function assemble(Hir $hir, bool $unicode, NodeInterface $tree, array $defined, bool $throughCalls): PriorityNfa
    {
        $this->nfa = new PriorityNfa($unicode);
        $this->possessives = [];
        $this->groupEnd = null;
        $this->firstAtomicAt = null;
        $this->behind = false;
        $this->tables = ['bound' => false, 'pastAscii' => false];
        $this->classes = [];
        $this->madePossessive = null;
        $this->keptBy = null;
        $this->form = $hir;
        $this->defined = $defined;
        $this->tree = $tree;
        $this->groups = null;
        $this->throughCalls = $throughCalls;
        $this->copies = [];
        $this->copyCalls = [];
        // A group a DEFINE holds runs only where a call runs it, and writes
        // nothing there, yet takes its number and its name.
        foreach ($this->groupsIn($defined) as $group) {
            $this->countGroup($group);
        }
        $match = $this->add(PriorityNfa::MATCH);
        $end = $throughCalls ? $this->enter(self::WHOLE, $match) : $match;
        $this->nfa->start = $this->state($hir, $end);
        if ($throughCalls) {
            $this->leave($end, $this->nfa->start);
        }
        ksort($this->nfa->names);

        $this->readPossessives();

        // What a group is cut from hangs on every character its body and
        // what follows it read alike: with a class the tables decide and a
        // byte past ASCII in the pattern, on those tables.
        if (null !== $this->firstAtomicAt && $this->tables['bound'] && $this->tables['pastAscii']) {
            throw new ComplexityException(self::LOCALE_TABLES_MESSAGE, $this->firstAtomicAt, $this->pattern);
        }

        return $this->nfa;
    }

    /**
     * The state that matches the node, then goes on to the next one: the
     * automaton is built from its end.
     *
     * @throws ComplexityException
     */
    private function state(Hir $hir, int $next): int
    {
        return match (true) {
            $hir instanceof EmptyHir => $next,
            $hir instanceof LiteralHir => $this->literal($hir->codePoints, $next),
            $hir instanceof ClassHir => $this->classChar($hir, $next),
            $hir instanceof ConcatHir => array_reduce(array_reverse($hir->parts), fn (int $after, Hir $part): int => $this->state($part, $after), $next),
            $hir instanceof AlternationHir => $this->choice(array_map(fn (Hir $branch): int => $this->state($branch, $next), $hir->branches)),
            $hir instanceof RepetitionHir => $this->repetition($hir, $next),
            $hir instanceof CaptureHir => $this->capture($hir, $next),
            $hir instanceof AssertionHir => $this->assertion($hir, $next),
            $hir instanceof LookHir => $this->look($hir, $next),
            $hir instanceof AtomicHir => $this->atomic($hir, fn (int $end): int => $this->state($hir->body, $end), $next),
            $hir instanceof OpaqueHir && $hir->node instanceof SubroutineNode => $this->call($hir->node, $next),
            default => throw new ComplexityException(self::BACKREFERENCE_MESSAGE, $hir->startPosition, $this->pattern),
        };
    }

    /**
     * The body of the group the call runs, built where the call stands.
     *
     * @throws ComplexityException
     */
    private function call(SubroutineNode $call, int $next): int
    {
        $group = $this->calledGroup($call);

        // Read through calls, a call of a copy being built, the innermost,
        // leads back to where it starts, and returns where its end leads.
        $whole = $call->callsWholePattern() && [] === $call->returnedGroups;
        $runs = null !== $group ? spl_object_id($group) : ($whole ? self::WHOLE : null);
        for ($copy = \count($this->copies) - 1; $copy >= 0; $copy--) {
            [$copied, $end] = $this->copies[$copy];
            if ($runs === $copied) {
                $state = $this->choice([]);
                $this->copyCalls[$end][] = $state;
                $this->nfa->targets[$end][] = $next;

                return $state;
            }
        }

        if (null === $group || isset($this->running[spl_object_id($group)])) {
            throw new ComplexityException(self::CALL_MESSAGE, $call->getStartPosition(), $this->pattern);
        }

        $this->calls++;
        $state = $this->capture($group, $next);
        $this->calls--;

        return $state;
    }

    /**
     * The group the call runs, or null for a call of the whole pattern, of
     * a group neither the form nor a DEFINE holds, as a condition holds
     * it, or one that returns groups, which writes them.
     */
    private function calledGroup(SubroutineNode $call): ?CaptureHir
    {
        if ([] !== $call->returnedGroups) {
            return null;
        }

        [$index, $groups] = $this->groups ??= [GroupIndex::of($this->tree), $this->groupsByStart()];
        foreach ($index->groupsCalledBy($call) as $group) {
            if (isset($groups[$group->getStartPosition()])) {
                return $groups[$group->getStartPosition()];
            }
        }

        return null;
    }

    /**
     * Read through calls, the state the end of a copy leads to, the state
     * after it, before it is built: each call that runs the copy again
     * adds the state after the call.
     */
    private function enter(int $group, int $next): int
    {
        $end = $this->choice([$next]);
        $this->copies[] = [$group, $end];

        return $end;
    }

    /**
     * The innermost copy built: each call that ran it again leads back to
     * where it starts.
     */
    private function leave(int $end, int $start): void
    {
        array_pop($this->copies);
        foreach ($this->copyCalls[$end] ?? [] as $call) {
            $this->nfa->targets[$call] = [$start];
        }
    }

    /**
     * The groups of the form and of each DEFINE, by the offset each starts
     * at.
     *
     * @return array<int, CaptureHir>
     */
    private function groupsByStart(): array
    {
        $groups = [];
        foreach ($this->groupsIn([$this->form, ...$this->defined]) as $group) {
            $groups[$group->startPosition] = $group;
        }

        return $groups;
    }

    /**
     * @param list<Hir> $forms
     *
     * @return list<CaptureHir>
     */
    private function groupsIn(array $forms): array
    {
        $groups = [];
        $pending = $forms;
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof CaptureHir) {
                $groups[] = $node;
            }

            array_push($pending, ...$node->children());
        }

        return $groups;
    }

    private function add(int $kind): int
    {
        if (\count($this->nfa->kinds) >= $this->maxStates) {
            throw new ComplexityException(\sprintf('The match solver needs more than %d states for this pattern.', $this->maxStates), 0, $this->pattern, diagnostic: ['phase' => 'match automaton', 'limit' => $this->maxStates]);
        }

        return $this->nfa->add($kind);
    }

    /**
     * @param list<int> $codePoints
     */
    private function literal(array $codePoints, int $next): int
    {
        foreach (array_reverse($codePoints) as $codePoint) {
            $next = $this->char(CharSet::single($codePoint), $next);
            $this->tables['pastAscii'] = $this->tables['pastAscii'] || ($codePoint > 0x7F && $codePoint <= 0xFF);
        }

        return $next;
    }

    private function char(CharSet $set, int $next): int
    {
        $state = $this->add(PriorityNfa::CHAR);
        $this->nfa->sets[$state] = $set;
        $this->nfa->next[$state] = $next;

        return $state;
    }

    private function classChar(ClassHir $class, int $next): int
    {
        $state = $this->char($class->set, $next);
        $this->classes[$state] = $class;
        if (null !== $this->localeBound) {
            $this->tables = [
                'bound' => $this->tables['bound'] || $this->localeBound->binds($class),
                'pastAscii' => $this->tables['pastAscii'] || LocaleBoundClasses::pastAscii($class->set),
            ];
        }

        return $state;
    }

    /**
     * A choice the pattern leaves the engine: which branch, one turn more or
     * none. Inside an atomic group the group makes it once, and takes the
     * first target its end can be reached from.
     *
     * @param list<int> $targets most preferred first
     */
    private function choice(array $targets): int
    {
        if (null === $this->groupEnd) {
            return $this->epsilon($targets);
        }

        $state = $this->epsilon($targets, PriorityNfa::COMMIT);
        $this->nfa->ends[$state] = $this->groupEnd;

        return $state;
    }

    /**
     * A state that reads nothing and leads to each target. The two sides of
     * a word boundary, or the two places a line starts at, are one inside an
     * atomic group too: one of them at most lets a path through, so there is
     * nothing to choose.
     *
     * @param list<int> $targets
     */
    private function epsilon(array $targets, int $kind = PriorityNfa::SPLIT): int
    {
        $state = $this->add($kind);
        $this->nfa->targets[$state] = $targets;

        return $state;
    }

    /**
     * A body the engine never backtracks into once it matched: each choice
     * in it goes the first way that leads to its end.
     *
     * In a lookbehind PCRE2's interpreter and its JIT read one apart (see
     * readFirst()), and through calls the end of a group leads to more
     * places than the engine returns to.
     *
     * @param \Closure(int): int $body the first state of the body, by the state that ends it
     *
     * @throws ComplexityException
     */
    private function atomic(AtomicHir|RepetitionHir $hir, \Closure $body, int $next): int
    {
        if ($this->behind || $this->throughCalls) {
            throw new ComplexityException(self::ATOMIC_MESSAGE, $hir->startPosition, $this->pattern);
        }

        if (!LocaleBoundClasses::isNewlineSequence($hir)) {
            $this->firstAtomicAt ??= $hir->startPosition;
        }

        $outside = $this->groupEnd;
        $this->groupEnd = $this->add(PriorityNfa::COMMIT_END);
        $this->nfa->next[$this->groupEnd] = $next;
        $state = $body($this->groupEnd);
        $this->groupEnd = $outside;

        return $state;
    }

    /**
     * @throws ComplexityException
     */
    private function repetition(RepetitionHir $hir, int $next): int
    {
        // A possessive quantifier writes what the greedy one writes when the
        // greedy one never has to give anything back: its body goes one
        // fixed way, and nothing after it can start where an iteration
        // started. That is checked once what follows it is built.
        if (Greed::Possessive === $hir->greed) {
            // The JIT of PCRE2 10.39 to 10.42 keeps what "(a)*+" captured
            // at an earlier start: "/a(a)*+b/" writes "a" to group 1 on
            // "aacab".
            if (!$this->groupsOfPossessivesCleared && self::captures($hir->body)) {
                throw new ComplexityException(self::POSSESSIVE_CAPTURE_MESSAGE, $hir->startPosition, $this->pattern);
            }

            $first = self::fixedFirst($hir->body);
            if (null === $first || isset($this->givingBack[$hir->startPosition])) {
                if (1 === $hir->min && 1 === $hir->max && !$this->possessiveOnceIsAtomic) {
                    throw new ComplexityException(self::POSSESSIVE_ONCE_MESSAGE, $hir->startPosition, $this->pattern);
                }

                return $this->atomic($hir, fn (int $end): int => $this->repeat($hir, $end), $next);
            }

            $this->possessives[] = ['first' => $first[0], 'class' => $first[1], 'next' => $next, 'position' => $hir->startPosition, 'message' => self::ATOMIC_MESSAGE, 'commits' => !$this->behind && !$this->throughCalls];
        } elseif (Greed::Greedy === $hir->greed && isset(($this->madePossessive ??= AutoPossession::repeatsBeforeSkippableGroups($this->tree))[$hir->startPosition])) {
            // PCRE2 makes a character repeated before a possessive or atomic
            // group that may match nothing possessive, as if the group could
            // not be skipped: "/a+(?:b)?+a/" finds nothing in "aa". The
            // repeat reads as written where its possessive spelling gives
            // nothing back.
            $first = self::fixedFirst($hir->body);
            if (null === $first) {
                throw new ComplexityException(self::SKIPPED_GROUP_MESSAGE, $hir->startPosition, $this->pattern);
            }

            $this->possessives[] = ['first' => $first[0], 'class' => $first[1], 'next' => $next, 'position' => $hir->startPosition, 'message' => self::SKIPPED_GROUP_MESSAGE, 'commits' => false];
        }

        return $this->repeat($hir, $next);
    }

    /**
     * The body repeated, its turns tried in the order the greed says.
     *
     * @throws ComplexityException
     */
    private function repeat(RepetitionHir $hir, int $next): int
    {
        // A call matches what the body of its group matches, which its own
        // form does not say.
        $body = $hir->body instanceof OpaqueHir && $hir->body->node instanceof SubroutineNode ? $this->calledGroup($hir->body->node) ?? $hir->body : $hir->body;
        if ((null === $hir->max || $hir->max > 1) && 0 === $body->properties->minLength) {
            throw new ComplexityException(self::NULLABLE_LOOP_MESSAGE, $hir->startPosition, $this->pattern);
        }

        // Never tried, the body still numbers and names its groups:
        // preg_match_all() writes an empty group 1 for "(a){0}b".
        if (0 === $hir->max) {
            $this->countGroupsIn($hir->body);

            // PCRE2 reads its second alternative as the item the pattern
            // opens with: "/(?:x|.*){0}a/" finds no "a" in "ba" (see
            // ZeroRepeatReading).
            $repeat = ZeroRepeatReading::laterAlternativeDotRepeat($hir->body);
            if (null !== $repeat) {
                throw new ComplexityException(self::ZERO_REPEAT_ALTERNATIVE_MESSAGE, $repeat->startPosition, $this->pattern);
            }

            return $next;
        }

        $greedy = Greed::Lazy !== $hir->greed;
        if (null === $hir->max) {
            // The loop: one more iteration or out, in the order the greed says.
            $loop = $this->choice([]);
            $body = $this->state($hir->body, $loop);
            $this->nfa->targets[$loop] = $greedy ? [$body, $next] : [$next, $body];
            $state = $loop;
        } else {
            // Each optional copy is tried only once the one before matched.
            $state = $next;
            for ($copy = $hir->min; $copy < $hir->max; $copy++) {
                $body = $this->state($hir->body, $state);
                $state = $this->choice($greedy ? [$body, $next] : [$next, $body]);
            }
        }

        for ($copy = 0; $copy < $hir->min; $copy++) {
            $state = $this->state($hir->body, $state);
        }

        return $state;
    }

    /**
     * @throws ComplexityException
     */
    private function capture(CaptureHir $hir, int $next): int
    {
        $this->running[spl_object_id($hir)] = true;
        $end = $this->throughCalls ? $this->enter(spl_object_id($hir), $next) : $next;

        // Inside a call the group writes nothing: PCRE2 gives it back the
        // value it held before the call.
        if ($this->calls > 0) {
            $state = $this->state($hir->body, $end);
        } else {
            $this->countGroup($hir);
            if (\is_int($this->keptBy)) {
                $this->nfa->neverRun = [self::LOOKAROUND_CAPTURE_MESSAGE, $this->keptBy, $this->pattern];
            }
            $close = $this->tag(2 * $hir->index + 1, $end);
            $state = $this->tag(2 * $hir->index, $this->state($hir->body, $close));
        }

        if ($this->throughCalls) {
            $this->leave($end, $state);
        }

        unset($this->running[spl_object_id($hir)]);

        return $state;
    }

    private function countGroup(CaptureHir $hir): void
    {
        $this->nfa->groupCount = max($this->nfa->groupCount, $hir->index);
        if (null !== $hir->name) {
            $this->nfa->names[$hir->index] ??= $hir->name;
        }
    }

    /**
     * The groups of a body no state is built for, which must hold nothing
     * PCRE2 may read to choose where it tries a match.
     *
     * @throws ComplexityException
     */
    private function countGroupsIn(Hir $hir): void
    {
        $pending = [$hir];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof CaptureHir) {
                $this->countGroup($node);
            } elseif ($node instanceof AssertionHir || $node instanceof LookHir) {
                // "/(?:x|(?=a)){0}\w/" finds no match in "\tb", where "/\w/"
                // finds "b".
                throw new ComplexityException(self::ZERO_REPEAT_ASSERTION_MESSAGE, $node->startPosition, $this->pattern);
            } elseif ($node instanceof OpaqueHir || $node instanceof ConditionalHir) {
                // A verb, a condition or a group the tree does not show, as
                // in "(*scs:(1)(b))", is read nowhere else either.
                throw new ComplexityException(self::BACKREFERENCE_MESSAGE, $node->startPosition, $this->pattern);
            }

            array_push($pending, ...$node->children());
        }
    }

    /**
     * The lookaround, which leads to what follows it, and its body, which
     * ends at a state of its own: nothing is read past it there.
     *
     * @throws ComplexityException
     */
    private function look(LookHir $hir, int $next): int
    {
        $look = match ($hir->kind) {
            LookKind::Ahead => 0,
            LookKind::NegativeAhead => PriorityNfa::NEGATIVE,
            LookKind::Behind => PriorityNfa::BEHIND,
            LookKind::NegativeBehind => PriorityNfa::BEHIND | PriorityNfa::NEGATIVE,
        } | ($hir->atomic ? 0 : PriorityNfa::NOT_ATOMIC);
        if (0 !== ($look & PriorityNfa::BEHIND)) {
            $this->readsBehind($hir->startPosition);
        }

        // What a negative lookaround captures, PCRE takes back.
        $outside = $this->keptBy;
        $this->keptBy = 0 !== ($look & PriorityNfa::NEGATIVE) || false === $outside ? false : $outside ?? $hir->startPosition;
        $state = $this->condition(PriorityNfa::LOOK, $look, fn (int $end): int => $this->state($hir->body, $end), $next);
        $this->keptBy = $outside;

        return $state;
    }

    /**
     * Notes what reads before where it stands inside a lookbehind, which
     * without the JIT a search from an offset under "u" may not look back
     * far enough for. The start of a line is read whatever stands there.
     */
    private function readsBehind(int $position): void
    {
        if ($this->behind && $this->nfa->unicode) {
            $this->nfa->neverRunFromAnOffset ??= [self::BEHIND_A_LOOKBEHIND_MESSAGE, $position, $this->pattern];
        }
    }

    /**
     * The state that lets a path through where the body matches, or where it
     * does not, and leads to what follows it.
     *
     * @param \Closure(int): int $body the first state of the body, by the state that ends it
     *
     * @throws ComplexityException
     */
    private function condition(int $kind, int $look, \Closure $body, int $next): int
    {
        $end = $this->add(PriorityNfa::LOOK_END);
        $this->nfa->looks[$end] = $look;
        [$groupEnd, $behind] = [$this->groupEnd, $this->behind];
        $this->groupEnd = null;
        $this->behind = $behind || 0 !== ($look & PriorityNfa::BEHIND);
        $start = $body($end);
        [$this->groupEnd, $this->behind] = [$groupEnd, $behind];
        $state = $this->add($kind);
        $this->nfa->looks[$state] = $look;
        $this->nfa->next[$state] = $next;
        $this->nfa->targets[$state] = [$start];
        $this->nfa->ends[$state] = $end;

        return $state;
    }

    private function tag(int $slot, int $next): int
    {
        $state = $this->add(PriorityNfa::TAG);
        $this->nfa->slots[$state] = $slot;
        $this->nfa->next[$state] = $next;

        return $state;
    }

    /**
     * @throws ComplexityException
     */
    private function assertion(AssertionHir $hir, int $next): int
    {
        $newline = CharSet::single(self::NEWLINE);

        return match ($hir->kind) {
            AssertionKind::SubjectStart => $this->subjectStart($next),
            AssertionKind::SubjectEnd => $this->condition(PriorityNfa::END, PriorityNfa::NEGATIVE, fn (int $end): int => $this->char($this->any(), $end), $next),
            AssertionKind::EndOrFinalNewline => $this->condition(PriorityNfa::END_OR_FINAL_NEWLINE, PriorityNfa::NEGATIVE, fn (int $end): int => $this->choice([
                $this->char($this->any()->subtract($newline), $end),
                $this->char($newline, $this->char($this->any(), $end)),
            ]), $next),
            AssertionKind::LineEnd => $this->condition(PriorityNfa::LINE_END, PriorityNfa::NEGATIVE, fn (int $end): int => $this->char($this->any()->subtract($newline), $end), $next),
            // A line starts after a newline, but not after the last one.
            AssertionKind::LineStart => $this->epsilon([
                $this->subjectStart($next),
                $this->besideA($newline, PriorityNfa::BEHIND, $this->besideA($this->any(), 0, $next)),
            ]),
            AssertionKind::WordBoundary, AssertionKind::NotWordBoundary => $this->wordEdge($hir, $next),
            default => throw new ComplexityException(self::ASSERTION_MESSAGE, $hir->startPosition, $this->pattern),
        };
    }

    /**
     * A word character on one side of the position and none on the other,
     * or, where no boundary stands, on both sides or on neither.
     *
     * @throws ComplexityException
     */
    private function wordEdge(AssertionHir $hir, int $next): int
    {
        $word = $hir->wordSet;
        if (null === $word) {
            throw new ComplexityException(self::UNKNOWN_WORD_MESSAGE, $hir->startPosition, $this->pattern);
        }

        $this->readsBehind($hir->startPosition);
        $this->tables['bound'] = $this->tables['bound'] || null !== $this->localeBound;
        $boundary = AssertionKind::WordBoundary === $hir->kind;
        $negative = PriorityNfa::NEGATIVE;

        return $this->epsilon([
            $this->besideA($word, PriorityNfa::BEHIND, $this->besideA($word, $boundary ? $negative : 0, $next)),
            $this->besideA($word, PriorityNfa::BEHIND | $negative, $this->besideA($word, $boundary ? 0 : $negative, $next)),
        ]);
    }

    /**
     * A lookaround of one character of the set, or of none.
     *
     * @throws ComplexityException
     */
    private function besideA(CharSet $set, int $look, int $next): int
    {
        return $this->condition(PriorityNfa::LOOK, $look, fn (int $end): int => $this->char($set, $end), $next);
    }

    private function subjectStart(int $next): int
    {
        $state = $this->add(PriorityNfa::START);
        $this->nfa->next[$state] = $next;

        return $state;
    }

    private function any(): CharSet
    {
        return CharSet::universe($this->nfa->unicode);
    }

    /**
     * The characters a body that matches one fixed way starts with, and
     * the class or the literal that reads them: a class, a literal, or a
     * sequence of them, through captures. Null for anything with a choice
     * inside, which a greedy quantifier may undo.
     *
     * @return array{CharSet, Hir}|null
     */
    private static function fixedFirst(Hir $body): ?array
    {
        while ($body instanceof CaptureHir) {
            $body = $body->body;
        }

        if ($body instanceof ClassHir) {
            return $body->set->isEmpty() ? null : [$body->set, $body];
        }

        if ($body instanceof LiteralHir) {
            return [] === $body->codePoints ? null : [CharSet::single($body->codePoints[0]), $body];
        }

        if (!$body instanceof ConcatHir || [] === $body->parts) {
            return null;
        }

        $first = null;
        foreach ($body->parts as $part) {
            $partFirst = self::fixedFirst($part);
            if (null === $partFirst) {
                return null;
            }

            $first ??= $partFirst;
        }

        return $first;
    }

    /**
     * Whether the body holds a group, which its repeat captures again.
     */
    private static function captures(Hir $body): bool
    {
        $pending = [$body];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof CaptureHir) {
                return true;
            }

            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * Each possessive quantifier read as a greedy one, checked against what
     * follows it now that the whole automaton is built: one that may give
     * back is noted, to be built as the atomic group it is, or refused where
     * none is read.
     *
     * Without "u" the tables of the locale decide what a class takes past
     * ASCII: under en_IE.ISO8859-1 "\w" takes "\xE9", and "/c\xE9++b?\w/"
     * finds nothing in "c\xE9\xE9", where "/c\xE9+b?\w/" finds it. A
     * proof that reads a byte past ASCII on one side and such a class on
     * either holds only under the tables it was read under.
     *
     * @throws ComplexityException
     */
    private function readPossessives(): void
    {
        foreach ($this->possessives as $possessive) {
            $read = $this->readFirst($possessive['first'], $possessive['next']);
            if (null === $read) {
                if (!$possessive['commits']) {
                    throw new ComplexityException($possessive['message'], $possessive['position'], $this->pattern);
                }
                $this->givingBack[$possessive['position']] = true;

                continue;
            }

            if (null === $this->localeBound) {
                continue;
            }

            foreach ($read as $state) {
                if ((LocaleBoundClasses::pastAscii($possessive['first']) || LocaleBoundClasses::pastAscii($this->nfa->sets[$state]))
                    && ($this->localeBound->binds($possessive['class']) || (isset($this->classes[$state]) && $this->localeBound->binds($this->classes[$state])))) {
                    throw new ComplexityException(self::LOCALE_TABLES_MESSAGE, $possessive['position'], $this->pattern);
                }
            }
        }
    }

    /**
     * The character states reached from the state before it reads a
     * character, or null when one of them, or an anchor on the way, could
     * hold where a possessive quantifier's iteration started: the
     * characters a state reads first share some with the body's, or the
     * anchor could hold there and not after the last iteration. A greedy
     * quantifier given back to a place none of them holds at finds no match
     * there, so it never gives back, and the possessive one writes what it
     * writes.
     *
     * A lookahead on the way holds where its body matches, which reads the
     * character an iteration started with, or nothing: the states its body
     * reads first count as well, once the way itself is read. A negative
     * lookahead or a lookbehind may hold there and not after the last
     * iteration: once past one, the way must read a character before it
     * ends. The way ends with the pattern, or with the lookahead the
     * quantifier stands in: nothing backtracks into an atomic one, and past
     * a non-atomic one the engine reads from where the lookahead stands,
     * whatever its body matched, so what follows fails again on every way
     * the body ends, no reference reading a group of it here. Not with a
     * lookbehind, whose body must end where it stands, which PCRE2's
     * interpreter and its JIT read apart for a possessive quantifier that
     * ends it: of what follows, nothing is known. It ends with an atomic
     * group too, whose branch is chosen there: "/(?>\d*+(?!%)|\d+)%/" finds
     * "12%", where "/(?>\d*(?!%)|\d+)%/" keeps the "1" its first branch gives
     * back to. What follows the group is still read, for the characters it
     * may start with.
     *
     * @return list<int>|null
     */
    private function readFirst(CharSet $first, int $state): ?array
    {
        $read = [];
        $pending = [$state];
        $bodies = [];
        $onTheWay = true;
        $ends = false;
        $moves = false;
        $seen = [];
        while (true) {
            $state = array_pop($pending);
            if (null === $state) {
                if ([] === $bodies) {
                    break;
                }

                [$pending, $bodies, $onTheWay] = [$bodies, [], false];

                continue;
            }

            if (isset($seen[$state])) {
                continue;
            }
            $seen[$state] = true;

            switch ($this->nfa->kinds[$state]) {
                case PriorityNfa::MATCH:
                case PriorityNfa::LOOK_END:
                    if ($onTheWay) {
                        if (0 !== (($this->nfa->looks[$state] ?? 0) & PriorityNfa::BEHIND)) {
                            return null;
                        }

                        $ends = true;
                    }

                    break;
                case PriorityNfa::LOOK:
                    if (0 === ($this->nfa->looks[$state] & (PriorityNfa::BEHIND | PriorityNfa::NEGATIVE))) {
                        $bodies[] = $this->nfa->targets[$state][0];
                    } else {
                        $moves = true;
                    }
                    $pending[] = $this->nfa->next[$state];

                    break;
                case PriorityNfa::SPLIT:
                case PriorityNfa::COMMIT:
                    array_push($pending, ...$this->nfa->targets[$state]);

                    break;
                case PriorityNfa::CHAR:
                    if (!$this->nfa->sets[$state]->intersect($first)->isEmpty()) {
                        return null;
                    }
                    $read[] = $state;

                    break;
                case PriorityNfa::COMMIT_END:
                    $ends = $ends || $onTheWay;
                    $pending[] = $this->nfa->next[$state];

                    break;
                case PriorityNfa::START:
                    // "\A" holds before the first iteration as well as before none.
                    return null;
                case PriorityNfa::END_OR_FINAL_NEWLINE:
                case PriorityNfa::LINE_END:
                    // "$" holds before a newline the body may have read.
                    if ($first->contains(self::NEWLINE)) {
                        return null;
                    }
                    $pending[] = $this->nfa->next[$state];

                    break;
                default:
                    $pending[] = $this->nfa->next[$state];
            }
        }

        return $ends && $moves ? null : $read;
    }
}
