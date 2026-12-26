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

namespace PHPRegex\Linter\Extraction;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Text\Ascii;

/**
 * What a token of token_get_all() is, read the one way every token reader
 * of the extraction reads it.
 *
 * The token strategy finds the calls and the value collector follows the
 * names they read: both step over whitespace and comments, pair brackets,
 * read a name, a member name or a string literal. Kept here once, the two
 * cannot drift apart, and a literal reads as PHP reads it wherever it is.
 *
 * @internal
 */
final class PhpTokens
{
    /**
     * The tokens that say nothing: a reader steps over them.
     */
    public const IGNORABLE = [\T_WHITESPACE => true, \T_COMMENT => true, \T_DOC_COMMENT => true];

    /**
     * Matches an identifier, so a reserved word used as a member name — the
     * "match" of Preg::match() is tokenized as T_MATCH, not T_STRING — is
     * still read as one.
     */
    private const IDENTIFIER = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/';

    /**
     * Matches a number with a fraction or an exponent, in decimal.
     */
    private const DECIMAL_FLOAT = '/^(?:\d+\.\d*|\.\d+|\d+(?=e))(?:e[+-]?\d+)?$/i';

    private const NAMES = [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE];

    private const OBJECT_OR_STATIC_OPERATORS = [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON];

    /**
     * The words PHP reserves and still takes as the name of a member, of an
     * argument or of a namespace, those a token of their own stands for.
     */
    private const RESERVED_WORDS = self::MODIFIERS + [
        \T_ARRAY => true, \T_AS => true, \T_BREAK => true, \T_CALLABLE => true, \T_CASE => true, \T_CATCH => true, \T_CLASS => true,
        \T_CLASS_C => true, \T_CLONE => true, \T_CONST => true, \T_CONTINUE => true, \T_DECLARE => true, \T_DEFAULT => true, \T_DIR => true,
        \T_DO => true, \T_ECHO => true, \T_ELSE => true, \T_ELSEIF => true, \T_EMPTY => true, \T_ENDDECLARE => true, \T_ENDFOR => true,
        \T_ENDFOREACH => true, \T_ENDIF => true, \T_ENDSWITCH => true, \T_ENDWHILE => true, \T_ENUM => true, \T_EVAL => true, \T_EXIT => true,
        \T_EXTENDS => true, \T_FILE => true, \T_FINALLY => true, \T_FN => true, \T_FOR => true, \T_FOREACH => true, \T_FUNCTION => true,
        \T_FUNC_C => true, \T_GLOBAL => true, \T_GOTO => true, \T_IF => true, \T_IMPLEMENTS => true, \T_INCLUDE => true,
        \T_INCLUDE_ONCE => true, \T_INSTANCEOF => true, \T_INSTEADOF => true, \T_INTERFACE => true, \T_ISSET => true, \T_LINE => true,
        \T_LIST => true, \T_LOGICAL_AND => true, \T_LOGICAL_OR => true, \T_LOGICAL_XOR => true, \T_MATCH => true, \T_METHOD_C => true,
        \T_NAMESPACE => true, \T_NEW => true, \T_NS_C => true, \T_PRINT => true, \T_REQUIRE => true, \T_REQUIRE_ONCE => true,
        \T_RETURN => true, \T_SWITCH => true, \T_THROW => true, \T_TRAIT => true, \T_TRAIT_C => true, \T_TRY => true, \T_UNSET => true,
        \T_USE => true, \T_VAR => true, \T_WHILE => true, \T_YIELD => true,
    ];

    /**
     * "&", as PHP 8.1 and later give it, and as those before did.
     */
    private const AMPERSANDS = ['&', \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG];

    private const MODIFIERS = [
        \T_ABSTRACT => true, \T_FINAL => true, \T_PRIVATE => true, \T_PROTECTED => true, \T_PUBLIC => true, \T_READONLY => true, \T_STATIC => true,
    ];

    /**
     * The tokens of a PHP source, a reserved word used as a name given as
     * one, T_STRING, as PHP reads it: the FN of self::FN, the list of
     * $o->list(), the match of "function match()", the case MATCH of an
     * enum, the class of f(class: 1). The tokenizer reads each word alone,
     * and gives the keyword it would be elsewhere. PHP says so itself with
     * TOKEN_PARSE, for a source it parses whole: this reads the others too.
     *
     * @return list<array{int, string, int}|string>
     */
    public static function of(string $source): array
    {
        // What PHP warns about the source as it scans it, an octal escape
        // above \377, is no word of the run's: stdout holds the report.
        $tokens = @token_get_all($source);
        for ($index = 0, $count = \count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];
            if (\is_array($token) && isset(self::RESERVED_WORDS[$token[0]]) && self::isAName($token[0], $tokens, $index, $count)) {
                $tokens[$index] = [\T_STRING, $token[1], $token[2]];
            }
        }

        return $tokens;
    }

    /**
     * The same tokens as objects, without those that say nothing, for a
     * reader that goes over the files of a library. The objects are made of
     * the source, never of the arrays of of(): the two lists together take
     * more than MemoryBudget::TOKENIZE_FACTOR counts. An object is the
     * smaller of the two: those of a call map of 2.5 MB take 40 bytes per
     * byte of it, 47 on PHP 8.1, and its arrays 52 and 90.
     *
     * @return list<\PhpToken>
     */
    public static function significant(string $source): array
    {
        $tokens = [];
        foreach (@\PhpToken::tokenize($source) as $token) {
            if (!isset(self::IGNORABLE[$token->id])) {
                $tokens[] = $token;
            }
        }

        $count = \count($tokens);
        foreach ($tokens as $index => $token) {
            if (isset(self::RESERVED_WORDS[$token->id]) && self::isAName($token->id, $tokens, $index, $count)) {
                $token->id = \T_STRING;
            }
        }

        return $tokens;
    }

    /**
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public static function isIgnorable(array|string $token): bool
    {
        return \is_array($token) && isset(self::IGNORABLE[$token[0]]);
    }

    /**
     * Whether the token opens a bracket a plain ")", "]" or "}" closes: the
     * "{$" and "${" of an interpolation and the "#[" of an attribute
     * included.
     *
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public static function opensNesting(array|string $token): bool
    {
        if (!\is_array($token)) {
            return '(' === $token || '[' === $token || '{' === $token;
        }

        return \in_array($token[0], [\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES, \T_ATTRIBUTE], true);
    }

    /**
     * A name as written: Foo, Foo\Bar, \Foo, namespace\Foo.
     *
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public static function name(array|string $token): ?string
    {
        return \is_array($token) && \in_array($token[0], self::NAMES, true) ? $token[1] : null;
    }

    /**
     * Any token spelling an identifier, a reserved word included: a member
     * name, a named argument or a method name may be one.
     *
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public static function identifier(array|string $token): ?string
    {
        if (!\is_array($token)) {
            return null;
        }

        if (\T_STRING === $token[0]) {
            return $token[1];
        }

        // A variable, a literal, a number or an operator starts with no
        // letter: no pattern needs to say so.
        $first = $token[1][0] ?? '';
        if ('' === $first || ('_' !== $first && !Ascii::isAlpha($first) && \ord($first) < 0x80)) {
            return null;
        }

        return 1 === LibraryPcre::match(self::IDENTIFIER, $token[1]) ? $token[1] : null;
    }

    /**
     * "->", "?->" or "::".
     *
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public static function isObjectOrStaticOperator(array|string $token): bool
    {
        return \is_array($token) && \in_array($token[0], self::OBJECT_OR_STATIC_OPERATORS, true);
    }

    /**
     * "=>", between an array key and its value.
     *
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public static function isDoubleArrow(array|string $token): bool
    {
        return \is_array($token) ? \T_DOUBLE_ARROW === $token[0] : '=>' === $token;
    }

    /**
     * "::", between a class and its member.
     *
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public static function isDoubleColon(array|string $token): bool
    {
        return \is_array($token) && \T_DOUBLE_COLON === $token[0];
    }

    /**
     * The value of a T_CONSTANT_ENCAPSED_STRING, as PHP reads it. The b of a
     * binary string, b'/a/' or B"/a/", changes nothing.
     *
     * The tokenizer quotes every such token, so the empty string a text that
     * is no quoted literal reads as is never what a source holds.
     */
    public static function stringValue(string $token): string
    {
        if ('b' === Ascii::lower($token[0] ?? '')) {
            $token = substr($token, 1);
        }

        return PhpStringLiteral::decode($token) ?? '';
    }

    /**
     * The integer a T_LNUMBER spells, whichever base it is written in:
     * 0x10 is 16, 0b11 is 3, 010 and 0o17 are 8 and 15, 1_000 is 1000. The
     * tokenizer makes a number too large for an integer a T_DNUMBER, so
     * this one always holds.
     */
    public static function integerValue(string $token): int
    {
        $digits = str_replace('_', '', $token);
        $prefix = Ascii::lower(substr($digits, 0, 2));

        return (int) match (true) {
            '0x' === $prefix => hexdec(substr($digits, 2)),
            '0b' === $prefix => bindec(substr($digits, 2)),
            '0o' === $prefix => octdec(substr($digits, 2)),
            str_starts_with($digits, '0') => octdec($digits),
            default => $digits,
        };
    }

    /**
     * The float a T_DNUMBER spells in decimal: 1.5, .5, 1e3, 1_000.5. Null
     * for an integer too large to be one, written in any base, which the
     * tokenizer makes a T_DNUMBER too.
     */
    public static function floatValue(string $token): ?float
    {
        $digits = str_replace('_', '', $token);

        return 1 === LibraryPcre::match(self::DECIMAL_FLOAT, $digits) ? (float) $digits : null;
    }

    /**
     * The line a token starts on. A token of one character carries no
     * line: it stands on the line of the token after it, which it cannot
     * be parted from by a line break of its own, or, at the end of the
     * source, where the token before it ends.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    public static function lineOf(array $tokens, int $index): int
    {
        for ($i = $index, $count = \count($tokens); $i < $count; $i++) {
            if (\is_array($tokens[$i])) {
                return $tokens[$i][2];
            }
        }

        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (\is_array($token)) {
                return $token[2] + Newlines::count($token[1]);
            }
        }

        return 1;
    }

    /**
     * The first token from $start, before $end, that is no whitespace and
     * no comment. A range left open by a file cut short runs past the last
     * token, and stops there. An object is one significant() kept.
     *
     * @param array<int, array{int, string, int}|string|\PhpToken> $tokens
     */
    public static function nextSignificant(array $tokens, int $start, int $end): ?int
    {
        // The test of isIgnorable() written in place: both walks run it on
        // most tokens of every file read.
        for ($i = $start, $end = min($end, \count($tokens)); $i < $end; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token) || !isset(self::IGNORABLE[$token[0]])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * The last token at or before $start, not before $floor, that is no
     * whitespace and no comment. An object is one significant() kept.
     *
     * @param array<int, array{int, string, int}|string|\PhpToken> $tokens
     */
    public static function previousSignificant(array $tokens, int $start, int $floor = 0): ?int
    {
        for ($i = min($start, \count($tokens) - 1); $i >= $floor; $i--) {
            $token = $tokens[$i];
            if (!\is_array($token) || !isset(self::IGNORABLE[$token[0]])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * The first and the last token of the expression in [$start, $end),
     * the parentheses around the whole of it left out, as many pairs as
     * there are; null when it holds no token.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers the closing index of each bracket
     *
     * @return array{int, int}|null
     */
    public static function bounds(array $tokens, int $start, int $end, array $closers): ?array
    {
        $first = self::nextSignificant($tokens, $start, $end);
        if (null === $first) {
            return null;
        }

        // The walk down to $first stops at $first at the latest.
        $last = self::previousSignificant($tokens, $end - 1, $first) ?? $first;
        while ('(' === $tokens[$first] && ($closers[$first] ?? null) === $last) {
            $first = self::nextSignificant($tokens, $first + 1, $last);
            if (null === $first) {
                return null;
            }

            $last = self::previousSignificant($tokens, $last - 1, $first) ?? $first;
        }

        return [$first, $last];
    }

    /**
     * The index of the token closing each bracket: ( [ { and the "{$", "${"
     * and "#[" a plain "}" or "]" closes. An opener left open has none.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     *
     * @return array<int, int>
     */
    public static function closers(array $tokens): array
    {
        $closers = [];
        $open = [];
        foreach ($tokens as $index => $token) {
            if (self::opensNesting($token)) {
                $open[] = $index;
            } elseif ((')' === $token || ']' === $token || '}' === $token) && [] !== $open) {
                $closers[array_pop($open)] = $index;
            }
        }

        return $closers;
    }

    /**
     * The byte offset of each token in the source.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     *
     * @return array<int, int>
     */
    public static function offsets(array $tokens): array
    {
        $offsets = [];
        $offset = 0;
        foreach ($tokens as $index => $token) {
            $offsets[$index] = $offset;
            $offset += \strlen(\is_array($token) ? $token[1] : $token);
        }

        return $offsets;
    }

    /**
     * The tokens in [$start, $end) and their indexes. A name with no value
     * after it, "pattern:)", leaves nothing; a call whose brackets never
     * balance, as in half-typed code, runs to the end of the file and no
     * further.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     *
     * @return array{0: list<array{int, string, int}|string>, 1: list<int>}
     */
    public static function slice(array $tokens, int $start, int $end): array
    {
        $end = min($end, \count($tokens));

        return [array_values(\array_slice($tokens, $start, $end - $start)), $end > $start ? range($start, $end - 1) : []];
    }

    /**
     * Whether the reserved word at $index is a name for the tokens around
     * it, those before it read already: a member follows its operator, a
     * method "function"; a constant or a case takes a value or ends, "=" or
     * ";"; an argument opens on ":", a namespace on "{" or ";"; and a trait
     * gives a method "as" another.
     *
     * @param int                                                  $word   the kind of its token
     * @param array<int, array{int, string, int}|string|\PhpToken> $tokens as of() or significant() reads them
     */
    private static function isAName(int $word, array $tokens, int $index, int $count): bool
    {
        $previous = self::previousSignificant($tokens, $index - 1);
        $before = self::kindAt($tokens, $previous);
        // "function &list()": the "&" stands between the two.
        if (null !== $previous && \in_array($before, self::AMPERSANDS, true)) {
            $before = self::kindAt($tokens, self::previousSignificant($tokens, $previous - 1));
            if (\T_FUNCTION !== $before) {
                return false;
            }
        }

        if (\T_FUNCTION === $before || \in_array($before, self::OBJECT_OR_STATIC_OPERATORS, true)) {
            return true;
        }

        $next = self::nextSignificant($tokens, $index + 1, $count);

        return match (self::kindAt($tokens, $next)) {
            '=' => true,
            ':' => '(' === $before || ',' === $before,
            '{' => \T_NAMESPACE === $before,
            // "function as()" declares a method named "as".
            \T_AS => ('{' === $before || ';' === $before) && \is_int(self::kindAt($tokens, self::nextSignificant($tokens, (int) $next + 1, $count))),
            ';' => \T_CASE === $before || \T_NAMESPACE === $before || isset(self::MODIFIERS[$before]) || (\T_AS === $before && !isset(self::MODIFIERS[$word])),
            default => false,
        };
    }

    /**
     * The kind of the token at $index: its id, or the character it is; ""
     * for no token.
     *
     * @param array<int, array{int, string, int}|string|\PhpToken> $tokens
     */
    private static function kindAt(array $tokens, ?int $index): int|string
    {
        $token = null === $index ? '' : $tokens[$index];
        if ($token instanceof \PhpToken) {
            // A character has its byte for id, and every other kind more.
            return $token->id < 256 ? $token->text : $token->id;
        }

        return \is_array($token) ? $token[0] : $token;
    }
}
