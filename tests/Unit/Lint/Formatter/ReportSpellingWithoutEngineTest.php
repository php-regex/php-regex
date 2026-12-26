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

namespace PHPRegex\Tests\Unit\Lint\Formatter;

use PHPRegex\Linter\Formatter\FormatterRegistry;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Tests\Support\EngineThatGivesUp;
use PHPRegex\Toolkit\Console\CommandResult;
use PHPRegex\Toolkit\Console\ConsoleContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A run that fails says why where a regex of the library gives up too,
 * whatever the text it quotes and the format it writes.
 */
final class ReportSpellingWithoutEngineTest extends TestCase
{
    use EngineThatGivesUp;

    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideTexts')]
    public function test_a_text_is_spelled_where_the_engine_gives_up(string $text, string $field, string $displayed, string $attribute): void
    {
        $spelled = $this->whereTheEngineGivesUp(static fn (): array => [
            ReportSpelling::displayField($text),
            ReportSpelling::displayText($text),
            ReportSpelling::xmlAttribute($text),
        ]);

        $this->assertSame([$field, $displayed, $attribute], $spelled);
    }

    /**
     * @return iterable<string, array{text: string, field: string, displayed: string, attribute: string}>
     */
    public static function provideTexts(): iterable
    {
        yield 'ASCII' => ['text' => 'App\Rule', 'field' => 'App\Rule', 'displayed' => 'App\Rule', 'attribute' => 'App\Rule'];
        yield 'controls' => ['text' => "a\e[2J\tb\0\x7F", 'field' => 'a\x1B[2J\x09b\x00\x7F', 'displayed' => "a\\x1B[2J\tb\\x00\\x7F", 'attribute' => "a\\x1B[2J&#9;b\\x00\x7F"];
        yield 'line breaks' => ['text' => "a\r\nb\rc\n", 'field' => 'a\x0D\x0Ab\x0Dc\x0A', 'displayed' => "a\r\nb\\x0Dc\n", 'attribute' => 'a&#13;&#10;b&#13;c&#10;'];
        yield 'characters past ASCII' => ['text' => "é\u{202E}\u{FFFE}", 'field' => '\x{E9}\x{202E}\x{FFFE}', 'displayed' => '\x{E9}\x{202E}\x{FFFE}', 'attribute' => "é\u{202E}\\x{FFFE}"];
        yield 'a byte that is no UTF-8 beside one that is' => ['text' => "é\xE9\e", 'field' => '\x{E9}\xE9\x1B', 'displayed' => '\x{E9}\xE9\x1B', 'attribute' => 'é\xE9\x1B'];
    }

    /**
     * The snippet under an error is spelled in the mode of its pattern, the
     * caret under the same character.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideSnippets')]
    public function test_a_snippet_is_spelled_where_the_engine_gives_up(string $snippet, ?string $pattern, string $expected): void
    {
        $this->assertSame($expected, $this->whereTheEngineGivesUp(static fn (): string => ReportSpelling::displaySnippet($snippet, $pattern)));
    }

    /**
     * @return iterable<string, array{snippet: string, pattern: string|null, expected: string}>
     */
    public static function provideSnippets(): iterable
    {
        yield 'a pattern read by bytes' => ['snippet' => "Line 1: a\e(\n          ^", 'pattern' => "/a\e(/", 'expected' => "Line 1: a\\x1B(\n             ^"];
        yield 'a pattern read by code points' => ['snippet' => "Line 12: \u{202E}(\n            ^", 'pattern' => "/\u{202E}(/u", 'expected' => "Line 12: \\x{202E}(\n                 ^"];
        yield 'a letter of a pattern read by bytes' => ['snippet' => "Line 1: é(\n          ^", 'pattern' => '/é(/', 'expected' => "Line 1: \\xC3\\xA9(\n                ^"];
        yield 'no pattern' => ['snippet' => "Line 1: \u{202E}\n        ^", 'pattern' => null, 'expected' => "Line 1: \\x{202E}\n        ^"];
        yield 'a label with no caret under it' => ['snippet' => "Line 1: \e\n  b", 'pattern' => null, 'expected' => "Line 1: \\x1B\n  b"];
        yield 'a label over more than a caret' => ['snippet' => "Line 1: \e\n  ^b", 'pattern' => null, 'expected' => "Line 1: \\x1B\n  ^b"];
        yield 'no snippet' => ['snippet' => "Line x: \e\nb", 'pattern' => null, 'expected' => "Line x: \\x1B\nb"];
    }

    /**
     * The document of a failed run, in every format.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_failed_run_writes_its_document_in_every_format_where_the_engine_gives_up(): void
    {
        $formats = new FormatterRegistry();
        $written = $this->whereTheEngineGivesUp(static function () use ($formats): array {
            $written = [];
            foreach ($formats->getNames() as $name) {
                $written[$name] = $formats->formatFailure($name, "No file \"a\e[2J\".", JsonDocument::STAGE_CONFIG, "a\e[2J");
            }

            return $written;
        });

        $this->assertSame(['console', 'json', 'github', 'checkstyle', 'junit', 'sarif', 'gitlab'], array_keys($written));
        unset($written['console']);
        foreach ($written as $name => $document) {
            $this->assertStringContainsString('No file ', $document, $name);
            $this->assertStringNotContainsString("\e", $document, $name);
        }
    }

    /**
     * The error line of a command, as the framework consoles and the binary
     * write it.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_command_says_why_it_failed_where_the_engine_gives_up(): void
    {
        [$plain, $coloured, $document] = $this->whereTheEngineGivesUp(static fn (): array => [
            CommandResult::usage("No option \"\e[2J\né\".", false, new ConsoleContext(false)),
            CommandResult::invalid("No option \"\e[2J\".", JsonDocument::STAGE_CONFIG, false, new ConsoleContext(true)),
            CommandResult::usage("No option \"\e[2J\".", true, new ConsoleContext(false)),
        ]);

        $this->assertSame([2, "Error: No option \"\\x1B[2J\\x0A\\x{E9}\".\n"], [$plain->exitCode, $plain->errors]);
        $this->assertStringContainsString('Error: No option "\x1B[2J".', $coloured->errors);
        $this->assertStringNotContainsString("\e[2J", $coloured->errors);
        $this->assertJson($document->output);
        $this->assertStringContainsString('"No option \"\u001b[2J\"."', $document->output);
    }
}
