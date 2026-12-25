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

namespace PHPRegex\Linter;

use PHPRegex\Parser\Resolution\ArgumentState;
use PHPRegex\Parser\Validation\ValidationErrorCategory;

/**
 * The stats of a lint run, counted the same way wherever results are
 * counted: a full run and a run a baseline filtered.
 *
 * @phpstan-import-type LintResult from LintReport
 * @phpstan-import-type LintStats from LintReport
 *
 * @internal
 */
final class LintStatsCounter
{
    /**
     * Errors, warnings and optimizations; among the errors, the ReDoS ones
     * and the lint rules at Error are counted again apart ("redos",
     * "lintErrors"), and infos on their own; among the warnings, the
     * patterns the library gave up on at one of its own limits
     * ("notAnalyzed"); of the patterns collected, the files the tokenizer
     * read because the PHP parser could not ("parserFallbacks"), and the
     * pattern arguments of the calls read, by the state each ends in
     * ("argumentsConstant", "argumentsFiniteSet", "argumentsQuotedShell",
     * "argumentsRawShell", "argumentsOpaque"). A kind that counts zero is
     * left out.
     *
     * @param array<PatternOccurrence> $patterns
     *
     * @phpstan-param array<LintResult> $results
     *
     * @phpstan-return LintStats
     */
    public static function count(array $results, array $patterns = []): array
    {
        $stats = ['errors' => 0, 'warnings' => 0, 'optimizations' => 0];
        $redos = 0;
        $infos = 0;
        $lintErrors = 0;
        $notAnalyzed = 0;

        foreach ($results as $result) {
            foreach ($result['issues'] as $issue) {
                if ($issue->severity->failsRun()) {
                    $stats['errors']++;
                    // A ReDoS error or a lint rule at Error fails the run like
                    // any error, but the pattern compiles: the summaries name
                    // them apart.
                    if (null !== $issue->analysis) {
                        $redos++;
                    } elseif (null === $issue->validation) {
                        $lintErrors++;
                    }
                } elseif ('warning' === $issue->severity->level()) {
                    $stats['warnings']++;
                    if (ValidationErrorCategory::Limit === $issue->validation?->category) {
                        $notAnalyzed++;
                    }
                } else {
                    $infos++;
                }
            }

            $stats['optimizations'] += \count($result['optimizations']);
        }

        if ($redos > 0) {
            $stats['redos'] = $redos;
        }

        if ($infos > 0) {
            $stats['infos'] = $infos;
        }

        if ($lintErrors > 0) {
            $stats['lintErrors'] = $lintErrors;
        }

        if ($notAnalyzed > 0) {
            $stats['notAnalyzed'] = $notAnalyzed;
        }

        $parserFallbacks = \count(self::parserFallbacks($patterns));
        if ($parserFallbacks > 0) {
            $stats['parserFallbacks'] = $parserFallbacks;
        }

        foreach (self::arguments($patterns) as $key => $count) {
            if ($count > 0) {
                $stats[$key] = $count;
            }
        }

        return $stats;
    }

    /**
     * The state of a pattern argument, null for an occurrence that is
     * none, a literal a call may read included. A state the library does
     * not name tells nothing of the argument: nothing static.
     */
    public static function state(PatternOccurrence $occurrence): ?ArgumentState
    {
        return null === $occurrence->state || $occurrence->isReading() ? null : ArgumentState::tryFrom($occurrence->state) ?? ArgumentState::Opaque;
    }

    /**
     * The files the tokenizer read because the PHP parser could not, one
     * marker each: a file a run is given twice (by its path and inside its
     * directory) is read twice, and is one file.
     *
     * @param array<PatternOccurrence> $patterns
     *
     * @return list<PatternOccurrence>
     */
    public static function parserFallbacks(array $patterns): array
    {
        $fallbacks = [];
        foreach ($patterns as $pattern) {
            if (null === $pattern->parserFallback) {
                continue;
            }

            $fallbacks[realpath($pattern->file) ?: $pattern->file] ??= $pattern;
        }

        return array_values($fallbacks);
    }

    /**
     * The pattern arguments by the state each ends in, under the key of
     * the stats that counts them: every argument is counted once, so the
     * five sum to the arguments. The unit is the argument, not the
     * pattern: a constant two calls read is two arguments.
     *
     * @param array<PatternOccurrence> $patterns
     *
     * @return array{argumentsConstant: int, argumentsFiniteSet: int, argumentsQuotedShell: int, argumentsRawShell: int, argumentsOpaque: int}
     */
    private static function arguments(array $patterns): array
    {
        $counts = ['argumentsConstant' => 0, 'argumentsFiniteSet' => 0, 'argumentsQuotedShell' => 0, 'argumentsRawShell' => 0, 'argumentsOpaque' => 0];
        foreach ($patterns as $pattern) {
            $key = match (self::state($pattern)) {
                null => null,
                ArgumentState::Constant => 'argumentsConstant',
                ArgumentState::FiniteSet => 'argumentsFiniteSet',
                ArgumentState::QuotedShell => 'argumentsQuotedShell',
                ArgumentState::RawShell => 'argumentsRawShell',
                ArgumentState::Opaque => 'argumentsOpaque',
            };
            if (null !== $key) {
                $counts[$key]++;
            }
        }

        return $counts;
    }
}
