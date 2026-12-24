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

namespace PHPRegex\Tests\Unit\Mcp\Tool;

use PHPRegex\Mcp\ToolCatalog;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranspileToolTest extends TestCase
{
    use RunsRegexCli;

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $cli
     */
    #[Test]
    #[DataProvider('provideTranslations')]
    public function test_the_answer_is_the_cli_document(array $arguments, array $cli, bool $isError): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute($arguments);

        [, $stdout] = $this->runRegex([...$cli, '--json']);

        $this->assertSame($isError, $result->isError);
        $this->assertSame(JsonContract::decodeDocument($stdout), $result->structured);
    }

    /**
     * @return iterable<string, array{arguments: array<string, mixed>, cli: list<string>, isError: bool}>
     */
    public static function provideTranslations(): iterable
    {
        yield 'javascript, /m' => ['arguments' => ['pattern' => '/^a$/m', 'dialect' => 'js'], 'cli' => ['transpile', '/^a$/m', '--dialect=js'], 'isError' => false];
        yield 'html' => ['arguments' => ['pattern' => '/^[a-z]+$/i', 'dialect' => 'html'], 'cli' => ['transpile', '/^[a-z]+$/i', '--dialect=html'], 'isError' => false];
        yield 'python 3.11, an atomic group' => ['arguments' => ['pattern' => '/(?>a+)b/', 'dialect' => 'python', 'python_version' => '3.11'], 'cli' => ['transpile', '/(?>a+)b/', '--dialect=python', '--python-version=3.11'], 'isError' => false];
        yield 'python 3.10, an atomic group refused' => ['arguments' => ['pattern' => '/(?>a*a)b/', 'dialect' => 'python', 'python_version' => '3.10'], 'cli' => ['transpile', '/(?>a*a)b/', '--dialect=python', '--python-version=3.10'], 'isError' => true];
        yield 'rust 1.10, the start of a word' => ['arguments' => ['pattern' => '/[[:<:]]a/', 'dialect' => 'rust', 'rust_regex_version' => '1.10'], 'cli' => ['transpile', '/[[:<:]]a/', '--dialect=rust', '--rust-regex-version=1.10'], 'isError' => false];
        yield 'rust 1.9, the start of a word refused' => ['arguments' => ['pattern' => '/[[:<:]]a/', 'dialect' => 'rust', 'rust_regex_version' => '1.9'], 'cli' => ['transpile', '/[[:<:]]a/', '--dialect=rust', '--rust-regex-version=1.9'], 'isError' => true];
        yield 'rust 1.13.2, alternatives that start alike' => ['arguments' => ['pattern' => '/ab*b|ab*c/', 'dialect' => 'rust', 'rust_regex_version' => '1.13.2'], 'cli' => ['transpile', '/ab*b|ab*c/', '--dialect=rust', '--rust-regex-version=1.13.2'], 'isError' => false];
        yield 'go, /D' => ['arguments' => ['pattern' => '/^\d{4}$/D', 'dialect' => 'go'], 'cli' => ['transpile', '/^\d{4}$/D', '--dialect=go'], 'isError' => false];
        yield 'rust, a named group' => ['arguments' => ['pattern' => '/(?<year>\d{4})/', 'dialect' => 'rs'], 'cli' => ['transpile', '/(?<year>\d{4})/', '--dialect=rs'], 'isError' => false];
        yield 'go, a lookahead refused' => ['arguments' => ['pattern' => '/a(?=b)/', 'dialect' => 'golang'], 'cli' => ['transpile', '/a(?=b)/', '--dialect=golang'], 'isError' => true];
        yield 'javascript, a match start reset refused' => ['arguments' => ['pattern' => '/a\Kb/', 'dialect' => 'js'], 'cli' => ['transpile', '/a\Kb/', '--dialect=js'], 'isError' => true];
        yield 'javascript, a verb refused' => ['arguments' => ['pattern' => '/a(*SKIP)b/', 'dialect' => 'js'], 'cli' => ['transpile', '/a(*SKIP)b/', '--dialect=js'], 'isError' => true];
        yield 'an invalid pattern' => ['arguments' => ['pattern' => '/(a/', 'dialect' => 'js'], 'cli' => ['transpile', '/(a/', '--dialect=js'], 'isError' => true];
        yield 'a semantic error' => ['arguments' => ['pattern' => '/(?<=a+)b/', 'dialect' => 'js'], 'cli' => ['transpile', '/(?<=a+)b/', '--dialect=js'], 'isError' => true];
    }

    #[Test]
    public function test_the_text_reads_the_literal_then_the_notes(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/^a$/m', 'dialect' => 'js']);

        $this->assertSame('/(?:^|(?<=\n)(?!$))a(?=\n|$)/', $result->structured['literal']);
        $this->assertStringStartsWith($result->structured['literal']."\n", $result->text);
        $this->assertStringContainsString('Note: Applied /m', $result->text);
    }

    #[Test]
    public function test_a_refusal_is_read_in_the_text(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/a\Kb/', 'dialect' => 'js']);

        $this->assertTrue($result->isError);
        $this->assertSame('\K is not supported in JavaScript. Capture what follows it and read the group, as "a(b)" for "a\Kb".', $result->text);
        $this->assertSame(['error' => '\K is not supported in JavaScript. Capture what follows it and read the group, as "a(b)" for "a\Kb".', 'stage' => 'pattern'], $result->structured);
    }

    #[Test]
    public function test_a_missing_pattern_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['dialect' => 'js']);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage']);
    }

    #[Test]
    public function test_a_python_version_that_is_no_string_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/a/', 'dialect' => 'python', 'python_version' => 3.11]);

        $this->assertTrue($result->isError);
        $this->assertSame(['error' => 'The "python_version" argument must be a Python release, as "3.11".', 'stage' => 'usage'], $result->structured);
    }

    #[Test]
    public function test_a_rust_regex_version_that_is_no_string_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/a/', 'dialect' => 'rust', 'rust_regex_version' => 1.10]);

        $this->assertTrue($result->isError);
        $this->assertSame(['error' => 'The "rust_regex_version" argument must be a release of the regex crate, as "1.10".', 'stage' => 'usage'], $result->structured);
    }

    /**
     * The release decides what is written around: before 1.13.2 the regex
     * crate reads a repeat every alternative starts with once for all of
     * them.
     */
    #[Test]
    public function test_the_rust_regex_version_decides_what_is_written(): void
    {
        // Oracle: the first alternative gives its last "b" back.
        $this->assertSame(1, preg_match('/ab*b|ab*c/', 'abbc', $match));
        $this->assertSame('abb', $match[0]);

        $tool = ToolCatalog::create()->get('regex_transpile')->tool;

        $oldest = $tool->execute(['pattern' => '/ab*b|ab*c/', 'dialect' => 'rust']);
        $this->assertFalse($oldest->isError);
        $this->assertSame('a(?:b+)?b|ab*c', $oldest->structured['pattern']);
        $this->assertSame($oldest->structured, $tool->execute(['pattern' => '/ab*b|ab*c/', 'dialect' => 'rust', 'rust_regex_version' => '1.9'])->structured);

        $newest = $tool->execute(['pattern' => '/ab*b|ab*c/', 'dialect' => 'rust', 'rust_regex_version' => '1.13.2']);
        $this->assertSame('ab*b|ab*c', $newest->structured['pattern']);
        $this->assertSame([], $newest->structured['notes']);
    }

    #[Test]
    public function test_an_unknown_target_php_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/a/', 'dialect' => 'js', 'php_version' => 'eight']);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage']);
    }

    #[Test]
    public function test_a_warning_is_read_in_the_text(): void
    {
        // Without u, a Unicode property reads as JavaScript reads it under /u:
        // the flag is added and the addition reported.
        // Oracle: PCRE reads the first byte of "é" as a Latin-1 letter, and the character under u.
        $this->assertSame(1, preg_match('/\p{L}+/', 'é', $bytes));
        $this->assertSame("\xC3", $bytes[0]);
        $this->assertSame(1, preg_match('/\p{L}+/u', 'é', $character));
        $this->assertSame('é', $character[0]);

        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/\p{L}+/', 'dialect' => 'js']);

        $this->assertFalse($result->isError);
        $set = 'Without the u flag "\p{L}" at offset 0 takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.';
        $this->assertSame(['Added /u for Unicode property escapes.', $set], $result->structured['warnings']);
        $this->assertStringContainsString("\nWarning: Added /u for Unicode property escapes.\nWarning: ".$set, $result->text);
    }

    #[Test]
    public function test_a_missing_dialect_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/a/']);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage']);
        $this->assertSame('The "dialect" argument is required: one of javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust, rs.', $result->structured['error']);
    }

    /**
     * The argument is the dialect, which the 2.0 answer names "dialect";
     * "target" is the PHP versions judged, as in every other tool.
     */
    #[Test]
    public function test_the_dialect_is_its_own_argument_and_key(): void
    {
        $tool = ToolCatalog::create()->get('regex_transpile')->tool;

        foreach (['javascript' => 'javascript', 'js' => 'javascript', 'html_pattern' => 'html_pattern', 'html-pattern' => 'html_pattern', 'html' => 'html_pattern', 'python' => 'python', 'py' => 'python', 'go' => 'go', 'golang' => 'go', 'rust' => 'rust', 'rs' => 'rust'] as $name => $dialect) {
            $result = $tool->execute(['pattern' => '/a/', 'dialect' => $name]);

            $this->assertFalse($result->isError, $name);
            $this->assertSame($dialect, $result->structured['dialect'] ?? null, $name);
            $this->assertIsArray($result->structured['target'] ?? null, $name);
        }

        $this->assertTrue($tool->execute(['pattern' => '/a/', 'target' => 'js'])->isError);
    }

    #[Test]
    public function test_a_dialect_the_transpiler_has_no_target_for_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/a/', 'dialect' => 'perl']);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage']);
        $this->assertSame('The "dialect" argument is required: one of javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust, rs.', $result->structured['error']);
    }

    #[Test]
    public function test_a_pattern_the_lexer_or_the_parser_refuses_is_a_pattern_failure(): void
    {
        $tool = ToolCatalog::create()->get('regex_transpile')->tool;

        foreach (['/[/' => 'unclosed character class', '/(?<n/' => 'name'] as $pattern => $word) {
            $result = $tool->execute(['pattern' => $pattern, 'dialect' => 'js']);
            $this->assertTrue($result->isError, $pattern);
            $this->assertSame('pattern', $result->structured['stage'], $pattern);
            $this->assertIsString($result->structured['error']);
            $this->assertStringContainsString($word, strtolower($result->structured['error']), $pattern);
        }
    }

    #[Test]
    public function test_a_python_version_that_is_not_a_release_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_transpile')->tool->execute(['pattern' => '/a/', 'dialect' => 'python', 'python_version' => 'three']);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage']);
        $this->assertIsString($result->structured['error']);
        $this->assertStringContainsString('"python_version" must be a Python release', (string) $result->structured['error']);
    }

    #[Test]
    public function test_a_rust_regex_version_that_is_not_a_release_is_a_usage_failure(): void
    {
        $tool = ToolCatalog::create()->get('regex_transpile')->tool;

        foreach (['rust', 'python'] as $dialect) {
            // A number with a leading zero names no release: "1.09" is not 1.9.
            foreach (['1.8', '1.09', '1.10.01'] as $version) {
                $result = $tool->execute(['pattern' => '/a/', 'dialect' => $dialect, 'rust_regex_version' => $version]);

                $this->assertTrue($result->isError, $dialect.' '.$version);
                $this->assertSame(['error' => '"rust_regex_version" must be a release of the regex crate from 1.9 on, as "1.10" or "1.13.2", "'.$version.'" given.', 'stage' => 'usage'], $result->structured, $dialect.' '.$version);
            }
        }
    }

    #[Test]
    public function test_the_schema_names_the_rust_regex_version(): void
    {
        $properties = JsonContract::asArray(ToolCatalog::create()->get('regex_transpile')->inputSchema['properties'] ?? null, 'regex_transpile');

        $this->assertSame(['type' => 'string', 'description' => 'The release of the regex crate the pattern runs on, as "1.10" or "1.13.2": 1.9 when left out, the oldest one written for.'], $properties['rust_regex_version'] ?? null);
    }
}
