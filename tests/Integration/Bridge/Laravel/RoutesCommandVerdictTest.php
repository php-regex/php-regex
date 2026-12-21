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
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * regex:routes gives a constraint a verdict only once it validated it:
 * --show-constraints alone lists the constraints, and marked each one
 * valid although nothing had been checked.
 */
final class RoutesCommandVerdictTest extends LaravelTestCase
{
    // The local disk serves its files through routes of its own, whose path
    // is constrained, from Laravel 11.
    #[Test]
    #[WithConfig('filesystems.disks.local.serve', false)]
    public function test_routes_without_a_constraint_are_said_to_hold_none(): void
    {
        Route::get('/plain', static fn (): string => '')->name('plain');
        // An empty constraint is no pattern: the route counts as holding none.
        Route::get('/x/{v}', static fn (): string => '')->where('v', '')->name('empty');

        $this->assertSame(0, Artisan::call('regex:routes', ['--show-constraints' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('No routes with regex constraints found.', $output);
        $this->assertStringNotContainsString('Routes with Constraints:', $output);
    }

    #[Test]
    public function test_show_constraints_without_validate_gives_no_verdict(): void
    {
        Route::get('/x/{v}', static fn (): string => '')->where('v', '(unclosed')->name('broken');

        $this->assertSame(0, Artisan::call('regex:routes', ['--show-constraints' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('v = (unclosed', $output);
        $this->assertStringNotContainsString('✓', $output);
        $this->assertStringNotContainsString('✗', $output);
    }

    #[Test]
    public function test_show_constraints_with_validate_gives_each_verdict(): void
    {
        Route::get('/x/{v}', static fn (): string => '')->where('v', '(unclosed')->name('broken');
        Route::get('/y/{id}', static fn (): string => '')->where('id', '\d+')->name('numeric');

        $this->assertSame(1, Artisan::call('regex:routes', ['--show-constraints' => true, '--validate' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('✗ v = (unclosed', $output);
        $this->assertStringContainsString('✓ id = \d+', $output);
        $this->assertStringContainsString('1 invalid constraint(s) found.', $output);
        $this->assertStringNotContainsString('All route constraints are valid.', $output);
    }

    /**
     * A constraint is printed as written, as the Symfony reports print a
     * pattern: a console tag in it stays text, a backslash before a "<" or
     * at its end stays a backslash, and so does the error printed under it.
     */
    #[Test]
    public function test_show_constraints_prints_a_constraint_and_its_error_as_written(): void
    {
        Route::get('/t/{t}', static fn (): string => '')->where('t', '<fg=red>x</>')->name('tagged');
        Route::get('/s/{s}', static fn (): string => '')->where('s', 'a\<b')->name('escaped');
        $trailing = Route::get('/e/{e}', static fn (): string => '')->where('e', 'a\\')->name('trailing');
        $unclosed = Route::get('/q/{q}', static fn (): string => '')->where('q', '(<b>')->name('unclosed');
        // Oracle: a backslash before "<" is a literal "<"; the router's own
        // regex fails to compile where a trailing backslash escapes the
        // group's ")" it closes, and where "(" stays open.
        $this->assertSame(1, preg_match('{^(?P<s>a\<b)$}sDu', 'a<b'));
        $this->assertFalse(@preg_match($trailing->toSymfonyRoute()->compile()->getRegex(), ''));
        $this->assertFalse(@preg_match($unclosed->toSymfonyRoute()->compile()->getRegex(), ''));

        $this->assertSame(1, Artisan::call('regex:routes', ['--show-constraints' => true, '--validate' => true]));
        $lines = array_map('trim', explode("\n", Artisan::output()));

        $this->assertContains('✓ t = <fg=red>x</>', $lines);
        $this->assertContains('✓ s = a\<b', $lines);
        $this->assertContains('✗ e = a\\', $lines);
        $this->assertContains('✗ q = (<b>', $lines);
        $this->assertContains('Expected ) at end of input (found eof).', $lines);
    }

    #[Test]
    public function test_validate_says_when_every_constraint_is_valid(): void
    {
        Route::get('/y/{id}', static fn (): string => '')->where('id', '\d+')->name('numeric');
        // Oracle: the constraint compiles.
        $this->assertSame(1, preg_match('{^\d+$}', '42'));

        $this->assertSame(0, Artisan::call('regex:routes', ['--validate' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('All route constraints are valid.', $output);
        $this->assertStringNotContainsString('invalid constraint(s) found.', $output);
    }

    /**
     * A format the command does not write is a usage error, as it is for
     * the other commands: no report, and exit 2.
     */
    #[Test]
    public function test_an_unknown_format_is_a_usage_error(): void
    {
        Route::get('/y/{id}', static fn (): string => '')->where('id', '\d+')->name('numeric');

        $this->assertSame(2, Artisan::call('regex:routes', ['--format' => 'yaml']));
        $this->assertSame("Error: Invalid value for --format: 'yaml'. Use console or json.\n", Artisan::output());

        $this->assertSame(0, Artisan::call('regex:routes', ['--format' => 'JSON']));
        $this->assertIsArray(json_decode(Artisan::output(), true));
    }

    /**
     * Each of these compiles between slashes, and the router, which writes
     * the constraint between braces in a group of its own, cannot compile
     * the route.
     */
    #[Test]
    public function test_a_constraint_the_router_cannot_compile_is_invalid(): void
    {
        Route::get('/x/{v}', static fn (): string => '')->where('v', '[{]')->name('brace');
        Route::get('/y/{w}', static fn (): string => '')->where('w', 'a\$')->name('dollar');

        $this->assertSame(1, Artisan::call('regex:routes', ['--show-constraints' => true, '--validate' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('✗ v = [{]', $output);
        $this->assertStringContainsString('✗ w = a\$', $output);
    }

    #[Test]
    public function test_json_without_validate_gives_no_verdict(): void
    {
        Route::get('/x/{v}', static fn (): string => '')->where('v', '(unclosed')->name('broken');

        $this->assertSame([null], $this->jsonVerdicts([]));
        $this->assertSame([false], $this->jsonVerdicts(['--validate' => true]));
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }

    /**
     * @param array<string, bool> $options
     *
     * @return list<mixed>
     */
    private function jsonVerdicts(array $options): array
    {
        Artisan::call('regex:routes', ['--format' => 'json', ...$options]);
        $payload = json_decode(Artisan::output(), true);
        $this->assertIsArray($payload);
        $this->assertIsArray($payload['routes'] ?? null);

        $verdicts = [];
        foreach ($payload['routes'] as $route) {
            $this->assertIsArray($route);
            // The application may register routes of its own, as Laravel
            // 12's local disk does with storage/{path}: only this test's.
            if ('broken' !== ($route['name'] ?? null)) {
                continue;
            }

            foreach ((array) ($route['constraints'] ?? []) as $constraint) {
                $this->assertIsArray($constraint);
                $this->assertArrayHasKey('valid', $constraint);
                $verdicts[] = $constraint['valid'];
            }
        }

        return $verdicts;
    }
}
