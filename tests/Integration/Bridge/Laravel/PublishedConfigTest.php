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

use PHPRegex\Toolkit\Regex;
use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\LintService;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;

/**
 * A config/php-regex.php published from an older release: sections the
 * app kept but that lack keys added since, and a key 2.0 removed. The
 * provider falls back to the package default for every missing nested key
 * (Laravel's mergeConfigFrom() only fills top-level keys), and the stale key
 * is read by no one and reported by no one.
 *
 * The config is in place before the provider registers, as a published
 * file is: it is set with the application's configuration, which every
 * Testbench release from 8 does before it registers the providers.
 */
final class PublishedConfigTest extends LaravelTestCase
{
    private const PUBLISHED = [
        'max_pattern_length' => 1000,
        'runtime_pcre_validation' => false,
        'cache' => ['store' => null, 'directory' => null],
        'redos' => ['enabled' => true],
        'analysis' => ['redos_threshold' => 100],
        'automata' => ['minimization_algorithm' => 'moore'],
        'optimizations' => ['options' => ['digits' => false]],
        'paths' => ['app'],
    ];

    private string $sourceDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceDir = sys_get_temp_dir().'/regex-parser-laravel-published-'.bin2hex(random_bytes(6));
        mkdir($this->sourceDir, 0o700, true);
        file_put_contents($this->sourceDir.'/Pattern.php', "<?php\n\npreg_match('/^[a-z]+\$/', \$subject);\n");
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
    public function test_every_missing_nested_key_falls_back_to_its_default(): void
    {
        // What the app wrote stays.
        $this->assertSame(1000, config('php-regex.max_pattern_length'));
        $this->assertTrue(config('php-regex.redos.enabled'));
        $this->assertSame('moore', config('php-regex.automata.minimization_algorithm'));
        $this->assertFalse(config('php-regex.optimizations.options.digits'));

        // What it lacks comes from the package.
        $this->assertSame('high', config('php-regex.redos.threshold'));
        $this->assertSame([], config('php-regex.redos.ignored_patterns'));
        $this->assertSame(50, config('php-regex.complexity.threshold'));
        $this->assertFalse(config('php-regex.complexity.enabled'));
        $this->assertSame('subset_indexed', config('php-regex.automata.determinization_algorithm'));
        $this->assertSame('regex_', config('php-regex.cache.prefix'));
        $this->assertTrue(config('php-regex.optimizations.enabled'));
        $this->assertSame(1, config('php-regex.optimizations.min_savings'));
        $this->assertTrue(config('php-regex.optimizations.options.canonicalize_char_classes'));
        $this->assertNull(config('php-regex.optimizations.options.word'), 'No option the optimizer does not read.');
        $this->assertSame(4, config('php-regex.optimizations.options.min_quantifier_count'));
        $this->assertTrue(config('php-regex.optimizations.options.verify_with_automata'));
        $this->assertTrue(config('php-regex.optimizations.options.simplify'));
        $this->assertSame(Regex::DEFAULT_MAX_LOOKBEHIND_LENGTH, config('php-regex.max_lookbehind_length'));
        $this->assertNull(config('php-regex.php_version'));
    }

    #[Test]
    public function test_the_services_resolve_from_a_partial_config(): void
    {
        $this->assertInstanceOf(Regex::class, $this->application()->make(Regex::class));
        $this->assertInstanceOf(AnalysisService::class, $this->application()->make('php-regex.analysis'));
        $this->assertInstanceOf(LintService::class, $this->application()->make('php-regex.lint'));
    }

    #[Test]
    public function test_the_compare_command_takes_the_missing_default(): void
    {
        $status = Artisan::call('regex:compare', ['pattern1' => '/a/', 'pattern2' => '/a/', '--method' => 'equivalence', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $status);
        $this->assertIsArray($json);
        $this->assertSame(['minimizer' => 'moore', 'determinizer' => 'subset_indexed'], $json['algorithms'] ?? null);
    }

    #[Test]
    public function test_the_lint_command_says_nothing_about_the_stale_key(): void
    {
        $status = Artisan::call('regex:lint', [
            'paths' => [$this->sourceDir],
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ]);
        $output = Artisan::output();

        // No warning, not a failure: the pattern is fine and the key is
        // nobody's business any more.
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('analysis.redos_threshold', $output);
        $this->assertStringNotContainsString('redos_threshold', $output);
    }

    #[Test]
    public function test_the_stale_key_is_not_reported_outside_the_lint_command(): void
    {
        Artisan::call('regex:explain', ['pattern' => '/^[a-z]+$/']);

        $this->assertStringNotContainsString('redos_threshold', Artisan::output());
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        self::configOf($app)->set('php-regex', self::PUBLISHED);
    }
}
