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

use PHPRegex\Parser\Text\Path;

/**
 * The PHP files under the paths, read for declarations only: a directory
 * that cannot be read is passed over, and a symlinked directory is
 * followed, each real directory once, so a symlink loop ends. A path that
 * is a file is given as is.
 *
 * A package linked where Composer installs packages, as it links one from a
 * path repository into vendor/, gives what Composer autoloads from it, as
 * any dependency does: the paths of the "autoload" of its composer.json,
 * without what "exclude-from-classmap" leaves out; its "autoload-dev" and
 * the rest of the working copy are not read. With no composer.json that is
 * a JSON object it is read whole, and so is a directory linked anywhere
 * else, which is the project's own code: what its composer.json autoloads,
 * read as well where it stands out of the directory or has another suffix,
 * is told from the rest of it, its tests, which may declare a class again.
 * A directory reached through a link and read whole is not entered when it
 * is the project, the directory a library directory stands in, or holds it:
 * the project's own paths say what is read of it. Either way, the Composer
 * installations a linked directory holds (its vendor/, the vendor/ of a
 * tool it installs apart) are what it is developed with: the application
 * installs its dependencies in its own vendor/, so they are not read. One
 * that a package installed in vendor/ ships is read, as that package's code
 * loads it. Every directory reached without a link is walked before those
 * reached through one, so a directory both reach is read whichever comes
 * first.
 *
 * `regex lint` and the language server walk the libraries alike.
 *
 * @internal
 */
final class DeclarationFiles
{
    /**
     * The files are given as they are found, the files a linked package
     * names one by one last, each once. The key of each says whether it is
     * a file the composer.json of a directory the project links does not
     * autoload.
     *
     * @param array<string>          $roots
     * @param array<string, true>    $skipped   the real path of each directory not to enter
     * @param \Closure(string): bool $isPhp     whether a file found in a directory is read
     * @param array<string>          $libraries the directories Composer installs packages in, vendor/;
     *                                          one that holds the list of what it installed is known
     *                                          without being named
     *
     * @return \Generator<bool, string>
     */
    public static function walk(array $roots, array $skipped, \Closure $isPhp, array $libraries): \Generator
    {
        $listed = [];
        $visited = $skipped;
        $packages = [];
        $named = [];
        $installed = array_filter(array_map(realpath(...), $libraries), is_string(...));
        $projects = array_filter(array_map(static fn (string $library): string|false => realpath(\dirname($library)), $libraries), is_string(...));
        // Each directory reached without a link, with the real path it has
        // unless it is a link: a link, a junction on Windows as a symlink,
        // resolves elsewhere; and whether Composer installs packages there.
        // Each directory reached through a link and read whole, with what
        // the composer.json of the directory linked autoloads, if it says;
        // then each directory reached through one with the package whose
        // autoload paths it is; and each file such a package names one by
        // one, under its real path. Every root is walked before any link is
        // followed, so a link from one root does not keep a later root from
        // a directory it reaches directly; and a directory linked both ways
        // is read whole.
        $direct = [];
        foreach ($roots as $root) {
            if (is_dir($root)) {
                $direct[] = [rtrim(Path::fromHost($root), '/'), null, self::isBelow((string) realpath($root), $installed)];
            } elseif (is_file($root)) {
                $listed[] = $root;

                yield false => $root;
            }
        }

        $direct = array_reverse($direct);
        $whole = [];
        $autoloaded = [];
        while (true) {
            $unlinked = null;
            $package = null;
            $manifest = null;
            $isLibrary = false;
            $linked = [] === $direct;
            if ([] !== $direct) {
                [$directory, $unlinked, $isLibrary] = array_pop($direct);
            } elseif ([] !== $whole) {
                [$directory, $manifest] = array_pop($whole);
                if (self::holdsOneOf((string) realpath($directory), $projects)) {
                    continue;
                }
            } elseif ([] !== $autoloaded) {
                [$directory, $package] = array_pop($autoloaded);
            } else {
                break;
            }

            $real = realpath($directory);
            if (null !== $unlinked && $real !== $unlinked) {
                $package = AutoloadPaths::of($directory);
                if (null === $package || !$isLibrary) {
                    $whole[] = [$directory, $package];
                }

                // The paths of a directory read whole are walked after it:
                // what is left of them stands out of it.
                if (null !== $package && !isset($packages[(string) $real]) && ($isLibrary || !self::holdsOneOf((string) $real, $projects))) {
                    $packages[(string) $real] = true;
                    $files = $package->files;
                    foreach ($package->paths as $path) {
                        if (!is_file($path)) {
                            $autoloaded[] = [$path, $package];
                        } elseif (!$package->excludes($path)) {
                            $files[] = $path;
                        }
                    }

                    foreach ($files as $file) {
                        $named[(string) realpath($file)] ??= $file;
                    }
                }

                continue;
            }

            if (null !== $package && $package->excludes($directory)) {
                continue;
            }

            $entries = false === $real || isset($visited[$real]) || ($linked && self::isComposerInstallation($directory)) ? false : @scandir($directory);
            if (false === $entries) {
                continue;
            }

            $visited[(string) $real] = true;
            $parent = rtrim((string) $real, \DIRECTORY_SEPARATOR);
            $isLibrary = $isLibrary || (!$linked && (\in_array($real, $installed, true) || self::isComposerInstallation($directory)));
            foreach ($entries as $entry) {
                $path = $directory.'/'.$entry;
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if (is_dir($path)) {
                    if (!$linked) {
                        $direct[] = [$path, $parent.\DIRECTORY_SEPARATOR.$entry, $isLibrary];
                    } elseif (null === $package) {
                        $whole[] = [$path, $manifest];
                    } else {
                        $autoloaded[] = [$path, $package];
                    }
                } elseif ($isPhp($path) && is_file($path) && !(null !== $package && $package->excludes($path))) {
                    $listed[] = $path;

                    yield null !== $manifest && !$manifest->covers($path) && !isset($named[(string) realpath($path)]) => $path;
                }
            }
        }

        foreach (self::notListed($named, $listed) as $file) {
            yield false => $file;
        }
    }

    /**
     * The files the linked packages name one by one, those the walk did not
     * list already.
     *
     * @param array<string, string> $named  each under its real path, "" for one that is missing
     * @param list<string>          $listed
     *
     * @return array<string, string>
     */
    private static function notListed(array $named, array $listed): array
    {
        if ([] === $named) {
            return [];
        }

        foreach ($listed as $file) {
            unset($named[(string) realpath($file)]);
        }

        return array_filter($named, is_file(...));
    }

    /**
     * Whether a directory is one of the directories, or below one.
     *
     * @param array<string> $directories their real paths
     */
    private static function isBelow(string $real, array $directories): bool
    {
        foreach ($directories as $directory) {
            if ($real === $directory || str_starts_with($real, rtrim($directory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a directory is one of the projects, or holds one.
     *
     * @param array<string> $projects their real paths
     */
    private static function holdsOneOf(string $real, array $projects): bool
    {
        foreach ($projects as $project) {
            if ('' !== $real && self::isBelow($project, [$real])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a directory holds what Composer installs: the list of the
     * packages it installed there.
     */
    private static function isComposerInstallation(string $directory): bool
    {
        return is_file($directory.'/composer/installed.json');
    }
}
