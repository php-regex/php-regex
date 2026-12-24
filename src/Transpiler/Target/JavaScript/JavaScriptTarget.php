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

namespace PHPRegex\Transpiler\Target\JavaScript;

use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\TargetInterface;
use PHPRegex\Transpiler\TranspileContext;

/**
 * Transpile target for JavaScript RegExp.
 *
 * @internal
 */
final class JavaScriptTarget implements TargetInterface
{
    /**
     * The flags a pattern is given, in the order RegExp's own "flags" has.
     */
    private const FLAGS = ['i', 's', 'u', 'y'];

    public function getDefaultDelimiter(): string
    {
        return '/';
    }

    public function compile(RegexNode $ast, TranspileContext $context): string
    {
        $visitor = new JavaScriptPrinter(
            $context,
            $context->options->allowLookbehind,
            $this->getDefaultDelimiter(),
        );

        return $ast->accept($visitor);
    }

    public function mapFlags(string $flags, TranspileContext $context): string
    {
        $normalized = '';
        $unsupported = [];

        foreach (Bytes::split($flags) as $flag) {
            if (\in_array($flag, ['i', 's', 'u'], true)) {
                $normalized .= $flag;

                continue;
            }

            if ('A' === $flag) {
                $normalized .= 'y';
                $context->addNote('Wrote /A as the y flag, which holds a match to lastIndex as preg_match() holds it to its offset. The RegExp keeps lastIndex from one call to the next: set it before each one. split() leaves y out, and splits at every match.');

                continue;
            }

            if ('m' === $flag) {
                $context->addNote('Applied /m: "^" and "$" are written for lines ended by "\n" alone, as PCRE reads them.');

                continue;
            }

            if ('D' === $flag) {
                $context->addNote('Applied /D: "$" is written for the end of the subject alone.');

                continue;
            }

            if ('x' === $flag) {
                $context->addNote('Applied /x (extended mode): whitespace and comments were removed during compilation.');

                continue;
            }

            if ('U' === $flag) {
                $context->addNote('Applied /U (ungreedy): greedy and lazy quantifiers were swapped.');

                continue;
            }

            if ('S' === $flag) {
                $context->addNote('Dropped /S: PHP has ignored it since 7.3, under PCRE2.');

                continue;
            }

            $unsupported[] = $flag;
        }

        if ([] !== $unsupported) {
            throw new TranspileException('Unsupported PCRE flag(s) for JavaScript: '.implode(', ', $unsupported).'.');
        }

        foreach ($context->getRequiredFlags() as $flag => $reason) {
            if (!str_contains($normalized, $flag)) {
                $normalized .= $flag;
                $context->addWarning($reason);
            }
        }

        $normalized = implode('', array_unique(Bytes::split($normalized)));

        return $this->normalizeFlagOrder($normalized);
    }

    /**
     * A regex literal ends at a line terminator, U+2028 and U+2029 among
     * them: those two are written as escapes, which read the same under
     * every flag, in a class and out of one. An empty pattern is written
     * "(?:)", as RegExp's source spells it: "//" opens a comment.
     */
    public function formatLiteral(string $pattern, string $flags, TranspileContext $context): string
    {
        $delimiter = $this->getDefaultDelimiter();
        $body = '' === $pattern ? '(?:)' : str_replace(["\u{2028}", "\u{2029}"], ['\\u2028', '\\u2029'], $pattern);

        return $delimiter.$body.$delimiter.$flags;
    }

    public function formatConstructor(string $pattern, string $flags, TranspileContext $context): string
    {
        $escaped = str_replace(
            ['\\', '"', "\n", "\r", "\t", "\u{2028}", "\u{2029}"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t', '\\u2028', '\\u2029'],
            $pattern,
        );

        return 'new RegExp("'.$escaped.'", "'.$flags.'")';
    }

    private function normalizeFlagOrder(string $flags): string
    {
        $ordered = [];
        foreach (self::FLAGS as $flag) {
            if (str_contains($flags, $flag)) {
                $ordered[] = $flag;
            }
        }

        return implode('', $ordered);
    }
}
