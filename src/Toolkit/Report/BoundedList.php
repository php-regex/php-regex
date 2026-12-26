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

namespace PHPRegex\Toolkit\Report;

/**
 * The first items it is given, and how many it was given. The pairs of a
 * collection grow with the square of its size: a report that names a few of
 * them keeps a few, and counts the others.
 *
 * @internal
 *
 * @template T of array<string, array<string, array<int|string, int|string|null>|bool|int|string|null>|string>
 */
final class BoundedList implements \Countable
{
    public const MOST_KEPT = 100;

    /**
     * @var list<T>
     */
    private array $items = [];

    /**
     * @var int<0, max>
     */
    private int $count = 0;

    /**
     * @param T $item
     */
    public function add(array $item): void
    {
        if ($this->count++ < self::MOST_KEPT) {
            $this->items[] = $item;
        }
    }

    /**
     * How many items it was given, those it did not keep included.
     */
    #[\Override]
    public function count(): int
    {
        return $this->count;
    }

    /**
     * @return list<T> the first ones, in the order they were given
     */
    public function items(): array
    {
        return $this->items;
    }
}
