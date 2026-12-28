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

namespace PHPRegex\Linter;

use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Exception\LintException;
use PHPRegex\Linter\Extraction\ArgumentAwareInterface;
use PHPRegex\Linter\Extraction\ConstraintsByLine;
use PHPRegex\Linter\Extraction\DeclarationFiles;
use PHPRegex\Linter\Extraction\DeclarationOrder;
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\IgnoreMarker;
use PHPRegex\Linter\Extraction\InlineIgnores;
use PHPRegex\Linter\Extraction\PatternAttributeScanner;
use PHPRegex\Linter\Extraction\PatternFunctionAwareInterface;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\ProjectConstants;
use PHPRegex\Linter\Extraction\ProjectConstantsAwareInterface;
use PHPRegex\Linter\Extraction\QuotedTextFact;
use PHPRegex\Linter\Extraction\ReadingAwareInterface;
use PHPRegex\Linter\Extraction\ReplacementFact;
use PHPRegex\Linter\Extraction\TargetMarker;
use PHPRegex\Linter\Extraction\TargetMarkers;
use PHPRegex\Linter\Extraction\ValueExpr;
use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Linter\Source\PatternSourceContext;
use PHPRegex\Parser\Text\Ascii;

/**
 * Extracts regex patterns from PHP source files using configured extractor.
 *
 * This class is responsible for discovering and filtering PHP files,
 * then delegating pattern extraction to configured strategy.
 *
 * @internal
 */
final class PatternExtractor
{
    private const WORKER_ALLOWED_CLASSES = [
        PatternOccurrence::class,
        PatternUse::class,
        QuotedTextFact::class,
        ReplacementFact::class,
        IgnoreMarker::class,
        TargetMarker::class,
        TargetConstraint::class,
        ValueExpr::class,
    ];

    /**
     * How many files found make one advance of the progress.
     */
    private const FOUND_BATCH = 1000;

    /**
     * Template file suffixes to exclude by default.
     * These files often contain template syntax that can be confused with regex quantifiers.
     */
    private const TEMPLATE_SUFFIXES = [
        '.tpl.php',
        '.blade.php',
        '.twig.php',
    ];

    public function __construct(private readonly ExtractorInterface $extractor) {}

    /**
     * Extract regex patterns from the given paths.
     *
     * The progress goes through the steps of the collection: the files found
     * (no total), the files read for declarations when the extractor is told
     * about pattern functions, the namespaced functions when that pass runs,
     * then the files read for their patterns.
     *
     * @param array<string>      $paths            Paths to scan for PHP files
     * @param array<string>|null $excludePaths     Optional paths to exclude (falls back to ['vendor'])
     * @param int                $workers          Number of worker processes to use when supported
     * @param array<string>      $declarationPaths Project paths read, besides the linted files, for the
     *                                             functions a parameter marked #[RegexPattern] makes pattern
     *                                             functions; what they hold is not linted
     * @param array<string>      $vendorPaths      Library paths (vendor/) read the same way; a project
     *                                             declaration wins over a copy found there
     * @param string|null        $excludeBase      The directory the excludes are read from: a file under it
     *                                             is matched by its path below it, as a run from there walks
     *                                             it; null matches each file by the path it is walked as
     * @param string|null        $projectDirectory The directory of the project, whose composer.json says with
     *                                             others what is loaded of a directory it links; null for the
     *                                             one each library path stands in
     *
     * @return array<PatternOccurrence>
     */
    public function extract(array $paths, ?array $excludePaths = null, ?LintProgress $progress = null, int $workers = 1, array $declarationPaths = [], array $vendorPaths = [], ?string $excludeBase = null, ?string $projectDirectory = null): array
    {
        return $this->collect(false, $paths, $excludePaths, $progress, $workers, $declarationPaths, $vendorPaths, $excludeBase, $projectDirectory);
    }

    /**
     * What extract() gives, and for each PHP file read, a
     * PatternOccurrence::scanned() holding its inline markers: a file that
     * could not be read gets none.
     *
     * @param array<string>      $paths
     * @param array<string>|null $excludePaths
     * @param array<string>      $declarationPaths
     * @param array<string>      $vendorPaths
     *
     * @throws LintException when a worker fails
     *
     * @return array<PatternOccurrence>
     */
    public function scan(array $paths, ?array $excludePaths = null, ?LintProgress $progress = null, int $workers = 1, array $declarationPaths = [], array $vendorPaths = [], ?string $excludeBase = null, ?string $projectDirectory = null): array
    {
        return $this->collect(true, $paths, $excludePaths, $progress, $workers, $declarationPaths, $vendorPaths, $excludeBase, $projectDirectory);
    }

    /**
     * @param array<string>      $paths
     * @param array<string>|null $excludePaths
     * @param array<string>      $declarationPaths
     * @param array<string>      $vendorPaths
     *
     * @throws LintException when a worker fails
     *
     * @return array<PatternOccurrence>
     */
    private function collect(bool $scanned, array $paths, ?array $excludePaths, ?LintProgress $progress, int $workers, array $declarationPaths, array $vendorPaths, ?string $excludeBase, ?string $projectDirectory): array
    {
        $excludePaths ??= ['vendor'];
        $progress?->step(LintProgress::STEP_FILES, null);
        $phpFiles = $this->collectPhpFiles($paths, $excludePaths, $progress, $excludeBase);

        if ([] === $phpFiles) {
            $progress?->finish();

            return [];
        }

        // The declarations are read once, before the files are shared out:
        // a call and the declaration it needs may land in two chunks, or the
        // declaration in a file the run does not lint.
        $extractor = $this->extractor;
        if ($extractor instanceof PatternFunctionAwareInterface) {
            $vendorFiles = iterator_to_array($this->walkDeclarationPaths($vendorPaths, $vendorPaths, $projectDirectory), false);
            $ownFiles = $this->collectDeclarationFiles($paths, $phpFiles, $declarationPaths, $vendorPaths, $vendorFiles, $projectDirectory);
            $progress?->finish();
            $extractor = $this->withDeclarations($extractor, $ownFiles, $vendorFiles, $workers, $progress);
        } else {
            $progress?->finish();
        }

        // The inline markers are read where the file is extracted: a file
        // never spans two chunks.
        $progress?->step(LintProgress::STEP_PATTERNS, \count($phpFiles));
        $occurrences = [];
        foreach ($this->readEach($phpFiles, $workers, fn (string $file): array => $this->read($extractor, $file, $scanned), $progress) as $fileOccurrences) {
            array_push($occurrences, ...$fileOccurrences);
        }
        $progress?->finish();

        return self::once($occurrences);
    }

    /**
     * A pattern read through a name is reported once, where its literal is
     * written: a constant of one file that several files read gives one
     * occurrence, the first file's, with what each call that reads it does
     * with it.
     *
     * @param list<PatternOccurrence> $occurrences
     *
     * @return list<PatternOccurrence>
     */
    private static function once(array $occurrences): array
    {
        /** @var array<string, array<int, array<string, int>>> $reported file => offset => pattern => where the first occurrence is kept */
        $reported = [];
        $kept = [];
        foreach ($occurrences as $occurrence) {
            // An extractor of the project's own may hand anything back.
            if ($occurrence instanceof PatternOccurrence && null !== $occurrence->location && null !== $occurrence->fileOffset) {
                $first = $reported[$occurrence->file][$occurrence->fileOffset][$occurrence->pattern] ?? null;
                if (null !== $first && $kept[$first] instanceof PatternOccurrence) {
                    // The literal is reported once, with what each call that
                    // reads it does with it.
                    $kept[$first] = $kept[$first]->withUse($kept[$first]->use->with($occurrence->use));

                    continue;
                }

                $reported[$occurrence->file][$occurrence->fileOffset][$occurrence->pattern] = \count($kept);
            }

            $kept[] = $occurrence;
        }

        return array_values($kept);
    }

    /**
     * The extractor, handed the pattern functions the files declare.
     *
     * Precedence, when several declarations name one function: a configured
     * spec (--pattern-function, extraction.functions) always wins over a
     * scanned declaration, the registry keeping it as configured; the
     * declarations come in the order DeclarationOrder gives, the project's
     * being the linted files and the declaration paths; those of one rank
     * read the union of the parameters they mark. Neither the order of the
     * paths nor the number of workers changes the result.
     *
     * @param array{list<string>, list<string>} $ownFiles    the files of the project, then those of the
     *                                                       directories it links that nothing loads
     * @param list<string>                      $vendorFiles
     */
    private function withDeclarations(ExtractorInterface&PatternFunctionAwareInterface $extractor, array $ownFiles, array $vendorFiles, int $workers, ?LintProgress $progress): ExtractorInterface
    {
        [$projectFiles, $linkedFiles] = $ownFiles;
        $files = array_merge(...DeclarationOrder::of($projectFiles, $vendorFiles, $linkedFiles));
        $progress?->step(LintProgress::STEP_DECLARATIONS, \count($files));
        // The constants of the files are read in the same pass, for an
        // extractor that resolves a class of another file through them.
        $constantsRead = $extractor instanceof ProjectConstantsAwareInterface;
        // So are the functions a file of the project declares in a namespace
        // under the name of a native one: its own, where a library's of that
        // name, Safe\preg_match(), is a drop-in.
        $natives = array_fill_keys(PatternFunctionRegistry::native()->dropInFunctions(), true);
        $own = array_fill_keys([...$projectFiles, ...$linkedFiles], true);
        $read = $this->readEach(
            $files,
            $workers,
            static fn (string $file): array => [
                PatternAttributeScanner::specs([$file]),
                $constantsRead ? ProjectConstants::scanFile($file) : ProjectConstants::nothing(),
                isset($own[$file]) ? PatternAttributeScanner::functions($file, $natives) : [],
            ],
            $progress,
        );
        $progress?->finish();

        // What the files loaded declare, then what the others do, as they
        // were read: the project, the libraries, the files nothing loads.
        $ranks = [\count($projectFiles), \count($vendorFiles)];
        if ($extractor instanceof ProjectConstantsAwareInterface) {
            $extractor = $extractor->withProjectConstants(ProjectConstants::of(...self::ranked(array_column($read, 1), $ranks)));
        }

        [$projectSpecs, $vendorSpecs, $linkedSpecs] = array_map(static fn (array $specs): array => array_merge([], ...$specs), self::ranked(array_column($read, 0), $ranks));
        [$projectNatives, , $linkedNatives] = array_map(static fn (array $functions): array => array_merge([], ...$functions), self::ranked(array_column($read, 2), $ranks));

        // An unqualified call in a namespace reaches that namespace's own
        // function, marked or not, before a global one: the namespaced
        // functions named as a configured or declared global one are read
        // too, and those named as one that only a file nothing loads
        // declares, which comes after them all.
        $configured = $extractor->customGlobalFunctions();
        $notLoaded = array_fill_keys([...self::functionNames($linkedSpecs), ...$linkedNatives], true);
        $names = array_fill_keys([
            ...$configured,
            ...self::globalNames([...$projectSpecs, ...$vendorSpecs]),
            ...array_map(self::shortName(...), array_keys($notLoaded)),
        ], true);
        // Nor does a call reach a declaration that comes after another one:
        // the functions and the classes the libraries mark, and the files
        // nothing loads, are looked for in the project's own files, where
        // one that marks nothing hides them when it is a function under no
        // condition, or a class in a file of its own name.
        $later = [...$vendorSpecs, ...$linkedSpecs];
        $ownNames = $names + array_fill_keys(array_map(self::shortName(...), self::functionNames($later)), true);
        $ownClasses = array_fill_keys(array_map(self::shortName(...), self::classNames($later)), true);
        $declared = [];
        if ([] !== $ownNames || [] !== $ownClasses) {
            // Reading the project's own files again is no step of the run:
            // reading those of the libraries too is one.
            $step = [] === $names ? null : $progress;
            $step?->step(LintProgress::STEP_FUNCTIONS, \count($files));
            $declared = $this->readEach(
                $files,
                $workers,
                static fn (string $file): array => isset($own[$file])
                    ? PatternAttributeScanner::declared($file, $ownNames, $ownClasses)
                    : PatternAttributeScanner::declared($file, $names, []),
                $step,
            );
            $step?->finish();
        }

        $declared = self::ranked($declared, $ranks);
        [$projectFunctions, $vendorFunctions, $linkedFunctions] = array_map(static fn (array $each): array => array_merge([], ...array_column($each, 'sure')), $declared);
        $loaded = array_fill_keys([...$projectFunctions, ...$vendorFunctions, ...self::functionNames([...$projectSpecs, ...$vendorSpecs])], true);
        $before = $loaded + $natives + array_fill_keys($configured, true) + DeclarationOrder::functionsOfPhp();
        $notLoaded = array_diff_key($notLoaded + array_fill_keys($linkedFunctions, true), $loaded);
        // One the project or a library declares, wherever its code does, comes
        // before a file nothing loads.
        $first = $before + array_fill_keys(array_merge([], ...array_column([...$declared[0], ...$declared[1]], 'functions')), true);
        $linkedSpecs = array_filter($linkedSpecs, static fn (string $spec): bool => !isset($first[self::specName($spec)]));

        // A method goes with its class.
        $specs = [
            ...self::firstDeclared(DeclarationOrder::of($projectSpecs, $vendorSpecs, $linkedSpecs), array_merge([], ...array_column($declared[0], 'always')), false),
            ...self::firstDeclared(DeclarationOrder::ofClasses($projectSpecs, $vendorSpecs, $linkedSpecs), array_merge([], ...array_column($declared[0], 'classes')), true),
        ];
        sort($specs);

        // A name read twice is kept once: the registry keys them.
        $globals = array_fill_keys([...$configured, ...self::globalNames($specs)], true);
        $plain = [
            ...$projectNatives,
            ...array_filter($linkedNatives, static fn (string $name): bool => isset($notLoaded[$name])),
            ...array_filter([...$projectFunctions, ...$vendorFunctions, ...$linkedFunctions], static fn (string $name): bool => isset($globals[self::shortName($name)])),
        ];
        $plain = array_values(array_filter($plain, static fn (string $name): bool => str_contains($name, '\\')));
        sort($plain);

        return $extractor->withPatternFunctions($specs, $plain, DeclarationOrder::passedOver(array_keys($notLoaded), $before));
    }

    /**
     * What was read of the files, apart for the project, the libraries and
     * the files nothing loads, in the order they were read.
     *
     * @template T
     *
     * @param list<T>         $each
     * @param array{int, int} $counts the files of the project and those of the libraries
     *
     * @return array{list<T>, list<T>, list<T>}
     */
    private static function ranked(array $each, array $counts): array
    {
        [$project, $libraries] = $counts;

        return [\array_slice($each, 0, $project), \array_slice($each, $project, $libraries), \array_slice($each, $project + $libraries)];
    }

    /**
     * The specs of the functions, or of the methods, each read from the
     * first group that marks the function, or the class of the method, but
     * for those the project declares, the first group, marked or not.
     *
     * @param array{array<string>, array<string>, array<string>} $groups
     * @param array<string>                                      $declared the functions the project declares under no condition,
     *                                                                     or the classes in a file of their name, in lower case
     *
     * @return list<string>
     */
    private static function firstDeclared(array $groups, array $declared, bool $methods): array
    {
        $specs = [];
        $before = [];
        foreach ($groups as $group) {
            $names = $declared;
            foreach (array_unique($group) as $spec) {
                $class = strstr(self::specName($spec), '::', true);
                $name = $methods ? $class : self::specName($spec);
                if ($methods === (false !== $class) && false !== $name && !isset($before[$name])) {
                    $specs[] = $spec;
                    $names[] = $name;
                }
            }

            $before += array_fill_keys($names, true);
        }

        return $specs;
    }

    /**
     * The classes whose methods the specs name, in lower case.
     *
     * @param array<string> $specs
     *
     * @return list<string>
     */
    private static function classNames(array $specs): array
    {
        return array_values(array_filter(array_map(static fn (string $spec): string|false => strstr(self::specName($spec), '::', true), $specs), is_string(...)));
    }

    /**
     * The global functions the specs name, in lower case.
     *
     * @param array<string> $specs
     *
     * @return list<string>
     */
    private static function globalNames(array $specs): array
    {
        return array_values(array_filter(self::functionNames($specs), static fn (string $name): bool => !str_contains($name, '\\')));
    }

    /**
     * The functions the specs name, no method among them, in lower case.
     *
     * @param array<string> $specs
     *
     * @return list<string>
     */
    private static function functionNames(array $specs): array
    {
        return array_values(array_filter(array_map(self::specName(...), $specs), static fn (string $name): bool => !str_contains($name, ':')));
    }

    /**
     * The name of a function without its namespace.
     */
    private static function shortName(string $name): string
    {
        return substr($name, (int) strrpos('\\'.$name, '\\'));
    }

    /**
     * The lowercase function or method a spec names, without its argument.
     */
    private static function specName(string $spec): string
    {
        $hash = strrpos($spec, '#');

        return Ascii::lower(false === $hash ? $spec : substr($spec, 0, $hash));
    }

    /**
     * What the read gives for each file, in the order of the files, run on
     * the workers when there are several; each file read advances the
     * progress.
     *
     * @template R
     *
     * @param list<string>        $files
     * @param \Closure(string): R $read
     *
     * @throws LintException when a worker fails
     *
     * @return list<R>
     */
    private function readEach(array $files, int $workers, \Closure $read, ?LintProgress $progress): array
    {
        $work = static function (array $chunk, ?\Closure $done) use ($read): array {
            $results = [];
            foreach ($chunk as $file) {
                $results[] = $read($file);
                if (null !== $done) {
                    $done(1);
                }
            }

            return $results;
        };

        if ($workers > 1 && \count($files) > 1 && ForkedWorkerPool::canFork()) {
            $results = (new ForkedWorkerPool())->run(
                $files,
                $workers,
                $work,
                $progress,
                'Parallel collection failed',
                self::WORKER_ALLOWED_CLASSES,
                static fn (string $file): string => $file,
            );
            if (null !== $results) {
                return $results;
            }
        }

        return $work($files, $progress instanceof LintProgress ? $progress->advance(...) : null);
    }

    /**
     * The project files read for declarations: the linted files, and the PHP
     * files under each declaration path. Below a linted path, the
     * declarations are read as the lint reads the files, so what the run
     * excludes there is not read, and a declaration path at or below a
     * linted one is not walked again. A declaration path the run does not
     * lint is read whatever the run excludes. vendor/ is left to its own
     * walk.
     *
     * @param array<string> $paths            the linted paths
     * @param array<string> $phpFiles         the linted files
     * @param array<string> $declarationPaths
     * @param array<string> $vendorPaths
     * @param array<string> $vendorFiles      the files read of the libraries
     *
     * @return array{list<string>, list<string>} the files, and apart those of a directory the project
     *                                           links that nothing loads
     */
    private function collectDeclarationFiles(array $paths, array $phpFiles, array $declarationPaths, array $vendorPaths, array $vendorFiles, ?string $projectDirectory): array
    {
        $linted = [];
        foreach ($paths as $path) {
            $real = '' !== $path && is_dir($path) ? realpath($path) : false;
            if (false !== $real) {
                $linted[$real] = true;
            }
        }

        $walk = [];
        foreach ($declarationPaths as $root) {
            if (!self::isBelow($root, $linted)) {
                $walk[] = $root;
            }
        }

        // One file under two spellings, linted by one and walked under a
        // declaration path by the other, is one file, not a class declared
        // twice: it is kept once, as the run lints it, where its markers
        // are read.
        $files = [];
        foreach ($phpFiles as $file) {
            $files[realpath($file) ?: $file] ??= $file;
        }

        $aside = [];
        foreach ($this->walkDeclarationPaths($walk, $vendorPaths, $projectDirectory, $linted) as $isAside => $file) {
            $real = realpath($file) ?: $file;
            if ($isAside) {
                $aside[$real] ??= $file;
            } else {
                $files[$real] ??= $file;
            }
        }

        // What a library autoloads of a directory the project links too is
        // loaded.
        foreach ([] === $aside ? [] : $vendorFiles as $file) {
            $real = realpath($file) ?: $file;
            if (isset($aside[$real])) {
                $files[$real] ??= $aside[$real];
            }
        }

        return [array_values($files), array_values(array_diff_key($aside, $files))];
    }

    /**
     * Whether a directory is at or below one of the linted directories.
     *
     * @param array<string, true> $linted the real path of each linted directory
     */
    private static function isBelow(string $directory, array $linted): bool
    {
        $real = is_dir($directory) ? realpath($directory) : false;
        if (false === $real) {
            return false;
        }

        foreach (array_keys($linted) as $lintedReal) {
            if ($real === $lintedReal || str_starts_with($real, $lintedReal.\DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The PHP files under the paths, read for declarations only, as
     * DeclarationFiles walks them: a package linked into vendor/ at its
     * autoload paths, a directory the project links elsewhere whole. A
     * linted directory is not entered: the lint's own walk listed its
     * files.
     *
     * @param array<string>       $roots
     * @param array<string>       $vendorPaths
     * @param array<string, true> $linted      the real path of each linted directory
     *
     * @return \Generator<bool, string>
     */
    private function walkDeclarationPaths(array $roots, array $vendorPaths, ?string $projectDirectory, array $linted = []): \Generator
    {
        $isPhp = fn (string $path): bool => str_ends_with($path, '.php') && !$this->isTemplateFile($path);

        return DeclarationFiles::walk($roots, $linted, $isPhp, $vendorPaths, $projectDirectory);
    }

    /**
     * The progress, when given, advances by batches of files found, and by
     * the rest at the end.
     *
     * @param array<string> $paths
     * @param array<string> $excludePaths
     *
     * @return list<string>
     */
    private function collectPhpFiles(array $paths, array $excludePaths, ?LintProgress $progress = null, ?string $excludeBase = null): array
    {
        // Paths are walked and matched with "/" on every host: an exclude
        // and a base keep their meaning whichever separator spelled them,
        // and leave a PHP file out as they leave out a file of any source.
        $excludes = new PatternSourceContext([], $excludePaths, excludeBase: $excludeBase);

        // A file the paths name twice, by its own path and inside its
        // directory, or under two spellings, is one file: it is read once,
        // under the first spelling that names it. A file named as a path is
        // read whatever its suffix, as PHP runs a script it is given; a
        // directory is walked for its .php files.
        $files = [];
        $read = [];
        foreach ($paths as $path) {
            if ('' === $path) {
                continue;
            }

            if (is_file($path)) {
                if (self::isNew($path, $read)) {
                    $files[] = $path;
                    self::reportFound($progress, \count($files));
                }

                continue;
            }

            if (!is_dir($path)) {
                continue;
            }

            // A directory is read in the order of its paths' names, whatever
            // the filesystem's: a pattern several files read through a
            // constant is reported for the first of them.
            $found = [];

            foreach ($excludes->filesUnder($path) as $file) {
                if (!$file->isFile() || 'php' !== $file->getExtension()) {
                    continue;
                }

                $filePath = $file->getPathname();

                // Skip template files by default
                if ($this->isTemplateFile($filePath)) {
                    continue;
                }

                if (!$excludes->excludes($filePath)) {
                    $found[] = $filePath;
                }
            }

            sort($found, \SORT_STRING);
            foreach ($found as $filePath) {
                if (self::isNew($filePath, $read)) {
                    $files[] = $filePath;
                    self::reportFound($progress, \count($files));
                }
            }
        }

        $rest = \count($files) % self::FOUND_BATCH;
        if (null !== $progress && 0 !== $rest) {
            $progress->advance($rest);
        }

        return $files;
    }

    /**
     * Whether a file is met for the first time, whatever spells its path:
     * it is kept by the path the filesystem resolves it to, and by the
     * path given when it resolves to none.
     *
     * @param array<string, true> $read the files met so far
     */
    private static function isNew(string $file, array &$read): bool
    {
        $real = realpath($file);
        $key = false === $real ? $file : $real;
        if (isset($read[$key])) {
            return false;
        }

        $read[$key] = true;

        return true;
    }

    private static function reportFound(?LintProgress $progress, int $found): void
    {
        if (null !== $progress && 0 === $found % self::FOUND_BATCH) {
            $progress->advance(self::FOUND_BATCH);
        }
    }

    /**
     * The occurrences of one file, those a marker naming no issue silences
     * marked, each judged for the versions its "@regex-target" markers
     * keep; with $scanned, the pattern arguments of the file among them,
     * and the literals a call may read otherwise, where the extractor gives
     * them, and the file's markers after them.
     *
     * @return list<PatternOccurrence>
     */
    private function read(ExtractorInterface $extractor, string $file, bool $scanned): array
    {
        $occurrences = array_values(match (true) {
            $scanned && $extractor instanceof ReadingAwareInterface => $extractor->extractWithReadings([$file]),
            $scanned && $extractor instanceof ArgumentAwareInterface => $extractor->extractWithArguments([$file]),
            default => $extractor->extract([$file]),
        });
        $markers = [];
        $unread = false;
        foreach ($occurrences as $occurrence) {
            $unread = $unread || ($occurrence instanceof PatternOccurrence && null !== $occurrence->unread);
        }

        $result = $this->applyInlineMarkers($occurrences, $markers);
        if ($scanned && !$unread) {
            [$ignores, $targets] = $markers[$file] ?? $this->markersOf($file);
            $result[] = PatternOccurrence::scanned($file, $ignores, $targets);
        }

        return $result;
    }

    /**
     * @param list<PatternOccurrence>                                      $occurrences
     * @param array<string, array{list<IgnoreMarker>, list<TargetMarker>}> $markers     the markers read, by file
     *
     * @return list<PatternOccurrence>
     */
    private function applyInlineMarkers(array $occurrences, array &$markers): array
    {
        $result = [];
        $silenced = [];
        $marked = [];
        foreach ($occurrences as $occurrence) {
            // A file read with the tokenizer, or not read at all, holds no
            // pattern a marker could silence; neither does a pattern
            // argument, which is passed on as it is.
            if (!$occurrence instanceof PatternOccurrence || null !== $occurrence->unread || !$occurrence->isJudged()) {
                $result[] = $occurrence;

                continue;
            }

            $file = $occurrence->file;
            [$ignores, $targets] = $markers[$file] ??= $this->markersOf($file);
            $silenced[$file] ??= array_fill_keys(array_column(array_filter($ignores, static fn (IgnoreMarker $marker): bool => [] === $marker->identifiers), 'coveredLine'), true);

            $marked[$file] ??= ConstraintsByLine::of($targets);
            $occurrence = $occurrence->guardedBy($marked[$file]->at($occurrence->line));
            $result[] = isset($silenced[$file][$occurrence->line]) ? $occurrence->ignoredWhole() : $occurrence;
        }

        return $result;
    }

    /**
     * The inline markers of a file: those that silence, those that narrow
     * the versions judged.
     *
     * @return array{list<IgnoreMarker>, list<TargetMarker>}
     */
    private function markersOf(string $file): array
    {
        $content = @file_get_contents($file);

        return false === $content ? [[], []] : [InlineIgnores::markers($content), TargetMarkers::read($content)];
    }

    /**
     * Check if a file is a template file that should be excluded.
     */
    private function isTemplateFile(string $filePath): bool
    {
        foreach (self::TEMPLATE_SUFFIXES as $suffix) {
            if (str_ends_with($filePath, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
