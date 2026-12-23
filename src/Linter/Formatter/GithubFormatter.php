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

use PHPRegex\Linter\Diagnostic;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Parser\Text\Ascii;

/**
 * GitHub Actions output formatter.
 *
 * @phpstan-import-type FlattenedProblem from LintReport
 * @phpstan-import-type LintResult from LintReport
 *
 * @internal
 */
final class GithubFormatter extends AbstractOutputFormatter
{
    public function format(LintReport $report): string
    {
        $lines = [];

        foreach ($this->flattenProblems($report->results) as $entry) {
            $lines[] = $this->formatGithubAnnotation($entry)."\n";
        }

        return implode('', $lines);
    }

    /**
     * The annotation of a run that stopped, on the file or the directory
     * it stopped on when it names one.
     */
    public function formatError(string $message, ?string $file = null): string
    {
        $properties = null === $file ? '' : ' file='.$this->escapeGithubProperty(ReportSpelling::displayText($file));

        return "::error{$properties}::{$this->escapeGithubData(ReportSpelling::displayText($message))}";
    }

    /**
     * @phpstan-param array<LintResult> $results
     *
     * @phpstan-return array<FlattenedProblem>
     */
    private function flattenProblems(array $results): array
    {
        $flattened = [];

        foreach ($results as $result) {
            foreach (LintReport::problems($result) as $problem) {
                $flattened[] = [
                    'file' => $result['file'],
                    'line' => $result['line'],
                    'column' => $result['column'] ?? null,
                    'source' => $result['source'] ?? null,
                    'pattern' => $result['pattern'],
                    'location' => $result['location'] ?? null,
                    'problem' => $problem,
                ];
            }
        }

        return $flattened;
    }

    /**
     * @phpstan-param FlattenedProblem $entry
     */
    private function formatGithubAnnotation(array $entry): string
    {
        $problem = $entry['problem'];
        \assert($problem instanceof Diagnostic);

        $level = $this->mapAnnotationLevel($problem->severity);
        $file = $entry['file'];
        $line = $entry['line'];
        // The column of the pattern in the file, as the JSON report gives
        // it; a position inside the pattern is not one.
        $column = $entry['column'] ?? null;
        $title = $this->formatProblemTitle($problem);
        $message = $this->formatProblemMessage($problem, $entry);

        $properties = [];
        if ('' !== $file) {
            $properties[] = 'file='.$this->escapeGithubProperty(ReportSpelling::displayText($file));
            $properties[] = 'line='.$line;
            if (null !== $column) {
                $properties[] = 'col='.$column;
            }
        }

        if ('' !== $title) {
            $properties[] = 'title='.$this->escapeGithubProperty($title);
        }

        $suffix = [] === $properties ? '' : ' '.implode(',', $properties);

        return \sprintf('::%s%s::%s', $level, $suffix, $this->escapeGithubData($message));
    }

    private function mapAnnotationLevel(LintSeverity $severity): string
    {
        // GitHub calls an info a notice.
        $level = $severity->level();

        return 'info' === $level ? 'notice' : $level;
    }

    private function formatProblemTitle(Diagnostic $problem): string
    {
        $title = Ascii::upperFirst($problem->type->value);
        if (null !== $problem->code && '' !== $problem->code) {
            $title .= ' ('.$problem->code.')';
        }

        return $title;
    }

    /**
     * @phpstan-param FlattenedProblem $context
     */
    private function formatProblemMessage(Diagnostic $problem, array $context): string
    {
        $parts = [ReportSpelling::displayText($problem->message)];
        $location = $context['location'] ?? null;

        if (\is_string($location) && '' !== $location) {
            $parts[] = 'Location: '.ReportSpelling::displayField($location);
        }

        if (null !== $problem->snippet && '' !== $problem->snippet) {
            $parts[] = ReportSpelling::displaySnippet($problem->snippet, $context['pattern'] ?? null);
        }

        if (null !== $problem->suggestion && '' !== $problem->suggestion) {
            $parts[] = 'Suggestion: '.ReportSpelling::displayText($problem->suggestion);
        }

        // An annotation has no property for a link: it ends the message.
        $docsUrl = $problem->docsUrl();
        if (null !== $docsUrl) {
            $parts[] = 'Read more: '.$docsUrl;
        }

        return implode("\n", $parts);
    }

    /**
     * A property value as the runner reads it back: the data escapes, then
     * ":" and ",", which would otherwise end the property.
     */
    private function escapeGithubProperty(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], $this->escapeGithubData($value));
    }

    /**
     * The message of a workflow command as the runner reads it back: "%"
     * first, so that the "%" of the escapes written after it stays as is,
     * then the carriage return and the line feed.
     */
    private function escapeGithubData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }
}
