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
 * What \PHPRegex\Parser\UnitEnum is to an enum, for the classes the twin writes in place of
 * the enums: PHP lets no class implement \PHPRegex\Parser\UnitEnum.
 *
 * @property string $name
 *
 * @internal
 */
interface UnitEnum
{
    /**
     * @return list<static>
     */
    public static function cases(): array;
}
