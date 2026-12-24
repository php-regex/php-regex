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
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosSeverity;

/**
 * regex_redos: the ReDoS verdict on a pattern, the `redos` member of the
 * document `regex analyze --json` prints: severity, complexity, the
 * witness that pumps, the hotspots, and in confirmed mode the engine's own
 * replay of the witness under the library's caps.
 *
 * @internal
 */
final class RedosTool extends AbstractTool
{
    public function definition(): ToolDefinition
    {
        return new ToolDefinition(
            'regex_redos',
            'Judge a regex pattern for ReDoS',
            'The ReDoS verdict on a PCRE pattern written as in PHP source (/…/flags): severity, complexity, the witness input that pumps the backtracking, the hotspots in the pattern and the recommendations. In confirmed mode the pattern is run on this machine against crafted inputs, under the library\'s own caps, to prove the verdict.',
            ToolSchema::input([
                'mode' => ['type' => 'string', 'enum' => ['theoretical', 'confirmed'], 'description' => 'theoretical (default) reads the pattern; confirmed also replays the witness through the engine on this machine, bounded by the library\'s caps.'],
                'threshold' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical'], 'description' => 'The lowest severity confirmed mode replays.'],
            ]),
            ToolSchema::output(['pattern' => ['type' => 'string'], 'redos' => ['type' => 'object']], ['pattern', 'redos']),
            $this,
        );
    }

    public function execute(array $arguments): ToolResult
    {
        $pattern = self::pattern($arguments);
        if ($pattern instanceof ToolResult) {
            return $pattern;
        }
        $mode = $arguments['mode'] ?? RedosMode::Theoretical->value;
        if (!\is_string($mode) || !\in_array($mode, [RedosMode::Theoretical->value, RedosMode::Confirmed->value], true)) {
            return ToolResult::failure('The "mode" argument must be theoretical or confirmed.', 'usage');
        }
        $threshold = null;
        if (null !== ($arguments['threshold'] ?? null)) {
            if (!\is_string($arguments['threshold'])) {
                return ToolResult::failure('The "threshold" argument must be low, medium, high or critical.', 'usage');
            }

            try {
                $threshold = RedosSeverity::fromConfig($arguments['threshold']);
            } catch (InvalidRegexOptionException $e) {
                return ToolResult::failure('Invalid value for "threshold": '.$e->getMessage(), 'usage');
            }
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

        $analysis = $regex->redos($pattern, new RedosOptions(RedosMode::from($mode), $threshold ?? RedosSeverity::High));

        [$text, $range] = self::overRange(implode("\n", [$analysis->headline(), ...$analysis->recommendations]), $regex, $target, $pattern);

        return ToolResult::document($text, ['pattern' => $pattern, 'redos' => $analysis, ...$range]);
    }
}
