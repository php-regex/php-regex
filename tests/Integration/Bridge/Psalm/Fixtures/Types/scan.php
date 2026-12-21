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

// A match from the start of the subject takes an empty "^" first: then
// preg_match('/^|a/', 'xa', $m) -> ['']. From another offset "^" may no
// longer match: preg_match('/^|a/', 'xa', $m, 0, 1) -> ['a'], and so from
// -1, which counts from the end; from -2, which counts back to the start,
// it does. A scan resumes after an empty match, where "^"
// no longer matches either: preg_replace_callback('/^|1?$/', $f, '1') calls
// $f with [''], then ['1'], then [''] (PHP 8.4.29).

function scan_callback(string $s): void
{
    preg_replace_callback('/^|1?$/', static function (array $m): string {
        /**
         * @psalm-check-type-exact $m = list{''|'1'}
         * @psalm-trace $m
         */
        return $m[0];
    }, $s);
}

function scan_from_the_start(string $s): void
{
    if (preg_match('/^|a/', $s, $m, 0, 0)) {
        /**
         * @psalm-check-type-exact $m = list{''}
         * @psalm-trace $m
         */
    }
}

function scan_from_an_offset(string $s): void
{
    if (preg_match('/^|a/', $s, $m, 0, 1)) {
        /**
         * @psalm-check-type-exact $m = list{''|'a'}
         * @psalm-trace $m
         */
    }
}

function scan_from_the_end(string $s): void
{
    if (preg_match('/^|a/', $s, $m, 0, -1)) {
        /**
         * @psalm-check-type-exact $m = list{''|'a'}
         * @psalm-trace $m
         */
    }
}

function scan_from_an_offset_not_known(string $s, int $offset): void
{
    if (preg_match('/^|a/', $s, $m, 0, $offset)) {
        /**
         * @psalm-check-type-exact $m = list{''|'a'}
         * @psalm-trace $m
         */
    }
}
