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

namespace PHPRegex\Tests\Unit\Parser\Printer;

use PHPRegex\Parser\Exception\Snippet;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Tests\Support\EngineThatGivesUp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An error quotes the text at fault, and is written where a regex of the
 * library gives up too: each control is spelled as everywhere, and a
 * character past ASCII, which the engine alone says hidden or not, by its
 * code point where the text is read so, by its bytes otherwise.
 */
final class DisplayEscaperWithoutEngineTest extends TestCase
{
    use EngineThatGivesUp;

    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideTexts')]
    public function test_a_text_is_spelled_where_the_engine_gives_up(string $text, string $token, string $escapedText): void
    {
        $spelled = $this->whereTheEngineGivesUp(static fn (): array => [
            DisplayEscaper::escapeToken($text),
            DisplayEscaper::escapeText($text),
            Snippet::escapeForTerminal($text),
        ]);

        $this->assertSame([$token, $escapedText, $escapedText], $spelled);
    }

    /**
     * @return iterable<string, array{text: string, token: string, escapedText: string}>
     */
    public static function provideTexts(): iterable
    {
        yield 'ASCII' => ['text' => 'App\Rule', 'token' => 'App\Rule', 'escapedText' => 'App\\\\Rule'];
        yield 'nothing' => ['text' => '', 'token' => '', 'escapedText' => ''];
        yield 'controls' => ['text' => "a\e[2J\t\r\n\0\x7F", 'token' => 'a\x1B[2J\t\r\n\x00\x7F', 'escapedText' => 'a\x1B[2J\t\r\n\x00\x7F'];
        yield 'a hidden character' => ['text' => "a\u{202E}\e", 'token' => 'a\x{202E}\x1B', 'escapedText' => 'a\x{202E}\x1B'];
        yield 'a letter past ASCII, and one past the first plane' => ['text' => "é\u{1F600}", 'token' => '\x{E9}\x{1F600}', 'escapedText' => '\x{E9}\x{1F600}'];
        yield 'bytes that are no UTF-8' => ['text' => "\xE9\eé", 'token' => '\xE9\x1B\xC3\xA9', 'escapedText' => '\xE9\x1B\xC3\xA9'];
    }

    /**
     * A pattern is spelled in its own mode, and reads back as the same one.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('providePatterns')]
    public function test_a_pattern_is_spelled_in_its_mode_where_the_engine_gives_up(string $pattern, string $expected, string $subject): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $subject), preg_match($expected, $subject)], 'Oracle: both match the subject.');

        $this->assertSame($expected, $this->whereTheEngineGivesUp(static fn (): string => DisplayEscaper::escape($pattern)));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string}>
     */
    public static function providePatterns(): iterable
    {
        yield 'read by bytes' => ['pattern' => "/^é\u{202E}\e$/", 'expected' => '/^\xC3\xA9\xE2\x80\xAE\x1B$/', 'subject' => "é\u{202E}\e"];
        yield 'read by code points' => ['pattern' => "/^é\u{202E}\e$/u", 'expected' => '/^\x{E9}\x{202E}\x1B$/u', 'subject' => "é\u{202E}\e"];
        yield 'read by code points from its start' => ['pattern' => "/(*UTF)^é\e$/", 'expected' => '/(*UTF)^\x{E9}\x1B$/', 'subject' => "é\e"];
        yield 'no UTF-8' => ['pattern' => "/^\xE9\e$/", 'expected' => '/^\xE9\x1B$/', 'subject' => "\xE9\e"];
        yield 'over lines, under x' => ['pattern' => "/^ a # é\n \e$/x", 'expected' => '/^ a \x1B$/x', 'subject' => "a\e"];
        yield 'a next-line control, by bytes under x' => ['pattern' => "/^\xC2\x85$/x", 'expected' => '/^\xC2 $/x', 'subject' => "\xC2"];
    }

    #[Test]
    #[RunInSeparateProcess]
    public function test_a_piece_of_a_pattern_is_spelled_in_its_mode_where_the_engine_gives_up(): void
    {
        $this->assertSame(1, preg_match('/^\x{E9}\x1B$/u', "é\e"));
        $this->assertSame(1, preg_match('/^\xC3\xA9\x1B$/', "é\e"));

        $this->assertSame(['\x{E9}\x1B', '\xC3\xA9\x1B'], $this->whereTheEngineGivesUp(static fn (): array => [
            DisplayEscaper::escapeFragment("é\e", true),
            DisplayEscaper::escapeFragment("é\e", false),
        ]));
    }

    /**
     * What is spelled without the engine is not kept for the texts after.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_the_characters_are_read_from_the_engine_once_it_runs(): void
    {
        $this->assertSame('\x{E9}\x{202E}', $this->whereTheEngineGivesUp(static fn (): string => DisplayEscaper::escapeToken("é\u{202E}")));

        $this->assertSame([0, 1], [preg_match('/[\p{Cf}\p{Zl}\p{Zp}]/u', 'é'), preg_match('/[\p{Cf}\p{Zl}\p{Zp}]/u', "\u{202E}")]);
        $this->assertSame('é\x{202E}', DisplayEscaper::escapeToken("é\u{202E}"));
        $this->assertSame('/é\xE2\x80\xAE/', DisplayEscaper::escape("/é\u{202E}/"));
    }

    /**
     * The caret of a snippet stays under its character, one line and its
     * excerpt spelled, and a long line is still cut between two characters.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_snippet_is_spelled_where_the_engine_gives_up(): void
    {
        [$snippet, $long] = $this->whereTheEngineGivesUp(static fn (): array => [
            Snippet::escapeForTerminal(Snippet::render("a\eé(", 4)),
            Snippet::render(str_repeat('é', 60).'(', 120),
        ]);

        $this->assertSame("Line 1: a\\x1B\\x{E9}(\n        ".str_repeat(' ', 11).'^', $snippet);
        $this->assertSame('Line 1: ...'.str_repeat('é', 20)."(\n        ".str_repeat(' ', 23).'^', $long);
    }
}
