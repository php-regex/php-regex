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
 * The literals several calls of a run read, each with the modifiers it
 * adds: a constant passed to preg_match() and to Nette's
 * Strings::match(..., utf8: true) is read as "/^[0-9]+$/" and as
 * "/^[0-9]+$/u". Each reading is an occurrence of its own, at the same
 * place, and is optimized on its own; the literal is one text, so a rewrite
 * is suggested only when it is the same edit in every reading.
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
     * The optimizations but those of a literal another occurrence reads
     * otherwise: with no optimization, or with another edit.
     *
     * @param list<OptimizationEntry>  $optimizations
     * @param array<PatternOccurrence> $occurrences   the occurrences they were asked for
     *
     * @return list<OptimizationEntry>
     */
    public static function agreed(array $optimizations, array $occurrences): array
    {
        $readings = [];
        foreach ($occurrences as $occurrence) {
            if (null === $occurrence->state && null !== $occurrence->fileOffset) {
                $literal = self::literal($occurrence->file, $occurrence->fileOffset, $occurrence->pattern);
                $readings[$literal] = ($readings[$literal] ?? 0) + 1;
            }
        }

        $edits = [];
        foreach ($optimizations as $index => $entry) {
            $offset = $entry['fileOffset'] ?? null;
            $literal = null === $offset ? '' : self::literal($entry['file'], $offset, $entry['optimization']->original);
            if (($readings[$literal] ?? 1) > 1) {
                $edits[$literal][$index] = self::edit($entry['optimization']);
            }
        }

        foreach ($edits as $literal => $edited) {
            if (\count($edited) < $readings[$literal] || \count(array_unique($edited)) > 1) {
                foreach ($edited as $index => $_) {
                    unset($optimizations[$index]);
                }
            }
        }

        return array_values($optimizations);
    }

    /**
     * What names the literal an occurrence reads: its place and the
     * pattern without its modifiers. The patterns an argument composes at
     * one place, "/^a" followed by "b/" or by "c/", are no reading of one
     * literal: each is a pattern of its own.
     */
    private static function literal(string $file, int $offset, string $pattern): string
    {
        return Path::fromHost($file)."\0".$offset."\0".substr($pattern, 0, \strlen($pattern) - strspn(strrev($pattern), self::MODIFIERS));
    }

    /**
     * What a rewrite changes: where, the text it takes out and the text it
     * puts there, whatever modifiers follow.
     */
    private static function edit(OptimizationResult $optimization): string
    {
        $from = $optimization->original;
        $to = $optimization->optimized;
        $shorter = min(\strlen($from), \strlen($to));
        $start = min(strspn($from ^ $to, "\0"), $shorter);
        $end = min(strspn(strrev($from) ^ strrev($to), "\0"), $shorter - $start);

        return $start."\0".substr($from, $start, \strlen($from) - $end - $start)."\0".substr($to, $start, \strlen($to) - $end - $start);
    }
}
