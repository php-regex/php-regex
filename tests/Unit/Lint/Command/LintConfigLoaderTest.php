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

namespace PHPRegex\Tests\Unit\Lint\Command;

use PHPRegex\Linter\Config\LintArguments;
use PHPRegex\Linter\Config\LintConfigLoader;
use PHPRegex\Linter\Config\LintDefaultsBuilder;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LintConfigLoaderTest extends TestCase
{
    use TemporaryProject;

    /**
     * A UTF-8 byte order mark, which some Windows editors write, is refused
     * as Composer refuses it in composer.json: named, with what to do.
     */
    #[Test]
    public function test_a_config_file_that_starts_with_a_byte_order_mark_is_refused_by_name(): void
    {
        $directory = $this->makeProject(['regex.json' => "\xEF\xBB\xBF{\"paths\": [\"src\"], \"jobs\": 2}"]);

        $result = (new LintConfigLoader())->load($directory);

        $this->assertSame('Config file starts with a UTF-8 byte order mark; save it without one: '.$directory.'/regex.json', $result->error);
        $this->assertSame([], $result->config);
    }

    /**
     * A regex.json that is a directory is named as one, not as a file that
     * holds no JSON.
     */
    #[Test]
    public function test_a_config_file_that_is_a_directory_is_named_as_one(): void
    {
        $directory = $this->makeProject(['regex.json/keep' => '']);

        $result = (new LintConfigLoader())->load($directory);

        $this->assertSame('Config file is a directory, not a file: '.$directory.'/regex.json', $result->error);
        $this->assertSame([], $result->config);
    }

    #[Test]
    // A mode without read bits: Windows reads the file all the same.
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function test_load_reads_and_normalizes_config(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);

        $configPath = $tempDir.'/regex.json';

        copy(__DIR__.'/../../../Fixtures/Config/paths_config.json', $configPath);

        chmod($configPath, 0o200);

        try {
            chdir($tempDir);

            $loader = new LintConfigLoader();
            $result = $loader->load();

            $this->assertNotNull($result->error);
            $this->assertStringContainsString('Failed to read config file', (string) $result->error);
        } finally {
            chmod($configPath, 0o600);
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }

    #[Test]
    public function test_load_returns_error_on_non_object_json(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);

        $configPath = $tempDir.'/regex.json';
        copy(__DIR__.'/../../../Fixtures/Config/string_config.json', $configPath);

        try {
            chdir($tempDir);

            $loader = new LintConfigLoader();
            $result = $loader->load();

            $this->assertNotNull($result->error);
            $this->assertStringContainsString('Config file must contain a JSON object', (string) $result->error);
        } finally {
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }

    #[Test]
    public function test_load_returns_error_on_numeric_keys(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);

        $configPath = $tempDir.'/regex.json';
        copy(__DIR__.'/../../../Fixtures/Config/array_config.json', $configPath);

        try {
            chdir($tempDir);

            $loader = new LintConfigLoader();
            $result = $loader->load();

            $this->assertNotNull($result->error);
            $this->assertStringContainsString('Config file must contain a JSON object', (string) $result->error);
        } finally {
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }

    #[Test]
    public function test_load_normalizes_optimizations_config(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);

        $configPath = $tempDir.'/regex.json';
        copy(__DIR__.'/../../../Fixtures/Config/optimizations_config.json', $configPath);

        try {
            chdir($tempDir);

            $loader = new LintConfigLoader();
            $result = $loader->load();

            $this->assertNull($result->error);
            $this->assertSame(['checks' => ['optimizations' => ['options' => [
                'digits' => false,
                'ranges' => true,
                'canonicalizeCharClasses' => false,
                'possessive' => false,
                'factorize' => false,
            ]]]], $result->config);
        } finally {
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }

    #[Test]
    public function test_load_normalizes_extraction_config(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);

        $configPath = $tempDir.'/regex.json';
        copy(__DIR__.'/../../../Fixtures/Config/extraction_config.json', $configPath);

        try {
            chdir($tempDir);

            $loader = new LintConfigLoader();
            $result = $loader->load();

            $this->assertNull($result->error);
            $this->assertSame([
                'extraction' => [
                    'interop' => ['composer-pcre', 'nette-utils'],
                    'functions' => ['App\\Support\\Str::matches#1', 'regex_check'],
                ],
            ], $result->config);
        } finally {
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }

    /**
     * An unknown preset in regex.json is an error, which lists the presets
     * when no name is near: left out, it would leave a list that reads
     * fewer calls than meant.
     */
    #[Test]
    public function test_load_refuses_an_unknown_interop_preset(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);

        $configPath = $tempDir.'/regex.json';
        copy(__DIR__.'/../../../Fixtures/Config/invalid_extraction_config.json', $configPath);

        try {
            chdir($tempDir);

            $loader = new LintConfigLoader();
            $result = $loader->load();

            $this->assertSame('Invalid "extraction.interop" in '.getcwd().'/regex.json: unknown preset "not-a-preset"; expected a list of distinct presets among composer-pcre, nette-utils, spatie-regex, illuminate-support, phpunit, webmozart-assert, beberlei-assert, symfony-validator.', $result->error);
            $this->assertSame([], $result->config);
        } finally {
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }

    /**
     * A function spec of regex.json the lint cannot read is left out with
     * a warning.
     */
    #[Test]
    public function test_load_warns_about_a_malformed_pattern_function(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);
        $configPath = $tempDir.'/regex.json';
        file_put_contents($configPath, '{"extraction": {"functions": ["x#1$", "x#a", "App\\\\grep#1$expression"]}}');

        try {
            chdir($tempDir);

            $result = (new LintConfigLoader())->load();

            $this->assertNull($result->error);
            $this->assertSame(['Malformed pattern function "x#1$", ignored.', 'Malformed pattern function "x#a", ignored.'], $result->warnings);
            $this->assertSame(['App\grep#1$expression'], LintArguments::fromDefaults((new LintDefaultsBuilder())->build($result->config))->patternFunctions);
        } finally {
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }

    #[Test]
    public function test_load_normalizes_checks_config(): void
    {
        $cwd = getcwd();
        $this->assertIsString($cwd);

        $tempDir = sys_get_temp_dir().'/regex-parser-config-'.uniqid('', true);
        mkdir($tempDir, 0o700, true);

        $configPath = $tempDir.'/regex.json';
        copy(__DIR__.'/../../../Fixtures/Config/checks_config.json', $configPath);

        try {
            chdir($tempDir);

            $loader = new LintConfigLoader();
            $result = $loader->load();

            $this->assertNull($result->error);
            $this->assertSame([
                'checks' => [
                    'validation' => [
                        'enabled' => false,
                    ],
                    'redos' => [
                        'enabled' => true,
                        'mode' => 'confirmed',
                        'threshold' => 'critical',
                    ],
                    'optimizations' => [
                        'enabled' => false,
                        'minSavings' => 3,
                        'options' => [
                            'digits' => false,
                            'ranges' => false,
                            'canonicalizeCharClasses' => true,
                            'possessive' => true,
                            'factorize' => true,
                            'minQuantifierCount' => 5,
                            'verifyWithAutomata' => false,
                        ],
                    ],
                ],
            ], $result->config);
        } finally {
            chdir($cwd);
            @unlink($configPath);
            @rmdir($tempDir);
        }
    }
}
