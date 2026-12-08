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

use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A php fence the tutorial marks runnable is a promise to the reader: the
 * "Run" control on that block executes the snippet in the browser, through
 * a PHP compiled to WebAssembly, and the panel under it shows what the
 * snippet printed. The promise holds only if the snippet is a whole program
 * that produces output — the fences carry no opening tag (the runner
 * prepends one, exactly like this test) and a snippet that prints nothing
 * would open a panel with nothing in it.
 *
 * The engine here is the local PHP, not the browser build; what the test
 * guarantees is the shape of the snippet (it parses, it runs to a zero exit
 * code, it writes to stdout), which is the part the prose controls. The
 * runner displays warnings and errors as the engine emits them, so a
 * version-dependent warning is not a failure — only a fatal error, a parse
 * error or an empty output is.
 */
#[Group('documentation')]
final class RunnableFenceTest extends TestCase
{
    /**
     * A use of the library: its namespace followed by a name, as an import
     * or a qualified class reference writes it.
     */
    private const LIBRARY_REFERENCE = '/\\\\?PHPRegex\\\\\w/';

    private const TUTORIAL = __DIR__.'/../../docs/tutorial';

    private const DOCS = __DIR__.'/../../docs';

    private const AUTOLOAD = __DIR__.'/../../vendor/autoload.php';

    /**
     * Every php fence of the docs that uses the library, runs on its own and
     * prints was marked: 102 of them, the quick start's included. A fence
     * that only illustrates (a fragment, a class without a call) stays
     * copy-only.
     */
    private const MINIMUM_LIBRARY_FENCES = 102;

    /**
     * The marking pass left the tutorial with 87 runnable fences: 44 that
     * already printed (two of them gained the subject their prose had left
     * implicit), and 43 silent ones that gained the one line that prints.
     * The floor, not the exact count, is the contract: a chapter yet to be
     * written adds fences, it does not retire the ones it has. The count is
     * the tutorial's plain fences only; the other pages are checked fence by
     * fence, without a floor.
     */
    private const MINIMUM_RUNNABLE_FENCES = 87;

    #[Test]
    public function test_the_tutorial_still_marks_enough_fences_runnable(): void
    {
        $count = 0;
        foreach (glob(self::TUTORIAL.'/*.md') ?: [] as $page) {
            $count += \count(array_filter(self::runnableFences((string) $page), static fn (array $fence): bool => !$fence['library']));
        }

        $this->assertGreaterThanOrEqual(
            self::MINIMUM_RUNNABLE_FENCES,
            $count,
            sprintf('Expected at least %d runnable fences across the tutorial, found %d.', self::MINIMUM_RUNNABLE_FENCES, $count),
        );
    }

    #[Test]
    #[DataProvider('provideRunnableFences')]
    public function test_a_runnable_fence_runs_to_a_zero_exit_and_prints(string $code, string $page, int $line): void
    {
        $source = str_starts_with(ltrim($code), '<?php') ? $code : "<?php\n\n".$code;

        $stdout = '';
        $exitCode = self::runPhp($source, $stdout);

        $this->assertSame(
            0,
            $exitCode,
            sprintf('%s line %d: the snippet exits with code %d — it would show the reader an error panel.', basename($page), $line, $exitCode),
        );
        $this->assertNotSame(
            '',
            trim($stdout),
            sprintf('%s line %d: the snippet prints nothing — the run panel would open empty.', basename($page), $line),
        );
    }

    #[Test]
    #[DataProvider('provideRunnableFences')]
    public function test_a_runnable_fence_needs_only_the_php_it_runs_on(string $code, string $page, int $line): void
    {
        // A plain fence runs on the bare engine: the library is not loaded
        // there, so a fence naming a PHPRegex class must be marked
        // data-run="library" instead. Only a qualified name counts
        // (PHPRegex\Toolkit\Regex), the bare word PHPRegex does not.
        $this->assertDoesNotMatchRegularExpression(
            self::LIBRARY_REFERENCE,
            $code,
            sprintf('%s line %d: a fence that uses the library must be marked data-run="library".', basename($page), $line),
        );
    }

    #[Test]
    public function test_the_docs_mark_enough_library_fences_runnable(): void
    {
        $count = iterator_count(self::provideLibraryFences());

        $this->assertGreaterThanOrEqual(
            self::MINIMUM_LIBRARY_FENCES,
            $count,
            sprintf('Expected at least %d runnable library fences across the docs, found %d.', self::MINIMUM_LIBRARY_FENCES, $count),
        );
    }

    #[Test]
    #[DataProvider('provideLibraryFences')]
    public function test_a_library_fence_runs_to_a_zero_exit_and_prints(string $code, string $page, int $line): void
    {
        $source = str_starts_with(ltrim($code), '<?php') ? $code : "<?php\n\n".$code;
        $stdout = '';
        $exitCode = self::runPhp($source, $stdout, self::AUTOLOAD);
        $this->assertSame(0, $exitCode, sprintf('%s line %d: the library snippet exits with code %d.', basename($page), $line, $exitCode));
        $this->assertNotSame('', trim($stdout), sprintf('%s line %d: the library snippet prints nothing.', basename($page), $line));
    }

    #[Test]
    public function test_a_library_fence_may_open_with_a_declare_statement(): void
    {
        // The library is loaded before the snippet, never inside it: a
        // declare() or a namespace must stay the snippet's first statement.
        $stdout = '';
        $exitCode = self::runPhp("<?php\n\ndeclare(strict_types=1);\n\nuse PHPRegex\\Toolkit\\Regex;\n\necho Regex::class, \"\\n\";", $stdout, self::AUTOLOAD);

        $this->assertSame(0, $exitCode, $stdout);
        $this->assertSame(Regex::class, trim($stdout));
    }

    #[Test]
    public function test_a_library_fence_runs_with_the_extensions_the_library_requires(): void
    {
        // A distribution's PHP (Debian, Ubuntu, the CI runners) builds
        // mbstring and tokenizer as shared modules its ini file loads:
        // without them the library calls an undefined mb_convert_encoding()
        // to explain a pattern.
        $manifest = json_decode((string) file_get_contents(self::DOCS.'/../composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($manifest) && \is_array($manifest['require']));
        $required = array_values(array_map(static fn (string $package): string => substr($package, 4), array_filter(array_map(strval(...), array_keys($manifest['require'])), static fn (string $package): bool => str_starts_with($package, 'ext-'))));
        $this->assertContains('mbstring', $required);

        $stdout = '';
        $exitCode = self::runPhp("<?php\n\nuse PHPRegex\\Toolkit\\Regex;\n\nforeach (".var_export($required, true)." as \$name) {\n    echo \$name, ' ', var_export(extension_loaded(\$name), true), \"\\n\";\n}\n\necho Regex::create()->explain('/^a$/');", $stdout, self::AUTOLOAD);

        $this->assertSame(0, $exitCode, $stdout);
        foreach ($required as $name) {
            $this->assertStringContainsString($name." true\n", $stdout);
        }
    }

    #[Test]
    #[DataProvider('provideLibraryFences')]
    public function test_a_library_fence_uses_the_library(string $code, string $page, int $line): void
    {
        $this->assertMatchesRegularExpression(
            self::LIBRARY_REFERENCE,
            $code,
            sprintf('%s line %d: a fence marked data-run="library" that never names a PHPRegex class loads the library for nothing.', basename($page), $line),
        );
    }

    #[Test]
    public function test_the_extraction_reads_both_markers_and_ignores_other_values(): void
    {
        $page = tempnam(sys_get_temp_dir(), 'phpregex-fences');
        \assert(\is_string($page));
        file_put_contents($page, implode("\n", [
            '```php', 'echo 1;', '```', '{: data-run="" }', '',
            '```php', 'echo 2;', '```', '{: data-run="library" }', '',
            '```php', 'echo 3;', '```', '{: data-run="other" }', '',
            '```bash', 'echo 4', '```', '{: data-run="library" }', '',
        ]));

        try {
            $fences = self::runnableFences($page);
        } finally {
            unlink($page);
        }

        $this->assertSame([
            ['code' => 'echo 1;', 'line' => 2, 'library' => false],
            ['code' => 'echo 2;', 'line' => 7, 'library' => true],
        ], $fences);
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    public static function provideRunnableFences(): \Generator
    {
        yield from self::fencesOfKind(false);
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    public static function provideLibraryFences(): \Generator
    {
        yield from self::fencesOfKind(true);
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    private static function fencesOfKind(bool $library): \Generator
    {
        foreach (self::pages() as $page) {
            foreach (self::runnableFences($page) as $fence) {
                if ($fence['library'] === $library) {
                    yield substr($page, \strlen((string) realpath(self::DOCS)) + 1).':'.$fence['line'] => [$fence['code'], $page, $fence['line']];
                }
            }
        }
    }

    /**
     * Every Markdown page of the site, the built site and installed
     * dependencies left out.
     *
     * @return list<string>
     */
    private static function pages(): array
    {
        $root = (string) realpath(self::DOCS);
        $pages = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !$file->isDir() || !\in_array($file->getFilename(), ['_site', 'vendor', 'node_modules', '.jekyll-cache'], true),
        ));
        foreach ($files as $file) {
            Assert::assertInstanceOf(\SplFileInfo::class, $file);
            if ('md' === $file->getExtension()) {
                $pages[] = $file->getPathname();
            }
        }
        sort($pages);

        return $pages;
    }

    /**
     * The same extraction the site's markup expresses: a php fence whose
     * closing fence line is followed by the attribute line `{: data-run="" }`,
     * or `{: data-run="library" }` for a fence that runs on the library.
     *
     * @return list<array{code: string, line: int, library: bool}>
     */
    private static function runnableFences(string $page): array
    {
        $lines = preg_split('/\R/', (string) file_get_contents($page)) ?: [];

        $fences = [];
        $state = 'prose';
        $fence = '';
        $code = [];
        $first = 0;

        foreach ($lines as $number => $line) {
            if ('prose' === $state) {
                if (1 === preg_match('/^\s*(`{3,}|~{3,})\s*(\S*)/', $line, $open)) {
                    $state = 'php' === strtolower($open[2]) ? 'php' : 'other';
                    $fence = $open[1];
                    $code = [];
                    $first = $number + 2;
                }

                continue;
            }

            $closes = 1 === preg_match('/^\s*'.preg_quote($fence[0], '/').'{'.\strlen($fence).',}\s*$/', $line);
            if (!$closes) {
                if ('php' === $state) {
                    $code[] = $line;
                }

                continue;
            }

            $next = trim($lines[$number + 1] ?? '');
            if ('php' === $state && 1 === preg_match('/^\{:\s*data-run\s*=\s*"(library)?"\s*\}$/', $next, $marker)) {
                $fences[] = ['code' => implode("\n", $code), 'line' => $first, 'library' => isset($marker[1])];
            }

            $state = 'prose';
        }

        return $fences;
    }

    /**
     * Runs the snippet under the interpreter that runs the suite. A parse
     * error or a fatal writes to stdout/stderr with a non-zero code; an
     * endless loop dies at the deadline instead of taking the suite down.
     *
     * A plain snippet runs without an ini file, like the bare engine of the
     * browser. A snippet of the library runs with the ini file, whose
     * extensions it needs, and the autoloader prepended.
     *
     * The output lands in files, never in pipes: a pipe read can block on
     * Windows whatever the blocking mode says (php bug 47918), and a child
     * stuck in a loop closes nothing. A file is read only once the child
     * is done with it. And before PHP 8.3, proc_close() reports -1 once
     * proc_get_status() has observed the exit, so the exit code is the one
     * read at that observation, and proc_close() only reaps the child.
     */
    private static function runPhp(string $source, string &$stdout, ?string $prepend = null): int
    {
        if (null !== $prepend) {
            Assert::assertFileExists($prepend, 'The library examples run on the installed library: run composer install first.');
        }

        $file = tempnam(sys_get_temp_dir(), 'phpregex-runnable-fence');
        \assert(\is_string($file));
        file_put_contents($file, $source);
        $stdoutFile = $file.'.out';
        $stderrFile = $file.'.err';

        $process = proc_open(
            [\PHP_BINARY, ...(null === $prepend ? ['-n'] : ['-d', 'auto_prepend_file='.$prepend]), '-d', 'display_errors=0', '-d', 'error_reporting=E_ALL', $file],
            [1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
            $pipes,
        );
        \assert(\is_resource($process));

        $deadline = microtime(true) + 10.0;
        do {
            $status = proc_get_status($process);
            if ($status['running']) {
                usleep(5000);
            }
        } while ($status['running'] && microtime(true) < $deadline);

        if ($status['running']) {
            // The deadline expired and the child is still alive: kill it,
            // reap it, and leave the files unread — the run is a failure
            // whatever they hold.
            proc_terminate($process);
            proc_close($process);
            unlink($stdoutFile);
            unlink($stderrFile);
            unlink($file);

            return 124;
        }

        $exitCode = $status['exitcode'];
        proc_close($process);
        $stdout = (string) file_get_contents($stdoutFile);
        unlink($stdoutFile);
        unlink($stderrFile);
        unlink($file);

        return $exitCode;
    }
}
