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

namespace PHPRegex\Tests\Integration\Bridge\Psalm\Fixtures\ConditionAssertions;

// (string) 12 is '12': preg_match('/^(\d+)$/D', '12', $m) -> 1; on 'x' -> 0,
// $m = [] (PHP 8.4.28).

function cast_subject(int|string $s): void
{
    if (!preg_match('/^(\d+)$/D', (string) $s, $m)) {
        /** @psalm-trace $m */
    }
}
