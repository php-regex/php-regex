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

namespace PHPRegex\Tests\Documentation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The demo applications: one folder per release line of each framework,
 * demo/<framework>/<version>, each locked on the lowest PHP of its line,
 * each installing this checkout and carrying the same demo. CI builds its
 * matrix from the folders and from the PHP each lock is resolved for.
 */
#[Group('documentation')]
final class DemoApplicationsTest extends TestCase
{
    /**
     * The files that carry the demo, the same in every application of a
     * framework.
     */
    private const DEMO_FILES = [
        'symfony' => [
            'config/bundles.php',
            'config/packages/php_regex.yaml',
            'src/Controller/RegexDemoController.php',
            'tests/RegexBridgeTest.php',
        ],
        'laravel' => [
            'routes/web.php',
            'tests/Feature/RegexBridgeTest.php',
        ],
    ];

    /**
     * @return \Generator<string, array{framework: string, version: string}>
     */
    public static function provideApplications(): \Generator
    {
        foreach (self::applications() as $framework => $versions) {
            foreach ($versions as $version) {
                yield $framework.'/'.$version => ['framework' => $framework, 'version' => $version];
            }
        }
    }

    /**
     * @return \Generator<string, array{framework: string}>
     */
    public static function provideFrameworks(): \Generator
    {
        foreach (\array_keys(self::DEMO_FILES) as $framework) {
            yield $framework => ['framework' => $framework];
        }
    }

    #[Test]
    public function test_every_framework_has_an_application_on_php_8_1(): void
    {
        foreach (self::applications() as $framework => $versions) {
            $this->assertNotSame([], $versions, \sprintf('demo/%s holds no application.', $framework));
            $this->assertSame(
                '8.1',
                self::minorOf(self::platformPhp(self::composerJson($framework, $versions[0]))),
                \sprintf('The oldest application of demo/%s is locked on PHP 8.1, the lowest PHP the package supports.', $framework),
            );
        }
    }

    #[Test]
    #[DataProvider('provideApplications')]
    public function test_demo_application_installs_this_checkout(string $framework, string $version): void
    {
        $composer = self::composerJson($framework, $version);

        $this->assertSame('2.x-dev', self::path($composer, 'require', 'php-regex/php-regex'));
        $this->assertSame('dev', self::path($composer, 'minimum-stability'));

        $repositories = self::path($composer, 'repositories');
        $this->assertIsArray($repositories);
        $this->assertContains(
            ['type' => 'path', 'url' => '../../..', 'options' => ['versions' => ['php-regex/php-regex' => '2.x-dev']]],
            $repositories,
            'The application installs the repository it sits in, three levels up.',
        );
    }

    #[Test]
    #[DataProvider('provideApplications')]
    public function test_demo_application_is_locked_on_the_lowest_php_of_its_release(string $framework, string $version): void
    {
        $composer = self::composerJson($framework, $version);
        $platform = self::platformPhp($composer);

        $required = self::path($composer, 'require', 'php');
        $this->assertIsString($required);
        $this->assertSame(1, preg_match('/\d+\.\d+/', $required, $lowest), $required);
        $this->assertSame($lowest[0], self::minorOf($platform), 'config.platform.php is the lowest PHP require.php admits.');

        $directory = self::directory($framework, $version);
        $this->assertFileExists($directory.'/.php-version', 'The application names its PHP in .php-version.');
        $this->assertSame(self::minorOf($platform), trim((string) file_get_contents($directory.'/.php-version')));

        $lock = self::json($directory.'/composer.lock');
        $this->assertSame($platform, self::path($lock, 'platform-overrides', 'php'), 'The lock is resolved for config.platform.php.');
    }

    #[Test]
    #[DataProvider('provideApplications')]
    public function test_demo_application_carries_the_demo_of_its_framework(string $framework, string $version): void
    {
        $versions = self::applications()[$framework];
        $newest = self::directory($framework, $versions[\count($versions) - 1]);
        $directory = self::directory($framework, $version);

        foreach (self::DEMO_FILES[$framework] as $file) {
            $this->assertFileExists($directory.'/'.$file);
            $this->assertFileEquals($newest.'/'.$file, $directory.'/'.$file, \sprintf('demo/%s/%s/%s differs from the newest application.', $framework, $version, $file));
        }
    }

    #[Test]
    #[DataProvider('provideFrameworks')]
    public function test_framework_readme_lists_every_application(string $framework): void
    {
        $readme = file_get_contents(\dirname(__DIR__, 2).'/demo/'.$framework.'/README.md');
        $this->assertIsString($readme);

        foreach (self::applications()[$framework] as $version) {
            $this->assertStringContainsString(\sprintf('[%1$s/](%1$s/)', $version), (string) $readme);
        }
    }

    /**
     * The versions of each framework, the oldest first.
     *
     * @return array<string, list<string>>
     */
    private static function applications(): array
    {
        $applications = [];
        foreach (\array_keys(self::DEMO_FILES) as $framework) {
            $versions = [];
            foreach (glob(\dirname(__DIR__, 2).'/demo/'.$framework.'/*/composer.json') ?: [] as $file) {
                $versions[] = basename(\dirname($file));
            }
            sort($versions, \SORT_NATURAL);
            $applications[$framework] = $versions;
        }

        return $applications;
    }

    private static function directory(string $framework, string $version): string
    {
        return \dirname(__DIR__, 2).'/demo/'.$framework.'/'.$version;
    }

    /**
     * @return array<mixed>
     */
    private static function composerJson(string $framework, string $version): array
    {
        return self::json(self::directory($framework, $version).'/composer.json');
    }

    /**
     * @return array<mixed>
     */
    private static function json(string $file): array
    {
        $contents = file_get_contents($file);
        self::assertIsString($contents, $file);
        $json = json_decode($contents, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json, $file);

        return $json;
    }

    /**
     * @param array<mixed> $json
     */
    private static function path(array $json, string ...$keys): mixed
    {
        $value = $json;
        foreach ($keys as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<mixed> $composer
     */
    private static function platformPhp(array $composer): string
    {
        $platform = self::path($composer, 'config', 'platform', 'php');
        self::assertIsString($platform, 'The application sets config.platform.php.');

        return $platform;
    }

    private static function minorOf(string $version): string
    {
        return implode('.', \array_slice(explode('.', $version), 0, 2));
    }
}
