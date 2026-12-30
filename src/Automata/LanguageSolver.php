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

namespace PHPRegex\Automata;

use PHPRegex\Automata\Builder\DfaBuilder;
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\Match\MatchExplorer;
use PHPRegex\Automata\Match\MatchRun;
use PHPRegex\Automata\Match\PriorityNfa;
use PHPRegex\Automata\Match\PriorityNfaBuilder;
use PHPRegex\Automata\Model\Alphabet;
use PHPRegex\Automata\Model\Dfa;
use PHPRegex\Automata\Model\Nfa;
use PHPRegex\Automata\Model\PackedNfa;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Options\SolverStrategy;
use PHPRegex\Automata\Solver\DfaCacheInterface;
use PHPRegex\Automata\Solver\EquivalenceResult;
use PHPRegex\Automata\Solver\IntersectionResult;
use PHPRegex\Automata\Solver\KeptNfas;
use PHPRegex\Automata\Solver\LazyDfa;
use PHPRegex\Automata\Solver\MatchEquivalenceResult;
use PHPRegex\Automata\Solver\PrefixReader;
use PHPRegex\Automata\Solver\ProductSearch;
use PHPRegex\Automata\Solver\RewriteSites;
use PHPRegex\Automata\Solver\Shapes;
use PHPRegex\Automata\Solver\SubsetResult;
use PHPRegex\Automata\Solver\Utf8Reading;
use PHPRegex\Automata\Support\WorkBudget;
use PHPRegex\Automata\Transform\AssertedFirstCharacter;
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\HirToNfaTransformer;
use PHPRegex\Automata\Transform\JitMisreading;
use PHPRegex\Automata\Transform\LastByteLookedForAlone;
use PHPRegex\Automata\Transform\LocaleBoundClasses;
use PHPRegex\Automata\Transform\LookbehindWithoutLength;
use PHPRegex\Automata\Transform\NewlineSequencePossession;
use PHPRegex\Automata\Transform\RegularSubsetValidator;
use PHPRegex\Automata\Transform\RepeatedCasePair;
use PHPRegex\Automata\Transform\RunInAtomicGroup;
use PHPRegex\Automata\Transform\SearchStarts;
use PHPRegex\Automata\Transform\VaryingLookbehind;
use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Automata\Unicode\CodePointHelper;
use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Hir\AlternationHir;
use PHPRegex\Parser\Hir\AssertionHir;
use PHPRegex\Parser\Hir\AssertionKind;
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
use PHPRegex\Parser\Hir\OpaqueHir;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\NodeWalker;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Parser\TraversalAction;

/**
 * Answers questions about the languages regexes match: whether two overlap,
 * whether one is contained in another, whether they match the same strings;
 * and whether two write the same $matches (see matchEquivalent()).
 *
 * For the languages each pattern is compiled to a DFA, so only the regular
 * subset is supported: a plain lookaround is read, and backreferences,
 * recursion, a lookaround nested in another, an anchor or a boundary inside
 * one, (*napla:...) and the like are refused. For the $matches a priority
 * NFA is run, which reads these last four, atomic groups and possessive
 * quantifiers as well. What is not read throws a ComplexityException instead
 * of an answer that would be wrong.
 *
 * A pattern is judged before it is read, at the target of the solver's
 * parser: one PCRE2 refuses to compile matches nothing an answer could
 * describe, and every question throws what validate() says of it.
 *
 * @phpstan-import-type AlphabetRange from Dfa
 */
final class LanguageSolver
{
    /**
     * @internal
     */
    public const START_BETWEEN_CR_AND_LF_MESSAGE = 'A search under (*CRLF), (*ANYCRLF) or (*ANY) may skip a match that starts between "\r" and "\n", which the solvers do not read.';

    private const MAX_BYTE = 255;

    /**
     * The state a DFA falls into on a character it has no transition for:
     * it stays there and never accepts, so both DFAs are total over the
     * merged alphabet and a character only one side can take is still
     * observed.
     */
    private const DEAD = -1;

    /**
     * Why the match solver proves alike to no other spelling a pattern
     * whose calls run a part that repeats something: PCRE2's JIT reads the
     * repeat by how the whole pattern is written.
     */
    private const REPEAT_MESSAGE = 'A pattern whose calls run a part that repeats something some number of times is proven alike to no other spelling: PCRE2 makes such a repeat possessive by how the whole pattern is written, and its JIT then misses matches its interpreter finds, /(a+b)c(?1)d/ none in "abcabcabd" where /(?:x){0}(a+b)c(?1)d/ finds "abcabd".';

    /**
     * The refusal of a proof the JIT of the PCRE2 judged may belie.
     */
    private const JIT_READS_APART_MESSAGE = 'The JIT of the PCRE2 judged may miss a match of one of these patterns that it finds with the other, though its interpreter reads the two alike, so the match solver gives no answer: up to 10.50 /aaaa[\pL]?/ finds nothing in "aaaa" with the JIT, where /aaaa(?:[\pL])?/ finds it.';

    /**
     * Why a subject that tells two patterns apart is not handed back: the
     * running engine, the one judged, was asked and gave up, or did not find
     * the difference.
     */
    private const UNCONFIRMED_MESSAGE = 'The running engine does not confirm that these patterns differ on "%s", the first subject the match solver tells them apart on, so the solver gives no answer.';

    /**
     * The steps the running engine may take to confirm a subject, all the
     * starts of its search together, and from one start, the default of
     * pcre.backtrack_limit: some three seconds in all, or more where a step
     * reads a run of characters or a class of many properties.
     */
    private const CONFIRMATION_STEPS = 100_000_000;
    private const CONFIRMATION_STEPS_OF_A_START = 1_000_000;

    /**
     * Why the match solver reads no pattern that holds a possessive
     * quantifier inside a group a call runs: PCRE2's JIT, which PHP runs by
     * default, misses matches of it that the interpreter finds.
     */
    private const JIT_MESSAGE = 'A possessive quantifier inside a group a call runs, or in a pattern that calls itself whole, makes PCRE2\'s JIT miss matches its interpreter finds, and the match solver reads the interpreter: /(a++)c(?1)d/ finds no match in "acacad" with the JIT.';

    /**
     * @param RegexParser|null       $parser   Reads the patterns, for its PHP and PCRE2 target; a default parser when null
     * @param DfaCacheInterface|null $dfaCache Keeps compiled automata between questions: the DFAs compile(), language(), acceptsPrefix()
     *                                         and the eager search build and, beside it, the NFAs the lazy search reads; it does not
     *                                         choose the search, and nothing is kept when null
     */
    private readonly RegexParser $parser;

    public function __construct(?RegexParser $parser = null, private readonly ?DfaCacheInterface $dfaCache = null)
    {
        $this->parser = $parser ?? RegexParser::create();
    }

    /**
     * Whether some string matches both patterns, and the shortest such string.
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     * @throws ComplexityException    When a pattern leaves the regular subset or a limit is reached
     */
    public function intersection(string $left, string $right, ?SolverOptions $options = null): IntersectionResult
    {
        $result = $this->intersect($left, $right, $options);

        // Past a lookbehind it misreads, the engine matches no string the
        // language of a pattern does not hold: none in common is an answer
        // for it too, where a string in common may be one it misses.
        if ($result->isEmpty) {
            $this->refuseMisreadLookbehinds($left, $right);
        } else {
            $this->refuseWhereMatchesMayBeMissed($left, $right);
        }

        return $result;
    }

    /**
     * Whether every string the left pattern matches is matched by the right one,
     * and the shortest string that is not.
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     * @throws ComplexityException    When a pattern leaves the regular subset or a limit is reached
     */
    public function subsetOf(string $left, string $right, ?SolverOptions $options = null): SubsetResult
    {
        // The engine matches fewer strings than the language of a pattern
        // whose matches it may miss: a subset of such a pattern is no
        // answer for it, a subset that is one is.
        $this->refuseWhatTheEngineRefuses($left, $right);
        $this->refuseWhereMatchesMayBeMissed($right);
        $result = $this->contained($left, $right, $options);
        if ($result->isSubset) {
            $this->refuseMisreadLookbehinds($left);
        } else {
            $this->refuseWhereMatchesMayBeMissed($left);
        }

        return $result;
    }

    /**
     * Whether both patterns match exactly the same strings, and the shortest
     * string only one side matches, for each side.
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     * @throws ComplexityException    When a pattern leaves the regular subset or a limit is reached
     */
    public function equivalent(string $left, string $right, ?SolverOptions $options = null): EquivalenceResult
    {
        $this->refuseWhatTheEngineRefuses($left, $right);
        $this->refuseWhereMatchesMayBeMissed($left, $right);
        $options ??= new SolverOptions();
        $nfas = $this->lazyNfas($left, $right, $options);
        if (null !== $nfas) {
            try {
                [$leftNfa, $rightNfa, $bytes] = $this->packed($nfas, $options);
                $leftOnlyExample = $left === $right ? null : $this->lazyDifference($leftNfa, $rightNfa, $bytes, $options);
                $rightOnlyExample = $left === $right ? null : $this->lazyDifference($rightNfa, $leftNfa, $bytes, $options);

                return new EquivalenceResult(null === $leftOnlyExample && null === $rightOnlyExample, $leftOnlyExample, $rightOnlyExample, target: $this->parser->target());
            } catch (ComplexityException) {
                // Past its limits, the answer is the eager search's.
            }
        }

        [$leftDfa, $rightDfa] = $this->buildDfas($left, $right, $options, $nfas);

        $leftOnlyExample = $this->findExample(
            $leftDfa,
            $rightDfa,
            static fn (bool $leftAccept, bool $rightAccept): bool => $leftAccept && !$rightAccept,
            $options,
        );

        $rightOnlyExample = $this->findExample(
            $leftDfa,
            $rightDfa,
            static fn (bool $leftAccept, bool $rightAccept): bool => !$leftAccept && $rightAccept,
            $options,
        );

        return new EquivalenceResult(null === $leftOnlyExample && null === $rightOnlyExample, $leftOnlyExample, $rightOnlyExample, target: $this->parser->target());
    }

    /**
     * Whether preg_match() writes the same $matches for both patterns on
     * every subject: the same answer, the same match and the same groups,
     * named alike. It implies equivalent() in partial mode, where the same
     * subjects hold a match, but neither implies nor follows from
     * equivalent() in full mode, which compares the strings matched whole:
     * /a|ab/ and /ab|a/ match the same strings, yet on "ab" the first
     * matches "a" and the second "ab", as PCRE takes the first alternative
     * that leads to a match; /a|ab/ and /a/ write the same matches, yet
     * only the first matches "ab" whole. The counter-example is the
     * shortest subject the two treat differently.
     *
     * The match mode of the options does not apply: the question is what
     * preg_match() does. A pattern that holds a possessive quantifier inside
     * a group a call runs, or anywhere when it calls itself whole, is not
     * read: PCRE2's JIT, which PHP runs by default, misses matches of it
     * that the interpreter finds, "/(a++)c(?1)d/" none in "acacad". Nor is
     * a pattern whose calls run a part that repeats something some number
     * of times, beside any other spelling: PCRE2 makes such a repeat
     * possessive by how the whole pattern is written, the text before the
     * part included, and with the JIT "/(?:x){0}(a+b)c(?1)d/" finds
     * "abcabd" in "abcabcabd" where "/(a+b)c(?1)d/" finds nothing.
     *
     * Lookarounds, anchors, word boundaries, atomic groups and possessive
     * quantifiers run with the pattern: "/(?!a)b/" and "/b/" are equivalent,
     * and "/a++a/" and "/a+a/" differ on "aa". A positive lookaround that
     * captures a group does not: two patterns that hold one are equivalent
     * where one automaton is built for both, "/(?=(x))[0-9]/" and
     * "/(?=(x))\d/", and are refused otherwise.
     *
     * PHP runs a pattern with the JIT, which misses some matches the
     * interpreter finds (see JitMisreading): two patterns it may read apart
     * are not called equivalent, unless the one is the other in another
     * spelling. "/(?:19|1)(?:\d)+99/" finds "1999" with the JIT of 10.35 to
     * 10.42, and "/(?:19|1)\d+99/" nothing: for such a target no answer is
     * given.
     *
     * Where the running engine is the one judged, it runs both patterns on
     * the counter-example before the result names it, for a bounded number of
     * steps, past which the solver gives no answer. For another engine the
     * counter-example is the one its interpreter tells apart: its JIT may read
     * both alike, as that of 10.42 does "1999" with "/(?:19|1)9+99/" and
     * "/(?:19|1)9{2,}99/".
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     * @throws ComplexityException    When a pattern leaves the fragment the match solver reads, or a limit is reached
     */
    public function matchEquivalent(string $left, string $right, ?SolverOptions $options = null): MatchEquivalenceResult
    {
        $result = $this->matchEquivalentIn(MatchRun::Search, $left, $right, $options);
        if (null !== $result->counterExample && $result->target->isRunningEngine() && !self::engineTellsApart($left, $right, $result->counterExample)) {
            throw new ComplexityException(\sprintf(self::UNCONFIRMED_MESSAGE, DisplayEscaper::escapeText($result->counterExample)), 0, $left);
        }

        if ($result->isEquivalent && $this->mayReadApartWithTheJit($left, $right)) {
            throw new ComplexityException(self::JIT_READS_APART_MESSAGE, 0, $left);
        }

        return $result;
    }

    /**
     * Whether the JIT of the target may read apart two patterns proven alike,
     * each as it is written (see JitMisreading).
     *
     * @internal the judge of a mutant asks it past its own proof, as matchEquivalent() does
     *
     * @throws ParserException When a pattern does not lex or parse
     */
    public function mayReadApartWithTheJit(string $left, string $right): bool
    {
        return $left !== $right && JitMisreading::mayReadApart($this->parser->parse($left), $this->parser->parse($right), $this->parser->target());
    }

    /**
     * matchEquivalent() for one way the engine runs a pattern: from offset 0,
     * from past the start of the subject, or the anchored retry that refuses
     * an empty match. The counter-example of a run past the start is what the
     * search reads from there on, after the text before it that a lookbehind,
     * a word boundary or the start of a line reads. Whether the JIT may read
     * the two apart (see mayReadApartWithTheJit()) is not asked here, but for
     * the shapes this solver refuses in any question, "/(a++)c(?1)d/" among
     * them.
     *
     * @internal the check of a rewrite and the judge of a mutant ask it for each call a pattern may go to
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     * @throws ComplexityException    When a pattern leaves the fragment the match solver reads, or a limit is reached
     */
    public function matchEquivalentIn(MatchRun $run, string $left, string $right, ?SolverOptions $options = null): MatchEquivalenceResult
    {
        $this->refuseWhatTheEngineRefuses($left, $right);
        $options ??= new SolverOptions();

        foreach ([$left, $right] as $pattern) {
            if (self::possessiveWhereACallRuns($pattern, $this->parser)) {
                throw new ComplexityException(self::JIT_MESSAGE, 0, $pattern);
            }
        }

        try {
            $leftNfa = $this->priorityNfa($left, $options);
            $rightNfa = $this->priorityNfa($right, $options);
        } catch (ComplexityException $refusal) {
            // A call that runs its own group again leaves one proof, the
            // same in every run: the patterns differ only in possessive
            // quantifiers that give nothing back, however deep the calls run,
            // and neither's calls run a part that repeats, or both are one.
            if (PriorityNfaBuilder::CALL_MESSAGE === $refusal->getMessage() && null === $this->repeatACallRunsWrittenApart($left, $right) && $this->possessivesGiveNothingBack($left, $right, $options)) {
                return new MatchEquivalenceResult(true, target: $this->parser->target());
            }

            throw $refusal;
        }

        $repeating = $this->repeatACallRunsWrittenApart($left, $right);
        if (null !== $repeating) {
            throw new ComplexityException(self::REPEAT_MESSAGE, 0, $repeating);
        }

        if ($leftNfa->unicode !== $rightNfa->unicode) {
            throw new ComplexityException('Both patterns must read the subject the same way, as UTF-8 or as bytes, for the match solver to compare them.', 0, $left);
        }

        $counterExample = (new MatchExplorer($leftNfa, $rightNfa, $options->maxDfaStates, $left, $options->maxTransitionsProcessed, $run))->counterExample();

        // The sets the answer is computed from come from the running engine,
        // whatever PCRE2 is judged: the result carries the running release,
        // like every other question, beside the target judged.
        return new MatchEquivalenceResult(null === $counterExample, $counterExample, target: $this->parser->target());
    }

    /**
     * The runs that prove two patterns write the same results in every
     * preg_*() call, the search from offset 0 first. Null when no set of
     * runs does: "\K" moves where a match starts, and of a pattern that holds
     * a possessive quantifier inside a group a call runs, or whose calls run
     * a part that repeats something some number of times, beside another
     * spelling, PCRE2's JIT misses matches its interpreter finds (see
     * matchEquivalent()).
     *
     * A search from an offset reads the subject from there as one from 0
     * reads what follows, but for "^" and "\A", which never hold past the
     * start of the subject, and for what reads the text before: a
     * lookbehind, "\b", "\B" and "^" under /m. A pattern with one needs that
     * search too. A pattern that may match empty needs the retry calls such
     * as preg_match_all() make after an empty match. What a "(?(DEFINE)...)"
     * holds is read too, as a call runs it: "/(?&n)|a(?(DEFINE)(?<n>^.))/"
     * needs the search past the start.
     *
     * Two patterns that read alike (see readAlike()) run alike in every
     * call: the list is empty. So it is for two that read the text before
     * the search and are built as one automaton, "/(?<=x)a+b/" and
     * "/(?<=x)a++b/".
     *
     * @internal the check of a rewrite and the judge of a mutant ask it for each call a pattern may go to
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     *
     * @return list<MatchRun>|null
     */
    public function runsOfEveryCall(string $left, string $right): ?array
    {
        $this->refuseWhatTheEngineRefuses($left, $right);
        $translator = new HirTranslator($this->parser->target());
        $leftAst = $this->parser->parse($left);
        $rightAst = $this->parser->parse($right);
        if (self::namesLastByteLookedForAlone($this->parser->target(), $leftAst, $rightAst)) {
            return null;
        }

        $hirs = [$translator->translate($leftAst)];
        $defined = [$translator->defined()];
        $hirs[] = $translator->translate($rightAst);
        $defined[] = $translator->defined();

        if (self::possessiveWhereACallRuns($left, $this->parser) || self::possessiveWhereACallRuns($right, $this->parser)
            || null !== $this->repeatACallRunsWrittenApart($left, $right)) {
            return null;
        }

        if (self::readsAlike($leftAst, $rightAst, $hirs[0], $hirs[1], false, $this->parser->target())) {
            return [];
        }

        $startAnchored = false;
        $empty = false;
        $behind = false;
        foreach ($hirs as $side => $hir) {
            $empty = $empty || false !== $hir->properties->nullable;
            // What a DEFINE holds runs where a call runs it.
            $pending = [$hir, ...$defined[$side]];
            while (null !== $node = array_pop($pending)) {
                $behind = $behind || ($node instanceof LookHir && \in_array($node->kind, [LookKind::Behind, LookKind::NegativeBehind], true));

                if ($node instanceof AssertionHir) {
                    if (AssertionKind::ResetMatchStart === $node->kind) {
                        return null;
                    }

                    $behind = $behind || \in_array($node->kind, [AssertionKind::LineStart, AssertionKind::WordBoundary, AssertionKind::NotWordBoundary], true);
                    $startAnchored = $startAnchored || AssertionKind::SubjectStart === $node->kind;
                }

                // A condition stays as written: one that asserts anything
                // about where it stands is not followed.
                if ($node instanceof ConditionalHir && self::assertsPosition($node->condition)) {
                    return null;
                }

                array_push($pending, ...$node->children());
            }
        }

        // One automaton for both patterns runs alike wherever a search
        // starts, whatever it reads before it.
        if ($behind && $this->buildsOneAutomaton($left, $right)) {
            return [];
        }

        $runs = [MatchRun::Search];
        if ($startAnchored || $behind) {
            $runs[] = MatchRun::SearchPastSubjectStart;
        }
        if ($empty) {
            $runs[] = MatchRun::EmptyMatchRetry;
            if ($startAnchored || $behind) {
                $runs[] = MatchRun::EmptyMatchRetryPastSubjectStart;
            }
        }

        return $runs;
    }

    /**
     * Whether two patterns read alike: the same normal form, positions
     * aside, the same options before it, and the same flags but for an "s"
     * or an "m" that form already applied. [0-9] and \d, a{1} and a, (?:a)
     * and a read alike. Such patterns run alike in every call, and wherever
     * their text is spliced as a group into a larger pattern, as the router
     * splices a requirement into the named group of its variable. Spliced
     * bare, they need not: PCRE2 stops a lazy repeat at the end of a group,
     * so that the brackets a pattern brings count there. "(?:a?)" and "a?"
     * read alike, yet under fr_FR.ISO8859-1 "/\xFF+?(?:a?)\w/" finds
     * "\xFF\xFF" where "/\xFF+?a?\w/" finds nothing; in a group of their
     * own, "/\xFF+?(?<v>(?:a?))\w/" and "/\xFF+?(?<v>a?)\w/" find the same.
     * Without "u", a pattern that holds "\w" outside a class, or the byte
     * 0xFF, reads like no other where the tables may hold that byte in
     * "\w": PCRE2 may read one against the other in the text around it as
     * if 0xFF were no word character (see
     * AutoPossession::meetsLastByteWhereSpliced()). So does one that may
     * start with "\S", "\h", "\v" or "\R" outside a class, or end with a
     * repeat of one of them, where "\S" may take a character of the others:
     * PCRE2 may read it against the text around it as if they shared none
     * (see AutoPossession::meetsNonSpaceWhereSpliced()). Two patterns of
     * which one may start with an item PCRE2 may hold apart from a Unicode
     * property it shares a character with, or end with a repeat of one,
     * read alike only where they write that end alike: "[\w]+" and "\w+"
     * do not under "u", as "\p{Pc}" may stand beside them (see
     * AutoPossession::meetPropertyApartWhereSpliced()).
     *
     * @internal the lint asks it of a rewrite it would splice, as a group, into a larger pattern
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     */
    public function readAlike(string $left, string $right): bool
    {
        $this->refuseWhatTheEngineRefuses($left, $right);
        $translator = new HirTranslator($this->parser->target());
        $leftAst = $this->parser->parse($left);
        $rightAst = $this->parser->parse($right);
        if (self::namesLastByteLookedForAlone($this->parser->target(), $leftAst, $rightAst)) {
            return false;
        }

        return self::readsAlike($leftAst, $rightAst, $translator->translate($leftAst), $translator->translate($rightAst), true, $this->parser->target());
    }

    /**
     * Whether two patterns differ only in parts that run alike wherever
     * they stand: the rest of both normal forms is the same, and each part
     * that changed matches the strings the other matches, none of which
     * begins another. From any position such a part then ends in one place
     * at most, the same on both sides, whatever the pattern around it does
     * after or before it: /(?<!x)(?:_|%)/ and /(?<!x)[_%]/ run alike in
     * every call, where the strings matched whole would prove nothing.
     *
     * A part holds characters, classes, alternatives and repetitions only:
     * no group, anchor, lookaround, backreference, "\K" or verb. /(?:a|ab)/
     * and /a/ write the same $matches, yet a "c" after them backtracks into
     * the first and finds "abc" in "xabc": "a" begins "ab", and the part is
     * not proven. A pattern a subroutine call may enter, a part inside a
     * lookbehind that matches strings of more than one length, or a pattern
     * that holds a verb or a callout, is not read. The branches at the top
     * of a lookbehind are read together: there only the strings they match
     * count, /(?<=a|bc|d)/ and /(?<=[ad]|bc)/ hold alike, each branch of one
     * length. Two sequences of other counts are paired by the parts both
     * keep, when read whole they are not proven: /(?<!x)-----.*-----/i and
     * /(?<!x)-{5}.*-{5}/i differ in each run of dashes. Under (*CRLF),
     * (*ANYCRLF) or (*ANY) nothing is proven of two patterns a search may
     * try from other starts (see triesTheSameStarts()).
     *
     * @internal the check of a rewrite asks it where the match solver does not read the pattern
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     * @throws ComplexityException    When a part outgrows the limits of the options, or when pairing two long sequences by the parts both keep takes more than 65,536 cells
     */
    public function rewritesAlikeInPlace(string $left, string $right, ?SolverOptions $options = null): bool
    {
        $this->refuseWhatTheEngineRefuses($left, $right);
        $leftAst = $this->parser->parse($left);
        $rightAst = $this->parser->parse($right);
        if (!self::sameSettings($leftAst, $rightAst) || AutoPossession::shape($leftAst->pattern, false) !== AutoPossession::shape($rightAst->pattern, false)
            || self::holdsRepeatMadePossessiveAmiss($this->parser->target(), $leftAst, $rightAst)
            || null !== NewlineSequencePossession::repeat($leftAst) || null !== NewlineSequencePossession::repeat($rightAst)
            || null !== self::misread($this->parser->target(), $leftAst) || null !== self::misread($this->parser->target(), $rightAst)
            || self::holdsLookaheadLookedForAmiss($this->parser->target(), $leftAst, $rightAst)
            || ZeroRepeatReading::movesTheStart($leftAst->pattern) || ZeroRepeatReading::movesTheStart($rightAst->pattern)
            || self::namesLastByteLookedForAlone($this->parser->target(), $leftAst, $rightAst)) {
            return false;
        }

        $translator = new HirTranslator($this->parser->target());
        $leftHir = $translator->translate($leftAst);
        $rightHir = $translator->translate($rightAst);
        if (self::enters($leftHir) || self::enters($rightHir) || !self::triesTheSameStarts($leftAst, $leftHir, $rightAst, $rightHir)
            || !VaryingLookbehind::readAlike($leftAst, $leftHir, $rightAst, $rightHir)) {
            return false;
        }

        $options ??= new SolverOptions();
        $full = new SolverOptions(
            matchMode: MatchMode::Full,
            maxNfaStates: $options->maxNfaStates,
            maxDfaStates: $options->maxDfaStates,
            minimizeDfa: $options->minimizeDfa,
            minimizationAlgorithm: $options->minimizationAlgorithm,
            maxTransitionsProcessed: $options->maxTransitionsProcessed,
            determinizationAlgorithm: $options->determinizationAlgorithm,
        );
        $unicode = $leftAst->isUnicode();

        // Runs of other counts are first read as one part each, then paired
        // by the parts both keep: either way the rest is the same.
        $shapes = new Shapes();
        $sites = RewriteSites::between($leftHir, $rightHir, shapes: $shapes);

        try {
            if ($this->sitesRunAlike($sites, $left, $right, $unicode, $full)) {
                return true;
            }
        } catch (ComplexityException) {
            // A run read whole may outgrow the limits its paired parts keep to.
        }

        $aligned = RewriteSites::between($leftHir, $rightHir, aligned: true, shapes: $shapes);

        return !self::sameSites($aligned, $sites, $shapes) && $this->sitesRunAlike($aligned, $left, $right, $unicode, $full);
    }

    /**
     * Whether some string starting with the prefix is matched, under the
     * match mode of the options: a half-typed "2026" begins a date that
     * /^\d{4}-\d{2}-\d{2}$/ matches, where preg_match() can only say 0. In
     * UTF mode, a prefix ending in the middle of a character is viable when
     * one way to finish the character is.
     *
     * @throws ParserException        When the pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses the pattern
     * @throws ComplexityException    When the pattern leaves the regular subset or a limit is reached
     */
    public function acceptsPrefix(string $regex, string $prefix, ?SolverOptions $options = null): bool
    {
        $this->refuseWhatTheEngineRefuses($regex);
        $this->refuseWhereMatchesMayBeMissed($regex);
        $dfa = $this->buildDfa($regex, $options ?? new SolverOptions());

        return PrefixReader::begins($dfa, $prefix, $this->parser->parse($regex)->isUnicode());
    }

    /**
     * The set of strings the pattern matches, under the match mode of the
     * options: whether it is finite, how many strings of each length it
     * holds, each of them, and the strings it rejects.
     *
     * @throws ParserException        When the pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses the pattern
     * @throws ComplexityException    When the pattern leaves the regular subset or a limit is reached
     */
    public function language(string $regex, ?SolverOptions $options = null): Language
    {
        $this->refuseWhatTheEngineRefuses($regex);
        $this->refuseWhereMatchesMayBeMissed($regex);

        return new Language($this->buildDfa($regex, $options ?? new SolverOptions()), $this->parser->parse($regex)->isUnicode());
    }

    /**
     * Compiles a pattern to its DFA, and stores it in the cache when there is one,
     * so that later questions about the pattern reuse it.
     *
     * @throws ParserException        When the pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses the pattern
     * @throws ComplexityException    When the pattern leaves the regular subset or a limit is reached
     */
    public function compile(string $regex, ?SolverOptions $options = null): Dfa
    {
        $this->refuseWhatTheEngineRefuses($regex);
        $this->refuseWhereMatchesMayBeMissed($regex);

        return $this->buildDfa($regex, $options ?? new SolverOptions());
    }

    /**
     * The NFA of a pattern, its lookarounds read into it, under the match
     * mode of the options.
     *
     * @internal
     *
     * @throws ParserException        When the pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses the pattern
     * @throws ComplexityException    When the pattern leaves the regular subset or a limit is reached
     */
    public function nfa(string $pattern, ?SolverOptions $options = null): Nfa
    {
        $this->refuseWhatTheEngineRefuses($pattern);
        $this->refuseWhereMatchesMayBeMissed($pattern);

        return $this->buildNfa($pattern, $this->parser->parse($pattern), $options ?? new SolverOptions());
    }

    /**
     * The key a compiled DFA is stored under.
     *
     * The PHP and PCRE2 judged decide what the pattern means: "{,2}" repeats
     * from PCRE2 10.43 and is text before. The character sets the DFA is
     * built from come from the running engine, whatever release is judged,
     * so its full version string enters the key too. The version of the code
     * that reads the pattern keeps a persistent cache from answering with a
     * DFA an older reading built. The limits of the parser decide whether
     * a pattern is read at all: a DFA one parser built never answers for a
     * parser with other limits sharing the cache.
     *
     * @param string $targetKey     The cache key of the PHP and PCRE2 target judged
     * @param string $engineVersion The running engine's full PCRE_VERSION string
     * @param string $parserLimits  The limits of the parser, RegexParser::limitsKey()
     *
     * @internal
     */
    public static function dfaCacheKey(string $pattern, string $targetKey, SolverOptions $options, string $engineVersion, string $parserLimits): string
    {
        $parts = [
            $pattern,
            RegexParser::CACHE_VERSION,
            $targetKey,
            $engineVersion,
            $parserLimits,
            $options->matchMode->value,
            $options->maxNfaStates,
            $options->maxDfaStates,
            $options->minimizeDfa ? '1' : '0',
            $options->minimizationAlgorithm->value,
            $options->determinizationAlgorithm->value,
            $options->maxTransitionsProcessed ?? 'null',
        ];

        return \hash('sha256', \implode('|', $parts));
    }

    /**
     * Whether preg_match() writes other $matches for the two patterns on
     * the subject; false where the engine gives up on one.
     */
    private static function engineTellsApart(string $left, string $right, string $subject): bool
    {
        // The engine counts the steps of each start of a search alone, and a
        // search has as many starts as the subject has bytes. A step goes
        // one level down at most.
        $steps = min(self::CONFIRMATION_STEPS_OF_A_START, intdiv(self::CONFIRMATION_STEPS, \strlen($subject) + 1));
        $limits = new PcreLimits($steps, $steps);
        $engine = new PcreEngine();
        $answers = [];
        foreach ([$left, $right] as $pattern) {
            $match = $engine->match($pattern, $subject, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, limits: $limits);
            if (PcreEngine::limitsWereNotSet($match)) {
                // A host that locks the limits keeps its own.
                $match = $engine->match($pattern, $subject, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
            }

            if (null === $match->matched) {
                return false;
            }
            $answers[] = $match->groups;
        }

        return $answers[0] !== $answers[1];
    }

    /**
     * @throws ParserException
     * @throws SemanticErrorException
     * @throws ComplexityException
     */
    private function intersect(string $left, string $right, ?SolverOptions $options): IntersectionResult
    {
        $this->refuseWhatTheEngineRefuses($left, $right);
        $options ??= new SolverOptions();
        $nfas = $this->lazyNfas($left, $right, $options);
        if (null !== $nfas) {
            try {
                [$leftNfa, $rightNfa, $bytes] = $this->packed($nfas, $options);
                $classes = (new ProductSearch($options))->intersection($leftNfa, $rightNfa);
                $example = null === $classes ? null : ProductSearch::spell($classes, $leftNfa->alphabet, $bytes);

                return new IntersectionResult(null === $example, $example, target: $this->parser->target());
            } catch (ComplexityException) {
                // Past its limits, the answer is the eager search's.
            }
        }

        [$leftDfa, $rightDfa] = $this->buildDfas($left, $right, $options, $nfas);

        $example = $this->findExample(
            $leftDfa,
            $rightDfa,
            static fn (bool $leftAccept, bool $rightAccept): bool => $leftAccept && $rightAccept,
            $options,
        );

        return new IntersectionResult(null === $example, $example, target: $this->parser->target());
    }

    /**
     * @throws ParserException
     * @throws SemanticErrorException
     * @throws ComplexityException
     */
    private function contained(string $left, string $right, ?SolverOptions $options): SubsetResult
    {
        $options ??= new SolverOptions();
        $nfas = $this->lazyNfas($left, $right, $options);
        if (null !== $nfas) {
            try {
                [$leftNfa, $rightNfa, $bytes] = $this->packed($nfas, $options);
                // A language holds itself: the pattern was read, and refused
                // if it leaves the regular subset, before this answer.
                $example = $left === $right ? null : $this->lazyDifference($leftNfa, $rightNfa, $bytes, $options);

                return new SubsetResult(null === $example, $example, target: $this->parser->target());
            } catch (ComplexityException) {
                // Past its limits, the answer is the eager search's.
            }
        }

        [$leftDfa, $rightDfa] = $this->buildDfas($left, $right, $options, $nfas);

        $example = $this->findExample(
            $leftDfa,
            $rightDfa,
            static fn (bool $leftAccept, bool $rightAccept): bool => $leftAccept && !$rightAccept,
            $options,
        );

        return new SubsetResult(null === $example, $example, target: $this->parser->target());
    }

    /**
     * A pattern PCRE2 refuses has no matches a question could be about: it
     * is refused with what validate() says of it, as Regex::info() refuses
     * it. One that does not lex or parse throws what the parser throws.
     *
     * @throws ParserException        When a pattern does not lex or parse
     * @throws SemanticErrorException When the target refuses a pattern
     */
    private function refuseWhatTheEngineRefuses(string ...$regexes): void
    {
        foreach ($regexes as $regex) {
            $validation = $this->parser->validate($regex);
            if (!$validation->isValid) {
                $this->parser->parse($regex);

                throw new SemanticErrorException($validation->error ?? 'The pattern is invalid.', $validation->errorCode ?? ErrorCode::InternalUnexpectedState, $validation->offset, DelimitedPattern::fromDelimited($regex, $this->parser->target())->pattern, hint: $validation->hint);
            }
        }
    }

    /**
     * Whether each pair of parts runs alike wherever it stands.
     *
     * @param list<array{Hir, Hir, bool, bool}> $sites
     *
     * @throws ComplexityException When a part outgrows the limits of the options
     */
    private function sitesRunAlike(array $sites, string $left, string $right, bool $unicode, SolverOptions $full): bool
    {
        foreach ($sites as [$leftPart, $rightPart, $insideLookbehind, $lookbehindBodies]) {
            if (!self::plainPart($leftPart) || !self::plainPart($rightPart)) {
                return false;
            }

            // A lookbehind holds where some string one of its branches
            // matches ends: with no group in them, the order of the branches
            // tells nothing. Branches of one length each stand on every
            // release, and the same strings give them the same lengths.
            if ($lookbehindBodies && self::branchesOfOneLength($leftPart) && self::branchesOfOneLength($rightPart)
                && null === $this->findExample(self::partDfa($left, $leftPart, $unicode, $full), self::partDfa($right, $rightPart, $unicode, $full), static fn (bool $leftAccept, bool $rightAccept): bool => $leftAccept !== $rightAccept, $full)) {
                continue;
            }

            // What a lookbehind may hold differs by release: a part of one
            // length on both sides leaves every branch the length it had.
            if ($insideLookbehind && !(self::oneLength($leftPart) && self::oneLength($rightPart))) {
                return false;
            }

            // One string each, or one character of a set each: no string
            // begins another, and the strings or the sets say it all.
            [$leftText, $rightText] = [$leftPart->properties->literal, $rightPart->properties->literal];
            if (null !== $leftText && null !== $rightText) {
                if ($leftText !== $rightText) {
                    return false;
                }

                continue;
            }

            [$leftSet, $rightSet] = [self::oneCharacterOf($leftPart), self::oneCharacterOf($rightPart)];
            if (null !== $leftSet && null !== $rightSet) {
                if (!$leftSet->subtract($rightSet)->isEmpty() || !$rightSet->subtract($leftSet)->isEmpty()) {
                    return false;
                }

                continue;
            }

            $leftDfa = self::partDfa($left, $leftPart, $unicode, $full);
            $rightDfa = self::partDfa($right, $rightPart, $unicode, $full);

            $differ = static fn (bool $leftAccept, bool $rightAccept): bool => $leftAccept !== $rightAccept;
            if (null !== $this->findExample($leftDfa, $rightDfa, $differ, $full)) {
                return false;
            }

            // Strings of one length never begin one another.
            if (!self::oneLength($leftPart) && !$this->prefixFree($leftDfa)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The automaton of the strings a part matches whole.
     *
     * @throws ComplexityException When the part outgrows the limits of the options
     */
    private static function partDfa(string $pattern, Hir $part, bool $unicode, SolverOptions $options): Dfa
    {
        return (new DfaBuilder())->determinize((new HirToNfaTransformer($pattern, $unicode))->transform($part, $options), $options);
    }

    /**
     * Whether each branch of a lookbehind body, an alternation, or the body
     * as one branch, matches strings of one length.
     */
    private static function branchesOfOneLength(Hir $body): bool
    {
        foreach ($body instanceof AlternationHir ? $body->branches : [$body] as $branch) {
            if (!self::oneLength($branch)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every string the part matches, as written, has one length.
     */
    private static function oneLength(Hir $part): bool
    {
        return $part->properties->minLength === $part->properties->maxLength;
    }

    /**
     * The characters a part matches when it matches one character, any of a
     * set, and nothing else; null otherwise.
     */
    private static function oneCharacterOf(Hir $part): ?CharSet
    {
        return 1 === $part->properties->minLength && 1 === $part->properties->maxLength ? $part->properties->first : null;
    }

    /**
     * Without "u", PCRE2 makes a repeat of the byte 0xFF or of "\w"
     * possessive beside the other as if 0xFF were no word character, which
     * the brackets of each decide and the normal form does not say: such a
     * pattern reads like no other. Spliced, a pattern may meet the other
     * one in the text around it: "[\w]+" and "\w+" read apart there. The
     * same holds where PCRE2 makes a repeat of "\h" or "\v" possessive
     * before "\S", or one of "\S" before "\h", "\v" or "\R", as if they
     * shared no character, and "\S" may take one of theirs: "[\S]+" and
     * "\S+" read apart spliced. So does PCRE2 a repeat of a Unicode
     * property before another one, "\w+" before "\p{Pc}" under "u": such a
     * pattern reads like no other, and "[\w]+" and "\w+" read apart
     * spliced. So does PCRE2 a repeat of the dot before
     * "\R", and one of "\R" before a dot, as if "\R" took no character the
     * dot takes, which a dot written in a group or as a class escapes (see
     * NewlineSequencePossession). A group is all that tells a lookbehind the
     * JIT hides what follows from, "(?<=(?:\b|xy))", from one it does not,
     * "(?<=\b|xy)" (see VaryingLookbehind). So it is, for some releases, of
     * what they misread as written (see misread()), and for all of whether a
     * group repeated no time moves where a match may start: "/(?:x|^){0}a/"
     * finds nothing in "ba", "/(?:(?:x|^)){0}a/" finds "a" (see
     * ZeroRepeatReading).
     * And under (*CRLF), (*ANYCRLF) or (*ANY) the starts a search tries
     * hang on what each pattern spells (see triesTheSameStarts()).
     */
    private static function readsAlike(RegexNode $leftAst, RegexNode $rightAst, Hir $leftHir, Hir $rightHir, bool $spliced, PcreTarget $target): bool
    {
        return self::sameSettings($leftAst, $rightAst)
            && self::ofOneShape([$leftHir], [$rightHir])
            && self::triesTheSameStarts($leftAst, $leftHir, $rightAst, $rightHir)
            && AutoPossession::shape($leftAst->pattern, $spliced) === AutoPossession::shape($rightAst->pattern, $spliced)
            && !self::holdsRepeatMadePossessiveAmiss($target, $leftAst, $rightAst)
            && null === NewlineSequencePossession::repeat($leftAst) && null === NewlineSequencePossession::repeat($rightAst)
            && VaryingLookbehind::readAlike($leftAst, $leftHir, $rightAst, $rightHir)
            && null === self::misread($target, $leftAst, $spliced) && null === self::misread($target, $rightAst, $spliced)
            && !self::holdsLookaheadLookedForAmiss($target, $leftAst, $rightAst)
            && !ZeroRepeatReading::movesTheStart($leftAst->pattern) && !ZeroRepeatReading::movesTheStart($rightAst->pattern)
            && (!$spliced || (!AutoPossession::meetsLastByteWhereSpliced($leftAst, $target) && !AutoPossession::meetsLastByteWhereSpliced($rightAst, $target)
                && !AutoPossession::meetsNonSpaceWhereSpliced($leftAst, $target) && !AutoPossession::meetsNonSpaceWhereSpliced($rightAst, $target)
                && !AutoPossession::meetPropertyApartWhereSpliced($leftAst, $rightAst, $target)
                && !NewlineSequencePossession::meetApartWhereSpliced($leftAst, $rightAst)));
    }

    /**
     * Whether PCRE2 may make a repeat possessive in one of the patterns as
     * if the byte 0xFF were no word character, where the target's tables
     * may hold it in "\w", as if "\S" shared no character with "\h" or
     * "\v", where it may take one of theirs, or as if a property shared
     * none with another item, where they share one.
     */
    private static function holdsRepeatMadePossessiveAmiss(PcreTarget $target, RegexNode ...$asts): bool
    {
        foreach ($asts as $ast) {
            if (null !== AutoPossession::repeatMadePossessiveBesideLastByte($ast, $target) || null !== AutoPossession::repeatMadePossessiveBesideNonSpace($ast, $target)
                || null !== AutoPossession::repeatMadePossessiveBesideProperty($ast, $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The part of the pattern the PCRE2 judged reads otherwise than it is
     * written, where a later release does not, with the refusal it meets:
     * before 10.44 a run in an atomic group (see RunInAtomicGroup), before
     * 10.40 a class of the two cases of a letter repeated twice or more (see
     * RepeatedCasePair), or a lookbehind (see misreadLookbehind()).
     *
     * @param bool $spliced whether the pattern may stand after other text, spliced into a larger one
     *
     * @return array{NodeInterface, string}|null
     */
    private static function misread(PcreTarget $target, RegexNode $ast, bool $spliced = false): ?array
    {
        if (!$target->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched)) {
            $atomic = RunInAtomicGroup::misread($ast->pattern, $ast->flags, spliced: $spliced);
            if (null !== $atomic) {
                return [$atomic, RunInAtomicGroup::MESSAGE];
            }
        }

        $pair = RepeatedCasePair::misread($ast, $target);

        return null === $pair ? self::misreadLookbehind($target, $ast) : [$pair, RepeatedCasePair::MESSAGE];
    }

    /**
     * The first lookbehind the PCRE2 judged misreads, with the refusal it
     * meets: before 10.35 one it may give no length (see
     * LookbehindWithoutLength), and before 10.46 one with a branch of more
     * than one length after a first one of one length (see
     * VaryingLookbehind).
     *
     * @return array{NodeInterface, string}|null
     */
    private static function misreadLookbehind(PcreTarget $target, RegexNode $ast): ?array
    {
        $unmeasured = LookbehindWithoutLength::in($ast, $target);
        if (null !== $unmeasured) {
            return [$unmeasured, LookbehindWithoutLength::MESSAGE];
        }

        $varying = VaryingLookbehind::misread($ast, $target);

        return null === $varying ? null : [$varying, VaryingLookbehind::AFTER_ONE_LENGTH_MESSAGE];
    }

    /**
     * Whether the pattern spells what misread() looks for: a lookbehind, an
     * atomic group or a count, which a "+" makes possessive, a space or a
     * comment before it under "x".
     */
    private static function mayMisread(PcreTarget $target, string $pattern): bool
    {
        return self::mayMisreadLookbehind($target, $pattern)
            || ((str_contains($pattern, '(?>') || str_contains($pattern, '}')) && !$target->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched));
    }

    private static function mayMisreadLookbehind(PcreTarget $target, string $pattern): bool
    {
        return (str_contains($pattern, '(?<') || str_contains($pattern, '(*')) && !$target->supports(PcreFeature::LookbehindBranchReadAfterOneOfOneLength);
    }

    /**
     * Refuses a pattern with a lookbehind the target's PCRE2 misreads: a
     * negative one then holds where it should not, and the engine finds
     * "/(?<!x|b{1,2})b$/" in "bb", which its language does not hold (see
     * misreadLookbehind()). What else the engine misreads has it
     * miss matches alone (see refuseWhereMatchesMayBeMissed()).
     *
     * @throws ParserException
     * @throws ComplexityException
     */
    private function refuseMisreadLookbehinds(string ...$patterns): void
    {
        $target = $this->parser->target();
        foreach ($patterns as $pattern) {
            $misread = self::mayMisreadLookbehind($target, $pattern) ? self::misreadLookbehind($target, $this->parser->parse($pattern)) : null;
            if (null !== $misread) {
                throw new ComplexityException($misread[1], $misread[0]->getStartPosition(), $pattern);
            }
        }
    }

    /**
     * Refuses a pattern whose matches the target's PCRE2 may miss, looking
     * for the character a lookahead opening it asserts in the wrong place:
     * its language holds every match the engine finds, and some it does
     * not (see AssertedFirstCharacter). A pattern that spells no positive
     * lookahead, "(?=", "(?*" or a verb "(*", is not parsed again for it.
     * Nor is one read that the target misreads as written (see misread()).
     *
     * @throws ParserException
     * @throws ComplexityException
     */
    private function refuseWhereMatchesMayBeMissed(string ...$patterns): void
    {
        $target = $this->parser->target();
        // Under tables that give the byte 0xFF another case, PCRE2 may look
        // for it in its own case alone (see LastByteLookedForAlone).
        $lastByteHasACase = 0xFF !== CharacterTables::forLocale($target->locale)->otherCase(0xFF, $target);
        foreach ($patterns as $pattern) {
            if ($lastByteHasACase) {
                $ast = $this->parser->parse($pattern);
                $lastByte = LastByteLookedForAlone::in((new HirTranslator($target))->translate($ast), $target, HirTranslator::unicodeOf($ast));
                if (null !== $lastByte) {
                    throw new ComplexityException(LastByteLookedForAlone::MESSAGE, $lastByte->startPosition, $pattern);
                }
            }

            $misread = self::mayMisread($target, $pattern) ? self::misread($target, $this->parser->parse($pattern)) : null;
            if (null !== $misread) {
                throw new ComplexityException($misread[1], $misread[0]->getStartPosition(), $pattern);
            }

            if (!str_contains($pattern, '(?=') && !str_contains($pattern, '(?*') && !str_contains($pattern, '(*')) {
                continue;
            }

            $lookahead = AssertedFirstCharacter::lookahead($this->parser->parse($pattern), $target);
            if (null !== $lookahead) {
                throw new ComplexityException(HirToNfaTransformer::ASSERTED_FIRST_CHARACTER_MESSAGE, $lookahead->getStartPosition(), $pattern);
            }
        }
    }

    /**
     * Whether one of the patterns names the byte 0xFF where the target's
     * tables give it another case: PCRE2 may look for it in its own case
     * alone, after how the pattern spells it (see LastByteLookedForAlone).
     */
    private static function namesLastByteLookedForAlone(PcreTarget $target, RegexNode ...$asts): bool
    {
        foreach ($asts as $ast) {
            if (null !== LastByteLookedForAlone::named($ast, $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the target's PCRE2 may look for the character a lookahead
     * opening one of the patterns asserts in the wrong place, and skip a
     * start of a match the normal form says nothing of (see
     * AssertedFirstCharacter).
     */
    private static function holdsLookaheadLookedForAmiss(PcreTarget $target, RegexNode ...$asts): bool
    {
        foreach ($asts as $ast) {
            if (null !== AssertedFirstCharacter::lookahead($ast, $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether two patterns open with the same options, carry the same flags
     * but for an "s" or an "m" their normal forms apply, and define the
     * same groups: the options a pattern opens with, (*UTF) or a newline
     * convention, are no part of the normal form, and neither is what a
     * "(?(DEFINE)...)" holds, which only a subroutine call runs.
     */
    private static function sameSettings(RegexNode $leftAst, RegexNode $rightAst): bool
    {
        if (StartOptions::of($leftAst->source ?? '') !== StartOptions::of($rightAst->source ?? '')) {
            return false;
        }

        $otherFlags = static fn (string $flags): string => count_chars(str_replace(['s', 'm'], '', $flags), 3);
        if ($otherFlags($leftAst->flags) !== $otherFlags($rightAst->flags)) {
            return false;
        }

        return self::ofOneShape(self::defines($leftAst), self::defines($rightAst));
    }

    /**
     * Whether two lists of nodes are the same but for the positions of what
     * they hold.
     *
     * @param list<Hir>|list<NodeInterface> $left
     * @param list<Hir>|list<NodeInterface> $right
     */
    private static function ofOneShape(array $left, array $right): bool
    {
        $shapes = new Shapes();

        return array_map($shapes->number(...), $left) === array_map($shapes->number(...), $right);
    }

    /**
     * Whether two readings of the places two patterns differ at name the
     * same pairs of parts, positions aside.
     *
     * @param list<array{Hir, Hir, bool, bool}> $left
     * @param list<array{Hir, Hir, bool, bool}> $right
     */
    private static function sameSites(array $left, array $right, Shapes $shapes): bool
    {
        $numbered = static fn (array $site): array => [$shapes->number($site[0]), $shapes->number($site[1]), $site[2], $site[3]];

        return array_map($numbered, $left) === array_map($numbered, $right);
    }

    /**
     * @return list<DefineNode>
     */
    private static function defines(RegexNode $ast): array
    {
        $defines = [];
        NodeWalker::walk($ast, static function (NodeInterface $node) use (&$defines): ?TraversalAction {
            if ($node instanceof DefineNode) {
                $defines[] = $node;
            }

            return null;
        });

        return $defines;
    }

    /**
     * Whether the form holds a subroutine call, which may run any group
     * again elsewhere, or a verb or a callout, which act on how the engine
     * backtracks rather than on what it matches.
     */
    private static function enters(Hir $hir): bool
    {
        $pending = [$hir];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof OpaqueHir && ($node->node instanceof SubroutineNode || $node->node instanceof PcreVerbNode || $node->node instanceof CalloutNode)) {
                return true;
            }

            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * Whether a part holds characters, classes, alternatives and repetitions
     * that may give back only: the strings it matches say where it may end.
     */
    private static function plainPart(Hir $hir): bool
    {
        $pending = [$hir];
        while (null !== $node = array_pop($pending)) {
            $plain = $node instanceof LiteralHir || $node instanceof ClassHir || $node instanceof ConcatHir
                || $node instanceof AlternationHir || $node instanceof EmptyHir
                || ($node instanceof RepetitionHir && Greed::Possessive !== $node->greed);
            if (!$plain) {
                return false;
            }

            array_push($pending, ...$node->children());
        }

        return true;
    }

    /**
     * Whether no string the automaton accepts begins another it accepts:
     * no accepting state leads, in a step or more, to an accepting state.
     */
    private function prefixFree(Dfa $dfa): bool
    {
        $alphabet = $this->mergeAlphabetRanges($dfa, $dfa);
        $next = [];
        foreach ($dfa->states as $id => $state) {
            $next[$id] = [];
            foreach ($alphabet as [$start]) {
                $target = $state->transitionFor($start);
                if (null !== $target) {
                    $next[$id][$target] = true;
                }
            }
        }

        // The states an accepting state may be reached from, in no step or
        // more.
        $live = [];
        foreach ($dfa->states as $id => $state) {
            if ($state->isAccepting) {
                $live[$id] = true;
            }
        }
        do {
            $grown = false;
            foreach ($next as $id => $targets) {
                if (!isset($live[$id]) && [] !== array_intersect_key($targets, $live)) {
                    $live[$id] = true;
                    $grown = true;
                }
            }
        } while ($grown);

        foreach ($dfa->states as $id => $state) {
            if ($state->isAccepting && [] !== array_intersect_key($next[$id], $live)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the condition holds an anchor, an assertion or a lookbehind.
     */
    private static function assertsPosition(NodeInterface $condition): bool
    {
        $asserts = false;
        NodeWalker::walk($condition, static function (NodeInterface $node) use (&$asserts): ?TraversalAction {
            $asserts = $node instanceof AnchorNode || $node instanceof AssertionNode || $node instanceof KeepNode
                || ($node instanceof GroupNode && \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true));

            return $asserts ? TraversalAction::Stop : null;
        });

        return $asserts;
    }

    /**
     * Whether two patterns differ only in quantifiers over one character,
     * possessive on one side and greedy on the other, each possessive one,
     * read as greedy, giving nothing back: read through every call, nothing
     * that may follow it starts as its body does. Where the rest of a match
     * fails after the greedy one, it fails again on each character given
     * back, so both write what the pattern with each such quantifier greedy
     * writes. The options, the form and what each DEFINE holds are the same
     * but for those quantifiers.
     */
    private function possessivesGiveNothingBack(string $left, string $right, SolverOptions $options): bool
    {
        $translator = new HirTranslator($this->parser->target());
        $shapes = new Shapes();
        $read = [];
        foreach ([$left, $right] as $pattern) {
            $ast = $this->parser->parse($pattern);
            $form = $translator->translate($ast);
            $read[] = [StartOptions::of($ast->source ?? ''), count_chars($ast->flags, 3), ...self::greedless([$form, ...$translator->defined()], $shapes)];
        }

        if ($read[0] !== $read[1]) {
            return false;
        }

        try {
            $this->priorityNfa($left, $options, throughCalls: true);
            $this->priorityNfa($right, $options, throughCalls: true);
        } catch (ComplexityException) {
            return false;
        }

        return true;
    }

    /**
     * Each node of the forms, in the order a walk meets it, as the number
     * of its shape: its class, how many children it has and what it holds
     * besides them, a possessive quantifier over one character read as
     * greedy. The properties worked out from the nodes are left out, as a
     * possessive quantifier changes them.
     *
     * @param list<Hir> $forms
     *
     * @return list<int>
     */
    private static function greedless(array $forms, Shapes $shapes): array
    {
        $nodes = [];
        $pending = $forms;
        while (null !== $node = array_pop($pending)) {
            // A possessive quantifier over a group, capturing or not, keeps a
            // frame of the JIT for each run of the call around it: deep in
            // the calls, /x(?R)?(?:ab)++c/ runs out of the JIT stack where
            // /x(?R)?(?:ab)+c/ matches. Over one character, it outlasts the
            // greedy one.
            if ($node instanceof RepetitionHir && Greed::Possessive === $node->greed && self::oneCharacterAtATime($node->body)) {
                $node = new RepetitionHir($node->body, $node->min, $node->max, Greed::Greedy);
            }

            $nodes[] = $shapes->numberAlone($node);
            array_push($pending, ...$node->children());
        }

        return $nodes;
    }

    /**
     * Whether a repeated body is one character, of a set or not: no group.
     */
    private static function oneCharacterAtATime(Hir $body): bool
    {
        return $body instanceof ClassHir || ($body instanceof LiteralHir && 1 === \count($body->codePoints));
    }

    /**
     * Whether a possessive quantifier stands inside a group a subroutine
     * call runs, or anywhere in a pattern that calls itself whole. PCRE2's
     * JIT misses matches of such a pattern that its interpreter, which the
     * match solver reads, finds, once an attempt that ran the call failed:
     * /(a++)c(?1)d/ finds nothing in "acacad" with the JIT, from PCRE2 10.34
     * to 10.50, where the interpreter and /(a+)c(?1)d/ match "acad". The
     * possessive need give nothing back: no pattern of this shape is read.
     */
    private static function possessiveWhereACallRuns(string $pattern, RegexParser $parser): bool
    {
        // A pattern whose text holds no call, most of them, is not read
        // again.
        if (!self::holdsACall($pattern)) {
            return false;
        }

        $ast = $parser->parse($pattern);
        $groups = GroupIndex::of($ast->pattern);
        foreach ($groups->recursesWhole() ? [$ast->pattern] : $groups->subroutineTargets() as $called) {
            if (self::holdsPossessive($called)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the text may hold a call: "(?1)", "(?-1)", "(?+1)", "(?R)",
     * "(?&n)", "(?P>n)", "\g<n>". Read wider than a call: "(?-i)" and "\(?1"
     * count too.
     */
    private static function holdsACall(string $text): bool
    {
        return 1 === LibraryPcre::match('/\(\?(?:[R0-9+&-]|P>)|\\\\g[<\']/', $text);
    }

    /**
     * Of two patterns written apart, the first whose calls run a part that
     * repeats something some number of times (see
     * AutoPossession::repeatingPartsACallRuns()), or null when neither's
     * do. PCRE2 makes such a repeat possessive by how the whole pattern is
     * written, which the match solver does not read, and its JIT then
     * misses matches its interpreter finds: the part spelled otherwise,
     * "/(a+b)c(?1)d/" finds nothing in "abcabcabd" where "/((?:a)+b)c(?1)d/"
     * finds "abcabd", and the text before it too, where
     * "/(?:x){0}(a+b)c(?1)d/" finds "abcabd". The same pattern on both sides
     * runs alike. A pattern whose text holds no call is not parsed again.
     */
    private function repeatACallRunsWrittenApart(string $left, string $right): ?string
    {
        if ($left === $right) {
            return null;
        }

        foreach ([$left, $right] as $pattern) {
            if (self::holdsACall($pattern) && [] !== AutoPossession::repeatingPartsACallRuns($this->parser->parse($pattern)->pattern)) {
                return $pattern;
            }
        }

        return null;
    }

    private static function holdsPossessive(NodeInterface $node): bool
    {
        if ($node instanceof QuantifierNode && QuantifierType::Possessive === $node->type) {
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
     * @param bool $throughCalls whether a call that runs its own group again
     *                           is read through, for an automaton never run
     *                           for a match
     *
     * @throws ParserException
     * @throws ComplexityException
     */
    private function priorityNfa(string $pattern, SolverOptions $options, bool $throughCalls = false): PriorityNfa
    {
        $ast = $this->parser->parse($pattern);

        // These flags change nothing the tree does not already say.
        $unsupported = array_diff(Bytes::split($ast->flags), ['i', 'm', 's', 'u', 'x', 'D', 'U', 'n', 'J', 'S', 'X', 'r']);
        if ([] !== array_filter($unsupported, static fn (string $flag): bool => '' !== $flag)) {
            throw new ComplexityException('Unsupported regex flags for the match solver: '.implode(', ', $unsupported).'.', 0, $pattern);
        }

        RegularSubsetValidator::assertNewlineConvention($ast, $pattern);
        RegularSubsetValidator::assertEmptyMatchesAllowed($ast, $pattern);

        $target = $this->parser->target();

        // Without "u", PCRE2 makes a repeat of the byte 0xFF possessive
        // before "\w", and one of "\w" before that byte, as if 0xFF were no
        // word character, whatever the tables say.
        $lastByte = AutoPossession::repeatMadePossessiveBesideLastByte($ast, $target);
        if (null !== $lastByte) {
            throw new ComplexityException(PriorityNfaBuilder::LAST_BYTE_MESSAGE, $lastByte->getStartPosition(), $pattern);
        }

        // So does it a repeat of "\h" or "\v" before "\S", and one of "\S"
        // before "\h", "\v" or "\R", as if they shared no character.
        $nonSpace = AutoPossession::repeatMadePossessiveBesideNonSpace($ast, $target);
        if (null !== $nonSpace) {
            throw new ComplexityException(PriorityNfaBuilder::NON_SPACE_MESSAGE, $nonSpace->getStartPosition(), $pattern);
        }

        // So does it a repeat of a property before another one its table
        // holds apart, though the two share a character.
        $besideProperty = AutoPossession::repeatMadePossessiveBesideProperty($ast, $target);
        if (null !== $besideProperty) {
            throw new ComplexityException(PriorityNfaBuilder::PROPERTY_MESSAGE, $besideProperty->getStartPosition(), $pattern);
        }

        // So does it a repeat of the dot before "\R", and one of "\R" before
        // a dot or "\s", as if "\R" took no character they take.
        $besideNewlineSequence = NewlineSequencePossession::repeat($ast);
        if (null !== $besideNewlineSequence) {
            throw new ComplexityException(HirToNfaTransformer::NEWLINE_SEQUENCE_MESSAGE, $besideNewlineSequence->getStartPosition(), $pattern);
        }

        // Older releases read some patterns otherwise than they are written.
        $misread = self::misread($target, $ast);
        if (null !== $misread) {
            throw new ComplexityException($misread[1], $misread[0]->getStartPosition(), $pattern);
        }

        $translator = new HirTranslator($target);
        $form = $translator->translate($ast);

        // PCRE2 may look for the byte 0xFF in its own case alone, though
        // the tables give it another.
        $lastByteAlone = LastByteLookedForAlone::in($form, $target, $ast->isUnicode());
        if (null !== $lastByteAlone) {
            throw new ComplexityException(LastByteLookedForAlone::MESSAGE, $lastByteAlone->startPosition, $pattern);
        }

        // The JIT hides what follows from a lookbehind that has a branch of
        // more than one length, and the interpreter does not.
        $varying = VaryingLookbehind::readingAhead($ast, $form, ...$translator->defined());
        if (null !== $varying) {
            throw new ComplexityException(VaryingLookbehind::MESSAGE, $varying->startPosition, $pattern);
        }

        // Under "(*CRLF)" a dot reads a "\r" alone but not one before a
        // "\n", through a lookahead, which the match solver does not model.
        $crLf = $translator->crLfNewline();
        $dot = null === $crLf ? null : RegularSubsetValidator::crLfDot($form, $crLf, true);
        if (null !== $dot) {
            throw new ComplexityException('Under (*CRLF) the dot reads a "\r" alone but not one before a "\n", which the match solver does not model.', $dot->startPosition, $pattern);
        }

        // The search may skip the start between a "\r" and the "\n" after
        // it, and the JIT not always where the interpreter does: a match
        // that may start there, with a "\n" or empty, moves with what the
        // pattern writes and with the JIT, unless the pattern is one whose
        // search tries every start.
        if (\in_array(StartOptions::newline($ast->source ?? ''), ['CRLF', 'ANYCRLF', 'ANY'], true) && self::mayStartBetweenCrAndLf($form) && !SearchStarts::triesEveryStart($ast)) {
            throw new ComplexityException(self::START_BETWEEN_CR_AND_LF_MESSAGE, 0, $pattern);
        }

        // The JIT of PCRE2 10.32 to 10.42 keeps the groups of a possessive
        // repeat from an earlier start, and 10.33 ignores a possessive
        // "{1}+". A target that names no locale but C may run under any:
        // without "u" the tables a class is read under past ASCII are not
        // known.
        $builder = new PriorityNfaBuilder(
            $options->maxNfaStates,
            $pattern,
            groupsOfPossessivesCleared: $target->supports(PcreFeature::PossessiveRepeatGroupsClearedEachStart),
            localeBound: LocaleBoundClasses::of($ast, $target),
            possessiveOnceIsAtomic: $target->supports(PcreFeature::PossessiveRepeatOnceIsAtomic),
        );
        $nfa = $builder->build($form, $ast->isUnicode(), $ast->pattern, $translator->defined(), $throughCalls);

        // PCRE2 may look for the character a lookahead opening the pattern
        // asserts in the wrong place, and skip a start of a match.
        $lookahead = AssertedFirstCharacter::lookahead($ast, $target);
        if (null !== $lookahead) {
            throw new ComplexityException(PriorityNfaBuilder::ASSERTED_FIRST_CHARACTER_MESSAGE, $lookahead->getStartPosition(), $pattern);
        }

        return $nfa;
    }

    /**
     * Whether the match solver builds one automaton for both patterns, each
     * possessive quantifier that gives nothing back read as the greedy one:
     * such patterns run alike wherever a search starts, whatever stands
     * before it.
     */
    private function buildsOneAutomaton(string $left, string $right): bool
    {
        $options = new SolverOptions();

        try {
            return $this->priorityNfa($left, $options)->runsAs($this->priorityNfa($right, $options));
        } catch (ComplexityException) {
            return false;
        }
    }

    /**
     * Whether a match may start between a "\r" and the "\n" after it: one
     * may be empty, or start with a "\n".
     */
    private static function mayStartBetweenCrAndLf(Hir $form): bool
    {
        return false !== $form->properties->nullable || null === $form->properties->first || $form->properties->first->contains(0x0A);
    }

    /**
     * The starts a search for the pattern tries, with the JIT and without:
     * true for every one, said as well where no match starts between a
     * "\r" and the "\n" after it, the one start the engine may go past;
     * false for every one but that one; null where what the pattern writes
     * does not say, and the JIT and the interpreter may choose apart.
     */
    private static function searchesFromEveryStart(RegexNode $ast, Hir $form): ?bool
    {
        if (!\in_array(StartOptions::newline($ast->source ?? ''), ['CRLF', 'ANYCRLF', 'ANY'], true) || !self::mayStartBetweenCrAndLf($form) || SearchStarts::triesEveryStart($ast)) {
            return true;
        }

        return SearchStarts::skipsTheStartBetweenCrAndLf($ast, $form) ? false : null;
    }

    /**
     * Whether a search for either pattern surely tries the starts a search
     * for the other tries. Under (*CRLF), (*ANYCRLF) or (*ANY) the engine
     * may go past the start between a "\r" and the "\n" after it, and
     * whether it does hangs on how a pattern is written, not on what it
     * matches: "/(*ANYCRLF)\n{0}\s\z/" writes a "\n" and finds the "\n" of
     * "\r\n", where "/(*ANYCRLF)\s\z/" finds nothing.
     */
    private static function triesTheSameStarts(RegexNode $leftAst, Hir $leftHir, RegexNode $rightAst, Hir $rightHir): bool
    {
        $left = self::searchesFromEveryStart($leftAst, $leftHir);

        return null !== $left && $left === self::searchesFromEveryStart($rightAst, $rightHir);
    }

    /**
     * @param array{Nfa, Nfa}|null $nfas the NFAs of both patterns, when a lazy search built them
     *
     * @throws ComplexityException
     *
     * @return array{0: Dfa, 1: Dfa}
     */
    private function buildDfas(string $left, string $right, SolverOptions $options, ?array $nfas = null): array
    {
        if ($left === $right) {
            $dfa = $this->buildDfa($left, $options, $nfas[0] ?? null);

            return [$dfa, $dfa];
        }

        $leftDfa = $this->buildDfa($left, $options, $nfas[0] ?? null);
        $rightDfa = $this->buildDfa($right, $options, $nfas[1] ?? null);

        // A pattern read as UTF-8 and one read as bytes, as "(*UTF)" or "u"
        // on one side only: the one read as bytes reads each character of a
        // UTF-8 subject as its bytes, and both are compared on the valid
        // UTF-8 strings, the only subjects the other one matches.
        if (($leftDfa->maxCodePoint > self::MAX_BYTE) !== ($rightDfa->maxCodePoint > self::MAX_BYTE)) {
            return $leftDfa->maxCodePoint > self::MAX_BYTE ? [$leftDfa, Utf8Reading::of($rightDfa)] : [Utf8Reading::of($leftDfa), $rightDfa];
        }

        return [$leftDfa, $rightDfa];
    }

    /**
     * @param Nfa|null $nfa the pattern's NFA, when it is built already
     *
     * @throws ParserException
     * @throws ComplexityException
     */
    private function buildDfa(string $pattern, SolverOptions $options, ?Nfa $nfa = null): Dfa
    {
        $cacheKey = null;
        if (null !== $this->dfaCache) {
            $cacheKey = $this->cacheKey($pattern, $options);
            $cached = $this->dfaCache->load($cacheKey);
            if (null !== $cached) {
                return $cached;
            }
        }

        $dfa = (new DfaBuilder())->determinize($nfa ?? $this->buildNfa($pattern, $this->parser->parse($pattern), $options), $options);

        if (null !== $this->dfaCache && null !== $cacheKey) {
            $this->dfaCache->write($cacheKey, $dfa);
        }

        return $dfa;
    }

    /**
     * @throws ComplexityException
     */
    private function buildNfa(string $pattern, RegexNode $ast, SolverOptions $options): Nfa
    {
        $hir = (new RegularSubsetValidator())->assertSupported($ast, $pattern, $options, $this->parser->target());
        $newline = StartOptions::newline($ast->source ?? '');
        $transformer = new HirToNfaTransformer($pattern, HirTranslator::unicodeOf($ast), newline: $newline);
        $nfa = $transformer->transform($hir, $options);

        // Under these conventions a search may skip the start between a
        // "\r" and the "\n" after it: where the pattern writes neither, and
        // after its first try where a "^" under /m or a ".*" leads it, which
        // the JIT does not always follow. It skips no other start, so where
        // no match starts there but where another starts too, the subjects
        // a match is found in are the same whatever the engine skips. A
        // pattern that writes a "\r" or a "\n", and that no "^" nor ".*"
        // leads, is searched from every start, and read as written; one of
        // a character or less that writes neither is searched from every
        // start but that one, and read so.
        $everyStart = self::searchesFromEveryStart($ast, $hir);
        if (MatchMode::Partial === $options->matchMode && true !== $everyStart) {
            $skipping = $transformer->transform($hir, $options, true);
            if (false === $everyStart) {
                return $skipping;
            }

            $builder = new DfaBuilder();
            $differ = static fn (bool $left, bool $right): bool => $left !== $right;
            if (null !== $this->findExample($builder->determinize($nfa, $options), $builder->determinize($skipping, $options), $differ, $options)) {
                throw new ComplexityException(self::START_BETWEEN_CR_AND_LF_MESSAGE, 0, $pattern);
            }
        }

        return $nfa;
    }

    /**
     * The NFAs of both patterns, for the lazy search; null where the eager
     * search answers: under the Eager strategy, or for a pattern read as
     * UTF-8 beside one read as bytes, which the eager search reads through
     * the UTF-8 of each character. The modes are read from the patterns
     * before any NFA is built. A DFA cache does not choose the search: it
     * keeps what the eager one compiles, once the lazy one gave up.
     *
     * @throws ComplexityException
     *
     * @return array{Nfa, Nfa}|null
     */
    private function lazyNfas(string $left, string $right, SolverOptions $options): ?array
    {
        if (SolverStrategy::Lazy !== $options->strategy()) {
            return null;
        }

        $leftAst = $this->parser->parse($left);
        $rightAst = $left === $right ? $leftAst : $this->parser->parse($right);
        if (HirTranslator::unicodeOf($leftAst) !== HirTranslator::unicodeOf($rightAst)) {
            return null;
        }

        $leftNfa = $this->lazyNfa($left, $leftAst, $options);

        return [$leftNfa, $left === $right ? $leftNfa : $this->lazyNfa($right, $rightAst, $options)];
    }

    /**
     * The NFA of a pattern for the lazy search, built once for a solver
     * that keeps its automata: beside its DFA cache, under the key the DFA
     * of the pattern takes there.
     *
     * @throws ComplexityException
     */
    private function lazyNfa(string $pattern, RegexNode $ast, SolverOptions $options): Nfa
    {
        if (null === $this->dfaCache) {
            return $this->buildNfa($pattern, $ast, $options);
        }

        $kept = KeptNfas::beside($this->dfaCache);
        $key = $this->cacheKey($pattern, $options);
        $nfa = $kept->get($key);
        if (null === $nfa) {
            $nfa = $this->buildNfa($pattern, $ast, $options);
            $kept->set($key, $nfa);
        }

        return $nfa;
    }

    /**
     * Both NFAs packed over one alphabet, and whether a witness is spelled
     * in bytes.
     *
     * @param array{Nfa, Nfa} $nfas
     *
     * @throws ComplexityException
     *
     * @return array{PackedNfa, PackedNfa, bool}
     */
    private function packed(array $nfas, SolverOptions $options): array
    {
        $budget = null === $options->maxTransitionsProcessed ? null : new WorkBudget($options->maxTransitionsProcessed, 'determinize', 0, 0, 0);
        [$left, $right] = PackedNfa::packPair($nfas[0], $nfas[1], $budget);

        return [$left, $right, $nfas[0]->maxCodePoint <= self::MAX_BYTE];
    }

    /**
     * The least shortest string the left NFA matches and the right one
     * does not, the right one determinized as the search reaches it.
     *
     * @throws ComplexityException
     */
    private function lazyDifference(PackedNfa $left, PackedNfa $right, bool $bytes, SolverOptions $options): ?string
    {
        $budget = null === $options->maxTransitionsProcessed ? null : new WorkBudget($options->maxTransitionsProcessed, 'determinize', 0, 0, 0);
        $classes = (new ProductSearch($options))->difference($left, new LazyDfa($right, $options->maxDfaStates, $budget, $options->statesRead()));

        return null === $classes ? null : ProductSearch::spell($classes, $left->alphabet, $bytes);
    }

    private function cacheKey(string $pattern, SolverOptions $options): string
    {
        return self::dfaCacheKey($pattern, $this->parser->target()->cacheKey(), $options, \PCRE_VERSION, $this->parser->limitsKey());
    }

    /**
     * @param callable(bool, bool): bool $acceptPredicate
     */
    private function findExample(Dfa $left, Dfa $right, callable $acceptPredicate, SolverOptions $options): ?string
    {
        $startLeft = $left->startState;
        $startRight = $right->startState;
        $rightStateCount = \count($right->states);
        $startKey = $this->pairKey($startLeft, $startRight, $rightStateCount);
        $alphabetRanges = $this->mergeAlphabetRanges($left, $right);
        $symbols = $this->productClasses($alphabetRanges, $left, $right);

        // Both alphabets the bytes: a witness is a byte, not the UTF-8 of
        // its value; with a code point alphabet anywhere it is a character.
        $byteExample = $left->maxCodePoint <= self::MAX_BYTE && $right->maxCodePoint <= self::MAX_BYTE;

        if ($acceptPredicate($left->getState($startLeft)->isAccepting, $right->getState($startRight)->isAccepting)) {
            return '';
        }

        $budget = new WorkBudget($options->maxTransitionsProcessed, 'comparison', 1, 0, \count($symbols));
        $transitions = 0;

        /** @var \SplQueue<array{int, int, int}> $queue */
        $queue = new \SplQueue();
        $queue->enqueue([$startLeft, $startRight, $startKey]);

        /** @var array<int, bool> $visited */
        $visited = [$startKey => true];
        /** @var array<int, array{0:int, 1:int}|null> $previous */
        $previous = [$startKey => null];

        while (!$queue->isEmpty()) {
            $item = $queue->dequeue();
            [$leftStateId, $rightStateId, $currentKey] = $item;
            $leftState = self::DEAD === $leftStateId ? null : $left->getState($leftStateId);
            $rightState = self::DEAD === $rightStateId ? null : $right->getState($rightStateId);

            $leftTargets = $leftState?->classTargets() ?? [];
            $rightTargets = $rightState?->classTargets() ?? [];
            foreach ($symbols as [$symbol, $leftClass, $rightClass]) {
                $budget->updateStats(\count($visited), $transitions, \count($symbols));
                $budget->consume();
                $transitions++;
                $nextLeft = null === $leftState ? self::DEAD : (null !== $leftClass ? ($leftTargets[$leftClass] ?? null) : $leftState->transitionFor($symbol));
                $nextLeft ??= self::DEAD;
                $nextRight = null === $rightState ? self::DEAD : (null !== $rightClass ? ($rightTargets[$rightClass] ?? null) : $rightState->transitionFor($symbol));
                $nextRight ??= self::DEAD;

                $nextKey = $this->pairKey($nextLeft, $nextRight, $rightStateCount);

                if (isset($visited[$nextKey])) {
                    continue;
                }

                // Bound retained predecessors and the queue before allocation.
                // A shortest witness follows at most this many predecessors.
                if (\count($visited) >= $options->maxDfaStates) {
                    throw new ComplexityException(\sprintf('The comparison explored more than %d pairs of DFA states.', $options->maxDfaStates), diagnostic: ['phase' => 'comparison', 'limit' => $options->maxDfaStates]);
                }

                $visited[$nextKey] = true;
                $previous[$nextKey] = [$currentKey, $symbol];

                $nextLeftState = self::DEAD === $nextLeft ? null : $left->getState($nextLeft);
                $nextRightState = self::DEAD === $nextRight ? null : $right->getState($nextRight);
                if ($acceptPredicate(null !== $nextLeftState && $nextLeftState->isAccepting, null !== $nextRightState && $nextRightState->isAccepting)) {
                    return $this->buildExample($nextKey, $previous, $byteExample);
                }

                $queue->enqueue([$nextLeft, $nextRight, $nextKey]);
            }
        }

        return null;
    }

    /**
     * One number per pair of states, the dead one counted in: it never
     * collides, the way a plain product would.
     */
    private function pairKey(int $left, int $right, int $rightStateCount): int
    {
        return ($left + 1) * ($rightStateCount + 1) + ($right + 1);
    }

    /**
     * @param array<int, array{0:int, 1:int}|null> $previous
     */
    private function buildExample(int $key, array $previous, bool $byteExample): string
    {
        $chars = [];
        $current = $key;
        while (null !== $previous[$current]) {
            [$prevKey, $char] = $previous[$current];
            $chars[] = $byteExample ? \chr($char) : (CodePointHelper::toString($char) ?? '');
            $current = $prevKey;
        }

        if ([] === $chars) {
            return '';
        }

        return implode('', \array_reverse($chars));
    }

    /**
     * The ranges of the merged alphabet grouped by what they read on each
     * side: two ranges in the same class of the left automaton and in the
     * same class (or range) of the right one move every pair of states
     * alike, so the first of them stands for both. A Unicode class cuts the
     * merged alphabet into hundreds of ranges and a handful of such pairs.
     * Each is the character the witness takes, the class it falls in on
     * the left and on the right, null on a side whose states hold their
     * ranges themselves, which is then read by the character. The pairs
     * come in the order of their first range, so the witness found is the
     * one the ranges give.
     *
     * @param array<int, AlphabetRange> $ranges
     *
     * @return list<array{int, int|null, int|null}>
     */
    private function productClasses(array $ranges, Dfa $left, Dfa $right): array
    {
        $leftAlphabet = $left->alphabet;
        $rightAlphabet = $right->alphabet;
        $leftRanges = $leftAlphabet ?? new Alphabet(array_column($left->alphabetRanges, 0), array_column($left->alphabetRanges, 1), [], [], 0);
        $rightRanges = $rightAlphabet ?? new Alphabet(array_column($right->alphabetRanges, 0), array_column($right->alphabetRanges, 1), [], [], 0);

        $seen = [];
        $classes = [];
        foreach ($ranges as [$start]) {
            $leftRange = $leftRanges->rangeOf($start);
            $rightRange = $rightRanges->rangeOf($start);
            $leftClass = null === $leftAlphabet || null === $leftRange ? null : $leftAlphabet->classOfRange[$leftRange];
            $rightClass = null === $rightAlphabet || null === $rightRange ? null : $rightAlphabet->classOfRange[$rightRange];

            // A side read by the character, or a character outside a
            // side's alphabet, keeps its range apart.
            $key = (null === $leftClass ? 'r'.($leftRange ?? 'x'.$start) : 'c'.$leftClass).':'.(null === $rightClass ? 'r'.($rightRange ?? 'x'.$start) : 'c'.$rightClass);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $classes[] = [$start, null === $leftRange ? null : $leftClass, null === $rightRange ? null : $rightClass];
        }

        return $classes;
    }

    /**
     * @return array<int, AlphabetRange>
     */
    private function mergeAlphabetRanges(Dfa $left, Dfa $right): array
    {
        $min = \min($left->minCodePoint, $right->minCodePoint);
        $max = \max($left->maxCodePoint, $right->maxCodePoint);

        $boundaries = [
            $min => true,
            $max + 1 => true,
        ];

        foreach ([$left, $right] as $dfa) {
            $ranges = $dfa->alphabetRanges;
            if ([] === $ranges) {
                $ranges = [[$dfa->minCodePoint, $dfa->maxCodePoint]];
            }

            foreach ($ranges as [$start, $end]) {
                $boundaries[$start] = true;
                if ($end + 1 <= $max + 1) {
                    $boundaries[$end + 1] = true;
                }
            }
        }

        /** @var array<int> $points */
        $points = \array_keys($boundaries);
        \sort($points, \SORT_NUMERIC);

        $ranges = [];
        $count = \count($points);
        for ($i = 0; $i < $count - 1; $i++) {
            $start = $points[$i];
            $end = $points[$i + 1] - 1;

            if ($start > $max) {
                break;
            }

            $end = \min($end, $max);
            if ($start > $end) {
                continue;
            }

            // The Unicode alphabet has a hole where the surrogates would
            // be: a partition range may fall inside it, or start there and
            // run past it, and the probe of a range must name a character
            // a real subject can hold.
            if ($start >= 0xD800 && $end <= 0xDFFF) {
                continue;
            }
            if ($start >= 0xD800 && $start <= 0xDFFF) {
                $start = 0xE000;
            }

            $ranges[] = [$start, $end];
        }

        if ([] === $ranges) {
            $ranges[] = [$min, $max];
        }

        return $ranges;
    }
}
