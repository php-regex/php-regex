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

namespace PHPRegex\Tests\Integration\Mcp;

use Mcp\Client\Builder;
use Mcp\Client\Transport\StdioTransport;
use Mcp\Schema\Tool;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A real client over a real process, the path a coding agent takes:
 * `regex mcp` and `regex-mcp` from the source checkout. The phar's entry is
 * checked by the release workflow, which builds it.
 */
#[Group('slow')]
#[RequiresFunction('proc_open')]
// The SDK's client reads the server's pipes without blocking, which a
// Windows pipe does not offer: a read there waits for bytes a quiet
// server never writes, and the client's deadlines never come round.
#[RequiresOperatingSystem('Linux|Darwin')]
final class ProcessSmokeTest extends TestCase
{
    private const CALLS = [
        'regex_explain' => ['pattern' => '/a+/'],
        'regex_format' => ['pattern' => '/a+/'],
        'regex_transpile' => ['pattern' => '/a+/', 'dialect' => 'js'],
        'regex_redos' => ['pattern' => '/a+/'],
        'regex_compare' => ['pattern1' => '/a+/', 'pattern2' => '/a/'],
        'regex_generate' => ['pattern' => '/a+/'],
        'regex_lint' => ['pattern' => '/a+/'],
    ];

    /**
     * @param list<string> $command
     */
    #[Test]
    #[DataProvider('provideEntries')]
    public function test_a_client_lists_and_calls_the_tools(array $command): void
    {
        // Hard deadlines on the handshake and on every request: a server that
        // never answers fails the test, it never holds the suite. The builder
        // is what Client::builder() returns, in mcp/sdk 0.9 and in 0.10, which
        // moved the client class.
        $client = (new Builder())->setClientInfo('php-regex tests', Regex::VERSION)->setInitTimeout(30)->setRequestTimeout(30)->build();
        // The SDK is installed for the tests only, beside PHPUnit: the server
        // process reads that autoloader first, as the phar carries its own.
        $client->connect(new StdioTransport(command: \PHP_BINARY, args: ['-d', 'auto_prepend_file='.self::sdkAutoloader(), '-d', 'memory_limit=128M', ...$command], cwd: \dirname(__DIR__, 3)));

        try {
            $tools = array_map(static fn (Tool $tool): string => $tool->name, $client->listTools()->tools);
            $this->assertSame(['regex_validate', 'regex_explain', 'regex_format', 'regex_transpile', 'regex_redos', 'regex_compare', 'regex_generate', 'regex_lint'], $tools);

            $answer = $client->callTool('regex_validate', ['pattern' => '/a+/']);
            $this->assertFalse($answer->isError);
            $structured = JsonContract::asArray($answer->structuredContent);
            $this->assertSame('/a+/', $structured['pattern']);
            $this->assertTrue(JsonContract::asArray($structured['validation'])['is_valid']);

            foreach (self::CALLS as $tool => $arguments) {
                $answer = $client->callTool($tool, $arguments);
                $this->assertFalse($answer->isError, $tool);
                $this->assertArrayHasKey('target', JsonContract::asArray($answer->structuredContent), $tool);
            }

            // The tables of these two take more than the 128 MB PHP gives a
            // script by default.
            $answer = $client->callTool('regex_compare', ['pattern1' => '/(a|b)*a(a|b){12}/', 'pattern2' => '/(a|b)*b(a|b){12}/', 'method' => 'subset']);
            $this->assertFalse($answer->isError);
            $this->assertSame('aaaaaaaaaaaaa', JsonContract::asArray($answer->structuredContent)['counterexample']);
        } finally {
            $client->disconnect();
        }
    }

    /**
     * @return iterable<string, array{command: list<string>}>
     */
    public static function provideEntries(): iterable
    {
        $root = \dirname(__DIR__, 3);

        yield 'regex mcp' => ['command' => [$root.'/bin/regex', 'mcp']];
        yield 'regex-mcp' => ['command' => [$root.'/src/Mcp/bin/regex-mcp']];
    }

    /**
     * A hard pattern takes more than the 128 MB PHP gives a script by
     * default, and running out of memory ends the server. A limit somebody
     * chose is theirs.
     */
    #[Test]
    #[DataProvider('provideMemoryLimits')]
    public function test_the_session_raises_the_memory_limit_php_has_by_default(string $limit, string $expected): void
    {
        $code = 'require $argv[1]; require $argv[2]; $closed = fopen("php://memory", "r+"); fclose($closed); (new PHPRegex\\Mcp\\Application())->run([], $closed, $closed); echo ini_get("memory_limit");';
        $process = proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'memory_limit='.$limit, '-r', $code, '--', self::sdkAutoloader(), \dirname(__DIR__, 3).'/vendor/autoload.php'], ProcessPipes::descriptors(), $pipes);
        $this->assertIsResource($process);
        [$stdout, $stderr] = ProcessPipes::drain($pipes);
        array_map(fclose(...), $pipes);
        proc_close($process);

        $this->assertSame($expected, $stdout, $stderr);
    }

    /**
     * @return iterable<string, array{limit: string, expected: string}>
     */
    public static function provideMemoryLimits(): iterable
    {
        yield 'the default' => ['limit' => '128M', 'expected' => '512M'];
        yield 'a lower one' => ['limit' => '64M', 'expected' => '64M'];
        yield 'a higher one' => ['limit' => '1G', 'expected' => '1G'];
        yield 'none' => ['limit' => '-1', 'expected' => '-1'];
    }

    private static function sdkAutoloader(): string
    {
        $autoloader = (new \ReflectionClass(Builder::class))->getFileName();
        self::assertIsString($autoloader);

        return \dirname($autoloader, 5).'/autoload.php';
    }
}
