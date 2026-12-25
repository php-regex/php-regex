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
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\Source\PatternSourceCollection;
use PHPRegex\Linter\Source\PatternSourceContext;
use PHPRegex\Linter\Source\PatternSourceInterface;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * regex:lint reads the functions marked #[RegexPattern] in the configured
 * paths and in the application's vendor/, whatever paths it lints.
 */
#[WithConfig('php-regex.cache.directory', null)]
#[WithConfig('php-regex.cache.store', null)]
#[WithConfig('php-regex.runtime_pcre_validation', false)]
final class LintCommandDeclarationPathsTest extends LaravelTestCase
{
    use TemporaryProject;

    #[Test]
    public function test_lint_of_one_file_reads_declarations_of_the_app_and_of_vendor(): void
    {
        $project = $this->makeProject([
            'app/Support/helper.php' => "<?php\n\nnamespace App;\n\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\n\nfunction grep(#[RegexPattern] string \$regex): void {}\n",
            'app/caller.php' => "<?php\n\n\\App\\grep('/b02(/');\n\\Acme\\search('/c03(/');\n",
            'vendor/acme/search/helper.php' => "<?php\n\nnamespace Acme;\n\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\n\nfunction search(#[RegexPattern] string \$regex): void {}\n",
        ]);
        $this->application()->setBasePath($project);
        config(['php-regex.paths' => [$project.'/app']]);

        $status = Artisan::call('regex:lint', [
            'paths' => [$project.'/app/caller.php'],
            '--format' => 'json',
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);

        $this->assertSame(1, $status);
        $patterns = [];
        foreach (JsonContract::asArray(JsonContract::decodeDocument(Artisan::output())['results'] ?? null) as $result) {
            $patterns[] = JsonContract::asArray($result)['pattern'] ?? null;
        }
        sort($patterns);
        $this->assertSame(['/b02(/', '/c03(/'], $patterns);
    }

    /**
     * The composer.json of the application says what is loaded of a
     * directory it links, whatever libraries "vendor_paths" names.
     *
     * @param list<string>|null $vendorPaths
     */
    #[Test]
    #[DataProvider('provideVendorPaths')]
    public function test_the_composer_json_of_the_application_is_read_whatever_the_vendor_paths(?array $vendorPaths): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\npreg_match(\\Shared\\P::RE, 'x');\n",
            'site/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "helpers/shared/lib/"}}}',
            'site/helpers/.keep' => '',
            'site/vendor/acme/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"Else\\\\": "src/"}}}',
            'shared/lib/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/own(/'; }\n",
            'shared/tests/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/tests(/'; }\n",
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));
        $this->application()->setBasePath($project.'/site');
        config(['php-regex.paths' => ['app', 'helpers'], 'php-regex.vendor_paths' => $vendorPaths]);

        $status = Artisan::call('regex:lint', [
            'paths' => [$project.'/site/app'],
            '--format' => 'json',
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);

        $results = JsonContract::asArray(JsonContract::decodeDocument(Artisan::output())['results'] ?? null);
        $this->assertSame(['/own(/'], array_map(static fn (mixed $result): mixed => JsonContract::asArray($result)['pattern'] ?? null, $results));
        $this->assertSame(1, $status);
    }

    /**
     * @return iterable<string, array{vendorPaths: list<string>|null}>
     */
    public static function provideVendorPaths(): iterable
    {
        yield 'the default' => ['vendorPaths' => null];
        yield 'a part of vendor/' => ['vendorPaths' => ['vendor/acme']];
        yield 'none' => ['vendorPaths' => []];
    }

    /**
     * A php-regex.paths setting that is no list, null or a single path, does
     * not break the run.
     */
    #[Test]
    #[DataProvider('provideOddPathSettings')]
    public function test_lint_runs_whatever_the_paths_setting_holds(mixed $setting, int $expected): void
    {
        $project = $this->makeProject([
            'app/Support/helper.php' => "<?php\n\nnamespace App;\n\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\n\nfunction grep(#[RegexPattern] string \$regex): void {}\n",
            'app/caller.php' => "<?php\n\n\\App\\grep('/b02(/');\n",
        ]);
        $this->application()->setBasePath($project);
        config(['php-regex.paths' => \is_string($setting) ? $project.'/'.$setting : $setting]);

        $status = Artisan::call('regex:lint', [
            'paths' => [$project.'/app/caller.php'],
            '--format' => 'json',
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);

        $this->assertSame($expected, $status);
        $this->assertCount($expected, JsonContract::asArray(JsonContract::decodeDocument(Artisan::output())['results'] ?? null));
    }

    /**
     * @return iterable<string, array{setting: mixed, expected: int}>
     */
    public static function provideOddPathSettings(): iterable
    {
        yield 'null' => ['setting' => null, 'expected' => 0];
        yield 'a single path' => ['setting' => 'app', 'expected' => 1];
    }

    /**
     * With no php-regex.paths, the declarations are read in the linted
     * paths, as `regex lint` reads them; vendor/ is read apart.
     *
     * @param list<string>|null $setting
     */
    #[Test]
    #[DataProvider('provideNoPathSettings')]
    public function test_lint_reads_declarations_in_the_linted_paths_when_no_path_is_configured(?array $setting): void
    {
        $project = $this->makeProject(['app/caller.php' => "<?php\n"]);
        $this->application()->setBasePath($project);
        config(['php-regex.paths' => $setting]);
        $source = new class implements PatternSourceInterface {
            public ?PatternSourceContext $context = null;

            public function getName(): string
            {
                return 'recording';
            }

            public function isSupported(): bool
            {
                return true;
            }

            public function extract(PatternSourceContext $context): array
            {
                $this->context = $context;

                return [];
            }
        };
        $analysis = $this->application()->make('php-regex.analysis');
        $this->assertInstanceOf(AnalysisService::class, $analysis);
        $this->application()->instance('php-regex.lint', new LintService($analysis, new PatternSourceCollection([$source])));

        Artisan::call('regex:lint', [
            'paths' => [$project.'/app'],
            '--format' => 'json',
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);

        $this->assertSame([$project.'/app'], $source->context?->declarationPaths);
        $this->assertSame([$project.\DIRECTORY_SEPARATOR.'vendor'], $source->context->vendorPaths, 'The vendor directory as Laravel names it.');
    }

    /**
     * With no path argument and no php-regex.paths, the lint reads app/, the
     * default of the published configuration, instead of failing on a null
     * list of paths.
     *
     * @param list<string>|null $setting
     */
    #[Test]
    #[DataProvider('provideNoPathSettings')]
    public function test_lint_without_any_path_reads_the_default_one(?array $setting): void
    {
        $project = $this->makeProject(['app/caller.php' => "<?php\n"]);
        $this->application()->setBasePath($project);
        config(['php-regex.paths' => $setting]);
        $source = new class implements PatternSourceInterface {
            public ?PatternSourceContext $context = null;

            public function getName(): string
            {
                return 'recording';
            }

            public function isSupported(): bool
            {
                return true;
            }

            public function extract(PatternSourceContext $context): array
            {
                $this->context = $context;

                return [];
            }
        };
        $analysis = $this->application()->make('php-regex.analysis');
        $this->assertInstanceOf(AnalysisService::class, $analysis);
        $this->application()->instance('php-regex.lint', new LintService($analysis, new PatternSourceCollection([$source])));

        $exitCode = Artisan::call('regex:lint', [
            '--format' => 'json',
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);

        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertSame([$project.'/app'], $source->context?->paths);
    }

    /**
     * @return iterable<string, array{setting: list<string>|null}>
     */
    public static function provideNoPathSettings(): iterable
    {
        yield 'null' => ['setting' => null];
        yield 'an empty list' => ['setting' => []];
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }
}
