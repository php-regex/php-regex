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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\RunInAtomicGroup;
use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\PcreFeature;

/**
 * Whether taking a group out would change which repeats PCRE2 makes
 * possessive. PCRE2 makes a character repeated before a possessive or
 * atomic group that may match nothing possessive, as if the group could
 * not be skipped, and the brackets decide which: "/a+(?:b)?+a/" finds
 * nothing in "aa" where "/a+b?+a/" finds it, and "/(?:a)+(?:b)?+a/" finds
 * "aa" where "/a+(?:b)?+a/" does not, with and without the JIT, from
 * PCRE2 10.34 to 10.50. An empty group the engine enters decides it as
 * well: "/a+(?>(?:)|b)a/" finds "aa", "/a+(?>|b)a/" nothing. So do the
 * brackets beside a repeat PCRE2 makes possessive as if the byte 0xFF were
 * no word character, where the tables of the target may hold it in "\w":
 * under fr_FR.ISO8859-1 "/(?:\xFF)+\w/" finds "\xFF\xFF", "/\xFF+\w/"
 * nothing. And so do those beside a repeat it makes possessive as if "\S"
 * shared no character with "\h" or "\v", where "\S" may take one of
 * theirs: under C's tables "/^(?:\v)+\S\z/" finds "\x85\x85",
 * "/^\v+\S\z/" nothing. And those beside a repeat it makes possessive as
 * if a property shared no character with another: "/^(?:\w)+\p{Pc}$/u"
 * finds "a_", "/^\w+\p{Pc}$/u" nothing.
 *
 * @internal
 */
final class PossessiveBrackets
{
    /**
     * The shape (see AutoPossession::shape()) of each pattern asked about,
     * kept as long as its tree is: a rule asks at each group it would
     * report, and reading it walks the whole pattern.
     *
     * @var \WeakMap<NodeInterface, list<string>>|null
     */
    private static ?\WeakMap $shapes = null;

    /**
     * The repeats PCRE2 may make possessive in each pattern asked about,
     * kept as long as its tree is.
     *
     * @var \WeakMap<NodeInterface, array<int, true>>|null
     */
    private static ?\WeakMap $madePossessive = null;

    /**
     * Whether each pattern asked about holds an atomic group the JIT of
     * PCRE2 10.35 to 10.42 may misread (see RunInAtomicGroup), and whether a group repeated no time in it moves where a match may
     * start (see ZeroRepeatReading::movesTheStart()), kept as long as its
     * tree is: a rule asks at each group it would report. Whether its calls
     * run a repeat depends on the target, and the context keeps it.
     *
     * @var \WeakMap<NodeInterface, array{bool, bool}>|null
     */
    private static ?\WeakMap $readWhole = null;

    private function __construct() {}

    /**
     * Whether the pattern with the group taken out, its body standing where
     * the group stood, may be read otherwise by PCRE2's auto-possessification:
     * a character repeated before such a group stands in one of the two,
     * and the brackets that decide it differ (see
     * AutoPossession::groupDecides()), and the engine reads the group on
     * its way from the repeat to the group it may skip (see
     * AutoPossession::groupDecidesBesideARepeat()). "(?>)" in "/a(?>)b/" can
     * go, as can "(?:)" in "/a+(?:)(?>(?:b)?)a/", which stands outside the
     * atomic group, and in "/a+x(?>(?:)|b)a/", which the engine never
     * reaches from "a+". So may a pattern that, a group a repeat reads taken
     * out, holds a repeat PCRE2 may make possessive as if the byte 0xFF were
     * no word character (see AutoPossession::bracketsDecideBesideLastByte()),
     * or as if "\S" shared no character with "\h" or "\v" (see
     * AutoPossession::bracketsDecideBesideNonSpace()), or a property with
     * another (see AutoPossession::bracketsDecideBesideProperty()), or a group in a
     * pattern whose calls run a repeat (see
     * AutoPossession::repeatingPartsACallRuns()): PCRE2's JIT misses matches
     * of a repeat it makes possessive there, and how the whole pattern is
     * written decides which. "(?:)" in "/(a+(?:)c)x(?1)d/" stays, as does
     * "(?>)" in "/(?>)(a+b)c(?1)d/", which finds "abcabd" in "abcabcabd"
     * with the JIT where "/(a+b)c(?1)d/" finds nothing, from PCRE2 10.44.
     * For a target before 10.44 so does a group in a pattern that holds an
     * atomic group the JIT of 10.35 to 10.42 may misread, a group in it
     * taken out (see RunInAtomicGroup): "(?:)" in "/(?>b*+..+|(?:))b/" goes from 10.44 only. No group goes
     * from a pattern where a group repeated no time moves where a match may
     * start (see ZeroRepeatReading::movesTheStart()), with the JIT and
     * without: "/(?:)(?:x|.*){0}a/" finds "a" in "ba", where
     * "/(?:x|.*){0}a/" finds nothing.
     */
    public static function groupDecides(GroupNode $group, LintContext $context): bool
    {
        $pattern = $context->parents()[0] ?? $group;
        self::$shapes ??= new \WeakMap();

        // Taking a group out makes none the engine may skip: a pattern that
        // holds none has no such group for the brackets to decide. Each
        // reading lets the group go where it reads the two patterns alike.
        return ([] !== (self::$shapes[$pattern] ??= AutoPossession::shape($pattern, false))
            && AutoPossession::groupDecides($pattern, $group, $context->pattern->flags)
            && AutoPossession::groupDecidesBesideARepeat($pattern, $group, $context->pattern->flags))
            || self::besideAnItemReadApart($pattern, $context)
            || self::engineReadsWhole($pattern, $context);
    }

    /**
     * groupDecides() read where the engine reads: only the brackets PCRE2
     * reads on its way from a repeated character to a group it may skip
     * decide (see AutoPossession::groupDecidesBesideARepeat()). "(?:\\)" in
     * "/(?:\\)?define [a-z]++ (?:,x)*+ /" can go: the engine judges "\\?"
     * against the "d" after it and reads no further. A group of a pattern
     * whose calls run a repeat stays wherever it stands, as in
     * groupDecides(): "(?:a)" in "/(?:)(?:a)?(?<q>a+b)c(?&q)d/", which finds
     * "aabcabd" in "aabcaabcabd" with the JIT where
     * "/(?:)a?(?<q>a+b)c(?&q)d/" finds nothing, from PCRE2 10.39 to 10.50.
     * So does, for a target before 10.44, a group of a pattern that holds
     * an atomic group the JIT of 10.35 to 10.42 may misread: "(?:b)" in
     * "/(?>(?:b)*+..+|)b/", where that JIT finds "b" in "bbaa" without it.
     */
    public static function groupDecidesBesideARepeat(GroupNode $group, LintContext $context): bool
    {
        $pattern = $context->parents()[0] ?? $group;
        self::$shapes ??= new \WeakMap();

        return ([] !== (self::$shapes[$pattern] ??= AutoPossession::shape($pattern, false))
            && AutoPossession::groupDecidesBesideARepeat($pattern, $group, $context->pattern->flags))
            || self::besideAnItemReadApart($pattern, $context)
            || self::engineReadsWhole($pattern, $context);
    }

    /**
     * Whether a group repeated no time may be all that keeps a repeat before
     * it as written: PCRE2 compiles the group, "(?:a){0}", and stops there
     * on its way from a repeat to what it would make it possessive before.
     * "/^\w+(?:a){0}\p{Pc}$/u" finds "a_", "/^\w+\p{Pc}$/u" nothing, and
     * "/^a+(?:x){0}(?:b)?+a$/" finds "aa", "/^a+(?:b)?+a$/" nothing, with
     * and without the JIT, from PCRE2 10.39 to 10.50. A character repeated
     * no time, "a{0}", compiles to nothing. Read wider than for one group:
     * every group of a pattern that holds such a repeat stays.
     */
    public static function zeroRepeatDecides(QuantifierNode $repeat, LintContext $context): bool
    {
        if (!$repeat->node instanceof GroupNode) {
            return false;
        }

        $pattern = $context->parents()[0] ?? $repeat;

        return [] !== self::repeatsMadePossessive($repeat, $context) || self::besideAnItemReadApart($pattern, $context);
    }

    /**
     * Whether the quantifier that matches what an empty alternative does,
     * "a?" for "a|", may change which repeats PCRE2 makes possessive (see
     * AutoPossession::emptyAlternativeDecides()).
     *
     * @param bool $greedy whether that quantifier would run greedy
     */
    public static function emptyAlternativeDecides(AlternationNode $alternation, bool $greedy, LintContext $context): bool
    {
        return AutoPossession::emptyAlternativeDecides($context->parents()[0] ?? $alternation, $alternation, $greedy, $context->pattern->flags);
    }

    /**
     * The repeats of one character PCRE2 may make possessive in the pattern
     * the node stands in, by the offset each starts at: dropping one, or
     * fixing its count, gives back what PCRE2 took from the repeat before
     * it. "/[ab]{2,}a?(?:b){0,2}+a/" finds nothing in "aaa", where
     * "/[ab]{2,}(?:b){0,2}+a/" finds it.
     *
     * @return array<int, true>
     */
    public static function repeatsMadePossessive(NodeInterface $node, LintContext $context): array
    {
        $pattern = $context->parents()[0] ?? $node;
        self::$madePossessive ??= new \WeakMap();

        return self::$madePossessive[$pattern] ??= AutoPossession::repeatsBeforeSkippableGroups($pattern);
    }

    /**
     * Whether the pattern, a group a repeat reads taken out, holds a repeat
     * PCRE2 may make possessive as if the byte 0xFF were no word character
     * (see AutoPossession::bracketsDecideBesideLastByte()), or as if "\S"
     * shared no character with "\h" or "\v" (see
     * AutoPossession::bracketsDecideBesideNonSpace()), or a property with
     * another (see AutoPossession::bracketsDecideBesideProperty()).
     */
    private static function besideAnItemReadApart(NodeInterface $pattern, LintContext $context): bool
    {
        return AutoPossession::bracketsDecideBesideLastByte($pattern, $context->pattern->flags, $context->target->locale)
            || AutoPossession::bracketsDecideBesideNonSpace($pattern, $context->pattern->flags, $context->pattern->source, $context->target->locale)
            || AutoPossession::bracketsDecideBesideProperty($pattern, $context->pattern->flags, $context->pattern->source, $context->target);
    }

    /**
     * Whether the engine judged may read the pattern otherwise once any
     * group is out, wherever it stands: its calls run a repeat, a group
     * repeated no time in it moves where a match may start, or, before
     * PCRE2 10.44, it holds an atomic group the JIT may misread.
     */
    private static function engineReadsWhole(NodeInterface $pattern, LintContext $context): bool
    {
        self::$readWhole ??= new \WeakMap();
        [$atomic, $start] = self::$readWhole[$pattern] ??= [null !== RunInAtomicGroup::misread($pattern, $context->pattern->flags, groupsTaken: true), ZeroRepeatReading::movesTheStart($pattern)];

        return $start || $context->aCallRunsARepeat($pattern) || ($atomic && !$context->target->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched));
    }
}
