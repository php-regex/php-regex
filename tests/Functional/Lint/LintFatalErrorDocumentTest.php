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

use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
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
        foreach (['checkstyle', 'junit', 'github'] as $format) {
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
}
