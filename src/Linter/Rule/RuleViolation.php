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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Linter\LintSeverity;

/**
 * Represents a single linter diagnostic for a regex pattern.
 */
final class RuleViolation
{
    /**
     * @param int|null    $offset               where the reported text starts in the pattern body, in bytes
     * @param int|null    $end                  where it ends, exclusive: the end of the node the rule names
     * @param string|null $messageWithoutOffset the message without the " at offset N" that names $offset, when it names it,
     *                                          nor the one of the second of two runs written alike
     *
     * @internal built by the lint rules PatternLinter runs, returned by PatternLinter::analyze()
     */
    public function __construct(
        public readonly string $id,
        public readonly string $message,
        public readonly ?int $offset = null,
        public readonly ?string $hint = null,
        public readonly LintSeverity $severity = LintSeverity::Warning,
        public readonly ?int $end = null,
        /**
         * @internal read by the PHPStan extension, whose baselines hold the message without the offset
         */
        public readonly ?string $messageWithoutOffset = null,
    ) {}

    /**
     * A finding whose message names where it is: $before, " at offset N",
     * then $after, N being $offset. The message without that place is kept
     * beside it, as the rule wrote it, never read back from the message: a
     * quote of the pattern may hold the same words. A rule whose $before or
     * $after names the place of a second piece, which an edit earlier in
     * the pattern moves too, gives the words without it in $withoutOffsets.
     *
     * @internal built by the lint rules PatternLinter runs
     */
    public static function at(
        string $id,
        string $before,
        int $offset,
        string $after,
        ?string $hint = null,
        LintSeverity $severity = LintSeverity::Warning,
        ?int $end = null,
        ?string $withoutOffsets = null,
    ): self {
        return new self($id, $before.' at offset '.$offset.$after, $offset, $hint, $severity, $end, $withoutOffsets ?? $before.$after);
    }
}
