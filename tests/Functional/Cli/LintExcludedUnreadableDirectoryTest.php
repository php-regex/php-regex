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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A directory the lint excludes is not entered: one it cannot read, a cache
 * a container wrote as another user, leaves the run as it would be without
 * it, where the walk stopped the whole run on it.
 */
#[RequiresOperatingSystem('Linux|Darwin')] // chmod 0o000 keeps a directory readable on Windows
final class LintExcludedUnreadableDirectoryTest extends TestCase
{
    use RunsRegexCli;
    use TemporaryProject;

    private const PHP_FILE = <<<'PHP'
        <?php

        preg_match('/a{1}/', $s);

        PHP;

    private const TEMPLATE = "{% if x matches '/a{1}/' %}{% endif %}\n";

    /**
     * @param array<string, mixed> $config  regex.json, when the excludes are its own
     * @param list<string>         $options
     */
    #[Test]
    #[DataProvider('provideExcludes')]
    public function test_an_excluded_directory_the_lint_cannot_read_is_passed_over(array $config, array $options): void
    {
        $files = ['src/a.php' => self::PHP_FILE, 'var/cache/b.php' => self::PHP_FILE, 'var/cache/c.html.twig' => self::TEMPLATE];
        if ([] !== $config) {
            $files['regex.json'] = (string) json_encode($config);
        }
        $project = $this->enterProject($files);
        $this->assertTrue(chmod($project.'/var/cache', 0o000));

        try {
            [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', '.', '--format=json', '--jobs=1', ...$options]);
        } finally {
            chmod($project.'/var/cache', 0o700);
        }

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $document = JsonContract::decodeDocument($stdout);
        JsonContract::assertShape('lint', $document);
        $files = [];
        foreach (JsonContract::asArray($document['results'] ?? null) as $result) {
            $file = JsonContract::asArray($result)['file'] ?? null;
            $this->assertIsString($file);
            $files[$file] = true;
        }
        $this->assertSame(['src/a.php'], array_keys($files));
    }

    /**
     * @return iterable<string, array{config: array<string, mixed>, options: list<string>}>
     */
    public static function provideExcludes(): iterable
    {
        yield 'by its name' => ['config' => [], 'options' => ['--exclude=cache']];
        yield 'by its path' => ['config' => [], 'options' => ['--exclude=var/cache']];
        yield 'by a directory above it' => ['config' => [], 'options' => ['--exclude=var']];
        yield 'by its path behind "./"' => ['config' => [], 'options' => ['--exclude=./var/cache/']];
        yield 'in regex.json' => ['config' => ['exclude' => ['var/cache']], 'options' => []];
        yield 'without the templates' => ['config' => [], 'options' => ['--exclude=var/cache', '--no-twig']];
    }

    /**
     * A directory the lint walks and cannot read stops the run, named in
     * the library's words: the run would otherwise judge part of the paths
     * it was given.
     *
     * @param list<string> $paths
     */
    #[Test]
    #[DataProvider('provideUnreadableWalks')]
    public function test_a_directory_the_lint_cannot_read_stops_the_run_and_is_named(array $paths, int $mode, string $named): void
    {
        $project = $this->enterProject(['src/a.php' => self::PHP_FILE, 'var/cache/b.php' => self::PHP_FILE, 'var/cache/deep/c.php' => self::PHP_FILE]);
        $this->assertTrue(chmod($project.'/var/cache', $mode));

        try {
            [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', ...$paths, '--jobs=1']);
            [$jsonExitCode, $json] = $this->runRegex(['lint', ...$paths, '--jobs=1', '--format=json']);
        } finally {
            chmod($project.'/var/cache', 0o700);
        }

        $message = 'Failed to collect patterns: The directory "'.$named.'" cannot be read.';
        $this->assertSame(1, $exitCode, $stdout.$stderr);
        $this->assertStringEndsWith('Error: '.$message."\n", $stderr);
        $this->assertStringNotContainsString('RecursiveDirectoryIterator', $stdout);
        $this->assertSame(1, $jsonExitCode, $json);
        $document = JsonContract::decodeDocument($json);
        JsonContract::assertShape('error', $document);
        $this->assertSame(['error' => $message, 'stage' => 'collect'], $document);
    }

    /**
     * @return iterable<string, array{paths: list<string>, mode: int, named: string}>
     */
    public static function provideUnreadableWalks(): iterable
    {
        yield 'below the directory walked' => ['paths' => ['.'], 'mode' => 0o000, 'named' => './var/cache'];
        yield 'the directory walked' => ['paths' => ['src', 'var/cache'], 'mode' => 0o000, 'named' => 'var/cache'];
        // Its names are listed, the files under them cannot be reached.
        yield 'a directory without the search permission' => ['paths' => ['.'], 'mode' => 0o444, 'named' => './var/cache'];
    }
}
