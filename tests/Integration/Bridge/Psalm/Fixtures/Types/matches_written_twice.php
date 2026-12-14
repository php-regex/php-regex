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

// Two calls of a && or a || write the same $m: where the right one ran, $m
// holds what it wrote, where it did not, what the left one wrote. For
// ('x', 'ab'), preg_match('/(x)/', 'x', $m) -> 1 and
// preg_match('/(a)(b)?/', 'ab', $m) -> 1 leave $m = ['ab', 'a', 'b']; for
// ('y', 'ab'), preg_match('/(x)/', 'y', $m) -> 0 leaves $m = [] (PHP 8.4.28).
// Psalm reads the left one's condition of the value the right one replaces:
// past the condition, and where the right one may not have run, $m keeps
// Psalm's type.

function written_twice_past_an_early_return(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function written_twice_in_the_else_of_an_and(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        // Both ran: $m is [].
    } else {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_twice_in_an_or(string $s, string $t): void
{
    if (!preg_match('/(x)/', $s, $m) || preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

// A left call compared with 1 says the same of $m to a Psalm that reads the
// groups of a pattern itself, as 7.39 and later do, and so does a call the
// plugin does not type, one writing a property: neither says it of the
// value the right call leaves. For ('y', 'ab'), 1 === preg_match('/(x)/',
// 'y', $m) is false and $m = [] (PHP 8.4.28).

function written_twice_with_the_left_call_compared_with_one(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// Beside a compared left call such a Psalm reads itself, the right call says
// nothing of $m either, where both are true included: $m keeps Psalm's type
// from 7.39 on, and is the right call's shape before (PsalmPluginTypesTest).
function written_twice_after_a_left_call_compared_with_one(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-trace $m
         */
    }
}

// Two compared calls are Psalm's to read, and the plugin types neither: $m
// holds Psalm's type, as its release reads it (PsalmPluginTypesTest).
function written_twice_with_both_calls_compared_with_one(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && 1 !== preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-trace $m
     */
}

function written_twice_with_the_left_call_loosely_equal_to_true(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) == true && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function written_twice_in_an_or_with_the_left_call_compared_with_one(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) || preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_twice_with_the_right_call_compared_with_one(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) && 1 !== preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// Psalm reads no groups of a call with flags: the plugin's shape of the right
// call says nothing of $m here either, which keeps the offset pairs of
// Psalm's stub, typed as its release does (PsalmPluginTypesTest).
function written_twice_with_flags_after_a_left_call_compared_with_one(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m, \PREG_OFFSET_CAPTURE)) {
        return;
    }

    /**
     * @psalm-trace $m
     */
}

// A right call that writes another variable keeps its shape.
function written_elsewhere_after_a_left_call_compared_with_one(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $n)) {
        /**
         * @psalm-check-type-exact $n = array{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $n
         */
    }
}

final class WrittenTwiceInAProperty
{
    /**
     * @var array<array-key, string>
     */
    public array $found = [];

    public function read(string $s, string $t): void
    {
        if (preg_match('/(x)/', $s, $this->found) && !preg_match('/(a)(b)?/', $t, $this->found)) {
            return;
        }

        $found = $this->found;
        /**
         * @psalm-check-type-exact $found = array<array-key, string>
         * @psalm-trace $found
         */
    }
}

// Where the condition is false, $m may hold the [] the left call wrote:
// $m[0] is not always set, and Psalm reports nothing on the "??".
function written_twice_in_the_condition_of_a_ternary(string $s, string $t): string
{
    return preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m) ? 'none' : ($m[0] ?? 'empty');
}

// Where both are true, the right one ran last: $m is its shape.
function written_twice_in_an_and(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = array{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

// A right operand that writes another variable leaves the left one's
// condition: $m is its shape where both are true.
function written_elsewhere_in_an_and(string $s): void
{
    if (preg_match('/(a)(b)?/', $s, $m) && ($trimmed = trim($s)) !== $s) {
        /**
         * @psalm-check-type-exact $m = array{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

// An assignment and a destructuring write $m again too: where the right
// operand ran, $m holds what it assigned.

/**
 * @param array<array-key, string> $fallback
 */
function written_again_by_an_assignment(string $s, array $fallback): void
{
    if (preg_match('/(x)/', $s, $m) && ($m = $fallback)) {
        /**
         * @psalm-check-type-exact $m = non-empty-array<array-key, string>
         * @psalm-trace $m
         */
    }
}

/**
 * @param array{array<array-key, string>, int} $pair
 */
function written_again_by_a_destructuring(string $s, array $pair): void
{
    if (preg_match('/(x)/', $s, $m) && ([$m, $count] = $pair) && $count > 1) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

// A left call that is no preg_match() says nothing of $m: where both are
// true, $m is the shape of the call that wrote it.
function written_after_another_call(string $s): void
{
    if (strlen($s) > 1 && preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}
