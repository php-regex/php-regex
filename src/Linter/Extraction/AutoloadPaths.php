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

/**
 * What Composer autoloads from a package it installs, read from the
 * "autoload" section of the package's own composer.json: the psr-4 and
 * psr-0 directories, the classmap paths (a "*" in one matching any
 * directory name), the files, and what "exclude-from-classmap" leaves out.
 * "autoload-dev" is the package's own concern, and is not read.
 *
 * Each path is spelled below the package directory as given, with "/".
 *
 * @internal
 */
final class AutoloadPaths
{
    /**
     * @param list<string> $paths    the psr-4, psr-0 and classmap paths: directories walked, files read
     * @param list<string> $files    the files the autoloader loads on every run
     * @param string|null  $excluded what "exclude-from-classmap" leaves out, as Composer matches it
     */
    private function __construct(
        public readonly array $paths,
        public readonly array $files,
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

        $autoload = $data['autoload'] ?? null;
        $autoload = \is_array($autoload) ? $autoload : [];
        $paths = [];
        foreach (['psr-4', 'psr-0'] as $type) {
            $map = $autoload[$type] ?? null;
            foreach (\is_array($map) ? $map : [] as $directories) {
                foreach ((array) $directories as $directory) {
                    if (\is_string($directory)) {
                        $paths[] = self::below($package, $directory);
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
                array_push($paths, ...(glob(self::below($package, $path)) ?: []));
            } else {
                $paths[] = self::below($package, $path);
            }
        }

        $files = [];
        foreach ($lists['files'] as $file) {
            $files[] = self::below($package, $file);
        }

        // As Composer reads them: "**" spans directories, "*" stays in one,
        // and a pattern leaves out what it names and all below it.
        $excluded = [];
        foreach ($lists['exclude-from-classmap'] as $pattern) {
            $quoted = preg_quote(self::relative($pattern), '{');
            $excluded[] = strtr($quoted, ['\*\*' => '.+?', '\*' => '[^/]+?']);
        }

        return new self(
            $paths,
            $files,
            [] === $excluded ? null : '{^'.preg_quote(rtrim($package, '/'), '{').'/(?:'.implode('|', $excluded).')(?:$|/)}',
        );
    }

    /**
     * Whether "exclude-from-classmap" leaves out the file or the directory.
     */
    public function excludes(string $path): bool
    {
        return null !== $this->excluded && 1 === LibraryPcre::match($this->excluded, $path);
    }

    /**
     * Whether one of the paths of the package gives the file, spelled below
     * the package directory as given. One of its files is loaded whatever
     * this says: "exclude-from-classmap" leaves out none of them.
     */
    public function covers(string $file): bool
    {
        if ($this->excludes($file)) {
            return false;
        }

        foreach ($this->paths as $path) {
            if ($file === $path || str_starts_with($file, $path.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The path below the package, the package itself for "" or ".".
     */
    private static function below(string $package, string $path): string
    {
        $relative = self::relative($path);

        return '' === $relative ? rtrim($package, '/') : rtrim($package, '/').'/'.$relative;
    }

    /**
     * The path with one "/" between its names, as Composer spells it,
     * without the "." in it, the directories a ".." leaves again, nor the
     * "/" that bound it: a ".." is left where it leads out of the package.
     */
    private static function relative(string $path): string
    {
        $names = [];
        foreach (explode('/', strtr($path, '\\', '/')) as $name) {
            if ('..' === $name && [] !== $names && '..' !== $names[\count($names) - 1]) {
                array_pop($names);
            } elseif ('' !== $name && '.' !== $name) {
                $names[] = $name;
            }
        }

        return implode('/', $names);
    }
}
