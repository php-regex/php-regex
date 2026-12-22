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

use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Generates a heuristic input string to demonstrate potential backtracking.
 *
 * @internal
 */
final class InputGenerator
{
    public function generate(NodeInterface $node, string $flags = '', ?RedosSeverity $severity = null): string
    {
        $analyzer = new CharSetAnalyzer($flags);
        $set = $analyzer->firstChars($node);
        $repeat = $this->repeatForSeverity($severity);

        $baseChar = $this->pick($set, 'a');
        $suffixChar = $this->pick($set->complement(), '!');

        return str_repeat($baseChar, $repeat).$suffixChar;
    }

    private function repeatForSeverity(?RedosSeverity $severity): int
    {
        return match ($severity) {
            RedosSeverity::Critical => 50,
            RedosSeverity::High => 40,
            RedosSeverity::Medium => 30,
            RedosSeverity::Low => 20,
            RedosSeverity::Safe => 10,
            default => 25,
        };
    }

    /**
     * A printable ASCII byte of the set: its lowest byte when printable,
     * else the preferred byte when the set holds it, else its lowest
     * printable byte; when it holds none, its lowest byte if that is an
     * ASCII control, else the preferred byte. "\s" starts at the tab and
     * "\W" at NUL: both give the space; "\R" gives the newline. A byte
     * above ASCII alone may be no character under u.
     */
    private function pick(ByteCharSet $set, string $preferred): string
    {
        if ($set->isUnknown()) {
            return $preferred;
        }

        $printable = null;
        $holdsPreferred = false;
        $control = null;
        foreach ($set->ranges() as $index => [$low, $high]) {
            $control ??= $low < 32 ? \chr($low) : null;
            if (0 === $index && $low >= 32 && $low <= 126) {
                return \chr($low);
            }

            $holdsPreferred = $holdsPreferred || (\ord($preferred) >= $low && \ord($preferred) <= $high);
            $code = max($low, 32);
            if (null === $printable && $code <= min($high, 126)) {
                $printable = \chr($code);
            }
        }

        return $holdsPreferred ? $preferred : ($printable ?? $control ?? $preferred);
    }
}
