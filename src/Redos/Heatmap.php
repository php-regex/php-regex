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

namespace PHPRegex\Redos;

/**
 * Renders a terminal heatmap for ReDoS hotspots based on byte offsets.
 *
 * @internal the CLI draws it
 */
final class Heatmap
{
    private const RESET = "\033[0m";
    private const GREEN = "\033[32m";
    private const YELLOW = "\033[33m";
    private const RED = "\033[31m";
    private const BRIGHT_RED = "\033[1;31m";
    private const GRAY = "\033[90m";

    /**
     * @param array<Hotspot>                  $hotspots
     * @param (\Closure(string): string)|null $spell    how a piece of the body is shown, a run of one
     *                                                  colour at a time: as written when null
     */
    public function highlight(string $body, array $hotspots, bool $ansi = true, ?\Closure $spell = null): string
    {
        $spell ??= static fn (string $text): string => $text;
        if (!$ansi) {
            return $spell($body);
        }

        if ([] === $hotspots) {
            return '' === $body ? $body : self::GREEN.$spell($body).self::RESET;
        }

        $length = \strlen($body);
        if (0 === $length) {
            return $body;
        }

        $levels = array_fill(0, $length, RedosSeverity::Safe);
        foreach ($hotspots as $hotspot) {
            $start = max(0, min($length, $hotspot->start));
            $end = max($start, min($length, $hotspot->end));
            if ($start >= $end) {
                continue;
            }

            $rank = $hotspot->severity->rank();
            for ($i = $start; $i < $end; $i++) {
                if ($rank > $levels[$i]->rank()) {
                    $levels[$i] = $hotspot->severity;
                }
            }
        }

        $output = '';
        $currentLevel = null;
        $run = '';
        for ($i = 0; $i < $length; $i++) {
            $level = $this->levelFor($levels[$i]);
            if (null === $currentLevel || $level !== $currentLevel) {
                if (null !== $currentLevel) {
                    $output .= $spell($run).self::RESET;
                }
                $output .= $this->colorForLevel($level);
                $currentLevel = $level;
                $run = '';
            }

            $run .= $body[$i];
        }
        $output .= $spell($run);

        return $output.self::RESET;
    }

    /**
     * The colour level of a severity: green for safe and low, yellow,
     * red and bright red up to critical, gray for a verdict the analysis
     * could not reach. Which hotspot wins a span follows the severity's
     * rank, not this level.
     */
    private function levelFor(RedosSeverity $severity): int
    {
        return match ($severity) {
            RedosSeverity::Safe => 0,
            RedosSeverity::Low => 1,
            RedosSeverity::Medium => 2,
            RedosSeverity::High => 3,
            RedosSeverity::Critical => 4,
            RedosSeverity::Unknown => 5,
        };
    }

    private function colorForLevel(int $level): string
    {
        return match ($level) {
            0, 1 => self::GREEN,
            2 => self::YELLOW,
            3 => self::RED,
            4 => self::BRIGHT_RED,
            default => self::GRAY,
        };
    }
}
