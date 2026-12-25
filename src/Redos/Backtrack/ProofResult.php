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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosComplexity;

/**
 * What the proof found: the class, the degree of a polynomial, and the
 * witness as raw bytes, with the other suffixes that also reject (one with a
 * character to read, one ending with a literal every match needs) for the
 * replay, whether the witness needs the call without $matches (PHP
 * retries an empty match there, refusing it), where the pattern writes
 * the loop the pump goes round, whether the degree is a lower bound: the
 * bound proven is higher, or none is, and the repetitions of the pump PHP
 * pays the witness from (PaidLength), in the interpreter and under the JIT,
 * or why there is no number.
 *
 * @internal
 *
 * @phpstan-import-type Verdict from AmbiguityFinder
 */
final class ProofResult
{
    /**
     * @param list<string>         $otherSuffixes
     * @param array{int, int}|null $loop          the place of the repeat whose rounds read the pump in more than one way, the outermost one, or the first loop of a polynomial chain, from its first byte to the one after its quantifier; null when no pump is found, or none is placed
     */
    public function __construct(
        public readonly RedosComplexity $complexity,
        public readonly ?int $degree,
        public readonly ?string $prefix,
        public readonly ?string $pump,
        public readonly ?string $suffix,
        public readonly array $otherSuffixes,
        public readonly bool $unicode,
        public readonly bool $withoutMatches = false,
        public readonly ?array $loop = null,
        public readonly bool $isLowerBound = false,
        public readonly int|NoRepetitions $minRepetitions = 0,
        public readonly int|NoRepetitions $minRepetitionsUnderJit = 0,
    ) {}

    /**
     * What a verdict with a witness proves.
     *
     * @param Verdict                                     $verdict
     * @param array{int|NoRepetitions, int|NoRepetitions} $paidFrom the repetitions PHP pays the witness from, in the
     *                                                              interpreter then under the JIT: 0 for the first ones,
     *                                                              or why there is no number
     */
    public static function of(array $verdict, bool $unicode, bool $isLowerBound = false, array $paidFrom = [0, 0]): self
    {
        $published = Utf8::encode($verdict['published'], $unicode);
        $others = [];
        foreach ([$verdict['suffix'], ...$verdict['alternatives']] as $suffix) {
            if ($suffix !== $verdict['published']) {
                $others[] = Utf8::encode($suffix, $unicode);
            }
        }

        return new self(
            $verdict['complexity'],
            $verdict['degree'],
            Utf8::encode($verdict['prefix'], $unicode),
            Utf8::encode($verdict['pump'], $unicode),
            $published,
            array_values(array_unique($others)),
            $unicode,
            $verdict['withoutMatches'],
            $verdict['loop'],
            $isLowerBound,
            ...$paidFrom,
        );
    }

    /**
     * The same, its degree no lower bound.
     */
    public function exact(): self
    {
        return new self(
            $this->complexity,
            $this->degree,
            $this->prefix,
            $this->pump,
            $this->suffix,
            $this->otherSuffixes,
            $this->unicode,
            $this->withoutMatches,
            $this->loop,
            false,
            $this->minRepetitions,
            $this->minRepetitionsUnderJit,
        );
    }
}
