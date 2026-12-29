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

namespace PHPRegex\Parser\Hir;

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\PropertyNames;
use PHPRegex\Parser\Text\Ascii;

/**
 * The exact set of characters one atom matches, asked of the running PCRE:
 * the atom runs over a subject holding every character of the alphabet
 * once, in order, and each run of matches is a range of the set. The answer
 * is kept for the process, keyed by the atom and its options, and emptied
 * with the library's other caches. The probe is the library's own regex: it
 * runs under the library's floor of PCRE limits, whatever the caller set.
 *
 * Under /u some atoms are answered without a scan of their own. A character
 * is itself. A class is the union of its members, unless the ASCII options
 * bear on one: each type, property or POSIX class asked as an atom of its
 * own, so scanned once whatever class holds it, the characters and ranges
 * read as written, a negated class the rest of the alphabet. Under "i" the
 * other cases of the characters past ASCII are asked once for the class,
 * over the characters that may have another case and not over every one. A
 * letter of ASCII has its pair, but "k" and "s", which Unicode folds past
 * ASCII, and "i" and "I" under "(*TURKISH_CASING)": each is asked once for
 * all the classes behind the same start options (see withOtherCases()). A
 * letter of ASCII read alone may follow the tables of the locale (see
 * readAlone()), and so do "[:ascii:]" and what an option of "a" keeps to
 * ASCII (see readsTables()): those are scanned under that locale, and kept
 * for it. A negated type or property is the rest of the alphabet, the
 * dot under "s" is all of it, and every general category is read from one
 * scan of all of them. A class the parser does not read as members it knows
 * is scanned whole.
 *
 * @internal
 */
final class ClassSetProvider
{
    /**
     * Where each UTF-8 length starts in the Unicode subject: one byte up to
     * U+007F, two up to U+07FF, three up to U+FFFF but the surrogates, four
     * beyond.
     */
    private const TWO_BYTES_AT = 0x80;

    private const THREE_BYTES_AT = 0x80 + 0x780 * 2;

    private const AFTER_SURROGATES_AT = self::THREE_BYTES_AT + (0xD800 - 0x800) * 3;

    private const FOUR_BYTES_AT = self::AFTER_SURROGATES_AT + (0x10000 - 0xE000) * 3;

    /**
     * The delimiters a probe may be written with, none of them a character
     * the probe writes around the atom ("(*NO_JIT)", "(?i:", ")++") nor a
     * bracket: the usual ones first, then the punctuation and the control
     * characters PHP takes as delimiters.
     */
    private const DELIMITERS = [
        '/', '#', '~', '%', '!', '@', ';', '"', "'", ',', '&', '`', '=',
        "\x01", "\x02", "\x03", "\x04", "\x05", "\x06", "\x07", "\x08",
        "\x0E", "\x0F", "\x10", "\x11", "\x12", "\x13", "\x14", "\x15", "\x16", "\x17",
        "\x18", "\x19", "\x1A", "\x1B", "\x1C", "\x1D", "\x1E", "\x1F", "\x7F",
    ];

    /**
     * How many characters one engine call scans.
     */
    private const BLOCK_SIZE = 16384;

    /**
     * The characters Unicode folds across the ASCII boundary, which "r"
     * keeps apart: "K", "S", "k", "s", the long s and the Kelvin sign.
     */
    private const FOLDED_ACROSS_ASCII = [0x4B, 0x53, 0x6B, 0x73, 0x17F, 0x212A];

    /**
     * "I", "i", the capital dotted I and the small dotless i, which
     * (*TURKISH_CASING) folds together, and "r" apart.
     */
    private const TURKISH_I = [0x49, 0x69, 0x130, 0x131];

    /**
     * What an "r" for the whole pattern is written as.
     */
    private const CASELESS_RESTRICT = '(*CASELESS_RESTRICT)';

    /**
     * A property, or a class made of types, properties and POSIX classes
     * alone: "r" parts letters written, and it writes none.
     */
    private const WRITES_NO_LETTER = '/^(?:(?<property>\\\\[pP](?:\{[^{}]*+\}|[A-Za-z]))|\[\^?(?:(?&property)|\\\\[dDsSwWhHvV]|\[:\^?[a-z]++:\])++\])$/D';

    /**
     * The general categories caseless matching leaves as they are: all but
     * Lu, Ll and Lt, which it reads otherwise from PCRE2 10.45.
     */
    private const CASE_FREE_CATEGORIES = [
        'L', 'Lm', 'Lo', 'M', 'Mn', 'Mc', 'Me', 'N', 'Nd', 'Nl', 'No',
        'P', 'Pc', 'Pd', 'Ps', 'Pe', 'Pi', 'Pf', 'Po', 'S', 'Sm', 'Sc', 'Sk', 'So',
        'Z', 'Zs', 'Zl', 'Zp', 'C', 'Cc', 'Cf', 'Cs', 'Co', 'Cn',
    ];

    /**
     * The other three, as properties() names them.
     */
    private const CASE_CATEGORIES = ['lu', 'll', 'lt'];

    /**
     * The general categories each character has exactly one of, and the
     * ones they make up.
     */
    private const LEAF_CATEGORIES = [
        'Lu', 'Ll', 'Lt', 'Lm', 'Lo', 'Mn', 'Mc', 'Me', 'Nd', 'Nl', 'No',
        'Pc', 'Pd', 'Ps', 'Pe', 'Pi', 'Pf', 'Po', 'Sm', 'Sc', 'Sk', 'So',
        'Zs', 'Zl', 'Zp', 'Cc', 'Cf', 'Cs', 'Co', 'Cn',
    ];

    private const MAJOR_CATEGORIES = [
        'L' => ['Lu', 'Ll', 'Lt', 'Lm', 'Lo'],
        'M' => ['Mn', 'Mc', 'Me'],
        'N' => ['Nd', 'Nl', 'No'],
        'P' => ['Pc', 'Pd', 'Ps', 'Pe', 'Pi', 'Pf', 'Po'],
        'S' => ['Sm', 'Sc', 'Sk', 'So'],
        'Z' => ['Zs', 'Zl', 'Zp'],
        'C' => ['Cc', 'Cf', 'Cs', 'Co', 'Cn'],
    ];

    /**
     * The POSIX classes UCP reads as general categories (PCRE2's
     * pcre2pattern: [:alpha:] becomes \p{L}, [:alnum:] \p{Xan}, which is
     * L and N, [:digit:] \p{Nd}, [:lower:] \p{Ll}, [:upper:] \p{Lu},
     * [:cntrl:] \p{Cc}).
     */
    private const POSIX_CATEGORIES = [
        '[[:alpha:]]' => ['L'],
        '[[:alnum:]]' => ['L', 'N'],
        '[[:digit:]]' => ['Nd'],
        '[[:lower:]]' => ['Ll'],
        '[[:upper:]]' => ['Lu'],
        '[[:cntrl:]]' => ['Cc'],
    ];

    private const NEGATED_TYPES = ['\\D', '\\S', '\\W', '\\H', '\\V'];

    /**
     * Turns the start-up study off in a probe (see probe()).
     */
    private const NO_START_OPT = '(*NO_START_OPT)';

    /**
     * The key the general categories are kept under between processes.
     */
    private const CATEGORIES_KEY = 'general categories';

    /**
     * The characters that may have another case: all but the letters of the
     * scripts without case, the private use and the unassigned ones, some
     * seventeen to nineteen thousand of the million by the release. PCRE2
     * gives none of those left out another case, on 10.39 to 10.50.
     */
    private const MAY_HAVE_OTHER_CASES = '[^\\p{Lo}\\p{Cn}\\p{Co}]';

    private static ?string $unicodeSubject = null;

    /**
     * The characters that may have another case, in order.
     */
    private static ?string $casedSubject = null;

    private static ?string $byteSubject = null;

    /**
     * What the engine matches for the characters asked together under "i",
     * by the start verbs, whether the pattern has u, and the class of them:
     * a UTF-8 string, which takes a few bytes a character where a set takes
     * a hundred.
     *
     * @var array<string, string>
     */
    private static array $cases = [];

    /**
     * @var array<string, CharSet|false>
     */
    private static array $sets = [];

    private static ?RegexParser $parser = null;

    /**
     * The leaf general categories read from one scan, false when the scan
     * could not read them.
     *
     * @var array<string, CharSet>|false|null
     */
    private static $categories;

    /**
     * Whether a Unicode probe may run with the JIT.
     */
    private static bool $jit = true;

    /**
     * Where the engine's answers are kept between processes, if anywhere.
     */
    private static ?ClassSetStore $store = null;

    /**
     * Keep what the engine answers, its Unicode scans and its general
     * categories, under the directory, for the next process to read
     * instead of scanning again; null, or the empty string, keeps them in
     * memory only. Process-wide, as the answers are; emptying the caches
     * does not change it.
     */
    public static function persistIn(?string $directory): void
    {
        self::$store = null === $directory || '' === $directory ? null : new ClassSetStore($directory);
    }

    /**
     * The atom, or a whole pattern, with each property spelled so that the
     * engine, the running one when null, reads it as the target does; null
     * when one has no such spelling, and its set is unknown. Spelled again
     * only where the two read names otherwise, one before PCRE2 10.40 and
     * one from it; the atom as written for a null target. An engine older
     * than the target, reading names alike, knows the names the release
     * tables give it, and has none for those a later release added.
     *
     * A target before 10.40 reads one exact spelling, and a bare script
     * name, "\p{Han}", as the script alone, which a later engine reads as
     * "\p{sc:Han}". A target from 10.40 reads names loosely, "sc=", "script="
     * and the four-letter script codes: an older engine reads the script as
     * its bare name, and a category as 10.39 spells it, but has no name for
     * a bare script name, which means the script extensions from 10.40, nor
     * for "scx:", a Bidi class or a binary property. A backslash escaped by
     * another is left alone; a property spelled again in an atom holding a
     * "\Q" may be a quoted one, and the set is unknown.
     */
    public static function spelledFor(string $atom, ?PcreTarget $target, ?PcreTarget $engine = null): ?string
    {
        if (null === $target || (false === strpos($atom, '\\p') && false === strpos($atom, '\\P'))) {
            return $atom;
        }

        $engine ??= PcreTarget::runtime();
        $loose = $target->supports(PcreFeature::LoosePropertyNames());
        $alike = $loose === $engine->supports(PcreFeature::LoosePropertyNames());
        // No release dropped a name: an engine as new as the target knows
        // every name it does.
        if ($alike && version_compare($engine->pcreVersion, $target->pcreVersion, '>=')) {
            return $atom;
        }

        $unread = false;
        $spelled = LibraryPcre::replaceCallback(
            '/(?<!\\\\)((?:\\\\\\\\)*+\\\\)([pP])(\{[^}]*+\}|.)/s',
            static function (array $match) use ($loose, $alike, $target, $engine, &$unread): string {
                $braced = 0 === strncmp($match[3], '{', strlen('{'));
                $name = $braced ? (string) substr($match[3], 1, -1) : $match[3];
                switch (true) {
                    case true === $alike:
                        $spelling = self::knownToBoth($name, $braced, $loose, $engine) ? $match[3] : null;
                        break;
                    case true === $loose:
                        $spelling = self::nameBefore1040($name, $braced, $target, $engine);
                        break;
                    default:
                        $spelling = self::nameFrom1040($name, $braced, $target);
                        break;
                }
                if (null === $spelling) {
                    $unread = true;

                    return $match[0];
                }

                return $match[1].$match[2].$spelling;
            },
            $atom,
        );

        return $unread || null === $spelled || ($spelled !== $atom && false !== strpos($atom, '\\Q')) ? null : $spelled;
    }

    /**
     * The characters the atom matches, or null when PCRE refuses it or
     * gives up on it.
     *
     * The options are the ones in force where the atom stands, written as
     * an inline group writes them, letters set only: "i", "s", "x" or
     * "xx", "r", and the ASCII options "aD", "aS", "aW", "aP" (which holds
     * "aT"), "aT", or "a" for all of them. They are the whole scope: the
     * probe sets no pattern-wide /r, so an "(?-r)" under /r is the options
     * without "r".
     *
     * A scan the engine gave up under its limits answers null without
     * being kept: the next query scans again. A refusal to compile the
     * probe, or an atom that leaves no delimiter free, is kept.
     *
     * Without UTF, under another locale's tables than PCRE2's own, the
     * set is one every path of the engine reads: where they read the atom
     * apart, it is not known (see alikeOnEveryPath()). And where the
     * target's release reads the case of a byte under (*UCP) otherwise
     * than the running engine, it is the target's (see
     * caselessUnderUcpOfTheTables()). So it is where the target's release
     * gives a member of the atom another meaning, as "\p{Lu}" under "i" or
     * "\w" under UCP (see ofTheTarget()).
     *
     * @param string      $atom              one character's worth of pattern: a class, an escape, a dot
     * @param string      $modifiers         the options in force at the atom, as above
     * @param string      $startVerbs        the options the pattern opens with, such as "(*UCP)"
     *                                       or "(*CR)": they change what a class or a dot matches
     * @param bool        $unicodeFlag       whether the pattern's own /u flag is set: this PHP
     *                                       passes PCRE2_UCP with it, so the probe carries the flag
     *                                       only when the pattern does — a lone "(*UTF)" reads
     *                                       UTF-8 without the Unicode properties
     * @param ?string     $locale            the LC_CTYPE locale the pattern runs under, whose
     *                                       character tables decide the types, the POSIX classes
     *                                       and the other case of a character below 256 without
     *                                       /u; with it "[:ascii:]", what an option of "a" keeps to
     *                                       ASCII (see readsTables()), and the other case of a
     *                                       letter of ASCII read alone (see readAlone()); the one
     *                                       PHP compiles under now when null
     * @param bool|null   $ucpFoldsPastAscii whether the target's release gives a byte above ASCII
     *                                       under (*UCP) without UTF the case of the character of
     *                                       its value, as PCRE2 does from 10.35; the running
     *                                       engine's reading when null
     * @param ?PcreTarget $target            the release the set is read for, where it reads an atom
     *                                       otherwise than the running engine (see ofTheTarget());
     *                                       the running engine's reading when null
     */
    public static function query(string $atom, bool $unicode, string $modifiers, string $startVerbs = '', bool $unicodeFlag = true, ?string $locale = null, ?bool $ucpFoldsPastAscii = null, ?PcreTarget $target = null): ?CharSet
    {
        StaticCaches::register(self::class, \Closure::fromCallable([self::class, 'clear']));

        // The verb is an "r" for the whole pattern, which is read whatever the
        // engine that runs, and only where it bears on the atom.
        if (false !== strpos($startVerbs, self::CASELESS_RESTRICT)) {
            $startVerbs = str_replace(self::CASELESS_RESTRICT, '', $startVerbs);
            $modifiers .= false !== strpos($modifiers, 'r') ? '' : 'r';
        }

        $atom = self::spelledOnce($atom);
        $modifiers = self::bearingOn($atom, $modifiers, $unicode, $startVerbs);
        $global = $unicodeFlag && $unicode ? 'u' : '';
        // Without /u the tables of the locale decide, and the atom is read
        // under it; with it the Unicode properties do, but for the classes
        // kept to ASCII (see readsTables()), read under it too, and for a
        // letter of ASCII read alone under "i", asked under the tables where
        // it is read (see readAlone() and scannedUnder()).
        $readUnderLocale = '' === $global || self::readsTables($atom, $modifiers);
        switch (true) {
            case true === $readUnderLocale:
                $tables = $locale ?? CharacterTables::current();
                break;
            case true === (false !== strpos($modifiers, 'i')):
                $tables = CharacterTables::pairingLetters($locale);
                break;
            default:
                $tables = CharacterTables::BUILT_IN;
                break;
        }
        // An engine that reads an extended class reads "r" too, and is asked.
        $restricted = false !== strpos($modifiers, 'r') && !(0 === strncmp($atom, '(?[', strlen('(?[')) && PcreTarget::runtime()->supports(PcreFeature::ExtendedCharClass()));
        $apart = null === $target ? [] : self::readingsApart($atom, $unicode, $modifiers, $startVerbs, $unicodeFlag, $target);
        // A caseless byte under (*UCP) the target's release reads otherwise
        // than the running engine.
        $ucpCasesApart = [] === $apart && !$unicode && null !== $ucpFoldsPastAscii && false !== strpos($modifiers, 'i') && false !== strpos($startVerbs, '(*UCP)')
            && $ucpFoldsPastAscii !== PcreTarget::runtime()->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf());
        $key = $startVerbs.$global.'|'.$modifiers.':'.$atom.(CharacterTables::BUILT_IN === $tables ? '' : '|'.$tables).($ucpCasesApart ? '|ucp cases of the other release' : '')
            .([] === $apart ? '' : '|as the other release reads '.implode(', ', $apart));
        if (!isset(self::$sets[$key])) {
            // A scan of the 256 bytes costs less than reading the atom: only
            // the Unicode scans, over every code point, are worth saving.
            $set = null;
            $read = static function () use (&$set, $atom, $unicode, $modifiers, $startVerbs, $unicodeFlag, $global, $key, $tables, $ucpFoldsPastAscii, $target, $restricted, $apart): void {
                if ($restricted) {
                    $set = self::restricted($atom, $unicode, $modifiers, $startVerbs, $unicodeFlag, $tables, $ucpFoldsPastAscii, $target);

                    return;
                }

                if (null !== $target && [] !== $apart) {
                    $set = self::ofTheTarget($atom, $unicode, $modifiers, $startVerbs, $unicodeFlag, $tables, $target, $apart);

                    return;
                }

                $codePoint = $unicode ? self::codePointOf($atom) : null;
                switch (true) {
                    case true === (null === $codePoint || !CharSet::universe(true)->contains($codePoint)):
                        $set = null;
                        break;
                    case true === ('i' === $modifiers):
                        $set = self::readAlone($codePoint, true, $modifiers, $startVerbs, $unicodeFlag, $tables);
                        break;
                    case true === ('' === $modifiers):
                        $set = CharSet::single($codePoint);
                        break;
                    default:
                        $set = null;
                        break;
                }
                $set ??= ($unicode ? self::derived($atom, $modifiers, $startVerbs, $unicodeFlag) : null)
                    ?? ($unicode ? self::composed($atom, true, $modifiers, $startVerbs, $unicodeFlag, $tables) : null)
                    ?? ($unicode && (CharacterTables::BUILT_IN !== $tables || false !== strpos($modifiers, 'i'))
                        ? self::scannedUnder($tables, $atom, $modifiers, $global, $startVerbs, $key)
                        : self::scanned($atom, $unicode, $modifiers, $global, $startVerbs, $key));
                if (!$unicode && CharacterTables::BUILT_IN !== $tables && $set instanceof CharSet) {
                    $set = self::alikeOnEveryPath($set, $atom, $modifiers, $startVerbs);
                }
            };

            try {
                if ($ucpCasesApart && !$restricted) {
                    $set = self::caselessUnderUcpOfTheTables($atom, $modifiers, $startVerbs, $tables);
                } elseif (!$readUnderLocale) {
                    $read();
                } else {
                    CharacterTables::under($tables, $read);
                }
            } catch (InternalFailureException $exception) {
                // The engine gave up on a letter the tables do not settle
                // (see readAlone()): a scan would not read it under them.
                return null;
            }

            if (null === $set) {
                return null;
            }

            self::$sets = StaticCaches::makeRoom(self::$sets);
            self::$sets[$key] = $set;
        }

        $set = self::$sets[$key];

        return false === $set ? null : $set;
    }

    /**
     * Whether the tables of the locale decide what the atom matches under
     * /u too: "[:ascii:]", the bytes they print or control, and what an
     * option of "a" keeps to ASCII, "\w", "\s" and the POSIX classes. Under
     * fr_FR.ISO8859-1 "[[:ascii:]]" and "(?aW)\w" match "é". Not the digits,
     * the same in every locale. Read from the text of the atom, on every
     * query: one that only seems to hold such a class, as a quoted one, is
     * kept for each locale, with the same answer.
     */
    private static function readsTables(string $atom, string $modifiers): bool
    {
        if (false !== strpos($atom, '[:ascii:]') || false !== strpos($atom, '[:^ascii:]')) {
            return true;
        }

        if (false === strpos($modifiers, 'a')) {
            return false;
        }

        $all = false !== strpos(str_replace(['aD', 'aS', 'aW', 'aP', 'aT'], '', $modifiers), 'a');
        if ((($all || false !== strpos($modifiers, 'aW')) && (false !== strpos($atom, '\\w') || false !== strpos($atom, '\\W')))
            || (($all || false !== strpos($modifiers, 'aS')) && (false !== strpos($atom, '\\s') || false !== strpos($atom, '\\S')))) {
            return true;
        }

        return ($all || false !== strpos($modifiers, 'aP'))
            && false !== strpos(str_replace(['[:digit:]', '[:^digit:]', '[:xdigit:]', '[:^xdigit:]'], '', $atom), '[:');
    }

    /**
     * The meanings PCRE2 changed that bear on the atom and that the target's
     * release and the running engine read apart: "cased" for "\p{Lu}",
     * "\p{Ll}" or "\p{Lt}" under i, which match every cased letter from
     * 10.45 and as written before; "word" for "\w" and "[:word:]" under UCP
     * and "\p{Xwd}", which take the non-spacing marks and the connector
     * punctuation from 10.43; "xdigit" for "[:xdigit:]" under UCP, which
     * takes the fullwidth hex digits from 10.43; "interpreter" for a class
     * behind "(*NO_JIT)", which the interpreter may read otherwise from
     * 10.45 (see WideClass); "negated" for a class that holds a negated type
     * or POSIX class kept to ASCII, which before 10.45 loses what it holds
     * past U+00FF beside another member. Read from the text of the atom: one
     * that only seems to hold such a member is read as a class of its members
     * all the same.
     *
     * @return list<string>
     */
    private static function readingsApart(string $atom, bool $unicode, string $modifiers, string $startVerbs, bool $unicodeFlag, PcreTarget $target): array
    {
        $engine = PcreTarget::runtime();
        $apart = static fn (PcreFeature $feature): bool => $target->supports($feature) !== $engine->supports($feature);
        $names = array_column(self::properties($atom), 0);
        $readings = [];
        if (false !== strpos($modifiers, 'i') && [] !== array_intersect($names, self::CASE_CATEGORIES) && $apart(PcreFeature::CaselessCasePropertiesMatchCasedLetters())) {
            $readings[] = 'cased';
        }

        // Such a class writes U+0100 or U+0101: by its number, in octal as
        // "\400", or as itself.
        if ($unicode && false !== strpos($startVerbs, NoJit::VERB) && 0 === strncmp($atom, '[', strlen('['))
            && $apart(PcreFeature::WideClassMayTakeEveryByte()) && 1 === LibraryPcre::match('/\\\\(?:[xoN]\{|[4-7][0-7]{2})|[\x80-\xFF]/', $atom)) {
            $readings[] = 'interpreter';
        }

        $ucp = $unicodeFlag || false !== strpos($startVerbs, '(*UCP)');
        if ($unicode && $apart(PcreFeature::NegatedAsciiClassHeldBesideAMember()) && self::holdsANegatedClassKeptToAscii($atom, $modifiers, $ucp)) {
            $readings[] = 'negated';
        }

        // No byte is a mark, a connector but "_", or a fullwidth digit; and
        // the ASCII options, which keep the types and the POSIX classes to
        // ASCII, arrived with the two changes.
        if (!$unicode || false !== strpos($modifiers, 'a')) {
            return $readings;
        }

        $word = \in_array('xwd', $names, true)
            || ($ucp && (false !== strpos($atom, ':word:]') || false !== strpos($atom, ':^word:]') || 1 === LibraryPcre::match('/(?<!\\\\)(?:\\\\\\\\)*+\\\\[wW]/', $atom)));
        if ($word && $apart(PcreFeature::UcpWordTakesMarksAndConnectors())) {
            $readings[] = 'word';
        }

        if ($ucp && false !== strpos($atom, 'xdigit:]') && $apart(PcreFeature::UcpHexDigitTakesFullwidthForms())) {
            $readings[] = 'xdigit';
        }

        return $readings;
    }

    /**
     * Whether the atom is a class that holds, beside another member, a negated
     * type or POSIX class kept to ASCII: under the properties of Unicode by an
     * option of its own, "(?aW)" for "\W", or by "(?a)"; without them, by the
     * tables of the locale. There it may be read apart beside a POSIX class,
     * and beside a property in a class that holds a caret, which may negate it
     * from behind "\E" or a space. "[:^ascii:]" is of ASCII with no option,
     * and any other POSIX class beside it counts. Under "(?aT)", which keeps
     * the digits to ASCII, it is read apart as "[:^digit:]" is.
     */
    private static function holdsANegatedClassKeptToAscii(string $atom, string $modifiers, bool $ucp): bool
    {
        if (1 !== LibraryPcre::match('/^\[\^?+(?!(?:\\\\[DSW]|\[:\^[a-z]++:\])\]$)/', $atom)) {
            return false;
        }

        if (substr_count($atom, '[:') > 1 && false !== strpos($atom, '[:^ascii:]')) {
            return true;
        }

        $all = false !== strpos(str_replace(['aD', 'aS', 'aW', 'aP', 'aT'], '', $modifiers), 'a');
        $isReadApart = false !== strpos($atom, '[:') || (false !== strpos($atom, '^') && 1 === LibraryPcre::match('/\\\\[pP]/', $atom));
        foreach (['aD' => '\\\\D', 'aS' => '\\\\S', 'aW' => '\\\\W', 'aP' => '\[:\^', 'aT' => '\[:\^(?:ascii|x?digit):'] as $option => $spelling) {
            if (($ucp ? $all || false !== strpos($modifiers, $option) : $isReadApart) && 1 === LibraryPcre::match('/'.$spelling.'/', $atom)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The properties the atom holds, by "\p" or "\P": the name as PCRE2
     * compares it from 10.40, in small letters, without the whitespace, the
     * underscores and the hyphens, and whether "\P" or a caret, one of the
     * two, negates it.
     *
     * @return list<array{string, bool}>
     */
    private static function properties(string $atom): array
    {
        if (false === strpos($atom, '\\p') && false === strpos($atom, '\\P')) {
            return [];
        }

        LibraryPcre::matchAll('/(?<!\\\\)(?:\\\\\\\\)*+\\\\([pP])(?:\{([^}]*+)\}|(.))/s', $atom, $found, \PREG_SET_ORDER);
        $properties = [];
        foreach (\is_array($found) ? $found : [] as $match) {
            $name = str_replace([' ', "\t", "\n", "\r", "\f", "\v", '_', '-'], '', Ascii::lower(($match[2] ?? '').($match[3] ?? '')));
            $caret = 0 === strncmp($name, '^', strlen('^'));
            $properties[] = [$caret ? (string) substr($name, 1) : $name, ('P' === ($match[1] ?? '')) !== $caret];
        }

        return $properties;
    }

    /**
     * The set of an atom as the target's release reads it, where it reads
     * it otherwise than the running engine (see readingsApart()), asked of
     * the running engine in words both read alike: a case property under i
     * as written, case-sensitive, before 10.45, as "\p{L&}" from it; a word
     * character as "[\p{L}\p{N}_]" before 10.43 and "[\p{L}\p{N}\p{Mn}\p{Pc}]"
     * from it; a hex digit as "[0-9A-Fa-f]" before 10.43, with the
     * fullwidth ones from it; a negated one as the rest of the alphabet. A
     * class is the union of its members, each read so. Null where the atom
     * is read no such way, a class the parser does not read as members it
     * knows: the engine reads no other release. Under "r" the set is asked
     * for without it (see restricted()).
     *
     * @param list<string> $apart
     *
     * @return CharSet|false|null
     */
    private static function ofTheTarget(string $atom, bool $unicode, string $modifiers, string $startVerbs, bool $unicodeFlag, string $locale, PcreTarget $target, array $apart)
    {
        $caseSensitive = str_replace('i', '', $modifiers);
        $read = static function (string $written, bool $negated) use ($unicode, $caseSensitive, $startVerbs, $unicodeFlag, $locale): ?CharSet {
            $set = self::query($written, $unicode, $caseSensitive, $startVerbs, $unicodeFlag, $locale);

            return null === $set || !$negated ? $set : CharSet::universe($unicode)->subtract($set);
        };

        [$property, $negated] = 0 === strncmp($atom, '\\', strlen('\\')) ? (self::properties($atom)[0] ?? [null, false]) : [null, false];
        if (\in_array('cased', $apart, true) && \in_array($property, self::CASE_CATEGORIES, true)) {
            return $read($target->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters()) ? '\\p{L&}' : '\\p{'.Ascii::upper($property[0]).$property[1].'}', $negated);
        }

        $word = $target->supports(PcreFeature::UcpWordTakesMarksAndConnectors()) ? '[\\p{L}\\p{N}\\p{Mn}\\p{Pc}]' : '[\\p{L}\\p{N}_]';
        if (\in_array('word', $apart, true) && ('xwd' === $property || \in_array($atom, ['\\w', '\\W', '[[:word:]]', '[[:^word:]]'], true))) {
            return $read($word, $negated || '\\W' === $atom || '[[:^word:]]' === $atom);
        }

        $hex = $target->supports(PcreFeature::UcpHexDigitTakesFullwidthForms()) ? '[0-9A-Fa-f\\x{FF10}-\\x{FF19}\\x{FF21}-\\x{FF26}\\x{FF41}-\\x{FF46}]' : '[0-9A-Fa-f]';
        if (\in_array('xdigit', $apart, true) && \in_array($atom, ['[[:xdigit:]]', '[[:^xdigit:]]'], true)) {
            return $read($hex, '[[:^xdigit:]]' === $atom);
        }

        if (!$unicode) {
            return false;
        }

        // A class not read as members is not known; one whose member the
        // engine gave up on is asked again.
        return self::composed($atom, true, $modifiers, $startVerbs, $unicodeFlag, $locale, null, $target);
    }

    /**
     * Whether an engine older than the target, which reads names by the same
     * rules, knows the name: the release tables say, from 10.40, the names
     * of 10.39 and the scripts each older release added, before.
     */
    private static function knownToBoth(string $name, bool $braced, bool $loose, PcreTarget $engine): bool
    {
        if (!$loose) {
            $bare = $braced && 0 === strncmp($name, '^', strlen('^')) ? (string) substr($name, 1) : $name;

            return PropertyNames::knownBefore1040($bare, $engine);
        }

        $release = PropertyNames::firstReleaseKnowing($name, $braced);

        return null !== $release && $engine->pcreAtLeast($release);
    }

    /**
     * What follows "\p", for an engine before 10.40, of a name a target from
     * 10.40 reads; a category of one letter as written.
     */
    private static function nameBefore1040(string $name, bool $braced, PcreTarget $target, PcreTarget $engine): ?string
    {
        if (!$braced && Ascii::isAlpha($name) && Ascii::upper($name) === $name) {
            return $name;
        }

        $read = PropertyNames::readBefore1040($name, $braced, $target, $engine);

        return null === $read ? null : '{'.($read[0] ? '^' : '').$read[1].'}';
    }

    /**
     * What follows "\p", for an engine from 10.40, of a name a target before
     * 10.40 reads: a script with "sc:", a category as written.
     */
    private static function nameFrom1040(string $name, bool $braced, PcreTarget $target): ?string
    {
        $caret = $braced && 0 === strncmp($name, '^', strlen('^'));
        $bare = $caret ? (string) substr($name, 1) : $name;
        if (!PropertyNames::knownBefore1040($bare, $target)) {
            return null;
        }

        return !$braced ? $name : '{'.($caret ? '^' : '').(PropertyNames::isScriptBefore1040($bare) ? 'sc:' : '').$bare.'}';
    }

    /**
     * One spelling of a general category: "\pL" and "\p{L}" are one atom,
     * "\p{^L}" and "\P{L}" another.
     */
    private static function spelledOnce(string $atom): string
    {
        // Read without a regex: the key is worked out before the cache is.
        if (0 !== strncmp($atom, '\\p', strlen('\\p')) && 0 !== strncmp($atom, '\\P', strlen('\\P'))) {
            return $atom;
        }

        $name = (string) substr($atom, 2);
        $caret = false;
        if (0 === strncmp($name, '{', strlen('{')) && 0 === substr_compare($name, '}', -strlen('}'))) {
            $name = (string) substr($name, 1, -1);
            $caret = 0 === strncmp($name, '^', strlen('^'));
            $name = $caret ? (string) substr($name, 1) : $name;
        } elseif (1 !== \strlen($name)) {
            return $atom;
        }

        $category = '' !== $name && Ascii::isAlpha($name) && Ascii::upper($name[0]) === $name[0] && (1 === \strlen($name) || (2 === \strlen($name) && Ascii::lower($name[1]) === $name[1]));
        if (!$category) {
            return $atom;
        }

        return (('P' === $atom[1]) !== $caret ? '\\P{' : '\\p{').$name.'}';
    }

    /**
     * The options that can change what the atom matches: "s" only for a
     * dot, "x" only where the atom holds a space or a "#", "xx" only where
     * it holds a space or a tab, "i" not for a type, which holds every case
     * of what it holds, nor for the dot, which holds every character but
     * the newlines, nor for a general category but Lu, Ll and Lt (each
     * holds the same set with "i" and without on PCRE2 10.39 to 10.50).
     * "r" only with "i" under UTF or UCP, not for a property nor for a class
     * that writes no character (each holds the same set with "r" and without
     * on PCRE2 10.44 and 10.50), and for one character only when Unicode folds
     * it across the ASCII boundary, or it is an i under (*TURKISH_CASING); the
     * ASCII options not for one character, nor for a class of characters and
     * ranges, which hold none of the "\d", "\s", "\w" or POSIX classes they
     * read. An engine older than PCRE2 10.43 refuses both, and reads the atom
     * as the target does once they are off.
     */
    private static function bearingOn(string $atom, string $modifiers, bool $unicode, string $startVerbs): string
    {
        $codePoint = self::codePointOf($atom);
        if (false !== strpos($modifiers, 'a') && (null !== $codePoint || self::writesCharactersAlone($atom))) {
            $modifiers = str_replace(['aD', 'aS', 'aW', 'aP', 'aT', 'a'], '', $modifiers);
        }

        if ('.' !== $atom) {
            $modifiers = str_replace('s', '', $modifiers);
        }

        if (\in_array($atom, ['.', '\\N', '\\d', '\\D', '\\s', '\\S', '\\w', '\\W', '\\h', '\\H', '\\v', '\\V'], true)
            || (0 === strncmp($atom, '\\p{', strlen('\\p{')) || 0 === strncmp($atom, '\\P{', strlen('\\P{'))) && \in_array(substr($atom, 3, -1), self::CASE_FREE_CATEGORIES, true)) {
            $modifiers = str_replace('i', '', $modifiers);
        }

        if (false !== strpos($modifiers, 'r') && (false === strpos($modifiers, 'i') || (!$unicode && false === strpos($startVerbs, '(*UCP)'))
            || (null !== $codePoint && !\in_array($codePoint, self::FOLDED_ACROSS_ASCII, true)
                && !(\in_array($codePoint, self::TURKISH_I, true) && false !== strpos($startVerbs, '(*TURKISH_CASING)')))
            || 1 === LibraryPcre::match(self::WRITES_NO_LETTER, $atom))) {
            $modifiers = str_replace('r', '', $modifiers);
        }

        $extendedMore = false !== strpos($modifiers, 'xx');
        if (($extendedMore && false === strpbrk($atom, " \t")) || (!$extendedMore && false === strpbrk($atom, " \t\n\r\f\v#"))) {
            $modifiers = str_replace('x', '', $modifiers);
        }

        return $modifiers;
    }

    private static function clear(): void
    {
        self::$sets = [];
        self::$categories = null;
        self::$parser = null;
        self::$unicodeSubject = null;
        self::$casedSubject = null;
        self::$byteSubject = null;
        self::$cases = [];
    }

    /**
     * The set of an atom read from others under /u, null for any other: a
     * negated type, "\P{X}" or "\p{^X}" not caseless is the rest of the
     * alphabet (each pair of types parts it in two, and a property is
     * matched or not), the dot under "s" is all of it, and a general
     * category, or a POSIX class UCP reads as one, comes from the one scan
     * of them all. A category is read so with no option and no start verb
     * only: each changes what some category or POSIX class matches.
     */
    private static function derived(string $atom, string $modifiers, string $startVerbs, bool $unicodeFlag): ?CharSet
    {
        if ('.' === $atom) {
            return false !== strpos($modifiers, 's') ? CharSet::universe(true) : null;
        }

        $positive = null;
        if (\in_array($atom, self::NEGATED_TYPES, true)) {
            $positive = '\\'.Ascii::lower($atom[1]);
        } elseif (false === strpos($modifiers, 'i') && 0 === substr_compare($atom, '}', -strlen('}'))) {
            if (0 === strncmp($atom, '\\P{', strlen('\\P{')) && 0 !== strncmp($atom, '\\P{^', strlen('\\P{^'))) {
                $positive = '\\p{'.substr($atom, 3);
            } elseif (0 === strncmp($atom, '\\p{^', strlen('\\p{^'))) {
                $positive = '\\p{'.substr($atom, 4);
            }
        }

        if (null !== $positive) {
            $set = self::query($positive, true, $modifiers, $startVerbs, $unicodeFlag);

            return null === $set ? null : CharSet::universe(true)->subtract($set);
        }

        if ('' !== $modifiers || '' !== $startVerbs || !$unicodeFlag) {
            return null;
        }

        $names = self::POSIX_CATEGORIES[$atom] ?? null;
        if (null === $names && 0 === strncmp($atom, '\\p{', strlen('\\p{')) && 0 === substr_compare($atom, '}', -strlen('}'))) {
            $name = (string) substr($atom, 3, -1);
            $names = isset(self::MAJOR_CATEGORIES[$name]) || \in_array($name, self::LEAF_CATEGORIES, true) ? [$name] : null;
        }

        $categories = null === $names ? null : self::categories();
        if (null === $names || null === $categories) {
            return null;
        }

        $set = CharSet::empty();
        foreach ($names as $name) {
            foreach (self::MAJOR_CATEGORIES[$name] ?? [$name] as $leaf) {
                $set = $set->union($categories[$leaf]);
            }
        }

        return $set;
    }

    /**
     * The leaf general categories, each the characters the engine reads in
     * it; null when they make no partition the engine reads, or it gave up
     * on them under its limits: each category is then scanned alone. A
     * partition, or its absence, is kept for the process; a scan given up
     * is not.
     *
     * @return array<string, CharSet>|null
     */
    private static function categories(): ?array
    {
        if (null === self::$categories) {
            $kept = ($nullsafeVariable1 = self::$store) ? $nullsafeVariable1->load(self::CATEGORIES_KEY) : null;
            $categories = null !== $kept && self::LEAF_CATEGORIES === array_keys($kept) ? $kept : self::partition(self::LEAF_CATEGORIES);
            if (null === $categories) {
                return null;
            }

            if (\is_array($categories) && $categories !== $kept) {
                ($nullsafeVariable2 = self::$store) ? $nullsafeVariable2->save(self::CATEGORIES_KEY, $categories) : null;
            }

            self::$categories = $categories;
        }

        return false === self::$categories ? null : self::$categories;
    }

    /**
     * The characters the engine reads in each category, from one scan:
     * each run of characters of one category is a match of the branch that
     * names it. False when the engine refuses a name, or the matches leave
     * characters out (the categories are no partition: a character two of
     * them hold goes to the first only, which only a partition rules out,
     * and every character of the alphabet has one general category); null
     * when the engine gave up under its limits.
     *
     * @param list<string> $names
     *
     * @return array<string, CharSet>|false|null
     */
    private static function partition(array $names)
    {
        // Captures, no backreference: the JIT may run it (see probe()), and
        // no start-up study.
        $pattern = '/'.(self::$jit ? '' : NoJit::VERB).self::NO_START_OPT.'(?:('.implode(')|(', array_map(static fn (string $name): string => '\\p{'.$name.'}++', $names)).'))/u';
        $subject = self::unicodeSubject();
        $ranges = array_fill_keys($names, []);
        foreach (self::blocks(true, \strlen($subject)) as [$blockStart, $blockLength]) {
            $runs = self::runs($pattern, (string) substr($subject, $blockStart, $blockLength));
            if (!\is_array($runs)) {
                return $runs;
            }

            // The runs follow each other: they cover the block when their
            // lengths add up to it.
            $covered = 0;
            foreach ($runs as $run) {
                $length = \strlen($run[0][0] ?? '');
                $offset = $run[0][1] ?? 0;
                foreach ($names as $index => $name) {
                    if (null !== ($run[$index + 1][0] ?? null)) {
                        $ranges[$name][] = [self::codePointAt($blockStart + $offset), self::codePointAt($blockStart + $offset + $length) - 1];
                        $covered += $length;

                        break;
                    }
                }
            }

            if ($covered !== $blockLength) {
                return false;
            }
        }

        // A run ending before U+E000 reads as ending at U+DFFF: the
        // surrogates, which the subject leaves out, are taken off.
        return array_map(static fn (array $runs): CharSet => CharSet::fromRanges($runs)->intersect(CharSet::universe(true)), $ranges);
    }

    /**
     * The set of one character read alone: written as itself, or as the only
     * member of a class, negated or not. Under "i" PCRE2 compares a letter of
     * ASCII read so by the tables of the locale, UTF or not, where it folds
     * a class of several characters by Unicode's cases: under glibc's
     * tr_TR.UTF-8 "i" and "[i]" hold "i" alone, and "[iq]" holds "I" too.
     * "k" and "s" have Unicode's cases there as well, and "i" and "I" under
     * "(*TURKISH_CASING)", unless "r" keeps ASCII apart: the characters past
     * ASCII they fold with then hold themselves alone. Any other character
     * has Unicode's cases.
     *
     * Where the tables give a letter neither its pair nor itself, or the
     * interpreter reads it otherwise than they say, the engine is asked, for
     * a negated class what that one leaves out: under glibc's
     * tr_TR.ISO8859-9 the interpreter matches "i" alone with "i", and leaves
     * U+00DD out of "[^i]" too. False, not known, where the JIT and the
     * interpreter differ. It is asked over U+0000 to U+00FF, which the
     * tables tell apart, and no further: the interpreter compares a letter
     * with one byte, which may open a longer character (0xDD opens U+0740,
     * and is an "i" to macOS's tr_TR.ISO8859-9).
     *
     * @return CharSet|false|null
     *
     * @throws InternalFailureException when the engine gives up on such a letter
     */
    private static function readAlone(int $codePoint, bool $unicode, string $modifiers, string $startVerbs, bool $unicodeFlag, string $tables, ?bool $ucpFoldsPastAscii = null, bool $negated = false)
    {
        $character = CharSet::single($codePoint);
        $restricted = false !== strpos($modifiers, 'r');
        $folded = \in_array($codePoint, self::foldedAcrossAscii($startVerbs), true);
        if ($codePoint > 0x7F || !Ascii::isAlpha(\chr($codePoint)) || ($folded && !$restricted)) {
            return $folded && $restricted ? $character : self::readTogether($character, $unicode, $modifiers, $startVerbs, $unicodeFlag, $ucpFoldsPastAscii);
        }

        $other = CharacterTables::forLocale($tables)->settledOtherCase($codePoint);
        if ($other === $codePoint || $other === ($codePoint ^ 0x20)) {
            return $character->union(CharSet::single($other));
        }

        $matched = $unicode ? self::askedUnder($tables, \sprintf($negated ? '[^\\x{%X}]' : '\\x{%X}', $codePoint), $modifiers, $startVerbs, $unicodeFlag) : false;

        return $negated && $matched instanceof CharSet ? CharSet::range(0, 0xFF)->subtract($matched) : $matched;
    }

    /**
     * What the engine matches below U+0100 for the atom under the tables of
     * the locale; false where the JIT and the interpreter read it apart.
     *
     * @return CharSet|false
     *
     * @throws InternalFailureException when the engine gives up on it
     */
    private static function askedUnder(string $tables, string $atom, string $modifiers, string $startVerbs, bool $unicodeFlag)
    {
        $delimiter = self::delimiterFor($atom.$startVerbs);
        if (null === $delimiter) {
            return false;
        }

        $jit = $interpreter = null;
        CharacterTables::under($tables, static function () use (&$jit, &$interpreter, $atom, $modifiers, $startVerbs, $unicodeFlag, $delimiter): void {
            $read = static fn (string $verbs) => self::matchAll(self::probe($atom, true, $modifiers, $unicodeFlag ? 'u' : '', $verbs, $delimiter), self::textOf(CharSet::range(0, 0xFF)));
            $jit = $read($startVerbs);
            $interpreter = null === $jit ? null : $read(NoJit::VERB.$startVerbs);
        });
        if (null === $interpreter) {
            throw InternalFailureException::pcreGaveUp(LibraryPcre::lastError());
        }

        $matched = \is_array($jit) && $jit === $interpreter ? Utf8::decode(implode('', $jit), true) : null;

        return null === $matched ? false : self::ofCodePoints($matched);
    }

    /**
     * The set of a class of several characters and ranges, which PCRE2 folds
     * under "i" by Unicode's cases under UTF, whatever the locale, but for a
     * class of the two characters its tables pair, asked of the engine (see
     * areOneToTheTables()). "r" takes off a character folded across the
     * ASCII boundary that no member reaches but across it: "k" and "K" stay
     * when "k" or "K" is a member, "s" and "S" when "s" or "S" is, the long
     * s and the Kelvin sign only when they are members themselves. Under
     * (*TURKISH_CASING), which pairs "i" with the capital dotted I and "I"
     * with the small dotless i, "i" and "I" hold each other when either is a
     * member, as "r" parts the pairs that cross the ASCII boundary, and the
     * dotted I and the dotless i only when they are members themselves
     * (PCRE2 10.50). Null when PCRE refuses the characters or gives up on
     * them.
     *
     * Without UTF, where "r" alone asks for it behind "(*UCP)", the class is
     * scanned over the 256 bytes, without "r", which changes nothing of a
     * class of several: PCRE2 10.44 folds it by Unicode's cases, 10.46 and
     * 10.50 by the tables of the locale, under which "[ks]" may hold no
     * capital (macOS's kk_KZ.PT154).
     */
    private static function readTogether(CharSet $written, bool $unicode, string $modifiers, string $startVerbs, bool $unicodeFlag, ?bool $ucpFoldsPastAscii = null): ?CharSet
    {
        if (!$unicode) {
            // Written twice: a class of one byte is read as the byte alone.
            return self::query('['.str_repeat((string) substr(self::classOf($written), 1, -1), 2).']', false, 'i', $startVerbs, $unicodeFlag, null, $ucpFoldsPastAscii);
        }

        $set = self::withOtherCases($written, $startVerbs, $unicodeFlag);
        if (null === $set || false === strpos($modifiers, 'r')) {
            return $set;
        }

        // The characters "r" leaves holding each other: all of them when one
        // is a member, none otherwise.
        $together = [[0x4B, 0x6B], [0x53, 0x73], [0x17F], [0x212A]];
        if (false !== strpos($startVerbs, '(*TURKISH_CASING)')) {
            $together = array_merge($together, [[0x49, 0x69], [0x130], [0x131]]);
        }

        foreach ($together as $codePoints) {
            $held = self::ofCodePoints($codePoints);
            $set = $written->intersect($held)->isEmpty() ? $set->subtract($held) : $set->union($held);
        }

        return $set;
    }

    /**
     * The characters with their other cases, as Unicode folds them. An ASCII
     * letter holds the other one of its pair in every release, and nothing
     * else but for the ones asked of the engine: "k" and "s", which Unicode
     * folds with the Kelvin sign and the long s, and under
     * "(*TURKISH_CASING)" "i" and "I", which hold the capital dotted I and
     * the small dotless i instead of each other. So are the characters past
     * ASCII, together. Each answer is kept: classes that differ by their other
     * letters ask for the same ones. Null when PCRE refuses the characters or
     * gives up on them: the atom is then scanned whole, which says which of
     * the two.
     */
    private static function withOtherCases(CharSet $written, string $startVerbs, bool $unicodeFlag): ?CharSet
    {
        $set = $written->intersect(CharSet::range(0, 0x7F));
        $pastAscii = $written->subtract($set);
        $turkish = false !== strpos($startVerbs, '(*TURKISH_CASING)');
        $paired = $turkish ? $set->subtract(self::ofCodePoints([0x49, 0x69])) : $set;
        foreach ([[0x41, 0x5A, 0x20], [0x61, 0x7A, -0x20]] as [$from, $to, $apart]) {
            $letters = $paired->intersect(CharSet::range($from, $to))->ranges;
            $set = $set->union(CharSet::fromSorted(array_map(static fn (array $range): array => [$range[0] + $apart, $range[1] + $apart], $letters)));
        }

        $questions = $pastAscii->isEmpty() ? [] : [$pastAscii];
        foreach (array_merge($turkish ? [0x49, 0x69] : [], [0x6B, 0x73]) as $letter) {
            if ($set->contains($letter)) {
                $questions[] = CharSet::single($letter);
            }
        }

        foreach ($questions as $characters) {
            $cases = self::casesOf($characters, $startVerbs, $unicodeFlag);
            if (null === $cases) {
                return null;
            }

            $set = $set->union($cases);
        }

        return $set;
    }

    /**
     * The characters with the ones the engine matches for them under "i",
     * among those that may have another case: any other character is itself
     * alone. The answer is kept. Null when PCRE refuses the characters or
     * gives up on them.
     *
     * U+0001, which has no other case, is asked with several characters and
     * taken off the answer: for a class that writes no character below
     * U+0100, as "[\x{100}\x{3F4}-\x{520}]", the interpreter of PCRE2 10.45
     * and later may take every one of those (see WideClass). One character
     * is asked as itself, not as a class.
     */
    private static function casesOf(CharSet $characters, string $startVerbs, bool $unicodeFlag): ?CharSet
    {
        $class = self::classOf($characters);
        $key = $startVerbs.($unicodeFlag ? 'u' : '').$class;
        if (!isset(self::$cases[$key])) {
            $delimiter = self::delimiterFor($class.$startVerbs);
            $subject = null === $delimiter ? null : self::casedSubject();
            if (null === $delimiter || null === $subject) {
                return null;
            }

            $one = 1 === \count($characters->ranges) && $characters->ranges[0][0] === $characters->ranges[0][1];
            $runs = self::matchAll(self::probe($one ? (string) substr($class, 1, -1) : '[\\x{1}'.substr($class, 1), true, 'i', $unicodeFlag ? 'u' : '', $startVerbs, $delimiter), $subject);
            if (!\is_array($runs)) {
                return null;
            }

            self::$cases = StaticCaches::makeRoom(self::$cases);
            self::$cases[$key] = str_replace("\x01", '', implode('', $runs));
        }

        $codePoints = Utf8::decode(self::$cases[$key], true);

        return null === $codePoints ? null : $characters->union(self::ofCodePoints($codePoints));
    }

    /**
     * The characters Unicode folds across the ASCII boundary, the i's among
     * them under "(*TURKISH_CASING)".
     *
     * @return list<int>
     */
    private static function foldedAcrossAscii(string $startVerbs): array
    {
        return false !== strpos($startVerbs, '(*TURKISH_CASING)') ? array_merge(self::FOLDED_ACROSS_ASCII, self::TURKISH_I) : self::FOLDED_ACROSS_ASCII;
    }

    /**
     * @param list<int> $codePoints
     */
    private static function ofCodePoints(array $codePoints): CharSet
    {
        return CharSet::fromRanges(array_map(static fn (int $codePoint): array => [$codePoint, $codePoint], $codePoints));
    }

    /**
     * The characters that may have another case, as one UTF-8 string, from
     * one scan the next process may read from the store; null when the
     * engine gave up on it under its limits.
     */
    private static function casedSubject(): ?string
    {
        if (null === self::$casedSubject) {
            $set = self::scanned(self::MAY_HAVE_OTHER_CASES, true, '', 'u', '', 'u|:'.self::MAY_HAVE_OTHER_CASES);
            if (!$set instanceof CharSet) {
                return null;
            }

            self::$casedSubject = self::textOf($set);
        }

        return self::$casedSubject;
    }

    /**
     * The set of an atom under "r", which bearingOn() keeps only with "i"
     * under UTF or UCP, read the same whatever the running engine, which
     * refuses "r" before PCRE2 10.43. "r" parts what Unicode folds across
     * the ASCII boundary, and nothing else: "k" and "K" hold each other, as
     * "s" and "S" do, and the long s and the Kelvin sign hold themselves
     * alone (PCRE2 10.43, 10.44 and 10.50 read them so). Under
     * (*TURKISH_CASING) "i" and "I" hold each other, and the capital dotted
     * I and the small dotless i themselves alone (PCRE2 10.50). A class is
     * read from its members. Any other atom is read under "i": one that
     * holds none of those characters, and none of the Turkish i's under
     * (*TURKISH_CASING), and that negates nothing, holds the same set under
     * "r"; any other gets null, as "r" may change it. The set under "i" is
     * the one of the target's release.
     *
     * @return CharSet|false|null
     */
    private static function restricted(string $atom, bool $unicode, string $modifiers, string $startVerbs, bool $unicodeFlag, string $tables, ?bool $ucpFoldsPastAscii, ?PcreTarget $target)
    {
        $codePoint = self::codePointOf($atom);
        $set = null === $codePoint
            ? self::composed($atom, $unicode, $modifiers, $startVerbs, $unicodeFlag, $tables, $ucpFoldsPastAscii, $target)
            : self::readAlone($codePoint, $unicode, $modifiers, $startVerbs, $unicodeFlag, $tables, $ucpFoldsPastAscii);
        if (null !== $set) {
            return $set;
        }

        // A caret negates a class behind whatever PCRE2 skips there, as in
        // "[\E^k]", or in "[ ^k]" under "xx": a class not read from its
        // members is taken as negated when it holds one.
        foreach (['^', '\\P', '\\D', '\\S', '\\W', '\\H', '\\V', '\\N', '(?['] as $negation) {
            if (false !== strpos($atom, $negation)) {
                return null;
            }
        }

        $set = self::query($atom, $unicode, str_replace('r', '', $modifiers), $startVerbs, $unicodeFlag, $tables, $ucpFoldsPastAscii, $target);

        return null !== $set && $set->intersect(self::ofCodePoints(self::foldedAcrossAscii($startVerbs)))->isEmpty() ? $set : null;
    }

    /**
     * Whether the atom is a class of characters and ranges, negated or not,
     * by its text: one that holds the text of a type, a property, a POSIX
     * class or a nested class, though it may be quoted, is not.
     */
    private static function writesCharactersAlone(string $atom): bool
    {
        $negated = 0 === strncmp($atom, '[^', strlen('[^'));
        $body = 0 === strncmp($atom, '[', strlen('[')) && 0 === substr_compare($atom, ']', -strlen(']')) && \strlen($atom) > ($negated ? 3 : 2) ? (string) substr($atom, $negated ? 2 : 1, -1) : '';
        if ('' === $body || false !== strpos($body, '[')) {
            return false;
        }

        foreach (['\\p', '\\P', '\\d', '\\D', '\\s', '\\S', '\\w', '\\W', '\\h', '\\H', '\\v', '\\V', '\\N', '\\R', '\\X', '\\C'] as $type) {
            if (false !== strpos($body, $type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The code point of "\x{...}" or of one character standing for itself,
     * read without the engine, which a query asks only to scan; null for
     * any other atom, and for a number of more than six digits, which PCRE
     * refuses and an integer may not hold.
     */
    private static function codePointOf(string $atom): ?int
    {
        $digits = 0 === strncmp($atom, '\\x{', strlen('\\x{')) && 0 === substr_compare($atom, '}', -strlen('}')) ? (string) substr($atom, 3, -1) : '';
        if ('' !== $digits) {
            return \strlen($digits) === strspn($digits, '0123456789ABCDEFabcdef') && \strlen(ltrim($digits, '0')) <= 6 ? (int) hexdec($digits) : null;
        }

        $codePoints = false === strpbrk($atom, '\\.[]()^$|?*+{}#') ? Utf8::decode($atom, true) : null;

        return null !== $codePoints && 1 === \count($codePoints) ? $codePoints[0] : null;
    }

    /**
     * The set of a class, from its members, whatever start options stand
     * before it; null under the ASCII options, which bearingOn() takes off a
     * class of characters and ranges, for a class the parser reads as
     * anything else than known members, and for one holding a member the
     * engine does not answer for, or "\D", "\S" or "\W" beside another
     * member under UTF without UCP: the class is then scanned. False, not
     * known, where the engine does not read alike on every path one
     * character alone (see readAlone()) or the two the tables pair (see
     * areOneToTheTables()), and where the interpreter of the target may read
     * the class otherwise and the running one cannot tell.
     *
     * Read behind each start option and compared with what the engine
     * matches, on random classes: PCRE2 10.35 to 10.50, the JIT and the
     * interpreter.
     *
     * @return CharSet|false|null
     */
    private static function composed(string $atom, bool $unicode, string $modifiers, string $startVerbs, bool $unicodeFlag, string $tables, ?bool $ucpFoldsPastAscii = null, ?PcreTarget $target = null)
    {
        // Under the ASCII options PCRE2 10.44 reads a negated type next to
        // other members otherwise ("[\S\D]" under "(?a)" leaves the Arabic
        // digits out): such a class is scanned whole.
        if ('[' !== ($atom[0] ?? '') || false !== strpos($modifiers, 'a')) {
            return null;
        }

        $delimiter = self::delimiterFor($atom.$startVerbs);
        if (null === $delimiter) {
            return null;
        }

        // Read for the running engine, which scans the members: an atom it
        // refuses is scanned, and refused there. Without "r", which it may
        // not know, and which changes no member.
        $options = str_replace('r', '', $modifiers);
        $regex = $delimiter.$startVerbs.('' === $options ? '' : '(?'.$options.')').$atom.$delimiter.($unicodeFlag && $unicode ? 'u' : '');
        $parser = self::$parser ??= RegexParser::create();

        // The library's own regexes giving up under the caller's limits
        // leave the class unread, as the engine giving up on a member does.
        try {
            if (!$parser->validate($regex)->isValid) {
                return null;
            }

            // Valid, the tree is the one the validation read, from the cache.
            $tree = $parser->parse($regex)->pattern;
        } catch (InternalFailureException $exception) {
            return null;
        }

        $class = $tree;
        if ($tree instanceof SequenceNode) {
            $last = array_key_last($tree->children);
            $class = null === $last ? null : $tree->children[$last];
        }

        if (!$class instanceof CharClassNode || ($tree instanceof SequenceNode && !self::onlyOptionsBefore($tree, $class))) {
            return null;
        }

        $members = $class->expression instanceof AlternationNode ? $class->expression->alternatives : [$class->expression];
        // A class of one POSIX class is the atom asked, but negated.
        if (1 === \count($members) && $members[0] instanceof PosixClassNode && !$class->isNegated) {
            return null;
        }

        // The characters and ranges are joined once, and their other cases
        // asked at once: a class may write thousands of them.
        $set = CharSet::empty();
        $ranges = [];
        $writesAll = true;
        // Without UCP a class that holds "\D", "\S" or "\W" may lose the
        // characters past U+00FF to another member on PCRE2 before 10.45,
        // as "[\W[:alpha:]]" does: such a class is scanned whole.
        $losing = $unicodeFlag || false !== strpos($startVerbs, '(*UCP)') || 1 === \count($members) ? [] : ['D', 'S', 'W'];
        foreach ($members as $member) {
            $written = self::rangesWritten($member, $unicode);
            if (null !== $written) {
                array_push($ranges, ...$written);

                continue;
            }

            $writesAll = false;
            $part = $member instanceof CharTypeNode && \in_array($member->value, $losing, true) ? null : self::memberSet($member, $regex, $unicode, $modifiers, $startVerbs, $unicodeFlag, $target);
            if (null === $part) {
                return null;
            }

            $set = $set->union($part);
        }

        $alone = 1 === \count($members) && 1 === \count($ranges) && $ranges[0][0] === $ranges[0][1];
        if ([] !== $ranges) {
            $characters = CharSet::fromRanges($ranges);
            if (false !== strpos($modifiers, 'i')) {
                switch (true) {
                    case true === $alone:
                        $characters = self::readAlone($ranges[0][0], $unicode, $modifiers, $startVerbs, $unicodeFlag, $tables, $ucpFoldsPastAscii, $class->isNegated);
                        break;
                    case true === ($unicode && $writesAll && !$class->isNegated && self::areOneToTheTables($ranges, $tables)):
                        $characters = self::askedUnder($tables, \sprintf('[\\x{%X}\\x{%X}]', $ranges[0][0], $ranges[1][0]), $modifiers, $startVerbs, $unicodeFlag);
                        break;
                    default:
                        $characters = self::readTogether($characters, $unicode, $modifiers, $startVerbs, $unicodeFlag, $ucpFoldsPastAscii);
                        break;
                }
            }

            if (!$characters instanceof CharSet) {
                return $characters;
            }

            $set = $set->union($characters);
        }

        $universe = CharSet::universe($unicode);
        $set = $class->isNegated ? $universe->subtract($set) : $set->intersect($universe);
        if (!$unicode || false === strpos($startVerbs, NoJit::VERB) || !WideClass::mayTakeEveryByte($ranges, $modifiers, $target)) {
            return $set;
        }

        // The interpreter, which "(*NO_JIT)" leaves the pattern to, may read
        // the characters below U+0100 otherwise there from PCRE2 10.45 on.
        // The running one says so for a target that reads the class as it
        // does.
        if (null !== $target && [] !== self::readingsApart($atom, true, $modifiers, $startVerbs, $unicodeFlag, $target)) {
            return $target->supports(PcreFeature::WideClassMayTakeEveryByte()) ? false : $set;
        }

        // Asked of the class itself. An engine that refuses "r" leaves the
        // set as it is.
        $runs = null;
        CharacterTables::under($tables, static function () use (&$runs, $atom, $modifiers, $startVerbs, $unicodeFlag, $delimiter): void {
            $runs = self::matchAll(self::probe($atom, true, $modifiers, $unicodeFlag ? 'u' : '', $startVerbs, $delimiter), self::textOf(CharSet::range(0, 0xFF)));
        });
        $matched = \is_array($runs) ? Utf8::decode(implode('', $runs), true) : null;

        return null === $matched ? (null === $runs ? null : $set) : $set->intersect(CharSet::range(0x100, 0x10FFFF))->union(self::ofCodePoints($matched));
    }

    /**
     * Whether the class writes two characters and no other, which the tables
     * of the locale pair and Unicode does not: PCRE2 reads "[Az]" as "A"
     * alone under macOS's kk_KZ.PT154, whose tables give "A" the other case
     * "z". Asked of the engine as written, for the order counts there: "[zA]"
     * is a class of two.
     *
     * @param list<array{int, int}> $ranges
     */
    private static function areOneToTheTables(array $ranges, string $tables): bool
    {
        if (CharacterTables::BUILT_IN === $tables || 2 !== \count($ranges) || $ranges[0][0] !== $ranges[0][1] || $ranges[1][0] !== $ranges[1][1]) {
            return false;
        }

        [[$first], [$second]] = $ranges;
        $read = CharacterTables::forLocale($tables);

        return $first <= 0xFF && $second <= 0xFF && $first !== $second && $second !== ($first ^ 0x20)
            && min($first, $second) <= 0x7F && ($read->mayPair($first, $second) || $read->mayPair($second, $first));
    }

    /**
     * Whether the sequence holds the class behind options alone: the start
     * options of the pattern, and an inline group of the ones in force.
     */
    private static function onlyOptionsBefore(SequenceNode $sequence, CharClassNode $class): bool
    {
        foreach ($sequence->children as $child) {
            if ($child !== $class && !$child instanceof PcreVerbNode && !$child instanceof LimitMatchNode && !($child instanceof GroupNode && GroupType::InlineFlags() === $child->type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The ranges a character or a range among the members writes; null for
     * any other member.
     *
     * @return list<array{int, int}>|null
     */
    private static function rangesWritten(NodeInterface $member, bool $unicode): ?array
    {
        if ($member instanceof RangeNode) {
            $from = self::codePoints($member->start, $unicode);
            $to = self::codePoints($member->end, $unicode);

            return null === $from || null === $to || 1 !== \count($from) || 1 !== \count($to) ? null : [[$from[0], $to[0]]];
        }

        $codePoints = self::codePoints($member, $unicode);

        return null === $codePoints ? null : array_map(static fn (int $codePoint): array => [$codePoint, $codePoint], $codePoints);
    }

    /**
     * A class of the characters, each written by code point: "^-~" in
     * brackets would be a negation.
     */
    private static function classOf(CharSet $characters): string
    {
        return '['.implode('', array_map(static fn (array $range): string => \sprintf($range[0] === $range[1] ? '\\x{%X}' : '\\x{%X}-\\x{%X}', ...$range), $characters->ranges)).']';
    }

    /**
     * The set of a type, a property or a POSIX class among the members,
     * asked as an atom of its own; null for any other.
     */
    private static function memberSet(NodeInterface $member, string $regex, bool $unicode, string $modifiers, string $startVerbs, bool $unicodeFlag, ?PcreTarget $target): ?CharSet
    {
        // The types a class holds: "\N", "\R" and "\X" have no meaning in
        // one, and a member read so is not one the engine reads. A negated
        // POSIX class next to other members is read otherwise by PCRE2
        // before 10.49 under UCP ("[[:^ascii:][:ascii:]]" holds U+0000 to
        // U+00FF only on 10.44): the class is scanned whole.
        $type = $member instanceof CharTypeNode && \in_array($member->value, ['d', 'D', 's', 'S', 'w', 'W', 'h', 'H', 'v', 'V'], true);
        $posix = $member instanceof PosixClassNode && 0 !== strncmp($member->class, '^', strlen('^'));
        if (!$type && !$posix && !$member instanceof UnicodePropNode) {
            return null;
        }

        $text = (string) substr($regex, $member->getStartPosition() + 1, $member->getEndPosition() - $member->getStartPosition());

        return self::query($member instanceof PosixClassNode ? '['.$text.']' : $text, $unicode, $modifiers, $startVerbs, $unicodeFlag, null, null, $target);
    }

    /**
     * The characters a literal member stands for, each one a member.
     *
     * @return list<int>|null
     */
    private static function codePoints(NodeInterface $member, bool $unicode): ?array
    {
        if ($member instanceof CharLiteralNode || $member instanceof ControlCharNode) {
            return $member->codePoint <= 0x10FFFF ? [$member->codePoint] : null;
        }

        if (!$member instanceof LiteralNode) {
            return null;
        }

        $codePoints = Utf8::decode($member->value, $unicode);

        return null === $codePoints || [] === $codePoints ? null : $codePoints;
    }

    /**
     * The Unicode scan of an atom the tables of a locale may decide, made
     * under them: "(?[\x{69}])" and "\x69" under "i" hold a letter read alone
     * as readAlone() has it. Under another locale than C the interpreter is
     * asked too below U+0100, all a byte of the tables names, and false is
     * answered where it reads them otherwise than the JIT.
     *
     * @return CharSet|false|null
     */
    private static function scannedUnder(string $tables, string $atom, string $modifiers, string $global, string $startVerbs, string $key)
    {
        $set = $interpreted = null;
        $builtIn = CharacterTables::BUILT_IN === $tables;
        CharacterTables::under($tables, static function () use (&$set, &$interpreted, $atom, $modifiers, $global, $startVerbs, $key, $builtIn): void {
            $set = self::scanned($atom, true, $modifiers, $global, $startVerbs, $key, $builtIn);
            $delimiter = self::delimiterFor($atom.$startVerbs);
            if (!$builtIn && $set instanceof CharSet && null !== $delimiter) {
                $interpreted = self::matchAll(self::probe($atom, true, $modifiers, $global, NoJit::VERB.$startVerbs, $delimiter), self::textOf(CharSet::range(0, 0xFF)));
            }
        });
        if ($builtIn || !$set instanceof CharSet) {
            return $set;
        }

        $codePoints = \is_array($interpreted) ? Utf8::decode(implode('', $interpreted), true) : null;
        if (null === $codePoints) {
            return null;
        }

        return self::ofCodePoints($codePoints)->key() === $set->intersect(CharSet::range(0, 0xFF))->key() ? $set : false;
    }

    /**
     * The set the engine answers for the atom: a Unicode scan is read from
     * the store when a former process kept it, and kept there once made. A
     * byte scan, over 256 bytes, costs less than reading a file; and what
     * the tables of a locale may decide is not kept there, for the store is
     * named for PHP and PCRE2, and the tables of one name differ from one C
     * library to another.
     *
     * @return CharSet|false|null
     */
    private static function scanned(string $atom, bool $unicode, string $modifiers, string $global, string $startVerbs, string $key, bool $keptByEngine = true)
    {
        $store = $unicode && $keptByEngine ? self::$store : null;
        $kept = (($nullsafeVariable3 = $store) ? $nullsafeVariable3->load($key) : null)['set'] ?? null;
        if (null !== $kept) {
            return $kept;
        }

        $set = self::scan($atom, $unicode, $modifiers, $global, $startVerbs);
        if ($set instanceof CharSet) {
            ($nullsafeVariable4 = $store) ? $nullsafeVariable4->save($key, ['set' => $set]) : null;
        }

        return $set;
    }

    /**
     * The set of a byte atom under another locale's tables than PCRE2's
     * own, where every path of the engine reads it alike; false where they
     * read it apart. The interpreter compares a character matched alone by
     * the small letters of the tables (pcre2_match.c, OP_CHARI), where the
     * JIT, and the interpreter's repeat of the character, take it and the
     * other case the tables give it, and PCRE2 reads a class of a character
     * and that other case as the character, caseless (pcre2_compile.c):
     * under macOS's tr_TR.ISO8859-9 the dotless i "\xFD" takes "I" on the
     * JIT alone, "I" the dotted capital "\xDD" on the interpreter alone. The
     * probe reads the atom alone on the interpreter; repeated, it reads it
     * as the JIT does alone. An atom that opens a group, which a repeat
     * would not take whole, is read alone.
     *
     * @param CharSet $alone the set the probe reads for the atom alone
     *
     * @return CharSet|false|null
     */
    private static function alikeOnEveryPath(CharSet $alone, string $atom, string $modifiers, string $startVerbs)
    {
        if (0 === strncmp($atom, '(', strlen('('))) {
            return $alone;
        }

        $repeated = self::scan($atom.'+', false, $modifiers, '', $startVerbs);
        if (!$repeated instanceof CharSet) {
            return $repeated;
        }

        return $repeated->key() === $alone->key() ? $alone : false;
    }

    /**
     * The set of a byte atom read caselessly under (*UCP), for a target
     * whose release reads the case of a byte above ASCII otherwise than the
     * running engine: from PCRE2 10.35 the character of the byte's value
     * gives it, before it the tables, as without (*UCP). Where the engine
     * reads Unicode's case and the target PCRE2's own tables, which give
     * no byte above ASCII another case, the atom takes the bytes above
     * ASCII it takes read case-sensitively, and the ASCII ones it takes
     * caselessly, which both releases read alike: no case joins a byte
     * above ASCII to an ASCII character. Not known elsewhere, false: the
     * engine reads no other release's case.
     *
     * @return CharSet|false|null
     */
    private static function caselessUnderUcpOfTheTables(string $atom, string $modifiers, string $startVerbs, string $tables)
    {
        if (CharacterTables::BUILT_IN !== $tables || !PcreTarget::runtime()->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf())) {
            return false;
        }

        $caseless = self::query($atom, false, $modifiers, $startVerbs, true, $tables);
        // "r" alone, which keeps ASCII apart under "i", is refused before
        // PCRE2 10.43.
        $caseSensitive = self::query($atom, false, str_replace(['i', 'r'], '', $modifiers), $startVerbs, true, $tables);
        if (null === $caseless || null === $caseSensitive) {
            return null;
        }

        return $caseless->intersect(CharSet::range(0, 0x7F))->union($caseSensitive->intersect(CharSet::range(0x80, 0xFF)));
    }

    /**
     * The set, false when the probe cannot be written or PCRE refuses it,
     * null when the engine gave up under its limits.
     *
     * @return CharSet|false|null
     */
    private static function scan(string $atom, bool $unicode, string $modifiers, string $global, string $startVerbs)
    {
        $delimiter = self::delimiterFor($atom.$startVerbs);
        if (null === $delimiter) {
            return false;
        }

        $pattern = self::probe($atom, $unicode, $modifiers, $global, $startVerbs, $delimiter);
        $subject = $unicode ? self::unicodeSubject() : self::byteSubject();
        $ranges = [];

        // A block at a time: a run over the whole subject (".") would pass the
        // engine's backtrack limit with the JIT off. Runs cut at a block's
        // edge join again in the set.
        foreach (self::blocks($unicode, \strlen($subject)) as [$blockStart, $blockLength]) {
            $block = (string) substr($subject, $blockStart, $blockLength);
            $runs = self::matchAll($pattern, $block);
            if (!\is_array($runs)) {
                return $runs;
            }

            $position = 0;
            foreach ($runs as $text) {
                // Every character stands once in the subject: a run is found
                // where the previous one ended, or further on.
                $offset = '' === $text ? false : strpos($block, $text, $position);
                if (false === $offset) {
                    continue;
                }

                $position = $offset + \strlen($text);
                $from = $blockStart + $offset;
                $after = $blockStart + $position;
                $ranges[] = $unicode
                    ? [self::codePointAt($from), self::codePointAt($after) - 1]
                    : [$from, $after - 1];
            }
        }

        return CharSet::fromRanges($ranges)->intersect(CharSet::universe($unicode));
    }

    /**
     * The pattern that scans for the atom. A Unicode probe runs with the JIT
     * (about seven times faster over the million code points) when its atom
     * holds no parenthesis, or is an extended class: the JIT crashes PHP on
     * some pattern and subject pairs, and every known one needs a capture
     * and a backreference, which neither can hold. The interpreter would not
     * answer for an extended class the JIT runs: it takes every character
     * below U+0100 for some (see casesOf()). A byte probe runs without
     * it: compiling it costs more than reading 256 bytes. No delimiter here
     * is one the verbs hold.
     *
     * The probe reads which characters the atom holds, not where a search
     * would find one: "(*NO_START_OPT)" turns off the start-up study, whose
     * set of first code units can leave members out. Under a Latin-1 locale
     * "(*UTF)" without u, PCRE2 10.49 reads "é" as a word character, yet
     * '/(*UTF)\w/' does not find it in "é": the study leaves out its lead
     * byte.
     *
     * "X" has PHP 7.4 refuse the escapes PHP 8 refuses: it reads '/[\777]/'
     * as "7" otherwise. PHP 8 reads "X" as nothing.
     *
     * @return non-empty-string
     */
    private static function probe(string $atom, bool $unicode, string $modifiers, string $global, string $startVerbs, string $delimiter): string
    {
        $jit = self::$jit && $unicode && (0 === strncmp($atom, '(?[', strlen('(?[')) || false === strpos($atom, '('));

        return $delimiter.($jit ? '' : NoJit::VERB).self::NO_START_OPT.$startVerbs.'(?'.$modifiers.':'.$atom.')++'.$delimiter.$global.'X';
    }

    /**
     * The first delimiter the text does not hold; null when it holds them
     * all.
     */
    private static function delimiterFor(string $text): ?string
    {
        foreach (self::DELIMITERS as $candidate) {
            if (false === strpos($text, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Every match of the probe in the block; false when PCRE refuses the
     * probe, null when the engine gave up under its limits. The probe runs
     * under the library's floor, the warning of a refusal caught.
     *
     * @param non-empty-string $pattern
     *
     * @return list<string>|false|null
     */
    private static function matchAll(string $pattern, string $block)
    {
        set_error_handler(static fn (): bool => true);

        try {
            $result = LibraryPcre::matchAll($pattern, $block, $matches);
        } catch (InternalFailureException $failure) {
            return self::gaveUp($failure);
        } finally {
            restore_error_handler();
        }

        return false === $result ? false : $matches[0] ?? [];
    }

    /**
     * Every run the categories probe matches in the block, each with the
     * group of its branch and their byte offsets, a branch it did not take
     * null; false when PCRE refuses the probe, null when the engine gave up
     * under its limits.
     *
     * @param non-empty-string $pattern
     *
     * @return list<array<array{?string, int}>>|false|null
     */
    private static function runs(string $pattern, string $block)
    {
        set_error_handler(static fn (): bool => true);

        try {
            $result = LibraryPcre::matchAll($pattern, $block, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        } catch (InternalFailureException $failure) {
            return self::gaveUp($failure);
        } finally {
            restore_error_handler();
        }

        return false === $result ? false : $matches;
    }

    /**
     * What a probe that gave no answer says: null when the engine gave up
     * under its limits, false when PCRE refused the probe.
     *
     * @return false|null
     */
    private static function gaveUp(InternalFailureException $failure): ?bool
    {
        return \in_array($failure->pcreError, [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR], true) ? null : false;
    }

    /**
     * The byte offset and length of each block of the subject, cut on
     * character boundaries.
     *
     * @return list<array{int, int}>
     */
    private static function blocks(bool $unicode, int $length): array
    {
        if (!$unicode) {
            return [[0, $length]];
        }

        $blocks = [];
        $characters = 0x110000 - 0x800;
        for ($first = 0; $first < $characters; $first += self::BLOCK_SIZE) {
            $start = self::offsetOf(self::codePointOfIndex($first));
            $last = min($first + self::BLOCK_SIZE, $characters);
            $end = $last >= $characters ? $length : self::offsetOf(self::codePointOfIndex($last));
            $blocks[] = [$start, $end - $start];
        }

        return $blocks;
    }

    /**
     * The code point at a position in the subject's order: the surrogates
     * are left out.
     */
    private static function codePointOfIndex(int $index): int
    {
        return $index < 0xD800 ? $index : $index + 0x800;
    }

    /**
     * Where a code point starts in the Unicode subject.
     */
    private static function offsetOf(int $codePoint): int
    {
        switch (true) {
            case true === $codePoint < 0x80:
                return $codePoint;
            case true === $codePoint < 0x800:
                return self::TWO_BYTES_AT + ($codePoint - 0x80) * 2;
            case true === $codePoint < 0xD800:
                return self::THREE_BYTES_AT + ($codePoint - 0x800) * 3;
            case true === $codePoint < 0x10000:
                return self::AFTER_SURROGATES_AT + ($codePoint - 0xE000) * 3;
            default:
                return self::FOUR_BYTES_AT + ($codePoint - 0x10000) * 4;
        }
    }

    private static function codePointAt(int $offset): int
    {
        switch (true) {
            case true === $offset < self::TWO_BYTES_AT:
                return $offset;
            case true === $offset < self::THREE_BYTES_AT:
                return 0x80 + intdiv($offset - self::TWO_BYTES_AT, 2);
            case true === $offset < self::AFTER_SURROGATES_AT:
                return 0x800 + intdiv($offset - self::THREE_BYTES_AT, 3);
            case true === $offset < self::FOUR_BYTES_AT:
                return 0xE000 + intdiv($offset - self::AFTER_SURROGATES_AT, 3);
            default:
                return 0x10000 + intdiv($offset - self::FOUR_BYTES_AT, 4);
        }
    }

    private static function byteSubject(): string
    {
        return self::$byteSubject ??= implode('', array_map(\Closure::fromCallable('chr'), range(0, 0xFF)));
    }

    /**
     * Every code point but the surrogates, in order, as one UTF-8 string.
     */
    private static function unicodeSubject(): string
    {
        return self::$unicodeSubject ??= self::textOf(CharSet::universe(true));
    }

    /**
     * The characters of the set, in order, as one UTF-8 string.
     */
    private static function textOf(CharSet $set): string
    {
        $text = '';
        foreach ($set->ranges as [$from, $to]) {
            for ($start = $from; $start <= $to; $start += 0x10000) {
                $codePoints = range($start, min($start + 0xFFFF, $to));
                $text .= (string) mb_convert_encoding(pack('N*', ...$codePoints), 'UTF-8', 'UTF-32BE');
            }
        }

        return $text;
    }
}
