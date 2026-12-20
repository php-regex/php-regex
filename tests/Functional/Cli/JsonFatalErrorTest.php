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
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Once JSON is asked for, stdout holds one JSON document even when PHP
 * stops the run: its diagnostics go to stderr, and a fatal error is
 * reported as the envelope, stage "internal", exit code 1.
 */
final class JsonFatalErrorTest extends TestCase
{
    use RunsRegexCli;

    private string $displayErrors = '';

    protected function setUp(): void
    {
        $this->displayErrors = (string) \ini_get('display_errors');
    }

    protected function tearDown(): void
    {
        ini_set('display_errors', $this->displayErrors);
    }

    #[Test]
    public function test_fatal_error_in_json_mode_prints_the_internal_envelope(): void
    {
        // The interpreter backtracks on every iteration: the one-second time
        // limit stops the run long before the iterations are done.
        [$exitCode, $stdout, $stderr] = $this->runRegexProcess([
            'redos', '/(a+)+$/',
            '--input', 'aaaaaaaaaaaaaaaaaa!',
            '--jit', '0',
            '--iterations', '100000',
            '--warmup', '0',
            '--time-limit', '1',
            '--json',
        ]);

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        // The streams first, with the trace of the shutdown folded into
        // the standard error: the reason a document is missing shows
        // here, before the contract of the document is judged.
        $this->assertStringEndsWith("\n", $stdout, $stdout.$stderr);
        $document = JsonContract::decodeDocument($stdout);
        $this->assertSame(['error', 'stage'], array_keys($document), $stdout.$stderr);
        $this->assertSame('internal', $document['stage']);
        $this->assertIsString($document['error']);
        $this->assertStringContainsString('Maximum execution time', (string) $document['error']);
        $this->assertStringContainsString('Maximum execution time', $stderr);
    }

    /**
     * A console run keeps PHP's message, and adds the error line every
     * failure has, exit code 1.
     */
    #[Test]
    public function test_fatal_error_in_console_mode_keeps_the_message_of_php(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegexProcess([
            'redos', '/(a+)+$/',
            '--input', 'aaaaaaaaaaaaaaaaaa!',
            '--jit', '0',
            '--iterations', '100000',
            '--warmup', '0',
            '--time-limit', '1',
        ]);

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        $this->assertNull(json_decode($stdout, true));
        $this->assertStringContainsString('Maximum execution time', $stdout.$stderr);
        $this->assertStringContainsString("Error: Fatal error: Maximum execution time of 1 second exceeded\n", $stderr);
    }

    /**
     * Memory exhausted leaves nothing to load the envelope with: the run
     * prepares it up front and frees a reserve before printing it.
     */
    #[Test]
    public function test_memory_exhaustion_in_json_mode_prints_the_internal_envelope(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runFatalRun('exhaust');

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        // The streams first, with the trace of the shutdown folded into
        // the standard error: the reason a document is missing shows
        // here, before the contract of the document is judged.
        if ('' === $stdout && \PHP_VERSION_ID < 80200) {
            // Some 8.1 builds lose the whole shutdown after an
            // exhaustion: no envelope, no trace of one, the exit code
            // alone left. The official builds print both.
            $this->markTestSkipped('The 8.1 build running this loses the shutdown of an exhausted process: the exit code alone arrives.');
        }
        $this->assertStringEndsWith("\n", $stdout, $stdout.$stderr);
        $document = JsonContract::decodeDocument($stdout);
        $this->assertSame(['error', 'stage'], array_keys($document), $stdout);
        $this->assertSame('internal', $document['stage']);
        $this->assertIsString($document['error']);
        $this->assertStringContainsString('Allowed memory size', (string) $document['error']);
    }

    /**
     * A run that does not ask for JSON says it ran out of memory as a run
     * with workers says it: one error line on stderr, PHP's words, exit
     * code 1 where PHP's own was 255. PHP's message stays where
     * display_errors sends it.
     */
    #[Test]
    public function test_memory_exhaustion_in_console_mode_says_so_on_stderr_and_exits_with_1(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runFatalRun('console');

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        $this->assertMatchesRegularExpression('/^Error: Fatal error: Allowed memory size of \d+ bytes exhausted \(tried to allocate \d+ bytes\)$/m', $stderr);
        $this->assertSame(1, substr_count($stderr, 'Error: '), $stderr);
        $this->assertStringContainsString('Allowed memory size', $stdout, 'PHP\'s own message is gone.');
    }

    /**
     * PHP lets the shutdown of a run it stopped at its time limit run for
     * about as long again, and stops it too: the envelope is still printed
     * when the shutdown takes longer, on a loaded host.
     */
    #[Test]
    public function test_time_limit_in_json_mode_leaves_the_envelope_the_time_to_be_written(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runFatalRun('timeout');

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        $this->assertStringEndsWith("\n", $stdout, $stdout.$stderr);
        $document = JsonContract::decodeDocument($stdout);
        $this->assertSame(['error', 'stage'], array_keys($document), $stdout);
        $this->assertSame('internal', $document['stage']);
        $this->assertSame('Fatal error: Maximum execution time of 1 second exceeded', $document['error']);
        // The limit ran out once, in the command: the shutdown did not
        // run out of it a second time.
        $this->assertSame(1, substr_count($stderr, 'Fatal error: Maximum execution time'), $stderr);
    }

    /**
     * A forked child runs the shutdown code of its parent: its fatal error
     * is its parent's to report, and stdout keeps the parent's document.
     */
    #[Test]
    #[RequiresPhpExtension('pcntl')]
    public function test_fatal_error_in_a_forked_child_prints_nothing(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runFatalRun('fork');

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $this->assertSame(['ok' => true], JsonContract::decodeDocument($stdout), $stdout);
        $this->assertStringContainsString('Allowed memory size', $stderr);
    }

    /**
     * An in-process run gives the display_errors setting back: only the
     * process of a JSON run sends PHP's diagnostics to stderr.
     */
    #[Test]
    public function test_in_process_json_run_gives_display_errors_back(): void
    {
        ini_set('display_errors', '1');

        [$exitCode] = $this->runRegex(['analyze', '/a/', '--json']);

        $this->assertSame(0, $exitCode);
        $this->assertSame('1', \ini_get('display_errors'));
    }

    /**
     * Runs tests/Fixtures/Cli/json_fatal_run.php in a process of its own.
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runFatalRun(string $mode): array
    {
        $script = \dirname(__DIR__, 2).'/Fixtures/Cli/json_fatal_run.php';
        $environment = getenv();
        $environment['XDEBUG_MODE'] = 'off';
        $trace = sys_get_temp_dir().'/phpregex-json-fatal-trace';
        @unlink($trace);

        $process = proc_open(
            [\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=1', $script, $mode, $trace],
            ProcessPipes::descriptors(true),
            $pipes,
            null,
            $environment,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        [$stdout, $stderr] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        // The trace of a shutdown whose document never arrived, where the
        // assertion message carries it.
        $shutdownTrace = is_file($trace) ? (string) file_get_contents($trace) : 'no trace file';
        @unlink($trace);

        return [$exit, $stdout, $stderr.\PHP_EOL.$shutdownTrace];
    }
}
