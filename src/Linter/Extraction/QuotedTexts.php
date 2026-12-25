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

use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Text\Ascii;

/**
 * The preg_quote() calls of the patterns of a file that leave the delimiter
 * of their pattern as it is, given a text that can hold it: one the code
 * writes the delimiter in, an item of the request, or a parameter nothing
 * else is said of. A text that comes from anywhere else is left alone.
 *
 * @internal
 */
final class QuotedTexts
{
    /**
     * A parameter with no type or a string one, and no value of its own. An
     * attribute given arguments may ask something of it.
     */
    private const PARAMETER = '/[(,]\s*+(?:\#\[(?:[^()\[\]]++|\(\s*+\))++\]\s*+)*+(?:(?:\??string|string\|null|null\|string)\s++)?+(\$[\w\x80-\xff]++)(?=\s*+[,)])/i';

    /**
     * The arrays that hold what the request sent.
     */
    private const REQUEST = ['$_GET' => true, '$_POST' => true, '$_REQUEST' => true, '$_COOKIE' => true];

    /**
     * @var array<int, array<ValueExpr>> offset => the call there, under each delimiter it leaves
     */
    private array $calls = [];

    /**
     * @var \WeakMap<ValueExpr, true> the patterns read: a variable read many times holds the same ones
     */
    private \WeakMap $read;

    public function __construct(private readonly InFileValueResolver $values)
    {
        $this->read = new \WeakMap();
    }

    /**
     * Notes the calls of the patterns an argument holds.
     */
    public function read(ValueExpr $argument, PatternFunction $function): void
    {
        foreach ($this->values->arguments($argument, $function) as $patterns) {
            foreach ($patterns as [$pattern]) {
                if (!isset($this->read[$pattern])) {
                    $this->read[$pattern] = true;
                    $this->readPattern($pattern);
                }
            }
        }
    }

    /**
     * The calls noted, each once, whatever reads it, where it is written,
     * in the order of the source.
     *
     * @param string                                          $file    the file read
     * @param string                                          $content its text
     * @param array<int, array{int, string, int}|string>|null $tokens  its tokens, when they are read already
     * @param array<int, int>|null                            $offsets the byte offset of each
     *
     * @return list<PatternOccurrence>
     */
    public function occurrences(string $file, string $content, ?array $tokens = null, ?array $offsets = null): array
    {
        if ([] === $this->calls) {
            return [];
        }

        // The tree of the source is still held, and the tokens of a dense one
        // take as much: without them, no text is said to be free.
        if (null === $tokens && MemoryBudget::allows($content, MemoryBudget::PARSE_FACTOR)) {
            $tokens = token_get_all($content);
        }

        $free = null === $tokens ? [] : self::freeTexts($tokens, $offsets ?? PhpTokens::offsets($tokens));
        ksort($this->calls);
        $occurrences = [];
        foreach ($this->calls as $offset => $calls) {
            foreach ($calls as $left => $call) {
                $delimiter = (string) $left;
                if (isset($free[$call->parts[0]->offset]) || $this->isWritten($call->parts[0], $delimiter)) {
                    $occurrences[] = PatternOccurrence::aroundPattern(new QuotedTextFact($delimiter), $file, $call->line, PendingPattern::column($content, $offset), $offset, InFileValueResolver::QUOTING.'()', substr($content, $offset, $call->end - $offset));

                    break;
                }
            }
        }

        return $occurrences;
    }

    /**
     * Notes the calls of a pattern that leave its delimiter: one PHP
     * escapes only when the call names it, which the call does not. Nothing
     * is read past what closes the pattern: modifiers follow.
     */
    private function readPattern(ValueExpr $pattern): void
    {
        $opening = ValueExpr::CONCAT === $pattern->kind && ValueExpr::LITERAL === ($pattern->parts[0] ?? null)?->kind ? Ascii::trimLeadingSpaces($pattern->parts[0]->value) : '';
        $delimiter = $opening[0] ?? "\0";
        // PHP takes no letter, digit, backslash or NUL for a delimiter; it
        // escapes every bracket, so what is left closes what it opens.
        if (Ascii::isAlnum($delimiter) || "\0" === $delimiter || preg_quote($delimiter) !== $delimiter) {
            return;
        }

        // Whether what stands before a part ends on a backslash that escapes
        // its first character; both, once a text known at run time only,
        // which may be empty, stands after such a backslash.
        $escapes = [false];
        foreach ($pattern->parts as $rank => $part) {
            if (ValueExpr::LITERAL === $part->kind) {
                $ends = [];
                foreach ($escapes as $escaped) {
                    $end = self::endsOnAnEscape(0 === $rank ? substr($opening, 1) : $part->value, $delimiter, $escaped);
                    if (null === $end) {
                        return;
                    }

                    $ends[(int) $end] = $end;
                }

                $escapes = array_values($ends);

                continue;
            }

            // Without its text, the call does not say what it escapes.
            $isQuoted = ValueExpr::HOLE === $part->kind && $part->quoted && [] !== $part->parts;
            $leaves = $isQuoted && ($part->delimiter[0] ?? '') !== $delimiter;
            if ([false] !== $escapes) {
                [$escapes, $leaves] = $isQuoted ? $this->afterABackslash($part, $delimiter, $escapes) : [[false, true], false];
            }

            if ($leaves) {
                $this->calls[$part->offset][$delimiter] = $part;
            }

            if ([] === $escapes) {
                return;
            }
        }
    }

    /**
     * What a preg_quote() call writes where a backslash may stand before
     * it: whether it ends on a backslash that escapes what follows, each
     * way it may, or none once the text closes the pattern; and whether it
     * leaves a delimiter that closes the pattern and would not once named.
     * The backslash escapes the first character preg_quote() writes, and
     * that one only: a delimiter there stands, and one further on does not.
     * A text the code does not write may start with one, and is left alone.
     *
     * @param non-empty-list<bool> $escapes whether the backslash escapes the first character, each way it may
     *
     * @return array{list<bool>, bool}
     */
    private function afterABackslash(ValueExpr $call, string $delimiter, array $escapes): array
    {
        $ends = [];
        $leaves = false;
        $texts = $this->values->values($call->parts[0]);
        foreach ($texts as $text) {
            if (ValueExpr::LITERAL !== $text->kind) {
                return [[false, true], false];
            }

            $isLeft = true;
            foreach ($escapes as $escaped) {
                $end = self::endsOnAnEscape(preg_quote($text->value, $call->delimiter), $delimiter, $escaped);
                $named = self::endsOnAnEscape(preg_quote($text->value, $delimiter), $delimiter, $escaped);
                $isLeft = $isLeft && null === $end && null !== $named;
                $end ??= $named;
                if (null !== $end) {
                    $ends[(int) $end] = $end;
                }
            }
            $leaves = $leaves || $isLeft;
        }

        return [[] === $texts ? [false, true] : array_values($ends), $leaves];
    }

    /**
     * Whether a text ends on a backslash that escapes what follows it; null
     * when it holds the delimiter with no backslash that escapes it, and
     * closes the pattern.
     *
     * @param bool $escaped whether a backslash before the text escapes its first character
     */
    private static function endsOnAnEscape(string $text, string $delimiter, bool $escaped): ?bool
    {
        $at = $escaped ? 1 : 0;
        for ($at += strcspn($text, '\\'.$delimiter, $at); $at < \strlen($text); $at += strcspn($text, '\\'.$delimiter, $at)) {
            if ($delimiter === $text[$at]) {
                return null;
            }

            $at += 2;
        }

        return $at > \strlen($text);
    }

    /**
     * The texts given to preg_quote() as they are that can be anything: an
     * item of the request, or a parameter with no type or a string one of a
     * function that has a name, which code out of sight calls. The function
     * around the call names them nowhere else, its comments included.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $offsets
     *
     * @return array<int, true> by their byte offset
     */
    private static function freeTexts(array $tokens, array $offsets): array
    {
        $closers = PhpTokens::closers($tokens);
        $count = \count($tokens);
        $function = new FunctionTexts($count);
        $around = $texts = $free = [];
        $declaration = 0;
        $previous = '';
        for ($i = 0; $i < $count; $i++) {
            while ($i >= $function->end && [] !== $around) {
                $free += $function->free();
                $function = array_pop($around);
            }

            $token = $tokens[$i];
            $written = \is_array($token) ? $token[1] : $token;
            $signature = \is_array($token) && \T_FUNCTION === $token[0] ? self::signature($tokens, $closers, $i) : null;
            if (null !== $signature) {
                [$open, $close, $end] = $signature;
                $around[] = $function;
                $function = new FunctionTexts($end, self::parameters($tokens, $open, $close));
                foreach (\array_slice($tokens, $declaration, $i - $declaration) as $before) {
                    $function->readBefore(\is_array($before) ? $before[1] : $before);
                }

                $i = $close;
                $declaration = $close + 1;
            } elseif (\is_array($token) && \T_VARIABLE === $token[0]) {
                [$name, $last] = isset(self::REQUEST[$written]) ? self::item($tokens, $closers, $i) : [$written, $i];
                $isKnown = isset(self::REQUEST[$written]) ? $last > $i : isset($function->parameters[$written]);
                if ($isKnown && $last === ($texts[$i] ?? null)) {
                    $function->quote($offsets[$i], [$written => true, $name => true]);
                } else {
                    $function->name($name);
                }
            } elseif (!self::namesAnother($tokens, $i, $previous)) {
                $text = InFileValueResolver::QUOTING === Ascii::lower(ltrim($written, '\\')) ? self::textOf($tokens, $closers, $i) : null;
                if (null !== $text) {
                    $texts[$text[0]] = $text[1];
                }

                $function->read($written);
                $declaration = \in_array($token[0], [';', '{', '}', \T_OPEN_TAG], true) ? $i + 1 : $declaration;
            }

            $previous = PhpTokens::isIgnorable($tokens[$i]) ? $previous : $tokens[$i];
        }

        foreach ([$function, ...$around] as $left) {
            $free += $left->free();
        }

        return $free;
    }

    /**
     * Whether the token at the index names a member, a class or a constant,
     * which may bear the name of a function: "$this->compact". A comment
     * names none.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array{int, string, int}|string             $previous the last one before it that is no comment
     */
    private static function namesAnother(array $tokens, int $index, array|string $previous): bool
    {
        if (PhpTokens::isIgnorable($tokens[$index])) {
            return false;
        }

        if (PhpTokens::isObjectOrStaticOperator($previous) || (\is_array($previous) && \T_NEW === $previous[0])) {
            return true;
        }

        $next = null === PhpTokens::name($tokens[$index]) ? null : PhpTokens::nextSignificant($tokens, $index + 1, \count($tokens));

        return null !== $next && '(' !== $tokens[$next];
    }

    /**
     * Where the parameters of a function open and close, and where its body
     * ends, or its declaration without one; null for a closure.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers
     *
     * @return array{int, int, int}|null
     */
    private static function signature(array $tokens, array $closers, int $index): ?array
    {
        $count = \count($tokens);
        $name = PhpTokens::nextSignificant($tokens, $index + 1, $count);
        $open = null === $name ? null : PhpTokens::nextSignificant($tokens, $name + 1, $count);
        $close = null === $open || '(' !== $tokens[$open] ? null : $closers[$open] ?? null;
        if (null === $open || null === $close) {
            return null;
        }

        // Half-typed code may declare another function before any body.
        $end = $close + 1;
        while ($end < $count && !\in_array($tokens[$end][0], ['{', ';', \T_FUNCTION], true)) {
            $end++;
        }

        return [$open, $close, $closers[$end] ?? $end];
    }

    /**
     * The parameters of the list in [$open, $close] that can hold any text.
     * A comment or a string of the list declares none.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     *
     * @return array<string, true>
     */
    private static function parameters(array $tokens, int $open, int $close): array
    {
        $list = '';
        for ($i = $open; $i <= $close; $i++) {
            $token = $tokens[$i];
            $isText = \is_array($token) && \in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT, \T_CONSTANT_ENCAPSED_STRING], true);
            $list .= $isText ? "\0" : (\is_array($token) ? $token[1] : $token);
        }
        LibraryPcre::matchAll(self::PARAMETER, $list, $declared);

        return array_fill_keys($declared[1], true);
    }

    /**
     * The first and the last token of the text a preg_quote() call is given,
     * its name at the index; null when there is none.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers
     *
     * @return array{int, int}|null
     */
    private static function textOf(array $tokens, array $closers, int $index): ?array
    {
        $count = \count($tokens);
        $open = PhpTokens::nextSignificant($tokens, $index + 1, $count);
        $text = null === $open || '(' !== $tokens[$open] ? null : CallArguments::find($tokens, $open + 1, $count, 0, ['str'], $closers);

        return null === $text ? null : PhpTokens::bounds($tokens, $text[0], $text[1], $closers);
    }

    /**
     * The item read of the array of the request at the index, "$_GET[q]",
     * or "$_GET[]" when the code does not write the key, and its last token;
     * the array when it is read whole.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers
     *
     * @return array{string, int}
     */
    private static function item(array $tokens, array $closers, int $index): array
    {
        $array = $tokens[$index][1];
        $open = PhpTokens::nextSignificant($tokens, $index + 1, \count($tokens));
        $close = null === $open || '[' !== $tokens[$open] ? null : $closers[$open] ?? null;
        if (null === $open || null === $close) {
            return [$array, $index];
        }

        [$first, $last] = PhpTokens::bounds($tokens, $open + 1, $close, $closers) ?? [$open, $close];
        $key = $first === $last ? $tokens[$first] : '';
        $written = match (\is_array($key) ? $key[0] : null) {
            \T_CONSTANT_ENCAPSED_STRING => PhpTokens::stringValue($key[1]),
            \T_LNUMBER => PhpTokens::integerValue($key[1]),
            default => '',
        };

        return [$array.'['.$written.']', $close];
    }

    /**
     * Whether the code writes the delimiter in the text, or in a part of
     * it.
     */
    private function isWritten(ValueExpr $text, string $delimiter): bool
    {
        foreach ($this->values->values($text) as $value) {
            foreach (ValueExpr::CONCAT === $value->kind ? $value->parts : [$value] as $part) {
                if (ValueExpr::LITERAL === $part->kind && str_contains($part->value, $delimiter)) {
                    return true;
                }
            }
        }

        return false;
    }
}
