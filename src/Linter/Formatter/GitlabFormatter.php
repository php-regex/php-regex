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
use PHPRegex\Parser\Json\JsonDocument;

/**
 * GitLab Code Quality output formatter: the array of findings GitLab reads
 * from an "artifacts:reports:codequality" file.
 *
 * @internal
 */
final class GitlabFormatter extends AbstractOutputFormatter
{
    /**
     * What names a finding the library gives no identifier.
     */
    private const TOOL = 'php-regex';

    public function format(LintReport $report): string
    {
        $fingerprints = new FindingFingerprints();
        $entries = [];

        foreach ($report->results as $result) {
            foreach (LintReport::problems($result) as $problem) {
                $id = $problem->code ?? self::TOOL;
                $severity = match ($problem->severity) {
                    LintSeverity::Critical => 'critical',
                    LintSeverity::Error => 'major',
                    LintSeverity::Warning => 'minor',
                    default => 'info',
                };
                $entries[] = self::entry(self::describe($problem, $result['location'] ?? null), $id, $fingerprints->next($id, $result), $severity, $result['file'], $result['line']);
            }
        }

        return JsonDocument::encode($entries);
    }

    /**
     * The document of a run that stopped: one finding, set on the file or
     * the directory it stopped on, or on the root of the run, ".". An empty
     * array would say that the run found nothing.
     */
    public function formatError(string $message, ?string $file = null): string
    {
        return JsonDocument::encode([
            self::entry($message, self::TOOL, hash('xxh128', self::TOOL."\0".$message), 'blocker', $file, 1),
        ]);
    }

    /**
     * @return array{description: string, check_name: string, fingerprint: string, severity: string, location: array{path: string, lines: array{begin: int}}}
     */
    private static function entry(string $description, string $id, string $fingerprint, string $severity, ?string $file, int $line): array
    {
        return [
            'description' => $description,
            'check_name' => $id,
            'fingerprint' => $fingerprint,
            'severity' => $severity,
            'location' => [
                'path' => null === $file ? '.' : (new RelativePathHelper())->getRelativePath($file),
                'lines' => ['begin' => max(1, $line)],
            ],
        ];
    }

    /**
     * What the finding says, without its snippet: GitLab shows the
     * description as one paragraph, where a caret points at nothing.
     */
    private static function describe(Diagnostic $problem, ?string $location): string
    {
        $parts = [$problem->message];
        if (null !== $location && '' !== $location) {
            $parts[] = 'Location: '.$location;
        }
        if (null !== $problem->suggestion && '' !== $problem->suggestion) {
            $parts[] = 'Suggestion: '.$problem->suggestion;
        }
        $docsUrl = $problem->docsUrl();
        if (null !== $docsUrl) {
            $parts[] = 'Read more: '.$docsUrl;
        }

        return implode("\n", $parts);
    }
}
