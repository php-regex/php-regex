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

namespace PHPRegex\Automata\Determinization;

use PHPRegex\Parser\Text\Ascii;

/**
 * Supported NFA determinization strategies. Each case's value is the name
 * the configurations, the commands and the JSON documents give it.
 */
enum DeterminizationAlgorithm: string
{
    case Subset = 'subset';
    case SubsetIndexed = 'subset_indexed';

    /**
     * The algorithm a name stands for: "subset", or "subset_indexed", also
     * written "subset-indexed"; case and surrounding space are forgiven.
     * Null when no algorithm answers to the name.
     */
    public static function tryFromName(string $name): ?self
    {
        $key = Ascii::lower(trim($name));

        return self::tryFrom('subset-indexed' === $key ? self::SubsetIndexed->value : $key);
    }
}
