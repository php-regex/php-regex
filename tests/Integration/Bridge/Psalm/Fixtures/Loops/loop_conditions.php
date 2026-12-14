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
