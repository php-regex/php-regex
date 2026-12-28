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

namespace PHPRegex\Optimizer;

use PHPRegex\Automata\Transform\AssertedFirstCharacter;
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\NewlineSequencePossession;
use PHPRegex\Automata\Transform\RepeatedCasePair;
use PHPRegex\Automata\Transform\RunInAtomicGroup;
use PHPRegex\Automata\Transform\VaryingLookbehind;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * What the PCRE2 of a version may read otherwise in a rewrite than in the
 * pattern it is made from. The automata refuse such a pattern or such a
 * rewrite where they check it; it is asked here for a rewrite no one checks.
 *
 * @internal
 */
final class RewriteHazards
{
    /**
     * An option of "a" set inside the pattern, "(?aW)" or "(?i-xa:": it
     * leaves a type to the tables of the locale.
     */
    private const SETS_AN_OPTION_OF_A = '/\(\?\^?[A-Za-z-]*a/';

    /**
     * What a class holds that the tables of the locale may decide.
     */
    private const HOLDS_A_TYPE_OF_THE_LOCALE = '/\\\\[wWsS]|\[:/';

    private function __construct() {}

    /**
     * Whether the rewrite may change which repeats PCRE2 makes possessive:
     * PCRE2 makes a character repeated before a possessive or atomic group
     * that may match nothing possessive, as if the group could not be
     * skipped, and the brackets decide which. "/a+(?:b)?+a/" finds nothing
     * in "aa", where "/a+b?+a/" finds it. Without "u", it makes a repeat of
     * the byte 0xFF possessive before "\w", and one of "\w" before that
     * byte, as if 0xFF were no word character: where the tables may hold it
     * in "\w", a rewrite of a pattern that holds such a repeat, or that
     * makes one, is checked. So is one of a pattern that holds, or comes to
     * hold, a repeat of "\h" or "\v" before "\S", or of "\S" before "\h",
     * "\v" or "\R", which PCRE2 makes possessive as if they shared no
     * character, where "\S" may take one of theirs: under C's tables
     * "/^\v+\S\z/", which the optimizer wrote for "/^(?:\v)+\S\z/", finds
     * nothing in "\x85\x85", where the pattern finds it. And so is one of a
     * pattern that holds, or comes to hold, a repeat of a property before
     * another one PCRE2 holds apart though the two share a character:
     * "/^\w+\p{Pc}$/u" finds nothing in "a_", "/^(?:\w)+\p{Pc}$/u" finds it.
     * So is one of a pattern that holds, or comes to hold, what the release
     * judged misreads: before PCRE2 10.44 a run in an atomic group, for
     * "/(?>(?:a|b)+c|)b/" finds nothing in "abc" and "/(?>[ab]+c|)b/" may
     * find "b" (see RunInAtomicGroup), and a lookbehind branch 10.43 and
     * 10.44 misread (see VaryingLookbehind).
     */
    public static function mayMoveAutoPossession(RegexNode $original, RegexNode $rewritten, PcreTarget $target): bool
    {
        if (null !== AutoPossession::repeatMadePossessiveBesideLastByte($original, $target) || null !== AutoPossession::repeatMadePossessiveBesideLastByte($rewritten, $target)
            || null !== AutoPossession::repeatMadePossessiveBesideNonSpace($original, $target) || null !== AutoPossession::repeatMadePossessiveBesideNonSpace($rewritten, $target)
            || null !== AutoPossession::repeatMadePossessiveBesideProperty($original, $target) || null !== AutoPossession::repeatMadePossessiveBesideProperty($rewritten, $target)
            || null !== NewlineSequencePossession::repeat($original) || null !== NewlineSequencePossession::repeat($rewritten)) {
            return true;
        }

        $runsMisread = !$target->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched);
        foreach ([$original, $rewritten] as $regex) {
            if (null !== VaryingLookbehind::misread($regex, $target) || ($runsMisread && null !== RunInAtomicGroup::misread($regex->pattern, $regex->flags))) {
                return true;
            }
        }

        return (null !== AutoPossession::repeatBeforeSkippableGroup($original->pattern) || null !== AutoPossession::repeatBeforeSkippableGroup($rewritten->pattern))
            && AutoPossession::shape($original->pattern, false) !== AutoPossession::shape($rewritten->pattern, false);
    }

    /**
     * Whether PCRE2 may look for a character a lookahead asserts in the
     * wrong place in the pattern, or in its rewrite, each as it is written:
     * an item repeated zero times is part of it. "/(?=a)x{0}A/i" finds
     * nothing in "a", where "/(?=a)A/i" finds it, and "/(?=a|A)x{0}A/" finds
     * "A", where "/(?=[aA])x{0}A/" finds nothing. Where neither is misread,
     * both find what they say. A lookahead is spelled "(?=", "(?*" or as a
     * verb.
     */
    public static function mayMissAnAssertedCharacter(RegexNode $original, RegexNode $rewritten, PcreTarget $target): bool
    {
        $source = $original->source ?? '';
        if (!str_contains($source, '(?=') && !str_contains($source, '(?*') && !str_contains($source, '(*')) {
            return false;
        }

        return null !== AssertedFirstCharacter::lookahead($original, $target)
            || null !== AssertedFirstCharacter::lookahead($rewritten, $target);
    }

    /**
     * Whether the pattern or the rewrite repeats a class of the two cases of
     * a letter, "[aA]{2}", which the target's PCRE2 may look for in one case,
     * and the two do not hold the same such classes, repeated or not, and as
     * many items repeated zero times: "/(?:a|A)+[aA]{2}/" finds "aAA" and
     * "/\d{0}[aA]{2}/" finds "aA", where "/[aA]+[aA]{2}/" and "/[aA]{2}/" do
     * not.
     */
    public static function mayMissACase(RegexNode $original, RegexNode $rewritten, PcreTarget $target): bool
    {
        if (null === RepeatedCasePair::misread($rewritten, $target) && null === RepeatedCasePair::misread($original, $target)) {
            return false;
        }

        return RepeatedCasePair::classes($original, $target) !== RepeatedCasePair::classes($rewritten, $target)
            || self::itemsRepeatedZeroTimes($original) !== self::itemsRepeatedZeroTimes($rewritten);
    }

    /**
     * Whether the rewrite repeats "\w", "\W", "\s" or "\S" otherwise than the
     * pattern does, where the tables of a locale say what they match under
     * UTF: without the JIT PCRE2 reads the first byte of each character there,
     * and "/(*NO_JIT)(*UTF)x\w+b/" finds nothing in "xéb" under a Latin-1
     * locale, where "\w\w*" and "(?:\w)+" find it. No locale of macOS has
     * "\d" read so. A class that holds one is compared too: PCRE2 makes its
     * repeat possessive before "\S" by Unicode, and "/(*UTF)x[\s]+\S+/" finds
     * nothing in "x \u{A0}", where "(?:[\s])+" gives a space back.
     */
    public static function mayMisreadARepeat(RegexNode $original, RegexNode $rewritten): bool
    {
        return self::readsWordsByTheLocale($original, (new FlagRewrites())->containsInlineFlags($original->pattern))
            && self::repeatedTypes($original) !== self::repeatedTypes($rewritten);
    }

    /**
     * Whether the tables of a locale, and no property, may say what "\w"
     * matches under UTF: with "(*UTF)" alone, or where an option of "a" is
     * set.
     */
    public static function readsWordsByTheLocale(RegexNode $regex, bool $setsOption): bool
    {
        $source = $regex->source ?? '';
        if (!str_contains($regex->flags, 'u') && !StartOptions::turnUtfOn($source)) {
            return false;
        }

        return (!str_contains($regex->flags, 'u') && !\in_array('UCP', StartOptions::items($source), true))
            || ($setsOption && 1 === LibraryPcre::match(self::SETS_AN_OPTION_OF_A, $source));
    }

    /**
     * How many times each repeat of "\w", "\W", "\s" and "\S", or of a class
     * that holds one or a POSIX class, stands in the pattern.
     *
     * @return array<string, positive-int>
     */
    private static function repeatedTypes(RegexNode $regex): array
    {
        $types = [];
        $pending = [$regex->pattern];
        while (null !== $node = array_pop($pending)) {
            $repeated = match (true) {
                !$node instanceof QuantifierNode => null,
                $node->node instanceof CharTypeNode && \in_array($node->node->value, ['w', 'W', 's', 'S'], true) => $node->node->value,
                $node->node instanceof CharClassNode => substr($regex->source ?? '', $node->node->getStartPosition(), $node->node->getEndPosition() - $node->node->getStartPosition()),
                default => null,
            };
            if ($node instanceof QuantifierNode && null !== $repeated && (1 === \strlen($repeated) || 1 === LibraryPcre::match(self::HOLDS_A_TYPE_OF_THE_LOCALE, $repeated))) {
                $repeat = $repeated.$node->quantifier.$node->type->value;
                $types[$repeat] = ($types[$repeat] ?? 0) + 1;
            }
            array_push($pending, ...$node->getChildren());
        }
        ksort($types);

        return $types;
    }

    private static function itemsRepeatedZeroTimes(RegexNode $regex): int
    {
        $count = 0;
        $pending = [$regex->pattern];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof QuantifierNode && 0 === ($node->bounds->max ?? null)) {
                $count++;
            }
            array_push($pending, ...$node->getChildren());
        }

        return $count;
    }
}
