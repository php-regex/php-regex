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

namespace PHPRegex\Tests\Integration\Bridge\Psalm\Fixtures\ClosureByReference;

// A closure that takes $m by reference writes the variable of the scope it
// is written in, and leaves it with what the call held where the closure
// returned or threw. Each function returns what it read:
// preg_match('/(x)/', 'x', $m) -> 1, $m = ['x', 'x']; on 'y' -> 0, $m = []
// (PHP 8.4.29).

/**
 * @return array<array-key, mixed>|null
 */
function thrown_in_a_closure_read_in_the_catch(string $s): ?array
{
    $m = null;

    try {
        (static function () use ($s, &$m): void {
            if (preg_match('/(x)/', $s, $m)) {
                throw new \RuntimeException('found');
            }
        })();
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function thrown_in_a_closure_written_before_the_try(string $s): ?array
{
    $m = null;
    $match = static function () use ($s, &$m): void {
        if (preg_match('/(x)/', $s, $m)) {
            throw new \RuntimeException('found');
        }
    };

    try {
        $match();
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function thrown_in_a_closure_of_a_closure(string $s): ?array
{
    $m = null;

    try {
        (static function () use ($s, &$m): void {
            (static function () use ($s, &$m): void {
                if (preg_match('/(x)/', $s, $m)) {
                    throw new \RuntimeException('found');
                }
            })();
        })();
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function returned_where_it_matched(string $s): ?array
{
    $m = null;
    (static function () use ($s, &$m): void {
        if (preg_match('/(x)/', $s, $m)) {
            return;
        }
    })();

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function returned_where_none_matched(string $s): ?array
{
    $m = null;
    (static function () use ($s, &$m): void {
        if (!preg_match('/(x)/', $s, $m)) {
            return;
        }

        $m = null;
    })();

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function ended_without_a_return(string $s): ?array
{
    $m = null;
    (static function () use ($s, &$m): void {
        if (!preg_match('/(x)/', $s, $m)) {
            $m = null;
        }
    })();

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function taken_by_value(string $s): ?array
{
    $m = null;

    try {
        (static function () use ($s, $m): void {
            if (preg_match('/(x)/', $s, $m)) {
                throw new \RuntimeException('found');
            }
        })();
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}
