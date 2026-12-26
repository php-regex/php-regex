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

namespace PHPRegex\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * The JSON the regex command and the Symfony and Laravel commands print,
 * written down once: every object of every document, by address, with its
 * exact keys. The command tests check real documents against it and the
 * documentation test checks the reference page against it, so the two cannot
 * drift apart.
 *
 * An address is the document kind for its top level (lint, analyze, debug,
 * redos, transpile, compare, format, error for the error envelope, baseline
 * for a baseline file, symfony_analyze and laravel_routes for the bridges'
 * own reports), then ".key" for a nested object and "[]" for the
 * elements of a list.
 * An object several documents embed has an address of its own (runtime,
 * validation, redos_analysis, benchmark, range_point) and is described once.
 */
final class JsonContract
{
    /**
     * Every key of every document: lower snake_case.
     */
    public const KEY_PATTERN = '/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/';

    /**
     * The keys of each object. An issue, a result, a payload: every key
     * listed here is present, null when it does not apply, unless
     * OPTIONAL_KEYS says otherwise.
     */
    public const OBJECTS = [
        // Shared objects.
        'runtime' => ['php', 'pcre', 'jit', 'backtrack_limit', 'recursion_limit'],
        'validation' => ['is_valid', 'error', 'error_code', 'category', 'offset', 'caret_snippet', 'hint', 'complexity_score'],
        'redos_analysis' => [
            'severity', 'score', 'mode', 'confirmed', 'confidence', 'vulnerable_part',
            'trigger', 'false_positive_risk', 'suggested_rewrite', 'recommendations', 'error', 'findings',
            'hotspots', 'confirmation', 'complexity', 'degree', 'proof', 'witness', 'replayed', 'abstractions',
            'target', 'runtime', 'analysis_version', 'search_cost', 'upper_bound_degree', 'every_match_search_cost',
            'lower_bound',
        ],
        'redos_analysis.target' => ['php', 'pcre', 'locale'],
        'redos_analysis.runtime' => ['php', 'pcre'],
        'redos_analysis.findings[]' => ['severity', 'message', 'pattern', 'trigger', 'suggested_rewrite', 'confidence', 'false_positive_risk'],
        'redos_analysis.hotspots[]' => ['start', 'end', 'severity', 'pattern', 'trigger'],
        'redos_analysis.witness' => ['prefix', 'pump', 'suffix', 'call', 'min_repetitions', 'min_repetitions_under_jit'],
        'redos_analysis.search_cost' => ['degree', 'cause', 'witness', 'replayed'],
        'redos_analysis.search_cost.witness' => ['prefix', 'run', 'breaker'],
        'redos_analysis.every_match_search_cost' => ['degree', 'cause', 'witness', 'replayed'],
        'redos_analysis.every_match_search_cost.witness' => ['prefix', 'run', 'breaker'],
        'redos_analysis.confirmation' => [
            'confirmed', 'samples', 'jit_setting', 'backtrack_limit', 'recursion_limit', 'iterations',
            'timeout_ms', 'timed_out', 'evidence', 'note', 'error',
        ],
        'redos_analysis.confirmation.samples[]' => ['input_length', 'duration_ms', 'input_preview', 'preg_error_code', 'preg_error'],
        'benchmark' => ['label', 'result', 'wall_ms', 'avg_ms', 'cpu_ms', 'mem_bytes', 'peak_bytes', 'error', 'error_code', 'iterations'],
        // The verdict of one PHP version of the range a single-pattern
        // command judged, the floor first.
        'range_point' => ['php', 'pcre', 'is_valid', 'error', 'error_code', 'hint', 'parses_differently'],

        // The error envelope.
        'error' => ['error', 'stage', 'validation'],

        // regex lint --format=json
        'lint' => ['target', 'runtime', 'stats', 'results'],
        'lint.target' => ['php', 'pcre', 'locale', 'php_source', 'pcre_source', 'locale_source', 'range'],
        'lint.target.range[]' => ['php', 'pcre'],
        'lint.stats' => [
            'errors', 'warnings', 'optimizations', 'redos_errors', 'infos', 'lint_errors', 'parser_fallbacks', 'not_analyzed',
            'arguments_constant', 'arguments_finite_set', 'arguments_quoted_shell', 'arguments_raw_shell', 'arguments_opaque',
        ],
        'lint.results[]' => ['file', 'line', 'column', 'file_offset', 'source', 'pattern', 'expression', 'location', 'issues', 'optimizations'],
        'lint.results[].issues[]' => [
            'severity', 'file', 'line', 'column', 'file_offset', 'offset', 'end', 'issue_id', 'docs_url', 'message', 'hint',
            'tip', 'source', 'validation', 'analysis', 'target',
        ],
        'lint.results[].issues[].target' => ['php', 'pcre', 'guard', 'guard_pcre'],
        'lint.results[].optimizations[]' => ['file', 'line', 'column', 'file_offset', 'optimization', 'savings', 'source'],
        'lint.results[].optimizations[].optimization' => ['original', 'optimized', 'changes'],

        // regex analyze --format=json
        'analyze' => ['pattern', 'runtime', 'validation', 'redos', 'explain', 'target', 'range'],

        // regex debug --format=json
        'debug' => ['pattern', 'runtime', 'validation', 'redos', 'input', 'target', 'range'],
        'debug.input' => ['value', 'source'],

        // regex redos --format=json
        'redos' => ['pattern', 'safe_pattern', 'runtime', 'input', 'settings', 'bench', 'summary', 'target', 'range', 'safe_range'],
        'redos.input' => ['source', 'base_length', 'final_length', 'repeat', 'prefix', 'suffix', 'preview', 'value', 'note'],
        'redos.settings' => ['iterations', 'warmup'],
        'redos.bench' => ['pattern', 'safe'],
        'redos.summary' => ['result_parity', 'speedup', 'delta_ms'],

        // regex transpile --format=json, and regex:transpile in both bridges
        'transpile' => ['dialect', 'source', 'pattern', 'flags', 'literal', 'constructor', 'warnings', 'notes', 'target', 'range'],

        // regex format --format=json
        'format' => ['pattern', 'formatted', 'changed', 'refusal', 'target', 'range'],

        // regex generate --format=json
        'generate' => ['pattern', 'samples', 'encoding', 'near_miss', 'seed', 'min_length', 'max_length', 'target', 'range'],

        // regex validate --format=json
        'validate' => ['pattern', 'validation', 'target', 'range'],

        // regex explain --format=json
        'explain' => ['pattern', 'explanation', 'target', 'range'],

        // regex lint --generate-baseline
        'baseline' => ['version', 'issues'],
        'baseline.issues[]' => ['file', 'line', 'column', 'issue_id', 'message', 'severity', 'pattern', 'expression', 'pattern_hash'],

        // Symfony's regex:analyze --format=json
        'symfony_analyze' => ['sections'],
        'symfony_analyze.sections[]' => ['id', 'title', 'meta', 'summary', 'warnings', 'issues', 'suggestions', 'debug'],
        'symfony_analyze.sections[].meta[]' => ['label', 'value'],
        'symfony_analyze.sections[].summary[]' => ['severity', 'message'],
        'symfony_analyze.sections[].issues[]' => ['kind', 'severity', 'title', 'details', 'notes'],
        'symfony_analyze.sections[].issues[].details[]' => ['label', 'value', 'kind'],

        // Laravel's regex:routes --format=json
        'laravel_routes' => ['routes', 'issues', 'summary', 'conflicts'],
        'laravel_routes.routes[]' => ['name', 'uri', 'methods', 'action', 'constraints'],
        'laravel_routes.routes[].constraints[]' => ['parameter', 'pattern', 'valid', 'error'],
        'laravel_routes.issues[]' => ['route', 'parameter', 'pattern', 'error'],
        'laravel_routes.summary' => ['total_routes', 'routes_with_constraints', 'total_issues'],

        // regex compare --format=json, and regex:compare in both bridges
        'compare' => [
            'pattern1', 'pattern2', 'method', 'disjoint', 'subset', 'equivalent', 'example', 'counterexample',
            'left_only_example', 'right_only_example', 'encoding', 'notes', 'target', 'pattern1_range', 'pattern2_range', 'algorithms', 'elapsed_ms',
        ],
        'compare.algorithms' => ['minimizer', 'determinizer'],
    ];

    /**
     * The keys an object may leave out: the envelope's sibling keys, and
     * the second benchmark row and the range of the --safe pattern, which
     * only a run against --safe has.
     */
    public const OPTIONAL_KEYS = [
        'error' => ['validation'],
        'redos.bench' => ['safe'],
        'redos' => ['safe_range'],
        'symfony_analyze.sections[]' => ['debug'],
    ];

    /**
     * Where a document embeds a shared object.
     */
    public const EMBEDDED = [
        'lint.runtime' => 'runtime',
        'analyze.runtime' => 'runtime',
        'debug.runtime' => 'runtime',
        'redos.runtime' => 'runtime',
        'analyze.validation' => 'validation',
        'debug.validation' => 'validation',
        'error.validation' => 'validation',
        'validate.validation' => 'validation',
        'lint.results[].issues[].validation' => 'validation',
        'analyze.redos' => 'redos_analysis',
        'debug.redos' => 'redos_analysis',
        'lint.results[].issues[].analysis' => 'redos_analysis',
        'redos.bench.pattern' => 'benchmark',
        'redos.bench.safe' => 'benchmark',
        // The single-pattern commands name the PHP versions they judged as
        // lint names them, and give each version's verdict.
        'analyze.target' => 'lint.target',
        'debug.target' => 'lint.target',
        'explain.target' => 'lint.target',
        'format.target' => 'lint.target',
        'generate.target' => 'lint.target',
        'redos.target' => 'lint.target',
        'validate.target' => 'lint.target',
        'transpile.target' => 'lint.target',
        'analyze.range[]' => 'range_point',
        'debug.range[]' => 'range_point',
        'explain.range[]' => 'range_point',
        'format.range[]' => 'range_point',
        'generate.range[]' => 'range_point',
        'redos.range[]' => 'range_point',
        'redos.safe_range[]' => 'range_point',
        'transpile.range[]' => 'range_point',
        'validate.range[]' => 'range_point',
        // Symfony's regex:analyze writes its warnings as its summary, and
        // its debug rows as its meta rows.
        'symfony_analyze.sections[].warnings[]' => 'symfony_analyze.sections[].summary[]',
        'symfony_analyze.sections[].debug[]' => 'symfony_analyze.sections[].meta[]',
        // Laravel's regex:routes reports the route conflicts in the section
        // Symfony's regex:routes and regex:analyze write.
        'laravel_routes.conflicts' => 'symfony_analyze.sections[]',
        // compare names its target as the other single-pattern commands
        // do, and gives the verdict of each version on each pattern.
        'compare.target' => 'lint.target',
        'compare.pattern1_range[]' => 'range_point',
        'compare.pattern2_range[]' => 'range_point',
    ];

    /**
     * The counts of the pattern arguments in the stats of a lint report,
     * one per state: always there, 0 when the run anchored no argument in
     * that state.
     */
    public const ARGUMENT_COUNTS = ['arguments_constant', 'arguments_finite_set', 'arguments_quoted_shell', 'arguments_raw_shell', 'arguments_opaque'];

    /**
     * The counts of the issues in the stats of a lint report, in the order
     * the report writes them: the stats without the counts of the pattern
     * arguments, which ArgumentCarriers::countsOf() reads.
     *
     * @return array<mixed>
     */
    public static function issueCounts(mixed $stats): array
    {
        Assert::assertIsArray($stats);

        return array_diff_key($stats, array_flip(self::ARGUMENT_COUNTS));
    }

    /**
     * Walk a decoded document and check that every key of every object is
     * lower snake_case. List indices are not keys.
     */
    public static function assertSnakeCaseKeys(mixed $document, string $path = '$'): void
    {
        if (!\is_array($document)) {
            return;
        }

        $isList = array_is_list($document);
        foreach ($document as $key => $value) {
            if (!$isList) {
                Assert::assertMatchesRegularExpression(self::KEY_PATTERN, (string) $key, \sprintf('The key "%s" at %s is not snake_case.', $key, $path));
            }

            self::assertSnakeCaseKeys($value, $isList ? $path.'['.$key.']' : $path.'.'.$key);
        }
    }

    /**
     * Walk a decoded document from its address and check that every object
     * in it has exactly the keys written down for its address, and that no
     * object turns up where none is written down.
     */
    public static function assertShape(string $address, mixed $document, string $path = '$'): void
    {
        $address = self::EMBEDDED[$address] ?? $address;

        if (!\is_array($document)) {
            return;
        }

        // An empty JSON object and an empty list decode alike; neither has
        // a key to check.
        if (array_is_list($document)) {
            foreach ($document as $index => $element) {
                self::assertShape($address.'[]', $element, $path.'['.$index.']');
            }

            return;
        }

        Assert::assertArrayHasKey($address, self::OBJECTS, \sprintf('An object at %s (address "%s") that the contract does not describe.', $path, $address));

        $actual = array_map(strval(...), array_keys($document));
        $allowed = self::OBJECTS[$address];
        $required = array_values(array_diff($allowed, self::OPTIONAL_KEYS[$address] ?? []));

        sort($actual);
        sort($required);
        $missing = array_values(array_diff($required, $actual));
        $unexpected = array_values(array_diff($actual, $allowed));

        Assert::assertSame([], $missing, \sprintf('Keys missing at %s (address "%s"): %s', $path, $address, implode(', ', $missing)));
        Assert::assertSame([], $unexpected, \sprintf('Keys not in the contract at %s (address "%s"): %s', $path, $address, implode(', ', $unexpected)));

        foreach ($document as $key => $value) {
            self::assertShape($address.'.'.$key, $value, $path.'.'.$key);
        }
    }

    /**
     * A decoded value that must be an array, as one: for reading a document
     * a level deeper.
     *
     * @return array<mixed>
     */
    public static function asArray(mixed $value, string $message = ''): array
    {
        Assert::assertIsArray($value, $message);

        return $value;
    }

    /**
     * The value under a path of keys, which must be there.
     */
    public static function at(mixed $value, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            $value = self::asArray($value, 'No list or object under '.$key.'.');
            Assert::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * Check that stdout holds one JSON document and nothing else: it ends
     * with exactly one newline and decodes as a whole.
     *
     * @return array<mixed>
     */
    public static function decodeDocument(string $stdout): array
    {
        Assert::assertStringEndsWith("\n", $stdout, 'The JSON document does not end with a newline: '.$stdout);
        Assert::assertStringEndsNotWith("\n\n", $stdout, 'The JSON document ends with more than one newline: '.$stdout);

        try {
            $decoded = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            Assert::fail('stdout is not one JSON document ('.$e->getMessage().'): '.$stdout);
        }

        Assert::assertIsArray($decoded, 'stdout is not a JSON object or list: '.$stdout);

        return $decoded;
    }
}
