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

namespace PHPRegex\Linter\Extraction;

use PHPRegex\Linter\Config\TargetConstraint;

/**
 * What the "@regex-target" markers of a file keep on each of its lines, read
 * once from the markers: a file may mark every line it has, and each line is
 * asked for.
 *
 * @internal
 */
final class ConstraintsByLine
{
    /**
     * @param list<int>                   $lines       the lines from which something else is kept, in order
     * @param list<TargetConstraint|null> $constraints what is kept from each of them to the next, null for no constraint
     */
    private function __construct(private readonly array $lines, private readonly array $constraints) {}

    /**
     * Every marker that covers a line counts there; one that names no
     * constraint covers none.
     *
     * @param list<TargetMarker> $markers
     */
    public static function of(array $markers): self
    {
        // The markers of one statement keep what they keep together.
        $covered = [];
        foreach ($markers as $marker) {
            if (null !== $marker->constraint) {
                $covered[$marker->fromLine][$marker->toLine] = self::both($covered[$marker->fromLine][$marker->toLine] ?? null, $marker->constraint);
            }
        }

        $lines = array_keys($covered);
        foreach ($covered as $statements) {
            foreach (array_keys($statements) as $last) {
                $lines[] = $last + 1;
            }
        }
        $lines = array_values(array_unique($lines));
        sort($lines);

        // The statements open on the line, the one that ends last first, each
        // with what it keeps, then what it and those under it do: one stands
        // in another, or shares a line with it.
        $open = [];
        $constraints = [];
        foreach ($lines as $line) {
            while ([] !== $open && $open[\count($open) - 1][0] < $line) {
                array_pop($open);
            }

            $started = $covered[$line] ?? [];
            krsort($started);
            $latest = array_key_first($started);
            while (null !== $latest && [] !== $open && $open[\count($open) - 1][0] < $latest) {
                [$last, $constraint] = array_pop($open);
                $started[$last] = self::both($started[$last] ?? null, $constraint);
            }
            krsort($started);

            $kept = [] === $open ? null : $open[\count($open) - 1][2];
            foreach ($started as $last => $constraint) {
                $kept = self::both($kept, $constraint);
                $open[] = [$last, $constraint, $kept];
            }
            $constraints[] = $kept;
        }

        return new self($lines, $constraints);
    }

    /**
     * What the markers that cover a line keep together, null when none does.
     */
    public function at(int $line): ?TargetConstraint
    {
        [$low, $high] = [0, \count($this->lines)];
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->lines[$middle] <= $line) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $this->constraints[$low - 1] ?? null;
    }

    private static function both(?TargetConstraint $kept, TargetConstraint $constraint): TargetConstraint
    {
        return $kept?->intersect($constraint) ?? $constraint;
    }
}
