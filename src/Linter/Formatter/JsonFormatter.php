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
use PHPRegex\Linter\Exception\LintException;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\PcreRuntimeInfo;
use PHPRegex\Parser\Exception\JsonEncodingException;
use PHPRegex\Parser\Json\JsonDocument;

/**
 * JSON output formatter for machine-readable output.
 *
 * Every object is written key by key: a property added to a result does not
 * reach the report unless it is mapped here, nor one added to an issue
 * unless JsonFinding maps it.
 *
 * @phpstan-import-type LintResult from LintReport
 * @phpstan-import-type JsonIssue from JsonFinding
 * @phpstan-import-type JsonOptimization from JsonFinding
 * @phpstan-import-type TargetDescription from ProjectTarget
 *
 * @internal
 */
final class JsonFormatter extends AbstractOutputFormatter
{
    /**
     * @param array{php: string, pcre: string, locale?: string, php_source: string, pcre_source?: string|null, locale_source?: string|null, range?: list<TargetDescription>}|null $target the PHP, PCRE2 and locale the patterns were judged for, where each came from, and every PHP and PCRE2 they were validated at
     */
    public function __construct(OutputConfiguration $config = new OutputConfiguration(), private readonly ?array $target = null)
    {
        parent::__construct($config);
    }

    /**
     * @throws LintException when a value of the report has no JSON form
     */
    public function format(LintReport $report): string
    {
        $data = null === $this->target ? [] : ['target' => $this->target];
        $data += [
            // What ran the judgement: the PCRE2 that compiled the patterns,
            // the PHP whose mbstring tables fold their case under "iu", and
            // the engine settings, as the other documents of the command
            // name them.
            'runtime' => PcreRuntimeInfo::fromIni(),
            // A report reader finds every key on every run, the optional
            // counts included.
            'stats' => [
                'errors' => $report->stats['errors'],
                'warnings' => $report->stats['warnings'],
                'optimizations' => $report->stats['optimizations'],
                'redos_errors' => $report->stats['redos'] ?? 0,
                'infos' => $report->stats['infos'] ?? 0,
                'lint_errors' => $report->stats['lintErrors'] ?? 0,
                'parser_fallbacks' => $report->stats['parserFallbacks'] ?? 0,
                'not_analyzed' => $report->stats['notAnalyzed'] ?? 0,
                // The pattern arguments of the calls read, by the state
                // each ends in: the five sum to the arguments.
                'arguments_constant' => $report->stats['argumentsConstant'] ?? 0,
                'arguments_finite_set' => $report->stats['argumentsFiniteSet'] ?? 0,
                'arguments_quoted_shell' => $report->stats['argumentsQuotedShell'] ?? 0,
                'arguments_raw_shell' => $report->stats['argumentsRawShell'] ?? 0,
                'arguments_opaque' => $report->stats['argumentsOpaque'] ?? 0,
            ],
            'results' => $this->mapResults($report->results),
        ];

        try {
            return JsonDocument::encode($data);
        } catch (JsonEncodingException $e) {
            throw new LintException($e->getMessage(), 0, $e);
        }
    }

    /**
     * The error envelope, {"error", "stage"}; the stage says where the run
     * stopped (usage, config, collect, pattern, internal).
     */
    public function formatError(string $message, string $stage = JsonDocument::STAGE_INTERNAL): string
    {
        return JsonDocument::error($message, $stage);
    }

    /**
     * @phpstan-param array<LintResult> $results
     *
     * @return list<array{file: string, line: int, column: int|null, file_offset: int|null, source: string|null, pattern: string|null, expression: string|null, location: string|null, issues: list<JsonIssue>, optimizations: list<JsonOptimization>}>
     */
    private function mapResults(array $results): array
    {
        $mapped = [];

        foreach ($results as $result) {
            // A malformed entry has nothing a reader could rely on.
            if (!\is_array($result)) {
                continue;
            }

            $mapped[] = [
                'file' => $result['file'],
                'line' => $result['line'],
                'column' => $result['column'] ?? null,
                'file_offset' => $result['fileOffset'] ?? null,
                'source' => $result['source'] ?? null,
                'pattern' => $result['pattern'],
                // The argument as the source writes it, for a result that
                // stands for an argument built at run time: it holds no
                // pattern. Null beside a pattern.
                'expression' => null === $result['pattern'] ? $result['expression'] ?? null : null,
                'location' => $result['location'] ?? null,
                'issues' => array_map(JsonFinding::issue(...), array_values($result['issues'])),
                'optimizations' => array_map(JsonFinding::optimization(...), array_values($result['optimizations'])),
            ];
        }

        return $mapped;
    }
}
