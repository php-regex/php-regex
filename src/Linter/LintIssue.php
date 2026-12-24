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

use PHPRegex\Linter\Advice\RedosHints;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Validation\ValidationErrorCategory;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Redos\RedosAnalysis;

/**
 * One finding of a lint run: where it lies, what was found, and how bad it
 * is. Every report reads it: the JSON report key by key, the console its
 * message and hint, the GitHub, Checkstyle and JUnit reports its
 * diagnostic, a baseline its identifier.
 *
 * $file, $line, $column and $fileOffset place the pattern in its file,
 * $offset the finding in the pattern's body and $end, exclusive, where it
 * ends there, null when unknown. $validation is the verdict
 * on a pattern that does not compile, at the floor or at the version of
 * $target; $analysis the verdict of a ReDoS finding; $target the PHP and
 * PCRE2 that reported the finding, when it is not the floor. $variant is
 * what the pattern says of a constant of PHP whose value depends on the
 * system, 'DIRECTORY_SEPARATOR is "\"' for instance, when it is built of
 * one: the argument holds a pattern for each value, and a finding of some
 * of them only holds on those systems alone. $pattern is the pattern the
 * finding is in, as the call gives it: an argument that holds several
 * holds them at one place, and each is reported over its own findings.
 * $messageWithoutOffset is the message without the " at offset N" that
 * names $offset, when the message names it, nor the one of the second of
 * two runs written alike: the words a PHPStan baseline keeps, an edit
 * earlier in the pattern leaving them as they are.
 *
 * @internal
 *
 * @phpstan-import-type TargetDescription from ProjectTarget
 */
final class LintIssue
{
    /**
     * The lines of the hint, one sentence each: what the console lists
     * behind its arrow; the hint itself is their join for the reports that
     * keep one string.
     *
     * @var list<string>
     */
    public readonly array $hints;

    /**
     * @param TargetDescription|null $target
     * @param list<string>|null      $hints
     */
    public function __construct(
        public readonly LintSeverity $severity,
        public readonly string $message,
        public readonly string $file,
        public readonly int $line,
        public readonly ?int $column = null,
        public readonly ?int $fileOffset = null,
        public readonly ?int $offset = null,
        public readonly ?int $end = null,
        public readonly ?string $issueId = null,
        public readonly ?string $hint = null,
        public readonly ?string $tip = null,
        public readonly ?string $source = null,
        public readonly ?ValidationResult $validation = null,
        public readonly ?RedosAnalysis $analysis = null,
        /**
         * @var TargetDescription|null
         */
        public readonly ?array $target = null,
        ?array $hints = null,
        public readonly ?string $variant = null,
        public readonly ?string $pattern = null,
        public readonly ?string $messageWithoutOffset = null,
    ) {
        $this->hints = $hints ?? (null === $hint ? [] : [$hint]);
    }

    /**
     * A finding in the pattern of an occurrence, placed where it is.
     *
     * @param TargetDescription|null $target
     * @param list<string>|null      $hints
     */
    public static function at(
        PatternOccurrence $occurrence,
        LintSeverity $severity,
        string $message,
        ?string $issueId = null,
        ?int $offset = null,
        ?int $end = null,
        ?string $hint = null,
        ?string $tip = null,
        ?ValidationResult $validation = null,
        ?RedosAnalysis $analysis = null,
        ?array $target = null,
        ?array $hints = null,
        ?string $messageWithoutOffset = null,
    ): self {
        return new self($severity, $message, $occurrence->file, $occurrence->line, $occurrence->column, $occurrence->fileOffset, $offset, $end, $issueId, $hint, $tip, $occurrence->source, $validation, $analysis, $target, $hints, $occurrence->variant, $occurrence->holdsPattern() ? $occurrence->pattern : null, $messageWithoutOffset);
    }

    /**
     * The identifier the finding is reported, silenced and baselined under:
     * its own, else the error code of the pattern that does not compile, a
     * refusal of the engine when it carries none, as the language server
     * names it.
     */
    public function id(): string
    {
        return $this->issueId ?? ($this->validation->errorCode ?? ErrorCode::PcreRuntime)->value;
    }

    /**
     * The section of the docs that explains the finding, by its
     * identifier; null when the docs hold none of its own, as for the error
     * code of a pattern that does not compile.
     */
    public function docsUrl(): ?string
    {
        return RuleCatalog::docsUrl($this->id());
    }

    /**
     * The same finding, its file named as the reports name it.
     */
    public function withFile(string $file): self
    {
        return new self($this->severity, $this->message, $file, $this->line, $this->column, $this->fileOffset, $this->offset, $this->end, $this->issueId, $this->hint, $this->tip, $this->source, $this->validation, $this->analysis, $this->target, $this->hints, $this->variant, $this->pattern, $this->messageWithoutOffset);
    }

    /**
     * The same finding, reported by the PHP and PCRE2 of $target.
     *
     * @param TargetDescription $target
     */
    public function withTarget(array $target): self
    {
        return new self($this->severity, $this->message, $this->file, $this->line, $this->column, $this->fileOffset, $this->offset, $this->end, $this->issueId, $this->hint, $this->tip, $this->source, $this->validation, $this->analysis, $target, $this->hints, $this->variant, $this->pattern, $this->messageWithoutOffset);
    }

    /**
     * The same finding, as one that holds on the systems of its $variant
     * alone: a warning at most, an error among them brought down to one,
     * and its message says which value of the constant it holds for. One
     * whose pattern is built of no such constant is returned as it is.
     */
    public function onVariantAlone(): self
    {
        if (null === $this->variant) {
            return $this;
        }

        return new self(
            $this->severity->failsRun() ? LintSeverity::Warning : $this->severity,
            $this->message.' Holds when '.$this->variant.'.',
            $this->file,
            $this->line,
            $this->column,
            $this->fileOffset,
            $this->offset,
            $this->end,
            $this->issueId,
            $this->hint,
            $this->tip,
            $this->source,
            $this->validation,
            $this->analysis,
            $this->target,
            $this->hints,
            $this->variant,
            $this->pattern,
            null === $this->messageWithoutOffset ? null : $this->messageWithoutOffset.' Holds when '.$this->variant.'.',
        );
    }

    /**
     * The finding as the GitHub, Checkstyle and JUnit reports show it: its
     * kind, the snippet under its message and the suggestion after it.
     */
    public function diagnostic(): Diagnostic
    {
        if (null !== $this->validation) {
            $type = match ($this->validation->category) {
                ValidationErrorCategory::Semantic => DiagnosticType::Semantic,
                ValidationErrorCategory::Limit => DiagnosticType::Limit,
                default => DiagnosticType::Syntax,
            };

            return new Diagnostic($type, $this->severity, $this->message, $this->validation->errorCode?->value, $this->validation->caretSnippet, $this->validation->hint);
        }

        if (null === $this->analysis) {
            return new Diagnostic(DiagnosticType::Lint, $this->severity, $this->message, $this->issueId, null, $this->hint);
        }

        // A search cost stands beside a linear attempt: its own attack, and
        // no advice of the per-attempt verdict.
        $searchCost = $this->analysis->searchCost;
        if (RedosVerdict::SEARCH_ISSUE_ID === $this->issueId && null !== $searchCost) {
            return new Diagnostic(DiagnosticType::Security, $this->severity, $this->message, $this->issueId, implode("\n", RedosVerdict::searchEvidence($searchCost, $this->analysis->pcreVersion)));
        }

        // So does the search of the calls that look for every match.
        $everyMatchCost = $this->analysis->everyMatchSearchCost;
        if (RedosVerdict::SEARCH_ISSUE_ID === $this->issueId && null !== $everyMatchCost) {
            // Its evidence names the call it was found for when given.
            return new Diagnostic(DiagnosticType::Security, $this->severity, $this->message, $this->issueId, implode("\n", [] !== $this->hints ? $this->hints : RedosVerdict::everyMatchEvidence($everyMatchCost, $this->analysis->pcreVersion)));
        }

        // The attack, already escaped, its replay, then what each finding
        // says the risk is: the reports that keep only the message and the
        // suggestion still show the evidence and the diagnosis.
        $lines = [...RedosVerdict::evidence($this->analysis), ...RedosHints::messages($this->analysis)];

        return new Diagnostic(DiagnosticType::Security, $this->severity, $this->message, $this->issueId, [] !== $lines ? implode("\n", $lines) : null, $this->suggestion($this->analysis));
    }

    /**
     * The rewrite the hint lists first, without its prefix: what the
     * console lists first too. An issue built without its hint lines
     * falls back on the first recommendation of its analysis.
     */
    private function suggestion(RedosAnalysis $analysis): ?string
    {
        foreach ($this->hints as $line) {
            if (str_starts_with($line, RedosHints::SUGGESTION)) {
                return substr($line, \strlen(RedosHints::SUGGESTION));
            }
        }

        return $analysis->recommendations[0] ?? null;
    }
}
