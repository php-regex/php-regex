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

namespace PHPRegex\Linter\Formatter;

use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Redos\RedosAnalysis;

/**
 * An issue and an optimization as the JSON report writes them, key by key:
 * a property added to an issue or to a value object does not reach the
 * report unless it is mapped here. Every issue carries every key, null when
 * it does not apply.
 *
 * @internal
 *
 * @phpstan-type JsonIssue array{
 *     severity: string,
 *     file: string,
 *     line: int,
 *     column: int|null,
 *     file_offset: int|null,
 *     offset: int|null,
 *     end: int|null,
 *     issue_id: string,
 *     docs_url: string|null,
 *     message: string,
 *     hint: string|null,
 *     tip: string|null,
 *     source: string|null,
 *     validation: ValidationResult|null,
 *     analysis: RedosAnalysis|null,
 *     target: array{php: string, pcre: string, guard: string|null, guard_pcre: string|null}|null,
 * }
 * @phpstan-type JsonOptimization array{
 *     file: string,
 *     line: int,
 *     column: int|null,
 *     file_offset: int|null,
 *     optimization: OptimizationResult,
 *     savings: int,
 *     source: string|null,
 * }
 *
 * @phpstan-import-type OptimizationEntry from LintReport
 * @phpstan-import-type TargetDescription from ProjectTarget
 */
final class JsonFinding
{
    private function __construct() {}

    /**
     * The severity is the level of the issue's (LintSeverity::level()):
     * a style or a performance rule is an info, a critical ReDoS an error.
     *
     * @return JsonIssue
     */
    public static function issue(LintIssue $issue): array
    {
        return [
            'severity' => $issue->severity->level(),
            'file' => $issue->file,
            'line' => $issue->line,
            'column' => $issue->column,
            'file_offset' => $issue->fileOffset,
            // Where in the pattern's body the finding lies, its end
            // exclusive; null where unknown.
            'offset' => $issue->offset,
            'end' => $issue->end,
            'issue_id' => $issue->id(),
            // The section of the docs that explains the issue.
            'docs_url' => $issue->docsUrl(),
            'message' => $issue->message,
            'hint' => $issue->hint,
            'tip' => $issue->tip,
            'source' => $issue->source,
            'validation' => $issue->validation,
            'analysis' => $issue->analysis,
            // The PHP and PCRE2 of the range that refuse a pattern the
            // floor accepts, or that judged it under a guard or a marker,
            // with the constraint of the guard; null when the issue is the
            // floor's.
            'target' => null === $issue->target ? null : self::target($issue->target),
        ];
    }

    /**
     * @phpstan-param OptimizationEntry $optimization
     *
     * @return JsonOptimization
     */
    public static function optimization(array $optimization): array
    {
        return [
            'file' => $optimization['file'],
            'line' => $optimization['line'],
            'column' => $optimization['column'] ?? null,
            'file_offset' => $optimization['fileOffset'] ?? null,
            'optimization' => $optimization['optimization'],
            'savings' => $optimization['savings'],
            'source' => $optimization['source'] ?? null,
        ];
    }

    /**
     * An issue's target with every key of the contract: the constraint of
     * the guard or the marker that narrowed the versions judged, null when
     * none did.
     *
     * @param TargetDescription $target
     *
     * @return array{php: string, pcre: string, guard: string|null, guard_pcre: string|null}
     */
    private static function target(array $target): array
    {
        return ['php' => $target['php'], 'pcre' => $target['pcre'], 'guard' => $target['guard'] ?? null, 'guard_pcre' => $target['guard_pcre'] ?? null];
    }
}
