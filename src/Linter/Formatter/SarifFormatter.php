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
use PHPRegex\Linter\DiagnosticType;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;

/**
 * SARIF 2.1.0 output formatter, with every property GitHub code scanning
 * reads.
 *
 * @phpstan-type SarifArtifact array{uri: string, uriBaseId?: string}
 * @phpstan-type SarifRegion array{startLine: int, startColumn?: int, endLine?: int, endColumn?: int}
 * @phpstan-type SarifNotification array{level: string, message: array{text: string}, locations?: list<array{physicalLocation: array{artifactLocation: SarifArtifact}}>}
 * @phpstan-type SarifResult array{ruleId: string, level: string, message: array{text: string}, locations: list<array{physicalLocation: array{artifactLocation: SarifArtifact, region: SarifRegion}}>, partialFingerprints: array<string, string>}
 *
 * @phpstan-import-type LintResult from LintReport
 *
 * @internal
 */
final class SarifFormatter extends AbstractOutputFormatter
{
    /**
     * The directory the run started in, which the relative URIs start from.
     */
    private const BASE = '%SRCROOT%';

    private const LEVELS = ['error' => 'error', 'warning' => 'warning', 'info' => 'note'];

    private const SECURITY_ISSUES = [RedosVerdict::ISSUE_ID, RedosVerdict::SEARCH_ISSUE_ID];

    /**
     * The lines of the file read last: the results come file by file.
     *
     * @var array{string, list<string>}
     */
    private array $source = ['', []];

    /**
     * @param string|null $version the version of the library: code scanning tells by it a result a new release brings from one the code brings
     */
    public function __construct(private readonly ?string $version = null)
    {
        parent::__construct();
    }

    public function format(LintReport $report): string
    {
        $rules = [...RuleCatalog::descriptions(), LintService::ISSUE_ID_OPTIMIZATION => 'Report a pattern with a shorter equivalent.'];
        $fingerprints = new FindingFingerprints();
        $results = [];

        foreach ($report->results as $result) {
            $location = ['physicalLocation' => ['artifactLocation' => self::artifact($result['file']), 'region' => $this->region($result)]];
            foreach (LintReport::problems($result) as $problem) {
                $id = $problem->code ?? ErrorCode::PcreRuntime->value;
                $rules[$id] ??= \sprintf(DiagnosticType::Limit === $problem->type ? 'The pattern was not judged: it passes a limit of the library (%s).' : 'The pattern does not compile (%s).', $id);
                $results[] = [
                    'ruleId' => $id,
                    'level' => self::LEVELS[$problem->severity->level()],
                    'message' => self::message(self::describe($problem, $result['location'] ?? null)),
                    'locations' => [$location],
                    'partialFingerprints' => ['phpRegexFinding/v1' => $fingerprints->next($id, $result)],
                ];
            }
        }
        $this->source = ['', []];

        return $this->document($rules, ['executionSuccessful' => true], $results);
    }

    /**
     * The document of a run that stopped: a failed invocation, the error
     * set on the file or the directory it stopped on. It holds no results,
     * where an empty list would say that the run found nothing.
     */
    public function formatError(string $message, string $stage = JsonDocument::STAGE_INTERNAL, ?string $file = null): string
    {
        $notification = ['level' => 'error', 'message' => self::message($message)];
        if (null !== $file) {
            $notification['locations'] = [['physicalLocation' => ['artifactLocation' => self::artifact((new RelativePathHelper())->getRelativePath($file))]]];
        }
        $notifications = \in_array($stage, [JsonDocument::STAGE_USAGE, JsonDocument::STAGE_CONFIG, JsonDocument::STAGE_TARGET], true)
            ? 'toolConfigurationNotifications'
            : 'toolExecutionNotifications';

        return $this->document([], ['executionSuccessful' => false, $notifications => [$notification]], null);
    }

    /**
     * @param array<string, string>                                                                                                                            $rules      what each rule reports, by identifier
     * @param array{executionSuccessful: bool, toolConfigurationNotifications?: list<SarifNotification>, toolExecutionNotifications?: list<SarifNotification>} $invocation
     * @param list<SarifResult>|null                                                                                                                           $results    null for a run that stopped
     */
    private function document(array $rules, array $invocation, ?array $results): string
    {
        $driver = ['name' => 'PHPRegex', 'informationUri' => 'https://php-regex.com/'];
        if (null !== $this->version) {
            $driver['semanticVersion'] = $this->version;
        }
        if ([] !== $rules) {
            $driver['rules'] = array_map(self::rule(...), array_keys($rules), array_values($rules));
        }

        $run = [
            'tool' => ['driver' => $driver],
            'invocations' => [$invocation],
            // Named, not resolved: the report holds no path of the machine.
            'originalUriBaseIds' => [self::BASE => ['description' => ['text' => 'The directory the run started in.']]],
            'columnKind' => 'utf16CodeUnits',
        ];
        if (null !== $results) {
            $run['results'] = $results;
        }

        return JsonDocument::encode([
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [$run],
        ]);
    }

    /**
     * @return array{id: string, shortDescription: array{text: string}, fullDescription: array{text: string}, helpUri?: string, help: array{text: string, markdown?: string}, properties?: array{tags: list<string>}}
     */
    private static function rule(string $id, string $description): array
    {
        $url = RuleCatalog::docsUrl($id);
        if (null === $url && null !== ErrorCode::tryFrom($id)) {
            $url = 'https://php-regex.com/reference/diagnostics/#error-codes';
        }

        $rule = [
            'id' => $id,
            'shortDescription' => ['text' => $description],
            'fullDescription' => ['text' => $description],
        ];
        if (null === $url) {
            $rule['help'] = ['text' => $description];
        } else {
            $rule['helpUri'] = $url;
            $rule['help'] = [
                'text' => $description."\nRead more: ".$url,
                'markdown' => \sprintf('[Read more about `%s`](%s)', $id, $url),
            ];
        }
        if (\in_array($id, self::SECURITY_ISSUES, true)) {
            $rule['properties'] = ['tags' => ['security']];
        }

        return $rule;
    }

    /**
     * What the finding says, without its link: its rule holds it.
     */
    private static function describe(Diagnostic $problem, ?string $location): string
    {
        $parts = [$problem->message];
        if (null !== $location && '' !== $location) {
            $parts[] = 'Location: '.$location;
        }
        if (null !== $problem->snippet && '' !== $problem->snippet) {
            $parts[] = $problem->snippet;
        }
        if (null !== $problem->suggestion && '' !== $problem->suggestion) {
            $parts[] = 'Suggestion: '.$problem->suggestion;
        }

        return implode("\n", $parts);
    }

    /**
     * A message, its braces doubled: "{1}" would name an argument of it.
     *
     * @return array{text: string}
     */
    private static function message(string $text): array
    {
        return ['text' => strtr($text, ['{' => '{{', '}' => '}}'])];
    }

    /**
     * The URI of a file: relative to the directory of the run when the
     * report names it so, else absolute.
     *
     * @return SarifArtifact
     */
    private static function artifact(string $file): array
    {
        if (str_contains($file, '://')) {
            [$scheme, $path] = explode('://', $file, 2);

            return ['uri' => $scheme.'://'.self::encodePath($path)];
        }
        if (str_starts_with($file, '/')) {
            return ['uri' => 'file://'.self::encodePath($file)];
        }
        // A drive, whose colon is part of the path.
        if (\strlen($file) >= 3 && Ascii::isAlpha($file[0]) && ':/' === substr($file, 1, 2)) {
            return ['uri' => 'file:///'.$file[0].':'.self::encodePath(substr($file, 2))];
        }

        return ['uri' => self::encodePath($file), 'uriBaseId' => self::BASE];
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * From the start of the pattern to the end of its line, in UTF-16 code
     * units: the finding counts its column in bytes, and does not say where
     * the pattern ends. The line alone when the column is not known, or
     * cannot be read back in the file.
     *
     * @param LintResult $result
     *
     * @return SarifRegion
     */
    private function region(array $result): array
    {
        $line = max(1, $result['line']);
        $column = $result['column'] ?? null;
        $text = null === $column ? null : $this->line($result['file'], $line);
        if (null === $column || null === $text || $column > \strlen($text)) {
            return ['startLine' => $line];
        }

        $before = substr($text, 0, $column - 1);
        if (1 === $line && str_starts_with($before, "\xEF\xBB\xBF")) {
            [$before, $text] = [substr($before, 3), substr($text, 3)];
        }
        if (!mb_check_encoding($text, 'UTF-8') || !mb_check_encoding($before, 'UTF-8')) {
            return ['startLine' => $line];
        }

        return ['startLine' => $line, 'startColumn' => self::codeUnits($before) + 1, 'endLine' => $line, 'endColumn' => self::codeUnits($text) + 1];
    }

    /**
     * A line of a file, without its newline; null when it cannot be read. A
     * file with a lone carriage return has none: PHP counts a line there,
     * where a reader of the report counts none.
     */
    private function line(string $file, int $line): ?string
    {
        if ($file !== $this->source[0]) {
            $code = str_replace("\r\n", "\n", is_file($file) ? (string) @file_get_contents($file) : '');
            $this->source = [$file, str_contains($code, "\r") ? [] : explode("\n", $code)];
        }

        return $this->source[1][$line - 1] ?? null;
    }

    private static function codeUnits(string $text): int
    {
        return \strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) >> 1;
    }
}
