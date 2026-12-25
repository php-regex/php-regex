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

use PHPRegex\Linter\DiagnosticType;
use PHPRegex\Linter\Extraction\MemoryBudget;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;

/**
 * SARIF 2.1.0 output formatter, with the properties GitHub code scanning
 * needs to show a result where its pattern stands.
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

    /**
     * Bytes of memory the lines of a file need per byte of it: up to 24,
     * where each holds two.
     */
    private const LINES_FACTOR = 24;

    private const LEVELS = ['error' => 'error', 'warning' => 'warning', 'info' => 'note'];

    private const SECURITY_ISSUES = [RedosVerdict::ISSUE_ID, RedosVerdict::SEARCH_ISSUE_ID];

    /**
     * The lines of the file read last: the results come file by file.
     *
     * @var array{string, list<string|null>|null}
     */
    private array $source = ['', null];

    /**
     * The line of that file read last, with the code units it holds and
     * those before the byte "at": the findings of a line come in the order
     * it writes them, and each is counted from the one before.
     *
     * @var array{number: int, text: string|null, length: int, at: int, units: int}
     */
    private array $line = ['number' => 0, 'text' => null, 'length' => 0, 'at' => 0, 'units' => 0];

    /**
     * @param string|null $version the version of the library: code scanning tells by it a result a new release brings from one the code brings
     */
    public function __construct(private readonly ?string $version = null)
    {
        parent::__construct();
    }

    public function format(LintReport $report): string
    {
        $rules = RuleCatalog::descriptions();
        $fingerprints = new FindingFingerprints();
        $results = [];

        foreach ($report->results as $result) {
            $location = ['artifactLocation' => self::artifact($result['file']), 'region' => $this->region($result)];
            foreach (LintReport::problems($result) as $problem) {
                $id = $problem->id();
                $rules[$id] ??= \sprintf(DiagnosticType::Limit === $problem->type ? 'The pattern was not judged: it passes a limit of the library (%s).' : 'The pattern does not compile (%s).', $id);
                $results[] = [
                    'ruleId' => $id,
                    'level' => self::LEVELS[$problem->severity->level()],
                    'message' => self::message(self::describe($problem, $result['location'] ?? null)),
                    'locations' => [['physicalLocation' => $location]],
                    'partialFingerprints' => ['phpRegexFinding/v1' => $fingerprints->next($id, $result)],
                ];
            }
        }
        $this->source = ['', null];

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
            // PHP ends a line at a lone carriage return too.
            'newlineSequences' => ["\r\n", "\n", "\r"],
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
            $url = RuleCatalog::errorCodesUrl();
        }

        $rule = [
            'id' => $id,
            'shortDescription' => self::message($description),
            'fullDescription' => self::message($description),
        ];
        if (null === $url) {
            $rule['help'] = self::message($description);
        } else {
            $rule['helpUri'] = $url;
            $rule['help'] = self::message($description."\nRead more: ".$url) + ['markdown' => \sprintf('[Read more about `%s`](%s)', $id, $url)];
        }
        if (\in_array($id, self::SECURITY_ISSUES, true)) {
            $rule['properties'] = ['tags' => ['security']];
        }

        return $rule;
    }

    /**
     * A message, its braces doubled: "{1}" would name an argument of it. Its
     * invalid bytes are spelled first, while the caret of a snippet still
     * stands where it was counted. "[a-f](12)" stays as the pattern writes
     * it, though SARIF reads a link there, to the location of the result
     * whose id is 12, or to the address the pattern holds in its place: it
     * has no other spelling for one that is no link.
     *
     * @return array{text: string}
     */
    private static function message(string $text): array
    {
        return ['text' => strtr(JsonDocument::spellInvalidBytes($text), ['{' => '{{', '}' => '}}'])];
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
     * cannot be read back in the file. The last line past the end of the
     * file, where the entry of a baseline may stand once the file got
     * shorter: GitHub asks for a line in every result.
     *
     * @param LintResult $result
     *
     * @return SarifRegion
     */
    private function region(array $result): array
    {
        $line = max(1, $result['line']);
        $lines = $this->lines($result['file']);
        if (null !== $lines && $line > \count($lines)) {
            return ['startLine' => \count($lines)];
        }

        if ($line !== $this->line['number']) {
            $this->line = self::readLine($line, $lines[$line - 1] ?? null);
        }

        $column = $result['column'] ?? null;
        $text = $this->line['text'];
        // A byte that continues a character starts no pattern.
        if (null === $column || null === $text || $column > \strlen($text) || 0x80 === (\ord($text[$column - 1]) & 0xC0)) {
            return ['startLine' => $line];
        }

        $at = $this->line['at'];
        $this->line['units'] += $column - 1 >= $at
            ? self::codeUnits(substr($text, $at, $column - 1 - $at))
            : -self::codeUnits(substr($text, $column - 1, $at - $column + 1));
        $this->line['at'] = $column - 1;

        return ['startLine' => $line, 'startColumn' => $this->line['units'] + 1, 'endLine' => $line, 'endColumn' => $this->line['length'] + 1];
    }

    /**
     * A line whose columns are to be counted, from its first byte; its text
     * is null when it is not UTF-8. A byte order mark is no column of it.
     *
     * @return array{number: int, text: string|null, length: int, at: int, units: int}
     */
    private static function readLine(int $number, ?string $text): array
    {
        if (null === $text || !mb_check_encoding($text, 'UTF-8')) {
            return ['number' => $number, 'text' => null, 'length' => 0, 'at' => 0, 'units' => 0];
        }

        $start = 1 === $number && str_starts_with($text, "\xEF\xBB\xBF") ? 3 : 0;

        return ['number' => $number, 'text' => $text, 'length' => self::codeUnits(substr($text, $start)), 'at' => $start, 'units' => 0];
    }

    /**
     * The lines of a file, without their newlines; null when it cannot be
     * read, or not in the memory left, as a file the lint refused for its
     * size. Each is null in a file with a lone carriage return: a line of
     * PHP ends there, but the column of a finding does not start again.
     *
     * @return list<string|null>|null
     */
    private function lines(string $file): ?array
    {
        if ($file !== $this->source[0]) {
            $code = is_file($file) && MemoryBudget::allowsSize((int) @filesize($file), self::LINES_FACTOR) ? @file_get_contents($file) : false;
            $lines = null;
            if (false !== $code) {
                $code = str_replace("\r\n", "\n", $code);
                $newlines = strtr($code, "\r", "\n");
                $lines = explode("\n", str_ends_with($newlines, "\n") ? substr($newlines, 0, -1) : $newlines);
                if ($newlines !== $code) {
                    $lines = array_fill(0, \count($lines), null);
                }
            }
            $this->source = [$file, $lines];
            $this->line['number'] = 0;
        }

        return $this->source[1];
    }

    private static function codeUnits(string $text): int
    {
        return \strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) >> 1;
    }
}
