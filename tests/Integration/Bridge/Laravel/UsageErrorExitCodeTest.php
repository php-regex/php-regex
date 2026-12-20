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
use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * The Artisan commands exit with 2 when the command line or the
 * configuration cannot be used, and keep 1 for the patterns they judged.
 */
#[WithConfig('php-regex.cache.directory', null)]
#[WithConfig('php-regex.cache.store', null)]
final class UsageErrorExitCodeTest extends LaravelTestCase
{
    /**
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('provideUsageErrors')]
    public function test_a_usage_error_exits_2(string $command, array $parameters): void
    {
        $this->assertSame(2, Artisan::call($command, $parameters));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideUsageErrors(): iterable
    {
        yield 'regex:explain with an unknown --format' => ['regex:explain', ['pattern' => '/a/', '--format' => 'xml']];
        yield 'regex:transpile with an unknown --dialect' => ['regex:transpile', ['pattern' => '/a/', '--dialect' => 'perl']];
        yield 'regex:compare with an unknown --method' => ['regex:compare', ['pattern1' => '/a/', 'pattern2' => '/b/', '--method' => 'union']];
        yield 'regex:compare with an unknown --minimizer' => ['regex:compare', ['pattern1' => '/a/', 'pattern2' => '/b/', '--minimizer' => 'nosuch']];
        yield 'regex:compare with an unknown --determinizer, before judging the patterns' => ['regex:compare', ['pattern1' => '/(/', 'pattern2' => '/b/', '--determinizer' => 'nosuch']];
        yield 'regex:lint with an unknown --format' => ['regex:lint', ['paths' => ['.'], '--format' => 'xml']];
        yield 'regex:lint with --jobs=0' => ['regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--jobs' => '0']];
        yield 'regex:lint with a negative --jobs' => ['regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--jobs' => '-3']];
        yield 'regex:lint with a --jobs that is not a number' => ['regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--jobs' => 'many']];
        yield 'regex:lint with a fractional --jobs' => ['regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--jobs' => '1.5']];
        yield 'regex:lint with a --min-savings that is not a number' => ['regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--min-savings' => 'abc']];
        yield 'regex:lint with a negative --min-savings' => ['regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--min-savings' => '-5']];
        yield 'regex:lint with a fractional --min-savings' => ['regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--min-savings' => '1.5']];
    }

    /**
     * A --min-savings that is no whole number of 0 or more is refused as a
     * --jobs the lint cannot use is, in the console and in the JSON
     * document alike; one of 0 is read.
     */
    #[Test]
    public function test_a_min_savings_below_zero_is_refused_with_a_message(): void
    {
        $this->assertSame(2, Artisan::call('regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--min-savings' => '-5']));
        $this->assertStringContainsString('The --min-savings value must be a non-negative integer.', Artisan::output());

        $this->assertSame(2, Artisan::call('regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--min-savings' => '-5', '--format' => 'json']));
        $document = json_decode(Artisan::output(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame(['error' => 'The --min-savings value must be a non-negative integer.', 'stage' => 'usage'], $document);

        // Read before the paths: a --min-savings of 0 is not what stops the run.
        Artisan::call('regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--min-savings' => '0', '--format' => 'json']);
        $this->assertStringNotContainsString('--min-savings', Artisan::output());
    }

    /**
     * A --jobs the lint cannot use is refused with the message the Symfony
     * command gives, in the console and in the JSON document alike.
     */
    #[Test]
    public function test_a_jobs_below_one_is_refused_with_a_message(): void
    {
        $this->assertSame(2, Artisan::call('regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--jobs' => '0']));
        $this->assertStringContainsString('The --jobs value must be a positive integer.', Artisan::output());

        $this->assertSame(2, Artisan::call('regex:lint', ['paths' => ['app'], '--no-routes' => true, '--no-validators' => true, '--jobs' => '0', '--format' => 'json']));
        $document = json_decode(Artisan::output(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertStringContainsString('The --jobs value must be a positive integer.', json_encode($document, \JSON_THROW_ON_ERROR));
    }

    /**
     * A -j given after other short flags, in one bundle, keeps the value
     * the console read for it: a 0 is refused, never read as no --jobs.
     */
    #[Test]
    public function test_a_jobs_in_a_short_option_bundle_keeps_its_value(): void
    {
        $this->assertSame(2, Artisan::call('regex:lint app --no-routes --no-validators -vj0'));
        $this->assertStringContainsString('The --jobs value must be a positive integer.', Artisan::output());
    }

    /**
     * A -j ending a bundle of short flags without its value, "-vj", is
     * refused as a bare --jobs is where the console gives its raw tokens,
     * symfony/console 7.1 on; before, it reads as no --jobs, and the run
     * takes the automatic count of workers.
     */
    #[Test]
    public function test_a_bare_jobs_ending_a_short_option_bundle_is_refused(): void
    {
        $this->assertSame(2, Artisan::call('regex:lint app --no-routes --no-validators -vj'));

        if (method_exists(ArgvInput::class, 'getRawTokens')) {
            $this->assertStringContainsString('The --jobs value must be a positive integer.', Artisan::output());
        } else {
            // The run goes on to the paths, and "app" is no directory here.
            $this->assertStringContainsString('Path not found: app', Artisan::output());
        }
    }

    /**
     * A --jobs or a --min-savings written on the command line without its
     * value is no number either, and an --exclude no path: refused as
     * `regex lint` and Symfony's regex:lint refuse it, never read as the
     * default.
     */
    #[Test]
    #[DataProvider('provideBareOptions')]
    public function test_a_number_option_written_without_its_value_is_refused(string $option, string $message): void
    {
        $this->assertSame(2, Artisan::call('regex:lint app --no-routes --no-validators '.$option));
        $this->assertStringContainsString($message, Artisan::output());

        $this->assertSame(2, Artisan::call('regex:lint app --no-routes --no-validators --format=json '.$option));
        $this->assertSame(['error' => $message, 'stage' => 'usage'], json_decode(Artisan::output(), true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{option: string, message: string}>
     */
    public static function provideBareOptions(): iterable
    {
        yield '--jobs' => ['option' => '--jobs', 'message' => 'The --jobs value must be a positive integer.'];
        yield '-j' => ['option' => '-j', 'message' => 'The --jobs value must be a positive integer.'];
        yield '--min-savings' => ['option' => '--min-savings', 'message' => 'The --min-savings value must be a non-negative integer.'];
        // Never an empty list, which would lint the default excludes too.
        yield '--exclude' => ['option' => '--exclude', 'message' => 'Missing value for --exclude.'];
    }

    #[Test]
    #[DataProvider('provideFormats')]
    #[WithConfig('php-regex.php_version', 'eight')]
    public function test_a_configuration_the_lint_cannot_use_exits_2(string $format): void
    {
        $this->assertSame(2, Artisan::call('regex:lint', ['paths' => ['.'], '--format' => $format, '--no-routes' => true, '--no-validators' => true, '--jobs' => '1']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFormats(): iterable
    {
        yield 'console' => ['console'];
        yield 'json' => ['json'];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('providePatternProblems')]
    public function test_a_pattern_with_a_problem_exits_1(string $command, array $parameters): void
    {
        $this->assertSame(1, Artisan::call($command, $parameters));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function providePatternProblems(): iterable
    {
        yield 'regex:explain on an invalid pattern' => ['regex:explain', ['pattern' => '/(/']];
        yield 'regex:transpile on an invalid pattern' => ['regex:transpile', ['pattern' => '/(/']];
        yield 'regex:compare on patterns that differ' => ['regex:compare', ['pattern1' => '/a/', 'pattern2' => '/b/', '--method' => 'equivalence']];
        yield 'regex:compare on patterns that share a string' => ['regex:compare', ['pattern1' => '/[ab]/', 'pattern2' => '/a/']];
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }
}
