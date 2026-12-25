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

namespace PHPRegex\Tests\Support;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPUnit\Framework\Assert;

/**
 * Runs code where every regex of the library gives up: a backtrack limit
 * of 1, the JIT off, and every raise of the limit refused, as where
 * ini_set() is disabled. A test that uses it runs in a process of its own:
 * what the library reads once from the engine is not read yet, and no
 * regex is compiled by the JIT, which counts another way.
 */
trait EngineThatGivesUp
{
    /**
     * What $read gives there, read once the limits are back: an assertion
     * may run a regex of its own, which they would stop.
     *
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private function whereTheEngineGivesUp(\Closure $read): mixed
    {
        ini_set('pcre.jit', '0');
        $saved = (string) ini_get('pcre.backtrack_limit');
        LibraryPcre::useIniSetter(static fn (): bool => false);
        ini_set('pcre.backtrack_limit', '1');

        try {
            $answer = @preg_match('//u', 'a');
            $error = preg_last_error();
            $given = $read();
        } finally {
            ini_set('pcre.backtrack_limit', $saved);
            LibraryPcre::useIniSetter(null);
        }

        Assert::assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$answer, $error], 'Oracle: the engine gives up.');

        return $given;
    }
}
