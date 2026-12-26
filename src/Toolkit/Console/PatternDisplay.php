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

namespace PHPRegex\Toolkit\Console;

use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Linter\Formatter\ReportSpelling;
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

        return (new Highlighter($regex->parser()))->plain($pattern);
    }

    /**
     * How a piece of the pattern, or a message that quotes it, is shown: as
     * the pattern is, a control or a hidden character spelled in the
     * pattern's mode.
     *
     * @return \Closure(string): string
     */
    public static function spelling(Regex $regex, string $pattern): \Closure
    {
        $highlighter = new Highlighter($regex->parser());
        $utf = $highlighter->isUtf($pattern);

        return static fn (string $text): string => $highlighter->spell($text, $utf);
    }

    /**
     * A message a command prints when it fails on patterns, which may quote
     * one of them: spelled as the patterns are shown, by code points when
     * one of them is read so, but on one line: a line feed the pattern
     * holds is spelled too.
     */
    public static function message(Regex $regex, string $message, string ...$patterns): string
    {
        $highlighter = new Highlighter($regex->parser());
        $utf = false;
        foreach ($patterns as $pattern) {
            $utf = $utf || $highlighter->isUtf($pattern);
        }

        return ReportSpelling::displayField($highlighter->spell($message, $utf));
    }
}
