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

namespace PHPRegex\Tests\Integration\Bridge\Psalm\Fixtures\Loops;

// A loop ends where its condition is false: past it, $m holds what the call
// leaves there, never what it held inside the body. Each function returns
// its $m, and PsalmPluginLoopConditionTest runs it on the engine beside the
// type Psalm traces on the return.
//
// A loop inside a try may be left by a throw, with what its body held: the
// functions at the end return what the catch or the finally reads of $m.

/**
 * @return array<array-key, mixed>
 */
function past_a_while(string $s): array
{
    while (preg_match('/(a)(b)?/', $s, $m)) {
        /** @psalm-trace $m */
        $s = substr($s, 1);
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_negated_while(string $s): array
{
    while (!preg_match('/(a)(b)?/', $s, $m)) {
        $s .= 'a';
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_and_a_counter(string $s): array
{
    $i = 0;
    while (preg_match('/(x)/', $s, $m) && $i < 2) {
        ++$i;
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_negated_while_and_a_counter(string $s): array
{
    $i = 0;
    while (!preg_match('/(x)/', $s, $m) && $i < 2) {
        ++$i;
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_left_by_a_break(string $s): array
{
    while (preg_match('/(a)(b)?/', $s, $m)) {
        if ('ab' === $m[0]) {
            break;
        }
        $s = substr($s, 1);
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_for(string $s): array
{
    for ($i = 0; preg_match('/(a)(b)?/', $s, $m); ++$i) {
        $s = substr($s, 1);
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_for_and_a_counter(string $s): array
{
    for ($i = 0; preg_match('/(x)/', $s, $m) && $i < 2; ++$i) {
        $s .= 'x';
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_do_while(string $s): array
{
    do {
        $s = substr($s, 1);
    } while (preg_match('/(a)(b)?/', $s, $m));

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_do_while_left_by_a_break(string $s): array
{
    $m = ['before'];
    do {
        if ('' === $s) {
            break;
        }
        $s = substr($s, 1);
    } while (preg_match('/(a)(b)?/', $s, $m));

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_whose_matches_is_written_before(string $s): array
{
    $m = ['before'];
    while (preg_match('/(a)(b)?/', $s, $m)) {
        $s = substr($s, 1);
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_and_a_counter_whose_matches_is_written_before(string $s): array
{
    $m = [];
    $i = 0;
    while (preg_match('/(x)/', $s, $m) && $i < 2) {
        ++$i;
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_writing_matches_twice(string $s, string $t): array
{
    while (preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        $s = substr($s, 1);
        $t .= 'a';
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_over_all_matches(string $s): array
{
    while ((bool) preg_match_all('/(a)(b)?/', $s, $m)) {
        $s = substr($s, 1);
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_compared_with_one(string $s): array
{
    while (1 === preg_match('/(a)(b)?/', $s, $m)) {
        $s = substr($s, 1);
    }

    /** @psalm-trace $m */
    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function in_a_try_left_by_a_throw(string $s, string $t): ?array
{
    $m = null;
    try {
        while (preg_match('/(x)/', $s, $m)) {
            if ('' !== $t) {
                throw new \RuntimeException('stop');
            }
            $s = substr($s, 1);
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
function in_a_try_left_by_a_call_that_throws(string $s, string $t): ?array
{
    $m = null;
    try {
        while (preg_match('/(x)/', $s, $m)) {
            $s = substr($s, 1 + \intdiv(0, \strlen($t)));
        }
    } catch (\DivisionByZeroError) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>|null
 */
function negated_in_a_try_left_by_a_throw(string $s, string $t): ?array
{
    $m = null;
    try {
        while (!preg_match('/(x)/', $s, $m)) {
            if ('' !== $t) {
                throw new \RuntimeException('stop');
            }
            $s .= 'x';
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
function in_a_try_read_in_its_finally(string $s, string $t): ?array
{
    $m = null;
    $read = ['not read'];
    try {
        try {
            while (preg_match('/(x)/', $s, $m)) {
                if ('' !== $t) {
                    throw new \RuntimeException('stop');
                }
                $s = substr($s, 1);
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
function for_in_a_try_left_by_a_throw(string $s, string $t): ?array
{
    $m = null;
    try {
        for (; preg_match('/(x)/', $s, $m); $s = substr($s, 1)) {
            if ('' !== $t) {
                throw new \RuntimeException('stop');
            }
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
function in_a_try_inside_another_left_by_a_throw(string $s, string $t): ?array
{
    $m = null;
    try {
        try {
            while (preg_match('/(x)/', $s, $m)) {
                if ('' !== $t) {
                    throw new \RuntimeException('stop');
                }
                $s = substr($s, 1);
            }
        } catch (\LogicException) {
            $s = '';
        }
    } catch (\RuntimeException) {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function past_a_while_next_to_a_try(string $s, string $t): array
{
    try {
        while (preg_match('/(a)/', $t, $n)) {
            if ('a' === $t) {
                throw new \RuntimeException('stop');
            }
            $t = substr($t, 1);
        }
    } catch (\RuntimeException) {
        $t = '';
    }

    while (preg_match('/(x)/', $s, $m)) {
        $s = substr($s, 1);
    }

    /** @psalm-trace $m */
    return $m;
}

function in_a_try_read_under_isset_in_its_catch(string $s, string $t): string
{
    $m = null;
    try {
        while (preg_match('/(x)/', $s, $m)) {
            if ('' !== $t) {
                throw new \RuntimeException('stop');
            }
            $s = substr($s, 1);
        }
    } catch (\RuntimeException) {
        return isset($m[1]) ? $m[1] : 'never';
    }

    return 'done';
}

function in_a_try_left_by_a_call_that_throws_read_under_isset(string $s, string $t): string
{
    $m = null;
    try {
        while (preg_match('/(x)/', $s, $m)) {
            $s = substr($s, 1 + \intdiv(0, \strlen($t)));
        }
    } catch (\DivisionByZeroError) {
        return isset($m[1]) ? $m[1] : 'never';
    }

    return 'done';
}

function in_a_try_read_under_isset_in_its_finally(string $s, string $t): string
{
    $m = null;
    $read = 'not read';
    try {
        try {
            while (preg_match('/(x)/', $s, $m)) {
                if ('' !== $t) {
                    throw new \RuntimeException('stop');
                }
                $s = substr($s, 1);
            }
        } finally {
            $read = isset($m[1]) ? $m[1] : 'never';
        }
    } catch (\RuntimeException) {
    }

    return $read;
}
