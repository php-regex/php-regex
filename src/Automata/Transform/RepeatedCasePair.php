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

namespace PHPRegex\Automata\Transform;

use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Validation\OtherCases;

/**
 * A class of the two cases of a letter repeated twice or more, "[aA]{2}",
 * which PCRE2 10.34 to 10.39 misread.
 *
 * They compile the class to its first letter, read in either case, and
 * before a match is tried look for the last letter it must hold in the case
 * written alone: "/[aA]{2}/" finds nothing in "AA", with the JIT and
 * without, where "/[aA][aA]/" and "/(?:[aA]){2}/" find it. Up to 10.33 the
 * class is compiled as any other, and from 10.40 the letter is looked for in
 * either case.
 *
 * Any such repeat counts as misread, wherever it stands: one under "i", or
 * with another letter after it, "/[aA]{2}b/", is read right. A class of "k"
 * or of "s", letters of three cases, is compiled as any other, and so is one
 * of three members, "[aAa]".
 *
 * @internal
 */
final class RepeatedCasePair
{
    public const MESSAGE = 'PCRE2 10.34 to 10.39 may look for the letter of a class of its two cases, repeated twice or more, in the case written first alone: "/[aA]{2}/" finds nothing in "AA", which the solvers do not read.';

    private function __construct() {}

    /**
     * The first such repeat the target's PCRE2 may misread, or null.
     */
    public static function misread(RegexNode $regex, PcreTarget $target): ?QuantifierNode
    {
        foreach (self::repeats($regex, $target) as $repeat) {
            return $repeat;
        }

        return null;
    }

    /**
     * How many times each class of the two cases of a letter stands in the
     * pattern, by the text it is written as and the counts of its repeat:
     * "[Aa]" is looked for as "A", and "[aA]" as "a". One that is not
     * repeated counts too: behind "[aA]{2}" PCRE2 looks for "[aA]" in either
     * case, and finds "aAA" where "[aA]{3}" does not.
     *
     * @return array<string, positive-int>
     */
    public static function classes(RegexNode $regex, PcreTarget $target): array
    {
        $classes = [];
        $pending = [[$regex->pattern, '']];
        while (null !== $next = array_pop($pending)) {
            [$node, $counts] = $next;
            if (self::isPairOfCases($node, $regex->isUnicode(), $target)) {
                $class = substr($regex->source ?? '', $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition()).$counts;
                $classes[$class] = ($classes[$class] ?? 0) + 1;

                continue;
            }

            $counts = $node instanceof QuantifierNode ? '{'.($node->bounds->min ?? 0).','.($node->bounds->max ?? '').'}' : '';
            foreach ($node->getChildren() as $child) {
                $pending[] = [$child, $counts];
            }
        }
        ksort($classes);

        return $classes;
    }

    /**
     * Whether the target's PCRE2 may misread the repeat once it repeats the
     * item, no brackets around it.
     *
     * @param PcreTarget|null $target null where the engine may be any
     */
    public static function isMisread(QuantifierNode $repeat, NodeInterface $item, bool $unicode, ?PcreTarget $target): bool
    {
        return ($repeat->bounds->min ?? 0) > 1 && self::readsOneCase($target) && self::isPairOfCases($item, $unicode, $target);
    }

    /**
     * Whether the target's PCRE2 is one that misreads such a repeat.
     *
     * @param PcreTarget|null $target null where the engine may be any
     */
    public static function readsOneCase(?PcreTarget $target): bool
    {
        return null === $target || ($target->supports(PcreFeature::CasePairClassIsACaselessCharacter) && !$target->supports(PcreFeature::RepeatedCasePairSoughtInEitherCase));
    }

    /**
     * Whether the class has two members, the cases of one letter by the
     * tables of the target's locale or, past ASCII, by Unicode, which
     * "(*UCP)" reads them by from 10.35: the pattern is not asked whether it
     * sets it. A letter of more than one byte is read right. Where the
     * engine may be any, so may its tables.
     */
    public static function isPairOfCases(NodeInterface $item, bool $unicode, ?PcreTarget $target): bool
    {
        $members = $item instanceof CharClassNode && !$item->isNegated && $item->expression instanceof AlternationNode ? $item->expression->alternatives : [];
        if (2 !== \count($members)) {
            return false;
        }

        $analyzer = new CharSetAnalyzer('', $unicode ? '(*UTF)' : '', readsAboveAscii: true);
        $characters = [];
        foreach ($members as $member) {
            $ranges = $analyzer->firstChars($member)->ranges();
            if (1 !== \count($ranges) || $ranges[0][0] !== $ranges[0][1]) {
                return false;
            }
            $characters[] = $ranges[0][0];
        }

        [$written, $other] = $characters;
        $pastAscii = max($written, $other) >= 0x80;
        if ($written === $other || ($pastAscii && $unicode) || \in_array($written | 0x20, [0x6B, 0x73], true)) {
            return false;
        }

        if (null === $target) {
            return $pastAscii || (Ascii::isAlpha(\chr($written)) && $other === ($written ^ 0x20));
        }

        return $other === CharacterTables::forLocale($target->locale)->otherCase($written, $target)
            || ($pastAscii && $target->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf) && $other === OtherCases::of($target)->otherCase($written));
    }

    /**
     * Each such repeat, in the order they are written.
     *
     * @return iterable<QuantifierNode>
     */
    private static function repeats(RegexNode $regex, PcreTarget $target): iterable
    {
        $pending = self::readsOneCase($target) ? [$regex->pattern] : [];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof QuantifierNode && self::isMisread($node, $node->node, $regex->isUnicode(), $target)) {
                yield $node;
            }
            array_push($pending, ...array_reverse($node->getChildren()));
        }
    }
}
