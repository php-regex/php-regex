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

use PHPRegex\Mcp\ToolDefinition;
use PHPRegex\Mcp\ToolResult;
use PHPRegex\Parser\Exception\FormattingException;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;

/**
 * regex_format: the pattern laid out over lines under x, or compacted to
 * one line, the document `regex format --json` prints.
 *
 * @internal
 */
final class FormatTool extends AbstractTool
{
    public function definition(): ToolDefinition
    {
        return new ToolDefinition(
            'regex_format',
            'Lay a regex pattern out, or compact it',
            'A PCRE pattern written as in PHP source (/…/flags) laid out over lines under the x flag at the width given, or compacted to one line; the result matches exactly what the pattern given matches. A pattern that cannot be laid out safely is given back as written, with the reason.',
            ToolSchema::input([
                'width' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The width a line aims at, indent included. Default 80.'],
                'compact' => ['type' => 'boolean', 'description' => 'Write the pattern on one line, without x, layout or comments. Default false.'],
            ]),
            ToolSchema::output([
                'pattern' => ['type' => 'string'],
                'formatted' => ['type' => 'string'],
                'changed' => ['type' => 'boolean'],
                'refusal' => ['type' => ['string', 'null']],
            ], ['pattern', 'formatted', 'changed', 'refusal']),
            $this,
        );
    }

    public function execute(array $arguments): ToolResult
    {
        $pattern = self::pattern($arguments);
        if ($pattern instanceof ToolResult) {
            return $pattern;
        }
        $width = $arguments['width'] ?? 80;
        $width = \is_float($width) ? self::integer($width) : $width;
        if (!\is_int($width) || $width < 1) {
            return ToolResult::failure('The "width" argument must be a positive integer.', 'usage');
        }
        $compact = $arguments['compact'] ?? false;
        if (!\is_bool($compact)) {
            return ToolResult::failure('The "compact" argument must be true or false.', 'usage');
        }
        $judged = $this->regex($arguments);
        if ($judged instanceof ToolResult) {
            return $judged;
        }
        [$regex, $target] = $judged;

        try {
            $result = $compact ? $regex->compact($pattern) : $regex->format($pattern, $width);
        } catch (LexerException|LimitException|ParserException $e) {
            return ToolResult::failure($e->getMessage(), 'pattern');
        } catch (FormattingException $e) {
            // Not reached by a test: the formatter's self-check refused its own
            // output, a bug no pattern the formatter handles correctly reaches.
            return ToolResult::failure(\sprintf('The formatter could not keep the meaning of this pattern (%s). This is a bug; please report it with the pattern: %s', $e->errorCode->value, $pattern), 'internal');
        }

        $text = $result->pattern;
        if (null !== $result->refusal) {
            $text .= "\nNote: ".$result->refusal->note();
        }

        [$text, $range] = self::overRange($text, $regex, $target, $pattern);

        return ToolResult::document($text, [
            'pattern' => $pattern,
            'formatted' => $result->pattern,
            'changed' => $result->isChanged(),
            'refusal' => $result->refusal?->value,
            ...$range,
        ]);
    }
}
