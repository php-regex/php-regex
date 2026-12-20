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
use PHPRegex\Parser\Text\Path;

/**
 * Checkstyle XML output formatter.
 *
 * @phpstan-import-type FlattenedProblem from LintReport
 * @phpstan-import-type LintResult from LintReport
 *
 * @internal
 */
final class CheckstyleFormatter extends AbstractOutputFormatter
{
    public function format(LintReport $report): string
    {
        $entries = $this->flattenProblems($report->results);
        $byFile = [];

        foreach ($entries as $entry) {
            $file = $this->normalizeFile((string) $entry['file']);
            $byFile[$file][] = $entry;
        }

        $lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<checkstyle version="4.3">'];

        foreach ($byFile as $file => $fileEntries) {
            $lines[] = \sprintf('  <file name="%s">', ReportSpelling::xmlAttribute($file));
            foreach ($fileEntries as $entry) {
                $problem = $entry['problem'];
                \assert($problem instanceof Diagnostic);

                $line = $this->normalizeLine((int) $entry['line']);
                // The column of the pattern in the file, as the JSON report
                // gives it; the attribute is optional, left out when unknown.
                $entryColumn = $entry['column'] ?? null;
                $column = null !== $entryColumn ? \sprintf(' column="%d"', $entryColumn) : '';
                $severity = $problem->severity->level();
                $message = $this->formatProblemMessage($problem, $entry);
                $source = $this->formatCheckstyleSource($problem);

                $lines[] = \sprintf(
                    '    <error line="%d"%s severity="%s" message="%s" source="%s"/>',
                    $line,
                    $column,
                    ReportSpelling::xmlAttribute($severity),
                    ReportSpelling::xmlAttribute($message),
                    ReportSpelling::xmlAttribute($source),
                );
            }
            $lines[] = '  </file>';
        }

        $lines[] = '</checkstyle>';

        return implode("\n", $lines)."\n";
    }

    /**
     * The document of a run that stopped: one error, set on the file or
     * the directory it stopped on, or on the root of the run, ".".
     */
    public function formatError(string $message, ?string $file = null): string
    {
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<checkstyle version="4.3">',
            \sprintf('  <file name="%s">', ReportSpelling::xmlAttribute(null === $file ? '.' : $this->normalizeFile($file))),
            \sprintf(
                '    <error line="1" column="1" severity="error" message="%s" source="php-regex"/>',
                ReportSpelling::xmlAttribute($message),
            ),
            '  </file>',
            '</checkstyle>',
        ];

        return implode("\n", $lines)."\n";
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

    private function normalizeFile(string $file): string
    {
        return Path::normalize($file);
    }

    private function normalizeLine(int $line): int
    {
        return max(1, $line);
    }

    /**
     * @phpstan-param FlattenedProblem $context
     */
    private function formatProblemMessage(Diagnostic $problem, array $context): string
    {
        $parts = [$problem->message];
        $location = $context['location'] ?? null;

        if (\is_string($location) && '' !== $location) {
            $parts[] = 'Location: '.$location;
        }

        if (null !== $problem->snippet && '' !== $problem->snippet) {
            $parts[] = $problem->snippet;
        }

        if (null !== $problem->suggestion && '' !== $problem->suggestion) {
            $parts[] = 'Suggestion: '.$problem->suggestion;
        }

        // The format has no attribute for a link: it ends the message.
        $docsUrl = $problem->docsUrl();
        if (null !== $docsUrl) {
            $parts[] = 'Read more: '.$docsUrl;
        }

        return implode("\n", $parts);
    }

    /**
     * The issue's identifier, as the JSON report gives it
     * ("regex.lint.quantifier.nested", "regex.group.unclosed"); the
     * library's name for an issue that has none.
     */
    private function formatCheckstyleSource(Diagnostic $problem): string
    {
        return null !== $problem->code && '' !== $problem->code ? $problem->code : 'php-regex';
    }
}
