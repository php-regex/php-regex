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

namespace Safe;

// A library's copy of preg_match(): a drop-in, read as the native function.
function preg_match(string $pattern, string $subject): int
{
    echo 'safe:'.$pattern."\n";

    return 0;
}
