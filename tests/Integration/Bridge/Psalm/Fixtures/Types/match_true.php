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

namespace PHPRegex\Tests\Integration\Bridge\Psalm\Fixtures\Types;

// An arm of match (true) is compared with true: Psalm reads the call's
// condition through a negation or an &&. preg_match('/(a)(b)?/', 'ab', $m) -> 1,
// $m[1] = 'a'; on 'x' -> 0, the default arm (PHP 8.4.28).

function call_negated_twice_in_a_match_arm(string $s): void
{
    $first = match (true) {
        !!preg_match('/(a)(b)?/', $s, $m) => $m[1],
        default => null,
    };

    /**
     * @psalm-check-type-exact $first = 'a'|null
     * @psalm-trace $first
     */
}

function call_on_the_left_of_and_in_a_match_arm(string $s): void
{
    $first = match (true) {
        preg_match('/(a)(b)?/', $s, $m) && '' !== $s => $m[1],
        default => null,
    };

    /**
     * @psalm-check-type-exact $first = 'a'|null
     * @psalm-trace $first
     */
}

// An arm whose && writes $m twice: where the left call returned 0, the right
// one never ran, and the default arm runs on the [] the left one left.
// preg_match('/(x)/', 'y', $m) -> 0, $m = [] (PHP 8.4.28).

function written_twice_in_a_match_arm(string $s, string $t): void
{
    $kept = match (true) {
        preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m) => null,
        default => $m,
    };

    /**
     * @psalm-check-type-exact $kept = array<array-key, string>|null
     * @psalm-trace $kept
     */
}

function written_twice_in_a_match_arm_with_the_right_call_compared(string $s, string $t): void
{
    $kept = match (true) {
        preg_match('/(x)/', $s, $m) && 1 !== preg_match('/(a)(b)?/', $t, $m) => null,
        default => $m,
    };

    /**
     * @psalm-check-type-exact $kept = array<array-key, string>|null
     * @psalm-trace $kept
     */
}

function written_twice_in_a_match_arm_with_the_left_call_compared(string $s, string $t): void
{
    // preg_match('/(x)/', 'x', $m) -> 1, 1 == true: the default arm, with $m = ['x', 'x'] (PHP 8.4.28).
    $kept = match (true) {
        preg_match('/(x)/', $s, $m) != true && !preg_match('/(a)(b)?/', $t, $m) => null,
        default => $m,
    };

    /**
     * @psalm-check-type-exact $kept = array<array-key, string>|null
     * @psalm-trace $kept
     */
}
