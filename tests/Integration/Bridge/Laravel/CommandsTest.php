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

use PHPUnit\Framework\Attributes\Test;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Laravel\Facades\Regex;
use Illuminate\Support\Facades\Route;

/**
 * Tests for Laravel Artisan commands.
 */
final class CommandsTest extends LaravelTestCase
{
    #[Test]
    public function test_explain_command_explains_pattern(): void
    {
        $this->command('regex:explain', ['pattern' => '/^[a-z]+$/'])
            ->assertSuccessful()
            ->expectsOutputToContain('Pattern Explanation')
            ->expectsOutputToContain('Pattern:')
            ->expectsOutputToContain('Explanation:');
    }

    #[Test]
    public function test_explain_command_takes_the_console_and_html_formats(): void
    {
        $this->command('regex:explain', ['pattern' => '/^[a-z]+$/', '--format' => 'console'])
            ->assertSuccessful()
            ->expectsOutputToContain('Explanation:');
        $this->command('regex:explain', ['pattern' => '/^[a-z]+$/', '--format' => 'html'])
            ->assertSuccessful()
            ->expectsOutputToContain('Explanation:');
        $this->command('regex:explain', ['pattern' => '/^[a-z]+$/', '--format' => 'text'])
            ->assertExitCode(2)
            ->expectsOutputToContain("Invalid format 'text'. Supported formats: console, html");
    }

    #[Test]
    public function test_explain_command_fails_on_invalid_pattern(): void
    {
        $this->command('regex:explain', ['pattern' => '/^(unclosed/'])
            ->assertFailed()
            ->expectsOutputToContain('Invalid regex pattern');
    }

    #[Test]
    public function test_compare_command_detects_equivalent_patterns(): void
    {
        $this->command('regex:compare', [
            'pattern1' => '/[0-9]+/',
            'pattern2' => '/\\d+/',
            '--method' => 'equivalence',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('EQUIVALENT');
    }

    #[Test]
    public function test_compare_command_detects_non_equivalent_patterns(): void
    {
        $this->command('regex:compare', [
            'pattern1' => '/[a-z]+/',
            'pattern2' => '/[A-Z]+/',
            '--method' => 'equivalence',
        ])
            ->assertFailed()
            ->expectsOutputToContain('NOT EQUIVALENT');
    }

    #[Test]
    public function test_compare_command_shows_counterexample(): void
    {
        $this->command('regex:compare', [
            'pattern1' => '/[a-z]+/',
            'pattern2' => '/[A-Z]+/',
            '--method' => 'equivalence',
        ])
            ->assertFailed()
            ->expectsOutputToContain('Counterexample');
    }

    /**
     * The example is spelled as the CLI spells it: quoted, a tab written
     * as \t, the empty string named.
     */
    #[Test]
    public function test_compare_command_quotes_and_escapes_the_example(): void
    {
        $this->command('regex:compare', [
            'pattern1' => '/^\t$/',
            'pattern2' => '/^a$/',
            '--method' => 'subset',
        ])
            ->assertFailed()
            ->expectsOutputToContain('"\t"');

        $this->command('regex:compare', [
            'pattern1' => '/^$/',
            'pattern2' => '/^a$/',
            '--method' => 'subset',
        ])
            ->assertFailed()
            ->expectsOutputToContain('"" (empty string)');
    }

    #[Test]
    public function test_compare_command_calls_a_subset_of_the_same_strings_equivalent(): void
    {
        foreach (['0', '42', 'a', ''] as $subject) {
            $this->assertSame(preg_match('/^(?:[0-9]+)$/', $subject), preg_match('/^(?:\d+)$/', $subject), 'Oracle: "'.$subject.'"');
        }

        $this->command('regex:compare', [
            'pattern1' => '/[0-9]+/',
            'pattern2' => '/\d+/',
            '--method' => 'subset',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('EQUIVALENT  The patterns match the same strings: a subset, not a strict one.')
            ->doesntExpectOutputToContain('strict subset');
    }

    #[Test]
    public function test_compare_command_json_output(): void
    {
        $this->command('regex:compare', [
            'pattern1' => '/[0-9]+/',
            'pattern2' => '/\\d+/',
            '--method' => 'equivalence',
            '--format' => 'json',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('"equivalent": true');
    }

    #[Test]
    public function test_compare_command_fails_on_invalid_pattern(): void
    {
        $this->command('regex:compare', [
            'pattern1' => '/^(unclosed/',
            'pattern2' => '/valid/',
        ])
            ->assertFailed()
            ->expectsOutputToContain('Invalid first pattern');
    }

    #[Test]
    public function test_transpile_command_transpiles_to_javascript(): void
    {
        $this->command('regex:transpile', [
            'pattern' => '/^[a-z]+$/',
            '--dialect' => 'javascript',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('Pattern Transpilation')
            ->expectsOutputToContain('Transpiled (JavaScript):');
    }

    #[Test]
    public function test_transpile_command_json_output(): void
    {
        $this->command('regex:transpile', [
            'pattern' => '/^[a-z]+$/',
            '--dialect' => 'python',
            '--format' => 'json',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('"dialect": "python"');
    }

    #[Test]
    public function test_transpile_command_fails_on_invalid_dialect(): void
    {
        $this->command('regex:transpile', [
            'pattern' => '/test/',
            '--dialect' => 'invalid',
        ])
            ->assertFailed()
            ->expectsOutputToContain('Invalid dialect');
    }

    #[Test]
    public function test_routes_command_shows_routes_with_constraints(): void
    {
        // Define a route with a constraint
        Route::get('/users/{id}', static fn () => 'test')
            ->where('id', '[0-9]+')
            ->name('users.show');

        $this->command('regex:routes', ['--show-constraints' => true])
            ->assertSuccessful();
    }

    #[Test]
    public function test_routes_command_validates_constraints(): void
    {
        // Define a route with a valid constraint
        Route::get('/posts/{slug}', static fn () => 'test')
            ->where('slug', '[a-z0-9-]+')
            ->name('posts.show');

        $this->command('regex:routes', ['--validate' => true])
            ->assertSuccessful();
    }

    #[Test]
    public function test_routes_command_json_output(): void
    {
        Route::get('/test/{id}', static fn () => 'test')
            ->where('id', '[0-9]+')
            ->name('test.route');

        $this->command('regex:routes', ['--format' => 'json'])
            ->assertSuccessful()
            ->expectsOutputToContain('"routes"');
    }

    #[Test]
    public function test_lint_command_runs_without_errors(): void
    {
        // Create a temporary directory with a PHP file containing regex
        $tempDir = sys_get_temp_dir().'/regex_lint_test_'.uniqid();
        mkdir($tempDir, 0o777, true);

        file_put_contents($tempDir.'/test.php', <<<'PHP'
            <?php
            preg_match('/^[a-z]+$/', 'test');
            PHP);

        $this->command('regex:lint', [
            'paths' => [$tempDir],
            '--format' => 'json',
        ])
            ->assertSuccessful();

        // Clean up
        unlink($tempDir.'/test.php');
        rmdir($tempDir);
    }

    #[Test]
    public function test_lint_command_detects_invalid_patterns(): void
    {
        $tempDir = sys_get_temp_dir().'/regex_lint_test_'.uniqid();
        mkdir($tempDir, 0o777, true);

        file_put_contents($tempDir.'/invalid.php', <<<'PHP'
            <?php
            preg_match('/^(unclosed/', 'test');
            PHP);

        $this->command('regex:lint', [
            'paths' => [$tempDir],
            '--format' => 'json',
        ])
            ->assertFailed();

        // Clean up
        unlink($tempDir.'/invalid.php');
        rmdir($tempDir);
    }

    #[Test]
    public function test_lint_command_supports_exclude_option(): void
    {
        $tempDir = sys_get_temp_dir().'/regex_lint_test_'.uniqid();
        mkdir($tempDir.'/src', 0o777, true);
        mkdir($tempDir.'/vendor', 0o777, true);

        file_put_contents($tempDir.'/src/test.php', <<<'PHP'
            <?php
            preg_match('/^[a-z]+$/', 'test');
            PHP);

        file_put_contents($tempDir.'/vendor/test.php', <<<'PHP'
            <?php
            preg_match('/^(unclosed/', 'test');
            PHP);

        // Should pass because vendor is excluded
        $this->command('regex:lint', [
            'paths' => [$tempDir],
            '--exclude' => ['vendor'],
            '--format' => 'json',
        ])
            ->assertSuccessful();

        // Clean up
        unlink($tempDir.'/src/test.php');
        unlink($tempDir.'/vendor/test.php');
        rmdir($tempDir.'/src');
        rmdir($tempDir.'/vendor');
        rmdir($tempDir);
    }

    /**
     * Get package providers.
     *
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            PHPRegexServiceProvider::class,
        ];
    }

    /**
     * Get package aliases.
     *
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'Regex' => Regex::class,
        ];
    }

    /**
     * Define environment setup.
     *
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        self::configOf($app)->set('php-regex.cache.directory', null);
        self::configOf($app)->set('php-regex.cache.store', null);
        self::configOf($app)->set('php-regex.runtime_pcre_validation', false);
    }
}
