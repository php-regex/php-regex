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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\Linter\Extraction\DeclarationFiles;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\Text\Path;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which files of a directory the project links are loaded, and which are
 * not: what a composer.json autoloads of it, that of the directory, of
 * another package or of the project, whatever links lead there.
 */
final class LoadedFilesOfALinkedDirectoryTest extends TestCase
{
    use TemporaryProject;

    /**
     * Of the two files that declare Shared\Text\P, the one the class map of
     * Composer gives is read: the map follows the links below a directory it
     * scans, names a file by the path it walked, and leaves out what an
     * exclusion matches of that path.
     *
     * @param array<string, string> $manifests the composer.json of each directory
     * @param array<string, string> $links     each link, and the path it leads to
     * @param string                $from      the directory whose composer.json gives the class
     * @param string                $loaded    the file it gives, by its path below that directory
     */
    #[Test]
    #[DataProvider('provideLinksBelowAScannedDirectory')]
    public function test_the_class_composer_maps_through_a_link_is_read(array $manifests, array $links, string $from, string $loaded): void
    {
        $files = [
            'site/app/Q.php' => "<?php\npreg_match(\\Shared\\Text\\P::RE, 'x');\n",
            'site/vendor/.keep' => '',
            'shared/Text/P.php' => "<?php\nnamespace Shared\\Text;\nfinal class P { const RE = '/own(/'; }\n",
            'shared/tests/P.php' => "<?php\nnamespace Shared\\Text;\nfinal class P { const RE = '/tests(/'; }\n",
        ];
        foreach ($manifests as $directory => $manifest) {
            $files[$directory.'/composer.json'] = $manifest;
        }
        foreach (array_keys($links) as $link) {
            $files[\dirname($link).'/.keep'] = '';
        }
        $project = $this->makeProject($files);
        foreach ($links as $link => $target) {
            $this->assertTrue(symlink($project.'/'.$target, $project.'/'.$link));
        }

        // The file of the row is the one Composer maps, where it is there to say it.
        $map = self::classMapOf($project.'/'.$from);
        if (null !== $map) {
            $this->assertSame(realpath($project.'/'.$from.'/'.$loaded), realpath($map['Shared\Text\P'] ?? ''));
        }
        $this->assertStringContainsString("'/own(/'", (string) file_get_contents($project.'/'.$from.'/'.$loaded));

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame(['/own(/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $name);
        }
    }

    /**
     * @return iterable<string, array{manifests: array<string, string>, links: array<string, string>, from: string, loaded: string}>
     */
    public static function provideLinksBelowAScannedDirectory(): iterable
    {
        $shared = ['site/helpers/shared' => 'shared'];
        $autoload = static fn (array $paths): string => json_encode(['autoload' => $paths], \JSON_THROW_ON_ERROR);
        $else = $autoload(['psr-4' => ['Else\\' => 'src/']]);

        // Below a directory the composer.json of the linked one names.
        yield 'a directory linked below psr-4' => ['manifests' => ['shared' => $autoload(['psr-4' => ['Shared\\' => 'src/']])], 'links' => $shared + ['shared/src/Text' => 'shared/Text'], 'from' => 'shared', 'loaded' => 'src/Text/P.php'];
        yield 'a directory linked below psr-0' => ['manifests' => ['shared' => $autoload(['psr-0' => ['Shared' => 'lib/']])], 'links' => $shared + ['shared/lib/Shared/Text' => 'shared/Text'], 'from' => 'shared', 'loaded' => 'lib/Shared/Text/P.php'];
        yield 'a directory linked below a class map' => ['manifests' => ['shared' => $autoload(['classmap' => ['src/']])], 'links' => $shared + ['shared/src/more' => 'shared/Text'], 'from' => 'shared', 'loaded' => 'src/more/P.php'];
        yield 'a file linked below psr-4' => ['manifests' => ['shared' => $autoload(['psr-4' => ['Shared\\' => 'src/']])], 'links' => $shared + ['shared/src/Text/P.php' => 'shared/Text/P.php'], 'from' => 'shared', 'loaded' => 'src/Text/P.php'];
        yield 'a directory linked below a linked one' => ['manifests' => ['shared' => $autoload(['classmap' => ['src/']])], 'links' => $shared + ['shared/src/a' => 'shared/b', 'shared/b/c' => 'shared/Text'], 'from' => 'shared', 'loaded' => 'src/a/c/P.php'];
        yield 'a directory linked twice, once where the class map leaves it out' => ['manifests' => ['shared' => $autoload(['classmap' => ['src/', 'more/'], 'exclude-from-classmap' => ['src/']])], 'links' => $shared + ['shared/src/a' => 'shared/Text', 'shared/more/a' => 'shared/Text'], 'from' => 'shared', 'loaded' => 'more/a/P.php'];
        yield 'a directory linked that an exclusion names out of the class map' => ['manifests' => ['shared' => $autoload(['classmap' => ['src/'], 'exclude-from-classmap' => ['Text/']])], 'links' => $shared + ['shared/src/a' => 'shared/Text'], 'from' => 'shared', 'loaded' => 'src/a/P.php'];
        yield 'a directory that links back to itself' => ['manifests' => ['shared' => $autoload(['classmap' => ['src/']])], 'links' => $shared + ['shared/src/a' => 'shared/Text', 'shared/src/z' => 'shared/src'], 'from' => 'shared', 'loaded' => 'src/a/P.php'];

        // Below a directory the project's composer.json names.
        foreach (['helpers/shared/tests/', '**/tests/'] as $excluded) {
            yield 'the class map of the project, above the link, without '.$excluded => ['manifests' => ['shared' => $else, 'site' => $autoload(['classmap' => ['helpers/'], 'exclude-from-classmap' => [$excluded]])], 'links' => $shared, 'from' => 'site', 'loaded' => 'helpers/shared/Text/P.php'];
        }
        yield 'the class map of the project, through two links, without the path of one' => ['manifests' => ['shared' => $else, 'site' => $autoload(['classmap' => ['helpers/'], 'exclude-from-classmap' => ['helpers/shared/Text/', 'helpers/shared/tests/']])], 'links' => $shared + ['shared/b/c' => 'shared/Text'], 'from' => 'site', 'loaded' => 'helpers/shared/b/c/P.php'];
        yield 'the class map of the project for its tests, above the link' => ['manifests' => ['shared' => $else, 'site' => json_encode(['autoload-dev' => ['classmap' => ['helpers/'], 'exclude-from-classmap' => ['helpers/shared/tests/']]], \JSON_THROW_ON_ERROR)], 'links' => $shared, 'from' => 'site', 'loaded' => 'helpers/shared/Text/P.php'];
        yield 'the class map of the project, without what its autoload-dev leaves out' => ['manifests' => ['shared' => $else, 'site' => json_encode(['autoload' => ['classmap' => ['helpers/']], 'autoload-dev' => ['exclude-from-classmap' => ['helpers/shared/tests/']]], \JSON_THROW_ON_ERROR)], 'links' => $shared, 'from' => 'site', 'loaded' => 'helpers/shared/Text/P.php'];
        // A file counts there by the class its path gives: the one of
        // tests/ is the class of another path.
        yield 'psr-4 of the project above the link' => ['manifests' => ['shared' => $else, 'site' => $autoload(['psr-4' => ['' => 'helpers/']])], 'links' => ['site/helpers/Shared' => 'shared'], 'from' => 'site', 'loaded' => 'helpers/Shared/Text/P.php'];
        yield 'psr-0 of the project above the link' => ['manifests' => ['shared' => $else, 'site' => $autoload(['psr-0' => ['Shared' => 'helpers/']])], 'links' => ['site/helpers/Shared' => 'shared'], 'from' => 'site', 'loaded' => 'helpers/Shared/Text/P.php'];
        yield 'psr-4 of the project above the link, that gives neither class' => ['manifests' => ['shared' => $autoload(['classmap' => ['Text/']]), 'site' => $autoload(['psr-4' => ['App\\' => 'helpers/']])], 'links' => $shared, 'from' => 'shared', 'loaded' => 'Text/P.php'];
        yield 'psr-0 of the project above the link, that gives neither class' => ['manifests' => ['shared' => $autoload(['classmap' => ['Text/']]), 'site' => $autoload(['psr-0' => ['' => 'helpers/']])], 'links' => $shared, 'from' => 'shared', 'loaded' => 'Text/P.php'];
    }

    /**
     * The class map names the file of a class a condition stands before as
     * any other: Composer includes it, and what a library declares under
     * that name is not read.
     */
    #[Test]
    #[DataProvider('provideConditions')]
    public function test_a_class_under_a_condition_is_read_where_the_class_map_leads(string $opens, string $closes): void
    {
        $declares = "<?php\nnamespace Shared;\n%sfinal class P { const RE = '%s'; }%s\n";
        $project = $this->makeProject([
            'site/app/Q.php' => "<?php\npreg_match(\\Shared\\P::RE, 'x');\n",
            'site/app/any.php' => sprintf($declares, $opens, '/own(/', $closes),
            'site/composer.json' => '{"autoload": {"classmap": ["app/"]}}',
            'site/vendor/acme/P.php' => sprintf($declares, '', '/library(/', ''),
        ]);

        $map = self::classMapOf($project.'/site');
        if (null !== $map) {
            $this->assertSame(realpath($project.'/site/app/any.php'), realpath($map['Shared\P'] ?? ''));
        }

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame(['/own(/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $name);
        }
    }

    /**
     * @return iterable<string, array{opens: string, closes: string}>
     */
    public static function provideConditions(): iterable
    {
        yield 'none' => ['opens' => '', 'closes' => ''];
        yield 'the class is missing' => ['opens' => "if (!\\class_exists(P::class)) {\n", 'closes' => "\n}"];
        yield 'a version of PHP' => ['opens' => "if (\\PHP_VERSION_ID >= 80100) {\n", 'closes' => "\n}"];
    }

    /**
     * The composer.json of the project is the one of its directory, whatever
     * libraries the run reads: a part of vendor/, none, or those of another
     * place, whose own composer.json says nothing of the project.
     *
     * @param list<string> $libraries
     */
    #[Test]
    #[DataProvider('provideLibraryPaths')]
    public function test_the_composer_json_of_the_project_is_read_whatever_the_library_paths(array $libraries): void
    {
        $project = $this->makeProject([
            'site/app/Q.php' => "<?php\npreg_match(\\Shared\\P::RE, 'x');\n",
            'site/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "helpers/shared/lib/"}}}',
            'site/helpers/.keep' => '',
            'site/vendor/acme/.keep' => '',
            'other/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "../shared/tests/"}}}',
            'other/libraries/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"Else\\\\": "src/"}}}',
            'shared/lib/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/own(/'; }\n",
            'shared/tests/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/tests(/'; }\n",
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

        $map = self::classMapOf($project.'/site');
        if (null !== $map) {
            $this->assertSame(realpath($project.'/shared/lib/P.php'), realpath($map['Shared\P'] ?? ''));
        }

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract(
                [$project.'/site/app'],
                ['vendor'],
                declarationPaths: [$project.'/site/app', $project.'/site/helpers'],
                vendorPaths: array_map(static fn (string $path): string => $project.'/'.$path, $libraries),
                projectDirectory: $project.'/site',
            );

            $this->assertSame(['/own(/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $name);
        }
    }

    /**
     * @return iterable<string, array{libraries: list<string>}>
     */
    public static function provideLibraryPaths(): iterable
    {
        yield 'vendor/' => ['libraries' => ['site/vendor']];
        yield 'a part of vendor/' => ['libraries' => ['site/vendor/acme']];
        yield 'none' => ['libraries' => []];
        yield 'the libraries of another place' => ['libraries' => ['other/libraries']];
        yield 'vendor/ and the libraries of another place' => ['libraries' => ['site/vendor', 'other/libraries']];
    }

    /**
     * A file is looked for among the paths autoloaded through the
     * directories above it, never by going through every composer.json:
     * sixteen times the packages, each with as many files, take sixteen
     * times as long, where that took some hundred and forty.
     */
    #[Test]
    public function test_what_is_loaded_is_told_in_time_linear_in_the_packages(): void
    {
        $sites = ['few' => $this->linkPackages(20), 'many' => $this->linkPackages(320)];
        $this->assertCount(200, self::filesAside($sites['few']));
        $this->assertCount(3200, self::filesAside($sites['many']));

        $seconds = CpuClock::leastInTurn(array_map(static fn (string $site): \Closure => static function () use ($site): void {
            self::filesAside($site);
        }, $sites));

        $this->assertLessThan(64 * $seconds['few'], $seconds['many'], \sprintf('%.5f s for 20 packages, %.5f s for 320', $seconds['few'], $seconds['many']));
    }

    /**
     * What a file says does not depend on the path that leads to it: the
     * classes of a file, and the paths of a composer.json, are read once,
     * where each link above them cost a read.
     *
     * @param int          $methods the methods of the class the directory holds
     * @param int          $scripts the entries of its composer.json that say nothing of the autoload
     * @param bool         $cut     whether its composer.json ends before its last brace
     * @param list<string> $aside   its files nothing loads
     */
    #[Test]
    #[DataProvider('provideLargeFiles')]
    public function test_a_file_is_read_once_whatever_the_links_that_lead_to_it(int $methods, int $scripts, bool $cut, array $aside): void
    {
        $manifest = json_encode(['autoload' => ['psr-4' => ['Shared\\' => 'src/']], 'extra' => array_fill(0, $scripts, ['script' => ['one', 'two']])], \JSON_THROW_ON_ERROR);
        $walks = [];
        foreach (['few' => 5, 'many' => 80] as $size => $links) {
            $project = $this->makeProject([
                'site/composer.json' => '{"autoload": {"psr-4": {"App\\\\": "helpers/"}}}',
                'site/helpers/.keep' => '',
                'site/vendor/.keep' => '',
                'shared/composer.json' => $cut ? substr($manifest, 0, -1) : $manifest,
                'shared/tests/Large.php' => "<?php\nnamespace Shared;\nfinal class Large\n{\n".str_repeat("    public function number(int \$a): int { return \$a + 1; }\n", $methods)."}\n",
            ]);
            for ($i = 0; $i < $links; $i++) {
                $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/link'.$i));
            }
            // No path gives the class App\link0\tests\Large the file declares.
            $this->assertSame($aside, self::filesAside($project.'/site'), $size);
            $walks[$size] = static function () use ($project): void {
                self::filesAside($project.'/site');
            };
        }

        $seconds = CpuClock::leastInTurn($walks);

        $this->assertGreaterThan(0.0003, $seconds['few']);
        $this->assertLessThan(4 * $seconds['few'], $seconds['many'], \sprintf('%.5f s for 5 links, %.5f s for 80', $seconds['few'], $seconds['many']));
    }

    /**
     * @return iterable<string, array{methods: int, scripts: int, cut: bool, aside: list<string>}>
     */
    public static function provideLargeFiles(): iterable
    {
        yield 'a class' => ['methods' => 2500, 'scripts' => 0, 'cut' => false, 'aside' => ['Large.php']];
        yield 'a composer.json' => ['methods' => 0, 'scripts' => 30000, 'cut' => false, 'aside' => ['Large.php']];
        // It says nothing of what is loaded, and is no reason to read it again.
        yield 'a composer.json that is no JSON' => ['methods' => 0, 'scripts' => 30000, 'cut' => true, 'aside' => []];
    }

    /**
     * Ten packages that link one another, as node_modules/ holds them, have
     * more paths to a file than can be followed: 9 links lead to each, 72
     * go through two, 504 through three. The search ends all the same, and
     * a file whose paths it did not all follow counts as loaded. One with a
     * few paths is told as ever.
     */
    #[Test]
    public function test_packages_that_link_one_another_are_told(): void
    {
        $files = ['site/helpers/.keep' => '', 'site/vendor/.keep' => '', 'shared/composer.json' => '{"autoload": {"classmap": ["lib/"], "exclude-from-classmap": ["**/T.php"]}}', 'shared/bin/script.php' => ''];
        for ($i = 0; $i < 10; $i++) {
            $files['shared/lib/p'.$i.'/T.php'] = '';
            $files['shared/lib/p'.$i.'/node_modules/.keep'] = '';
        }
        $project = $this->makeProject($files);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));
        for ($i = 0; $i < 10; $i++) {
            for ($j = 0; $j < 10; $j++) {
                if ($i !== $j) {
                    $this->assertTrue(symlink($project.'/shared/lib/p'.$j, $project.'/shared/lib/p'.$i.'/node_modules/p'.$j));
                }
            }
        }

        $this->assertSame(['script.php'], self::filesAside($project.'/site'));
    }

    /**
     * A directory linked more often than the paths of a file are followed,
     * each time but one below a directory the class map leaves out: Composer
     * maps the file by the path left. The one of tests/, which every path
     * leaves out, has a single one, and does not hide it.
     */
    #[Test]
    #[DataProvider('provideLinksLeftOut')]
    public function test_a_file_linked_often_below_what_the_class_map_leaves_out_is_loaded(int $links): void
    {
        $project = $this->makeProject([
            'site/app/Q.php' => "<?php\npreg_match(\\Shared\\P::RE, 'x');\n",
            'site/composer.json' => '{"autoload": {"classmap": ["helpers/"], "exclude-from-classmap": ["helpers/z/", "helpers/fakes/"]}}',
            'site/helpers/a/.keep' => '',
            'site/helpers/z/.keep' => '',
            'site/vendor/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"Else\\\\": "src/"}}}',
            'shared/lib/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/own(/'; }\n",
            'fakes/composer.json' => '{"autoload": {"psr-4": {"Else\\\\": "src/"}}}',
            'fakes/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/fake(/'; }\n",
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/a/shared'));
        $this->assertTrue(symlink($project.'/fakes', $project.'/site/helpers/fakes'));
        for ($i = 0; $i < $links; $i++) {
            $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/z/link'.$i));
        }

        $map = self::classMapOf($project.'/site');
        if (null !== $map) {
            $this->assertSame(realpath($project.'/shared/lib/P.php'), realpath($map['Shared\P'] ?? ''));
        }

        $this->assertSame(['fakes/P.php'], self::filesAside($project.'/site', 2));
        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame(['/own(/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $name);
        }
    }

    /**
     * @return iterable<string, array{links: int}>
     */
    public static function provideLinksLeftOut(): iterable
    {
        yield 'as many as are followed' => ['links' => 90];
        yield 'more than are followed' => ['links' => 120];
    }

    /**
     * The files of what the site links that no composer.json autoloads,
     * each by the last names of its path.
     *
     * @return list<string>
     */
    private static function filesAside(string $site, int $names = 1): array
    {
        $aside = [];
        foreach (DeclarationFiles::walk([$site.'/helpers'], [], static fn (string $path): bool => str_ends_with($path, '.php'), [$site.'/vendor']) as $isAside => $file) {
            if ($isAside) {
                $aside[] = implode('/', \array_slice(explode('/', $file), -$names));
            }
        }

        return $aside;
    }

    /**
     * The class map Composer writes for the package in the directory, its
     * "autoload-dev" included, with "/" in the path of each file; null where
     * no Composer runs. The package requires nothing, so nothing is fetched.
     *
     * @return array<string, string>|null
     */
    private static function classMapOf(string $package): ?array
    {
        $vendor = \dirname($package).'/composer';
        $environment = ['COMPOSER_VENDOR_DIR' => $vendor, 'COMPOSER_HOME' => $vendor, 'COMPOSER_CACHE_DIR' => $vendor, 'COMPOSER_ALLOW_SUPERUSER' => '1', 'COMPOSER_DISABLE_NETWORK' => '1'];
        $before = array_map(getenv(...), array_combine(array_keys($environment), array_keys($environment)));
        foreach ($environment as $name => $value) {
            putenv($name.'='.$value);
        }

        try {
            exec('composer dump-autoload --optimize --dev --no-interaction --no-plugins --no-scripts --working-dir='.escapeshellarg($package).' 2>&1', $output, $status);
        } finally {
            foreach ($before as $name => $value) {
                putenv(false === $value ? $name : $name.'='.$value);
            }
        }

        $file = $vendor.'/composer/autoload_classmap.php';
        $map = 0 === $status && is_file($file) ? require $file : null;
        if (!\is_array($map)) {
            return null;
        }

        $classes = [];
        foreach ($map as $class => $path) {
            if (\is_string($class) && \is_string($path)) {
                $classes[$class] = Path::fromHost($path);
            }
        }

        return $classes;
    }

    /**
     * A site that links as many packages below helpers/, each autoloading
     * twenty directories, and none of its ten files.
     */
    private function linkPackages(int $packages): string
    {
        $directories = array_map(static fn (int $i): string => 'src/'.$i.'/', range(1, 20));
        $files = ['site/helpers/.keep' => '', 'site/vendor/.keep' => ''];
        for ($i = 0; $i < $packages; $i++) {
            $files['p'.$i.'/composer.json'] = json_encode(['autoload' => ['psr-4' => ['P'.$i.'\\' => $directories]]], \JSON_THROW_ON_ERROR);
            for ($j = 0; $j < 10; $j++) {
                $files['p'.$i.'/tests/T'.$j.'.php'] = '';
            }
        }

        $project = $this->makeProject($files);
        for ($i = 0; $i < $packages; $i++) {
            $this->assertTrue(symlink($project.'/p'.$i, $project.'/site/helpers/p'.$i));
        }

        return $project.'/site';
    }
}
