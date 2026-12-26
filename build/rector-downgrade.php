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

use Rector\Config\RectorConfig;
use Rector\DowngradePhp80\Rector\Enum_\DowngradeEnumToConstantListClassRector;
use Rector\Removing\Rector\Class_\RemoveInterfacesRector;
use Rector\Set\ValueObject\DowngradeSetList;

return RectorConfig::configure()
	->withPaths([__DIR__ . '/php74/Parser'])
	// PHP_81 brings 8.1 code to 8.0 and PHP_80 brings it to 7.4, the twin's
	// floor; PHP_74 would go on to 7.3 and drop the typed properties
	->withSets([
		DowngradeSetList::PHP_81,
		DowngradeSetList::PHP_80,
	])
	// the enums are written as classes by emit-enum-factories.php: the rule
	// would also strip every parameter, return and property typed with one;
	// \Stringable stays declared, which the twin's PHP 8.0 polyfill gives
	// PHP 7.4, and which PHP 7.4 does not add to a class with __toString()
	->withSkip([
		DowngradeEnumToConstantListClassRector::class,
		RemoveInterfacesRector::class,
	])
;
