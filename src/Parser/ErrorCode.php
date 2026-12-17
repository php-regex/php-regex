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
 * What is wrong with a refused pattern, as a stable code a caller can match
 * on: every RegexException carries one, and so does a failed validation.
 * Each value reads "regex.<area>.<problem>", a segment of several words in
 * camelCase, as the lint identifiers are: "regex.group.duplicateName".
 */
enum ErrorCode: string
{
    /**
     * An escape written as an assertion is not one PCRE knows.
     */
    case AssertionInvalid = 'regex.assertion.invalid';

    /**
     * A backreference is not written in a form PCRE reads.
     */
    case BackrefInvalidSyntax = 'regex.backref.invalidSyntax';

    /**
     * A backreference points to a group number the pattern does not have.
     */
    case BackrefMissingGroup = 'regex.backref.missingGroup';

    /**
     * A backreference names a group the pattern does not have.
     */
    case BackrefMissingNamedGroup = 'regex.backref.missingNamedGroup';

    /**
     * A relative backreference points before the first group or past the last one.
     */
    case BackrefRelative = 'regex.backref.relative';

    /**
     * A backreference points to group 0, which is the whole match and no group.
     */
    case BackrefZero = 'regex.backref.zero';

    /**
     * A callout string opens with a character that is no string delimiter.
     */
    case CalloutInvalidDelimiter = 'regex.callout.invalidDelimiter';

    /**
     * A callout number is above 255.
     */
    case CalloutOutOfRange = 'regex.callout.outOfRange';

    /**
     * A callout argument is not followed by ")".
     */
    case CalloutUnclosed = 'regex.callout.unclosed';

    /**
     * A callout string is not closed by its delimiter.
     */
    case CalloutUnclosedString = 'regex.callout.unclosedString';

    /**
     * An escape is not allowed inside a character class.
     */
    case CharclassInvalidEscape = 'regex.charclass.invalidEscape';

    /**
     * A character class is not closed by "]".
     */
    case CharclassUnclosed = 'regex.charclass.unclosed';

    /**
     * A "(?#" comment is not closed by ")".
     */
    case CommentUnclosed = 'regex.comment.unclosed';

    /**
     * The pattern is past the budget of the automata analysis.
     */
    case Complexity = 'regex.complexity';

    /**
     * A conditional group needs a lookaround assertion as its condition here.
     */
    case ConditionalAssertionExpected = 'regex.conditional.assertionExpected';

    /**
     * A condition names a group the pattern does not have.
     */
    case ConditionalMissingGroup = 'regex.conditional.missingGroup';

    /**
     * The condition of a conditional group is not closed by ")".
     */
    case ConditionalUnclosed = 'regex.conditional.unclosed';

    /**
     * A VERSION condition compares with an operator other than "=" or ">=".
     */
    case ConditionalVersionOperator = 'regex.conditional.versionOperator';

    /**
     * A VERSION condition does not name a version as major.minor.
     */
    case ConditionalVersionSyntax = 'regex.conditional.versionSyntax';

    /**
     * A condition is neither a group reference, a lookaround, nor DEFINE.
     */
    case ConditionalInvalid = 'regex.conditional.invalid';

    /**
     * A conditional group has more than two branches.
     */
    case ConditionalTooManyBranches = 'regex.conditional.tooManyBranches';

    /**
     * "\c" is not followed by a character it can XOR with 0x40.
     */
    case ControlCharInvalid = 'regex.controlChar.invalid';

    /**
     * A "(?(DEFINE)...)" group has more than one branch.
     */
    case DefineTooManyBranches = 'regex.define.tooManyBranches';

    /**
     * The pattern opens with an alphanumeric, backslash or NUL delimiter.
     */
    case DelimiterInvalid = 'regex.delimiter.invalid';

    /**
     * The pattern has no closing delimiter.
     */
    case DelimiterUnclosed = 'regex.delimiter.unclosed';

    /**
     * An unescaped delimiter ends the pattern early, and what follows reads as modifiers.
     */
    case DelimiterUnescaped = 'regex.delimiter.unescaped';

    /**
     * The pattern is not valid UTF-8 under the "u" modifier.
     */
    case EncodingInvalidUtf8 = 'regex.encoding.invalidUtf8';

    /**
     * An escape such as "\x{}", "\o{}" or "\N{U+}" holds no digit.
     */
    case EscapeDigitsMissing = 'regex.escape.digitsMissing';

    /**
     * "\C" matches a single byte, which UTF mode does not allow.
     */
    case EscapeSingleByteInUtf = 'regex.escape.singleByteInUtf';

    /**
     * A backslash ends the pattern with nothing to escape.
     */
    case EscapeTrailingBackslash = 'regex.escape.trailingBackslash';

    /**
     * A backslash is followed by a letter PCRE knows no escape for.
     */
    case EscapeUnrecognized = 'regex.escape.unrecognized';

    /**
     * The escape is not supported by PCRE, or not by the targeted PCRE release.
     */
    case EscapeUnsupported = 'regex.escape.unsupported';

    /**
     * PCRE2 10.45 to 10.47 fail on an operator of an extended class in a pattern that holds a lookbehind, where the operator stands outside it.
     */
    case ExtendedClassBesideLookbehind = 'regex.extendedClass.besideLookbehind';

    /**
     * The "]" closing an extended class is not followed by ")".
     */
    case ExtendedClassBracketWithoutParen = 'regex.extendedClass.bracketWithoutParen';

    /**
     * An extended class, or a parenthesis in it, holds no expression.
     */
    case ExtendedClassEmptyExpression = 'regex.extendedClass.emptyExpression';

    /**
     * An operator in an extended class has no operand before or after it.
     */
    case ExtendedClassMissingOperand = 'regex.extendedClass.missingOperand';

    /**
     * Two operands in an extended class have no operator between them.
     */
    case ExtendedClassMissingOperator = 'regex.extendedClass.missingOperator';

    /**
     * Parentheses in an extended class are nested deeper than PCRE allows.
     */
    case ExtendedClassNestedTooDeep = 'regex.extendedClass.nestedTooDeep';

    /**
     * An extended class runs out of the operation budget.
     */
    case ExtendedClassTooComplex = 'regex.extendedClass.tooComplex';

    /**
     * An extended class "(?[" is not closed by "])".
     */
    case ExtendedClassUnclosed = 'regex.extendedClass.unclosed';

    /**
     * A parenthesis in an extended class is not closed by ")".
     */
    case ExtendedClassUnclosedParen = 'regex.extendedClass.unclosedParen';

    /**
     * An extended class holds a character that is no operand and no operator.
     */
    case ExtendedClassUnexpectedCharacter = 'regex.extendedClass.unexpectedCharacter';

    /**
     * A ")" in an extended class closes no open parenthesis.
     */
    case ExtendedClassUnmatchedClose = 'regex.extendedClass.unmatchedClose';

    /**
     * The "e" modifier was removed in PHP 7.0.
     */
    case FlagRemovedE = 'regex.flag.removedE';

    /**
     * A modifier after the closing delimiter is not one PHP knows.
     */
    case FlagUnknown = 'regex.flag.unknown';

    /**
     * The formatter wrote a pattern that does not read back as the one it was given.
     */
    case FormattingUnsafe = 'regex.formatting.unsafe';

    /**
     * The count of samples, or of near misses, asked for is negative.
     */
    case GenerateInvalidCount = 'regex.generate.invalidCount';

    /**
     * The lengths asked of a sample cannot be: a negative one, the most below the fewest, or the fewest past the longest sample drawn.
     */
    case GenerateInvalidLength = 'regex.generate.invalidLength';

    /**
     * No sample the pattern matches was found.
     */
    case GenerateNoMatch = 'regex.generate.noMatch';

    /**
     * No near miss of the pattern was found: it matched every string tried, no edit of a sample holds the length asked for, or the engine gave up checking the strings tried.
     */
    case GenerateNoNearMiss = 'regex.generate.noNearMiss';

    /**
     * Fewer different samples, or near misses, than asked for were found.
     */
    case GenerateTooFew = 'regex.generate.tooFew';

    /**
     * Two groups share a name, which needs the "J" modifier or "(?J)".
     */
    case GroupDuplicateName = 'regex.group.duplicateName';

    /**
     * Groups of the same number in a branch reset have different names.
     */
    case GroupNameConflict = 'regex.group.nameConflict';

    /**
     * A group name is expected where none is written.
     */
    case GroupNameExpected = 'regex.group.nameExpected';

    /**
     * A group name holds a non-word character, or starts with a digit.
     */
    case GroupNameInvalid = 'regex.group.nameInvalid';

    /**
     * A group name is longer than PCRE allows.
     */
    case GroupNameTooLong = 'regex.group.nameTooLong';

    /**
     * A group name is not closed by its ">", "'" or "}".
     */
    case GroupNameUnterminated = 'regex.group.nameUnterminated';

    /**
     * Groups are nested deeper than PCRE allows.
     */
    case GroupNestedTooDeep = 'regex.group.nestedTooDeep';

    /**
     * A group number is above 65535.
     */
    case GroupNumberTooBig = 'regex.group.numberTooBig';

    /**
     * An option setting has a hyphen PCRE does not take: a second one, or one after "(?^".
     */
    case GroupOptionHyphen = 'regex.group.optionHyphen';

    /**
     * A "(?" is followed by a character PCRE does not read there.
     */
    case GroupSyntax = 'regex.group.syntax';

    /**
     * A group is not closed by ")".
     */
    case GroupUnclosed = 'regex.group.unclosed';

    /**
     * A ")" closes no open group.
     */
    case GroupUnmatchedClose = 'regex.group.unmatchedClose';

    /**
     * A list of groups, as "(*scs:(1,<n>)" or "(?1(2))" holds, has an item that is no group number or name.
     */
    case GroupListItemExpected = 'regex.groupList.itemExpected';

    /**
     * A list of groups, as "(*scs:(1,<n>)" or "(?1(2))" holds, names a group the pattern does not have.
     */
    case GroupListMissingGroup = 'regex.groupList.missingGroup';

    /**
     * A list of groups, as "(*scs:(1,<n>)" or "(?1(2))" holds, has the relative number zero.
     */
    case GroupListRelativeZero = 'regex.groupList.relativeZero';

    /**
     * Not reported for a pattern: a regex of the library that gives up throws InternalFailureException, no verdict on the pattern.
     */
    case InternalPcreFailure = 'regex.internal.pcreFailure';

    /**
     * The library reached a state it does not expect, which is a bug to report.
     */
    case InternalUnexpectedState = 'regex.internal.unexpectedState';

    /**
     * "\K" is used inside a lookaround, which the targeted PHP refuses.
     */
    case KeepInLookaround = 'regex.keep.inLookaround';

    /**
     * PCRE gave up measuring the lookbehinds: past 2,001 branches measured for all of them, a group counted again at each call after a branch reset.
     */
    case LookbehindTooComplex = 'regex.lookbehind.tooComplex';

    /**
     * A lookbehind is longer than PCRE allows.
     */
    case LookbehindTooLong = 'regex.lookbehind.tooLong';

    /**
     * A lookbehind can match text of unbounded length.
     */
    case LookbehindUnbounded = 'regex.lookbehind.unbounded';

    /**
     * A lookbehind of variable length needs a newer PCRE than the target.
     */
    case LookbehindVariableLengthNotSupported = 'regex.lookbehind.variableLengthNotSupported';

    /**
     * The pattern nests deeper than the configured nesting limit.
     */
    case NestingTooDeep = 'regex.nesting.tooDeep';

    /**
     * An octal escape holds a digit that is not octal.
     */
    case OctalInvalidDigit = 'regex.octal.invalidDigit';

    /**
     * "\o" is not followed by "{".
     */
    case OctalMissingBrace = 'regex.octal.missingBrace';

    /**
     * An octal escape names a code point past the allowed maximum.
     */
    case OctalOutOfRange = 'regex.octal.outOfRange';

    /**
     * The pattern is empty, or only whitespace.
     */
    case PatternEmpty = 'regex.pattern.empty';

    /**
     * The pattern holds a NUL byte, which PHP refuses before 8.2.
     */
    case PatternNulByte = 'regex.pattern.nulByte';

    /**
     * The pattern compiles to more than PCRE's 64 KiB.
     */
    case PatternTooLarge = 'regex.pattern.tooLarge';

    /**
     * The pattern is longer than the configured maximum length.
     */
    case PatternTooLong = 'regex.pattern.tooLong';

    /**
     * PHP refused to compile the pattern.
     */
    case PcreRuntime = 'regex.pcre.runtime';

    /**
     * A POSIX collating element such as "[.a.]" or "[=a=]" is not supported.
     */
    case PosixCollatingElement = 'regex.posix.collatingElement';

    /**
     * A POSIX class name is not one PCRE knows.
     */
    case PosixInvalid = 'regex.posix.invalid';

    /**
     * A POSIX class is written outside a character class.
     */
    case PosixOutsideClass = 'regex.posix.outsideClass';

    /**
     * A "{min,max}" quantifier has its numbers out of order.
     */
    case QuantifierInvalidRange = 'regex.quantifier.invalidRange';

    /**
     * A quantifier follows nothing it can repeat.
     */
    case QuantifierNothingToRepeat = 'regex.quantifier.nothingToRepeat';

    /**
     * A quantifier number is above 65535.
     */
    case QuantifierTooBig = 'regex.quantifier.tooBig';

    /**
     * A range in a character class runs from or to something that is not a character.
     */
    case RangeInvalidBounds = 'regex.range.invalidBounds';

    /**
     * A range in a character class ends on more than one character.
     */
    case RangeInvalidEnd = 'regex.range.invalidEnd';

    /**
     * A range in a character class starts on more than one character.
     */
    case RangeInvalidStart = 'regex.range.invalidStart';

    /**
     * A range in a character class runs from a higher code point to a lower one.
     */
    case RangeReversed = 'regex.range.reversed';

    /**
     * The expanded explanation exceeds the rendering output budget.
     */
    case RenderingOutputTooLarge = 'regex.rendering.outputTooLarge';

    /**
     * A scan substring assertion has no "(" to open its group list.
     */
    case ScanSubstringMissingList = 'regex.scanSubstring.missingList';

    /**
     * A subroutine call is not written in a form PCRE reads.
     */
    case SubroutineInvalidSyntax = 'regex.subroutine.invalidSyntax';

    /**
     * A subroutine call points to a group number the pattern does not have.
     */
    case SubroutineMissingGroup = 'regex.subroutine.missingGroup';

    /**
     * A subroutine call names a group the pattern does not have.
     */
    case SubroutineMissingNamedGroup = 'regex.subroutine.missingNamedGroup';

    /**
     * A recursion condition points to a group the pattern does not have.
     */
    case SubroutineRecursion = 'regex.subroutine.recursion';

    /**
     * A relative subroutine call points before the first group or past the last one.
     */
    case SubroutineRelativeMissing = 'regex.subroutine.relativeMissing';

    /**
     * A subroutine call holds the relative number zero.
     */
    case SubroutineRelativeZero = 'regex.subroutine.relativeZero';

    /**
     * A token stands where the pattern cannot take it.
     */
    case TokenUnexpected = 'regex.token.unexpected';

    /**
     * The pattern holds a construct the target dialect cannot express.
     */
    case TranspileUnsupported = 'regex.transpile.unsupported';

    /**
     * A braced escape holds a character that is not a hexadecimal digit.
     */
    case UnicodeInvalidDigit = 'regex.unicode.invalidDigit';

    /**
     * A code point is past U+10FFFF, or past 0xFF outside UTF mode.
     */
    case UnicodeOutOfRange = 'regex.unicode.outOfRange';

    /**
     * A Unicode property is unknown, or needs a newer PCRE than the target.
     */
    case UnicodePropertyInvalid = 'regex.unicode.propertyInvalid';

    /**
     * A "\p" or "\P" escape is not written in a form PCRE reads.
     */
    case UnicodePropertyMalformed = 'regex.unicode.propertyMalformed';

    /**
     * A code point is a surrogate, which UTF mode does not allow.
     */
    case UnicodeSurrogate = 'regex.unicode.surrogate';

    /**
     * "\N{U+hhhh}" needs the "u" modifier.
     */
    case UnicodeNamedRequiresUtf = 'regex.unicodeNamed.requiresUtf';

    /**
     * "(*TURKISH_CASING)" goes with "(*CASELESS_RESTRICT)" or the "r" modifier.
     */
    case VerbConflictingCasings = 'regex.verb.conflictingCasings';

    /**
     * A verb, or an alphabetic assertion, is unknown or malformed.
     */
    case VerbInvalid = 'regex.verb.invalid';

    /**
     * A "(*LIMIT_...)" value is larger than PCRE takes.
     */
    case VerbLimitTooLarge = 'regex.verb.limitTooLarge';

    /**
     * "(*MARK)" has no name.
     */
    case VerbMarkNameMissing = 'regex.verb.markNameMissing';

    /**
     * A start-of-pattern verb is written past the start of the pattern.
     */
    case VerbMisplaced = 'regex.verb.misplaced';

    /**
     * The name of a verb is longer than PCRE allows.
     */
    case VerbNameTooLong = 'regex.verb.nameTooLong';

    /**
     * "(*TURKISH_CASING)" is used without UTF mode.
     */
    case VerbTurkishCasingWithoutUtf = 'regex.verb.turkishCasingWithoutUtf';

    /**
     * A verb such as "(*MARK:name" is not closed by ")".
     */
    case VerbUnclosed = 'regex.verb.unclosed';
}
