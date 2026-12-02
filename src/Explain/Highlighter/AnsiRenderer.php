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
 * Writes the tokens for a terminal: each role in its colour, at the depth
 * of colour the terminal shows, a group's marker, an anchor, an alternation
 * and a keyword in bold, a comment in italics, an error underlined. A
 * literal and white space keep the terminal's colour.
 *
 * @internal Highlighter writes a pattern with it
 */
final class AnsiRenderer
{
    private const RESET = "\033[0m";

    /**
     * @param list<HighlightToken> $tokens
     */
    public function render(string $regex, array $tokens, bool $utf, bool $light, ColorDepth $colors): string
    {
        $out = '';
        /** @var array<string, string|null> $opening the sequence that opens each role, depth and weight */
        $opening = [];
        // A pattern no UTF-8 holds is spelled byte by byte, each token alike.
        $utf8 = mb_check_encoding($regex, 'UTF-8');
        foreach ($tokens as $token) {
            $text = substr($regex, $token->offset, $token->length);
            $shown = TokenText::shown($text, $utf, $utf8);
            $bold = self::isBold($token->role, $text);
            $key = $token->role->value.'/'.($token->depth ?? 0).'/'.($bold ? 1 : 0);
            if (!\array_key_exists($key, $opening)) {
                $opening[$key] = self::opening($token->role, $token->depth, $bold, $light, $colors);
            }

            $out .= null === $opening[$key] ? $shown : $opening[$key].$shown.self::RESET;
        }

        return $out;
    }

    /**
     * The SGR sequence a token of that role opens with, null where it takes
     * no colour.
     */
    private static function opening(HighlightRole $role, ?int $depth, bool $bold, bool $light, ColorDepth $colors): ?string
    {
        $color = Palette::sgr($role, $light, $depth, $colors);
        if (null === $color) {
            return null;
        }

        $codes = [];
        if ($bold) {
            $codes[] = '1';
        }
        if (HighlightRole::Comment === $role) {
            $codes[] = '3';
        }
        if (HighlightRole::Error === $role) {
            $codes[] = '4';
        }
        $codes[] = $color;

        return "\033[".implode(';', $codes).'m';
    }

    private static function isBold(HighlightRole $role, string $text): bool
    {
        return match ($role) {
            HighlightRole::Anchor, HighlightRole::Alternation, HighlightRole::Keyword => true,
            // The marker of a group's kind, "(?:" or "(?<=", not a plain
            // parenthesis.
            HighlightRole::Group => '(' !== $text && ')' !== $text,
            default => false,
        };
    }
}
