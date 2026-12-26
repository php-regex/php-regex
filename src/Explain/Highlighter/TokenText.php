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

namespace PHPRegex\Explain\Highlighter;

use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\Printer\DisplayEscaper;

/**
 * The text of a token as a terminal or a page shows it: as written, but a
 * control byte, a hidden character or a byte no UTF-8 holds is spelled as
 * its escape, so that nothing in a pattern moves the cursor or hides: a
 * code point "\x{HEX}" in a UTF pattern, each byte "\xHH" otherwise, as
 * PCRE reads it. A tab and a newline stay as they are, which x reads as
 * white space, but in the text a message quotes on one line; a carriage
 * return is spelled, as it would move the cursor back over the text.
 *
 * The text is spelled one character at a time, never read as a pattern:
 * what looks like a setting, a comment or a quote in it changes nothing,
 * so that a piece is spelled alone as it is in the whole. A backslash
 * before a character spelled gives way to its escape, which stays one.
 *
 * @internal the renderers write it, and the lint quotes pieces of a pattern with it
 */
final class TokenText
{
    private const KEPT = "\t\n";

    // Printable ASCII, a tab and a newline: nothing in them to spell.
    private const PLAIN = "\t\n".self::PRINTABLE;

    // What is written as it is, byte after byte, beside what a text keeps:
    // printable ASCII but the backslash, which may stand before a
    // character spelled.
    private const AS_WRITTEN = " !\"#$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[]^_`abcdefghijklmnopqrstuvwxyz{|}~";

    private const PRINTABLE = " !\"#$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~";

    /**
     * @var array<string, int>|null the hidden characters, in UTF-8, read once
     */
    private static ?array $hidden = null;

    /**
     * @param bool      $utf  whether PCRE reads the pattern by code points
     * @param bool|null $utf8 whether the pattern the text is cut from is UTF-8, or null to
     *                        read the text alone: in a pattern no UTF-8 holds, each byte
     *                        past ASCII is spelled
     */
    public static function shown(string $text, bool $utf, ?bool $utf8 = null): string
    {
        if (strspn($text, self::PLAIN) === \strlen($text)) {
            return $text;
        }

        return self::spell($text, $utf, $utf8 ?? mb_check_encoding($text, 'UTF-8'), self::KEPT);
    }

    /**
     * The text on one line, as a message quotes a piece of a pattern: as
     * shown(), a tab and a line feed spelled "\t" and "\n" too.
     *
     * @param bool      $utf  whether PCRE reads the pattern by code points
     * @param bool|null $utf8 whether the piece the text is cut from is UTF-8, or null to
     *                        read the text alone: in a piece no UTF-8 holds, each byte
     *                        past ASCII is spelled
     */
    public static function line(string $text, bool $utf, ?bool $utf8 = null): string
    {
        if (strspn($text, self::PRINTABLE) === \strlen($text)) {
            return $text;
        }

        return self::spell($text, $utf, $utf8 ?? mb_check_encoding($text, 'UTF-8'), '');
    }

    /**
     * Each byte outside printable ASCII and $kept as "\xHH", read without
     * a regex: the spelling left where the library's regexes give up. PCRE
     * reads each escape as the byte it spells. Under $utf, where PCRE
     * reads code points, a character of a text that is UTF-8 is its code
     * point "\x{HEX}" instead.
     */
    private static function bytes(string $text, string $kept = '', bool $utf = false): string
    {
        $utf = $utf && mb_check_encoding($text, 'UTF-8');
        $shown = '';
        for ($i = 0, $length = \strlen($text); $i < $length; $i++) {
            $byte = \ord($text[$i]);
            if ($utf && $byte >= 0xC0) {
                // A lead byte: the character it opens is whole.
                $character = substr($text, $i, self::width($byte));
                $shown .= \sprintf('\\x{%X}', mb_ord($character, 'UTF-8'));
                $i += \strlen($character) - 1;
            } else {
                $shown .= str_contains(self::PRINTABLE.$kept, $text[$i]) ? $text[$i] : \sprintf('\\x%02X', $byte);
            }
        }

        return $shown;
    }

    /**
     * @param string $kept the controls written as they are, a tab and a line feed or none
     */
    private static function spell(string $text, bool $utf, bool $utf8, string $kept): string
    {
        try {
            $hidden = self::$hidden ??= array_flip(DisplayEscaper::hiddenCharacters());
        } catch (InternalFailureException) {
            // The library's regex that finds them gave up under PCRE limits
            // PHP would not raise: the text is spelled without it.
            return self::bytes($text, $kept, $utf && $utf8);
        }

        $asWritten = $kept.self::AS_WRITTEN;
        $length = \strlen($text);
        $shown = '';
        $offset = 0;
        while ($offset < $length) {
            $run = strspn($text, $asWritten, $offset);
            $shown .= substr($text, $offset, $run);
            $offset += $run;
            if ($offset >= $length) {
                break;
            }

            $escaping = '\\' === $text[$offset] && $offset + 1 < $length;
            $at = $escaping ? $offset + 1 : $offset;
            [$character, $spelling] = self::characterAt($text, $at, $utf, $utf8, $hidden, $kept);
            $shown .= $spelling ?? ($escaping ? '\\' : '').$character;
            $offset = $at + \strlen($character);
        }

        return $shown;
    }

    /**
     * The character at $offset, and its escape, or null where it is
     * written as it is.
     *
     * @param array<string, int> $hidden
     *
     * @return array{string, ?string}
     */
    private static function characterAt(string $text, int $offset, bool $utf, bool $utf8, array $hidden, string $kept): array
    {
        $byte = \ord($text[$offset]);
        if ($byte < 0x80) {
            return [$text[$offset], match (true) {
                str_contains(self::PRINTABLE.$kept, $text[$offset]) => null,
                0x09 === $byte => '\\t',
                0x0A === $byte => '\\n',
                0x0D === $byte => '\\r',
                default => \sprintf('\\x%02X', $byte),
            }];
        }

        $character = $utf8 && $byte >= 0xC0 ? substr($text, $offset, self::width($byte)) : $text[$offset];
        if (1 === \strlen($character) || !mb_check_encoding($character, 'UTF-8')) {
            // A byte no UTF-8 holds, or a character cut short.
            return [$text[$offset], \sprintf('\\x%02X', $byte)];
        }

        if (!isset($hidden[$character])) {
            return [$character, null];
        }

        return [$character, $utf ? \sprintf('\\x{%X}', mb_ord($character, 'UTF-8')) : self::bytes($character)];
    }

    /**
     * How many bytes the character its lead byte opens holds.
     */
    private static function width(int $lead): int
    {
        return match (true) {
            $lead >= 0xF0 => 4,
            $lead >= 0xE0 => 3,
            default => 2,
        };
    }
}
