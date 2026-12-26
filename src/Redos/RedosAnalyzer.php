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

namespace PHPRegex\Redos;

use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Analysis\LiteralExtractor;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\PatternParser;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Redos\Backtrack\AttemptWeight;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\ProofResult;
use PHPRegex\Redos\Backtrack\SearchCostProver;
use PHPRegex\Redos\Backtrack\WitnessReplayer;

/**
 * The ReDoS verdict of a pattern. The backtracking model proves the
 * complexity class of one match attempt and builds the witness; outside
 * the model, or over its budget, the structural heuristics decide, and the
 * result says which of the two it is.
 */
final class RedosAnalyzer
{
    /**
     * The version of the model a verdict was computed with, bumped when the
     * model changes.
     */
    public const ANALYSIS_VERSION = '2';

    /**
     * The literals a match ends with that the replay weaves into its
     * witnesses, at most.
     */
    private const MAX_WOVEN_LITERALS = 4;

    /**
     * The advice for the loop of a proven exponential attempt: committed,
     * its rounds read the attack one way.
     */
    private const EXPONENTIAL_ADVICE = 'Make the risky part possessive, or wrap it in an atomic group (?>...), where no match needs it to give back what it read: its rounds then read the attack one way.';

    /**
     * The advice for the first loop of a proven polynomial chain:
     * committed, it gives nothing back for the loops after it to read
     * again.
     */
    private const POLYNOMIAL_ADVICE = 'Make the risky part possessive, or wrap it in an atomic group (?>...), where no match needs it to give back what it read: the loops after it then read the attack once.';

    private readonly RegexParser $parser;

    private readonly IgnoreList $ignoreList;

    private readonly RedosOptions $options;

    /**
     * @param RegexParser|null                 $parser             reads and judges the patterns; one for the running engine when null
     * @param array<string>                    $ignoredPatterns    the patterns analyze() skips, as IgnoreList reads them
     * @param ConfirmationRunnerInterface|null $confirmationRunner replays a heuristic verdict in confirmed mode; the library's when null
     * @param RedosOptions|null                $options            the options of a call that names none; the defaults when null
     */
    public function __construct(
        ?RegexParser $parser = null,
        array $ignoredPatterns = [],
        private readonly ?ConfirmationRunnerInterface $confirmationRunner = null,
        ?RedosOptions $options = null,
    ) {
        $this->parser = $parser ?? RegexParser::create();
        $this->ignoreList = new IgnoreList($ignoredPatterns, $this->parser->target());
        $this->options = $options ?? new RedosOptions();
    }

    /**
     * The verdict of a pattern, read as the options say: those of the call,
     * whole, or the analyzer's own when the call names none.
     */
    public function analyze(string $regex, ?RedosOptions $options = null): RedosAnalysis
    {
        return $this->analysis($regex, $options ?? $this->options, false);
    }

    /**
     * The verdict of a pattern that a loop runs through preg_match(),
     * called again where each match ends and one byte on after an empty
     * one, with no retry there, as the generator nette/utils'
     * Strings::matchAll() returns under "lazy" does: what analyze() gives,
     * with the cost of that loop as $everyMatchSearchCost, in place of the
     * one of the functions that look for every match.
     *
     * @internal the linter prices the calls that run such a loop
     */
    public function analyzeMatchLoop(string $regex, ?RedosOptions $options = null): RedosAnalysis
    {
        return $this->analysis($regex, $options ?? $this->options, true);
    }

    /**
     * The verdict of a pattern that preg_match() runs from an offset past
     * the subject's start: what analyze() gives, with the cost of the
     * search from there as $everyMatchSearchCost, in place of the one of
     * the functions that look for every match. That search starts after a
     * character, where "^" without m and "\A" fail and "\G" holds. With
     * $everyMatch, the call is preg_match_all(): its loop goes on from
     * there, retrying after each empty match.
     *
     * @internal the linter prices the calls given an offset
     */
    public function analyzeFromOffset(string $regex, ?RedosOptions $options = null, bool $everyMatch = false): RedosAnalysis
    {
        return $this->analysis($regex, $options ?? $this->options, false, true, $everyMatch);
    }

    /**
     * Whether analyze($regex) proves one attempt linear, from the proof
     * alone: no heuristics, no witness, no cost of the search, and nothing
     * of the pattern kept in the parser.
     *
     * @internal the repair of a pattern asks it of every rewrite it tries
     */
    public function provesSafe(string $regex): bool
    {
        if ($this->shouldIgnore($regex)) {
            return false;
        }

        try {
            $parser = $this->parser->withoutCache();
            // A valid pattern comes with the tree it was judged on, any
            // other with none.
            $ast = $parser->validate($regex)->ast;
            if (null === $ast) {
                return false;
            }

            // The outcome holds a result only where the model met no limit.
            return RedosComplexity::Linear === $this->prover($this->options)->prove($ast, $regex, $parser->target())->result?->complexity;
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * @param bool $matchLoop  whether the loop of every match is one that calls preg_match() itself
     * @param bool $fromOffset whether the call is given an offset past the subject's start
     * @param bool $everyMatch whether that call is preg_match_all(), in place of preg_match()
     */
    private function analysis(string $regex, RedosOptions $options, bool $matchLoop, bool $fromOffset = false, bool $everyMatch = false): RedosAnalysis
    {
        $mode = $options->mode;
        $threshold = $options->threshold;
        $confirmOptions = $options->confirmation;

        if (RedosMode::Off === $mode || $this->shouldIgnore($regex)) {
            return RedosAnalysis::skipped($mode, $this->parser->target());
        }

        try {
            $parser = $this->parser;
            $ast = $parser->parse($regex);

            // A pattern the library's static checks reject is never proven
            // safe: PCRE refuses to compile it.
            $validation = $parser->validate($regex);
            if (!$validation->isValid) {
                return RedosAnalysis::failed($mode, $validation->error ?? 'The pattern is invalid.', null, $parser->target());
            }

            // Every replay runs under these: less deep where the pattern holds
            // more captures than a deep run has the memory for.
            if (RedosMode::Confirmed === $mode) {
                $confirmOptions = AttemptWeight::of($ast, $regex)->replayed($confirmOptions ?? new ConfirmationOptions());
            }

            $outcome = $this->prover($options)->prove($ast, $regex, $parser->target());
            $proof = $outcome->result;
            $limit = $outcome->limit;
            $proofKind = match (true) {
                null === $limit => RedosProof::Proven,
                $limit->budgetExceeded => RedosProof::BudgetExceeded,
                default => RedosProof::Heuristic,
            };
            $keepsAbstractions = null !== $limit && ($limit->budgetExceeded || $limit->approximated);
            $reason = $limit?->abstraction;

            // A proof settles the verdict: the structural heuristics would
            // only guess at a risk it rules out, or name another part than
            // the one its attack pumps, so they do not run, and the result
            // carries none of their findings. A proven risk names the loop
            // the proof found, and one advice for its class. A lower bound
            // settles what the attack costs, not what a worse one would:
            // there the heuristics raise the severity, and nothing else.
            $severity = null === $proof ? RedosSeverity::Safe : self::provenSeverity($proof);
            if (null === $proof || $proof->isLowerBound) {
                // The sets hold the bytes above ASCII the pattern writes and
                // those a complement takes. Another locale's tables than
                // PCRE2's own may put any byte in a type or a case: the sets
                // read both from them, and (*UCP) gives a byte the case of its
                // character from the target's PCRE2 10.35 on. A loop whose
                // branches start alike is put to the proof alone.
                $profiler = new RedosProfiler(
                    CharSetAnalyzer::forRegex($ast, true, $parser->target()->locale, $parser->target()->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf)),
                    $this->provenLinearAlone($ast, $parser, $options),
                );
                $ast->accept($profiler);
                $heuristics = $profiler->getResult();
                $severity = $heuristics['severity']->rank() > $severity->rank() ? $heuristics['severity'] : $severity;
                $culprit = $profiler->getCulpritNode();
                $hotspots = $profiler->getHotspots();
            }

            if (null !== $proof) {
                [$heuristics, $culprit, $hotspots] = self::proven($proof, $severity, $ast);
            }

            $witness = null === $proof || null === $proof->pump
                ? null
                : new RedosWitness((string) $proof->prefix, $proof->pump, (string) $proof->suffix, $proof->unicode, $proof->withoutMatches ? WitnessCall::WithoutMatches : WitnessCall::WithMatches, $proof->minRepetitions, $proof->minRepetitionsUnderJit);

            // One attempt proven linear: what the retries of the search cost,
            // replayed in confirmed mode when its severity, that of a proven
            // quadratic attempt, reaches the threshold; when the search costs
            // nothing found, what PHP's retry after an empty match, or the
            // attempt that finds each short match, costs the functions that
            // look for every match. A witness of either search through a
            // shape the model does not read exactly, which no replay
            // confirms, leaves it unread: the proof of one attempt stands,
            // and the abstractions say the search was not read, which no
            // proof of safety then covers.
            $searchCost = null;
            $everyMatchSearchCost = null;
            $unread = false;
            $unreadSearch = false;
            if (RedosComplexity::Linear === $proof?->complexity) {
                $prover = new SearchCostProver();
                $replay = RedosMode::Confirmed === $mode && RedosSeverity::Medium->rank() >= $threshold->rank();
                $searchCost = $prover->find($regex, $ast, $outcome, $replay, $parser->target(), $confirmOptions);
                $unreadSearch = false === $searchCost;
                $searchCost = $searchCost ?: null;
                $everyMatch = match (true) {
                    null !== $searchCost => null,
                    $fromOffset && $everyMatch => $prover->findEveryMatchFromOffset($regex, $ast, $outcome, $replay, $parser->target(), $confirmOptions),
                    $fromOffset => $prover->findFromOffset($regex, $ast, $outcome, $replay, $parser->target(), $confirmOptions),
                    $matchLoop => $prover->findMatchLoop($regex, $ast, $outcome, $replay, $parser->target(), $confirmOptions),
                    default => $prover->findEveryMatch($regex, $ast, $outcome, $replay, $parser->target(), $confirmOptions),
                };
                $unread = false === $everyMatch;
                $everyMatchSearchCost = $everyMatch ?: null;
            }

            $analysis = new RedosAnalysis(
                severity: $severity,
                score: self::score($severity),
                vulnerablePart: $heuristics['vulnerablePattern'],
                recommendations: array_values($heuristics['recommendations']),
                trigger: $heuristics['trigger'],
                confidence: null === $proof ? ($heuristics['confidence'] ?? RedosConfidence::Low) : self::provenConfidence($proof, null),
                falsePositiveRisk: $heuristics['falsePositiveRisk'],
                findings: array_values($heuristics['findings']),
                suggestedRewrite: $heuristics['suggestedRewrite'],
                culpritNode: $culprit,
                hotspots: $hotspots,
                mode: $mode,
                complexity: $proof->complexity ?? RedosComplexity::Unknown,
                degree: $proof?->degree,
                proof: $proofKind,
                witness: $witness,
                abstractions: RedosProof::Proven === $proofKind || $keepsAbstractions
                    ? [...$outcome->abstractions, ...(null === $reason ? [] : [$reason]), ...($unreadSearch ? [SearchCostProver::UNREAD_SEARCH] : []), ...($unread ? [SearchCostProver::UNREAD] : [])]
                    : [],
                upperBoundDegree: $outcome->stepBound,
                searchCost: $searchCost,
                everyMatchSearchCost: $everyMatchSearchCost,
                target: $parser->target(),
                isLowerBound: $proof->isLowerBound ?? false,
            );

            if (RedosMode::Confirmed !== $mode || !$analysis->exceedsThreshold($threshold)) {
                return $analysis;
            }

            // The witness runs as the pattern runs: under the tables of the
            // target's locale.
            $confirmed = $analysis;
            CharacterTables::under($parser->target()->locale, function () use ($regex, $analysis, $proof, $confirmOptions, &$confirmed): void {
                $confirmed = $this->confirmed($regex, $analysis, $proof, $confirmOptions);
            });

            return $confirmed;
        } catch (ExceptionInterface $e) {
            return RedosAnalysis::failed($mode, $e->getMessage(), 'Analysis incomplete: '.$e->getMessage(), $this->parser->target());
        }
    }

    /**
     * Whether a loop of the pattern, read alone before an end that never
     * matches, "(?:...)(?!)", is proven linear: one that reads no text in
     * two ways, as "(?:a|ab)+" does not. A loop whose text does not read
     * alone, a reference or a call to a group outside it, is not; each text
     * is proven once, read through a parser that keeps nothing: the text
     * written for the proof stays out of the caller's caches. The proofs
     * share one budget of steps, the one the proof of the whole pattern
     * has: past it, a loop is not proven, whatever the number of loops.
     *
     * @param RedosOptions $budget the options of the analysis, for the budget of its proofs
     *
     * @return \Closure(QuantifierNode): bool
     */
    private function provenLinearAlone(RegexNode $ast, RegexParser $parser, RedosOptions $budget): \Closure
    {
        $source = $ast->source ?? '';
        $options = StartOptions::of($source);
        $proven = [];
        $reader = null;
        $pool = null;

        return function (QuantifierNode $loop) use ($ast, $parser, $source, $options, $budget, &$proven, &$reader, &$pool): bool {
            $text = substr($source, $loop->startPosition, $loop->endPosition - $loop->startPosition);
            if (\array_key_exists($text, $proven)) {
                return $proven[$text];
            }

            $delimiter = null;
            foreach (['/', '#', '~', '%', '@', ';', ',', '`'] as $candidate) {
                if (!str_contains($text.$options, $candidate)) {
                    $delimiter = $candidate;

                    break;
                }
            }

            if (null === $delimiter) {
                return $proven[$text] = false;
            }

            // A reference or a call to a group outside the loop leaves the
            // text invalid alone, and with no tree.
            $alone = $delimiter.$options.'(?:'.$text.')(?!)'.$delimiter.$ast->flags;
            $reader ??= $parser->withoutCache();
            $tree = $reader->validate($alone)->ast;
            if (null === $tree) {
                return $proven[$text] = false;
            }

            $pool ??= new Budget($budget->maxSteps, $budget->maxStates);
            $outcome = $this->prover($budget, $pool)->prove($tree, $alone, $reader->target());

            return $proven[$text] = null === $outcome->limit && RedosComplexity::Linear === $outcome->result?->complexity;
        };
    }

    /**
     * @param Budget|null $pool the budget the proofs draw their steps from too, when they share one
     */
    private function prover(RedosOptions $options, ?Budget $pool = null): BacktrackProver
    {
        return new BacktrackProver(
            $options->maxStates,
            $options->maxSteps,
            $options->boundedRepeatCutoff,
            $pool,
        );
    }

    /**
     * The analysis with the confirmation of its witness: the proven one
     * replayed, or the heuristic one confirmed by the runner.
     */
    private function confirmed(string $regex, RedosAnalysis $analysis, ?ProofResult $proof, ?ConfirmationOptions $confirmOptions): RedosAnalysis
    {
        if (null !== $proof) {
            return $this->replay($regex, $analysis, $proof, $confirmOptions);
        }

        $runner = $this->confirmationRunner ?? new ConfirmationRunner();
        $confirmation = $runner->confirm($regex, $analysis, $confirmOptions);

        return $analysis->withConfirmation(
            $confirmation,
            $confirmation->confirmed ? RedosConfidence::High : $analysis->confidence,
            $analysis->witness,
            null,
        );
    }

    /**
     * Replays an exponential witness on the running engine. PCRE gives up at
     * once on a subject without a literal every match needs: when the bare
     * witness does not reproduce, the replay tries the suffix the model
     * found to reject while ending with that literal, and publishes the
     * witness that reproduced. A polynomial verdict is never replayed.
     *
     * A replay the engine cannot make (its limits cannot be set) is skipped:
     * the verdict stands, "replayed" stays null, and the confirmation says
     * why.
     */
    private function replay(string $regex, RedosAnalysis $analysis, ProofResult $proof, ?ConfirmationOptions $options): RedosAnalysis
    {
        $witness = $analysis->witness;
        if (RedosComplexity::Exponential !== $proof->complexity || null === $witness) {
            return $analysis;
        }

        $candidates = [$witness];
        foreach ($proof->otherSuffixes as $suffix) {
            if ($suffix !== $witness->suffix) {
                $candidates[] = new RedosWitness($witness->prefix, $witness->pump, $suffix, $witness->unicode, $witness->call, NoRepetitions::NotKnown, NoRepetitions::NotAsked);
            }
        }

        // PCRE2 looks for the code unit every match requires before it tries
        // an unanchored pattern, on subjects of up to 5,000,000 code units: a
        // witness without it is rejected at once. Each literal a match ends
        // with, woven in ahead of the attack, makes a candidate of a second
        // replay, run when the first reproduced nothing.
        $woven = [];
        foreach (self::endingLiterals($this->parser, $regex) as $literal) {
            foreach ($candidates as $candidate) {
                if (!str_contains($candidate->build(1), $literal)) {
                    $woven[] = new RedosWitness($literal.$candidate->prefix, $candidate->pump, $candidate->suffix, $candidate->unicode, $candidate->call, NoRepetitions::NotKnown, NoRepetitions::NotAsked);
                }
            }
        }

        if (null === $this->confirmationRunner) {
            // One budget of work for every candidate; the call without
            // $matches when the witness needs PHP's retry of an empty match.
            $replayer = new WitnessReplayer(recursionLimit: AttemptWeight::of($this->parser->parse($regex), $regex)->recursionLimit());
            [$confirmation, $reproduced] = $replayer->replay($regex, $candidates, $options ?? new ConfirmationOptions(), $proof->withoutMatches);
            if (null === $reproduced && [] !== $woven) {
                // The literal holds the code unit: past 64 pumps, a subject
                // could only show a cost that grows as a power of its length.
                [$wovenConfirmation, $reproduced] = $replayer->replay($regex, $woven, $options ?? new ConfirmationOptions(), $proof->withoutMatches, false);
                $confirmation = null === $reproduced ? $confirmation : $wovenConfirmation;
            }

            if (null !== $reproduced) {
                return $analysis->withConfirmation($confirmation, self::provenConfidence($proof, true), $reproduced, true);
            }

            return $analysis->withConfirmation($confirmation, self::provenConfidence($proof, false), $witness, $confirmation->wasSkipped() ? null : false);
        }

        $first = null;
        foreach ([...$candidates, ...$woven] as $candidate) {
            $confirmation = $this->confirmationRunner->confirm($regex, $analysis->withConfirmation(null, $analysis->confidence, $candidate, null), $options);
            $first ??= $confirmation;
            if (self::reproduced($confirmation)) {
                return $analysis->withConfirmation($confirmation, self::provenConfidence($proof, true), $candidate, true);
            }
        }

        return $analysis->withConfirmation($first, self::provenConfidence($proof, false), $witness, $first->wasSkipped() ? null : false);
    }

    /**
     * The literals a match of the pattern ends with, a few of them; none
     * when the pattern does not parse or a match may end anywhere.
     *
     * @return list<string>
     */
    private static function endingLiterals(RegexParser $parser, string $regex): array
    {
        try {
            $suffixes = $parser->parse($regex)->accept(new LiteralExtractor())->suffixes;
        } catch (ExceptionInterface) {
            return [];
        }

        return \array_slice(array_values(array_unique(array_filter($suffixes, static fn (string $suffix): bool => '' !== $suffix))), 0, self::MAX_WOVEN_LITERALS);
    }

    /**
     * Whether the confirmation ran the witness into the backtrack limit: the
     * only evidence of a replay, whatever runner produced it (a recursion
     * limit or a JIT stack fails for another reason).
     */
    private static function reproduced(Confirmation $confirmation): bool
    {
        $errors = false;
        foreach ($confirmation->samples as $sample) {
            if (\PREG_BACKTRACK_LIMIT_ERROR === $sample->pregErrorCode) {
                return true;
            }

            $errors = $errors || null !== $sample->pregErrorCode;
        }

        // A runner that records no error code in its samples speaks through
        // its evidence.
        return !$errors && $confirmation->confirmed && 'backtrack_limit' === $confirmation->evidence;
    }

    /**
     * What a proof reports in place of the heuristics: for a proven risk,
     * the loop its attack pumps as the risky part, the culprit and the one
     * hotspot, and one advice for its class; nothing for a proven linear
     * attempt, nor for a risk whose loop has no place in the pattern.
     *
     * @return array{array{severity: RedosSeverity, recommendations: list<string>, vulnerablePattern: ?string, trigger: null, confidence: null, falsePositiveRisk: null, suggestedRewrite: null, findings: list<Finding>}, ?NodeInterface, list<Hotspot>}
     */
    private static function proven(ProofResult $proof, RedosSeverity $severity, RegexNode $ast): array
    {
        $loop = RedosComplexity::Linear === $proof->complexity ? null : $proof->loop;
        $part = null;
        $culprit = null;
        $hotspots = [];
        if (null !== $loop) {
            [$start, $end] = $loop;
            $part = substr($ast->source ?? '', $start, $end - $start);
            $culprit = NodeFinder::findFirst($ast, static fn (NodeInterface $node): bool => $node instanceof QuantifierNode && $start === $node->getStartPosition() && $end === $node->getEndPosition());
            $hotspots[] = new Hotspot($start, $end, $severity, $part);
        }

        return [
            [
                'severity' => $severity,
                'recommendations' => null === $loop ? [] : [RedosComplexity::Exponential === $proof->complexity ? self::EXPONENTIAL_ADVICE : self::POLYNOMIAL_ADVICE],
                'vulnerablePattern' => $part,
                'trigger' => null,
                'confidence' => null,
                'falsePositiveRisk' => null,
                'suggestedRewrite' => null,
                'findings' => [],
            ],
            $culprit,
            $hotspots,
        ];
    }

    private static function provenSeverity(ProofResult $proof): RedosSeverity
    {
        return match ($proof->complexity) {
            RedosComplexity::Exponential => RedosSeverity::Critical,
            RedosComplexity::Polynomial => ($proof->degree ?? 2) >= 3 ? RedosSeverity::High : RedosSeverity::Medium,
            default => RedosSeverity::Safe,
        };
    }

    /**
     * A proven safe verdict is certain; a proven vulnerable one only once
     * the engine reproduced it.
     */
    private static function provenConfidence(ProofResult $proof, ?bool $replayed): RedosConfidence
    {
        if (RedosComplexity::Linear === $proof->complexity) {
            return RedosConfidence::High;
        }

        return true === $replayed ? RedosConfidence::High : RedosConfidence::Medium;
    }

    private static function score(RedosSeverity $severity): int
    {
        return match ($severity) {
            RedosSeverity::Safe => 0,
            RedosSeverity::Low => 2,
            RedosSeverity::Medium => 5,
            RedosSeverity::High => 8,
            RedosSeverity::Critical => 10,
            RedosSeverity::Unknown => 5,
        };
    }

    private function shouldIgnore(string $regex): bool
    {
        return !$this->ignoreList->isEmpty() && $this->ignoreList->names($regex, [$regex, $this->normalizePattern($regex)]);
    }

    private function normalizePattern(string $regex): string
    {
        try {
            [$pattern] = PatternParser::extractPatternAndFlags($regex, $this->parser->target());

            return $pattern;
        } catch (\Throwable) {
            return $regex;
        }
    }
}
