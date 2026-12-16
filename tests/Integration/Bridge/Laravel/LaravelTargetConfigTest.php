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

namespace PHPRegex\Tests\Integration\Bridge\Laravel;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\Attributes\WithConfig;
use Orchestra\Testbench\Attributes\WithEnv;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Linter\Config\TargetSpec;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreRule;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * config/php-regex.php in 2.0: runtime validation off unless asked,
 * whatever APP_DEBUG says; php_version / pcre_version judge the lint command
 * only, the Regex service keeps the running engine; one threshold reading;
 * the automata settings reach regex:compare.
 */
#[WithConfig('php-regex.cache.directory', null)]
#[WithConfig('php-regex.cache.store', null)]
final class LaravelTargetConfigTest extends LaravelTestCase
{
    use InstalledLocales;
    use PcreRule;

    /**
     * Valid from PCRE2 10.43 (variable-length lookbehind, PcreFeature::
     * VariableLengthLookbehind), refused by 10.40, the release PHP 8.2
     * bundles. preg_match() on this PHP (PCRE2 10.49) compiles it.
     */
    private const NEWER_ENGINE_ONLY = '/(?<=a{1,2})x/';

    private string $sourceDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceDir = sys_get_temp_dir().'/regex-parser-laravel-'.bin2hex(random_bytes(6));
        mkdir($this->sourceDir, 0o700, true);
        file_put_contents($this->sourceDir.'/Pattern.php', "<?php\n\npreg_match('".self::NEWER_ENGINE_ONLY."', \$subject);\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->sourceDir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->sourceDir);

        parent::tearDown();
    }

    #[Test]
    #[WithEnv('APP_DEBUG', 'true')]
    public function test_runtime_pcre_validation_is_off_in_debug(): void
    {
        // 1.x read APP_DEBUG: a debug app compiled every pattern twice.
        $this->assertTrue((bool) config('app.debug'), 'The test needs a debug app to mean anything.');

        $this->assertFalse(config('php-regex.runtime_pcre_validation'));
        $this->assertFalse($this->runtimeValidationOf($this->regexService()->parser()));
    }

    #[Test]
    public function test_php_and_pcre_versions_default_to_null(): void
    {
        $this->assertTrue(config()->has('php-regex.php_version'));
        $this->assertTrue(config()->has('php-regex.pcre_version'));
        $this->assertNull(config('php-regex.php_version'));
        $this->assertNull(config('php-regex.pcre_version'));
    }

    #[Test]
    #[WithConfig('php-regex.php_version', '8.2')]
    #[WithConfig('php-regex.pcre_version', '10.40')]
    public function test_php_version_leaves_the_regex_service_on_the_running_engine(): void
    {
        $this->assertTrue($this->regexService()->target()->isRunningEngine());
    }

    #[Test]
    #[WithConfig('php-regex.php_version', '8.2')]
    public function test_php_version_drives_the_lint_command_target(): void
    {
        $this->requiresBundledPcre2(80200, __FUNCTION__);
        [$status, $json] = $this->lintJson();

        $this->assertSame(1, $status);
        $this->assertSame('8.2', $json['target']['php'] ?? null);
        $this->assertSame('10.40', $json['target']['pcre'] ?? null);
        $this->assertSame(1, $json['stats']['errors'] ?? null, 'PHP 8.2 bundles PCRE2 10.40, which refuses a variable-length lookbehind.');
    }

    /**
     * The running PHP's minor is judged with the running PCRE2, the rule of
     * every entry point, whatever release that minor bundles.
     */
    #[Test]
    public function test_the_running_minor_drives_the_lint_command_with_the_running_pcre2(): void
    {
        config()->set('php-regex.php_version', \sprintf('%d.%d', intdiv(\PHP_VERSION_ID, 10000), intdiv(\PHP_VERSION_ID, 100) % 100));

        [, $json] = $this->lintJson();

        $this->assertSame(PcreTarget::runtime()->pcreVersion, $json['target']['pcre'] ?? null);
    }

    /**
     * php_version takes a single version or a Composer constraint, as
     * `regex lint --php-version` does (LintCommandRangeTest judges the
     * range): a constraint lint refuses, or any text that is no version,
     * stops the lint in lint's words.
     */
    #[Test]
    #[DataProvider('providePhpVersionsLintRefuses')]
    public function test_a_php_version_lint_refuses_stops_the_lint_in_lints_words(string $phpVersion): void
    {
        config()->set('php-regex.php_version', $phpVersion);

        [$status, $json] = $this->lintJson();

        $this->assertSame(2, $status);
        $this->assertSame(
            ['error' => 'Invalid config/php-regex.php: '.TargetSpec::RANGE_EXPECTED, 'stage' => 'config'],
            $json,
        );
    }

    /**
     * @return iterable<string, array{phpVersion: string}>
     */
    public static function providePhpVersionsLintRefuses(): iterable
    {
        yield 'a constraint without a lowest version' => ['phpVersion' => '<8.4'];
        yield 'a PHP_VERSION_ID inside a constraint' => ['phpVersion' => '>=80100'];
        yield 'any version' => ['phpVersion' => '*'];
        yield 'no version at all' => ['phpVersion' => 'eight'];
    }

    /**
     * A value of another type is refused naming what php_version takes, the
     * constraint form included; {min, max} is regex.json's, not this file's.
     */
    #[Test]
    #[DataProvider('providePhpVersionsOfAnotherType')]
    public function test_a_php_version_of_another_type_names_the_constraint_form(mixed $phpVersion, string $type): void
    {
        config()->set('php-regex.php_version', $phpVersion);

        [$status, $json] = $this->lintJson();

        $this->assertSame(2, $status);
        $this->assertSame(
            ['error' => 'Invalid config/php-regex.php: '.rtrim(TargetSpec::RANGE_EXPECTED, '.').', not a '.$type.'.', 'stage' => 'config'],
            $json,
        );
    }

    /**
     * @return iterable<string, array{phpVersion: mixed, type: string}>
     */
    public static function providePhpVersionsOfAnotherType(): iterable
    {
        yield 'a float' => ['phpVersion' => 8.1, 'type' => 'float'];
        yield 'min and max' => ['phpVersion' => ['min' => '8.1', 'max' => '8.6'], 'type' => 'array'];
    }

    /**
     * A constraint is judged, never refused: the target names the setting
     * and the range runs past the floor.
     *
     * @param list<string> $points
     */
    #[Test]
    #[DataProvider('providePhpVersionConstraints')]
    public function test_a_php_version_constraint_is_judged_as_a_range(string $phpVersion, array $points): void
    {
        config()->set('php-regex.php_version', $phpVersion);

        [, $json] = $this->lintJson();

        $target = $json['target'] ?? null;
        $this->assertIsArray($target, (string) json_encode($json));
        $this->assertSame('config php-regex.php_version', $target['php_source'] ?? null);
        $range = $target['range'] ?? null;
        $this->assertIsArray($range);
        $this->assertSame($points, array_map(static fn (mixed $row): mixed => \is_array($row) ? ($row['php'] ?? null) : null, $range));
    }

    /**
     * @return iterable<string, array{phpVersion: string, points: list<string>}>
     */
    public static function providePhpVersionConstraints(): iterable
    {
        yield 'an open range' => ['phpVersion' => '>=8.1', 'points' => ['8.1', '8.2', '8.3', '8.4', '8.4.25', '8.5', '8.5.10']];
        yield 'a hyphen range' => ['phpVersion' => '8.1 - 8.6', 'points' => ['8.1', '8.2', '8.3', '8.4', '8.4.25', '8.5', '8.5.10']];
        yield 'from the last gate point' => ['phpVersion' => '>=8.5.10', 'points' => ['8.5.10']];
        yield 'above every gate point' => ['phpVersion' => '>8.6', 'points' => ['8.6.1']];
    }

    #[Test]
    #[WithConfig('php-regex.php_version', '>=8.1')]
    public function test_a_php_version_constraint_leaves_the_regex_service_on_the_running_engine(): void
    {
        $this->assertTrue($this->regexService()->target()->isRunningEngine());
    }

    #[Test]
    #[WithConfig('php-regex.pcre_version', '10.42')]
    public function test_pcre_version_alone_drives_the_lint_command_target(): void
    {
        [, $json] = $this->lintJson();

        $this->assertSame('10.42', $json['target']['pcre'] ?? null);
        $this->assertSame(1, $json['stats']['errors'] ?? null);
    }

    #[Test]
    #[WithConfig('php-regex.runtime_pcre_validation', true)]
    #[WithConfig('php-regex.php_version', '8.2')]
    public function test_the_lint_command_does_not_inherit_runtime_validation(): void
    {
        $this->requiresBundledPcre2(80200, __FUNCTION__);
        // Runtime validation compiles with the running PHP, which cannot
        // judge PHP 8.2: the Regex service keeps it, the lint does not.
        $this->assertTrue($this->runtimeValidationOf($this->regexService()->parser()));

        [$status, $json] = $this->lintJson();

        $this->assertSame(1, $status);
        $this->assertSame('8.2', $json['target']['php'] ?? null);
        $this->assertSame(1, $json['stats']['errors'] ?? null);
    }

    #[Test]
    public function test_the_locale_defaults_to_null(): void
    {
        $this->assertTrue(config()->has('php-regex.locale'));
        $this->assertNull(config('php-regex.locale'));
    }

    /**
     * The locale drives the lint, as php_version does; the Regex service
     * judges under the running PHP's.
     */
    #[Test]
    #[WithConfig('php-regex.locale', 'fr_FR.ISO8859-1')]
    public function test_the_locale_drives_the_lint_command_target_only(): void
    {
        $this->requiresLocale('fr_FR.ISO8859-1', 'The locale of config/php-regex.php');

        [, $json] = $this->lintJson();

        $this->assertSame('fr_FR.ISO8859-1', $json['target']['locale'] ?? null);
        $this->assertSame('running PHP', $json['target']['php_source'] ?? null);
        $this->assertSame('config php-regex.locale', $json['target']['locale_source'] ?? null);
        $this->assertSame(PcreTarget::runtime()->locale, $this->regexService()->target()->locale);
    }

    #[Test]
    #[WithConfig('php-regex.locale', 'xx_YY.NOWHERE')]
    public function test_a_locale_the_machine_cannot_set_stops_the_lint(): void
    {
        [$status, $json] = $this->lintJson();

        $this->assertSame(2, $status);
        $error = $json['error'] ?? null;
        $this->assertIsString($error);
        $this->assertStringContainsString('"locale" names "xx_YY.NOWHERE"', $error);
    }

    #[Test]
    #[WithConfig('php-regex.redos.threshold', 'severe')]
    public function test_an_unknown_threshold_is_refused(): void
    {
        // 1.x read it as "high".
        $this->expectException(InvalidRegexOptionException::class);

        $this->application()->make('php-regex.analysis');
    }

    #[Test]
    #[WithConfig('php-regex.redos.threshold', 'safe')]
    public function test_safe_is_refused_as_threshold(): void
    {
        $this->expectException(InvalidRegexOptionException::class);

        $this->application()->make('php-regex.analysis');
    }

    #[Test]
    #[WithConfig('php-regex.redos.threshold', 'CRITICAL')]
    public function test_an_upper_case_threshold_is_read(): void
    {
        $this->assertNotNull($this->application()->make('php-regex.analysis'));
    }

    #[Test]
    public function test_analysis_redos_threshold_is_gone_from_the_config(): void
    {
        $this->assertFalse(config()->has('php-regex.analysis.redos_threshold'));
        $this->assertSame(50, config('php-regex.complexity.threshold'));
    }

    #[Test]
    #[WithConfig('php-regex.automata.minimization_algorithm', 'moore')]
    #[WithConfig('php-regex.automata.determinization_algorithm', 'subset')]
    public function test_the_automata_settings_are_the_compare_command_defaults(): void
    {
        $status = Artisan::call('regex:compare', ['pattern1' => '/[0-9]+/', 'pattern2' => '/\d+/', '--method' => 'equivalence', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $status);
        $this->assertIsArray($json);
        $this->assertSame(['minimizer' => 'moore', 'determinizer' => 'subset'], $json['algorithms'] ?? null);
    }

    /**
     * A configuration written with the dashed name of the indexed
     * construction is still read, and the document names it in snake_case.
     */
    #[Test]
    #[WithConfig('php-regex.automata.determinization_algorithm', 'subset-indexed')]
    public function test_the_dashed_name_of_the_indexed_determinizer_is_read(): void
    {
        $status = Artisan::call('regex:compare', ['pattern1' => '/[0-9]+/', 'pattern2' => '/\d+/', '--method' => 'equivalence', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $status);
        $this->assertIsArray($json);
        $this->assertSame(['minimizer' => 'hopcroft', 'determinizer' => 'subset_indexed'], $json['algorithms'] ?? null);
    }

    #[Test]
    public function test_the_determinizer_option_takes_the_dashed_name(): void
    {
        $status = Artisan::call('regex:compare', ['pattern1' => '/[0-9]+/', 'pattern2' => '/\d+/', '--method' => 'equivalence', '--determinizer' => 'Subset-Indexed', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $status);
        $this->assertIsArray($json);
        $this->assertSame(['minimizer' => 'hopcroft', 'determinizer' => 'subset_indexed'], $json['algorithms'] ?? null);
    }

    /**
     * An algorithm the configuration names wrong is a setting to fix, not
     * an option the command line never gave: stage config, exit 2, in JSON
     * and in the console; an option given wins over it.
     */
    #[Test]
    #[WithConfig('php-regex.automata.minimization_algorithm', 'bogus')]
    #[WithConfig('php-regex.automata.determinization_algorithm', 'powerset')]
    public function test_an_unknown_configured_algorithm_is_a_configuration_error(): void
    {
        $status = Artisan::call('regex:compare', ['pattern1' => '/a/', 'pattern2' => '/b/', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(2, $status);
        $this->assertSame(['error' => 'Invalid config/php-regex.php: "automata.minimization_algorithm" must be hopcroft or moore, not \'bogus\'.', 'stage' => 'config'], $json);

        $status = Artisan::call('regex:compare', ['pattern1' => '/a/', 'pattern2' => '/b/', '--minimizer' => 'moore']);
        $this->assertSame(2, $status);
        $this->assertStringContainsString('Error: Invalid config/php-regex.php: "automata.determinization_algorithm" must be subset or subset_indexed, not \'powerset\'.', Artisan::output());

        $status = Artisan::call('regex:compare', ['pattern1' => '/a/', 'pattern2' => '/b/', '--minimizer' => 'moore', '--determinizer' => 'subset', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $status);
        $this->assertIsArray($json);
        $this->assertSame(['minimizer' => 'moore', 'determinizer' => 'subset'], $json['algorithms'] ?? null);
    }

    /**
     * A setting the target cannot use stops the command before the pattern:
     * stage target for a PHP the library does not judge, stage config for a
     * value of the wrong type.
     *
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('provideUnusableTargets')]
    public function test_an_unusable_target_stops_the_shared_commands(array $config, string $stage, string $error): void
    {
        foreach ($config as $key => $value) {
            config()->set($key, $value);
        }

        foreach (['regex:explain' => ['pattern' => '/a/'], 'regex:compare' => ['pattern1' => '/a/', 'pattern2' => '/b/'], 'regex:transpile' => ['pattern' => '/a/']] as $command => $arguments) {
            $this->assertSame(2, Artisan::call($command, $arguments + ['--format' => 'json']), $command);
            $this->assertSame(['error' => $error, 'stage' => $stage], json_decode(Artisan::output(), true), $command);
        }
    }

    /**
     * @return iterable<string, array{config: array<string, mixed>, stage: string, error: string}>
     */
    public static function provideUnusableTargets(): iterable
    {
        yield 'a PHP with PCRE1' => ['config' => ['php-regex.php_version' => '7.2'], 'stage' => 'target', 'error' => 'config php-regex.php_version names PHP 7.2: PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.'];
        yield 'a PCRE2 release as a number' => ['config' => ['php-regex.pcre_version' => 10.42], 'stage' => 'config', 'error' => 'Invalid config/php-regex.php: "pcre_version" must be a PCRE2 release string like "10.42", not a float.'];
        yield 'a locale as a number' => ['config' => ['php-regex.locale' => 5], 'stage' => 'config', 'error' => 'Invalid config/php-regex.php: "locale" must be a locale name like "tr_TR.UTF-8", not a int.'];
    }

    #[Test]
    public function test_an_unknown_determinizer_names_the_two_algorithms(): void
    {
        $status = Artisan::call('regex:compare', ['pattern1' => '/a/', 'pattern2' => '/a/', '--determinizer' => 'powerset', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(2, $status);
        $this->assertIsArray($json);
        $this->assertSame("Invalid value for --determinizer: 'powerset'. Use subset or subset_indexed.", $json['error'] ?? null);
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }

    private function regexService(): Regex
    {
        $regex = $this->application()->make(Regex::class);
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
     * @return array{int, array{target?: array<string, mixed>, stats?: array<string, mixed>}}
     */
    private function lintJson(): array
    {
        $status = Artisan::call('regex:lint', [
            'paths' => [$this->sourceDir],
            '--format' => 'json',
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);
        $output = Artisan::output();
        /** @var array{target?: array<string, mixed>, stats?: array<string, mixed>}|null $json */
        $json = json_decode($output, true);
        $this->assertIsArray($json, 'regex:lint did not print JSON: '.$output);

        return [$status, $json];
    }
}
