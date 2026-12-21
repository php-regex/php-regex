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

use PHPRegex\Tests\Support\EngineProbe;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Tests\Support\Newlines;
use PHPRegex\Tests\Support\ResetsShellVerbosity;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\Test;

/**
 * regex:routes and regex:lint print a report of their own: under --quiet
 * the report is silenced, and what fails the run is still said in one
 * "Error: " line, as the other commands say it.
 */
// The local disk serves its files through a route of its own from Laravel 11.
#[WithConfig('filesystems.disks.local.serve', false)]
final class QuietReportFailureTest extends LaravelTestCase
{
    use ResetsShellVerbosity;
    use TemporaryProject;

    #[Test]
    public function test_a_quiet_routes_run_says_the_issues_it_found(): void
    {
        // Oracle: PCRE refuses the constraint left open.
        $this->assertFalse(EngineProbe::compiles('/(unclosed/'));

        Route::get('/users/{id}', static fn (): string => '')->name('users.show');
        Route::get('/users/create', static fn (): string => '')->name('users.create');
        Route::get('/x/{v}', static fn (): string => '')->where('v', '(unclosed')->name('broken');

        $this->assertSame(1, Artisan::call('regex:routes', ['--validate' => true, '--quiet' => true]));
        $this->assertSame("Error: 2 issues found.\n", Newlines::lf(Artisan::output()));
    }

    #[Test]
    public function test_a_quiet_routes_run_that_passes_prints_nothing(): void
    {
        // Oracle: PCRE compiles the numeric constraint.
        $this->assertSame(1, preg_match('/^\d+$/', '42'));

        Route::get('/y/{id}', static fn (): string => '')->where('id', '\d+')->name('numeric');

        $this->assertSame(0, Artisan::call('regex:routes', ['--validate' => true, '--quiet' => true]));
        $this->assertSame('', Artisan::output());
    }

    #[Test]
    public function test_a_quiet_lint_run_says_the_invalid_patterns_it_found(): void
    {
        // Oracle: PCRE refuses the group left open.
        $this->assertFalse(EngineProbe::compiles('/(a/'));

        $project = $this->makeProject(['src/a.php' => "<?php\n\npreg_match('/(a/', \$s);\n"]);

        $this->assertSame(1, Artisan::call('regex:lint', ['paths' => [$project.'/src'], '--no-routes' => true, '--no-validators' => true, '--jobs' => '1', '--quiet' => true]));
        $this->assertSame("Error: 1 invalid patterns.\n", Newlines::lf(Artisan::output()));
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }
}
