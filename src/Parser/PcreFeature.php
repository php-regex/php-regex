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

namespace PHPRegex\Parser;

/**
 * A behaviour PCRE2 changed, by the release it arrived in. A rule asks its
 * target whether it has the behaviour (PcreTarget::supports()), so what
 * changed when reads as one table.
 */
enum PcreFeature
{
    /**
     * The assertions and the atomic group take alphabetic names: "(*pla:", "(*positive_lookahead:", "(*nla:", "(*plb:", "(*nlb:", "(*atomic:" and their long forms.
     */
    case AlphabeticAssertionNames;

    /**
     * Script runs: "(*script_run:", "(*sr:", "(*atomic_script_run:" and "(*asr:".
     */
    case ScriptRuns;

    /**
     * Under UTF a group name may hold letters and decimal digits of any script, as "(?<nämed>a)".
     */
    case NonAsciiGroupNames;

    /**
     * Under PCRE2_EXTRA_BAD_ESCAPE_IS_LITERAL, as PHP 7.3 and 7.4 compile, an escape a class refuses once it has read it, as "[\B]", "[\N]" or the "\d" of "[a-\d]", stays refused, where it was read as its letter.
     */
    case BadEscapeInClassStaysRefused;

    /**
     * A name is read whole before it is judged: a verb name holds letters, digits and underscores, not letters only, and a name too long is refused where it ends, not at the character past the limit.
     */
    case NamesReadWhole;

    /**
     * "\p{Any}" compiles to a match of any character, one unit, where it was a property of three.
     */
    case AnyPropertyMatchesAnyCharacter;

    /**
     * "(*ACCEPT)" may be repeated, as "(*ACCEPT)??".
     */
    case QuantifiedAccept;

    /**
     * A possessive "{1}+" on a group or a subroutine call makes it atomic, where it was ignored as "{1}" is.
     */
    case PossessiveRepeatOnceIsAtomic;

    /**
     * The non-atomic lookarounds: "(*napla:", "(*naplb:" and their long forms.
     */
    case NonAtomicAssertionNames;

    /**
     * A lookbehind inside a lookahead met while a lookbehind is measured is measured too, where the lookahead was skipped whole.
     */
    case LookbehindInLookaheadMeasured;

    /**
     * A lookbehind branch whose length passes what a 32-bit integer holds is too long, where its length wrapped around.
     */
    case LookbehindLengthOverflowRefused;

    /**
     * The longest lookbehind reported is the longest branch of a lookbehind, where it was the longest branch measured for one, of a group or a called group too.
     */
    case LongestLookbehindCountsItsBranchesOnly;

    /**
     * A class of a character and its other case, as "[aA]", compiles to that character matched caselessly, where it was a class.
     */
    case CasePairClassIsACaselessCharacter;

    /**
     * A lookahead opening the pattern on a letter past ASCII read in either case has its first byte looked for only where the two cases share it: "/(?=ÿ)./iu" finds "Ÿ", where before the byte of the case written was looked for.
     */
    case AssertedFirstByteSharedByBothCases;

    /**
     * The JIT moves a possessive or atomic repeat of any character with no upper bound, the dot under "s" or "\p{Any}", to the end of the subject in one step, as the interpreter does, where it read the run one character at a time.
     */
    case JitMovesAnyCharacterRunInOneStep;

    /**
     * "(?*" and "(?<*" spell the non-atomic lookarounds.
     */
    case NonAtomicAssertionShortSyntax;

    /**
     * A group that holds a reference to itself may be backtracked into, where it was atomic.
     */
    case GroupHoldingItsOwnReferenceBacktracks;

    /**
     * A repeated assertion runs as many times as its count asks, where it ran once.
     */
    case RepeatedAssertionKeepsItsCount;

    /**
     * Under "(*UCP)" without UTF, caseless matching folds the characters past ASCII by their Unicode properties.
     */
    case UcpFoldsPastAsciiWithoutUtf;

    /**
     * A "(?(DEFINE)...)" group in a lookbehind adds nothing to its length, where it was measured as a group with its first item skipped.
     */
    case DefineSkippedInLookbehind;

    /**
     * The JIT may go on through a branch an atomic group never tried, where a character is repeated without an upper bound in the group: "/(?>b+|b)b/" finds "bb" in "bbb", where up to 10.34 it found nothing, as the interpreter does. From 10.44 it finds nothing again (AtomicGroupLeftOnceABranchMatched).
     */
    case JitGoesOnThroughABranchNotTried;

    /**
     * A count past 65535 in a brace that opens no quantifier, as "a{65536", is text instead of a count too big.
     */
    case LargeOpenCountIsText;

    /**
     * A backslash and digits past 214748363, as "\777777777777", reads as
     * an octal escape then text instead of a number too big: the engine
     * takes its three octal digits and lets the rest read as itself.
     */
    case OverflowingBackslashNumberIsOctal;

    /**
     * The JIT tries a repeat such as "\w+" again after a run of one character that the character written after it does not follow, where 10.35 to 10.40 refused every later try of a greedy "+" after another repeated character, as "-?" or "c{3}": "/-?\w+a/" finds "ba" in "b ba". The 10.39 of PHP 8.1.25 and the 10.40 of PHP 8.2.12, and of their later releases, hold the correction, and are judged by their number.
     */
    case JitTriesARepeatPastAShortRun;

    /**
     * "\p{...}" names are matched loosely ("\p{greek}", "\p{Old Italic}") and take "sc:", "scx:", four-letter script codes, Bidi classes and binary properties; a bare script name means its script extensions.
     */
    case LoosePropertyNames;

    /**
     * A class of the two cases of a letter repeated twice or more has the letter looked for in either case: "/[Aa]{2}/" finds "aa", where 10.34 to 10.39 find nothing in it.
     */
    case RepeatedCasePairSoughtInEitherCase;

    /**
     * The JIT reads a class of all but one letter of three cases right: "/[^s]b/iu" finds "一b", where up to 10.39 "[^s]", "[^µ]" and "[^σ]" took no character of three or four bytes. "[^sS]" was read right.
     */
    case JitReadsAllButALetterOfThreeCases;

    /**
     * "{,2}" and a count padded with spaces, as "{ 2 }", repeat instead of matching as text.
     */
    case OpenAndPaddedRepeatCounts;

    /**
     * Spaces are allowed inside braced escapes and references, as "\x{ 41 }" or "\g{ 1 }".
     */
    case PaddedBracedEscapes;

    /**
     * A lookbehind may hold branches of different lengths, up to 255 characters.
     */
    case VariableLengthLookbehind;

    /**
     * The "r" modifier and "(?r)": caseless matching restricted to one script.
     */
    case CaselessRestrictModifier;

    /**
     * "(?a)" and its "D", "S", "W", "P", "T" variants: ASCII-only classes.
     */
    case AsciiOptions;

    /**
     * Under UCP "\w" matches a non-spacing mark (\p{Mn}) and a connector punctuation (\p{Pc}) too, as "\u{301}".
     */
    case UcpWordTakesMarksAndConnectors;

    /**
     * Under UCP "[[:xdigit:]]" matches the fullwidth hex digits too, as "\u{FF10}" and "\u{FF21}".
     */
    case UcpHexDigitTakesFullwidthForms;

    /**
     * Under UCP the JIT reads [:print:] and [:graph:] beside another class as the interpreter does: "/[[:print:]\s]/u" matches a newline, where up to 10.42 it found none.
     */
    case JitReadsPrintingClassesBesideAnother;

    /**
     * The tables of a locale leave out a case past one byte, where they held the low byte of it: under a UTF-8 locale of macOS "ÿ" is its own other case, not "x", the low byte of U+0178.
     */
    case CasePastOneByteLeftOutOfTheTables;

    /**
     * After a subroutine call the interpreter gives the groups inside the called one their earlier values back, as the JIT does: "(?(DEFINE)(?<p>(\d)))(?&p)" leaves group 2 unset.
     */
    case CallCapturesGivenBack;

    /**
     * The JIT tries a repeat of one character again where a later try starts it earlier than the last one did, where 10.35 to 10.42 took it to fail there: "/(?:19|1)\d+99/" finds "1999".
     */
    case JitTriesARepeatFromAnEarlierPlace;

    /**
     * The start-up study passes over a lookahead that stands before an item that always reads a character: "/a?(?=a)[Aa]/" finds "a" in "a", where before it finds nothing, and "/(?=(?=\w)a)b?[Aa]/" no longer does.
     */
    case StudyPassesOverLookaheadBeforeCharacter;

    /**
     * A group name may be 128 code units long, not 32.
     */
    case LongGroupNames;

    /**
     * The JIT clears the groups of a possessive repeat at each start of the match, where 10.32 to 10.42 left one set from an earlier start: "/a(a)*+b/" leaves group 1 unset on "aacab". Judged from 10.44, the first release PHP bundles with it.
     */
    case PossessiveRepeatGroupsClearedEachStart;

    /**
     * The JIT leaves an atomic group once a branch of it matched, whatever character is repeated without an upper bound in it, where 10.35 to 10.42 may go on through a later branch, or miss a match: "/(?>b*+..+|)b/" finds nothing in "bbaa", and "/(?>a+?)b/" finds "ab" in "aab". Judged from 10.44, the first release PHP bundles with it.
     */
    case AtomicGroupLeftOnceABranchMatched;

    /**
     * Without the JIT, a lookbehind branch of more than one length after a first one of one length is read as the JIT reads it: "/(?<=x|b{1,2})b/" finds the second "b" of "bb", where 10.43 and 10.44 found nothing. Judged from 10.46, the first release checked after them.
     */
    case LookbehindBranchReadAfterOneOfOneLength;

    /**
     * "(*scan_substring:(1)...)", or "(*scs:": a match read inside a capture.
     */
    case ScanSubstring;

    /**
     * Perl extended character classes, "(?[ ... ])".
     */
    case ExtendedCharClass;

    /**
     * "(*CASELESS_RESTRICT)" and "(*TURKISH_CASING)".
     */
    case CasingSettingVerbs;

    /**
     * "\8" or "\9" followed by eight digits or more is a reference, not a digit and text.
     */
    case HugeBackreferenceNumberIsReference;

    /**
     * A number past its limit, 65535 or the 1000 of the major of a version condition, is reported past the whole number.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case NumberTooBigPastWholeNumber;

    /**
     * An error in a "(*LIMIT_x=" value is reported on the faulty character.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case LimitValueErrorOnFaultingCharacter;

    /**
     * An unknown POSIX class or collating element is reported past its end.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case PosixItemErrorPastItsEnd;

    /**
     * A character no property name holds makes "\p{...}" malformed at that character.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case MalformedPropertyName;

    /**
     * A range from a type, a POSIX class or a property is read to its end before it is refused.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case RangeFromTypeReadToItsEnd;

    /**
     * "[\w\E-a]": the empty quote is skipped, and the hyphen makes a range.
     */
    case EmptyQuoteSkippedAfterClassEscape;

    /**
     * Under "(?xx)", a space between a class escape and a hyphen no longer
     * keeps the hyphen a member: "[\d -z]" is the range "\d-z", which is refused.
     */
    case SpacedHyphenAfterClassEscapeMakesRange;

    /**
     * "\k" in a class is the letter k, not an invalid escape.
     */
    case ClassBackslashKIsLetter;

    /**
     * "\x" with no hexadecimal digit is an error, not a NUL.
     */
    case HexEscapeNeedsDigits;

    /**
     * "[\E" or "[\Q\E" at the end of the pattern is a class left open, not a trailing backslash.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case EmptyQuoteOpeningClassIsUnclosed;

    /**
     * An escape a class refuses, as "\N" or "\z", ending a range is refused as that escape, not as an invalid range.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case ClassEscapeEndingRangeRefusedAsEscape;

    /**
     * "\N{" in a class is refused as a character name whatever follows the brace, where a count after "\N" was read as one.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case NamedCharacterBraceRefusedInClass;

    /**
     * A class compiles from its ranges sorted and merged: the other cases a caseless class adds past the map are added once, "[\p{Any}]" or a class of every byte compiles to a match of any character and "\P{Any}" to a class of none, where each member added its own.
     */
    case ClassesCompiledFromMergedRanges;

    /**
     * A caseless back reference compiles to one unit more, which holds its case rules.
     */
    case CaselessReferenceHoldsItsCaseRules;

    /**
     * Under i, "\p{Lu}", "\p{Ll}" and "\p{Lt}" match every cased letter, as "\p{Lc}" does, where they matched as written.
     */
    case CaselessCasePropertiesMatchCasedLetters;

    /**
     * The character a lookahead opening the pattern asserts is not looked for first where the pattern requires a character of the same value: "/(?=a)b?a/" finds "a" in "a", where 10.32 to 10.44 found nothing.
     */
    case AssertedFirstCharacterCheckedAgainstRequired;

    /**
     * Under UTF a negated class that leaves no character past ASCII compiles to the bytes it takes, which the start-up study reads: "/(?=[^\x00-\x60b-\x{10FFFF}])b?[Aa]/u" finds nothing in "a", where before it finds "a". Seen in 10.46, not in 10.44; 10.45 rewrote how a class is compiled.
     */
    case StudyReadsClassOfNoCharacterPastAscii;

    /**
     * Under UTF a negated type or POSIX class kept to ASCII holds what it does alone beside another member of a class: "/(?aS)[\Sk]/iu" matches "\u{100}", which 10.44 left out. Seen in 10.46, not in 10.44; 10.45 rewrote how a class is compiled.
     */
    case NegatedAsciiClassHeldBesideAMember;

    /**
     * The interpreter takes every character below U+0100, or none, for a class that writes no such character and whose characters, other cases included, stand in six places or more, the first of them opening at U+0100 and holding U+0101: "/(*NO_JIT)x[\x{100}\x{3F4}-\x{520}]/iu" matches "xb". Read right beside "\h", "\v" or "\p{Any}"; where a match may open with the class, what PCRE2 looks for first may hide it. Seen in 10.45 to 10.50, not in 10.42 nor 10.44; 10.45 rewrote how a class is compiled.
     */
    case WideClassMayTakeEveryByte;

    /**
     * The Unicode tables are those of Unicode 16: a character it added has its properties and its cases, and "/\x{A7CB}/iu" finds "ɤ", which 10.44 does not.
     */
    case UnicodeSixteenTables;

    /**
     * Without UTF, "\p{Any}" adds nothing to a class of properties alone: "[\p{L}\p{Any}]" does not match "1", as it did up to 10.44, where "[\p{L}a\p{Any}]" still does.
     */
    case AnyAddsNothingBesideAProperty;

    /**
     * The minor of "(?(VERSION>=10.xx)" is read whole, not as two digits.
     */
    case VersionConditionWholeNumbers;

    /**
     * A call may return capture groups, as "(?1(2,<name>))".
     */
    case CallsReturnCaptureGroups;

    /**
     * A list of groups that opens no "(", or holds an item that is no number or name, is refused as such, where it was a missing ")" at the end of the pattern and a reference to no group elsewhere.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case GroupListErrors;

    /**
     * An unclosed "\g<3" or "\g{3" is refused after the number, not at "\g".
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case GReferenceNumberReadBeforeClosing;

    /**
     * "\N{U+...}" without UTF is read to its brace before it is refused.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case NamedCodePointReadBeforeModeCheck;

    /**
     * An error in a callout condition is reported at the start of the item.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case CalloutConditionErrorAtItemStart;

    /**
     * Most syntax errors are reported past the faulty character rather than on it.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case ErrorOffsetPastTheFault;

    /**
     * An alphabetic name the pattern ends in, as "(*pla", is a missing ")", not an unknown assertion.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case AlphaNameAtPatternEndIsUnclosed;

    /**
     * A character after the major of "(?(VERSION=10z)" is a version error, not a condition left open.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case VersionConditionLeftOpenIsVersionError;

    /**
     * A conditional on a name that holds more than two branches is not reported on that name.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case BranchCountErrorOffTheConditionName;

    /**
     * Under UTF a surrogate written in braces, "\x{d800" or "\o{154000", is refused before the closing brace is looked for.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case SurrogateRefusedBeforeBrace;

    /**
     * A pattern too large to compile is reported at offset 0, not at its end.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case TooLargeAtPatternStart;

    /**
     * A substring scan compiles each group it lists once, and a name several groups bear only while one of them is not listed before it, where each item listed compiled.
     */
    case ScanSubstringListsEachGroupOnce;

    /**
     * A braced escape left open at the end of the pattern is reported at the end, not past it.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case UnclosedBraceAtPatternEnd;

    /**
     * A pattern that holds a lookbehind compiles an operator of an extended class outside it, and a lookbehind an extended class that nests a class or a parenthesis, where both failed.
     */
    case ExtendedClassBesideLookbehindCompiles;

    /**
     * A pattern found too large only where a group or the pattern ends is reported at the end of the pattern again.
     *
     * @internal where or how PCRE2 reports an error, for a pattern refused either way
     */
    case TooLargeAtGroupEndReportedAtPatternEnd;

    /**
     * A possessive count on a back reference compiles to a possessive repeat, where it wrapped the reference in an atomic group.
     */
    case PossessiveReferenceRepeatedInPlace;

    /**
     * The JIT enters a non-atomic lookbehind again with another length as the interpreter does: "/^a(?<*a?)$/" refuses "aa", where the JIT of 10.44 matched it.
     */
    case JitReadsANonAtomicLookbehindEnteredAgain;

    /**
     * The JIT sizes the frame of a possessive capturing group a call inside it returns, where 10.47 to 10.49 write past it (advisory GHSA-xp6h-2mfg-88g9).
     */
    case JitSizesAGroupACallReturns;

    /**
     * Two refused properties of one kind that differ, as "\P{L}" and "\P{N}", share a character when a repeat of the first is compared with the second: "/\P{L}+\P{N}/u" finds "!!", where up to 10.49 the repeat was made possessive and found nothing.
     */
    case RefusedPropertiesOfOneKindShareACharacter;

    /**
     * The interpreter counts a group a call returns only where it is set, as the JIT does: "/(*NO_JIT)(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/" writes ["a"] on "a", where 10.47 to 10.49 write [0 => "a", 1 => "", "r" => "", 2 => ""].
     */
    case ReturnedGroupsCountedWhereSet;

    /**
     * The JIT compiles a non-atomic assertion, which 10.34 left to the interpreter, PHP warning that the JIT failed to allocate memory.
     */
    case JitCompilesNonAtomicAssertions;

    /**
     * The JIT compiles "(*COMMIT)", "(*PRUNE)", "(*SKIP)" and a named "(*THEN:NAME)" inside a non-atomic assertion, and names a feature it does not support as such; 10.35 to 10.44 refused them as a failed allocation, on which PHP turns its JIT off.
     */
    case JitCompilesCutVerbsInNonAtomicAssertions;

    /**
     * A repeat at the end of a pattern that calls itself whole is left as written, not made possessive: "~x(?R)a|a*~" finds "xaa", where up to 10.49 it found the empty string.
     */
    case RepeatEndingAPatternThatCallsItselfKeptAsWritten;

    /**
     * The JIT tries a repeat of one character again after "(*PRUNE)", "(*SKIP)" or "(*THEN)" gave up a run of it, where it could take the next try to fail there: "/\w*a(*PRUNE)a|./" finds nothing in "a1a". 10.32 to 10.49 were seen to find "1", and the change log of PCRE2 dates the correction to 10.50.
     */
    case JitTriesARepeatAVerbGaveUp;

    /**
     * The JIT goes back into the first copies of a capture counted possessively from two or more, without an upper bound, to take another alternative there: "/(aa|a){2,}+/" finds "aa" in "aa". 10.32 to 10.49 were seen to find nothing, and the change log of PCRE2 dates the correction to 10.50. It leaves out a capture that holds another, "\K", a mark, or a call that returns a group or runs one of the two: "/(aa|(a)){2,}+/" and "/(aa|a\K){2,}+/" find nothing in "aa" on 10.50 either.
     */
    case JitGoesBackIntoACountedCapture;

    /**
     * Where the JIT looks for the first characters of a match, the count of an item it cannot read stays for the alternative it reads next, or for what follows an item the match may skip: "/(?:ab|b)\w{2}/u" finds nothing in "baa", where up to 10.44 it finds it. 10.50 finds it again: its change log dates the count of the alternatives to it, and a part of what follows an item the match may skip to 10.48.
     */
    case JitKeepsACountPastItsAlternative;

    /**
     * Where the JIT looks for the first characters of a match, the count of a class the match may skip is not kept for what it reads next: "/abcd[ef]{0,2}|wxyz/" finds "wxyz", where 10.45 to 10.47 find nothing. A build of one of these may hold the correction, as that of 10.46 in Debian 13 does.
     */
    case JitForgetsTheCountOfASkippedClass;

    /**
     * The JIT keeps room for the count of a back reference repeated possessively with a count range, as "\1{2,}+", where 10.48 and 10.49 may leave it out and write past their memory (advisory GHSA-q9x7-hgmq-fm6m).
     */
    case JitSizesAPossessiveReferenceRange;

    /**
     * The PCRE2 release the behaviour arrived in, as "10.45".
     */
    public function release(): string
    {
        return match ($this) {
            self::AlphabeticAssertionNames,
            self::ScriptRuns,
            self::NonAsciiGroupNames,
            self::BadEscapeInClassStaysRefused,
            self::NamesReadWhole,
            self::AnyPropertyMatchesAnyCharacter => '10.33',
            self::QuantifiedAccept,
            self::PossessiveRepeatOnceIsAtomic,
            self::NonAtomicAssertionNames,
            self::LookbehindInLookaheadMeasured,
            self::LookbehindLengthOverflowRefused,
            self::LongestLookbehindCountsItsBranchesOnly,
            self::CasePairClassIsACaselessCharacter,
            self::AssertedFirstByteSharedByBothCases,
            self::JitMovesAnyCharacterRunInOneStep => '10.34',
            self::NonAtomicAssertionShortSyntax,
            self::GroupHoldingItsOwnReferenceBacktracks,
            self::RepeatedAssertionKeepsItsCount,
            self::UcpFoldsPastAsciiWithoutUtf,
            self::DefineSkippedInLookbehind,
            self::JitGoesOnThroughABranchNotTried,
            self::JitCompilesNonAtomicAssertions => '10.35',
            self::LargeOpenCountIsText,
            self::OverflowingBackslashNumberIsOctal => '10.37',
            self::LoosePropertyNames,
            self::RepeatedCasePairSoughtInEitherCase,
            self::JitReadsAllButALetterOfThreeCases => '10.40',
            self::JitTriesARepeatPastAShortRun => '10.41',
            self::OpenAndPaddedRepeatCounts,
            self::PaddedBracedEscapes,
            self::VariableLengthLookbehind,
            self::CaselessRestrictModifier,
            self::AsciiOptions,
            self::UcpWordTakesMarksAndConnectors,
            self::UcpHexDigitTakesFullwidthForms,
            self::JitReadsPrintingClassesBesideAnother,
            self::CasePastOneByteLeftOutOfTheTables,
            self::CallCapturesGivenBack,
            self::JitTriesARepeatFromAnEarlierPlace,
            self::StudyPassesOverLookaheadBeforeCharacter => '10.43',
            self::LongGroupNames,
            self::PossessiveRepeatGroupsClearedEachStart,
            self::AtomicGroupLeftOnceABranchMatched => '10.44',
            self::ScanSubstring,
            self::ExtendedCharClass,
            self::CasingSettingVerbs,
            self::HugeBackreferenceNumberIsReference,
            self::NumberTooBigPastWholeNumber,
            self::LimitValueErrorOnFaultingCharacter,
            self::PosixItemErrorPastItsEnd,
            self::MalformedPropertyName,
            self::RangeFromTypeReadToItsEnd,
            self::EmptyQuoteSkippedAfterClassEscape,
            self::SpacedHyphenAfterClassEscapeMakesRange,
            self::ClassBackslashKIsLetter,
            self::HexEscapeNeedsDigits,
            self::EmptyQuoteOpeningClassIsUnclosed,
            self::ClassEscapeEndingRangeRefusedAsEscape,
            self::NamedCharacterBraceRefusedInClass,
            self::ClassesCompiledFromMergedRanges,
            self::CaselessReferenceHoldsItsCaseRules,
            self::CaselessCasePropertiesMatchCasedLetters,
            self::AssertedFirstCharacterCheckedAgainstRequired,
            self::StudyReadsClassOfNoCharacterPastAscii,
            self::NegatedAsciiClassHeldBesideAMember,
            self::WideClassMayTakeEveryByte,
            self::UnicodeSixteenTables,
            self::AnyAddsNothingBesideAProperty,
            self::JitCompilesCutVerbsInNonAtomicAssertions,
            self::JitKeepsACountPastItsAlternative => '10.45',
            self::LookbehindBranchReadAfterOneOfOneLength => '10.46',
            self::VersionConditionWholeNumbers,
            self::CallsReturnCaptureGroups,
            self::GroupListErrors,
            self::GReferenceNumberReadBeforeClosing,
            self::NamedCodePointReadBeforeModeCheck,
            self::CalloutConditionErrorAtItemStart,
            self::ErrorOffsetPastTheFault,
            self::AlphaNameAtPatternEndIsUnclosed,
            self::VersionConditionLeftOpenIsVersionError,
            self::BranchCountErrorOffTheConditionName,
            self::SurrogateRefusedBeforeBrace,
            self::TooLargeAtPatternStart,
            self::ScanSubstringListsEachGroupOnce => '10.47',
            self::UnclosedBraceAtPatternEnd,
            self::ExtendedClassBesideLookbehindCompiles,
            self::TooLargeAtGroupEndReportedAtPatternEnd,
            self::PossessiveReferenceRepeatedInPlace,
            self::JitReadsANonAtomicLookbehindEnteredAgain,
            self::JitForgetsTheCountOfASkippedClass => '10.48',
            self::JitSizesAGroupACallReturns,
            self::RefusedPropertiesOfOneKindShareACharacter,
            self::ReturnedGroupsCountedWhereSet,
            self::RepeatEndingAPatternThatCallsItselfKeptAsWritten,
            self::JitTriesARepeatAVerbGaveUp,
            self::JitGoesBackIntoACountedCapture,
            self::JitSizesAPossessiveReferenceRange => '10.50',
        };
    }
}
