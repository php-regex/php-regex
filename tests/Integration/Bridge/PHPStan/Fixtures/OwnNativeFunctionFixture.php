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

namespace PHPRegex\Tests\Integration\Bridge\PHPStan\Fixtures\OwnNative;

require_once __DIR__.'/vendor/safe/functions.php';

// The project's own preg_match(): the calls PHP sends it carry no pattern.
function preg_match(string $pattern, string $subject): int
{
    echo 'own:'.$pattern."\n";

    return 0;
}

$subject = (string) getenv('SUBJECT');

preg_match('/(a+)+$/', $subject);
\PHPRegex\Tests\Integration\Bridge\PHPStan\Fixtures\OwnNative\preg_match('/(b+)+$/', $subject);
namespace\preg_match('/(c+)+$/', $subject);
\Safe\preg_match('/(d+)+$/', $subject);
\preg_match('/(e+)+$/', $subject);
