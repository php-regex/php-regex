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

use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Parser\Text\Path;

/**
 * The literals several patterns of a run are read from. A constant passed
 * to preg_match() and to Nette's Strings::match(..., utf8: true) is read
 * as "/^[0-9]+$/" and as "/^[0-9]+$/u"; an argument that joins "/^[0-9]+"
 * to one of two ends gives two patterns, which share that text. Each
 * reading is an occurrence of its own, at the same place, and is optimized
 * on its own; the text they share is written once, so a rewrite of it is
 * suggested only when it is the same edit in every reading.
 *
 * @internal
 *
 * @phpstan-import-type OptimizationEntry from LintReport
 */
final class SharedLiterals
{
    /**
     * The bytes a modifier of a pattern is spelled with.
     */
    private const MODIFIERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private function __construct() {}

    /**
     * The optimizations but those that rewrite a text another occurrence
     * of the same place reads otherwise: with no optimization, or with
     * another edit there. The patterns of one place are those one value of
     * the source gives, a few, with the modifiers each call adds: they are
     * compared two by two. A literal a call may read counts too
     * (PatternOccurrence::isReading()): as a pattern with no optimization
     * when no occurrence is that pattern, and, when the call reads it with
     * something known at run time only, as one no rewrite suits.
     *
     * @param list<OptimizationEntry>  $optimizations
     * @param array<PatternOccurrence> $occurrences   the occurrences they were asked for, and the readings
     *
     * @return list<OptimizationEntry>
     */
    public static function agreed(array $optimizations, array $occurrences): array
    {
        /** @var array<string, array<string, int>> $readings place => pattern => how many occurrences read it there */
        $readings = [];
        $unsure = [];
        foreach ($occurrences as $occurrence) {
            if (null === $occurrence->fileOffset || (null !== $occurrence->state && !$occurrence->isReading())) {
                continue;
            }

            $place = self::place($occurrence->file, $occurrence->fileOffset);
            if (PatternOccurrence::READ_UNSURE === $occurrence->state) {
                $unsure[$place] = true;
            } else {
                $readings[$place][$occurrence->pattern] = ($readings[$place][$occurrence->pattern] ?? 0) + (null === $occurrence->state ? 1 : 0);
            }
        }

        $edits = [];
        foreach ($optimizations as $index => $entry) {
            $offset = $entry['fileOffset'] ?? null;
            $place = null === $offset ? '' : self::place($entry['file'], $offset);
            $patterns = $readings[$place] ?? [];
            if (isset($unsure[$place])) {
                unset($optimizations[$index]);
            } elseif (\count($patterns) > 1 || 1 < reset($patterns)) {
                $edits[$place][$entry['optimization']->original][$index] = self::edit($entry['optimization']);
            }
        }

        foreach ($edits as $place => $edited) {
            // One pattern read twice there has one edit, or none.
            $agreed = [];
            foreach ($edited as $pattern => $ofPattern) {
                if (\count($ofPattern) === $readings[$place][$pattern] && 1 === \count(array_unique($ofPattern, \SORT_REGULAR))) {
                    $agreed[$pattern] = reset($ofPattern);
                }
            }

            foreach ($edited as $pattern => $ofPattern) {
                if (!isset($agreed[$pattern]) || !self::leavesTheOthers((string) $pattern, $agreed, array_keys($readings[$place]))) {
                    $optimizations = array_diff_key($optimizations, $ofPattern);
                }
            }
        }

        return array_values($optimizations);
    }

    /**
     * Whether the edit of a pattern keeps each other pattern of its place.
     *
     * @param non-empty-array<array-key, array{int, string, string}> $edits    pattern => its edit
     * @param list<array-key>                                        $patterns the patterns of the place
     */
    private static function leavesTheOthers(string $pattern, array $edits, array $patterns): bool
    {
        foreach ($patterns as $other) {
            if ((string) $other !== $pattern && !self::leaves($pattern, $edits[$pattern], (string) $other, $edits[$other] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an edit of a pattern leaves another pattern of the same
     * place as it is, or is made there too. The text the two start with
     * and the text they end with may be one text of the source, so an edit
     * that touches one of them is to be the same in both; an edit between
     * them is the pattern's own. The modifiers are left out of what the
     * two end with: a call may add some.
     *
     * @param array{int, string, string}      $edit
     * @param array{int, string, string}|null $otherEdit null when the other pattern has none
     */
    private static function leaves(string $pattern, array $edit, string $other, ?array $otherEdit): bool
    {
        $body = self::body($pattern);
        $otherBody = self::body($other);
        $length = \strlen($body);
        $shorter = min($length, \strlen($otherBody));
        $common = min(strspn($body ^ $otherBody, "\0"), $shorter);
        $commonEnd = min(strspn(strrev($body) ^ strrev($otherBody), "\0"), $shorter - $common);

        // What is put where the shared text stops may stand on either side.
        [$start, $removed, $added] = $edit;
        $end = $start + \strlen($removed);
        if ($start < $common || $end <= $common) {
            return $edit === $otherEdit;
        }

        if ($end > $length - $commonEnd || $start >= $length - $commonEnd) {
            return null !== $otherEdit && [$length - $start, $removed, $added] === [\strlen($otherBody) - $otherEdit[0], $otherEdit[1], $otherEdit[2]];
        }

        return true;
    }

    /**
     * What names the place an occurrence stands at.
     */
    private static function place(string $file, int $offset): string
    {
        return Path::fromHost($file)."\0".$offset;
    }

    /**
     * The pattern without its modifiers.
     */
    private static function body(string $pattern): string
    {
        return substr($pattern, 0, \strlen($pattern) - strspn(strrev($pattern), self::MODIFIERS));
    }

    /**
     * What a rewrite changes: where, the text it takes out and the text it
     * puts there, whatever modifiers follow.
     *
     * @return array{int, string, string}
     */
    private static function edit(OptimizationResult $optimization): array
    {
        $from = $optimization->original;
        $to = $optimization->optimized;
        $shorter = min(\strlen($from), \strlen($to));
        $start = min(strspn($from ^ $to, "\0"), $shorter);
        $end = min(strspn(strrev($from) ^ strrev($to), "\0"), $shorter - $start);

        return [$start, substr($from, $start, \strlen($from) - $end - $start), substr($to, $start, \strlen($to) - $end - $start)];
    }
}
