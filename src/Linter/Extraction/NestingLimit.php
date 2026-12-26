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

/**
 * How deep the brackets of a source may nest for it to be read.
 *
 * An expression is read through what it holds, each level a call inside the
 * last, and its tree is freed the same way: a source of a few hundred
 * kilobytes that opens a bracket at every byte ends PHP by its stack, which no
 * caller catches, and the report of every other file with it. PHP itself
 * compiles no source that nests ten thousand of them.
 *
 * @internal
 */
final class NestingLimit
{
    /**
     * The brackets one inside another: far past what code nests, and a depth
     * the stack of PHP holds in either reader.
     */
    private const MOST = 1000;

    /**
     * Why a source that nests its brackets deeper is not read, for the
     * report; null where it does not.
     *
     * @param array<int, array{int, string, int}|string>|null $tokens the tokens of the source, where they are known
     */
    public static function refusal(string $content, ?array $tokens = null): ?string
    {
        // Fewer brackets than that, those of the texts and the comments
        // counted too, nest no deeper.
        if (substr_count($content, '(') + substr_count($content, '[') + substr_count($content, '{') <= self::MOST) {
            return null;
        }

        // As objects, the tokens take no more memory than the parser that
        // reads them next: as arrays they take nearly twice that.
        $depth = $deepest = 0;
        foreach ($tokens ?? @\PhpToken::tokenize($content) as $token) {
            if ($token instanceof \PhpToken) {
                $token = $token->id < 256 ? $token->text : [$token->id, $token->text];
            }

            if (PhpTokens::opensNesting($token)) {
                $deepest = max($deepest, ++$depth);
            } elseif ($depth > 0 && self::closesNesting($token)) {
                $depth--;
            }
        }

        return $deepest <= self::MOST ? null : \sprintf('Not linted: the brackets of this file nest %d deep, more than the %d that are read. Exclude the file.', $deepest, self::MOST);
    }

    /**
     * The brackets that nest deeper, themselves counted: a value written with
     * one of them is not read, the parentheses around the whole of it aside,
     * and a condition that holds one says nothing of the version.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers as PhpTokens::closers() gives them
     *
     * @return array<int, true>
     */
    public static function exceeded(array $tokens, array $closers): array
    {
        $exceeded = [];
        if (\count($closers) <= self::MOST) {
            return $exceeded;
        }

        // The brackets open, each with how deep those it has held nest.
        $open = [];
        foreach ($tokens as $index => $token) {
            if (PhpTokens::opensNesting($token)) {
                $open[] = [$index, 1];
            } elseif ([] !== $open && self::closesNesting($token)) {
                [$bracket, $levels] = array_pop($open);
                if ($levels > self::MOST) {
                    $exceeded[$bracket] = true;
                }

                if (null !== $around = array_key_last($open)) {
                    $open[$around][1] = max($open[$around][1], $levels + 1);
                }
            }
        }

        return $exceeded;
    }

    /**
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    private static function closesNesting(array|string $token): bool
    {
        return ')' === $token || ']' === $token || '}' === $token;
    }
}
