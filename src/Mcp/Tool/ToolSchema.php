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

/**
 * What the schemas of the tools share: the target arguments, the end of
 * every answer and the error envelope. They are written by hand, never
 * derived from a signature: a docblock that moves never changes what a
 * client was promised.
 *
 * @internal
 */
final class ToolSchema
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
     * first: whether it accepts the pattern, its error and hint when it does
     * not, and whether it reads the pattern into another tree than the floor.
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
                'hint' => ['type' => ['string', 'null']],
                'parses_differently' => ['type' => 'boolean'],
            ],
            'required' => ['php', 'pcre', 'is_valid', 'error', 'error_code', 'hint', 'parses_differently'],
            'additionalProperties' => false,
        ],
        'minItems' => 1,
    ];

    /**
     * The arguments every tool takes, plus the tool's own.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param list<string>                        $required
     * @param array<string, string>               $patterns   what names each pattern of the call, by argument
     *
     * @return array<string, mixed>
     */
    public static function input(array $properties = [], array $required = ['pattern'], array $patterns = ['pattern' => 'The pattern']): array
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
    public static function output(array $properties, array $required, array $ranges = ['range']): array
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
    public static function validation(): array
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
