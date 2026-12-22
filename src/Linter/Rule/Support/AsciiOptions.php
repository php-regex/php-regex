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

namespace PHPRegex\Linter\Rule\Support;

/**
 * The options of "a" that PCRE2 10.43 added, which keep a part of what the
 * shorthands and the POSIX classes match to ASCII under UCP: "(?aD)" the
 * "\d", "(?aS)" the "\s", "(?aW)" the "\w" with "\b", "(?aP)" the POSIX
 * classes, "(?aT)" the digit ones among them, "(?a)" all of these.
 *
 * Flags in force hold them by part, "aDaSaWaPaT" for "(?a)": taking "aW"
 * off leaves the others, and the "D" of "aD" is not the D modifier.
 *
 * @internal
 */
final class AsciiOptions
{
    /**
     * The parts, in the order the flags hold them.
     */
    private const PARTS = ['aD', 'aS', 'aW', 'aP', 'aT'];

    private function __construct() {}

    /**
     * The options written in the letters of an option setting, or held in
     * the flags in force, one by one: "iaWx" is "i", "aW" and "x".
     *
     * @return list<string>
     */
    public static function split(string $letters): array
    {
        $options = [];
        for ($at = 0, $length = \strlen($letters); $at < $length; $at++) {
            $option = substr($letters, $at, 2);
            if (\in_array($option, self::PARTS, true)) {
                $at++;
            } else {
                $option = $letters[$at];
            }

            $options[] = $option;
        }

        return $options;
    }

    /**
     * What an option sets, and takes off after a hyphen: each part for
     * "a", the digit classes with the others for "aP", itself for any
     * other.
     *
     * @return list<string>
     */
    public static function parts(string $option): array
    {
        return match ($option) {
            'a' => self::PARTS,
            'aP' => ['aP', 'aT'],
            default => [$option],
        };
    }

    /**
     * The parts among some options, in their order. "aP" keeps the digit
     * classes to ASCII by itself, so that "(?-aT)" changes nothing after
     * it: "aT" stands beside it always.
     *
     * @param list<string> $options
     *
     * @return list<string>
     */
    public static function among(array $options): array
    {
        return array_values(array_intersect(self::PARTS, \in_array('aP', $options, true) ? [...$options, 'aT'] : $options));
    }
}
