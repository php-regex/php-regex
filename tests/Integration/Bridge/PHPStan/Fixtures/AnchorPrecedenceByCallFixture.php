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

use Composer\Pcre\Preg;

final class AnchorPrecedenceByCallFixture
{
    public function calls(string $subject): void
    {
        preg_match('/^<|>$/', $subject);
        preg_match_all('/^<|>$/', $subject);
        preg_grep('/^<|>$/', [$subject]);
        preg_replace('/^<|>$/', '', $subject);
        preg_replace_callback('/^<|>$/', static fn (): string => '', $subject);
        preg_replace_callback_array(['/^<|>$/' => static fn (): string => ''], $subject);
        preg_filter('/^<|>$/', '', $subject);
        preg_split('/^<|>$/', $subject, 2);
        Preg::replace('/^<|>$/', '', $subject);
        Preg::isMatch('/^<|>$/', $subject);
        preg_replace('/^a|b/', '', $subject);
    }
}
