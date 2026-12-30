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
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * What the PCRE2 of a version may read otherwise in a rewrite than in the
 * pattern it is made from. The automata refuse such a pattern or such a
 * rewrite where they check it; it is asked here for a rewrite no one checks,
 * and for every one where a locale decides, which the automata do not read.
 *
 * @internal
 */
final class RewriteHazards
{
    /**
     * What stands before an option set inside the pattern. "\(?a" is a
     * bracket that may be missing, and a letter.
     */
    private const OPENS_OPTIONS = '(?<!\\\\)(?:\\\\\\\\)*+\(\?\^?[A-Za-z-]*';

    /**
     * An option of "a" set inside the pattern that leaves "\w" or "\s" to the
     * tables of the locale, "(?aW)" or "(?xa:". One that takes it off,
     * "(?i-a:", is held back too. "(?aD)" and "(?aT)" leave
     * them digits alone, which no locale moves, and PCRE2 reads the POSIX
     * classes "(?aP)" leaves them alike repeated or not.
     */
    private const SETS_AN_OPTION_OF_A = '/'.self::OPENS_OPTIONS.'a(?![DPT])/';

    /**
     * A type the tables of the locale may decide, or the start of a word, which
     * asserts one. PCRE2 compares a POSIX class with the repeat
     * beside it by the very characters it then reads.
     */
    private const HOLDS_A_TYPE_OF_THE_LOCALE = '/\\\\[wWsS]|\[\[:<:\]\]/';

    /**
     * What every locale reads alike: a digit, a dot, a character of ASCII, a
     * class of such characters, or all but one. Anything else may be a space
     * or a letter to some tables, "\h", "\v" and "\R" too: those of
     * ru_RU.CP866 call 0xA0 a letter, and "/(*UTF)x\h+\w/" finds nothing in
     * "x\u{A0}\u{A0}" there. Of the letters behind a backslash, those that
     * write one character of ASCII, and "\d".
     */
    private const READ_ALIKE_BY_EVERY_LOCALE = '/^(?:'.self::ASCII.'|\[(?!\^)(?:'.self::ASCII.')++|\[\^(?!\\\\d)(?:'.self::ASCII.')\])$/D';

    /**
     * "i" set inside the pattern. Under it, or under the flag, "k" and "s"
     * have a case past ASCII, and "i" under "(*TURKISH_CASING)". Once one of
     * them is repeated PCRE2 no longer tells from the tables what may come
     * first: "/(*UTF)(?:s)?\w/i" finds nothing in "é" under fr_FR.UTF-8,
     * where "/(*UTF)s?\w/i" finds it.
     */
    private const SETS_CASELESS = '/'.self::OPENS_OPTIONS.'i/';

    /**
     * One character of ASCII, or "\d". A class ends in one, its bracket.
     */
    private const ASCII = '[^\\\\\[\x80-\xFF]|\\\\[^bcg-mo-qsu-zA-Z0-9\x80-\xFF]';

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
     * a letter, "[aA]{2}", which the target's PCRE2 may look for in one case.
     * Whether it does depends on what stands around the repeat: "/\d{0}[aA]{2}/"
     * finds "aA" and "/^(?:xy|x)[aA]{2}/" finds "xAA", where "/[aA]{2}/" and
     * "/^(?:x(?:y)?)[aA]{2}/" do not.
     */
    public static function mayMissACase(RegexNode $original, RegexNode $rewritten, PcreTarget $target): bool
    {
        return null !== RepeatedCasePair::misread($rewritten, $target) || null !== RepeatedCasePair::misread($original, $target);
    }

    /**
     * Whether the rewrite repeats "\w", "\W", "\s" or "\S", or what a locale
     * may read as one of their characters beside one, where the tables of a
     * locale say what they match under UTF. Whether the repeat is misread
     * depends on what stands around it, so all of the pattern stays. Without
     * the JIT PCRE2 reads the first byte of each character there, and
     * "/(*NO_JIT)(*UTF)x\w+b/" finds nothing in "xéb" under a Latin-1 locale,
     * where "\w\w*" and "(?:\w)+" find it. No locale of macOS has "\d" read
     * so. PCRE2 also makes a repeat before or after such a type possessive by
     * the tables of the locale, which are not what it then reads the character
     * by. With the JIT too, "/(*UTF)x\h+\w/" finds nothing in
     * "x\u{A0}\u{A0}" where the tables call 0xA0 a letter, and "(?:\h)+" gives a
     * space back; without it, "/(*UTF)x[\s]+\S+/" finds nothing in "x \u{A0}"
     * where they call 0xA0 a space, nor "/(*UTF)x[éè]+\W+/" in "xéé" where they
     * call 0xE9 a letter.
     *
     * Or whether the rewrite holds such a type and a lookahead that is not
     * negative: from 10.43
     * PCRE2 looks for what a lookahead asserts by the tables of the locale,
     * unless a group stands around it or after it. "/(*UTF)(?:(?=\w))\S/" finds
     * nothing in "é" under fr_FR.ISO8859-1, where "/(*UTF)(?=\w)\S/" finds it.
     */
    public static function mayMoveUnderALocale(RegexNode $original, RegexNode $rewritten): bool
    {
        return self::readsWordsByTheLocale($original, (new FlagRewrites())->containsInlineFlags($original->pattern))
            && self::holdsWhatALocaleMoves($rewritten);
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
            || ($setsOption && self::keepsWordsToAscii($regex));
    }

    /**
     * Whether the pattern may set an option of "a" that keeps "\w" or "\s" to
     * ASCII.
     */
    public static function keepsWordsToAscii(RegexNode $regex): bool
    {
        return 1 === LibraryPcre::match(self::SETS_AN_OPTION_OF_A, $regex->source ?? '');
    }

    /**
     * Whether the pattern holds "\w", "\W", "\s", "\S" or the start of a
     * word, and a positive lookahead, or a repeat of one of them, of anything
     * else a locale may read otherwise, or of a letter with a case past ASCII.
     */
    private static function holdsWhatALocaleMoves(RegexNode $regex): bool
    {
        $source = $regex->source ?? '';
        if (1 !== LibraryPcre::match(self::HOLDS_A_TYPE_OF_THE_LOCALE, $source)) {
            return false;
        }

        $isCaseless = str_contains($regex->flags, 'i') || 1 === LibraryPcre::match(self::SETS_CASELESS, $source);
        $pending = [$regex->pattern];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof GroupNode && GroupType::LookaheadPositive === $node->type) {
                return true;
            }
            if ($node instanceof QuantifierNode && !$node->node instanceof GroupNode) {
                $repeated = substr($source, $node->node->getStartPosition(), $node->node->getEndPosition() - $node->node->getStartPosition());
                if (1 !== LibraryPcre::match(self::READ_ALIKE_BY_EVERY_LOCALE, $repeated) || ($isCaseless && 1 === LibraryPcre::match('/[iks]/i', $repeated))) {
                    return true;
                }
            }
            array_push($pending, ...$node->getChildren());
        }

        return false;
    }
}
