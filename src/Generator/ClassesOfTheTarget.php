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

namespace PHPRegex\Generator;

use PHPRegex\Parser\Hir\AssertionHir;
use PHPRegex\Parser\Hir\AssertionKind;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;

/**
 * A pattern with each class the target's release reads otherwise than the
 * running engine written as the characters that release puts in it, so
 * that the running engine reads it as the target does: "[[:xdigit:]]"
 * under UCP holds the fullwidth hex digits from PCRE2 10.43 alone, "\w"
 * the non-spacing marks, and "\p{Lu}" under i the small letters from
 * 10.45 alone. A word boundary whose word characters differ is written as
 * the lookarounds that read them. A sample is drawn from the characters
 * both releases put in each class: the pattern is written that way too.
 *
 * @internal
 */
final class ClassesOfTheTarget
{
    /**
     * The meanings PCRE2 changed, each with what a pattern holds where it
     * may meet one.
     */
    private const CHANGES = [
        [PcreFeature::CaselessCasePropertiesMatchCasedLetters, ['\\p', '\\P']],
        [PcreFeature::UcpWordTakesMarksAndConnectors, ['\\w', '\\W', '\\b', '\\B', 'word:]', '\\p', '\\P']],
        [PcreFeature::UcpHexDigitTakesFullwidthForms, ['xdigit:]']],
        [PcreFeature::UcpFoldsPastAsciiWithoutUtf, ['(*UCP)']],
    ];

    private function __construct() {}

    /**
     * The pattern as the running engine reads it the target's way, then
     * with each class holding what both releases put in it: as written
     * where every class reads alike. Null where a class reads otherwise
     * and the characters the target puts in it are not known.
     *
     * @return array{string, string}|null
     */
    public static function written(RegexNode $tree, string $regex, PcreTarget $target): ?array
    {
        $engine = PcreTarget::runtime();
        if (!self::mayReadOtherwise($regex, $target, $engine)) {
            return [$regex, $regex];
        }

        $read = self::read($tree, $target);
        $asRunning = self::read($tree, new PcreTarget($target->phpVersionId, $engine->pcreVersion, $target->locale));
        $theirWay = [];
        $bothWays = [];
        foreach ($asRunning as $at => [$boundary, $running]) {
            $theirs = $read[$at][1] ?? null;
            if ($theirs?->key() === $running?->key()) {
                continue;
            }

            if (null === $theirs) {
                return null;
            }

            [$start, $end] = array_map(intval(...), explode(':', $at));
            $theirWay[$start] = [$end, self::text($boundary, $theirs)];
            // A word boundary is read the target's way: whether a sample
            // holds it, the running engine says too.
            $bothWays[$start] = [$end, self::text($boundary, null === $boundary && null !== $running ? $theirs->intersect($running) : $theirs)];
        }

        return [self::spliced($regex, $theirWay), self::spliced($regex, $bothWays)];
    }

    /**
     * @param array<int, array{int, string}> $texts the text to put in, by where it starts, with where it ends
     */
    private static function spliced(string $regex, array $texts): string
    {
        krsort($texts);
        foreach ($texts as $start => [$end, $text]) {
            // The positions are those of the pattern, after its delimiter.
            $regex = substr_replace($regex, $text, $start + 1, $end - $start);
        }

        return $regex;
    }

    private static function mayReadOtherwise(string $regex, PcreTarget $target, PcreTarget $engine): bool
    {
        foreach (self::CHANGES as [$feature, $marks]) {
            if ($target->supports($feature) === $engine->supports($feature)) {
                continue;
            }

            foreach ($marks as $mark) {
                if (str_contains($regex, $mark)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The classes and the word boundaries of the pattern, by where they
     * stand, each with its set: null where it is not known.
     *
     * @return array<string, array{AssertionKind|null, CharSet|null}>
     */
    private static function read(RegexNode $tree, PcreTarget $target): array
    {
        $translator = new HirTranslator($target);
        $found = [];
        self::collect($translator->translate($tree), $found);
        foreach ($translator->defined() as $defined) {
            self::collect($defined, $found);
        }

        return $found;
    }

    /**
     * @param array<string, array{AssertionKind|null, CharSet|null}> $found
     */
    private static function collect(Hir $hir, array &$found): void
    {
        $at = $hir->startPosition.':'.$hir->endPosition;
        if ($hir instanceof ClassHir) {
            $found[$at] = [null, $hir->set];
        } elseif ($hir instanceof AssertionHir && (AssertionKind::WordBoundary === $hir->kind || AssertionKind::NotWordBoundary === $hir->kind)) {
            $found[$at] = [$hir->kind, $hir->wordSet];
        }

        foreach ($hir->children() as $child) {
            self::collect($child, $found);
        }
    }

    /**
     * The set written as a class of code points, case-sensitive, or the
     * word boundary written as lookarounds on such a class.
     */
    private static function text(?AssertionKind $boundary, CharSet $set): string
    {
        $class = '(?-i:'.self::class($set).')';

        return match ($boundary) {
            null => $class,
            AssertionKind::WordBoundary => '(?:(?<='.$class.')(?!'.$class.')|(?<!'.$class.')(?='.$class.'))',
            default => '(?:(?<='.$class.')(?='.$class.')|(?<!'.$class.')(?!'.$class.'))',
        };
    }

    private static function class(CharSet $set): string
    {
        if ($set->isEmpty()) {
            return '(?!)';
        }

        $members = '';
        foreach ($set->ranges as [$from, $to]) {
            $members .= $from === $to ? \sprintf('\\x{%X}', $from) : \sprintf('\\x{%X}-\\x{%X}', $from, $to);
        }

        // No space is written: "x" and "xx" read the class alike.
        return '['.$members.']';
    }
}
