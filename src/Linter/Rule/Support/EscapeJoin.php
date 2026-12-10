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

use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Text\Ascii;

/**
 * Whether taking the parentheses of a group out, or the brackets of a
 * class, would join what it holds with the text around it into another
 * token: an escape and the digit after it ("(a)\1(?:)0" is not "(a)\10",
 * "\01(?:)2" is not the newline "\012", "\xa(?:b)" is not "\xab"), or
 * braces and a count into a quantifier ("a{(?:)2}" reads "{2}" literally,
 * "a{2}" repeats the "a").
 *
 * @internal
 */
final class EscapeJoin
{
    /**
     * An opening brace a count may follow: "{", "{2", "{2," or "{,", spaces
     * allowed, the brace not escaped.
     */
    private const OPEN_BRACES = '/(?<!\\\\)(?:\\\\\\\\)*+\{[ \t]*+(?:[0-9]++[ \t]*+)?(?:,[ \t]*+(?:[0-9]++[ \t]*+)?)?\z/';

    /**
     * What may go on in an open brace: a digit, a comma or the closing
     * brace, after spaces, where the next text is read from.
     */
    private const BRACE_CONTINUATION = '/\G[ \t]*+[0-9,}]/';

    /**
     * A "\N", not escaped, at the end of the text.
     */
    private const MATCH_ANYTHING_ESCAPE = '/(?<!\\\\)(?:\\\\\\\\)*+\\\\N\z/';

    /**
     * A count in braces: "{2}", "{2,}", "{2,3}" or "{,3}", spaces allowed,
     * where the next text is read from.
     */
    private const COUNT = '/\G\{[ \t]*+(?:[0-9]++[ \t]*+(?:,[ \t]*+(?:[0-9]++[ \t]*+)?)?|,[ \t]*+[0-9]++[ \t]*+)\}/';

    /**
     * The bytes the tokens looked for at the end of a text are written
     * with: the backslashes, the letters and the digits of an escape, a
     * sign, an open brace, and the digits, the comma and the spaces of the
     * count it opens.
     */
    private const TOKEN_BYTES = "\\0123456789ABCDEFabcdefgxN{,+- \t";

    private function __construct() {}

    /**
     * Whether the group keeps what it holds apart from the text on either
     * side of it: the text before the group and its start, its end and
     * the text after it, or, for an empty group, the text on either side.
     */
    public static function groupSeparatesAnEscape(GroupNode $group, LintContext $context): bool
    {
        return self::separates($group, self::text($group->child, $context->pattern->source), $context);
    }

    /**
     * Whether writing $inside in place of the node, as the pattern writes
     * it, joins $inside with the text before or after the node.
     */
    public static function separates(NodeInterface $node, string $inside, LintContext $context): bool
    {
        return self::separatesBetween($context->pattern->source, $node->getStartPosition(), $node->getEndPosition(), $inside);
    }

    /**
     * Whether writing $inside in place of what the source holds from
     * $start to $end joins $inside with the text before or after it, or,
     * with nothing written, the text before with the text after.
     */
    public static function separatesBetween(string $source, int $start, int $end, string $inside): bool
    {
        $end = max(0, $end);

        if ('' === $inside) {
            return self::joins($source, $start, $source, $end);
        }

        return self::joins($source, $start, $inside, 0) || self::joins($inside, \strlen($inside), $source, $end);
    }

    /**
     * Whether the text ends with a token the next text would make longer:
     * a reference or octal escape ("\1", "\g-1", "\0") before a digit, a
     * "\x" with fewer than two digits before a hex digit, an open brace
     * before a count, a comma or the closing brace, or "\N" before braces
     * that hold no count: "\N{U+41}" is a code point under UTF mode, and
     * does not compile without it.
     */
    public static function extends(string $text, string $next): bool
    {
        return self::joins($text, \strlen($text), $next, 0);
    }

    /**
     * extends() for a text read up to $end and a next text read from
     * $from, neither copied: a rule asks at each rewrite it would offer,
     * with the pattern on both sides of it.
     *
     * A token is written with TOKEN_BYTES alone and reaches the end of the
     * text, so it lies in the run of those bytes that ends there, which is
     * all that is read. The byte before the run is no backslash: it
     * escapes nothing in the run, no more than the start of the text does.
     */
    private static function joins(string $text, int $end, string $next, int $from): bool
    {
        $first = $next[$from] ?? '';
        if ('' === $first) {
            return false;
        }

        // A tree may come without its source: no offset is past the end.
        $end = min($end, \strlen($text));
        $start = $end;
        while ($start > 0 && str_contains(self::TOKEN_BYTES, $text[$start - 1])) {
            $start--;
        }

        if ($start === $end) {
            return false;
        }

        $token = substr($text, $start, $end - $start);

        if ('{' === $first && 1 === LibraryPcre::match(self::MATCH_ANYTHING_ESCAPE, $token)) {
            return 1 !== LibraryPcre::match(self::COUNT, $next, offset: $from);
        }

        if (1 === LibraryPcre::match(self::OPEN_BRACES, $token) && 1 === LibraryPcre::match(self::BRACE_CONTINUATION, $next, offset: $from)) {
            return true;
        }

        if (1 !== LibraryPcre::match('/(?<!\\\\)(?:\\\\\\\\)*+\\\\(?<escape>[0-9]+|g[+-]?[0-9]+|x[0-9A-Fa-f]?)\z/', $token, $matches)) {
            return false;
        }

        return str_starts_with($matches['escape'], 'x') ? Ascii::isHexDigit($first) : Ascii::isDigit($first);
    }

    private static function text(NodeInterface $node, string $source): string
    {
        $start = $node->getStartPosition();
        $length = $node->getEndPosition() - $start;

        return $start >= 0 && $length > 0 ? substr($source, $start, $length) : '';
    }
}
