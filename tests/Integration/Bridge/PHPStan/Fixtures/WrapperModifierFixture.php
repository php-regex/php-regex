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
use Nette\Utils\Strings;

final class WrapperModifierFixture
{
    /**
     * @param array<mixed> $options
     */
    public function calls(string $input, bool $utf8, array $options): void
    {
        Strings::match($input, "/a\xff/", utf8: true); // line 26: no UTF-8 under the appended u
        Strings::match($input, "/a\xff/"); // line 27
        Strings::match($input, '/\x{100}/', utf8: true); // line 28: valid under u
        Strings::match($input, "/a\xff/", false, 0, false, true); // line 29: utf8 by position
        Strings::match($input, "/a\xff/", utf8: $utf8); // line 30: flags unknown, not judged
        Strings::split($input, "/a\xff/", utf8: true); // line 31
        Strings::match($input, '/(\x{100}+)+$/', utf8: true); // line 32: judged with its u
        Strings::match($input, '/(/', utf8: true); // line 33
        Strings::match($input, "/a\xff/", utf8: false); // line 34
        Strings::match($input, '/(/', ...$options); // line 35: a spread may hold utf8
        Preg::match('/(c+)+$/', $input); // line 36: no modifier to read
    }
}
