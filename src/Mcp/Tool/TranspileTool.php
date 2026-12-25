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
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\Transpiler;

/**
 * regex_transpile: the pattern in another dialect with every loss written
 * out, the document `regex transpile --json` prints. A construct the
 * dialect cannot express is a refusal with its message, never a lookalike.
 *
 * @internal
 */
final class TranspileTool extends AbstractTool
{
    public function definition(): ToolDefinition
    {
        return new ToolDefinition(
            'regex_transpile',
            'Translate a regex pattern to JavaScript, HTML, Python, Go or Rust',
            'A PCRE pattern written as in PHP source (/…/flags) rewritten for JavaScript (javascript or js), an HTML pattern attribute (html_pattern or html), Python (python or py), Go (go or golang) or Rust (rust or rs), with every note on what was rewritten and every warning on what matches differently. A construct the dialect cannot express is refused with its reason, never approximated.',
            ToolSchema::input([
                'dialect' => ['type' => 'string', 'enum' => Dialect::names(), 'description' => 'The dialect: javascript or js, html_pattern or html, python or py, go or golang, rust or rs.'],
                'python_version' => ['type' => 'string', 'description' => 'The Python release the pattern runs on, as "3.11", which carries atomic groups.'],
                'rust_regex_version' => ['type' => 'string', 'description' => 'The release of the regex crate the pattern runs on, as "1.10" or "1.13.2": 1.9 when left out, the oldest one written for.'],
            ], ['pattern', 'dialect']),
            ToolSchema::output([
                'dialect' => ['type' => 'string'],
                'source' => ['type' => 'string'],
                'pattern' => ['type' => 'string'],
                'flags' => ['type' => 'string'],
                'literal' => ['type' => 'string'],
                'constructor' => ['type' => 'string'],
                'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], ['dialect', 'source', 'pattern', 'flags', 'literal', 'constructor', 'warnings', 'notes']),
            $this,
        );
    }

    public function execute(array $arguments): ToolResult
    {
        $pattern = self::pattern($arguments);
        if ($pattern instanceof ToolResult) {
            return $pattern;
        }
        $dialect = $arguments['dialect'] ?? null;
        if (!\is_string($dialect) || !\in_array($dialect, Dialect::names(), true)) {
            return ToolResult::failure(\sprintf('The "dialect" argument is required: one of %s.', implode(', ', Dialect::names())), 'usage');
        }
        $pythonVersion = $arguments['python_version'] ?? null;
        if (null !== $pythonVersion && !\is_string($pythonVersion)) {
            return ToolResult::failure('The "python_version" argument must be a Python release, as "3.11".', 'usage');
        }

        $rustRegexVersion = $arguments['rust_regex_version'] ?? null;
        if (null !== $rustRegexVersion && !\is_string($rustRegexVersion)) {
            return ToolResult::failure('The "rust_regex_version" argument must be a release of the regex crate, as "1.10".', 'usage');
        }

        try {
            $options = new TranspileOptions(pythonVersion: $pythonVersion, rustRegexVersion: $rustRegexVersion);
        } catch (InvalidRegexOptionException $e) {
            return ToolResult::failure(strtr($e->getMessage(), ['"pythonVersion"' => '"python_version"', '"rustRegexVersion"' => '"rust_regex_version"']), 'usage');
        }
        $judged = $this->regex($arguments);
        if ($judged instanceof ToolResult) {
            return $judged;
        }
        [$regex, $phpTarget] = $judged;
        $refusal = self::refusal($regex, $pattern);
        if (null !== $refusal) {
            return $refusal;
        }

        try {
            $result = (new Transpiler($regex->parser()))->transpile($pattern, $dialect, $options);
        } catch (LexerException|ParserException|TranspileException $e) {
            return ToolResult::failure($e->getMessage(), 'pattern');
        }

        $lines = [$result->literal];
        foreach ($result->warnings as $warning) {
            $lines[] = 'Warning: '.$warning;
        }
        foreach ($result->notes as $note) {
            $lines[] = 'Note: '.$note;
        }

        [$text, $range] = self::overRange(implode("\n", $lines), $regex, $phpTarget, $pattern);

        return ToolResult::document($text, [...$result->jsonSerialize(), ...$range]);
    }
}
