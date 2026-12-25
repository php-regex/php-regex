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

use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\Backtrack\SearchCostProver;

/**
 * Encapsulates the results of a Regular Expression Denial of Service (ReDoS) analysis.
 *
 * The findings, hotspots, recommendations, culprit and trigger come from the
 * structural heuristics, which speak only without a proof: a result whose
 * attempt is proven linear carries none of them, as the proof settles the
 * verdict, and a proven risk names the loop its attack pumps as its risky
 * part, culprit and one hotspot, with one recommendation for its class.
 *
 * @api
 *
 * @phpstan-import-type WitnessArray from RedosWitness
 * @phpstan-import-type SearchCostArray from RedosSearchCost
 * @phpstan-import-type TargetArray from PcreTarget
 */
final class RedosAnalysis implements \JsonSerializable
{
    /**
     * The PCRE2 release that ran the analysis, the engine the proof asks
     * what the classes of the pattern hold and the replay runs on: the
     * running one. The pattern is read for $target, which may be another
     * PHP and PCRE2.
     */
    public readonly string $pcreVersion;

    /**
     * The PHP release that ran the analysis: under "iu" the proof pairs a
     * character with its other case through its mbstring tables, which
     * follow the PHP release, not the PCRE2 one.
     */
    public readonly string $phpVersion;

    /**
     * The PHP version, the PCRE2 release and the locale the verdict is one
     * of: the target of the analyzer's parser, which decides what the
     * pattern means. Under one running engine, "/^(?:a{,3}b?)+$/" is
     * exponential for PHP 8.4 and linear for PHP 8.2, where "{,3}" is no
     * quantifier.
     */
    public readonly PcreTarget $target;

    /**
     * @internal built by RedosAnalyzer::analyze() and Regex::redos()
     *
     * @param array<string>        $recommendations
     * @param array<Finding>       $findings
     * @param array<Hotspot>       $hotspots
     * @param int|null             $degree               the degree of a polynomial verdict, 2 or more; null otherwise
     * @param bool|null            $replayed             whether the witness made the running engine exhaust its backtrack limit; null when no replay was attempted
     * @param list<string>         $abstractions         what the model analysed differently from the pattern as written
     * @param string|null          $pcreVersion          the PCRE2 release that ran the analysis; the running one when null
     * @param int|null             $upperBoundDegree     the degree d of a proven bound n^d on the steps of one attempt; null when no polynomial bound is proven
     * @param RedosSearchCost|null $searchCost           the witness of a quadratic unanchored search, looked for only when one attempt is proven linear; null when none was found, never a proof of a linear search
     * @param RedosSearchCost|null $everyMatchSearchCost the witness of a search quadratic only in the functions that look for every match, through PHP's retry after an empty match or the attempt that finds each short match, looked for only when one attempt is proven linear and $searchCost is null; null when none was found. From RedosAnalyzer::analyzeFromOffset(), the witness of the search of preg_match() given an offset past the subject's start
     * @param PcreTarget|null      $target               the target the pattern was read for; the running engine when null
     * @param bool                 $isLowerBound         whether the attempt costs the proven degree or more: the bound proven is higher, or none is, so a worse class is neither proven nor ruled out
     */
    public function __construct(
        public readonly RedosSeverity $severity,
        public readonly int $score,
        public readonly ?string $vulnerablePart = null,
        public readonly array $recommendations = [],
        public readonly ?string $error = null,
        public readonly ?string $trigger = null,
        public readonly RedosConfidence $confidence = RedosConfidence::Low,
        public readonly ?string $falsePositiveRisk = null,
        public readonly array $findings = [],
        public readonly ?string $suggestedRewrite = null,
        public readonly ?NodeInterface $culpritNode = null,
        public readonly array $hotspots = [],
        public readonly RedosMode $mode = RedosMode::Theoretical,
        public readonly ?Confirmation $confirmation = null,
        public readonly RedosComplexity $complexity = RedosComplexity::Unknown,
        public readonly ?int $degree = null,
        public readonly RedosProof $proof = RedosProof::Heuristic,
        public readonly ?RedosWitness $witness = null,
        public readonly ?bool $replayed = null,
        public readonly array $abstractions = [],
        ?string $pcreVersion = null,
        public readonly string $analysisVersion = RedosAnalyzer::ANALYSIS_VERSION,
        public readonly ?int $upperBoundDegree = null,
        public readonly ?RedosSearchCost $searchCost = null,
        public readonly ?RedosSearchCost $everyMatchSearchCost = null,
        ?PcreTarget $target = null,
        public readonly bool $isLowerBound = false,
    ) {
        $this->pcreVersion = $pcreVersion ?? explode(' ', \PCRE_VERSION)[0];
        $this->phpVersion = \PHP_VERSION;
        $this->target = $target ?? PcreTarget::runtime();
    }

    /**
     * The analysis of a pattern left out: the analysis is off, or the
     * pattern is one the caller ignores. Nothing ran, so nothing is at risk.
     *
     * @internal built by RedosAnalyzer::analyze()
     *
     * @param PcreTarget|null $target the target the analyzer judges for; the running engine when null
     */
    public static function skipped(RedosMode $mode, ?PcreTarget $target = null): self
    {
        return new self(RedosSeverity::Safe, 0, confidence: RedosConfidence::Low, mode: $mode, proof: RedosProof::NotAnalyzed, target: $target);
    }

    /**
     * The analysis of a pattern the library refuses, or could not finish:
     * the error says why, and the one recommendation what was not done.
     *
     * @internal built by RedosAnalyzer::analyze()
     *
     * @param PcreTarget|null $target the target the analyzer judges for; the running engine when null
     */
    public static function failed(RedosMode $mode, string $error, ?string $recommendation = null, ?PcreTarget $target = null): self
    {
        // Scored as a medium risk, as the analyzer scores an unknown
        // severity: a failure is never ranked with the safe patterns.
        return new self(
            RedosSeverity::Unknown,
            5,
            recommendations: [$recommendation ?? 'Analysis incomplete: '.$error],
            error: $error,
            confidence: RedosConfidence::Low,
            mode: $mode,
            proof: RedosProof::NotAnalyzed,
            target: $target,
        );
    }

    /**
     * The same analysis once the running engine was asked: its confirmation,
     * the confidence it leaves, the witness it replayed and whether that
     * witness reproduced. Every other field is kept.
     *
     * @internal built by RedosAnalyzer::analyze()
     */
    public function withConfirmation(?Confirmation $confirmation, RedosConfidence $confidence, ?RedosWitness $witness, ?bool $replayed): self
    {
        return new self(
            $this->severity,
            $this->score,
            $this->vulnerablePart,
            $this->recommendations,
            $this->error,
            $this->trigger,
            $confidence,
            $this->falsePositiveRisk,
            $this->findings,
            $this->suggestedRewrite,
            $this->culpritNode,
            $this->hotspots,
            $this->mode,
            $confirmation,
            $this->complexity,
            $this->degree,
            $this->proof,
            $witness,
            $replayed,
            $this->abstractions,
            $this->pcreVersion,
            $this->analysisVersion,
            $this->upperBoundDegree,
            $this->searchCost,
            $this->everyMatchSearchCost,
            $this->target,
            $this->isLowerBound,
        );
    }

    /**
     * Whether the severity is safe or low. A pattern the caller asked not to
     * analyse, ignored or with the analysis off, reads safe, as asked: its
     * proof is NotAnalyzed, and isProvenSafe() is what proves a pattern.
     */
    public function isSafe(): bool
    {
        return RedosSeverity::Safe === $this->severity || RedosSeverity::Low === $this->severity;
    }

    /**
     * Whether the model proved that no input drives one match attempt
     * beyond a linear number of steps, and found no input on which the
     * search that retries it is quadratic: hasQuadraticSearch() is false.
     * The search was looked for, not proven linear. False where the search
     * of preg_match(), or that of every match, went unread, its witness
     * through a shape the model does not read exactly and confirmed by no
     * replay: isSearchRead() or isEveryMatchSearchRead() is then false,
     * and $abstractions says so.
     */
    public function isProvenSafe(): bool
    {
        return !$this->hasQuadraticSearch() && $this->isSearchRead() && $this->isEveryMatchSearchRead();
    }

    /**
     * Whether the analysis read the search of preg_match(), which retries
     * the attempt at each offset of the subject: a null $searchCost then
     * says the search was looked at and no quadratic input found, and a
     * cost held is the witness of one. A search read is not a search
     * proven linear.
     *
     * False when no attempt is proven linear, the search being looked at
     * only then: a pattern not analysed, an analysis that failed, an
     * exponential or polynomial attempt, a heuristic verdict. False too
     * when the search went unread, its witness through a shape the model
     * does not read exactly and confirmed by no replay, or the model at
     * its limits: $abstractions then lists "unanchored search not read
     * exactly".
     */
    public function isSearchRead(): bool
    {
        return $this->hasProvenLinearAttempt() && !\in_array(SearchCostProver::UNREAD_SEARCH, $this->abstractions, true);
    }

    /**
     * Whether the analysis read what the functions that look for every
     * match add to that search, preg_match_all(), preg_replace() and
     * preg_split() among them: PHP's retry after an empty match, and the
     * attempt that finds each short match. Of the search they share with
     * preg_match() it says nothing, which isSearchRead() does: the search
     * of every match is covered when both are true. Where $searchCost holds
     * a witness the analysis stops there, every match paying that cost
     * already: nothing is left unread, and this stays true.
     *
     * False when no attempt is proven linear, as isSearchRead() is, and
     * when that part went unread: $abstractions then lists "search of every
     * match not read exactly".
     *
     * Read, with no cost, means that no run was found on which that loop is
     * quadratic, whatever word repeats, "aab" for
     * "[ab](?:aaa|bbb|abab|baba|[ab]+c)?" or "ab" for "a(?:b.*c)?"
     * included. Where the loop holds more than the analysis reads, or a
     * run is found through a lookaround or an atomic group and not
     * replayed, it says false.
     *
     * @see https://php-regex.com/reference/correctness-contracts/ the limits of the search of every match
     */
    public function isEveryMatchSearchRead(): bool
    {
        return $this->hasProvenLinearAttempt() && !\in_array(SearchCostProver::UNREAD, $this->abstractions, true);
    }

    /**
     * Whether an input makes the search quadratic while each of its
     * attempts is linear: $searchCost for every search, or
     * $everyMatchSearchCost for the functions that look for every match.
     */
    public function hasQuadraticSearch(): bool
    {
        return null !== $this->searchCost || null !== $this->everyMatchSearchCost;
    }

    /**
     * The verdict of one match attempt in a few words, the same for every
     * consumer: whether it was proven, the class, or why there is none. The
     * cost of the search that retries the attempt is $searchCost, and that
     * of the functions that look for every match $everyMatchSearchCost.
     */
    public function headline(): string
    {
        if (RedosProof::NotAnalyzed === $this->proof) {
            return null === $this->error ? 'not analyzed' : 'not analyzed (analysis error)';
        }

        if (RedosProof::Proven === $this->proof) {
            switch ($this->complexity) {
                case RedosComplexity::Linear:
                    return 'safe (proven)';
                case RedosComplexity::Exponential:
                    return 'Exponential backtracking (proven)';
                case RedosComplexity::Polynomial:
                    return null === $this->degree
                        ? 'Polynomial backtracking (proven)'
                        : \sprintf('Polynomial backtracking, degree %d%s (proven)', $this->degree, $this->isLowerBound ? ' or more' : '');
                case RedosComplexity::Unknown:
                default:
                    // A proof without a class never says safe: the heuristics speak.
                    break;
            }
        }

        if (RedosSeverity::Safe !== $this->severity) {
            return 'Potential backtracking (heuristic)';
        }

        return RedosProof::BudgetExceeded === $this->proof ? 'not analyzed (budget exceeded)' : 'no risk found (heuristic)';
    }

    public function isConfirmed(): bool
    {
        return RedosMode::Confirmed === $this->mode && (null !== $this->confirmation && $this->confirmation->confirmed);
    }

    /**
     * The hotspot of the highest severity, the first one among equals.
     */
    public function primaryHotspot(): ?Hotspot
    {
        $best = null;
        $bestRank = -1;

        foreach ($this->hotspots as $hotspot) {
            $rank = $hotspot->severity->rank();
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = $hotspot;
            }
        }

        return $best;
    }

    public function exceedsThreshold(RedosSeverity $threshold): bool
    {
        return $this->severity->rank() >= $threshold->rank();
    }

    /**
     * @return array{severity: string, score: int, mode: string, confirmed: bool, confidence: string, vulnerable_part: string|null, trigger: string|null, false_positive_risk: string|null, suggested_rewrite: string|null, recommendations: array<int|string, string>, error: string|null, findings: array<int|string, Finding>, hotspots: array<int|string, Hotspot>, confirmation: Confirmation|null, complexity: string, degree: int|null, proof: string, witness: WitnessArray|null, replayed: bool|null, abstractions: list<string>, target: TargetArray, runtime: array{php: string, pcre: string}, analysis_version: string, search_cost: SearchCostArray|null, upper_bound_degree: int|null, every_match_search_cost: SearchCostArray|null, lower_bound: bool}
     */
    public function jsonSerialize(): array
    {
        return [
            'severity' => $this->severity->value,
            'score' => $this->score,
            'mode' => $this->mode->value,
            'confirmed' => $this->isConfirmed(),
            'confidence' => $this->confidence->value,
            'vulnerable_part' => $this->vulnerablePart,
            'trigger' => $this->trigger,
            'false_positive_risk' => $this->falsePositiveRisk,
            'suggested_rewrite' => $this->suggestedRewrite,
            'recommendations' => $this->recommendations,
            'error' => $this->error,
            'findings' => $this->findings,
            'hotspots' => $this->hotspots,
            'confirmation' => $this->confirmation,
            'complexity' => $this->complexity->value,
            'degree' => $this->degree,
            'proof' => $this->proof->value,
            'witness' => $this->witness?->toArray(),
            'replayed' => $this->replayed,
            'abstractions' => $this->abstractions,
            'target' => $this->target->toArray(),
            'runtime' => ['php' => $this->phpVersion, 'pcre' => $this->pcreVersion],
            'analysis_version' => $this->analysisVersion,
            'search_cost' => $this->searchCost?->toArray(),
            'upper_bound_degree' => $this->upperBoundDegree,
            'every_match_search_cost' => $this->everyMatchSearchCost?->toArray(),
            'lower_bound' => $this->isLowerBound,
        ];
    }

    /**
     * Whether one match attempt is proven linear: what the search costs is
     * looked at only then.
     */
    private function hasProvenLinearAttempt(): bool
    {
        return RedosProof::Proven === $this->proof && RedosComplexity::Linear === $this->complexity;
    }
}
