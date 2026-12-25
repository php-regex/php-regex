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

namespace PHPRegex\Parser;

/**
 * What \PHPRegex\Parser\BackedEnum is to a backed enum, for the classes the twin writes in
 * place of the enums.
 *
 * @property int|string $value
 *
 * @method static static      from(int|string $value)
 * @method static static|null tryFrom(int|string $value)
 *
 * @internal
 */
interface BackedEnum extends UnitEnum
{
}
