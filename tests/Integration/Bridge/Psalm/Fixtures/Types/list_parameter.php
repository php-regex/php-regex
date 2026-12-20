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

// PHP writes $matches as a list for a pattern without a named group or a
// mark, whatever the flags: preg_match('/(a)(b)?/', 'a', $m) -> ['a', 'a'],
// the trailing group left out; with PREG_UNMATCHED_AS_NULL -> ['a', 'a', null];
// with PREG_OFFSET_CAPTURE -> [['a', 0], ['a', 0]]; preg_match_all() on 'a ab'
// -> [['a', 'ab'], ['a', 'a'], ['', 'b']], and with PREG_SET_ORDER
// -> [['a', 'a'], ['ab', 'a', 'b']]. A named group puts its name in:
// preg_match('/(?<x>a)/', 'a', $m) -> ['a', 'x' => 'a', 'a'] (PHP 8.4.29).
// Passed where a list is expected, the plugin's type is reported as Psalm's
// own list is: never.

/**
 * @param list<string> $groups
 */
function takes_strings(array $groups): int
{
    return \count($groups);
}

/**
 * @param list<string|null> $groups
 */
function takes_strings_or_null(array $groups): int
{
    return \count($groups);
}

/**
 * @param list<list{string, int}> $groups
 */
function takes_offset_pairs(array $groups): int
{
    return \count($groups);
}

/**
 * @param list<list<string>> $lists
 */
function takes_lists(array $lists): int
{
    return \count($lists);
}

function list_passed_on(string $s): int
{
    if (preg_match('/(a)(b)?/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = list{0: 'a'|'ab', 1: 'a', 2?: 'b'}
         * @psalm-trace $m
         */
        return takes_strings($m);
    }

    return 0;
}

function list_of_nulls_passed_on(string $s): int
{
    if (preg_match('/(a)(b)?/', $s, $m, \PREG_UNMATCHED_AS_NULL)) {
        /**
         * @psalm-check-type-exact $m = list{'a'|'ab', 'a', 'b'|null}
         * @psalm-trace $m
         */
        return takes_strings_or_null($m);
    }

    return 0;
}

function list_of_offset_pairs_passed_on(string $s): int
{
    if (preg_match('/(a)(b)?/', $s, $m, \PREG_OFFSET_CAPTURE)) {
        /**
         * @psalm-check-type-exact $m = list{0: list{'a'|'ab', int<0, max>}, 1: list{'a', int<0, max>}, 2?: list{'b', int<-1, max>}}
         * @psalm-trace $m
         */
        return takes_offset_pairs($m);
    }

    return 0;
}

function lists_of_every_match_passed_on(string $s): int
{
    preg_match_all('/(a)(b)?/', $s, $m);

    /**
     * @psalm-check-type-exact $m = list{list<'a'|'ab'>, list<'a'>, list<''|'b'>}
     * @psalm-trace $m
     */
    return takes_lists($m);
}

function each_match_passed_on(string $s): int
{
    preg_match_all('/(a)(b)?/', $s, $sets, \PREG_SET_ORDER);

    /**
     * @psalm-check-type-exact $sets = list<list{0: 'a'|'ab', 1: 'a', 2?: 'b'}>
     * @psalm-trace $sets
     */
    return takes_lists($sets);
}

function named_group_keeps_its_name(string $s): string
{
    if (preg_match('/(?<x>a)/', $s, $m)) {
        /**
         * @psalm-check-type-exact $m = array{0: 'a', 1: 'a', x: 'a'}
         * @psalm-trace $m
         */
        return $m['x'];
    }

    return '';
}
