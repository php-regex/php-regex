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

use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Tests\Support\PcreRule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * A setting the lint cannot use costs the lint, not the application: an
 * unknown ReDoS threshold is refused when regex:lint runs, while every other
 * artisan command keeps working. A 1.x key still in a published config is
 * ignored in silence: no warning on stdout, stderr or in the JSON report.
 * The automata settings are the defaults of regex:compare, whose options win.
 */
#[WithConfig('php-regex.cache.directory', null)]
#[WithConfig('php-regex.cache.store', null)]
final class LaravelLazyConfigTest extends LaravelTestCase
{
    use PcreRule;
    private string $sourceDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceDir = sys_get_temp_dir().'/regex-parser-laravel-lazy-'.bin2hex(random_bytes(6));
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
    #[WithConfig('php-regex.redos.threshold', 'severe')]
    public function test_an_unknown_threshold_leaves_artisan_list_working(): void
    {
        $status = Artisan::call('list');

        $this->assertSame(0, $status);
        $this->assertStringContainsString('regex:lint', Artisan::output());
    }

    #[Test]
    #[WithConfig('php-regex.redos.threshold', 'severe')]
    public function test_an_unknown_threshold_leaves_other_regex_commands_working(): void
    {
        $status = Artisan::call('regex:explain', ['pattern' => '/^[a-z]+$/']);

        $this->assertSame(0, $status);
    }

    #[Test]
    #[WithConfig('php-regex.redos.threshold', 'severe')]
    public function test_the_lint_command_refuses_an_unknown_threshold(): void
    {
        $status = Artisan::call('regex:lint', $this->lintArguments());

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('"severe"', Artisan::output());
    }

    /**
     * A limit the parser refuses, or a cache store the application does
     * not define, costs the regex:* commands, which read patterns, and no
     * other: artisan resolves no parser as it starts.
     */
    #[Test]
    #[DataProvider('provideRefusedSettings')]
    public function test_a_setting_the_parser_cannot_use_leaves_artisan_working(string $key, int|string $value, string $message): void
    {
        self::configOf($this->application())->set('php-regex.'.$key, $value);

        $this->assertSame(0, Artisan::call('list'));
        $this->assertStringContainsString('regex:routes', Artisan::output());
    }

    /**
     * Every regex:* command reports the setting as one it cannot use,
     * as regex:lint reports the others: exit 2, the message on a line, the
     * envelope for JSON.
     */
    #[Test]
    #[DataProvider('provideRefusedSettings')]
    public function test_a_setting_the_parser_cannot_use_stops_each_regex_command_with_the_setting_named(string $key, int|string $value, string $message): void
    {
        self::configOf($this->application())->set('php-regex.'.$key, $value);

        foreach (['regex:routes' => [], 'regex:explain' => ['pattern' => '/a/'], 'regex:compare' => ['pattern1' => '/a/', 'pattern2' => '/b/'], 'regex:transpile' => ['pattern' => '/a/'], 'regex:lint' => $this->lintArguments()] as $command => $arguments) {
            [$status, $output] = $this->runCommand($command, $arguments);
            $this->assertSame(2, $status, $command.': '.$output);
            $this->assertStringContainsString('Invalid config/php-regex.php: '.$message, $output, $command);

            [$status, $output] = $this->runCommand($command, $arguments + ['--format' => 'json']);
            $this->assertSame(2, $status, $command.': '.$output);
            $this->assertSame(['error' => 'Invalid config/php-regex.php: '.$message, 'stage' => 'config'], json_decode($output, true), $command);
        }
    }

    /**
     * regex:routes resolves the Regex service when it runs, with the limits
     * of config/php-regex.php: a constraint longer than the pattern length
     * allowed is invalid, a shorter one valid. The local disk serves its
     * files through routes of its own, whose path is constrained, from
     * Laravel 11: they are left out, so that the routes counted are the
     * test's.
     */
    #[Test]
    #[WithConfig('filesystems.disks.local.serve', false)]
    public function test_regex_routes_validates_with_the_regex_service_of_the_configuration(): void
    {
        self::configOf($this->application())->set('php-regex.max_pattern_length', 25);
        $router = $this->application()->make('router');
        $this->assertInstanceOf(Router::class, $router);
        $router->get('/short/{id}', static fn (): string => '')->where('id', '[0-9]+');
        $router->get('/long/{id}', static fn (): string => '')->where('id', '[0-9]+(?:-[0-9]+)?');

        [$status, $output] = $this->runCommand('regex:routes', ['--validate' => true, '--format' => 'json']);
        $report = json_decode($output, true);
        $this->assertIsArray($report, $output);

        $this->assertSame(1, $status);
        $this->assertSame(['total_routes' => 2, 'routes_with_constraints' => 2, 'total_issues' => 1], $report['summary'] ?? null);
        $issues = $report['issues'] ?? null;
        $this->assertIsArray($issues);
        $this->assertCount(1, $issues);
        $issue = $issues[0] ?? null;
        $this->assertIsArray($issue);
        $this->assertSame(['long/{id}', 'id'], [$issue['route'] ?? null, $issue['parameter'] ?? null]);
    }

    /**
     * @return iterable<string, array{key: string, value: int|string, message: string}>
     */
    public static function provideRefusedSettings(): iterable
    {
        yield 'a pattern length of zero' => ['key' => 'max_pattern_length', 'value' => 0, 'message' => '"max_pattern_length" must be a positive integer.'];
        yield 'a negative lookbehind length' => ['key' => 'max_lookbehind_length', 'value' => -1, 'message' => '"max_lookbehind_length" must be a non-negative integer.'];
        yield 'a cache store the application does not define' => ['key' => 'cache.store', 'value' => 'nope', 'message' => '"cache.store" names a cache store the application cannot give: Cache store [nope] is not defined.'];
    }

    #[Test]
    #[WithConfig('php-regex.exclude_paths', ['vendor'])]
    public function test_the_lint_command_says_nothing_about_a_stale_key(): void
    {
        $status = Artisan::call('regex:lint', $this->lintArguments());
        $output = Artisan::output();

        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('exclude_paths', $output);
        $this->assertStringNotContainsString('ignored since 2.0', $output);
    }

    #[Test]
    #[WithConfig('php-regex.analysis.ignore_patterns', ['foo'])]
    public function test_a_stale_key_keeps_the_json_report_parseable(): void
    {
        $status = Artisan::call('regex:lint', $this->lintArguments() + ['--format' => 'json']);
        $output = Artisan::output();

        $this->assertSame(0, $status, $output);
        $this->assertIsArray(json_decode($output, true), 'regex:lint did not print JSON: '.$output);
        $this->assertStringNotContainsString('ignore_patterns', $output);
    }

    #[Test]
    #[WithConfig('php-regex.analysis.ignore_patterns', ['foo'])]
    #[WithConfig('php-regex.php_version', '8.2')]
    public function test_other_formats_say_the_target_on_stderr_and_no_stale_key(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        $this->assertIsResource($stdout);
        $this->assertIsResource($stderr);
        $output = new class($stdout, new StreamOutput($stderr)) extends StreamOutput implements ConsoleOutputInterface {
            /**
             * @param resource $stream
             */
            public function __construct($stream, private OutputInterface $errorOutput)
            {
                parent::__construct($stream);
            }

            public function getErrorOutput(): OutputInterface
            {
                return $this->errorOutput;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->errorOutput = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException('Not used by the lint command.');
            }
        };

        $status = Artisan::call('regex:lint', $this->lintArguments() + ['--format' => 'json'], $output);

        rewind($stdout);
        rewind($stderr);
        $report = (string) stream_get_contents($stdout);
        $errors = (string) stream_get_contents($stderr);

        $this->assertSame(0, $status, $report.$errors);
        $this->assertIsArray(json_decode($report, true), 'stdout is not JSON: '.$report);
        $this->assertStringContainsString('Target: PHP 8.2, PCRE2 '.self::judgedPcre(80200).' (config php-regex.php_version)', $errors);
        $this->assertStringNotContainsString('ignore_patterns', $errors);
    }

    #[Test]
    #[WithConfig('php-regex.php_version', 8.2)]
    public function test_a_php_version_that_is_no_string_or_int_stops_the_lint(): void
    {
        $status = Artisan::call('regex:lint', $this->lintArguments());

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('php_version', Artisan::output());
    }

    #[Test]
    #[WithConfig('php-regex.pcre_version', 10.42)]
    public function test_a_pcre_release_that_is_no_string_stops_the_lint(): void
    {
        $status = Artisan::call('regex:lint', $this->lintArguments() + ['--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertNotSame(0, $status);
        $this->assertIsArray($json);
        $this->assertIsString($json['error'] ?? null);
        $this->assertStringContainsString('pcre_version', $json['error']);
    }

    #[Test]
    #[WithConfig('php-regex.automata.minimization_algorithm', 'moore')]
    public function test_the_compare_option_wins_over_the_config(): void
    {
        $status = Artisan::call('regex:compare', ['pattern1' => '/a/', 'pattern2' => '/a/', '--minimizer' => 'hopcroft', '--method' => 'equivalence', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $status);
        $this->assertIsArray($json);
        $this->assertSame(['minimizer' => 'hopcroft', 'determinizer' => 'subset_indexed'], $json['algorithms'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function lintArguments(): array
    {
        return [
            'paths' => [$this->sourceDir],
            '--no-routes' => true,
            '--no-validators' => true,
            '--jobs' => '1',
        ];
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }
}
