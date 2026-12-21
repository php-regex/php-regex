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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `regex redos --input-file` reads what can be read, not only a regular
 * file: `--input-file=/dev/stdin` behind a pipe, or the
 * `--input-file=<(...)` of a shell, which names a pipe too. A directory is
 * still refused.
 */
final class RedosInputFileStreamTest extends TestCase
{
    /**
     * On Linux both name /proc/self/fd/0, whose link reads "pipe:[…]"
     * behind a pipe: a name no path opens, and that a thread-safe PHP, as
     * the official images of 8.6 build, also checks with is_readable().
     */
    #[Test]
    #[DataProvider('provideStandardInputPaths')]
    #[RequiresOperatingSystem('Linux|Darwin')] // /dev/stdin is a path on these hosts only
    public function test_the_standard_input_is_read_as_an_input_file(string $path): void
    {
        [$exitCode, $stdout, $stderr] = self::runRedos(['redos', '/a+$/', '--input-file='.$path, '--repeat=3', '--iterations=1', '--warmup=0', '--json'], 'ab');

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $document = JsonContract::decodeDocument($stdout);
        JsonContract::assertShape('redos', $document);
        $input = JsonContract::asArray($document['input'] ?? null);
        $this->assertSame('file', $input['source'] ?? null);
        $this->assertSame(2, $input['base_length'] ?? null);
        $this->assertSame(6, $input['final_length'] ?? null);
    }

    /**
     * @return iterable<string, array{path: string}>
     */
    public static function provideStandardInputPaths(): iterable
    {
        yield 'its name' => ['path' => '/dev/stdin'];
        // The <(...) of a shell names a descriptor so: /dev/fd/63.
        yield 'its descriptor' => ['path' => '/dev/fd/0'];
    }

    #[Test]
    public function test_a_directory_is_refused_as_an_input_file(): void
    {
        [$exitCode, $stdout] = self::runRedos(['redos', '/a/', '--input-file='.__DIR__, '--json'], '');

        $this->assertSame(2, $exitCode, $stdout);
        $this->assertSame(['error' => 'Input file not readable: '.__DIR__, 'stage' => 'usage'], JsonContract::decodeDocument($stdout));
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function runRedos(array $arguments, string $stdin): array
    {
        $command = [\PHP_BINARY, '-d', 'auto_prepend_file=', \dirname(__DIR__, 3).'/src/Cli/bin/regex', '--no-ansi', '--no-visuals', ...$arguments];
        $process = proc_open($command, ProcessPipes::descriptors(true), $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        [$stdout, $stderr] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
