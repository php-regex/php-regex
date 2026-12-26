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

namespace PHPRegex\Parser;

/**
 * usort() as PHP 8.0 sorts: the items the comparator ties keep their order,
 * which PHP 7.4 does not keep.
 *
 * @internal
 */
final class StableSort
{
    /**
     * @template T
     *
     * @param array<T>            $array
     * @param callable(T, T): int $compare
     *
     * @param-out list<T> $array
     */
    public static function usort(array &$array, callable $compare): bool
    {
        $items = [];
        foreach (array_values($array) as $place => $item) {
            $items[] = [$item, $place];
        }

        usort($items, static function (array $a, array $b) use ($compare): int {
            return $compare($a[0], $b[0]) ?: $a[1] <=> $b[1];
        });

        $array = [];
        foreach ($items as [$item]) {
            $array[] = $item;
        }

        return true;
    }
}
