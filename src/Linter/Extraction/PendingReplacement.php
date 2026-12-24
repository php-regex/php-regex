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
     * Whether an argument may refer to a group: a literal that holds no "$"
     * and no backslash does not, and nothing else is asked of the file.
     *
     * @param string $code the argument as the source writes it
     */
    public static function mayRefer(string $code): bool
    {
        return ("'" !== $code[0] && '"' !== $code[0]) || false !== strpbrk($code, '$\\');
    }

    /**
     * What the call replaces the matches with, one occurrence for each text
     * the code gives and the patterns it goes with.
     *
     * @param int $line   the line the replacement starts on
     * @param int $offset where it starts in $content, the parentheses around the whole of it left out
     * @param int $length its length
     *
     * @return list<PatternOccurrence>
     */
    public function occurrences(InFileValueResolver $values, ValueExpr $pattern, ValueExpr $replacement, string $file, string $content, int $line, int $offset, int $length): array
    {
        $occurrences = [];
        foreach ($values->replacements($pattern, $replacement, $this->function) as $fact) {
            $occurrences[] = PatternOccurrence::aroundPattern($fact, $file, $line, PendingPattern::column($content, $offset), $offset, $this->function->source(), substr($content, $offset, $length));
        }

        return $occurrences;
    }
}
