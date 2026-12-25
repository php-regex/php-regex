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
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;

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
 * with another letter after it, "/[aA]{2}b/", is read right.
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
        $pending = self::readsOneCase($target) ? [$regex->pattern] : [];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof QuantifierNode && self::isMisread($node, $node->node, $regex->isUnicode(), $target)) {
                return $node;
            }
            array_push($pending, ...array_reverse($node->getChildren()));
        }

        return null;
    }

    /**
     * Whether the target's PCRE2 may misread the repeat once it repeats the
     * item, no brackets around it.
     *
     * @param PcreTarget|null $target null where the engine may be any
     */
    public static function isMisread(QuantifierNode $repeat, NodeInterface $item, bool $unicode, ?PcreTarget $target): bool
    {
        return ($repeat->bounds->min ?? 0) > 1 && self::readsOneCase($target) && self::isPairOfCases($item, $unicode);
    }

    private static function readsOneCase(?PcreTarget $target): bool
    {
        return null === $target || ($target->pcreAtLeast('10.34') && !$target->supports(PcreFeature::RepeatedCasePairSoughtInEitherCase));
    }

    /**
     * Whether the class holds two characters that are cases of one letter:
     * of ASCII, or without UTF of the tables of a locale, which may pair any
     * byte past ASCII. A letter of more than one byte is read right.
     */
    private static function isPairOfCases(NodeInterface $item, bool $unicode): bool
    {
        if (!$item instanceof CharClassNode || $item->isNegated) {
            return false;
        }

        $characters = [];
        foreach ((new CharSetAnalyzer('', $unicode ? '(*UTF)' : '', readsAboveAscii: true))->firstChars($item)->ranges() as [$from, $to]) {
            array_push($characters, ...range($from, min($to, $from + 2)));
        }

        if (2 !== \count($characters)) {
            return false;
        }

        [$first, $second] = $characters;

        return $second >= 0x80 ? !$unicode : $second === ($first | 0x20) && $first !== $second && $second >= 0x61 && $second <= 0x7A;
    }
}
