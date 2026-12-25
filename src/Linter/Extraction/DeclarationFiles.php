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
 * is told from the rest of it, its tests, which may declare a class again;
 * so is what another composer.json autoloads there, that of a package or of
 * the project. With no composer.json, or one that autoloads nothing, nothing
 * says what is loaded of it, and every file counts as loaded.
 *
 * A directory reached through a link is not entered when it is the project,
 * the directory given or, with none, the one a library directory stands in,
 * nor when it holds it, unless an installed package autoloads the directory
 * it holds the project in: the project's own paths say what is read of it.
 * Either way, the Composer installations a linked directory holds (its
 * vendor/, the vendor/ of a tool it installs apart) are what it is developed
 * with: the application installs its dependencies in its own vendor/, so
 * they are not read. One that a package installed in vendor/ ships is read,
 * as that package's code loads it. Every directory reached without a link is walked before those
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
     * a file of a directory the project links that nothing loads: its
     * composer.json says what is, and none autoloads the file.
     *
     * @param array<string>          $roots
     * @param array<string, true>    $skipped   the real path of each directory not to enter
     * @param \Closure(string): bool $isPhp     whether a file found in a directory is read
     * @param array<string>          $libraries the directories Composer installs packages in, vendor/;
     *                                          one that holds the list of what it installed is known
     *                                          without being named
     * @param string|null            $project   the directory of the project; null for the one each library
     *                                          directory stands in
     *
     * @return \Generator<bool, string>
     */
    public static function walk(array $roots, array $skipped, \Closure $isPhp, array $libraries, ?string $project = null): \Generator
    {
        $listed = [];
        $visited = $skipped;
        // What each linked directory autoloads, by its real path, read once
        // however many links lead to it; then those whose paths are walked.
        /** @var array<string, AutoloadPaths|null> $manifests */
        $manifests = [];
        $packages = [];
        $named = [];
        $installed = array_filter(array_map(realpath(...), $libraries), is_string(...));
        $projects = array_filter(array_map(realpath(...), null === $project ? array_map(\dirname(...), $libraries) : [$project]), is_string(...));
        // What the composer.json of the project autoloads, its tests with
        // it, then that of each directory linked: every link is met before
        // a file is told from the rest of its directory.
        $autoloads = array_filter(array_map(static fn (string $project): ?AutoloadPaths => AutoloadPaths::of($project, true), array_values($projects)));
        $loaded = null;
        // Each directory reached without a link, with the real path it has
        // unless it is a link: a link, a junction on Windows as a symlink,
        // resolves elsewhere; and whether Composer installs packages there.
        // Each directory reached through a link and read whole, and whether
        // its composer.json says what is loaded of it; then each directory
        // reached through one with the package that autoloads it, the index
        // of the path it stands below there, and whether the package is an
        // installed one; and each file such a package names one by one,
        // under its real path. Every root is walked before any link is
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
            $index = 0;
            $told = false;
            $isLibrary = false;
            $linked = [] === $direct;
            if ([] !== $direct) {
                [$directory, $unlinked, $isLibrary] = array_pop($direct);
            } elseif ([] !== $whole) {
                [$directory, $told] = array_pop($whole);
            } elseif ([] !== $autoloaded) {
                [$directory, $package, $index, $isLibrary] = array_pop($autoloaded);
            } else {
                break;
            }

            $real = realpath($directory);
            if (null !== $unlinked && $real !== $unlinked) {
                if (!\array_key_exists((string) $real, $manifests)) {
                    $manifests[(string) $real] = AutoloadPaths::of($directory);
                }

                $package = $manifests[(string) $real];
                if (null === $package || !$isLibrary) {
                    $whole[] = [$directory, null !== $package && !$package->silent];
                }

                // The paths of a directory read whole are walked after it:
                // what is left of them stands out of it.
                if (null !== $package && !isset($packages[(string) $real]) && ($isLibrary || !self::holdsOneOf((string) $real, $projects))) {
                    $packages[(string) $real] = true;
                    $autoloads[] = $package;
                    foreach ($package->directories as $index => $path) {
                        $autoloaded[] = [$path, $package, $index, $isLibrary];
                    }

                    foreach ($package->files as $file) {
                        $named[(string) realpath($file)] ??= $file;
                    }
                }

                continue;
            }

            // The project's own paths say what is read of it. An installed
            // package that holds it is read around it.
            if ($linked && ($isLibrary ? \in_array($real, $projects, true) : self::holdsOneOf((string) $real, $projects))) {
                continue;
            }

            if (null !== $package && $package->excludes($directory, $index)) {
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
                        $whole[] = [$path, $told];
                    } else {
                        $autoloaded[] = [$path, $package, $index, $isLibrary];
                    }
                } elseif ($isPhp($path) && is_file($path) && !(null !== $package && $package->excludes($path, $index))) {
                    $listed[] = $path;

                    yield $told && !($loaded ??= new AutoloadedFiles($autoloads))->has($path) => $path;
                }
            }
        }

        foreach (self::notListed($named, $listed) as $file) {
            yield false => $file;
        }
    }

    /**
     * Whether a directory holds what Composer installs: the list of the
     * packages it installed there.
     */
    public static function isComposerInstallation(string $directory): bool
    {
        return is_file($directory.'/composer/installed.json');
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
}
