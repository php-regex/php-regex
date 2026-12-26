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

namespace PHPRegex\Tests\Integration\Bridge\Symfony;

use PHPRegex\Symfony\Command\TranspileCommand;
use PHPRegex\Tests\Support\Newlines;
use PHPRegex\Transpiler\Dialect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * regex:transpile on the console, and the JSON document where the run stops
 * before the pattern is read.
 */
final class TranspileCommandOutputTest extends TestCase
{
    #[Test]
    public function test_console_prints_the_translation(): void
    {
        [$status, $display] = $this->transpile(['pattern' => '/a+b/i', '--dialect' => 'javascript']);

        $this->assertSame(0, $status);
        $this->assertStringContainsString("\n  [2/2] Transpilation\n      PASS Transpiled to JavaScript.\n", $display);
        $this->assertStringContainsString('Constructor : new RegExp("a+b", "i")', $display);
    }

    /**
     * The dialect is shown under its display name, in the banner's Dialect
     * row: "Target" is the PHP and the PCRE2 a pattern is checked for.
     */
    #[Test]
    #[DataProvider('provideDialects')]
    public function test_console_names_the_dialect_by_its_display_name(string $dialect, string $line): void
    {
        [$status, $display] = $this->transpile(['pattern' => '/\d{4}/', '--dialect' => $dialect]);

        $this->assertSame(0, $status);
        $this->assertStringContainsString("\n".$line."\n", Newlines::lf($display));
        $this->assertMatchesRegularExpression('/^Target  : PHP /m', Newlines::lf($display));
    }

    /**
     * @return iterable<string, array{dialect: string, line: string}>
     */
    public static function provideDialects(): iterable
    {
        yield 'JavaScript' => ['dialect' => 'js', 'line' => 'Dialect : JavaScript'];
        yield 'the HTML pattern attribute' => ['dialect' => 'html', 'line' => 'Dialect : HTML pattern attribute'];
        yield 'Python' => ['dialect' => 'python', 'line' => 'Dialect : Python'];
    }

    /**
     * The warnings and the notes of a translation each get their rows, and
     * a translation without one prints no empty row.
     */
    #[Test]
    #[DataProvider('provideTranslationRemarks')]
    public function test_console_prints_the_warnings_and_the_notes(string $pattern, string $block, string $remark, string $absentBlock): void
    {
        [$status, $display] = $this->transpile(['pattern' => $pattern, '--dialect' => 'javascript']);

        $this->assertSame(0, $status);
        $this->assertStringContainsString($block, $display);
        $this->assertStringContainsString($remark, $display);
        $this->assertStringNotContainsString($absentBlock, $display);
    }

    /**
     * @return iterable<string, array{pattern: string, block: string, remark: string, absentBlock: string}>
     */
    public static function provideTranslationRemarks(): iterable
    {
        yield 'an octal escape converted, a warning' => [
            'pattern' => '/\o{101}/',
            'block' => 'WARN Transpiled to JavaScript with 1 warning.',
            'remark' => 'Warning     : Converted octal escape to hex/Unicode escape for JavaScript.',
            'absentBlock' => 'Note ',
        ];
        yield 'extended mode applied, a note' => [
            'pattern' => '/a b/x',
            'block' => 'PASS Transpiled to JavaScript.',
            'remark' => 'Note        : Applied /x (extended mode)',
            'absentBlock' => 'Warning ',
        ];
    }

    /**
     * Without u "\S" takes one byte in PCRE and one character in JavaScript:
     * the warning gets its row, and under u there is none.
     */
    #[Test]
    public function test_console_warns_of_a_set_that_takes_a_byte_without_u(): void
    {
        // Oracle: "é" is two bytes to "\S", and one character under u.
        $this->assertSame(0, preg_match('/^\S$/D', 'é'));
        $this->assertSame(1, preg_match('/^\S$/Du', 'é'));

        [$status, $display] = $this->transpile(['pattern' => '/^\S$/D', '--dialect' => 'javascript']);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('Warning     : Without the u flag "\S" at offset 1 takes one byte in PCRE', $display);

        [$status, $display] = $this->transpile(['pattern' => '/^\S$/Du', '--dialect' => 'javascript']);

        $this->assertSame(0, $status);
        $this->assertStringNotContainsString('Warning ', $display);
        $this->assertStringContainsString('PASS Transpiled to JavaScript.', $display);
    }

    /**
     * Called from code with an ArrayInput, the pattern argument may hold a
     * value that is no string: a usage error, the envelope in JSON mode.
     */
    #[Test]
    #[DataProvider('provideFormats')]
    public function test_a_pattern_that_is_no_string_is_a_usage_error(string $format): void
    {
        $tester = new CommandTester(new TranspileCommand());
        $status = $tester->execute(['pattern' => ['/a/'], '--format' => $format]);

        $this->assertSame(2, $status);
        $display = $tester->getDisplay();
        if ('json' === $format) {
            $this->assertStringEndsWith("}\n", $display);
            $this->assertSame(['error' => 'Pattern must be a string.', 'stage' => 'usage'], json_decode($display, true, flags: \JSON_THROW_ON_ERROR));

            return;
        }

        $this->assertStringContainsString('Pattern must be a string.', $display);
        $this->assertNull(json_decode($display, true), $display);
    }

    /**
     * @return iterable<string, array{format: string}>
     */
    public static function provideFormats(): iterable
    {
        yield 'console' => ['format' => 'console'];
        yield 'json' => ['format' => 'json'];
    }

    #[Test]
    public function test_console_prints_the_message_and_the_caret_snippet(): void
    {
        self::assertEngineRefuses('/(?<=a+)b/');

        [$status, $display] = $this->transpile(['pattern' => '/(?<=a+)b/']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('FAIL Invalid pattern: Lookbehind is unbounded. PCRE requires a bounded maximum length.', $display);
        $this->assertStringContainsString('Line 1: (?<=a+)b', $display);
        $this->assertStringContainsString('Hint: Use a bounded quantifier instead of "+".', $display);
    }

    #[Test]
    public function test_console_reports_a_construct_the_dialect_lacks(): void
    {
        $this->assertSame(1, preg_match('/a\Kb/', 'ab', $match));
        $this->assertSame(['b'], $match);

        [$status, $display] = $this->transpile(['pattern' => '/a\Kb/', '--dialect' => 'javascript']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('FAIL Transpile failed: \K is not supported in JavaScript. Capture what follows it and read the group, as "a(b)" for "a\Kb".', $display);
    }

    #[Test]
    public function test_console_reports_an_unknown_dialect(): void
    {
        [$status, $display] = $this->transpile(['pattern' => '/a/', '--dialect' => 'perl']);

        $this->assertSame(2, $status);
        $this->assertSame("Error: Invalid value for --dialect: 'perl'. Use javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust or rs.\n", $display);
    }

    #[Test]
    public function test_an_unknown_format_is_a_usage_error(): void
    {
        // As the CLI: `regex transpile /a/ --format=xml` is a usage error, not a console run.
        [$status, $display] = $this->transpile(['pattern' => '/a/', '--format' => 'xml']);

        $this->assertSame(2, $status);
        $this->assertSame("Error: Invalid value for --format: 'xml'. Use console or json.\n", $display);
        $this->assertStringNotContainsString('Dialect', $display);
    }

    #[Test]
    public function test_json_unknown_dialect_prints_the_usage_envelope(): void
    {
        [$status, $display] = $this->transpile(['pattern' => '/a/', '--dialect' => 'perl', '--format' => 'json']);

        $this->assertSame(2, $status);
        $this->assertStringEndsWith("}\n", $display);
        $document = json_decode($display, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame(['error', 'stage'], array_keys($document));
        $this->assertSame('usage', $document['stage']);
    }

    #[Test]
    public function test_json_document_is_printed_under_quiet(): void
    {
        [$status, $display] = $this->transpile(['pattern' => '/<b>a+/', '--dialect' => 'javascript', '--format' => 'json'], OutputInterface::VERBOSITY_QUIET);

        $this->assertSame(0, $status);
        $document = json_decode($display, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame('/<b>a+/', $document['source'] ?? null);
    }

    /**
     * As the CLI: --dialect with no value is a usage error, where it fell
     * back to JavaScript in silence.
     */
    #[Test]
    public function test_a_dialect_option_without_a_value_is_a_usage_error(): void
    {
        [$status, $display] = $this->transpile(['pattern' => '/a/', '--dialect' => null]);

        $this->assertSame(2, $status);
        $this->assertSame("Error: Missing value for --dialect.\n", $display);
        $this->assertStringNotContainsString('Transpilation', $display);
    }

    #[Test]
    public function test_json_dialect_option_without_a_value_prints_the_usage_envelope(): void
    {
        [$status, $display] = $this->transpile(['pattern' => '/a/', '--dialect' => null, '--format' => 'json']);

        $this->assertSame(2, $status);
        $document = json_decode($display, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame('Missing value for --dialect.', $document['error'] ?? null);
        $this->assertSame('usage', $document['stage'] ?? null);
    }

    /**
     * The help names every dialect the transpiler takes, aliases included,
     * under --dialect or -d: the PHP target has --php-version and friends.
     */
    #[Test]
    public function test_the_dialect_option_lists_every_dialect(): void
    {
        $definition = (new TranspileCommand())->getDefinition();

        $this->assertSame('Dialect ('.implode(', ', Dialect::names()).')', $definition->getOption('dialect')->getDescription());
        $this->assertSame('d', $definition->getOption('dialect')->getShortcut());
        $this->assertFalse($definition->hasOption('target'));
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

        $tester = new CommandTester(new TranspileCommand());

        $this->assertSame(1, $tester->execute(['pattern' => '/(?>a*a)b/', '--dialect' => 'python']));
        $this->assertSame(0, $tester->execute(['pattern' => '/(?>a*a)b/', '--dialect' => 'python', '--python-version' => '3.11']));
        $this->assertStringContainsString('(?>a*a)b', $tester->getDisplay());
        $this->assertSame(2, $tester->execute(['pattern' => '/a/', '--dialect' => 'python', '--python-version' => 'three']));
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

        $tester = new CommandTester(new TranspileCommand());

        $this->assertSame(1, $tester->execute(['pattern' => '/[[:<:]]a/', '--dialect' => 'rust']));
        $this->assertSame(0, $tester->execute(['pattern' => '/[[:<:]]a/', '--dialect' => 'rust', '--rust-regex-version' => '1.10']));
        $this->assertStringContainsString('(?-u:\b{start})a', $tester->getDisplay());

        $this->assertSame(0, $tester->execute(['pattern' => '/ab*b|ab*c/', '--dialect' => 'rust']));
        $this->assertStringContainsString('a(?:b+)?b|ab*c', $tester->getDisplay());
        $this->assertSame(0, $tester->execute(['pattern' => '/ab*b|ab*c/', '--dialect' => 'rust', '--rust-regex-version' => '1.13.2']));
        $this->assertStringContainsString('ab*b|ab*c', $tester->getDisplay());
        $this->assertStringNotContainsString('Before 1.13.1', $tester->getDisplay());

        $this->assertSame(2, $tester->execute(['pattern' => '/a/', '--dialect' => 'rust', '--rust-regex-version' => '1.8']));
        $this->assertStringContainsString("Invalid value for --rust-regex-version: '1.8'. Use a release of the regex crate from 1.9 on, as 1.10 or 1.13.2.", $tester->getDisplay());
        $this->assertSame(2, $tester->execute(['pattern' => '/a/', '--dialect' => 'python', '--rust-regex-version' => 'one']));
        $this->assertSame(2, $tester->execute(['pattern' => '/a/', '--dialect' => 'rust', '--rust-regex-version' => '1.010']));
        $this->assertStringContainsString("Invalid value for --rust-regex-version: '1.010'. Use a release of the regex crate from 1.9 on, as 1.10 or 1.13.2.", $tester->getDisplay());
    }

    /**
     * @param array<string, string|null> $input
     *
     * @return array{int, string}
     */
    private function transpile(array $input, int $verbosity = OutputInterface::VERBOSITY_NORMAL): array
    {
        $tester = new CommandTester(new TranspileCommand());
        $status = $tester->execute($input, ['verbosity' => $verbosity]);

        return [$status, $tester->getDisplay()];
    }

    /**
     * The running engine refuses the pattern too.
     */
    private static function assertEngineRefuses(string $pattern): void
    {
        self::assertFalse(@preg_match($pattern, 'ab'), 'PCRE2 '.\PCRE_VERSION);
    }
}
