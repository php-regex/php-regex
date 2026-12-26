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

/**
 * Writes the public surface of the parser package the autoloader loads, the
 * reference the twin's surface is compared to.
 *
 *   php build/verify/api.php AUTOLOAD PACKAGE_DIRECTORY > api.json
 */
require $argv[1];
require __DIR__.'/ApiSurface.php';

echo json_encode(PHPRegex\Build\Verify\ApiSurface::of(rtrim($argv[2], '/')), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES), "\n";
