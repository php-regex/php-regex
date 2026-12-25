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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A run in one process that PHP stops with a fatal error, the memory limit
 * here, still writes the failure document of its format on stdout, as a
 * run with workers does: the document alone, PHP's own message going to
 * stderr with the error line.
 */
final class LintFatalErrorDocumentTest extends TestCase
{
    use PcreGates;

    use RunsRegexCli;
    use TemporaryProject;

    private const MESSAGE = '/^Fatal error: Allowed memory size of \d+ bytes exhausted \(tried to allocate \d+ bytes\)\z/';

    /**
     * @return iterable<string, array{format: string, configured: bool}>
     */
    public static function provideFormats(): iterable
    {
        foreach (['checkstyle', 'junit', 'github', 'sarif', 'gitlab'] as $format) {
            yield $format.', on the command line' => ['format' => $format, 'configured' => false];
            yield $format.', in regex.json' => ['format' => $format, 'configured' => true];
        }
    }

    #[Test]
    #[DataProvider('provideFormats')]
    public function test_a_run_out_of_memory_writes_the_failure_document_of_its_format(string $format, bool $configured): void
    {
        $this->requiresShutdownOfAnExhaustedProcess('The failure document');

        // Patterns enough that the run cannot hold them all in 48 MB, in
        // files small enough to be read one by one.
        $file = "<?php\n";
        for ($i = 0; $i < 2000; $i++) {
            $file .= "preg_match('/a{1}b".$i."/', \$s);\n";
        }
        $files = [];
        for ($i = 0; $i < 60; $i++) {
            $files['src/a'.$i.'.php'] = $file;
        }
        if ($configured) {
            $files['regex.json'] = '{"format": "'.$format.'"}';
        }
        $this->enterProject($files);

        [$exitCode, $stdout, $stderr] = $this->runRegexProcess(
            ['lint', 'src', '--jobs=1', ...($configured ? [] : ['--format='.$format])],
            ['memory_limit=48M', 'display_errors=1'],
        );

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        $this->assertMatchesRegularExpression('/^Error: Fatal error: Allowed memory size of \d+ bytes exhausted \(tried to allocate \d+ bytes\)$/m', $stderr);
        $this->assertStringContainsString('Allowed memory size', str_replace(\PHP_EOL, "\n", $stderr));

        if ('github' === $format) {
            $this->assertMatchesRegularExpression('/^::error::Fatal error: Allowed memory size of \d+ bytes exhausted \(tried to allocate \d+ bytes\)\n\z/', $stdout);

            return;
        }

        if ('sarif' === $format) {
            $invocation = JsonContract::at(JsonContract::decodeDocument($stdout), 'runs', 0, 'invocations', 0);
            $this->assertFalse(JsonContract::at($invocation, 'executionSuccessful'));
            $message = JsonContract::at($invocation, 'toolExecutionNotifications', 0, 'message', 'text');
            $this->assertIsString($message);
            $this->assertMatchesRegularExpression(self::MESSAGE, $message);

            return;
        }

        if ('gitlab' === $format) {
            $entries = JsonContract::decodeDocument($stdout);
            $this->assertCount(1, $entries);
            $this->assertSame('blocker', JsonContract::at($entries, 0, 'severity'));
            $message = JsonContract::at($entries, 0, 'description');
            $this->assertIsString($message);
            $this->assertMatchesRegularExpression(self::MESSAGE, $message);

            return;
        }

        $this->assertNotSame('', $stdout, $stderr);
        $document = new \DOMDocument();
        $this->assertTrue(@$document->loadXML($stdout), 'Not a well-formed XML document: '.$stdout);
        $tag = 'checkstyle' === $format ? 'error' : 'failure';
        $errors = $document->getElementsByTagName($tag);
        $this->assertSame(1, $errors->length, $stdout);
        $error = $errors->item(0);
        $this->assertInstanceOf(\DOMElement::class, $error);
        $this->assertMatchesRegularExpression(self::MESSAGE, $error->getAttribute('message'));
    }

    /**
     * The binary says why it stops at its shutdown, then exits with 1: the
     * exit ended the shutdown there, before the run with workers ended its
     * own, and the results it was reading stayed in the temp directory.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_run_with_workers_that_dies_says_so_and_leaves_no_payload_file(): void
    {
        $this->enterProject([
            'src/a.php' => "<?php\npreg_match('/a/', \$s);\n",
            'src/b.php' => "<?php\npreg_match('/b/', \$s);\n",
            'temp/.gitkeep' => '',
        ]);
        $temp = getcwd().'/temp';

        [$exitCode, $stdout, $stderr] = $this->runRegexProcess(
            ['lint', 'src', '--jobs=2', '--format=json'],
            ['auto_prepend_file='.\dirname(__DIR__, 2).'/Fixtures/Cli/fatal_payload_read.php', 'sys_temp_dir='.$temp],
        );

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        $document = json_decode($stdout, true);
        $this->assertIsArray($document, $stdout.$stderr);
        $this->assertSame('internal', $document['stage'] ?? null);
        $this->assertIsString($document['error'] ?? null);
        $this->assertStringStartsWith('Fatal error: Cannot redeclare ', $document['error']);
        $this->assertSame([], glob($temp.'/regex-lint-*'), 'A payload file was left behind.');
    }
}
