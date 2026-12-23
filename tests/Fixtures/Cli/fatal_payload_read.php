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

/*
 * Prepended to a run of the binary with workers: the main process stops on
 * a fatal error as it reads the results of a worker, the file still in the
 * temp directory. The error is one of the compiler, so that the memory the
 * process has left says nothing here.
 */

namespace PHPRegex\Linter\Parallel;

function file_get_contents(string $path): string|false
{
    if (\str_contains($path, 'regex-lint-')) {
        eval('function declaredTwice() {} function declaredTwice() {}');
    }

    return \file_get_contents($path);
}
