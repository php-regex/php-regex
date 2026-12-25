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

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Hir\AssertionHir;
use PHPRegex\Parser\Hir\AssertionKind;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\ConditionalHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\NodeWalker;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\NodeDumper;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\VersionCondition;
use PHPRegex\Parser\TraversalAction;

/**
 * A pattern with each class the target's release reads otherwise than the
 * running engine written as the characters that release puts in it, so
 * that the running engine reads it as the target does: "[[:xdigit:]]"
 * under UCP holds the fullwidth hex digits from PCRE2 10.43 alone, "\w"
 * the non-spacing marks, "\p{Greek}" the characters that extend the script
 * from 10.40 alone, and "\p{Lu}" under i the small letters from 10.45
 * alone. A word boundary whose word characters differ is written as
 * the lookarounds that read them. A sample is drawn from the characters
 * both releases put in each class: the pattern is written that way too,
 * its word boundaries as they are, which the check of a sample reads.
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
        [PcreFeature::LoosePropertyNames, ['\\p', '\\P']],
        [PcreFeature::CaselessCasePropertiesMatchCasedLetters, ['\\p', '\\P']],
        [PcreFeature::UcpWordTakesMarksAndConnectors, ['\\w', '\\W', '\\b', '\\B', 'word:]', '[:<:]]', '[:>:]]', '\\p', '\\P']],
        [PcreFeature::UcpHexDigitTakesFullwidthForms, ['xdigit:]']],
        [PcreFeature::UcpFoldsPastAsciiWithoutUtf, ['(*UCP)']],
    ];

    /**
     * The delimiters a pattern written again may take where what is put in
     * it holds its own, "(?-i:" or "(?<=" under "-", "<" or "=": the ones
     * no text put in it holds.
     */
    private const DELIMITERS = "\x01\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F\"#$%'*+,./;@`~";

    /**
     * The properties the classes a release changed are made of: the word
     * characters under UCP before PCRE2 10.43 and from it, each without the
     * underscore as "[^\W_]" holds them, and the cased letters.
     */
    private const PROPERTIES = [
        '\\p{L}\\p{N}_', '\\p{L}\\p{N}', '\\p{L}\\p{N}\\p{Mn}\\p{Pc}', '\\p{L}\\p{N}\\p{Mn}',
        '\\p{L&}', '\\p{Lu}', '\\p{Ll}', '\\p{Lt}',
    ];

    private function __construct() {}

    /**
     * What the samples of a pattern are drawn from and checked with where
     * the target is another release than the one that runs.
     *
     * A class the target reads otherwise than the running engine is checked
     * as the characters the target puts in it, and drawn from those both put
     * in it; a property is checked by the name the running engine has for
     * what the target reads. The running engine checks the pattern as
     * written too, wherever it is checked otherwise.
     *
     * @throws SampleGenerationException when the running engine reads the text as another pattern than the target,
     *                                   when a class cannot be written with the characters of the target, or when
     *                                   the running engine has no name for a property as the target reads it
     *
     * @return array{RegexNode, string, string|null} the tree samples are drawn from, the pattern they are checked
     *                                               with, and the pattern as given where they are checked with it too
     */
    public static function spelled(RegexNode $tree, string $regex, RegexParser $parser, PcreEngine $engine): array
    {
        $target = $parser->target();
        // Under the "A" modifier, as CheckedPattern::of() asks it.
        $compiles = null === $engine->compile($regex.'A');
        if ($compiles && !self::isTheSamePattern($tree, $regex, $parser)) {
            throw new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, reads the pattern otherwise than PCRE2 %s, and nothing else tells what that release matches.', $regex, PcreTarget::runtime()->pcreVersion, $target->pcreVersion), null, ErrorCode::GenerateNoMatch);
        }

        // A property the running engine cannot spell as the target reads
        // it, in the pattern as given, gives no sample, written as a set
        // or not.
        $named = null !== ClassSetProvider::spelledFor($regex, $target);
        $written = $named ? self::written($tree, $regex, $target) : [$regex, $regex];
        if (null === $written) {
            throw new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, reads a class of it otherwise than PCRE2 %s, and it cannot be written with the characters of that release.', $regex, PcreTarget::runtime()->pcreVersion, $target->pcreVersion), null, ErrorCode::GenerateNoMatch);
        }

        [$theirWay, $bothWays] = $written;
        $checked = $named ? ClassSetProvider::spelledFor($theirWay, $target) : null;
        if (null === $checked) {
            throw new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, has no name for a property of it as PCRE2 %s reads it.', $regex, PcreTarget::runtime()->pcreVersion, $target->pcreVersion), null, ErrorCode::GenerateNoMatch);
        }

        try {
            $drawn = $bothWays === $regex ? $tree : $parser->parse($bothWays);
        } catch (LimitException) {
            throw self::tooLong($regex, $target);
        }

        return [$drawn, $checked, $compiles && $checked !== $regex ? $regex : null];
    }

    /**
     * The failure of a pattern that passes a limit, of the parser or of the
     * engine, once its classes are written as the target reads them.
     */
    public static function tooLong(string $regex, PcreTarget $target): SampleGenerationException
    {
        return new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, reads a class of it otherwise than PCRE2 %s, and the pattern is too long once written with the characters of that release.', $regex, PcreTarget::runtime()->pcreVersion, $target->pcreVersion), null, ErrorCode::GenerateNoMatch);
    }

    /**
     * The pattern as the running engine reads it the target's way, then
     * with each class holding what both releases put in it: as written
     * where every class reads alike. Null where a class reads otherwise
     * and the characters the target puts in it are not known, where the
     * lookaround a condition asks holds it, which is not written again, or
     * where the pattern holds every delimiter it could be written under.
     *
     * @return array{string, string}|null
     */
    public static function written(RegexNode $tree, string $regex, PcreTarget $target): ?array
    {
        $engine = PcreTarget::runtime();
        if (!self::mayReadOtherwise($regex, $target, $engine)) {
            return [$regex, $regex];
        }

        $engine = new PcreTarget($target->phpVersionId, $engine->pcreVersion, $target->locale);
        $conditions = [];
        $read = self::read($tree, $target, $conditions);
        $asRunning = self::read($tree, $engine, $conditions);
        // The conditions inside a condition join the others, and each is
        // checked once: checked with the one that holds it, with i in force
        // and without, they would take twice the time at each level.
        while (null !== $condition = array_pop($conditions)) {
            if (!self::readAlike($condition, $tree, $target, $engine, $conditions)) {
                return null;
            }
        }

        $theirWay = [];
        $bothWays = [];
        $edges = [];
        $unicode = $tree->isUnicode();
        foreach ($asRunning as $at => [$boundary, $running]) {
            [$start, $end] = array_map(intval(...), explode(':', $at));
            $theirs = $read[$at][1] ?? null;
            // The "\w" of a "[[:<:]]" is written with its boundary.
            if (isset($edges[$start - 2]) || $theirs?->key() === $running?->key()) {
                continue;
            }

            if (null === $theirs) {
                return null;
            }

            $characters = self::characters($theirs, $unicode);
            if (null === $boundary) {
                $theirWay[$start] = [$end, $characters];
                $bothWays[$start] = [$end, null === $running ? $characters : self::characters($theirs->intersect($running), $unicode)];
            } elseif ($start === $end) {
                // "[[:<:]]" and "[[:>:]]" are read as "\b(?=\w)" and
                // "\b(?<=\w)", the boundary no byte long, where they start
                // or one byte in: a quantifier repeats the lookaround.
                $edge = '[[' === substr($tree->source ?? '', $start, 2) ? $start : $start - 1;
                $edges[$edge] = true;
                $theirWay[$edge] = [$edge + 7, self::boundary($boundary, $characters).('<' === ($tree->source[$edge + 3] ?? '') ? '(?=' : '(?<=').$characters.')'];
            } else {
                $theirWay[$start] = [$end, self::boundary($boundary, $characters)];
            }
        }

        $theirWay = self::spliced($regex, $tree, $theirWay);
        $bothWays = self::spliced($regex, $tree, $bothWays);

        return null === $theirWay || null === $bothWays ? null : [$theirWay, $bothWays];
    }

    /**
     * The pattern with the texts in its body, under its own delimiter where
     * none of them holds it, and otherwise under one the whole body does
     * not hold: null where it holds them all. As written where there is no
     * text to put in.
     *
     * @param array<int, array{int, string}> $texts the text to put in, by where it starts, with where it ends
     */
    public static function spliced(string $regex, RegexNode $tree, array $texts): ?string
    {
        if ([] === $texts) {
            return $regex;
        }

        // The whitespace PHP skips holds no delimiter: the first one found
        // opens the body, whose positions these are.
        $body = $tree->source ?? '';
        $closesAt = (int) strpos($regex, $tree->delimiter) + \strlen($body) + 1;
        $closing = $regex[$closesAt];
        $modifiers = substr($regex, $closesAt + 1);
        krsort($texts);
        foreach ($texts as $start => [$end, $text]) {
            $body = substr_replace($body, $text, $start, $end - $start);
        }

        if (false === strpbrk(implode('', array_column($texts, 1)), $tree->delimiter.$closing)) {
            return $tree->delimiter.$body.$closing.$modifiers;
        }

        $delimiter = substr(self::DELIMITERS, strspn(self::DELIMITERS, $body), 1);

        return '' === $delimiter ? null : $delimiter.$body.$delimiter.$modifiers;
    }

    /**
     * Whether the running engine reads the text into the tree the target
     * reads, "a{,3}" being text up to PCRE2 10.42 and a repeat from 10.43,
     * and takes the branch the target takes at each "(?(VERSION>=10.43)".
     */
    private static function isTheSamePattern(RegexNode $tree, string $regex, RegexParser $parser): bool
    {
        $target = $parser->target();
        $engine = new PcreTarget($target->phpVersionId, PcreTarget::runtime()->pcreVersion, $target->locale);
        $same = $tree->accept(new NodeDumper()) === $parser->withTarget($engine)->parse($regex)->accept(new NodeDumper());
        NodeWalker::walk($tree, static function (NodeInterface $node) use ($target, $engine, &$same): ?TraversalAction {
            if ($node instanceof VersionConditionNode) {
                $same = $same && VersionCondition::holdsOn($node->operator, $node->version, $target) === VersionCondition::holdsOn($node->operator, $node->version, $engine);
            }

            return $same ? null : TraversalAction::Stop;
        });

        return $same;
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
     * Whether the two releases read the lookaround a condition asks alike,
     * with i in force and without: the options where it stands are those
     * set before it.
     *
     * @param array<int, GroupNode> $conditions the lookarounds the conditions inside it ask are added to these
     */
    private static function readAlike(GroupNode $condition, RegexNode $tree, PcreTarget $target, PcreTarget $engine, array &$conditions): bool
    {
        foreach ([str_replace('i', '', $tree->flags), $tree->flags.'i'] as $flags) {
            $alone = new RegexNode($condition, $flags, $tree->delimiter, $tree->startPosition, $tree->endPosition, $tree->source);
            $running = self::read($alone, $engine, $conditions);
            foreach (self::read($alone, $target, $conditions) as $at => [, $theirs]) {
                if ($theirs?->key() !== ($running[$at][1] ?? null)?->key()) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The classes and the word boundaries of the pattern, by where they
     * stand, each with its set: null where it is not known.
     *
     * @param array<int, GroupNode> $conditions the lookarounds its conditions ask, by where they stand
     *
     * @return array<string, array{AssertionKind|null, CharSet|null}>
     */
    private static function read(RegexNode $tree, PcreTarget $target, array &$conditions): array
    {
        $translator = new HirTranslator($target);
        $found = [];
        self::collect($translator->translate($tree), $found, $conditions);
        foreach ($translator->defined() as $defined) {
            self::collect($defined, $found, $conditions);
        }

        return $found;
    }

    /**
     * @param array<string, array{AssertionKind|null, CharSet|null}> $found
     * @param array<int, GroupNode>                                  $conditions
     */
    private static function collect(Hir $hir, array &$found, array &$conditions): void
    {
        $at = $hir->startPosition.':'.$hir->endPosition;
        if ($hir instanceof ClassHir) {
            $found[$at] = [null, $hir->set];
        } elseif ($hir instanceof AssertionHir && (AssertionKind::WordBoundary === $hir->kind || AssertionKind::NotWordBoundary === $hir->kind)) {
            $found[$at] = [$hir->kind, $hir->wordSet];
        } elseif ($hir instanceof ConditionalHir && $hir->condition instanceof GroupNode) {
            $conditions[$hir->condition->getStartPosition()] = $hir->condition;
        }

        foreach ($hir->children() as $child) {
            self::collect($child, $found, $conditions);
        }
    }

    /**
     * The word boundary written as lookarounds on the word characters.
     */
    private static function boundary(AssertionKind $boundary, string $word): string
    {
        return AssertionKind::WordBoundary === $boundary
            ? '(?:(?<='.$word.')(?!'.$word.')|(?<!'.$word.')(?='.$word.'))'
            : '(?:(?<='.$word.')(?='.$word.')|(?<!'.$word.')(?!'.$word.'))';
    }

    /**
     * The set written as a class, case-sensitive, that every release reads
     * alike: its code points, or the properties it holds whole and the code
     * points beside them where that is shorter. The letters alone are some
     * 700 ranges, and PCRE2 refuses a pattern past 64K code units. No space
     * is written: "x" and "xx" read the class alike.
     */
    private static function characters(CharSet $set, bool $unicode): string
    {
        if ($set->isEmpty()) {
            return '(?-i:(?!))';
        }

        $class = '['.self::codePoints($set).']';
        if ($unicode) {
            $rest = CharSet::universe(true)->subtract($set);
            foreach (self::PROPERTIES as $properties) {
                $held = ClassSetProvider::query('['.$properties.']', true, '');
                foreach (['[' => $set, '[^' => $rest] as $opening => $members) {
                    if (null === $held || !$held->subtract($members)->isEmpty()) {
                        continue;
                    }

                    $shorter = $opening.$properties.self::codePoints($members->subtract($held)).']';
                    $class = \strlen($shorter) < \strlen($class) ? $shorter : $class;
                }
            }
        }

        return '(?-i:'.$class.')';
    }

    private static function codePoints(CharSet $set): string
    {
        $written = '';
        foreach ($set->ranges as [$from, $to]) {
            $written .= $from === $to ? \sprintf('\\x{%X}', $from) : \sprintf('\\x{%X}-\\x{%X}', $from, $to);
        }

        return $written;
    }
}
