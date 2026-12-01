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

namespace PHPRegex\Toolkit;

/**
 * The colours Regex::highlight() writes for a terminal: for a dark or a
 * light background, or, automatically, for the one COLORFGBG names, dark
 * where it names none. HTML takes its theme from the stylesheet.
 */
enum HighlightTheme: string
{
    case Auto = 'auto';
    case Dark = 'dark';
    case Light = 'light';
}
