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

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Text\Path;

/**
 * What Composer autoloads from a package it installs, read from the
 * "autoload" section of the package's own composer.json: the psr-4 and
 * psr-0 directories, the classmap paths (a "*" in one matching any
 * directory name), the files, and what "exclude-from-classmap" leaves out.
 * "autoload-dev" is the package's own concern, and is read of the project
 * alone, which Composer installs for: a checkout that lints loads its tests.
 *
 * Each path is spelled below the package directory as given, with "/"; one
 * that leads out of the package, "../common", from where the package really
 * is, with no ".." left in it: a ".." after a link leaves the directory the
 * link leads to, but Windows takes it back by the text, and leaves the one
 * the link stands in.
 *
 * @internal
 */
final class AutoloadPaths
{
    /**
     * What "exclude-from-classmap" leaves out of each directory, null for
     * nothing, as Composer matches it; read on the first path asked about.
     *
     * @var array<int, string|null>
     */
    private array $excluded = [];

    /**
     * @param list<string>                              $directories the psr-4, psr-0 and classmap directories
     * @param list<string>                              $files       the files the autoloader loads on every run, and
     *                                                               those the class map names one by one; one may be
     *                                                               missing
     * @param bool                                      $silent      whether the composer.json names no path, and so
     *                                                               says nothing of what is loaded
     * @param list<array{'psr-4'|'psr-0', string}|null> $names       how the path of a file gives its class below each
     *                                                               directory, and what the class starts with; null
     *                                                               for a class map, whose files name any class
     * @param list<array{string, string}>               $exclusions  the paths "exclude-from-classmap" names, each up
     *                                                               to its first "*" and as a regex
     */
    private function __construct(
        public readonly array $directories,
        public readonly array $files,
        public readonly bool $silent,
        private readonly array $names,
        private readonly array $exclusions,
    ) {}

    /**
     * What the package in the directory autoloads; null when it has no
     * composer.json that is a JSON object, which says nothing about it.
     *
     * @param bool $isProject whether it is the project itself, and no package it installs or links
     */
    public static function of(string $package, bool $isProject = false): ?self
    {
        $manifest = $package.'/composer.json';
        $json = is_file($manifest) ? @file_get_contents($manifest) : false;
        if (false === $json) {
            return null;
        }

        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        // A list decodes to an array as an object does, and an empty one
        // as the empty object: what opens the document tells them apart.
        if (!\is_array($data) || !str_starts_with(ltrim($json), '{')) {
            return null;
        }

        $package = rtrim($package, '/');
        $real = self::real($package);
        /** @var list<array{string, array{'psr-4'|'psr-0', string}|null}> $paths */
        $paths = [];
        $lists = ['classmap' => [], 'files' => [], 'exclude-from-classmap' => []];
        foreach ($isProject ? ['autoload', 'autoload-dev'] : ['autoload'] as $section) {
            $autoload = $data[$section] ?? null;
            $autoload = \is_array($autoload) ? $autoload : [];
            foreach (['psr-4', 'psr-0'] as $type) {
                $map = $autoload[$type] ?? null;
                foreach (\is_array($map) ? $map : [] as $prefix => $directories) {
                    foreach ((array) $directories as $directory) {
                        if (\is_string($directory)) {
                            $paths[] = [self::spelled($package, $real, $directory), [$type, (string) $prefix]];
                        }
                    }
                }
            }

            foreach (array_keys($lists) as $type) {
                $list = $autoload[$type] ?? null;
                array_push($lists[$type], ...array_values(array_filter(\is_array($list) ? $list : [], \is_string(...))));
            }
        }

        foreach ($lists['classmap'] as $path) {
            // Composer scans the directories a "*" matches, and none of the
            // files beside them; it stops where only files match, which are
            // then what the composer.json means.
            $named = self::spelled($package, $real, $path);
            foreach (str_contains($path, '*') ? (glob($named, \GLOB_ONLYDIR) ?: glob($named) ?: []) : [$named] as $directory) {
                $paths[] = [$directory, null];
            }
        }

        $files = [];
        foreach ($lists['files'] as $file) {
            $files[] = self::spelled($package, $real, $file);
        }

        // As Composer reads them: "**" spans directories, "*" stays in one,
        // and a pattern leaves out what it names and all below it, where
        // its path leads from the package as given or from the real one.
        $exclusions = [];
        foreach ($lists['exclude-from-classmap'] as $pattern) {
            foreach (array_unique([$package, $real]) as $root) {
                [$from, $relative] = self::placed($root, $real, $pattern);
                $from = rtrim($from, '/').'/';
                $exclusions[] = [
                    $from.substr($relative, 0, strcspn($relative, '*')),
                    preg_quote($from, '{').strtr(preg_quote($relative, '{'), ['\*\*' => '.+?', '\*' => '[^/]+?']),
                ];
            }
        }

        // The autoloader loads its files whatever the exclusions say; they
        // leave out one the class map names.
        $directories = [];
        $names = [];
        foreach ($paths as [$path, $name]) {
            if (!is_file($path)) {
                $directories[] = $path;
                $names[] = $name;
            } elseif (!self::isLeftOut(self::exclusionsBelow($path, $exclusions), $path)) {
                $files[] = $path;
            }
        }

        return new self($directories, $files, [] === $lists['classmap'] && [] === $paths && [] === $files, $names, $exclusions);
    }

    /**
     * Whether "exclude-from-classmap" leaves out a file or a directory below
     * one of the directories, as spelled or where it really is.
     *
     * @param int $index the index of the directory
     */
    public function excludes(string $path, int $index): bool
    {
        if (!\array_key_exists($index, $this->excluded)) {
            $this->excluded[$index] = self::exclusionsBelow($this->directories[$index], $this->exclusions);
        }

        return self::isLeftOut($this->excluded[$index], $path);
    }

    /**
     * Whether the package autoloads the file found below one of its
     * directories. Every file there counts, the classes it declares unread:
     * one that breaks psr-4 or psr-0 counts too, where Composer skips it.
     * But one a link leads to counts below such a directory by the class its
     * path gives, as the link may lead to the working copy of another
     * package, whose tests are not loaded by it.
     *
     * @param int                             $index   the index of the directory
     * @param string                          $below   the path of the file from there, starting with "/"
     * @param (\Closure(): list<string>)|null $classes the classes the file declares, asked for where a link below the
     *                                                 directory leads to it; null where none does
     */
    public function loads(int $index, string $below, ?\Closure $classes): bool
    {
        $name = $this->names[$index];

        return !$this->excludes(rtrim($this->directories[$index], '/').$below, $index)
            && (null === $classes || null === $name || self::holdsItsClass($classes(), $below, ...$name));
    }

    /**
     * Whether the class the path of a file gives is among those it declares,
     * as Composer asks it of a file of a psr-4 or psr-0 directory.
     *
     * @param list<string>    $classes
     * @param 'psr-4'|'psr-0' $type
     * @param string          $prefix  what the names of the classes start with
     */
    private static function holdsItsClass(array $classes, string $below, string $type, string $prefix): bool
    {
        $below = substr($below, 1, (strrpos($below, '.') ?: \strlen($below)) - 1);
        foreach ($classes as $class) {
            $start = (int) strrpos('\\'.$class, '\\');
            $given = 'psr-4' === $type
                ? strtr(substr($class, \strlen($prefix)), '\\', '/')
                : strtr(substr($class, 0, $start), '\\', '/').strtr(substr($class, $start), '_', '/');
            if ($given === $below && str_starts_with($class, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the exclusions leave out below a directory, as one regex; null
     * for nothing. As Composer reads them, one that starts neither from the
     * directory nor from above it names nothing there, whatever a link
     * below the directory leads to.
     *
     * @param list<array{string, string}> $exclusions
     */
    private static function exclusionsBelow(string $directory, array $exclusions): ?string
    {
        $patterns = [];
        foreach ([] === $exclusions ? [] : array_unique([$directory, self::real($directory)]) as $path) {
            foreach ($exclusions as [$start, $pattern]) {
                if (str_starts_with($start, $path) || str_starts_with($path, $start)) {
                    $patterns[$pattern] = true;
                }
            }
        }

        return [] === $patterns ? null : '{^(?:'.implode('|', array_keys($patterns)).')(?:$|/)}';
    }

    /**
     * Whether the exclusions, null for none, match the path or the real one.
     */
    private static function isLeftOut(?string $excluded, string $path): bool
    {
        return null !== $excluded && (1 === LibraryPcre::match($excluded, $path) || 1 === LibraryPcre::match($excluded, self::real($path)));
    }

    /**
     * The path below the package as given, the package itself for "" or
     * ".", or where it leads out of it.
     *
     * @param string $real the real path of the package
     */
    private static function spelled(string $package, string $real, string $path): string
    {
        [$from, $relative] = self::placed($package, $real, $path);

        return '' === $relative ? $from : rtrim($from, '/').'/'.$relative;
    }

    /**
     * The directory a path starts from, and the path from there with one
     * "/" between its names, as Composer spells it, without the "." in it,
     * the directories a ".." leaves again, nor the "/" that bound it. It
     * starts from the package as given, or from the directory above the
     * real one a ".." leads out to.
     *
     * @return array{string, string}
     */
    private static function placed(string $package, string $real, string $path): array
    {
        $names = [];
        $above = 0;
        foreach (explode('/', strtr($path, '\\', '/')) as $name) {
            if ('..' === $name) {
                if (null === array_pop($names)) {
                    $above++;
                }
            } elseif ('' !== $name && '.' !== $name) {
                $names[] = $name;
            }
        }

        return [$above > 0 ? Path::fromHost(\dirname($real, $above)) : $package, implode('/', $names)];
    }

    /**
     * The path with every link resolved, spelled with "/"; as given where
     * there is nothing.
     */
    private static function real(string $path): string
    {
        $real = realpath($path);

        return false === $real ? $path : Path::fromHost($real);
    }
}
