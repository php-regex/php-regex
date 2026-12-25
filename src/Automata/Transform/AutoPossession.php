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

use PHPRegex\Automata\Solver\RewriteSites;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;

/**
 * Where PCRE2 makes a repeat possessive that the pattern does not: a
 * character repeated before a group the engine may skip, which an atomic
 * group or a possessive repeat holds, is made possessive as if the group
 * could not be skipped. "/a+(?:b)?+a/" and "/a+(?>(?:b)?)a/" find nothing
 * in "aa", where "/a+(?:b)?a/" finds "aa", with and without the JIT, from
 * PCRE2 10.34 to 10.50; "(*NO_AUTO_POSSESS)" brings the match back. A repeat
 * the pattern writes as a group, "(?:a)+", is never made possessive, and
 * "b?+" is skipped as it should be: the brackets decide, which the normal
 * form leaves out.
 *
 * @internal
 */
final class AutoPossession
{
    /**
     * The groups read as their body on the way from a repeat to what
     * follows it. Nothing past the end of an atomic one gives back into
     * it: what follows the repeat is read no further.
     */
    private const READ_THROUGH = [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named, GroupType::InlineFlags, GroupType::BranchReset, GroupType::Atomic];

    /**
     * The escapes of a character type PCRE2 reads as sharing no character
     * with "\S": by the escape a repeat is of, each escape after it that
     * the repeat is made possessive before, and the one of the two that is
     * not "\S", whose characters "\S" may take (see sharedWithNonSpace()).
     * "\R" repeated before "\S" is read as written.
     */
    private const BESIDE_NON_SPACE = [
        'S' => ['h' => 'h', 'v' => 'v', 'R' => 'R'],
        'h' => ['S' => 'h'],
        'v' => ['S' => 'v'],
    ];

    /**
     * The pairs of properties PCRE2's table holds apart though they share a
     * character, each by its name (see nameOf()), whichever is repeated: it
     * reads the word characters as the letters, the digits and "_", the
     * last in no category, and none of the marks and connectors "\w" takes
     * from PCRE2 10.43; it knows no format character among the spaces,
     * where U+180E is one; and it finds no digit where no letter with a
     * case is, which CASED_CATEGORIES may stand for.
     */
    private const PROPERTIES_HELD_APART = [
        '\p:xwd' => ['\p:m' => true, '\p:mn' => true, '\p:pc' => true],
        '\p:xsp' => ['\p:cf' => true],
        '\p:xps' => ['\p:cf' => true],
        '\p:xan' => ['\P:l&' => true, '\P:lc' => true],
    ];

    /**
     * The refused categories of letters with a case: PCRE2 reads each as
     * "\P{L&}" where the case of letters is ignored, from 10.45, and as
     * written elsewhere, where "/^\p{Xan}+\P{Lu}$/u" finds "11".
     */
    private const CASED_CATEGORIES = ['\P:lu' => true, '\P:ll' => true, '\P:lt' => true];

    /**
     * The types that read a property under UCP and may be held apart from
     * another.
     */
    private const PROPERTY_OF_A_TYPE = ['w' => '\p:xwd', 's' => '\p:xsp', 'D' => '\P:nd'];

    /**
     * The particular categories, each between two spaces.
     */
    private const PARTICULAR_CATEGORIES = ' cc cf cn co cs ll lm lo lt lu mc me mn nd nl no pc pd pe pf pi po ps sc sk sm so zl zp zs ';

    /**
     * The names that stand for neither a category, a script nor a binary
     * property, each between two spaces.
     */
    private const OTHER_NAMES = ' any l& lc xan xps xsp xuc xwd ';

    /**
     * Whether each pattern asked about holds a repeat PCRE2 may make
     * possessive as if the byte 0xFF were no word character, each group a
     * repeat reads taken out, whatever the tables, kept as long as its tree
     * is: a rule asks at each group it would report, and reading it walks
     * the whole pattern.
     *
     * @var \WeakMap<NodeInterface, bool>|null
     */
    private static ?\WeakMap $besideLastByte = null;

    /**
     * For each pattern asked about, whatever the tables: the escapes of
     * sharedWithNonSpace() that would make PCRE2 read one of its repeats as
     * if "\S" shared no character with "\h" or "\v", each group a repeat
     * reads taken out, and whether an option names "\s" ASCII, read only
     * where there is such a repeat; then the source last asked about, and
     * the answer for each of its flags and locales. Kept as long as its tree
     * is: a rule asks at each group it would report, and reading it walks
     * the whole pattern.
     *
     * @var \WeakMap<NodeInterface, array{array<string, string>, bool, string|null, array<string, bool>}>|null
     */
    private static ?\WeakMap $besideNonSpace = null;

    /**
     * For each pattern asked about, the names of the pairs PCRE2 may hold
     * apart though they share a character, whatever the options and the
     * release (see repeatsBesideProperty()), each group a repeat reads taken
     * out, and whether an option ignores the case of letters, read only
     * where there is such a pair; then the source last asked about, and the
     * answer for each of its flags and of what the release reads. Kept as
     * long as its tree is: a rule asks at each group it would report, and
     * reading it walks the whole pattern.
     *
     * @var \WeakMap<NodeInterface, array{list<array{string, string}>, bool, string|null, array<string, bool>}>|null
     */
    private static ?\WeakMap $besideProperty = null;

    /**
     * The nodes of each pattern asked about that stand in a part a call
     * runs that repeats (see repeatingPartsACallRuns()), kept as long as its
     * tree is: a rule asks at each group it would report.
     *
     * @var \WeakMap<NodeInterface, \WeakMap<NodeInterface, true>>|null
     */
    private static ?\WeakMap $whereACallRunsARepeat = null;

    /**
     * The first atomic group or possessive repeat of a group that may match
     * nothing and that a character repeated some number of times precedes,
     * or null. Every possessive repeat of a group from zero counts, "*+"
     * too, which PCRE2 compiles otherwise and reads as written today. A
     * group counted is compiled once per round, so that the repeat of one
     * round precedes the group that opens the next, wherever the two stand
     * in it: "/(?:(?>(?:b)?)a+){2}/" finds nothing in "aa", where
     * "/(?:(?>b?)a+){2}/" finds it, with and without the JIT, from PCRE2
     * 10.39 to 10.50.
     *
     * @param GroupNode|null      $unwrapped a group read as its body, as if it
     *                                       were taken out
     * @param QuantifierType|null $lazy      how a repeat that runs lazy is written,
     *                                       which is not counted (see lazySpelling());
     *                                       null to count every repeat
     */
    public static function repeatBeforeSkippableGroup(NodeInterface $pattern, ?GroupNode $unwrapped = null, ?QuantifierType $lazy = null): ?NodeInterface
    {
        $firstRepeatEnd = null;
        $skippable = [];
        foreach (self::nodes($pattern, $unwrapped) as $node) {
            if ($node instanceof QuantifierNode && !self::groupLike(null !== $unwrapped && $node->node === $unwrapped ? $unwrapped->child : $node->node) && self::counts($node, $lazy)) {
                $firstRepeatEnd = min($firstRepeatEnd ?? $node->getEndPosition(), $node->getEndPosition());
            }

            if (self::skippable($node, $unwrapped)) {
                $skippable[] = $node;
            }
        }

        foreach ($skippable as $node) {
            if (null !== $firstRepeatEnd && $firstRepeatEnd <= $node->getStartPosition()) {
                return $node;
            }
        }

        $ancestors = null;
        foreach ($skippable as $node) {
            if ([] !== self::repeatsOfItsRounds($node, $ancestors ??= self::ancestors($pattern), $unwrapped, $lazy)) {
                return $node;
            }
        }

        return null;
    }

    /**
     * The repeats of one character PCRE2 may make possessive, by the offset
     * each starts at: those that end before an atomic group or a possessive
     * repeat of a group that may match nothing, and those a counted group
     * holds with one, which each round compiles before the next. Such a
     * repeat runs as written where its possessive spelling gives nothing
     * back.
     *
     * @return array<int, true>
     */
    public static function repeatsBeforeSkippableGroups(NodeInterface $pattern): array
    {
        $skippable = [];
        $repeats = [];
        foreach (self::nodes($pattern) as $node) {
            if ($node instanceof QuantifierNode && !self::groupLike($node->node) && self::repeatsSomeNumberOfTimes($node)) {
                $repeats[$node->getStartPosition()] = $node->getEndPosition();
            }

            if (self::skippable($node)) {
                $skippable[] = $node;
            }
        }

        $last = end($skippable);
        if (false === $last) {
            return [];
        }

        $lastSkippableStart = $last->getStartPosition();
        $made = array_fill_keys(array_keys(array_filter($repeats, static fn (int $end): bool => $end <= $lastSkippableStart)), true);
        $ancestors = self::ancestors($pattern);
        foreach ($skippable as $node) {
            foreach (self::repeatsOfItsRounds($node, $ancestors) as $repeat) {
                $made[$repeat->getStartPosition()] = true;
            }
        }

        return $made;
    }

    /**
     * The repeat PCRE2 may make possessive as if the byte 0xFF were no word
     * character, or null. Without "u", PCRE2 makes a repeat of that byte
     * possessive before "\w", and a repeat of "\w" before that byte, lazy
     * ones too, whatever the tables say: under fr_FR.ISO8859-1, where "\w"
     * takes 0xFF, "/\xFF+\w/" finds nothing in "\xFF\xFF" and "/\w+\xFF/"
     * nothing in "a\xFF\xFF", where "/(?:\xFF)+\w/", "/\xFF+[\w]/" and
     * "/[\w]+\xFF/" find them, with and without the JIT, in PCRE2 10.49.
     * None is found where the target names a locale whose tables leave 0xFF
     * out of "\w"; one that names no locale but C may run under any.
     *
     * Read wider than the engine reads it: a repeat, some number of times
     * and not possessive, of a character or a class that names the byte, or
     * U+0178, which folds to it under UTF, with "\w" outside a class
     * anywhere after it, or of "\w" with such a character or class anywhere
     * after it. A group counted twice or more is written once per round, so
     * that the repeat stands before the next round too: under
     * fr_FR.ISO8859-1 "/(?:\w\xFF+){2}/" finds nothing in "a\xFF\xFF\xFF",
     * where "/(?:\w(?:\xFF)+){2}/" finds it, and such a group around the
     * repeat is read whole. The repeat named is the nearest before what
     * PCRE2 reads it against.
     */
    public static function repeatMadePossessiveBesideLastByte(RegexNode $regex, PcreTarget $target): ?QuantifierNode
    {
        return self::mayReadLastByteAsNoWord($regex->flags, $target->locale) ? self::repeatBesideLastByte($regex->pattern) : null;
    }

    /**
     * Whether taking a group out of the pattern, its body standing where it
     * stood, may change which repeats PCRE2 makes possessive as if the byte
     * 0xFF were no word character: the pattern holds such a repeat (see
     * repeatMadePossessiveBesideLastByte()), each group a repeat reads taken
     * out, and the brackets of any group may decide it. The engine never
     * makes a repeat written as a group possessive, and stops a lazy repeat
     * at the end of a group: under fr_FR.ISO8859-1 "/(?:\xFF)+\w/" finds
     * "\xFF\xFF" where "/\xFF+\w/" finds nothing, and so does
     * "/\xFF+?(?:)\w/" where "/\xFF+?\w/" does not, with and without the
     * JIT, in PCRE2 10.49. Read wider than for one group: "(?:a)" in
     * "/(?:\xFF)+\w(?:a)/" is kept as well.
     *
     * @param string      $flags  the flags of the pattern
     * @param string|null $locale the LC_CTYPE locale it runs under, "C" or
     *                            null where any may be
     */
    public static function bracketsDecideBesideLastByte(NodeInterface $pattern, string $flags, ?string $locale): bool
    {
        self::$besideLastByte ??= new \WeakMap();

        return self::mayReadLastByteAsNoWord($flags, $locale ?? CharacterTables::BUILT_IN)
            && (self::$besideLastByte[$pattern] ??= null !== self::repeatBesideLastByte($pattern, true));
    }

    /**
     * Whether PCRE2 may read the pattern, spliced into a larger one, against
     * what stands around it as if the byte 0xFF were no word character: it
     * holds "\w" outside a class, or a node that may read that byte, which
     * a repeat around it may be made possessive before, or which, repeated,
     * may be made possessive before what follows. Read alone, "[\w]+" and
     * "\w+" run alike, yet under fr_FR.ISO8859-1
     * "/(?P<a>[\w]+)(?P<b>\xFF)/" finds "a\xFF\xFF" where
     * "/(?P<a>\w+)(?P<b>\xFF)/" finds nothing, with and without the JIT, in
     * PCRE2 10.49. None is found under "u", or where the target names a
     * locale whose tables leave 0xFF out of "\w".
     */
    public static function meetsLastByteWhereSpliced(RegexNode $regex, PcreTarget $target): bool
    {
        if (!self::mayReadLastByteAsNoWord($regex->flags, $target->locale)) {
            return false;
        }

        $pending = [$regex->pattern];
        while (null !== $node = array_pop($pending)) {
            if (self::word($node) || self::lastByte($node)) {
                return true;
            }

            // PCRE2 reads a class whole: "[\w]" is no "\w" to it.
            if (!self::isClass($node)) {
                array_push($pending, ...$node->getChildren());
            }
        }

        return false;
    }

    /**
     * The repeat PCRE2 may make possessive as if "\S" shared no character
     * with "\h" or "\v", or null. PCRE2 makes a repeat of "\h" or "\v"
     * possessive before "\S", and a repeat of "\S" before "\h", "\v" or
     * "\R", lazy ones too, yet "\S" takes each byte the tables leave out of
     * "\s": C's leave out 0x85, which "\v" and "\R" take, and 0xA0, which
     * "\h" takes. "/^\v+\S\z/" finds nothing in "\x85\x85" and
     * "/^\S+\h\z/" nothing in "a\xA0", where "/^(?:\v)+\S\z/" and
     * "/^[\S]+\h\z/" find them, with and without the JIT, from PCRE2 10.39
     * to 10.50. Under UTF without UCP "\S" takes the characters of "\h" and
     * "\v" past 0xFF too, U+1680 and U+2028 among them. None is found under
     * UCP, where "\s" takes every character of "\h" and "\v", unless an
     * option names "\s" ASCII; nor where the target names a locale whose
     * tables hold the byte in "\s".
     *
     * Read wider than the engine reads it (see beside()): the repeat, some
     * number of times and not possessive, of the escape, with the other one
     * outside a class where PCRE2 may read it from the repeat, every repeat
     * of a group that may run twice read again. The repeat named is the
     * first the pattern writes.
     */
    public static function repeatMadePossessiveBesideNonSpace(RegexNode $regex, PcreTarget $target): ?QuantifierNode
    {
        $shared = null;
        foreach (self::repeatsBesideNonSpace($regex->pattern) as [$repeat, $shares]) {
            $shared ??= self::sharedWithNonSpace($regex->flags, $regex->source ?? '', self::namesAsciiSpace($regex->pattern), $target->locale);
            if ([] !== array_intersect_key($shares, $shared)) {
                return $repeat;
            }
        }

        return null;
    }

    /**
     * Whether taking a group out of the pattern, its body standing where it
     * stood, may change which repeats PCRE2 makes possessive as if "\S"
     * shared no character with "\h" or "\v": the pattern holds such a
     * repeat (see repeatMadePossessiveBesideNonSpace()), each group a repeat
     * reads taken out, and the brackets of any group may decide it. The
     * engine never makes a repeat written as a group possessive, and stops a
     * lazy repeat at the end of a group: under C's tables "/^(?:\v)+\S\z/"
     * finds "\x85\x85" where "/^\v+\S\z/" finds nothing, and so does
     * "/^\v+?(?:)\S\z/" where "/^\v+?\S\z/" does not, with and without the
     * JIT, from PCRE2 10.39 to 10.50. Read wider than for one group: "(?:a)"
     * in "/^(?:\v)+\S(?:a)/" is kept as well.
     *
     * @param string      $flags  the flags of the pattern
     * @param string      $source the pattern as written, whose opening options
     *                            may turn UTF or UCP on
     * @param string|null $locale the LC_CTYPE locale it runs under, "C" or
     *                            null where any may be
     */
    public static function bracketsDecideBesideNonSpace(NodeInterface $pattern, string $flags, string $source, ?string $locale): bool
    {
        self::$besideNonSpace ??= new \WeakMap();
        [$shares, $asciiSpace, $readFor, $decided] = self::$besideNonSpace[$pattern] ??= [...self::besideNonSpace($pattern), null, []];
        if ([] === $shares) {
            return false;
        }

        // Each answer holds for the source it was read for: reading the
        // options it opens with again for each group would take the square
        // of their number.
        $locale ??= CharacterTables::BUILT_IN;
        $asked = $flags."\0".$locale;
        if ($readFor !== $source || !isset($decided[$asked])) {
            $decided = $readFor === $source ? $decided : [];
            $decided[$asked] = [] !== array_intersect_key($shares, self::sharedWithNonSpace($flags, $source, $asciiSpace, $locale));
            self::$besideNonSpace[$pattern] = [$shares, $asciiSpace, $source, $decided];
        }

        return $decided[$asked];
    }

    /**
     * Whether PCRE2 may read the pattern, spliced into a larger one, against
     * what stands around it as if "\S" shared no character with "\h" or
     * "\v" (see repeatMadePossessiveBesideNonSpace()): outside a class, it
     * starts with "\S" where the tables leave either byte out of "\s", or
     * with "\h", "\v" or "\R" where they leave out the byte it shares with
     * "\S", or it may end with a repeat of one of them. Read alone,
     * "[\S]+" and "\S+" run alike, yet "/(?P<a>[\S]+)(?P<b>\h)/" finds
     * "a\xA0" where "/(?P<a>\S+)(?P<b>\h)/" finds nothing, with and without
     * the JIT, from PCRE2 10.39 to 10.50.
     *
     * Each starts the pattern where nothing before it must take a
     * character, and a repeat ends it where nothing after it must. PCRE2
     * reads "\S" no further than an item that may start with an ASCII
     * letter, digit or punctuation mark, which no table holds in "\s":
     * "[0-9]?\v" and "\d?\v" meet nothing. A pattern that may match nothing, which PCRE2
     * reads past, meets the text around it by how it is written (see
     * NewlineSequencePossession::meetApartWhereSpliced()).
     */
    public static function meetsNonSpaceWhereSpliced(RegexNode $regex, PcreTarget $target): bool
    {
        $shared = self::sharedWithNonSpace($regex->flags, $regex->source ?? '', self::namesAsciiSpace($regex->pattern), $target->locale);
        if ([] === $shared) {
            return false;
        }

        foreach (self::repeatsThatMayEndIt($regex->pattern) as $repeat) {
            $repeated = $repeat->node;
            if ($repeated instanceof CharTypeNode && isset(self::BESIDE_NON_SPACE[$repeated->value]) && ('S' === $repeated->value || isset($shared[$repeated->value]))
                && QuantifierType::Possessive !== $repeat->type && self::repeatsSomeNumberOfTimes($repeat)) {
                return true;
            }
        }

        // An item "\S" takes a character of whatever the tables stops the
        // reading of "\h", "\v" and "\R" from the start, not of "\S".
        $fromTheStart = self::itemsReadFromItsStart($regex->pattern);

        return isset($fromTheStart['S'])
            || ([] !== array_intersect_key($shared, $fromTheStart)
                && [] !== array_intersect_key($shared, self::itemsReadFromItsStart($regex->pattern, CharSetAnalyzer::forRegex($regex, true)->inForce($regex->pattern))));
    }

    /**
     * The repeat PCRE2 may make possessive as if a property shared no
     * character with the item after it, where they share one, or null.
     * PCRE2 looks two properties up in a table, "\w", "\s" and "\D" among
     * them under UCP, and compares "\w" with a character by what the table
     * holds of it. The table holds apart "\w" and "\p{M}", "\p{Mn}",
     * "\p{Pc}", a mark or a connector written out; "\s" and "\p{Cf}";
     * "\p{Xan}" and "\P{L&}", which "\P{Lu}" is under i from 10.45; two
     * scripts, whose extensions share
     * characters; and, before 10.50, two refused properties of one kind,
     * "\P{L}" and "\P{N}". "/^\w+\p{Pc}$/u" finds nothing in "a_", where
     * "/^(?:\w)+\p{Pc}$/u" and "/^\w+[\p{Pc}]$/u" find it, with and without
     * the JIT, from PCRE2 10.35 to 10.50. A class that holds a property is
     * compared with nothing, but one of a single character is read as that
     * character.
     *
     * Read wider than the engine reads it (see beside()): any item PCRE2
     * may read from the repeat counts, where it asks of every one; a script,
     * a binary property and a Bidi class are not told apart, where only two
     * scripts are compared; "\w" counts for the marks before 10.43; and an
     * option that ignores the case of letters counts wherever it stands.
     */
    public static function repeatMadePossessiveBesideProperty(RegexNode $regex, PcreTarget $target): ?QuantifierNode
    {
        $repeats = self::repeatsBesideProperty($regex->pattern);
        if ([] === $repeats) {
            return null;
        }

        $ucp = self::readsUcp($regex->flags, $regex->source ?? '');
        $refusedApart = self::holdsRefusedPropertiesApart($target);
        $casedAlike = self::readsCasedCategoriesAlike($target) && self::mayIgnoreCase($regex->flags, self::namesCaseless($regex->pattern));
        foreach ($repeats as [$repeat, $pairs]) {
            if (self::holdsAPairApart($pairs, $ucp, $refusedApart, $casedAlike)) {
                return $repeat;
            }
        }

        return null;
    }

    /**
     * Whether taking a group out of the pattern, its body standing where it
     * stood, may change which repeats PCRE2 makes possessive as if a
     * property shared no character with another: the pattern holds such a
     * repeat (see repeatMadePossessiveBesideProperty()), each group a repeat
     * reads taken out, and the brackets of any group may decide it, as in
     * bracketsDecideBesideNonSpace().
     *
     * @param string          $flags  the flags of the pattern
     * @param string          $source the pattern as written, whose opening options may turn UCP on
     * @param PcreTarget|null $target the PCRE2 it runs on, null where any may be
     */
    public static function bracketsDecideBesideProperty(NodeInterface $pattern, string $flags, string $source, ?PcreTarget $target): bool
    {
        self::$besideProperty ??= new \WeakMap();
        [$pairs, $caseless, $readFor, $decided] = self::$besideProperty[$pattern] ??= [...self::besideProperty($pattern), null, []];
        if ([] === $pairs) {
            return false;
        }

        // Judging the pairs again for each group would take the square of
        // their number.
        $refusedApart = self::holdsRefusedPropertiesApart($target);
        $casedAlike = self::readsCasedCategoriesAlike($target);
        $asked = $flags.($refusedApart ? "\0refused" : '').($casedAlike ? "\0cased" : '');
        if ($readFor !== $source || !isset($decided[$asked])) {
            $decided = $readFor === $source ? $decided : [];
            $decided[$asked] = self::holdsAPairApart($pairs, self::readsUcp($flags, $source), $refusedApart, $casedAlike && self::mayIgnoreCase($flags, $caseless));
            self::$besideProperty[$pattern] = [$pairs, $caseless, $source, $decided];
        }

        return $decided[$asked];
    }

    /**
     * Whether two patterns, spliced into a larger one, may meet a property
     * of the text around them otherwise (see
     * repeatMadePossessiveBesideProperty()): one of them starts with an item
     * PCRE2 may hold apart from another, or ends with a repeat of one, and
     * their ends there are written apart. "[\w]+" and "\w+" read alike
     * alone, yet "/^(?P<a>[\w]+)(?P<b>\p{Pc})$/u" finds "a_" where
     * "/^(?P<a>\w+)(?P<b>\p{Pc})$/u" finds nothing. A repeat is made
     * possessive where it is held apart from every item that may follow:
     * "\w?\S" and "[\w]?\S" read alike, as PCRE2 finds that "\S" takes the
     * marks and the connectors. A part that may match nothing, "\d*" between
     * "\p{Pc}+" and "\w", is read past, and
     * NewlineSequencePossession::meetApartWhereSpliced() compares those.
     */
    public static function meetPropertyApartWhereSpliced(RegexNode $left, RegexNode $right, PcreTarget $target): bool
    {
        $starts = false;
        $ends = false;
        foreach ([$left, $right] as $regex) {
            $ucp = self::readsUcp($regex->flags, $regex->source ?? '');
            $refusedApart = self::holdsRefusedPropertiesApart($target);
            $casedAlike = self::readsCasedCategoriesAlike($target) && self::mayIgnoreCase($regex->flags, self::namesCaseless($regex->pattern));
            $names = self::itemsReadFromItsStart($regex->pattern);
            if ($ucp && isset($names['S'])) {
                $names = array_diff_key($names, ['w' => true, '\p:xwd' => true] + self::PROPERTIES_HELD_APART['\p:xwd']);
            }

            foreach ($names as $name) {
                $starts = $starts || self::mayBeHeldApart($name, $ucp, $refusedApart, $casedAlike);
            }

            foreach (self::repeatsThatMayEndIt($regex->pattern) as $repeat) {
                $name = QuantifierType::Possessive !== $repeat->type && self::repeatsSomeNumberOfTimes($repeat) ? self::nameOf($repeat->node) : null;
                $ends = $ends || (null !== $name && self::mayBeHeldApart($name, $ucp, $refusedApart, $casedAlike));
            }
        }

        return ($starts && NewlineSequencePossession::end($left, true) !== NewlineSequencePossession::end($right, true))
            || ($ends && NewlineSequencePossession::end($left, false) !== NewlineSequencePossession::end($right, false));
    }

    /**
     * What decides which repeats PCRE2 makes possessive and the normal form
     * does not say: whether each repeat is written as a group, and the
     * brackets of each atomic group or possessive repeat of a group that may
     * match nothing. Empty for a pattern without such a group, where no
     * repeat is made possessive past what it can give back, unless the
     * pattern is spliced into a larger one, which may hold the group: there
     * "(?:a)+" and "a+" stand apart before a "(?:b)?+" of the rest.
     *
     * @return list<string> whether each repeat is written as a group, one
     *                      digit each, then the brackets of each such group
     */
    public static function shape(NodeInterface $pattern, bool $spliced): array
    {
        return self::shapeOf($pattern, $spliced);
    }

    /**
     * Whether taking the group out, its body standing where it stood, may
     * change which repeats PCRE2 makes possessive: a character repeated
     * before an atomic group or a possessive repeat of a group that may
     * match nothing stands in the pattern with or without it, and the
     * brackets that decide it differ: the shape (see shape()) of the
     * pattern with the group taken out, its body standing where it stood,
     * is not the pattern's. "(?:b)" in "/a+(?:b)?+a/", "(?:a)" in
     * "/(?:a)+(?:b)?+a/" and "(?:)" in "/a+(?>(?:)|b)a/" stay; "(?>)" in
     * "/a(?>)b/", with no repeat before it, can go. A repeat that runs lazy
     * does not count (see lazySpelling()): "(?:b)" in "/a+?(?:b)?+a/" can
     * go.
     *
     * @param string $flags the flags of the pattern
     */
    public static function groupDecides(NodeInterface $pattern, GroupNode $group, string $flags): bool
    {
        return self::decides($pattern, $group, self::lazySpelling($pattern, $flags));
    }

    /**
     * groupDecides() read where the engine reads: PCRE2 judges a repeated
     * character against what stands after it, no further than the first
     * item that must take a character, and a group it never reaches on the
     * way decides nothing. The group stays where a repeat stands beside a
     * group the engine may skip (see beside()) and the brackets of the
     * group are read for that repeat: they are the repeat's own, as "(?:a)"
     * in "/(?:a)+(?:b)?+a/", or they stand where the engine reads from the
     * repeat, as "(?:b)" in "/a+(?:b)?+a/" and in "/a+(?:b)?(?>(?:c)?)a/".
     * It can go once a character that must be there parts it from the
     * repeat, or the repeat from the group the engine may skip: "(?:b)" in
     * "/a+x(?:b)?+a/", "(?:a)" in "/(?:a)+x(?:b)?+a/" and "(?:\\)" in
     * "/(?:\\)?define [a-z]++ (?:,x)*+ /" match alike with and without
     * their brackets, with and without the JIT, from PCRE2 10.39 to 10.50.
     *
     * A repeat that runs lazy does not count, as for groupDecides(). A
     * pattern that holds a call is read whole, every repeat counted, as
     * before: PCRE2's JIT misses matches of a repeat made possessive inside
     * a group a call runs, "/(a+b)c(?1)d/" none in "abcabcabd" where
     * "/((?:a)+b)c(?1)d/" finds "abcabd".
     *
     * @param string $flags the flags of the pattern
     */
    public static function groupDecidesBesideARepeat(NodeInterface $pattern, GroupNode $group, string $flags): bool
    {
        $lazy = self::lazySpelling($pattern, $flags);
        $ancestors = self::ancestors($pattern);
        $above = $ancestors[$group];
        $own = end($above);
        // The repeat taking the group out makes: a character where a group
        // was repeated.
        $made = $own instanceof QuantifierNode && !self::groupLike($group->child) ? $own : null;
        $repeats = [];
        $skippable = [];
        foreach (self::nodes($pattern) as $node) {
            if ($node instanceof SubroutineNode) {
                return self::decides($pattern, $group, null);
            }

            if ($node instanceof QuantifierNode && ($node === $made || !self::groupLike($node->node)) && self::counts($node, $lazy)) {
                $repeats[] = $node;
            }

            if (self::skippable($node)) {
                $skippable[] = $node;
            }
        }

        if ([] === $repeats || [] === $skippable) {
            return false;
        }

        $skipped = self::beside($pattern, $skippable);
        $brackets = self::beside($pattern, [$group]);
        foreach ($repeats as $repeat) {
            if (isset($skipped[$repeat]) && ($repeat === $made || isset($brackets[$repeat]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first repeat PCRE2 may make possessive where the pattern lets it
     * give back, with the group it is read against, or null: a repeat of
     * one character, not written possessive, that stands beside (see
     * beside()) an atomic group or a possessive repeat of a group that may
     * match nothing. An engine that runs the pattern as written finds "aa"
     * with "/a+(?:b)?+a/", as PCRE2 does under "(*NO_AUTO_POSSESS)"; PCRE2
     * finds nothing. It leaves a repeat that runs lazy as written,
     * "/a+?(?:b)?+a/" finding "aa", from PCRE2 10.39 to 10.50: only the
     * repeats written as the caller says the greedy ones are count, "a+?"
     * under "U". A repeat that has nothing to give back (see
     * mayGiveBack()) runs alike either way: "/a+(?:b)?+c/" finds what
     * "/(*NO_AUTO_POSSESS)a+(?:b)?+c/" finds in every subject, with and
     * without the JIT, in PCRE2 10.49.
     *
     * @param list<QuantifierType> $greedy how a repeat that runs greedy may be written
     *
     * @return array{QuantifierNode, NodeInterface}|null the repeat, then the group
     */
    public static function repeatBesideSkippableGroup(RegexNode $regex, array $greedy): ?array
    {
        $pattern = $regex->pattern;
        $repeats = [];
        $skippable = [];
        foreach (self::nodes($pattern) as $node) {
            if ($node instanceof QuantifierNode && !self::groupLike($node->node) && self::repeatsSomeNumberOfTimes($node) && \in_array($node->type, $greedy, true)) {
                $repeats[] = $node;
            }

            if (self::skippable($node)) {
                $skippable[] = $node;
            }
        }

        // Read once a repeat and a group are both there, as few patterns
        // hold the two.
        if ([] === $repeats || [] === $skippable) {
            return null;
        }

        $beside = self::beside($pattern, $skippable);
        $ancestors = self::ancestors($pattern);
        $places = self::places($pattern);
        $inForce = null;
        foreach ($repeats as $repeat) {
            // What follows the repeat decides for every group beside it: the
            // first one the pattern writes is named.
            if (isset($beside[$repeat]) && self::mayGiveBack($pattern, $repeat, $ancestors, $places, $inForce ??= CharSetAnalyzer::forRegex($regex, true)->inForce($pattern))) {
                return [$repeat, $skippable[$beside[$repeat]]];
            }
        }

        return null;
    }

    /**
     * The parts of the pattern a call runs that repeat something but a call
     * some number of times, each once, in the order the calls name them:
     * each group a call runs, or the whole pattern where it calls itself
     * whole. PCRE2
     * makes such a repeat possessive by how the pattern writes it and what
     * stands around it, and its JIT then misses matches its interpreter
     * finds: "/(a+b)c(?1)d/" finds nothing in "abcabcabd" with the JIT,
     * where "/((?:a)+b)c(?1)d/", "/(a+(?:b))c(?1)d/" and "/((?:a+)b)c(?1)d/"
     * find "abcabd", and "/(\d+b)c(?1)d/" nothing in "1bc1bc1bd", where
     * "/([0-9]+b)c(?1)d/" finds "1bc1bd", from PCRE2 10.39 to 10.50. In a
     * pattern that calls itself whole the interpreter makes a repeat at its
     * end possessive too, from PCRE2 10.44 to 10.49: "~x(?R)a|a*~" finds the
     * empty string in "xaa", where "~x(?R)a|(?:a)*~" finds "xaa"; 10.50
     * leaves it as written (PCRE2#1034), and both find "xaa". A repeat
     * outside every such part reads alike written either way: "/a+b(?1)(c)/"
     * and "/(?:a)+b(?1)(c)/" find the same, with and without the JIT.
     *
     * Read wider than the engine reads: every repeat of such a part counts,
     * whatever stands around it. For a target of 10.50 or later the whole
     * pattern is not such a part, and the groups its calls run are; without
     * a target it is.
     *
     * @return list<NodeInterface>
     */
    public static function repeatingPartsACallRuns(NodeInterface $pattern, ?PcreTarget $target = null): array
    {
        $groups = GroupIndex::of($pattern);
        $whole = $groups->recursesWhole() && true !== $target?->supports(PcreFeature::RepeatEndingAPatternThatCallsItselfKeptAsWritten);

        return array_values(array_filter($whole ? [$pattern] : $groups->subroutineTargets(), self::repeatsSomething(...)));
    }

    /**
     * Whether the node stands in a part a call runs that repeats something
     * some number of times (see repeatingPartsACallRuns()), the part itself
     * included: taking a group out there, or rewriting what stands there,
     * may change which repeats PCRE2 makes possessive where its JIT misses
     * matches of them.
     */
    public static function standsWhereACallRunsARepeat(NodeInterface $pattern, NodeInterface $node): bool
    {
        self::$whereACallRunsARepeat ??= new \WeakMap();
        if (!isset(self::$whereACallRunsARepeat[$pattern])) {
            /** @var \WeakMap<NodeInterface, true> $inside */
            $inside = new \WeakMap();
            foreach (self::repeatingPartsACallRuns($pattern) as $part) {
                foreach (self::nodes($part) as $member) {
                    $inside[$member] = true;
                }
            }
            self::$whereACallRunsARepeat[$pattern] = $inside;
        }

        return isset(self::$whereACallRunsARepeat[$pattern][$node]);
    }

    /**
     * Whether the pattern holds an atomic group in which a branch, after
     * the first of its alternation, may match nothing. The JIT of PCRE2
     * 10.39 to 10.42 enters that branch once an earlier one has matched
     * with a repeated character in it and what follows the group fails,
     * where the group gives nothing back: "/(?>b*+..+|)b/" finds "b" in
     * "bbaa", where its interpreter, the JIT of 10.44 and
     * "/(?>(?:b)*+..+|)b/" find nothing. Taking a group out there, or
     * rewriting what stands there, may change what that JIT finds.
     *
     * Read wider than the JIT misreads: every such alternation counts,
     * however deep in the atomic group, whatever its branches hold.
     */
    public static function atomicGroupWithALaterBranchThatMayMatchNothing(NodeInterface $pattern): bool
    {
        // Each node once, with whether an atomic group holds it.
        $pending = [[$pattern, false]];
        while (null !== $next = array_pop($pending)) {
            [$node, $atomic] = $next;
            if ($atomic && $node instanceof AlternationNode) {
                foreach (\array_slice($node->alternatives, 1) as $alternative) {
                    if (self::mayMatchNothing($alternative)) {
                        return true;
                    }
                }
            }

            $atomic = $atomic || ($node instanceof GroupNode && GroupType::Atomic === $node->type);
            foreach ($node->getChildren() as $child) {
                $pending[] = [$child, $atomic];
            }
        }

        return false;
    }

    /**
     * Whether the part repeats something but a call some number of times: a
     * repeat of a call compiles no repeat PCRE2 makes possessive.
     */
    private static function repeatsSomething(NodeInterface $part): bool
    {
        foreach (self::nodes($part) as $node) {
            if ($node instanceof QuantifierNode && !$node->node instanceof SubroutineNode && self::repeatsSomeNumberOfTimes($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the repeat, made possessive, may miss a match it finds as
     * written: what follows it, up to the end of the pattern or of an
     * atomic group or a possessive repeat around it, may start with a
     * character it takes, or is not read here. A repeat that gives a
     * character back stands before that character, which what follows must
     * then start with: nothing in "/a+(?:b)?+c/" takes an "a" after "a+",
     * and "$" holds before a line end alone. Through what may match nothing
     * at any place what follows it is read as well: "c?" and "(?:c)?+",
     * then the end of the pattern or of an atomic group, past which nothing
     * gives back into it. Read where it is read exactly: a character, a
     * class, a type, a dot or a literal under the options in force, a group
     * that captures, an atomic one, a repeat, an alternation, a comment,
     * "$", "\Z" and "\z". A lookaround, any other assertion, a
     * backreference, a call, a conditional or a verb is not, nor a repeat
     * in a part a call runs, which gives back to what follows the call.
     *
     * @param \WeakMap<NodeInterface, list<NodeInterface>>      $ancestors
     * @param \WeakMap<NodeInterface, int>                      $places
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer> $inForce
     */
    private static function mayGiveBack(NodeInterface $pattern, QuantifierNode $repeat, \WeakMap $ancestors, \WeakMap $places, \SplObjectStorage $inForce): bool
    {
        if (self::standsWhereACallRunsARepeat($pattern, $repeat)) {
            return true;
        }

        $following = ByteCharSet::empty();
        $from = $repeat;
        foreach (array_reverse($ancestors[$repeat]) as $parent) {
            if ($parent instanceof SequenceNode) {
                // What follows, up to the first item that cannot match nothing.
                $read = true;
                for ($place = $places[$from] + 1, $count = \count($parent->children); true === $read && $place < $count; $place++) {
                    $read = self::firstChars($parent->children[$place], $inForce, $following);
                }
            } elseif ($parent instanceof QuantifierNode) {
                // Another round of the body, or what follows the repeat;
                // nothing past a possessive one gives back into it.
                $nextRoundRead = !self::runsMoreThanOnce($parent) || null !== self::addFirstChars([$parent->node], $inForce, $following);
                $read = $nextRoundRead ? QuantifierType::Possessive !== $parent->type : null;
            } elseif ($parent instanceof GroupNode && \in_array($parent->type, self::READ_THROUGH, true)) {
                $read = GroupType::Atomic !== $parent->type;
            } else {
                $read = $parent instanceof AlternationNode ? true : null;
            }

            if (null === $read) {
                return true;
            }

            if (false === $read) {
                break;
            }

            $from = $parent;
        }

        return $following->intersects($inForce[$repeat->node]->lastChars($repeat->node));
    }

    /**
     * Adds the characters the items may start with to the set, up to the
     * first that cannot match nothing at any place: whether each may, or
     * null where one is not read here (see firstChars()).
     *
     * @param array<NodeInterface>                              $items
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer> $inForce
     *
     * @param-out ByteCharSet $chars
     */
    private static function addFirstChars(array $items, \SplObjectStorage $inForce, ByteCharSet &$chars): ?bool
    {
        foreach ($items as $item) {
            $empty = self::firstChars($item, $inForce, $chars);
            if (true !== $empty) {
                return $empty;
            }
        }

        return true;
    }

    /**
     * Adds the characters the node may start with to the set: whether it
     * may match nothing at any place; false where it holds only where one
     * of them stands, as a character, a class or "$" before a line end
     * does, or where no character does, as "\z"; null where it is not read
     * here.
     *
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer> $inForce
     *
     * @param-out ByteCharSet $chars
     */
    private static function firstChars(NodeInterface $node, \SplObjectStorage $inForce, ByteCharSet &$chars): ?bool
    {
        if (self::oneCharacter($node)) {
            $chars = $chars->union($inForce[$node]->firstChars($node));

            return false;
        }

        if (($node instanceof AnchorNode && '$' === $node->value) || ($node instanceof AssertionNode && 'Z' === $node->value)) {
            $chars = $chars->union(self::lineEnds());

            return false;
        }

        if ($node instanceof QuantifierNode) {
            $body = self::addFirstChars([$node->node], $inForce, $chars);

            return null === $body || null === $node->bounds ? null : 0 === $node->bounds->min || $body;
        }

        if ($node instanceof AlternationNode) {
            $empty = false;
            foreach ($node->alternatives as $alternative) {
                $read = self::addFirstChars([$alternative], $inForce, $chars);
                if (null === $read) {
                    return null;
                }

                $empty = $empty || $read;
            }

            return $empty;
        }

        return match (true) {
            $node instanceof SequenceNode => self::addFirstChars($node->children, $inForce, $chars),
            $node instanceof GroupNode && \in_array($node->type, self::READ_THROUGH, true) => self::addFirstChars([$node->child], $inForce, $chars),
            $node instanceof LiteralNode, $node instanceof CommentNode => true,
            $node instanceof AssertionNode && 'z' === $node->value => false,
            default => null,
        };
    }

    /**
     * The bytes a line may end with, whatever the newline convention: NUL,
     * LF to CR and NEL, and the bytes UTF-8 starts NEL, LS and PS with.
     */
    private static function lineEnds(): ByteCharSet
    {
        return ByteCharSet::fromBytes(0x00, 0x00)
            ->union(ByteCharSet::fromBytes(0x0A, 0x0D))
            ->union(ByteCharSet::fromBytes(0x85, 0x85))
            ->union(ByteCharSet::fromBytes(0xC2, 0xC2))
            ->union(ByteCharSet::fromBytes(0xE2, 0xE2));
    }

    /**
     * Without "u", where the tables of the locale may hold 0xFF in "\w":
     * those of one that names no locale but C may.
     */
    private static function mayReadLastByteAsNoWord(string $flags, string $locale): bool
    {
        return !str_contains($flags, 'u') && (CharacterTables::BUILT_IN === $locale || CharSet::fromRanges(CharacterTables::forLocale($locale)->bytesOf('w'))->contains(0xFF));
    }

    /**
     * The repeat repeatMadePossessiveBesideLastByte() names, whatever the
     * tables.
     *
     * @param bool $groupsRead whether a repeat of a group reads its body, as
     *                         if each such group were taken out
     */
    private static function repeatBesideLastByte(NodeInterface $pattern, bool $groupsRead = false): ?QuantifierNode
    {
        $beforeWord = null;
        $beforeLastByte = null;
        $repeats = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            if (null !== $beforeWord && self::word($node)) {
                return $beforeWord;
            }

            if (null !== $beforeLastByte && self::lastByte($node)) {
                return $beforeLastByte;
            }

            if ($node instanceof QuantifierNode && QuantifierType::Possessive !== $node->type && self::repeatsSomeNumberOfTimes($node)) {
                // A group in a group goes with it: "/(?:(?:\xFF))+\w/".
                $operand = $node->node;
                while ($groupsRead && $operand instanceof GroupNode) {
                    $operand = $operand->child;
                }

                if (self::lastByte($operand)) {
                    $beforeWord = $node;
                    $repeats[] = [$node, self::word(...)];
                }

                if (self::word($operand)) {
                    $beforeLastByte = $node;
                    $repeats[] = [$node, self::lastByte(...)];
                }
            }

            // PCRE2 reads a class whole: "[\w]" is no "\w" to it.
            if (!self::isClass($node)) {
                array_push($pending, ...array_reverse($node->getChildren()));
            }
        }

        // A group counted twice or more opens its next round after the
        // repeat: what it holds anywhere may stand there.
        $ancestors = null;
        foreach ($repeats as [$repeat, $other]) {
            foreach (($ancestors ??= self::ancestors($pattern))[$repeat] as $round) {
                if ($round instanceof QuantifierNode && self::compiledMoreThanOnce($round) && self::holdsOutsideAClass($round->node, $other)) {
                    return $repeat;
                }
            }
        }

        return null;
    }

    /**
     * Whether a node under the one given, or that node, outside a class,
     * is what the test asks for; a class is read whole.
     *
     * @param \Closure(NodeInterface): bool $is
     */
    private static function holdsOutsideAClass(NodeInterface $node, \Closure $is): bool
    {
        $pending = [$node];
        while (null !== $inner = array_pop($pending)) {
            if ($is($inner)) {
                return true;
            }

            if (!self::isClass($inner)) {
                array_push($pending, ...$inner->getChildren());
            }
        }

        return false;
    }

    /**
     * What bracketsDecideBesideNonSpace() keeps of the pattern, whatever the
     * tables: the escapes of sharedWithNonSpace() that would make PCRE2 read
     * a repeat amiss, each group a repeat reads taken out, and, where there
     * is one, whether an option names "\s" ASCII.
     *
     * @return array{array<string, string>, bool}
     */
    private static function besideNonSpace(NodeInterface $pattern): array
    {
        $shares = array_merge([], ...array_column(self::repeatsBesideNonSpace($pattern, true), 1));

        return [$shares, [] !== $shares && self::namesAsciiSpace($pattern)];
    }

    /**
     * The repeats repeatMadePossessiveBesideNonSpace() reads, whatever the
     * tables, in the order the pattern writes them, each with the escapes
     * of sharedWithNonSpace() that would make PCRE2 read it amiss: those it
     * shares with an escape PCRE2 may read from it (see beside()).
     *
     * @param bool $groupsRead whether a repeat of a group reads its body, as
     *                         if each such group were taken out
     *
     * @return list<array{QuantifierNode, array<string, string>}>
     */
    private static function repeatsBesideNonSpace(NodeInterface $pattern, bool $groupsRead = false): array
    {
        $read = [];
        foreach (self::repeatsWithWhatFollows($pattern, self::BESIDE_NON_SPACE, $groupsRead) as [$repeat, $name, $after]) {
            $shares = [];
            foreach (array_intersect_key(self::BESIDE_NON_SPACE[$name] ?? [], $after) as $shared) {
                $shares[$shared] = $shared;
            }

            if ([] !== $shares) {
                $read[] = [$repeat, $shares];
            }
        }

        return $read;
    }

    /**
     * The repeats repeatMadePossessiveBesideProperty() reads, whatever the
     * options and the release, in the order the pattern writes them, each
     * with the names of its item and of each item PCRE2 may read from it
     * that the table may hold apart from it.
     *
     * @param bool $groupsRead whether a repeat of a group reads its body, as
     *                         if each such group were taken out
     *
     * @return list<array{QuantifierNode, list<array{string, string}>}>
     */
    private static function repeatsBesideProperty(NodeInterface $pattern, bool $groupsRead = false): array
    {
        // Two types are never held apart by mistake: one of the pair is
        // written as a property, or is a mark or a connector, and few
        // patterns hold one.
        $names = [];
        foreach (self::nodes($pattern) as $node) {
            $name = $node instanceof CharTypeNode ? null : self::nameOf($node);
            if (null !== $name) {
                $names[$name] = true;
            }
        }

        if ([] === $names) {
            return [];
        }

        $read = [];
        foreach (self::repeatsWithWhatFollows($pattern, $names + self::PROPERTY_OF_A_TYPE, $groupsRead) as [$repeat, $name, $after]) {
            $pairs = [];
            foreach ($after as $next) {
                if (self::heldApart($name, $next, true, true, true)) {
                    $pairs[] = [$name, $next];
                }
            }

            if ([] !== $pairs) {
                $read[] = [$repeat, $pairs];
            }
        }

        return $read;
    }

    /**
     * The pairs of every repeat repeatsBesideProperty() reads, each group a
     * repeat reads taken out, and whether an option of the pattern ignores
     * the case of letters.
     *
     * @return array{list<array{string, string}>, bool}
     */
    private static function besideProperty(NodeInterface $pattern): array
    {
        $pairs = array_merge([], ...array_column(self::repeatsBesideProperty($pattern, true), 1));

        return [$pairs, [] !== $pairs && self::namesCaseless($pattern)];
    }

    /**
     * Whether PCRE2 holds one of the pairs apart (see heldApart()).
     *
     * @param list<array{string, string}> $pairs
     */
    private static function holdsAPairApart(array $pairs, bool $ucp, bool $refusedApart, bool $casedAlike): bool
    {
        foreach ($pairs as [$name, $next]) {
            if (self::heldApart($name, $next, $ucp, $refusedApart, $casedAlike)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the PCRE2 of the target holds two refused properties of one
     * kind apart where they differ; so may any.
     */
    private static function holdsRefusedPropertiesApart(?PcreTarget $target): bool
    {
        return null === $target || !$target->supports(PcreFeature::RefusedPropertiesOfOneKindShareACharacter);
    }

    /**
     * Whether the PCRE2 of the target reads a category of letters with a
     * case as every such letter where their case is ignored; so may any.
     */
    private static function readsCasedCategoriesAlike(?PcreTarget $target): bool
    {
        return null === $target || $target->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
    }

    /**
     * Whether the case of letters may be ignored somewhere in the pattern.
     *
     * @param bool $named whether an option of the pattern ignores it (see namesCaseless())
     */
    private static function mayIgnoreCase(string $flags, bool $named): bool
    {
        return $named || str_contains($flags, 'i');
    }

    /**
     * Whether an option the pattern sets ignores the case of letters,
     * wherever it stands: "(?i)", "(?i:a)" or "(?^i)", not "(?-i)".
     */
    private static function namesCaseless(NodeInterface $pattern): bool
    {
        foreach (self::nodes($pattern) as $node) {
            if ($node instanceof GroupNode && str_contains(explode('-', (string) $node->flags)[0], 'i')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether PCRE2 may hold the two items apart though they share a
     * character.
     *
     * @param bool $refusedApart whether the release holds two refused properties of one kind apart where they differ
     * @param bool $casedAlike   whether a category of letters with a case may be read as every such letter
     */
    private static function heldApart(string $one, string $other, bool $ucp, bool $refusedApart, bool $casedAlike): bool
    {
        $one = $ucp ? self::PROPERTY_OF_A_TYPE[$one] ?? $one : $one;
        $other = $ucp ? self::PROPERTY_OF_A_TYPE[$other] ?? $other : $other;
        if (isset(self::PROPERTIES_HELD_APART[$one][$other]) || isset(self::PROPERTIES_HELD_APART[$other][$one])) {
            return true;
        }

        if ($casedAlike && (('\p:xan' === $one && isset(self::CASED_CATEGORIES[$other])) || ('\p:xan' === $other && isset(self::CASED_CATEGORIES[$one])))) {
            return true;
        }

        $kind = self::kindCompared($one);
        if ($one === $other || null === $kind || $kind !== self::kindCompared($other)) {
            return false;
        }

        // Two categories that are taken share a character where PCRE2 finds
        // one; two scripts by their extensions, which it does not compare.
        return '\P' === substr($one, 0, 2) && '\P' === substr($other, 0, 2) ? $refusedApart : 'script' === $kind;
    }

    /**
     * Whether PCRE2 may hold the item apart from some other one though they
     * share a character.
     */
    private static function mayBeHeldApart(string $name, bool $ucp, bool $refusedApart, bool $casedAlike): bool
    {
        $name = $ucp ? self::PROPERTY_OF_A_TYPE[$name] ?? $name : $name;

        return isset(self::PROPERTIES_HELD_APART[$name])
            || [] !== array_filter(self::PROPERTIES_HELD_APART, static fn (array $others): bool => isset($others[$name]))
            || ($casedAlike && isset(self::CASED_CATEGORIES[$name]))
            || 'script' === self::kindCompared($name)
            || ($refusedApart && str_starts_with($name, '\P') && null !== self::kindCompared($name));
    }

    /**
     * The kind of a property PCRE2 compares with another of its kind alone:
     * a general category, a particular one, or a script, which the names of
     * a binary property and of a Bidi class are read as; null for a type and
     * any other name.
     */
    private static function kindCompared(string $name): ?string
    {
        if ('\\' !== $name[0]) {
            return null;
        }

        $property = substr($name, 3);

        return match (true) {
            str_contains(self::OTHER_NAMES, ' '.$property.' ') => null,
            1 === \strlen($property) => 'general',
            str_contains(self::PARTICULAR_CATEGORIES, ' '.$property.' ') => 'particular',
            default => 'script',
        };
    }

    /**
     * The name an item is compared by: a type by its letter, "w"; a property
     * as PCRE2 looks its name up, "\p:pc", or "\P:l" where it is refused;
     * and a mark or a connector other than "_", written out or alone in a
     * class, by its category, which is all "\w" is compared with it by.
     * Null for anything else.
     */
    private static function nameOf(NodeInterface $node): ?string
    {
        if ($node instanceof CharTypeNode) {
            return $node->value;
        }

        if ($node instanceof UnicodePropNode) {
            $name = Ascii::lower(str_replace([' ', "\t", "\n", "\v", "\f", "\r", '_', '-'], '', trim($node->prop, '{}')));

            return str_starts_with($name, '^') ? '\P:'.substr($name, 1) : '\p:'.$name;
        }

        if ($node instanceof ExtendedCharClassNode) {
            foreach (self::nodes($node) as $member) {
                $name = $member instanceof LiteralNode || $member instanceof CharLiteralNode ? self::nameOf($member) : null;
                if (null !== $name) {
                    return $name;
                }
            }

            return null;
        }

        if ($node instanceof CharClassNode) {
            $member = $node->expression;
            if ($member instanceof RangeNode) {
                $name = self::nameOf($member->start);

                return null !== $name && !$node->isNegated && self::characterOf($member->start) === self::characterOf($member->end) ? $name : null;
            }

            return !$node->isNegated && ($member instanceof LiteralNode || $member instanceof CharLiteralNode) ? self::nameOf($member) : null;
        }

        $character = self::characterOf($node);

        return match (true) {
            null === $character => null,
            1 === LibraryPcre::match('/^\p{Mn}$/uD', $character) => '\p:mn',
            1 === LibraryPcre::match('/^\p{Pc}$/uD', $character) => '\p:pc',
            default => null,
        };
    }

    /**
     * The first character past ASCII the node writes out, or null.
     */
    private static function characterOf(NodeInterface $node): ?string
    {
        if ($node instanceof CharLiteralNode) {
            return $node->codePoint < 0x80 ? null : (mb_chr($node->codePoint, 'UTF-8') ?: null);
        }

        return $node instanceof LiteralNode && ($node->value[0] ?? '') >= "\x80" ? mb_substr($node->value, 0, 1, 'UTF-8') : null;
    }

    private static function readsUcp(string $flags, string $source): bool
    {
        return str_contains($flags, 'u') || \in_array('UCP', StartOptions::items($source), true);
    }

    /**
     * The repeats, some number of times and not possessive, of an item with
     * one of the names, in the order the pattern writes them, each with that
     * name and those of the items PCRE2 may read from it (see beside()).
     *
     * @param array<string, array<string, string>|string|true> $names      each name asked about, as a key
     * @param bool                                             $groupsRead whether a repeat of a group reads its body, as
     *                                                                     if each such group were taken out
     *
     * @return list<array{QuantifierNode, string, array<string, string>}>
     */
    private static function repeatsWithWhatFollows(NodeInterface $pattern, array $names, bool $groupsRead): array
    {
        $repeats = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof QuantifierNode && QuantifierType::Possessive !== $node->type && self::repeatsSomeNumberOfTimes($node)) {
                // A group in a group goes with it: "/^(?:(?:\v))+\S\z/".
                $operand = $node->node;
                while ($groupsRead && $operand instanceof GroupNode) {
                    $operand = $operand->child;
                }

                $name = self::nameOf($operand);
                if (null !== $name && isset($names[$name])) {
                    $repeats[] = [$node, $name];
                }
            }

            // PCRE2 reads a class whole: "[\S]" is no "\S" to it.
            if (!self::isClass($node)) {
                array_push($pending, ...array_reverse($node->getChildren()));
            }
        }

        // Read once a repeat is there, as few patterns hold one.
        if ([] === $repeats) {
            return [];
        }

        $ancestors = self::ancestors($pattern);
        /** @var \WeakMap<NodeInterface, array{array<string, string>, bool}> $after */
        $after = new \WeakMap();
        /** @var \WeakMap<NodeInterface, array<string, string>> $fromTheStart */
        $fromTheStart = new \WeakMap();

        return array_map(
            static fn (array $repeat): array => [...$repeat, self::itemsReadAfter($repeat[0], $ancestors, $after, $fromTheStart)],
            $repeats,
        );
    }

    /**
     * The names itemsReadFromItsStart() finds in the parts PCRE2 reads
     * after the repeat (see beside()), each its own key: each item after it
     * up to the first that must take a character, then those after each
     * group around it, and the body of each repeat around it that may run
     * again. Read once for each sequence and each part, so that a long run
     * of repeats is read in linear time.
     *
     * @param \WeakMap<NodeInterface, list<NodeInterface>>                $ancestors
     * @param \WeakMap<NodeInterface, array{array<string, string>, bool}> $after        what stands after each item
     *                                                                                  of a sequence read (see
     *                                                                                  readAfterEach())
     * @param \WeakMap<NodeInterface, array<string, string>>              $fromTheStart the names read from the
     *                                                                                  start of each part read
     *
     * @return array<string, string>
     */
    private static function itemsReadAfter(QuantifierNode $repeat, \WeakMap $ancestors, \WeakMap $after, \WeakMap $fromTheStart): array
    {
        $names = [];
        $from = $repeat;
        foreach (array_reverse($ancestors[$repeat]) as $parent) {
            if ($parent instanceof SequenceNode) {
                if (!isset($after[$from])) {
                    self::readAfterEach($parent, $after, $fromTheStart);
                }

                [$read, $mayMatchNothing] = $after[$from];
                $names += $read;
                if (!$mayMatchNothing) {
                    return $names;
                }
            }

            if ($parent instanceof QuantifierNode && self::runsMoreThanOnce($parent)) {
                $names += $fromTheStart[$parent->node] ??= self::itemsReadFromItsStart($parent->node);
            }

            $from = $parent;
        }

        return $names;
    }

    /**
     * For each item of the sequence, the names itemsReadFromItsStart()
     * finds in the items after it, up to the first that must take a
     * character, and whether every item after it may match nothing: read
     * from the last item back.
     *
     * @param \WeakMap<NodeInterface, array{array<string, string>, bool}> $after
     * @param \WeakMap<NodeInterface, array<string, string>>              $fromTheStart
     */
    private static function readAfterEach(SequenceNode $sequence, \WeakMap $after, \WeakMap $fromTheStart): void
    {
        $read = [];
        $mayMatchNothing = true;
        foreach (array_reverse($sequence->children) as $item) {
            $after[$item] = [$read, $mayMatchNothing];
            $names = $fromTheStart[$item] ??= self::itemsReadFromItsStart($item);
            if (self::mayMatchNothing($item)) {
                $read = $names + $read;
            } else {
                $read = $names;
                $mayMatchNothing = false;
            }
        }
    }

    /**
     * The names (see nameOf()) of the items PCRE2 may read from the start of
     * the part (see beside()), each its own key: those that nothing before
     * them, in the part, must take a character to reach, nor, where the
     * analyzers in force are given, for "\S" repeated before the part, may
     * take one "\S" takes whatever the tables (see takesNoSpace()).
     *
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer>|null $nonSpace the analyzer in force at each
     *                                                                         node, where "\S" repeated
     *                                                                         before the part reads it
     *
     * @return array<string, string>
     */
    private static function itemsReadFromItsStart(NodeInterface $part, ?\SplObjectStorage $nonSpace = null): array
    {
        $names = [];
        $pending = [$part];
        while (null !== $node = array_pop($pending)) {
            $name = self::nameOf($node);
            if (null !== $name) {
                $names[$name] = $name;
            }

            if ($node instanceof SequenceNode) {
                // The first item that must take a character is read last.
                foreach ($node->children as $child) {
                    $pending[] = $child;
                    if (!self::mayMatchNothing($child) || (null !== $nonSpace && self::takesNoSpace($child, $nonSpace))) {
                        break;
                    }
                }
            } elseif (!self::isClass($node)) {
                array_push($pending, ...$node->getChildren());
            }
        }

        return $names;
    }

    /**
     * The repeats PCRE2, reading on from them, may read past the end of the
     * pattern from, outside a class: nothing after them must take a
     * character.
     *
     * @return list<QuantifierNode>
     */
    private static function repeatsThatMayEndIt(NodeInterface $pattern): array
    {
        $repeats = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            if ($node instanceof QuantifierNode) {
                $repeats[] = $node;
            }

            if ($node instanceof SequenceNode) {
                // The last item that must take a character is read last.
                foreach (array_reverse($node->children) as $child) {
                    $pending[] = $child;
                    if (!self::mayMatchNothing($child)) {
                        break;
                    }
                }
            } elseif (!self::isClass($node)) {
                array_push($pending, ...$node->getChildren());
            }
        }

        return $repeats;
    }

    /**
     * The escapes "\h", "\v" and "\R" that may share a character with "\S",
     * each its own key: under UCP none, "\s" reading the Unicode properties and
     * taking every character of "\h" and "\v", unless an option names "\s"
     * ASCII, which reads the tables again; under UTF all three, "\S" taking
     * the characters of "\h" and "\v" past 0xFF; and otherwise each whose
     * byte the tables leave out of "\s", 0xA0 for "\h" and 0x85 for the
     * others. C's tables leave out both, and so does a target that names no
     * locale but C, which may run under any.
     *
     * @param string $source     the pattern as written, whose opening options
     *                           may turn UTF or UCP on
     * @param bool   $asciiSpace whether an option of the pattern names "\s"
     *                           ASCII (see namesAsciiSpace())
     *
     * @return array<string, string>
     */
    private static function sharedWithNonSpace(string $flags, string $source, bool $asciiSpace, string $locale): array
    {
        $utf = str_contains($flags, 'u');
        if (($utf || \in_array('UCP', StartOptions::items($source), true)) && !$asciiSpace) {
            return [];
        }

        if ($utf || StartOptions::turnUtfOn($source)) {
            return ['h' => 'h', 'v' => 'v', 'R' => 'R'];
        }

        $spaces = CharSet::fromRanges(CharacterTables::forLocale($locale)->bytesOf('s'));
        $shared = [];
        foreach (['h' => 0xA0, 'v' => 0x85, 'R' => 0x85] as $type => $byte) {
            if (!$spaces->contains($byte)) {
                $shared[$type] = $type;
            }
        }

        return $shared;
    }

    /**
     * Whether an option the pattern sets names "\s" ASCII, "(?aS)" or "(?a)",
     * wherever it stands: "(?aD)" and the others name another escape, and
     * "(?-a)" unsets it.
     */
    private static function namesAsciiSpace(NodeInterface $pattern): bool
    {
        foreach (self::nodes($pattern) as $node) {
            if (!$node instanceof GroupNode) {
                continue;
            }

            $set = explode('-', (string) $node->flags)[0];
            foreach (Bytes::split($set) as $at => $letter) {
                if ('a' === $letter && !\in_array($set[$at + 1] ?? '', ['D', 'W', 'P', 'T'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the pattern with the group taken out may be read otherwise,
     * a repeat written as $lazy says not counted (see
     * repeatBeforeSkippableGroup()).
     */
    private static function decides(NodeInterface $pattern, GroupNode $group, ?QuantifierType $lazy): bool
    {
        return (null !== self::repeatBeforeSkippableGroup($pattern, null, $lazy) || null !== self::repeatBeforeSkippableGroup($pattern, $group, $lazy))
            && self::shapeOf($pattern, lazy: $lazy) !== self::shapeOf($pattern, unwrapped: $group, lazy: $lazy);
    }

    /**
     * How a repeat that runs lazy is written, or null where it is not told:
     * PCRE2 leaves such a repeat as written before a group it may skip,
     * whatever the brackets: "/a+?(?:b)?+a/" finds "aa" as "/a+?b?+a/"
     * does, and what it finds in every subject, with and without the JIT,
     * from PCRE2 10.39 to 10.50. Under "U" the repeats written greedy run
     * lazy; where an inline option names "U", either may, and a pattern
     * that holds a call is read with every repeat, as before.
     */
    private static function lazySpelling(NodeInterface $pattern, string $flags): ?QuantifierType
    {
        foreach (self::nodes($pattern) as $node) {
            if ($node instanceof SubroutineNode || ($node instanceof GroupNode && str_contains((string) $node->flags, 'U'))) {
                return null;
            }
        }

        return str_contains($flags, 'U') ? QuantifierType::Greedy : QuantifierType::Lazy;
    }

    /**
     * Whether the repeat counts: it runs some number of times, and is not
     * written as $lazy says a repeat that runs lazy is.
     */
    private static function counts(QuantifierNode $node, ?QuantifierType $lazy): bool
    {
        return self::repeatsSomeNumberOfTimes($node) && $lazy !== $node->type;
    }

    /**
     * @param GroupNode|null      $unwrapped a group read as its body
     * @param QuantifierType|null $lazy      how a repeat that runs lazy is
     *                                       written, which is not counted
     *
     * @return list<string>
     */
    private static function shapeOf(NodeInterface $pattern, bool $spliced = false, ?GroupNode $unwrapped = null, ?QuantifierType $lazy = null): array
    {
        $repeats = '';
        $skippable = [];
        foreach (self::nodes($pattern, $unwrapped) as $node) {
            if ($node instanceof QuantifierNode && (QuantifierType::Possessive === $node->type || self::repeatsSomeNumberOfTimes($node)) && $lazy !== $node->type) {
                $repeats .= self::groupLike(null !== $unwrapped && $node->node === $unwrapped ? $unwrapped->child : $node->node) ? '1' : '0';
            }

            if (self::skippable($node, $unwrapped)) {
                $skippable[] = self::brackets($node, $unwrapped);
            }
        }

        return $spliced || [] !== $skippable ? [$repeats, ...$skippable] : [];
    }

    /**
     * The node, or the body of the group read as its body.
     */
    private static function unwrap(NodeInterface $node, ?GroupNode $unwrapped): NodeInterface
    {
        return $node === $unwrapped ? $unwrapped->child : $node;
    }

    /**
     * Each node of the tree, a node before its children, in the order the
     * pattern writes them; the group read as its body stands for nothing.
     *
     * @return list<NodeInterface>
     */
    private static function nodes(NodeInterface $pattern, ?GroupNode $unwrapped = null): array
    {
        $nodes = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            if ($node !== $unwrapped) {
                $nodes[] = $node;
            }
            array_push($pending, ...array_reverse($node->getChildren()));
        }

        return $nodes;
    }

    /**
     * The place of each item of a sequence among the items of its
     * sequence.
     *
     * @return \WeakMap<NodeInterface, int>
     */
    private static function places(NodeInterface $pattern): \WeakMap
    {
        /** @var \WeakMap<NodeInterface, int> $places */
        $places = new \WeakMap();
        foreach (self::nodes($pattern) as $node) {
            if ($node instanceof SequenceNode) {
                foreach ($node->children as $place => $child) {
                    $places[$child] = $place;
                }
            }
        }

        return $places;
    }

    /**
     * The nodes above each node of the tree, the pattern first.
     *
     * @return \WeakMap<NodeInterface, list<NodeInterface>>
     */
    private static function ancestors(NodeInterface $pattern): \WeakMap
    {
        /** @var \WeakMap<NodeInterface, list<NodeInterface>> $ancestors */
        $ancestors = new \WeakMap();
        $ancestors[$pattern] = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            $above = [...$ancestors[$node], $node];
            foreach ($node->getChildren() as $child) {
                $ancestors[$child] = $above;
                $pending[] = $child;
            }
        }

        return $ancestors;
    }

    /**
     * For each node of the pattern, the place in the list of the first of
     * the nodes wanted that stands beside it: PCRE2, judging a repeat
     * against what stands after it, may read as far as where that one
     * starts. It reads on through each item that may match nothing, into
     * each group and out of it, and stops at the first item that must take
     * a character. "(?:b)?+" stands beside "a+" in "/a+c?(?:b)?+a/", which
     * finds nothing in "aa", and not in "/a+x(?:b)?+a/". A group repeated
     * more than once is compiled once per round, so that a repeat stands
     * before what opens the next round: "/(?:(?>(?:b)?)a+){2}/" finds
     * nothing in "aa", where "/(?:(?>b?)a+){2}/" finds it, with and without
     * the JIT, from PCRE2 10.39 to 10.50.
     *
     * Read wider than the engine reads: whatever may match nothing is read
     * through, and every repeat of a group that may run twice is read
     * again, "(?:...)+" too, which PCRE2 compiles once.
     *
     * Every node is answered at once: reading again, for each repeat, what
     * follows it took the square of the length of a long run of them.
     *
     * @param list<NodeInterface> $wanted
     *
     * @return \WeakMap<NodeInterface, int>
     */
    private static function beside(NodeInterface $pattern, array $wanted): \WeakMap
    {
        // The first one read from the start of each node, itself included:
        // the nodes in it are answered before it.
        /** @var \WeakMap<NodeInterface, int> $within */
        $within = new \WeakMap();
        foreach ($wanted as $place => $node) {
            $within[$node] = $place;
        }

        $nodes = self::nodes($pattern);
        foreach (array_reverse($nodes) as $node) {
            foreach ($node->getChildren() as $child) {
                if (isset($within[$child])) {
                    $within[$node] = min($within[$node] ?? $within[$child], $within[$child]);
                }

                if ($node instanceof SequenceNode && !self::mayMatchNothing($child)) {
                    break;
                }
            }
        }

        // Then the first one read after each, from the node around it down.
        /** @var \WeakMap<NodeInterface, int> $after */
        $after = new \WeakMap();
        foreach ($nodes as $node) {
            $next = $after[$node] ?? null;
            if ($node instanceof QuantifierNode && self::runsMoreThanOnce($node) && isset($within[$node->node])) {
                $next = min($next ?? $within[$node->node], $within[$node->node]);
            }

            foreach (array_reverse($node->getChildren()) as $child) {
                if (null !== $next) {
                    $after[$child] = $next;
                }

                if ($node instanceof SequenceNode) {
                    $first = $within[$child] ?? null;
                    $next = null === $next || !self::mayMatchNothing($child) ? $first : min($next, $first ?? $next);
                }
            }
        }

        return $after;
    }

    /**
     * Whether the item may start with an ASCII letter, digit or punctuation
     * mark, which no table holds in "\s": PCRE2 reads "\S" repeated before
     * it as sharing that character with it, and reads no further. An item
     * whose first characters are not read here is read past.
     *
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer> $inForce
     */
    private static function takesNoSpace(NodeInterface $item, \SplObjectStorage $inForce): bool
    {
        $chars = ByteCharSet::empty();

        return null !== self::firstChars($item, $inForce, $chars) && $chars->intersects(ByteCharSet::fromBytes(0x21, 0x7E));
    }

    /**
     * The repeats of one character that stand in a group compiled once per
     * round with the node, an atomic group or a possessive repeat of a
     * group: each precedes the node of the next round.
     *
     * @param \WeakMap<NodeInterface, list<NodeInterface>> $ancestors
     * @param GroupNode|null                               $unwrapped a group read as its body
     * @param QuantifierType|null                          $lazy      how a repeat that runs lazy is written (see counts())
     *
     * @return list<QuantifierNode>
     */
    private static function repeatsOfItsRounds(NodeInterface $skipped, \WeakMap $ancestors, ?GroupNode $unwrapped = null, ?QuantifierType $lazy = null): array
    {
        $repeats = [];
        foreach ($ancestors[$skipped] as $round) {
            if (!$round instanceof QuantifierNode || !self::compiledMoreThanOnce($round)) {
                continue;
            }

            foreach (self::nodes($round->node, $unwrapped) as $node) {
                if ($node instanceof QuantifierNode && !self::groupLike(null !== $unwrapped && $node->node === $unwrapped ? $unwrapped->child : $node->node) && self::counts($node, $lazy)) {
                    $repeats[] = $node;
                }
            }
        }

        return $repeats;
    }

    /**
     * Whether PCRE2 compiles the operand of the quantifier more than once:
     * a count of two or more, or from two up, where "+", "*" and "{1,}"
     * loop over one copy, which the engine reads no further than; and one
     * whose count is not read.
     */
    private static function compiledMoreThanOnce(QuantifierNode $node): bool
    {
        return null === $node->bounds || ($node->bounds->max ?? $node->bounds->min) > 1;
    }

    /**
     * Whether the quantifier may run its operand twice or more: any but
     * "?" and a count of one, and one whose count is not read.
     */
    private static function runsMoreThanOnce(QuantifierNode $node): bool
    {
        return null === $node->bounds || 1 !== $node->bounds->max;
    }

    /**
     * An atomic group, or a possessive repeat of a group, that may match
     * nothing: the engine reaches its end through an iteration it skips or
     * a branch that is empty.
     */
    private static function skippable(NodeInterface $node, ?GroupNode $unwrapped = null): bool
    {
        if ($node instanceof QuantifierNode) {
            if (QuantifierType::Possessive !== $node->type) {
                return false;
            }

            $operand = self::unwrap($node->node, $unwrapped);

            return self::groupLike($operand)
                && (null === $node->bounds || 0 === $node->bounds->min || self::mayMatchNothing($operand, $unwrapped));
        }

        return $node instanceof GroupNode && GroupType::Atomic === $node->type && self::mayMatchNothing($node->child, $unwrapped);
    }

    /**
     * Whether the node may match the empty string; true for anything not
     * read here, a sequence whose parts each may too.
     */
    private static function mayMatchNothing(NodeInterface $node, ?GroupNode $unwrapped = null): bool
    {
        $node = self::unwrap($node, $unwrapped);

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if (!self::mayMatchNothing($child, $unwrapped)) {
                    return false;
                }
            }
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (self::mayMatchNothing($alternative, $unwrapped)) {
                    return true;
                }
            }

            return false;
        }

        return match (true) {
            $node instanceof LiteralNode => '' === $node->value,
            self::oneCharacter($node) => false,
            $node instanceof GroupNode => !\in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::Atomic, GroupType::BranchReset, GroupType::InlineFlags], true) || self::mayMatchNothing($node->child, $unwrapped),
            $node instanceof QuantifierNode => null === $node->bounds || 0 === $node->bounds->min || self::mayMatchNothing($node->node, $unwrapped),
            default => true,
        };
    }

    /**
     * Whether the repeat runs a number of times between two bounds, which a
     * possessive spelling would fix.
     */
    private static function repeatsSomeNumberOfTimes(QuantifierNode $node): bool
    {
        return null === $node->bounds || $node->bounds->min !== $node->bounds->max;
    }

    /**
     * Whether PCRE2 compiles the node between brackets: anything but one
     * character, or a reference to a group.
     */
    private static function groupLike(NodeInterface $node): bool
    {
        return !self::oneCharacter($node) && !$node instanceof BackrefNode;
    }

    /**
     * Whether the node is "\w" outside a class, which PCRE2 reads against a
     * repeated byte by its tables, but for 0xFF.
     */
    private static function word(NodeInterface $node): bool
    {
        return $node instanceof CharTypeNode && 'w' === $node->value;
    }

    /**
     * Whether the node may read the byte 0xFF as one character: the byte,
     * U+00FF or U+0178 written out or as an escape, or a class that names
     * one of them, which PCRE2 may compile as that character alone.
     */
    private static function lastByte(NodeInterface $node): bool
    {
        return [] !== array_filter(self::isClass($node) ? self::nodes($node) : [$node], static fn (NodeInterface $member): bool => ($member instanceof CharLiteralNode && (0xFF === $member->codePoint || 0x178 === $member->codePoint))
            || ($member instanceof LiteralNode && (str_contains($member->value, "\xFF") || str_contains($member->value, "\u{FF}") || str_contains($member->value, "\u{178}"))));
    }

    private static function isClass(NodeInterface $node): bool
    {
        return $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode;
    }

    private static function oneCharacter(NodeInterface $node): bool
    {
        return ($node instanceof LiteralNode && '' !== $node->value)
            || $node instanceof CharLiteralNode
            || $node instanceof ControlCharNode
            || $node instanceof CharClassNode
            || $node instanceof CharTypeNode
            || $node instanceof DotNode
            || $node instanceof UnicodePropNode
            || $node instanceof ExtendedCharClassNode;
    }

    /**
     * The brackets of a node, each character read alike: "(?>[0-9]*)" and
     * "(?>\d*)" have the same, "(?>(?:b)?)" and "(?>b?)" do not.
     */
    private static function brackets(NodeInterface $node, ?GroupNode $unwrapped = null): string
    {
        $node = self::unwrap($node, $unwrapped);

        if ($node instanceof SequenceNode || $node instanceof AlternationNode) {
            $parts = [];
            foreach ($node instanceof SequenceNode ? $node->children : $node->alternatives as $child) {
                $parts[] = self::brackets($child, $unwrapped);
            }

            return $node instanceof SequenceNode ? \sprintf('s(%s)', implode(',', $parts)) : \sprintf('a(%s)', implode('|', $parts));
        }

        return match (true) {
            self::oneCharacter($node) => 'c',
            $node instanceof QuantifierNode => \sprintf('q%s%s(%s)', serialize($node->bounds), $node->type->name, self::brackets($node->node, $unwrapped)),
            $node instanceof GroupNode => \sprintf('g%s(%s)', $node->type->name, self::brackets($node->child, $unwrapped)),
            default => serialize(RewriteSites::shape($node)),
        };
    }
}
