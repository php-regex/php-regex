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

// preg_match('/^(\d+)$/D', (string) 0, $m) -> 1, $m = ['0', '0'] (PHP
// 8.4.29): the plugin's type, list{non-empty-string, non-empty-string}, is
// the one Psalm 7.39 and later read of the groups themselves, beside what
// they read of a subject cast to a string, which no argument holds: the
// call asserts nothing where it is false.

function memo_typed_as_psalm_reads_the_groups(int|string $s): void
{
    if (preg_match('/^(\d+)$/D', (string) $s, $m)) {
        /** @psalm-trace $m */
    }
}
