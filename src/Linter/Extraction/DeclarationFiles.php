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
 * that cannot be read is passed over, and a symlinked directory (a package
 * Composer links from a path repository) is followed, each real directory
 * once, so a symlink loop ends. A path that is a file is given as is.
 *
 * A linked package gives what Composer autoloads from it, as from any
 * dependency: the paths of the "autoload" of its composer.json, without
 * what "exclude-from-classmap" leaves out; its "autoload-dev" and the rest
 * of the working copy are not read. A linked directory with no
 * composer.json that is a JSON object is read whole. Either way, the
 * Composer installations a linked directory holds (its vendor/, the vendor/
 * of a tool it installs apart) are what it is developed with: the
 * application installs its dependencies in its own vendor/, so they are not
 * read. One that a package installed in vendor/ ships is read, as that
 * package's code loads it. Every directory reached without a link is walked
 * before those reached through one, so a directory both reach is read
 * whichever comes first.
 *
 * `regex lint` and the language server walk the libraries alike.
 *
 * @internal
 */
final class DeclarationFiles
{
    /**
     * The files are given as they are found, the files a linked package
     * names one by one last, each once.
     *
     * @param array<string>          $roots
     * @param array<string, true>    $skipped the real path of each directory not to enter
     * @param \Closure(string): bool $isPhp   whether a file found in a directory is read
     *
     * @return \Generator<int, string>
     */
    public static function walk(array $roots, array $skipped, \Closure $isPhp): \Generator
    {
        $listed = [];
        $visited = $skipped;
        $packages = [];
        $loaded = [];
        // Each directory reached without a link, with the real path it has
        // unless it is a link: a link, a junction on Windows as a symlink,
        // resolves elsewhere. Each path reached through one, with the
        // package whose autoload paths it is. Every root is walked before
        // any link is followed, so a link from one root does not keep a
        // later root from a directory it reaches directly.
        $direct = [];
        foreach ($roots as $root) {
            if (is_dir($root)) {
                $direct[] = [rtrim(Path::fromHost($root), '/'), null];
            } elseif (is_file($root)) {
                $listed[] = $root;

                yield $root;
            }
        }

        $direct = array_reverse($direct);
        $throughLink = [];
        while ([] !== $direct || [] !== $throughLink) {
            if ([] !== $direct) {
                [$directory, $unlinked] = array_pop($direct);
                $package = null;
                $linked = false;
            } else {
                [$directory, $package] = array_pop($throughLink);
                $unlinked = null;
                $linked = true;
            }

            $real = realpath($directory);
            if (null !== $unlinked && $real !== $unlinked) {
                if (false !== $real && !isset($packages[$real])) {
                    $packages[$real] = true;
                    $package = AutoloadPaths::of($directory);
                    foreach (null === $package ? [$directory] : $package->paths as $path) {
                        $throughLink[] = [$path, $package];
                    }
                    array_push($loaded, ...(null === $package ? [] : $package->files));
                }

                continue;
            }

            if ($linked && null !== $package && $package->excludes($directory)) {
                continue;
            }

            if ($linked && false !== $real && is_file($directory)) {
                $loaded[] = $directory;

                continue;
            }

            $entries = false === $real || isset($visited[$real]) || ($linked && self::isComposerInstallation($directory)) ? false : @scandir($directory);
            if (false === $entries) {
                continue;
            }

            $visited[(string) $real] = true;
            $parent = rtrim((string) $real, \DIRECTORY_SEPARATOR);
            foreach ($entries as $entry) {
                $path = $directory.'/'.$entry;
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if (is_dir($path)) {
                    if ($linked) {
                        $throughLink[] = [$path, $package];
                    } else {
                        $direct[] = [$path, $parent.\DIRECTORY_SEPARATOR.$entry];
                    }
                } elseif ($isPhp($path) && is_file($path) && !($linked && null !== $package && $package->excludes($path))) {
                    $listed[] = $path;

                    yield $path;
                }
            }
        }

        yield from self::notListed($loaded, $listed);
    }

    /**
     * The files a linked package names one by one, those the walk did not
     * list already, each once.
     *
     * @param list<string> $loaded
     * @param list<string> $listed
     *
     * @return list<string>
     */
    private static function notListed(array $loaded, array $listed): array
    {
        if ([] === $loaded) {
            return [];
        }

        $seen = [];
        foreach ($listed as $file) {
            $seen[realpath($file) ?: $file] = true;
        }

        $files = [];
        foreach ($loaded as $file) {
            $real = realpath($file);
            if (false !== $real && is_file($real) && !isset($seen[$real])) {
                $seen[$real] = true;
                $files[] = $file;
            }
        }

        return $files;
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
