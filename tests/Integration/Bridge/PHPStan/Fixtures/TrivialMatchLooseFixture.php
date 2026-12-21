<?php

/*
 * This file is part of the PHPRegex package.
 *
 * (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PHPRegex\Tests\Integration\Bridge\PHPStan\Fixtures;

// Without strict_types, preg_match() reads an int subject as its digits:
// preg_match('/^(?:1|2)\z/', 1) returns 1, where in_array(1, ['1', '2'], true)
// is false and '1' === 1 too (PHP 8.4.29).
final class TrivialMatchLooseFixture
{
    public function calls(int $number, string $subject): void
    {
        preg_match('/^(?:1|2)\z/', $number);
        preg_match('/^1\z/', $number);
        preg_match('/^1/', $number);
        preg_match('/^(?:1|2)\z/', $subject);
    }
}
