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
 * The error codes the AST validator emitted before the error-code enum
 * existed, as 2.0 writes them: 1.x wrote a segment of several words in
 * snake_case, 2.0 in camelCase. Callers match on them, so each one keeps its
 * area and its problem as an enum case.
 */
final class ValidatorErrorCodes
{
    public const VALUES = [
        'regex.assertion.invalid',
        'regex.backref.invalidSyntax',
        'regex.backref.missingGroup',
        'regex.backref.missingNamedGroup',
        'regex.backref.relative',
        'regex.backref.zero',
        'regex.callout.outOfRange',
        'regex.charclass.invalidEscape',
        'regex.conditional.versionOperator',
        'regex.conditional.versionSyntax',
        'regex.conditional.invalid',
        'regex.conditional.tooManyBranches',
        'regex.controlChar.invalid',
        'regex.define.tooManyBranches',
        'regex.escape.digitsMissing',
        'regex.escape.singleByteInUtf',
        'regex.escape.unrecognized',
        'regex.escape.unsupported',
        'regex.group.nestedTooDeep',
        'regex.keep.inLookaround',
        'regex.lookbehind.tooComplex',
        'regex.lookbehind.tooLong',
        'regex.lookbehind.unbounded',
        'regex.lookbehind.variableLengthNotSupported',
        'regex.octal.invalidDigit',
        'regex.octal.missingBrace',
        'regex.octal.outOfRange',
        'regex.pattern.tooLarge',
        'regex.posix.collatingElement',
        'regex.posix.invalid',
        'regex.posix.outsideClass',
        'regex.quantifier.invalidRange',
        'regex.quantifier.tooBig',
        'regex.range.invalidBounds',
        'regex.range.invalidEnd',
        'regex.range.invalidStart',
        'regex.range.reversed',
        'regex.subroutine.missingGroup',
        'regex.subroutine.missingNamedGroup',
        'regex.subroutine.recursion',
        'regex.subroutine.relativeMissing',
        'regex.subroutine.relativeZero',
        'regex.unicodeNamed.requiresUtf',
        'regex.unicode.invalidDigit',
        'regex.unicode.outOfRange',
        'regex.unicode.propertyInvalid',
        'regex.unicode.propertyMalformed',
        'regex.unicode.surrogate',
        'regex.verb.conflictingCasings',
        'regex.verb.invalid',
        'regex.verb.limitTooLarge',
        'regex.verb.markNameMissing',
        'regex.verb.misplaced',
        'regex.verb.nameTooLong',
        'regex.verb.turkishCasingWithoutUtf',
    ];

    /**
     * The codes other subsystems emitted before the enum: runtime
     * compilation, the complexity budget, transpilation and sample
     * generation.
     */
    public const OTHER_VALUES = [
        'regex.pcre.runtime',
        'regex.complexity',
        'regex.transpile.unsupported',
        'regex.generate.noMatch',
    ];

    /**
     * The catch-all codes every syntax error used to share, and the default
     * of a semantic error nobody emitted: none of them survives.
     */
    public const GENERIC_VALUES = [
        'parser.error',
        'lexer.error',
        'regex.semantic',
    ];
}
