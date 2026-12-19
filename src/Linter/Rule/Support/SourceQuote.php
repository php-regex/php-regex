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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Explain\Highlighter\TokenText;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Printer\PatternPrinter;

/**
 * A piece of the pattern as it is written, kept short enough to read in a
 * message: the reader tells two findings of one rule apart by it.
 *
 * @internal
 */
final class SourceQuote
{
    private const COLUMNS = 30;

    /**
     * What the walk keeps of a node, in bytes of the body, for each column
     * shown: a node of thousands of bytes is read no further than its cut,
     * and a deep node no further than its first columns. A character takes
     * four bytes at most and one column at least, an escape the same
     * columns as its bytes: twice as much keeps a token that crosses the
     * cut whole.
     */
    private const BYTES_PER_COLUMN = 8;

    /**
     * How far apart() reads two nodes for where they part, in columns.
     */
    private const APART_COLUMNS = 240;

    /**
     * How much of what two nodes share apart() keeps before where they
     * part, in columns at least.
     */
    private const BEFORE_THE_PART = 8;

    private function __construct() {}

    /**
     * The node as the pattern writes it, on one line and thirty columns at
     * most. The piece of the body is spelled in the pattern's mode, a
     * hidden character "\x{HEX}" under u and each byte past ASCII "\xHH"
     * otherwise; the printed form when the body does not hold the node.
     * The layout x skips and the comments are left out, as they would fill
     * the columns before the first atom of a node laid out over lines. The
     * piece is spelled one character at a time, never read again as a
     * pattern: a "(?x)" in quoted text drops nothing after it.
     */
    public static function of(NodeInterface $node, LintContext $context): string
    {
        return self::cut(self::shown($node, $context, self::COLUMNS), self::COLUMNS);
    }

    /**
     * Two nodes as of() quotes them, but each from a little before where
     * they part, after "…", where both quotes would read alike: two
     * branches with a long common start read apart. Read up to
     * APART_COLUMNS columns, past which they stay as of() quotes them.
     *
     * @return array{string, string}
     */
    public static function apart(NodeInterface $one, NodeInterface $other, LintContext $context): array
    {
        $quotes = [self::of($one, $context), self::of($other, $context)];
        if ($quotes[0] !== $quotes[1]) {
            return $quotes;
        }

        $tokens = [self::tokens(self::shown($one, $context, self::APART_COLUMNS)), self::tokens(self::shown($other, $context, self::APART_COLUMNS))];
        $common = 0;
        while (isset($tokens[0][$common], $tokens[1][$common]) && $tokens[0][$common] === $tokens[1][$common]) {
            $common++;
        }

        if (!isset($tokens[0][$common]) && !isset($tokens[1][$common])) {
            return $quotes;
        }

        $from = $common;
        for ($columns = 0; $from > 0 && $columns < self::BEFORE_THE_PART; $columns += mb_strlen($tokens[0][$from], 'UTF-8')) {
            $from--;
        }

        // The context kept never pushes the place out of the quote: a wide
        // escape before it is left out whole, never cut.
        $part = max(mb_strlen($tokens[0][$common] ?? '', 'UTF-8'), mb_strlen($tokens[1][$common] ?? '', 'UTF-8'));
        while ($from < $common && $columns + $part > self::COLUMNS - 1) {
            $columns -= mb_strlen($tokens[0][$from], 'UTF-8');
            $from++;
        }

        return [
            '…'.self::cut(implode('', \array_slice($tokens[0], $from)), self::COLUMNS - 1),
            '…'.self::cut(implode('', \array_slice($tokens[1], $from)), self::COLUMNS - 1),
        ];
    }

    /**
     * A named group as of() quotes it, but its opening whole, the name
     * included, however long: two long names with a common start read
     * apart. The body is cut as of() cuts it, past the opening at least.
     */
    public static function named(GroupNode $group, LintContext $context): string
    {
        $start = $group->getStartPosition();
        $utf = $context->pattern->unicodeMode;
        $opening = TokenText::line(
            self::withoutWhitespace(substr($context->pattern->source, $start, $group->child->getStartPosition() - $start), $utf),
            $utf,
        );
        $columns = max(self::COLUMNS, mb_strlen($opening, 'UTF-8'));
        $shown = self::shown($group, $context, $columns);

        // The printed form, where the body does not hold the group, is cut
        // as of() cuts it.
        return self::cut($shown, str_starts_with($shown, $opening) ? $columns : self::COLUMNS);
    }

    /**
     * The node as written, without the layout, on one line: as much of it
     * as $columns show, and more when there is more. Its bytes past ASCII
     * are spelled one by one when any byte of the node is no UTF-8, past
     * the cut too: one piece reads one way, however long its node.
     */
    private static function shown(NodeInterface $node, LintContext $context, int $columns): string
    {
        $budget = self::BYTES_PER_COLUMN * ($columns + 1);
        $source = $context->pattern->source;
        $utf = $context->pattern->unicodeMode;
        $text = '';
        self::withoutLayout($node, $source, $utf, $text, $budget);
        if ('' === $text) {
            return TokenText::line($node->accept(PatternPrinter::asWritten()), $utf);
        }

        if (\strlen($text) >= $budget) {
            $text = self::wholeCharacters(substr($text, 0, $budget));
        }

        $start = $node->getStartPosition();

        return TokenText::line($text, $utf, mb_check_encoding(substr($source, $start, $node->getEndPosition() - $start), 'UTF-8'));
    }

    /**
     * Cut as the reader sees it, on $columns columns at most, and never
     * inside an escape: "\x{202E}", "\xE9", "\p{Greek}", "\k<name>" and
     * "\d" stay whole. An escape the walk stopped in runs to the end.
     */
    private static function cut(string $shown, int $columns): string
    {
        if (mb_strlen($shown, 'UTF-8') <= $columns) {
            return $shown;
        }

        $kept = '';
        foreach (self::tokens($shown) as $token) {
            if (mb_strlen($kept.$token, 'UTF-8') > $columns) {
                break;
            }

            $kept .= $token;
        }

        return $kept.'…';
    }

    /**
     * The shown text cut into what the reader takes as one: an escape
     * whole, or one character.
     *
     * @return list<string>
     */
    private static function tokens(string $shown): array
    {
        LibraryPcre::matchAll('/\\\\[xoNpPgk]\{[^}]*\}?|\\\\[gk]<[^>]*>?|\\\\[gk]\'[^\']*\'?|\\\\g[-+]?\d+|\\\\x[0-9A-Fa-f]{1,2}|\\\\[pP][A-Za-z]|\\\\c.|\\\\\d+|\\\\.|./su', $shown, $tokens);

        return $tokens[0] ?? [];
    }

    /**
     * The piece of the body a node covers, without the layout x skips and
     * without the comments, "(?#...)" and the "# ..." x reads up to the
     * line end, appended to $text until it holds $budget bytes; gives where
     * the reading of the node ends. A leaf and a class are taken as
     * written, an escaped space and a space in a class included. Between
     * its children a node holds its own syntax, "(?:", ")" or "|", which no
     * layout belongs to, and the layout x skipped: that layout goes. A
     * quantifier is its atom, then the quantifier as written, without the
     * layout and the comments x lets stand between them. Such a comment
     * ends where the newline convention ends a line, and the parser places
     * it beside the quantifier, after it, in a sequence that ends before
     * the quantifier does: a child that starts in what was read already is
     * that comment, and the reading resumes past the quantifier. Every
     * other child stands inside its parent, in order, the body of a verb
     * included.
     */
    private static function withoutLayout(NodeInterface $node, string $source, bool $utf, string &$text, int $budget): int
    {
        $end = $node->getEndPosition();
        if ($node instanceof CommentNode || \strlen($text) >= $budget) {
            return $end;
        }

        $start = $node->getStartPosition();
        $children = $node instanceof CharClassNode ? [] : $node->getChildren();
        if ([] === $children) {
            $text .= substr($source, $start, min($end - $start, $budget - \strlen($text)));

            return $end;
        }

        $at = $start;
        foreach ($children as $child) {
            if ($child->getStartPosition() < $at) {
                continue;
            }

            $text .= self::withoutWhitespace(substr($source, $at, $child->getStartPosition() - $at), $utf);
            $at = self::withoutLayout($child, $source, $utf, $text, $budget);
            if (\strlen($text) >= $budget) {
                return $at;
            }
        }

        // A tree whose body does not hold the node is quoted as printed.
        if ($node instanceof QuantifierNode && \strlen($source) >= $end) {
            $text .= self::withoutWhitespace($node->quantifier, $utf).match ($node->type) {
                QuantifierType::Lazy => '?',
                QuantifierType::Possessive => '+',
                default => '',
            };
        } elseif ($end > $at) {
            $text .= self::withoutWhitespace(substr($source, $at, $end - $at), $utf);
        }

        return max($at, $end);
    }

    /**
     * The syntax without the layout x skips, Pattern_White_Space: in UTF
     * mode U+0085, U+200E, U+200F, U+2028 and U+2029 too, and without it
     * the byte 0x85.
     */
    private static function withoutWhitespace(string $syntax, bool $utf): string
    {
        return str_replace(
            [' ', "\t", "\n", "\r", "\f", "\v", ...($utf ? ["\u{85}", "\u{200E}", "\u{200F}", "\u{2028}", "\u{2029}"] : ["\x85"])],
            '',
            $syntax,
        );
    }

    /**
     * The text without the bytes of a UTF-8 character the budget cut short
     * at its end, which would make the whole text read as bytes.
     */
    private static function wholeCharacters(string $text): string
    {
        for ($back = 1, $length = \strlen($text); $back <= min(3, $length); $back++) {
            $byte = \ord($text[$length - $back]);
            if ($byte < 0x80) {
                return $text;
            }

            if ($byte >= 0xC0) {
                $width = match (true) {
                    $byte >= 0xF0 => 4,
                    $byte >= 0xE0 => 3,
                    default => 2,
                };

                return $width > $back ? substr($text, 0, $length - $back) : $text;
            }
        }

        return $text;
    }
}
