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

namespace PHPRegex\Parser\Analysis;

/**
 * What one capturing group holds after a successful match, or the whole
 * match when its number is 0.
 *
 * Lengths count the characters PCRE reads: code points in UTF mode, bytes
 * otherwise. The lengths, the values and the facts describe the group when
 * it is set; what an unset group reads ('' or null) is the participation's
 * business. A fact is true only when every match proves it, false when the
 * pattern alone does not, and false for a group no match sets.
 */
final class CaptureGroupShape
{
    /**
     * @internal built by CaptureShapeAnalyzer::analyze(), for CaptureShape::$whole and CaptureShape::$groups
     *
     * @param list<string>|null $values       every string the group can hold, or null when they are not a small finite set. An alternation that mixes enumerable and non-enumerable arms - (a|\d) - reads as null: the digits arm holds infinitely many strings, and the scalar facts below carry only what holds for every arm together; $arms keeps each arm
     * @param bool              $nonFalsy     every value is truthy: neither '' nor '0'
     * @param bool              $digitsOnly   every value that is not empty satisfies ctype_digit(): a run of ASCII 0-9. The value may be '' where $minLength is 0
     * @param bool              $decimalInt   every value satisfies (string) (int) $v === $v, PHPStan's decimal-int-string: '0', or up to 18 digits after an optional '-', the first of them not '0', so no '007', '-0', '+1' or value past PHP_INT_MAX
     * @param bool              $lowercase    every value satisfies strtolower($v) === $v, PHPStan's lowercase-string: no byte A-Z. strtolower() folds ASCII alone, so 'É' is lowercase too
     * @param bool              $uppercase    every value satisfies strtoupper($v) === $v, PHPStan's uppercase-string: no byte a-z. strtoupper() folds ASCII alone, so 'é' is uppercase too
     * @param list<self>        $arms         the shape of each way the group is set - each branch of the alternation it reads, each group of a branch reset bearing its number - when their join loses what they say: (a|\d) holds 'a' or digits. Empty when the facts above say it all. An arm bears the number, the name and the participation of the group
     * @param bool              $writtenUnset PHP may write the group unset where no later group is set: a call returns it, "(?&r(2))", and the interpreter of PCRE2 10.47 to 10.49 counts a group a call returns once the call set a later one, set or not
     */
    public function __construct(
        public readonly int $number,
        public readonly ?string $name,
        public readonly Participation $participation,
        public readonly int $minLength,
        public readonly ?int $maxLength,
        public readonly ?array $values,
        public readonly bool $nonFalsy = false,
        public readonly bool $digitsOnly = false,
        public readonly bool $decimalInt = false,
        public readonly bool $lowercase = false,
        public readonly bool $uppercase = false,
        public readonly array $arms = [],
        public readonly bool $writtenUnset = false,
    ) {}
}
