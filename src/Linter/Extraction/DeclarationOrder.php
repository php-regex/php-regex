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

use PHPRegex\Parser\Text\Ascii;

/**
 * Which declaration a name reaches when several files declare it, for the
 * functions, the constants and the classes alike. In order:
 *
 *  1. the file the name is read in;
 *  2. what the project loads: its own files, and what a composer.json
 *     autoloads of a directory it links;
 *  3. the libraries, vendor/;
 *  4. PHP itself;
 *  5. what the project loads and declares under a condition, "if
 *     (!function_exists(...))" say: Composer runs the files of the
 *     libraries before the project's, and class_exists() asks it for the
 *     class of a library;
 *  6. the files nothing loads, those of a linked directory that no
 *     composer.json autoloads, its scripts and its tests: what they declare
 *     counts as not there when a call of the project runs.
 *
 * PHP looks for a function or a constant read by its bare name in the
 * namespace, then among the global ones. One of the namespace that only a
 * file nothing loads declares is passed over where the global one comes
 * before it in this order. A qualified or an imported name has no such
 * fallback, and reaches what is declared under it, wherever that is.
 *
 * The order says which declaration is reached, not what it reads: a
 * constant a file nothing loads declares reads the names of its own file.
 *
 * @internal
 */
final class DeclarationOrder
{
    /**
     * The specs a call may be read by, sorted: those of each function, or
     * of each class for its methods, from the first rank that declares it,
     * whether it marks a parameter there or not.
     *
     * @param list<list<string>> $specs    the specs of each rank from the second on, in the order above, but for PHP's
     * @param list<list<string>> $declared what each of them declares, marked or not, as names() gives it
     *
     * @return list<string>
     */
    public static function reached(array $specs, array $declared): array
    {
        array_splice($specs, 2, 0, [[]]);
        array_splice($declared, 2, 0, [array_keys(self::functionsOfPhp())]);

        $reached = [];
        $before = [];
        foreach ($specs as $rank => $ofRank) {
            foreach ($ofRank as $spec) {
                if (!isset($before[self::nameOf($spec)])) {
                    $reached[] = $spec;
                }
            }

            $before += array_fill_keys([...$declared[$rank], ...self::names($ofRank)], true);
        }

        $reached = array_values(array_unique($reached));
        sort($reached);

        return $reached;
    }

    /**
     * What the specs mark a parameter of, in lower case: a function,
     * "app\grep", or the class of a method, "app\text::", as a method goes
     * with its class.
     *
     * @param array<string> $specs
     *
     * @return list<string>
     */
    public static function names(array $specs): array
    {
        return array_values(array_unique(array_map(self::nameOf(...), $specs)));
    }

    /**
     * The functions, or the constants, of a namespace that a bare name
     * passes over: a global one comes before them.
     *
     * @param array<string>                      $notLoaded those only files nothing loads declare
     * @param array<string, true|ValueExpr|null> $global    the global ones that come before, by name: those of the
     *                                                      files loaded and of PHP
     *
     * @return array<string, true>
     */
    public static function passedOver(array $notLoaded, array $global): array
    {
        $passedOver = [];
        foreach ($notLoaded as $name) {
            $separator = strrpos($name, '\\');
            if (false !== $separator && \array_key_exists(substr($name, $separator + 1), $global)) {
                $passedOver[$name] = true;
            }
        }

        return $passedOver;
    }

    /**
     * The functions PHP defines in this process, the core's and the
     * extensions' ones, in lower case.
     *
     * @return array<string, true>
     */
    public static function functionsOfPhp(): array
    {
        static $names = null;

        return $names ??= array_fill_keys(get_defined_functions()['internal'], true);
    }

    /**
     * The constants PHP defines in this process, the core's and the
     * extensions' ones, the user's left out.
     *
     * @return array<string, true>
     */
    public static function constantsOfPhp(): array
    {
        static $names = null;
        if (null === $names) {
            $names = [];
            foreach (get_defined_constants(true) as $category => $constants) {
                if ('user' !== $category) {
                    $names += array_fill_keys(array_keys($constants), true);
                }
            }
        }

        return $names;
    }

    private static function nameOf(string $spec): string
    {
        $method = strpos($spec, '::');

        return Ascii::lower(false === $method ? substr($spec, 0, (int) strrpos($spec, '#')) : substr($spec, 0, $method + 2));
    }
}
