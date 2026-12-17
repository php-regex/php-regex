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

namespace PHPRegex\Tests\Unit\Packages;

use PHPRegex\Tests\TestUtils\PackageDependencyConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The configuration the dependency analyser runs with on one package
 * installed alone: the installed copy is the only path scanned, and what
 * the manifest suggests may be used without being required.
 */
final class PackageDependencyConfigTest extends TestCase
{
    #[Test]
    public function test_the_installed_copy_is_the_only_path_scanned(): void
    {
        $configuration = PackageDependencyConfig::configuration(['name' => 'php-regex/regex-x'], 'vendor/php-regex/regex-x');

        $this->assertStringStartsWith("<?php\n", $configuration);
        $this->assertStringContainsString('->disableComposerAutoloadPathScan()', $configuration);
        $this->assertStringContainsString("->addPathToScan(__DIR__.'/vendor/php-regex/regex-x', isDev: false)", $configuration);
        // the package's own classes are not a dependency of the package
        $this->assertStringContainsString("->ignoreErrorsOnPackage('php-regex/regex-x', [ErrorType::SHADOW_DEPENDENCY])", $configuration);
        // what a manifest suggests may well be unused by the sources
        $this->assertStringContainsString('->disableReportingUnmatchedIgnores()', $configuration);
        $this->assertStringNotContainsString('ignoreErrorsOnPackages', $configuration, 'Nothing suggested, nothing allowed.');
        $this->assertStringNotContainsString('ignoreErrorsOnExtensions', $configuration, 'Nothing suggested, nothing allowed.');
        $this->assertStringNotContainsString('nikic/php-parser', $configuration);
        $this->assertStringNotContainsString('ignoreErrorsOnPath', $configuration);
        $written = $this->written($configuration);

        try {
            $this->assertSame('No syntax errors detected in '.$written, trim((string) shell_exec(escapeshellarg(\PHP_BINARY).' -d auto_prepend_file= -l '.escapeshellarg($written).' 2>&1')));
        } finally {
            unlink($written);
        }
    }

    #[Test]
    public function test_what_the_manifest_suggests_may_be_used_without_being_required(): void
    {
        $manifest = ['name' => 'php-regex/regex-x', 'suggest' => ['ext-posix' => 'For TTY detection.', 'nikic/php-parser' => 'To extract patterns.', 'ext-intl' => 'For names.']];

        $configuration = PackageDependencyConfig::configuration($manifest, 'vendor/php-regex/regex-x');

        $this->assertStringContainsString("->ignoreErrorsOnPackages(['nikic/php-parser'], [ErrorType::SHADOW_DEPENDENCY])", $configuration);
        $this->assertStringContainsString("->ignoreErrorsOnExtensions(['ext-posix', 'ext-intl'], [ErrorType::SHADOW_DEPENDENCY])", $configuration);
        $this->assertSame(1, substr_count($configuration, 'ignoreErrorsOnPackages'));
        $this->assertSame(1, substr_count($configuration, 'ignoreErrorsOnExtensions'));
    }

    #[Test]
    public function test_a_manifest_suggesting_extensions_alone_allows_no_package(): void
    {
        $configuration = PackageDependencyConfig::configuration(['name' => 'php-regex/regex-x', 'suggest' => ['ext-pcntl' => 'To fork.']], 'vendor/php-regex/regex-x');

        $this->assertStringNotContainsString('ignoreErrorsOnPackages', $configuration);
        $this->assertStringContainsString("->ignoreErrorsOnExtensions(['ext-pcntl'], [ErrorType::SHADOW_DEPENDENCY])", $configuration);
    }

    /**
     * A bridge reaches php-parser through its host, which runs on it:
     * PHPStan and Rector ship it inside their phar, where the run installs
     * a copy beside the phar to read the classes; Psalm requires it, so the
     * copy is already there. None of them is a requirement of the bridge,
     * which could only conflict with the host's.
     *
     * @return iterable<string, array{require: string, helpers: list<string>}>
     */
    public static function provideHostsCarryingPhpParser(): iterable
    {
        yield 'PHPStan' => ['require' => 'phpstan/phpstan', 'helpers' => ['nikic/php-parser']];
        yield 'Rector' => ['require' => 'rector/rector', 'helpers' => ['nikic/php-parser']];
        yield 'Psalm' => ['require' => 'vimeo/psalm', 'helpers' => []];
    }

    /**
     * @param list<string> $helpers
     */
    #[Test]
    #[DataProvider('provideHostsCarryingPhpParser')]
    public function test_a_host_that_carries_php_parser_provides_it_to_its_bridge(string $require, array $helpers): void
    {
        $manifest = ['name' => 'php-regex/regex-x', 'require' => [$require => '^2.0']];

        $this->assertStringContainsString("->ignoreErrorsOnPackage('nikic/php-parser', [ErrorType::SHADOW_DEPENDENCY])", PackageDependencyConfig::configuration($manifest, 'vendor/php-regex/regex-x'));
        $this->assertSame($helpers, PackageDependencyConfig::helpers($manifest));
    }

    #[Test]
    public function test_the_symfony_container_dsl_is_read_as_functions_the_loader_declares(): void
    {
        $manifest = ['name' => 'php-regex/regex-x', 'require' => ['symfony/dependency-injection' => '^7.4']];

        $this->assertStringContainsString("->ignoreErrorsOnPath(__DIR__.'/vendor/php-regex/regex-x/Resources/config', [ErrorType::UNKNOWN_FUNCTION])", PackageDependencyConfig::configuration($manifest, 'vendor/php-regex/regex-x'));
    }

    /**
     * A bridge requires what a sibling it requires suggests, for the
     * releases it supports, though its sources reach it only through that
     * sibling: the requirement may go unused, and nothing else may.
     */
    #[Test]
    public function test_a_requirement_a_required_package_suggests_may_go_unused(): void
    {
        $manifest = ['name' => 'php-regex/regex-x', 'require' => ['php' => '>=8.1', 'php-regex/regex-y' => 'self.version', 'symfony/console' => '^6.4|^7.4|^8.0', 'symfony/yaml' => '^7.4', 'illuminate/support' => '^12.0']];
        $requirements = [
            'php-regex/regex-y' => ['name' => 'php-regex/regex-y', 'suggest' => ['symfony/console' => 'To run the commands.', 'symfony/routing' => 'To read routes.', 'ext-intl' => 'For names.']],
            // a library's suggestion is no floor of the package's own
            'illuminate/support' => ['name' => 'illuminate/support', 'suggest' => ['symfony/yaml' => 'To read YAML.']],
        ];

        $configuration = PackageDependencyConfig::configuration($manifest, 'vendor/php-regex/regex-x', $requirements);

        $this->assertStringContainsString("->ignoreErrorsOnPackages(['symfony/console'], [ErrorType::UNUSED_DEPENDENCY])", $configuration);
        $this->assertSame(1, substr_count($configuration, 'UNUSED_DEPENDENCY'));
        $this->assertStringNotContainsString('symfony/routing', $configuration, 'Suggested, not required: nothing to allow.');
        $this->assertStringNotContainsString('symfony/yaml', $configuration, 'Required, suggested by no sibling it requires.');
        $this->assertStringNotContainsString('UNUSED_DEPENDENCY', PackageDependencyConfig::configuration($manifest, 'vendor/php-regex/regex-x'));
        $written = $this->written($configuration);

        try {
            $this->assertSame('No syntax errors detected in '.$written, trim((string) shell_exec(escapeshellarg(\PHP_BINARY).' -d auto_prepend_file= -l '.escapeshellarg($written).' 2>&1')));
        } finally {
            unlink($written);
        }
    }

    /**
     * A facade imports the classes its doc comment names: the package that
     * holds them is required, as every package requires the siblings it
     * imports, though no code of the facade calls them and the analyser
     * reads code alone.
     */
    #[Test]
    public function test_a_requirement_the_sources_import_is_used(): void
    {
        $manifest = ['name' => 'php-regex/regex-x', 'require' => ['php' => '>=8.1', 'php-regex/regex-y' => 'self.version', 'php-regex/regex-z' => 'self.version']];
        $requirements = [
            'php-regex/regex-y' => ['name' => 'php-regex/regex-y', 'autoload' => ['psr-4' => ['PHPRegex\\Y\\' => '']]],
            'php-regex/regex-z' => ['name' => 'php-regex/regex-z', 'autoload' => ['psr-4' => ['PHPRegex\\Z\\' => '']]],
        ];

        $configuration = PackageDependencyConfig::configuration($manifest, 'vendor/php-regex/regex-x', $requirements, ['PHPRegex\\Y\\Thing', 'Illuminate\\Support\\Facades\\Facade', 'PHPRegex\\Zed\\Other']);

        $this->assertStringContainsString("->ignoreErrorsOnPackages(['php-regex/regex-y'], [ErrorType::UNUSED_DEPENDENCY])", $configuration);
        $this->assertStringNotContainsString('regex-z', $configuration, 'Required, imported by nothing: a prefix is a namespace, not a string.');
        $this->assertStringNotContainsString('UNUSED_DEPENDENCY', PackageDependencyConfig::configuration($manifest, 'vendor/php-regex/regex-x', $requirements));
    }

    #[Test]
    public function test_the_imports_are_the_names_the_sources_use_or_qualify(): void
    {
        $directory = sys_get_temp_dir().'/php-regex-dependency-imports-'.bin2hex(random_bytes(4));
        mkdir($directory.'/Facades', 0o777, true);
        file_put_contents($directory.'/Facades/Regex.php', "<?php\n\nnamespace PHPRegex\\X\\Facades;\n\nuse Illuminate\\Support\\Facades\\Facade;\nuse function PHPRegex\\Y\\helper;\nuse PHPRegex\\Y\\Dialect;\n\n/**\n * @method static \\PHPRegex\\Z\\Result run(Dialect \$dialect)\n */\nfinal class Regex extends Facade {}\n");
        file_put_contents($directory.'/notes.txt', "use PHPRegex\\W\\Ignored;\n");

        try {
            $imports = PackageDependencyConfig::imports($directory);
        } finally {
            unlink($directory.'/Facades/Regex.php');
            unlink($directory.'/notes.txt');
            rmdir($directory.'/Facades');
            rmdir($directory);
        }
        sort($imports);

        $this->assertSame(['Illuminate\\Support\\Facades\\Facade', 'PHPRegex\\Y\\Dialect', 'PHPRegex\\Y\\helper', 'PHPRegex\\Z\\Result'], $imports);
    }

    #[Test]
    public function test_the_helpers_are_the_suggested_packages_and_nothing_else(): void
    {
        $manifest = ['name' => 'php-regex/regex-x', 'require' => ['symfony/console' => '^7.4'], 'suggest' => ['ext-posix' => 'TTY.', 'symfony/yaml' => 'YAML.', 'nikic/php-parser' => 'Parsing.']];

        $this->assertSame(['symfony/yaml', 'nikic/php-parser'], PackageDependencyConfig::helpers($manifest));
        $this->assertSame([], PackageDependencyConfig::helpers(['name' => 'php-regex/regex-x']));
    }

    private function written(string $configuration): string
    {
        $path = sys_get_temp_dir().'/php-regex-dependency-config-'.md5($configuration).'.php';
        file_put_contents($path, $configuration);

        return $path;
    }
}
