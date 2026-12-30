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

// What the plugin leaves to Psalm's preg_match() stub. Psalm reads a custom
// assertion of a call where the call is the condition itself or negated; a
// silenced call or a result kept in a variable is not narrowed by it. A call
// compared with anything is not narrowed either: preg_match() returns 0, not
// false, when nothing matches, so "!== false" holds on a call that left [].
// A pattern or flags whose value is not one constant, and unpacked
// arguments, are not read at all.

function identical_to_one(string $s): void
{
    if (1 === preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function not_identical_to_zero(string $s): void
{
    if (0 !== preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function greater_than_zero(string $s): void
{
    if (preg_match('/(a)(b)?/', $s, $m) > 0) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function identical_to_false_with_an_early_exit(string $s): void
{
    if (false === preg_match('/(a)(b)?/', $s, $m)) {
        return;
    }

    // preg_match('/(a)(b)?/', 'x', $m) -> 0, $m = []: past the exit, no match is possible too (PHP 8.4.26).
    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function not_identical_to_false(string $s): void
{
    // preg_match('/(a)(b)?/', 'x', $m) -> 0, $m = [] (PHP 8.4.26): 0 !== false.
    if (false !== preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

/**
 * Psalm itself reports that the call never returns true.
 *
 * @psalm-suppress RedundantConditionGivenDocblockType
 */
function not_identical_to_true(string $s): void
{
    // preg_match('/(a)(b)?/', 'a', $m) -> 1, $m = ['a', 'a'] (PHP 8.4.26): 1 !== true.
    if (true !== preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

/**
 * Psalm itself reports that the call never returns true.
 *
 * @psalm-suppress DocblockTypeContradiction
 */
function identical_to_true_else_branch(string $s): void
{
    // preg_match('/(a)(b)?/', 'a', $m) -> 1, $m = ['a', 'a'] (PHP 8.4.26): the else branch runs on a match.
    if (true === preg_match('/(a)(b)?/', $s, $m)) {
        return;
    }
    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */

}

function silenced_call(string $s): void
{
    // Psalm types a silenced call as its release does (PsalmPluginTypesTest).
    if (@preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-trace $m
         */
    }
}

function result_kept_in_a_variable(string $s): void
{
    $found = preg_match('/(a)(b)?/', $s, $m);
    if ($found) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function result_ignored(string $s): void
{
    preg_match('/(a)(b)?/', $s, $m);

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

/**
 * @param non-empty-string $pattern
 */
function pattern_not_constant(string $pattern, string $s): void
{
    if (preg_match($pattern, $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function pattern_one_of_two_literals(bool $first, string $s): void
{
    $pattern = $first ? '/(a)/' : '/(b)/';
    if (preg_match($pattern, $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

/**
 * @param int-mask<256, 512> $flags
 */
function flags_not_constant(int $flags, string $s): void
{
    // Psalm's stub types the offset pairs as its release does (PsalmPluginTypesTest).
    if (preg_match('/(a)(b)?/', $s, $m, $flags)) {
        /**
         * @psalm-trace $m
         */
    }
}

/**
 * @param list{0|256} $more
 */
function unpacked_arguments(array $more, string $s): void
{
    // Psalm's stub types the offset pairs as its release does (PsalmPluginTypesTest).
    if (preg_match('/(a)(b)?/', $s, $m, ...$more)) {
        /**
         * @psalm-trace $m
         */
    }
}

function call_on_the_left_of_a_comparison(string $s): void
{
    // preg_match('/(a)(b)?/', 'x', $m) -> 0, $m = [] (PHP 8.4.26): 0 !== false, the operand order aside.
    if (preg_match('/(a)(b)?/', $s, $m) !== false) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function loosely_equal_to_false_with_an_early_exit(string $s): void
{
    // Psalm reads "== false" as the negation of the call, yet the plugin reads
    // no comparison, a loose one included: preg_match('/(a)(b)?/', 'x', $m) -> 0,
    // 0 == false; on 'ab' -> 1, $m = ['ab', 'a', 'b'] (PHP 8.4.28).
    if (preg_match('/(a)(b)?/', $s, $m) == false) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function loosely_not_equal_to_true_with_an_early_exit(string $s): void
{
    // preg_match('/(a)(b)?/', 'x', $m) -> 0, 0 != true; on 'ab' -> 1, 1 == true (PHP 8.4.28).
    if (preg_match('/(a)(b)?/', $s, $m) != true) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function not_identical_to_false_in_a_match_arm(string $s): void
{
    // An arm of match (true) is compared with true: the comparison is an
    // operand of that one. preg_match('/(a)(b)?/', 'x', $m) -> 0, $m = []
    // (PHP 8.4.28): 0 !== false, and the arm is taken.
    $kept = match (true) {
        preg_match('/(a)(b)?/', $s, $m) !== false => $m,
        default => null,
    };

    /**
     * @psalm-check-type-exact $kept = array<array-key, string>|null
     * @psalm-trace $kept
     */
}

function not_identical_to_false_compared_with_true(string $s): void
{
    // preg_match('/(a)(b)?/', 'x', $m) -> 0, $m = [] (PHP 8.4.28): (0 !== false) === true.
    if (true === (preg_match('/(a)(b)?/', $s, $m) !== false)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function not_identical_to_false_on_the_left_of_a_comparison(string $s): void
{
    if ((preg_match('/(a)(b)?/', $s, $m) !== false) === true) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

// The same comparisons of a silenced call: Psalm 7.58 and later read a call
// through its "@", and the plugin drops its condition there too.

function silenced_call_identical_to_one(string $s): void
{
    if (1 === @preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function silenced_call_not_identical_to_false(string $s): void
{
    // @preg_match('/(a)(b)?/', 'x', $m) -> 0, $m = []: 0 !== false.
    if (false !== @preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function silenced_call_not_identical_to_false_on_the_right(string $s): void
{
    if (@@preg_match('/(a)(b)?/', $s, $m) !== false) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function silenced_call_identical_to_false_with_an_early_exit(string $s): void
{
    if (false === @preg_match('/(a)(b)?/', $s, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function silenced_call_greater_than_zero(string $s): void
{
    if (@preg_match('/(a)(b)?/', $s, $m) > 0) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function silenced_call_loosely_equal_to_true(string $s): void
{
    if (@preg_match('/(a)(b)?/', $s, $m) == true) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function silenced_call_loosely_equal_to_false_with_an_early_exit(string $s): void
{
    if (@@preg_match('/(a)(b)?/', $s, $m) == false) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

/**
 * @param array{name: string} $row
 */
function silenced_call_that_reads_an_array_element(array $row): void
{
    // The "@" may be there for the element: no release of Psalm looks past it.
    if (@preg_match('/(a)(b)?/', $row['name'], $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

// preg_match(...) calls nothing: it is the function, and has no argument.
function first_class_callable_compared(\Closure $matcher): bool
{
    return $matcher === preg_match(...);
}

function silenced_first_class_callable_compared(\Closure $matcher): bool
{
    return $matcher === @preg_match(...);
}
