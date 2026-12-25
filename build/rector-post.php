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

use PHPRegex\Build\Rector\DowngradeLeftoversRector;
use PHPRegex\Build\Rector\NamedArgumentLeftRector;
use PHPRegex\Build\Rector\PropertyOrderRector;
use PHPRegex\Build\Rector\SingleArraySetRector;
use PHPRegex\Build\Rector\StableSortRector;
use PHPRegex\Build\Rector\StrictSwitchRector;
use Rector\Config\RectorConfig;

// The second pass over the downgraded tree: what the downgrade sets write
// that does not mean what the source means, or that the twin does not need.
require_once __DIR__ . '/rector/StrictSwitchRector.php';
require_once __DIR__ . '/rector/DowngradeLeftoversRector.php';
require_once __DIR__ . '/rector/PropertyOrderRector.php';
require_once __DIR__ . '/rector/SingleArraySetRector.php';
require_once __DIR__ . '/rector/NamedArgumentLeftRector.php';
require_once __DIR__ . '/rector/StableSortRector.php';

return RectorConfig::configure()
	->withPaths([__DIR__ . '/php74/Parser'])
	->withRules([
		StrictSwitchRector::class,
		DowngradeLeftoversRector::class,
		PropertyOrderRector::class,
		SingleArraySetRector::class,
		NamedArgumentLeftRector::class,
		StableSortRector::class,
	])
;
