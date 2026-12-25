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

namespace PHPRegex\Linter\Formatter;

use PHPRegex\Explain\Highlighter\TokenText;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\Syntax\Delimiters;
use PHPRegex\Parser\Syntax\PatternParser;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * How a report spells the text it quotes.
 *
 * The machine formats (JSON, Checkstyle, JUnit, SARIF, GitLab) carry the
 * text as it was found: only the bytes that are no part of a UTF-8 character
 * are written "\xHH", so that the report stays valid UTF-8. The formats a
 * person reads (console, GitHub annotations) carry the display form, where a
 * character that moves or hides text is escaped in the pattern's own mode.
 *
 * @internal
 */
final class ReportSpelling
{
    /**
     * What lays a text out, kept as it is: a tab, a line feed, a carriage
     * return before one. A lone carriage return drives the terminal.
     */
    private const TEXT_BREAKS = ["\t" => "\t", "\n" => "\n", "\r\n" => "\r\n", "\r" => '\\x0D'];

    /**
     * The same bytes in a field of one line.
     */
    private const FIELD_BREAKS = ["\t" => '\\x09', "\n" => '\\x0A', "\r" => '\\x0D'];

    /**
     * The characters XML 1.0 cannot hold, even as a character reference:
     * the C0 controls other than tab, line feed and carriage return, and
     * the noncharacters U+FFFE and U+FFFF.
     */
    private const XML_FORBIDDEN = [
        "\x00" => '\\x00', "\x01" => '\\x01', "\x02" => '\\x02', "\x03" => '\\x03', "\x04" => '\\x04', "\x05" => '\\x05',
        "\x06" => '\\x06', "\x07" => '\\x07', "\x08" => '\\x08', "\x0B" => '\\x0B', "\x0C" => '\\x0C', "\x0E" => '\\x0E',
        "\x0F" => '\\x0F', "\x10" => '\\x10', "\x11" => '\\x11', "\x12" => '\\x12', "\x13" => '\\x13', "\x14" => '\\x14',
        "\x15" => '\\x15', "\x16" => '\\x16', "\x17" => '\\x17', "\x18" => '\\x18', "\x19" => '\\x19', "\x1A" => '\\x1A',
        "\x1B" => '\\x1B', "\x1C" => '\\x1C', "\x1D" => '\\x1D', "\x1E" => '\\x1E', "\x1F" => '\\x1F',
        "\u{FFFE}" => '\\x{FFFE}', "\u{FFFF}" => '\\x{FFFF}',
    ];

    /**
     * The text as found, every byte that is no part of a UTF-8 character
     * written "\xHH".
     */
    public static function source(string $text): string
    {
        return JsonDocument::spellInvalidBytes($text);
    }

    /**
     * The source text as an XML attribute value: tab, line feed and
     * carriage return as character references, which attribute value
     * normalization keeps, and the characters XML cannot hold in hex.
     */
    public static function xmlAttribute(string $text): string
    {
        return strtr(self::xmlEscape($text), ["\t" => '&#9;', "\n" => '&#10;', "\r" => '&#13;']);
    }

    /**
     * The source text as XML character data: a carriage return as a
     * character reference, which line-end normalization keeps, and the
     * characters XML cannot hold in hex.
     */
    public static function xmlText(string $text): string
    {
        return str_replace("\r", '&#13;', self::xmlEscape($text));
    }

    /**
     * A caret snippet ("Line N: excerpt", then the caret under the
     * character at fault) in display form: the excerpt spelled in the mode
     * of the pattern it was cut from, the caret moved under the same
     * character.
     */
    public static function displaySnippet(string $snippet, ?string $pattern): string
    {
        $parts = DisplayEscaper::snippetParts($snippet);
        if (null === $parts) {
            return implode("\n", array_map(static fn (string $line): string => self::displayFragment($line, $pattern), explode("\n", $snippet)));
        }

        [$label, $excerpt, $indent] = $parts;
        $caretOffset = max(0, $indent - \strlen($label));
        $before = substr($excerpt, 0, $caretOffset);
        // The caret comes placed in bytes; it is shown in characters.
        $column = mb_strlen(self::displayFragment($before, $pattern), 'UTF-8') + max(0, $caretOffset - \strlen($excerpt));

        return $label.self::displayFragment($excerpt, $pattern)."\n".str_repeat(' ', \strlen($label) + $column).'^';
    }

    /**
     * One line of a pattern in display form, spelled in the mode of the
     * whole pattern: under u or a leading (*UTF), a hidden character is
     * "\x{HEX}", otherwise each of its bytes is "\xHH". The line is spelled
     * one character at a time, never read as a pattern: a "(?x)" in it
     * drops no comment and reflows nothing.
     */
    public static function displayFragment(string $fragment, ?string $pattern): string
    {
        return TokenText::line($fragment, self::isUtf($pattern));
    }

    /**
     * A pattern under x with the tabs that lay it out shown as spaces, up to
     * the next stop of four columns counted in its characters, so that it
     * reads as indented in its file. A tab x does not skip is a character,
     * and stays: in a class, in a \Q...\E run, and in a pattern that turns
     * x off inline, or that is not under x.
     */
    public static function expandLayoutTabs(string $pattern): string
    {
        if (!str_contains($pattern, "\t")) {
            return $pattern;
        }

        try {
            [$body, $modifiers, $delimiter] = PatternParser::extractPatternAndFlags($pattern);
        } catch (ParserException) {
            return $pattern;
        }

        if (!str_contains($modifiers, 'x') || 1 === LibraryPcre::match('/\(\?(?:\^|[a-zA-Z]*-[a-zA-Z]*x)/', $body)) {
            return $pattern;
        }

        $bodyStart = \strlen($pattern) - \strlen($modifiers) - \strlen(Delimiters::closing($delimiter)) - \strlen($body);
        $layout = self::layoutTabOffsets($body, $bodyStart);

        $expanded = '';
        $column = 0;
        $length = \strlen($pattern);
        for ($offset = 0; $offset < $length; $offset++) {
            $byte = $pattern[$offset];
            if ("\n" === $byte) {
                $column = 0;
            } elseif (isset($layout[$offset])) {
                $width = 4 - $column % 4;
                $expanded .= str_repeat(' ', $width);
                $column += $width;

                continue;
            } elseif (0x80 !== (\ord($byte) & 0xC0)) {
                // A UTF-8 continuation byte adds no column.
                $column++;
            }
            $expanded .= $byte;
        }

        return $expanded;
    }

    /**
     * Text a person reads, such as a message or a hint, in display form: a
     * character that moves or hides text (a C1 control, a format character
     * such as a bidirectional control or a zero-width space, the line and
     * paragraph separators) is its code point "\x{HEX}", and a byte that is
     * no part of a UTF-8 character is "\xHH". A C0 control (NUL included)
     * and DEL are "\xHH", except tab, line feed and a carriage return before
     * a line feed, which lay the text out. Any other ASCII, a backslash
     * included, is kept as written.
     */
    public static function displayText(string $text): string
    {
        return DisplayEscaper::escapeMessage($text, self::TEXT_BREAKS);
    }

    /**
     * A field of one line, such as a file name or a location, in display
     * form: as displayText(), with tab, line feed and carriage return
     * spelled "\xHH" too, so that the field cannot lay out a line of its
     * own.
     */
    public static function displayField(string $text): string
    {
        return DisplayEscaper::escapeMessage($text, self::FIELD_BREAKS);
    }

    /**
     * The offsets of the tabs x skips in a body: outside a class and a
     * \Q...\E run, a comment included.
     *
     * @return array<int, true>
     */
    private static function layoutTabOffsets(string $body, int $shift): array
    {
        $offsets = [];
        $inClass = false;
        $inComment = false;
        $inQuote = false;
        $length = \strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $byte = $body[$i];

            if ($inQuote) {
                if ('\\' === $byte && 'E' === ($body[$i + 1] ?? '')) {
                    $inQuote = false;
                    $i++;
                }

                continue;
            }

            if ($inComment) {
                $inComment = "\n" !== $byte;
                if ("\t" === $byte) {
                    $offsets[$i + $shift] = true;
                }

                continue;
            }

            if ('\\' === $byte) {
                $inQuote = 'Q' === ($body[$i + 1] ?? '');
                $i++;

                continue;
            }

            if ($inClass) {
                if ('[' === $byte && ':' === ($body[$i + 1] ?? '') && false !== $close = strpos($body, ':]', $i + 2)) {
                    $i = $close + 1;
                } elseif (']' === $byte) {
                    $inClass = false;
                }

                continue;
            }

            if ("\t" === $byte) {
                $offsets[$i + $shift] = true;
            } elseif ('#' === $byte) {
                $inComment = true;
            } elseif ('[' === $byte) {
                $inClass = true;
                // A "]" right after the bracket, or after "^", is a member.
                $i += '^' === ($body[$i + 1] ?? '') ? 1 : 0;
                $i += ']' === ($body[$i + 1] ?? '') ? 1 : 0;
            }
        }

        return $offsets;
    }

    private static function xmlEscape(string $text): string
    {
        return htmlspecialchars(strtr(self::source($text), self::XML_FORBIDDEN), \ENT_XML1 | \ENT_QUOTES);
    }

    /**
     * Whether PCRE reads the pattern as UTF: u among its modifiers, or a
     * leading (*UTF). Text that is no delimited pattern is read as code
     * points, as DisplayEscaper reads it.
     */
    private static function isUtf(?string $pattern): bool
    {
        if (null === $pattern) {
            return true;
        }

        try {
            [$body, $modifiers] = PatternParser::extractPatternAndFlags($pattern);
        } catch (InternalFailureException) {
            // A regex of the library gave up reading the modifiers.
            return DisplayEscaper::readsCodePoints($pattern);
        } catch (ParserException) {
            return true;
        }

        return str_contains($modifiers, 'u') || StartOptions::turnUtfOn($body);
    }
}
