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

namespace PHPRegex\Tests\Integration\Bridge\Symfony;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Symfony\Command\LintCommand;
use PHPRegex\Symfony\Command\SecurityCommand;
use PHPRegex\Tests\Support\BundleContainer;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreRule;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The bundle configuration once the container is compiled: the runtime
 * service keeps the running engine, the lint command judges for the
 * project's target (the bundle's php_version / pcre_version, else the
 * project's composer.json, like the CLI) and never inherits the runtime
 * validation, which only the running engine can do.
 */
final class BundleConfigurationTest extends TestCase
{
    use InstalledLocales;
    use PcreRule;
    use PhpUnitForwardCompat;

    /**
     * Valid from PCRE2 10.43 (variable-length lookbehind, PcreFeature::
     * VariableLengthLookbehind), refused by 10.40, the release PHP 8.2
     * bundles. preg_match() on this PHP (PCRE2 10.49) compiles it.
     */
    private const NEWER_ENGINE_ONLY = '/(?<=a{1,2})x/';

    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/regex-parser-bundle-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir.'/src', 0o700, true);
        file_put_contents(
            $this->projectDir.'/src/Pattern.php',
            "<?php\n\npreg_match('".self::NEWER_ENGINE_ONLY."', \$subject);\n",
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    #[Test]
    public function test_runtime_pcre_validation_is_off_on_a_debug_kernel(): void
    {
        $container = $this->compile([], debug: true);

        $this->assertFalse($this->runtimeValidationOf($this->regexService($container)->parser()));
    }

    #[Test]
    public function test_runtime_pcre_validation_is_on_when_asked(): void
    {
        $container = $this->compile(['runtime_pcre_validation' => true], debug: false);

        $this->assertTrue($this->runtimeValidationOf($this->regexService($container)->parser()));
    }

    #[Test]
    public function test_php_version_leaves_the_runtime_service_on_the_running_engine(): void
    {
        $container = $this->compile(['php_version' => '8.2', 'pcre_version' => '10.40']);

        $this->assertTrue($this->regexService($container)->target()->isRunningEngine());
    }

    #[Test]
    public function test_php_version_drives_the_lint_command_target(): void
    {
        $this->requiresBundledPcre2(80200, __FUNCTION__);
        $container = $this->compile(['php_version' => '8.2']);

        $report = $this->lint($container);

        $this->assertSame(1, $report['status']);
        $this->assertSame('8.2', $report['target']['php'] ?? null);
        $this->assertSame('10.40', $report['target']['pcre'] ?? null);
        $this->assertSame(1, $report['errors'], 'PHP 8.2 bundles PCRE2 10.40, which refuses a variable-length lookbehind.');
    }

    #[Test]
    public function test_pcre_version_alone_drives_the_lint_command_target(): void
    {
        $container = $this->compile(['pcre_version' => '10.42']);

        $report = $this->lint($container);

        $this->assertSame('10.42', $report['target']['pcre'] ?? null);
        $this->assertSame(1, $report['errors']);
    }

    #[Test]
    public function test_the_lint_command_does_not_inherit_runtime_validation(): void
    {
        $this->requiresBundledPcre2(80200, __FUNCTION__);
        // Runtime validation compiles with the running PHP, which cannot
        // judge PHP 8.2: handed to the lint command, it would make the
        // target unusable. The runtime service keeps it.
        $container = $this->compile(['runtime_pcre_validation' => true, 'php_version' => '8.2']);

        $this->assertTrue($this->runtimeValidationOf($this->regexService($container)->parser()));

        $report = $this->lint($container);

        $this->assertSame('8.2', $report['target']['php'] ?? null);
        $this->assertSame(1, $report['errors']);
    }

    #[Test]
    public function test_the_lint_command_reads_the_project_composer_json_without_php_version(): void
    {
        file_put_contents($this->projectDir.'/composer.json', (string) json_encode(['require' => ['php' => '>=8.2']]));
        $container = $this->compile([]);

        $report = $this->lint($container);

        $this->assertSame(['php' => '8.2', 'pcre' => self::judgedPcre(80200), 'locale' => 'C', 'php_source' => 'composer.json require.php', 'pcre_source' => null, 'locale_source' => null, 'range' => [['php' => '8.2', 'pcre' => self::judgedPcre(80200)], ['php' => '8.3', 'pcre' => self::judgedPcre(80300)], ['php' => '8.4', 'pcre' => self::judgedPcre(80400)], ['php' => '8.4.25', 'pcre' => self::judgedPcre(80425)], ['php' => '8.5', 'pcre' => self::judgedPcre(80500)], ['php' => '8.5.10', 'pcre' => self::judgedPcre(80510)]]], $report['target']);
        $this->assertSame(1, $report['errors']);
    }

    #[Test]
    public function test_the_lint_command_judges_for_the_running_php_without_composer_json(): void
    {
        // No composer.json in the project directory: the running PHP. A
        // regex.json there is the CLI's file, not the bundle's.
        file_put_contents($this->projectDir.'/regex.json', (string) json_encode(['phpVersion' => '8.2']));
        $container = $this->compile([]);

        $report = $this->lint($container);

        $expectedErrors = Regex::create()->validate(self::NEWER_ENGINE_ONLY)->isValid ? 0 : 1;
        $this->assertSame($expectedErrors, $report['errors']);
        $this->assertSame('running PHP', $report['target']['php_source'] ?? null);
    }

    /**
     * The locale drives the lint, as php_version does; the runtime service
     * judges under the running PHP's.
     */
    #[Test]
    public function test_locale_drives_the_lint_command_target_only(): void
    {
        $this->requiresLocale('fr_FR.ISO8859-1', 'The bundle\'s locale');
        $container = $this->compile(['locale' => 'fr_FR.ISO8859-1']);

        $report = $this->lint($container);

        $this->assertSame('fr_FR.ISO8859-1', $report['target']['locale'] ?? null);
        $this->assertSame('running PHP', $report['target']['php_source'] ?? null);
        $this->assertSame('php_regex.locale', $report['target']['locale_source'] ?? null);
        $this->assertSame(PcreTarget::runtime()->locale, $this->regexService($container)->target()->locale);
    }

    #[Test]
    public function test_the_container_refuses_a_locale_the_machine_cannot_set(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('"locale" names "xx_YY.NOWHERE"');

        $this->compile(['locale' => 'xx_YY.NOWHERE']);
    }

    #[Test]
    public function test_the_bundle_php_version_wins_over_composer_json(): void
    {
        file_put_contents($this->projectDir.'/composer.json', (string) json_encode(['require' => ['php' => '>=8.4']]));
        $container = $this->compile(['php_version' => '8.2']);

        $report = $this->lint($container);

        $this->assertSame('8.2', $report['target']['php'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRefusedThresholds(): iterable
    {
        yield 'safe' => ['safe'];
        yield 'unknown' => ['unknown'];
    }

    #[Test]
    #[DataProvider('provideRefusedThresholds')]
    public function test_the_container_refuses_a_verdict_as_threshold(string $threshold): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->compile(['redos' => ['threshold' => $threshold]]);
    }

    /**
     * The complexity and optimization settings are nested as regex.json
     * nests them: the flat 1.x keys and the analysis node are refused, and
     * so is a threshold or a saving below 1.
     *
     * @return iterable<string, array{config: array<string, mixed>, message: string}>
     */
    public static function provideRefusedSettings(): iterable
    {
        yield 'the analysis node' => ['config' => ['analysis' => ['complexity' => true]], 'message' => 'Unrecognized option "analysis" under "php_regex"'];
        yield 'the 1.x complexity threshold' => ['config' => ['analysis' => ['warning_threshold' => 50]], 'message' => 'Unrecognized option "analysis" under "php_regex"'];
        yield 'a complexity threshold of zero' => ['config' => ['complexity' => ['threshold' => 0]], 'message' => 'php_regex.complexity.threshold'];
        yield 'a flat optimizer option' => ['config' => ['optimizations' => ['digits' => false]], 'message' => 'Unrecognized option "digits" under "php_regex.optimizations"'];
        yield 'a saving of zero' => ['config' => ['optimizations' => ['min_savings' => 0]], 'message' => 'php_regex.optimizations.min_savings'];
        // The parser takes a pattern length of 1 or more: a lower one would
        // stop every regex:* command, and the Regex service, once built.
        yield 'a pattern length of zero' => ['config' => ['max_pattern_length' => 0], 'message' => 'php_regex.max_pattern_length'];
        yield 'a negative pattern length' => ['config' => ['max_pattern_length' => -1], 'message' => 'php_regex.max_pattern_length'];
        yield 'a negative lookbehind length' => ['config' => ['max_lookbehind_length' => -1], 'message' => 'php_regex.max_lookbehind_length'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('provideRefusedSettings')]
    public function test_the_container_refuses_a_setting_out_of_place(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->compile($config);
    }

    #[Test]
    public function test_the_container_takes_a_threshold_and_a_saving_of_one(): void
    {
        $container = $this->compile(['complexity' => ['threshold' => 1], 'optimizations' => ['min_savings' => 1]]);

        $this->assertInstanceOf(LintCommand::class, $container->get('php_regex.command.lint'));
    }

    #[Test]
    public function test_the_container_takes_an_upper_case_threshold(): void
    {
        $container = $this->compile(['redos' => ['threshold' => 'CRITICAL']]);

        $command = $container->get('php_regex.command.security');
        $this->assertInstanceOf(SecurityCommand::class, $command);
        $this->assertSame('critical', (new \ReflectionProperty(SecurityCommand::class, 'defaultRedosThreshold'))->getValue($command));
    }

    #[Test]
    public function test_exclude_is_the_lint_command_default(): void
    {
        $container = $this->compile(['exclude' => ['var', 'vendor']]);

        /** @var LintCommand $command */
        $command = $container->get('php_regex.command.lint');

        $this->assertSame(['var', 'vendor'], $command->getDefinition()->getOption('exclude')->getDefault());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function compile(array $config, bool $debug = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', $debug);
        $container->setParameter('kernel.cache_dir', $this->projectDir.'/var/cache');
        $container->setParameter('kernel.project_dir', $this->projectDir);

        $extension = BundleContainer::register($container);
        $container->loadFromExtension($extension->getAlias(), ['cache' => ['directory' => null]] + $config);
        $container->compile();

        return $container;
    }

    private function regexService(ContainerBuilder $container): Regex
    {
        $regex = $container->get('php_regex.regex');
        $this->assertInstanceOf(Regex::class, $regex);

        return $regex;
    }

    private function runtimeValidationOf(RegexParser $parser): bool
    {
        $value = (new \ReflectionProperty(RegexParser::class, 'runtimePcreValidation'))->getValue($parser);
        $this->assertIsBool($value);

        return $value;
    }

    /**
     * The exit status, the "target" object and the error count of a JSON
     * lint run over the project's src/.
     *
     * @return array{status: int, target: array<mixed>|null, errors: mixed}
     */
    private function lint(ContainerBuilder $container): array
    {
        /** @var LintCommand $command */
        $command = $container->get('php_regex.command.lint');

        $tester = new CommandTester($command);
        $status = $tester->execute([
            'paths' => [$this->projectDir.'/src'],
            '--format' => 'json',
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);

        $json = json_decode($tester->getDisplay(), true);
        $this->assertIsArray($json, 'The lint command did not print JSON: '.$tester->getDisplay());

        $target = $json['target'] ?? null;
        $stats = $json['stats'] ?? null;

        return [
            'status' => $status,
            'target' => \is_array($target) ? $target : null,
            'errors' => \is_array($stats) ? ($stats['errors'] ?? null) : null,
        ];
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
