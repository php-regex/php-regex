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
 * "autoload-dev" is the package's own concern, and is not read.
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
     * @param list<string>        $directories the psr-4, psr-0 and classmap directories
     * @param list<string>        $files       the files the autoloader loads on every run, and those the class
     *                                         map names one by one; one may be missing
     * @param bool                $silent      whether the composer.json names no path, and so says nothing of what
     *                                         is loaded
     * @param list<string>        $roots       the real path of each directory
     * @param array<string, true> $named       the real path of each file
     * @param string|null         $excluded    what "exclude-from-classmap" leaves out, as Composer matches it
     */
    private function __construct(
        public readonly array $directories,
        public readonly array $files,
        public readonly bool $silent,
        private readonly array $roots,
        private readonly array $named,
        private readonly ?string $excluded,
    ) {}

    /**
     * What the package in the directory autoloads; null when it has no
     * composer.json that is a JSON object, which says nothing about it.
     */
    public static function of(string $package): ?self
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
        $autoload = $data['autoload'] ?? null;
        $autoload = \is_array($autoload) ? $autoload : [];
        $paths = [];
        foreach (['psr-4', 'psr-0'] as $type) {
            $map = $autoload[$type] ?? null;
            foreach (\is_array($map) ? $map : [] as $directories) {
                foreach ((array) $directories as $directory) {
                    if (\is_string($directory)) {
                        $paths[] = self::spelled($package, $real, $directory);
                    }
                }
            }
        }

        $lists = [];
        foreach (['classmap', 'files', 'exclude-from-classmap'] as $type) {
            $list = $autoload[$type] ?? null;
            $lists[$type] = array_filter(\is_array($list) ? $list : [], \is_string(...));
        }

        foreach ($lists['classmap'] as $path) {
            if (str_contains($path, '*')) {
                array_push($paths, ...(glob(self::spelled($package, $real, $path)) ?: []));
            } else {
                $paths[] = self::spelled($package, $real, $path);
            }
        }

        $files = [];
        foreach ($lists['files'] as $file) {
            $files[] = self::spelled($package, $real, $file);
        }

        // As Composer reads them: "**" spans directories, "*" stays in one,
        // and a pattern leaves out what it names and all below it, where
        // its path leads from the package as given or from the real one.
        $excluded = [];
        foreach ($lists['exclude-from-classmap'] as $pattern) {
            foreach (array_unique([$package, $real]) as $root) {
                [$from, $relative] = self::placed($root, $real, $pattern);
                $excluded[] = preg_quote(rtrim($from, '/'), '{').'/'.strtr(preg_quote($relative, '{'), ['\*\*' => '.+?', '\*' => '[^/]+?']);
            }
        }

        // The autoloader loads its files whatever the exclusions say; they
        // leave out one the class map names.
        $excluded = [] === $excluded ? null : '{^(?:'.implode('|', $excluded).')(?:$|/)}';
        $directories = [];
        foreach ($paths as $path) {
            if (!is_file($path)) {
                $directories[] = $path;
            } elseif (!self::isLeftOut($excluded, $path)) {
                $files[] = $path;
            }
        }

        return new self(
            $directories,
            $files,
            [] === $lists['classmap'] && [] === $paths && [] === $files,
            array_map(self::real(...), $directories),
            array_fill_keys(array_map(self::real(...), $files), true),
            $excluded,
        );
    }

    /**
     * Whether "exclude-from-classmap" leaves out the file or the directory,
     * as spelled or where it really is.
     */
    public function excludes(string $path): bool
    {
        return self::isLeftOut($this->excluded, $path);
    }

    /**
     * Whether the package autoloads the file, wherever its paths lead: one
     * out of the package, or back into it from outside, is compared where
     * it really is.
     *
     * @param string $file its real path
     */
    public function covers(string $file): bool
    {
        $file = Path::fromHost($file);
        if (isset($this->named[$file])) {
            return true;
        }

        foreach ($this->roots as $index => $root) {
            $root = rtrim($root, '/');
            if (str_starts_with($file, $root.'/') && !$this->excludes(rtrim($this->directories[$index], '/').substr($file, \strlen($root)))) {
                return true;
            }
        }

        return false;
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
