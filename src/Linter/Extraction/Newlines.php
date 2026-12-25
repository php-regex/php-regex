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

namespace PHPRegex\Linter\Extraction;

/**
 * The newlines of a source, as PHP and Twig end its lines: "\n", "\r\n",
 * and a carriage return alone.
 *
 * @internal
 */
final class Newlines
{
    /**
     * How many lines end from $from on, in $length bytes or up to the end.
     */
    public static function count(string $text, int $from = 0, ?int $length = null): int
    {
        return substr_count($text, "\n", $from, $length)
            + substr_count($text, "\r", $from, $length)
            - substr_count($text, "\r\n", $from, $length);
    }
}
