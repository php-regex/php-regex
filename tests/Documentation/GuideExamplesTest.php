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

use Faker\Factory;
use PHPRegex\Tests\Support\DocumentationPages;
use PHPRegex\Tests\Support\PcreGates;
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
 * trailing break removed). A result that holds the closing tag of PHP
 * stands in a block comment, which the tag does not end. A statement that
 * prints several lines may give them instead in the comment lines right
 * under it, one printed line each:
 *
 *     echo $regex->explain('/cat/i'), PHP_EOL;
 *     // Regex matches (with flags: i)
 *     //   'c'
 *
 * A statement that prints nothing gives, in the comment lines right under
 * it, the warnings it raises, each as PHP words it:
 *
 *     preg_match('/[a-z/', $value);
 *     // preg_match(): Compilation failed: missing terminating ] for character class at offset 4
 *
 * It raises those and no other. A fence sets every variable it reads: a
 * warning of the language itself, anywhere in the fence, fails the page.
 *
 * A fence that names a class of the library runs with the autoloader of
 * the repository, and one that names Faker, which the library suggests,
 * with the autoloader of the suite as well: the repository's own holds the
 * library alone. A fence that holds no statement at all, a list of
 * patterns, is shown to the reader and not run. A fence that printed a
 * line no comment gives fails the page: what a reader sees as the result
 * is what PHP printed.
 */
#[Group('documentation')]
final class GuideExamplesTest extends TestCase
{
    use PcreGates;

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
        'docs/quick-start.md',
        'docs/reference/diagnostics.md',
        'docs/reference/diagnostics/allocation-of-jit-memory-failed.md',
        'docs/reference/diagnostics/backtrack-limit-exhausted.md',
        'docs/reference/diagnostics/character-code-point-value-is-too-large.md',
        'docs/reference/diagnostics/delimiter-must-not-be-alphanumeric.md',
        'docs/reference/diagnostics/empty-regular-expression.md',
        'docs/reference/diagnostics/lookbehind-assertion-is-not-fixed-length.md',
        'docs/reference/diagnostics/malformed-utf-8-characters.md',
        'docs/reference/diagnostics/missing-closing-parenthesis.md',
        'docs/reference/diagnostics/missing-terminating-bracket-for-character-class.md',
        'docs/reference/diagnostics/no-ending-delimiter.md',
        'docs/reference/diagnostics/number-too-big-in-quantifier.md',
        'docs/reference/diagnostics/numbers-out-of-order-in-quantifier.md',
        'docs/reference/diagnostics/parentheses-are-too-deeply-nested.md',
        'docs/reference/diagnostics/pcre2-does-not-support-unicode-escapes.md',
        'docs/reference/diagnostics/posix-named-classes.md',
        'docs/reference/diagnostics/quantifier-does-not-follow-a-repeatable-item.md',
        'docs/reference/diagnostics/range-out-of-order-in-character-class.md',
        'docs/reference/diagnostics/reference-to-non-existent-subpattern.md',
        'docs/reference/diagnostics/regular-expression-is-too-large.md',
        'docs/reference/diagnostics/syntax-error-in-subpattern-name.md',
        'docs/reference/diagnostics/two-named-subpatterns-have-the-same-name.md',
        'docs/reference/diagnostics/unknown-modifier.md',
        'docs/reference/diagnostics/unknown-unicode-property.md',
        'docs/reference/diagnostics/unmatched-closing-parenthesis.md',
        'docs/reference/diagnostics/unrecognized-character-after-group-open.md',
        'docs/reference/diagnostics/unrecognized-character-follows-backslash.md',
        'docs/reference/diagnostics/utf-8-error-in-pattern.md',
        'docs/reference/logic-solver.md',
        'docs/reference/redos-analysis.md',
        'docs/reference/rules/complexity-threshold.md',
        'src/Automata/README.md',
        'src/Generator/README.md',
        'src/Optimizer/README.md',
        'src/Redos/README.md',
        'src/Transpiler/README.md',
    ];

    /**
     * The statements whose comment gives what they print.
     */
    private const STATEMENT = '/^(?P<indent>[ \t]*)(?P<statement>(?:echo|print|var_dump|var_export|print_r)\b.*;)[ \t]*\/\/[ \t]?(?P<expected>.*)$/';

    /**
     * The same statement, its result in a block comment: a result that
     * holds "?>" would end a line comment, and the PHP of the fence.
     */
    private const BLOCK_STATEMENT = '/^(?P<indent>[ \t]*)(?P<statement>(?:echo|print|var_dump|var_export|print_r)\b.*;)[ \t]*\/\*[ \t]?(?P<expected>.*?)[ \t]?\*\/[ \t]*$/';

    /**
     * A statement that prints, with no comment on its line.
     */
    private const BARE_STATEMENT = '/^(?P<indent>[ \t]*)(?P<statement>(?:echo|print|var_dump|var_export|print_r)\b.*;)[ \t]*$/';

    /**
     * A comment line under such a statement: one line it prints.
     */
    private const OUTPUT_LINE = '/^[ \t]*\/\/(?: (?P<line>.*))?$/';

    /**
     * A statement that prints nothing, whole on its line.
     */
    private const SILENT_STATEMENT = '/^(?P<indent>[ \t]*)(?P<statement>(?!(?:echo|print|var_dump|var_export|print_r|return)\b)[\w$\\\\@].*;)[ \t]*$/';

    /**
     * A comment line under such a statement: one warning it raises, the
     * function that raises it first, as PHP words it.
     */
    private const WARNING_LINE = '/^[ \t]*\/\/ (?P<warning>[\w\\\\:]+\(\): .+)$/';

    /**
     * The release whose offsets the pages give. A release before it counts
     * the offset of some compile errors from another place, which the
     * pages say in their text: there a warning is compared without it.
     */
    private const RELEASE_OF_THE_OFFSETS = '10.49';

    /**
     * The pages whose examples a release words otherwise: PCRE2 10.43 took
     * a lookbehind of bounded variable length, and its error another text.
     */
    private const PAGES_OF_A_RELEASE = [
        '10.43' => ['docs/reference/diagnostics/lookbehind-assertion-is-not-fixed-length.md'],
    ];

    /**
     * What the program of a fence opens with. Between two statements of
     * the fence it calls no function of the PCRE extension, whose last
     * error the next statement may read, and none of an extension that PHP
     * loads from its ini file.
     */
    private const CHECKER = <<<'CHECKER'
        <?php

        final class __Raised
        {
            /**
             * The warnings of the statement that is listened to.
             *
             * @var list<string>|null
             */
            public static ?array $heard = null;

            /**
             * The warnings of the language that no statement was listened for.
             *
             * @var list<string>
             */
            public static array $unheard = [];
        }

        set_error_handler(static function (int $severity, string $message): bool {
            if (0 === ($severity & error_reporting() & (E_WARNING | E_NOTICE))) {
                return false;
            }

            $name = strspn($message, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_\\:');
            if (null !== __Raised::$heard) {
                __Raised::$heard[] = $message;
            } elseif (0 === $name || '(): ' !== substr($message, $name, 4)) {
                __Raised::$unheard[] = $message;
            }

            // PHP goes on as without a handler: error_get_last() reads the warning.
            return false;
        });

        register_shutdown_function(static function (): void {
            __stopped();
            foreach (__Raised::$unheard as $message) {
                echo 'RAISED: ', json_encode($message), "\n";
            }
        });

        function __start(): void
        {
            ob_start();
        }

        function __end(string $expected): void
        {
            $printed = str_replace("\r\n", "\n", (string) ob_get_clean());
            if (rtrim($printed, "\n") === rtrim($expected, "\n")) {
                echo "ok\n";

                return;
            }
            echo 'MISMATCH: expected ', json_encode($expected), ', printed ', json_encode($printed), "\n";
        }

        function __listen(): void
        {
            __stopped();
            __Raised::$heard = [];
        }

        /**
         * A statement listened for whose warnings were never compared: it
         * stopped on an exception the fence caught.
         */
        function __stopped(): void
        {
            if (null !== __Raised::$heard) {
                echo 'MISMATCH: the statement stopped before its warnings were compared, raised ', json_encode(__Raised::$heard), "\n";
            }
        }

        function __heard(string ...$expected): void
        {
            $raised = (array) __Raised::$heard;
            __Raised::$heard = null;
            if (version_compare(explode(' ', PCRE_VERSION)[0], '{release}', '<')) {
                $expected = array_map('__without_offset', $expected);
                $raised = array_map('__without_offset', $raised);
            }
            if ($raised === $expected) {
                echo "ok\n";

                return;
            }
            echo 'MISMATCH: expected the warning ', json_encode($expected), ', raised ', json_encode($raised), "\n";
        }

        function __without_offset(string $warning): string
        {
            $text = rtrim($warning, '0123456789');

            return $text !== $warning && str_ends_with($text, ' at offset ') ? substr($text, 0, -11) : $warning;
        }
        CHECKER;

    /**
     * The pages show what the release they document prints, PHP 8.4 and
     * later; what the releases before print is said in the text around.
     */
    #[Test]
    #[DataProvider('provideFences')]
    #[RequiresPhp('>= 8.4.0')]
    public function test_a_fence_runs_and_prints_what_its_comments_say(string $page, int $line, string $code): void
    {
        $this->requiresPcre2For($page, self::PAGES_OF_A_RELEASE);

        [$exit, $stdout, $stderr] = self::runProgram(self::withTheSuggestedPackages($code, self::instrumented($code)), self::namesTheLibrary($code));
        $at = $page.' line '.$line;

        $this->assertSame(0, $exit, $at.': the fence exits with code '.$exit.' — '.trim($stderr));
        $this->assertStringNotContainsString('MISMATCH', $stdout, $at.': a comment does not give what its statement printed, or the warning it raised.');
        $this->assertStringNotContainsString('RAISED', $stdout, $at.': the fence raises a warning of the language, as a variable it reads and never set.');
        $this->assertSame([], array_values(array_filter(self::lines($stdout), static fn (string $printed): bool => 'ok' !== $printed)), $at.': every printed line stands in the comment of the statement that prints it.');
    }

    #[Test]
    public function test_each_page_holds_at_least_one_checked_statement(): void
    {
        foreach (self::PAGES as $page) {
            $statements = 0;
            foreach (DocumentationPages::phpFences($page) as $fence) {
                $program = self::instrumented($fence['code']);
                $statements += substr_count($program, '__start(); ') + substr_count($program, '__listen(); ');
            }

            $this->assertGreaterThan(0, $statements, $page.' checks what its examples print.');
        }
    }

    /**
     * A page checked from a release on is one of the pages checked.
     */
    #[Test]
    public function test_a_page_of_a_release_is_a_page_that_is_checked(): void
    {
        foreach (self::PAGES_OF_A_RELEASE as $pages) {
            foreach ($pages as $page) {
                $this->assertContains($page, self::PAGES);
            }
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
     * A result that holds "?>" cannot stand in a line comment: the closing
     * tag ends the comment, and the PHP of the fence with it. It stands in
     * a block comment, which is read the same way.
     */
    #[Test]
    public function test_a_block_comment_gives_a_result_that_holds_a_closing_tag(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented("echo '(?>a|b)', \"\\n\"; /* (?>a|b) */\necho 'c', \"\\n\"; /* d */"), false);

        $this->assertSame(0, $exit);
        $this->assertSame(['ok', 'MISMATCH: expected "d", printed "c\n"'], self::lines($stdout));
    }

    /**
     * The comment lines under a statement that prints nothing give the
     * warnings it raises, in the words of PHP: another wording is a
     * mismatch, and so is a warning that is not raised.
     */
    #[Test]
    public function test_the_comment_line_under_a_call_gives_the_warning_it_raises(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented(
            "preg_match('/a/g', 'a');\n// preg_match(): Unknown modifier 'g'\n"
            ."preg_match('/a/g', 'a');\n// preg_match(): Unknown modifier 'h'\n"
            ."preg_match('/a/', 'a');\n// preg_match(): Unknown modifier 'g'\n"
            ."preg_match('/a/g', 'a') || preg_match('/a/h', 'a');\n// preg_match(): Unknown modifier 'g'\n// preg_match(): Unknown modifier 'h'",
        ), false);

        $this->assertSame(0, $exit);
        $this->assertSame([
            'ok',
            'MISMATCH: expected the warning ["preg_match(): Unknown modifier \'h\'"], raised ["preg_match(): Unknown modifier \'g\'"]',
            'MISMATCH: expected the warning ["preg_match(): Unknown modifier \'g\'"], raised []',
            'ok',
        ], self::lines($stdout));
    }

    /**
     * The statement raises the warning of its comment and no other: an
     * undefined variable in the call is one more. A warning silenced with
     * `@` is not raised for the reader, and is not heard.
     */
    #[Test]
    public function test_a_call_raises_the_warning_of_its_comment_and_no_other(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented(
            "preg_match('/a/g', \$value);\n// preg_match(): Unknown modifier 'g'\n"
            ."@preg_match('/a/g', 'a');\n// preg_match(): Unknown modifier 'g'",
        ), false);

        $this->assertSame(0, $exit);
        $this->assertSame([
            'MISMATCH: expected the warning ["preg_match(): Unknown modifier \'g\'"], raised ["Undefined variable $value","preg_match(): Unknown modifier \'g\'"]',
            'MISMATCH: expected the warning ["preg_match(): Unknown modifier \'g\'"], raised []',
        ], self::lines($stdout));
    }

    /**
     * A statement that stops before its warnings are compared, on an
     * exception the fence catches, is not taken for a checked one.
     */
    #[Test]
    public function test_a_statement_that_stops_before_the_comparison_is_reported(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented(
            "try {\n    preg_match('/a/g', 'a') || throw new RuntimeException('stop');\n    // preg_match(): Unknown modifier 'g'\n} catch (RuntimeException \$e) {\n}",
        ), false);

        $this->assertSame(0, $exit);
        $this->assertSame(['MISMATCH: the statement stopped before its warnings were compared, raised ["preg_match(): Unknown modifier \'g\'"]'], self::lines($stdout));
    }

    /**
     * A statement that stops before its warnings are compared is reported
     * where the next statement is listened for: the comparison of that one
     * does not hide it.
     */
    #[Test]
    public function test_a_statement_that_stops_before_the_comparison_is_reported_before_the_next_one(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented(
            "try {\n    preg_match('/a/g', 'a') || throw new RuntimeException('stop');\n    // preg_match(): Unknown modifier 'g'\n} catch (RuntimeException \$e) {\n}\n"
            ."preg_match('/a/g', 'a');\n// preg_match(): Unknown modifier 'g'",
        ), false);

        $this->assertSame(0, $exit);
        $this->assertSame([
            'MISMATCH: the statement stopped before its warnings were compared, raised ["preg_match(): Unknown modifier \'g\'"]',
            'ok',
        ], self::lines($stdout));
    }

    /**
     * The offset of a compile error is compared on the release the pages
     * show and on the later ones; an earlier release counts some offsets
     * from another place, and its warning is compared without.
     */
    #[Test]
    public function test_the_offset_of_a_warning_is_compared_on_the_release_the_pages_show(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented(
            "preg_match('/[a-z/', 'a');\n// preg_match(): Compilation failed: missing terminating ] for character class at offset 4\n"
            ."preg_match('/[a-z/', 'a');\n// preg_match(): Compilation failed: missing terminating ] for character class at offset 999\n"
            ."preg_match('/[a-z/', 'a');\n// preg_match(): Compilation failed: missing closing parenthesis at offset 4",
        ), false);

        $this->assertSame(0, $exit);
        $raised = '["preg_match(): Compilation failed: missing terminating ] for character class at offset 4"]';
        $this->assertSame([
            'ok',
            version_compare(explode(' ', \PCRE_VERSION)[0], self::RELEASE_OF_THE_OFFSETS, '>=')
                ? 'MISMATCH: expected the warning ["preg_match(): Compilation failed: missing terminating ] for character class at offset 999"], raised '.$raised
                : 'ok',
            version_compare(explode(' ', \PCRE_VERSION)[0], self::RELEASE_OF_THE_OFFSETS, '>=')
                ? 'MISMATCH: expected the warning ["preg_match(): Compilation failed: missing closing parenthesis at offset 4"], raised '.$raised
                : 'MISMATCH: expected the warning ["preg_match(): Compilation failed: missing closing parenthesis"], raised ["preg_match(): Compilation failed: missing terminating ] for character class"]',
        ], self::lines($stdout));
    }

    /**
     * A fence reads no variable it has not set: a warning or a notice of
     * the language itself is reported when the program ends, wherever it
     * was raised. The warning of a function that no comment gives is left
     * to the text around the fence.
     */
    #[Test]
    public function test_a_fence_that_reads_what_it_never_set_is_reported(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented(
            "preg_match('/a/', \$value);\npreg_match('/a/g', 'a');\n@preg_match('/a/', \$other);\necho 'done', \"\\n\"; // done",
        ), false);

        $this->assertSame(0, $exit);
        $this->assertSame(['ok', 'RAISED: "Undefined variable $value"'], self::lines($stdout));
    }

    /**
     * The checks leave PHP as the fence left it: the statement after a
     * call still reads the error of that call, and its warning.
     */
    #[Test]
    public function test_a_check_leaves_the_error_state_to_the_next_statement(): void
    {
        [$exit, $stdout] = self::runProgram(self::instrumented(
            "preg_match('/[a-z/', 'a');\n// preg_match(): Compilation failed: missing terminating ] for character class at offset 4\n"
            ."echo preg_last_error_msg(), \"\\n\"; // Internal error\n"
            ."preg_match('/a/g', 'a');\n"
            ."echo error_get_last()['message'] ?? 'none', \"\\n\"; // preg_match(): Unknown modifier 'g'",
        ), false);

        $this->assertSame(0, $exit);
        $this->assertSame(['ok', 'ok', 'ok'], self::lines($stdout));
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
     * The program of a fence that names a package the library suggests:
     * it loads first the autoloader that holds the package, the one the
     * suite runs with.
     */
    private static function withTheSuggestedPackages(string $code, string $program): string
    {
        if (!str_contains($code, 'Faker\\')) {
            return $program;
        }

        $autoloader = \dirname((string) (new \ReflectionClass(Factory::class))->getFileName(), 5).'/autoload.php';

        return substr_replace($program, "<?php\n\nrequire ".var_export($autoloader, true).";\n", 0, \strlen("<?php\n"));
    }

    /**
     * The fence as a program: a statement that carries its result in a
     * comment keeps its place and its variables, between a start of the
     * capture and the comparison of what was printed, or of the warnings
     * that were raised. The checker prints "ok", or the difference.
     */
    private static function instrumented(string $code): string
    {
        $source = preg_split('/\R/', $code) ?: [];
        $lines = [];
        foreach ($source as $index => $line) {
            if (1 === preg_match(self::STATEMENT, $line, $statement) || 1 === preg_match(self::BLOCK_STATEMENT, $line, $statement)) {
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

            if (1 === preg_match(self::SILENT_STATEMENT, $line, $statement) && 1 === preg_match(self::WARNING_LINE, $source[$index + 1] ?? '')) {
                $raised = [];
                for ($next = $index + 1; 1 === preg_match(self::WARNING_LINE, $source[$next] ?? '', $warning); $next++) {
                    $raised[] = var_export($warning['warning'], true);
                }
                $lines[] = $statement['indent'].'__listen(); '.$statement['statement'].' __heard('.implode(', ', $raised).');';

                continue;
            }

            $lines[] = $line;
        }

        return strtr(self::CHECKER, ['{release}' => self::RELEASE_OF_THE_OFFSETS])."\n\n".implode("\n", $lines)."\n";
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
