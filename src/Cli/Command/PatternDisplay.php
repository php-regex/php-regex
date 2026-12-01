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

namespace PHPRegex\Cli\Command;

use PHPRegex\Explain\Highlighter\ColorDepth;
use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Toolkit\HighlightFormat;
use PHPRegex\Toolkit\HighlightTheme;
use PHPRegex\Toolkit\Regex;

/**
 * A pattern as it is written, delimiters and modifiers included, for the
 * commands that show it: coloured where the output takes colours, plain
 * otherwise, a control or a hidden character spelled as its escape either
 * way. An invalid pattern is shown too, its failing token marked.
 *
 * @internal
 */
final class PatternDisplay
{
    public static function of(Regex $regex, string $pattern, bool $ansi, HighlightTheme $theme = HighlightTheme::Auto): string
    {
        if ($ansi) {
            return $regex->highlight($pattern, HighlightFormat::Console, $theme);
        }

        return (new Highlighter($regex->parser()))->console($pattern, false, ColorDepth::None);
    }
}
