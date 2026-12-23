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

namespace PHPRegex\Tests\Integration\Bridge\PHPStan\Fixtures\OwnNativeOffset;

// The project's own preg_match(): what its offset does is its own.
function preg_match(string $pattern, string $subject, ?array &$matches = null, int $flags = 0, int $offset = 0): int
{
    echo 'own:'.$offset."\n";

    return 0;
}

class Base
{
    public const RUN = '/^\s*|\s+$/';
    public const START = 0;
    public const PAST = 1;
}

final class Child extends Base
{
    public function run(string $subject): void
    {
        preg_match(self::RUN, $subject, $matches, 0, self::PAST); // the project's function
        preg_match(self::RUN, $subject, offset: 2); // the project's function
        echo \preg_match(self::RUN, $subject, $matches, 0, self::PAST), "\n"; // the search from offset 1 reads the run from each attempt
        echo \preg_match(parent::RUN, $subject, offset: parent::START), "\n"; // the search starts at the subject's start
        echo \preg_match(Child::RUN, $subject, offset: Child::PAST), "\n"; // the search from offset 1 reads the run from each attempt
    }
}

(new Child())->run('!'.str_repeat(' ', 8).'!');
