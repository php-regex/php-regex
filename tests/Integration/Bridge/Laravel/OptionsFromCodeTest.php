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
 * An option or an argument given from code, through Artisan::call(), is
 * read as the command line would give it, as the Symfony commands read it:
 * a number as the digits written, a single value where several go as a
 * list of one, a flag as true or false. A value no command line can give, a
 * list where one value goes, a boolean for an option that takes a value, a
 * string for a flag, is a usage error naming the option or the argument,
 * never a value silently left out.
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
        yield 'lint, a list in its paths' => ['command' => 'regex:lint', 'parameters' => ['paths' => [['.']], '--no-routes' => true, '--no-validators' => true], 'message' => 'The "paths" argument takes strings, array given.'];
        yield 'lint, a string for a flag' => ['command' => 'regex:lint', 'parameters' => ['paths' => ['.'], '--no-routes' => 'false', '--no-validators' => true], 'message' => 'The "--no-routes" option takes a boolean, string given.'];
        yield 'routes, a number for a flag' => ['command' => 'regex:routes', 'parameters' => ['--validate' => 1], 'message' => 'The "--validate" option takes a boolean, int given.'];
    }

    /**
     * One path given where several go is a list of one, as one path on the
     * command line is: the run lints it, not the configured paths.
     */
    #[Test]
    public function test_a_single_path_is_read_as_a_list_of_one(): void
    {
        $project = $this->makeProject(['src/Pattern.php' => "<?php\n\npreg_match('/a/', 'a');\n", 'lib/Broken.php' => "<?php\n\npreg_match('/(/', 'a');\n"]);
        config()->set('php-regex.paths', [$project.'/src']);

        $status = Artisan::call('regex:lint', ['paths' => $project.'/lib', '--format' => 'json', '--no-routes' => true, '--no-validators' => true]);

        $display = Artisan::output();
        $this->assertSame(1, $status, $display);
        $this->assertStringContainsString('Broken.php', $display);
        $this->assertStringNotContainsString('Pattern.php', $display);
        // Oracle: the given path holds the one pattern PCRE refuses.
        $this->assertSame(1, preg_match("~preg_match\\('([^']+)'~", (string) file_get_contents($project.'/lib/Broken.php'), $broken));
        $this->assertFalse(@preg_match($broken[1], 'a'));
        $this->assertSame(1, preg_match('/a/', 'a'));
    }

    /**
     * A number given for an argument is the digits the command line writes:
     * the run is the one the string makes, as in the Symfony commands.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $written
     */
    #[Test]
    #[DataProvider('provideNumberArguments')]
    public function test_a_number_in_an_argument_is_read_as_the_digits_written(string $command, array $parameters, array $written): void
    {
        $string = Artisan::call($command, $written);
        $display = Artisan::output();

        $this->assertSame($string, Artisan::call($command, $parameters));
        $this->assertSame($display, Artisan::output());
        $this->assertStringNotContainsString('must be a string', $display);
        // Oracle: a number is no pattern PCRE compiles, its delimiter
        // alphanumeric.
        foreach (array_filter($written, is_numeric(...)) as $number) {
            $this->assertFalse(@preg_match((string) $number, ''));
        }
    }

    /**
     * @return iterable<string, array{command: string, parameters: array<string, mixed>, written: array<string, mixed>}>
     */
    public static function provideNumberArguments(): iterable
    {
        yield 'explain, its pattern' => ['command' => 'regex:explain', 'parameters' => ['pattern' => 5], 'written' => ['pattern' => '5']];
        yield 'compare, its second pattern' => ['command' => 'regex:compare', 'parameters' => ['pattern1' => '/a/', 'pattern2' => 5.5], 'written' => ['pattern1' => '/a/', 'pattern2' => '5.5']];
        yield 'transpile, its pattern' => ['command' => 'regex:transpile', 'parameters' => ['pattern' => 5, '--format' => 'json'], 'written' => ['pattern' => '5', '--format' => 'json']];
        yield 'lint, one of its paths' => ['command' => 'regex:lint', 'parameters' => ['paths' => [5], '--format' => 'json', '--no-routes' => true, '--no-validators' => true], 'written' => ['paths' => ['5'], '--format' => 'json', '--no-routes' => true, '--no-validators' => true]];
    }

    /**
     * The flags of artisan, --verbose among them, are its own: a level given
     * from code there is read as Symfony reads it.
     */
    #[Test]
    public function test_the_flags_of_the_application_are_left_to_it(): void
    {
        $this->assertSame(0, Artisan::call('regex:explain', ['pattern' => '/a/', '--verbose' => 3]), Artisan::output());
        $this->assertStringNotContainsString('option takes', Artisan::output());
        $this->assertSame(1, preg_match('/a/', 'a'));
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }
}
