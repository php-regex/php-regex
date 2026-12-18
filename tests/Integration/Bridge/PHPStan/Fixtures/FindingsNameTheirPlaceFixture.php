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

final class FindingsNameTheirPlaceFixture
{
    public function check(string $subject): void
    {
        preg_match('/a{1}b{1}/', $subject); // two quantifiers that match once
        preg_match('/(?|(a)*|(a)*)/', $subject); // two captures a branch reset numbers 1
    }
}
