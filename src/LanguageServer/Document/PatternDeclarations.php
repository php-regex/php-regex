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

namespace PHPRegex\LanguageServer\Document;

use PHPRegex\Linter\Extraction\DeclarationFiles;
use PHPRegex\Linter\Extraction\MemoryBudget;
use PHPRegex\Linter\Extraction\PatternAttributeScanner;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\ProjectConstants;
use PHPRegex\Linter\Extraction\ValueExpr;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Path;

/**
 * The functions and static methods that declare a parameter with
 * #[RegexPattern], or PhpStorm's #[Language('RegExp')]: their calls hold a
 * pattern at that argument.
 *
 * They are read from the PHP files of the workspace, under its "paths" and
 * out of its "exclude" entries, as `regex lint` reads them, from the
 * libraries of vendor/, whatever "exclude" says, and from the open
 * documents: an open document stands for its file until it is closed, saved
 * or not. A declaration of the project wins over a library's of the same
 * function. The libraries are read once, and again when a file of theirs
 * changes or Composer installs others.
 *
 * The same sources tell which namespaced functions are named as a global
 * pattern function: an unqualified call in their namespace reaches them,
 * and is not read; and which class constants and enum cases a call may
 * name from another file, `preg_match(Patterns::RE, $s)`, as `regex lint`
 * reads them.
 *
 * @phpstan-import-type Contribution from ProjectConstants
 *
 * @internal
 */
final class PatternDeclarations
{
    /**
     * The PHP files the workspace scan reads at most.
     */
    public const FILE_LIMIT = 20000;

    /**
     * The manifest of the packages Composer installed, under the library
     * directory: when it changes, the libraries are read again.
     */
    public const MANIFEST_SUFFIX = '/composer/installed.json';

    private const TEMPLATE_SUFFIXES = ['.tpl.php', '.blade.php', '.twig.php'];

    /**
     * @var array<string, list<string>> path => specs, from the disk
     */
    private array $files = [];

    /**
     * @var array<string, list<string>> path => specs, from the libraries on the disk
     */
    private array $libraries = [];

    /**
     * @var array<string, list<string>> path (or URI, for a document with no file) => specs
     */
    private array $documents = [];

    /**
     * The libraries' directory, vendor/, once read.
     */
    private ?string $libraryDirectory = null;

    private ?string $root = null;

    /**
     * @var list<string>
     */
    private array $bases = [];

    /**
     * @var list<string>
     */
    private array $exclude = [];

    /**
     * @var array{functions: array<string, int>, methods: array<string, int>}|null
     */
    private ?array $index = null;

    /**
     * @var list<string>|null
     */
    private ?array $specs = null;

    /**
     * @var array<string, true> every PHP file of the workspace scan
     */
    private array $workspacePaths = [];

    /**
     * @var array<string, true> every PHP file of the libraries' scan
     */
    private array $libraryPaths = [];

    /**
     * @var array<string, string> path (or URI) => text, of the open documents
     */
    private array $texts = [];

    /**
     * The global function names the files were last read for, the
     * namespaced functions of those names shadowing them; null until read.
     *
     * @var array<string, true>|null
     */
    private ?array $plainNames = null;

    /**
     * The namespaced functions named as the global ones read for, by path,
     * from the disk; a file declaring none has no entry.
     *
     * @var array<string, list<string>>
     */
    private array $plainFiles = [];

    /**
     * The namespaced functions named as the global ones read for, by path
     * (or URI), of the open documents.
     *
     * @var array<string, list<string>>
     */
    private array $plainDocuments = [];

    /**
     * The functions a workspace file or an open document declares in a
     * namespace under the name of a native one, preg_match() say, by path
     * (or URI). A file declaring none has no entry; a document always has
     * one, as it stands for its file whatever the file says since.
     *
     * @var array{files: array<string, list<string>>, documents: array<string, list<string>>}
     */
    private array $ownNatives = ['files' => [], 'documents' => []];

    /**
     * The functions, under no condition, and the class ("app\text::") of
     * the name of the file, a workspace file or an open document declares
     * under the name of one a library marks a parameter of, marked or not,
     * by path (or URI): a call reaches them before the library's. A file
     * declaring none has no entry; a document always has one. They are read
     * for the short names of those functions and of those classes, null
     * until read.
     *
     * @var array{names: array{array<string, true>, array<string, true>}|null, files: array<string, list<string>>, documents: array<string, list<string>>}
     */
    private array $hiding = ['names' => null, 'files' => [], 'documents' => []];

    /**
     * @var list<string> the configured global pattern functions, lowercase
     */
    private array $customGlobals = [];

    /**
     * The constants each file declares, by path: the workspace's, the
     * libraries', the open documents' (by path, or URI for a document with
     * no file); a file declaring none has no entry.
     *
     * @var array<string, Contribution>
     */
    private array $constantFiles = [];

    /**
     * @var array<string, Contribution>
     */
    private array $constantLibraries = [];

    /**
     * @var array<string, Contribution>
     */
    private array $constantDocuments = [];

    /**
     * What each contribution above says, its offsets left out: an edit that
     * moves a constant along its line changes no pattern a call reads, and
     * reads no document again.
     *
     * @var array{files: array<string, string>, libraries: array<string, string>, documents: array<string, string>}
     */
    private array $constantPrints = ['files' => [], 'libraries' => [], 'documents' => []];

    private ?ProjectConstants $constants = null;

    public function __construct(private readonly int $fileLimit = self::FILE_LIMIT) {}

    /**
     * Reads the PHP files under $paths (relative to $root, or absolute) for
     * declarations, but those under an $exclude entry (relative to $root) or
     * a template. False when the scan stopped at the file limit.
     *
     * @param list<string> $paths
     * @param list<string> $exclude
     */
    public function scanWorkspace(string $root, array $paths, array $exclude): bool
    {
        $this->root = rtrim(self::normalize($root), '/');
        $this->exclude = array_values(array_filter(array_map(static fn (string $entry): string => trim(self::normalize($entry), '/'), $exclude), static fn (string $entry): bool => '' !== $entry));
        $this->bases = [];
        foreach ($paths as $path) {
            $path = self::normalize($path);
            // "." and "./src" name the root and its src/ as the editor's URIs do.
            $base = (self::isAbsolute($path) ? $path : $this->root.'/'.$path).'/';
            while (str_contains($base, '/./')) {
                $base = str_replace('/./', '/', $base);
            }
            $this->bases[] = rtrim($base, '/');
        }

        $this->files = [];
        $this->workspacePaths = [];
        $this->ownNatives['files'] = [];
        $this->constantFiles = [];
        $this->constantPrints['files'] = [];
        $this->forgetIndex();
        $this->plainNames = null;
        $this->hiding['names'] = null;
        $read = 0;
        foreach ($this->bases as $base) {
            foreach ($this->phpFiles($base) as $file) {
                if (++$read > $this->fileLimit) {
                    return false;
                }

                $this->workspacePaths[$file] = true;
                $content = self::contentOf($file);
                $specs = null === $content ? [] : self::scan($content);
                if ([] !== $specs) {
                    $this->files[$file] = $specs;
                }

                $this->keepConstants('files', $file, $content);
                $this->keepOwnNatives('files', $file, $content);
            }
        }

        return true;
    }

    /**
     * Reads the PHP files under the libraries' directory, vendor/, for
     * declarations, as `regex lint` reads them: a symlinked package is
     * followed, each real directory once, and gives what Composer
     * autoloads from it, not its whole working copy. What they hold is
     * never diagnosed. False when the scan stopped at the file limit.
     */
    public function scanLibraries(string $directory): bool
    {
        $directory = rtrim(self::normalize($directory), '/');
        $this->libraryDirectory = $directory;
        $this->libraries = [];
        $this->libraryPaths = [];
        $this->constantLibraries = [];
        $this->constantPrints['libraries'] = [];
        $this->forgetIndex();
        $this->plainNames = null;

        $read = 0;
        foreach (DeclarationFiles::walk([$directory], [], $this->isPhpFile(...), [$directory]) as $path) {
            if (++$read > $this->fileLimit) {
                return false;
            }

            $path = self::normalize($path);
            $this->libraryPaths[$path] = true;
            $content = self::contentOf($path);
            $specs = null === $content ? [] : self::scan($content);
            if ([] !== $specs) {
                $this->libraries[$path] = $specs;
            }

            $this->keepConstants('libraries', $path, $content);
        }

        return true;
    }

    /**
     * Whether a path lies in the libraries' directory: a document there is
     * a library's, which the server reads declarations from and never
     * diagnoses.
     */
    public function isLibrary(string $path): bool
    {
        return null !== $this->libraryDirectory && str_starts_with(self::normalize($path), $this->libraryDirectory.'/');
    }

    /**
     * Reads one file of the workspace again, from $content when given (the
     * text an editor saved), else from the disk. A file outside the
     * workspace is passed over. Whether the declarations changed.
     */
    public function readFile(string $path, ?string $content = null): bool
    {
        $path = self::normalize($path);
        if ($this->isLibraryManifest($path)) {
            return $this->rescanLibraries();
        }

        $library = $this->isLibrary($path);
        $workspace = $this->inWorkspace($path);
        if (!$library && !$workspace) {
            return false;
        }

        // A library file is read again where the scan read it, whatever its
        // suffix: a linked package gives what Composer autoloads from it,
        // and the rest of its working copy stays out as the scan left it.
        if ($library && !isset($this->libraryPaths[$path]) && (!$this->isPhpFile($path) || (!$workspace && $this->inALinkedPackage($path)))) {
            return false;
        }

        $before = $this->snapshot();
        $content ??= self::contentOf($path);
        $specs = null === $content ? [] : self::scan($content);
        if ($library) {
            $this->libraryPaths[$path] = true;
            $this->libraries[$path] = $specs;
            if ([] === $specs) {
                unset($this->libraries[$path]);
            }

            $this->keepConstants('libraries', $path, $content);
        }

        // A vendor subtree the workspace's regex.json names among its
        // paths is workspace as well as library: both stores carry it,
        // and both must hear the change.
        if ($workspace) {
            $this->workspacePaths[$path] = true;
            $this->files[$path] = $specs;
            if ([] === $specs) {
                unset($this->files[$path]);
            }

            $this->keepConstants('files', $path, $content);
            $this->keepOwnNatives('files', $path, $content);
            $this->keepHiding('files', $path, $content);
        }

        if (null !== $this->plainNames && [] !== $this->plainNames) {
            $this->plainFiles[$path] = PatternAttributeScanner::namespacedFunctionsIn($content ?? '', $this->plainNames);
            if ([] === $this->plainFiles[$path]) {
                unset($this->plainFiles[$path]);
            }
        }

        return $this->changedSince($before);
    }

    /**
     * Forgets a file deleted from the workspace. Whether the declarations
     * changed.
     */
    public function forgetFile(string $path): bool
    {
        $path = self::normalize($path);
        if ($this->isLibraryManifest($path)) {
            return $this->rescanLibraries();
        }

        $before = $this->snapshot();
        unset($this->files[$path], $this->libraries[$path], $this->workspacePaths[$path], $this->libraryPaths[$path], $this->plainFiles[$path], $this->ownNatives['files'][$path], $this->hiding['files'][$path], $this->constantFiles[$path], $this->constantLibraries[$path], $this->constantPrints['files'][$path], $this->constantPrints['libraries'][$path]);

        return $this->changedSince($before);
    }

    /**
     * Reads an open document, which stands for its file. Whether the
     * declarations changed.
     */
    public function readDocument(string $uri, string $content): bool
    {
        $before = $this->snapshot();
        $key = self::keyOf($uri);
        $this->documents[$key] = self::scan($content);
        $this->texts[$key] = $content;
        $this->keepConstants('documents', $key, $content);
        $this->keepOwnNatives('documents', $key, $content);
        $this->keepHiding('documents', $key, $content);
        if (null !== $this->plainNames && [] !== $this->plainNames) {
            $this->plainDocuments[$key] = PatternAttributeScanner::namespacedFunctionsIn($content, $this->plainNames);
        }

        return $this->changedSince($before);
    }

    /**
     * Hands a closed document back to its file on the disk. Whether the
     * declarations changed.
     */
    public function closeDocument(string $uri): bool
    {
        $before = $this->snapshot();
        $key = self::keyOf($uri);
        unset($this->documents[$key], $this->texts[$key], $this->plainDocuments[$key], $this->ownNatives['documents'][$key], $this->hiding['documents'][$key], $this->constantDocuments[$key], $this->constantPrints['documents'][$key]);

        return $this->changedSince($before);
    }

    /**
     * The namespaced functions named as a global pattern function, a
     * configured one or one the declarations mark: an unqualified call in
     * their namespace reaches them, not the global one, as `regex lint`
     * reads it. The files are read for them when the names change; an open
     * document stands for its file. With them, the functions a workspace
     * file declares under the name of a native one, its own.
     *
     * @param array<string> $customGlobals the configured global pattern functions
     *
     * @return list<string>
     */
    public function plainFunctions(array $customGlobals): array
    {
        $this->customGlobals = self::lowercaseSorted($customGlobals);
        $own = $this->mergedOwnNatives();
        $names = array_fill_keys($this->globalNames(), true);
        if ([] === $names) {
            return $own;
        }

        if ($names !== $this->plainNames) {
            $this->plainNames = $names;
            $this->plainFiles = [];
            foreach (array_keys($this->workspacePaths + $this->libraryPaths) as $path) {
                $functions = PatternAttributeScanner::namespacedFunctions([$path], $names);
                if ([] !== $functions) {
                    $this->plainFiles[$path] = $functions;
                }
            }
            $this->plainDocuments = [];
            foreach ($this->texts as $key => $text) {
                $this->plainDocuments[$key] = PatternAttributeScanner::namespacedFunctionsIn($text, $names);
            }
        }

        return self::lowercaseSorted([...$this->mergedPlain() ?? [], ...$own]);
    }

    public function isEmpty(): bool
    {
        $index = $this->index();

        return [] === $index['functions'] && [] === $index['methods'];
    }

    /**
     * The declarations in force, as #[RegexPattern] specs naming the
     * parameter each marks ("App\grep#1$regex"), sorted.
     *
     * @return list<string>
     */
    public function specs(): array
    {
        return $this->specs ??= $this->current();
    }

    /**
     * The zero-based position of the pattern argument of a function, by its
     * fully qualified name; null when it declares none.
     */
    public function functionArgument(string $name): ?int
    {
        return $this->index()['functions'][Ascii::lower(ltrim($name, '\\'))] ?? null;
    }

    /**
     * The zero-based position of the pattern argument of a static method, by
     * its fully qualified class; null when it declares none.
     */
    public function methodArgument(string $class, string $method): ?int
    {
        return $this->index()['methods'][Ascii::lower(ltrim($class, '\\').'::'.$method)] ?? null;
    }

    /**
     * The class constants and the enum cases of the workspace and of its
     * libraries, an open document standing for its file, as `regex lint`
     * reads them before the patterns.
     */
    public function constants(): ProjectConstants
    {
        if (null !== $this->constants) {
            return $this->constants;
        }

        $own = array_filter($this->constantDocuments, $this->isOwn(...), \ARRAY_FILTER_USE_KEY);

        return $this->constants = ProjectConstants::of(
            array_values(array_diff_key($this->constantFiles, $this->constantDocuments) + $own),
            array_values(array_diff_key($this->constantLibraries, $this->constantDocuments) + array_diff_key($this->constantDocuments, $own)),
        );
    }

    /**
     * A path as the workspace names it, from its root: "src/Patterns.php".
     */
    public function displayPath(string $path): string
    {
        $path = self::normalize($path);

        return null !== $this->root && str_starts_with($path, $this->root.'/') ? substr($path, \strlen($this->root) + 1) : $path;
    }

    /**
     * The local path a file:// URI names; null for another scheme.
     */
    public static function pathOf(string $uri): ?string
    {
        if (!str_starts_with($uri, 'file://')) {
            return null;
        }

        // parse_url() reads file:///C:/project as C:/project, and the
        // file:///c%3A/project an editor sends for a Windows path as
        // /c:/project once decoded: the slash before the drive goes.
        $path = rawurldecode((string) parse_url($uri, \PHP_URL_PATH));

        return \strlen($path) >= 4 && '/' === $path[0] && ':' === $path[2] && '/' === $path[3] && Ascii::isAlpha($path[1]) ? substr($path, 1) : $path;
    }

    /**
     * What names a document among the files: its path, or its URI when it
     * has none. A literal read from another file names that file so.
     */
    public static function keyOf(string $uri): string
    {
        $path = self::pathOf($uri);

        return null === $path ? $uri : self::normalize($path);
    }

    /**
     * Whether a path is one of the workspace's configured PHP files — the
     * ones the editor's events keep fresh even under vendor/, where a
     * subtree the workspace's regex.json names among its paths is
     * workspace, not library.
     */
    public function readsWorkspacePath(string $path): bool
    {
        return $this->inWorkspace($path);
    }

    /**
     * Whether a library path is reached through a linked directory: a
     * directory between it and the libraries' directory whose real path is
     * not under its parent's, as a link, or a junction on Windows, resolves.
     */
    private function inALinkedPackage(string $path): bool
    {
        $root = (string) $this->libraryDirectory;
        for ($directory = \dirname($path); str_starts_with($directory, $root.'/'); $directory = \dirname($directory)) {
            $real = realpath($directory);
            $parent = realpath(\dirname($directory));
            if (false !== $real && false !== $parent && $real !== rtrim($parent, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.basename($directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function scan(string $content): array
    {
        // The workspace scan's filter: a text holding neither "RegexPattern"
        // nor PhpStorm's "RegExp", whatever its imports, declares nothing;
        // nor does one without an attribute. A library's dictionary of
        // function names may say "regexp" a thousand times.
        if (!str_contains($content, '#[') || !str_contains(Ascii::lower($content), 'regexp')) {
            return [];
        }

        return array_values(array_unique(PatternAttributeScanner::scan($content)));
    }

    /**
     * The text of a file on the disk; null for one too large to tokenize in
     * the memory left, or that cannot be read, which declares nothing.
     */
    private static function contentOf(string $path): ?string
    {
        $size = @filesize($path);
        $content = false !== $size && MemoryBudget::allowsSize($size, MemoryBudget::TOKENIZE_FACTOR) ? @file_get_contents($path) : false;

        return \is_string($content) ? $content : null;
    }

    /**
     * Keeps the functions a workspace file or a document declares in a
     * namespace under the name of a native one.
     *
     * @param 'files'|'documents' $store
     */
    private function keepOwnNatives(string $store, string $key, ?string $content): void
    {
        /** @var array<string, true>|null $natives */
        static $natives = null;
        $natives ??= array_fill_keys(PatternFunctionRegistry::native()->dropInFunctions(), true);
        $this->ownNatives[$store][$key] = null === $content ? [] : PatternAttributeScanner::namespacedFunctionsIn($content, $natives);
        if ('files' === $store && [] === $this->ownNatives['files'][$key]) {
            unset($this->ownNatives['files'][$key]);
        }
    }

    /**
     * Keeps the functions and the classes a workspace file or a document
     * declares under the names read for, once there are any.
     *
     * @param 'files'|'documents' $store
     */
    private function keepHiding(string $store, string $key, ?string $content): void
    {
        if (null === $this->hiding['names']) {
            return;
        }

        [$functions, $classes] = $this->hiding['names'];
        $declared = PatternAttributeScanner::declaredIn($content ?? '', $functions, $classes, $key);
        $this->hiding[$store][$key] = [...$declared['always'], ...array_map(static fn (string $class): string => $class.'::', $declared['classes'])];
        if ('files' === $store && [] === $this->hiding['files'][$key]) {
            unset($this->hiding['files'][$key]);
        }
    }

    /**
     * The functions the project declares under no condition, and the
     * classes in a file of their name, under the names of those the
     * libraries mark, as kept above, the open documents standing for their
     * files. The files are read for them when the names change.
     *
     * @param array<string, list<string>> $libraries the specs of the libraries
     *
     * @return array<string, true>
     */
    private function hidingDeclarations(array $libraries): array
    {
        $functions = [];
        $classes = [];
        foreach ($libraries as $specs) {
            foreach ($specs as $spec) {
                $name = self::declarationOf($spec);
                $short = substr($name, (int) strrpos('\\'.$name, '\\'));
                if (str_ends_with($short, '::')) {
                    $classes[] = substr($short, 0, -2);
                } else {
                    $functions[] = $short;
                }
            }
        }

        $names = [array_fill_keys(self::lowercaseSorted($functions), true), array_fill_keys(self::lowercaseSorted($classes), true)];
        if ($names !== $this->hiding['names']) {
            $this->hiding = ['names' => $names, 'files' => [], 'documents' => []];
            foreach (array_keys($this->workspacePaths) as $path) {
                $this->keepHiding('files', $path, self::contentOf($path));
            }
            foreach ($this->texts as $key => $text) {
                $this->keepHiding('documents', $key, $text);
            }
        }

        $hiding = [];
        foreach (array_diff_key($this->hiding['files'], $this->hiding['documents']) + $this->hiding['documents'] as $key => $declared) {
            if ($this->isOwn($key)) {
                $hiding += array_fill_keys($declared, true);
            }
        }

        return $hiding;
    }

    /**
     * Whether a file or a document is the project's: a library's is not,
     * unless the workspace lists its path among its own.
     */
    private function isOwn(string $key): bool
    {
        return !$this->isLibrary($key) || $this->inWorkspace($key);
    }

    /**
     * Keeps the constants a text declares, under its path in one of the
     * three stores, with the functions of a namespace it declares under
     * the name of one of PHP's and the constants of the define() calls
     * such a function may hide; a file declaring none leaves none, and a
     * document declaring none says so for its file, whatever the file
     * says since.
     *
     * @param 'files'|'libraries'|'documents' $store
     */
    private function keepConstants(string $store, string $path, ?string $content): void
    {
        $contribution = null === $content ? ProjectConstants::nothing() : ProjectConstants::scan($content, $path);
        if ([] === $contribution['classes'] && !isset($contribution['globals']) && !isset($contribution['functions']) && !isset($contribution['defines'])) {
            unset($this->constantPrints[$store][$path]);
            if ('files' === $store) {
                unset($this->constantFiles[$path]);
            } elseif ('libraries' === $store) {
                unset($this->constantLibraries[$path]);
            } else {
                $this->constantDocuments[$path] = $contribution;
            }

            return;
        }

        if ('files' === $store) {
            $this->constantFiles[$path] = $contribution;
        } elseif ('libraries' === $store) {
            $this->constantLibraries[$path] = $contribution;
        } else {
            $this->constantDocuments[$path] = $contribution;
        }

        $this->constantPrints[$store][$path] = md5(serialize([
            $contribution['classes'],
            array_map(static fn (array $constant): array => [self::shape($constant[0]), $constant[1]], $contribution['constants']),
            array_map(static fn (?ValueExpr $value): ?string => null === $value ? null : self::shape($value), $contribution['globals'] ?? []),
            $contribution['functions'] ?? [],
            array_map(static fn (array $defined): array => array_map(static fn (?ValueExpr $value): ?string => null === $value ? null : self::shape($value), $defined), $contribution['defines'] ?? []),
            $contribution['parents'] ?? [],
            $contribution['withheld'] ?? [],
        ]));
    }

    /**
     * What a value says, its offsets and columns left out.
     */
    private static function shape(ValueExpr $value): string
    {
        return serialize([
            $value->kind,
            $value->value,
            $value->line,
            $value->class,
            $value->lateStatic,
            $value->names,
            $value->scope,
            $value->written,
            $value->file,
            $value->integer,
            $value->quoted,
            $value->delimiter,
            $value->calls,
            null === $value->guard ? null : serialize($value->guard),
            array_map(self::shape(...), $value->parts),
            array_map(self::shape(...), $value->alternatives),
            array_map(static fn (array $item): array => [null === $item[0] ? null : self::shape($item[0]), self::shape($item[1])], $value->items),
        ]);
    }

    /**
     * @return iterable<string>
     */
    private function phpFiles(string $base): iterable
    {
        if (is_file($base)) {
            if ($this->isPhpFile($base)) {
                yield $base;
            }

            return;
        }

        if (!is_dir($base)) {
            return;
        }

        $directories = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            fn (\SplFileInfo $entry): bool => !$entry->isDir() || !$this->isExcluded(self::normalize($entry->getPathname()).'/'),
        );

        foreach (new \RecursiveIteratorIterator($directories, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile()) {
                $path = self::normalize($entry->getPathname());
                if ($this->isPhpFile($path) && !$this->isExcluded($path)) {
                    yield $path;
                }
            }
        }
    }

    private function inWorkspace(string $path): bool
    {
        if (null === $this->root || !$this->isPhpFile($path) || $this->isExcluded($path)) {
            return false;
        }

        foreach ($this->bases as $base) {
            if ($path === $base || str_starts_with($path, $base.'/')) {
                return true;
            }
        }

        return false;
    }

    private function isPhpFile(string $path): bool
    {
        if (!str_ends_with(Ascii::lower($path), '.php')) {
            return false;
        }

        foreach (self::TEMPLATE_SUFFIXES as $suffix) {
            if (str_ends_with(Ascii::lower($path), $suffix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a path lies under an "exclude" entry, matched on whole
     * segments of its path from the root, as `regex lint` matches them.
     */
    private function isExcluded(string $path): bool
    {
        $relative = null !== $this->root && str_starts_with($path, $this->root.'/') ? substr($path, \strlen($this->root)) : $path;
        foreach ($this->exclude as $entry) {
            if (str_contains($relative, '/'.$entry.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{functions: array<string, int>, methods: array<string, int>}
     */
    private function index(): array
    {
        if (null !== $this->index) {
            return $this->index;
        }

        $index = ['functions' => [], 'methods' => []];
        foreach ($this->specs() as $spec) {
            // The scanner writes every spec "name#index$parameter".
            $hash = (int) strrpos($spec, '#');
            $name = Ascii::lower(substr($spec, 0, $hash));
            $index[str_contains($name, '::') ? 'methods' : 'functions'][$name] = (int) substr($spec, $hash + 1);
        }

        return $this->index = $index;
    }

    /**
     * The specs in force: the open documents', the files' that no open
     * document stands for, then the libraries' for the functions and the
     * classes the project neither marks nor hides.
     *
     * @return list<string>
     */
    private function current(): array
    {
        $specs = array_merge([], ...array_values(array_diff_key($this->files, $this->documents)));
        $libraries = array_diff_key($this->libraries, $this->documents);
        foreach ($this->documents as $key => $declared) {
            if ($this->isOwn($key)) {
                array_push($specs, ...$declared);
            } elseif ([] !== $declared) {
                $libraries[$key] = $declared;
            }
        }

        if ([] !== $libraries) {
            $hiding = $this->hidingDeclarations($libraries) + array_fill_keys(array_map(self::declarationOf(...), $specs), true);
            foreach ($libraries as $library) {
                foreach ($library as $spec) {
                    if (!isset($hiding[self::declarationOf($spec)])) {
                        $specs[] = $spec;
                    }
                }
            }
        }

        $specs = array_values(array_unique($specs));
        sort($specs);

        return $specs;
    }

    /**
     * The lowercase function or method a spec names.
     */
    private static function specName(string $spec): string
    {
        return Ascii::lower(substr($spec, 0, (int) strrpos($spec, '#')));
    }

    /**
     * The lowercase function a spec names, or the class of the method it
     * names, "app\text::".
     */
    private static function declarationOf(string $spec): string
    {
        $name = self::specName($spec);
        $method = strpos($name, '::');

        return false === $method ? $name : substr($name, 0, $method + 2);
    }

    /**
     * What the documents are read with: the specs, the shadowing
     * namespaced functions once read, what the constants of the project
     * and of the libraries say, and the project's functions named as a
     * native one.
     *
     * @return array{list<string>, list<string>|null, array<string, string>, list<string>}
     */
    private function snapshot(): array
    {
        $prints = $this->constantPrints;

        // An open document stands for its file, a library's as a workspace's;
        // by path, whichever opened first.
        $constants = array_diff_key($prints['files'] + $prints['libraries'], $this->constantDocuments) + $prints['documents'];
        ksort($constants);

        return [$this->current(), $this->mergedPlain(), $constants, $this->mergedOwnNatives()];
    }

    /**
     * The project's functions named as a native one, the open documents
     * standing for their files. Those of a library's document are
     * drop-ins, unless the workspace lists its path among its own.
     *
     * @return list<string>
     */
    private function mergedOwnNatives(): array
    {
        $own = [];
        foreach (array_diff_key($this->ownNatives['files'], $this->ownNatives['documents']) as $functions) {
            array_push($own, ...$functions);
        }

        foreach ($this->ownNatives['documents'] as $key => $functions) {
            if ([] !== $functions && $this->isOwn($key)) {
                array_push($own, ...$functions);
            }
        }

        return self::lowercaseSorted($own);
    }

    /**
     * @param array{list<string>, list<string>|null, array<string, string>, list<string>} $before
     */
    private function changedSince(array $before): bool
    {
        if ($before === $this->snapshot()) {
            return false;
        }

        $this->forgetIndex();

        return true;
    }

    /**
     * The shadowing namespaced functions read so far, the open documents'
     * standing for their files; null before the files were read for them.
     *
     * @return list<string>|null
     */
    private function mergedPlain(): ?array
    {
        if (null === $this->plainNames) {
            return null;
        }

        $plain = [];
        foreach (array_diff_key($this->plainFiles, $this->plainDocuments) + $this->plainDocuments as $functions) {
            array_push($plain, ...$functions);
        }

        return self::lowercaseSorted($plain);
    }

    /**
     * The global pattern functions an unqualified call may reach: the
     * configured ones and the ones the declarations mark.
     *
     * @return list<string>
     */
    private function globalNames(): array
    {
        $names = $this->customGlobals;
        foreach ($this->specs() as $spec) {
            $name = self::specName($spec);
            if (!str_contains($name, '\\') && !str_contains($name, ':')) {
                $names[] = $name;
            }
        }

        return self::lowercaseSorted($names);
    }

    /**
     * @param array<string> $names
     *
     * @return list<string>
     */
    private static function lowercaseSorted(array $names): array
    {
        $names = array_unique(array_map(Ascii::lower(...), $names));
        sort($names);

        return $names;
    }

    private function forgetIndex(): void
    {
        $this->index = null;
        $this->specs = null;
        $this->constants = null;
    }

    /**
     * Whether the path is the list of the packages Composer installed: when
     * it changes, the libraries are read again.
     */
    private function isLibraryManifest(string $path): bool
    {
        return null !== $this->libraryDirectory && $this->libraryDirectory.self::MANIFEST_SUFFIX === $path;
    }

    /**
     * Whether the declarations changed.
     */
    private function rescanLibraries(): bool
    {
        $before = $this->snapshot();
        $this->scanLibraries((string) $this->libraryDirectory);

        return $this->changedSince($before);
    }

    private static function normalize(string $path): string
    {
        return Path::normalize($path);
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || (\strlen($path) > 2 && ':' === $path[1] && '/' === $path[2]);
    }
}
