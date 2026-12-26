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

namespace PHPRegex\Generator;

/**
 * What a string of a pattern is given as, in the word its messages use.
 *
 * @internal
 */
enum StringKind: string
{
    /**
     * A string the pattern matches.
     */
    case Sample = 'sample';

    /**
     * A string it refuses, one edit away from one it matches.
     */
    case NearMiss = 'near miss';

    public function plural(): string
    {
        return self::Sample === $this ? 'samples' : 'near misses';
    }
}
