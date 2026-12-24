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
use PHPRegex\Mcp\ToolResult;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Printer\DisplayEscaper;

/**
 * regex_generate: strings the pattern matches, or strings it refuses one
 * edit away from a match, the document `regex generate --json` prints.
 *
 * @internal
 */
final class GenerateTool extends AbstractTool
{
    public const MAX_COUNT = 50;

    /**
     * The most characters a string holds: a client reads them all.
     */
    private const MAX_LENGTH = 1000;

    /**
     * The longest pattern drawn from, in bytes: the time grows with the
     * square of its length, and MAX_COUNT strings of one of 14,000 bytes
     * take more than a minute.
     */
    private const MAX_BYTES = 5000;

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
        // One string that is not UTF-8 puts them all in hexadecimal, as the
        // command writes them: JSON holds no other byte.
        $utf8 = [] === array_filter($samples, static fn (string $sample): bool => !mb_check_encoding($sample, 'UTF-8'));

        return ToolResult::document($text, [
            'pattern' => $pattern,
            'samples' => $utf8 ? $samples : array_map(bin2hex(...), $samples),
            'encoding' => $utf8 ? 'utf-8' : 'hex',
            'near_miss' => $nearMiss,
            'seed' => $seed,
            'min_length' => 0,
            'max_length' => self::MAX_LENGTH,
            ...$judgement,
        ]);
    }
}
