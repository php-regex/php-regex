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

namespace PHPRegex\Mcp\Tool;

use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintRequest;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\RangePoints;
use PHPRegex\Linter\Source\PatternSourceCollection;
use PHPRegex\Mcp\ToolResult;

/**
 * regex_lint: what the lint rules find in one pattern, each finding as the
 * JSON report of `regex lint` writes it, without the keys that place it in
 * a file. The rules run with their defaults, as they do without a
 * regex.json.
 *
 * @internal
 */
final class LintTool extends AbstractTool
{
    public function execute(array $arguments): ToolResult
    {
        $pattern = self::pattern($arguments);
        if ($pattern instanceof ToolResult) {
            return $pattern;
        }
        $judged = $this->regex($arguments);
        if ($judged instanceof ToolResult) {
            return $judged;
        }
        [$regex, $target] = $judged;

        $refusal = self::refusal($regex, $pattern);
        if (null !== $refusal) {
            return $refusal;
        }

        $floor = $regex->parser();
        $later = $target->rangeParsers($floor);
        $lint = new LintService(new AnalysisService($floor, range: $later), new PatternSourceCollection([]));
        $report = $lint->analyze([PatternOccurrence::found($pattern, '', 1)], new LintRequest([], [], 1));

        $lines = $issues = $optimizations = [];
        foreach ($report->results as $result) {
            foreach (LintReport::problems($result) as $problem) {
                $lines[] = \sprintf('%s: %s (%s)', self::label($problem->severity), $problem->message, $problem->code);
                $lines[] = null === $problem->suggestion ? null : 'Suggestion: '.$problem->suggestion;
                $lines[] = null === $problem->docsUrl() ? null : 'Read more: '.$problem->docsUrl();
            }
            foreach ($result['issues'] as $issue) {
                $issues[] = self::issue($issue);
            }
            foreach ($result['optimizations'] as $optimization) {
                $optimizations[] = ['optimization' => $optimization['optimization'], 'savings' => $optimization['savings']];
            }
        }

        // What a later version of the range finds is among the issues.
        $text = [] === $lines ? 'No issue found.' : self::lines(...$lines);

        return ToolResult::document(self::lines($text, self::notes($target)), [
            'pattern' => $pattern,
            'issues' => $issues,
            'optimizations' => $optimizations,
            'target' => $target->toArray(),
            'range' => RangePoints::of($floor, $later, $pattern),
        ]);
    }

    private static function label(LintSeverity $severity): string
    {
        return match ($severity->level()) {
            'error' => 'Error',
            'warning' => 'Warning',
            default => 'Info',
        };
    }

    /**
     * @return array{severity: string, offset: int|null, end: int|null, issue_id: string, docs_url: string|null, message: string, hint: string|null, tip: string|null, target: array{php: string, pcre: string, guard: null, guard_pcre: null}|null}
     */
    private static function issue(LintIssue $issue): array
    {
        return [
            'severity' => $issue->severity->level(),
            'offset' => $issue->offset,
            'end' => $issue->end,
            'issue_id' => $issue->id(),
            'docs_url' => $issue->docsUrl(),
            'message' => $issue->message,
            'hint' => $issue->hint,
            'tip' => $issue->tip,
            // No guard surrounds a pattern on its own: the keys are those
            // of the report.
            'target' => null === $issue->target ? null : ['php' => $issue->target['php'], 'pcre' => $issue->target['pcre'], 'guard' => null, 'guard_pcre' => null],
        ];
    }
}
