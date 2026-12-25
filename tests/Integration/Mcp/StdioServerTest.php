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

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Solver\InMemoryDfaCache;
use PHPRegex\Mcp\Application;
use PHPRegex\Mcp\StderrLogger;
use PHPRegex\Mcp\ToolCatalog;
use PHPRegex\Mcp\ToolDefinition;
use PHPRegex\Mcp\ToolInterface;
use PHPRegex\Mcp\ToolResult;
use PHPRegex\Parser\Text\Path;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The server driven the way a client drives it over stdio: newline-delimited
 * JSON-RPC in, the same out. The input is a socket pair, which the transport
 * selects on (a memory stream cannot be selected); the output is a file,
 * read once the session ended.
 */
final class StdioServerTest extends TestCase
{
    private const INITIALIZE = ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '0']];

    private static string $log = '';

    #[Test]
    public function test_initialize_lists_the_tools(): void
    {
        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/list'),
        ]);

        $this->assertSame(['name' => 'php-regex', 'version' => Regex::VERSION], self::at($answers, 1, 'result', 'serverInfo'));
        $tools = JsonContract::asArray(self::at($answers, 2, 'result', 'tools'));
        $names = [];
        foreach ($tools as $tool) {
            $tool = JsonContract::asArray($tool);
            $names[] = $tool['name'];
            // The SDK writes the title into the annotations as well.
            $this->assertSame(['title' => $tool['title'], 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false], $tool['annotations']);
            $this->assertArrayHasKey('inputSchema', $tool);
            $this->assertArrayHasKey('outputSchema', $tool);
            // The protocol's Tool schema requires both roots to be objects.
            $this->assertSame('object', JsonContract::asArray($tool['inputSchema'])['type'] ?? null);
            $this->assertSame('object', JsonContract::asArray($tool['outputSchema'])['type'] ?? null);
        }
        $this->assertSame(['regex_validate', 'regex_explain', 'regex_format', 'regex_transpile', 'regex_redos', 'regex_compare', 'regex_generate', 'regex_lint'], $names);
    }

    #[Test]
    public function test_tools_call_answers_the_text_and_the_structured_document(): void
    {
        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_validate', 'arguments' => ['pattern' => '/a+/']]),
            self::request(3, 'tools/call', ['name' => 'regex_transpile', 'arguments' => ['pattern' => '/a\Kb/', 'dialect' => 'js']]),
        ]);

        $valid = JsonContract::asArray(self::at($answers, 2, 'result'));
        $this->assertNotTrue($valid['isError'] ?? false);
        $this->assertSame('Valid.', self::at($answers, 2, 'result', 'content', '0', 'text'));
        $this->assertTrue(self::at($answers, 2, 'result', 'structuredContent', 'validation', 'is_valid'));

        $this->assertTrue(self::at($answers, 3, 'result', 'isError'));
        $this->assertSame('\K is not supported in JavaScript. Capture what follows it and read the group, as "a(b)" for "a\Kb".', self::at($answers, 3, 'result', 'content', '0', 'text'));
        $this->assertSame(['error' => '\K is not supported in JavaScript. Capture what follows it and read the group, as "a(b)" for "a\Kb".', 'stage' => 'pattern'], self::at($answers, 3, 'result', 'structuredContent'));
    }

    /**
     * The argument of each pattern is checked by the server against the
     * schema, before the tool.
     */
    #[Test]
    public function test_two_patterns_are_compared(): void
    {
        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_compare', 'arguments' => ['pattern1' => '/[a-z]+/', 'pattern2' => '/edit/', 'method' => 'subset']]),
            self::request(3, 'tools/call', ['name' => 'regex_compare', 'arguments' => ['pattern1' => '/[a-z]+/']]),
            self::request(4, 'tools/call', ['name' => 'regex_compare', 'arguments' => ['pattern1' => '/a/', 'pattern2' => '/a/', 'method' => 'union']]),
        ]);

        $counterexample = self::at($answers, 2, 'result', 'structuredContent', 'counterexample');
        $this->assertIsString($counterexample);
        $this->assertSame(1, preg_match('/^[a-z]+\z/', $counterexample));
        $this->assertNotSame('edit', $counterexample);
        $this->assertSame('Pattern 1 matches the whole of "'.$counterexample.'", pattern 2 does not.', self::at($answers, 2, 'result', 'content', '0', 'text'));
        $this->assertFalse(self::at($answers, 2, 'result', 'structuredContent', 'subset'));
        $this->assertSame(-32602, self::at($answers, 3, 'error', 'code'));
        $this->assertSame(-32602, self::at($answers, 4, 'error', 'code'));
    }

    /**
     * Without u, "é{2}" repeats the second byte of "é" alone: laid out at
     * a narrow width, the two bytes of the character land on two lines,
     * and the text holds bytes no UTF-8 character takes. The answer still
     * travels as JSON, those bytes spelled as the structured document
     * spells them.
     */
    #[Test]
    public function test_a_layout_that_splits_a_character_is_answered(): void
    {
        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_format', 'arguments' => ['pattern' => '/é{2}/', 'width' => 5]]),
        ]);

        $formatted = self::at($answers, 2, 'result', 'structuredContent', 'formatted');
        $this->assertSame("/\n    \\xC3\n    \\xA9{2}\n/x", $formatted);
        $this->assertSame($formatted, self::at($answers, 2, 'result', 'content', '0', 'text'));
        // The spelled layout matches what the pattern given matches.
        $this->assertSame(1, preg_match('/é{2}/', "é\xA9"));
        $this->assertSame(0, preg_match('/é{2}/', 'éé'));
        $this->assertSame(1, preg_match($formatted, "é\xA9"));
        $this->assertSame(0, preg_match($formatted, 'éé'));
    }

    #[Test]
    public function test_the_server_target_is_the_default_of_a_call(): void
    {
        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_validate', 'arguments' => ['pattern' => '/\p{Script=Latin}/u']]),
            self::request(3, 'tools/call', ['name' => 'regex_validate', 'arguments' => ['pattern' => '/\p{Script=Latin}/u', 'php_version' => '8.2']]),
        ], ['php_version' => '8.0']);

        $this->assertFalse(self::at($answers, 2, 'result', 'structuredContent', 'validation', 'is_valid'));
        $this->assertTrue(self::at($answers, 3, 'result', 'structuredContent', 'validation', 'is_valid'));
    }

    #[Test]
    public function test_an_unknown_tool_is_a_json_rpc_error_not_a_tool_result(): void
    {
        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_unknown', 'arguments' => ['pattern' => '/a/']]),
        ]);

        $this->assertArrayNotHasKey('result', $answers[2]);
        $this->assertSame(-32602, self::at($answers, 2, 'error', 'code'));
    }

    #[Test]
    public function test_an_argument_the_schema_refuses_is_a_json_rpc_error(): void
    {
        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_redos', 'arguments' => ['pattern' => '/a/', 'mode' => 'off']]),
        ]);

        $this->assertArrayNotHasKey('result', $answers[2]);
        $this->assertSame(-32602, self::at($answers, 2, 'error', 'code'));
    }

    #[Test]
    public function test_a_tool_that_throws_keeps_the_server_serving(): void
    {
        $throwing = new class implements ToolInterface {
            public function execute(array $arguments): ToolResult
            {
                throw new \RuntimeException('boom');
            }
        };
        $catalog = ToolCatalog::create()->with(new ToolDefinition('regex_boom', 'Boom', 'Throws.', ['type' => 'object', 'properties' => [], 'additionalProperties' => false], ['type' => 'object'], $throwing));

        $answers = $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_boom', 'arguments' => (object) []]),
            self::request(3, 'tools/call', ['name' => 'regex_validate', 'arguments' => ['pattern' => '/a/']]),
        ], [], $catalog);

        $this->assertSame(-32603, self::at($answers, 2, 'error', 'code'));
        $this->assertSame('Valid.', self::at($answers, 3, 'result', 'content', '0', 'text'));
    }

    /**
     * A memory stream cannot be selected on. mcp/sdk 0.9, which PHP 8.1
     * installs, stops on it: the failure is logged and the process gets 1,
     * never a stack trace on the channel. 0.10, from PHP 8.2, reads such a
     * stream as any other and answers.
     */
    #[Test]
    public function test_an_input_the_transport_cannot_select_on_is_read_or_refused_with_one(): void
    {
        $input = fopen('php://memory', 'r+');
        $path = (string) tempnam(sys_get_temp_dir(), 'regex-mcp-out-');
        $output = fopen($path, 'w');
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($input);
        $this->assertIsResource($output);
        $this->assertIsResource($errors);
        fwrite($input, self::request(1, 'initialize', self::INITIALIZE)."\n");
        rewind($input);

        try {
            $exitCode = (new Application(new StderrLogger($errors)))->run([], $input, $output);
            $answer = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
        rewind($errors);
        $log = (string) stream_get_contents($errors);

        if (class_exists('Mcp\Server\Server')) {
            $this->assertSame(0, $exitCode, $log);
            $this->assertStringContainsString('"serverInfo":{"name":"php-regex"', $answer);
        } else {
            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('[error] The MCP server stopped on a transport failure: ', $log);
        }
    }

    #[Test]
    public function test_closed_streams_exit_with_one(): void
    {
        $closed = fopen('php://memory', 'r+');
        $this->assertIsResource($closed);
        fclose($closed);

        $this->assertSame(1, (new Application())->run([], $closed, $closed));
    }

    /**
     * One closed stream is enough to refuse the session, and the refusal
     * is silent: nothing was tried, so nothing is logged.
     */
    #[Test]
    public function test_one_closed_stream_exits_with_one_before_any_log(): void
    {
        foreach (['input', 'output'] as $which) {
            $closed = fopen('php://memory', 'r+');
            $open = fopen('php://memory', 'r+');
            $errors = fopen('php://memory', 'w+');
            $this->assertIsResource($closed);
            $this->assertIsResource($open);
            $this->assertIsResource($errors);
            fclose($closed);

            $input = 'input' === $which ? $closed : $open;
            $output = 'output' === $which ? $closed : $open;
            $this->assertSame(1, (new Application(new StderrLogger($errors)))->run([], $input, $output), $which);
            rewind($errors);
            $this->assertSame('', stream_get_contents($errors), 'A closed '.$which.' is refused before the server runs, so nothing is logged.');
        }
    }

    /**
     * The boundary of the process: a transport that fails is logged with
     * its cause and answered with an exit code, never a stack trace.
     */
    #[Test]
    public function test_a_transport_failure_is_logged_with_its_cause(): void
    {
        // An input whose reading fails, as on a device error: the SDK, 0.9 or
        // 0.10, stops listening on it. A failed write it logs and goes past.
        $broken = new class {
            /**
             * @var resource|null
             */
            public $context;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                return true;
            }

            public function stream_read(int $count): string
            {
                throw new \RuntimeException('Input/output error.');
            }

            public function stream_eof(): bool
            {
                return false;
            }

            public function stream_set_option(int $option, int $first, ?int $second): bool
            {
                return false;
            }
        };
        $this->assertTrue(stream_wrapper_register('regex-mcp-broken', $broken::class));

        try {
            $input = fopen('regex-mcp-broken://in', 'r');
            $output = fopen('php://memory', 'w+');
            $errors = fopen('php://memory', 'w+');
            $this->assertIsResource($input);
            $this->assertIsResource($output);
            $this->assertIsResource($errors);

            $exitCode = (new Application(new StderrLogger($errors)))->run([], $input, $output);
        } finally {
            stream_wrapper_unregister('regex-mcp-broken');
        }
        rewind($errors);
        $log = (string) stream_get_contents($errors);

        $this->assertSame(1, $exitCode);
        $this->assertSame("[error] The MCP server stopped on a transport failure: Input/output error.\n", $log);
    }

    /**
     * A warning PHP prints on stdout would be read as protocol: the session
     * sends PHP's own output to stderr, and gives the setting back to the
     * program that serves.
     */
    #[Test]
    public function test_the_session_sends_phps_warnings_to_stderr(): void
    {
        $before = ini_get('display_errors');

        try {
            ini_set('display_errors', '1');
            $answers = $this->callTool(static fn (): string => (string) ini_get('display_errors'));

            $this->assertSame('stderr', self::at($answers, 2, 'result', 'content', '0', 'text'));
            $this->assertSame('1', ini_get('display_errors'));
        } finally {
            ini_set('display_errors', (string) $before);
        }
    }

    /**
     * What a call leaves in the library's caches would add up over a
     * session until PHP ends the server: they are emptied after each one.
     */
    #[Test]
    public function test_a_call_leaves_nothing_in_the_caches_of_the_library(): void
    {
        $cache = new InMemoryDfaCache();
        $dfa = (new LanguageSolver())->compile('/a/');

        $answers = $this->callTool(static function () use ($cache, $dfa): string {
            $cache->write('what the call left', $dfa);

            return null === $cache->load('what the call left') ? 'not kept' : 'kept';
        });

        $this->assertSame('kept', self::at($answers, 2, 'result', 'content', '0', 'text'));
        $this->assertNull($cache->load('what the call left'));
    }

    /**
     * The parser behind a facade keeps the trees and the results of a
     * thousand patterns, 0.3 to 1.6 MB for each of the long ones here: the
     * server empties them after each call, whatever the tool.
     *
     * @param array<string, mixed> $arguments what the call names beside its pattern
     */
    #[Test]
    #[DataProvider('provideCallsOnLongPatterns')]
    public function test_a_session_keeps_nothing_of_the_patterns_it_read(string $tool, string $argument, int $groups, array $arguments): void
    {
        $catalog = ToolCatalog::create();
        // A session holds one call: its input is written whole before the
        // server reads it, and a socket pair takes a few kilobytes.
        $call = function (int $number) use ($catalog, $tool, $argument, $groups, $arguments): void {
            $answers = $this->serve([
                self::request(1, 'initialize', self::INITIALIZE),
                self::notification('notifications/initialized'),
                self::request(2, 'tools/call', ['name' => $tool, 'arguments' => [$argument => '/k'.$number.str_repeat('(?:a|b)', $groups).'/'] + $arguments]),
            ], [], $catalog);
            $this->assertNotTrue(JsonContract::asArray(self::at($answers, 2, 'result'))['isError'] ?? false, self::$log);
        };

        // The first call loads what every later one shares.
        $call(0);
        gc_collect_cycles();
        $before = memory_get_usage();
        foreach (range(1, 10) as $number) {
            $call($number);
        }
        gc_collect_cycles();

        $this->assertLessThan(256 * 1024, memory_get_usage() - $before, 'Ten calls leave less than one tree.');
    }

    /**
     * @return iterable<string, array{tool: string, argument: string, groups: int, arguments: array<string, mixed>}>
     */
    public static function provideCallsOnLongPatterns(): iterable
    {
        yield 'validate' => ['tool' => 'regex_validate', 'argument' => 'pattern', 'groups' => 400, 'arguments' => []];
        yield 'validate, over a range' => ['tool' => 'regex_validate', 'argument' => 'pattern', 'groups' => 400, 'arguments' => ['php_version' => '>=8.1']];
        yield 'explain' => ['tool' => 'regex_explain', 'argument' => 'pattern', 'groups' => 400, 'arguments' => []];
        yield 'format' => ['tool' => 'regex_format', 'argument' => 'pattern', 'groups' => 400, 'arguments' => []];
        yield 'transpile' => ['tool' => 'regex_transpile', 'argument' => 'pattern', 'groups' => 400, 'arguments' => ['dialect' => 'js']];
        yield 'redos' => ['tool' => 'regex_redos', 'argument' => 'pattern', 'groups' => 400, 'arguments' => []];
        yield 'compare' => ['tool' => 'regex_compare', 'argument' => 'pattern1', 'groups' => 400, 'arguments' => ['pattern2' => '/a/']];
        // The tool takes no longer pattern.
        yield 'generate' => ['tool' => 'regex_generate', 'argument' => 'pattern', 'groups' => 70, 'arguments' => ['seed' => 1]];
        yield 'lint' => ['tool' => 'regex_lint', 'argument' => 'pattern', 'groups' => 400, 'arguments' => []];
    }

    #[Test]
    public function test_the_end_of_input_ends_the_session_with_zero(): void
    {
        [$exitCode] = $this->serveRaw([self::request(1, 'ping')]);

        $this->assertSame(0, $exitCode);
    }

    /**
     * The answers of a session that calls a tool of the test's own, the
     * call being the request 2.
     *
     * @param \Closure(): string $text what the tool answers
     *
     * @return array<int, array<string, mixed>>
     */
    private function callTool(\Closure $text): array
    {
        $tool = new class($text) implements ToolInterface {
            /**
             * @param \Closure(): string $text
             */
            public function __construct(private readonly \Closure $text) {}

            public function execute(array $arguments): ToolResult
            {
                return ToolResult::document(($this->text)(), ['answered' => true]);
            }
        };
        $catalog = ToolCatalog::create()->with(new ToolDefinition('regex_probe', 'Probe', 'Answers the test.', ['type' => 'object', 'properties' => [], 'additionalProperties' => false], ['type' => 'object'], $tool));

        return $this->serve([
            self::request(1, 'initialize', self::INITIALIZE),
            self::notification('notifications/initialized'),
            self::request(2, 'tools/call', ['name' => 'regex_probe', 'arguments' => (object) []]),
        ], [], $catalog);
    }

    /**
     * The value at a path of keys inside the answer to a request.
     *
     * @param array<int, array<string, mixed>> $answers
     */
    private static function at(array $answers, int $id, string ...$keys): mixed
    {
        // What the server logged is the first thing to read when an answer
        // is not the one expected.
        self::assertArrayHasKey($id, $answers, 'No answer to request '.$id.". Server log:\n".self::$log);
        $value = $answers[$id];
        foreach ($keys as $key) {
            $value = JsonContract::asArray($value, 'No '.$key.' in the answer to request '.$id.". Server log:\n".self::$log);
            self::assertArrayHasKey($key, $value, 'No '.$key.' in the answer to request '.$id.". Server log:\n".self::$log);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param list<string>                                                        $lines
     * @param array{php_version?: string, pcre_version?: string, locale?: string} $target
     *
     * @return array<int, array<string, mixed>> the answers, by request id
     */
    private function serve(array $lines, array $target = [], ?ToolCatalog $catalog = null): array
    {
        [$exitCode, $stdout] = $this->serveRaw($lines, $target, $catalog);
        $this->assertSame(0, $exitCode, self::$log);

        $answers = [];
        foreach (explode("\n", rtrim($stdout, "\n")) as $line) {
            $this->assertJson($line, 'One JSON document per line, nothing else on stdout.');
            $answer = JsonContract::asArray(json_decode($line, true, 512, \JSON_THROW_ON_ERROR));
            $id = $answer['id'] ?? null;
            if (!\is_int($id)) {
                continue;
            }
            $typed = [];
            foreach ($answer as $key => $value) {
                $typed[(string) $key] = $value;
            }
            $answers[$id] = $typed;
        }

        return $answers;
    }

    /**
     * @param list<string>                                                        $lines
     * @param array{php_version?: string, pcre_version?: string, locale?: string} $target
     *
     * @return array{int, string}
     */
    private function serveRaw(array $lines, array $target = [], ?ToolCatalog $catalog = null): array
    {
        // The input is a socket pair, which the transport selects on; the
        // output is a file, read once the session ended: a socket read only
        // after the session would fill under a long answer and block the
        // transport's write forever, the test being its only reader. The
        // pair's domain is the host's: Windows has no Unix domain for a
        // pair, and the others no internet one.
        $pair = stream_socket_pair(Path::onWindows() ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$clientWrites, $serverReads] = $pair;
        $path = (string) tempnam(sys_get_temp_dir(), 'regex-mcp-out-');
        $serverWrites = fopen($path, 'w');
        $this->assertIsResource($serverWrites);

        fwrite($clientWrites, implode("\n", $lines)."\n");
        fclose($clientWrites);

        try {
            // The server's log goes to a stream of the test's, never to the
            // process's stderr: a refused tool is logged as an error, and a
            // byte on stderr fails a run under the mutation tool.
            $errors = fopen('php://memory', 'w+');
            $this->assertIsResource($errors);
            $application = new Application(new StderrLogger($errors));
            // A catalog of the test's own is served as it is; else the one
            // built for the target.
            $exitCode = null === $catalog ? $application->run($target, $serverReads, $serverWrites) : $application->serve($catalog, $serverReads, $serverWrites);
            // The transport closes the streams it was given when the session ends.
            foreach ([$serverReads, $serverWrites] as $stream) {
                if (\is_resource($stream)) {
                    fclose($stream);
                }
            }
            $stdout = (string) file_get_contents($path);
            rewind($errors);
            self::$log = (string) stream_get_contents($errors);
        } finally {
            @unlink($path);
        }

        return [$exitCode, $stdout];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function request(int $id, string $method, array $params = []): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]);
    }

    private static function notification(string $method): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'method' => $method]);
    }
}
