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

namespace PHPRegex\Toolkit\Report;

use PHPRegex\Linter\Formatter\TagMarkup;
use PHPRegex\Parser\Printer\DisplayEscaper;

/**
 * The parts of a line the sectioned reports write alike; the lines every
 * front end writes alike are Linter\Console\ConsoleWriter's.
 *
 * @internal
 */
final class ReportMarkup
{
    /**
     * A "label : value" line of a report's header, the labels padded to
     * the longest.
     */
    public static function metaLine(string $label, string $value, int $maxLabelLength): string
    {
        return \sprintf(
            '<fg=white;options=bold>%s</> : <fg=yellow>%s</>',
            self::text(str_pad($label, $maxLabelLength)),
            self::text($value),
        );
    }

    /**
     * A pattern with layout controls and console tags escaped; an empty one as a pair
     * of quotes.
     */
    public static function pattern(string $pattern): string
    {
        if ('' === $pattern) {
            return '<fg=cyan>""</>';
        }

        return '<fg=cyan>'.self::escape(DisplayEscaper::escape($pattern)).'</>';
    }

    /**
     * Plain report text, with layout controls and console markup escaped.
     */
    public static function text(string $text): string
    {
        return self::escape(DisplayEscaper::escapeText($text));
    }

    /**
     * Text with its console markup escaped, printed as written by every
     * release of symfony/console: OutputFormatter::escape() leaves a "<" or
     * a ">" after a backslash as it is before 6.4.44, 7.4.17 and 8.1.5,
     * where the console then drops the backslash.
     */
    public static function escape(string $text): string
    {
        return (new TagMarkup())->escape($text);
    }

    /**
     * A subject as a string literal would spell it, a console tag in it
     * escaped; "-" when there is none.
     */
    public static function example(?string $example): string
    {
        if (null === $example) {
            return '-';
        }

        if ('' === $example) {
            return DisplayEscaper::quote($example);
        }

        return '<fg=cyan>'.self::escape(DisplayEscaper::quote($example)).'</>';
    }
}
