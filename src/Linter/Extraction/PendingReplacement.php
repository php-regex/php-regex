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

/**
 * The replacement a call gives, held with the pattern argument it goes with
 * until the whole file is read, as a PendingPattern is, and placed as each
 * strategy places one.
 *
 * @template TPlace of array{int, int}|object
 *
 * @internal
 */
final class PendingReplacement
{
    /**
     * @param TPlace $pattern     where the pattern argument is written
     * @param TPlace $replacement where the replacement is
     */
    public function __construct(
        public readonly array|object $pattern,
        public readonly array|object $replacement,
        public readonly PatternFunction $function
    ) {}

    /**
     * Whether an argument may refer to a group: one string literal that
     * holds no "$" and no backslash does not, and nothing else is asked of
     * the file.
     *
     * @param string $code the argument as the source writes it
     */
    public static function mayRefer(string $code): bool
    {
        return ("'" !== $code[0] && '"' !== $code[0]) || strpos($code, $code[0], 1) !== \strlen($code) - 1 || false !== strpbrk($code, '$\\');
    }

    /**
     * What the call replaces the matches with, null when the file does not
     * prove it, or when it refers to no group.
     *
     * @param int $line   the line the replacement starts on
     * @param int $offset where it starts in $content, the parentheses around the whole of it left out
     * @param int $length its length
     */
    public function occurrence(InFileValueResolver $values, ValueExpr $pattern, ValueExpr $replacement, string $file, string $content, int $line, int $offset, int $length): ?PatternOccurrence
    {
        $pairs = $values->readsADefault($pattern) || $values->readsADefault($replacement) ? [] : $this->pairs($values->values($pattern), $values->values($replacement));

        return [] === $pairs ? null : PatternOccurrence::aroundPattern(new ReplacementFact($pairs), $file, $line, PendingPattern::column($content, $offset), $offset, $this->function->source(), substr($content, $offset, $length));
    }

    /**
     * The patterns and the texts that go together, where the patterns are
     * all known and each known text may refer to a group: one that does not
     * is right with any pattern. PHP gives the pattern at a rank of an array
     * the replacement at the same rank, whatever their keys, and one string
     * to every pattern; past the end of the replacements it is the empty
     * string, which refers to nothing.
     *
     * @param list<ValueExpr> $patterns
     * @param list<ValueExpr> $texts
     *
     * @return list<array{non-empty-list<string>, non-empty-list<string>}>
     */
    private function pairs(array $patterns, array $texts): array
    {
        if (1 !== \count($patterns) || ValueExpr::ARRAY !== $patterns[0]->kind) {
            $values = [[$patterns, self::references($texts)]];
        } else {
            $ranks = 1 === \count($texts) && ValueExpr::ARRAY === $texts[0]->kind ? $texts[0]->items : null;
            $shared = null === $ranks ? self::references($texts) : [];
            $values = [];
            // An array whose keys are the patterns holds the replacements.
            foreach ($this->function->keysArePatterns ? [] : $patterns[0]->items as $rank => [, $item]) {
                $values[] = [$item->choices(), isset($ranks[$rank]) ? self::references($ranks[$rank][1]->choices()) : $shared];
            }
        }

        $pairs = [];
        foreach ($values as [$patterns, $references]) {
            $known = [];
            foreach ($patterns as $pattern) {
                if (ValueExpr::LITERAL !== $pattern->kind) {
                    continue 2;
                }

                $known[] = $pattern->value.$this->function->patternSuffix;
            }

            if ([] !== $known && [] !== $references) {
                $pairs[] = [$known, $references];
            }
        }

        return $pairs;
    }

    /**
     * The texts the file knows, none when one of them refers to nothing: it
     * is right with any pattern, and may be the one the call is given.
     *
     * @param list<ValueExpr> $texts
     *
     * @return list<string>
     */
    private static function references(array $texts): array
    {
        $references = [];
        foreach ($texts as $text) {
            if (ValueExpr::LITERAL !== $text->kind) {
                continue;
            }

            if (false === strpbrk($text->value, '$\\')) {
                return [];
            }

            $references[] = $text->value;
        }

        return $references;
    }
}
