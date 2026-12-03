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

use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Highlights a delimited pattern as it is written, for a terminal or as
 * HTML: the text without its markup is the pattern, delimiters and
 * modifiers included, and an invalid pattern is shown with its failing
 * token marked. Regex::highlight() is the public way in.
 *
 * @internal the facade, the lint and the commands write patterns with it
 */
final class Highlighter
{
    // The letters PHP reads as modifiers, and the white space it skips
    // among them.
    private const MODIFIERS = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ \n\r";

    public function __construct(private readonly RegexParser $parser) {}

    /**
     * @param bool|null       $light  the light theme, the dark one, or null to read the background
     *                                COLORFGBG names, dark where it names none
     * @param ColorDepth|null $colors the colours the terminal shows, or null to read them from
     *                                NO_COLOR, COLORTERM and TERM
     */
    public function console(string $regex, ?bool $light = null, ?ColorDepth $colors = null): string
    {
        $colors ??= ColorDepth::fromEnvironment();
        if (ColorDepth::None === $colors) {
            return $this->plain($regex);
        }

        return (new AnsiRenderer())->render($regex, $this->tokens($regex), $this->isUtf($regex), $light ?? self::lightBackground(), $colors);
    }

    /**
     * The pattern with no colour: nothing is classified, a control byte or
     * a hidden character is spelled as its escape, as a coloured one is.
     */
    public function plain(string $regex): string
    {
        return TokenText::shown($regex, $this->isUtf($regex));
    }

    /**
     * A piece of a pattern, or a message that quotes it, as the pattern is
     * shown: a control or a hidden character spelled in its mode, by code
     * points under UTF ({@see isUtf()}), by bytes otherwise.
     */
    public function spell(string $text, bool $utf): string
    {
        return TokenText::shown($text, $utf);
    }

    public function html(string $regex): string
    {
        return (new HtmlRenderer())->render($regex, $this->tokens($regex), $this->isUtf($regex));
    }

    /**
     * Whether PCRE reads the pattern by code points: under "u", or a
     * leading "(*UTF)". A text with no delimiters is read by code points
     * when it is UTF-8.
     */
    public function isUtf(string $regex): bool
    {
        try {
            $delimited = DelimitedPattern::fromDelimited($regex, $this->parser->target());
        } catch (InternalFailureException) {
            // A regex of the library gave up reading the modifiers: they
            // are the letters that end the pattern, read without one.
            $modifiers = strspn(strrev($regex), self::MODIFIERS);

            return str_contains(substr($regex, \strlen($regex) - $modifiers), 'u') || StartOptions::turnUtfOn(substr($regex, strspn($regex, " \t\n\r\v\f") + 1));
        } catch (ExceptionInterface) {
            return mb_check_encoding($regex, 'UTF-8');
        }

        return str_contains($delimited->flags, 'u') || StartOptions::turnUtfOn($delimited->pattern);
    }

    public static function stylesheet(): string
    {
        return Palette::css();
    }

    /**
     * @return list<HighlightToken>
     */
    private function tokens(string $regex): array
    {
        try {
            return (new SourceTokenizer($this->parser))->tokenize($regex);
        } catch (InternalFailureException) {
            // A regex of the library gave up under PCRE limits PHP would
            // not raise: no answer, so the pattern is shown as plain text,
            // never as an invalid one.
            return '' === $regex ? [] : [new HighlightToken(HighlightRole::Literal, 0, \strlen($regex))];
        }
    }

    /**
     * COLORFGBG ends on the background's colour: 7 or 15 is a light one.
     */
    private static function lightBackground(): bool
    {
        $colors = getenv('COLORFGBG');
        if (false === $colors || '' === $colors) {
            return false;
        }

        $fields = explode(';', $colors);

        return \in_array(end($fields), ['7', '15'], true);
    }
}
