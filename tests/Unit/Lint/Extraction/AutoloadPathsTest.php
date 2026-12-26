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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PHPRegex\Linter\Extraction\AutoloadedFiles;
use PHPRegex\Linter\Extraction\AutoloadPaths;
use PHPRegex\Parser\Text\Path;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AutoloadPathsTest extends TestCase
{
    use TemporaryProject;

    /**
     * A ".." after a link leaves the directory the link leads to, and
     * Windows, which takes it back by the text, the one the link stands in:
     * a path out of the package is spelled with none, from where the
     * package really is.
     */
    #[Test]
    #[DataProvider('provideAutoloads')]
    public function test_a_path_out_of_a_linked_package_starts_where_the_package_is(string $autoload): void
    {
        $project = $this->makeProject([
            'site/helpers/.keep' => '',
            'code/shared/composer.json' => '{"autoload": '.$autoload.'}',
            'code/shared/src/P.php' => "<?php\n",
            'code/common/src/P.php' => "<?php\n",
            'code/common/boot.php' => "<?php\n",
            'top/P.php' => "<?php\n",
        ]);
        $link = $project.'/site/helpers/shared';
        $this->assertTrue(symlink($project.'/code/shared', $link));
        $code = Path::fromHost((string) realpath($project.'/code'));

        $paths = AutoloadPaths::of($link);

        $this->assertInstanceOf(AutoloadPaths::class, $paths);
        $spelled = [...$paths->directories, ...$paths->files];
        $this->assertSame([$link.'/src', $code.'/common/src', \dirname($code).'/top', $code.'/common/boot.php'], $spelled);
        foreach ($spelled as $path) {
            $this->assertFileExists($path);
        }
    }

    /**
     * @return iterable<string, array{autoload: string}>
     */
    public static function provideAutoloads(): iterable
    {
        yield 'psr-4 and files' => ['autoload' => '{"psr-4": {"App\\\\": ["src/", "../common/src", "../../top"]}, "files": ["../common/boot.php"]}'];
        yield 'psr-0' => ['autoload' => '{"psr-0": {"App\\\\": ["src/", "./../common/src", "src/../../../top/"]}, "files": ["src/../../common/./boot.php"]}'];
        yield 'a class map' => ['autoload' => '{"classmap": ["src", "../common/src", "../../top", "../common/boot.php"]}'];
        yield 'a class map with a star' => ['autoload' => '{"classmap": ["sr*", "../common/s*", "../../t*", "../common/b*.php"]}'];
    }

    /**
     * What "exclude-from-classmap" leaves out is left out whichever way the
     * path of the class map and its own lead there.
     */
    #[Test]
    #[DataProvider('provideExclusions')]
    public function test_an_exclusion_names_the_directory_it_leads_to(string $path, string $excluded): void
    {
        $project = $this->makeProject([
            'site/helpers/.keep' => '',
            'shared/composer.json' => json_encode(['autoload' => ['classmap' => [$path], 'exclude-from-classmap' => [$excluded]]], \JSON_THROW_ON_ERROR),
            'shared/lib/P.php' => "<?php\n",
            'shared/lib/Tests/P.php' => "<?php\n",
            'shared/lib/TestsOf/P.php' => "<?php\n",
        ]);
        $link = $project.'/site/helpers/shared';
        $this->assertTrue(symlink($project.'/shared', $link));

        $paths = AutoloadPaths::of($link);

        $this->assertInstanceOf(AutoloadPaths::class, $paths);
        foreach ([$link, $project.'/shared'] as $root) {
            $this->assertFalse($paths->excludes($root.'/lib/P.php', 0));
            $this->assertTrue($paths->excludes($root.'/lib/Tests', 0));
            $this->assertTrue($paths->excludes($root.'/lib/Tests/P.php', 0));
            $this->assertFalse($paths->excludes($root.'/lib/TestsOf/P.php', 0));
        }

        $files = new AutoloadedFiles([$paths]);
        $this->assertTrue($files->has((string) realpath($project.'/shared/lib/P.php')));
        $this->assertFalse($files->has((string) realpath($project.'/shared/lib/Tests/P.php')));
        $this->assertTrue($files->has((string) realpath($project.'/shared/lib/TestsOf/P.php')));
        $this->assertFalse($files->has((string) realpath($project.'/shared/composer.json')));
    }

    /**
     * @return iterable<string, array{path: string, excluded: string}>
     */
    public static function provideExclusions(): iterable
    {
        foreach (['lib', '../shared/lib', 'lib/../../shared/lib/'] as $path) {
            foreach (['lib/Tests', '../shared/lib/Tests/', 'lib/../lib/Tests', '**/Tests', '../shared/*/Tests'] as $excluded) {
                yield $path.' without '.$excluded => ['path' => $path, 'excluded' => $excluded];
            }
        }
    }
}
