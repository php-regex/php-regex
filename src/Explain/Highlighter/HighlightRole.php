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

/**
 * What a piece of a pattern is to the eye. Only the structure is coloured:
 * a literal and white space keep the colour of the text around them. The
 * value is the suffix of the HTML class, "rx-" and the value.
 *
 * @internal Regex::highlight() writes the roles, as ANSI colours or HTML classes
 */
enum HighlightRole: string
{
    // The delimiters around the pattern, "/" and "/" or "{" and "}".
    case Delimiter = 'delimiter';
    // A modifier after the pattern, and a letter of inline flags, "(?i-m)".
    case Flag = 'flag';
    case Literal = 'literal';
    // A character written as an escape or a code, "\.", "\x41", "\cA".
    case Escape = 'escape';
    // "\Q" and "\E"; the text between them is literal.
    case Quote = 'quote';
    // A type or property, ".", "\d", "\pL", "[:alpha:]".
    case CharType = 'class';
    // The brackets of a class, its negation, a range's dash and the
    // operators of an extended class.
    case Bracket = 'bracket';
    // The parentheses of a group and the marker of its kind, "(?:", "(?<=".
    case Group = 'group';
    // A group's name or number: defined, referred to, called, or the
    // argument of a verb.
    case Name = 'name';
    // The marker of a backreference or a call, "\k<", "(?&", "(?R)".
    case Reference = 'reference';
    case Quantifier = 'quantifier';
    // A zero-width assertion, "^", "\b", "\K".
    case Anchor = 'anchor';
    case Alternation = 'alternation';
    // A word of PCRE, "(*SKIP)", "DEFINE", the "C" of a callout.
    case Keyword = 'keyword';
    // A number that names no group, "LIMIT_MATCH=10", "(?C7)".
    case Number = 'number';
    // "(?#...)", and "#..." to the end of the line under x.
    case Comment = 'comment';
    // White space x makes insignificant.
    case Whitespace = 'whitespace';
    // Where an invalid pattern fails.
    case Error = 'error';
}
