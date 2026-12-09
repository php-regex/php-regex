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

use PHPRegex\Tests\Support\DocumentationPages;
use PHPRegex\Tests\Support\PlaygroundEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The pages whose every printed line is checked against the engine. A
 * ```php fence of one of them is a whole program: it runs to a zero exit
 * code, and every line it prints stands in a comment. The comment closes
 * the statement that prints:
 *
 *     echo preg_replace('/\d+/', 'N', 'a1b22c'); // aNbNc
 *
 * A `\n` in the comment is a line break (what var_dump() prints, one
 * trailing break removed). A statement that prints several lines may give
 * them instead in the comment lines right under it, one printed line each:
 *
 *     echo $regex->explain('/cat/i'), PHP_EOL;
 *     // Regex matches (with flags: i)
 *     //   'c'
 *
 * A fence that names a class of the library runs with the autoloader of
 * the repository. A fence that holds no statement at all, a list of
 * patterns, is shown to the reader and not run. A fence that printed a
 * line no comment gives fails the page: what a reader sees as the result
 * is what PHP printed.
 */
#[Group('documentation')]
final class GuideExamplesTest extends TestCase
{
    /**
     * A page is listed here once its fences follow the contract.
     */
    private const PAGES = [
        'README.md',
        'docs/concepts/ast.md',
        'docs/guides/formatting.md',
        'docs/guides/preg-replace.md',
        'docs/guides/php-regex-modifiers.md',
        'docs/guides/redos.md',
        'docs/cheat-sheet.md',
        'docs/tutorial/README.md',
        'docs/tutorial/01-basics.md',
        'docs/tutorial/02-character-classes.md',
        'docs/tutorial/03-anchors-boundaries.md',
        'docs/tutorial/04-quantifiers.md',
        'docs/tutorial/05-groups-alternation.md',
        'docs/tutorial/06-lookarounds.md',
        'docs/tutorial/07-backreferences-recursion.md',
        'docs/tutorial/08-performance-redos.md',
        'docs/tutorial/09-testing-debugging.md',
        'docs/tutorial/10-real-world-php.md',
        'docs/cookbook/credit-card.md',
        'docs/cookbook/date.md',
        'docs/cookbook/datetime.md',
        'docs/cookbook/email.md',
        'docs/cookbook/hex-color.md',
        'docs/cookbook/ipv4.md',
        'docs/cookbook/ipv6.md',
        'docs/cookbook/password.md',
        'docs/cookbook/phone-number.md',
        'docs/cookbook/semantic-version.md',
        'docs/cookbook/slug.md',
        'docs/cookbook/time.md',
        'docs/cookbook/url.md',
        'docs/cookbook/username.md',
        'docs/cookbook/uuid.md',
        'docs/reference/diagnostics.md',
        'docs/reference/diagnostics/allocation-of-jit-memory-failed.md',
        'docs/reference/diagnostics/malformed-utf-8-characters.md',
        'docs/reference/rules/complexity-threshold.md',
        'src/Generator/README.md',
    ];

    /**
     * The statements whose comment gives what they print.
     */
    private const STATEMENT = '/^(?P<indent>[ \t]*)(?P<statement>(?:echo|print|var_dump|var_export|print_r)\b.*;)[ \t]*\/\/[ \t]?(?P<expected>.*)$/';

    /**
     * A statement that prints, with no comment on its line.
     */
    private const BARE_STATEMENT = '/^(?P<indent>[ \t]*)(?P<statement>(?:echo|print|var_dump|var_export|print_r)\b.*;)[ \t]*$/';

    /**
     * A comment line under such a statement: one line it prints.
     */
    private const OUTPUT_LINE = '/^[ \t]*\/\/(?: (?P<line>.*))?$/';

    /**
     * The pages show what the release they document prints, PHP 8.4 and
     * later; what the releases before print is said in the text around.
     */
    #[Test]
    #[DataProvider('provideFences')]
    #[RequiresPhp('>= 8.4.0')]
    public function test_a_fence_runs_and_prints_what_its_comments_say(string $page, int $line, string $code): void
    {
        [$exit, $stdout, $stderr] = self::runProgram(self::instrumented($code), self::namesTheLibrary($code));
        $at = $page.' line '.$line;

        $this->assertSame(0, $exit, $at.': the fence exits with code '.$exit.' — '.trim($stderr));
        $this->assertStringNotContainsString('MISMATCH', $stdout, $at.': a comment does not give what its statement printed.');
        $this->assertSame([], array_values(array_filter(self::lines($stdout), static fn (string $printed): bool => 'ok' !== $printed)), $at.': every printed line stands in the comment of the statement that prints it.');
    }

    #[Test]
    public function test_each_page_holds_at_least_one_checked_statement(): void
    {
        foreach (self::PAGES as $page) {
            $statements = 0;
            foreach (DocumentationPages::phpFences($page) as $fence) {
                $statements += substr_count(self::instrumented($fence['code']), '__start(); ');
            }

            $this->assertGreaterThan(0, $statements, $page.' checks what its examples print.');
        }
    }

    /**
     * A fence that is not run lists patterns: nothing in it prints, so
     * nothing in it goes unchecked.
     */
    #[Test]
    public function test_a_fence_that_is_not_run_prints_nothing(): void
    {
        $listings = 0;
        foreach (self::PAGES as $page) {
            foreach (DocumentationPages::phpFences($page) as $fence) {
                if (!self::isListing($fence['code'])) {
                    continue;
                }

                $listings++;
                $this->assertDoesNotMatchRegularExpression('/^[ \t]*(?:echo|print|var_dump|var_export|print_r)\b/m', $fence['code'], $page.' line '.$fence['line'].': a fence with no statement prints nothing.');
            }
        }

        $this->assertGreaterThan(0, $listings, 'The tutorial lists patterns in fences of their own.');
    }

    /**
     * A statement that ends its line with PHP_EOL ends it with "\r\n" on
     * Windows: the line is compared without it, as on the hosts where
     * PHP_EOL is "\n".
     */
    #[Test]
    public function test_a_line_ended_as_on_windows_is_compared_without_its_line_end(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented("echo 'a', \"\\r\\n\"; // a\necho 'b', \"\\r\\n\", 'c', \"\\r\\n\"; // b\\nc"), false);

        $this->assertSame(0, $exit);
        $this->assertSame(['ok', 'ok'], self::lines($stdout));
    }

    /**
     * The comment lines right under a statement are the lines it prints;
     * a line that differs, or one more or one less, is a mismatch, and a
     * comment after a blank line is prose again.
     */
    #[Test]
    public function test_the_comment_lines_under_a_statement_give_the_lines_it_prints(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented("echo \"a\\n  b\\n\";\n// a\n//   b\n\n// prose\necho 'c', PHP_EOL;\n// d"), false);

        $this->assertSame(0, $exit);
        $this->assertSame(['ok', 'MISMATCH: expected "d", printed "c\n"'], self::lines($stdout));
    }

    /**
     * A fence without the library runs on the engine of the playground: PHP
     * without an ini file, and mbstring, which the playground loads beside
     * it. A distribution's PHP (Debian, Ubuntu) builds mbstring as a shared
     * module that only its ini file loads.
     */
    #[Test]
    public function test_a_fence_without_the_library_has_mbstring_as_the_playground_has(): void
    {
        [$exit, $stdout, $stderr] = self::runProgram(self::instrumented("var_dump(mb_check_encoding(\"touch\\xC3\", 'UTF-8'));\n// bool(false)"), false);

        $this->assertSame(0, $exit, trim($stderr));
        $this->assertSame(['ok'], self::lines($stdout));
    }

    /**
     * A fence that names a class of the library finds it.
     */
    #[Test]
    public function test_a_fence_of_the_library_runs_with_its_autoloader(): void
    {
        $code = "use PHPRegex\\Toolkit\\Regex;\n\necho Regex::create()->optimize('/[0-9]+/')->optimized, PHP_EOL; // /\\d+/";
        [$exit, $stdout] = self::runProgram(self::instrumented($code), self::namesTheLibrary($code));

        $this->assertSame(0, $exit);
        $this->assertSame(['ok'], self::lines($stdout));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function provideFences(): iterable
    {
        foreach (self::PAGES as $page) {
            foreach (DocumentationPages::phpFences($page) as $index => $fence) {
                if (self::isListing($fence['code'])) {
                    continue;
                }

                yield $page.' fence '.$index => [$page, $fence['line'], $fence['code']];
            }
        }
    }

    /**
     * A fence without a single statement: patterns shown as the reader
     * writes them in a call, `'/\d+/'`, or as they read, `/pattern/`.
     */
    private static function isListing(string $code): bool
    {
        return !str_contains($code, ';');
    }

    private static function namesTheLibrary(string $code): bool
    {
        return str_contains($code, 'PHPRegex\\');
    }

    /**
     * The fence as a program: a statement that carries its result in a
     * comment keeps its place and its variables, between a start of the
     * capture and the comparison of what was printed. The checker prints
     * "ok", or the difference.
     */
    private static function instrumented(string $code): string
    {
        $source = preg_split('/\R/', $code) ?: [];
        $lines = [];
        foreach ($source as $index => $line) {
            if (1 === preg_match(self::STATEMENT, $line, $statement)) {
                $expected = str_replace('\\n', "\n", $statement['expected']);
                $lines[] = $statement['indent'].'__start(); '.$statement['statement'].' __end('.var_export($expected, true).');';

                continue;
            }

            if (1 === preg_match(self::BARE_STATEMENT, $line, $statement) && 1 === preg_match(self::OUTPUT_LINE, $source[$index + 1] ?? '')) {
                $printed = [];
                for ($next = $index + 1; 1 === preg_match(self::OUTPUT_LINE, $source[$next] ?? '', $output); $next++) {
                    $printed[] = $output['line'] ?? '';
                }
                $lines[] = $statement['indent'].'__start(); '.$statement['statement'].' __end('.var_export(implode("\n", $printed), true).');';

                continue;
            }

            $lines[] = $line;
        }

        return "<?php\n\nfunction __start(): void\n{\n    ob_start();\n}\n\n"
            ."function __end(string \$expected): void\n{\n"
            ."    \$printed = str_replace(\"\\r\\n\", \"\\n\", (string) ob_get_clean());\n"
            ."    if (rtrim(\$printed, \"\\n\") === rtrim(\$expected, \"\\n\")) {\n"
            ."        echo \"ok\\n\";\n\n"
            ."        return;\n"
            ."    }\n"
            ."    echo 'MISMATCH: expected ', json_encode(\$expected), ', printed ', json_encode(\$printed), \"\\n\";\n"
            ."}\n\n".implode("\n", $lines)."\n";
    }

    /**
     * The program under the interpreter that runs the suite, as the
     * playground runs it: without an ini file, and with mbstring, the same
     * on every machine. A fence of the library runs with the ini file,
     * whose extensions it needs, and the autoloader of the repository. The
     * deadline stops an endless loop.
     *
     * @return array{int, string, string}
     */
    private static function runProgram(string $source, bool $library): array
    {
        $file = tempnam(sys_get_temp_dir(), 'phpregex-guide-fence');
        \assert(\is_string($file));
        file_put_contents($file, $source);
        $stdoutFile = $file.'.out';
        $stderrFile = $file.'.err';

        $settings = $library
            ? ['-d', 'auto_prepend_file='.realpath(DocumentationPages::ROOT.'/vendor/autoload.php')]
            : PlaygroundEngine::settings();
        $process = proc_open(
            [\PHP_BINARY, ...$settings, '-d', 'display_errors=0', '-d', 'error_reporting=E_ALL', '-d', 'pcre.jit=1', $file],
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
            proc_terminate($process);
            proc_close($process);
            unlink($stdoutFile);
            unlink($stderrFile);
            unlink($file);

            return [124, '', ''];
        }

        $exitCode = $status['exitcode'];
        proc_close($process);
        $stdout = (string) file_get_contents($stdoutFile);
        $stderr = (string) file_get_contents($stderrFile);
        unlink($stdoutFile);
        unlink($stderrFile);
        unlink($file);

        return [$exitCode, $stdout, $stderr];
    }

    /**
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        $lines = preg_split('/\R/', $text) ?: [];

        return array_values(array_filter($lines, static fn (string $line): bool => '' !== trim($line)));
    }
}
