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

namespace PHPRegex\Linter;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Solver\DfaCacheInterface;
use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Linter\Advice\RedosHints;
use PHPRegex\Linter\Advice\ValidationTips;
use PHPRegex\Linter\Config\JudgedRange;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Exception\LintException;
use PHPRegex\Linter\Extraction\LiteralSpelling;
use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Linter\Rule\InvisibleCharacterRule;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleId;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Optimizer\RewriteOverARange;
use PHPRegex\Parser\Cache\AstSerializer;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\PatternParser;
use PHPRegex\Parser\Validation\ValidationErrorCategory;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\IgnoreList;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosSeverity;

/**
 * Handles regex-related analysis and transformations.
 *
 * @internal
 *
 * @phpstan-import-type OptimizationEntry from LintReport
 */
final class AnalysisService
{
    private const ISSUE_ID_COMPLEXITY = RuleCatalog::COMPLEXITY;

    private const ISSUE_ID_MEANING_CHANGES = RuleCatalog::MEANING_CHANGES;

    /**
     * The identifier of each useless-flag rule, before the flag it judges.
     */
    private const USELESS_FLAG_PREFIX = 'regex.lint.flag.useless.';

    private readonly RedosSeverity $redosSeverityThreshold;

    private readonly IgnoreList $redosIgnoreList;

    private readonly RedosMode $redosMode;

    private readonly CallAnalyzer $calls;

    /**
     * The analysis of each set of versions a guard or a marker keeps, by
     * the versions.
     *
     * @var array<string, self>
     */
    private array $narrowed = [];

    /**
     * The linters of the floor, with the heuristic risk rules and without
     * them (1), each built at the first pattern that asks for it: one built
     * for each pattern stays until the end of a run that collects no cycles.
     *
     * @var array<int, PatternLinter>
     */
    private array $linters = [];

    /**
     * The useless flags of the floor a later version of the range reads, by
     * pattern: a run may read one at thousands of calls.
     *
     * @var array<string, list<string>>
     */
    private array $flagsReadLater = [];

    /**
     * @param string                 $redosThreshold       the lowest severity reported: low, medium, high or
     *                                                     critical, in any case
     * @param array<string>          $redosIgnoredPatterns the patterns the risk analysis skips: a whole regex, its
     *                                                     body, or its body without the anchors around it, under
     *                                                     any delimiters and modifiers; a regex written with
     *                                                     modifiers skips the same body under those modifiers only
     * @param array<string, bool>    $lintRules
     * @param list<RegexParser>      $range                the parsers of the PHP versions after the floor a
     *                                                     pattern is validated at too (ProjectTarget::rangeParsers())
     * @param DfaCacheInterface|null $dfaCache             keeps the DFAs the lint rules and the optimizer's checks
     *                                                     build, for the whole run; the process's cache when null
     * @param JudgedRange|null       $judged               the versions judged and those the project installs on,
     *                                                     for a guard or a "@regex-target" marker to narrow; a
     *                                                     pattern is judged for the whole range when null
     *
     * @throws InvalidRegexOptionException when the threshold names no severity
     */
    public function __construct(
        private readonly RegexParser $regex,
        private readonly ?PatternExtractor $extractor = null,
        private readonly int $warningThreshold = 50,
        string $redosThreshold = 'high',
        private readonly array $redosIgnoredPatterns = [],
        RedosMode $redosMode = RedosMode::Theoretical,
        private readonly ?ConfirmationOptions $redosConfirmOptions = null,
        bool $redosEnabled = false,
        private readonly bool $lintEnabled = true,
        private readonly array $lintRules = [],
        private readonly array $range = [],
        private readonly ?DfaCacheInterface $dfaCache = null,
        private readonly ?JudgedRange $judged = null,
    ) {
        $this->redosSeverityThreshold = RedosSeverity::fromConfig($redosThreshold);
        $this->redosIgnoreList = new IgnoreList($redosIgnoredPatterns, $regex->target());

        $this->redosMode = $redosEnabled ? $redosMode : RedosMode::Off;
        $this->calls = new CallAnalyzer($regex, $lintRules);
    }

    /**
     * The parser patterns are read and judged with.
     */
    public function getParser(): RegexParser
    {
        return $this->regex;
    }

    /**
     * The same analysis, judging patterns with another parser: how a lint
     * command judges for the project's target with the settings of the
     * application's service.
     *
     * @param list<RegexParser> $range  the parsers of the PHP versions after the floor a pattern is
     *                                  validated at too (ProjectTarget::rangeParsers())
     * @param JudgedRange|null  $judged the versions a guard or a marker narrows (ProjectTarget::judgedRange())
     */
    public function withParser(RegexParser $parser, array $range = [], ?JudgedRange $judged = null): self
    {
        return $this->rebuild($parser, $range, $judged);
    }

    /**
     * Whether the analysis leaves off the check an issue identifier names:
     * a lint rule turned off, or all of them; the ReDoS analysis and its
     * search cost when off; the change of meaning across the range when
     * the check is off or the range is one version. False for every other
     * identifier, one the library does not know included.
     */
    public function leavesOff(string $identifier): bool
    {
        return match (true) {
            RedosVerdict::ISSUE_ID === $identifier => RedosMode::Off === $this->redosMode,
            RedosVerdict::SEARCH_ISSUE_ID === $identifier => RedosMode::Off === $this->redosMode || !$this->shouldReportSearchCostRule(),
            self::ISSUE_ID_MEANING_CHANGES === $identifier => !$this->comparesTrees() || [] === $this->range,
            RuleId::isLintRule($identifier), \in_array($identifier, RuleCatalog::CALL_ISSUES, true) => !$this->lintEnabled || !RuleCatalog::enables($this->lintRules, $identifier),
            default => false,
        };
    }

    /**
     * The mistakes of the calls around their patterns, each judged for the
     * versions a guard keeps, as a pattern is.
     *
     * @param list<PatternOccurrence> $calls each a fact of a call
     *
     * @return list<LintIssue>
     */
    public function lintCalls(array $calls): array
    {
        if (!$this->lintEnabled) {
            return [];
        }

        $issues = [];
        foreach ($calls as $call) {
            [$narrowed] = $this->narrowedFor($call);
            if (false === $narrowed) {
                continue;
            }

            $found = null === $narrowed ? $this->calls->analyze([$call]) : self::underGuard($narrowed->lintCalls([$call]), $narrowed, $call->guard);
            array_push($issues, ...$found);
        }

        return $issues;
    }

    /**
     * The versions a guard or a marker narrows, when they are known.
     */
    public function judgedRange(): ?JudgedRange
    {
        return $this->judged;
    }

    /**
     * @param array<string> $paths
     * @param array<string> $excludePaths
     *
     * @return array<PatternOccurrence>
     */
    public function scan(array $paths, array $excludePaths): array
    {
        $extractor = $this->extractor ?? new PatternExtractor(
            new TokenBasedExtractionStrategy(),
        );

        return $extractor->extract($paths, $excludePaths);
    }

    /**
     * @param array<PatternOccurrence> $patterns
     * @param LintProgress|null        $progress advanced once per pattern, the ignored and the invalid
     *                                           ones included
     *
     * @throws LintException when a worker fails
     *
     * @return list<LintIssue>
     */
    public function lint(array $patterns, ?LintProgress $progress = null, int $workers = 1): array
    {
        return $this->runOnWorkers(
            $patterns,
            $workers,
            fn (array $chunk, ?\Closure $done): array => $this->lintChunk($chunk, $done),
            $progress,
        );
    }

    /**
     * The lint, and what it read of each pattern for suggestOptimizations()
     * to take instead of parsing and validating it again: the workers send
     * it back with their findings.
     *
     * @param array<PatternOccurrence> $patterns
     * @param LintProgress|null        $progress advanced once per pattern, the ignored and the invalid
     *                                           ones included
     *
     * @throws LintException when a worker fails
     *
     * @return array{0: list<LintIssue>, 1: AnalyzedPatterns}
     */
    public function lintForSuggestions(array $patterns, ?LintProgress $progress = null, int $workers = 1): array
    {
        $results = $this->runOnWorkers(
            $patterns,
            $workers,
            function (array $chunk, ?\Closure $done): array {
                $analyzed = [];
                $results = $this->lintChunk($chunk, $done, $analyzed);
                $results[] = new AnalyzedPatterns($analyzed);

                return $results;
            },
            $progress,
        );

        $issues = [];
        $analyzed = [];
        foreach ($results as $result) {
            if ($result instanceof AnalyzedPatterns) {
                $analyzed += $result->byPattern;
            } else {
                $issues[] = $result;
            }
        }

        return [$issues, new AnalyzedPatterns($analyzed)];
    }

    /**
     * @param array<PatternOccurrence> $patterns
     * @param OptimizerOptions|null    $options  what an optimization may rewrite; by default, what lint
     *                                           allows, every rewrite checked with the automata
     * @param LintProgress|null        $progress advanced once per pattern, the ignored and the invalid
     *                                           ones included
     * @param AnalyzedPatterns|null    $analyzed what lintForSuggestions() read of the same patterns,
     *                                           taken instead of parsing and validating them again
     *
     * @throws LintException when a worker fails
     *
     * @return array<OptimizationEntry>
     */
    public function suggestOptimizations(array $patterns, int $minSavings, ?OptimizerOptions $options = null, int $workers = 1, ?LintProgress $progress = null, ?AnalyzedPatterns $analyzed = null): array
    {
        $options ??= new OptimizerOptions(verifyWithAutomata: true);
        $byPattern = $analyzed->byPattern ?? [];

        $suggestions = $this->runOnWorkers(
            $patterns,
            $workers,
            fn (array $chunk, ?\Closure $done): array => $this->suggestOptimizationsChunk($chunk, $minSavings, $options, $byPattern, $done),
            $progress,
        );

        // Compared here, where the readings of every worker are together:
        // two files may read one literal.
        return SharedLiterals::agreed($suggestions, $patterns);
    }

    /**
     * The pattern as written, delimiters and modifiers included, coloured
     * for a terminal; an invalid pattern too, its failing token marked.
     */
    public function highlight(string $pattern): string
    {
        return (new Highlighter($this->regex))->console($pattern);
    }

    /**
     * Whether the rules map leaves the search cost of the ReDoS check on.
     */
    private function shouldReportSearchCostRule(): bool
    {
        return RuleCatalog::enables($this->lintRules, RedosVerdict::SEARCH_ISSUE_ID);
    }

    /**
     * @param array<PatternOccurrence>                                                  $patterns
     * @param (\Closure(int): void)|null                                                $done     told of each pattern analysed
     * @param array<string, array{0: ValidationResult, 1: string|null, 2: string}>|null $analyzed given, what was read of each
     *                                                                                            pattern: its validation, the
     *                                                                                            serialized tree of a valid one,
     *                                                                                            the flags the lint rules call
     *                                                                                            useless
     *
     * @param-out ($analyzed is null ? null : array<string, array{0: ValidationResult, 1: string|null, 2: string}>) $analyzed
     *
     * @return list<LintIssue>
     */
    private function lintChunk(array $patterns, ?\Closure $done = null, ?array &$analyzed = null): array
    {
        $issues = [];
        // The files read for the spelling of a raw character, once each.
        $files = [];

        foreach ($patterns as $occurrence) {
            array_push($issues, ...$this->judge($occurrence, $analyzed, $files));

            if (null !== $done) {
                $done(1);
            }
        }

        return $issues;
    }

    /**
     * The issues of one occurrence: none for an occurrence that holds no
     * pattern to judge, the issues of the versions a guard keeps for a
     * guarded one, and otherwise its validation at the floor, then at the
     * other versions of the range, then the lint rules and the risk
     * analysis of a pattern the floor accepts.
     *
     * @param array<string, array{0: ValidationResult, 1: string|null, 2: string}>|null $analyzed
     * @param array<string, string>                                                     $files    the files read, by name
     *
     * @param-out ($analyzed is null ? null : array<string, array{0: ValidationResult, 1: string|null, 2: string}>) $analyzed
     *
     * @return list<LintIssue>
     */
    private function judge(PatternOccurrence $occurrence, ?array &$analyzed, array &$files): array
    {
        // A file read with the tokenizer instead of the PHP parser is
        // counted in the stats, never reported.
        if ($occurrence->isIgnored || !$occurrence->holdsPattern()) {
            return [];
        }

        // Code that runs on some versions of the range only is judged for
        // those, by the analysis of those versions; for none, it is dead
        // code there, and not judged.
        [$narrowed, $key] = $this->narrowedFor($occurrence);
        if (false === $narrowed) {
            return [];
        }

        if (null !== $narrowed) {
            $found = null === $analyzed ? null : [];
            $issues = self::underGuard($narrowed->lintChunk([$occurrence], null, $found), $narrowed, $occurrence->guard);
            foreach ($found ?? [] as $pattern => $read) {
                $analyzed[$key."\0".$pattern] = $read;
            }

            return $issues;
        }

        // A file the extractor could not read holds patterns no one linted.
        if (null !== $occurrence->unread) {
            return [new LintIssue(LintSeverity::Error, $occurrence->unread, $occurrence->file, 1, 1, issueId: RuleCatalog::SOURCE_UNREADABLE, source: $occurrence->source)];
        }

        $validation = $this->regex->validate($occurrence->pattern);
        if (!$validation->isValid) {
            if (null !== $analyzed) {
                $analyzed[$occurrence->pattern] = [$validation, null, ''];
            }

            return $this->validationIssues($occurrence, $validation);
        }

        // Valid on the floor: a later PHP of the range may refuse it. The
        // risk analysis and the lint rules judge the floor, and a later one
        // is asked only about a flag they find useless there.
        $ast = $this->regex->parse($occurrence->pattern);
        $issues = $this->rangeIssues($occurrence, $ast);
        $skipRiskAnalysis = $this->shouldSkipRiskAnalysis($occurrence);
        $lintIssues = $this->lintEnabled ? $this->lintIssues($occurrence, $ast, $skipRiskAnalysis, $files) : [];
        if (null !== $analyzed) {
            $analyzed[$occurrence->pattern] = [$validation, AstSerializer::serialize($ast), self::uselessFlags($lintIssues)];
        }
        if ($skipRiskAnalysis) {
            return [...$issues, ...$lintIssues];
        }

        $redos = (new RedosAnalyzer($this->regex))->analyze($occurrence->pattern, new RedosOptions($this->redosMode, $this->redosSeverityThreshold, $this->redosConfirmOptions));

        // The heuristic rules guess what the analysis just proved: once it
        // shows one attempt linear, their warnings go.
        if (RedosVerdict::provesLinear($redos) && self::holdAHeuristic($lintIssues)) {
            $lintIssues = $this->lintIssues($occurrence, $ast, true, $files);
        }

        return [...$issues, ...$lintIssues, ...$this->riskIssues($occurrence, $validation, $redos)];
    }

    /**
     * @param list<LintIssue> $issues
     */
    private static function holdAHeuristic(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (isset(RedosVerdict::HEURISTIC_ISSUE_IDS[(string) $issue->issueId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The flags the useless-flag rules call useless among the findings,
     * "regex.lint.flag.useless.i" giving "i": the rewrite a run suggests
     * drops them.
     *
     * @param list<LintIssue> $issues
     */
    private static function uselessFlags(array $issues): string
    {
        $flags = '';
        foreach ($issues as $issue) {
            if (str_starts_with((string) $issue->issueId, self::USELESS_FLAG_PREFIX)) {
                $flags .= substr((string) $issue->issueId, \strlen(self::USELESS_FLAG_PREFIX));
            }
        }

        return $flags;
    }

    /**
     * The issue of a pattern the floor refuses: a warning that it was not
     * analysed when the library gave up at one of its own limits, as PCRE
     * may compile it; an error otherwise.
     *
     * @return list<LintIssue>
     */
    private function validationIssues(PatternOccurrence $occurrence, ValidationResult $validation): array
    {
        if (ValidationErrorCategory::Limit === $validation->category) {
            return [LintIssue::at($occurrence, LintSeverity::Warning, 'Not analyzed: '.($validation->error ?? 'a limit of the analysis was reached.'), offset: $validation->offset, tip: $validation->hint, validation: $validation)];
        }

        $message = $validation->error ?? 'Invalid regex.';

        return [LintIssue::at($occurrence, LintSeverity::Error, $message, offset: $validation->offset, tip: ValidationTips::forError($message, $occurrence->pattern, $validation), validation: $validation)];
    }

    /**
     * The issues of a pattern the floor accepts at the other versions of
     * the range: an error when a later PHP refuses it, else a warning when
     * a later PHP reads the same text as another tree, or matches the same
     * tree otherwise.
     *
     * @return list<LintIssue>
     */
    private function rangeIssues(PatternOccurrence $occurrence, RegexNode $ast): array
    {
        $findings = RangeFindings::of($this->regex, $this->range, $occurrence->pattern, $ast, $this->comparesTrees());

        $refusedBy = $findings->refusedBy;
        if (null !== $refusedBy) {
            $rangeValidation = $refusedBy->validation;
            $message = RangeWording::refusal($findings->refusedOn, $rangeValidation);

            return [LintIssue::at(
                $occurrence,
                LintSeverity::Error,
                $message,
                offset: $rangeValidation->offset,
                tip: $this->badEscapeTip($occurrence->pattern) ?? ValidationTips::forError($message, $occurrence->pattern, $rangeValidation),
                validation: $rangeValidation,
                target: ProjectTarget::describe($refusedBy->target),
            )];
        }

        $readsOtherwise = $findings->readsOtherwise;
        if (null !== $readsOtherwise) {
            return [LintIssue::at(
                $occurrence,
                LintSeverity::Warning,
                RangeWording::readsOtherwise($readsOtherwise),
                self::ISSUE_ID_MEANING_CHANGES,
                hint: 'Write the part that differs in a form every PHP of the range reads alike: "a{0,3}" for a quantifier, "a\{,3}" for the text.',
                target: ProjectTarget::describe($readsOtherwise),
            )];
        }

        $silentChange = $findings->silentChange;
        if (null === $silentChange) {
            return [];
        }

        return [LintIssue::at(
            $occurrence,
            LintSeverity::Warning,
            RangeWording::silentChange($silentChange->target, $silentChange->message),
            self::ISSUE_ID_MEANING_CHANGES,
            hint: $silentChange->hint,
            target: ProjectTarget::describe($silentChange->target),
        )];
    }

    /**
     * The findings of the lint rules, without the heuristic risk rules on a
     * pattern the risk analysis skips or proves linear, and without a useless
     * flag a later version of the range reads. None carries a rewrite:
     * wrapping the operand of a risk rule in an atomic group while the outer
     * quantifier stays removes the backtracking across iterations the engine
     * may need.
     *
     * @param array<string, string> $files the files read, by name
     *
     * @return list<LintIssue>
     */
    private function lintIssues(PatternOccurrence $occurrence, RegexNode $ast, bool $withoutHeuristics, array &$files): array
    {
        $linter = $this->linters[$withoutHeuristics ? 1 : 0] ??= PatternLinter::withDfaCache(
            $this->dfas(),
            $this->regex->target(),
            $withoutHeuristics ? RedosVerdict::withoutHeuristics($this->lintRules) : $this->lintRules,
        );
        $violations = $linter->analyze($ast, $occurrence->use);
        $readLater = $this->flagsReadLater[$occurrence->pattern] ??= RangeFindings::flagsReadLater($violations, $this->regex, $this->range, $occurrence->pattern);

        $issues = [];
        $spelling = null;
        foreach ($violations as $issue) {
            if (\in_array($issue->id, $readLater, true)) {
                continue;
            }

            // A raw character the PHP literal spells with an escape, as a
            // double-quoted "\t", is no raw character in the source; without
            // the source, the spelling is unknown.
            if (InvisibleCharacterRule::ID === $issue->id) {
                $code = null === $occurrence->fileOffset ? '' : ($files[$occurrence->file] ??= (string) @file_get_contents($occurrence->file));
                if ('' === $code) {
                    continue;
                }

                $spelling ??= LiteralSpelling::fromSource($code, $occurrence->fileOffset);
                if (!$spelling->containsRaw(InvisibleCharacterRule::reportedCharacter($ast->source ?? '', (int) $issue->offset))) {
                    continue;
                }
            }

            $issues[] = LintIssue::at($occurrence, $issue->severity, $issue->message, $issue->id, $issue->offset, $issue->end, $issue->hint, messageWithoutOffset: $issue->messageWithoutOffset);
        }

        return $issues;
    }

    /**
     * The risks of a pattern: its complexity past the threshold, its ReDoS
     * verdict at or above the threshold, and the cost of an unanchored
     * search when one attempt is linear and the search is not.
     *
     * @return list<LintIssue>
     */
    private function riskIssues(PatternOccurrence $occurrence, ValidationResult $validation, RedosAnalysis $redos): array
    {
        $issues = [];
        if ($validation->complexityScore >= $this->warningThreshold) {
            $issues[] = LintIssue::at($occurrence, LintSeverity::Warning, \sprintf('Pattern is complex (score: %d).', $validation->complexityScore), self::ISSUE_ID_COMPLEXITY);
        }

        if (RedosVerdict::reported($redos, $this->redosSeverityThreshold, $this->redosMode)) {
            $hints = RedosHints::forAnalysis($redos, $occurrence->pattern);
            $issues[] = LintIssue::at($occurrence, self::redosSeverity($redos), RedosVerdict::message($redos), RedosVerdict::ISSUE_ID, hint: implode(' ', $hints), analysis: $redos, hints: $hints);
        }

        $searchCost = $redos->searchCost;
        if (null !== $searchCost && $this->shouldReportSearchCost()) {
            $evidence = RedosVerdict::searchEvidence($searchCost, $redos->pcreVersion);
            $issues[] = LintIssue::at($occurrence, LintSeverity::Warning, RedosVerdict::searchMessage($searchCost), RedosVerdict::SEARCH_ISSUE_ID, hint: implode(' ', $evidence), analysis: $redos, hints: $evidence);
        }

        // The search of preg_match() stops at the first empty match; each
        // call that looks for every match retries after each one, the other
        // calls that read the literal included.
        // preg_match_all() given an offset runs its loop: the cost of that
        // loop from the start stands for it where there is one.
        $loops = $this->shouldReportSearchCost() ? $occurrence->everyMatchCalls() : [];
        $everyMatchCost = $redos->everyMatchSearchCost;
        if (null !== $everyMatchCost) {
            $evidence = RedosVerdict::everyMatchEvidence($everyMatchCost, $redos->pcreVersion);
            foreach (array_unique(array_map(static fn (string $loop): string => PregFunctions::OFFSET_LOOP === $loop ? 'preg_match_all' : $loop, array_diff($loops, [PregFunctions::MATCH_LOOP, PregFunctions::OFFSET_CALL]))) as $function) {
                $issues[] = LintIssue::at($occurrence, LintSeverity::Warning, RedosVerdict::everyMatchMessage($function, $everyMatchCost), RedosVerdict::SEARCH_ISSUE_ID, hint: implode(' ', $evidence), analysis: $redos, hints: $evidence);
            }
        }

        // A call that runs the loop itself, through preg_match() from the
        // end of each match, makes no retry after an empty one: its loop
        // has a cost of its own, which the analysis of that loop gives.
        if (\in_array(PregFunctions::MATCH_LOOP, $loops, true)) {
            $loop = (new RedosAnalyzer($this->regex))->analyzeMatchLoop($occurrence->pattern, new RedosOptions($this->redosMode, $this->redosSeverityThreshold, $this->redosConfirmOptions));
            $loopCost = $loop->everyMatchSearchCost;
            if (null !== $loopCost) {
                $evidence = RedosVerdict::everyMatchEvidence($loopCost, $loop->pcreVersion);
                $issues[] = LintIssue::at($occurrence, LintSeverity::Warning, RedosVerdict::everyMatchMessage(PregFunctions::MATCH_LOOP, $loopCost), RedosVerdict::SEARCH_ISSUE_ID, hint: implode(' ', $evidence), analysis: $loop, hints: $evidence);
            }
        }

        // preg_match() given an offset past the subject's start searches
        // from there, where "^" fails, and preg_match_all() runs its loop
        // from there: the analysis from that offset gives the cost the
        // search from the start does not stand for.
        foreach ([PregFunctions::OFFSET_CALL, PregFunctions::OFFSET_LOOP] as $call) {
            if (!\in_array($call, $loops, true) || (PregFunctions::OFFSET_LOOP === $call && null !== $everyMatchCost)) {
                continue;
            }

            $fromOffset = (new RedosAnalyzer($this->regex))->analyzeFromOffset($occurrence->pattern, new RedosOptions($this->redosMode, $this->redosSeverityThreshold, $this->redosConfirmOptions), PregFunctions::OFFSET_LOOP === $call);
            $offsetCost = $fromOffset->everyMatchSearchCost;
            if (null !== $offsetCost) {
                $evidence = RedosVerdict::everyMatchEvidence($offsetCost, $fromOffset->pcreVersion, $call);
                $issues[] = LintIssue::at($occurrence, LintSeverity::Warning, RedosVerdict::everyMatchMessage($call, $offsetCost), RedosVerdict::SEARCH_ISSUE_ID, hint: implode(' ', $evidence), analysis: $fromOffset, hints: $evidence);
            }
        }

        return $issues;
    }

    /**
     * The same settings, judging with another parser and range.
     *
     * @param list<RegexParser> $range
     */
    private function rebuild(RegexParser $parser, array $range, ?JudgedRange $judged): self
    {
        return new self(
            $parser,
            $this->extractor,
            $this->warningThreshold,
            $this->redosSeverityThreshold->value,
            $this->redosIgnoredPatterns,
            $this->redosMode,
            $this->redosConfirmOptions,
            RedosMode::Off !== $this->redosMode,
            $this->lintEnabled,
            $this->lintRules,
            $range,
            $this->dfaCache,
            $judged,
        );
    }

    /**
     * The analysis judging an occurrence a guard or a marker narrows: that
     * of the versions it keeps, with their key, or false when it keeps
     * none. Null when the occurrence is judged for the whole range: no
     * guard, no versions known to narrow, or a guard that keeps them all.
     *
     * @return array{self|false|null, string}
     */
    private function narrowedFor(PatternOccurrence $occurrence): array
    {
        if (null === $occurrence->guard || null === $this->judged) {
            return [null, ''];
        }

        $targets = $this->judged->narrow($occurrence->guard);
        if ([] === $targets) {
            return [false, ''];
        }

        $key = implode(',', array_map(static fn (PcreTarget $target): string => $target->phpVersionId.'/'.$target->pcreVersion, $targets));
        if ($key === implode(',', array_map(static fn (PcreTarget $target): string => $target->phpVersionId.'/'.$target->pcreVersion, $this->judged->points()))) {
            return [null, ''];
        }

        $this->narrowed[$key] ??= $this->rebuild($this->judged->parserFor($targets[0]), array_map($this->judged->parserFor(...), \array_slice($targets, 1)), null);

        return [$this->narrowed[$key], $key];
    }

    /**
     * The issues of a narrowed analysis, each naming the versions judged:
     * the floor of that analysis for one the floor reports, the refusing
     * version for one of the range, with the constraint they come from.
     *
     * @param list<LintIssue> $issues
     *
     * @return list<LintIssue>
     */
    private static function underGuard(array $issues, self $narrowed, ?TargetConstraint $guard): array
    {
        $constraint = [];
        $php = $guard?->phpConstraint();
        if (null !== $php) {
            $constraint['guard'] = $php;
        }
        $pcre = $guard?->pcreConstraint();
        if (null !== $pcre) {
            $constraint['guard_pcre'] = $pcre;
        }

        return array_map(static fn (LintIssue $issue): LintIssue => $issue->withTarget(($issue->target ?? ProjectTarget::describe($narrowed->regex->target())) + $constraint), $issues);
    }

    /**
     * The tip for a pattern a later PHP of the range refuses that the floor
     * accepts only because it reads an escape its PCRE2 refuses as the
     * character after the backslash, as PHP 7.3 and 7.4 do: the "X"
     * modifier, which tells them not to, makes the floor refuse it too.
     * Null otherwise.
     */
    private function badEscapeTip(string $pattern): ?string
    {
        if ($this->regex->validate($pattern.'X')->isValid) {
            return null;
        }

        return 'The lowest PHP of the range reads an escape its PCRE2 refuses as the character after the backslash, as PHP 7.3 and 7.4 do without the "X" modifier, and a later one refuses it: write that character without the backslash, or "\\\\" for a backslash before it.';
    }

    /**
     * Whether a pattern every PHP of the range accepts has its trees
     * compared, as "a{,3}", text before PCRE2 10.43 and a quantifier from
     * it: unless the rules map turns the check off.
     */
    private function comparesTrees(): bool
    {
        return RuleCatalog::enables($this->lintRules, self::ISSUE_ID_MEANING_CHANGES);
    }

    /**
     * @param array<PatternOccurrence>                                             $patterns
     * @param array<string, array{0: ValidationResult, 1: string|null, 2: string}> $analyzed what the analysis read of each pattern
     * @param (\Closure(int): void)|null                                           $done     told of each pattern looked at
     *
     * @return list<OptimizationEntry>
     */
    private function suggestOptimizationsChunk(array $patterns, int $minSavings, OptimizerOptions $options, array $analyzed, ?\Closure $done = null): array
    {
        $suggestions = [];

        foreach ($patterns as $occurrence) {
            [$narrowed, $key] = $this->narrowedFor($occurrence);
            $suggestion = match (true) {
                null === $narrowed => $this->suggestOptimization($occurrence, $minSavings, $options, $analyzed[$occurrence->pattern] ?? null),
                $narrowed instanceof self => $narrowed->suggestOptimization($occurrence, $minSavings, $options, $analyzed[$key."\0".$occurrence->pattern] ?? null),
                default => null,
            };
            if (null !== $suggestion) {
                $suggestions[] = $suggestion;
            }

            if (null !== $done) {
                $done(1);
            }
        }

        return $suggestions;
    }

    /**
     * @param array{0: ValidationResult, 1: string|null, 2: string}|null $analyzed what the analysis read of the pattern
     *
     * @return OptimizationEntry|null
     */
    private function suggestOptimization(PatternOccurrence $occurrence, int $minSavings, OptimizerOptions $options, ?array $analyzed = null): ?array
    {
        if ($occurrence->isIgnored || null !== $occurrence->unread || !$occurrence->holdsPattern()) {
            return null;
        }

        [$validation, $tree, $uselessFlags] = $analyzed ?? [$this->regex->validate($occurrence->pattern), null, ''];
        $source = $occurrence->source;
        // The flags of a route requirement are the router's: the rewrite is
        // made under them, as the requirement is matched, and drops none.
        $isRoute = str_starts_with($source, 'route:');
        if ($isRoute) {
            $uselessFlags = '';
        }
        if (!$validation->isValid) {
            return null;
        }

        // The tree the analysis built, where every parse of the pattern
        // below looks first: the rewrite and its checks parse it again.
        $ast = null === $tree ? null : AstSerializer::unserialize($tree);
        if (null !== $ast) {
            $this->regex->remember($occurrence->pattern, $ast);
        }

        // Under /x, factorizing alternatives would reflow what the author
        // laid out: it stays off whatever the options say. The optimizer
        // keeps the layout of the rest. The simplifications drop an "i" no
        // letter reads, which is the router's in a requirement: all of them
        // are left out of one.
        $factorize = $options->factorize && !$this->usesExtendedMode($occurrence->pattern);
        if ($factorize !== $options->factorize || ($isRoute && $options->simplify)) {
            $options = new OptimizerOptions(
                digits: $options->digits,
                ranges: $options->ranges,
                canonicalizeCharClasses: $options->canonicalizeCharClasses,
                possessive: $options->possessive,
                factorize: $factorize,
                minQuantifierCount: $options->minQuantifierCount,
                verifyWithAutomata: $options->verifyWithAutomata,
                simplify: $options->simplify && !$isRoute,
            );
        }

        try {
            $optimization = (new Optimizer($this->regex))->optimize($occurrence->pattern, $options, $uselessFlags);

            // The router splices a requirement into the pattern it compiles,
            // after the text of the path and before the rest of it: a
            // rewrite proven on the requirement alone proves nothing there,
            // where "a|ab" and "ab|a" capture other text before a "b?". Only
            // a rewrite that reads as the requirement does runs alike
            // wherever it stands.
            if ($isRoute && $optimization->isChanged()
                && !(new LanguageSolver($this->regex, $this->dfas()))->readAlike($optimization->original, $optimization->optimized)) {
                return null;
            }

            // A backslash no one needs is a spelling, no finding of its own.
            if (!$optimization->isChanged() || [RewriteKind::Respelled] === $optimization->kinds) {
                return null;
            }

            $savings = \strlen($optimization->original) - \strlen($optimization->optimized);
            if ($savings < $minSavings) {
                return null;
            }

            // The rewrite was made for the lowest version of the range, and
            // runs on all of them.
            if (!RewriteOverARange::holds($optimization, $this->range, $options->verifyWithAutomata)) {
                return null;
            }
        } catch (ExceptionInterface) {
            // A suggestion is optional: a failure of the library while one
            // pattern is rewritten or checked leaves it without one, and the
            // run goes on. Anything else is a bug, and surfaces.
            return null;
        }

        return [
            'file' => $occurrence->file,
            'line' => $occurrence->line,
            'column' => $occurrence->column,
            'fileOffset' => $occurrence->fileOffset,
            'optimization' => $optimization,
            'savings' => $savings,
            'source' => $source,
        ];
    }

    /**
     * The work run on the patterns, on the workers when there are several;
     * in the parent, it advances the progress itself.
     *
     * @template R
     *
     * @param array<PatternOccurrence>                                               $patterns
     * @param \Closure(list<PatternOccurrence>, (\Closure(int): void)|null): list<R> $work
     *
     * @throws LintException when a worker fails
     *
     * @return list<R>
     */
    private function runOnWorkers(array $patterns, int $workers, \Closure $work, ?LintProgress $progress): array
    {
        $patterns = array_values($patterns);

        if ($workers > 1 && \count($patterns) > 1 && ForkedWorkerPool::canFork()) {
            $results = (new ForkedWorkerPool())->run(
                $patterns,
                $workers,
                $work,
                $progress,
                'Parallel analysis failed',
                self::allowedWorkerClasses(),
                static fn (PatternOccurrence $occurrence): string => $occurrence->file,
            );
            if (null !== $results) {
                return $results;
            }
        }

        return $work($patterns, $progress instanceof LintProgress ? $progress->advance(...) : null);
    }

    /**
     * @return list<class-string>
     */
    private static function allowedWorkerClasses(): array
    {
        /** @var list<class-string>|null $allowed */
        static $allowed = null;
        if (null !== $allowed) {
            return $allowed;
        }

        $allowed = [
            AnalyzedPatterns::class,
            LintIssue::class,
            LintSeverity::class,
            ValidationResult::class,
            ValidationErrorCategory::class,
            OptimizationResult::class,
            RedosAnalysis::class,
            // The target a ReDoS analysis was computed for.
            PcreTarget::class,
            // The kinds of the rewrites of an optimization.
            RewriteKind::class,
        ];

        // Every class of the AST and of the ReDoS result, found next to a class
        // of each: installed on its own, a sibling package is not at ../.
        $allowed = array_merge(
            $allowed,
            self::classNamesBeside(NodeInterface::class),
            self::classNamesBeside(RedosAnalysis::class),
        );

        $allowed = array_values(array_unique($allowed));

        return $allowed;
    }

    /**
     * The classes under the directory and namespace of $class, subdirectories
     * included; loaded in the parent, before any worker is forked.
     *
     * @param class-string $class
     *
     * @return list<class-string>
     */
    private static function classNamesBeside(string $class): array
    {
        $dir = \dirname((string) (new \ReflectionClass($class))->getFileName());
        $namespace = substr($class, 0, (int) strrpos($class, '\\') + 1);
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $path) {
            \assert($path instanceof \SplFileInfo);
            if ('php' !== $path->getExtension()) {
                continue;
            }

            $relative = substr($path->getPathname(), \strlen($dir) + 1, -4);
            $name = $namespace.str_replace(\DIRECTORY_SEPARATOR, '\\', $relative);
            // An interface is never unserialized.
            if (class_exists($name)) {
                $classes[] = $name;
            }
        }

        return $classes;
    }

    /**
     * Whether the risk analysis skips a pattern: one the ignore list names,
     * or an alternation of plain words.
     */
    private function shouldSkipRiskAnalysis(PatternOccurrence $occurrence): bool
    {
        $forms = $this->ignorableForms($occurrence);
        if ($this->redosIgnoreList->names($occurrence->pattern, $forms)) {
            return true;
        }

        foreach ($forms as $form) {
            if (self::isTriviallySafe($form)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The forms of a pattern the ignore list may name, as it is documented
     * to take patterns, fragments of patterns or whole regexes: the regex,
     * its body between the delimiters, whatever they and the modifiers
     * after them are, and the body without a "^" before it and a "$" after
     * it; for a route requirement, the requirement as written, with and
     * without those anchors.
     *
     * @return list<string>
     */
    private function ignorableForms(PatternOccurrence $occurrence): array
    {
        $forms = [$occurrence->pattern];

        try {
            [$body] = PatternParser::extractPatternAndFlags($occurrence->pattern, $this->regex->target());
            $forms[] = $body;
            $forms[] = self::unanchored($body);
        } catch (ParserException) {
            // Unreachable for a pattern the analysis validated; the whole
            // regex is still matched.
        }

        if (null !== $occurrence->displayPattern) {
            $forms[] = $occurrence->displayPattern;
            $forms[] = self::unanchored($occurrence->displayPattern);
        }

        return array_values(array_filter($forms, static fn (string $form): bool => '' !== $form));
    }

    /**
     * The fragment without the "^" it starts with and the "$" it ends with.
     */
    private static function unanchored(string $fragment): string
    {
        if (str_starts_with($fragment, '^')) {
            $fragment = substr($fragment, 1);
        }

        return str_ends_with($fragment, '$') ? substr($fragment, 0, -1) : $fragment;
    }

    /**
     * Whether a fragment is two words or more, of letters, digits, ".", "_"
     * and "-", as alternatives.
     */
    private static function isTriviallySafe(string $fragment): bool
    {
        $parts = explode('|', $fragment);
        if (\count($parts) < 2) {
            return false;
        }

        foreach ($parts as $part) {
            if (!LibraryPcre::match('#^[A-Za-z0-9._-]+$#', $part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Detect whether a pattern uses extended (/x) mode, where whitespace and
     * inline comments are significant for readability. We treat these patterns
     * specially to preserve comments and pretty formatting when suggesting
     * optimizations.
     */
    private function usesExtendedMode(string $pattern): bool
    {
        try {
            [, $flags] = PatternParser::extractPatternAndFlags($pattern, $this->regex->target());
        } catch (ParserException) {
            // Flags that cannot be read are not taken for /x, to avoid
            // false positives.
            return false;
        }

        return str_contains($flags, 'x');
    }

    /**
     * The DFAs kept for the run: the one given, else the process's.
     */
    private function dfas(): DfaCacheInterface
    {
        return $this->dfaCache ?? LanguageQuestions::dfas();
    }

    /**
     * The severity of a reported ReDoS verdict: an error when it stands
     * confirmed at high severity or above, critical at critical, a warning
     * otherwise.
     */
    private static function redosSeverity(RedosAnalysis $redos): LintSeverity
    {
        if (!RedosVerdict::isError($redos)) {
            return LintSeverity::Warning;
        }

        return RedosSeverity::Critical === $redos->severity ? LintSeverity::Critical : LintSeverity::Error;
    }

    /**
     * Whether a search cost is reported: at or above the threshold, unless
     * its rule id is turned off, written in full or without "regex.lint."
     * as the rules map of regex.json writes it. It is a warning in every
     * mode: the per-attempt verdict behind it is linear.
     */
    private function shouldReportSearchCost(): bool
    {
        if (!$this->shouldReportSearchCostRule()) {
            return false;
        }

        return RedosVerdict::searchSeverity()->rank() >= $this->redosSeverityThreshold->rank();
    }
}
