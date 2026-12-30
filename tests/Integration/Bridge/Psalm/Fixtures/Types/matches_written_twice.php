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
         * @psalm-check-type-exact $n = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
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
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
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
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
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
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

// preg_match_all() writes $m too, lists where preg_match() writes strings:
// preg_match_all('/(a)(b)?/', 'ab', $m) -> 1, $m = [['ab'], ['a'], ['b']];
// on 'c' -> 0, $m = [[], [], []] (PHP 8.4.28). Beside a compared
// preg_match() that Psalm 7.39 and later read themselves, what the plugin
// says of the lists where the count is 1 or more would stand where the left
// call left [], or the right one three empty lists.

function written_again_by_all_matches_past_an_early_return(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && !(bool) preg_match_all('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, list<''|'a'|'ab'|'b'>|string>
     * @psalm-trace $m
     */
}

function written_again_by_all_matches_in_the_else_of_an_and(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) && (bool) preg_match_all('/(a)(b)?/', $t, $m)) {
        // Both ran: $m holds the lists.
    } else {
        /**
         * Psalm 7.6 and earlier keep here what the left call alone left (PsalmPluginTypesTest).
         * @psalm-trace $m
         */
    }
}

function written_again_by_all_matches_in_an_or(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) || (bool) preg_match_all('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, list<''|'a'|'ab'|'b'>|string>
         * @psalm-trace $m
         */
    }
}

// Where the condition is false, $m may hold the [] the left call wrote:
// $m[0] is not always set, and Psalm reports nothing on the isset().
function written_again_by_all_matches_in_the_condition_of_a_ternary(string $s, string $t): string
{
    return 1 === preg_match('/(x)/', $s, $m) && !(bool) preg_match_all('/(a)(b)?/', $t, $m) ? 'none' : (isset($m[0]) ? 'set' : 'empty');
}

// The other way round, the plugin's call is on the left and keeps no
// condition, on any release: preg_match_all('/(x)/', 'y', $m) -> 0,
// $m = [[], []] (PHP 8.4.28).

function written_again_after_all_matches_past_an_early_return(string $s, string $t): void
{
    if ((bool) preg_match_all('/(x)/', $s, $m) && 1 !== preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, list<'x'>|string>
     * @psalm-trace $m
     */
}

function written_again_after_all_matches_in_an_or(string $s, string $t): void
{
    if (!(bool) preg_match_all('/(x)/', $s, $m) || 1 === preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, list<'x'>|string>
         * @psalm-trace $m
         */
    }
}

// A call that writes $m again inside an operand that is itself a && or a ||
// is one of the right operand's too. For ('y', 'ab'), 1 !== preg_match('/(x)/',
// 'y', $m) is true and the right operand never runs: $m = [] (PHP 8.4.28).

function written_twice_with_the_right_call_in_an_inner_chain(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) || (\strlen($s) > 1 && preg_match('/(a)(b)?/', $t, $m))) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_twice_with_the_left_call_in_an_inner_chain(string $s, string $t): void
{
    if (\strlen($s) > 1 && preg_match('/(x)/', $s, $m) || 1 !== preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

// Where the condition is true, $m may hold the [] the left call wrote.
function written_twice_with_an_inner_chain_in_the_condition_of_a_ternary(string $s, string $t): string
{
    return 1 !== preg_match('/(x)/', $s, $m) || (\strlen($s) > 1 && preg_match('/(a)(b)?/', $t, $m)) ? ($m[0] ?? 'empty') : 'none';
}

// Three calls write the same $m: preg_match('/(y)(z)/', 'yz', $m) -> 1,
// $m = ['yz', 'y', 'z']; on 'y' -> 0, $m = [] (PHP 8.4.28). Where the
// condition is true, $m holds what the last call that ran left: no one
// shape.

function written_three_times_in_an_and_then_an_or(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m) || 1 !== preg_match('/(y)(z)/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_three_times_in_a_negated_and_then_an_or(string $s, string $t): void
{
    if (!preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m) || 1 !== preg_match('/(y)(z)/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_three_times_in_an_or_then_an_and(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) || preg_match('/(a)(b)?/', $t, $m) && preg_match('/(y)(z)/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_three_times_in_an_or_then_a_negated_and(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) || !preg_match('/(a)(b)?/', $t, $m) && preg_match('/(y)(z)/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

// Psalm reads nothing of $m through a comparison with 0 or a strict one
// with false: beside such a left call, the right call keeps its shape on
// every release.

function written_twice_after_a_left_call_greater_than_zero(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) > 0 && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

function written_twice_after_a_left_call_not_identical_to_false(string $s, string $t): void
{
    if (false !== preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

function written_twice_past_a_left_call_greater_than_zero(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) > 0 && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// Psalm 7.39 and later read $m through a loose comparison with 1 or with a
// boolean as through "1 ===": the right call says nothing of $m there, and
// is its shape before (PsalmPluginTypesTest).

function written_twice_after_a_left_call_loosely_equal_to_one(string $s, string $t): void
{
    if (1 == preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-trace $m
         */
    }
}

function written_twice_after_a_left_call_loosely_not_equal_to_false(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) != false && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-trace $m
         */
    }
}

// Where both ran and the count is 1 or more, no list is empty: the plugin
// says so of the right call up to Psalm 7.38, and from 7.39 on only what
// preg_match_all() writes whatever it returns (PsalmPluginTypesTest).
function written_again_by_all_matches_after_a_left_call_compared_with_one(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && (bool) preg_match_all('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-trace $m
         */
    }
}

// More of the inner chains: the inner call first, the chain negated, the
// chain spelled "and", and a left call loosely compared with true. For
// ('', ''), 1 !== preg_match('/(x)/', '', $m) is true: $m = [] (PHP 8.4.28).

function written_twice_with_the_right_call_first_in_an_inner_chain(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) || (preg_match('/(a)(b)?/', $t, $m) && '' !== $t)) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_twice_past_a_negated_inner_chain(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && !('' !== $t && preg_match('/(a)(b)?/', $t, $m))) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function written_twice_with_the_right_call_in_an_inner_chain_spelled_and(string $s, string $t): void
{
    if (1 !== preg_match('/(x)/', $s, $m) or ('' !== $t and preg_match('/(a)(b)?/', $t, $m))) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

function written_twice_in_an_inner_chain_after_a_left_call_not_equal_to_true(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) != true || ('' !== $t && preg_match('/(a)(b)?/', $t, $m))) {
        /**
         * @psalm-check-type-exact $m = array<array-key, string>
         * @psalm-trace $m
         */
    }
}

// Under PREG_SET_ORDER, preg_match_all() writes one array for each match:
// preg_match_all('/(a)(b)?/', 'ab', $m, PREG_SET_ORDER) -> 1,
// $m = [['ab', 'a', 'b']]; on 'c' -> 0, $m = [] (PHP 8.4.28).

function written_again_by_all_matches_in_set_order_past_an_early_return(string $s, string $t): void
{
    if (1 === preg_match('/(x)/', $s, $m) && !(bool) preg_match_all('/(a)(b)?/', $t, $m, \PREG_SET_ORDER)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, list{0: 'a'|'ab', 1: 'a', 2?: 'b'}|string>
     * @psalm-trace $m
     */
}

function written_again_by_all_matches_past_a_left_call_loosely_equal_to_true(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) == true && !(bool) preg_match_all('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, list<''|'a'|'ab'|'b'>|string>
     * @psalm-trace $m
     */
}

// A left call whose result is assigned says nothing of $m either. For
// ('x', ''), both run and the right one leaves $m = [] (PHP 8.4.28).

function written_twice_with_the_left_call_assigned(string $s, string $t): void
{
    if (!(($found = preg_match('/(x)/', $s, $m)) && !preg_match('/(a)(b)?/', $t, $m))) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<never, never>
     * @psalm-trace $m
     */
}

// A && or a || that is no condition, returned, assigned or passed on, is
// read as one that is: Psalm reports nothing on it. For ('x', 'a'), the
// first returns true with $m = ['a', 'a'] (PHP 8.4.28).

function written_twice_in_a_returned_or(string $s, string $t): bool
{
    return !preg_match('/(x)/', $s, $m) || preg_match('/(a)(b)?/', $t, $m);
}

function written_twice_in_a_returned_or_with_the_left_call_compared_with_one(string $s, string $t): bool
{
    return preg_match('/(x)/', $s, $m) != 1 || preg_match('/(a)(b)?/', $t, $m);
}

function written_twice_in_an_assigned_or_with_the_right_call_compared_with_one(string $s, string $t): bool
{
    $either = !preg_match('/(x)/', $s, $m) || 1 === preg_match('/(a)(b)?/', $t, $m);

    return $either;
}

function written_twice_in_an_or_passed_on(string $s, string $t): string
{
    return var_export(1 !== preg_match('/(x)/', $s, $m) || preg_match('/(a)(b)?/', $t, $m), true);
}

// An assertion is a condition as well. For ('a', 'x'), both run and the right
// one leaves $m = ['x', 'x'] (PHP 8.4.28). The right call is compared with
// 1: the plugin types nothing from it, and $m keeps the type of the stub.
function written_twice_in_an_assertion_with_the_left_call_assigned(string $s, string $t): void
{
    \assert(($found = preg_match('/(a)(b)?/', $s, $m)) && 1 === preg_match('/(x)/', $t, $m));

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// A && compared with true is read as the && is. For ('', ''), the left call
// returns 0 and $m = [] past the exit (PHP 8.4.28).
function written_twice_in_an_and_compared_with_true(string $s, string $t): void
{
    if (true === (preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m))) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// A function written in an operand has its own variables: what an arrow
// function or a closure writes to its $m, the condition's $m keeps, and a
// call inside it is no call of the condition. A closure writes the
// condition's $m where it takes it by reference. Each function below
// returns its $m, and PsalmPluginTypesTest runs it on the engine beside the
// type Psalm traces: for ('x', 'a'), the first three return ['x', 'x']
// (PHP 8.4.28).

/**
 * @return array<array-key, mixed>
 */
function written_by_an_arrow_function_of_the_right_operand(string $s, string $t): array
{
    if (preg_match('/(x)/', $s, $m) && array_filter([$t], static fn (string $u): bool => (bool) preg_match('/(a)(b)?/', $u, $m))) {
        /** @psalm-trace $m */
        return $m;
    }

    return ['neither'];
}

/**
 * @return array<array-key, mixed>
 */
function written_by_a_closure_of_the_right_operand(string $s, string $t): array
{
    if (preg_match('/(x)/', $s, $m) && array_filter([$t], static function (string $u): bool {
        return (bool) preg_match('/(a)(b)?/', $u, $m);
    })) {
        /** @psalm-trace $m */
        return $m;
    }

    return ['neither'];
}

/**
 * @return array<array-key, mixed>
 */
function assigned_by_a_closure_of_the_right_operand(string $s, string $t): array
{
    if (preg_match('/(x)/', $s, $m) && array_filter([$t], static function (string $u): bool {
        $m = $u;

        return '' !== $m;
    })) {
        /** @psalm-trace $m */
        return $m;
    }

    return ['neither'];
}

/**
 * @return array<array-key, mixed>
 */
function written_by_an_arrow_function_of_the_right_operand_of_an_or(string $s, string $t): array
{
    if (preg_match('/(x)/', $s, $m) || array_filter([$t], static fn (string $u): bool => (bool) preg_match('/(a)(b)?/', $u, $m))) {
        $m = ['either'];
    } else {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function read_by_a_closure_of_the_left_operand(string $s, string $t): array
{
    $m = ['before'];
    if (array_filter([$s], static function (string $u) use (&$m): bool {
        if (!preg_match('/(x)/', $u, $found)) {
            return false;
        }

        /** @psalm-trace $found */
        $m = $found;

        return true;
    }) && preg_match('/(a)(b)?/', $t, $found)) {
        return $m;
    }

    return ['neither'];
}

/**
 * @return array<array-key, mixed>
 */
function written_by_a_closure_that_takes_it_by_reference(string $s, string $t): array
{
    if (preg_match('/(x)/', $s, $m) && (static function () use (&$m, $t): bool {
        $m = [$t];

        return '' !== $t;
    })()) {
        /** @psalm-trace $m */
        return $m;
    }

    return ['neither'];
}

// extract() and an assignment to a variable variable may write any
// variable: for ('x', 'q'), the first and the third return ['q']; for
// ('y', 'q'), the second does (PHP 8.4.28).

/**
 * @return array<array-key, mixed>
 */
function written_by_extract_in_the_right_operand(string $s, string $t): array
{
    if (preg_match('/(x)/', $s, $m) && extract(['m' => [$t]])) {
        /** @psalm-trace $m */
        return $m;
    }

    return ['neither'];
}

/**
 * @return array<array-key, mixed>
 */
function written_by_extract_in_the_right_operand_of_an_or(string $s, string $t): array
{
    if (preg_match('/(x)/', $s, $m) || !extract(['m' => [$t]])) {
        $m = ['either'];
    } else {
        /** @psalm-trace $m */
        return $m;
    }

    return $m;
}

/**
 * @return array<array-key, mixed>
 */
function written_through_a_variable_variable_in_the_right_operand(string $s, string $t): array
{
    $name = 'm';
    if (preg_match('/(x)/', $s, $m) && ($$name = [$t])) {
        /** @psalm-trace $m */
        return $m;
    }

    return ['neither'];
}

// Past a || that returns where either call matched, both calls returned 0
// and $m holds what the right one left: for ('y', 'c'),
// preg_match('/(x)/', 'y', $m) -> 0 and preg_match('/(a)(b)?/', 'c', $m) -> 0
// leave $m = [] (PHP 8.4.28).

function written_twice_past_an_or_that_returns(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) || preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<never, never>
     * @psalm-trace $m
     */
}

function written_twice_with_the_left_call_silenced_and_compared_with_one(string $s, string $t): void
{
    // Where the left call returns 0, the right one never runs: $m is [].
    if (1 === @preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// Where the left call returns 0, the right one never runs and $m is []: Psalm
// 7.58 and later type it from the groups all the same (PsalmPluginTypesTest).
function written_twice_with_both_calls_silenced(string $s, string $t): void
{
    if (@preg_match('/(x)/', $s, $m) && !@preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-trace $m
     */
}

function written_twice_with_the_left_call_silenced(string $s, string $t): void
{
    if (@preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function written_twice_with_the_left_call_silenced_and_cast(string $s, string $t): void
{
    if ((bool) @preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function written_twice_with_the_left_call_silenced_and_match_all(string $s, string $t): void
{
    if (@preg_match('/(x)/', $s, $m) && !(bool) preg_match_all('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, list<''|'a'|'ab'|'b'>|string>
     * @psalm-trace $m
     */
}

function written_twice_after_a_silenced_left_call(string $s, string $t): void
{
    if (@preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-trace $m
         */
    }
}

function written_twice_after_a_silenced_left_call_greater_than_zero(string $s, string $t): void
{
    if (@preg_match('/(x)/', $s, $m) > 0 && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

function written_twice_after_a_silenced_left_call_not_identical_to_false(string $s, string $t): void
{
    if (false !== @preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

function written_twice_after_a_silenced_left_call_identical_to_zero(string $s, string $t): void
{
    if (0 === @preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

function written_twice_with_the_right_call_alone_silenced(string $s, string $t): void
{
    if (preg_match('/(x)/', $s, $m) && !@preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// On ('q', 'q'), the left call returns 0 and the loop ends with $m = [].
function written_twice_by_a_loop_with_both_silenced(string $s, string $t): void
{
    while (@preg_match('/(x)/', $s, $m) && !@preg_match('/(a)(b)?/', $t, $m)) {
        $t = 'a';
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

// On ('q', 'q'), the left call returns 0 and the loop ends with $m = [].
function written_twice_by_a_loop_with_the_right_one_silenced(string $s, string $t): void
{
    while (1 === preg_match('/(x)/', $s, $m) && !@preg_match('/(a)(b)?/', $t, $m)) {
        $t = 'a';
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function written_twice_after_a_silenced_left_call_assigned_and_compared(string $s, string $t): void
{
    if (false !== ($found = @preg_match('/(x)/', $s, $m)) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

function written_twice_after_a_silenced_left_call_given_to_a_function(string $s, string $t): void
{
    if (is_int(@preg_match('/(x)/', $s, $m)) && preg_match('/(a)(b)?/', $t, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
    }
}

function written_twice_with_the_left_call_silenced_and_assigned(string $s, string $t): void
{
    if (($found = @preg_match('/(x)/', $s, $m)) && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}

function written_twice_with_the_left_call_silenced_and_negated(string $s, string $t): void
{
    // On 'x', the left call matches, the right one never runs: $m is ['x', 'x'].
    if (!@preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
        return;
    }

    /**
     * @psalm-check-type-exact $m = array<array-key, string>
     * @psalm-trace $m
     */
}
