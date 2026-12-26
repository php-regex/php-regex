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

namespace PHPRegex\Tests\Integration\Bridge\PHPStan\Fixtures;

/**
 * PCRE2 10.33, the one the PHP 7.4 series is judged with, folds no byte past
 * ASCII under "(*UCP)" alone, and 10.35, which PHP 8.0 bundles, does.
 */
final class UselessFlagOverARangeFixture
{
    public function flags(string $s): void
    {
        preg_match('/(*UCP)[0-9]\xE9/i', $s);
        preg_match('/[0-9]_/i', $s);
        if (\PHP_VERSION_ID < 80000) {
            preg_match('/(*UCP)[0-9]\xE9/i', $s);
        }
        if (\PHP_VERSION_ID >= 80000) {
            preg_match('/(*UCP)[0-9]\xE9/i', $s);
        }
    }
}
