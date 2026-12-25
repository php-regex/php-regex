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

/**
 * The tools the server serves, each one with the definition it gives.
 *
 * @phpstan-import-type Target from RegexFactory
 */
final class ToolCatalog
{
    /**
     * @param RegexFactory                  $regexes the facades the library's tools share
     * @param array<string, ToolDefinition> $tools   by name, in the order a client lists them
     */
    private function __construct(private readonly RegexFactory $regexes, private readonly array $tools) {}

    /**
     * The library's catalog, each tool judging for the target given unless
     * a call names its own. A minor release may add tools.
     *
     * @param Target $target
     */
    public static function create(array $target = []): self
    {
        $regexes = new RegexFactory($target);
        $catalog = new self($regexes, []);
        foreach ([
            new ValidateTool($regexes),
            new ExplainTool($regexes),
            new FormatTool($regexes),
            new TranspileTool($regexes),
            new RedosTool($regexes),
            new CompareTool($regexes),
            new GenerateTool($regexes),
            new LintTool($regexes),
        ] as $tool) {
            $catalog = $catalog->with($tool->definition());
        }

        return $catalog;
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
        return new self($this->regexes, [...$this->tools, $tool->name => $tool]);
    }

    /**
     * Drops the trees and the results the calls so far left, and empties
     * the caches of the library: the next call reads its patterns again.
     *
     * @internal the server calls it after each call
     */
    public function forget(): void
    {
        $this->regexes->forget();
    }
}
