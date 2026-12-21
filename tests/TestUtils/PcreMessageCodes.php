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

namespace PHPRegex\Tests\TestUtils;

/**
 * The error codes that may report each compile error PCRE2 names.
 *
 * A consumer switches on the code: the code must name the problem PCRE
 * reports. One message may cover several distinct problems (a missing group
 * reached by a backreference, a subroutine call or a condition), so a
 * message allows several codes; a message that names one construct never
 * allows the "(?"-syntax catch-all.
 *
 * The keys are the texts PHP 8.4 with PCRE2 10.49 prints between
 * "Compilation failed: " and " at offset N". A message listed with no code
 * is one whose code is still to be decided. A code that names what only
 * some releases report under its message is held to them in RELEASES:
 * codesFor() gives the codes a message allows on one release.
 */
final class PcreMessageCodes
{
    public const CODES = [
        // The wording of the older releases the suite runs on: PCRE2 10.40 to 10.44.
        'lookbehind assertion is not fixed length' => ['regex.lookbehind.unbounded', 'regex.lookbehind.variableLengthNotSupported'],
        'assertion expected after (?( or (?(?C)' => ['regex.conditional.assertionExpected'],
        'digits missing in \\x{} or \\o{} or \\N{U+}' => ['regex.escape.digitsMissing'],
        '\\ at end of pattern' => ['regex.escape.trailingBackslash'],
        'digit expected after (?+ or (?-' => ['regex.subroutine.invalidSyntax'],
        'subpattern name is too long (maximum 32 code units)' => ['regex.group.nameTooLong'],

        // The wording of PCRE2 10.32, and of 10.33 for some.
        'invalid escape sequence in character class' => ['regex.charclass.invalidEscape'],
        'syntax error in subpattern name (missing terminator)' => ['regex.group.nameUnterminated'],
        'group name must start with a non-digit' => ['regex.group.nameInvalid'],
        'unknown property name after \\P or \\p' => ['regex.unicode.propertyInvalid'],
        'subpattern name is too long (maximum 32 characters)' => ['regex.group.nameTooLong'],
        'group number is too big' => ['regex.group.numberTooBig'],
        'conditional group contains more than two branches' => ['regex.conditional.tooManyBranches'],
        'DEFINE group contains more than one branch' => ['regex.define.tooManyBranches'],

        // PCRE2 10.45 to 10.47 fail on an operator of an extended class
        // their walk over the lookbehinds meets.
        'internal error: unknown meta code in check_lookbehinds()' => ['regex.extendedClass.besideLookbehind'],

        // The library refuses "\C" under "u" anywhere, on purpose.
        '\\C is not allowed in a lookbehind assertion in UTF-8 mode' => ['regex.escape.singleByteInUtf'],

        // Verbs and alpha assertions.
        '(*MARK) must have an argument' => ['regex.verb.markNameMissing'],
        // A start-of-pattern verb placed later, and a verb left open, are
        // both refused under this message.
        // A limit past 4294967289 is malformed too.
        '(*VERB) not recognized or malformed' => ['regex.verb.invalid', 'regex.verb.misplaced', 'regex.verb.unclosed', 'regex.verb.limitTooLarge'],
        'name is too long in (*MARK), (*PRUNE), (*SKIP), or (*THEN)' => ['regex.verb.nameTooLong'],
        '(*alpha_assertion) not recognized' => ['regex.verb.invalid'],

        // Group openers and inline options.
        'unrecognized character after (? or (?-' => ['regex.group.syntax'],
        'unrecognized character after (?P' => ['regex.group.syntax'],
        'invalid hyphen in option setting' => ['regex.group.optionHyphen'],
        'missing closing parenthesis' => ['regex.group.unclosed', 'regex.extendedClass.unclosedParen', 'regex.verb.unclosed'],
        'unmatched closing parenthesis' => ['regex.group.unmatchedClose', 'regex.extendedClass.unmatchedClose'],
        'missing opening parenthesis' => ['regex.scanSubstring.missingList'],
        'subpattern number is too big' => ['regex.group.numberTooBig'],
        // Undecided: "(?+" with no digit names a relative call, which has no
        // syntax code of its own; "(?R" followed by anything but ")".
        'digit expected after (?+' => ['regex.subroutine.invalidSyntax'],
        '(?R (recursive pattern call) must be followed by a closing parenthesis' => ['regex.subroutine.invalidSyntax'],

        // Group names.
        // In a condition, what cannot start a name is no condition at all:
        // "(?(+a)", "(?({2})", "(?( VERSION=10)".
        'subpattern name expected' => ['regex.group.nameExpected', 'regex.conditional.invalid'],
        'subpattern name must start with a non-digit' => ['regex.group.nameInvalid'],
        'syntax error in subpattern name (missing terminator?)' => ['regex.group.nameUnterminated'],
        'subpattern name is too long (maximum 128 code units)' => ['regex.group.nameTooLong'],
        'two named subpatterns have the same name (PCRE2_DUPNAMES not set)' => ['regex.group.duplicateName'],
        'different names for subpatterns of the same number are not allowed' => ['regex.group.nameConflict'],

        // References: backreferences, subroutine calls, conditions and the
        // group lists of a scan substring or a call all name a group.
        'reference to non-existent subpattern' => [
            'regex.backref.missingGroup',
            'regex.backref.missingNamedGroup',
            'regex.backref.relative',
            'regex.backref.zero',
            'regex.subroutine.missingGroup',
            'regex.subroutine.missingNamedGroup',
            'regex.subroutine.relativeMissing',
            'regex.subroutine.recursion',
            'regex.groupList.missingGroup',
            'regex.conditional.missingGroup',
        ],
        'a relative value of zero is not allowed' => ['regex.backref.zero', 'regex.subroutine.relativeZero', 'regex.groupList.relativeZero'],
        'syntax error in subpattern number (missing terminator?)' => ['regex.backref.invalidSyntax', 'regex.subroutine.invalidSyntax'],
        '\\g is not followed by a braced, angle-bracketed, or quoted name/number or by a plain number' => ['regex.backref.invalidSyntax'],
        '\\k is not followed by a braced, angle-bracketed, or quoted name' => ['regex.backref.invalidSyntax'],
        'expected capture group number or name' => ['regex.groupList.itemExpected'],

        // Conditions.
        'atomic assertion expected after (?( or (?(?C)' => ['regex.conditional.assertionExpected'],
        // PCRE reports a list of groups left open, "(?1(1x))" or
        // "(*scs:(1x)a)", with the message of a condition.
        'missing closing parenthesis for condition' => ['regex.conditional.unclosed', 'regex.group.unclosed'],
        'conditional subpattern contains more than two branches' => ['regex.conditional.tooManyBranches'],
        'DEFINE subpattern contains more than one branch' => ['regex.define.tooManyBranches'],
        'syntax error or number too big in (?(VERSION condition' => ['regex.conditional.versionSyntax', 'regex.conditional.versionOperator'],

        // Callouts.
        'unrecognized string delimiter follows (?C' => ['regex.callout.invalidDelimiter'],
        'number after (?C is greater than 255' => ['regex.callout.outOfRange'],
        'missing terminating delimiter for callout with string argument' => ['regex.callout.unclosedString'],
        'closing parenthesis for (?C expected' => ['regex.callout.unclosed'],

        // Quantifiers.
        'quantifier does not follow a repeatable item' => ['regex.quantifier.nothingToRepeat'],
        'number too big in {} quantifier' => ['regex.quantifier.tooBig'],
        'numbers out of order in {} quantifier' => ['regex.quantifier.invalidRange'],
        // An assertion repeated 65535 times or more: PHP's 64 KiB of
        // compiled code are exceeded, from 10.47 at the start of the pattern.
        'regular expression is too large' => ['regex.pattern.tooLarge'],

        // Comments.
        'missing ) after (?# comment' => ['regex.comment.unclosed'],

        // Classes and POSIX names.
        'missing terminating ] for character class' => ['regex.charclass.unclosed', 'regex.extendedClass.unclosed'],
        'escape sequence is invalid in character class' => ['regex.charclass.invalidEscape'],
        '\\N is not supported in a class' => ['regex.charclass.invalidEscape', 'regex.escape.unsupported'],
        'invalid range in character class' => ['regex.range.invalidBounds'],
        'range out of order in character class' => ['regex.range.reversed'],
        'unknown POSIX class name' => ['regex.posix.invalid'],
        'POSIX collating elements are not supported' => ['regex.posix.collatingElement'],
        'POSIX named classes are supported only within a class' => ['regex.posix.outsideClass'],

        // Extended classes, PCRE2 10.45.
        'empty expression in extended character class' => ['regex.extendedClass.emptyExpression'],
        'extended character class nesting is too deep' => ['regex.extendedClass.nestedTooDeep'],
        'terminating ] with no following closing parenthesis in (?[...]' => ['regex.extendedClass.bracketWithoutParen'],
        'unexpected character in (?[...]) extended character class' => ['regex.extendedClass.unexpectedCharacter'],
        'unexpected expression in extended character class (no preceding operator)' => ['regex.extendedClass.missingOperator'],
        'unexpected operator in extended character class (no preceding operand)' => ['regex.extendedClass.missingOperand'],
        'expected operand after operator in extended character class' => ['regex.extendedClass.missingOperand'],

        // Escapes.
        'unrecognized character follows \\' => ['regex.escape.unrecognized'],
        'PCRE2 does not support \\F, \\L, \\l, \\N{name}, \\U, or \\u' => ['regex.escape.unsupported'],
        '\\c at end of pattern' => ['regex.controlChar.invalid'],
        '\\c must be followed by a printable ASCII character' => ['regex.controlChar.invalid'],
        'digits missing after \\x or in \\x{} or \\o{} or \\N{U+}' => ['regex.escape.digitsMissing'],
        'non-hex character in \\x{} (closing brace missing?)' => ['regex.unicode.invalidDigit'],
        'non-octal character in \\o{} (closing brace missing?)' => ['regex.octal.invalidDigit'],
        'missing opening brace after \\o' => ['regex.octal.missingBrace'],
        'octal value is greater than \\377 in 8-bit non-UTF-8 mode' => ['regex.octal.outOfRange'],
        'character code point value in \\x{} or \\o{} is too large' => ['regex.unicode.outOfRange', 'regex.octal.outOfRange'],
        'disallowed Unicode code point (>= 0xd800 && <= 0xdfff)' => ['regex.unicode.surrogate'],
        '\\N{U+dddd} is supported only in Unicode (UTF) mode' => ['regex.unicodeNamed.requiresUtf'],
        'unknown property after \\P or \\p' => ['regex.unicode.propertyInvalid'],
        'malformed \\P or \\p sequence' => ['regex.unicode.propertyMalformed'],

        // Lookbehinds.
        'length of lookbehind assertion is not limited' => ['regex.lookbehind.unbounded'],
        'lookbehind assertion is too long' => ['regex.lookbehind.tooLong'],
        'branch too long in variable-length lookbehind assertion' => ['regex.lookbehind.tooLong'],
        'lookbehind is too complicated' => ['regex.lookbehind.tooComplex'],
    ];

    /**
     * The codes of a message that name what only some releases report under
     * it: the first and the last of those releases, null for no bound.
     */
    public const RELEASES = [
        // The extended classes and the lists of groups arrived in 10.45; from
        // 10.47 an alphabetic name the pattern ends with misses its ")".
        'missing closing parenthesis' => ['regex.extendedClass.unclosedParen' => ['10.45', null], 'regex.verb.unclosed' => ['10.47', null]],
        'missing terminating ] for character class' => ['regex.extendedClass.unclosed' => ['10.45', null]],
        'unmatched closing parenthesis' => ['regex.extendedClass.unmatchedClose' => ['10.45', null]],
        'reference to non-existent subpattern' => ['regex.groupList.missingGroup' => ['10.45', null]],
        'a relative value of zero is not allowed' => ['regex.groupList.relativeZero' => ['10.45', null]],
    ];

    /**
     * The codes that may report the message on a PCRE2 release.
     *
     * @return list<string>
     */
    public static function codesFor(string $message, string $release): array
    {
        $codes = [];
        foreach (self::CODES[$message] ?? [] as $code) {
            [$first, $last] = self::RELEASES[$message][$code] ?? [null, null];
            if (self::within($release, $first, $last)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * The message and offset of PHP's "Compilation failed" warning, or the
     * whole warning when it is of another kind.
     *
     * @return array{message: string, offset: int|null}
     */
    public static function read(string $warning): array
    {
        $warning = (string) preg_replace('/^preg_\w+\(\): /', '', $warning);

        if (1 === preg_match('/^Compilation failed: (.*) at offset (\d+)$/s', $warning, $matches)) {
            return ['message' => $matches[1], 'offset' => (int) $matches[2]];
        }

        return ['message' => $warning, 'offset' => null];
    }

    /**
     * The warning the running PHP raises compiling the pattern, or null
     * when it compiles.
     */
    public static function warningOf(string $pattern): ?string
    {
        $warning = null;
        set_error_handler(static function (int $level, string $text) use (&$warning): bool {
            $warning = $text;

            return true;
        });

        try {
            $compiled = preg_match($pattern, '');
        } finally {
            restore_error_handler();
        }

        return false === $compiled ? ($warning ?? '') : null;
    }

    /**
     * Whether the release is one of $first to $last, null for no bound.
     */
    private static function within(string $release, ?string $first, ?string $last): bool
    {
        return (null === $first || version_compare($release, $first, '>=')) && (null === $last || version_compare($release, $last, '<='));
    }
}
