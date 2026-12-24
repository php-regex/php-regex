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

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Mcp\ToolDefinition;
use PHPRegex\Mcp\ToolResult;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Printer\DisplayEscaper;

/**
 * regex_generate: strings the pattern matches, or strings it refuses one
 * edit away from a match, the document `regex generate --json` prints.
 *
 * @internal
 */
final class GenerateTool extends AbstractTool
{
    private const MAX_COUNT = 50;

    /**
     * The most characters a string holds: a client reads the strings.
     */
    private const MAX_LENGTH = 1000;

    /**
     * The longest pattern drawn from, in bytes. MAX_COUNT near misses of
     * "a?" repeated between ^ and $ take a minute at this length and more
     * than two at twice that, and a client stops waiting after one.
     */
    private const MAX_BYTES = 500;

    public function definition(): ToolDefinition
    {
        return new ToolDefinition(
            'regex_generate',
            'Draw example subjects for a regex pattern',
            'Strings a PCRE pattern written as in PHP source (/…/flags) matches, or its near misses: strings it refuses, one edit away from a match, the negative cases of a test. No two are alike, and each one is checked by the PCRE2 that runs the server. A pattern no string is found for is refused with the reason.',
            ToolSchema::input([
                'near_miss' => ['type' => 'boolean', 'description' => 'Draw strings the pattern refuses, one edit away from a match. Default false.'],
                'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_COUNT, 'description' => 'How many different strings to draw. Default 1. When fewer are found the call is refused, and the reason says how many were found: the pattern may match others.'],
                'seed' => ['type' => 'integer', 'description' => 'Draw the same strings on every call. Default: other ones each time.'],
            ]),
            ToolSchema::output([
                'pattern' => ['type' => 'string'],
                'samples' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The strings, written as "encoding" says.'],
                'encoding' => ['type' => 'string', 'description' => '"utf-8" when every string is UTF-8; "hex", two digits a byte, when one is not.'],
                'near_miss' => ['type' => 'boolean'],
                'seed' => ['type' => ['integer', 'null']],
                'min_length' => ['type' => 'integer'],
                'max_length' => ['type' => 'integer'],
            ], ['pattern', 'samples', 'encoding', 'near_miss', 'seed', 'min_length', 'max_length']),
            $this,
        );
    }

    public function execute(array $arguments): ToolResult
    {
        $pattern = self::pattern($arguments);
        if ($pattern instanceof ToolResult) {
            return $pattern;
        }
        if (\strlen($pattern) > self::MAX_BYTES) {
            return ToolResult::failure(\sprintf('The pattern is %d bytes long, more than the %d this tool draws from: "regex generate" has no such limit.', \strlen($pattern), self::MAX_BYTES), 'pattern');
        }
        $nearMiss = $arguments['near_miss'] ?? false;
        if (!\is_bool($nearMiss)) {
            return ToolResult::failure('The "near_miss" argument must be true or false.', 'usage');
        }
        $count = $arguments['count'] ?? 1;
        if (!\is_int($count) || $count < 1 || $count > self::MAX_COUNT) {
            return ToolResult::failure(\sprintf('The "count" argument must be an integer from 1 to %d.', self::MAX_COUNT), 'usage');
        }
        $seed = $arguments['seed'] ?? null;
        if (null !== $seed && !\is_int($seed)) {
            return ToolResult::failure('The "seed" argument must be an integer.', 'usage');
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

        $generator = new SampleGenerator($regex->parser(), seed: $seed);

        try {
            $samples = $nearMiss
                ? $generator->generateNearMisses($pattern, $count, 0, self::MAX_LENGTH)
                : $generator->generateDistinct($pattern, $count, 0, self::MAX_LENGTH);
        } catch (LexerException|LimitException|ParserException|SampleGenerationException $e) {
            return ToolResult::failure($e->getMessage(), 'pattern');
        }

        $heading = $nearMiss
            ? (1 === $count ? 'A near miss, which the pattern refuses:' : $count.' near misses, which the pattern refuses:')
            : (1 === $count ? 'A match:' : $count.' matches:');
        $quoted = array_map(static fn (string $sample): string => DisplayEscaper::quote($sample), $samples);
        [$text, $judgement] = self::overRange(self::lines($heading, ...$quoted), $regex, $target, $pattern);
        [$samples, $encoding] = JsonDocument::exactStrings($samples);

        return ToolResult::document($text, [
            'pattern' => $pattern,
            'samples' => $samples,
            'encoding' => $encoding,
            'near_miss' => $nearMiss,
            'seed' => $seed,
            'min_length' => 0,
            'max_length' => self::MAX_LENGTH,
            ...$judgement,
        ]);
    }
}
