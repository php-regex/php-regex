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

namespace PHPRegex\Tests\Integration\Bridge\Laravel;

use Illuminate\Support\Facades\Artisan;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Tests\Support\Newlines;
use PHPRegex\Tests\Support\ResetsShellVerbosity;
use PHPRegex\Transpiler\Dialect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * regex:transpile where the run stops before or after the pattern is read,
 * and the JSON document under --quiet.
 */
final class TranspileCommandOutputTest extends LaravelTestCase
{
    use ResetsShellVerbosity;

    #[Test]
    public function test_console_lists_the_warnings_of_a_partial_translation(): void
    {
        // Oracle: "\77" is the octal escape of "?".
        $this->assertSame(1, preg_match('/a\77/', 'a?'));

        $status = Artisan::call('regex:transpile', ['pattern' => '/a\77/', '--dialect' => 'javascript']);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(0, $status);
        $this->assertStringContainsString("      WARN Transpiled to JavaScript with 1 warning.\n      Literal     : /a\\x3F/\n      Constructor : new RegExp(\"a\\\\x3F\", \"\")\n      Warning     : Converted octal escape to hex/Unicode escape for JavaScript.\n", $output);
        $this->assertStringNotContainsString('PASS', $output);
    }

    /**
     * The translation printed is the literal, the flags written in: Go,
     * Rust and Python carry them inside the pattern, "(?s)a.b", which the
     * pattern printed alone, "a.b", would lose.
     */
    #[Test]
    #[DataProvider('provideLiterals')]
    public function test_console_prints_the_literal_with_the_flags_in_it(string $dialect, string $literal): void
    {
        // Oracle: under s alone "." takes the newline.
        $this->assertSame(1, preg_match('/a.b/s', "a\nb"));
        $this->assertSame(0, preg_match('/a.b/', "a\nb"));

        $status = Artisan::call('regex:transpile', ['pattern' => '/a.b/s', '--dialect' => $dialect]);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(0, $status);
        $this->assertStringContainsString("\n      Literal     : ".$literal."\n", $output);
        $this->assertStringNotContainsString('(flags:', $output);
    }

    /**
     * @return iterable<string, array{dialect: string, literal: string}>
     */
    public static function provideLiterals(): iterable
    {
        yield 'JavaScript' => ['dialect' => 'javascript', 'literal' => '/a.b/s'];
        yield 'Python' => ['dialect' => 'python', 'literal' => "r'(?as)a.b'"];
        yield 'Go' => ['dialect' => 'go', 'literal' => '`(?s)a.b`'];
        yield 'Rust' => ['dialect' => 'rust', 'literal' => 'r"(?s)a.b"'];
    }

    #[Test]
    public function test_console_warns_of_a_set_that_takes_a_byte_without_u(): void
    {
        // Oracle: without u "\S" takes one byte of "é", and the whole character under u.
        $this->assertSame(0, preg_match('/^\S$/', 'é'));
        $this->assertSame(1, preg_match('/^\S$/u', 'é'));

        $status = Artisan::call('regex:transpile', ['pattern' => '/^\S$/', '--dialect' => 'javascript']);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(0, $status);
        $this->assertStringContainsString("      WARN Transpiled to JavaScript with 1 warning.\n", $output);
        $this->assertStringContainsString("\n      Warning     : Without the u flag \"\\S\" at offset 1 takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.\n", $output);

        $status = Artisan::call('regex:transpile', ['pattern' => '/^\S$/u', '--dialect' => 'javascript']);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(0, $status);
        $this->assertStringContainsString("      PASS Transpiled to JavaScript.\n", $output);
        $this->assertStringNotContainsString('Warning ', $output);
    }

    #[Test]
    public function test_console_passes_a_translation_without_warnings(): void
    {
        $status = Artisan::call('regex:transpile', ['pattern' => '/a+b/', '--dialect' => 'javascript']);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(0, $status);
        $this->assertStringContainsString("      PASS Transpiled to JavaScript.\n", $output);
        $this->assertStringNotContainsString('Warning ', $output);
    }

    #[Test]
    public function test_console_reports_a_construct_the_dialect_lacks(): void
    {
        $this->assertSame(1, preg_match('/a\Kb/', 'ab', $match));
        $this->assertSame(['b'], $match);

        $status = Artisan::call('regex:transpile', ['pattern' => '/a\Kb/', '--dialect' => 'javascript']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString("      FAIL Transpile failed: \\K is not supported in JavaScript. Capture what follows it and read the group, as \"a(b)\" for \"a\\Kb\".\n      Offset : 1\n", Newlines::lf(Artisan::output()));
    }

    #[Test]
    public function test_dialect_help_names_the_transpiler_dialects(): void
    {
        $command = $this->registeredCommand('regex:transpile');
        $description = $command->getDefinition()->getOption('dialect')->getDescription();

        $this->assertSame(1, preg_match('/\(([^)]*)\)/', $description, $matches), $description);
        $this->assertSame(Dialect::names(), explode(', ', $matches[1]));
    }

    #[Test]
    public function test_console_names_the_dialect_of_an_alias(): void
    {
        $status = Artisan::call('regex:transpile', ['pattern' => '/a+b/', '--dialect' => 'js']);

        $this->assertSame(0, $status);
        $output = Newlines::lf(Artisan::output());

        $this->assertStringContainsString("\nDialect : JavaScript\n", $output);
        $this->assertStringContainsString('PASS Transpiled to JavaScript.', $output);
    }

    /**
     * The dialect is named by its display name, in the banner's Dialect row
     * and in the verdict: "Target" is the PHP and the PCRE2 a pattern is
     * checked for.
     */
    #[Test]
    #[DataProvider('provideDialects')]
    public function test_console_heads_the_translation_with_the_dialect(string $dialect, string $heading): void
    {
        $status = Artisan::call('regex:transpile', ['pattern' => '/\d{4}/', '--dialect' => $dialect]);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(0, $status);
        $this->assertStringContainsString("\nDialect : ".$heading."\n", $output);
        $this->assertStringContainsString("  [1/2] Pattern\n      \u{2192} /\\d{4}/\n", $output);
        $this->assertStringContainsString('      PASS Transpiled to '.$heading.".\n", $output);
        $this->assertMatchesRegularExpression('/^Target  : PHP /m', $output);
    }

    /**
     * @return iterable<string, array{dialect: string, heading: string}>
     */
    public static function provideDialects(): iterable
    {
        yield 'JavaScript' => ['dialect' => 'js', 'heading' => 'JavaScript'];
        yield 'the HTML pattern attribute' => ['dialect' => 'html', 'heading' => 'HTML pattern attribute'];
        yield 'Python' => ['dialect' => 'python', 'heading' => 'Python'];
        yield 'Go' => ['dialect' => 'go', 'heading' => 'Go'];
        yield 'Rust' => ['dialect' => 'rust', 'heading' => 'Rust'];
    }

    #[Test]
    public function test_console_unknown_dialect_lists_the_transpiler_dialects(): void
    {
        $status = Artisan::call('regex:transpile', ['pattern' => '/a/', '--dialect' => 'ruby']);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(2, $status);
        $this->assertSame("Error: Invalid value for --dialect: 'ruby'. Use ".implode(', ', \array_slice(Dialect::names(), 0, -1)).' or '.implode('', \array_slice(Dialect::names(), -1)).".\n", $output);
        $this->assertStringContainsString('Use javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust or rs.', $output);
    }

    #[Test]
    public function test_an_unknown_format_is_a_usage_error(): void
    {
        // As the CLI and Symfony: `--format=xml` is a usage error, not a console run.
        $status = Artisan::call('regex:transpile', ['pattern' => '/a/', '--format' => 'xml']);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(2, $status);
        $this->assertSame("Error: Invalid value for --format: 'xml'. Use console or json.\n", $output);
        $this->assertStringNotContainsString('Transpiled', $output);
    }

    #[Test]
    public function test_the_format_is_read_in_any_case(): void
    {
        $status = Artisan::call('regex:transpile', ['pattern' => '/a/', '--format' => 'Console']);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('PASS Transpiled to JavaScript.', Newlines::lf(Artisan::output()));
    }

    #[Test]
    public function test_json_unknown_dialect_prints_the_usage_envelope(): void
    {
        $status = Artisan::call('regex:transpile', ['pattern' => '/a/', '--dialect' => 'perl', '--format' => 'json']);
        $output = Newlines::lf(Artisan::output());

        $this->assertSame(2, $status);
        $this->assertStringEndsWith("}\n", $output);
        $document = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame(['error', 'stage'], array_keys($document));
        $this->assertSame('usage', $document['stage']);
    }

    #[Test]
    public function test_json_document_is_printed_under_quiet(): void
    {
        $status = Artisan::call('regex:transpile', ['pattern' => '/<b>a+/', '--format' => 'json', '--quiet' => true]);

        $this->assertSame(0, $status);
        $document = json_decode(Newlines::lf(Artisan::output()), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame('/<b>a+/', $document['source'] ?? null);
    }

    /**
     * The Python release the pattern runs on decides what is carried: an
     * atomic group from Python 3.11; a release that names none is a usage
     * error, as the CLI reads it.
     */
    #[Test]
    public function test_the_python_version_decides_what_is_carried(): void
    {
        $this->assertSame([1, 0], [preg_match('/(?>a*a)b/', 'aab'), preg_match('/(?>a*a)b/', 'aa')]);

        $this->assertSame(1, Artisan::call('regex:transpile', ['pattern' => '/(?>a*a)b/', '--dialect' => 'python']));
        $this->assertSame(0, Artisan::call('regex:transpile', ['pattern' => '/(?>a*a)b/', '--dialect' => 'python', '--python-version' => '3.11']));
        $this->assertStringContainsString('(?>a*a)b', Newlines::lf(Artisan::output()));
        $this->assertSame(2, Artisan::call('regex:transpile', ['pattern' => '/a/', '--dialect' => 'python', '--python-version' => 'three']));
    }

    /**
     * The release of the regex crate the pattern runs on decides what is
     * carried, the start of a word from regex 1.10, and what is written
     * around; a release that names none is a usage error, as the CLI reads
     * it.
     */
    #[Test]
    public function test_the_rust_regex_version_decides_what_is_carried(): void
    {
        // Oracle: "[[:<:]]" is the start of a word, and the first alternative gives its last "b" back.
        $this->assertSame([1, 0], [preg_match('/[[:<:]]a/', 'b a'), preg_match('/[[:<:]]a/', 'ba')]);
        $this->assertSame(1, preg_match('/ab*b|ab*c/', 'abbc', $match));
        $this->assertSame('abb', $match[0]);

        $this->assertSame(1, Artisan::call('regex:transpile', ['pattern' => '/[[:<:]]a/', '--dialect' => 'rust']));
        $this->assertSame(0, Artisan::call('regex:transpile', ['pattern' => '/[[:<:]]a/', '--dialect' => 'rust', '--rust-regex-version' => '1.10']));
        $this->assertStringContainsString('(?-u:\b{start})a', Newlines::lf(Artisan::output()));

        $this->assertSame(0, Artisan::call('regex:transpile', ['pattern' => '/ab*b|ab*c/', '--dialect' => 'rust']));
        $this->assertStringContainsString('a(?:b+)?b|ab*c', Newlines::lf(Artisan::output()));
        $this->assertSame(0, Artisan::call('regex:transpile', ['pattern' => '/ab*b|ab*c/', '--dialect' => 'rust', '--rust-regex-version' => '1.13.2']));
        $newest = Newlines::lf(Artisan::output());
        $this->assertStringContainsString('ab*b|ab*c', $newest);
        $this->assertStringNotContainsString('Before 1.13.1', $newest);

        $this->assertSame(2, Artisan::call('regex:transpile', ['pattern' => '/a/', '--dialect' => 'rust', '--rust-regex-version' => '1.8']));
        $this->assertStringContainsString("Invalid value for --rust-regex-version: '1.8'. Use a release of the regex crate from 1.9 on, as 1.10 or 1.13.2.", Newlines::lf(Artisan::output()));
        $this->assertSame(2, Artisan::call('regex:transpile', ['pattern' => '/a/', '--dialect' => 'python', '--rust-regex-version' => 'one']));
        $this->assertSame(2, Artisan::call('regex:transpile', ['pattern' => '/a/', '--dialect' => 'rust', '--rust-regex-version' => '1.010']));
        $this->assertStringContainsString("Invalid value for --rust-regex-version: '1.010'. Use a release of the regex crate from 1.9 on, as 1.10 or 1.13.2.", Newlines::lf(Artisan::output()));
    }

    protected function getPackageProviders($app): array
    {
        return [
            PHPRegexServiceProvider::class,
        ];
    }
}
