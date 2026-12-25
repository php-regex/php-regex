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
 * Which declaration a name reaches when several files declare it, for the
 * functions and the constants; ofClasses() says where the classes differ. In
 * order:
 *
 *  1. the file the name is read in;
 *  2. what the project loads: its own files, and what a composer.json
 *     autoloads of a directory it links;
 *  3. the libraries, vendor/;
 *  4. PHP itself;
 *  5. the files nothing loads, those of a linked directory that no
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
 * It is the order of the files: a declaration under a condition has the rank
 * of its file, also where PHP has another one by the time it runs. One that
 * marks no parameter hides a marked one of a library in two cases only: a
 * function under no condition, and a class in a file of its own name.
 *
 * @internal
 */
final class DeclarationOrder
{
    /**
     * What the files declare, the group each name is looked for in first.
     *
     * @template T of array
     *
     * @param T $loaded    of the project and of what it links
     * @param T $libraries
     * @param T $notLoaded
     *
     * @return array{T, T, T}
     */
    public static function of(array $loaded, array $libraries, array $notLoaded): array
    {
        return [$loaded, $libraries, $notLoaded];
    }

    /**
     * The same for the classes, with their constants and their methods, but
     * that those of the files nothing loads come before the libraries. One
     * name in both is one class in two copies, the one the project links to
     * work on and the one installed in vendor/: the first is read, and its
     * patterns reported where they can be corrected. It hides no other
     * class: the name of a class has no global one to fall back to.
     *
     * @template T of array
     *
     * @param T $loaded    of the project and of what it links
     * @param T $libraries
     * @param T $notLoaded
     *
     * @return array{T, T, T}
     */
    public static function ofClasses(array $loaded, array $libraries, array $notLoaded): array
    {
        return [$loaded, $notLoaded, $libraries];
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
}
