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
     * A parameter with no type or a string one, and no value of its own.
     */
    private const PARAMETER = '/[(,\]]\s*+(?:(?:\??string|string\|null|null\|string)\s++)?+(\$[\w\x80-\xff]++)(?=\s*+[,)])/i';

    /**
     * A variable a text names, but in a "@param" that gives it no other
     * type and lists no value.
     */
    private const MENTION = '/@param\h++(?:\??string|string\|null|null\|string)\h++\$[\w\x80-\xff]++(?!.*?(?:[\'"`]|::))(*SKIP)(*F)|\$[\w\x80-\xff]++/i';

    /**
     * What leaves a function out: only the file calls a private method, and
     * the others may write a variable they do not name.
     */
    private const TELLING = ['private' => true, '$' => true, '${' => true, 'eval' => true, 'extract' => true, 'parse_str' => true];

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

        $tokens ??= token_get_all($content);
        $parameters = self::freeParameters($content, $tokens, $offsets ?? PhpTokens::offsets($tokens));
        ksort($this->calls);
        $occurrences = [];
        foreach ($this->calls as $offset => $calls) {
            foreach ($calls as $left => $call) {
                $delimiter = (string) $left;
                if (isset($parameters[$call->parts[0]->offset]) || self::isOfTheRequest($call->parts[0]) || $this->isWritten($call->parts[0], $delimiter)) {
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

        foreach ($pattern->parts as $rank => $part) {
            if (ValueExpr::LITERAL === $part->kind && self::holdsUnescaped(0 === $rank ? substr($opening, 1) : $part->value, $delimiter)) {
                return;
            }

            // Without its text, the call does not say what it escapes.
            if (ValueExpr::HOLE === $part->kind && $part->quoted && [] !== $part->parts && ($part->delimiter[0] ?? '') !== $delimiter) {
                $this->calls[$part->offset][$delimiter] = $part;
            }
        }
    }

    /**
     * Whether a text holds the delimiter with no backslash that escapes it.
     */
    private static function holdsUnescaped(string $text, string $delimiter): bool
    {
        for ($at = strcspn($text, '\\'.$delimiter); $at < \strlen($text); $at += strcspn($text, '\\'.$delimiter, $at)) {
            if ($delimiter === $text[$at]) {
                return true;
            }

            $at += 2;
        }

        return false;
    }

    /**
     * The parameters given to preg_quote() as they are that can hold any
     * text: one with no type or a string one, that the function names
     * nowhere else, its comments included. Whatever else is done with it
     * may say what it holds, and is not read.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $offsets
     *
     * @return array<int, true> by the byte offset of the variable
     */
    private static function freeParameters(string $content, array $tokens, array $offsets): array
    {
        $closers = PhpTokens::closers($tokens);
        $count = \count($tokens);
        $free = [];
        foreach ($tokens as $i => $token) {
            // Only a function that has a name is called by code out of sight.
            $name = \is_array($token) && \T_FUNCTION === $token[0] ? PhpTokens::nextSignificant($tokens, $i + 1, $count) : null;
            $open = null === $name ? null : PhpTokens::nextSignificant($tokens, $name + 1, $count);
            $close = null === $open || '(' !== $tokens[$open] ? null : $closers[$open] ?? null;
            if (null === $close || 0 === LibraryPcre::matchAll(self::PARAMETER, substr($content, $offsets[$open], $offsets[$close] + 1 - $offsets[$open]), $declared)) {
                continue;
            }

            // From its comment to the end of its body, if it has one.
            $start = $i;
            while ($start > 0 && !\in_array($tokens[$start - 1], [';', '{', '}'], true)) {
                $start--;
            }

            $end = $close;
            while (!\in_array($tokens[$end] ?? ';', ['{', ';'], true)) {
                $end++;
            }

            $end = $closers[$end] ?? $end;
            $parameters = array_fill_keys($declared[1], true);
            $given = [];
            for ($at = $start; $at < $end && [] !== $parameters; $at = $at === $open ? $close : $at + 1) {
                $written = \is_array($tokens[$at]) ? $tokens[$at][1] : $tokens[$at];
                if (isset(self::TELLING[Ascii::lower($written)])) {
                    continue 2;
                }

                if (isset($parameters[$written]) && self::isQuoted($tokens, $at, $end)) {
                    $given[$written][] = $offsets[$at];
                } elseif (str_contains($written, '$')) {
                    LibraryPcre::matchAll(self::MENTION, $written, $named);
                    $parameters = array_diff_key($parameters, array_flip($named[0]));
                }
            }

            foreach (array_intersect_key($given, $parameters) as $places) {
                $free += array_fill_keys($places, true);
            }
        }

        return $free;
    }

    /**
     * Whether the variable at the index is the text of a preg_quote() call.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private static function isQuoted(array $tokens, int $index, int $end): bool
    {
        $open = PhpTokens::previousSignificant($tokens, $index - 1) ?? 0;
        $name = '(' === $tokens[$open] ? PhpTokens::previousSignificant($tokens, $open - 1) : null;
        $next = PhpTokens::nextSignificant($tokens, $index + 1, $end);

        return null !== $name && null !== $next && \in_array($tokens[$next], [',', ')'], true)
            && InFileValueResolver::QUOTING === Ascii::lower(ltrim((string) PhpTokens::name($tokens[$name]), '\\'));
    }

    /**
     * Whether the text is an item of the request, as it is.
     */
    private static function isOfTheRequest(ValueExpr $text): bool
    {
        return ValueExpr::ITEM === $text->kind && ValueExpr::VARIABLE === $text->parts[0]->kind
            && \in_array($text->parts[0]->value, ['_GET', '_POST', '_REQUEST', '_COOKIE'], true);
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
