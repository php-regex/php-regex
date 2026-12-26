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
use PHPRegex\Parser\Syntax\PropertyNames;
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
     * What a pair of items PCRE2 holds apart may need of the pattern and of
     * the release to share a character there, one bit each (see
     * heldApart()): "\w", "\s" and "\D" read as properties, under UCP; the
     * marks and connectors "\w" takes from PCRE2 10.43; the script
     * extensions a script is read by from 10.40; the table that holds two
     * refused properties of one kind apart, before 10.50; and the cases of
     * a letter read alike in its category, where their case is ignored, from
     * 10.45.
     */
    private const TYPES_AS_PROPERTIES = 1;
    private const MARKS_IN_WORDS = 2;
    private const SCRIPT_EXTENSIONS = 4;
    private const REFUSED_HELD_APART = 8;
    private const CASES_READ_ALIKE = 16;

    /**
     * The name of a mark or a connector other than "_", written out.
     */
    private const MARK = 'mark';

    /**
     * The pairs of properties PCRE2's table holds apart though they share a
     * character, each by its name (see nameOf()) with what it needs,
     * whichever is repeated: it reads the word characters as the letters,
     * the digits and "_", the last in no category, and none of the marks and
     * connectors "\w" takes from PCRE2 10.43; it knows no format character
     * among the spaces, where U+180E is one; and it finds no digit where no
     * letter with a case is, as which it reads the refused category of one
     * case where the case of letters is ignored, and which it reads as
     * written elsewhere, where "/^\p{Xan}+\P{Lu}$/u" finds "11".
     */
    private const PROPERTIES_HELD_APART = [
        '\p:xwd' => ['\p:m' => self::MARKS_IN_WORDS, '\p:mn' => self::MARKS_IN_WORDS, '\p:pc' => 0, self::MARK => self::MARKS_IN_WORDS],
        '\p:xsp' => ['\p:cf' => 0],
        '\p:xps' => ['\p:cf' => 0],
        '\p:xan' => ['\P:l&' => 0, '\P:lc' => 0, '\P:lu' => self::CASES_READ_ALIKE, '\P:ll' => self::CASES_READ_ALIKE, '\P:lt' => self::CASES_READ_ALIKE],
    ];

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
     * For each pattern asked about, the source last asked about, and the
     * answers bracketsDecideBesideProperty() and
     * writtenOnceDecidesBesideARepeat() gave for each of its flags and of
     * the releases that read it apart. Kept as long as its tree is: a rule
     * asks at each group it would report, and reading it walks the whole
     * pattern.
     *
     * @var \WeakMap<NodeInterface, array{string, array<string, bool>}>|null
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
     * The groups of each pattern asked about whose brackets decide which
     * repeats PCRE2 makes possessive, as groupDecides() reads them and as
     * groupDecidesBesideARepeat() does, without "U" and with it. Kept as
     * long as its tree is: a rule asks at each group it would report, and
     * reading one group walks the whole pattern.
     *
     * @var \WeakMap<NodeInterface, array<int, array{\WeakMap<NodeInterface, true>, \WeakMap<NodeInterface, true>}>>|null
     */
    private static ?\WeakMap $groupsThatDecide = null;

    /**
     * What decides how an alternation of each pattern asked about may be
     * written: those that stand beside a group the engine may skip, then
     * those it reads for a repeat before them in such a group, without "U"
     * and with it. Kept as long as its tree is, as $groupsThatDecide.
     *
     * @var \WeakMap<NodeInterface, array<int, array{\WeakMap<NodeInterface, int>, \WeakMap<NodeInterface, true>}>>|null
     */
    private static ?\WeakMap $alternationsThatDecide = null;

    /**
     * Whether PCRE2 may make a repeat of the pattern possessive that gives
     * back as it is written, for any reason read here: a group it may skip
     * after it, the byte 0xFF, "\S", a property or a newline sequence beside
     * it.
     */
    public static function runsARepeatOtherwise(RegexNode $regex, PcreTarget $target): bool
    {
        return null !== self::repeatBeforeSkippableGroup($regex->pattern)
            || null !== self::repeatMadePossessiveBesideLastByte($regex, $target)
            || null !== self::repeatMadePossessiveBesideNonSpace($regex, $target)
            || null !== self::repeatMadePossessiveBesideProperty($regex, $target)
            || null !== NewlineSequencePossession::repeat($regex);
    }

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
     * @param QuantifierType|null $lazy how a repeat that runs lazy is written,
     *                                  which is not counted (see lazySpelling());
     *                                  null to count every repeat
     */
    public static function repeatBeforeSkippableGroup(NodeInterface $pattern, ?QuantifierType $lazy = null): ?NodeInterface
    {
        $firstRepeatEnd = null;
        $nodes = self::nodes($pattern);
        $repeats = $skippable = [];
        foreach ($nodes as $node) {
            if ($node instanceof QuantifierNode && !self::groupLike($node->node) && self::counts($node, $lazy)) {
                $firstRepeatEnd = min($firstRepeatEnd ?? $node->getEndPosition(), $node->getEndPosition());
                $repeats[] = $node;
            }

            if (self::skippable($node)) {
                $skippable[] = $node;
            }
        }

        if (null === $firstRepeatEnd || [] === $skippable) {
            return null;
        }

        foreach ($skippable as $node) {
            if ($firstRepeatEnd <= $node->getStartPosition()) {
                return $node;
            }
        }

        $inARound = self::inARoundWith($nodes, $repeats);
        foreach ($skippable as $node) {
            if (isset($inARound[$node])) {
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
        $nodes = self::nodes($pattern);
        $skippable = [];
        $repeats = [];
        foreach ($nodes as $node) {
            if ($node instanceof QuantifierNode && !self::groupLike($node->node) && self::repeatsSomeNumberOfTimes($node)) {
                $repeats[] = $node;
            }

            if (self::skippable($node)) {
                $skippable[] = $node;
            }
        }

        $last = end($skippable);
        if (false === $last) {
            return [];
        }

        $made = [];
        $lastSkippableStart = $last->getStartPosition();
        $inARound = self::inARoundWith($nodes, $skippable);
        foreach ($repeats as $repeat) {
            if ($repeat->getEndPosition() <= $lastSkippableStart || isset($inARound[$repeat])) {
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
     * holds of it. The table holds apart "\w" and "\p{Pc}", and from 10.43,
     * where "\w" takes them, "\p{M}", "\p{Mn}" and a mark or a connector
     * written out; "\s" and "\p{Cf}"; "\p{Xan}" and "\P{L&}", which "\P{Lu}"
     * is under i from 10.45; from 10.40, two scripts whose extensions share
     * characters, and the extensions of a script and "\P{sc:Greek}", none of
     * the characters it alone holds; and, before 10.50, two refused
     * properties of one kind, "\P{L}" and "\P{N}". "/^\w+\p{Pc}$/u" finds
     * nothing in "a_", where "/^(?:\w)+\p{Pc}$/u" and "/^\w+[\p{Pc}]$/u"
     * find it, with and without the JIT, from PCRE2 10.35 to 10.50. A class
     * that holds a property is compared with nothing, but one of a single
     * character is read as that character.
     *
     * Read wider than the engine reads it (see beside()): any item PCRE2
     * may read from the repeat counts, where it asks of every one, "a" in
     * "\w+a?\p{Pc}"; an option that ignores the case of letters counts
     * wherever it stands; one that keeps "\w" to ASCII is not read; and two
     * scripts count whether or not a character is in both.
     */
    public static function repeatMadePossessiveBesideProperty(RegexNode $regex, PcreTarget $target): ?QuantifierNode
    {
        return self::repeatHeldApart($regex->pattern, self::namedOutsideClasses($regex->pattern), $regex->flags, $regex->source ?? '', $target, false);
    }

    /**
     * The repeat repeatMadePossessiveBesideProperty() finds, with the item
     * it is read against, or null: an engine that runs the pattern as
     * written finds "a_" with "/^\w+\p{Pc}$/u", as PCRE2 does under
     * "(*NO_AUTO_POSSESS)". A repeat that runs lazy counts as well,
     * "/^\w+?\p{Pc}$/u" finding nothing in "a_" either, from PCRE2 10.39 to
     * 10.50.
     *
     * @param PcreTarget|null $target the PCRE2 it runs on, null where any may be
     *
     * @return array{QuantifierNode, NodeInterface}|null the repeat, then the first item the pattern writes that it is held apart from
     */
    public static function repeatBesideProperty(RegexNode $regex, ?PcreTarget $target): ?array
    {
        $pattern = $regex->pattern;
        $named = self::namedOutsideClasses($pattern);
        if ([] === $named) {
            return null;
        }

        $reads = self::reads($pattern, $regex->flags, $regex->source ?? '', $target);
        $apart = static fn (string $one, string $other): bool => self::holdsApart($one, $other, $reads);
        foreach (self::repeatsBesideNamed($pattern, $named, $apart, false) as [$repeat, , $names]) {
            $items = [];
            foreach ($named as [$item, $name]) {
                if (\in_array($name, $names, true)) {
                    $items[] = $item;
                }
            }

            return [$repeat, $items[self::beside($pattern, $items)[$repeat]]];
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
        return self::decidesBesideProperty($pattern, $flags, $source, $target, 'brackets', static fn (): array => self::namedOutsideClasses($pattern), true);
    }

    /**
     * Whether writing once the one character a class writes several times,
     * "[\x{301}]" for "[\x{301}\x{301}]", may change which repeats PCRE2
     * makes possessive. It reads a class of one character as that character,
     * and compares one that writes it twice with nothing: from 10.43,
     * "/^\w+[\x{301}\x{301}]$/u" finds "a\u{301}" where "/^\w+[\x{301}]$/u"
     * finds nothing, and so does "/^\w+[\xFF\xFF]$/" under
     * fr_FR.ISO8859-1. Read wider than for one class: once such a class
     * stands beside "\w", every one of the pattern is kept.
     *
     * @param string $flags  the flags of the pattern
     * @param string $source the pattern as written, whose opening options may turn UCP on
     */
    public static function writtenOnceDecidesBesideARepeat(NodeInterface $pattern, CharClassNode $class, string $flags, string $source, PcreTarget $target): bool
    {
        $character = self::characterRepeated($class);
        if (null === $character) {
            return false;
        }

        if (!self::isMark($character)) {
            return self::lastByte($class) && self::bracketsDecideBesideLastByte($pattern, $flags, $target->locale);
        }

        return self::decidesBesideProperty($pattern, $flags, $source, $target, 'once', static function () use ($pattern): array {
            $named = [];
            foreach (self::nodesOutsideClasses($pattern) as $node) {
                $repeated = $node instanceof CharClassNode ? self::characterRepeated($node) : null;
                $name = null !== $repeated && self::isMark($repeated) ? self::MARK : self::nameOf($node);
                if (null !== $repeated ? self::MARK === $name : \in_array($name, ['w', '\p:xwd'], true)) {
                    $named[] = [$node, $name];
                }
            }

            return $named;
        }, false);
    }

    /**
     * Whether PCRE2 may make a repeat of the first item before the other
     * possessive however it is written, "\w+" as "\w++": "/^\w+\p{Pc}$/u"
     * finds nothing in "a_", as "/^\w++\p{Pc}$/u" does. So it may "\w+"
     * before the byte 0xFF (see repeatMadePossessiveBesideLastByte()).
     *
     * @param NodeInterface $pattern  the pattern the two stand in
     * @param NodeInterface $repeated what the repeat is of, as it is written: one of a group stays as written
     * @param string        $flags    the flags of the pattern
     * @param string        $source   the pattern as written, whose opening options may turn UCP on
     */
    public static function staysPossessiveWrittenGreedy(NodeInterface $pattern, NodeInterface $repeated, NodeInterface $next, string $flags, string $source, PcreTarget $target): bool
    {
        if (self::word($repeated) && self::lastByte($next) && self::mayReadLastByteAsNoWord($flags, $target->locale)) {
            return true;
        }

        $name = self::nameOf($repeated);
        $other = self::nameOf($next);

        return null !== $name && null !== $other && self::holdsApart($name, $other, self::reads($pattern, $flags, $source, $target));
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
            $reads = self::reads($regex->pattern, $regex->flags, $regex->source ?? '', $target);
            $names = self::itemsReadFromItsStart($regex->pattern);
            if (0 !== ($reads & self::TYPES_AS_PROPERTIES) && isset($names['S'])) {
                $names = array_diff_key($names, ['w' => true, '\p:xwd' => true] + self::PROPERTIES_HELD_APART['\p:xwd']);
            }

            foreach ($names as $name) {
                $starts = $starts || self::mayBeHeldApart($name, $reads);
            }

            foreach (self::repeatsThatMayEndIt($regex->pattern) as $repeat) {
                $name = QuantifierType::Possessive !== $repeat->type && self::repeatsSomeNumberOfTimes($repeat) ? self::nameOf($repeat->node) : null;
                $ends = $ends || (null !== $name && self::mayBeHeldApart($name, $reads));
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
        $repeats = '';
        $skippable = [];
        foreach (self::nodes($pattern) as $node) {
            if ($node instanceof QuantifierNode && self::standsInTheShape($node, null)) {
                $repeats .= self::groupLike($node->node) ? '1' : '0';
            }

            if (self::skippable($node)) {
                $skippable[] = self::brackets($node);
            }
        }

        return $spliced || [] !== $skippable ? [$repeats, ...$skippable] : [];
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
        return isset(self::groupsThatDecide($pattern, $flags)[0][$group]);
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
        return isset(self::groupsThatDecide($pattern, $flags)[1][$group]);
    }

    /**
     * Whether "a?" written for "a|" may change which repeats PCRE2 makes
     * possessive. It makes one of the "?" it did not have, on one character
     * before a group it may skip: "/(?:a|)(?:b)?+a/" finds "a", where
     * "/a?(?:b)?+a/" finds nothing. And it reads an empty alternative and an
     * item the match may skip apart, inside an atomic group or a possessive
     * repeat of a group, for a repeat before the two: "/a+(?>9a|)a/" finds
     * "aa", where "/a+(?>(?:9a)?)a/" finds nothing. Anywhere else the two
     * read alike, whatever the pattern holds: "(?:a|)" in
     * "/(?:a|)x\d+(?:b)?+c/" is "a?".
     *
     * @param AlternationNode $alternation one that holds an empty alternative
     * @param bool            $greedy      whether the "?" would run greedy: a lazy one is left as written
     * @param string          $flags       the flags of the pattern
     */
    public static function emptyAlternativeDecides(NodeInterface $pattern, AlternationNode $alternation, bool $greedy, string $flags): bool
    {
        [$beforeAGroup, $inAGroup] = self::alternationsThatDecide($pattern, $flags);

        return isset($inAGroup[$alternation]) || ($greedy && isset($beforeAGroup[$alternation]) && self::readsOneCharacter($alternation));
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
        $parents = self::parents($pattern);
        $places = self::places($pattern);
        $inForce = null;
        foreach ($repeats as $repeat) {
            // What follows the repeat decides for every group beside it: the
            // first one the pattern writes is named.
            if (isset($beside[$repeat]) && self::mayGiveBack($pattern, $repeat, $parents, $places, $inForce ??= CharSetAnalyzer::forRegex($regex, true)->inForce($pattern))) {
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
     * Whether PCRE2 compiles the node as one character, a class or a type,
     * whose repeat stands in no brackets.
     */
    public static function oneCharacter(NodeInterface $node): bool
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
     * @param \WeakMap<NodeInterface, NodeInterface>            $parents
     * @param \WeakMap<NodeInterface, int>                      $places
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer> $inForce
     */
    private static function mayGiveBack(NodeInterface $pattern, QuantifierNode $repeat, \WeakMap $parents, \WeakMap $places, \SplObjectStorage $inForce): bool
    {
        if (self::standsWhereACallRunsARepeat($pattern, $repeat)) {
            return true;
        }

        $following = ByteCharSet::empty();
        $from = $repeat;
        foreach (self::above($repeat, $parents) as $parent) {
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
        $parents = null;
        foreach ($repeats as [$repeat, $other]) {
            foreach (self::above($repeat, $parents ??= self::parents($pattern)) as $round) {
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
        $named = [];
        foreach (self::nodesOutsideClasses($pattern) as $node) {
            if ($node instanceof CharTypeNode && \in_array($node->value, ['S', 'h', 'v', 'R'], true)) {
                $named[] = [$node, $node->value];
            }
        }

        $read = [];
        foreach (self::repeatsBesideNamed($pattern, $named, static fn (string $one, string $other): bool => isset(self::BESIDE_NON_SPACE[$one][$other]), $groupsRead) as [$repeat, $name, $after]) {
            $shares = [];
            foreach ($after as $next) {
                $shared = self::BESIDE_NON_SPACE[$name][$next];
                $shares[$shared] = $shared;
            }

            $read[] = [$repeat, $shares];
        }

        return $read;
    }

    /**
     * The first repeat of an item PCRE2 holds apart from one it may read
     * from the repeat, though they share a character (see heldApart()), or
     * null.
     *
     * @param list<array{NodeInterface, string}> $named      each item compared, with its name
     * @param PcreTarget|null                    $target     the PCRE2 it runs on, null where any may be
     * @param bool                               $groupsRead whether a repeat of a group reads its body, as
     *                                                       if each such group were taken out
     */
    private static function repeatHeldApart(NodeInterface $pattern, array $named, string $flags, string $source, ?PcreTarget $target, bool $groupsRead): ?QuantifierNode
    {
        if ([] === $named) {
            return null;
        }

        $reads = self::reads($pattern, $flags, $source, $target);
        $apart = static fn (string $one, string $other): bool => self::holdsApart($one, $other, $reads);
        foreach (self::repeatsBesideNamed($pattern, $named, $apart, $groupsRead) as [$repeat]) {
            return $repeat;
        }

        return null;
    }

    /**
     * Whether repeatHeldApart() finds a repeat among the items $named gives,
     * read once for a tree, its flags and its release: reading the pattern
     * again for each of its groups would take the square of their number.
     *
     * @param string                                         $asked which items these are
     * @param \Closure(): list<array{NodeInterface, string}> $named
     */
    private static function decidesBesideProperty(NodeInterface $pattern, string $flags, string $source, ?PcreTarget $target, string $asked, \Closure $named, bool $groupsRead): bool
    {
        [$readFor, $decided] = self::$besideProperty[$pattern] ?? [$source, []];
        $asked .= "\0".$flags."\0".self::readsOfRelease($target);
        if ($readFor !== $source || !isset($decided[$asked])) {
            $decided = $readFor === $source ? $decided : [];
            $decided[$asked] = null !== self::repeatHeldApart($pattern, $named(), $flags, $source, $target, $groupsRead);
            self::$besideProperty ??= new \WeakMap();
            self::$besideProperty[$pattern] = [$source, $decided];
        }

        return $decided[$asked];
    }

    /**
     * Each node outside a class the table compares by a name, with that name
     * (see nameOf()), or none where the pattern writes neither a property
     * nor a mark: two types are never held apart by mistake, and few
     * patterns hold more.
     *
     * @return list<array{NodeInterface, string}>
     */
    private static function namedOutsideClasses(NodeInterface $pattern): array
    {
        $named = [];
        $typesAlone = true;
        /** @var array<string, array{string|null}> $names */
        $names = [];
        foreach (self::nodesOutsideClasses($pattern) as $node) {
            // A long pattern writes one property many times.
            $name = $node instanceof UnicodePropNode ? ($names[$node->prop] ??= [self::nameOf($node)])[0] : self::nameOf($node);
            if (null !== $name) {
                $named[] = [$node, $name];
                $typesAlone = $typesAlone && $node instanceof CharTypeNode;
            }
        }

        return $typesAlone ? [] : $named;
    }

    /**
     * What PCRE2 reads in the pattern, of what a pair it holds apart may
     * need to share a character there: the bits heldApart() asks for.
     *
     * @param PcreTarget|null $target the PCRE2 it runs on, null where any may be
     */
    private static function reads(NodeInterface $pattern, string $flags, string $source, ?PcreTarget $target): int
    {
        $reads = self::readsOfRelease($target) | (self::readsUcp($flags, $source) ? self::TYPES_AS_PROPERTIES : 0);
        $readsCases = 0 !== ($reads & self::CASES_READ_ALIKE) && (str_contains($flags, 'i') || self::namesCaseless($pattern));

        return $readsCases ? $reads : $reads & ~self::CASES_READ_ALIKE;
    }

    /**
     * What the release alone decides of reads(): every bit any release may
     * read where none is given.
     */
    private static function readsOfRelease(?PcreTarget $target): int
    {
        if (null === $target) {
            return self::MARKS_IN_WORDS | self::SCRIPT_EXTENSIONS | self::REFUSED_HELD_APART | self::CASES_READ_ALIKE;
        }

        return ($target->supports(PcreFeature::UcpWordTakesMarksAndConnectors) ? self::MARKS_IN_WORDS : 0)
            | ($target->supports(PcreFeature::LoosePropertyNames) ? self::SCRIPT_EXTENSIONS : 0)
            | ($target->supports(PcreFeature::RefusedPropertiesOfOneKindShareACharacter) ? 0 : self::REFUSED_HELD_APART)
            | ($target->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters) ? self::CASES_READ_ALIKE : 0);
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
     * Whether PCRE2 holds the two items apart though they may share a
     * character, reading in the pattern what reads() says it reads.
     */
    private static function holdsApart(string $one, string $other, int $reads): bool
    {
        $needs = self::heldApart($one, $other);

        return null !== $needs && 0 === ($needs & ~$reads);
    }

    /**
     * What PCRE2 must read in the pattern (see reads()) to hold the two
     * items apart though they may share a character, or null where it never
     * does: 0 where it always does.
     */
    private static function heldApart(string $one, string $other): ?int
    {
        $types = isset(self::PROPERTY_OF_A_TYPE[$one]) || isset(self::PROPERTY_OF_A_TYPE[$other]) ? self::TYPES_AS_PROPERTIES : 0;
        $one = self::PROPERTY_OF_A_TYPE[$one] ?? $one;
        $other = self::PROPERTY_OF_A_TYPE[$other] ?? $other;
        $needs = self::PROPERTIES_HELD_APART[$one][$other] ?? self::PROPERTIES_HELD_APART[$other][$one] ?? null;
        if (null !== $needs) {
            return $types | $needs;
        }

        $kind = self::kindCompared($one);
        if ($one === $other || null === $kind || $kind !== self::kindCompared($other)) {
            return null;
        }

        $refused = [str_starts_with($one, '\P'), str_starts_with($other, '\P')];
        if ('script' === $kind) {
            return self::scriptsHeldApart($one, $other, $refused);
        }

        // Two categories that are taken share a character where PCRE2 finds
        // one.
        return [true, true] === $refused ? $types | self::REFUSED_HELD_APART : null;
    }

    /**
     * What PCRE2 must read to hold two scripts apart though they may share a
     * character (see heldApart()). It compares two scripts by their names:
     * two that differ are held apart where both are refused, and where both
     * are taken, unless each names the script alone, "\p{sc:Han}", as no
     * character is of two. A script is held apart from a refused one that is
     * itself, where the characters its extensions add, "\p{Han}", are among
     * those "\P{sc:Han}" takes; not from its own refusal, nor from that of
     * another.
     *
     * @param array{bool, bool} $refused whether each is refused
     */
    private static function scriptsHeldApart(string $one, string $other, array $refused): ?int
    {
        [$table, $script] = explode(':', substr($one, 3), 2) + ['', ''];
        [$otherTable, $otherScript] = explode(':', substr($other, 3), 2) + ['', ''];
        $extended = 'scx' === $table || 'scx' === $otherTable;
        if ($refused[0] === $refused[1]) {
            return match (true) {
                $script === $otherScript => null,
                $refused[0] => self::REFUSED_HELD_APART,
                default => $extended ? self::SCRIPT_EXTENSIONS : null,
            };
        }

        // Two names not known here may name one script (see scriptNamed()).
        $itself = $script === $otherScript || ('?' === $script[0] && '?' === $otherScript[0]);
        $adds = ($refused[0] ? $otherTable : $table) === 'scx' && ($refused[0] ? $table : $otherTable) === 'sc';

        return $itself && $adds ? self::SCRIPT_EXTENSIONS : null;
    }

    /**
     * Whether PCRE2 may hold the item apart from some other one though they
     * share a character.
     *
     * @param int $reads what PCRE2 reads in the pattern (see reads())
     */
    private static function mayBeHeldApart(string $name, int $reads): bool
    {
        $types = isset(self::PROPERTY_OF_A_TYPE[$name]) ? self::TYPES_AS_PROPERTIES : 0;
        $name = self::PROPERTY_OF_A_TYPE[$name] ?? $name;
        $kind = self::kindCompared($name);
        $needs = [...array_values(self::PROPERTIES_HELD_APART[$name] ?? []), ...array_column(self::PROPERTIES_HELD_APART, $name)];
        if (null !== $kind && str_starts_with($name, '\P')) {
            $needs[] = self::REFUSED_HELD_APART;
        }

        if ('script' === $kind) {
            $needs[] = self::SCRIPT_EXTENSIONS;
        }

        return [] !== array_filter($needs, static fn (int $needed): bool => 0 === (($types | $needed) & ~$reads));
    }

    /**
     * The kind of a property PCRE2 compares with another of its kind alone:
     * a general category, a particular one, or a script; null for a type and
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
     * by its name (see nameOfProperty()); and a mark or a connector other
     * than "_", written out or alone in a class, by MARK, as "\w" alone is
     * compared with it. Null for anything else.
     */
    private static function nameOf(NodeInterface $node): ?string
    {
        if ($node instanceof CharTypeNode) {
            return $node->value;
        }

        if ($node instanceof UnicodePropNode) {
            return self::nameOfProperty($node->prop);
        }

        $character = self::isClass($node) ? self::characterAlone($node) : self::characterOf($node);

        return null !== $character && self::isMark($character) ? self::MARK : null;
    }

    /**
     * Whether the character, past ASCII, is a mark or a connector "\w" takes
     * from PCRE2 10.43, by the properties of the running engine, as every
     * class is read.
     */
    private static function isMark(string $character): bool
    {
        return 1 === LibraryPcre::match('/^[\p{Mn}\p{Pc}]$/uD', $character);
    }

    /**
     * The name PCRE2 compares a property by, after "\p:", or "\P:" where it
     * is refused: a category or a property of PCRE2's own as it looks the
     * name up, "\p:pc"; a script after its table, "\p:sc:greek" for its own
     * characters and "\p:scx:greek" for those of its extensions, as a bare
     * name reads. Null for a binary property and a Bidi class, which it
     * compares with nothing.
     */
    private static function nameOfProperty(string $property): ?string
    {
        $name = Ascii::lower(str_replace([' ', "\t", "\n", "\v", "\f", "\r", '_', '-'], '', trim($property, '{}')));
        $sign = str_starts_with($name, '^') ? '\P:' : '\p:';
        $name = ltrim($name, '^');
        if (1 === \strlen($name) || str_contains(self::OTHER_NAMES.self::PARTICULAR_CATEGORIES, ' '.$name.' ')) {
            return $sign.$name;
        }

        $separator = strcspn($name, ':=');
        if ($separator === \strlen($name)) {
            // A name no release knows is read as a script's.
            return null === PropertyNames::firstReleaseKnowing('sc:'.$name, true) && null !== PropertyNames::firstReleaseKnowing($name, true)
                ? null
                : $sign.'scx:'.self::scriptNamed($name);
        }

        $table = substr($name, 0, $separator);
        if (\in_array($table, ['bc', 'bidiclass'], true)) {
            return null;
        }

        return $sign.(\in_array($table, ['sc', 'script'], true) ? 'sc:' : 'scx:').self::scriptNamed(substr($name, $separator + 1));
    }

    /**
     * The script a name or a four-letter code stands for, "greek" for
     * "grek"; the name after a "?" where it is not known here, as those of
     * the scripts later than Unicode 14 are not: two such names may stand
     * for one script.
     */
    private static function scriptNamed(string $name): string
    {
        $known = PropertyNames::readBefore1040('sc:'.$name, true, new PcreTarget(\PHP_VERSION_ID, '10.40', CharacterTables::BUILT_IN), new PcreTarget(\PHP_VERSION_ID, '10.39', CharacterTables::BUILT_IN));

        return null === $known ? '?'.$name : Ascii::lower($known[1]);
    }

    /**
     * The character a class holds alone, as PCRE2 reads it as that
     * character: written once, as a range from itself to itself, or as all
     * an extended class holds outside any other class. Null for any other
     * class: PCRE2 compares one of several members, or that writes one of
     * them twice, with nothing here.
     */
    private static function characterAlone(NodeInterface $class): ?string
    {
        $member = $class instanceof ExtendedCharClassNode || ($class instanceof CharClassNode && !$class->isNegated) ? $class->expression : null;
        if ($member instanceof RangeNode && $class instanceof CharClassNode) {
            $character = self::characterOf($member->start);

            return $character === self::characterOf($member->end) ? $character : null;
        }

        return null === $member ? null : self::characterOf($member);
    }

    /**
     * The one character past ASCII a class writes several times, as itself
     * or as a range from itself to itself, or null.
     */
    private static function characterRepeated(CharClassNode $class): ?string
    {
        if ($class->isNegated || !$class->expression instanceof AlternationNode) {
            return null;
        }

        $characters = [];
        foreach ($class->expression->alternatives as $member) {
            foreach ($member instanceof RangeNode ? [$member->start, $member->end] : [$member] as $written) {
                $character = self::characterOf($written);
                if (null === $character || ([] !== $characters && !isset($characters[$character]))) {
                    return null;
                }

                $characters[$character] = $character;
            }
        }

        return array_values($characters)[0] ?? null;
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
     * The repeats, some number of times and not possessive, of a named item
     * that is apart, as $apart says, from one PCRE2 may read from the
     * repeat (see beside()), in the order the pattern writes them: each with
     * that name, and the names of those apart from it. Given one at a time,
     * so that a caller stops at the first that settles its answer.
     *
     * The names read from a repeat are the bits of a string, one for each
     * name of the pattern: a list of them for each repeat took the square of
     * the number of the two.
     *
     * @param list<array{NodeInterface, string}> $named      each item PCRE2 compares, with its name
     * @param \Closure(string, string): bool     $apart      whether the item of the first name is apart from that of the second
     * @param bool                               $groupsRead whether a repeat of a group reads its body, as
     *                                                       if each such group were taken out
     *
     * @return \Generator<int, array{QuantifierNode, string, list<string>}>
     */
    private static function repeatsBesideNamed(NodeInterface $pattern, array $named, \Closure $apart, bool $groupsRead): \Generator
    {
        /** @var \WeakMap<NodeInterface, string> $names */
        $names = new \WeakMap();
        /** @var array<string, string> $bits */
        $bits = [];
        foreach ($named as [$node, $name]) {
            $names[$node] = $name;
            $bits[$name] ??= str_repeat("\0", intdiv(\count($bits), 8)).\chr(1 << \count($bits) % 8);
        }

        $repeats = [];
        foreach ([] === $named ? [] : self::nodesOutsideClasses($pattern) as $node) {
            if ($node instanceof QuantifierNode && QuantifierType::Possessive !== $node->type && self::repeatsSomeNumberOfTimes($node)) {
                // A group in a group goes with it: "/^(?:(?:\v))+\S\z/".
                $operand = $node->node;
                while ($groupsRead && $operand instanceof GroupNode) {
                    $operand = $operand->child;
                }

                if (isset($names[$operand])) {
                    $repeats[] = [$node, $names[$operand]];
                }
            }
        }

        // Read once a repeat is there, as few patterns hold one.
        if ([] === $repeats) {
            return;
        }

        /** @var \WeakMap<NodeInterface, string> $read */
        $read = new \WeakMap();
        foreach ($named as [$node, $name]) {
            $read[$node] = $bits[$name];
        }

        $join = static fn (string $one, string $other): string => $one | $other;
        $after = self::readAfterEach($pattern, $read, $join);
        /** @var array<string, string> $asked */
        $asked = [];
        foreach ($repeats as [$repeat, $name]) {
            $asked[$name] ??= array_reduce(array_filter($bits, static fn (string $other): bool => $apart($name, $other), \ARRAY_FILTER_USE_KEY), $join, '');
            $follow = $asked[$name] & ($after[$repeat] ?? '');
            if ('' !== trim($follow, "\0")) {
                yield [$repeat, $name, array_keys(array_filter($bits, static fn (string $bit): bool => '' !== trim($bit & $follow, "\0")))];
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
     * The groups whose brackets decide which repeats PCRE2 makes possessive,
     * as groupDecides() and groupDecidesBesideARepeat() read them.
     *
     * @return array{\WeakMap<NodeInterface, true>, \WeakMap<NodeInterface, true>}
     */
    private static function groupsThatDecide(NodeInterface $pattern, string $flags): array
    {
        self::$groupsThatDecide ??= new \WeakMap();
        $ungreedy = (int) str_contains($flags, 'U');
        $read = self::$groupsThatDecide[$pattern] ?? [];
        if (!isset($read[$ungreedy])) {
            $lazy = self::lazySpelling($pattern, $flags);
            $whole = self::groupsReadWhole($pattern, $lazy);
            $holdsACall = [] !== array_filter(self::nodes($pattern), static fn (NodeInterface $node): bool => $node instanceof SubroutineNode);
            $read[$ungreedy] = [$whole, $holdsACall ? $whole : self::groupsReadBesideARepeat($pattern, $lazy)];
            self::$groupsThatDecide[$pattern] = $read;
        }

        return $read[$ungreedy];
    }

    /**
     * The groups without which the pattern has another shape (see shape()),
     * a repeat written as $lazy says not counted, and holds a repeat of one
     * character before a group the engine may skip, with the brackets or
     * without them (see repeatBeforeSkippableGroup()).
     *
     * @return \WeakMap<NodeInterface, true>
     */
    private static function groupsReadWhole(NodeInterface $pattern, ?QuantifierType $lazy): \WeakMap
    {
        /** @var \WeakMap<NodeInterface, true> $decide */
        $decide = new \WeakMap();
        $nodes = self::nodes($pattern);
        $skippable = array_values(array_filter($nodes, self::skippable(...)));
        $last = end($skippable);
        if (false === $last) {
            return $decide;
        }

        // The brackets of such a group stand in the shape, and those of the
        // operand of a repeat where they hold one character.
        /** @var \WeakMap<NodeInterface, true> $inTheShape */
        $inTheShape = new \WeakMap();
        foreach ($skippable as $node) {
            $inTheShape[$node] = true;
        }

        $asWritten = null !== self::repeatBeforeSkippableGroup($pattern, $lazy);
        $inARound = self::inARoundWith($nodes, $skippable);
        /** @var \WeakMap<NodeInterface, QuantifierNode> $repeats */
        $repeats = new \WeakMap();
        foreach ($nodes as $node) {
            if (isset($inTheShape[$node]) && ($node instanceof SequenceNode || $node instanceof AlternationNode || $node instanceof QuantifierNode || $node instanceof GroupNode)) {
                foreach ($node->getChildren() as $child) {
                    $inTheShape[$child] = true;
                }
            }

            if ($node instanceof QuantifierNode) {
                $repeats[$node->node] = $node;
            }

            if (!$node instanceof GroupNode) {
                continue;
            }

            // The repeat of one character taking the group out makes.
            $made = isset($repeats[$node]) && !self::groupLike($node->child) ? $repeats[$node] : null;
            if (!isset($inTheShape[$node]) && (null === $made || !self::standsInTheShape($made, $lazy))) {
                continue;
            }

            if ($asWritten || (null !== $made && self::counts($made, $lazy)
                && ($made->getEndPosition() <= $last->getStartPosition() || ($inARound[$made] ?? 0) > (int) self::skippable($made)))
            ) {
                $decide[$node] = true;
            }
        }

        return $decide;
    }

    /**
     * The groups whose brackets the engine reads for a repeat that stands
     * beside a group it may skip: the repeat's own, or those that stand
     * beside it.
     *
     * @return \WeakMap<NodeInterface, true>
     */
    private static function groupsReadBesideARepeat(NodeInterface $pattern, ?QuantifierType $lazy): \WeakMap
    {
        /** @var \WeakMap<NodeInterface, true> $decide */
        $decide = new \WeakMap();
        $nodes = self::nodes($pattern);
        $skippable = array_values(array_filter($nodes, self::skippable(...)));
        if ([] === $skippable) {
            return $decide;
        }

        $skipped = self::beside($pattern, $skippable);
        /** @var \WeakMap<NodeInterface, true> $repeats */
        $repeats = new \WeakMap();
        foreach ($nodes as $node) {
            if (!$node instanceof QuantifierNode || !isset($skipped[$node]) || !self::counts($node, $lazy)) {
                continue;
            }

            if (!self::groupLike($node->node)) {
                $repeats[$node] = true;
            } elseif ($node->node instanceof GroupNode && !self::groupLike($node->node->child)) {
                $decide[$node->node] = true;
            }
        }

        $read = self::readFrom($pattern, $repeats);
        foreach ($nodes as $node) {
            if ($node instanceof GroupNode && isset($read[$node])) {
                $decide[$node] = true;
            }
        }

        return $decide;
    }

    /**
     * The nodes of the pattern that stand beside a group the engine may
     * skip, then those inside such a group it reads for a repeat of one
     * character that stands beside one, a repeat that runs lazy not counted.
     *
     * @return array{\WeakMap<NodeInterface, int>, \WeakMap<NodeInterface, true>}
     */
    private static function alternationsThatDecide(NodeInterface $pattern, string $flags): array
    {
        self::$alternationsThatDecide ??= new \WeakMap();
        $ungreedy = (int) str_contains($flags, 'U');
        $read = self::$alternationsThatDecide[$pattern] ?? [];
        if (!isset($read[$ungreedy])) {
            $read[$ungreedy] = self::readAlternations($pattern, self::lazySpelling($pattern, $flags));
            self::$alternationsThatDecide[$pattern] = $read;
        }

        return $read[$ungreedy];
    }

    /**
     * alternationsThatDecide() as it is read, once for each pattern.
     *
     * @return array{\WeakMap<NodeInterface, int>, \WeakMap<NodeInterface, true>}
     */
    private static function readAlternations(NodeInterface $pattern, ?QuantifierType $lazy): array
    {
        /** @var \WeakMap<NodeInterface, true> $inAGroup */
        $inAGroup = new \WeakMap();
        $nodes = self::nodes($pattern);
        $skippable = array_values(array_filter($nodes, self::skippable(...)));
        if ([] === $skippable) {
            /** @var \WeakMap<NodeInterface, int> $none */
            $none = new \WeakMap();

            return [$none, $inAGroup];
        }

        $beforeAGroup = self::beside($pattern, $skippable);
        /** @var \WeakMap<NodeInterface, true> $repeats */
        $repeats = new \WeakMap();
        foreach ($nodes as $node) {
            if ($node instanceof QuantifierNode && isset($beforeAGroup[$node]) && !self::groupLike($node->node) && self::counts($node, $lazy)) {
                $repeats[$node] = true;
            }
        }

        // Each node is read after the one around it.
        $read = self::readFrom($pattern, $repeats);
        /** @var \WeakMap<NodeInterface, true> $inside */
        $inside = new \WeakMap();
        foreach ($skippable as $node) {
            $inside[$node] = true;
        }
        foreach ($nodes as $node) {
            if (!isset($inside[$node])) {
                continue;
            }

            foreach ($node->getChildren() as $child) {
                $inside[$child] = true;
            }
            if (isset($read[$node])) {
                $inAGroup[$node] = true;
            }
        }

        return [$beforeAGroup, $inAGroup];
    }

    /**
     * Whether each alternative with something in it reads one character, or
     * repeats one: a quantifier after it stands in no brackets.
     */
    private static function readsOneCharacter(AlternationNode $alternation): bool
    {
        foreach ($alternation->alternatives as $alternative) {
            $only = $alternative instanceof SequenceNode && 1 === \count($alternative->children) ? $alternative->children[0] : $alternative;
            $item = $only instanceof QuantifierNode ? $only->node : $only;
            if (!self::oneCharacter($item) && ($item instanceof SequenceNode ? [] !== $item->children : !$item instanceof LiteralNode)) {
                return false;
            }
        }

        return true;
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
     * Whether the shape of the pattern (see shape()) says of the repeat
     * whether it is written as a group: one some number of times or
     * possessive, and not written as $lazy says a repeat that runs lazy is.
     */
    private static function standsInTheShape(QuantifierNode $node, ?QuantifierType $lazy): bool
    {
        return (QuantifierType::Possessive === $node->type || self::repeatsSomeNumberOfTimes($node)) && $lazy !== $node->type;
    }

    /**
     * Each node of the tree, a node before its children, in the order the
     * pattern writes them.
     *
     * @return list<NodeInterface>
     */
    private static function nodes(NodeInterface $pattern): array
    {
        $nodes = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            $nodes[] = $node;
            array_push($pending, ...array_reverse($node->getChildren()));
        }

        return $nodes;
    }

    /**
     * nodes() without those a class holds: PCRE2 reads a class whole, and
     * "[\S]" is no "\S" to it.
     *
     * @return list<NodeInterface>
     */
    private static function nodesOutsideClasses(NodeInterface $pattern): array
    {
        $nodes = [];
        $pending = [$pattern];
        while (null !== $node = array_pop($pending)) {
            $nodes[] = $node;
            if (!self::isClass($node)) {
                array_push($pending, ...array_reverse($node->getChildren()));
            }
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
     * The node around each node of the tree but the pattern itself: one
     * link each, where the list of all those above each took the square of
     * the depth of a pattern of nested groups.
     *
     * @return \WeakMap<NodeInterface, NodeInterface>
     */
    private static function parents(NodeInterface $pattern): \WeakMap
    {
        /** @var \WeakMap<NodeInterface, NodeInterface> $parents */
        $parents = new \WeakMap();
        foreach (self::nodes($pattern) as $node) {
            foreach ($node->getChildren() as $child) {
                $parents[$child] = $node;
            }
        }

        return $parents;
    }

    /**
     * The nodes above the node, the nearest first, the pattern last.
     *
     * @param \WeakMap<NodeInterface, NodeInterface> $parents
     *
     * @return \Generator<int, NodeInterface>
     */
    private static function above(NodeInterface $node, \WeakMap $parents): \Generator
    {
        while (null !== $node = $parents[$node] ?? null) {
            yield $node;
        }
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
        /** @var \WeakMap<NodeInterface, int> $places */
        $places = new \WeakMap();
        foreach ($wanted as $place => $node) {
            $places[$node] = $place;
        }

        return self::readAfterEach($pattern, $places, static fn (int $one, int $other): int => min($one, $other));
    }

    /**
     * For each node of the pattern outside a class, what is read of the
     * nodes that stand beside it (see beside()), joined; nothing where none
     * of them reads anything. Each node is read twice, whatever the depth of
     * the pattern: from its start, once the nodes it holds are, then from
     * its end, once the node around it is.
     *
     * @template T of int|string
     *
     * @param \WeakMap<NodeInterface, T> $read what is read of a node itself
     * @param \Closure(T, T): T          $join
     *
     * @return \WeakMap<NodeInterface, T>
     */
    private static function readAfterEach(NodeInterface $pattern, \WeakMap $read, \Closure $join): \WeakMap
    {
        // What is read from the start of each node, itself included, and
        // whether it may match nothing: the nodes in it are answered before
        // it.
        /** @var \WeakMap<NodeInterface, T> $within */
        $within = clone $read;
        /** @var \WeakMap<NodeInterface, bool> $empty */
        $empty = new \WeakMap();
        $nodes = self::nodesOutsideClasses($pattern);
        foreach (array_reverse($nodes) as $node) {
            $empty[$node] = self::mayMatchNothing($node, $empty);
            foreach (self::isClass($node) ? [] : $node->getChildren() as $child) {
                if (isset($within[$child])) {
                    $within[$node] = isset($within[$node]) ? $join($within[$node], $within[$child]) : $within[$child];
                }

                if ($node instanceof SequenceNode && !$empty[$child]) {
                    break;
                }
            }
        }

        // Then what is read after each, from the node around it down.
        /** @var \WeakMap<NodeInterface, T> $after */
        $after = new \WeakMap();
        foreach ($nodes as $node) {
            $next = $after[$node] ?? null;
            if ($node instanceof QuantifierNode && self::runsMoreThanOnce($node) && isset($within[$node->node])) {
                $next = null === $next ? $within[$node->node] : $join($next, $within[$node->node]);
            }

            foreach (self::isClass($node) ? [] : array_reverse($node->getChildren()) as $child) {
                if (null !== $next) {
                    $after[$child] = $next;
                }

                if ($node instanceof SequenceNode) {
                    $first = $within[$child] ?? null;
                    $next = null === $next || !$empty[$child] ? $first : (null === $first ? $next : $join($next, $first));
                }
            }
        }

        return $after;
    }

    /**
     * The nodes that stand beside one of those given (see beside()): the
     * same reading the other way, from each of them to what follows it.
     *
     * @param \WeakMap<NodeInterface, true> $from
     *
     * @return \WeakMap<NodeInterface, true>
     */
    private static function readFrom(NodeInterface $pattern, \WeakMap $from): \WeakMap
    {
        // Whether the engine reads past the end of each node from one of
        // those it holds, itself included, and whether it may match nothing:
        // the nodes in it are answered before it.
        /** @var \WeakMap<NodeInterface, bool> $past */
        $past = new \WeakMap();
        /** @var \WeakMap<NodeInterface, bool> $empty */
        $empty = new \WeakMap();
        $nodes = self::nodesOutsideClasses($pattern);
        foreach (array_reverse($nodes) as $node) {
            $empty[$node] = self::mayMatchNothing($node, $empty);
            $through = false;
            foreach (self::isClass($node) ? [] : $node->getChildren() as $child) {
                $through = $past[$child] || ($through && (!$node instanceof SequenceNode || $empty[$child]));
            }
            $past[$node] = $through || isset($from[$node]);
        }

        // Then the nodes it reads the start of, from the node around each.
        /** @var \WeakMap<NodeInterface, true> $read */
        $read = new \WeakMap();
        foreach ($nodes as $node) {
            $reads = isset($read[$node]) || ($node instanceof QuantifierNode && self::runsMoreThanOnce($node) && $past[$node->node]);
            foreach (self::isClass($node) ? [] : $node->getChildren() as $child) {
                if ($reads) {
                    $read[$child] = true;
                }

                if ($node instanceof SequenceNode) {
                    $reads = $past[$child] || ($reads && $empty[$child]);
                }
            }
        }

        return $read;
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
     * The nodes that stand in a group compiled once per round with one of
     * those wanted, which each round compiles before the next, each with how
     * many of them the outermost such group holds.
     *
     * @param list<NodeInterface> $nodes  the nodes of the pattern, in the order it writes them
     * @param list<NodeInterface> $wanted
     *
     * @return \WeakMap<NodeInterface, int>
     */
    private static function inARoundWith(array $nodes, array $wanted): \WeakMap
    {
        /** @var \WeakMap<NodeInterface, int> $holds */
        $holds = new \WeakMap();
        foreach ($wanted as $node) {
            $holds[$node] = 1;
        }

        foreach (array_reverse($nodes) as $node) {
            foreach ($node->getChildren() as $child) {
                if (isset($holds[$child])) {
                    $holds[$node] = ($holds[$node] ?? 0) + $holds[$child];
                }
            }
        }

        /** @var \WeakMap<NodeInterface, int> $inARound */
        $inARound = new \WeakMap();
        foreach ($nodes as $node) {
            $held = $inARound[$node] ?? ($node instanceof QuantifierNode && self::compiledMoreThanOnce($node) ? $holds[$node->node] ?? 0 : 0);
            foreach ($held > 0 ? $node->getChildren() : [] as $child) {
                $inARound[$child] = $held;
            }
        }

        return $inARound;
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
    private static function skippable(NodeInterface $node): bool
    {
        if ($node instanceof QuantifierNode) {
            if (QuantifierType::Possessive !== $node->type) {
                return false;
            }

            return self::groupLike($node->node)
                && (null === $node->bounds || 0 === $node->bounds->min || self::mayMatchNothing($node->node));
        }

        return $node instanceof GroupNode && GroupType::Atomic === $node->type && self::mayMatchNothing($node->child);
    }

    /**
     * Whether the node may match the empty string; true for anything not
     * read here, a sequence whose parts each may too.
     *
     * @param \WeakMap<NodeInterface, bool>|null $known the answer for nodes already asked about: every node of a
     *                                                  pattern is answered in linear time once those it holds are
     */
    private static function mayMatchNothing(NodeInterface $node, ?\WeakMap $known = null): bool
    {
        if (isset($known[$node])) {
            return $known[$node];
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if (!self::mayMatchNothing($child, $known)) {
                    return false;
                }
            }
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if (self::mayMatchNothing($alternative, $known)) {
                    return true;
                }
            }

            return false;
        }

        return match (true) {
            $node instanceof LiteralNode => '' === $node->value,
            self::oneCharacter($node) => false,
            $node instanceof GroupNode => !\in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::Atomic, GroupType::BranchReset, GroupType::InlineFlags], true) || self::mayMatchNothing($node->child, $known),
            $node instanceof QuantifierNode => null === $node->bounds || 0 === $node->bounds->min || self::mayMatchNothing($node->node, $known),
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

    /**
     * The brackets of a node, each character read alike: "(?>[0-9]*)" and
     * "(?>\d*)" have the same, "(?>(?:b)?)" and "(?>b?)" do not.
     */
    private static function brackets(NodeInterface $node): string
    {
        if ($node instanceof SequenceNode || $node instanceof AlternationNode) {
            $parts = [];
            foreach ($node instanceof SequenceNode ? $node->children : $node->alternatives as $child) {
                $parts[] = self::brackets($child);
            }

            return $node instanceof SequenceNode ? \sprintf('s(%s)', implode(',', $parts)) : \sprintf('a(%s)', implode('|', $parts));
        }

        return match (true) {
            self::oneCharacter($node) => 'c',
            $node instanceof QuantifierNode => \sprintf('q%s%s(%s)', serialize($node->bounds), $node->type->name, self::brackets($node->node)),
            $node instanceof GroupNode => \sprintf('g%s(%s)', $node->type->name, self::brackets($node->child)),
            default => serialize(RewriteSites::shape($node)),
        };
    }
}
