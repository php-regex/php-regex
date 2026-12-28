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

use PHPRegex\Parser\Exception\InvalidRegexOptionException;

/**
 * What the optimizer may rewrite. As a PHP array it is keyed in snake_case,
 * as Regex::create() and the Symfony and Laravel configs are; regex.json and
 * the PHPStan parameters spell the same names in camelCase.
 *
 * @phpstan-type OptimizerOptionsArray array{
 *     digits?: bool,
 *     ranges?: bool,
 *     canonicalize_char_classes?: bool,
 *     possessive?: bool,
 *     factorize?: bool,
 *     min_quantifier_count?: int,
 *     verify_with_automata?: bool,
 *     simplify?: bool,
 * }
 */
final class OptimizerOptions
{
    /**
     * The snake_case key of each option, by the camelCase one.
     */
    private const KEYS = [
        'digits' => 'digits',
        'ranges' => 'ranges',
        'canonicalizeCharClasses' => 'canonicalize_char_classes',
        'possessive' => 'possessive',
        'factorize' => 'factorize',
        'minQuantifierCount' => 'min_quantifier_count',
        'verifyWithAutomata' => 'verify_with_automata',
        'simplify' => 'simplify',
    ];

    /**
     * @param bool $digits                  "[0-9]" becomes "\d", but under "u" or "(*UCP)", where "\d"
     *                                      matches every decimal digit
     * @param bool $ranges                  runs of consecutive characters become ranges
     * @param bool $canonicalizeCharClasses members of a class are sorted and merged, "[cbaa]" becoming
     *                                      "[a-c]"; a class whose members would only move,
     *                                      "[a-zA-Z0-9_]", that sorted would be longer, or as long with
     *                                      a range between punctuation marks it did not have, "[>=<]",
     *                                      or that holds a range that looks like a slip, "[A-z]", stays
     *                                      as written
     * @param bool $possessive              a quantifier becomes possessive where nothing after it can
     *                                      take back what it matched; off by default, as a backreference
     *                                      can make it change what the pattern matches
     * @param bool $factorize               alternatives sharing a prefix share it, "abc|abd" becoming
     *                                      "ab(?:c|d)"; off by default, as it makes an /x pattern harder
     *                                      to read
     * @param int  $minQuantifierCount      how many repetitions of an item become a quantifier, at least 2
     * @param bool $verifyWithAutomata      a rewrite is only offered when the automata prove it writes
     *                                      the same $matches, as the lint's suggestions are; on by
     *                                      default. Off, only a rewrite that adds a possessive quantifier
     *                                      or an atomic group is checked, and the others ship as the
     *                                      rewriter writes them
     * @param bool $simplify                what says nothing goes: a member of a class the others hold,
     *                                      "[\s\t]" becoming "\s", the brackets around one type, letter or
     *                                      digit, an "i" no letter reads, a backslash no one needs, an item
     *                                      written before its own repeat, "\d\d*" becoming "\d+", a group
     *                                      that holds nothing together, and branches of one character each,
     *                                      "(?:\+|-)" becoming "[+-]"
     */
    public function __construct(
        public readonly bool $digits = true,
        public readonly bool $ranges = true,
        public readonly bool $canonicalizeCharClasses = true,
        public readonly bool $possessive = false,
        public readonly bool $factorize = false,
        public readonly int $minQuantifierCount = 4,
        public readonly bool $verifyWithAutomata = true,
        public readonly bool $simplify = true,
    ) {
        if ($minQuantifierCount < 2) {
            throw new InvalidRegexOptionException(\sprintf('Optimizer option "minQuantifierCount" must be an integer of at least 2, %d given.', $minQuantifierCount));
        }
    }

    /**
     * @param array<array-key, mixed> $options keyed in snake_case: digits, ranges,
     *                                         canonicalize_char_classes, possessive, factorize,
     *                                         min_quantifier_count, verify_with_automata, simplify
     *
     * @throws InvalidRegexOptionException on a key it does not know or a value of the wrong type
     */
    public static function fromArray(array $options): self
    {
        return self::read($options, array_flip(self::KEYS));
    }

    /**
     * @internal regex.json and the PHPStan parameters are read with it; a caller passes fromArray() or the constructor
     *
     * @param array<array-key, mixed> $options keyed in camelCase, as regex.json and the PHPStan
     *                                         parameters are
     *
     * @throws InvalidRegexOptionException on a key it does not know or a value of the wrong type
     */
    public static function fromCamelCaseArray(array $options): self
    {
        return self::read($options, array_combine(array_keys(self::KEYS), array_keys(self::KEYS)));
    }

    /**
     * @param array<array-key, mixed> $options
     * @param array<string, string>   $parameters the constructor parameter of each accepted key
     */
    private static function read(array $options, array $parameters): self
    {
        $flags = [];
        $minQuantifierCount = null;
        foreach ($options as $key => $value) {
            $parameter = $parameters[$key] ?? null;
            if (null === $parameter) {
                throw new InvalidRegexOptionException(\sprintf('Unknown optimizer option "%s"; the options are: %s.', $key, implode(', ', array_keys($parameters))));
            }

            if ('minQuantifierCount' === $parameter) {
                // The key as the caller wrote it, and the value when it is
                // an integer below 2.
                if (!\is_int($value) || $value < 2) {
                    throw new InvalidRegexOptionException(\sprintf('Optimizer option "%s" must be an integer of at least 2, %s given.', $key, \is_int($value) ? (string) $value : get_debug_type($value)));
                }
                $minQuantifierCount = $value;

                continue;
            }

            if (!\is_bool($value)) {
                throw new InvalidRegexOptionException(\sprintf('Optimizer option "%s" must be a bool, %s given.', $key, get_debug_type($value)));
            }
            $flags[$parameter] = $value;
        }

        $defaults = new self();

        return new self(
            $flags['digits'] ?? $defaults->digits,
            $flags['ranges'] ?? $defaults->ranges,
            $flags['canonicalizeCharClasses'] ?? $defaults->canonicalizeCharClasses,
            $flags['possessive'] ?? $defaults->possessive,
            $flags['factorize'] ?? $defaults->factorize,
            $minQuantifierCount ?? $defaults->minQuantifierCount,
            $flags['verifyWithAutomata'] ?? $defaults->verifyWithAutomata,
            $flags['simplify'] ?? $defaults->simplify,
        );
    }
}
