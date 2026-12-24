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

namespace PHPRegex\Mcp;

use PHPRegex\Mcp\Exception\UnknownToolException;
use PHPRegex\Mcp\Tool\CompareTool;
use PHPRegex\Mcp\Tool\ExplainTool;
use PHPRegex\Mcp\Tool\FormatTool;
use PHPRegex\Mcp\Tool\GenerateTool;
use PHPRegex\Mcp\Tool\LintTool;
use PHPRegex\Mcp\Tool\RedosTool;
use PHPRegex\Mcp\Tool\TranspileTool;
use PHPRegex\Mcp\Tool\ValidateTool;
use PHPRegex\Toolkit\Report\Comparison;
use PHPRegex\Transpiler\Dialect;

/**
 * The tools the server serves, with the schemas a client reads. The
 * schemas are written here by hand, never derived from a signature: a
 * docblock that moves never changes what a client was promised.
 *
 * @phpstan-import-type Target from RegexFactory
 */
final class ToolCatalog
{
    /**
     * The target judged, as the CLI's documents name it: the floor's PHP,
     * PCRE2 and locale, where they came from, and every version judged, the
     * floor first.
     */
    private const TARGET = [
        'type' => 'object',
        'properties' => [
            'php' => ['type' => 'string'],
            'pcre' => ['type' => 'string'],
            'locale' => ['type' => 'string'],
            'php_source' => ['type' => 'string'],
            'pcre_source' => ['type' => ['string', 'null']],
            'locale_source' => ['type' => ['string', 'null']],
            'range' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => ['php' => ['type' => 'string'], 'pcre' => ['type' => 'string']],
                    'required' => ['php', 'pcre'],
                    'additionalProperties' => false,
                ],
                'minItems' => 1,
            ],
        ],
        'required' => ['php', 'pcre', 'locale', 'php_source', 'pcre_source', 'locale_source', 'range'],
        'additionalProperties' => false,
    ];

    /**
     * The verdict of each version of the range on the pattern, the floor
     * first: whether it accepts the pattern, its error when it does not, and
     * whether it reads the pattern into another tree than the floor.
     */
    private const RANGE = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'properties' => [
                'php' => ['type' => 'string'],
                'pcre' => ['type' => 'string'],
                'is_valid' => ['type' => 'boolean'],
                'error' => ['type' => ['string', 'null']],
                'error_code' => ['type' => ['string', 'null']],
                'parses_differently' => ['type' => 'boolean'],
            ],
            'required' => ['php', 'pcre', 'is_valid', 'error', 'error_code', 'parses_differently'],
            'additionalProperties' => false,
        ],
        'minItems' => 1,
    ];

    /**
     * @param array<string, ToolDefinition> $tools by name, in the order a client lists them
     */
    private function __construct(private readonly array $tools) {}

    /**
     * The library's catalog, each tool judging for the target given unless
     * a call names its own. A minor release may add tools.
     *
     * @param Target $target
     */
    public static function create(array $target = []): self
    {
        $regexes = new RegexFactory($target);
        $catalog = new self([]);

        return $catalog
            ->with(new ToolDefinition(
                'regex_validate',
                'Validate a regex pattern',
                'Whether the target PHP compiles a PCRE pattern written as in PHP source (/…/flags, delimiters included): the verdict, the error with its byte offset, and a hint. An invalid pattern is the answer, not a failure.',
                self::input(),
                self::output(['pattern' => ['type' => 'string'], 'validation' => self::validation()], ['pattern', 'validation']),
                new ValidateTool($regexes),
            ))
            ->with(new ToolDefinition(
                'regex_explain',
                'Explain a regex pattern',
                'A PCRE pattern written as in PHP source (/…/flags) explained in plain language, construct by construct, as the target PHP reads it. A pattern the target refuses is reported with its validation instead.',
                self::input(),
                self::output(['pattern' => ['type' => 'string'], 'explanation' => ['type' => 'string']], ['pattern', 'explanation']),
                new ExplainTool($regexes),
            ))
            ->with(new ToolDefinition(
                'regex_format',
                'Lay a regex pattern out, or compact it',
                'A PCRE pattern written as in PHP source (/…/flags) laid out over lines under the x flag at the width given, or compacted to one line; the result matches exactly what the pattern given matches. A pattern that cannot be laid out safely is given back as written, with the reason.',
                self::input([
                    'width' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The width a line aims at, indent included. Default 80.'],
                    'compact' => ['type' => 'boolean', 'description' => 'Write the pattern on one line, without x, layout or comments. Default false.'],
                ]),
                self::output([
                    'pattern' => ['type' => 'string'],
                    'formatted' => ['type' => 'string'],
                    'changed' => ['type' => 'boolean'],
                    'refusal' => ['type' => ['string', 'null']],
                ], ['pattern', 'formatted', 'changed', 'refusal']),
                new FormatTool($regexes),
            ))
            ->with(new ToolDefinition(
                'regex_transpile',
                'Translate a regex pattern to JavaScript, HTML, Python, Go or Rust',
                'A PCRE pattern written as in PHP source (/…/flags) rewritten for JavaScript (javascript or js), an HTML pattern attribute (html_pattern or html), Python (python or py), Go (go or golang) or Rust (rust or rs), with every note on what was rewritten and every warning on what matches differently. A construct the dialect cannot express is refused with its reason, never approximated.',
                self::input([
                    'dialect' => ['type' => 'string', 'enum' => Dialect::names(), 'description' => 'The dialect: javascript or js, html_pattern or html, python or py, go or golang, rust or rs.'],
                    'python_version' => ['type' => 'string', 'description' => 'The Python release the pattern runs on, as "3.11", which carries atomic groups.'],
                    'rust_regex_version' => ['type' => 'string', 'description' => 'The release of the regex crate the pattern runs on, as "1.10" or "1.13.2": 1.9 when left out, the oldest one written for.'],
                ], ['pattern', 'dialect']),
                self::output([
                    'dialect' => ['type' => 'string'],
                    'source' => ['type' => 'string'],
                    'pattern' => ['type' => 'string'],
                    'flags' => ['type' => 'string'],
                    'literal' => ['type' => 'string'],
                    'constructor' => ['type' => 'string'],
                    'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ], ['dialect', 'source', 'pattern', 'flags', 'literal', 'constructor', 'warnings', 'notes']),
                new TranspileTool($regexes),
            ))
            ->with(new ToolDefinition(
                'regex_redos',
                'Judge a regex pattern for ReDoS',
                'The ReDoS verdict on a PCRE pattern written as in PHP source (/…/flags): severity, complexity, the witness input that pumps the backtracking, the hotspots in the pattern and the recommendations. In confirmed mode the pattern is run on this machine against crafted inputs, under the library\'s own caps, to prove the verdict.',
                self::input([
                    'mode' => ['type' => 'string', 'enum' => ['theoretical', 'confirmed'], 'description' => 'theoretical (default) reads the pattern; confirmed also replays the witness through the engine on this machine, bounded by the library\'s caps.'],
                    'threshold' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical'], 'description' => 'The lowest severity confirmed mode replays.'],
                ]),
                self::output(['pattern' => ['type' => 'string'], 'redos' => ['type' => 'object']], ['pattern', 'redos']),
                new RedosTool($regexes),
            ))
            ->with(new ToolDefinition(
                'regex_compare',
                'Compare two regex patterns',
                'Whether two PCRE patterns written as in PHP source (/…/flags) share a subject, whether the second matches every subject the first does, or whether both match the same subjects. The answer holds for every subject, not for a sample of them, and comes with a subject both match, or one that only one of them does. Each pattern has to match the whole subject, as if written between \A and \z: /a/ and /^a$/ match the same ones. A pattern the comparison cannot read is refused with its reason, never approximated.',
                self::input([
                    'method' => ['type' => 'string', 'enum' => Comparison::METHODS, 'description' => 'intersection (default): do they share a subject? subset: does pattern2 match every subject pattern1 does? equivalence: do they match the same subjects?'],
                ], ['pattern1', 'pattern2'], ['pattern1' => 'The first pattern', 'pattern2' => 'The second pattern']),
                self::output([
                    'pattern1' => ['type' => 'string'],
                    'pattern2' => ['type' => 'string'],
                    'method' => ['type' => 'string'],
                    'disjoint' => ['type' => ['boolean', 'null']],
                    'subset' => ['type' => ['boolean', 'null']],
                    'equivalent' => ['type' => ['boolean', 'null']],
                    'example' => ['type' => ['string', 'null']],
                    'counterexample' => ['type' => ['string', 'null']],
                    'left_only_example' => ['type' => ['string', 'null']],
                    'right_only_example' => ['type' => ['string', 'null']],
                    'encoding' => ['type' => 'string', 'description' => 'How the examples are written: "utf-8" when every one is UTF-8; "hex", two digits a byte, when one is not.'],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the verdict leaves unsaid: that a check passes only because a pattern matches no whole subject.'],
                    'algorithms' => ['type' => 'object'],
                    'elapsed_ms' => ['type' => 'number'],
                ], ['pattern1', 'pattern2', 'method', 'disjoint', 'subset', 'equivalent', 'example', 'counterexample', 'left_only_example', 'right_only_example', 'encoding', 'notes', 'algorithms', 'elapsed_ms'], ['pattern1_range', 'pattern2_range']),
                new CompareTool($regexes),
            ))
            ->with(new ToolDefinition(
                'regex_generate',
                'Draw example subjects for a regex pattern',
                'Strings a PCRE pattern written as in PHP source (/…/flags) matches, or its near misses: strings it refuses, one edit away from a match, the negative cases of a test. No two are alike, and each one is checked by the PCRE2 that runs the server. A pattern no string is found for is refused with the reason.',
                self::input([
                    'near_miss' => ['type' => 'boolean', 'description' => 'Draw strings the pattern refuses, one edit away from a match. Default false.'],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => GenerateTool::MAX_COUNT, 'description' => 'How many different strings to draw. Default 1. A pattern with fewer is refused, and the reason names how many it has.'],
                    'seed' => ['type' => 'integer', 'description' => 'Draw the same strings on every call. Default: other ones each time.'],
                ]),
                self::output([
                    'pattern' => ['type' => 'string'],
                    'samples' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The strings, written as "encoding" says.'],
                    'encoding' => ['type' => 'string', 'description' => '"utf-8" when every string is UTF-8; "hex", two digits a byte, when one is not.'],
                    'near_miss' => ['type' => 'boolean'],
                    'seed' => ['type' => ['integer', 'null']],
                    'min_length' => ['type' => 'integer'],
                    'max_length' => ['type' => 'integer'],
                ], ['pattern', 'samples', 'encoding', 'near_miss', 'seed', 'min_length', 'max_length']),
                new GenerateTool($regexes),
            ))
            ->with(new ToolDefinition(
                'regex_lint',
                'Lint a regex pattern',
                'What the lint rules find in a PCRE pattern written as in PHP source (/…/flags) that compiles: likely mistakes, parts that do nothing, meanings a later PHP version changes, and shorter forms that match the same. Each finding comes with its severity, its place in the pattern, a suggestion and the page of its rule. A pattern the target refuses is reported with its validation instead.',
                self::input(),
                self::output([
                    'pattern' => ['type' => 'string'],
                    'issues' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'severity' => ['type' => 'string', 'enum' => ['error', 'warning', 'info']],
                                'offset' => ['type' => ['integer', 'null'], 'description' => 'Where the finding starts in the body of the pattern, in bytes.'],
                                'end' => ['type' => ['integer', 'null'], 'description' => 'Where it ends, exclusive.'],
                                'issue_id' => ['type' => 'string'],
                                'docs_url' => ['type' => ['string', 'null']],
                                'message' => ['type' => 'string'],
                                'hint' => ['type' => ['string', 'null']],
                                'tip' => ['type' => ['string', 'null']],
                                'target' => ['type' => ['object', 'null'], 'description' => 'The later version of the range that reports the finding; null for the lowest one.'],
                            ],
                            'required' => ['severity', 'offset', 'end', 'issue_id', 'docs_url', 'message', 'hint', 'tip', 'target'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'optimizations' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['optimization' => ['type' => 'object'], 'savings' => ['type' => 'integer', 'description' => 'How many bytes shorter the rewrite is.']],
                            'required' => ['optimization', 'savings'],
                            'additionalProperties' => false,
                        ],
                    ],
                ], ['pattern', 'issues', 'optimizations']),
                new LintTool($regexes),
            ));
    }

    /**
     * @return list<ToolDefinition>
     */
    public function tools(): array
    {
        return array_values($this->tools);
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /**
     * @throws UnknownToolException
     */
    public function get(string $name): ToolDefinition
    {
        return $this->tools[$name] ?? throw UnknownToolException::named($name);
    }

    /**
     * This catalog with one more tool, or one replaced by name.
     *
     * @internal every tool of the catalog is announced read-only and idempotent: the library's own only
     */
    public function with(ToolDefinition $tool): self
    {
        return new self([...$this->tools, $tool->name => $tool]);
    }

    /**
     * The arguments every tool takes, plus the tool's own.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param list<string>                        $required
     * @param array<string, string>               $patterns   what names each pattern of the call, by argument
     *
     * @return array<string, mixed>
     */
    private static function input(array $properties = [], array $required = ['pattern'], array $patterns = ['pattern' => 'The pattern']): array
    {
        return [
            'type' => 'object',
            'properties' => [
                ...array_map(static fn (string $pattern): array => ['type' => 'string', 'description' => $pattern.' as written in PHP source, delimiters and flags included, as /^\d+$/i. The delimiters are required.'], $patterns),
                ...$properties,
                'php_version' => ['type' => 'string', 'description' => 'The PHP release to judge for, as "8.2", or a Composer constraint, as ">=8.1" or "^8.1 <8.7": the pattern is judged at every version of the range a rule of the library changes at, and the answer is computed for the lowest. Default: the server\'s target, else the running PHP.'],
                'pcre_version' => ['type' => 'string', 'description' => 'The PCRE2 release to judge for, as "10.44". Default: the one the PHP release bundles.'],
            ],
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * The structured answer: the success document, which ends with the
     * target judged and the verdict of each version of its range, or the
     * CLI's error envelope, which carries the pattern's validation when the
     * pattern is what failed. Both are objects, and the root says so: the
     * protocol types an output schema as an object schema, and a client
     * that checks it refuses the tool list otherwise.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param list<string>                        $required
     * @param list<string>                        $ranges     the key of the verdicts on each pattern of the call
     *
     * @return array<string, mixed>
     */
    private static function output(array $properties, array $required, array $ranges = ['range']): array
    {
        $properties = [...$properties, 'target' => self::TARGET, ...array_fill_keys($ranges, self::RANGE)];
        $required = [...$required, 'target', ...$ranges];

        return [
            'type' => 'object',
            'oneOf' => [
                ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
                [
                    'type' => 'object',
                    'properties' => [
                        'error' => ['type' => 'string'],
                        'stage' => ['type' => 'string'],
                        'validation' => self::validation(),
                    ],
                    'required' => ['error', 'stage'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * The shared validation object of the CLI's documents.
     *
     * @return array<string, mixed>
     */
    private static function validation(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'is_valid' => ['type' => 'boolean'],
                'error' => ['type' => ['string', 'null']],
                'complexity_score' => ['type' => 'integer'],
                'category' => ['type' => ['string', 'null']],
                'offset' => ['type' => ['integer', 'null']],
                'caret_snippet' => ['type' => ['string', 'null']],
                'hint' => ['type' => ['string', 'null']],
                'error_code' => ['type' => ['string', 'null']],
            ],
            'required' => ['is_valid', 'error', 'complexity_score', 'category', 'offset', 'caret_snippet', 'hint', 'error_code'],
            'additionalProperties' => false,
        ];
    }
}
