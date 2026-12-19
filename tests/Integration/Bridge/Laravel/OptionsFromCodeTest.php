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
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * An option given from code, through Artisan::call(), is read as the
 * command line would give it, as the Symfony commands read it: a number as
 * the digits written, a single value of an option that takes several as a
 * list of one. A value no command line can give, a list where one value
 * goes, a boolean, is a usage error naming the option, never a value
 * silently left out.
 */
#[WithConfig('php-regex.cache.directory', null)]
#[WithConfig('php-regex.cache.store', null)]
final class OptionsFromCodeTest extends LaravelTestCase
{
    use TemporaryProject;

    #[Test]
    public function test_a_number_is_read_as_the_digits_the_command_line_writes(): void
    {
        $project = $this->makeProject(['src/Pattern.php' => "<?php\n\npreg_match('/a/', 'a');\n", 'vendor/Skipped.php' => "<?php\n\npreg_match('/(/', 'a');\n"]);

        $status = Artisan::call('regex:lint', ['paths' => [$project], '--jobs' => 1, '--min-savings' => 0, '--exclude' => 'vendor', '--format' => 'json', '--no-routes' => true, '--no-validators' => true]);

        $display = Artisan::output();
        $this->assertSame(0, $status, $display);
        $document = JsonContract::decodeDocument($display);
        $this->assertArrayNotHasKey('error', $document);
        // Oracle: the excluded file holds the one pattern PCRE refuses.
        $this->assertSame(1, preg_match("~preg_match\\('([^']+)'~", (string) file_get_contents($project.'/vendor/Skipped.php'), $skipped));
        $this->assertFalse(@preg_match($skipped[1], 'a'));
        $this->assertSame(1, preg_match('/a/', 'a'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('provideUnusableValues')]
    public function test_a_value_no_command_line_gives_is_a_usage_error(string $command, array $parameters, string $message): void
    {
        $this->assertSame(2, Artisan::call($command, $parameters));
        $this->assertSame('Error: '.$message."\n", Artisan::output());

        // Asked for JSON, the error is the envelope; a --format that is
        // itself unusable asks for nothing.
        if (!\array_key_exists('--format', $parameters)) {
            $this->assertSame(2, Artisan::call($command, $parameters + ['--format' => 'json']));
            $this->assertSame(['error' => $message, 'stage' => 'usage'], JsonContract::decodeDocument(Artisan::output()));
        }
    }

    /**
     * @return iterable<string, array{command: string, parameters: array<string, mixed>, message: string}>
     */
    public static function provideUnusableValues(): iterable
    {
        yield 'explain, a list for its format' => ['command' => 'regex:explain', 'parameters' => ['pattern' => '/a/', '--format' => ['json']], 'message' => 'The "--format" option takes a string, array given.'];
        yield 'compare, a list for its method' => ['command' => 'regex:compare', 'parameters' => ['pattern1' => '/a/', 'pattern2' => '/b/', '--method' => ['subset']], 'message' => 'The "--method" option takes a string, array given.'];
        yield 'transpile, a boolean for its dialect' => ['command' => 'regex:transpile', 'parameters' => ['pattern' => '/a/', '--dialect' => true], 'message' => 'The "--dialect" option takes a string, bool given.'];
        yield 'lint, a list for its jobs' => ['command' => 'regex:lint', 'parameters' => ['paths' => ['.'], '--jobs' => [2], '--no-routes' => true, '--no-validators' => true], 'message' => 'The "--jobs" option takes a string, array given.'];
        yield 'lint, a list in its excludes' => ['command' => 'regex:lint', 'parameters' => ['paths' => ['.'], '--exclude' => [['vendor']], '--no-routes' => true, '--no-validators' => true], 'message' => 'The "--exclude" option takes strings, array given.'];
        yield 'routes, a list for its format' => ['command' => 'regex:routes', 'parameters' => ['--format' => ['console']], 'message' => 'The "--format" option takes a string, array given.'];
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }
}
