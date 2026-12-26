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

namespace PHPRegex\LanguageServer\Document;

use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\PatternUse;

/**
 * Represents a regex pattern occurrence in a document.
 *
 * @phpstan-type Position array{line: int, character: int}
 * @phpstan-type Range array{start: Position, end: Position}
 *
 * @internal
 */
final class RegexOccurrence
{
    /**
     * @param string                $pattern             the pattern, as PHP reads the literal
     * @param Position              $start
     * @param Position              $end
     * @param int                   $byteOffset          where the literal starts in the document
     * @param string                $literal             the literal as the document spells it, quotes included
     * @param bool                  $ignored             whether "@regex-ignore" or "@regex-ignore-next-line" naming no
     *                                                   issue silences its line: it gets no diagnostic
     * @param int                   $line                the line the markers read the occurrence at, one-based: its
     *                                                   literal's, the declaration's for a pattern the file proves
     * @param TargetConstraint|null $guard               the versions the guards on PHP_VERSION_ID around the literal keep
     * @param string|null           $writtenElsewhere    for a pattern another file writes, read through one of
     *                                                   its constants: the constant and where its literal stands,
     *                                                   "Patterns::RE, written in src/Patterns.php on line 9". The
     *                                                   occurrence then spans the argument naming it, which
     *                                                   $literal holds as written, and nothing edits it
     * @param string|null           $everyMatch          the preg function the call the extractor reads the literal at
     *                                                   runs the pattern in when it looks for every match, whose loop
     *                                                   PHP retries after an empty match; null when it stops at the
     *                                                   first
     * @param list<string>          $everyMatchElsewhere the preg functions of the other calls that read the literal
     *                                                   and look for every match, each once, in the order of the calls
     * @param PatternUse            $use                 what the call the extractor reads the literal at does with
     *                                                   the pattern: match, replace or split
     * @param string|null           $literalFile         for a pattern another file writes, the file its literal
     *                                                   stands in: a path, or the URI of a document with none
     * @param int                   $literalLine         the line that literal starts on there, one-based
     */
    public function __construct(
        public readonly string $pattern,
        public readonly array $start,
        public readonly array $end,
        public readonly int $byteOffset,
        public readonly string $literal,
        public readonly bool $ignored = false,
        public readonly int $line = 0,
        public readonly ?TargetConstraint $guard = null,
        public readonly ?string $writtenElsewhere = null,
        public readonly ?string $everyMatch = null,
        public readonly array $everyMatchElsewhere = [],
        public readonly PatternUse $use = PatternUse::Unknown,
        public readonly ?string $literalFile = null,
        public readonly int $literalLine = 0,
    ) {}

    /**
     * The preg functions whose loop over every match runs the pattern, at
     * the call the extractor reads the literal at and at the others, each
     * once, in the order of the calls: the extractor names each function of
     * the others once, the one of the call it reads the literal at left out.
     *
     * @return list<string>
     */
    public function everyMatchCalls(): array
    {
        return null === $this->everyMatch ? $this->everyMatchElsewhere : [$this->everyMatch, ...$this->everyMatchElsewhere];
    }

    /**
     * Check if a position falls within this occurrence.
     */
    public function containsPosition(int $line, int $character): bool
    {
        if ($line < $this->start['line'] || $line > $this->end['line']) {
            return false;
        }

        if ($line === $this->start['line'] && $character < $this->start['character']) {
            return false;
        }

        if ($line === $this->end['line'] && $character > $this->end['character']) {
            return false;
        }

        return true;
    }
}
