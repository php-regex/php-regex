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

namespace PHPRegex\Tests\Integration\Bridge\Psalm\Fixtures\TryStatements;

// A throw leaves a try with what the variables held where it was thrown.
// Each function returns what it read: preg_match('/(x)/', 'x', $m) -> 1,
// $m = ['x', 'x']; on 'y' -> 0, $m = []; preg_match_all('/(a)/', 'y', $m)
// -> 0, $m = [[], []] (PHP 8.4.29).

/**
 * @return array<array-key, mixed>|null
 */
function if_in_a_try_read_in_its_catch(string $s): ?array
{
    $m = null;

    try {
        if (preg_match('/(x)/', $s, $m)) {
            throw new \RuntimeException('found');
        }
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function negated_in_a_try_read_in_its_catch(string $s): ?array
{
    $m = null;

    try {
        if (!preg_match('/(x)/', $s, $m)) {
            throw new \RuntimeException('none');
        }
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

function if_in_a_try_read_in_its_catch_under_isset(string $s): string
{
    $m = null;

    try {
        if (preg_match('/(x)/', $s, $m)) {
            throw new \RuntimeException('found');
        }
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        $read = $m;

        return $read[1] ?? 'none';
    }

    return 'not thrown';
}

/**
 * @return array<array-key, mixed>|null
 */
function ternary_in_a_try_read_in_its_catch(string $s): ?array
{
    $m = null;

    try {
        $found = preg_match('/(x)/', $s, $m) ? throw new \RuntimeException('found') : 0;
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function if_in_a_try_read_in_its_finally(string $s): ?array
{
    $m = null;
    $read = null;

    try {
        try {
            if (preg_match('/(x)/', $s, $m)) {
                throw new \RuntimeException('found');
            }
        } finally {
            /** @psalm-trace $m */
            $read = $m;
        }
    } catch (\RuntimeException) {
    }

    return $read;
}

/**
 * @return array<array-key, mixed>|null
 */
function if_in_a_try_read_past_an_empty_catch(string $s): ?array
{
    $m = null;

    try {
        if (preg_match('/(x)/', $s, $m)) {
            throw new \RuntimeException('found');
        }
    } catch (\RuntimeException) {
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function in_a_catch_read_in_the_finally(string $s): ?array
{
    $m = null;
    $read = null;

    try {
        try {
            throw new \LogicException($s);
        } catch (\LogicException $e) {
            if (preg_match('/(x)/', $e->getMessage(), $m)) {
                throw new \RuntimeException('found');
            }
        } finally {
            /** @psalm-trace $m */
            $read = $m;
        }
    } catch (\RuntimeException) {
    }

    return $read;
}

/**
 * @return array<array-key, mixed>|null
 */
function match_all_in_a_try_read_in_its_catch(string $s): ?array
{
    $m = null;

    try {
        if (!(bool) preg_match_all('/(a)/', $s, $m)) {
            throw new \RuntimeException('none');
        }
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function inside_the_try(string $s): ?array
{
    try {
        if (preg_match('/(x)/', $s, $m)) {
            /** @psalm-trace $m */
            return $m;
        }
    } catch (\RuntimeException) {
    }

    return null;
}

/**
 * @return array<array-key, mixed>|null
 */
function in_a_catch_without_a_finally(string $s): ?array
{
    try {
        throw new \RuntimeException($s);
    } catch (\RuntimeException $e) {
        if (preg_match('/(x)/', $e->getMessage(), $m)) {
            /** @psalm-trace $m */
            return $m;
        }
    }

    return null;
}

/**
 * @return array<array-key, mixed>|null
 */
function past_a_try_that_threw_nothing(string $s): ?array
{
    try {
        if (!preg_match('/(x)/', $s, $m)) {
            throw new \RuntimeException('none');
        }
    } catch (\RuntimeException) {
        return null;
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function past_a_try_and_its_finally(string $s): ?array
{
    try {
        if (!preg_match('/(x)/', $s, $m)) {
            return null;
        }
    } finally {
        $s = '';
    }

    /** @psalm-trace $m */
    return $m;
}
