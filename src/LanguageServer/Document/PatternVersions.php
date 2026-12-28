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

use PHPRegex\Linter\Config\JudgedRange;
use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Extraction\TargetMarker;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Regex;

/**
 * The versions each pattern of a document is judged for: those of the
 * project's range, or the ones the code around it keeps of them, a guard on
 * PHP_VERSION_ID or a "@regex-target" marker.
 *
 * @internal
 */
final class PatternVersions
{
    /**
     * The parsers of the versions of the range after the lowest, sharing the
     * cache of the lowest's: none when the project is judged for one version.
     *
     * @var list<RegexParser>
     */
    private readonly array $range;

    /**
     * The Regex of each lowest version a constraint keeps.
     *
     * @var array<string, Regex>
     */
    private array $narrowed = [];

    /**
     * @param Regex            $regex  what judges for the lowest version, with the server's options
     * @param JudgedRange|null $judged the versions the project is judged for, null for the one of $regex
     */
    public function __construct(private readonly Regex $regex, private readonly ?JudgedRange $judged)
    {
        $this->range = null === $judged ? [] : array_map($judged->parserFor(...), \array_slice($judged->points(), 1));
    }

    /**
     * What the guards around an occurrence and the marker over its line keep
     * together, null when neither covers it.
     *
     * @param list<TargetMarker> $markers the markers of its document
     */
    public static function constraintOn(RegexOccurrence $occurrence, array $markers): ?TargetConstraint
    {
        $marker = TargetMarker::constraintAt($markers, $occurrence->line);

        return null === $occurrence->guard ? $marker : ($marker?->intersect($occurrence->guard) ?? $occurrence->guard);
    }

    /**
     * Whether a pattern nothing constrains is judged for several versions.
     */
    public function areSeveral(): bool
    {
        return [] !== $this->range;
    }

    /**
     * The Regex of the lowest version a constraint keeps: the server's when
     * it keeps that one or when nothing constrains the pattern; null when it
     * keeps no version.
     */
    public function regexFor(?TargetConstraint $constraint): ?Regex
    {
        if (null === $constraint || null === $this->judged) {
            return $this->regex;
        }

        $lowest = $this->judged->narrow($constraint)[0] ?? null;
        if (null === $lowest) {
            return null;
        }

        // The server's options, its locale included, for the lowest version.
        return $this->narrowed[$lowest->key()] ??= $this->regex->withTarget($lowest);
    }

    /**
     * The parsers of the versions after the lowest a constraint keeps: the
     * range's when nothing constrains the pattern.
     *
     * @return list<RegexParser>
     */
    public function rangeFor(?TargetConstraint $constraint): array
    {
        if (null === $constraint || null === $this->judged) {
            return $this->range;
        }

        return array_map($this->judged->parserFor(...), \array_slice($this->judged->narrow($constraint), 1));
    }
}
