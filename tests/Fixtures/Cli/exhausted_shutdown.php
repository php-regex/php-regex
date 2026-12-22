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

/*
 * A process that runs out of memory and prints "reached" at its shutdown,
 * out of a reserve it frees there. Nothing of the library is loaded: what
 * is missing from the output is lost by PHP.
 */

$reserve = str_repeat('x', 256 * 1024);

register_shutdown_function(static function () use (&$reserve): void {
    $reserve = null;
    fwrite(\STDOUT, 'reached');
});

ini_set('display_errors', 'stderr');
ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));

// Small allocations, each in a chain of its own, until none fits.
$chain = null;
while (true) {
    $chain = [$chain, str_repeat('x', 200)];
}
