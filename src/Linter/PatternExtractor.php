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
use PHPRegex\Linter\Extraction\AutoloadPaths;
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\IgnoreMarker;
use PHPRegex\Linter\Extraction\InlineIgnores;
use PHPRegex\Linter\Extraction\PatternAttributeScanner;
use PHPRegex\Linter\Extraction\PatternFunctionAwareInterface;
use PHPRegex\Linter\Extraction\ProjectConstants;
use PHPRegex\Linter\Extraction\ProjectConstantsAwareInterface;
use PHPRegex\Linter\Extraction\TargetMarker;
use PHPRegex\Linter\Extraction\TargetMarkers;
use PHPRegex\Linter\Extraction\ValueExpr;
use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Linter\Source\PatternSourceContext;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Path;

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
     *
     * @return array<PatternOccurrence>
     */
    public function extract(array $paths, ?array $excludePaths = null, ?LintProgress $progress = null, int $workers = 1, array $declarationPaths = [], array $vendorPaths = [], ?string $excludeBase = null): array
    {
        return $this->collect(false, $paths, $excludePaths, $progress, $workers, $declarationPaths, $vendorPaths, $excludeBase);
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
    public function scan(array $paths, ?array $excludePaths = null, ?LintProgress $progress = null, int $workers = 1, array $declarationPaths = [], array $vendorPaths = [], ?string $excludeBase = null): array
    {
        return $this->collect(true, $paths, $excludePaths, $progress, $workers, $declarationPaths, $vendorPaths, $excludeBase);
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
    private function collect(bool $scanned, array $paths, ?array $excludePaths, ?LintProgress $progress, int $workers, array $declarationPaths, array $vendorPaths, ?string $excludeBase): array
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
            $projectFiles = $this->collectDeclarationFiles($paths, $phpFiles, $declarationPaths);
            $vendorFiles = $this->walkDeclarationPaths($vendorPaths);
            $progress?->finish();
            $extractor = $this->withDeclarations($extractor, $projectFiles, $vendorFiles, $workers, $progress);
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
     * scanned declaration, the registry keeping it as configured; a project
     * declaration (the linted files and the declaration paths) wins over a
     * copy in vendor/; conflicting project declarations read the union of
     * the parameters they mark. Neither the order of the paths nor the
     * number of workers changes the result.
     *
     * @param list<string> $projectFiles
     * @param list<string> $vendorFiles
     */
    private function withDeclarations(ExtractorInterface&PatternFunctionAwareInterface $extractor, array $projectFiles, array $vendorFiles, int $workers, ?LintProgress $progress): ExtractorInterface
    {
        $files = [...$projectFiles, ...$vendorFiles];
        $progress?->step(LintProgress::STEP_DECLARATIONS, \count($files));
        // The constants of the files are read in the same pass, for an
        // extractor that resolves a class of another file through them.
        $constantsRead = $extractor instanceof ProjectConstantsAwareInterface;
        $read = $this->readEach(
            $files,
            $workers,
            static fn (string $file): array => [PatternAttributeScanner::specs([$file]), $constantsRead ? ProjectConstants::scanFile($file) : ProjectConstants::nothing()],
            $progress,
        );
        $progress?->finish();

        $projectCount = \count($projectFiles);
        if ($extractor instanceof ProjectConstantsAwareInterface) {
            $contributions = array_column($read, 1);
            $extractor = $extractor->withProjectConstants(ProjectConstants::of(\array_slice($contributions, 0, $projectCount), \array_slice($contributions, $projectCount)));
        }

        $read = array_column($read, 0);
        $specs = array_values(array_unique(array_merge([], ...\array_slice($read, 0, $projectCount))));
        $declared = array_fill_keys(array_map(self::specName(...), $specs), true);
        foreach (array_unique(array_merge([], ...\array_slice($read, $projectCount))) as $spec) {
            if (!isset($declared[self::specName($spec)])) {
                $specs[] = $spec;
            }
        }
        sort($specs);

        // An unqualified call in a namespace reaches that namespace's own
        // function, marked or not, before a global one: the namespaced
        // functions named as a configured or declared global one are read
        // too.
        $declaredGlobals = array_filter(array_map(self::specName(...), $specs), static fn (string $name): bool => !str_contains($name, '\\') && !str_contains($name, ':'));
        $globals = array_values(array_unique([...$extractor->customGlobalFunctions(), ...$declaredGlobals]));
        $plain = [];
        if ([] !== $globals) {
            $progress?->step(LintProgress::STEP_FUNCTIONS, \count($files));
            // A name read twice is kept once: the registry keys them.
            $plain = array_merge([], ...$this->readEach(
                $files,
                $workers,
                static fn (string $file): array => PatternAttributeScanner::namespacedFunctions([$file], $globals),
                $progress,
            ));
            $progress?->finish();
        }
        sort($plain);

        return $extractor->withPatternFunctions($specs, $plain);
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
     *
     * @return list<string>
     */
    private function collectDeclarationFiles(array $paths, array $phpFiles, array $declarationPaths): array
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
        foreach ([...$phpFiles, ...$this->walkDeclarationPaths($walk, $linted)] as $file) {
            $files[realpath($file) ?: $file] ??= $file;
        }

        return array_values($files);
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
     * The PHP files under the paths, read for declarations only: a directory
     * that cannot be read is passed over, and a symlinked directory (a
     * package Composer links from a path repository) is followed, each real
     * directory once, so a symlink loop ends. A linted directory is not
     * entered: the lint's own walk listed its files.
     *
     * A linked package gives what Composer autoloads from it, as from any
     * dependency: the paths of the "autoload" of its composer.json, without
     * what "exclude-from-classmap" leaves out; its "autoload-dev" and the
     * rest of the working copy are not read. A linked directory with no
     * composer.json that is a JSON object is read whole. Either way, the
     * Composer installations a linked directory holds (its vendor/, the
     * vendor/ of a tool it installs apart) are what it is developed with:
     * the application installs its dependencies in its own vendor/, so they
     * are not read. One that a package installed in vendor/ ships is read,
     * as that package's code loads it. Every directory reached without a
     * link is walked before those reached through one, so a directory both
     * reach is read whichever comes first.
     *
     * @param array<string>       $roots
     * @param array<string, true> $linted the real path of each linted directory
     *
     * @return list<string>
     */
    private function walkDeclarationPaths(array $roots, array $linted = []): array
    {
        $files = [];
        $visited = $linted;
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
            } else {
                array_push($files, ...$this->collectPhpFiles([$root], []));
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
                } elseif (str_ends_with($entry, '.php') && !$this->isTemplateFile($entry) && is_file($path) && !($linked && null !== $package && $package->excludes($path))) {
                    $files[] = $path;
                }
            }
        }

        return [...$files, ...self::notListed($loaded, $files)];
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

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(Path::fromHost($path), \RecursiveDirectoryIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            );

            // A directory is read in the order of its paths' names, whatever
            // the filesystem's: a pattern several files read through a
            // constant is reported for the first of them.
            $found = [];

            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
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
     * where the extractor gives them, and the file's markers after them.
     *
     * @return list<PatternOccurrence>
     */
    private function read(ExtractorInterface $extractor, string $file, bool $scanned): array
    {
        $occurrences = array_values($scanned && $extractor instanceof ArgumentAwareInterface ? $extractor->extractWithArguments([$file]) : $extractor->extract([$file]));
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
        foreach ($occurrences as $occurrence) {
            // A file read with the tokenizer, or not read at all, holds no
            // pattern a marker could silence; neither does a pattern
            // argument, which is passed on as it is.
            if (!$occurrence instanceof PatternOccurrence || null !== $occurrence->unread || null !== $occurrence->parserFallback || null !== $occurrence->state) {
                $result[] = $occurrence;

                continue;
            }

            $file = $occurrence->file;
            [$ignores, $targets] = $markers[$file] ??= $this->markersOf($file);
            $silenced = false;
            foreach ($ignores as $marker) {
                $silenced = $silenced || ([] === $marker->identifiers && $marker->coveredLine === $occurrence->line);
            }

            $occurrence = $occurrence->guardedBy(TargetMarker::constraintAt($targets, $occurrence->line));
            $result[] = $silenced ? $occurrence->ignoredWhole() : $occurrence;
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
