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

// A zero-width first branch wins the one match preg_match() makes from the
// start of the subject, and may lose any other: preg_match('/^|b/', 'xb', $m)
// -> [''], but from an offset "^" may fail, and preg_match('/^|b/', 'xb', $m, 0, 1)
// -> ['b'], as does a negative offset, which counts from the end:
// preg_match('/^|b/', 'xb', $m, 0, -1) -> ['b']. A scan tries again at the
// same place after an empty match, without letting it be empty:
// preg_replace_callback('/^|b/', $f, 'b') calls $f with [''] then ['b'], and
// preg_match_all('/^|(b)/', 'b', $m) -> [['', 'b'], ['', 'b']] (PHP 8.4.29).

function zero_width_branch_from_the_start(string $s): void
{
    if (preg_match('/^|b/', $s, $m, 0, 0)) {
        /**
         * @psalm-check-type-exact $m = list{''}
         * @psalm-trace $m
         */
    }
}

function zero_width_branch_from_an_offset(string $s): void
{
    if (preg_match('/^|b/', $s, $m, 0, 1)) {
        /**
         * @psalm-check-type-exact $m = list{''|'b'}
         * @psalm-trace $m
         */
    }
}

function zero_width_branch_from_a_negative_offset(string $s): void
{
    if (preg_match('/^|b/', $s, $m, 0, -1)) {
        /**
         * @psalm-check-type-exact $m = list{''|'b'}
         * @psalm-trace $m
         */
    }
}

function zero_width_branch_from_an_unknown_offset(string $s, int $offset): void
{
    if (preg_match('/^|b/', $s, $m, 0, $offset)) {
        /**
         * @psalm-check-type-exact $m = list{''|'b'}
         * @psalm-trace $m
         */
    }
}

function zero_width_branch_in_a_callback(string $s): void
{
    preg_replace_callback('/^|b/', static function (array $m): string {
        /**
         * @psalm-check-type-exact $m = list{''|'b'}
         * @psalm-trace $m
         */
        return $m[0];
    }, $s);
}

function zero_width_branch_of_a_split_pattern_in_every_match(string $s): void
{
    preg_match_all('/^|(b)/', $s, $m);
    /**
     * @psalm-check-type-exact $m = list{list<''|'b'>, list<''|'b'>}
     * @psalm-trace $m
     */
}
