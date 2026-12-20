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
}
