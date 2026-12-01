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
 * white space; a carriage return is spelled, as it would move the cursor
 * back over the text.
 *
 * @internal the renderers write it
 */
final class TokenText
{
    private const KEPT = "\t\n";

    // Printable ASCII, a tab and a newline: nothing in them to spell.
    private const PLAIN = "\t\n".self::PRINTABLE;

    private const PRINTABLE = " !\"#$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~";

    public static function shown(string $text, bool $utf): string
    {
        if (strspn($text, self::PLAIN) === \strlen($text)) {
            return $text;
        }

        $shown = '';
        $length = \strlen($text);
        $offset = 0;

        try {
            while ($offset < $length) {
                $run = strcspn($text, self::KEPT, $offset);
                $shown .= DisplayEscaper::escapeFragment(substr($text, $offset, $run), $utf);
                $offset += $run;
                $kept = strspn($text, self::KEPT, $offset);
                $shown .= substr($text, $offset, $kept);
                $offset += $kept;
            }
        } catch (InternalFailureException) {
            // The library's spelling gave up under PCRE limits PHP would
            // not raise: the bytes are spelled without it.
            return self::bytes($text, self::KEPT);
        }

        return $shown;
    }

    /**
     * Each byte outside printable ASCII and $kept as "\xHH", read without
     * a regex: the spelling left where the library's regexes give up. PCRE
     * reads each escape as the byte it spells.
     */
    public static function bytes(string $text, string $kept = ''): string
    {
        $shown = '';
        for ($i = 0, $length = \strlen($text); $i < $length; $i++) {
            $shown .= str_contains(self::PRINTABLE.$kept, $text[$i]) ? $text[$i] : \sprintf('\\x%02X', \ord($text[$i]));
        }

        return $shown;
    }
}
