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
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A run that stops before its report still writes the document of its
 * format on stdout, as the JSON format writes its envelope: a CI step that
 * reads a checkstyle or JUnit file got an empty one, and the GitHub format
 * no annotation. The error line stays on stderr, and the exit code is the
 * run's.
 */
final class LintFailureDocumentTest extends TestCase
{
    use RunsRegexCli;
    use TemporaryProject;

    private const FORMATS = ['checkstyle', 'junit', 'github', 'sarif', 'gitlab'];

    private const PHP_FILE = "<?php\n\npreg_match('/a{1}/', \$s);\n";

    /**
     * @return iterable<string, array{format: string, failure: string}>
     */
    public static function provideFailures(): iterable
    {
        foreach (self::FORMATS as $format) {
            yield $format.', a path that does not exist' => ['format' => $format, 'failure' => 'missing path'];
            yield $format.', a regex.json it cannot take' => ['format' => $format, 'failure' => 'invalid config'];
        }
    }

    #[Test]
    #[DataProvider('provideFailures')]
    public function test_a_failed_run_writes_the_document_of_its_format(string $format, string $failure): void
    {
        $project = $this->enterProject(['src/a.php' => self::PHP_FILE, 'var/cache/b.php' => self::PHP_FILE]);

        if ('missing path' === $failure) {
            [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', 'src', 'missing', '--format='.$format, '--jobs=1']);
            [$message, $file, $relative] = ['Path not found: missing', 'missing', 'missing'];
        } else {
            // The error is set on the file it comes from, named as the
            // message names it.
            $this->assertNotFalse(file_put_contents($project.'/regex.json', '{"bogus": true}'));
            $config = (getcwd() ?: '.').'/regex.json';
            [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', 'src', '--format='.$format, '--jobs=1']);
            [$message, $file, $relative] = ['Unknown key "bogus" in '.$config.'.', $config, 'regex.json'];
        }

        $this->assertSame(2, $exitCode, $stdout.$stderr);
        $this->assertFailureDocument($format, $stdout, $stderr, $message, $file, $relative, 'toolConfigurationNotifications');
    }

    #[Test]
    #[DataProvider('provideFormats')]
    #[RequiresOperatingSystem('Linux|Darwin')] // chmod 0o000 keeps a directory readable on Windows
    public function test_a_directory_it_cannot_read_is_named_in_the_document_of_its_format(string $format): void
    {
        $project = $this->enterProject(['src/a.php' => self::PHP_FILE, 'var/cache/b.php' => self::PHP_FILE]);
        $this->assertTrue(chmod($project.'/var/cache', 0o000));

        try {
            [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', '.', '--format='.$format, '--jobs=1']);
        } finally {
            chmod($project.'/var/cache', 0o700);
        }

        $this->assertSame(1, $exitCode, $stdout.$stderr);
        $this->assertFailureDocument($format, $stdout, $stderr, 'Failed to collect patterns: The directory "./var/cache" cannot be read.', './var/cache', 'var/cache', 'toolExecutionNotifications');
    }

    /**
     * @return iterable<string, array{format: string}>
     */
    public static function provideFormats(): iterable
    {
        foreach (self::FORMATS as $format) {
            yield $format => ['format' => $format];
        }
    }

    /**
     * @param string $file          the file as the message names it; each format spells its separators and its colon its own way
     * @param string $relative      the file as the report names it, from the directory of the run
     * @param string $notifications the member of the SARIF document that says it
     */
    private function assertFailureDocument(string $format, string $stdout, string $stderr, string $message, string $file, string $relative, string $notifications): void
    {
        $this->assertStringEndsWith('Error: '.$message."\n", $stderr);
        match ($format) {
            'checkstyle' => $this->assertCheckstyleFailure($stdout, $message, str_replace('\\', '/', $file)),
            'junit' => $this->assertJunitFailure($stdout, $message),
            'sarif' => $this->assertSarifFailure($stdout, $message, $relative, $notifications),
            'gitlab' => $this->assertGitlabFailure($stdout, $message, $relative),
            default => $this->assertSame('::error file='.str_replace([':', ','], ['%3A', '%2C'], $file).'::'.$message."\n", $stdout),
        };
    }

    private function assertCheckstyleFailure(string $stdout, string $message, string $file): void
    {
        $document = $this->load($stdout);
        $this->assertSame('checkstyle', $this->element($document->documentElement)->nodeName);
        $files = $document->getElementsByTagName('file');
        $this->assertSame(1, $files->length, $stdout);
        $this->assertSame($file, $this->element($files->item(0))->getAttribute('name'));
        $errors = $document->getElementsByTagName('error');
        $this->assertSame(1, $errors->length, $stdout);
        $this->assertSame('error', $this->element($errors->item(0))->getAttribute('severity'));
        $this->assertSame($message, $this->element($errors->item(0))->getAttribute('message'));
    }

    private function assertJunitFailure(string $stdout, string $message): void
    {
        $document = $this->load($stdout);
        $root = $this->element($document->documentElement);
        $this->assertSame('testsuite', $root->nodeName);
        $this->assertSame('1', $root->getAttribute('failures'));
        $failures = $document->getElementsByTagName('failure');
        $this->assertSame(1, $failures->length, $stdout);
        $failure = $this->element($failures->item(0));
        $this->assertSame('testcase', $this->element($failure->parentNode)->nodeName);
        $this->assertSame($message, $failure->getAttribute('message'));
    }

    /**
     * A file is named from the directory of the run, and the document has
     * no results: an empty list would close the alerts of the last run.
     */
    private function assertSarifFailure(string $stdout, string $message, string $uri, string $notifications): void
    {
        $run = JsonContract::at(JsonContract::decodeDocument($stdout), 'runs', 0);
        $this->assertArrayNotHasKey('results', JsonContract::asArray($run));
        $this->assertSame(Regex::VERSION, JsonContract::at($run, 'tool', 'driver', 'semanticVersion'));
        $this->assertSame([[
            'executionSuccessful' => false,
            $notifications => [[
                'level' => 'error',
                'message' => ['text' => strtr($message, ['{' => '{{', '}' => '}}'])],
                'locations' => [['physicalLocation' => ['artifactLocation' => ['uri' => $uri, 'uriBaseId' => '%SRCROOT%']]]],
            ]],
        ]], JsonContract::at($run, 'invocations'));
    }

    /**
     * One finding of the highest severity: an empty array would say that
     * the merge request fixes every finding of its target branch.
     */
    private function assertGitlabFailure(string $stdout, string $message, string $path): void
    {
        $entries = JsonContract::decodeDocument($stdout);
        $this->assertCount(1, $entries);
        $this->assertSame($message, JsonContract::at($entries, 0, 'description'));
        $this->assertSame('blocker', JsonContract::at($entries, 0, 'severity'));
        $this->assertSame(['path' => $path, 'lines' => ['begin' => 1]], JsonContract::at($entries, 0, 'location'));
    }

    private function load(string $xml): \DOMDocument
    {
        $this->assertNotSame('', $xml, 'The run wrote no document.');
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($xml), 'Not a well-formed XML document: '.$xml);

        return $document;
    }

    private function element(?object $node): \DOMElement
    {
        $this->assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }
}
