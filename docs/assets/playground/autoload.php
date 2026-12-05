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
 * The class loader of the library in the browser's engine: the "src"
 * directory beside this file (the layout of the bundle in the engine's
 * filesystem), or the one the caller names in PHPREGEX_PLAYGROUND_ROOT.
 *
 * The playground's driver requires it, and so does a runnable example of
 * the documentation that uses the library, so both resolve a class from
 * the same file. Required twice, it registers once.
 */

if (!\defined('PHPREGEX_PLAYGROUND_AUTOLOAD')) {
    \define('PHPREGEX_PLAYGROUND_AUTOLOAD', true);

    spl_autoload_register(static function (string $class): void {
        if (!str_starts_with($class, 'PHPRegex\\')) {
            return;
        }
        $root = \defined('PHPREGEX_PLAYGROUND_ROOT') ? (string) PHPREGEX_PLAYGROUND_ROOT : __DIR__.'/src';
        $file = $root.'/'.strtr(substr($class, 9), '\\', '/').'.php';
        if (is_file($file)) {
            require $file;
        }
    });
}
