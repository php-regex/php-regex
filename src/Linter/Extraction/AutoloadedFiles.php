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
 * The files several composer.json files autoload, as Composer finds them: it
 * scans each directory they name, follows the links below it, and knows a
 * file by the path that led there. The same file may be reached by several
 * paths, its real one and one for each link above it, and is autoloaded when
 * one of them is.
 *
 * A file is looked for through the directories above it, in one map of the
 * directories every composer.json names: what it costs does not grow with
 * their number.
 *
 * @internal
 */
final class AutoloadedFiles
{
    /**
     * The most paths a file is looked for by, those through the fewest links
     * first: where packages link one another, as in a node_modules/
     * directory, the paths to one of them multiply at each link.
     */
    private const MOST_PATHS = 100;

    /**
     * @var array<string, list<array{AutoloadPaths, int}>> by the real path of each directory named, those that name
     *                                                     it, with its index there
     */
    private array $roots = [];

    /**
     * @var array<string, true> the real path of each file named
     */
    private array $named = [];

    /**
     * @var array<string, list<string>> by the real path of a directory or a file, the links that lead to it, each
     *                                  spelled from the real path of the directory it stands in
     */
    private array $links = [];

    /**
     * @param array<AutoloadPaths> $packages
     */
    public function __construct(array $packages)
    {
        foreach ($packages as $package) {
            foreach ($package->directories as $index => $directory) {
                $real = realpath($directory);
                if (false !== $real) {
                    $this->roots[self::spelled($real)][] = [$package, $index];
                }
            }

            foreach ($package->files as $file) {
                $real = realpath($file);
                if (false !== $real) {
                    $this->named[self::spelled($real)] = true;
                }
            }
        }

        $this->findLinks(array_keys($this->roots));
    }

    /**
     * Whether one of the composer.json files autoloads the file, whatever
     * path it is given by. One with more paths than are followed counts as
     * loaded, as a file does where nothing says what is.
     */
    public function has(string $file): bool
    {
        $real = self::spelled((string) realpath($file));
        if (isset($this->named[$real])) {
            return true;
        }

        // Read once, on the first path that asks for them.
        $read = null;
        $classes = static function () use ($real, &$read): array {
            return $read ??= PatternAttributeScanner::classes($real);
        };

        // Each path goes through a link once, so a loop of links ends.
        $paths = [[$real, []]];
        for ($i = 0; isset($paths[$i]) && $i < self::MOST_PATHS; $i++) {
            [$path, $followed] = $paths[$i];
            for ($end = \strlen($path); false !== $end; $end = strrpos(substr($path, 0, $end), '/')) {
                $directory = substr($path, 0, $end);
                foreach ($this->roots[$directory] ?? [] as [$package, $index]) {
                    if ($package->loads($index, substr($path, $end), $i > 0 ? $classes : null)) {
                        return true;
                    }
                }

                foreach ($this->links[$directory] ?? [] as $link) {
                    if (!isset($followed[$link])) {
                        $paths[] = [$link.substr($path, $end), $followed + [$link => true]];
                    }
                }
            }
        }

        return isset($paths[self::MOST_PATHS]);
    }

    /**
     * Reads the links below the directories, and below those they lead to,
     * each real directory once: not in a hidden one, which the scan of
     * Composer passes over, nor in what Composer installed.
     *
     * @param list<string> $directories
     */
    private function findLinks(array $directories): void
    {
        $visited = [];
        while (null !== $directory = array_pop($directories)) {
            if (isset($visited[$directory])) {
                continue;
            }

            $visited[$directory] = true;
            foreach (@scandir($directory.'/') ?: [] as $entry) {
                $path = $directory.'/'.$entry;
                if (str_starts_with($entry, '.')) {
                    continue;
                }

                if (is_dir($path)) {
                    $real = self::spelled((string) realpath($path));
                    if ($real !== $path) {
                        $this->links[$real][] = $path;
                    }
                    if (!DeclarationFiles::isComposerInstallation($path)) {
                        $directories[] = $real;
                    }
                } elseif (is_link($path) && is_file($path)) {
                    $this->links[self::spelled((string) realpath($path))][] = $path;
                }
            }
        }
    }

    /**
     * A real path with "/", and none at its end.
     */
    private static function spelled(string $real): string
    {
        return rtrim(Path::fromHost($real), '/');
    }
}
