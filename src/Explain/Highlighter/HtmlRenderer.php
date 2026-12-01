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
 * Writes the tokens as HTML: the pattern in <span class="rx">, each token
 * in <span class="rx-ROLE">, a literal and white space as plain escaped
 * text. A group's parentheses say their depth, "rx-depth-1" to 3, and share
 * data-pair with each other, as a class's brackets do; each pair is wrapped
 * in <span class="rx-pair">, which the stylesheet marks on hover. A failing
 * token says why in its title.
 *
 * @internal Highlighter writes a pattern with it
 */
final class HtmlRenderer
{
    /**
     * @param list<HighlightToken> $tokens
     */
    public function render(string $regex, array $tokens, bool $utf): string
    {
        $out = '<span class="rx">';
        $opened = [];
        foreach ($tokens as $token) {
            $closes = false;
            if (null !== $token->pair) {
                if (isset($opened[$token->pair])) {
                    $closes = true;
                } else {
                    $opened[$token->pair] = true;
                    $out .= '<span class="rx-pair">';
                }
            }

            $text = self::escape(TokenText::shown(substr($regex, $token->offset, $token->length), $utf));
            if (HighlightRole::Literal === $token->role || HighlightRole::Whitespace === $token->role) {
                $out .= $text;
            } else {
                $class = 'rx-'.$token->role->value;
                if (HighlightRole::Group === $token->role && null !== $token->depth) {
                    $class .= ' rx-depth-'.(($token->depth - 1) % 3 + 1);
                }

                $attributes = '';
                if (null !== $token->pair) {
                    $attributes .= ' data-pair="'.$token->pair.'"';
                }
                if (null !== $token->message) {
                    $attributes .= ' title="'.self::escape($token->message).'"';
                }

                $out .= '<span class="'.$class.'"'.$attributes.'>'.$text.'</span>';
            }

            if ($closes) {
                $out .= '</span>';
            }
        }

        return $out.'</span>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
