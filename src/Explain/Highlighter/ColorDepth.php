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

use PHPRegex\Parser\Text\Ascii;

/**
 * How many colours a terminal shows.
 *
 * @internal the highlighter reads it from the environment
 */
enum ColorDepth
{
    // 24 bits, where COLORTERM says "truecolor" or "24bit".
    case TrueColor;
    // The xterm grid of 256 colours, the default.
    case Ansi256;
    // The 16 colours of a dumb terminal.
    case Ansi16;
    // No colour at all, under NO_COLOR.
    case None;

    /**
     * NO_COLOR set to anything turns colour off; COLORTERM names 24 bits;
     * TERM=dumb has 16 colours; any other terminal 256.
     */
    public static function fromEnvironment(): self
    {
        $noColor = getenv('NO_COLOR');
        if (false !== $noColor && '' !== $noColor) {
            return self::None;
        }

        if (\in_array(Ascii::lower((string) getenv('COLORTERM')), ['truecolor', '24bit'], true)) {
            return self::TrueColor;
        }

        return 'dumb' === getenv('TERM') ? self::Ansi16 : self::Ansi256;
    }
}
