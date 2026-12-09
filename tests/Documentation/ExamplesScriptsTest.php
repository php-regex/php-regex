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

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('documentation')]
final class ExamplesScriptsTest extends TestCase
{
    /**
     * The demo applications ship their own suites and their own trees; every
     * other PHP file under demo/ is a standalone example script.
     */
    private const APPLICATIONS = ['symfony', 'laravel'];

    /**
     * @return \Generator<string, array{script: string}>
     */
    public static function provideScripts(): \Generator
    {
        $repoRoot = \dirname(__DIR__, 2);
        $demoRoot = $repoRoot.'/demo';
        $applications = \array_map(
            static fn (string $application): string => $demoRoot.'/'.$application.'/',
            self::APPLICATIONS,
        );

        $scripts = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($demoRoot, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
        );

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            $path = $file->getPathname();

            foreach ($applications as $application) {
                if (\str_starts_with($path, $application)) {
                    continue 2;
                }
            }

            if ('php' === $file->getExtension()) {
                $scripts[] = \substr($path, \strlen($repoRoot) + 1);
            }
        }

        \sort($scripts);

        foreach ($scripts as $script) {
            yield $script => ['script' => $script];
        }
    }

    /**
     * What a script prints when it does what its README line says: the
     * figures and the verdicts that do not change from one run to the next.
     * A script that runs to the end and prints something else has stopped
     * demonstrating the library.
     *
     * @return \Generator<string, array{script: string, lines: list<string>}>
     */
    public static function provideWhatAScriptDemonstrates(): \Generator
    {
        $demonstrated = [
            'demo/automata/intersection.php' => [
                '  ✗ Both match: "order/0"',
                '  ✓ No string matches both',
            ],
            'demo/format/format.php' => [
                'For a width of 120: left as written, it fits',
                'The pattern as first written: ✓ yes',
            ],
            'demo/lint/lint.php' => [
                '  [warning] regex.lint.flag.useless.i',
                '  [warning] regex.lint.alternation.duplicateDisjunction',
                '  [warning] regex.lint.flag.useless.m',
            ],
            'demo/optimize/optimize.php' => [
                'After:   /\d{4}-\d{2}-\d{2}/',
                '  - Wrote [0-9] as \d.',
            ],
            'demo/real-world/email.php' => [
                '✓ user+tag@example.com',
                '✗ user@example..com',
            ],
            'demo/validate/errors.php' => [
                '  Code:     regex.group.unclosed',
                '  Code:     regex.range.reversed',
                '  Code:     regex.quantifier.invalidRange',
                '  Code:     regex.lookbehind.unbounded',
                '  Code:     regex.flag.unknown',
            ],
            // Fifteen literals, the six of the class included, and five
            // quantifiers, the one inside the optional group included.
            'demo/visitors/custom-visitor.php' => [
                '✓ Literal characters: 15',
                '✓ Quantifiers:        5',
            ],
        ];

        foreach ($demonstrated as $script => $lines) {
            yield $script => ['script' => $script, 'lines' => $lines];
        }
    }

    #[Test]
    #[DataProvider('provideScripts')]
    public function test_example_script_runs_clean(string $script): void
    {
        [$output, $exitCode] = $this->runScript($script);

        $this->assertSame(0, $exitCode, $output);
        $this->assertNotSame('', $output);
        // Every error is reported and displayed for the run: a script that
        // ends with code 0 on a warning or a deprecation is not clean.
        $this->assertDoesNotMatchRegularExpression(
            '/^(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error|Parse error): /m',
            $output,
            \sprintf('%s raises a PHP error.', $script),
        );
    }

    /**
     * @param list<string> $lines
     */
    #[Test]
    #[DataProvider('provideWhatAScriptDemonstrates')]
    public function test_example_script_prints_what_it_demonstrates(string $script, array $lines): void
    {
        [$output, $exitCode] = $this->runScript($script);

        $this->assertSame(0, $exitCode, $output);

        $printed = explode("\n", $output);
        foreach ($lines as $line) {
            $this->assertContains($line, $printed, \sprintf("%s no longer prints the line \"%s\":\n%s", $script, $line, $output));
        }
    }

    #[Test]
    #[DataProvider('provideScripts')]
    public function test_example_script_is_indexed_in_the_demo_readme(string $script): void
    {
        $readme = \file_get_contents(\dirname(__DIR__, 2).'/demo/README.md');

        $this->assertIsString($readme);
        $this->assertStringContainsString(
            $script,
            (string) $readme,
            \sprintf('Every example must be indexed in demo/README.md; %s is missing.', $script),
        );
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function runScript(string $script): array
    {
        // Started without a shell, both streams read: the quoting of a
        // shell is not the same on every host.
        $process = proc_open(
            [\PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=1', \dirname(__DIR__, 2).'/'.$script],
            ProcessPipes::descriptors(),
            $pipes,
        );
        $this->assertIsResource($process);
        $output = implode('', ProcessPipes::drain($pipes));
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [rtrim($output, "\n"), proc_close($process)];
    }
}
