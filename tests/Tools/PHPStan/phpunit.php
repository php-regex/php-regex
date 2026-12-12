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

// PHPUnit lives in the phpunit tool's own vendor, which only the bootstrap
// files reach. PHPStan 2.4 runs those after it has built its rules, and the
// PHPUnit extension looks for the installed PHPUnit while they are built:
// with no TestCase to find, it takes the version as unknown and reads no
// #[DataProvider] attribute for the whole run, so every provider is held to
// the rules of an ordinary method. A configuration file is read before
// anything is built, on every run and in every worker: the autoloader is
// registered from here.
$autoload = \dirname(__DIR__, 3).'/tools/phpunit/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

return [];
